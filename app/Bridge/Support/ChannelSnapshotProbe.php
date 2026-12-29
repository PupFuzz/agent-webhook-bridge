<?php

namespace App\Bridge\Support;

/**
 * Certifies the DEPLOYED channel-server snapshot for `bridge:check` (card 5108).
 *
 * The socket/HTTP liveness legs certify the RUNNING process; nothing certified the
 * FILES the next session respawns from. A stale or unlaunchable `examples/channel-servers`
 * copy therefore reported `channel socket live` and exited 0, and the failure only
 * materialized at the next session start — as live-wake silently never coming back.
 *
 * WHAT IT DOES NOT DO: it never executes node, so it never answers "will this
 * LAUNCH?" — only "is this deployment there, and is it behind the checkout?".
 * Loadability is measured by the seat tool `check-channel-snapshot.py`, run ON THE SEAT as the
 * OS user whose session launches the server (DL-237). That is a boundary, not a gap
 * in coverage: the bridge commonly runs as a different OS user than the agent, so a
 * launch from HERE would certify the entry loads for the BRIDGE's user — a different
 * PATH, a different node — which is a proxy for the question, and swapping one proxy
 * for another is what DL-237 stopped doing.
 *
 * Emits {@see Finding}s over the shared {@see Severity} vocabulary — the same primitive the
 * SSH transport probe emits; only `fail` flips `bridge:check`'s exit. `unvalidated`
 * (card 5170) is NOT a verdict about the deployment — it says the leg did not run, so a
 * green `bridge:check` is not evidence the snapshot is sound; `ok` means measured-and-clean
 * and must never carry a not-measured finding. Branch order is load-bearing
 * (see {@see self::probe()}).
 *
 * EVERY VERDICT HERE THAT WOULD ASSERT ABSENCE — or hand out destructive remediation
 * (`cp -R` over a healthy deployment) — sits behind
 * {@see PathVisibility::unverifiedUnlessVisible()}, one call site per population whose
 * traversability is an INDEPENDENT question: the configured path (before the existence
 * verdict), the deployed directory (once, covering every stat the version + presence legs
 * make — all of them DIRECT children of it, so neither re-guards), and, for a CLIENT ROOT
 * only, the release directory its pointer names (`versions/<release>/client`, below a direct
 * child — DL-445). The OTHER releases under a client root, looked at only to tell "no release
 * can start" from "another may" ({@see self::anotherReleaseWithAnEntry()}), take the same question
 * through {@see PathVisibility::ancestorIsTraversable()}, and one it cannot answer is never read
 * as "none" — so they are not a guard call site. The population DL-230 added — the deployed SUBDIRECTORIES its completeness
 * walk descended into — went with that walk (DL-237). The ONE deliberately unguarded stat is this
 * CHECKOUT's own bundled `package.json` ({@see self::versionLeg()}), which lands on its
 * own accurate, non-destructive finding naming that file rather than the agent's
 * directory.
 *
 * ⭐ MANIFEST READING AND VERSION ORDERING LIVE IN {@see ChannelSnapshotManifest}, NOT HERE,
 * and the reason is this class's own trust boundary rather than tidiness: every
 * `ChannelSnapshotProbe::` call in `app/` is pinned by `bin/test_check_channel_snapshot.py`
 * to exactly ONE entry point, `probe()`, taking only inert arguments — so nothing executable
 * can be smuggled into the untrusted-directory walk. A utility hoisted onto this class to
 * share it with a second caller widens that surface by one entry point per utility, which is
 * exactly what card#8974's first cut did and what the guard caught. This class DELEGATES;
 * the collaborator is same-namespace (so this file still imports nothing) and is covered by
 * the same no-exec scan through `_PROBE_COLLABORATORS`. These legs are therefore CONCLUSIVE ONLY when the bridge can traverse to the
 * deployed directory — said plainly in `docs/config-schema.md`. The guard itself was
 * private to this class until card#5698 hoisted it; that class docs the reasoning.
 *
 * ⛔ TWO VALUES THIS CLASS ECHOES ARE FOREIGN, and every line that prints one puts it
 * through `UntrustedText::forOperator()` first (card#9200, DL-366 — same namespace, so this
 * file still imports nothing):
 *  - the RESOLVED path (`$resolved`, and the `$deployedDir` realpath below it) — the account
 *    being inspected chooses the symlink target and the directory names, and a path COMPONENT
 *    may hold any byte but NUL and `/`;
 *  - the DEPLOYED `package.json`'s `version` — arbitrary JSON string content, under another
 *    OS user's home, shape-validated nowhere and bounded only by the reader's byte cap.
 * ⚑ THE ESCAPE IS APPLIED TO THE DISPLAY AND NEVER TO THE VALUE THE FILESYSTEM CALLS USE:
 * `is_dir`, `realpath` and `readManifest` all need the raw bytes, so the raw path stays the
 * variable and the escaped form is derived at each interpolation. `$serverPath` and
 * `$bundledDir` / `$bundled['version']` are NOT escaped — the operator's own config and this
 * checkout's own tracked files, which this install vouches for.
 */
