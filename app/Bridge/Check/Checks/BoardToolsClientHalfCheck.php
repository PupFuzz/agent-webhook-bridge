<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\LedgerRemedy;
use App\Bridge\Check\PerAgentCheck;
use App\Bridge\Check\Silence;
use App\Bridge\ClientUpdate\ClientFleet;
use App\Bridge\ClientUpdate\ClientPackRefused;
use App\Bridge\ClientUpdate\ClientPackStore;
use App\Bridge\ClientUpdate\PublishedClientPack;
use App\Bridge\ClientUpdate\SeatClientLedger;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\ChannelSnapshotManifest;
use App\Bridge\Support\Finding;
use App\Bridge\Support\HumanAge;
use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Support\Severity;
use App\Bridge\Support\UntrustedText;
use App\Bridge\Tools\BoardToolDispatcher;
use App\Bridge\Tools\CallProvenance;
use App\Bridge\Tools\ClientHalfLedger;
use App\Bridge\Tools\ClientVersion;
use App\Bridge\Tools\ServedTools;
use Closure;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Does the CALLING SEAT's half of the board-tools door work? (card#7756 / DL-313)
 *
 * WHAT THIS CLOSES. Every other board-tools leg observes the BRIDGE side — the pinned
 * `authorized_keys` line, the flipped transport default, the writeback token's board
 * window. None of them can see the seat: its keypair, its seeded `known_hosts`, the
 * `BRIDGE_TOOLS_*` entries in its own `.mcp.json`, its deployed channel server. So a seat
 * that was NEVER WIRED client-side and a seat whose pinned line is merely absent printed
 * the same lines — and the two take OPPOSITE remedies. An operator acted on the wrong one
 * and spent a privileged remediation window on it.
 *
 * ⛔ THE BRIDGE MAY NOT SIMPLY GO AND LOOK. Reading `~<ssh_account>/.mcp.json` is the
 * obvious mechanism and is refused: an account may only read its own files. It is the same
 * rule that keeps `channel.server_path` an operator DECLARATION rather than an inference
 * off the agent's MCP config (DL-229), and the same one that stops `bridge:check` executing
 * the seat's channel server (DL-237). So the seat REPORTS BY CALLING — and it already does,
 * without a new tool or a single seat-side change: a successful board-tools call is the
 * report ({@see ClientHalfLedger}). ⚠ What the ledger records is that the DOOR opened for
 * this agent, and it cannot tell a seat's call from one the bridge itself made with that
 * agent's bearer or pinned key; the `ok` arm below says so in its own text.
 *
 * ⭐ TWO SEVERITIES, NOT THREE, AND "NEVER WIRED" IS NOT ONE OF THEM. A seat that can report
 * is BY DEFINITION wired, so "never wired" is unobservable from here — it is the same
 * absence as "wired, and quiet". The leg therefore reports:
 *   - a fresh successful call ⇒ `ok`, and the line claims ONLY what the row carries: a
 *     successful call was recorded for this agent, at that time, over that transport.
 *     ⛔ THE ROW IS EVIDENCE ABOUT THE CALL, NOT ABOUT THE CALLER. `bridge:check
 *     --probe-tools`, `bin/provision-board-tools.py --self-cert` and a hand-run
 *     `bridge:tools-call --agent=X` on this host all reach {@see BoardToolDispatcher}'s
 *     success point and stamp the same row, and the enablement runbook has the operator
 *     run the first of those BEFORE the seat's channel server is even restarted — so a
 *     green line straight after enablement may be the bridge's own call. The message
 *     names those three rather than leaving the reader to infer a seat behind the row.
 *   - no record, or one older than the freshness window ⇒ `unvalidated`. The leg did not
 *     answer its own question ({@see Severity} limb (a)/(c)) and NOTHING here
 *     distinguishes never-wired from merely-idle.
 *
 * ⭐ THE `ok` SEVERITY CARRIES TWO DIFFERENT CLAIMS SINCE card#7836 / DL-316, AND THE
 * DIFFERENCE IS THE WHOLE CARD. DL-313's caveat above was CORRECT and it was also all the
 * leg had: an adversarial review reproduced a green line from a process with no keypair, no
 * `known_hosts`, no `.mcp.json` and no channel server. The ssh door CAN discriminate, so
 * {@see CallProvenance} is recorded at the write site and this leg reports the stronger
 * claim exactly where it is earned:
 *   - `call_provenance = sshd` ⇒ the serving process had the shape of the pinned, pty-less
 *     forced command. ⭐ WHICH TERMS ESTABLISH THAT, WHAT IT RULES OUT, AND THE TWO THINGS IT
 *     DOES NOT are owned by {@see CallProvenance}'s docblock — this one does not restate
 *     them, and the `ok` message below is the RENDERING of that enumeration, so the two
 *     cannot drift apart without a test noticing.
 *   - anything else — `not_sshd`, or NULL for a row written before this column existed —
 *     keeps DL-313's wording UNCHANGED, to the byte. NULL is not "measured false"; it is a
 *     row from a writer that never asked, and an absent measurement may not be spent as
 *     either verdict.
 * ⛔ THE STRONGER LINE STILL DOES NOT NAME THE CALLER, AND SAYS SO ITSELF — a line reading
 * "the seat called" would be false on a host where `--probe-tools-ssh` had just run, and
 * false again for a cron entry that inherited `SSH_CONNECTION`. The remainder is PRINTED,
 * not merely known, because `Severity::Ok` is identical on both arms and the message is the
 * only place the difference can live.
 *
 * ⭐ THE REPORTED LINE ALSO CARRIES THE SEAT'S OWN SNAPSHOT VERSION SINCE card#8974 /
 * DL-364, AND THAT IS THE ONE THING HERE THAT CAN `warn`. Everything else this command
 * knows about the door is the BRIDGE's half; the seat's deployed channel-server version is
 * a fact only the seat can supply, and until it did, a tool absent from a STALE seat copy
 * and a tool absent from this bridge rendered identically — measured: a 0.4.4 seat against
 * a bridge bundling 0.9.12, with the missing tool attributed to the bridge. The line now
 * prints the reported version beside the version it is compared with — the client this bridge
 * PUBLISHES once it publishes one, else the snapshot this checkout bundles (DL-445;
 * `docs/board-tools.md` § How it is wired owns the arms and their remedies):
 *   - reported and OLDER than that version ⇒ `warn`. It is a MEASURED conclusion
 *     about a real install fault, which is what separates it from the two `unvalidated`
 *     arms below — nothing stopped this measurement; it came back stale.
 *   - reported and at or ahead of it ⇒ `ok`, versions printed.
 *   - NOT reported ⇒ `ok`, and the line says a client older than
 *     {@see ClientVersion::FIRST_REPORTING_SNAPSHOT} — or a caller that is not a channel
 *     server at all — sends no version. ⛔ An absent report is NOT a stale seat and must
 *     never be warned as one: it is the shape every pre-DL-364 client produces.
 *   - a call the fleet ledger says is SUPERSEDED — the client updater reported a successful
 *     launch or install after it, by {@see ClientFleet::callSupersededFor()}, the rule
 *     `bridge:client-fleet` uses (DL-475, DL-478) ⇒ the client the seat INSTALLED is what is
 *     compared, by the arms here, and the line says so. That call's version no longer says
 *     which client the seat starts.
 *   - reported but the operand could not be read — this bridge's published client pack
 *     record, or (with nothing published) this checkout's own bundled manifest ⇒ `ok`, and
 *     the line says the comparison was NOT MADE. ⛔ The whole finding deliberately does NOT
 *     become `unvalidated` there: its subject is the SEAT's report, which WAS measured, and
 *     spending a blind read of the BRIDGE's own file as if the seat had gone silent is the
 *     misattribution this card exists to remove, inverted.
 *
 * NEVER `fail`, on every arm: a `fail` would exit non-zero over a seat that is idle by
 * choice, or over a snapshot an operator has decided not to re-deploy yet. The UNREPORTED
 * arms stay `unvalidated` and never `warn` — telling an operator something is wrong when
 * the honest statement is that this run learned nothing is the defect the leg was built
 * against. The MESSAGE carries that bound rather than leaving the severity to imply it —
 * the remedy for an UNREPORTED seat is to ASK THE SEAT, never to re-provision it.
 *
 * ⚑ THE AGE IS ALWAYS PRINTED, INCLUDING ON THE GREEN LINE. The TTL exists only to stop an
 * ancient stamp reading as current; an operator judging "3h ago" for themselves is worth
 * more than a boolean they have to trust, and it is what makes a seat drifting toward
 * silence visible BEFORE it crosses the window.
 */
