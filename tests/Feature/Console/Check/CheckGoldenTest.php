<?php

namespace Tests\Feature\Console\Check;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Check\BuildsCheckCommandRegistry;
use Tests\Support\CheckGolden\AgentFixtures;
use Tests\Support\CheckGolden\BoardToolsFixtures;
use Tests\Support\CheckGolden\BootsGoldenInstall;
use Tests\Support\CheckGolden\EventFixtures;
use Tests\Support\CheckGolden\GoldenCapture;
use Tests\Support\CheckGolden\GoldenFixture;
use Tests\Support\CheckGolden\GoldenInstall;
use Tests\Support\CheckGolden\InstallFixtures;
use Tests\Support\CheckGolden\PinnedHost;
use Tests\Support\CheckGolden\RetentionFixtures;
use Tests\Support\CheckGolden\SshFixtures;
use Tests\Support\CheckGolden\WritebackFixtures;
use Tests\TestCase;

/**
 * Pins the exact output of `bridge:check`: each fixture is one install shape, and its golden file
 * holds the bytes the command prints for it. The fixtures are in the `*Fixtures` classes of
 * `tests/Support/CheckGolden`; {@see corpus()} joins them.
 *
 * A green run says nothing about an install shape that no fixture has, nor about a branch whose two
 * sides print the same bytes. `docs/check-golden-coverage.md` lists such branches of
 * `CheckCommand::handle()` only, so absence from it is not protection.
 */
class CheckGoldenTest extends TestCase
{
    use BootsGoldenInstall;
    use BuildsCheckCommandRegistry;
    use RefreshDatabase;

    /**
     * The golden files that may hold the same bytes, as `copy => the original`.
     *
     * `no-opt-in-probes-requested` prints what `minimal` prints. It is worth having for its difference
     * from `probe-tools-with-no-enabled-agent`, which is the same install with the flag.
     */
    private const CONTROL_PAIRS = [
        'no-opt-in-probes-requested' => 'minimal',
    ];

    protected function tearDown(): void
    {
        $this->tearDownGoldenInstall();
        parent::tearDown();
    }

    /** @return list<GoldenFixture> */
    private static function corpus(): array
    {
        return [
            ...InstallFixtures::all(),
            ...RetentionFixtures::all(),
            ...AgentFixtures::all(),
            ...WritebackFixtures::all(),
            ...BoardToolsFixtures::all(),
            ...SshFixtures::all(),
            ...EventFixtures::all(),
        ];
    }

    private static function fixture(string $name): GoldenFixture
    {
        return array_column(self::corpus(), null, 'name')[$name];
    }

    /** @return list<array{string}> */
    public static function fixtures(): array
    {
        return array_map(fn (GoldenFixture $fixture) => [$fixture->name], self::corpus());
    }

    /** @return array<string, list<string>> what the output of each fixture must contain */
    private static function subjects(): array
    {
        return array_column(self::corpus(), 'subjects', 'name');
    }

    #[DataProvider('fixtures')]
    public function test_golden_output(string $name): void
    {
        $capture = $this->captureFixture($name);

        GoldenCapture::assertMatchesGolden($name, $capture);
        // On the capture, so it also holds under `UPDATE_GOLDEN=1`, where the line above only writes.
        $this->assertFixtureReachesItsSubject($name, $capture);
    }

