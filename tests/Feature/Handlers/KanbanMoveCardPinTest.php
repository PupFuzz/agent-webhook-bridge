<?php

namespace Tests\Feature\Handlers;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\KanbanMoveCardTestCase;

/**
 * The two operator choices that hold a card at its stage: a pin (a `block_reason` or a `no-automove` tag)
 * on every outcome, and the promote-from stages on `started`.
 */
class KanbanMoveCardPinTest extends KanbanMoveCardTestCase
{
    public function test_started_promotes_card_from_an_allowed_backlog_stage(): void
    {
        $this->writeWriteback(['started' => 49], ['started_from_stages' => [46, 47]]);
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 46]])   // GET (Backlog)
                ->push(['data' => ['id' => 5]]),                                                // PATCH
        ]);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && str_contains($r->url(), '/tasks/5.json')
            && $r->data() === ['workflow_stage_id' => 49]);
    }

    public function test_started_does_not_regress_an_already_progressed_card(): void
    {
        // In Review (50) is not a promote-from stage: a re-created or force-pushed old branch must not drag
        // the card backward.
        $this->writeWriteback(['started' => 49], ['started_from_stages' => [46, 47]]);
        Http::fake(['*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 50]])]);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');   // no regression
    }

    public function test_started_is_refused_when_no_promote_from_stages_configured(): void
    {
        // Fail-closed: without `started_from_stages` nothing says what is safe to promote from.
        $this->writeWriteback(['started' => 49]);
        Http::fake(['*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 46]])]);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_started_already_in_progress_is_idempotent_noop(): void
    {
        $this->writeWriteback(['started' => 49], ['started_from_stages' => [46, 47]]);
        Http::fake(['*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49]])]);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_started_promotes_a_held_card_when_held_is_in_promote_from(): void
    {
        $this->writeWriteback(['started' => 49], ['started_from_stages' => [46, 47, 51]]);
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 51]])   // GET (Held)
                ->push(['data' => ['id' => 5]]),
        ]);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 49]);
    }

    public function test_started_refused_when_card_has_a_block_reason(): void
    {
        // A pin wins even from an allowed promote-from stage.
        $this->writeWriteback(['started' => 49], ['started_from_stages' => [46, 47, 51]]);
        Http::fake(['*/tasks/5.json' => Http::response(['data' => [
            'id' => 5, 'board_id' => 8, 'workflow_stage_id' => 51, 'block_reason' => 'waiting on upstream',
        ]])]);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_started_refused_when_card_has_no_automove_tag(): void
    {
        $this->writeWriteback(['started' => 49], ['started_from_stages' => [46, 47, 51]]);
        Http::fake(['*/tasks/5.json' => Http::response(['data' => [
            'id' => 5, 'board_id' => 8, 'workflow_stage_id' => 51, 'tags' => ['triaged', 'no-automove'],
        ]])]);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_started_promotes_a_held_card_with_non_pinning_tags_and_blank_block_reason(): void
    {
        // Neither a whitespace-only block_reason nor a tag list without `no-automove` is a pin: this fails
        // on "any non-null string" and on "any tag".
        $this->writeWriteback(['started' => 49], ['started_from_stages' => [46, 47, 51]]);
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 51, 'block_reason' => '   ', 'tags' => ['triaged']]])
                ->push(['data' => ['id' => 5]]),
        ]);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 49]);
    }

    public function test_merged_move_refused_when_card_is_pinned(): void
    {
        // Every other guard passes (mapped board, forward move, no doubt about the token), so only the pin
        // can refuse.
        $this->writeAllOutcomes();
        $this->fakeStageOrderAndCard(49, ['block_reason' => 'waiting on upstream', 'tags' => ['triaged', 'no-automove']]);

        $this->handle($this->payload(['outcome' => 'merged']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_merged_move_refused_when_card_carries_only_a_no_automove_tag(): void
    {
        $this->writeAllOutcomes();
        $this->fakeStageOrderAndCard(49, ['tags' => ['triaged', 'no-automove']]);

        $this->handle($this->payload(['outcome' => 'merged']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    /**
     * A pin holds the card's STAGE against every outcome, `closed_unmerged`, the one legitimately backward
     * outcome, included. The stages are chosen so that the no-regression guard passes every row. A provider
     * rather than a loop: `Http::fake()` MERGES its stubs and the FIRST match answers, so a second `fake()`
     * in one test cannot replace the card.
     *
     * @return array<string, array{string, int, int}> outcome, current stage, target stage
     */
    public static function pinnedOutcomes(): array
    {
        return [
            'opened' => ['opened', 49, 50],
            'merged' => ['merged', 49, 52],
            'merged_to_main' => ['merged_to_main', 49, 53],
            'closed_unmerged' => ['closed_unmerged', 50, 49],
        ];
    }

    #[DataProvider('pinnedOutcomes')]
    public function test_an_unpinned_card_moves_on_this_outcome(string $outcome, int $from, int $target): void
    {
        // CONTROL for the case below: `assertNotSent` is satisfied by ANY refusal.
        $this->writeAllOutcomes();
        $this->clearReleaseGateFor($outcome);
        $this->fakeStageOrderAndCard($from);

        $this->handle($this->payload(['outcome' => $outcome]));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => $target]);
    }

    #[DataProvider('pinnedOutcomes')]
    public function test_a_pinned_card_does_not_move_on_this_outcome(string $outcome, int $from, int $target): void
    {
        $this->writeAllOutcomes();
        $this->clearReleaseGateFor($outcome);
        $this->fakeStageOrderAndCard($from, ['block_reason' => 'parked by hand']);

        $this->handle($this->payload(['outcome' => $outcome]));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_non_revival_reopened_refuses_a_pinned_card(): void
    {
        // `reopened` overrides a pin only when it REVIVES a card from the `closed_unmerged` abandon stage
        // ({@see KanbanMoveCardUnparkReviveTest::test_reopened_pinned_card_is_revived_and_alerts()}).
        // Elsewhere it behaves like `opened`, and the pin holds.
        $this->writeReviveConfig();
        $this->fakeReviveStageOrderAndCard(49, ['tags' => ['no-automove']]);   // 49 is not the abandon stage (77)

        $this->handle($this->payload(['outcome' => 'reopened']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_pinned_merge_refusal_alerts(): void
    {
        // A hold nobody can see fire is a hold nobody can debug.
        $this->writeWritebackWithAlert(['opened' => 50, 'merged' => 52, 'merged_to_main' => 53, 'closed_unmerged' => 49]);
        Log::spy();
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/boards/8/preload.json' => Http::response(['data' => ['workflows' => [['id' => 11, 'stages' => [
                ['id' => 49, 'position' => 3072.0],
                ['id' => 52, 'position' => 5120.0],
            ]]]]]),
            '*/tasks/5.json' => Http::response(['data' => [
                'id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'tags' => ['no-automove'],
            ]]),
        ]);

        $this->handle($this->payload(['outcome' => 'merged']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        Http::assertSent(fn (Request $r) => $this->isAlertPush($r)
            && $r['type'] === 'writeback_move_failed'
            && $r['reason'] === 'pinned_no_automove'
            && $r['repo'] === 'owner/repo'
            && $r['card_id'] === 5);
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg) => str_contains((string) $msg, 'move refused')
            && str_contains((string) $msg, 'pinned'))->once();
    }

    public function test_pinned_merge_still_stamps_the_correlation_refs_it_refuses_to_move_on(): void
    {
        // The pin governs the card's STAGE, not its refs. Without the stamp `bridge:reconcile` could not
        // find the card to finish the move once the pin is lifted, and GitHub delivers the merge once.
        $this->writeAllOutcomes();
        $this->fakeStageOrderAndCard(49, ['tags' => ['no-automove'], 'payload' => []]);

        $this->handle($this->payload([
            'outcome' => 'merged',
            'stamp_pr' => 148,
            'stamp_pr_url' => 'https://github.com/owner/repo/pull/148',
        ]));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && $r->data() === ['payload' => ['pr_number' => 148, 'pr_url' => 'https://github.com/owner/repo/pull/148']]);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && array_key_exists('workflow_stage_id', $r->data()));
    }
}
