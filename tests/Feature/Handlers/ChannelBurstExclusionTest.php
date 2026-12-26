<?php

namespace Tests\Feature\Handlers;

use App\Bridge\CiAwait\CiAwaitService;
use App\Bridge\CiAwait\CiRedNotice;
use App\Bridge\Scheduling\Handlers\IdleNudgeJob;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The channel server's burst window (DL-516) never holds two families of bridge intent, and it
 * names them by kind in `examples/channel-servers/channel-lib.mjs` — a file that runs on the seat,
 * where the bridge's constants cannot be read. This holds that list against the bridge's own kinds:
 *
 *  - every `ci_await` answer kind starts with the excluded prefix, so a seat is told at once;
 *  - every kind pushed WITHOUT inbox staging is in the excluded list, so a held event lost on a
 *    hard exit always has the inbox behind it.
 *
 * ⚠ The unstaged kinds are the two the `AuthoredIntentPush` docblock names; a NEW caller of that
 * class that skips staging is not discovered here, only these two are held in step.
 */
final class ChannelBurstExclusionTest extends TestCase
{
    private const LIB = 'examples/channel-servers/channel-lib.mjs';

    #[Test]
    public function every_ci_await_answer_kind_is_never_batched(): void
    {
        $prefix = $this->excludedPrefix();

        foreach ([CiAwaitService::SETTLED, CiAwaitService::EXPIRED, CiAwaitService::OVERDUE, CiAwaitService::UNREADABLE, CiRedNotice::KIND] as $kind) {
            $this->assertStringStartsWith($prefix, $kind, "the ci_await answer `{$kind}` would be held by the channel server's burst window");
        }
    }

    #[Test]
    public function every_unstaged_bridge_authored_kind_is_never_batched(): void
    {
        $standup = (string) file_get_contents(base_path('app/Bridge/Standup/StandupService.php'));
        $this->assertStringContainsString("kind: 'pm_standup'", $standup, 'the standup kind moved; update this test and the channel server\'s list');

        $excluded = $this->excludedKinds();
        foreach ([IdleNudgeJob::KIND, 'pm_standup'] as $kind) {
            $this->assertContains($kind, $excluded, "`{$kind}` is pushed without inbox staging, so the burst window must never hold it");
        }
    }

    private function excludedPrefix(): string
    {
        $this->assertSame(1, preg_match("/^export const NEVER_BATCHED_KIND_PREFIX = '([^']+)';$/m", $this->lib(), $m), 'NEVER_BATCHED_KIND_PREFIX is no longer a single-quoted literal this test can read');

        return $m[1];
    }

    /** @return list<string> */
    private function excludedKinds(): array
    {
        $this->assertSame(1, preg_match('/^export const NEVER_BATCHED_KINDS = \[([^\]]*)\];$/m', $this->lib(), $m), 'NEVER_BATCHED_KINDS is no longer a one-line array literal this test can read');
        preg_match_all("/'([^']+)'/", $m[1], $kinds);
        $this->assertNotEmpty($kinds[1], 'no kinds parsed, so the assertions would pass on anything');

        return $kinds[1];
    }

    private function lib(): string
    {
        return (string) file_get_contents(base_path(self::LIB));
    }
}