    #[DataProvider('fixtures')]
    public function test_the_json_document_agrees_with_the_committed_text_capture(string $name): void
    {
        // Two renderers of one run must agree. The text side is the committed file, which is what a
        // reviewer reads. The shape of the document itself is pinned in `CheckJsonContractTest`.
        $golden = $this->goldenFor($name);
        $doc = $this->captureFixtureAsJson($name);

        preg_match('/^exit: (\d+)$/m', $golden, $exitMatch);
        $this->assertNotEmpty($exitMatch, "golden fixture '{$name}' has no exit line to compare against");
        $textExit = (int) $exitMatch[1];

        // `--format` decides what is printed and never the verdict.
        $this->assertSame($textExit, $doc['exit'], "fixture '{$name}': --format=json exits differently from the text run");
        $this->assertSame($textExit === 0, $doc['document']['ok'], "fixture '{$name}': the document's `ok` disagrees with the exit code");

        preg_match(
            '/^checks: (\d+) registered · (\d+) ran \((\d+) reported above, (\d+) with nothing to report\)(.*?)\. All \d+ are accounted for/m',
            $golden,
            $m,
        );
        $this->assertNotEmpty($m, "golden fixture '{$name}' has no parseable inventory line");
        $inventory = $doc['document']['inventory'];

        $this->assertSame((int) $m[1], $inventory['registered'], "fixture '{$name}': registered");
        $this->assertSame((int) $m[2], $inventory['ran'], "fixture '{$name}': ran");
        $this->assertSame((int) $m[3], $inventory['reported'], "fixture '{$name}': reported");
        $this->assertSame((int) $m[4], $inventory['silent'], "fixture '{$name}': silent");
        $this->assertSame(
            preg_match('/(\d+) opt-in probes? not requested/', $m[5], $nr) ? (int) $nr[1] : 0,
            $inventory['not_requested'],
            "fixture '{$name}': not_requested",
        );
        $this->assertSame(
            preg_match('/(\d+) did not run/', $m[5], $dnr) ? (int) $dnr[1] : 0,
            $inventory['not_run'],
            "fixture '{$name}': not_run",
        );
    }

    public function test_every_fixture_declares_a_subject(): void
    {
        foreach (self::subjects() as $name => $needles) {
            $this->assertNotEmpty($needles, "fixture '{$name}' declares an empty subject list");
        }
    }

    public function test_the_golden_files_and_the_fixtures_name_each_other(): void
    {
        // Otherwise a fixture left out of its family, or a second one under a used name, is not run
        // and nothing says so.
        $names = array_column(self::corpus(), 'name');
        $files = array_map(fn (string $path) => basename($path, '.txt'), glob(base_path(GoldenCapture::DIR.'/*.txt')) ?: []);
        sort($names);
        sort($files);

        $this->assertSame($files, $names);
    }

    public function test_every_golden_file_is_distinct_except_the_declared_control_pairs(): void
    {
        // A fixture with the bytes of another one measures the other one's shape. The declared pairs
        // are checked as well, so that a declaration that no longer holds is found.
        foreach (self::CONTROL_PAIRS as $copy => $original) {
            $this->assertSame(
                $this->goldenFor($original),
                $this->goldenFor($copy),
                "'{$copy}' is declared a control copy of '{$original}' but they now differ — "
                    ."either the pairing is dead and the declaration should go, or '{$copy}' regressed",
            );
        }

        $byContent = [];
        foreach (self::fixtures() as [$name]) {
            $byContent[md5($this->goldenFor($name))][] = self::CONTROL_PAIRS[$name] ?? $name;
        }

        foreach ($byContent as $names) {
            $distinct = array_values(array_unique($names));
            $this->assertCount(
                1,
                $distinct,
                'these golden files are byte-identical but are not a declared control pair: '
                    .implode(', ', $distinct).' — one of them is measuring the other\'s subject',
            );
        }
    }

    private function assertFixtureReachesItsSubject(string $name, string $capture): void
    {
        $this->assertNotEmpty(self::subjects()[$name], "golden fixture '{$name}' declares no subject");

        foreach (self::subjects()[$name] as $needle) {
            $this->assertStringContainsString(
                $needle,
                $capture,
                "golden fixture '{$name}' no longer reaches its subject: the rendered output does "
                    ."not contain '{$needle}'. The fixture is capturing SOMETHING, but not the thing "
                    .'it is named for — fix the install shape rather than the subject, unless the '
                    .'subject itself is what changed.',
            );
        }

        foreach (self::fixture($name)->absent as $needle) {
            $this->assertStringNotContainsString(
                $needle,
                $capture,
                "golden fixture '{$name}' exists to pin the ABSENCE of '{$needle}', and it is present.",
            );
        }
    }

