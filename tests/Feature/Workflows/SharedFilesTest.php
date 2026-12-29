<?php

namespace Tests\Feature\Workflows;

use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Wiring checks for `.github/workflows/shared-files.yml`, which runs
 * agent-board-toolkit's `pin-check` action over this repo's PIN files.
 *
 * Each case is a break that leaves the check green or absent while a copied
 * file goes unchecked. The comparison itself is the toolkit's, exercised by that
 * repository's selftest; it is not run here.
 */
class SharedFilesTest extends TestCase
{
    private const WORKFLOW = '.github/workflows/shared-files.yml';

    private const JOB = 'pin-check';

    /** `uses: <owner>/<repo>/<path>@<40-hex>  # vX.Y.Z` — CLAUDE.md standing rule 8. */
    private const PINNED_ACTION = '/^\s*uses:\s*PupFuzz\/agent-board-toolkit\/pin-check@[0-9a-f]{40}\s+#\s*v\d+\.\d+\.\d+\s*$/m';

    /** @return array<string,mixed> */
    private function workflow(): array
    {
        return Yaml::parseFile(base_path(self::WORKFLOW));
    }

    public function test_it_checks_every_pin_file_in_the_github_directory(): void
    {
        $steps = $this->workflow()['jobs'][self::JOB]['steps'];
        $this->assertCount(2, $steps);
        $this->assertStringStartsWith('actions/checkout@', $steps[0]['uses']);
        // A `ref:` could compare the files of another commit than the pull request's.
        $this->assertArrayNotHasKey('ref', $steps[0]['with'] ?? []);

        $onDisk = [];
        foreach (Finder::create()->files()->in(base_path('.github'))->name('PIN') as $pin) {
            $onDisk[] = '.github/'.$pin->getRelativePathname();
        }

        $this->assertNotEmpty($onDisk);
        $this->assertEqualsCanonicalizing($onDisk, explode("\n", trim($steps[1]['with']['pins'])));
    }

    public function test_the_action_is_pinned_by_full_sha_with_its_version_comment(): void
    {
        $raw = (string) file_get_contents(base_path(self::WORKFLOW));

        $this->assertSame(1, preg_match_all(self::PINNED_ACTION, $raw));
    }

    public function test_it_runs_unconditionally_on_every_pull_request(): void
    {
        $workflow = $this->workflow();

        // Exact: a filter key or an `if:` can skip the check, and a skipped check is not red.
        $this->assertSame(
            ['pull_request' => ['types' => ['opened', 'edited', 'reopened', 'synchronize']]],
            $workflow['on'],
        );
        $this->assertArrayNotHasKey('if', $workflow['jobs'][self::JOB]);
        $this->assertArrayNotHasKey('if', $workflow['jobs'][self::JOB]['steps'][1]);
    }

    public function test_its_token_can_only_read_contents(): void
    {
        $workflow = $this->workflow();

        $this->assertSame(['contents' => 'read'], $workflow['permissions'] ?? null);
        $this->assertArrayNotHasKey('permissions', $workflow['jobs'][self::JOB]);
    }
}