final class ChannelSnapshotProbe
{
    /** The channel server's entry point — the file the agent's MCP client launches. */
    public const ENTRY_FILE = 'agent-webhook-bridge-channel.mjs';

    /** The directory `npm ci` creates, and the one the dependency leg owns. */
    private const NODE_MODULES = 'node_modules';

    /**
     * A client root's pointer (DL-434): the file whose presence makes a `channel.server_path`
     * directory a CLIENT ROOT — the self-updating client a seat is bootstrapped onto — rather
     * than a copied snapshot. Its `bridge_release` names `versions/<release>/client/`, the
     * directory `entry.mjs` starts the server from.
     */
    private const CLIENT_POINTER = 'current.json';

    /** A client root's frozen entry point — what a bootstrapped seat's `.mcp.json` names. */
    private const CLIENT_ENTRY = 'entry.mjs';

    /**
     * The seat-side launch-assert this probe DELEGATES the loadability question to
     * (DL-237). Named in the one disclosure {@see self::probe()} emits per PROBE CALL that
     * reached the legs — on every branch, not just where the retired completeness leg used
     * to answer it.
     *
     * Its name ON A SEAT'S PATH, never a checkout-relative path: the seat this line sends
     * the operator to commonly has no bridge checkout, so `bin/…` resolves to nothing there
     * (DL-385). It is a declared seat tool in `seat-tools.json`, and the probe deliberately
     * does not read that file — it stays inert. The join is a test's, not this class's.
     */
    private const LAUNCH_ASSERT = 'check-channel-snapshot.py';

    /**
     * How a damaged client root is repaired. The command is `ClientFleet::bootstrapCommand()`'s,
     * spelled here because this class may reach only classes that cannot execute anything; a test
     * holds the two together.
     */
    private const REBOOTSTRAP = 're-bootstrap the client: on the seat, as its own OS user, from a bridge checkout at this bridge\'s release tag, run `python3 bin/provision-board-tools.py --role b --bootstrap-client --agent <agent> --project-dir <its-claude-project-dir> --channel-name <its-mcp-servers-key>`, then restart its session';

