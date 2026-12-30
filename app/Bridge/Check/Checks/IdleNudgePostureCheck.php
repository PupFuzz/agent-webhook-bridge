<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\Check;
use App\Bridge\Check\CheckContext;
use App\Bridge\Check\EnvRemedy;
use App\Bridge\Check\Silence;
use App\Bridge\IdleNudge\AgentVerdict;
use App\Bridge\IdleNudge\IdleNudgeConfig;
use App\Bridge\IdleNudge\IdleNudgePassRecord;
use App\Bridge\IdleNudge\IdleNudgeSources;
use App\Bridge\Scheduling\Handlers\IdleNudgeJob;
use App\Bridge\Scheduling\TickPosture;
use App\Bridge\Support\Finding;
use App\Bridge\Support\PastedSecretShape;
use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Support\SecretFile;
use App\Bridge\Support\SecretFileState;
use App\Bridge\Support\SubscriptionRegistry;
use App\Models\ScheduledJob;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The idle nudge's posture (card#9422 / DL-380): is it configured, is something running it,
 * and did its last pass MEASURE anything.
 *
 * ⛔ THE ABSENCE OF NUDGES MUST BE LEGIBLE. A nudge that never fires looks identical whether no
 * seat was idle, the fleet read was refused, or no seat publishes the name the join needs — and
 * the last is the live state until Mezzanine ships `protocol_agent_name`. So this leg reads the
 * last pass's structured record and says which.
 *
 * ⚑ NO LIVE REQUEST. Preflight never calls Mezzanine: the pass the job already made is the
 * measurement, and its age is judged from the job's own ROW against the instance's own
 * `interval_s` — the one cadence the scheduler itself emits (`docs/periodic-jobs.md`) — with the
 * tick's own grace derivation ({@see TickPosture::graceS()}), not a second formula.
 *
 * ⚑ WHAT IT DELIBERATELY DOES NOT REPEAT. A failure streak on the row and an enabled instance on
 * an install with no adopted tick are `jobs.posture`'s to report.
 *
 * ⚑ THE AGENT YAMLS ARE READ HERE, not taken from the context: this slot runs before the
 * per-agent loop publishes `CheckContext::$configs`. They decide whether any agent needs
 * Mezzanine ({@see IdleNudgeSources}), which is what makes the Mezzanine keys and the token file
 * binding, and supply the DECLARED values a seat-record fault line compares with, or falls back
 * to where the last pass recorded none. A seat record's own state is read off the last pass,
 * never stat-ed here: this process may not be the OS user the tick runs as, and would answer for
 * the wrong one.
 */
final class IdleNudgePostureCheck implements Check
{
    /** Either ingress of the job registry can run the pass, so both must be this one user. */
    private const NUDGE_USER = 'the user the idle nudge runs as (the account whose crontab runs bridge:tick, or the receiver\'s user on an install without a tick)';

    private const RUN_PASS = 'run `php artisan bridge:jobs run` as '.self::NUDGE_USER.', which runs the jobs that are due';

    public function id(): string
    {
        return 'idle_nudge.posture';
    }