    public function test_every_golden_file_carries_a_self_conserving_inventory_line(): void
    {
        // The counts add up to the registered total, so a check that fell out of the line shows. The
        // total comes from the command's own registry, which `CheckCommandRegistrationTest` pins by id.
        $registeredTotal = count($this->checkCommandRegistry()->registeredIds());

        foreach (self::fixtures() as [$name]) {
            $golden = $this->goldenFor($name);

            $this->assertMatchesRegularExpression(
                '/^checks: \d+ registered · /m',
                $golden,
                "golden fixture '{$name}' has no inventory line — every run must state what it covered",
            );
            preg_match(
                '/^checks: (\d+) registered · (\d+) ran \((\d+) reported above, (\d+) with nothing to report\)(.*?)\. All (\d+) are accounted for/m',
                $golden,
                $m,
            );
            [, $registered, $ran, $reported, $silent, $rest, $trailing] = array_map('strval', $m);

            $notRequested = preg_match('/(\d+) opt-in probes? not requested/', $rest, $nr) ? (int) $nr[1] : 0;
            $notRun = preg_match('/(\d+) did not run/', $rest, $dnr) ? (int) $dnr[1] : 0;

            $this->assertSame($registeredTotal, (int) $registered, "fixture '{$name}': registered total moved");
            $this->assertSame((int) $trailing, (int) $registered, "fixture '{$name}': the trailing total disagrees with the registered count");
            $this->assertSame(
                (int) $ran,
                (int) $reported + (int) $silent,
                "fixture '{$name}': reported + silent does not equal ran",
            );
            $this->assertSame(
                (int) $registered,
                (int) $ran + $notRequested + $notRun,
                "fixture '{$name}': the dispositions do not sum to the registered total — a check fell out of the inventory",
            );
        }
    }

    public function test_the_opt_in_control_pair_now_differs_in_the_inventory_too(): void
    {
        // With the flag the probe runs, even if only to say that there is nothing to probe, so one
        // probe fewer is "not requested".
        $neither = $this->goldenFor('no-opt-in-probes-requested');
        $httpAsked = $this->goldenFor('probe-tools-with-no-enabled-agent');

        $this->assertStringContainsString('2 opt-in probes not requested', $neither);
        $this->assertStringContainsString('1 opt-in probe not requested', $httpAsked);
        $this->assertStringNotContainsString('2 opt-in probes not requested', $httpAsked);
    }

    public function test_the_baseline_install_names_why_each_plane_did_not_run(): void
    {
        // A count of checks that did not run is only useful with its causes. Here they are the whole
        // writeback plane and the whole board-tools plane.
        $minimal = $this->goldenFor('minimal');

        $this->assertStringContainsString('17 did not run', $minimal);
        $this->assertStringContainsString('no readable writeback.json', $minimal);
        $this->assertStringContainsString('no agent has an enabled board_tools block', $minimal);
        // The line for a check that did not run and gave no reason.
        $this->assertStringNotContainsString('bridge:check internal:', $minimal);
    }

    public function test_a_capture_is_immune_to_the_ambient_host(): void
    {
        // The variables are hostile before the pins go on. That they matter at all is shown by
        // `minimal` against `minimal-fpm-present`.
        $perturbed = $this->captureFixture('writeback-move-leg-coord-config-unset', perturb: true);

        $this->assertSame(
            $this->goldenFor('writeback-move-leg-coord-config-unset'),
            $perturbed,
        );
    }