    /**
     * @param  ?string  $serverPath  the agent's resolved `channel.server_path` (already
     *                               normalized to a directory), or null when undeclared
     * @param  string  $bundledDir  this checkout's `examples/channel-servers`
     * @return list<Finding>
     */
    public static function probe(?string $serverPath, string $bundledDir): array
    {
        if ($serverPath === null) {
            return [Finding::unvalidated('channel.server_path not declared — snapshot not validated')];
        }

        // Resolve NON-STRICTLY. A strict resolve (realpath ⇒ false, or a throwing
        // resolver) errors instead of returning a verdict on exactly the seat that
        // most needs one, so fall back to the link target and then the literal.
        $resolved = self::resolveNonStrict($serverPath);
        $where = $resolved === $serverPath ? $serverPath : $serverPath.' → '.UntrustedText::forOperator($resolved);

        // EXISTENCE BEFORE CLASSIFICATION — load-bearing ordering. A dangling symlink
        // resolves (non-strictly) to a STALE path that differs from the checkout, so
        // classifying first would drop it into the snapshot branch and version-compare
        // against a directory that is not there: a fatal condition misreported as a
        // drift question.
        if (! is_dir($resolved)) {
            if (($unverified = PathVisibility::unverifiedUnlessVisible($resolved, "channel server path {$where}")) !== null) {
                return [$unverified];
            }

            // Resolvable, just not a directory. AgentConfig normalizes only the
            // `.mjs` ENTRY suffix to its directory, so an operator pointing at
            // `server.js` / a wrapper script lands here — a different operator
            // action than a dangling link, and reporting "repoint the symlink"
            // for it sends them after a symlink that isn't the problem.
            // A client root's `entry.mjs` — the file a bootstrapped seat's `.mcp.json` names —
            // stands for its directory, as the snapshot's `.mjs` entry does in AgentConfig.
            if (basename($resolved) === self::CLIENT_ENTRY && self::isClientRoot(dirname($resolved))) {
                return self::probe(dirname($resolved), $bundledDir);
            }
            if (file_exists($resolved)) {
                return [Finding::fail("channel server path {$where} names a file, not the channel-server directory")
                    ->withRemedy('set channel.server_path in the agent\'s YAML to the deployed DIRECTORY')
                    ->withDetail('only the '.self::ENTRY_FILE.' entry form is normalized to its directory for you')];
            }

            return [Finding::fail("channel server path does not resolve (dangling symlink or removed directory): {$where} — a session that starts its channel server from there will not get one")
                ->withRemedy('set channel.server_path to the directory the seat\'s .mcp.json starts the channel server from. If it is this one, repoint the symlink, or deploy the directory again (examples/channel-servers/README.md § Install). If the seat runs on another host, remove channel.server_path: this check cannot see that host (docs/multi-host.md)')];
        }

        $deployedDir = realpath($resolved) ?: $resolved;
        $bundledReal = realpath($bundledDir);

        // ONE traversability gate for BOTH legs, asked here rather than per-stat.
        // EVERY stat they make is a DIRECT CHILD of $deployedDir — package.json,
        // the entry, node_modules — so they all turn on the same question (can
        // this process traverse INTO the deployed directory?) and fail together.
        // Asking it per-leg emitted the same WARN twice and named a FILE as the
        // "channel server path"; +x on the DIRECTORY is what the operator has to
        // grant, so that is what the message names. Reaching either leg PROVES the
        // +x for direct children, which is why neither re-guards its own stats.
        // BOUND on that proof — read before adding a stat here: it covers the
        // directory ENTRY only. A child that is itself a symlink resolves to its
        // target, whose ancestors are outside this gate, so an EACCES there still
        // reads as absence. Not worth a per-stat guard (that is the double-WARN this
        // hoist removed) because it needs an operator to symlink INDIVIDUAL files out
        // of an otherwise-traversable deployment — a shape the channel-server README
        // rules out ("copy or symlink the WHOLE directory"). Do not read this comment
        // as a blanket licence: a stat on a path that is NOT a direct child of the
        // deployed directory needs its own guard. The client-root legs make one (the
        // release directory, DL-445) and carry it; the completeness walk that also did
        // was retired with its leg (DL-237).
        if (($unverified = PathVisibility::unverifiedUnlessVisible($deployedDir.'/'.self::ENTRY_FILE, 'channel server path '.UntrustedText::forOperator($deployedDir))) !== null) {
            return [$unverified];
        }

        // A CLIENT ROOT (DL-434; card#10568 C2, DL-445) is a different deployment, not a stale
        // snapshot: it updates itself from this bridge (DL-476), so the drift leg's question
        // (is it behind THIS checkout?) is the wrong one for it — its currency is the fleet
        // ledger's (`board_tools.client_fleet`) — and its files live under the release its
        // pointer names, not beside the pointer. The launch disclosure below applies unchanged.
        if (self::isClientRoot($deployedDir)) {
            return array_merge(self::clientRootLegs($deployedDir), [self::launchNotMeasured($deployedDir)]);
        }

        // Classify on the RESOLVED REALPATH, never a string/prefix test on the
        // configured path: the symlinked topology (~/agent-webhook-bridge-channel →
        // <checkout>/examples/channel-servers) LOOKS external but resolves internal,
        // and a prefix test would emit a meaningless self-compare. Realpath equally
        // handles a link into a DIFFERENT bridge checkout (resolves outside ⇒ a
        // genuine snapshot ⇒ the version compare is meaningful).
        if ($bundledReal !== false && $deployedDir === $bundledReal) {
            // Repo-direct: the version compare would be a self-compare — the
            // deployment and the reference are one directory, so there is no drift
            // question to answer. The presence leg below still runs on it.
            $findings = [Finding::ok("channel server path {$where} IS this checkout's examples/channel-servers — no snapshot to drift, version compare skipped")];
        } else {
            $findings = self::versionLeg($deployedDir, $bundledDir);
        }

        // The presence leg needs NO branch-2 special case: the checkout's own copy
        // has to carry an entry file and a node_modules exactly as a snapshot does.
        $findings = array_merge($findings, self::presenceLeg($deployedDir));

        // ONE launch disclosure per probe call that actually reached the legs (DL-237),
        // and UNIFORM on purpose. The first shape put it on the version-EQUAL branch
        // alone — a like-for-like replacement for the completeness leg that used to
        // live there — and that was wrong about what the disclosure is FOR. It does
        // not stand in for that leg; it says launchability was never measured, which
        // is equally true on a STALE, a NEWER and a REPO-DIRECT deployment. The
        // repo-direct case is the one that settles it: that is the topology the
        // channel-server README recommends, and it would have gotten a fully green
        // run with no disclosure at all — "green check, dark seat" reintroduced by
        // the fix for it.
        //
        // NOT a second line beside a single action (the DL-229 (h) objection), which
        // was weighed and does not reach this: (h) rejects two findings pointing at
        // the SAME remediation, and this one points at a different one — run the
        // seat-side assert, not re-copy the directory.
        //
        // It is also emitted UNCONDITIONALLY of what the legs found, including beside
        // a presence FAIL. Suppressing it there would make it depend on another leg's
        // severity, so a later change to that leg would silently change whether this
        // appears; and the sentence stays true regardless — the legs ran, the launch
        // still did not.
        //
        // The early returns above deliberately never reach here. An undeclared path,
        // the dangling / names-a-file fatals and the not-visible-to-this-user finding
        // each already say the legs did not run, and a second not-measured line beside
        // those IS the (h) shape.
        return array_merge($findings, [self::launchNotMeasured($deployedDir)]);
    }

