<?php

namespace Tests\Feature\Writeback;

use App\Bridge\Classifiers\GitHubPrCardMoveClassifier;
use App\Bridge\Handlers\KanbanBlockReasonHandler;
use App\Bridge\Scheduling\Handlers\OwedWriteRetryJob;
use App\Bridge\Support\ClassifierResolver;
use App\Bridge\Support\HandlerRegistry;
use App\Bridge\Writeback\OwedWriteQueue;
use App\Models\AgentDispatch;
use App\Models\WebhookEvent;
use App\Models\WritebackOwedWrite;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\KanbanCardStub;
use Tests\Support\PreloadStub;
use Tests\Support\PullRequestRepos;
use Tests\Support\ReleaseGateDeclarationStub;
use Tests\TestCase;

/**
 * One GitHub event that asks for several board changes, sent through the webhook route, when one of
 * them fails. Cards 5 and 6 carry DL-42; card 7 is shipped and waits for a release.
 */
class SeveralWritesOfOneEventTest extends TestCase
{
    use RefreshDatabase;

    private const IN_PROGRESS = 49;

    private const REVIEW = 50;

    private const SHIPPED = 52;

    private const RELEASED = 53;

    private const MOVE = ['workflow_stage_id' => self::REVIEW];

    private const BLOCK = ['block_reason' => KanbanBlockReasonHandler::MARKER];

    private string $dir;

    private KanbanCardStub $cards;

    /** @var array<string, int> "METHOD url-end" => the status its next request is answered with, once */
    private array $failures = [];

    private string $failureBody = '{"message":"Server Error"}';

    private int $deliveries = 0;

