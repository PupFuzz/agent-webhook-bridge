<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\Check;
use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Silence;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\AgentKanbanUsers;
use App\Bridge\Support\CoordConfigFile;
use App\Bridge\Support\Finding;
use App\Bridge\Support\KanbanInstanceKey;
use App\Bridge\Support\ProcessIdentity;
use App\Bridge\Support\RosterKanbanUser;
use App\Bridge\Tools\ServedToolsRule;

/**
 * The coord roster as the bridge's RUNTIME source of each agent's kanban user id (card#11172 /
 * DL-450): can it be read at `BRIDGE_COORD_CONFIG_PATH`, does every board-tools agent's seat
 * resolve to an id on this kanban host, and what should the operator do with a retired
 * `identity.kanban_user_id` still in a YAML.
 *
 * ⭐ IT READS WHAT THE RUNTIME READS, THROUGH THE SAME PRIMITIVES. {@see CoordConfigFile::configured}
 * — the setting alone, never the ambient `$COORD_CONFIG` the writeback compares fall back to — and
 * {@see AgentKanbanUsers}, the one resolution the take, the correction and event attribution all
 * use. A leg that found the roster another way would pass an install whose receiver reads nothing.
 *
 * THE SETTING IS REQUIRED ("default on, require setup") wherever a kanban id is read at runtime —
 * an agent subscribed to kanban events, or with board tools; an install with neither is not asked
 * for it. Unset or relative FAILS with the `.env` line to add; a file that is absent, not a
 * regular file (a symlink, a directory, a FIFO, past the read bound) or not a JSON object FAILS,
 * because every reader gets the same answer; so does a kanban API base naming no host, which
 * leaves the ids unkeyable.
 * ⚠ Only a PERMISSION refusal (or a path this process could not resolve) is UNVALIDATED, never a
 * pass and never a fail: readability is relative to the OS user, and the receiver reads the file
 * as its PHP-FPM pool user, which a CLI run is not. For the same reason a READABLE roster's first
 * line names the OS user that read it and says what it did not measure — the pool user — and how
 * to measure that (run this command as the pool user). What even that does not reproduce — an
 * `open_basedir` in the pool's php.ini, a service-unit sandbox — is named in
 * `docs/config-schema.md`, not re-measured here.
 *
 * PER AGENT. The seat is `identity.coord_seat`, else the agent name; the host is
 * {@see KanbanInstanceKey} of the kanban API base; the lookup is {@see RosterKanbanUser}.
 *  - A board-tools agent FAILS when every take of it refuses: its seat absent or with no id, its
 *    id the roster gives another seat this install serves, or another board-tools agent here on
 *    the same seat — each naming the take's refusal code.
 *  - Any other agent: an id is reported; a seat present with no id WARNS (its events are not
 *    attributed to it and its own writes are not suppressed as its echoes); a declared
 *    `coord_seat` the roster lacks WARNS; an agent subscribed to kanban events that is no seat at
 *    all WARNS, naming the three ways to give it a kanban user. Silent only for a non-seat that
 *    subscribes to nothing kanban.
 *  - `identity.peer_kanban_user_id` — the attribution-only id of an agent that is NOT a seat of
 *    this roster (a cross-install peer) — FAILS where it could carry a seat's id: on an agent
 *    whose name or coord_seat IS a seat, beside any `coord_seat` at all, or when it equals ANY
 *    roster seat's id on this host ({@see RosterKanbanUser::seatIds}). Otherwise it is reported
 *    in an `ok` line. The runtime uses it only in that last case ({@see AgentKanbanUsers::peerOf}).
 *
 * THE MIGRATION, for an agent whose YAML still carries `identity.kanban_user_id`, which nothing
 * reads any more: equal to the id the bridge now uses (the roster's, or a non-seat's peer id)
 * WARNS "remove it"; different FAILS, naming the id the bridge acts as; no id at all FAILS — that
 * agent lost its kanban user on upgrade — and says why the roster gives none and where to put it:
 * the roster for a seat, the peer field for an agent that is no seat and has no board tools, and
 * neither when the roster already gives the id to a seat. That last FAIL stands in for the PER
 * AGENT line on the missing id. Absent says nothing.
 *
 * It runs in the roster slot, after the per-agent loop, because it compares agents with each
 * other (two agents resolving to one seat) as well as with the roster.
 */