    /**
     * The ONE "we did not launch it" disclosure, spelled once and emitted once per PROBE
     * CALL that reached the legs ({@see self::probe()} on why it is uniform).
     *
     * NOT once per RUN, which three comments here used to say. `ChannelSnapshotCheck` is a
     * PER-AGENT check, so a two-agent install that declares `channel.server_path` twice
     * renders this line twice from one check id — which is exactly why `bridge:check`'s
     * closing tally counts FINDINGS and not checks.
     *
     * `unvalidated` and never `warn`: there is no obstruction here and nothing the
     * operator did wrong — the measurement is one this process structurally cannot
     * make, because the bridge commonly runs as a DIFFERENT OS user than the agent
     * (DL-227's same-box topology). Launching from here would certify that the entry
     * loads for the BRIDGE's user — its PATH, its node, its read access — which is a
     * proxy for the question again, and "assert the thing, not a proxy" is the whole
     * reason the file-set compare was retired (DL-237). Per DL-236 (c) the severity
     * never flips the exit code; it renders plain and feeds the run's closing tally.
     */
    private static function launchNotMeasured(string $deployedDir): Finding
    {
        $echo = UntrustedText::forOperator($deployedDir);

        return Finding::unvalidated("channel server snapshot at {$echo} was NOT launch-tested, so a green run here is not evidence the entry will LOAD at the next session start")
            ->withRemedy('Run '.self::LAUNCH_ASSERT.' <that directory> ON THAT SEAT, as the OS user whose session launches the channel server')
            ->withDetail('bridge:check never executes node: every leg is stat-derived, and a deployment missing a module the entry imports satisfies all of them and still dies on ERR_MODULE_NOT_FOUND. Launching it from here would only prove it for the bridge\'s user, a different PATH and a different node. '
                .self::LAUNCH_ASSERT.' is a bridge seat tool shipped in the client pack: a seat on the self-updating client has it in its client root\'s bin/, and docs/seat-tools.md describes the PATH install and how a seat still on a copied channel server gets it.');
    }