final class BoardToolsClientHalfCheck implements PerAgentCheck
{
    /**
     * The registry id, as a constant so a reader of this run's results can SELECT this
     * check by id rather than by matching its prose (card#8959) — the same reason
     * {@see SshPinnedLineCheck::ID} is one, and the same bound: selecting by id is what
     * keeps a check later registered in the same slot from silently feeding a consumer
     * that never asked for it.
     */
    public const ID = 'board_tools.client_half';

    /**
     * @param  string  $bundledDir  this checkout's `examples/channel-servers` — the
     *                              reference snapshot a reported client version is compared
     *                              against WHEN THIS BRIDGE PUBLISHES NO PACK (DL-445: once it
     *                              publishes one, the published client is the operand).
     *                              Injected exactly as {@see ChannelSnapshotCheck}
     *                              takes it, rather than resolved from `base_path()` inside
     *                              the check, so a test can drive a KNOWN bundled version
     *                              against a known reported one; reading it here would make
     *                              every version assertion a function of whatever this
     *                              repo's snapshot happens to be on the day it runs.
     */
    public function __construct(private readonly string $bundledDir, ?ClientPackStore $store = null, ?Closure $isApproved = null, ?Closure $supersededFor = null)
    {
        $this->store = $store ?? new ClientPackStore;
        // `(agent, filesJsonSha256) => bool`, throwing when the ledger cannot say — injectable
        // so a test can reach the arm where it cannot, which no database state reaches alone.
        $this->isApproved = $isApproved ?? SeatClientLedger::isApproved(...);
        // {@see ClientFleet::callSupersededFor()}, injectable for the same reason: an unmigrated
        // connection would fail this leg's own read first.
        $this->supersededFor = $supersededFor ?? ClientFleet::callSupersededFor(...);
    }

