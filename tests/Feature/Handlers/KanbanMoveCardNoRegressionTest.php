<?php

namespace Tests\Feature\Handlers;

use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Handlers\KanbanMoveCardHandler;
use App\Bridge\Support\AgentConfig;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\KanbanMoveCardTestCase;
use Tests\Support\PreloadStub;
use Tests\Support\ScopeLookupStub;

/**
 * The no-regression guard: a pull-request event never takes a card to an earlier stage, except
 * `closed_unmerged` from a stage that is not terminal and the revival {@see KanbanMoveCardUnparkReviveTest}
 * covers. Without a usable stage order it allows the move and says so.
 */
class KanbanMoveCardNoRegressionTest extends KanbanMoveCardTestCase
{
    public function test_opened_does_not_regress_a_released_card(): void
    {
        // A release PR whose title carries the card's DL, or a redelivered `opened`, targets In Review.
        $this->writeAllOutcomes();
        $this->fakeStageOrderAndCard(53);   // Released

        $this->handle($this->payload(['outcome' => 'opened']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_opened_still_promotes_a_card_forward(): void
    {
        $this->writeAllOutcomes();
        $this->fakeStageOrderAndCard(49);   // In-Progress → In-Review (50)

        $this->handle($this->payload(['outcome' => 'opened']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 50]);
    }

    public function test_merged_does_not_regress_a_released_card(): void
    {
        $this->writeAllOutcomes();
        $this->fakeStageOrderAndCard(53);

        $this->handle($this->payload(['outcome' => 'merged']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_closed_unmerged_returns_an_in_review_card_to_in_progress(): void
    {
        // The ONE legitimately backward outcome.
        $this->writeAllOutcomes();
        $this->fakeStageOrderAndCard(50);   // In-Review → In-Progress (49)

        $this->handle($this->payload(['outcome' => 'closed_unmerged']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 49]);
    }

    public function test_closed_unmerged_does_not_resurrect_a_released_card(): void
    {
        // A stale PR closing long after the release: the card is at or past the terminal floor.
        $this->writeAllOutcomes();
        $this->fakeStageOrderAndCard(53);   // Released

        $this->handle($this->payload(['outcome' => 'closed_unmerged']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_no_regression_guard_fails_open_when_stage_order_is_unavailable(): void
    {
        // The guard is a safety net and must never break the writeback.
        $this->writeAllOutcomes();
        Http::fake([
            '*/boards/8/preload.json' => Http::response('upstream error', 500),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 53]]),
        ]);

        $this->handle($this->payload(['outcome' => 'opened']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 50]);
    }

    /**
     * This test and the three below are ONE measurement. Each drives the same backward move and they differ
     * only in what the preload read answered: three fail open and must SAY so, each with its own cause, and
     * the fourth refuses in silence. The `reason` is asserted by VALUE, because the causes need different
     * operator actions.
     */
    public function test_an_unreadable_preload_body_says_the_guard_failed_open_and_still_moves(): void
    {
        $this->writeAllOutcomes();
        Http::fake([
            '*/boards/8/preload.json' => Http::response(['data' => []]),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 53, 'block_reason' => null, 'tags' => []]]),
        ]);
        Log::spy();

        $this->handle($this->payload(['outcome' => 'opened']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 50]);
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $m, array $c) => str_contains($m, 'for the no-regression guard — allowing the move')
                && $c['board'] === 8
                && $c['reason'] === 'stage_order_empty'
                && $c['current_stage'] === 53
                && $c['target_stage'] === 50
        )->once();
        // The CLIENT names the cause, which the guard cannot know.
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $m, array $c) => str_contains($m, 'carried no workflows collection')
                && ($c['board_id'] ?? null) === 8
        )->once();
    }

    public function test_a_board_that_genuinely_has_no_workflows_reports_the_fail_open_but_no_unreadable_body(): void
    {
        // `workflows: []` is a readable answer: the guard still cannot order the move and says so, but
        // there is no degraded read to chase, so the client stays quiet.
        $this->writeAllOutcomes();
        Http::fake([
            '*/boards/8/preload.json' => Http::response(['data' => ['workflows' => []]]),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 53, 'block_reason' => null, 'tags' => []]]),
        ]);
        Log::spy();

        $this->handle($this->payload(['outcome' => 'opened']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 50]);
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $m, array $c) => str_contains($m, 'for the no-regression guard — allowing the move')
                && $c['reason'] === 'stage_order_empty'
        )->once();
        Log::shouldNotHaveReceived('warning', [
            \Mockery::on(fn ($m) => str_contains((string) $m, 'carried no workflows collection')),
            \Mockery::any(),
        ]);
    }

    public function test_a_mapped_stage_that_is_not_on_the_board_names_itself_and_still_moves(): void
    {
        // The order read fine, and `writeback.json` names a stage this board does not carry: the mapping is
        // stale.
        $this->writeAllOutcomes();
        Http::fake([
            '*/boards/8/preload.json' => Http::response(['data' => ['workflows' => [['id' => 11, 'stages' => [
                ['id' => 49, 'position' => 3072.0],
                ['id' => 50, 'position' => 4096.0],
            ]]]]]),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 53, 'block_reason' => null, 'tags' => []]]),
        ]);
        Log::spy();

        $this->handle($this->payload(['outcome' => 'opened']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 50]);
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $m, array $c) => str_contains($m, 'for the no-regression guard — allowing the move')
                && $c['reason'] === 'stage_not_on_board'
                && $c['current_stage'] === 53
        )->once();
        Log::shouldNotHaveReceived('warning', [
            \Mockery::on(fn ($m) => str_contains((string) $m, 'carried no workflows collection')),
            \Mockery::any(),
        ]);
    }

    public function test_a_readable_order_still_refuses_the_regressive_move_and_says_nothing(): void
    {
        // Without this one the three above are compatible with a guard that never guards, and with a
        // diagnostic that also fires on the healthy path.
        $this->writeAllOutcomes();
        $this->fakeStageOrderAndCard(53);   // Released, and 53 IS in the order
        Log::spy();

        $this->handle($this->payload(['outcome' => 'opened']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        Log::shouldNotHaveReceived('warning', [
            \Mockery::on(fn ($m) => str_contains((string) $m, 'for the no-regression guard — allowing the move')),
            \Mockery::any(),
        ]);
        Log::shouldNotHaveReceived('warning', [
            \Mockery::on(fn ($m) => str_contains((string) $m, 'carried no workflows collection')),
            \Mockery::any(),
        ]);
    }

    public function test_board_stage_order_preload_is_read_once_across_cards_on_one_instance(): void
    {
        // A bundled PR that moves N cards on one board dispatches N targets through the SAME handler
        // instance in one request.
        $this->writeAllOutcomes();
        Http::fake([
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49]]),
            '*/tasks/6.json' => Http::response(['data' => ['id' => 6, 'board_id' => 8, 'workflow_stage_id' => 49]]),
            // `handle()` makes a new handler each time and so is not used here; its lookup stub is needed.
        ] + PreloadStub::stub(8, self::STAGE_ORDER) + ScopeLookupStub::onMappedBoard(8));

        $handler = new KanbanMoveCardHandler;
        $agent = AgentConfig::fromArray('prod-agent', ['identity' => ['kanban_user_id' => 1], 'subscriptions' => []]);
        $handler->handle(ReactionTarget::make('kanban_move_card', '5', payload: $this->payload(['card_id' => 5, 'outcome' => 'opened'])), $agent);
        $handler->handle(ReactionTarget::make('kanban_move_card', '6', payload: $this->payload(['card_id' => 6, 'outcome' => 'opened'])), $agent);

        $preloadReads = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), '/preload.json'))
            ->count();
        $this->assertSame(1, $preloadReads, 'the board stage-order preload must be read once, not once per card');

        // Each card was moved through its OWN url, not one of them twice.
        $movedCards = collect(Http::recorded())
            ->filter(fn ($pair) => $pair[0]->method() === 'PATCH' && $pair[0]->data() === ['workflow_stage_id' => 50])
            ->map(fn ($pair) => $pair[0]->url())
            ->sort()
            ->values()
            ->all();
        $this->assertCount(2, $movedCards);
        $this->assertStringContainsString('/tasks/5', $movedCards[0]);
        $this->assertStringContainsString('/tasks/6', $movedCards[1]);
    }
}