final class AgentKanbanUserRosterCheck implements Check
{
    /** What every take and every kanban delivery meets while no kanban user id can be read. */
    private const NO_IDS = 'board_take_card refuses every call and a kanban delivery that needs attribution answers 5xx';

    private const NOT_ATTRIBUTED = 'kanban events are not attributed to it, and its own kanban writes are not suppressed as its echoes';

    /** The step a changed `.env` needs where the config is cached. */
    private const RELOAD = ', then run `php artisan config:cache` if this install caches its config';

    private const DEPLOYED_COPY = ' (where this install reads a deployed copy, deploy the corrected file again)';

    private const ROSTER_FILE = 'The roster is the coordination project\'s coordination.config.json: where this install reads a deployed copy, change the project\'s file and deploy it again.';

    public function id(): string
    {
        return 'agent.kanban_user_roster';
    }

    /**
     * @return iterable<Finding|Silence>
     */
    public function run(CheckContext $ctx): iterable
    {
        if (array_filter($ctx->configs, self::needsKanbanUserIds(...)) === []) {
            yield Silence::because('no agent subscribes to kanban events or has board_tools enabled, so nothing on this install reads a kanban user id from the coord roster');

            return;
        }

        $file = CoordConfigFile::configured();
        if ($file->fault === CoordConfigFile::UNSET || $file->fault === CoordConfigFile::NOT_ABSOLUTE) {
            yield Finding::fail('agent roster: '.$file->faultClause().', so '.self::NO_IDS)
                ->withRemedy('add '.CoordConfigFile::SETTING.'=<absolute path to coordination.config.json> to this install\'s .env (the file itself, not a symlink to it), make sure the receiver\'s PHP-FPM pool user can read the file, then run `php artisan config:cache` if this install caches its config')
                ->withDetail('the bridge reads every agent\'s kanban user id from the coord roster at runtime (DL-450)');

            return;
        }
        if (in_array($file->fault, [CoordConfigFile::MALFORMED, CoordConfigFile::NOT_A_FILE, CoordConfigFile::ABSENT], true)) {
            // The same answer for every reader, the receiver's pool user included — a measured
            // fault, not a uid-relative one.
            yield Finding::fail('agent roster: '.$file->faultClause().', so '.self::NO_IDS)
                ->withRemedy(match ($file->fault) {
                    CoordConfigFile::MALFORMED => 'correct the JSON of that file in the coordination project'.self::DEPLOYED_COPY,
                    CoordConfigFile::NOT_A_FILE => 'set '.CoordConfigFile::SETTING.' in this install\'s .env to the coordination.config.json file itself'.self::RELOAD,
                    default => 'set '.CoordConfigFile::SETTING.' in this install\'s .env to where coordination.config.json is'.self::RELOAD.'; if the path is right, put the file back',
                })
                ->withDetail('every reader of it, the receiver included, gets the same answer');

            return;
        }
        if ($file->fault === CoordConfigFile::UNREADABLE) {
            yield Finding::unvalidated('agent roster: CANNOT VERIFY the kanban user ids the bridge reads at runtime: '.$file->faultClause())
                ->withRemedy('run `sudo -u <pool user> php artisan bridge:check` to measure the receiver\'s PHP-FPM pool user; if that user is refused too, give it read access to the file and traversal of the directories above it')
                ->withDetail('this run\'s OS user is '.$this->whoAmI().'. The receiver reads the file as its PHP-FPM pool user, which may read it fine; if it may not, '.self::NO_IDS);

            return;
        }

        yield Finding::ok("agent roster: the coord roster at {$file->shownPath()} is readable by this run's OS user ".$this->whoAmI().'. ⚠ The receiver reads it as its PHP-FPM pool user, which this run does not measure: run sudo -u <pool user> php artisan bridge:check to measure that user (a pool user that cannot read it refuses every take as install_fault.coord_config_unreadable and answers 5xx to kanban deliveries).');

        $users = AgentKanbanUsers::of($ctx->configs, $file);
        if (! $users->readable()) {
            yield Finding::fail('agent roster: '.$users->faultClause().', so '.self::NO_IDS)
                ->withRemedy('set BRIDGE_KANBAN_API_BASE_URL in this install\'s .env to the kanban API base URL, scheme and host included'.self::RELOAD);

            return;
        }

        // card#11283: the takers are the agents SERVED `board_take_card` — the one derivation
        // `SeatKanbanUser` reads at call time, so this check and the refusal it predicts agree.
        $takersBySeat = ServedToolsRule::takersBySeat($ctx->configs);

        yield from $this->sharedSeats($ctx->configs, $users, $takersBySeat);

        foreach ($ctx->configs as $agent) {
            yield from $this->agent($agent, $users, $takersBySeat);
        }
    }