    public function run(CheckContext $ctx): iterable
    {
        if (! IdleNudgeConfig::enabled()) {
            yield Silence::because('the idle nudge is declined (BRIDGE_IDLE_NUDGE_ENABLED=false), so this install reads no fleet snapshot and pushes no nudge');

            return;
        }

        // ⛔ EVERY LEG BELOW SKIPS ONLY ON ITS OWN MISSING INPUT (card#10918 / DL-441). An early
        // `return` here silences every later leg, including those that never read what its
        // branch tested; the declined `return` above is the only one, because there nothing
        // is left to evaluate.
        $sources = null;
        try {
            $sources = IdleNudgeSources::of((new SubscriptionRegistry((string) config('bridge.config_dir')))->agentConfigs());
        } catch (Throwable $e) {
            yield Finding::unvalidated('idle_nudge: the agent YAMLs could not be loaded, so which agents it judges is unknown and every pass is unmeasured until they load')
                ->withDetail(RedactedErrorText::of($e).' (the "agent config" or "config dir" FAIL line has the fix). Whether any agent needs Mezzanine is not known either');
        }

        // The Mezzanine keys and the token file bind only while some agent needs Mezzanine, which
        // only the loaded YAMLs can say — so with `$sources` null both legs are skipped, and the
        // unvalidated line above already says that question is unanswered.
        if ($sources?->mezzanineNeeded() === true) {
            yield from $this->mezzanineSettings($sources);
        }

        $declared = $instances = null;
        try {
            $declared = ScheduledJob::query()->where('handler', IdleNudgeJob::NAME)->orderBy('name')->get();
            $instances = $declared->where('enabled', true)->values();
        } catch (Throwable $e) {
            yield Finding::unvalidated('idle_nudge: the periodic-job registry could not be read, so whether anything runs the nudge is unknown (see the "jobs: could not read the periodic-job registry" line)')
                ->withDetail(RedactedErrorText::of($e));
        }

        if ($instances !== null) {
            yield from $this->instances($instances, $declared->firstWhere('enabled', false));
        }

        // ⚑ A MISSING RECORD IS A FINDING ONLY WHERE A PASS WAS EXPECTED TO WRITE ONE. With the
        // registry read and no enabled instance ever having run, its absence is what the warns
        // above already say, not a measurement the install stopped; a record that IS there (an
        // earlier instance's) is still reported. An unread registry cannot rule a pass out.
        $noPassExpected = $instances !== null && $instances->every(fn (ScheduledJob $i): bool => $i->last_run_at === null);

        yield from $this->lastPass($sources, $noPassExpected);
    }

    /**
     * The Mezzanine keys and the token file, for an install where some agent needs them.
     *
     * @return iterable<Finding>
     */
    private function mezzanineSettings(IdleNudgeSources $sources): iterable
    {
        $cfg = IdleNudgeConfig::fromConfig($sources);
        // ⚑ NOT SET UP IS A `warn`, SET WRONGLY STAYS A `fail` (card#10918 / DL-441). The
        // nudge is on by default, so unset keys are where every install with a push-routed
        // agent starts — a `fail` there would red the deploy gate of an install nobody
        // touched, for a feature nobody set up. The two are one either/or about the same
        // keys; neither gates the token-file leg below, nor anything after it.
        if ($cfg->unsetKeys !== []) {
            yield Finding::warn('idle_nudge: ON (the default) but NOT SET UP for the agents it reads from Mezzanine, so none of them is nudged')
                ->withRemedy('set '.implode(', ', $cfg->unsetKeys).' in .env, or give each such agent an `idle_nudge.seat_record` in its YAML instead, or decline the nudge with BRIDGE_IDLE_NUDGE_ENABLED=false; after a change to .env, '.EnvRemedy::RELOAD)
                ->withDetail($cfg->problem.'. These agents have `channel.route_intents: true` and no `idle_nudge.seat_record`; a seat writes that record only while its `lanes.wake.enabled` is exactly `true`. A person places the token file, never an agent (docs/periodic-jobs.md § The idle nudge)');
        } elseif ($cfg->problem !== null) {
            yield Finding::fail('idle_nudge: enabled but MISCONFIGURED, so every Mezzanine-sourced agent is unmeasured and none is nudged')
                ->withRemedy('correct each setting the detail names, or decline the nudge with BRIDGE_IDLE_NUDGE_ENABLED=false; after a change to .env, '.EnvRemedy::RELOAD)
                ->withDetail($cfg->problem);
        }

        if ($cfg->roomProblem !== null) {
            $summary = 'idle_nudge: NOT NUDGED — '.implode(', ', $sources->nameMatched()).': no `idle_nudge.seat_id` in the YAML and BRIDGE_IDLE_NUDGE_INSTALL is unset, so nothing says which Mezzanine seat is the agent\'s';
            yield ($cfg->explicitlyEnabled ? Finding::fail($summary) : Finding::warn($summary))
                ->withRemedy('declare `idle_nudge.seat_id` in each of those YAMLs, with the id in Mezzanine of the agent\'s own seat; or set BRIDGE_IDLE_NUDGE_INSTALL in .env to the room those seats are in, and '.EnvRemedy::RELOAD)
                ->withDetail('the fleet token reads every team\'s seats, and agent names repeat between teams. An agent that declares its `seat_id` does not need the key');
        }

        yield from $this->roomSetting($cfg, $sources->nameMatched());

        if ($cfg->tokenPath !== null && ($finding = $this->tokenFile($cfg->tokenPath)) !== null) {
            yield $finding;
        }
    }

