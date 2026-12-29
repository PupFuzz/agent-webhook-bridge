<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\Check;
use App\Bridge\Check\CheckContext;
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
            yield Finding::unvalidated('idle_nudge: the agent YAMLs could not be loaded ('.RedactedErrorText::of($e).'), so which agents it judges, and whether any of them needs Mezzanine, is unknown — every pass is unmeasured until they load.');
        }

        // The Mezzanine keys and the token file bind only while some agent needs Mezzanine, which
        // only the loaded YAMLs can say — so with `$sources` null both legs are skipped, and the
        // unvalidated line above already says that question is unanswered.
        if ($sources?->mezzanineNeeded() === true) {
            yield from $this->mezzanineSettings($sources);
        }

        $instances = null;
        try {
            $instances = ScheduledJob::query()->where('handler', IdleNudgeJob::NAME)->where('enabled', true)->get();
        } catch (Throwable $e) {
            yield Finding::unvalidated('idle_nudge: could not read the periodic-job registry ('.RedactedErrorText::of($e).') — whether anything runs the nudge is unknown.');
        }

        if ($instances !== null) {
            yield from $this->instances($instances);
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
            yield Finding::warn('idle_nudge: ON (the default since DL-441) but NOT SET UP for the agents it reads from Mezzanine (those with `channel.route_intents: true` and no `idle_nudge.seat_record`) — '
                .$cfg->problem.'. None of them is nudged. Set '.implode(', ', $cfg->unsetKeys)
                .', give each such agent an `idle_nudge.seat_record` instead, or decline the nudge with BRIDGE_IDLE_NUDGE_ENABLED=false (docs/periodic-jobs.md § The idle nudge).');
        } elseif ($cfg->problem !== null) {
            yield Finding::fail('idle_nudge: enabled but MISCONFIGURED — '.$cfg->problem.'. Every Mezzanine-sourced agent is unmeasured and none is nudged.');
        }

        if ($cfg->roomProblem !== null) {
            $message = 'idle_nudge: NOT NUDGED — '.$cfg->roomProblem.'. An agent that declares its `seat_id` does not need the key.';
            yield $cfg->explicitlyEnabled ? Finding::fail($message) : Finding::warn($message);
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
            SecretFileState::Missing,
            SecretFileState::NotVisible => Finding::fail("idle_nudge: the fleet token file {$shown} is absent or unreachable — every Mezzanine-sourced agent is unmeasured."),
            SecretFileState::Insecure => Finding::fail("idle_nudge: the fleet token file {$shown} is group/world-readable — chmod 600; the fleet read refuses it, so every Mezzanine-sourced agent is unmeasured."),
            // The nudge may run as another user, who can read the file.
            SecretFileState::Unreadable => Finding::unvalidated('idle_nudge: '.SecretFile::unreadableMessage($path, 'the user the idle nudge runs as (the account whose crontab runs bridge:tick, or the receiver\'s user on an install without a tick)').'. While the user the nudge runs as cannot read it, every Mezzanine-sourced agent is unmeasured.'),
            SecretFileState::Usable => null,
        };
    }

    /**
     * Whether ONE enabled instance runs the nudge, and ran in time.
     *
     * @param  Collection<int, ScheduledJob>  $instances
     * @return iterable<Finding>
     */
    private function instances(Collection $instances): iterable
    {
        if ($instances->isEmpty()) {
            yield Finding::warn('idle_nudge: enabled, but no ENABLED `'.IdleNudgeJob::NAME.'` job instance exists, so nothing runs it. Insert one with `php artisan bridge:jobs add … --handler='.IdleNudgeJob::NAME.'` (docs/periodic-jobs.md § The idle nudge), '
                .'or decline the nudge with BRIDGE_IDLE_NUDGE_ENABLED=false.');
        }
        if ($instances->count() > 1) {
            yield Finding::fail('idle_nudge: '.$instances->count().' ENABLED `'.IdleNudgeJob::NAME.'` instances ('.$instances->pluck('name')->implode(', ')
                .') — exactly one is supported. Each reads the fleet on its own cadence against one shared dedupe record; disable all but one.');
        }

        // The run and staleness legs judge ONE instance's row; with none, or several, there is
        // no single row to judge.
        $instance = $instances->count() === 1 ? $instances->first() : null;
        if ($instance !== null && $instance->last_run_at === null) {
            yield Finding::warn("idle_nudge: instance '{$instance->name}' has NOT RUN yet, so nothing has been measured.");
        }
        if ($instance !== null && $instance->last_run_at !== null) {
            $ageS = (int) $instance->last_run_at->diffInSeconds(Carbon::now(), true);
            $staleAfterS = $instance->interval_s + TickPosture::graceS($instance->interval_s);
            if ($ageS > $staleAfterS) {
                yield Finding::warn("idle_nudge: instance '{$instance->name}' last ran {$ageS}s ago, past its interval of {$instance->interval_s}s plus a grace of "
                    .TickPosture::graceS($instance->interval_s).'s — the result below is old, and idle seats since then have not been looked at.');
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
            ? Finding::warn('idle_nudge: BRIDGE_IDLE_NUDGE_INSTALL is set and does NOTHING here — every agent read from Mezzanine declares `idle_nudge.seat_id`, which finds its seat in any room. Remove the key.')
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
        try {
            $record = IdleNudgePassRecord::read();
        } catch (Throwable $e) {
            yield Finding::unvalidated('idle_nudge: the last-pass record could not be read ('.RedactedErrorText::of($e).').');

            return;
        }

        if ($record === null || $record === []) {
            if ($noPassExpected) {
                return;
            }
            yield Finding::unvalidated('idle_nudge: no readable last-pass record at '.IdleNudgePassRecord::path().' — what the last pass concluded is unknown.');

            return;
        }

        if ($record['measured'] !== true) {
            yield Finding::warn('idle_nudge: the last pass was UNMEASURED — '.(string) ($record['reason'] ?? 'no reason recorded')
                .'. No seat was judged, so the absence of nudges says nothing about idle seats.');

            return;
        }

        $agents = is_array($record['agents'] ?? null) ? $record['agents'] : [];
        $failed = is_array($record['failed_agents'] ?? null) ? $record['failed_agents'] : [];
        if ($failed !== []) {
            yield Finding::warn('idle_nudge: the last pass FAILED to push to '.implode(', ', $failed)
                .' — not retried for that idle period. Check the seat\'s channel server.');
        }

        $tally = $this->tally($agents);
        $fleetUnmeasured = is_string($record['fleet_unmeasured'] ?? null) ? $record['fleet_unmeasured'] : null;
        if ($fleetUnmeasured !== null) {
            yield Finding::warn('idle_nudge: the last pass could not read the fleet snapshot — '.$fleetUnmeasured
                .'. No Mezzanine-sourced agent was judged, so the absence of their nudges says nothing about idle seats. ('.$tally.')');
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
            yield Finding::warn('idle_nudge: no declared agent declares `idle_nudge.seat_record` or sets `channel.route_intents: true`, so no agent is measurable. ('.$tally.')');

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
            yield Finding::warn('idle_nudge: every push-routed Mezzanine-sourced agent read push_time_unreadable on the last pass ('.$tally
                .'), so no pending work could be aged. Two causes: (a) `php artisan migrate` was not run, so `agent_dispatches.push_attempted_at` does not exist; '
                .'(b) the webhook receiver\'s resolved config does not have the nudge enabled, so it writes no push time — rebuild the config cache (`php artisan config:cache`) and reload PHP-FPM. '
                .'Deliveries made before either is fixed stay unreadable until the seat\'s idle period ends.');

            return;
        }
        if ($measured === []) {
            // The fleet and per-seat lines above already said why, where they speak for every agent.
            if (! $fleetUnmeasured && array_diff($routed, AgentVerdict::FLEET_SEAT_FAULTS) !== []) {
                yield Finding::warn('idle_nudge: every push-routed or seat-record agent was UNMEASURED on the last pass ('.$tally.').');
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
            yield Finding::warn('idle_nudge: NOT NUDGED on the last pass — '.implode(', ', $names)." ({$fault}): ".match ($fault) {
                'seat_not_in_snapshot' => 'the fleet snapshot holds no seat, in any room, with the `idle_nudge.seat_id` the YAML declares. Correct the id, or issue the seat in Mezzanine.',
                'no_declaring_seat' => 'no seat in any room of the fleet snapshot declares the agent\'s name as its `protocol_agent_name`, or the one the bridge took is marked `disagreed` (its own roster does not list the name): the only one that does, or, of several, the one in the room BRIDGE_IDLE_NUDGE_INSTALL names. Expected until that seat publishes its name; declaring `idle_nudge.seat_id` in the YAML finds it without one.',
                'duplicate_declaration' => 'more than one seat in the fleet snapshot answers to it, and BRIDGE_IDLE_NUDGE_INSTALL does not name a room holding exactly one of them. Declare `idle_nudge.seat_id` in the YAML, with the Mezzanine seat_id of the agent\'s own seat.',
                'seat_claimed_twice' => 'another agent here resolves to the same seat, and one seat\'s idleness nudges at most one agent. Give each YAML its own seat\'s `idle_nudge.seat_id`.',
            });
        }
        if ($outsideRoom !== []) {
            yield Finding::warn('idle_nudge: found by NAME outside the room BRIDGE_IDLE_NUDGE_INSTALL names — '.implode(', ', $outsideRoom)
                .'. If that is the agent\'s own seat it was moved or is in no room: declare its `idle_nudge.seat_id` in the YAML. If it is another team\'s seat with the same name, the agent is being judged on that seat\'s idleness until its own `idle_nudge.seat_id` is declared.');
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
            yield Finding::warn("idle_nudge: {$agent}'s seat record {$path} ".match ($code) {
                'seat_record_home_unresolved' => 'could not be resolved on the last pass: it starts with `~/` and the process the pass ran in has no usable home (the account database gives its OS user none, and HOME is unset). Write the seat\'s absolute path.',
                'seat_record_absent' => 'was ABSENT on the last pass. The seat writes it at every turn end only while its `lanes.wake.enabled` is exactly `true`; `~` in the YAML resolves against the home of the OS user the pass ran as, so a tick running as another OS user needs the seat\'s absolute path.',
                'seat_record_not_visible' => 'could not be looked for on the last pass: a directory above it is not traversable by the OS user the pass ran as. Give that user +x on each directory down to the file (and read on the file).',
                'seat_record_unreadable' => 'was present but not read on the last pass: not readable by the pass\'s OS user, a symbolic link (refused), or past the size bound.',
                'seat_record_malformed' => 'is not a valid schema-v1 offer record (not a JSON object, or a member outside its contract).',
                'seat_record_unknown_version' => 'carries a schema version this build does not read (only `v: 1`) — upgrade the bridge or pin the seat\'s writer.',
                'seat_record_agent_mismatch' => $this->mismatch($agent, $declared, $compared, $sources),
                'seat_record_seat_claimed_twice' => $this->claimedTwice($agent, $agents, $compared),
                'offer_stale' => 'has NOT CHANGED for a whole horizon since its notice was pushed: the notice produced no turn end, or the seat stopped writing the record (its wake switched off, or the Stop hook no longer firing). No further notice is sent for it.',
            }.' This seat is not nudged.');
        }
    }

    /**
     * What the record's `agent` was compared against, as the last pass RECORDED it — the verdict
     * is that pass's, so a YAML edited since must not rewrite its reason — then the remedy for
     * each way the two can disagree. A pass record from before the comparand was recorded falls
     * back to the YAMLs as they are now, and says so.
     *
     * @param  array<mixed>|null  $compared  the pass record's `record_agents`
     */
    private function mismatch(string $agent, ?string $declared, ?array $compared, ?IdleNudgeSources $sources): string
    {
        $remedy = "set `idle_nudge.seat_agent` to the `agent` value inside it; otherwise point `idle_nudge.seat_record` at the intended seat's record.";
        $then = is_string($compared[$agent] ?? null) ? $compared[$agent] : null;
        if ($sources === null) {
            return $then === null
                ? 'was written for another agent; the last-pass record predates the recorded comparand and the agent YAMLs did not load, so the name it was compared against is not known.'
                : "was written for another agent: its `agent` is not `{$then}`, the name the last pass compared it against. If this file is the intended seat's record, {$remedy}";
        }
        if ($declared === null) {
            return $then === null
                ? 'was written for another agent; the agent is no longer declared, so the name it was compared against is not known.'
                : "was written for another agent: its `agent` is not `{$then}`, the name the last pass compared it against. The agent is no longer declared.";
        }
        $now = $sources->recordAgentOf($agent);
        $source = array_key_exists($agent, $sources->seatAgents)
            ? "the value of this YAML's `idle_nudge.seat_agent`"
            : "this YAML's agent name (no `idle_nudge.seat_agent` is set)";
        $ifIntended = array_key_exists($agent, $sources->seatAgents)
            ? "If this file is the intended seat's record, {$remedy}"
            : "If this file is the intended seat's record — the seat's own agent name differs from the bridge agent name — {$remedy}";

        if ($then === null) {
            return 'was written for another agent (the last-pass record predates the recorded comparand, so the name that pass compared against is not known; '
                ."as declared now it is `{$now}`, {$source}). {$ifIntended}";
        }
        if ($then !== $now) {
            return "was written for another agent: its `agent` is not `{$then}`, the name the last pass compared it against. "
                ."This YAML has changed since: the record must now carry `{$now}`, {$source}, which the next pass judges.";
        }

        return "was written for another agent: its `agent` is not `{$then}`, {$source}. {$ifIntended}";
    }

    /**
     * Every agent claiming the same seat as `$agent` on the last pass, from the comparands that
     * pass recorded — the one pass that wrote this verdict wrote `record_agents` beside it.
     *
     * @param  array<mixed>  $agents
     * @param  array<mixed>|null  $compared  the pass record's `record_agents`
     */
    private function claimedTwice(string $agent, array $agents, ?array $compared): string
    {
        $seat = (string) ($compared[$agent] ?? '');
        $claimants = array_keys(array_filter(
            $agents,
            fn (mixed $code, int|string $other): bool => $code === 'seat_record_seat_claimed_twice' && ($compared[$other] ?? null) === $seat,
            ARRAY_FILTER_USE_BOTH,
        ));
        $names = implode(', ', array_map(fn (int|string $a): string => '`'.$a.'`', $claimants));

        return "was not read on the last pass: {$names} each compare their seat record's `agent` against `{$seat}`, "
            .'and one seat\'s record wakes at most one channel, so none of them is sent it. '
            .'Keep that seat\'s `idle_nudge.seat_record` (and `idle_nudge.seat_agent`) in exactly one of those YAMLs and remove it from the others.';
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
