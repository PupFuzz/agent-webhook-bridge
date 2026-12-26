<?php

namespace Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/**
 * A seat `me` with board tools on the HTTP door, configured in a temp dir, and the call that
 * reaches the tool through `POST /agent-tools/call` the way a seat's client does.
 *
 * The using class calls {@see seatWithBoardTools} from `setUp()` and deletes `$this->dir` in
 * `tearDown()`.
 */
trait BoardToolsHttpSeat
{
    private string $dir;

    private string $token;

    /** @param  array<string, int|null>  $roster  the coord roster: seat name => kanban user id */
    private function seatWithBoardTools(string $name, int $homeLane, array $roster, int $boardId = 10): void
    {
        $this->seatTokens($name);
        File::put($this->dir.'/me.yml', "subscriptions: []\nboard_tools:\n  enabled: true\n  transport: http\n"
            ."  auth:\n    token_path: {$this->dir}/me-tools-token\n"
            ."  board_id: {$boardId}\n  swimlane_id: {$homeLane}\n  create_stage_id: 50\n");
        CoordRosterFixture::configure($this->dir.'/coord', $roster);
    }

    /**
     * The seat's config dir, its two token files and the board's URL, without a `me.yml`.
     *
     * @param  string  $name  names the temp dir and the bearer, so two test classes never share either
     */
    private function seatTokens(string $name): void
    {
        $this->token = "tools-bearer-{$name}";
        $this->dir = sys_get_temp_dir()."/tools-{$name}-".uniqid();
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

    /**
     * @param  array<string, mixed>  $args  omitted from the request when empty
     * @return array{status: int, body: array<string, mixed>}
     */
    private function tool(string $tool, array $args = []): array
    {
        return $this->postToolCall((string) json_encode(['tool' => $tool] + ($args === [] ? [] : ['args' => $args])));
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function postToolCall(string $json): array
    {
        CallingSeatSeal::forANewServingProcess();
        $response = $this->call('POST', '/agent-tools/call', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
        ], $json);

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $response->getContent(), true);

        return ['status' => $response->status(), 'body' => $body];
    }

    /**
     * A card row as kanban's search answers it, on board 10.
     *
     * @return array<string, mixed>
     */
    private static function row(int $id, int $stage, ?int $lane, ?int $assignee, float $position, int $priority = 0): array
    {
        return [
            'id' => $id, 'board_id' => 10, 'swimlane_id' => $lane, 'workflow_stage_id' => $stage,
            'name' => "card {$id}", 'tags' => [], 'assigned_user_id' => $assignee, 'position' => $position,
            'priority' => $priority,
        ];
    }

    /**
     * Kanban's answer to a card write once the reads are faked: a create gets card 77, the read-back
     * of card 77 sits on lane 4 of `$boardId`, and any other write answers with card 42.
     */
    private static function cardWriteResponse(Request $request, int $boardId): PromiseInterface
    {
        if ($request->method() === 'POST') {
            return Http::response(['data' => ['id' => 77]], 201);
        }
        if ($request->method() === 'GET') {
            return Http::response(['data' => ['id' => 77, 'board_id' => $boardId, 'swimlane_id' => 4, 'assigned_user_id' => null]]);
        }

        return Http::response(['data' => ['id' => 42]]);
    }
}