    /** Its one input is the path somebody set: a file that is missing or readable by others is its own fault, whatever the OTHER keys are. */
    private function tokenFile(string $path): ?Finding
    {
        $shown = PastedSecretShape::displayPathSetting($path);

        return match (SecretFile::state($path)) {
            SecretFileState::Missing => Finding::fail("idle_nudge: the fleet token file {$shown} is absent, so every Mezzanine-sourced agent is unmeasured")
                ->withRemedy('a person, never an agent, places the Mezzanine `fleet_read` token there with mode 600, owned by '.self::NUDGE_USER.'; if the token is in another file, correct BRIDGE_IDLE_NUDGE_TOKEN_PATH in .env and '.EnvRemedy::RELOAD),
            SecretFileState::NotVisible => Finding::fail("idle_nudge: the fleet token file {$shown} is unreachable, because a directory above it is closed to this user; every Mezzanine-sourced agent is unmeasured if the nudge cannot reach it either")
                ->withRemedy('re-run bridge:check as '.self::NUDGE_USER.'; if that run cannot reach it either, move the token to a directory of that user (mode 700) and correct BRIDGE_IDLE_NUDGE_TOKEN_PATH in .env, '.EnvRemedy::RELOAD),
            SecretFileState::Insecure => Finding::fail("idle_nudge: the fleet token file {$shown} is group/world-readable, so the fleet read refuses it and every Mezzanine-sourced agent is unmeasured")
                ->withRemedy(SecretFile::permsRemedy($path).', owned by '.self::NUDGE_USER),
            // The nudge may run as another user, who can read the file.
            SecretFileState::Unreadable => Finding::unvalidated('idle_nudge: '.SecretFile::unreadableFault($path).'; if the nudge cannot read it either, every Mezzanine-sourced agent is unmeasured')
                ->withRemedy(SecretFile::unreadableRemedy(self::NUDGE_USER)),
            SecretFileState::Usable => null,
        };
    }

    /**
     * Whether ONE enabled instance runs the nudge, and ran in time.
     *
     * @param  Collection<int, ScheduledJob>  $instances  the enabled ones
     * @return iterable<Finding>
     */
    private function instances(Collection $instances, ?ScheduledJob $disabled): iterable
    {
        if ($instances->isEmpty()) {
            yield Finding::warn('idle_nudge: enabled, but no ENABLED `'.IdleNudgeJob::NAME.'` job instance exists, so nothing runs it')
                ->withRemedy('run `'.($disabled === null ? IdleNudgeJob::spec()->addCommand() : "php artisan bridge:jobs enable {$disabled->name}").'`'.EnvRemedy::AS_RECEIVER_USER.', or decline it: BRIDGE_IDLE_NUDGE_ENABLED=false'.EnvRemedy::IN_ENV);
        }
        if ($instances->count() > 1) {
            yield Finding::fail('idle_nudge: '.$instances->count().' ENABLED `'.IdleNudgeJob::NAME.'` instances ('.$instances->pluck('name')->implode(', ').') — exactly one is supported')
                ->withRemedy('keep one and run `php artisan bridge:jobs disable <name>`'.EnvRemedy::AS_RECEIVER_USER.' for each other one')
                ->withDetail('each reads the fleet on its own cadence against one shared dedupe record');
        }

        // The run and staleness legs judge ONE instance's row; with none, or several, there is
        // no single row to judge.
        $instance = $instances->count() === 1 ? $instances->first() : null;
        if ($instance !== null && $instance->last_run_at === null) {
            yield Finding::warn("idle_nudge: instance '{$instance->name}' has NOT RUN yet, so nothing has been measured")
                ->withRemedy('correct what the `jobs:` lines name, if they report a fault; then wait for the next pass, or '.self::RUN_PASS);
        }
        if ($instance !== null && $instance->last_run_at !== null) {
            $ageS = (int) $instance->last_run_at->diffInSeconds(Carbon::now(), true);
            $graceS = TickPosture::graceS($instance->interval_s);
            if ($ageS > $instance->interval_s + $graceS) {
                yield Finding::warn("idle_nudge: instance '{$instance->name}' last ran {$ageS}s ago, past its interval of {$instance->interval_s}s plus a grace of {$graceS}s, so idle seats since then have not been looked at")
                    ->withRemedy('correct what the `jobs:` lines name (a stopped tick, or no tick on an install that gets few deliveries); to judge the seats now, '.self::RUN_PASS)
                    ->withDetail('what the other idle_nudge lines say about the last pass is as old as that pass');
            }
        }
    }