    private const ITS_COPY = 'A tool the seat does not offer may be missing from ITS copy rather than from this bridge, and reading that as a bridge fault sends the remedy to the wrong side.';

    private readonly Closure $isApproved;

    private readonly Closure $supersededFor;

    private readonly ClientPackStore $store;

    public function id(): string
    {
        return self::ID;
    }

    /**
     * @return iterable<Finding|Silence>
     */
    public function runFor(AgentConfig $config, CheckContext $ctx): iterable
    {
        $bt = $config->boardTools;
        // The slot's loop runs over `$ctx->boardToolsEnabled`, so the caller never asks
        // this about a disabled agent. The guard is here because THIS CHECK's subject is
        // the seat behind an ENABLED block: an agent with no block has no client half, and
        // a declared silence is how that is said (a suppressed block is reported by its own
        // check, and an undeclared silence would read as this leg falling off its end).
        if ($bt === null || ! $bt->enabled) {
            yield Silence::because('this agent has no enabled board_tools block, so there is no client half to report on — a suppressed block is reported by its own check');

            return;
        }

        $name = $config->agentName;
        $ttl = self::ttlSeconds();

        try {
            // ⚑ THE WHOLE ROW IS RESOLVED HERE, INSIDE THE ENVELOPE, AND THE PLACEMENT IS
            // THE WHOLE POINT. Eloquent applies an enum cast LAZILY, on attribute access —
            // NOT on hydration — so a backing value this build cannot interpret throws a
            // `ValueError` at the READ. Read at the arm below, that throw is outside this
            // try and ABORTS `bridge:check`, which is the one thing a diagnostic command
            // may not do (CheckRunner deliberately does not catch). Measured, not reasoned:
            // a row inserted with an unknown value hydrates cleanly and throws on access.
            // The reader touches the cast for exactly that reason, so the throw arrives at
            // THIS call rather than wherever a field is first read.
            $record = ClientHalfLedger::lastSuccess($name);
        } catch (Throwable $e) {
            // Limb (a): the read never completed, so the absence below would be this run's
            // failure rather than the seat's silence. An unmigrated install is the live
            // cause — `bridge:check` must not ABORT on it (CheckRunner deliberately does
            // not catch), and must not report a green or a red it did not measure.
            yield Finding::unvalidated("board_tools: agent {$name}: could NOT read the client-half record, so this run says nothing about the seat's board-tools client half in either direction")
                ->withRemedy(LedgerRemedy::migrate('board_tools_client_calls'))
                ->withDetail(RedactedErrorText::of($e));

            return;
        }

        // ⛔ PLAIN TEXT, NO GLYPHS, AND NOT AS A STYLE PREFERENCE. `laravel/pao` binds its own
        // `OutputStyle` when it detects an AI AGENT running the command (never under
        // `runningUnitTests()`), and its `OutputCleaner` DELETES a fixed set of characters —
        // `⚠ ✔ ✖ → ● ▶` among them — collapses runs of spaces, and rewrites `...` to `..`.
        // A golden fixture is captured under the test path, so it would keep a glyph the
        // agent reading this line never receives: the emphasis would be asserted and absent
        // on exactly the surface that matters most here. Uppercase survives both readers.
        // card#11283: the call named is one the bridge SERVES this agent — a scope-less (CI-only)
        // seat told to call board_my_cards would be refused `not_served` and report nothing.
        $call = ServedTools::make()->reportingCall($bt);
        $remedy = $call === null
            ? 'follow the fix of this agent\'s ci_tools line, then ask the seat to make one call: it is served NO tool now, so it has no call to report with'
            : "ASK THE SEAT to make one board-tools call ({$call}) and re-run bridge:check — do NOT re-provision the seat on the strength of this line";
        $blind = 'THIS IS NOT EVIDENCE THE SEAT IS UNWIRED: the bridge cannot tell a seat that was never wired from one that is simply idle — it may not read the seat\'s own keypair or .mcp.json (an account may only read its own files), so the seat has to tell it, and calling IS the telling';

        if ($record === null) {
            yield Finding::unvalidated("board_tools: agent {$name}: client half UNREPORTED — this install has recorded no successful board-tools call from that seat")
                ->withRemedy($remedy)
                ->withDetail($blind);

            return;
        }

        $age = HumanAge::secondsSince($record->lastSuccessAt);
        if ($age > $ttl) {
            yield Finding::unvalidated("board_tools: agent {$name}: client half UNREPORTED — the seat's last successful board-tools call was ".HumanAge::floored($age).' ago (over '.$record->transport.'), older than the '.HumanAge::floored($ttl).' freshness window, so this run says nothing about whether it still works')
                ->withRemedy($remedy)
                ->withDetail($blind);

            return;
        }

        // ONE clause for BOTH doors, so the two arms cannot drift into
        // reporting the seat's version differently — they differ in what they claim about
        // the CALLER, and nothing about the version depends on that.
        // DL-478: the version compared is the fleet ledger's time-ordered evidence, by the one rule
        // `bridge:client-fleet` uses — a launch or install the updater reported after this call
        // supersedes it. A ledger that will not answer is said beside a warn, never read as either.
        try {
            $superseded = ($this->supersededFor)($name, $record->lastSuccessAt);
            $fleetFault = null;
        } catch (Throwable $e) {
            $superseded = null;
            $fleetFault = RedactedErrorText::of($e);
        }
        $version = $superseded === null
            ? $this->versionClause($record->clientVersion, $name, $bt->clientUpdateApprovalRequired)
            : $this->supersededClause($record->clientVersion, $superseded, $name, $bt->clientUpdateApprovalRequired);

        // ⚑ THE PREDICATE IS THE PROVENANCE ALONE, not provenance-AND-transport. Only
        // `bridge:tools-call` can write `sshd` — the HTTP controller states `NotSshd` as a
        // constant — and that command refuses any agent whose transport is not `ssh`, so
        // `transport === 'ssh'` is already implied and re-asserting it here would be a guard
        // over a state no writer can produce. NULL falls through with `not_sshd`: an
        // unmeasured row is not a measured negative, and neither is proven. `$provenance`
        // was resolved inside the fail-soft envelope above, for the reason stated there.
        [$door, $said] = $record->provenance === CallProvenance::Sshd
            ? [' THROUGH THE SSH DOOR', 'a successful board-tools call for this agent was recorded '.HumanAge::floored($age).' ago, over '.$record->transport.", and the process that served it carried sshd's session environment, had NO CONTROLLING TERMINAL, and carried no SSH_TTY — the shape of the pinned pty-less forced command. THAT RULES OUT what a bare record could not: the `bridge:check --probe-tools` HTTP probe and every other http call, since that door states its provenance as a constant and never measures; EVERY hand-run FROM A TERMINAL — an ssh login shell, a tmux pane, a screen window, this host's own console — because a terminal hand-run keeps its controlling terminal even when stdin is a pipe, and this process had none; a hand-run whose lineage held a pty and still carried SSH_TTY; and anything running with no ssh session environment at all. TWO THINGS IT DOES NOT RULE OUT, so it STILL DOES NOT NAME THE CALLER: ANY OTHER PTY-LESS ssh INVOCATION of this command, `ssh <host> '<command>'` included — `bridge:check --probe-tools-ssh` and `provision-board-tools.py --self-cert` drive exactly that and are INDISTINGUISHABLE from the seat here, so if either has been run since, this line may be that run; and a hand-run from a TERMINAL-LESS context carrying SSH_CONNECTION — a cron entry or a systemd user unit after `systemctl --user import-environment`, an agent tool harness, or a setsid wrapper."]
            : ['', 'a successful board-tools call for this agent was recorded '.HumanAge::floored($age).' ago, over '.$record->transport.". THAT IS THE CALL, NOT THE CALLER: `bridge:check --probe-tools`, `provision-board-tools.py --self-cert` and a hand-run `bridge:tools-call --agent={$name}` on this host stamp the same row, so a recorded call means the door OPENED — not necessarily that the seat opened it."];
        $reported = "board_tools: agent {$name}: client half REPORTED{$door} — ";

        if ($version['remedy'] === null) {
            yield Finding::ok($reported."{$said} {$version['clause']}");

            return;
        }
        yield Finding::warn($reported."but {$version['clause']}, so that seat runs a STALE channel server")
            ->withRemedy($version['remedy'])
            ->withDetail($version['note']
                .($fleetFault === null ? '' : ' Whether a launch or install the client updater reported after this call supersedes it could not be read (the fleet ledger did not answer: '.UntrustedText::forOperator($fleetFault).'), so the call\'s own version was compared; bridge:client-fleet names the seat\'s state.')
                .' The call: '.rtrim($said, '.'));
    }