    /**
     * THE DRIFT LEG: is the deployed copy older than the one this checkout ships? Never a
     * fail — a stale snapshot still launches, it just lacks newer fixes. It answers with
     * `warn` (stale) or `ok` (current), and reports `unvalidated` on the two arms where a
     * `package.json` could not be read at all, so the compare had no operand (DL-251).
     * Called the "WARN leg" until then, which stopped being true of half its exits.
     *
     * It is a DRIFT question and only a drift question — on EVERY branch, not just
     * the stale one. A green `is current` is not a loadability verdict: the DL-230
     * incident is a current version stamp cherry-picked onto a deployment missing a
     * module the entry imports, and nothing in this leg would see it. The check that
     * would is a LAUNCH, it belongs to the seat, and {@see self::probe()} discloses
     * its absence ONCE for the whole run rather than per branch (DL-237) — so this
     * leg deliberately says nothing about it and no branch here carries a special
     * case for it.
     *
     * PRECONDITION (established by the caller's one gate): $deployedDir is
     * traversable by this process, so the `package.json` stat below is conclusive.
     *
     * @return list<Finding>
     */
    private static function versionLeg(string $deployedDir, string $bundledDir): array
    {
        $resync = self::resyncRemedy($bundledDir);
        $echo = UntrustedText::forOperator($deployedDir);
        $deployed = ChannelSnapshotManifest::readManifest($deployedDir.'/package.json');
        if ($deployed['status'] !== 'ok') {
            // ONE cause per message, and the destructive advice ONLY where it is the
            // answer. "missing or unreadable … cp -R" was false for three of these
            // four causes and wrong for two: `cp -R` does not fix a permission denial
            // (the copy lands with the same ownership problem) and does not need to
            // replace a whole directory to fix one corrupt manifest — while it DOES
            // overwrite the entry file and every other local edit on its way past.
            $advice = match ($deployed['status']) {
                'absent' => "check that channel.server_path names the directory the seat starts its channel server from; then {$resync}",
                // ⚠ Widened from the permission remedy alone (card#9121): the guarded reader
                // this status now comes from also withholds on a path whose bytes cannot be
                // attributed to the deployment, so a remedy naming permissions as the only
                // cause would be a wrong-but-specific instruction on the shapes it does not
                // cover. Both remedies are stated; neither is asserted as the cause.
                'unreadable' => 'give the user that runs bridge:check read access to that package.json, or, where it is a symlink or no regular file, have its owner put a plain file there',
                default => 'repair the manifest (it must be a JSON object), and keep the version its neighbour files have: a newer number would hide that they are older',
            };

            return [Finding::unvalidated("channel server snapshot at {$echo}: package.json ".ChannelSnapshotManifest::manifestReason($deployed['status']).'; cannot tell whether the deployed copy is stale')->withRemedy($advice)];
        }

        // The BUNDLED manifest is this checkout's own file and deliberately does NOT
        // go through PathVisibility::unverifiedUnlessVisible(): an unreadable one
        // already lands on the `unvalidated` finding below, which names its own cause
        // and carries no destructive remediation — whereas the guard's message would
        // talk about the AGENT's deployed directory while naming a checkout file.
        $bundled = ChannelSnapshotManifest::readManifest($bundledDir.'/package.json');
        if ($bundled['status'] !== 'ok') {
            // The action is SPELLED OUT. It was found silent while its sibling — the
            // unenumerable-reference warn the completeness leg carried — named its
            // remedy, and one of a matched pair being silent is a divergence, not a
            // message lacking polish: the operator reads the silent half as
            // unactionable when the fix is the same class of thing (restore or repair
            // a tracked file). DL-236 (h) fixed it; the sibling has since gone with
            // its leg (DL-237), so this is the only survivor of that pair — the
            // reason it spells its action is unchanged.
            return [Finding::unvalidated("this checkout's {$bundledDir}/package.json ".ChannelSnapshotManifest::manifestReason($bundled['status']).", so the deployed snapshot at {$echo} (version ".UntrustedText::forOperator($deployed['version']).') cannot be version-compared')
                ->withRemedy('restore or repair it (it is tracked in this checkout), and check that this process can read it')];
        }

        $comparison = ChannelSnapshotManifest::compareVersions($deployed['version'], $bundled['version']);
        if ($comparison < 0) {
            return [Finding::warn("channel server snapshot at {$echo} is STALE (deployed ".UntrustedText::forOperator($deployed['version'])." < bundled {$bundled['version']}), so the next session starts on the older copy")
                ->withRemedy($resync)
                ->withDetail("to stop it recurring, move the seat onto the self-updating client once (CLAUDE_DEPLOYMENT.md § Multi-agent channel-server distribution), or deploy as a SYMLINK to {$bundledDir} rather than a copy: it resolves into the checkout, so there is nothing left to drift. A symlink needs a seat whose OS user can read this checkout, and `npm ci` run in its examples/channel-servers.")];
        }

        // `>=`, and no second line for the NEWER case. Until DL-237 one existed, and
        // its entire content was "completeness against X SKIPPED" — an announcement
        // about a leg that no longer runs on any branch. Removed rather than
        // rewritten: operator-facing output naming machinery that is gone is worse
        // than no line. Whether the deployment will LAUNCH is not this leg's question
        // on any branch either; {@see self::probe()} discloses that once, uniformly.
        return [Finding::ok("channel server snapshot at {$echo} is current (deployed ".UntrustedText::forOperator($deployed['version'])." >= bundled {$bundled['version']})")];
    }