    /**
     * What a set `BRIDGE_IDLE_NUDGE_INSTALL` does, since an install may carry one from when it
     * chose which seats were judged at all.
     *
     * @param  list<string>  $nameMatched
     * @return iterable<Finding>
     */
    private function roomSetting(IdleNudgeConfig $cfg, array $nameMatched): iterable
    {
        if ($cfg->install === null) {
            return;
        }

        yield $nameMatched === []
            ? Finding::warn('idle_nudge: BRIDGE_IDLE_NUDGE_INSTALL is set and does NOTHING here — every agent read from Mezzanine declares `idle_nudge.seat_id`, which finds its seat in any room')
                ->withRemedy('remove BRIDGE_IDLE_NUDGE_INSTALL from .env, '.EnvRemedy::RELOAD)
            : Finding::ok('idle_nudge: BRIDGE_IDLE_NUDGE_INSTALL names a Mezzanine ROOM and no longer limits which seats are judged: it only decides between several seats declaring one agent name, for '
                .implode(', ', $nameMatched).'. Once each of those YAMLs declares `idle_nudge.seat_id`, the key can be removed.');
    }

    /**
     * Reads only the stored record, so it runs whatever the instance legs found. `$sources` is
     * null when the agent YAMLs did not load: the sub-legs that split seat-record agents from
     * Mezzanine-sourced ones then say less, or are skipped, and every other leg is unchanged.
     *
     * @return iterable<Finding>
     */
    private function lastPass(?IdleNudgeSources $sources, bool $noPassExpected): iterable
    {
        // Outside the `try`: with no state directory configured there is no record to be refused,
        // and the fix of the arm below would send the operator to another user.
        $path = IdleNudgePassRecord::path();
        try {
            $record = IdleNudgePassRecord::read();
        } catch (Throwable $e) {
            yield Finding::unvalidated('idle_nudge: the last-pass record could not be read, so what the last pass concluded is unknown')
                ->withRemedy('re-run bridge:check as '.self::NUDGE_USER.', who writes that record')
                ->withDetail(RedactedErrorText::of($e));

            return;
        }

        if ($record === null || $record === []) {
            if ($noPassExpected) {
                return;
            }
            yield Finding::unvalidated('idle_nudge: no readable last-pass record at '.$path.', so what the last pass concluded is unknown')
                ->withRemedy('re-run bridge:check after the next pass; if there is still no record, make that directory writable by '.self::NUDGE_USER)
                ->withDetail('a pass made while the nudge was off writes none. One that could not write it logs `idle nudge: the last-pass record could not be written`');

            return;
        }

        if ($record['measured'] !== true) {
            yield Finding::warn('idle_nudge: the last pass was UNMEASURED, so no seat was judged and the absence of nudges says nothing about idle seats')
                ->withRemedy('correct what the detail names (`php artisan bridge:jobs` prints the last error of the job), then re-run bridge:check after the next pass')
                ->withDetail((string) ($record['reason'] ?? 'no reason recorded'));

            return;
        }

        $agents = is_array($record['agents'] ?? null) ? $record['agents'] : [];
        $failed = is_array($record['failed_agents'] ?? null) ? $record['failed_agents'] : [];
        if ($failed !== []) {
            yield Finding::warn('idle_nudge: the last pass FAILED to push to '.implode(', ', $failed).', so those seats got no nudge for that idle period')
                ->withRemedy('make sure that the channel server of each of those seats is up: it runs inside the session of the seat, and the channel lines of the agent in this report say what they found')
                ->withDetail('the push is not retried for that idle period');
        }

        $tally = $this->tally($agents);
        $fleetUnmeasured = is_string($record['fleet_unmeasured'] ?? null) ? $record['fleet_unmeasured'] : null;
        if ($fleetUnmeasured !== null) {
            yield Finding::warn('idle_nudge: the last pass could not read the fleet snapshot, so no Mezzanine-sourced agent was judged and the absence of their nudges says nothing about idle seats')
                ->withRemedy('correct the setting the detail names'.EnvRemedy::IN_ENV.', or the token (a person replaces it, never an agent); a timeout, an HTTP 429 or an HTTP 5xx ends when Mezzanine answers again. Then re-run bridge:check after the next pass')
                ->withDetail("{$fleetUnmeasured}. ({$tally})");
        }

        yield from $this->fleetSeatFaults($agents, is_array($record['outside_room'] ?? null) ? $record['outside_room'] : []);
        yield from $this->seatRecordFaults($agents, $record, $sources);

        yield from $this->measurability($agents, $sources, $tally, $fleetUnmeasured !== null, $failed !== []);
    }

