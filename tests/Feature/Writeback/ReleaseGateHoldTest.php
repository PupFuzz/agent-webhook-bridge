<?php

namespace Tests\Feature\Writeback;

use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Handlers\KanbanMoveCardHandler;
use App\Bridge\Handlers\KanbanPromoteReleasedHandler;
use App\Bridge\Support\AgentConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\KanbanCardStub;
use Tests\Support\PreloadStub;
use Tests\Support\PullRequestRepos;
use Tests\Support\ReleaseGateDeclarationStub;
use Tests\Support\ScopeLookupStub;
use Tests\TestCase;

/**
 * `ReleaseGateHold` (DL-507) on both routes that write the Released stage (53): the
 * `promote_on_release` sweep and the direct `merged_to_main` move. Each route is run with no
 * declaration (moves as before), a declaration (no Released write, an info line) and an
 * unmeasured declaration (no Released write, a paired log and alert).
 */
class ReleaseGateHoldTest extends TestCase
{
    use RefreshDatabase;

    private const ALERT_URL = 'http://127.0.0.1:9932/';

    private const RELEASED = 53;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/release-gate-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::ensureDirectoryExists($this->dir.'/github');
        config([
            'bridge.config_dir' => $this->dir,
            'bridge.secret_dir' => $this->dir,
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
        ]);
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'alert_channel' => ['url' => self::ALERT_URL],
            'mappings' => ['owner/repo' => [
                'board_id' => 8,
                'stages' => ['opened' => 50, 'merged' => 52, 'merged_to_main' => self::RELEASED],
                'promote_on_release' => true,
            ]],
        ]));
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        File::put($this->dir.'/github/token', 'ghp_read');
        chmod($this->dir.'/github/token', 0o600);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function routes(): array
    {
        return ['the promote_on_release sweep' => ['promote'], 'the direct merged_to_main move' => ['move']];
    }

    /**
     * Each way the declaration can go unmeasured: the route, GitHub's answers as
     * url => [body, status] (built into responses in the test, where the HTTP factory exists),
     * and the alert `reason` it is reported under.
     *
     * @return array<string, array{string, array<string, array{0: mixed, 1: int}>, string}>
     */
    public static function unmeasured(): array
    {
        $file = ReleaseGateDeclarationStub::fileUrl('owner/repo');
        $repo = 'https://api.github.com/repos/owner/repo';
        $cases = [
            'the file read is refused' => [[$file => [['message' => 'Resource not accessible by personal access token'], 403]], 'release_gate_read_refused'],
            '404, and the repo is not visible to this token' => [[$file => [[], 404], $repo => [[], 404]], 'release_gate_read_refused'],
            'the file is not a JSON object' => [[$file => ['not json', 200]], 'release_gate_declaration_unreadable'],
            'line_obligation is not a string' => [[$file => [['line_obligation' => true], 200]], 'release_gate_declaration_unreadable'],
            'line_obligation is empty' => [[$file => [['line_obligation' => ''], 200]], 'release_gate_declaration_unreadable'],
        ];
        $rows = [];
        foreach (['promote', 'move'] as $route) {
            foreach ($cases as $name => [$answers, $reason]) {
                $rows["{$route}: {$name}"] = [$route, $answers, $reason];
            }
        }

        return $rows;
    }

    #[DataProvider('routes')]
    public function test_a_repo_with_no_declaration_moves_to_released_as_before(string $route): void
    {
        $card = $this->runRoute($route, ReleaseGateDeclarationStub::absent());

        $this->assertSame(self::RELEASED, $card->cards[5]['workflow_stage_id']);
        Http::assertSent(fn (Request $r) => $r->url() === ReleaseGateDeclarationStub::fileUrl('owner/repo')
            && $r->hasHeader('Accept', 'application/vnd.github.raw+json'));
    }

    #[DataProvider('routes')]
    public function test_a_file_without_the_key_or_with_a_null_one_is_no_declaration(string $route): void
    {
        $card = $this->runRoute($route, ReleaseGateDeclarationStub::file(['dev_branch' => 'dev', 'line_obligation' => null]));

        $this->assertSame(self::RELEASED, $card->cards[5]['workflow_stage_id']);
        Http::assertSent(fn (Request $r) => $r->url() === ReleaseGateDeclarationStub::fileUrl('owner/repo'));
    }

    #[DataProvider('routes')]
    public function test_a_declaring_repo_gets_no_released_write_and_the_hold_says_so(string $route): void
    {
        Log::spy();

        $card = $this->runRoute($route, ReleaseGateDeclarationStub::declared());

        $this->assertNotSame(self::RELEASED, $card->cards[5]['workflow_stage_id']);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && ($r->data()['workflow_stage_id'] ?? null) === self::RELEASED);
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), self::ALERT_URL));
        Log::shouldHaveReceived('info')->withArgs(fn ($msg, $ctx = []) => ($ctx['catalog_id'] ?? null) === 'release_gate_hold.declared'
            && ($ctx['repo'] ?? null) === 'owner/repo')->once();
    }

    /** @param  array<string, array{0: mixed, 1: int}>  $answers */
    #[DataProvider('unmeasured')]
    public function test_an_unmeasured_declaration_gets_no_released_write_and_alerts(string $route, array $answers, string $reason): void
    {
        Log::spy();

        $card = $this->runRoute($route, array_map(fn (array $a) => Http::response($a[0], $a[1]), $answers));

        $this->assertNotSame(self::RELEASED, $card->cards[5]['workflow_stage_id']);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && ($r->data()['workflow_stage_id'] ?? null) === self::RELEASED);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), self::ALERT_URL) && ($r['reason'] ?? null) === $reason);
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx = []) => ($ctx['catalog_id'] ?? null) === 'release_gate_hold.unmeasured'
            && ($ctx['reason'] ?? null) === $reason)->once();
    }

    public function test_the_move_route_with_no_github_token_is_unmeasured(): void
    {
        File::delete($this->dir.'/github/token');
        config(['bridge.coord_credentials_path' => $this->dir.'/no-store.ini']);
        Log::spy();

        $card = $this->runRoute('move', []);

        $this->assertNotSame(self::RELEASED, $card->cards[5]['workflow_stage_id']);
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.github.com/'));
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), self::ALERT_URL) && ($r['reason'] ?? null) === 'release_gate_no_github_token');
    }

    /**
     * Each answer that must not settle the decision: the route, and GitHub's answers as
     * url => [body, status, headers].
     *
     * @return array<string, array{string, array<string, array{mixed, int, array<string, string>}>}>
     */
    public static function transient(): array
    {
        $file = ReleaseGateDeclarationStub::fileUrl('owner/repo');
        $repo = 'https://api.github.com/repos/owner/repo';
        $limited = [['message' => 'API rate limit exceeded'], 403, ['X-RateLimit-Remaining' => '0']];
        $answers = [
            'a 502 on the file read' => [$file => [[], 502, []]],
            'a 403 rate limit on the file read' => [$file => $limited],
            'a 403 rate limit on the repo read after a 404' => [$file => [[], 404, []], $repo => $limited],
        ];
        $cases = [];
        foreach (self::routes() as $routeName => [$route]) {
            foreach ($answers as $answerName => $answer) {
                $cases["{$routeName}, {$answerName}"] = [$route, $answer];
            }
        }

        return $cases;
    }

    /**
     * A transient answer propagates, so the owed write retries the decision rather than settling it.
     *
     * @param  array<string, array{mixed, int, array<string, string>}>  $answers
     */
    #[DataProvider('transient')]
    public function test_a_transient_github_answer_throws_and_writes_nothing(string $route, array $answers): void
    {
        $this->expectException(RequestException::class);

        try {
            $this->runRoute($route, array_map(fn (array $a) => Http::response(...$a), $answers));
        } finally {
            Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
            Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), self::ALERT_URL));
        }
    }

    /** The hold is about Released alone: a merge into the integration branch never reads the file. */
    public function test_a_merge_into_the_integration_branch_does_not_ask(): void
    {
        $card = new KanbanCardStub([5 => self::row(50)]);
        Http::fake(ScopeLookupStub::onMappedBoard(8) + $this->kanbanStubs($card));

        $this->handleMove('merged');

        $this->assertSame(52, $card->cards[5]['workflow_stage_id']);
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.github.com/'));
    }

    /** @param  array<string, mixed>  $github */
    private function runRoute(string $route, array $github): KanbanCardStub
    {
        $card = new KanbanCardStub([5 => self::row($route === 'promote' ? 52 : 50)]);
        $sweep = [
            '*/tasks/search.json*' => Http::response(['data' => [self::row(52)], 'links' => ['next' => null]]),
            'https://api.github.com/repos/owner/repo/pulls/100' => Http::response(PullRequestRepos::same(['merged' => true, 'merge_commit_sha' => 'SHA5', 'state' => 'closed', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/compare/SHA5...main' => Http::response(['status' => 'ahead']),
        ];
        Http::fake($github + ($route === 'promote' ? $sweep : ScopeLookupStub::onMappedBoard(8)) + $this->kanbanStubs($card));

        if ($route === 'promote') {
            (new KanbanPromoteReleasedHandler)->handle(
                ReactionTarget::make('kanban_promote_released', 'owner/repo', payload: ['repo' => 'owner/repo']),
                self::agent(),
            );
        } else {
            $this->handleMove('merged_to_main');
        }

        return $card;
    }

    /** @return array<string, mixed> */
    private function kanbanStubs(KanbanCardStub $card): array
    {
        return [self::ALERT_URL.'*' => Http::response(['ok' => true])]
            + PreloadStub::stub(8, [50 => 1, 52 => 2, self::RELEASED => 3])
            + $card->stub();
    }

    private function handleMove(string $outcome): void
    {
        (new KanbanMoveCardHandler)->handle(
            ReactionTarget::make('kanban_move_card', '5', payload: [
                'card_id' => 5, 'repo' => 'owner/repo', 'outcome' => $outcome,
                'stamp_pr' => 100, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/100',
            ]),
            self::agent(),
        );
    }

    /** @return array<string, mixed> */
    private static function row(int $stage): array
    {
        return [
            'id' => 5, 'board_id' => 8, 'workflow_stage_id' => $stage, 'block_reason' => null, 'tags' => [],
            'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100'],
        ];
    }

    private static function agent(): AgentConfig
    {
        return AgentConfig::fromArray('prod-agent', ['identity' => ['kanban_user_id' => 1], 'subscriptions' => []]);
    }
}
