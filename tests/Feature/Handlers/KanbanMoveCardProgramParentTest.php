<?php

namespace Tests\Feature\Handlers;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\KanbanCardStub;
use Tests\Support\KanbanMoveCardTestCase;

/**
 * A `program`-tagged card is the PARENT of several legs, so one leg's pull request neither moves it nor
 * stamps it.
 */
class KanbanMoveCardProgramParentTest extends KanbanMoveCardTestCase
{
    /**
     * An `opened` outcome carrying refs to stamp: an ordinary forward move (49 → 50), not a terminal one.
     *
     * @return array<string, mixed>
     */
    private function programPayload(): array
    {
        return $this->payload([
            'outcome' => 'opened',
            'stamp_pr' => 719,
            'stamp_pr_url' => 'https://github.com/owner/repo/pull/719',
        ]);
    }

    public function test_a_leg_card_with_no_program_tag_is_moved_and_stamped_and_alerts_nothing(): void
    {
        // CONTROL for the tests below: an empty list of PATCHes is satisfied by ANY refusal on this path.
        $this->writeAllOutcomesWithAlert();
        $stub = $this->stubCard5(['workflow_stage_id' => 49, 'tags' => ['triaged']]);

        $this->handle($this->programPayload());

        $this->assertSame([
            ['workflow_stage_id' => 50],
            ['payload' => ['pr_number' => 719, 'pr_url' => 'https://github.com/owner/repo/pull/719']],
        ], $stub->patchesTo(5));
        $this->assertSame(50, $stub->cards[5]['workflow_stage_id']);
        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r));
    }

    public function test_a_program_parent_card_is_neither_moved_nor_stamped(): void
    {
        // Every guard before this one passes, so one leg's pull request would drive the whole program's
        // stage AND bind its refs to that PR. `patchesTo` is every PATCH that reached the card, so an empty
        // list covers both the move and the stamp.
        $this->writeAllOutcomesWithAlert();
        $stub = $this->stubCard5(['workflow_stage_id' => 49, 'tags' => ['triaged', 'program']]);

        $this->handle($this->programPayload());

        $this->assertSame([], $stub->patchesTo(5));
        $this->assertSame(49, $stub->cards[5]['workflow_stage_id']);
        $this->assertArrayNotHasKey('payload', $stub->cards[5]);
    }

    public function test_the_program_parent_refusal_alerts(): void
    {
        // The reason code is the operator's filter and part of the (repo, outcome, reason) dedup tuple.
        $this->writeAllOutcomesWithAlert();
        Log::spy();
        $this->stubCard5(['workflow_stage_id' => 49, 'tags' => ['program']]);

        $this->handle($this->programPayload());

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r)
            && $r['type'] === 'writeback_move_failed'
            && $r['reason'] === 'program_parent_card'
            && $r['repo'] === 'owner/repo'
            && $r['outcome'] === 'opened'
            && $r['card_id'] === 5);
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg) => str_contains((string) $msg, 'REFUSED')
            && str_contains((string) $msg, 'PARENT')
            && str_contains((string) $msg, 'cite the LEG card'))->once();
    }

    public function test_a_program_parent_is_refused_before_the_already_in_stage_self_heal_can_stamp_it(): void
    {
        // The self-heal stamps a card that is ALREADY in the target stage and makes no move, so a refusal
        // placed beside the move or the pin would leave this path writing a leg's refs onto the parent.
        $this->writeAllOutcomesWithAlert();
        $stub = $this->stubCard5(['workflow_stage_id' => 50, 'tags' => ['program']]);   // already at `opened`

        $this->handle($this->programPayload());

        $this->assertSame([], $stub->patchesTo(5));
    }

    /**
     * A parent is a parent whatever the event: EVERY outcome the handler can receive, which is
     * `WritebackConfig::OUTCOMES` plus the handler-internal `reopened`. The stages are chosen so that every
     * guard between the program check and the move passes: `started` promotes out of `started_from_stages`,
     * and `reopened` runs from outside the abandon stage, so it is not a revival. A provider rather than a
     * loop for the reason {@see KanbanMoveCardPinTest::pinnedOutcomes()} gives.
     *
     * @return array<string, array{string, int, int}> outcome, current stage, target stage
     */
    public static function programOutcomes(): array
    {
        return [
            'started' => ['started', 46, 49],
            'opened' => ['opened', 49, 50],
            'reopened' => ['reopened', 47, 50],
            'merged' => ['merged', 49, 52],
            'merged_to_main' => ['merged_to_main', 49, 53],
            'closed_unmerged' => ['closed_unmerged', 50, 49],
        ];
    }

    /**
     * The mapping and the board order the rows above need: `started` has a fail-closed promote-from set,
     * and `reopened` needs a mapping that opted into the revival. Missing either, the CONTROL below would
     * be silent for a reason that is not the `program` tag.
     *
     * @param  array<string, mixed>  $row
     */
    private function stubProgramOutcomeCard(array $row): KanbanCardStub
    {
        $this->writeWritebackWithAlert(
            ['started' => 49, 'opened' => 50, 'merged' => 52, 'merged_to_main' => 53, 'closed_unmerged' => 49],
            ['started_from_stages' => [46], 'revive_on_reopen' => true],
        );

        return $this->stubCard5($row, preloadStages: [46 => 1, 47 => 2, 49 => 3, 50 => 4, 52 => 5, 53 => 6, 77 => 7]);
    }

    #[DataProvider('programOutcomes')]
    public function test_a_leg_card_moves_on_this_outcome(string $outcome, int $from, int $target): void
    {
        // CONTROL, per outcome, for the test below.
        $this->clearReleaseGateFor($outcome);
        $stub = $this->stubProgramOutcomeCard(['workflow_stage_id' => $from, 'tags' => ['triaged']]);

        $this->handle($this->payload(['outcome' => $outcome]));

        $this->assertSame($target, $stub->cards[5]['workflow_stage_id']);
    }

    #[DataProvider('programOutcomes')]
    public function test_a_program_parent_is_not_written_to_on_this_outcome(string $outcome, int $from, int $target): void
    {
        $this->clearReleaseGateFor($outcome);
        $stub = $this->stubProgramOutcomeCard(['workflow_stage_id' => $from, 'tags' => ['program']]);

        $this->handle($this->payload([
            'outcome' => $outcome,
            'stamp_pr' => 719,
            'stamp_pr_url' => 'https://github.com/owner/repo/pull/719',
        ]));

        $this->assertSame([], $stub->patchesTo(5));
        $this->assertSame($from, $stub->cards[5]['workflow_stage_id']);
    }

    public function test_a_pinned_leg_card_is_still_stamped_on_this_payload(): void
    {
        // CONTROL for the case below: a pinned card is still stamped, and the two differ by the `program`
        // tag alone.
        $this->writeAllOutcomesWithAlert();
        $stub = $this->stubCard5(['workflow_stage_id' => 49, 'tags' => ['no-automove']]);

        $this->handle($this->programPayload());

        $this->assertSame([['payload' => ['pr_number' => 719, 'pr_url' => 'https://github.com/owner/repo/pull/719']]], $stub->patchesTo(5));
        $this->assertSame(49, $stub->cards[5]['workflow_stage_id']);
    }

    public function test_a_pinned_program_parent_is_neither_moved_nor_stamped(): void
    {
        // A parent an operator parked: a program check placed beside the pin instead of before it would
        // still stamp it.
        $this->writeAllOutcomesWithAlert();
        $stub = $this->stubCard5(['workflow_stage_id' => 49, 'tags' => ['program', 'no-automove']]);

        $this->handle($this->programPayload());

        $this->assertSame([], $stub->patchesTo(5));
        $this->assertSame(49, $stub->cards[5]['workflow_stage_id']);
        $this->assertArrayNotHasKey('payload', $stub->cards[5]);
    }
}