    /**
     * What the last pass measured over all agents, and the causes that left every one unmeasured.
     *
     * @param  array<mixed>  $agents
     * @return iterable<Finding>
     */
    private function measurability(array $agents, ?IdleNudgeSources $sources, string $tally, bool $fleetUnmeasured, bool $pushFailed): iterable
    {
        $routed = array_filter($agents, fn (mixed $code): bool => $code !== 'not_push_routed');
        $measured = array_filter($routed, fn (mixed $code): bool => ! in_array($code, AgentVerdict::UNMEASURED, true));

        if ($routed === []) {
            yield Finding::warn('idle_nudge: no declared agent declares `idle_nudge.seat_record` or sets `channel.route_intents: true`, so no agent is measurable')
                ->withRemedy('declare `idle_nudge.seat_record` in the YAML of each agent to nudge; if none should be, decline the nudge with BRIDGE_IDLE_NUDGE_ENABLED=false in .env and '.EnvRemedy::RELOAD)
                ->withDetail("`channel.route_intents: true` makes an agent measurable too, but it also pushes every intent of that agent to its channel. ({$tally})");

            return;
        }
        // ⚑ A DISTINCT CAUSE, NAMED. Every agent unreadable on push time is not "Mezzanine has
        // not shipped yet": the receiver writes the stamp and the tick reads it, in separate
        // processes, so either the column is missing or the receiver does not see the nudge as
        // enabled (a stale cached config, or an env var only the tick's environment carries).
        // Judged over the Mezzanine-sourced agents alone: a seat-record agent never reads a push
        // time, so counting it would hide this cause on any mixed install.
        // Without the YAMLs the split cannot be drawn, so this reading is skipped and the
        // generic all-unmeasured line below speaks for the whole population instead.
        $mezzanineRouted = $sources === null ? [] : array_diff_key($routed, $sources->seatRecords);
        if ($mezzanineRouted !== [] && array_filter($mezzanineRouted, fn (mixed $code): bool => $code !== 'push_time_unreadable') === []) {
            yield Finding::warn('idle_nudge: every push-routed Mezzanine-sourced agent read push_time_unreadable on the last pass, so no pending work could be aged')
                ->withRemedy('run `php artisan migrate --force`; put the BRIDGE_IDLE_NUDGE_* settings in .env and not only in the environment of the tick; then rebuild the config cache (`php artisan config:cache`) and reload PHP-FPM')
                ->withDetail('two causes: (a) `php artisan migrate` was not run, so `agent_dispatches.push_attempted_at` does not exist; '
                    .'(b) the webhook receiver\'s resolved config does not have the nudge enabled, so it writes no push time. '
                    ."Deliveries made before either is fixed stay unreadable until the seat's idle period ends. ({$tally})");

            return;
        }
        if ($measured === []) {
            // The fleet and per-seat lines above already said why, where they speak for every agent.
            if (! $fleetUnmeasured && array_diff($routed, AgentVerdict::FLEET_SEAT_FAULTS) !== []) {
                yield Finding::warn('idle_nudge: every push-routed or seat-record agent was UNMEASURED on the last pass ('.$tally.')');
            }

            return;
        }

        if (! $pushFailed) {
            yield Finding::ok('idle_nudge: last pass measured '.count($measured).' of '.count($routed).' push-routed or seat-record agent(s) ('.$tally.')');
        }
    }