    /**
     * The agents a kanban user id is READ for at runtime: one subscribed to a kanban-shaped
     * provider (attribution and self echo-suppression run on every such event — the same
     * non-github split `AgentRegistry::actorFromEvent` draws) or served the board tools (the
     * take and the correction; a scope-less `board_tools` block is served neither — card#11283). An install with neither never reads the roster, so this leg asks
     * it for nothing.
     */
    private static function needsKanbanUserIds(AgentConfig $agent): bool
    {
        return ServedToolsRule::takesCards($agent) || self::subscribesToKanban($agent);
    }

    /**
     * @param  array<string, list<string>>  $takersBySeat  seat → the board-tools agents on it
     * @return iterable<Finding>
     */
    private function agent(AgentConfig $agent, AgentKanbanUsers $users, array $takersBySeat): iterable
    {
        $name = $agent->agentName;
        $seat = (string) $users->seatOf($name);
        $host = $users->host;
        $verdict = $users->verdictFor($name);

        if (($wrongPeer = $this->peerProblem($agent, $users, $verdict, $seat)) !== null) {
            yield $wrongPeer;
        }

        $retired = $agent->identity->retiredKanbanUserId;
        if ($retired !== null && $verdict->userId === null && $users->peerOf($name) === null) {
            yield $this->retiredIdWithNoReplacement($agent, $users, $verdict, $retired, $seat);

            return;
        }

        $line = match (true) {
            $verdict->userId !== null => $this->seatWithAnId($agent, $users, $verdict->userId, $seat, $takersBySeat),
            ServedToolsRule::takesCards($agent) => $this->takerWithNoId($agent, $verdict, $seat, $host),
            $verdict->why === RosterKanbanUser::ABSENT => $this->nonSeat($agent, $users, $seat),
            default => Finding::warn("agent {$name}: its coord roster seat '{$seat}' carries no kanban user id for this kanban instance ('{$host}'), so ".self::NOT_ATTRIBUTED)
                ->withRemedy(self::giveTheSeatAnId($verdict, $host))
                ->withDetail(self::missingClause($verdict, $host).'. '.self::whoWritesIt()),
        };
        if ($line !== null) {
            yield $line;
        }

        yield from $this->migration($agent, $users, $verdict, $seat, $host);
    }

