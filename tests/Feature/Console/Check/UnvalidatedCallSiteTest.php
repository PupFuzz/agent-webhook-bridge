<?php

namespace Tests\Feature\Console\Check;

use App\Bridge\Support\Finding;
use App\Bridge\Support\Severity;
use ReflectionClass;
use Tests\Support\SourceScan;
use Tests\TestCase;

/**
 * A TRIPWIRE ON THE `unvalidated` CALL-SITE SET (DL-251 / card#5291), and deliberately
 * nothing more.
 *
 * WHAT IT DOES: pins the exact set of places in `app/` that CONSTRUCT a finding at
 * `Severity::Unvalidated`. Adding one, removing one, or moving one to another file reds
 * this test, so the `warn` ↔ `unvalidated` boundary the stage-10 sweep drew cannot drift by
 * accident — someone has to come here and change the list on purpose.
 *
 * WHAT IT DOES NOT DO, stated plainly because a guard trusted for more than it does is
 * worse than no guard:
 *  - **It cannot tell anyone the RIGHT severity for a new leg.** It detects that the set
 *    moved and forces a human decision; the rule that decides is prose, in
 *    {@see Severity}, and no test can apply it.
 *  - **It constrains no `warn` site.** A leg that should report `unvalidated` and reports
 *    `warn` instead is invisible here — which is exactly the population card#5291 swept by
 *    hand, and exactly why the sweep needed a human.
 *  - **It says nothing about whether a site is REACHED.** Several of the files below sit
 *    behind envelopes a baseline install never opens, and this pin cannot tell you which.
 *  - **A SHARED constructor collapses its adopters to ONE entry, and card#5698 made that
 *    real.** `PathVisibility` constructs the not-visible finding once for SEVEN call sites
 *    across six files (four checks, the channel probe, the board-tools resolver); a
 *    further adopter — or an existing one DROPPING its guard and going back to asserting
 *    absence — moves no number here. That is the exact regression this class was carded for, and this pin cannot
 *    catch it: the adopting call sites are pinned by their own tests (each check has a
 *    not-visible case) and by `PathVisibilityAdoptionTest`, which is the guard that
 *    actually watches the adopter set. Do not read a green run here as "the guard is still
 *    adopted everywhere".
 *  - **Two evasions get past it, and both are LEXICAL rather than exotic.** (1) A DYNAMIC
 *    construction — `Finding::{$severity}(…)`, `call_user_func([Finding::class, $m], …)`,
 *    or anything else that names the factory at runtime — never contains the literal
 *    `Finding::unvalidated(` and is counted nowhere. No such call exists in `app/` today
 *    (checked at write time), which is what makes the pin exhaustive NOW rather than by
 *    construction. (2) A MOVE **WITHIN** ONE FILE is invisible: the pin is a per-file
 *    COUNT, so relocating a site from one leg to another inside the same class leaves the
 *    number unchanged. Only cross-file moves and net additions/removals red.
 *
 * IT IS BIDIRECTIONAL AND WORDING-INDEPENDENT. An earlier shape of this guard banned a
 * phrase in the message text; that shape was red on landing (the messages do not share a
 * phrase) and blind to four of the swept sites regardless. Message strings are operator
 * prose and get reworded — the CALL SITE is the durable thing.
 *
 * IT IS EXHAUSTIVE BECAUSE THE CONSTRUCTOR IS PRIVATE, and the test below asserts that
 * rather than assuming it. `Finding::__construct` was public until DL-251 and three checks
 * used it, so a fourth site could have written `new Finding(Severity::Unvalidated, …)` and
 * passed a grep for the factory name. With the door closed, `Finding::unvalidated(` is the
 * only way to mint the severity, and `Finding::scoped()` — which preserves whatever a
 * factory already decided — is the only way to carry it onward.
 */