    /**
     * One line per way the last pass found no ONE seat for an agent this bridge declares, and one
     * for the agents whose seat was found by name outside the configured room.
     *
     * @param  array<mixed>  $agents
     * @param  array<mixed>  $outsideRoom
     * @return iterable<Finding>
     */
    private function fleetSeatFaults(array $agents, array $outsideRoom): iterable
    {
        foreach (AgentVerdict::FLEET_SEAT_FAULTS as $fault) {
            $names = array_keys($agents, $fault, true);
            if ($names === []) {
                continue;
            }
            $of = 'idle_nudge: NOT NUDGED on the last pass — '.implode(', ', $names)." ({$fault}): ";
            yield match ($fault) {
                'seat_not_in_snapshot' => Finding::warn($of.'the fleet snapshot holds no seat, in any room, with the `idle_nudge.seat_id` the YAML declares')
                    ->withRemedy('correct `idle_nudge.seat_id` in the YAML to the id of the agent\'s own seat, or issue the seat in Mezzanine'),
                'no_declaring_seat' => Finding::warn($of.'no usable seat in the fleet snapshot declares the agent\'s name')
                    ->withRemedy('declare `idle_nudge.seat_id` in the YAML, with the id in Mezzanine of the agent\'s own seat: the seat is then found without a name')
                    ->withDetail('a seat declares it as its `protocol_agent_name`, and one marked `disagreed` (its own roster does not list the name) does not count; of several, only the one in the room BRIDGE_IDLE_NUDGE_INSTALL names is looked at. Expected until the seat publishes its name'),
                'duplicate_declaration' => Finding::warn($of.'more than one seat in the fleet snapshot answers to it, and BRIDGE_IDLE_NUDGE_INSTALL names no room holding exactly one of them')
                    ->withRemedy('declare `idle_nudge.seat_id` in the YAML, with the id in Mezzanine of the agent\'s own seat'),
                'seat_claimed_twice' => Finding::warn($of.'another agent here resolves to the same seat, and one seat\'s idleness nudges at most one agent')
                    ->withRemedy('give each YAML the `idle_nudge.seat_id` of its own seat'),
            };
        }
        if ($outsideRoom !== []) {
            yield Finding::warn('idle_nudge: found by NAME outside the room BRIDGE_IDLE_NUDGE_INSTALL names — '.implode(', ', $outsideRoom).'; the seat may be another team\'s with the same name')
                ->withRemedy('look up the agent\'s own seat in Mezzanine and declare its id as `idle_nudge.seat_id` in the YAML')
                ->withDetail('if the seat found is the agent\'s own, it was moved or is in no room. If it is another team\'s, the agent is judged on that seat\'s idleness until the id is declared');
        }
    }