    /**
     * The version half of a REPORTED line (card#8974 / DL-364): the clause, and for a stale seat the fix and a note.
     *
     * ⛔ A FIX IS RETURNED, AND THE LINE IS A `warn`, ON EXACTLY ONE INPUT — a reported version that COMPARED older
     * than the operand (the published client once one is published, else the bundled
     * snapshot). Every other shape (no report, an operand that could not be read, a current or
     * newer client) is a green line, because none of them measured a stale seat and a `warn`
     * an operator cannot act on is worse than silence.
     *
     * The comparator is {@see ChannelSnapshotManifest::compareVersions()} and NOT PHP's
     * `version_compare()`, for the reason that method's own docblock gives at length: the
     * DECLARED AUTHORITY on whether a deployed snapshot is behind is
     * `bin/provision-board-tools.py`, and `version_compare()` disagrees with it on
     * pre-release and build tags — so this leg would report STALE on a snapshot the
     * provisioner calls current, and re-deploying would never clear the line.
     *
     * @return array{clause: string, remedy: ?string, note: string}
     */
    private function versionClause(?string $reported, string $agent, bool $approvalRequired = false): array
    {
        // ⭐ THE OPERAND IS THE CLIENT THIS BRIDGE PUBLISHES WHEN IT PUBLISHES ONE (card#10568
        // comment 7177, DL-445), and this checkout's bundled snapshot only when it does not. Seats
        // take their client from the published pack now — bootstrapped onto it, then updating at
        // launch — so "behind the bundled copy" is the wrong question once a pack is published:
        // on a dev checkout ahead of its last release it warned forever, with a re-copy remedy
        // that takes a seat OFF the update path. The remedy moves with the operand: bootstrap,
        // never re-copy. With nothing published, both are exactly what they were.
        $bootstrap = 'on the seat, `'.ClientFleet::bootstrapCommand($agent).'`';
        try {
            $published = $this->store->published();
            $publishedFault = null;
        } catch (ClientPackRefused $e) {
            $published = null;
            $publishedFault = RedactedErrorText::of($e);
        }

        if ($reported === null) {
            $toCompare = match (true) {
                $published instanceof PublishedClientPack => "Bootstrap the seat onto the {$published->clientVersion} client this bridge publishes ({$bootstrap}) to get the comparison.",
                // Not the re-copy remedy: the record may well name a pack (review r1).
                $publishedFault !== null => 'This bridge\'s published client pack record cannot be read, so what the seat should run is not established here — board_tools.client_pack_source names the recovery.',
                default => 'Re-deploy the seat\'s channel server to get the comparison.',
            };

            return self::notStale('CLIENT VERSION NOT REPORTED (client < '.ClientVersion::FIRST_REPORTING_SNAPSHOT.') — the reference channel server sends its own snapshot version from '.ClientVersion::FIRST_REPORTING_SNAPSHOT.' onward, so this call came from an older copy, or from a caller that is not a channel server at all (`bridge:check --probe-tools`, `provision-board-tools.py --self-cert`, a hand-run `bridge:tools-call`). THAT IS NOT EVIDENCE THE SEAT IS STALE — nothing was compared. '.$toCompare);
        }

        // ⚑ THE BUNDLED MANIFEST IS THE BRIDGE'S OWN TRACKED FILE, which is why this reads
        // ChannelSnapshotManifest and NOT ChannelSnapshotProbe. The probe's subject is a
        // DEPLOYED directory under another OS user's home, and its public surface is pinned
        // to a single entry point for exactly that reason; this read has nothing to do with
        // that trust boundary and must not widen it.
        //
        // ⛔ THE SEAT'S OPERAND IS CHECKED FIRST, AND IT IS CHECKED AT ALL BECAUSE THE
        // COMPARATOR COERCES RATHER THAN REFUSING. `ChannelSnapshotManifest::versionTuple()`
        // takes each dot-separated chunk's LEADING DIGITS and yields 0 where there are none
        // — deliberately, because it mirrors the declared authority — so a reported `v1.0.0`
        // becomes [0,0,0] and compares OLDER than every real snapshot. The leg would then
        // print "v1.0.0 IS OLDER THAN 0.9.15" and instruct a re-deploy: a DOWNGRADE
        // instruction, derived from a fabricated zero, on the most actionable line this leg
        // prints. A leading non-digit means the string is not in the comparator's grammar at
        // all, so there is no comparable operand and this is `Severity` limb (c) — the same
        // state the bundled-manifest arm below reports, which is why it routes to the same
        // sentence rather than a second one.
        //
        // ⚠ THE PREDICATE IS THE FIRST CHUNK, and the remainder is disclosed rather than
        // chased: `0.beta.1` still compares (to [0,0,1]) and can still warn. That is not the
        // same defect — its first chunk IS a number, the authority reads it identically, and
        // `bin/provision-board-tools.py` would itself replace that snapshot — so the warn
        // agrees with the tool that acts on it and CLEARS when the operator follows it. A
        // leading non-digit is the case where the whole tuple is a fabrication.
        if (preg_match('/^[0-9]/', $reported) !== 1) {
            return self::notStale(self::notCompared($reported, "`{$reported}` does not begin with a digit, so it is not a version the staleness comparator can order — that comparator matches `bin/provision-board-tools.py`, the tool that actually decides whether a deployed snapshot is replaced, and it reads each dot-separated chunk's leading digits. Comparing it would rank a fabricated 0 rather than the seat's version. Ask that seat what it is running"));
        }

        if ($publishedFault !== null) {
            // Not compared against the BUNDLED copy instead: that is the stale question this
            // leg stopped asking once a pack is published, and a record that will not read does
            // not establish that none is published. board_tools.client_pack_source names it.
            return self::notStale(self::notCompared($reported, 'this bridge\'s published client pack record cannot be read ('.UntrustedText::forOperator($publishedFault).'), so the client its seats take could not be established; board_tools.client_pack_source names the recovery'));
        }

        if ($published instanceof PublishedClientPack) {
            if (ChannelSnapshotManifest::compareVersions($reported, $published->clientVersion) < 0) {
                $older = "CLIENT VERSION {$reported} IS OLDER THAN THE {$published->clientVersion} THIS BRIDGE PUBLISHES";
                $onACopy = "for a seat still on a copied snapshot, bootstrap it first ({$bootstrap}, from a bridge checkout at this bridge's release tag)";
                // An agent that requires approval is offered nothing until the published content is
                // approved for it (DL-433), so neither a restart nor a bootstrap can clear this until
                // then (review r2). A ledger that will not answer is said, never read as either.
                if ($approvalRequired) {
                    try {
                        $approved = ($this->isApproved)($agent, $published->filesJsonSha256);
                    } catch (Throwable) {
                        $approved = null;
                    }
                    if ($approved !== true) {
                        return [
                            'clause' => $older,
                            'remedy' => ($approved === null ? 'read the seat\'s state in `php artisan bridge:client-fleet`; if the client is not approved, ' : '')
                                ."a person decides whether that seat may run release {$published->bridgeRelease}, and if so approves it: `php artisan bridge:client-approve {$agent} {$published->bridgeRelease} --reason=\"…\"`; then restart its session until it runs that release; {$onACopy}",
                            'note' => self::ITS_COPY.' This agent requires approval, and '.($approved === null
                                ? "whether release {$published->bridgeRelease}'s client is approved for it could not be read (the fleet ledger did not answer); a seat is offered nothing until then."
                                : "release {$published->bridgeRelease}'s client is not approved for it, so the bridge offers it nothing. Once it is, a session of that seat stages it in the background and the launch after installs it."),
                        ];
                    }
                }

                return [
                    'clause' => $older,
                    'remedy' => "RESTART that session once `php artisan bridge:client-fleet` shows the seat as `restart owed`; {$onACopy}",
                    'note' => self::ITS_COPY.' A seat on its client root stages the published release in the background of a session and installs it at the launch after (DL-476); bridge:client-fleet also shows an update that failed. The version is read when the channel server starts, so nothing changes what this line reports until the restart.',
                ];
            }

            return self::notStale("Client version {$reported} is at or ahead of the {$published->clientVersion} this bridge publishes.");
        }

        $bundled = ChannelSnapshotManifest::readManifest($this->bundledDir.'/package.json');
        if ($bundled['status'] !== 'ok' || $bundled['version'] === '') {
            $why = $bundled['status'] !== 'ok'
                ? ChannelSnapshotManifest::manifestReason($bundled['status'])
                : 'declares no version';

            return self::notStale(self::notCompared($reported, "this checkout's {$this->bundledDir}/package.json {$why}, so there was no bundled version to compare it against. That file is tracked in this checkout: restore or repair it, and check that this process can read it"));
        }

        if (ChannelSnapshotManifest::compareVersions($reported, $bundled['version']) < 0) {
            return [
                'clause' => "CLIENT VERSION {$reported} IS OLDER THAN THE {$bundled['version']} THIS BRIDGE BUNDLES",
                'remedy' => "for a seat that runs a copied snapshot: copy this checkout's {$this->bundledDir} over the seat's deployed directory, run `npm ci` in it, and RESTART that session. A seat that runs from a client root must not be copied over: publish this release's client pack (`php artisan bridge:client-pack:install`), and it updates itself",
                'note' => self::ITS_COPY.' The version is read when the channel server starts, so a new copy on its own does not change what this line reports.',
            ];
        }

        return self::notStale("Client version {$reported} is at or ahead of the {$bundled['version']} this bridge bundles.");
    }

