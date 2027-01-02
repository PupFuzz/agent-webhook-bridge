<?php

namespace Tests\Feature\Writeback;

use App\Bridge\Classifiers\GitHubPrCardMoveClassifier;
use App\Bridge\Dispatch\Actor;
use App\Bridge\Dispatch\ClassifyContext;
use App\Bridge\Handlers\KanbanMoveCardHandler;
use App\Bridge\Support\AgentConfig;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\KanbanMoveCardTestCase;
use Tests\Support\PullRequestRepos;
use Tests\Support\ScopeLookupStub;

/**
 * What GitHub's Revert button does to the card the reverted branch names: the button pushes a branch
 * to this repository and a pull request is opened from it.
 */
class RevertedPullRequestCardTest extends KanbanMoveCardTestCase
{
    private const BACKLOG = 46;

    private const SHIPPED = 52;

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
        $this->writeWriteback(['started' => 49, 'opened' => 50, 'merged' => self::SHIPPED], ['started_from_stages' => [self::BACKLOG]]);
        $card = $this->stubCard5(
            ['workflow_stage_id' => $stage, 'payload' => ['pr_number' => 12, 'pr_url' => 'https://github.com/owner/repo/pull/12']],
            preloadStages: [self::BACKLOG => 1] + self::STAGE_ORDER,
        );
        Http::fake(ScopeLookupStub::onMappedBoard(8) + ['*/comments.json*' => Http::response(['data' => []])]);

        $this->deliver('push', ['created' => true, 'ref' => "refs/heads/{$branch}"]);
        $this->deliver('pull_request.opened', ['pull_request' => PullRequestRepos::same([
            'number' => 14, 'title' => $title, 'html_url' => 'https://github.com/owner/repo/pull/14',
            'head' => ['ref' => $branch], 'base' => ['ref' => 'dev'], 'merged' => false,
        ])]);

        $this->assertSame(array_map(fn (int $id): array => ['workflow_stage_id' => $id], $stages), $card->patchesTo(5));
    }

    /** @param  array<string, mixed>  $payload */
    private function deliver(string $eventType, array $payload): void
    {
        $agent = AgentConfig::fromArray('prod-agent', ['identity' => ['kanban_user_id' => 1], 'subscriptions' => []]);
        $result = (new GitHubPrCardMoveClassifier)->classify(new ClassifyContext($eventType, $payload, new Actor('999'), 'github', 'owner/repo', $agent));
        foreach ($result->targets as $target) {
            (new KanbanMoveCardHandler)->handle($target, $agent);
        }
    }
}
