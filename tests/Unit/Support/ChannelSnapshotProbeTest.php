<?php

namespace Tests\Unit\Support;

use App\Bridge\ClientUpdate\ClientFleet;
use App\Bridge\Support\ChannelSnapshotProbe;
use App\Bridge\Support\Finding;
use App\Bridge\Support\Severity;
use App\Bridge\Support\UntrustedText;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsNoLiveControlByte;
use Tests\Support\AssertsSeatToolRemedy;
use Tests\Support\SkipsAsRoot;

class ChannelSnapshotProbeTest extends TestCase
{
    use AssertsNoLiveControlByte;
    use AssertsSeatToolRemedy;
    use SkipsAsRoot;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/channel-snapshot-probe-'.uniqid();
        mkdir($this->tmp, 0755, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->tmp);
        parent::tearDown();
    }

    public function test_an_undeclared_server_path_is_unvalidated_and_never_ok(): void
    {
        // card 5170: the leg does not RUN here — nothing was measured. `ok` is the
        // severity that certifies measured-and-clean, so reporting a not-measured
        // finding under it makes "green because checked" and "green because nobody
        // looked" the same output. The message text is unchanged; the severity is
        // the whole fix.
        $findings = ChannelSnapshotProbe::probe(null, $this->reference('1.2.3'));

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Unvalidated, $findings[0]->severity);
        $this->assertNotSame(Severity::Ok, $findings[0]->severity);
        $this->assertStringContainsString('channel.server_path not declared', $findings[0]->message);
        $this->assertStringContainsString('snapshot not validated', $findings[0]->message);
    }

    /**
     * The DEPLOYED manifest's twin of the leg below, and the one arm of the pair whose
     * severity nothing pinned before DL-251 — `BridgeCommandsTest` asserts its sentence
     * over an undecorated capture, where all four severities are the same bytes.
     */
    public function test_an_unreadable_deployed_manifest_is_unvalidated_not_a_warn(): void
    {
        $deployed = $this->deployment('1.2.3', omit: ['package.json']);

        $findings = ChannelSnapshotProbe::probe($deployed, $this->reference('1.2.3'));

        $finding = $this->findingWith($findings, 'cannot tell whether the deployed copy is stale');
        $this->assertSame(Severity::Unvalidated, $finding->severity);
        $this->assertStringContainsString('package.json is not present', $finding->message);
        $this->assertStringStartsWith('check that channel.server_path names the directory the seat starts its channel server from', (string) $finding->remedy);
    }

    public function test_an_unreadable_bundled_manifest_names_its_own_remedy(): void
    {
        // This finding and the unenumerable-reference one were a MATCHED PAIR — both
        // say "this checkout's X could not be read" — and the reference one spelled
        // its action while this one did not. (Both were `warn` when that divergence was
        // found; DL-251 moved this one to `unvalidated`, which changes nothing about
        // the pairing argument: the version compare did not happen.) A divergence inside a pair, not a
        // message lacking polish: the operator reads the silent one as unactionable
        // when the fix is the same class of thing (restore/repair a tracked file).
        // The branch had no coverage at all before this, which is how it diverged.
        $reference = $this->tree('bundled-no-manifest', [
            ChannelSnapshotProbe::ENTRY_FILE => "export const x = 1;\n",
        ]);
        $deployed = $this->deployment('1.2.3');

        $findings = ChannelSnapshotProbe::probe($deployed, $reference);

        $warn = $this->findingWith($findings, 'cannot be version-compared');
        $this->assertSame(Severity::Unvalidated, $warn->severity);
        $this->assertStringContainsString('is not present', $warn->message);
        $this->assertStringContainsString('restore or repair it', $warn->message);
        $this->assertStringContainsString('it is tracked in this checkout', (string) $warn->remedy);
        $this->assertStringContainsString('check that this process can read it', $warn->message);
    }

    // ---- the retired completeness leg + the UNIFORM launch disclosure (DL-237) --
    // DL-230 answered "will this launch?" by enumerating files. A launch answers it
    // directly, and is more precise in BOTH directions (measured: a pruned copy
    // missing 6 of 10 reference files launches while completeness FAILs it; the
    // DL-230 shape dies on ERR_MODULE_NOT_FOUND). The launch belongs to the SEAT,
    // because the bridge's OS user is not the agent's — so what is left here is the
    // DISCLOSURE that the question went unmeasured, emitted ONCE per AGENT whose probe
    // reached the legs, on EVERY branch that did — not once per run: `ChannelSnapshotCheck`
    // is a `PerAgentCheck`, so a two-agent install yields two.

    /**
     * Every branch that reaches the legs, and the exactly-one-disclosure property
     * asserted per branch rather than on a single representative — the first shape of
     * this change put the disclosure on the version-EQUAL branch alone and left
     * repo-direct (the topology the channel-server README recommends) fully green.
     *
     * @return array<string, array{string, string}> label => [deployed version, expected version-leg substring]
     */
    public static function reachesTheLegs(): array
    {
        return [
            'version-equal' => ['1.2.3', 'is current (deployed 1.2.3'],
            'stale' => ['1.0.0', 'is STALE (deployed 1.0.0'],
            'newer' => ['2.0.0', 'is current (deployed 2.0.0'],
        ];
    }

    #[DataProvider('reachesTheLegs')]
    public function test_every_branch_that_reaches_the_legs_discloses_the_unmeasured_launch(string $version, string $versionLegText): void
    {
        $findings = ChannelSnapshotProbe::probe($this->deployment($version), $this->reference('1.2.3'));

        // The version leg still answers the DRIFT question it owns, per branch…
        $this->findingWith($findings, $versionLegText);
        // …and the launch disclosure is there regardless of what it found.
        $notMeasured = $this->findingWith($findings, 'was NOT launch-tested');
        $this->assertSame(Severity::Unvalidated, $notMeasured->severity);
        $this->assertNotSame(Severity::Ok, $notMeasured->severity);
        // EXACTLY one, never per-leg: this is a statement about the run.
        $this->assertSame(1, $this->countFindings($findings, 'was NOT launch-tested'));
        // It names the check, where it is run, and AS WHOM — the last of those is the
        // whole reason this is not a bridge:check leg.
        $this->assertRemedyIsADeclaredSeatTool($notMeasured->message);
        $this->assertStringContainsString('docs/seat-tools.md', $notMeasured->message);
        // Where a seat has the tool: the client pack puts it in the root's bin/ (DL-447).
        $this->assertStringContainsString("shipped in the client pack: a seat on the self-updating client has it in its client root's bin/", $notMeasured->message);
        $this->assertStringContainsString('ON THAT SEAT', $notMeasured->message);
        $this->assertStringContainsString('the OS user whose session launches the channel server', $notMeasured->message);
        // And it must never flip the exit: the deployment may be perfect, and every
        // co-located install now emits one (DL-236 (c)).
        $this->assertSame([], $this->severities($findings, Severity::Fail));
    }

    public function test_the_remedy_check_refuses_a_checkout_relative_path(): void
    {
        // The control for the assertion above: the message this probe shipped before DL-385
        // names the tool by its path in a bridge checkout, which a seat does not have.
        $before = 'was NOT launch-tested — … Run bin/check-channel-snapshot.py /srv/deployed ON THAT SEAT, as the OS user whose session launches the channel server';

        $problems = self::seatToolRemedyProblems($before);

        $this->assertCount(2, $problems, implode("\n", $problems));
        $this->assertStringContainsString('contains `/`', $problems[0]);
        $this->assertStringContainsString('not the install name', $problems[1]);
        $this->assertNotSame([], self::seatToolRemedyProblems('no remedy at all'));
        $this->assertSame([], self::seatToolRemedyProblems('Run check-channel-snapshot.py /srv/deployed ON THAT SEAT'));
    }

    public function test_the_repo_direct_branch_discloses_it_too(): void
    {
        // THE CASE THAT DECIDED THE PLACEMENT. Putting the disclosure on the
        // version-EQUAL branch alone was a like-for-like replacement for the leg that
        // used to live there — and it left the symlink topology the channel-server
        // README RECOMMENDS with a fully green run and no disclosure at all: "green
        // check, dark seat" reintroduced by the fix for it.
        $reference = $this->reference('1.2.3');
        mkdir($reference.'/node_modules');
        $link = $this->tmp.'/link-to-checkout';
        symlink($reference, $link);

        $findings = ChannelSnapshotProbe::probe($link, $reference);

        $this->assertSame(Severity::Ok, $this->findingWith($findings, 'no snapshot to drift')->severity);
        $this->assertNoFinding($findings, 'is current (deployed');   // no version leg at all
        $this->assertSame(Severity::Unvalidated, $this->findingWith($findings, 'was NOT launch-tested')->severity);
        $this->assertSame(1, $this->countFindings($findings, 'was NOT launch-tested'));
    }

    public function test_a_presence_fail_still_carries_the_disclosure(): void
    {
        // UNCONDITIONAL of what the legs found, deliberately. Suppressing it beside a
        // FAIL would make it depend on another leg's severity, so a later change there
        // would silently change whether it appears — and the sentence stays true: the
        // legs ran, the launch still did not.
        $deployed = $this->deployment('1.2.3');
        (new Filesystem)->deleteDirectory($deployed.'/node_modules');

        $findings = ChannelSnapshotProbe::probe($deployed, $this->reference('1.2.3'));

        $this->assertSame(Severity::Fail, $this->findingWith($findings, 'dependencies are not installed')->severity);
        $this->assertSame(Severity::Unvalidated, $this->findingWith($findings, 'was NOT launch-tested')->severity);
    }

    /**
     * The early returns — every path that ends BEFORE the legs run. A second
     * not-measured line beside a finding that already says the legs did not run is
     * the DL-229 (h) shape for real: two findings, one action.
     *
     * @return array<string, array{string}> label => [probe argument marker]
     */
    public static function returnsBeforeTheLegs(): array
    {
        return [
            'undeclared' => ['undeclared'],
            'dangling' => ['dangling'],
            'names-a-file' => ['file'],
        ];
    }

    #[DataProvider('returnsBeforeTheLegs')]
    public function test_a_path_that_never_reached_the_legs_gets_no_second_not_measured_line(string $shape): void
    {
        $reference = $this->reference('1.2.3');
        $path = match ($shape) {
            'undeclared' => null,
            'dangling' => $this->danglingLink(),
            default => $this->tree('wrapper', ['launch.js' => "//\n"]).'/launch.js',
        };

        $findings = ChannelSnapshotProbe::probe($path, $reference);

        $this->assertCount(1, $findings);
        $this->assertNoFinding($findings, 'was NOT launch-tested');
    }

    public function test_an_invisible_deployment_gets_no_second_not_measured_line(): void
    {
        // The fourth early return, and the one that most looks like it wants a launch
        // note: we could not even see the directory. The visibility WARN already says
        // the snapshot could NOT be validated and already names its one action (grant
        // traversal / re-run as the agent's user); a launch line beside it would be a
        // second finding for that same single action.
        $this->skipAsRoot();
        $deployed = $this->deployment('1.2.3');
        chmod($deployed, 0000);

        try {
            $findings = ChannelSnapshotProbe::probe($deployed, $this->reference('1.2.3'));
        } finally {
            chmod($deployed, 0755);
        }

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Unvalidated, $findings[0]->severity);
        $this->assertStringContainsString('is not visible to this user', $findings[0]->message);
        $this->assertNoFinding($findings, 'was NOT launch-tested');
    }

    public function test_no_branch_says_anything_about_a_leg_that_no_longer_exists(): void
    {
        // DL-230 (b) gave the NEWER branch its own `ok` line whose ENTIRE content was
        // "completeness against X SKIPPED". With no completeness leg that sentence
        // describes machinery that is gone — a stale claim in operator-facing output,
        // which is worse than no line at all.
        $reference = $this->reference('1.2.3');
        foreach (['1.0.0', '1.2.3', '2.0.0'] as $version) {
            $deployed = $this->deployment($version, name: 'deployed-'.$version);
            $findings = ChannelSnapshotProbe::probe($deployed, $reference);

            // POSITIVE CONTROL FIRST. Three absence assertions over a fixture that
            // could early-return are vacuous — they would pass just as well on a probe
            // that produced nothing at all. Pin that this branch really did run before
            // concluding anything from what it did not say.
            $this->assertSame(Severity::Ok, $this->findingWith($findings, 'has its entry file and node_modules')->severity);
            $this->assertSame(Severity::Unvalidated, $this->findingWith($findings, 'was NOT launch-tested')->severity);

            $this->assertNoFinding($findings, 'completeness');
            $this->assertNoFinding($findings, 'SKIPPED');
            $this->assertNoFinding($findings, 'is MISSING');
        }
    }

    public function test_the_probe_never_enumerates_the_reference_directory(): void
    {
        // The retirement, asserted structurally rather than by absence of a message:
        // an UNREADABLE reference directory used to produce a "could not be
        // enumerated" WARN, because the leg walked it. Nothing walks it now, so the
        // version leg reads its package.json and the run is otherwise untouched.
        $this->skipAsRoot();
        $reference = $this->reference('1.2.3');
        $deployed = $this->deployment('1.2.3');
        chmod($reference, 0300);   // +x so package.json still stats, but not +r

        try {
            $findings = ChannelSnapshotProbe::probe($deployed, $reference);
        } finally {
            chmod($reference, 0755);
        }

        $this->assertNoFinding($findings, 'could not be enumerated');
        $this->assertNoFinding($findings, 'reference set');
        $this->assertSame(Severity::Ok, $this->findingWith($findings, 'is current (deployed 1.2.3')->severity);
    }

    public function test_extra_files_in_the_deployment_are_not_a_finding(): void
    {
        // Unchanged in substance from DL-230, and kept because it is now a property
        // of the WHOLE probe rather than of one leg: an operator's own modules,
        // scratch files and edits are their business, and nothing here looks at them.
        $reference = $this->reference('1.2.3');
        $deployed = $this->deployment('1.2.3');
        file_put_contents($deployed.'/my-local-module.mjs', "export const x = 1;\n");
        mkdir($deployed.'/scratch');
        file_put_contents($deployed.'/scratch/notes.txt', "mine\n");

        $findings = ChannelSnapshotProbe::probe($deployed, $reference);

        $this->assertSame([], $this->severities($findings, Severity::Fail));
        $this->assertSame(Severity::Ok, $this->findingWith($findings, 'has its entry file and node_modules')->severity);
    }

    /**
     * A reference directory shaped like `examples/channel-servers`: a manifest, the
     * entry, a sibling module the entry imports, a dotfile and a nested test.
     */
    /**
     * ⛔ EVERY FINDING THAT ECHOES THE DEPLOYED MANIFEST'S `version` DECLARES IT
     * (card#9121, DL-366), and the assertion is written as a CENSUS OVER THE RUN rather than
     * against one arm on purpose: three arms of the version leg interpolate that value, the
     * two recorded reviews of this file disagreed about which lines they were, and a test
     * pinned to one arm certifies nothing about the other two. Any finding carrying the
     * payload verbatim must also declare it; a fourth arm added later joins this denominator
     * by existing.
     *
     * The value is FOREIGN: it is whatever the `version` key of a `package.json` under
     * another OS user's home decodes to, cast to string, with no shape validation anywhere
     * and only the reader's byte cap bounding it.
     */
    public function test_every_finding_echoing_the_deployed_version_declares_it_as_untrusted(): void
    {
        // The reviewer's own reproduction: an ANSI erase-display, a forged second finding
        // line, and an unterminated RTL override — none of which a version string has any
        // business containing, and all of which reached the terminal verbatim.
        $payload = "0.0\x1b[2J\nagent prod-agent: channel socket live\u{202E}";

        $findings = ChannelSnapshotProbe::probe($this->deployment($payload), $this->reference('9.9.9'));

        // ⚑ FILTERED ON THE ESCAPED FORM, because that is what the message now carries: the
        // producer escapes at the interpolation, so a filter on the RAW payload would match
        // nothing and the loop below would assert over an empty set at exit 0.
        $echoing = array_values(array_filter(
            $findings,
            static fn (Finding $f): bool => str_contains($f->message, UntrustedText::forOperator($payload)),
        ));
        $this->assertNotEmpty($echoing, 'the fixture must actually reach an arm that echoes the version');
        foreach ($echoing as $finding) {
            // PRESENCE WITNESS, not an absence: an absence-only assertion is satisfied by a
            // producer that dropped the detail entirely, which would certify a regression
            // that withholds the one part of the line naming the real fault.
            $this->assertForeignValueEscapedInto($finding->message, $payload);
            $rendered = $finding->message;
            $this->assertStringContainsString('\x1B[2J', $rendered);
            $this->assertStringContainsString('\x{202E}', $rendered);
            $this->assertStringContainsString('agent prod-agent: channel socket live', $rendered);
            $this->assertStringNotContainsString("\x1b", $rendered);
            $this->assertStringNotContainsString("\u{202E}", $rendered);
            // The forged line cannot stand alone any more: the newline is gone. The layout's own
            // breaks are between the parts, so each part is asserted.
            foreach ([$finding->summary, (string) $finding->remedy, (string) $finding->detail] as $part) {
                $this->assertStringNotContainsString("\n", $part);
            }
        }
    }

    /**
     * The SECOND foreign value in this file, and the one both recorded censuses missed on
     * most of its sites: the RESOLVED deployment path. The inspected account chooses the
     * directory names and the symlink target, and a path COMPONENT may hold any byte except
     * NUL and `/` — so the presence, staleness and launch-disclosure lines were echoing
     * account-chosen bytes exactly as the version arms were.
     */
    public function test_every_finding_echoing_the_resolved_path_declares_it_as_untrusted(): void
    {
        $this->skipAsRoot();
        $evil = "dep\x1b[2Jloy\u{202E}ed";
        $deployed = $this->deployment('1.2.3', name: $evil);

        $findings = ChannelSnapshotProbe::probe($deployed, $this->reference('1.2.3'));

        $echoing = array_values(array_filter(
            $findings,
            static fn (Finding $f): bool => str_contains($f->message, UntrustedText::forOperator($deployed)),
        ));
        $this->assertNotEmpty($echoing, 'the fixture must reach the legs that name the deployment path');
        foreach ($echoing as $finding) {
            $this->assertForeignValueEscapedInto($finding->message, $deployed);
            $rendered = $finding->message;
            $this->assertStringContainsString('dep\x1B[2Jloy\x{202E}ed', $rendered);
            $this->assertStringNotContainsString("\x1b", $rendered);
        }
    }

    /**
     * ⛔ THE GUARD BUILDS THE FINDING, SO THIS FILE MUST HAND IT A SAFE DISPLAY (card#9121,
     * DL-366, card#9200). `PathVisibility::unverifiedUnlessVisible()` interpolates the display
     * this file hands it and returns a `?Finding` — so a `Finding::` grep over THIS file cannot
     * see it, which is exactly how the first sweep escaped `$resolved` two branches below and
     * left these two sites echoing the same value raw. ⚑ The guard's `$display` parameter is a
     * plain `string` again: the caller escapes before handing it over, so the guard has nothing
     * to rule on and needed no sum type to force a ruling it can no longer make wrongly.
     *
     * ⚑ THE SHAPE IS THE ONE `PathVisibility`'s OWN DOCBLOCK CALLS ROUTINE — an ancestor
     * denying traversal, the bridge running as a different OS user than the agent — not a
     * contrivance built to reach an arm.
     */
    public function test_the_not_visible_guard_declares_the_resolved_symlink_target(): void
    {
        $this->skipAsRoot();
        // The account being inspected chose BOTH: the link target, and the directory name
        // in it. `readlink()` hands back those bytes verbatim.
        mkdir($this->tmp.'/locked', 0700, true);
        mkdir($this->tmp."/locked/ch\x1bx\u{202E}");
        symlink($this->tmp."/locked/ch\x1bx\u{202E}", $this->tmp.'/link');
        chmod($this->tmp.'/locked', 0000);

        try {
            $findings = ChannelSnapshotProbe::probe($this->tmp.'/link', $this->reference('1.2.3'));

            $this->assertCount(1, $findings);
            $this->assertSame(Severity::Unvalidated, $findings[0]->severity);
            $this->assertStringContainsString('is not visible to this user', $findings[0]->message);
            // ⚑ NON-VACUITY WITNESS ON THE FIXTURE. The escape now happens before the value
            // reaches the guard, so the finding's message can never carry the raw ESC —
            // asserting its presence THERE would be asserting the defect.
            $this->assertStringContainsString("\x1b", (string) readlink($this->tmp.'/link'), 'the link target must actually carry the bytes');

            $rendered = $findings[0]->message;
            $this->assertStringContainsString('ch\x1Bx\x{202E}', $rendered);
            $this->assertSame(0, substr_count($rendered, "\x1b"), "a live ESC survived: {$rendered}");
        } finally {
            chmod($this->tmp.'/locked', 0700);
        }
    }

    /**
     * The SECOND guard call site — the one gating both legs on traversal INTO the deployed
     * directory. It names `$deployedDir` rather than `$resolved`, so it is a separate
     * declaration and a separate arm, and a fix that reached only the first would pass the
     * test above and fail this one.
     */
    public function test_the_not_visible_guard_declares_the_deployment_path(): void
    {
        $this->skipAsRoot();
        $evil = "dep\x1bloy\u{202E}";
        $deployed = $this->deployment('1.2.3', name: $evil);
        chmod($deployed, 0000);

        try {
            $findings = ChannelSnapshotProbe::probe($deployed, $this->reference('1.2.3'));

            $this->assertCount(1, $findings);
            $this->assertStringContainsString('is not visible to this user', $findings[0]->message);
            $rendered = $findings[0]->message;
            $this->assertStringContainsString('dep\x1Bloy\x{202E}', $rendered);
            $this->assertSame(0, substr_count($rendered, "\x1b"), "a live ESC survived: {$rendered}");
        } finally {
            chmod($deployed, 0755);
        }
    }

    /**
     * ⛔ THE OVERLAP CASE, DRIVEN THROUGH THE REAL LEG. `versionLeg()` is where two foreign
     * values chosen by the SAME principal land on one finding, and where a version that quotes
     * the deployment path makes one a substring of the other — the shape a per-span
     * replacement loop silently half-applies. The two probe tests above this one each make
     * ONE value hostile and the other benign, which is exactly why neither caught it.
     * ⚑ KEPT AFTER THE OVERLAP BECAME UNREACHABLE (card#9200): with each value escaped at its
     * own interpolation there is no replacement pass for one to be a substring inside, so this
     * asserts a structural property rather than hunting a live defect. It was arrived at by
     * measurement and it stays.
     */
    public function test_a_version_that_quotes_the_deployment_path_is_still_fully_escaped(): void
    {
        $this->skipAsRoot();
        $evil = "dep\x1bloy";
        $version = "0.0 installed at {$this->tmp}/{$evil} \x1b[2K\x1b[1;31m";
        $deployed = $this->deployment($version, name: $evil);

        $findings = ChannelSnapshotProbe::probe($deployed, $this->reference('9.9.9'));

        // Anchored on the ERASE-LINE, which lives only in the VERSION: the deployment
        // directory's own name also carries an ESC, so every leg naming the path matches a
        // bare ESC filter and the two-value arm would not be isolated. ⚑ Anchored on its
        // ESCAPED form, because that is what the message now carries — a filter on the raw
        // bytes would match nothing and the loop below would assert over an empty set at rc 0.
        $versionLeg = array_values(array_filter(
            $findings,
            static fn (Finding $f): bool => str_contains($f->message, UntrustedText::forOperator("\x1b[2K")),
        ));
        $this->assertNotEmpty($versionLeg, 'the fixture must reach the arm that echoes both foreign values');
        foreach ($versionLeg as $finding) {
            // ⛔ ASSERTED AS THE PROPERTY, NOT AS AN OCCURRENCE COUNT, and the count is what
            // this leg tried first (card#9200). The path lands in THREE places on this line —
            // as the subject, inside the re-sync command, and inside the VERSION, which quotes
            // it — so any pinned figure is really a restatement of how many times the fixture's
            // own version string happens to name the directory, and it moves when the fixture
            // does. What must hold is that NO occurrence survives raw, whichever of them a
            // future producer adds or drops: the raw path carries an ESC, so the live-control
            // census below is what discriminates a half-escaped line, and it does it without a
            // number.
            $this->assertSame(0, substr_count($finding->message, $deployed), 'a raw path occurrence survived');
            $this->assertForeignValueEscapedInto($finding->message, $deployed);
            $this->assertForeignValueEscapedInto($finding->message, $version);
            $this->assertStringContainsString('\x1B[2K\x1B[1;31m', $finding->message);
        }

        // EVERY finding of the run, not just that arm: nothing on the operator's report may
        // carry a live control byte once each producer has escaped its own foreign values.
        foreach ($findings as $finding) {
            $this->assertNoLiveControlByte($finding->message);
        }
    }

    public function test_each_deployment_state_carries_the_fix_that_repairs_it(): void
    {
        $reference = $this->reference('1.2.3');
        $wrapper = $this->tree('wrapper-dir', ['launch.js' => "//\n"]);

        foreach ([
            [$wrapper.'/launch.js', 'names a file, not', 'to the deployed DIRECTORY'],
            [$this->danglingLink(), 'does not resolve', 'If the seat runs on another host, remove channel.server_path'],
            [$wrapper, 'does not point at a channel-server deployment', 'deploy the whole channel-server directory there again'],
            [$this->deployment('1.0.0'), 'is STALE', 're-copy the WHOLE directory as the OS user who owns it'],
        ] as [$path, $fault, $fix]) {
            $finding = $this->findingWith(ChannelSnapshotProbe::probe($path, $reference), $fault);
            $this->assertStringContainsString($fix, (string) $finding->remedy);
        }
    }

    /** The deployed path is another account's to choose, so no command to paste may hold it. */
    public function test_no_fix_holds_the_deployed_path(): void
    {
        $evil = $this->deployment('1.0.0', name: 'dep$(id)');
        $bare = $this->deployment('1.2.3', omit: ['package.json'], name: 'bare$(id)');
        (new Filesystem)->deleteDirectory($bare.'/node_modules');

        $reference = $this->reference('1.2.3');

        $fixes = '';
        foreach ([$evil, $bare] as $deployed) {
            foreach (ChannelSnapshotProbe::probe($deployed, $reference) as $finding) {
                $fixes .= $finding->remedy."\n";
            }
        }

        $this->assertStringContainsString('<that directory>/`; that user must be able to read this checkout)', $fixes);
        $this->assertStringContainsString('if it is part of another bridge checkout, update that checkout instead', $fixes);
        $this->assertStringContainsString('run `npm ci` in that directory as the OS user who owns it', $fixes);
        $this->assertStringNotContainsString('$(id)', $fixes);
    }

    // ---- A CLIENT ROOT (card#10568 C2 / DL-445): the self-updating client a seat is bootstrapped onto.

    public function test_a_client_root_is_checked_at_the_release_its_pointer_names_and_never_version_compared(): void
    {
        $root = $this->clientRoot('2.0.0');

        $findings = ChannelSnapshotProbe::probe($root, $this->reference('9.9.9'));

        $ok = $this->findingWith($findings, 'is a CLIENT ROOT: current.json names release 2.0.0');
        $this->assertSame(Severity::Ok, $ok->severity);
        $this->assertStringContainsString('board_tools.client_fleet', $ok->message);
        // The checkout bundles 9.9.9, far ahead: a snapshot here would be STALE. A root is not.
        $this->assertNoFinding($findings, 'STALE');
        $this->assertSame([], $this->severities($findings, Severity::Warn));
        $this->assertSame([], $this->severities($findings, Severity::Fail));
        $this->assertSame(1, $this->countFindings($findings, 'was NOT launch-tested'), 'the launch disclosure still applies');
    }

    public function test_a_client_root_without_its_own_entry_mjs_fails_however_intact_its_release(): void
    {
        // Review r3: the release is intact, but .mcp.json launches <root>/entry.mjs and it is gone.
        $root = $this->clientRoot('2.0.0');
        unlink($root.'/entry.mjs');

        $findings = ChannelSnapshotProbe::probe($root, $this->reference('1.0.0'));

        $this->assertSame(Severity::Fail, $this->findingWith($findings, 'is a CLIENT ROOT with no entry.mjs')->severity);
        $this->assertStringContainsString('run `'.ClientFleet::bootstrapCommand('<agent>').'`', (string) $this->findingWith($findings, 'is a CLIENT ROOT with no entry.mjs')->remedy);
        $this->assertSame([], $this->severities($findings, Severity::Ok));
    }

    public function test_a_client_roots_entry_mjs_stands_for_the_root(): void
    {
        $root = $this->clientRoot('2.0.0');

        $findings = ChannelSnapshotProbe::probe($root.'/entry.mjs', $this->reference('1.0.0'));

        $this->assertSame(Severity::Ok, $this->findingWith($findings, 'is a CLIENT ROOT')->severity);
        $this->assertNoFinding($findings, 'names a file, not the channel-server directory');
    }

    public function test_a_bare_entry_mjs_outside_a_client_root_is_still_a_file(): void
    {
        $dir = $this->tree('not-a-root', ['entry.mjs' => "\n"]);

        $findings = ChannelSnapshotProbe::probe($dir.'/entry.mjs', $this->reference('1.0.0'));

        $this->assertSame(Severity::Fail, $this->findingWith($findings, 'names a file, not the channel-server directory')->severity);
    }

    public function test_a_client_release_without_node_modules_fails_because_entry_mjs_does_not_retry_an_import(): void
    {
        $root = $this->clientRoot('2.0.0', nodeModules: false);

        $findings = ChannelSnapshotProbe::probe($root, $this->reference('1.0.0'));

        $fail = $this->findingWith($findings, 'has no node_modules');
        $this->assertSame(Severity::Fail, $fail->severity);
        $this->assertStringContainsString('--bootstrap-client', $fail->message);
    }

    public function test_a_client_release_without_its_server_entry_warns_when_another_release_has_one(): void
    {
        $root = $this->clientRoot('2.0.0', entry: false);
        mkdir($root.'/versions/1.0.0/client', 0755, true);
        file_put_contents($root.'/versions/1.0.0/client/'.ChannelSnapshotProbe::ENTRY_FILE, "export {};\n");

        $findings = ChannelSnapshotProbe::probe($root, $this->reference('1.0.0'));

        $warn = $this->findingWith($findings, 'passes that release over');
        $this->assertSame(Severity::Warn, $warn->severity);
        $this->assertStringContainsString('release 1.0.0 has one', $warn->message);
        $this->assertStringContainsString('run `'.ClientFleet::bootstrapCommand('<agent>').'`', (string) $this->findingWith($findings, 'passes that release over')->remedy);
    }

    /**
     * Review r1: with the only release missing its server entry — the state straight after a first
     * bootstrap — entry.mjs has nothing to start, which is the snapshot legs' own FAIL criterion.
     */
    public function test_a_client_release_without_its_server_entry_fails_when_no_release_has_one(): void
    {
        $root = $this->clientRoot('2.0.0', entry: false);
        mkdir($root.'/versions/not-a-release/client', 0755, true);
        file_put_contents($root.'/versions/not-a-release/client/'.ChannelSnapshotProbe::ENTRY_FILE, "export {};\n");

        $findings = ChannelSnapshotProbe::probe($root, $this->reference('1.0.0'));

        $this->assertSame(Severity::Fail, $this->findingWith($findings, 'no other release under versions/ has one')->severity);
        $this->assertStringContainsString('run `'.ClientFleet::bootstrapCommand('<agent>').'`', (string) $this->findingWith($findings, 'no other release under versions/ has one')->remedy);
    }

    /**
     * Review r2: a sibling release this process cannot look into is never read as "none has an
     * entry" — that would turn a not-measured state into a FAIL.
     */
    public function test_an_unreadable_sibling_release_keeps_a_missing_entry_a_warn_not_a_fail(): void
    {
        $this->skipAsRoot();
        $root = $this->clientRoot('2.0.0', entry: false);
        mkdir($root.'/versions/1.0.0/client', 0755, true);
        chmod($root.'/versions/1.0.0', 0000);
        try {
            $findings = ChannelSnapshotProbe::probe($root, $this->reference('1.0.0'));
        } finally {
            chmod($root.'/versions/1.0.0', 0755);
        }

        $warn = $this->findingWith($findings, 'passes that release over');
        $this->assertSame(Severity::Warn, $warn->severity);
        $this->assertStringContainsString('release 1.0.0 could not be looked at', $warn->message);
        $this->assertSame([], $this->severities($findings, Severity::Fail));
    }

    /**
     * Review r1: a root whose pointer is gone still starts (entry.mjs recovers to the newest intact
     * release), so it is a CLIENT ROOT with an unusable pointer — never "not a deployment".
     */
    public function test_a_client_root_that_lost_its_pointer_is_still_a_client_root(): void
    {
        $root = $this->clientRoot('2.0.0');
        unlink($root.'/current.json');
        $reference = $this->reference('1.0.0');

        foreach ([$root, $root.'/entry.mjs'] as $path) {
            $findings = ChannelSnapshotProbe::probe($path, $reference);

            $this->assertSame(Severity::Unvalidated, $this->findingWith($findings, 'is a CLIENT ROOT, but its current.json is not present')->severity, $path);
            $this->assertSame([], $this->severities($findings, Severity::Fail), $path);
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function unusablePointers(): iterable
    {
        yield 'not JSON' => ['{not json', 'does not parse as a JSON object'];
        yield 'a path in bridge_release' => [(string) json_encode(['bridge_release' => '../../etc']), 'does not name a bare X.Y.Z bridge_release'];
        yield 'a v-prefixed release' => [(string) json_encode(['bridge_release' => 'v1.0.0']), 'does not name a bare X.Y.Z bridge_release'];
    }

    #[DataProvider('unusablePointers')]
    public function test_an_unusable_pointer_is_unvalidated_and_no_path_is_built_from_it(string $pointer, string $why): void
    {
        $root = $this->clientRoot('2.0.0');
        file_put_contents($root.'/current.json', $pointer);

        $findings = ChannelSnapshotProbe::probe($root, $this->reference('1.0.0'));

        $finding = $this->findingWith($findings, 'is a CLIENT ROOT, but its current.json '.$why);
        $this->assertSame(Severity::Unvalidated, $finding->severity);
        $this->assertStringContainsString('newest intact release', $finding->message);
        $this->assertStringStartsWith('re-bootstrap the client', (string) $finding->remedy);
    }

    public function test_a_symlinked_pointer_is_not_read(): void
    {
        $root = $this->clientRoot('2.0.0');
        file_put_contents($this->tmp.'/elsewhere.json', (string) json_encode(['bridge_release' => '2.0.0']));
        unlink($root.'/current.json');
        symlink($this->tmp.'/elsewhere.json', $root.'/current.json');

        $findings = ChannelSnapshotProbe::probe($root, $this->reference('1.0.0'));

        $this->assertSame(Severity::Unvalidated, $this->findingWith($findings, 'current.json exists but was NOT read by this process')->severity);
        $this->assertStringStartsWith('give the user that runs bridge:check read access', (string) $this->findingWith($findings, 'was NOT read by this process')->remedy);
    }

    public function test_an_untraversable_client_release_is_not_visible_rather_than_absent(): void
    {
        $this->skipAsRoot();
        $root = $this->clientRoot('2.0.0');
        chmod($root.'/versions/2.0.0', 0000);
        try {
            $findings = ChannelSnapshotProbe::probe($root, $this->reference('1.0.0'));
        } finally {
            chmod($root.'/versions/2.0.0', 0755);
        }

        $this->assertSame(Severity::Unvalidated, $this->findingWith($findings, 'is not visible to this user')->severity);
        $this->assertSame([], $this->severities($findings, Severity::Fail));
        $this->assertSame([], $this->severities($findings, Severity::Warn));
    }

    private function clientRoot(string $release, bool $entry = true, bool $nodeModules = true): string
    {
        $files = [
            'current.json' => (string) json_encode(['bridge_release' => $release, 'client_version' => '0.9.37']),
            'entry.mjs' => "// frozen entry\n",
            "versions/{$release}/client/package.json" => (string) json_encode(['version' => '0.9.37']),
        ];
        if ($entry) {
            $files["versions/{$release}/client/".ChannelSnapshotProbe::ENTRY_FILE] = "export {};\n";
        }
        $root = $this->tree('awb-client-root', $files);
        if ($nodeModules) {
            mkdir("{$root}/versions/{$release}/client/node_modules");
        }

        return $root;
    }

    private function reference(string $version): string
    {
        return $this->tree('reference', [
            'package.json' => (string) json_encode(['name' => 'ref', 'version' => $version]),
            ChannelSnapshotProbe::ENTRY_FILE => "import { deriveMeta } from './channel-lib.mjs';\n",
            'channel-lib.mjs' => "export const deriveMeta = () => ({});\n",
            '.gitignore' => "node_modules/\n",
            'tests/a.test.mjs' => "import 'node:test';\n",
        ]);
    }

    /**
     * A deployment of that reference at $version, minus $omit, with the
     * `node_modules` a prior `npm ci` left behind (never copied, per the authority's
     * `ignore_patterns`).
     *
     * @param  list<string>  $omit
     */
    private function deployment(string $version, array $omit = [], string $name = 'deployed'): string
    {
        $files = [
            'package.json' => (string) json_encode(['name' => 'ref', 'version' => $version]),
            ChannelSnapshotProbe::ENTRY_FILE => "import { deriveMeta } from './channel-lib.mjs';\n",
            'channel-lib.mjs' => "export const deriveMeta = () => ({});\n",
            '.gitignore' => "node_modules/\n",
            'tests/a.test.mjs' => "import 'node:test';\n",
        ];
        foreach ($omit as $relative) {
            unset($files[$relative]);
        }
        $dir = $this->tree($name, $files);
        mkdir($dir.'/node_modules');
        mkdir($dir.'/node_modules/@modelcontextprotocol', 0755, true);
        if (in_array('tests/a.test.mjs', $omit, true)) {
            mkdir($dir.'/tests');   // the directory survives; only the file is gone
        }

        return $dir;
    }

    /**
     * @param  array<string, string>  $files  relative path => contents
     */
    private function tree(string $name, array $files): string
    {
        $root = $this->tmp.'/'.$name;
        mkdir($root, 0755, true);
        foreach ($files as $relative => $contents) {
            $path = $root.'/'.$relative;
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0755, true);
            }
            file_put_contents($path, $contents);
        }

        return $root;
    }

    /**
     * @param  list<Finding>  $findings
     */
    private function findingWith(array $findings, string $needle): Finding
    {
        foreach ($findings as $finding) {
            if (str_contains($finding->message, $needle)) {
                return $finding;
            }
        }

        $this->fail("no finding contains \"{$needle}\" — got: ".implode(' | ', array_column($findings, 'message')));
    }

    /**
     * @param  list<Finding>  $findings
     */
    private function countFindings(array $findings, string $needle): int
    {
        return count(array_filter(
            array_column($findings, 'message'),
            static fn (string $message): bool => str_contains($message, $needle),
        ));
    }

    /**
     * A symlink whose target existed and then did not — the branch-1 fatal.
     */
    private function danglingLink(): string
    {
        $target = $this->tmp.'/removed-deployment';
        $link = $this->tmp.'/dangling';
        mkdir($target);
        symlink($target, $link);
        rmdir($target);

        return $link;
    }

    /**
     * @param  list<Finding>  $findings
     */
    private function assertNoFinding(array $findings, string $needle): void
    {
        foreach ($findings as $finding) {
            $this->assertStringNotContainsString($needle, $finding->message);
        }
    }

    /**
     * @param  list<Finding>  $findings
     * @return list<string>
     */
    private function severities(array $findings, Severity $severity): array
    {
        return array_values(array_filter(
            array_column($findings, 'message'),
            fn (string $message, int $i): bool => $findings[$i]->severity === $severity,
            ARRAY_FILTER_USE_BOTH,
        ));
    }
}