    /** The one fault of an `identity.peer_kanban_user_id` the runtime will not use, or null. */
    private function peerProblem(AgentConfig $agent, AgentKanbanUsers $users, RosterKanbanUser $verdict, string $seat): ?Finding
    {
        $name = $agent->agentName;
        $host = $users->host;
        $peer = $agent->identity->peerKanbanUserId;
        if ($peer === null) {
            return null;
        }

        if ($verdict->why !== RosterKanbanUser::ABSENT) {
            $through = $agent->identity->coordSeat !== null ? ' (its identity.coord_seat)' : '';
            $orElse = $this->couldBePeer($agent, $users, $peer) ? '; or, if this agent is a peer whose seat another roster owns, remove identity.coord_seat instead' : '';

            return Finding::fail("agent {$name}: declares identity.peer_kanban_user_id {$peer}, but it IS coord roster seat '{$seat}'{$through}, and a seat's kanban user id is the roster's alone")
                ->withRemedy("remove identity.peer_kanban_user_id from {$name}.yml{$orElse}")
                ->withDetail('the field is only for an agent that is no seat of this roster; here it would be a second copy of the id (DL-450). The peer id is not used meanwhile.');
        }
        if ($agent->identity->coordSeat !== null) {
            return Finding::fail("agent {$name}: declares both identity.coord_seat and identity.peer_kanban_user_id, which exclude each other, so the peer id is not used")
                ->withRemedy("keep one of the two in {$name}.yml: coord_seat for a seat of this roster, peer_kanban_user_id for a peer whose seat another roster owns")
                ->withDetail("a coord_seat is a claim that the agent IS a seat of this roster, whose id is the roster's alone; the peer field is only for an agent that is NOT (DL-450)");
        }
        if (($sameId = $users->rosterSeatsWithId($peer)) !== []) {
            return Finding::fail("agent {$name}: identity.peer_kanban_user_id {$peer} is the kanban user the coord roster gives seat ".self::quoted($sameId)." on '{$host}', so the peer id is not used")
                ->withRemedy("if this agent IS that seat, set identity.coord_seat to it in {$name}.yml and remove identity.peer_kanban_user_id; otherwise correct the peer id")
                ->withDetail("carried under another agent's name the id would collide with that seat and take its attribution away (DL-450)");
        }

        return null;
    }

    /**
     * An agent whose seat has an id: reported, or a FAIL where the takes from it refuse.
     *
     * @param  array<string, list<string>>  $takersBySeat
     */
    private function seatWithAnId(AgentConfig $agent, AgentKanbanUsers $users, int $userId, string $seat, array $takersBySeat): Finding
    {
        $name = $agent->agentName;
        $host = $users->host;
        $takes = ServedToolsRule::takesCards($agent);

        $otherSeats = $takes ? $users->otherSeatsWithId($userId, $seat) : [];
        if ($otherSeats !== []) {
            return Finding::fail("agent {$name}: board_take_card refuses every call from it (install_fault.shared_kanban_user): the coord roster gives its seat '{$seat}''s kanban user {$userId} to ".(count($otherSeats) === 1 ? 'seat ' : 'seats ').self::quoted($otherSeats).' as well')
                ->withRemedy('give each seat its own kanban user, and write each id into that seat\'s roster entry')
                ->withDetail('this install serves the other seat too, so the id does not say which seat holds a card. '.self::ROSTER_FILE);
        }
        if ($takes && count($takersBySeat[$seat] ?? []) > 1) {
            return Finding::fail("agent {$name}: board_take_card refuses every call from it (install_fault.shared_kanban_user): ".implode(', ', array_values(array_diff($takersBySeat[$seat], [$name])))." has board_tools on the same coord roster seat '{$seat}' too")
                ->withRemedy('if one of them has a copied identity.coord_seat, correct it there; otherwise give each its own seat with its own kanban user, or set `enabled: false` in the board_tools block of all but one (that agent then has no board or CI tool)')
                ->withDetail("the seat's kanban user {$userId} does not say which of these agents holds a card");
        }

        return Finding::ok("agent {$name}: kanban user {$userId} (seat '{$seat}' on '{$host}' in the coord roster)");
    }