    public function test_the_pinned_coord_config_changes_the_diagnosis_it_is_pinned_for(): void
    {
        // If these files become equal, the pin of `$COORD_CONFIG` decides nothing any more.
        $unset = $this->goldenFor('writeback-move-leg-coord-config-unset');
        $unreadable = $this->goldenFor('writeback-move-leg-coord-config-unreadable');
        $agrees = $this->goldenFor('writeback-move-leg-coord-config-agrees');

        $this->assertStringContainsString('$COORD_CONFIG is not set', $unset);
        $this->assertStringContainsString('is absent, unreadable, or malformed', $unreadable);
        $this->assertNotSame($unset, $unreadable);
        $this->assertNotSame($unset, $agrees);
    }

    public function test_the_channel_probe_pin_is_what_the_command_resolves(): void
    {
        // No golden fixture reaches a channel probe, so the corpus cannot show that the pin is in
        // effect. This install has a port; without the pin the command would connect to it.
        $this->bootGoldenInstall('channel-probe-pin-potency', fn (GoldenInstall $i) => $i->boot()
            ->agent('prod-agent', GoldenInstall::KANBAN_AGENT_YAML."channel:\n  url: http://127.0.0.1:9/push\n"));

        $this->assertStringContainsString(
            'pinned by the golden harness: no fixture endpoint',
            GoldenCapture::capture($this->install->path()),
        );
    }

    public function test_the_php_fpm_pin_changes_the_retention_posture_line(): void
    {
        // Whether a host has php-fpm must come from the fixture and not from the machine.
        $absent = $this->goldenFor('minimal');
        $present = $this->goldenFor('minimal-fpm-present');

        $this->assertStringContainsString('could NOT determine whether the receiver ends a request before retention runs', $absent);
        $this->assertStringNotContainsString('could NOT determine whether the receiver ends a request before retention runs', $present);

        // A miss on PATH says nothing about the receiver, so neither output may claim it.
        $this->assertStringNotContainsString('no fastcgi_finish_request()', $absent);
        $this->assertStringNotContainsString('no fastcgi_finish_request()', $present);
    }

    public function test_the_capture_does_not_depend_on_terminal_width(): void
    {
        // Symfony wraps some kinds of output at the width of the terminal. If this fails, `COLUMNS`
        // belongs with the variables {@see PinnedHost} sets.
        $narrow = $this->withColumns('40', fn () => $this->captureFixture('writeback-half-configured-triggers'));
        $wide = $this->withColumns('400', fn () => $this->captureFixture('writeback-half-configured-triggers'));

        $this->assertSame($narrow, $wide);
    }

    // ---- fixture plumbing ----

    private function captureFixture(string $name, bool $perturb = false): string
    {
        $spec = $this->bootGoldenInstall($name, self::fixture($name)->setup, perturb: $perturb);

        return GoldenCapture::capture($this->install->path(), $spec['args']);
    }

    /**
     * Not through {@see GoldenCapture}, which replaces paths in the output: nothing here reads a
     * message.
     *
     * @return array{exit: int, document: array<string, mixed>}
     */
    private function captureFixtureAsJson(string $name): array
    {
        $spec = $this->bootGoldenInstall($name, self::fixture($name)->setup);

        $exit = Artisan::call('bridge:check', $spec['args'] + ['--format' => 'json']);
        $raw = trim(Artisan::output());
        $document = json_decode($raw, true);

        $this->assertIsArray(
            $document,
            "fixture '{$name}': --format=json did not put a single JSON document on stdout — got: ".substr($raw, 0, 300),
        );

        return ['exit' => $exit, 'document' => $document];
    }

    private function goldenFor(string $name): string
    {
        $path = base_path(GoldenCapture::DIR."/{$name}.txt");
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** @param callable(): string $fn */
    private function withColumns(string $columns, callable $fn): string
    {
        $saved = getenv('COLUMNS');
        putenv("COLUMNS={$columns}");
        try {
            return $fn();
        } finally {
            $saved === false ? putenv('COLUMNS') : putenv("COLUMNS={$saved}");
        }
    }
}