    /**
     * The one re-sync instruction, for the STALE `warn` and for a deployed manifest that is
     * absent. It names the deployed directory in words: that path is foreign text,
     * and a command an operator pastes must not hold it.
     */
    private static function resyncRemedy(string $bundledDir): string
    {
        return "if that directory is a copy, re-copy the WHOLE directory as the OS user who owns it (`cp -R {$bundledDir}/. <that directory>/`; that user must be able to read this checkout), run `npm ci` in it, and restart the seat's session; if it is part of another bridge checkout, update that checkout instead";
    }

    /**
     * FAIL leg: are the two things a launch NEEDS actually on disk? Both are
     * definitively fatal at the next session start and invisible to every other
     * check, and each is a single existence test with no false-positive surface:
     *
     *  - the ENTRY file. Absent, `channel.server_path` is not pointing at a
     *    channel-server deployment at all (an empty or wrong directory), and there
     *    is nothing for the MCP client to launch.
     *  - `node_modules`. Bare import specifiers RESOLVING is npm's business, but the
     *    directory being absent is not: the entry then dies on
     *    `ERR_MODULE_NOT_FOUND` — exactly what a `cp -R`'d snapshot whose operator
     *    stopped before `npm ci` looks like.
     *
     * This leg answers "is there anything here to launch?", and NOTHING ELSE. It is
     * not asked "does this match the reference?" — that comparison was retired
     * (DL-237) after a launch proved strictly more precise than it in both
     * directions — and it is not asked "will this launch?" either: that is the seat's
     * own {@see self::LAUNCH_ASSERT}, run there because the bridge's OS user is not
     * the agent's. No file's CONTENT is read here.
     *
     * This is NOT a load test — nothing in this class executes node — so the messages
     * claim only what was stat'ed.
     *
     * PRECONDITION (established by the caller's one gate): $deployedDir is
     * traversable by this process, and both stats below are DIRECT CHILDREN of it,
     * so both are conclusive.
     *
     * @return list<Finding>
     */
    private static function presenceLeg(string $deployedDir): array
    {
        $entry = $deployedDir.'/'.self::ENTRY_FILE;
        $echo = UntrustedText::forOperator($deployedDir);
        if (! is_file($entry)) {
            return [Finding::fail('channel server entry '.UntrustedText::forOperator($entry).' does not exist: channel.server_path does not point at a channel-server deployment, and a session that starts one from there will not get it')
                ->withRemedy('set channel.server_path to the directory the seat\'s .mcp.json starts the channel server from; if it is this one, deploy the whole channel-server directory there again (examples/channel-servers/README.md § Install)')];
        }

        if (! is_dir($deployedDir.'/'.self::NODE_MODULES)) {
            return [Finding::fail("channel server dependencies are not installed at {$echo} (no node_modules), so the entry dies on ERR_MODULE_NOT_FOUND at next session start")
                ->withRemedy('run `npm ci` in that directory as the OS user who owns it, then restart the seat\'s session')
                ->withDetail('the entry imports the MCP SDK and hono by bare name')];
        }

        return [Finding::ok("channel server deployment at {$echo} has its entry file and node_modules — a presence check, not a load test: nothing here executes node, and whether the installed dependency TREE is complete is npm ci's business")];
    }

