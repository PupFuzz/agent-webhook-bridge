<?php

namespace Tests\Feature\Writeback;

use App\Bridge\Classifiers\GitHubPrCardMoveClassifier;
use App\Bridge\Dispatch\Actor;
use App\Bridge\Dispatch\ClassifyContext;
use App\Bridge\Handlers\KanbanBlockReasonHandler;
use App\Bridge\Handlers\KanbanMoveCardHandler;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Writeback\RevertSource;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\KanbanCardStub;
use Tests\Support\KanbanMoveCardTestCase;
use Tests\Support\PullRequestRepos;
use Tests\Support\ScopeLookupStub;

/**
 * What GitHub's Revert button does to the card the reverted branch names: the button pushes a branch
 * to this repository and a pull request is opened from it. Pull request 12 is the original, 13 its
 * revert and 14 the revert under test.
 */
class RevertedPullRequestCardTest extends KanbanMoveCardTestCase
{
    private const BACKLOG = 46;

    private const SHIPPED = 52;

    private const PULLS = 'https://api.github.com/repos/owner/repo/pulls/';

    protected function setUp(): void
    {
        parent::setUp();
        File::ensureDirectoryExists($this->dir.'/github');
        File::put($this->dir.'/github/token', 'ghp_read');
        chmod($this->dir.'/github/token', 0o600);
    }

    /** @return array<string, array{0: string, 1: string, 2: int, 3: list<int>}> */
    public static function reverts(): array
    {
        $revert = ['revert-12-card-5-x', 'Revert "work (closes card#5)"'];
        $reapply = ['revert-13-revert-12-card-5-x', 'Revert "Revert "work (closes card#5)""'];

        return [
            'a revert leaves a shipped card alone' => [...$revert, self::SHIPPED, []],
            'a revert takes a card somebody moved back to review' => [...$revert, self::BACKLOG, [49, 50]],
            'a revert of the revert leaves a shipped card alone' => [...$reapply, self::SHIPPED, []],
            'a revert of the revert takes a card somebody moved back to review' => [...$reapply, self::BACKLOG, [49, 50]],
        ];
    }

