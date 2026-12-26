<?php

namespace Tests\Support;

use App\Bridge\Tools\ToolsCallStdio;
use Illuminate\Support\Facades\File;

/**
 * A seat `me` whose one board tool, the using class's `TOOL`, is called through either front door:
 * `POST /agent-tools/call` or `bridge:tools-call`. {@see BoardToolsHttpSeat} is the HTTP-only seat.
 */
trait BoardToolsTwoDoorSeat
{
    private string $dir;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = 'tools-bearer-'.self::TOOL;
        $this->dir = TempPath::unique('tools-'.self::TOOL);
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');   // gitleaks:allow — test fixture
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        File::put($this->dir.'/me-tools-token', $this->token);
        chmod($this->dir.'/me-tools-token', 0o600);

        config([
            'bridge.config_dir' => $this->dir,
            'bridge.secret_dir' => $this->dir,
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** Writes `$this->dir/me.yml` with board tools on `$transport`. */
    abstract private function writeAgent(string $transport): void;

    /** @param  array<string, mixed>  $args */
    private function requestBody(array $args): string
    {
        return (string) json_encode(['tool' => self::TOOL, 'args' => $args]);
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  mixed  ...$agent  passed on to {@see writeAgent}
     * @return array{ok: bool, status: int, body: array<string, mixed>}
     */
    private function http(array $args = [], mixed ...$agent): array
    {
        CallingSeatSeal::forANewServingProcess();
        $this->writeAgent('http', ...$agent);

        $response = $this->call('POST', '/agent-tools/call', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
        ], $this->requestBody($args));

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $response->getContent(), true);

        return ['ok' => $response->status() === 200, 'status' => $response->status(), 'body' => $body];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{ok: bool, status: int, body: array<string, mixed>}
     */
    private function ssh(array $args = []): array
    {
        CallingSeatSeal::forANewServingProcess();
        $this->writeAgent('ssh');

        $fake = new FakeToolsCallStdio($this->requestBody($args));
        $this->app->instance(ToolsCallStdio::class, $fake);
        $exit = $this->artisan('bridge:tools-call', ['--agent' => 'me'])->run();

        /** @var array<string, mixed> $body */
        $body = json_decode($fake->capturedOut(), true);

        return ['ok' => $exit === 0, 'status' => $exit, 'body' => $body];
    }

    /** @return array<string, array{string}> */
    public static function doors(): array
    {
        return ['http door' => ['http'], 'ssh door' => ['ssh']];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{ok: bool, status: int, body: array<string, mixed>}
     */
    private function through(string $door, array $args = []): array
    {
        return $door === 'http' ? $this->http($args) : $this->ssh($args);
    }
}
