<?php

namespace Tests\Unit\Bridge\Check\Checks;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Checks\SshPinnedLineCheck;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\Finding;
use App\Bridge\Support\Severity;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CheckGolden\GoldenSshEnvironment;
use Tests\Support\MaterializesChecks;
use Tests\TestCase;

/** What the pinned-line check publishes about an agent's ssh setup, for each severity it can print. */
class SshPinnedLineCheckTest extends TestCase
{
    use MaterializesChecks;

    private const GOOD_LINE = 'command="php artisan bridge:tools-call --agent=prod-agent",restrict ssh-ed25519 AAAA prod-agent';

    private const PTY_LINE = 'command="php artisan bridge:tools-call --agent=prod-agent" ssh-ed25519 AAAA prod-agent';

    /** @return iterable<string, array{string, Severity, array<string, true>}> */
    public static function keyLines(): iterable
    {
        yield 'certified' => [self::GOOD_LINE, Severity::Ok, []];
        yield 'grants a terminal' => [self::PTY_LINE, Severity::Fail, ['prod-agent' => true]];
        yield 'keys file not readable' => ['', Severity::Unvalidated, ['prod-agent' => true]];
    }

    /** @param  array<string, true>  $incomplete */
    #[DataProvider('keyLines')]
    public function test_a_setup_counts_as_complete_only_when_the_key_line_is_certified(string $keys, Severity $worst, array $incomplete): void
    {
        $ctx = new CheckContext;
        $findings = $this->findingsOfFor(
            new SshPinnedLineCheck(new GoldenSshEnvironment(authorizedKeys: $keys)),
            AgentConfig::fromArray('prod-agent', [
                'subscriptions' => [],
                'board_tools' => ['transport' => 'ssh', 'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55],
            ]),
            $ctx,
        );

        $this->assertContains($worst, array_map(static fn (Finding $f): Severity => $f->severity, $findings));
        $this->assertSame($incomplete, $ctx->sshSetupIncomplete);
    }
}
