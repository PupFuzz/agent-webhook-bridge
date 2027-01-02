<?php

namespace Tests\Feature\Writeback;

use App\Bridge\Adapters\EventDto;
use App\Bridge\Classifiers\GitHubPrCardMoveClassifier;
use App\Bridge\Support\HandlerRegistry;
use App\Bridge\Writeback\PullRequestOrigin;
use App\Models\AgentDispatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\HandlerRecorder;
use Tests\Fixtures\RecordingDurableHandler;
use Tests\Support\DispatchHarness;
use Tests\Support\PullRequestRepos;
use Tests\TestCase;

/**
 * A `pull_request` delivery whose head repository is not the base repository changes nothing on a
 * board. Every row is delivered twice, from this repository and from a fork, so that a row which
 * would do nothing anyway cannot pass.
 */
class ForkPullRequestEventTest extends TestCase
{
    use DispatchHarness;
    use RefreshDatabase;

    private const REPO = 'owner/repo';

    private HandlerRegistry $handlers;

    /** Every pull request event that leads to a write, with the handlers it reaches from this repository. */
    private const EVENTS = [
        'opened, the branch names the card' => ['opened', ['head' => ['ref' => 'card-5-x']], ['kanban_move_card']],
        'opened, the title names the card' => ['opened', ['title' => 'work (card#5)'], ['kanban_move_card']],
        'reopened' => ['reopened', ['head' => ['ref' => 'card-5-x']], ['kanban_move_card']],
        'opened as a draft' => ['opened', ['head' => ['ref' => 'card-5-x'], 'draft' => true], ['kanban_block_reason', 'kanban_move_card']],
        'converted to draft' => ['converted_to_draft', ['head' => ['ref' => 'card-5-x'], 'draft' => true], ['kanban_block_reason']],
        'ready for review' => ['ready_for_review', ['head' => ['ref' => 'card-5-x']], ['kanban_block_reason']],
        'merged to dev' => ['closed', ['title' => 'work (closes card#5)', 'merged' => true], ['kanban_move_card']],
        'merged to dev from the card\'s branch, closing nothing' => ['closed', ['head' => ['ref' => 'card-5-x'], 'merged' => true], ['github_pr_correlation_comment']],
        'merged to main' => ['closed', ['title' => 'work (closes card#5)', 'merged' => true, 'base' => ['ref' => 'main']], ['kanban_move_card', 'kanban_promote_released']],
        'dependabot branch, opened' => ['opened', ['head' => ['ref' => 'dependabot/npm/x-2']], ['kanban_dependabot_card']],
        'dependabot branch, closed without merging' => ['closed', ['head' => ['ref' => 'dependabot/npm/x-2']], ['kanban_dependabot_card']],
        'dependabot branch, retitled' => ['edited', ['head' => ['ref' => 'dependabot/npm/x-2'], 'title' => 'Bump x to 2'], ['kanban_dependabot_card']],
    ];

    /** @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: list<string>}> */
    public static function events(): array
    {
        $rows = [];
        foreach (self::EVENTS as $name => [$action, $pull, $handlers]) {
            $rows["{$name} (fork)"] = ['fork', $action, $pull, $handlers];
            $rows["{$name} (deleted fork)"] = ['deletedFork', $action, $pull, $handlers];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $pull
     * @param  list<string>  $handlers
     */
    #[DataProvider('events')]
    public function test_a_fork_changes_nothing_and_the_same_event_from_this_repository_still_writes(string $origin, string $action, array $pull, array $handlers): void
    {
        $this->install();
        $pull += ['number' => 77, 'title' => 'work', 'html_url' => 'https://github.com/owner/repo/pull/77', 'merged' => false, 'draft' => false];
        $pull['head'] ??= ['ref' => 'patch-1'];
        $pull['base'] ??= ['ref' => 'dev'];

        $this->deliver('same', $action, PullRequestRepos::same($pull));
        $this->deliver('fork', $action, PullRequestRepos::$origin($pull));

        // The recorder holds what both deliveries ran, so a fork that wrote would add to it.
        $this->assertEqualsCanonicalizing($handlers, HandlerRecorder::$calls);
        [$same, $fork] = AgentDispatch::query()->orderBy('id')->get()->all();
        $this->assertSame(AgentDispatch::OUTCOME_DELIVERED, $same->outcome);
        $this->assertSame(AgentDispatch::OUTCOME_DROPPED, $fork->outcome);
        $this->assertSame(PullRequestOrigin::IGNORED, $fork->reason);
    }

    /** A mapping with every opt-in on, and a recorder in place of each handler that writes. */
    private function install(): void
    {
        File::put($this->dir.'/writeback.json', (string) json_encode(['identity_id' => 4242, 'mappings' => [self::REPO => [
            'board_id' => 8,
            'stages' => ['opened' => 50, 'merged' => 52, 'merged_to_main' => 53, 'closed_unmerged' => 49],
            'create_dependabot_cards' => true, 'draft_overlay' => true, 'promote_on_release' => true,
        ]]]));
        File::put($this->dir.'/writeback-agent.yml', "subscriptions:\n  - provider: github\n    scopes: [\"".self::REPO."\"]\n"
            ."classifier:\n  class: '".GitHubPrCardMoveClassifier::class."'\n");
        $this->handlers = new HandlerRegistry;
        foreach (['kanban_move_card', 'kanban_block_reason', 'kanban_dependabot_card', 'kanban_promote_released', 'github_pr_correlation_comment'] as $name) {
            $this->handlers->register($name, new RecordingDurableHandler($name));
        }
        Http::fake();
    }

    /** @param  array<mixed>  $pull */
    private function deliver(string $deliveryId, string $action, array $pull): void
    {
        $this->dispatcher(handlers: $this->handlers)->dispatch(
            'github',
            self::REPO,
            new EventDto(deliveryId: $deliveryId, scopeId: self::REPO, eventType: "pull_request.{$action}", actorId: '555'),
            [
                'action' => $action, 'pull_request' => $pull, 'repository' => ['id' => 1001, 'full_name' => self::REPO],
                'changes' => ['title' => ['from' => 'Bump x to 1']],
            ],
        );
    }
}