    private function takerWithNoId(AgentConfig $agent, RosterKanbanUser $verdict, string $seat, string $host): Finding
    {
        $name = $agent->agentName;

        if ($verdict->why === RosterKanbanUser::ABSENT) {
            $peerNote = $agent->identity->peerKanbanUserId !== null ? 'identity.peer_kanban_user_id is attribution only and never take authority. ' : '';

            return Finding::fail("agent {$name}: board_take_card refuses every call from it (install_fault.roster_seat_absent): the coord roster has no seat named '{$seat}'")
                ->withRemedy("set identity.coord_seat in {$name}.yml to the name of this agent's roster seat, or add the seat to the roster with its kanban user id")
                ->withDetail('the seat is identity.coord_seat, else the agent name. '.$peerNote.self::ROSTER_FILE);
        }

        return Finding::fail("agent {$name}: board_take_card refuses every call from it (install_fault.no_kanban_user): its coord roster seat '{$seat}' carries no kanban user id for this kanban instance ('{$host}')")
            ->withRemedy(self::giveTheSeatAnId($verdict, $host))
            ->withDetail(self::missingClause($verdict, $host).'. '.self::whoWritesIt());
    }

    /** An agent that is no seat of the roster and takes no cards. Null when it reads no kanban id. */
    private function nonSeat(AgentConfig $agent, AgentKanbanUsers $users, string $seat): ?Finding
    {
        $name = $agent->agentName;

        // The coord_seat-absent WARN first and whatever the peer field says: a mistyped
        // coord_seat must not be hidden by a peer id beside it.
        if ($agent->identity->coordSeat !== null) {
            return Finding::warn("agent {$name}: declares identity.coord_seat '{$seat}', but the coord roster has no seat named '{$seat}', so ".self::NOT_ATTRIBUTED)
                ->withRemedy("correct identity.coord_seat in {$name}.yml, or add the seat to the roster with its kanban user id")
                ->withDetail(self::ROSTER_FILE);
        }
        if (($usable = $users->peerOf($name)) !== null) {
            return Finding::ok("agent {$name}: attribution-only kanban user {$usable} (identity.peer_kanban_user_id — no seat of this coord roster, and no seat's id in it; never take, start or correction authority)");
        }
        if ($agent->identity->peerKanbanUserId === null && self::subscribesToKanban($agent)) {
            return Finding::warn("agent {$name}: subscribes to kanban events but is no seat of the coord roster, so ".self::NOT_ATTRIBUTED)
                ->withRemedy("if it is a seat, set identity.coord_seat in {$name}.yml to the seat's name, or add the seat to the roster; if its seat belongs to ANOTHER roster, set identity.peer_kanban_user_id to its own kanban user id")
                ->withDetail("the roster has no seat named '{$name}', and the agent declares no identity.coord_seat. ".self::ROSTER_FILE);
        }

        return null;
    }