    protected function setUp(): void
    {
        parent::setUp();
        ClassifierResolver::flush();
        $this->dir = sys_get_temp_dir().'/several-writes-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::ensureDirectoryExists($this->dir.'/github');
        File::put($this->dir.'/github/webhook-secret-scope-owner%2Frepo', 'hook-secret');
        File::put($this->dir.'/github/token', 'gh-read');
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');
        foreach (File::allFiles($this->dir) as $file) {
            chmod($file->getPathname(), 0o600);
        }
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => [
                'board_id' => 8,
                'stages' => ['opened' => self::REVIEW, 'merged' => self::SHIPPED, 'merged_to_main' => self::RELEASED],
                'draft_overlay' => true,
                'promote_on_release' => true,
            ]],
        ]));
        File::put($this->dir.'/prod-agent.yml', "subscriptions:\n  - provider: github\n    scopes: [owner/repo]\n"
            ."classifier:\n  class: '".GitHubPrCardMoveClassifier::class."'\n");
        config([
            'bridge.secret_dir' => $this->dir,
            'bridge.config_dir' => $this->dir,
            'bridge.state_dir' => $this->dir.'/state',
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
        ]);

        $card = static fn (int $id, int $stage, array $payload = []): array => ['id' => $id, 'board_id' => 8, 'workflow_stage_id' => $stage, 'block_reason' => null, 'tags' => [], 'payload' => $payload];
        $ours = ['pr_number' => 14, 'pr_url' => 'https://github.com/owner/repo/pull/14'];
        $this->cards = new KanbanCardStub([
            5 => $card(5, self::IN_PROGRESS, $ours),
            6 => $card(6, self::IN_PROGRESS, $ours),
            7 => $card(7, self::SHIPPED, ['pr_url' => 'https://github.com/owner/repo/pull/100']),
        ]);
        $this->fakeUpstreams();
    }

    protected function tearDown(): void
    {
        ClassifierResolver::flush();
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_when_all_goes_well_every_write_lands_and_none_stays_owed(): void
    {
        $this->assertSame(200, $this->openDecision(['draft' => true]));

        $this->assertSame([self::MOVE, self::BLOCK], $this->cards->appliedPatchesTo(5));
        $this->assertSame([self::MOVE, self::BLOCK], $this->cards->appliedPatchesTo(6));
        $this->assertSame([], $this->owed());
    }

    public function test_a_failed_move_does_not_stop_the_other_card_of_the_decision_and_is_retried(): void
    {
        $this->failures = ['PATCH /tasks/5.json' => 502];

        $this->assertSame(500, $this->openDecision());

        $this->assertSame([self::MOVE], $this->cards->appliedPatchesTo(6));
        $this->assertSame(['kanban_move_card 5'], $this->owed());
        $this->assertNull(AgentDispatch::query()->sole()->processed_at);

        $this->sweep();
        $this->assertSame([self::MOVE], $this->cards->appliedPatchesTo(5));
        $this->assertSame([], $this->owed());
    }

    public function test_a_rate_limited_move_does_not_stop_the_other_card_and_the_delivery_answers_200(): void
    {
        $this->failures = ['PATCH /tasks/5.json' => 429];

        $this->assertSame(200, $this->openDecision());

        $this->assertSame([self::MOVE], $this->cards->appliedPatchesTo(6));
        $this->assertSame(['kanban_move_card 5'], $this->owed());
        $this->assertNotNull(AgentDispatch::query()->sole()->processed_at);
    }

    /** @return array<string, array{0: int, 1: int}> */
    public static function failedMoves(): array
    {
        return ['a server error' => [502, 500], 'a rate limit' => [429, 200]];
    }

    /**
     * A card with a block is not moved, so a block that landed before the retry of the move would
     * have that move refused for good.
     */
    #[DataProvider('failedMoves')]
    public function test_the_block_of_a_draft_waits_for_the_failed_move_of_its_card_and_lands_after_it(int $failure, int $answer): void
    {
        $this->failures = ['PATCH /tasks/5.json' => $failure];

        $this->assertSame($answer, $this->deliverPull('opened', ['title' => 'work', 'head' => ['ref' => 'card-5-x'], 'draft' => true]));
        $this->assertSame([], $this->cards->appliedPatchesTo(5));
        $this->assertSame(['kanban_move_card 5', 'kanban_block_reason 5'], $this->owed());

        $this->travel(OwedWriteQueue::BASE_BACKOFF_S + 1)->seconds();
        $this->sweep();
        $this->assertSame([self::MOVE, self::BLOCK], $this->cards->appliedPatchesTo(5));
        $this->assertSame([], $this->owed());
    }

    /** @return array<string, array{0: list<array{0: string, 1: int, 2: bool}>, 1: int}> */
    public static function eventsBeforeTheMerge(): array
    {
        $rows = [];
        foreach (['a server error' => 502, 'a rate limit' => 429] as $name => $failure) {
            $rows["the draft is reopened, {$name}"] = [[['reopened', 14, true], ['ready_for_review', 14, false]], $failure];
            $rows["a second pull request is opened, {$name}"] = [[['opened', 15, false], ['ready_for_review', 14, false]], $failure];
            $rows["the draft is made ready, {$name}"] = [[['ready_for_review', 14, false]], $failure];
        }

        return $rows;
    }

    /**
     * The block of the draft has to be gone before the move of the merge, or that move is refused.
     *
     * @param  list<array{0: string, 1: int, 2: bool}>  $events  action, pull request and draft state; the first one fails
     */
    #[DataProvider('eventsBeforeTheMerge')]
    public function test_a_merge_ships_the_card_of_a_draft_whose_earlier_write_failed(array $events, int $failure): void
    {
        $pull = ['title' => 'work (closes card#5)', 'head' => ['ref' => 'card-5-x']];
        $this->deliverPull('opened', $pull + ['draft' => true]);
        $this->deliverPull('closed', $pull + ['draft' => true]);
        $this->assertSame([self::MOVE, self::BLOCK], $this->cards->appliedPatchesTo(5));

        $this->failures = ['GET /tasks/5.json' => $failure];
        foreach ($events as [$action, $number, $draft]) {
            $this->deliverPull($action, $pull + ['number' => $number, 'draft' => $draft]);
        }
        $this->assertSame([], $this->failures);
        $this->deliverPull('closed', $pull + ['merged' => true]);

        $this->travel(OwedWriteQueue::BASE_BACKOFF_S + 1)->seconds();
        $this->sweep();

        $this->assertSame(['workflow_stage_id' => self::SHIPPED], array_last($this->cards->appliedPatchesTo(5)));
        $this->assertSame([], $this->owed());
    }

    public function test_a_block_recorded_after_a_concurrent_pass_applied_its_move_is_applied_by_the_same_delivery(): void
    {
        config(['bridge.jobs.enabled' => false]);
        WritebackOwedWrite::creating(function (WritebackOwedWrite $row): void {
            if ($row->handler === 'kanban_block_reason') {
                $this->sweep();
            }
        });

        try {
            $this->assertSame(200, $this->deliverPull('opened', ['title' => 'work', 'head' => ['ref' => 'card-5-x'], 'draft' => true]));
        } finally {
            WritebackOwedWrite::flushEventListeners();
        }

        $this->assertSame([self::MOVE, self::BLOCK], $this->cards->appliedPatchesTo(5));
        $this->assertSame([], $this->owed());
    }

    public function test_the_release_scan_runs_although_the_move_of_a_reapply_into_main_failed(): void
    {
        $this->failures = ['GET /pulls/13' => 502];

        $this->assertSame(500, $this->deliverPull('closed', [
            'title' => 'Reapply "work (closes card#5)"', 'merged' => true,
            'head' => ['ref' => 'revert-13-revert-12-card-5-x'], 'base' => ['ref' => 'main'],
        ]));

        $this->assertSame(['kanban_move_card 5'], $this->owed());
        $this->assertSame([['workflow_stage_id' => self::RELEASED]], $this->cards->appliedPatchesTo(7));

        $this->sweep();
        $this->assertSame([['workflow_stage_id' => self::RELEASED]], $this->cards->appliedPatchesTo(5));
    }

    public function test_a_replay_after_a_partial_success_repeats_no_write_that_landed(): void
    {
        $this->failures = ['PATCH /tasks/5.json' => 502];
        $this->assertSame(500, $this->openDecision(['draft' => true]));
        $this->assertSame([self::MOVE, self::BLOCK], $this->cards->appliedPatchesTo(6));

        $this->artisan('bridge:replay', ['id' => WebhookEvent::query()->sole()->id])->assertSuccessful();

        $this->assertSame([self::MOVE, self::BLOCK], $this->cards->appliedPatchesTo(6));
        $this->assertSame([self::MOVE, self::BLOCK], $this->cards->appliedPatchesTo(5));
        $this->assertSame([], $this->owed());
        $this->assertNotNull(AgentDispatch::query()->sole()->processed_at);
    }

    public function test_the_first_failure_is_the_answer_and_a_further_one_is_logged_without_its_secret(): void
    {
        $this->failures = ['PATCH /tasks/5.json' => 502, 'PATCH /tasks/6.json' => 503];
        $this->failureBody = 'proxy https://svc:hunter2-secret@proxy.internal/ refused'; // gitleaks:allow — test fixture
        $logged = [];
        Log::listen(function (MessageLogged $e) use (&$logged): void {
            $logged[] = ['message' => $e->message] + $e->context;
        });
        $this->withoutExceptionHandling();

        try {
            $this->openDecision();
            $this->fail('the delivery has to fail');
        } catch (RequestException $e) {
            $this->assertSame(502, $e->response->status());
        }

        $further = array_values(array_filter($logged, static fn (array $line): bool => str_contains($line['message'], 'a further durable write')));
        $this->assertCount(1, $further);
        $this->assertSame(['kanban_move_card', '6', 503], [$further[0]['handler'], $further[0]['target_id'], $further[0]['status']]);
        $this->assertStringNotContainsString('hunter2-secret', (string) json_encode($logged));
        $this->assertSame(['kanban_move_card 5', 'kanban_move_card 6'], $this->owed());
    }

    public function test_a_write_that_cannot_be_recorded_fails_the_delivery_and_keeps_the_ones_recorded_before_it(): void
    {
        WritebackOwedWrite::creating(static function (WritebackOwedWrite $row): void {
            if ($row->target_id === '6') {
                throw new RuntimeException('the database went away');
            }
        });

        try {
            $this->assertSame(500, $this->openDecision());
        } finally {
            WritebackOwedWrite::flushEventListeners();
        }

        $this->assertSame(['kanban_move_card 5'], $this->owed());
        $this->sweep();
        $this->assertSame([self::MOVE], $this->cards->appliedPatchesTo(5));
    }

    /** @param  array<string, mixed>  $pull */
    private function openDecision(array $pull = []): int
    {
        return $this->deliverPull('opened', $pull + ['title' => 'DL-42 work', 'head' => ['ref' => 'card-5-x']]);
    }

    /** @param  array<string, mixed>  $pull */
    private function deliverPull(string $action, array $pull): int
    {
        $body = (string) json_encode([
            'action' => $action,
            'pull_request' => PullRequestRepos::same($pull + [
                'number' => 14, 'html_url' => 'https://github.com/owner/repo/pull/14',
                'merged' => false, 'draft' => false, 'base' => ['ref' => 'dev'],
            ]),
            'repository' => ['full_name' => 'owner/repo'],
            'sender' => ['id' => 99, 'login' => 'someone'],
        ]);

        return $this->call('POST', '/webhooks/github?b=owner/repo', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'hook-secret'),
            'HTTP_X_GITHUB_DELIVERY' => 'several-'.(++$this->deliveries),
            'HTTP_X_GITHUB_EVENT' => 'pull_request',
        ], $body)->status();
    }

    private function fakeUpstreams(): void
    {
        $github = 'https://api.github.com/repos/owner/repo';
        $merged = static fn (string $branch): array => PullRequestRepos::same(['merged' => true, 'merge_commit_sha' => 'SHA', 'state' => 'closed', 'head' => ['ref' => $branch], 'base' => ['ref' => 'dev']]);

        Http::fake([
            '*by-ref*' => Http::response(['data' => [['id' => 5], ['id' => 6]]]),
            '*/tasks/search.json*' => fn (Request $request) => Http::response(['data' => $this->search($request), 'links' => ['next' => null]]),
            '*/comments.json*' => Http::response(['data' => []]),
        ] + array_map($this->failingFirst(...), $this->cards->stub())
            + PreloadStub::stub(8, [self::IN_PROGRESS => 1, self::REVIEW => 2, self::SHIPPED => 3, self::RELEASED => 4])
            + ReleaseGateDeclarationStub::absent() + [
                "{$github}/pulls/12" => Http::response($merged('card-5-x')),
                "{$github}/pulls/13" => $this->failingFirst(static fn () => Http::response($merged('revert-12-card-5-x'))),
                "{$github}/pulls/100" => Http::response($merged('card-7-x')),
                "{$github}/compare/SHA...main" => Http::response(['status' => 'ahead']),
            ]);
    }

    /** The answer `$stub` gives, unless this request is to fail. Laravel asks every stub, so a failure has to keep the card's from running. */
    private function failingFirst(Closure $stub): Closure
    {
        return function (Request $request) use ($stub): mixed {
            foreach ($this->failures as $where => $status) {
                [$method, $path] = explode(' ', $where);
                if ($request->method() === $method && str_ends_with($request->url(), $path)) {
                    unset($this->failures[$where]);

                    return Http::response($this->failureBody, $status);
                }
            }

            return $stub($request);
        };
    }

    /** @return list<array<string, mixed>> the one card the query names, or the whole board */
    private function search(Request $request): array
    {
        return preg_match('/(?<![a-z_])id=(\d+)/', urldecode($request->url()), $m) === 1
            ? [$this->cards->cards[(int) $m[1]]]
            : array_values($this->cards->cards);
    }

    /** One pass of the retry job. */
    private function sweep(): void
    {
        OwedWriteRetryJob::queueFor($this->app->make(HandlerRegistry::class))->sweep(OwedWriteRetryJob::MAX_SUBJECTS_PER_PASS);
    }

    /** @return list<string> */
    private function owed(): array
    {
        return WritebackOwedWrite::query()->orderBy('id')->get()->map(static fn (WritebackOwedWrite $row): string => "{$row->handler} {$row->target_id}")->all();
    }
}
