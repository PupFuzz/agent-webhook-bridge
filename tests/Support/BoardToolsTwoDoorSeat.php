<?php

namespace Tests\Support;

use App\Bridge\Tools\ToolsCallStdio;
use Illuminate\Support\Facades\File;

/**
 * {@see BoardToolsHttpSeat}'s seat, whose one board tool, the using class's `TOOL`, is called
 * through either front door: `POST /agent-tools/call` or `bridge:tools-call`.
 */
trait BoardToolsTwoDoorSeat
{
    use BoardToolsHttpSeat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seatTokens(self::TOOL);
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
        $this->writeAgent('http', ...$agent);
        $response = $this->postToolCall($this->requestBody($args));

        return ['ok' => $response['status'] === 200] + $response;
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
