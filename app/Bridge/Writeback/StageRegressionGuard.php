<?php

namespace App\Bridge\Writeback;

use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Support\RefusalContext;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps a stale, repeated or late pull-request event from moving a card backward, by the order of the
 * board's workflow stages. It FAILS OPEN: without an order it allows the move, because refusing would
 * strand cards exactly when kanban is degraded, and it logs each time it does.
 */
final class StageRegressionGuard
{
    /**
     * Stage orders by board id. One delivery can move several cards on one board through one instance,
     * and each would read the same order. Lives as long as the instance, which is one request: a
     * runtime that kept instances across requests would have to clear it.
     *
     * @var array<int, array<int, float>>
     */
    private array $stageOrders = [];

    /**
     * Would this move take the card to an earlier stage in a way its outcome does not allow?
     *
     * @throws RequestException the order read was RATE LIMITED, the one case that does not fail open:
     *                          the write stays owed, and a retried write is the one most likely to be stale
     */
    public function refuses(CardMove $move): bool
    {
        $currentStage = $move->currentStage();
        if (! is_int($currentStage)) {
            return false;
        }
        $order = $this->stageOrder($move);
        if ($order === null) {
            return false;
        }

        $currentPos = $order[$currentStage] ?? null;
        $targetPos = $order[$move->stageId] ?? null;
        if ($currentPos === null || $targetPos === null) {
            Log::warning('kanban_move_card: could not place this move in the board stage order for the no-regression guard — allowing the move', [
                'catalog_id' => 'move_card.stage_order_unplaceable',
                'handler' => BoardMoverScope::handler(),
                'webhook_event_id' => BoardMoverScope::webhookEventId(),
                'op' => 'move',
                'board' => $move->mapping->boardId,
                // `stage_order_empty`: the board has no stages, or KanbanClient could not read them and logged why.
                // `stage_not_on_board`: writeback.json names a stage this board does not have.
                'reason' => $order === [] ? 'stage_order_empty' : 'stage_not_on_board',
                'outcome' => $move->request->outcome,
                'current_stage' => $currentStage,
                'target_stage' => $move->stageId,
            ]);

            return false;
        }

        if ($move->request->outcome === PrOutcome::CLOSED_UNMERGED) {
            // Backward by design, but never out of a terminal stage. Only a custom classifier emits it.
            $terminalFloor = $move->mapping->terminalFloor($order);

            return $terminalFloor !== null && $currentPos >= $terminalFloor;
        }

        return ! $move->isRevive() && $targetPos < $currentPos;
    }

    /** @return array<int, float>|null  stage id => position; null when it could not be read */
    private function stageOrder(CardMove $move): ?array
    {
        $boardId = $move->mapping->boardId;
        try {
            // A throw stores nothing, so the next card reads again.
            return $this->stageOrders[$boardId] ??= $move->client->boardStageOrder($boardId);
        } catch (Throwable $e) {
            if ($e instanceof RequestException && RefusalContext::isRateLimited($e)) {
                throw $e;
            }
            Log::warning('kanban_move_card: could not read board stage order for the no-regression guard — allowing the move', [
                'catalog_id' => 'move_card.stage_order_unreadable',
                'handler' => BoardMoverScope::handler(),
                'webhook_event_id' => BoardMoverScope::webhookEventId(),
                'op' => 'move',
                'board' => $boardId, 'error' => RedactedErrorText::of($e),
            ]);

            return null;
        }
    }
}
