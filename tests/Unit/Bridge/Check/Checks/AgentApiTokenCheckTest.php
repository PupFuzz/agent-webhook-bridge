<?php

namespace Tests\Unit\Bridge\Check\Checks;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Checks\AgentApiTokenCheck;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\Finding;
use App\Bridge\Support\Severity;
use Illuminate\Support\Facades\File;
use Tests\Support\MakesFilesUnreadable;
use Tests\Support\MaterializesChecks;
use Tests\TestCase;

class AgentApiTokenCheckTest extends TestCase
{
    use MakesFilesUnreadable;
    use MaterializesChecks;

    private string $dir;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/api-token-check-'.uniqid();
        $this->token = $this->dir.'/kanban/token';
        File::ensureDirectoryExists($this->dir.'/kanban');
    }

    protected function tearDown(): void
    {
        chmod($this->dir.'/kanban', 0755);
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_a_missing_token_warns(): void
    {
        $this->assertSoleFinding(Severity::Warn, "agent prod-agent: kanban API token not readable at {$this->token} — bridge:provision will SKIP kanban scopes");
    }

    public function test_a_token_this_user_cannot_read_warns(): void
    {
        $this->placeToken(0o600);
        $this->makeUnreadable($this->token);

        $this->assertSoleFinding(Severity::Warn, "agent prod-agent: kanban API token at {$this->token} exists but the user running bridge:check cannot read it — any bridge:provision run that uses it will FAIL if its user cannot read the file either", 'make the user who runs bridge:provision its owner (chown) with mode 600');
    }

    public function test_an_insecure_token_warns(): void
    {
        $this->placeToken(0o644);

        $this->assertSoleFinding(Severity::Warn, "agent prod-agent: secret file at {$this->token} is group/world-readable (mode 0644) — bridge:provision will FAIL until fixed", "chmod 600 {$this->token}");
    }

    public function test_a_token_that_cannot_be_seen_is_unvalidated(): void
    {
        $this->placeToken(0o600);
        chmod($this->dir.'/kanban', 0);
        $this->assertFalse(is_file($this->token), 'this user traverses a mode 0000 directory — run the suite as a non-root user');

        $findings = $this->findings();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Unvalidated, $findings[0]->severity);
        $this->assertStringStartsWith("agent prod-agent: kanban API token at {$this->token} is not visible to this user", $findings[0]->message);
    }

    public function test_a_usable_token_is_silent(): void
    {
        $this->placeToken(0o600);

        $this->assertSame([], $this->findings());
    }

    private function placeToken(int $mode): void
    {
        File::put($this->token, 'shhh');
        chmod($this->token, $mode);
    }

    private function assertSoleFinding(Severity $severity, string $summary, ?string $remedy = null): void
    {
        $findings = $this->findings();

        $this->assertCount(1, $findings);
        $this->assertSame($severity, $findings[0]->severity);
        $this->assertSame($summary, $findings[0]->summary);
        $this->assertSame($remedy, $findings[0]->remedy);
    }

    /** @return list<Finding> */
    private function findings(): array
    {
        $config = AgentConfig::fromArray('prod-agent', [
            'identity' => ['kanban_user_id' => 1],
            'subscriptions' => [['provider' => 'kanban', 'scopes' => [5]]],
        ]);
        $ctx = new CheckContext;
        $ctx->secretDir = $this->dir;

        return $this->findingsOfFor(new AgentApiTokenCheck, $config, $ctx);
    }
}