    /**
     * THE CLIENT-ROOT LEGS: does the release `current.json` names hold what a launch needs? The
     * same two presence questions as {@see self::presenceLeg()}, asked of
     * `versions/<release>/client/`, and nothing about version — the root updates itself.
     *
     * Severities follow what `entry.mjs` does with each state (DL-434), never a guess past it —
     * and first, that there IS an `entry.mjs`: without it `fail`, since it is what `.mcp.json`
     * launches and nothing under the root starts without it (review r3):
     *  - pointer absent, unreadable or malformed ⇒ `unvalidated`: `entry.mjs` then starts the
     *    newest intact release, which this probe does not re-derive (it would need the
     *    whole-tree `classifyRelease`), so which release starts is not established here.
     *  - the named release has no server entry ⇒ `entry.mjs` passes it over (the server is a
     *    required file) and starts another intact release if there is one: `fail` when NO other
     *    release under `versions/` has a server entry either (nothing can start), `warn` when one
     *    does or when one could not be looked at (whether it is intact is `classifyRelease`'s
     *    hash check, not this presence check).
     *  - the named release has no `node_modules` ⇒ `fail`: that is not a required file, so the
     *    release is imported and dies on `ERR_MODULE_NOT_FOUND`, and an import failure is not
     *    retried on another release (DL-434 bound 4).
     *
     * PRECONDITION: the caller's gate proved `$root` traversable, which covers the pointer (a
     * DIRECT child). The release directory is NOT a direct child, so it gets its own gate — the
     * probe's rule for any stat below a direct child.
     *
     * @return list<Finding>
     */
    private static function clientRootLegs(string $root): array
    {
        $echo = UntrustedText::forOperator($root);
        // What a bootstrapped seat's `.mcp.json` launches; without it no release under the root is
        // started, however intact (review r3). A direct child, so the caller's gate covers the stat.
        if (! is_file($root.'/'.self::CLIENT_ENTRY)) {
            return [Finding::fail("channel server path {$echo} is a CLIENT ROOT with no ".self::CLIENT_ENTRY.', so nothing under it starts at next session start')
                ->withRemedy(self::REBOOTSTRAP)
                ->withDetail(self::CLIENT_ENTRY.' is the file a bootstrapped seat\'s .mcp.json launches')];
        }
        $pointer = ChannelSnapshotManifest::readClientPointer($root.'/'.self::CLIENT_POINTER);
        if ($pointer['status'] !== 'ok') {
            $why = $pointer['status'] === 'not_a_release'
                ? 'does not name a bare X.Y.Z bridge_release'
                : ChannelSnapshotManifest::manifestReason($pointer['status']);

            return [Finding::unvalidated("channel server path {$echo} is a CLIENT ROOT, but its ".self::CLIENT_POINTER." {$why}, so which release will start, if any, is not known here")
                ->withRemedy($pointer['status'] === 'unreadable'
                    ? 'give the user that runs bridge:check read access to that '.self::CLIENT_POINTER.'; if its own OS user cannot read it either, or it is no regular file, '.self::REBOOTSTRAP
                    : self::REBOOTSTRAP)
                ->withDetail('without a readable pointer, entry.mjs starts the newest intact release under versions/, which this check does not establish')];
        }

        $release = $pointer['release'];
        $client = $root.'/versions/'.$release.'/client';
        $clientEcho = UntrustedText::forOperator($client);
        if (($unverified = PathVisibility::unverifiedUnlessVisible($client.'/'.self::ENTRY_FILE, "client release {$release} at {$clientEcho}")) !== null) {
            return [$unverified];
        }
        if (! is_file($client.'/'.self::ENTRY_FILE)) {
            $head = "channel server path {$echo} is a CLIENT ROOT whose ".self::CLIENT_POINTER." names release {$release}, but {$clientEcho} has no ".self::ENTRY_FILE;
            $other = self::anotherReleaseWithAnEntry($root, $release);
            if ($other === null) {
                return [Finding::fail("{$head}, and no other release under versions/ has one, so the channel will not start at next session start")->withRemedy(self::REBOOTSTRAP)];
            }

            return [Finding::warn("{$head}, so the seat does not start the release it should")
                ->withRemedy(self::REBOOTSTRAP)
                ->withDetail("its entry.mjs passes that release over and starts another intact one if there is one ({$other}; whether it is intact is not checked here)")];
        }
        if (! is_dir($client.'/'.self::NODE_MODULES)) {
            return [Finding::fail("channel server path {$echo} is a CLIENT ROOT whose release {$release} has no node_modules at {$clientEcho}, so the server dies on ERR_MODULE_NOT_FOUND at next session start")
                ->withRemedy(self::REBOOTSTRAP)
                ->withDetail('entry.mjs does not try another release after a failed import')];
        }

        return [Finding::ok("channel server path {$echo} is a CLIENT ROOT: ".self::CLIENT_POINTER." names release {$release}, whose server entry and node_modules are present — a presence check, not a load test. It is not version-compared with this checkout: it updates itself from this bridge at each launch, and board_tools.client_fleet reports what it runs")];
    }