class UnvalidatedCallSiteTest extends TestCase
{
    /**
     * Every `app/` file constructing an `unvalidated` finding, with its count.
     *
     * WHEN THIS REDS: decide, using the rule in `Severity`'s docblock, whether the leg you
     * added did not answer its own question (⇒ `unvalidated`) or answered it (⇒ the answer's
     * severity) — then update this list in the same commit.
     *
     * @var array<string, int>
     */
    private const SITES = [
        // FIVE distinct legs, not five copies of one — spelled out because this comment is
        // what a maintainer reads when the count reds, and a count with a one-leg gloss
        // cannot tell them which leg they added or lost:
        //   1. `channel.server_path` is not declared, so there is no snapshot to validate
        //      (DL-236 — the finding that created the severity);
        //   2. the launch disclosure, appended once per probe call that reached the legs
        //      (DL-237) — `bridge:check` never executes node;
        //   3. the DEPLOYED `package.json` is absent/unreadable/malformed, so the staleness
        //      compare has no left-hand side;
        //   4. this CHECKOUT's bundled `package.json` is unreadable, so it has no
        //      right-hand side;
        //   5. a CLIENT ROOT's `current.json` is absent/unreadable/malformed or names no
        //      bare X.Y.Z release (DL-445): its `entry.mjs` then picks the newest intact
        //      release itself, which this probe does not derive, so which release would
        //      start was never measured.
        // A further leg lived here until card#5698 — "the configured path or the deployed
        // directory is not visible to this user". It did not go away; it MOVED to
        // `PathVisibility` below, which every stat-bearing check now shares.
        'app/Bridge/Support/ChannelSnapshotProbe.php' => 5,
        // THE shared not-visible guard (card#5698). One construction, shared by every adopting
        // call site — `PathVisibilityAdoptionTest::ADOPTERS` is the set (a count here went stale
        // twice); see the bound above on what that centralization costs this pin.
        'app/Bridge/Support/PathVisibility.php' => 1,
        // The pinned-line legs that read a possibly-relocated authorized_keys (DL-251 (a)/(b)),
        // plus the DL-259 account-lookup site: a host with no `posix_getpwnam` never
        // consulted the account database at all, so "no such account" is not a conclusion
        // available to it — limb (a), a measurement that did not happen. Its SIBLING arm
        // (the database answered, and has no such account) is NOT here and must not be: it
        // stays `fail`, because that is a measured config fault.
        // THREE MORE SINCE DL-359 (card#8976), and all three are limb (a) — a measurement
        // that did not happen — over a POPULATION rather than over one read:
        // `AuthorizedKeysFile` names a LIST of files, so every verdict about which lines
        // sshd honours is a claim about all of them.
        // ⛔ NOT limb (c), which is about a COMPARISON leg whose comparand does not resolve;
        // none of these legs compares anything.
        //   4. not ONE file could be consulted — every entry was unresolvable (a `%U` this
        //      run cannot expand, the DL-259 uid state one token over) or unreadable, so
        //      either no file was named or none of the named ones could be opened;
        //   5. PART of the population was consulted — one file opened, another refused, or
        //      a sibling entry unresolvable — and the pinned line may be in exactly the one
        //      that was not. The leg found NOTHING in what it read and still may not say
        //      the line is absent: a negative over an incomplete population is not
        //      evidence. Its SIBLING arm (every named file was ACCOUNTED FOR — read, or
        //      found not to exist — and none carried the line, at a root-resolved path) is
        //      NOT here and must not be: it stays `fail`, because that absence WAS
        //      established. ⭐ A file that is not THERE belongs to the sibling arm, not to
        //      this one (card#8976 r2): sshd takes no keys from it, so it was searched.
        //   6. the line WAS found, and the population it was found in is incomplete
        //      (card#8976 r3). Not a withheld verdict — the ok/fail beside it stands, and
        //      this leg does not move an exit code — but a DISCLOSURE that the certifying
        //      arm covers only the files this run read: sshd honours a second
        //      forced-command line for the same agent in the file that was refused, which
        //      is DL-359 Decision 4b's own security argument one coordinate over. Still
        //      limb (a): what the disclosure names is a measurement that did not happen.
        'app/Bridge/Tools/SshTransportProbe.php' => 6,
        // The command's own fail-soft envelope around the writeback board probe.
        'app/Console/Commands/Bridge/CheckCommand.php' => 1,
        // The event-consumer reconciliation could not be computed (DL-236), plus TWO
        // card#5698 legs whose consumer list is short for two different causes: an agent
        // this run never read (DL-255), and a classifier that implements
        // `DeclaresConsumedEvents` and threw when asked (DL-257). Both withhold the
        // dropped-arrival verdict; neither can make an EMPTY unconsumed wrong, which is
        // why the third site is not a fourth.
        // The FOURTH is the action inventory (DL-259) — converted from `Finding::ok`, the
        // second such site in this list after the source-coverage leg above (DL-258): an
        // unreadable declaration means the inventory may list actions that ARE consumed,
        // and a green line disclosing its own blindness is what corollary (A) forbids. Its
        // control is the `undeclared` caveat on the SAME line, which keeps its `ok` — that
        // doubt is about what a measured `instanceof` implies, not about whether it ran.
        'app/Bridge/Check/Checks/EventFollowsConsumerCheck.php' => 4,
        // The cross-config compares whose comparand did not resolve (DL-251 (c)), plus the
        // card#5698 legs below. THE SCOPE-MAP SITES ARE ONE SHAPE, NOT ONE DECISION EACH:
        // each reads a `CheckContext` scope map that an aborted agent never reached, so its
        // NEGATIVE is not evidence — limb (c) of the rule, with the unresolved comparand
        // being the run's own agent roster rather than a foreign config.
        //   WritebackBoardStateCheck:  the coord-terminal preflight's family gate.
        //   WritebackMappingConfigCheck: the orphaned mapping, the terminal-set-but-
        //     family-off mirror, (card#8290) the lane-model-without-the-relane-family
        //     advisory, and (card#8292) the create_coord_cards-without-the-create-family
        //     warn. Every one of them ACCUSES an absence of agents, so an unread agent
        //     leaves it with nothing to say. The card#8290 one is the only site here whose
        //     answered arm is an `ok` rather than a warn, and that is the reason IT needs a
        //     site at all: corollary (A) forbids a green line disclosing its own blindness,
        //     so the disclosure has to BE the finding. A map-fed arm whose map term is a
        //     POSITIVE asserts NOTHING on an absent scope, reads the same map and
        //     deliberately has NO site here. That set is defined by the criterion, never by
        //     a roll-call that a fourth arm would silently falsify: the DL-204 one carries
        //     the ruling and every later arm of the shape inherits it.
        // PLUS (card#12050 / DL-489) the per-LEG orphan's two disclosures, in
        // WritebackMappingConfigCheck: the scope-map shape above for an unread agent, and a
        // second limb (c) where the comparand is a subscribed classifier implementing only
        // the bare EmitsWritebackReactions marker — it may drive the leg, and nothing says.
        // PLUS the card#5698 idList() slice's three sites — again ONE shape, not three
        // decisions, and a DIFFERENT shape from the scope-map ones above. Each reads a
        // kanban collection whose ABSENCE the parser used to render as an empty list, so
        // the leg's negative ("that lane is not on the board", "those keys are not
        // registered") was indistinguishable from this run's failure to parse the response
        // at all — limb (c), the comparand being the board's own lane / custom-field list.
        //   WritebackBoardStateCheck:   the swimlane lookup, and the dependabot-CF lookup.
        //   BoardToolsBoardStateCheck:  the swimlane lookup (one finding for both lanes —
        //     one read failed, so there is one thing the run could not do).
        // The FOURTH member of that slice — the fail-closed `issue_number` leg — is NOT
        // here and must not be: it stays `fail`, because an unverifiable board could
        // silently double-card. Only its message stopped over-claiming.
        // PLUS (card#9850 / DL-404, r1 of #770) the per-ADDED-declared-board catch around
        // the stage-existence leg: an added board's preload read THREW, so whether its stage
        // ids exist was never measured — limb (a), the same shape as the per-mapping catch,
        // and its own site only so the finding names the board that could not be read
        // rather than the mapped board.
        'app/Bridge/Check/Checks/WritebackBoardStateCheck.php' => 11,
        'app/Bridge/Check/Checks/WritebackMappingConfigCheck.php' => 9,
        // Board / cache / channel reads that did not complete (DL-251 (a)). The THIRD site on
        // the source-coverage leg is card#5701 / DL-258 and is a different limb from its two
        // neighbours: they are reads that FAILED (a throw, a page ceiling), while this one
        // SUCCEEDED and returned nothing — 0 cards, which kanban answers identically for an
        // empty board and for one this token's user cannot see. The leg had been reporting
        // `ok` there, so it is the first `Finding::ok` site converted by the audit this class
        // bounds, not another failed-read disclosure.
        'app/Bridge/Check/Checks/WritebackSourceCoverageCheck.php' => 3,
        'app/Bridge/Check/Checks/WritebackByRefCheck.php' => 1,
        // TWO legs, and the second is card#5698 sub-shape (3) / DL-261. (1) the fail-soft
        // catch around the last-failure marker read — a cache backend that threw. (2) the
        // early-finish leg: it used to assert "this PHP install has no
        // fastcgi_finish_request()" off `ExecutableFinder`, which only asks whether a
        // php-fpm binary is findable on the PATH THIS process sees. The receiver's SAPI is
        // the subject and `bridge:check` is a console command, so that is limb (b), a
        // measurement of the wrong subject — the same discriminator as
        // `ChannelTokenPathCheck` below. Measured, not reasoned: the reference host keeps
        // php-fpm in /usr/sbin and serves the receiver under FPM, and a login shell whose
        // PATH omits /usr/sbin produced the old definite claim on it.
        //   The SIBLING state — a binary WAS found — is deliberately not a second site and
        // not an `ok`: finding it does not establish the receiver's SAPI either, so the
        // leg stays silent there rather than minting a green line corollary (A) forbids.
        //   A THIRD since card#8374: the store measurement threw. Limb (a) — a query that
        // did not complete — and it is the whole cost leg's only failure mode, because the
        // row counts are the denominator of every clause below it. It is `unvalidated`
        // rather than `warn` for the reason this class exists to keep straight: an
        // unreadable store is not a store with nothing in it, and the empty arm one line
        // away is an `ok` saying exactly that.
        'app/Bridge/Check/Checks/RetentionPostureCheck.php' => 3,
        // card#8425 / DL-325 — TWO sites, and both are limb (a): a measurement that did not
        // happen, not a posture.
        //   1. the `scheduled_jobs` table could not be READ. An install that upgraded
        //      without `php artisan migrate` has no registry to report on, and reporting
        //      "no periodic jobs" there would be a green line minted from a missing table.
        //   2. the cache backend holding the last-pass-failure marker could not be read.
        //      The same shape as RetentionPostureCheck's marker site, and for the same
        //      reason: an unreachable cache is not evidence that the last pass succeeded.
        'app/Bridge/Check/Checks/JobsPostureCheck.php' => 2,
        // card#10849 / DL-440 — limb (a): the database did not answer, so whether the owed-write
        // table exists was never measured. Reporting it MISSING there would send the operator to
        // `migrate` a database that may be fine and merely unreachable, which
        // `database.connectivity` already reports.
        'app/Bridge/Check/Checks/WritebackOwedWritesTableCheck.php' => 2,
        // card#8683 / DL-345 — ONE site, the same shape as the two above and limb (a): the
        // cache backend holding the standup gate's last-failure marker could not be READ.
        // An unreachable cache is not evidence that the last digest pass succeeded, and this
        // leg's whole reason for existing is that a wedged pass had no surface at all — so
        // reporting a healthy posture off a read that never happened would rebuild the
        // defect one level up. The MISCONFIGURED and OK arms are postures this process reads
        // straight out of its own config, so neither is here.
        'app/Bridge/Check/Checks/StandupPostureCheck.php' => 1,
        // card#9422 / DL-380, card#10505 / DL-424 — all limb (a), a measurement
        // that did not happen:
        //   1. the `scheduled_jobs` table could not be READ, so whether anything runs the
        //      nudge is unknown — the JobsPostureCheck shape.
        //   2. the last-pass record exists and could not be READ.
        //   3. there is no readable last-pass record at all. The leg's whole purpose is to
        //      make an ABSENCE of nudges legible, and with no record the reason for that
        //      absence was never measured; an `ok` there would be the silence it exists to end.
        //   4. the agent YAMLs could not be LOADED, so whether any agent needs Mezzanine — the
        //      one fact that makes the Mezzanine keys binding — is unknown. A FAIL on those keys
        //      would accuse an install that may need none of them; the per-agent loop already
        //      reports the load failure itself.
        //   5. the fleet token file is there and THIS process could not read it — limb (b): the
        //      nudge reads it as its own user, so a mode that stopped this run says nothing
        //      about that read.
        'app/Bridge/Check/Checks/IdleNudgePostureCheck.php' => 5,
        // PLUS (card#11150 / DL-449) the role-permission leg: the board read carried no
        // readable list of the caller's permissions, so whether the role grants `task.update`
        // was never measured — limb (a), and the only other way to find out is to write.
        'app/Bridge/Check/Checks/BoardToolsBoardStateCheck.php' => 4,
        // card#7756 / DL-313 — THREE legs, and the count is the whole design rather than
        // three incidental disclosures, so it is spelled out here where a maintainer will
        // read it when the number moves:
        //   1. the record could not be READ (an unmigrated install) — limb (a), a
        //      measurement that did not happen. Without it the absence below would be this
        //      run's own failure wearing the seat's silence.
        //   2. NO record — the bridge has never been told this seat's client half works.
        //   3. a record OLDER than the freshness window — the same statement about now.
        // (2) AND (3) ARE THE POINT, AND NEITHER IS A `warn`. The bridge may not read the
        // seat's own keypair or `.mcp.json` (an account may only read its own files), so a
        // seat that was NEVER WIRED and a seat that is merely IDLE are one absence here —
        // the leg genuinely did not answer its own question, and a `warn` would assert a
        // fault it cannot establish while a `fail` would exit non-zero over a seat that is
        // quiet by choice. The positive verdicts this leg can reach are `ok` off a fresh
        // successful call — reaching the dispatcher AT ALL requires the whole client chain —
        // and, since DL-364, `warn` on that same REPORTED finding when the seat's reported
        // channel-server version is older than the one this bridge bundles (a MEASURED
        // comparison, which is what separates it from (2) and (3) above).
        // `BoardToolsClientHalfCheckTest` pins that THREE-severity set from the check's own
        // source, so a `Finding::fail(` appearing here — the one factory this leg must never
        // construct, because it is the only severity that moves the exit code — reds there
        // first. ⚑ THE COUNT BELOW IS UNRELATED TO THAT SET: it counts `Finding::unvalidated(`
        // CALL SITES in the file, which the three arms enumerated above produce, and DL-364
        // added none of them.
        'app/Bridge/Check/Checks/BoardToolsClientHalfCheck.php' => 3,
        // card#8973 / DL-360 — TWO legs, and both are limb (a): a read that did not complete,
        // never a fault the leg measured. Spelled out because this comment is what a
        // maintainer reads when the count moves:
        //   1. the config-seen ledger could not be READ — an unmigrated install. Without it,
        //      the absence of a LOST verdict would be this run's own failure wearing the
        //      install's silence (the exact shape the leg exists to end), AND a `retired:` key
        //      goes unanswered, so the line names both losses.
        //   2. the config dir was not SCANNED this run while recorded seats exist. The
        //      subject is present and could not be looked at — reporting nothing there would
        //      be indistinguishable from reporting every recorded seat present.
        // ⛔ WHAT LEFT THIS LIST, AND WHY (r5): the *retired in config, no tombstone on record*
        // line, which was `unvalidated` and is now `warn`. That leg's question is "is the
        // tombstone ON RECORD?" — the row was READ, the answer is NO, and this same run had
        // already tried to write it, so the measurement completed. What is uncertain is the
        // FUTURE (will the decision outlive the file that states it), and `Severity` excludes
        // world-ambiguity from this severity by name. Not `fail` either: nothing is broken
        // yet, and a best-effort audit row that lost a race must not flip the exit code.
        // ⛔ AND A SITE THAT WAS NEVER HERE: a `call_provenance` value this build cannot
        // interpret now degrades the LOST line's EVIDENCE clause in place instead of blinding
        // the leg. It mints no finding at all — a separate `unvalidated` line would claim the
        // install stopped a measurement the verdict never needed, on runs with no LOST line
        // to decorate.
        // The verdicts this leg CAN measure are deliberately absent: the LOST `fail` (a
        // measured config fault that must flip the exit code), the RETIRED `ok` (the row was
        // read and it is there), the `warn` above, and its silences.
        'app/Bridge/Check/Checks/BoardToolsLostCheck.php' => 2,
        // TWO legs, both limb (a) — a measurement that did not happen:
        //   1. `channel.url` carries no explicit port, so there is nothing to connect to and
        //      the liveness leg never ran (DL-251).
        //   2. card#9121 / DL-366 — `XDG_RUNTIME_DIR` is unset, so the HTTP bind-FAILURE
        //      marker leg does not run. It is a REFUSAL TO LOOK, not a measured absence: the
        //      only path left is a predictable name in a world-writable directory, and this
        //      command runs as the operator, routinely root. Reporting nothing there would be
        //      indistinguishable from a run that looked and found no marker, which is exactly
        //      the conflation this severity exists to prevent — and a `warn` would accuse the
        //      install of a bind failure this run never established.
        //   ⛔ The SOCKET marker leg has no site here and must not gain one: its directory
        //      belongs to the agent account, so a marker found there IS attributable and the
        //      leg answers its own question.
        'app/Bridge/Check/Checks/ChannelTransportCheck.php' => 2,
        // The repo probe could not reach GitHub, so the token was never validated — the
        // THIRD silent leg, and the one no warn-keyed sweep could have surfaced.
        'app/Bridge/Check/Checks/ReconcileRepoTokensCheck.php' => 1,
        // DL-259: the optional shared-identities.json was PRESENT and could not be read, so
        // how many accounts it declares was never measured. The loader is fail-soft by
        // design (its other caller is the runtime, which must not 5xx over a bad optional
        // file), so it answers `[]` for that exactly as for a file declaring none — and
        // this leg used to spend that as a green `0 shared account(s)`. The MALFORMED case
        // is deliberately NOT here: those bytes were read, so it is a measured fault and
        // reports `warn`.
        'app/Bridge/Check/Checks/SharedIdentitiesCheck.php' => 1,
        // card#11172 / DL-450: ONE site — the roster file is present-or-not but THIS process
        // could not read it, and readability is relative to the OS user: the receiver reads it
        // as its PHP-FPM pool user, which this run is not, so whether the runtime can read it
        // was never measured — limb (b), a measurement of the wrong subject. Every other way
        // the runtime read can fail is the same for every reader and reports `fail`: the
        // setting unset or relative, a file that is not JSON, a kanban API base with no host.
        // A seat with no id is a measured answer (`fail` for a board-tools agent, else `warn`).
        'app/Bridge/Check/Checks/AgentKanbanUserRosterCheck.php' => 1,
        // The config dir could not be listed, so whether a file for the default agent exists was
        // not measured: limb (a).
        'app/Bridge/Check/Checks/AgentDefaultAgentCheck.php' => 1,
        // card#5698 sub-shape (2): the channel token EXISTS and this process cannot read
        // it. `bridge:check` reads that token as the operator while `channel_push` reads it
        // inside the receiver request as another OS user, so the mode that stopped US is no
        // evidence about the push — limb (b), a measurement of the wrong subject.
        // ONE site, not two, and the missing one is the point: the sibling arm (the parent
        // directory denies traversal) constructs nothing here because it routes through
        // `PathVisibility` above — which is precisely the centralization bound this class's
        // docblock warns about, so `PathVisibilityAdoptionTest` is what watches that arm.
        // The THREE uid-INDEPENDENT faults — absent, group/world-readable, blank — are
        // deliberately absent from this list and keep their `warn`: the receiver hits each
        // of them identically, so "channel_push will FAIL" is earned.
        'app/Bridge/Check/Checks/ChannelTokenPathCheck.php' => 1,
        // card#5778: the board-tools bearer EXISTS and this process could not read it —
        // `SecretFile::read`'s third outcome, which used to leave here as an
        // `ErrorException` and reach no severity at all (it 500'd the board-tools door
        // and aborted `bridge:check`). Same limb (b) as ChannelTokenPathCheck above, and
        // for the same reason: this class is built BOTH by `bridge:check` as the operator
        // and by the controller as the web user, so a mode that stopped one says nothing
        // about the other.
        //   ONE site, not two, and the neighbour is the point: the ABSENT-or-blank arm a
        // few lines below already routes through `PathVisibility` for its unseeable half
        // and keeps `fail` for its measured half. This is the third state neither covered.
        'app/Bridge/Tools/BoardToolAgentResolver.php' => 1,
        // Limb (b) again, for the two secrets the receiver reads as its own user: the file is
        // there and THIS process could not read it. `AgentApiTokenCheck` is deliberately not
        // here for the same state: `bridge:provision` reads that token as the operator, who
        // is normally the user running this check, so its `warn` is about the right reader.
        'app/Bridge/Check/Checks/AgentWebhookSecretCheck.php' => 1,
        'app/Bridge/Check/Checks/WritebackTokenCheck.php' => 1,
        // card#9150. FIVE sites, and each is a DIFFERENT way this run failed to enumerate a
        // repo's webhooks: no receiver URL to look for (the comparand did not resolve — limb
        // (c)); the composed receiver URL reaches no route in this app, so GitHub is never
        // ASKED about that scope (limb (a) — a probe that was SKIPPED, and the r6 addition;
        // ⛔ this said limb (c) until r7, which was wrong: the comparand there resolves to one
        // perfectly comparable URL and it is the MEASUREMENT that is missing); no token resolved
        // for the repo; the hook-list read got a non-2xx; and the read did not complete or came
        // back as something that is not a hook list. All five are limb (a)/(c) and none is
        // evidence the hook is gone.
        //   ⛔ THE r6 SITE WAS RULED AGAINST `fail` DELIBERATELY, and that ruling is the reason
        // it belongs here rather than beside the measured absence. The install IS broken — no
        // webhook anywhere can deliver to a URL that reaches no route — but this leg did not
        // MEASURE the repo, and a `fail` would additionally rest on a premise this box cannot
        // establish: the route table is not the whole delivery path, so an install behind
        // something that rewrites the request path would be reddened while delivering perfectly.
        //   THE SIXTH ARM IS DELIBERATELY ABSENT AND IS THE WHOLE POINT OF THE LEG: a hook
        // list READ TO THE END with no matching hook is a MEASURED absence and reports `fail`,
        // moving the exit code. If a future edit ever moves that arm into this list, the leg
        // has stopped answering the question it exists to answer.
        'app/Bridge/Check/Checks/GitHubWebhookSubscriptionCheck.php' => 5,
        // DL-382 — THREE sites, and none is a silence this leg measured as abnormal: (1) the
        // delivery record could not be READ, so the scopes after the throw were never judged
        // (limb (a)); and (2) the record was read and is too short to DERIVE a silence threshold
        // from, while the silence is still inside the floor — the comparison's comparand does not
        // resolve (limb (c)). ⛔ THE SAME SHORT RECORD PAST THE FLOOR IS A `warn`, NOT A THIRD SITE
        // HERE: the floor alone establishes that silence, and a derived threshold is never lower.
        // (3) card#11579: the record could not be READ for the other question — which recorded
        // scopes no agent subscribes to — so that was never answered (limb (a)).
        'app/Bridge/Check/Checks/GitHubDeliveryHistoryCheck.php' => 3,
        // card#10567 B4: the fleet ledger could not be READ (an unmigrated install, a database that
        // went away), so which seat needs the operator was never measured — limb (a). A seat
        // whose state is unknown because it never REPORTED is a state (`needs_bootstrap`), not
        // this; the leg did measure that.
        'app/Bridge/Check/Checks/ClientFleetCheck.php' => 1,
        // card#10567 B2: this checkout's VERSION is missing or not bare X.Y.Z, so the release the
        // published pack is compared against does not resolve — limb (c). A publication record that
        // cannot be read is a `warn`, not a site here: the leg did establish that the door answers
        // every seat 503.
        'app/Bridge/Check/Checks/ClientPackSourceCheck.php' => 1,
        // card#11029: the loaded config carries no `bridge.unreadable_flags` record (a config cache
        // built by an earlier release), so no on/off value was read at all — limb (a). A record
        // that IS present and empty is a declared silence, not a site here.
        'app/Bridge/Check/Checks/InstallFlagValuesCheck.php' => 1,
        // card#11200 / DL-452: two sites, both limb (a) — the database did not answer whether the
        // `ci_awaits` table exists, or the stored awaits could not be read after it did, so no
        // await was judged. A MISSING table is a `warn`, not a site here: the leg did establish it.
        // card#11600: three more, all limb (a) — the agent configs did not load, so which repos to
        // read was never known; a repo's workflow-runs read failed in a way an await retries (a
        // rate limit, a 5xx, no answer, a token THIS process could not read), so it measured nothing;
        // or it answered one 401 / 403, which only a confirming read a minute later can settle, and
        // this leg makes one read.
        // card#11696: one more, limb (a) — for a repo declared in BRIDGE_CI_AWAIT_NO_CI_REPOS, the
        // database did not answer whether a stored workflow_run delivery contradicts the declaration.
        // card#12968: two more, both limb (a) — after the workflow-runs read answered, the jobs read
        // of the run it listed answered one 401 / 403 (which only a confirming read can settle), or
        // failed in a way an await retries (a 404, a rate limit, a 5xx, no answer).
        'app/Bridge/Check/Checks/CiAwaitsCheck.php' => 8,
        // card#11201, one per arm: the token file is there and THIS process could not read it
        // (limb 2 — the receiver runs as its own user); writeback.json did not load, so which
        // legs need the file was not determined (limb a — two sites: with no leg switched on, and
        // with one); a source that outranks the file could not be read by this process, so which
        // file applies was not determined (limb 2, card#11208 / DL-456); GitHub answered a status that says nothing about the token, or did not answer
        // (limb a, two sites); the token carries no X-OAuth-Scopes, or an empty one without a
        // classic prefix, so its write access is UNMEASURED (limb 2 — no read reports it); an
        // answer that would pass, where the receiver's user may not read the file (limb 2 — the
        // receiver runs as its own user, PR #854 r1); the owed-writes record could not be read,
        // so the drops were not counted (limb a). The absent-but-unseeable arms go through
        // `PathVisibility` and are counted there.
        'app/Bridge/Check/Checks/GitHubTokenFileCheck.php' => 9,
        // card#12968: one site, limb (a) — a leg of a repo's token probe got an answer that measures
        // nothing (a 401, a rate limit, a 5xx, any other status, no answer), or was not asked because
        // the read it depends on did not answer. A 403 or 404 is a refusal — a `warn`, not a site.
        'app/Bridge/Check/Checks/GitHubRepoAccessCheck.php' => 1,
        // Two sites, limb (a) — GET /user answered a non-2xx, or no login at all, so
        // the account a listed token authenticates as was not measured.
        'app/Bridge/Check/Checks/GitHubTokenSourcesCheck.php' => 2,
        'app/Bridge/Check/Checks/ReceiverPostMaxSizeCheck.php' => 3,
        // One site for every global check, limb (a): the check asked for the state directory and the
        // install configures none, so what it reads there was skipped. The missing setting itself is
        // a `fail` of `install.config_dir`.
        'app/Bridge/Check/CheckRunner.php' => 1,
    ];