    /**
     * The version half of a green line for a call the fleet ledger says is SUPERSEDED (DL-478): the
     * client the seat installed after it is what is compared, through {@see self::versionClause()}.
     *
     * @param  array{what: string, at: Carbon, installed_release: string, installed_client_version: ?string}  $superseded
     * @return array{clause: string, remedy: ?string, note: string}
     */
    private function supersededClause(?string $reported, array $superseded, string $agent, bool $approvalRequired): array
    {
        $lead = 'That call came from '.($reported !== null ? "client {$reported}" : 'a client that reports no version').", but the client updater reported {$superseded['what']} after it (".HumanAge::floored((int) $superseded['at']->diffInSeconds(now(), true))." ago), so that call no longer says which client the seat starts: it installed release {$superseded['installed_release']}";
        $installed = $superseded['installed_client_version'];
        if ($installed === null) {
            return self::notStale($lead.', and its install line names no client version, so nothing was compared.');
        }
        $version = $this->versionClause($installed, $agent, $approvalRequired);
        $lead .= " (client {$installed}), and that client is what is compared. ";

        return $version['remedy'] === null
            ? self::notStale($lead.$version['clause'])
            : ['note' => $lead.$version['note']] + $version;
    }

    /**
     * @return array{clause: string, remedy: null, note: string}
     */
    private static function notStale(string $clause): array
    {
        return ['clause' => $clause, 'remedy' => null, 'note' => ''];
    }