    /** @param  list<int>  $stages  the stages the card is moved to, in order */
    #[DataProvider('reverts')]
    public function test_a_revert_moves_its_card_only_forward(string $branch, string $title, int $stage, array $stages): void
    {
        $card = $this->cardAt($stage);
        $this->fakePulls('same');

        $this->push($branch);
        $this->open($branch, $title);

        $this->assertSame(array_map(fn (int $id): array => ['workflow_stage_id' => $id], $stages), $card->patchesTo(5));
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function foreignReverts(): array
    {
        $rows = [];
        foreach (['a fork' => 'fork', 'a deleted fork' => 'deletedFork'] as $name => $origin) {
            $rows["a revert of {$name}"] = [$origin, 'revert-12-card-5-x', 'Revert "work (closes card#5)"'];
            $rows["a revert of {$name}, its branch gone"] = [$origin, 'revert-12', 'Revert "work (closes card#5)"'];
            $rows["a revert of a revert of {$name}"] = [$origin, 'revert-13-revert-12-card-5-x', 'Revert "Revert "work (closes card#5)""'];
            $rows["a revert of a revert of {$name}, titled as git does"] = [$origin, 'revert-13-revert-12-card-5-x', 'Reapply "work (closes card#5)"'];
        }

        return $rows;
    }

    #[DataProvider('foreignReverts')]
    public function test_a_revert_of_a_strangers_pull_request_writes_nothing(string $origin, string $branch, string $title): void
    {
        $card = $this->cardAt(self::BACKLOG);
        $this->fakePulls($origin);
        Log::spy();

        $this->push($branch);
        $this->open($branch, $title);
        $this->open($branch, $title, ['draft' => true]);
        $this->deliverPull('converted_to_draft', $branch, $title, ['draft' => true]);
        $this->deliverPull('closed', $branch, $title, ['merged' => true]);

        $this->assertSame([], $card->patchesTo(5));
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), 'https://kanban.example.com/'));
        Http::assertSent(fn (Request $r) => $this->isAlertPush($r) && $r['reason'] === 'revert_of_fork' && $r['card_id_withheld'] === true);
        $this->assertRefusalLogged('revert_of_fork');
    }

    public function test_a_draft_revert_of_our_own_pull_request_still_marks_its_card(): void
    {
        $card = $this->cardAt(50);
        $this->fakePulls('same');

        $this->deliverPull('converted_to_draft', 'revert-12-card-5-x', 'Revert "work"', ['draft' => true]);

        $this->assertArrayHasKey('block_reason', $card->patchesTo(5)[0] ?? []);
    }

    public function test_a_branch_that_is_no_revert_asks_github_nothing(): void
    {
        $card = $this->cardAt(self::BACKLOG);
        Http::fake([self::PULLS.'*' => Http::response([], 500)]);

        foreach (['card-5-x', 'revert/card-5-x', 'revert-card-5-x'] as $branch) {
            $this->push($branch);
            $this->open($branch, 'work');
        }

        $this->assertNotSame([], $card->patchesTo(5));
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.github.com/'));
    }

    public function test_a_chain_of_reverts_longer_than_the_bound_writes_nothing(): void
    {
        $card = $this->cardAt(self::BACKLOG);
        $this->fakeChain('revert-10');
        Log::spy();

        $this->push('revert-20-card-5-x');

        $this->assertSame([], $card->patchesTo(5));
        $this->assertRefusalLogged('revert_chain_too_long');
    }

    public function test_a_chain_of_reverts_at_the_bound_is_followed_to_our_own_pull_request(): void
    {
        $card = $this->cardAt(self::BACKLOG);
        $this->fakeChain('card-5-x');

        $this->push('revert-20-card-5-x');

        $this->assertSame([['workflow_stage_id' => 49]], $card->patchesTo(5));
    }

    public function test_a_reverted_pull_request_github_does_not_show_writes_nothing_and_says_so(): void
    {
        $card = $this->cardAt(self::BACKLOG);
        Http::fake([self::PULLS.'12' => Http::response(['message' => 'Not Found'], 404)]);
        Log::spy();

        $this->push('revert-12-card-5-x');

        $this->assertSame([], $card->patchesTo(5));
        $this->assertRefusalLogged('revert_source_read_refused');
    }

    public function test_an_install_without_a_github_token_writes_nothing_and_says_so(): void
    {
        $card = $this->cardAt(self::BACKLOG);
        File::delete($this->dir.'/github/token');
        config(['bridge.coord_credentials_path' => $this->dir.'/no-store.ini']);
        Log::spy();

        $this->push('revert-12-card-5-x');

        $this->assertSame([], $card->patchesTo(5));
        $this->assertRefusalLogged('revert_source_no_github_token');
    }

    /** @return array<string, array{0: int, 1: array<string, string>}> */
    public static function passingFailures(): array
    {
        return ['a 502' => [502, []], 'a 429' => [429, []], 'a 403 rate limit' => [403, ['X-RateLimit-Remaining' => '0']]];
    }

    /**
     * The owed-write queue keeps a write whose handler throws and runs it again.
     *
     * @param  array<string, string>  $headers
     */
    #[DataProvider('passingFailures')]
    public function test_a_read_that_fails_for_a_while_throws_and_the_retry_moves_the_card(int $status, array $headers): void
    {
        $card = $this->cardAt(self::BACKLOG);
        Http::fake([self::PULLS.'12' => Http::sequence()->push([], $status, $headers)->push(PullRequestRepos::same(['merged' => true, 'head' => ['ref' => 'card-5-x']]))]);

        try {
            $this->push('revert-12-card-5-x');
            $this->fail('the write has to stay owed');
        } catch (RequestException) {
            $this->assertSame([], $card->patchesTo(5));
        }
        $this->push('revert-12-card-5-x');

        $this->assertSame([['workflow_stage_id' => 49]], $card->patchesTo(5));
    }

    private function cardAt(int $stage): KanbanCardStub
    {
        $this->writeWritebackWithAlert(['started' => 49, 'opened' => 50, 'merged' => self::SHIPPED], ['started_from_stages' => [self::BACKLOG], 'draft_overlay' => true]);
        $card = $this->stubCard5(
            ['workflow_stage_id' => $stage, 'payload' => ['pr_number' => 12, 'pr_url' => 'https://github.com/owner/repo/pull/12']],
            preloadStages: [self::BACKLOG => 1] + self::STAGE_ORDER,
        );
        Http::fake(ScopeLookupStub::onMappedBoard(8) + ['*/comments.json*' => Http::response(['data' => []])]);

        return $card;
    }

    /** @param  string  $origin  the {@see PullRequestRepos} shape of the original pull request */
    private function fakePulls(string $origin): void
    {
        Http::fake([
            self::PULLS.'12' => Http::response(PullRequestRepos::$origin(['merged' => true, 'head' => ['ref' => 'card-5-x']])),
            self::PULLS.'13' => Http::response(PullRequestRepos::same(['merged' => true, 'head' => ['ref' => 'revert-12-card-5-x']])),
        ]);
    }

    /** Pull request 20 and the ones below it, each a revert of the next, for as many as are read; the last has branch `$last`. */
    private function fakeChain(string $last): void
    {
        $end = 21 - RevertSource::MAX_READS;
        foreach (range(20, $end) as $number) {
            $branch = $number === $end ? $last : 'revert-'.($number - 1);
            Http::fake([self::PULLS.$number => Http::response(PullRequestRepos::same(['merged' => true, 'head' => ['ref' => $branch]]))]);
        }
    }

    private function assertRefusalLogged(string $reason): void
    {
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => ($context['catalog_id'] ?? null) === 'revert_source_guard.refused'
            && $context['reason'] === $reason && $context['card_id'] === 5)->atLeast()->once();
    }

    private function push(string $branch): void
    {
        $this->deliver('push', ['created' => true, 'ref' => "refs/heads/{$branch}"]);
    }

    /** @param  array<string, mixed>  $pull */
    private function open(string $branch, string $title, array $pull = []): void
    {
        $this->deliverPull('opened', $branch, $title, $pull);
    }

    /** @param  array<string, mixed>  $pull */
    private function deliverPull(string $action, string $branch, string $title, array $pull = []): void
    {
        $this->deliver("pull_request.{$action}", ['pull_request' => PullRequestRepos::same($pull + [
            'number' => 14, 'title' => $title, 'html_url' => 'https://github.com/owner/repo/pull/14',
            'head' => ['ref' => $branch], 'base' => ['ref' => 'dev'], 'merged' => false,
        ])]);
    }

    /** @param  array<string, mixed>  $payload */
    private function deliver(string $eventType, array $payload): void
    {
        $agent = AgentConfig::fromArray('prod-agent', ['identity' => ['kanban_user_id' => 1], 'subscriptions' => []]);
        $result = (new GitHubPrCardMoveClassifier)->classify(new ClassifyContext($eventType, $payload, new Actor('999'), 'github', 'owner/repo', $agent));
        $handlers = ['kanban_move_card' => KanbanMoveCardHandler::class, 'kanban_block_reason' => KanbanBlockReasonHandler::class];
        foreach ($result->targets as $target) {
            (new $handlers[$target->handler])->handle($target, $agent);
        }
    }
}