    /**
     * One line per seat-record agent whose declared record the last pass could not act on, or
     * which has not moved since its notice (`offer_stale`). Each names the path the TICK read, as
     * the pass recorded it — never one resolved here, where `~` may be another user's home.
     *
     * @param  array<mixed>  $agents
     * @param  array<mixed>  $record
     * @return iterable<Finding>
     */
    private function seatRecordFaults(array $agents, array $record, ?IdleNudgeSources $sources): iterable
    {
        $read = is_array($record['seat_records'] ?? null) ? $record['seat_records'] : null;
        $compared = is_array($record['record_agents'] ?? null) ? $record['record_agents'] : null;
        foreach ($agents as $agent => $code) {
            if (! in_array($code, AgentVerdict::SEAT_RECORD_FAULTS, true)) {
                continue;
            }
            $agent = (string) $agent;
            $declared = $sources?->seatRecords[$agent] ?? null;
            $path = match (true) {
                is_string($read[$agent] ?? null) => $read[$agent],
                $sources === null => '(path not known: the last pass recorded none and the agent YAMLs did not load)',
                $declared === null => '(no longer declared)',
                $read === null => "declared as {$declared} (the last-pass record predates the resolved path, so the path the tick read is not known)",
                default => "declared as {$declared}",
            };
            $fault = fn (string $what): Finding => Finding::warn("idle_nudge: {$agent}'s seat record {$path} {$what}, so this seat is not nudged");
            $finding = match ($code) {
                'seat_record_home_unresolved' => $fault('could not be resolved on the last pass')
                    ->withRemedy("write the absolute path of the seat's record in `idle_nudge.seat_record` of {$agent}.yml")
                    ->withDetail('it starts with `~/`, and the process the pass ran in has no usable home: the account database gives its OS user none, and HOME is unset'),
                'seat_record_absent' => $fault('was ABSENT on the last pass')
                    ->withRemedy("compare the path with the seat's own record (normally `.cache/coord/<seat>-lane-wake-offer.json` in the home of the seat's OS user), and correct `idle_nudge.seat_record` in {$agent}.yml if it differs; if it is right, look whether the seat's `lanes.wake.enabled` is exactly `true`")
                    ->withDetail('the seat writes the record at every turn end only while that setting is `true`. A `~` in the YAML is the home of the OS user the pass ran as, so a tick that runs as another user than the seat needs the absolute path'),
                'seat_record_not_visible' => $fault('could not be looked for on the last pass, because a directory above it is closed to the OS user the pass ran as')
                    ->withRemedy('give that user, and nobody else, +x on each directory down to the file and read on the file (an ACL, for example `setfacl -m u:<user>:x <directory>`)'),
                'seat_record_unreadable' => $fault('was present but not read on the last pass')
                    ->withRemedy("look at the file: give the pass's OS user, and nobody else, read on it; if it is a symbolic link, put the path of the real file in `idle_nudge.seat_record`")
                    ->withDetail('it is not readable by that user, or a symbolic link (refused), or past the size bound'),
                'seat_record_malformed' => $fault('is not a valid schema-v1 offer record')
                    ->withRemedy("make sure that `idle_nudge.seat_record` in {$agent}.yml names the seat's wake-offer record and no other file; the seat writes that record again at its next turn end")
                    ->withDetail('it is not a JSON object, or a member is outside its contract'),
                'seat_record_unknown_version' => $fault('carries a schema version this build does not read (only `v: 1`)')
                    ->withRemedy('upgrade the bridge, or pin the seat\'s writer to a version that writes `v: 1`'),
                'seat_record_agent_mismatch' => $this->mismatch($fault, $agent, $declared, $compared, $sources),
                'seat_record_seat_claimed_twice' => $this->claimedTwice($fault, $agent, $agents, $compared),
                'offer_stale' => $fault('has NOT CHANGED for a whole horizon since its notice was pushed')
                    ->withRemedy('look at the session of that seat: if a turn ends there and the record does not change, its wake is off (`lanes.wake.enabled`) or its Stop hook does not run')
                    ->withDetail('the notice produced no turn end, or the seat stopped writing the record. No further notice is sent for it'),
            };
            yield $sources !== null && $declared === null
                ? $finding->withRemedy('re-run bridge:check after the next pass, which drops this line')
                : $finding;
        }
    }