    /**
     * The ONE sentence for "a version was reported and no comparison was made", with the
     * cause named — two callers, one for each operand that can be missing (the SEAT's, when
     * it is outside the comparator's grammar; the BRIDGE's, when its own manifest will not
     * read).
     *
     * ⛔ ONE SENTENCE AND NOT TWO, because the two causes take different remedies but make
     * the SAME claim — that the seat reported, and that this run did not rank it. Two
     * separately-worded arms for one claim is how the pair drift into saying different
     * things about the finding they both belong to, and the reader has to work out whether
     * the difference is meaningful.
     */
    private static function notCompared(string $reported, string $cause): string
    {
        return "The seat reports client version {$reported}, NOT COMPARED — {$cause}. The seat's own report above is unaffected.";
    }

    /**
     * How old a stamp may be and still read as current, in seconds.
     *
     * A non-positive value would make every stamp stale the instant it was written — an
     * operator's typo turning a green fleet plain — so it falls back to the shipped
     * default rather than being obeyed. That is not a silent correction of a meaningful
     * setting: there is no legitimate zero-second freshness window.
     */
    private static function ttlSeconds(): int
    {
        $configured = (int) config('bridge.board_tools.client_half_ttl');

        return $configured > 0 ? $configured : 7 * 86400;
    }
}