    /**
     * The one finding for an agent whose only kanban user id is the retired key. It replaces the
     * per-agent line on the missing id: both have the same fix, so it names why the roster gives
     * no id and, for a board-tools agent, the take's refusal code. A FAIL whatever that line's
     * severity would be.
     */
    private function retiredIdWithNoReplacement(AgentConfig $agent, AgentKanbanUsers $users, RosterKanbanUser $verdict, int $retired, string $seat): Finding
    {
        $name = $agent->agentName;
        $host = $users->host;
        $takes = ServedToolsRule::takesCards($agent);
        $entry = "\"{$host}\": {$retired} in seat '{$seat}''s kanban_user_id";

        [$cause, $fix, $refusal] = match (true) {
            $verdict->why !== RosterKanbanUser::ABSENT => [
                "its coord roster seat '{$seat}' carries no kanban user id for this kanban instance ('{$host}'): ".self::missingClause($verdict, $host),
                "if {$retired} is that seat's kanban user, write it into the roster ({$entry}); if this agent is not that seat, set identity.coord_seat to the seat it is.",
                'no_kanban_user',
            ],
            $agent->identity->coordSeat !== null => [
                "this agent declares identity.coord_seat '{$seat}', but the coord roster has no seat named '{$seat}'",
                "correct identity.coord_seat, or add the seat to the roster with its id ({$entry}, if {$retired} is that seat's kanban user).",
                'roster_seat_absent',
            ],
            default => [
                "this agent is no seat of the coord roster (no seat named '{$name}', and no identity.coord_seat)",
                ($takes ? 'to serve board_tools it must be a seat of this roster:' : "if it is a peer whose seat ANOTHER roster owns, move the id to identity.peer_kanban_user_id: {$retired}; if it IS a seat of this roster,").' set identity.coord_seat to that seat (or add the seat to the roster) and give the seat its id in the roster.',
                'roster_seat_absent',
            ],
        };

        if (($sameId = $users->rosterSeatsWithId($retired)) !== []) {
            $served = $users->otherSeatsWithId($retired, $seat);
            $fix = "kanban user {$retired} is the one the coord roster gives seat ".($served === []
                ? self::quoted($sameId).'. If this agent is that seat, set identity.coord_seat to it. Otherwise this agent needs its own kanban user:'
                : self::quoted($served).', which another agent of this install serves, so this agent needs its own kanban user:')
                .' give its seat that user\'s id in the roster (add the seat if the roster has none), and set identity.coord_seat to that seat'
                .(! $takes && $agent->identity->coordSeat === null && $verdict->why === RosterKanbanUser::ABSENT ? '; or, if its seat is in ANOTHER roster, set identity.peer_kanban_user_id to its own id.' : '.');
        }

        return Finding::fail("agent {$name}: identity.kanban_user_id {$retired} is no longer read (DL-450) and the coord roster gives no id in its place, so this agent has NO kanban user".($takes ? " and board_take_card refuses every call from it (install_fault.{$refusal})" : ''))
            ->withRemedy("{$fix} Then remove identity.kanban_user_id from {$name}.yml")
            ->withDetail("{$cause}. Without a kanban user, ".self::NOT_ATTRIBUTED.'. '.self::ROSTER_FILE);
    }

    /** Whether $peer would stand as the agent's peer id, with no other FAIL, once its coord_seat is removed. */
    private function couldBePeer(AgentConfig $agent, AgentKanbanUsers $users, int $peer): bool
    {
        return $agent->identity->coordSeat !== null
            && ! ServedToolsRule::takesCards($agent)
            && RosterKanbanUser::lookUp($users->file->config(), $agent->agentName, $users->host)->why === RosterKanbanUser::ABSENT
            && $users->rosterSeatsWithId($peer) === [];
    }

    /**
     * The retired `identity.kanban_user_id` beside the id the bridge now uses.
     *
     * @return iterable<Finding>
     */
    private function migration(AgentConfig $agent, AgentKanbanUsers $users, RosterKanbanUser $verdict, string $seat, string $host): iterable
    {
        $retired = $agent->identity->retiredKanbanUserId;
        if ($retired === null) {
            return;
        }
        $name = $agent->agentName;
        $used = $verdict->userId ?? $users->peerOf($name);
        $where = $verdict->userId !== null ? "seat '{$seat}'s id in the coord roster" : 'its identity.peer_kanban_user_id';

        if ($used === $retired) {
            yield Finding::warn("agent {$name}: identity.kanban_user_id {$retired} is no longer read: the bridge reads {$where}, which is the same {$retired} (DL-450)")
                ->withRemedy("remove identity.kanban_user_id from {$name}.yml; nothing changes when you do");
        } else {
            yield Finding::fail("agent {$name}: identity.kanban_user_id is {$retired}, but the bridge reads {$where} (DL-450), which is {$used} on '{$host}', so the bridge acts as kanban user {$used}")
                ->withRemedy("if {$used} is not this agent's kanban user, correct {$where}; then remove identity.kanban_user_id from {$name}.yml, which nothing reads");
        }
    }