    /**
     * A CLIENT ROOT: a directory holding the pointer, or — the pointer lost — the root's own
     * `entry.mjs` beside a `versions/` directory, which `entry.mjs` still starts from (it
     * recovers to the newest intact release, DL-434). Both are DIRECT children, so the caller's
     * one traversability gate covers these stats.
     */
    private static function isClientRoot(string $dir): bool
    {
        return is_file($dir.'/'.self::CLIENT_POINTER)
            || (is_file($dir.'/'.self::CLIENT_ENTRY) && is_dir($dir.'/versions'));
    }

    /**
     * Another release under `versions/` that has a server entry, described for the message; a
     * description too when one could not be looked at; null when there is none. Presence only —
     * whether that release is INTACT is `classifyRelease`'s hash check, which this does not do.
     * Each candidate is below a direct child, so each gets the visibility question before its
     * stat, and an unanswerable one is never read as "none".
     */
    private static function anotherReleaseWithAnEntry(string $root, string $release): ?string
    {
        $names = @scandir($root.'/versions');
        if ($names === false) {
            return 'versions/ could not be listed';
        }
        $unknown = null;
        foreach ($names as $name) {
            if ($name === $release || preg_match(ChannelSnapshotManifest::CLIENT_RELEASE, $name) !== 1) {
                continue;
            }
            $entry = $root.'/versions/'.$name.'/client/'.self::ENTRY_FILE;
            if (! PathVisibility::ancestorIsTraversable($entry)) {
                $unknown = "release {$name} could not be looked at";

                continue;
            }
            if (is_file($entry)) {
                return "release {$name} has one";
            }
        }

        return $unknown;
    }

    /**
     * realpath() when the path fully exists; else the symlink's target (the STALE
     * path a dangling link points at, which the existence branch reports); else the
     * literal. Never false — the caller always has a concrete path to name.
     */
    private static function resolveNonStrict(string $path): string
    {
        $real = realpath($path);
        if ($real !== false) {
            return $real;
        }
        if (is_link($path)) {
            $target = readlink($path);
            if ($target !== false) {
                return str_starts_with($target, '/') ? $target : dirname($path).'/'.$target;
            }
        }

        return $path;
    }
}