    /**
     * What the record's `agent` was compared against, as the last pass RECORDED it — the verdict
     * is that pass's, so a YAML edited since must not rewrite its reason — then the fix for
     * each way the two can disagree. A pass record from before the comparand was recorded falls
     * back to the YAMLs as they are now, and says so.
     *
     * @param  Closure(string): Finding  $fault
     * @param  array<mixed>|null  $compared  the pass record's `record_agents`
     */
    private function mismatch(Closure $fault, string $agent, ?string $declared, ?array $compared, ?IdleNudgeSources $sources): Finding
    {
        $then = is_string($compared[$agent] ?? null) ? $compared[$agent] : null;
        $finding = $fault('was written for another agent'.($then === null ? '' : " (its `agent` is not `{$then}`)"));
        $legacy = 'the last-pass record predates the recorded comparand, so the name that pass compared against is not known';
        $remedy = "if this file is the record of {$agent}'s own seat, set `idle_nudge.seat_agent` in {$agent}.yml to the `agent` value inside it; otherwise point `idle_nudge.seat_record` at the record of its own seat";

        if ($sources === null || $declared === null) {
            return $then === null ? $finding->withDetail($legacy) : $finding->withRemedy($remedy);
        }

        $now = $sources->recordAgentOf($agent);
        $source = array_key_exists($agent, $sources->seatAgents)
            ? "the value of this YAML's `idle_nudge.seat_agent`"
            : "this YAML's agent name (no `idle_nudge.seat_agent` is set)";

        return match (true) {
            $then === null => $finding->withRemedy($remedy)->withDetail("{$legacy}. As declared now it is `{$now}`, {$source}"),
            $then !== $now => $finding->withRemedy('re-run bridge:check after the next pass')
                ->withDetail("this YAML has changed since that pass: the record must now carry `{$now}`, {$source}"),
            default => $finding->withRemedy($remedy)->withDetail("`{$now}` is {$source}"),
        };
    }

    /**
     * Every agent claiming the same seat as `$agent` on the last pass, from the comparands that
     * pass recorded — the one pass that wrote this verdict wrote `record_agents` beside it.
     *
     * @param  Closure(string): Finding  $fault
     * @param  array<mixed>  $agents
     * @param  array<mixed>|null  $compared  the pass record's `record_agents`
     */
    private function claimedTwice(Closure $fault, string $agent, array $agents, ?array $compared): Finding
    {
        $seat = (string) ($compared[$agent] ?? '');
        $claimants = array_keys(array_filter(
            $agents,
            fn (mixed $code, int|string $other): bool => $code === 'seat_record_seat_claimed_twice' && ($compared[$other] ?? null) === $seat,
            ARRAY_FILTER_USE_BOTH,
        ));
        $names = implode(', ', array_map(fn (int|string $a): string => '`'.$a.'`', $claimants));

        return $fault("was not read on the last pass: {$names} each claim the seat `{$seat}`")
            ->withRemedy('keep `idle_nudge.seat_record` (and `idle_nudge.seat_agent`) for that seat in exactly one of those YAMLs and remove it from the others')
            ->withDetail("each compares its record's `agent` against that name, and one seat's record wakes at most one channel, so none of them is sent it");
    }

    /** @param  array<mixed>  $agents */
    private function tally(array $agents): string
    {
        $counts = [];
        foreach ($agents as $code) {
            $counts[(string) $code] = ($counts[(string) $code] ?? 0) + 1;
        }
        ksort($counts);

        return implode(', ', array_map(fn (string $code, int $n): string => "{$code} {$n}", array_keys($counts), $counts));
    }
}
