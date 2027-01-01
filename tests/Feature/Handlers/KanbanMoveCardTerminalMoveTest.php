<?php

namespace Tests\Feature\Handlers;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\KanbanCardStub;
use Tests\Support\KanbanMoveCardTestCase;

/**
 * A move into a finished column writes the stage and nothing else.
 */
class KanbanMoveCardTerminalMoveTest extends KanbanMoveCardTestCase
{
    /** @return list<string> "METHOD body-keys" for every card request, in the order they were made */
    private function cardRequestShape(KanbanCardStub $stub): array
    {
        return array_map(static fn (array $e): string => $e['method'].' '.implode(',', array_keys($e['data'])), $stub->log);
    }

    /**
     * A finished card KEEPS its owner: the kanban assignee and any legacy `owner:*` tag both survive. The
     * move is the stage-only PATCH and nothing after it: no fresh read and no `tags` write.
     */
    public function test_a_terminal_move_is_stage_only_and_keeps_the_assignee_and_any_owner_tag(): void
    {
        $this->writeAllOutcomesWithAlert();
        $stub = $this->stubCard5(['tags' => ['triaged', 'owner:kanban/kanban', 'foo'], 'assigned_user_id' => 7]);

        $this->handle($this->payload(['outcome' => 'merged']));

        $this->assertSame([['workflow_stage_id' => 52]], $stub->patchesTo(5));
        $this->assertSame(['GET ', 'PATCH workflow_stage_id'], $this->cardRequestShape($stub));
        $this->assertSame(['triaged', 'owner:kanban/kanban', 'foo'], $stub->cards[5]['tags']);
        $this->assertSame(7, $stub->cards[5]['assigned_user_id']);
        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r));
    }

    public function test_closed_unmerged_into_a_far_right_wont_do_is_stage_only_and_keeps_the_owner_tag(): void
    {
        // Won't Do (77) is AFTER Released, so the board's own order makes it a finished column.
        $this->writeReviveConfig();
        $stub = $this->stubCard5(['tags' => ['owner:kanban/kanban', 'triaged'], 'assigned_user_id' => 7]);

        $this->handle($this->payload(['outcome' => 'closed_unmerged']));

        $this->assertSame([['workflow_stage_id' => 77]], $stub->patchesTo(5));
        $this->assertSame(['owner:kanban/kanban', 'triaged'], $stub->cards[5]['tags']);
        $this->assertSame(7, $stub->cards[5]['assigned_user_id']);
    }

    public function test_a_move_only_token_is_enough_for_a_terminal_move_and_nothing_alerts(): void
    {
        // kanban authorizes a PATCH whose sole key is workflow_stage_id as `task.move`; any other key needs
        // `task.update`.
        $this->writeAllOutcomesWithAlert();
        $stub = $this->stubCard5(['tags' => ['triaged', 'owner:kanban/kanban']], moveOnlyToken: true);

        $this->handle($this->payload(['outcome' => 'merged']));

        $this->assertSame(52, $stub->cards[5]['workflow_stage_id']);
        $this->assertSame([200], array_values(array_map(static fn (array $e): int => $e['status'], array_filter($stub->log, static fn (array $e): bool => $e['method'] === 'PATCH'))));
        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r));
    }

    public function test_a_pinned_card_carrying_an_owner_tag_is_not_written(): void
    {
        $this->writeAllOutcomesWithAlert();
        $stub = $this->stubCard5(['tags' => ['no-automove', 'owner:kanban/kanban']]);

        $this->handle($this->payload(['outcome' => 'merged']));

        $this->assertSame([], $stub->patchesTo(5));
    }
}