    public function test_the_unvalidated_construction_sites_are_exactly_these(): void
    {
        $found = $this->unvalidatedSitesUnderApp();

        // Non-vacuous: a broken scan returns nothing, and an empty-vs-empty compare would
        // green through a sweep that deleted every site.
        $this->assertNotEmpty($found, 'the source scan found no Finding::unvalidated( calls at all — it has broken');
        $this->assertSame(
            self::SITES,
            $found,
            "the set of `unvalidated` construction sites has MOVED.\n"
            .'Decide per site whether the leg answered its own question (see the rule in '
            ."App\\Bridge\\Support\\Severity's docblock), then update this list deliberately.",
        );
    }

    public function test_the_named_factories_are_the_only_door_to_a_finding(): void
    {
        // THE REACHABILITY GUARD FOR THE PIN ABOVE, and the half that is easy to lose: the
        // list is a complete account of the severity only while nothing else can construct
        // one. Re-publicising the constructor would leave the list above green while a new
        // `new Finding(Severity::Unvalidated, …)` minted the severity beside it.
        $this->assertTrue(
            (new ReflectionClass(Finding::class))->getConstructor()?->isPrivate(),
            'Finding::__construct is no longer private, so Finding::unvalidated( is no longer the only way '
            .'to mint Severity::Unvalidated and the call-site pin above is no longer exhaustive',
        );
    }

    /**
     * `file => count` for every `app/` file that calls `Finding::unvalidated(`, keyed by
     * repo-relative path and ordered to match the constant so a diff reads cleanly.
     *
     * @return array<string, int>
     */
    private function unvalidatedSitesUnderApp(): array
    {
        $counts = [];
        foreach (SourceScan::appFiles() as $path) {
            // Comments stripped: a docblock that names the factory is not a call site.
            $n = substr_count(SourceScan::withoutComments((string) file_get_contents($path)), 'Finding::unvalidated(');
            if ($n > 0) {
                $counts[str_replace(base_path().'/', '', $path)] = $n;
            }
        }

        // Ordered by the pinned list so `assertSame` reports a genuine difference rather
        // than filesystem iteration order.
        $ordered = [];
        foreach (array_keys(self::SITES) as $path) {
            if (isset($counts[$path])) {
                $ordered[$path] = $counts[$path];
                unset($counts[$path]);
            }
        }

        return $ordered + $counts;
    }
}