    /**
     * One seat has one kanban user, so two agents resolving to a seat with an id are two agents on
     * one kanban user: `AgentRegistry` attributes that user's events to NEITHER by name (its raw-id
     * self echo-suppression still holds for both) — a WARN, named here so the collision line is not
     * the first sign of it. Where two of them have board tools the takes refuse, which the
     * per-agent line FAILS on; this line is then not repeated.
     *
     * @param  list<AgentConfig>  $configs
     * @param  array<string, list<string>>  $takersBySeat
     * @return iterable<Finding>
     */
    private function sharedSeats(array $configs, AgentKanbanUsers $users, array $takersBySeat): iterable
    {
        $bySeat = [];
        foreach ($configs as $agent) {
            if ($users->verdictFor($agent->agentName)->userId !== null) {
                $bySeat[(string) $users->seatOf($agent->agentName)][] = $agent->agentName;
            }
        }
        ksort($bySeat);
        foreach ($bySeat as $seat => $agents) {
            if (count($agents) > 1 && count($takersBySeat[$seat] ?? []) < 2) {
                sort($agents);
                $id = $users->verdictFor($agents[0])->userId;
                yield Finding::warn('agent roster: agents '.implode(', ', $agents)." all resolve to coord roster seat '{$seat}' (kanban user {$id}), so kanban events from that user are attributed to none of them by name")
                    ->withRemedy('keep one bridge agent per seat: correct or remove the identity.coord_seat of each other agent, or give each its own seat with its own kanban user')
                    ->withDetail('a seat has ONE kanban user. A name-based treat_as_echo or treat_as_signal that names any of these agents does not match those events.');
            }
        }
    }

    /** @param  list<string>  $seats */
    private static function quoted(array $seats): string
    {
        return implode(', ', array_map(static fn (string $s): string => "'{$s}'", $seats));
    }

    private static function subscribesToKanban(AgentConfig $agent): bool
    {
        foreach ($agent->subscriptions as $subscription) {
            if ($subscription->provider !== 'github') {
                return true;
            }
        }

        return false;
    }

    /**
     * The OS user this run reads files as. By uid, not name: the uid is what the golden harness
     * normalizes, and `id <pool user>` maps it for an operator comparing the two.
     */
    private function whoAmI(): string
    {
        $uid = app(ProcessIdentity::class)->euid();

        return $uid === null ? 'an OS user this run could not identify (no posix extension)' : "(uid {$uid})";
    }

    /** Why the seat's entry gives no id. */
    private static function missingClause(RosterKanbanUser $roster, string $host): string
    {
        return match ($roster->why) {
            RosterKanbanUser::NO_FIELD => 'the entry has no `kanban_user_id` object (roster verdict `nofield`)',
            RosterKanbanUser::NO_HOST => "its `kanban_user_id` has no entry for '{$host}', the host of BRIDGE_KANBAN_API_BASE_URL (roster verdict `nohost`)",
            default => "its `kanban_user_id[\"{$host}\"]` is ".json_encode($roster->found).', not a positive integer kanban user id (roster verdict `bad`); nothing is coerced',
        };
    }

    private static function giveTheSeatAnId(RosterKanbanUser $roster, string $host): string
    {
        $entry = "\"{$host}\": <kanban user id>";

        return match ($roster->why) {
            RosterKanbanUser::NO_FIELD => "write \"kanban_user_id\": { {$entry} } into the seat's roster entry",
            RosterKanbanUser::NO_HOST => "add {$entry} to the `kanban_user_id` of the seat's roster entry",
            default => "correct it to {$entry} in the seat's roster entry, the id a bare JSON integer",
        }.', with the id of the kanban account that is this seat\'s own';
    }

    private static function whoWritesIt(): string
    {
        return 'The id is never guessed or defaulted. The coord framework\'s install/upgrade writes it for pm and solo seats only, once the seat has its own kanban account (kanban card#10867); any other seat\'s roster id is set by hand. '.self::ROSTER_FILE;
    }
}
