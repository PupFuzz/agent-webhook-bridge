<?php

namespace App\Bridge\Tools;

use App\Bridge\Writeback\BoardRead;
use App\Bridge\Writeback\KanbanClient;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

/**
 * THE READ OF THE CALLING SEAT'S OWN CARDS — the one population `board_my_cards` lists and
 * `board_next_card` picks from, read once here so the two cannot disagree about which cards are the
 * seat's. {@see SeatCardScope} owns the rule; this class owns the reads that apply it: the seat's
 * home lane (re-checked row by row, {@see filterSwimlane}), and — when the roster gives the seat a
 * kanban user — the whole board walked for the cards assigned to it elsewhere ({@see seatCards}).
 *
 * ⛔ READ ISOLATION IS BRIDGE-ENFORCED (DL-217). kanban scopes a search by board membership, never by
 * swimlane, and every agent shares the one writeback user — so the lane search's `swimlane_id=` term
 * is efficiency, and the row filter here is the boundary keeping a foreign lane's card out of a
 * caller's window.
 */
final class SeatCardsRead
{
    /**
     * @param  list<array<string, mixed>>  $laneRows  the home-lane read, after {@see filterSwimlane}
     * @param  list<array<string, mixed>>  $mine  the seat's own cards
     */
    private function __construct(
        public readonly SeatCardScope $scope,
        public readonly array $laneRows,
        public readonly ?BoardRead $assignedRead,
        public readonly array $mine,
    ) {}

    /**
     * Read the calling seat's cards on `$boardId`. A read the board refuses permanently throws
     * {@see BoardCallRefusal::onRead}'s refusal, closed by `$consequence`; any other read failure
     * is rethrown for the dispatcher's retryable 502.
     */
    public static function read(string $tool, KanbanClient $client, int $boardId, int $swimlaneId, string $agentName, string $consequence): self
    {
        $scope = SeatCardScope::forCallingSeat($tool);
        try {
            $laneRows = $client->swimlaneCards($boardId, $swimlaneId);
        } catch (RequestException $e) {
            throw BoardCallRefusal::onRead($e, $tool, $agentName, 'own', BoardReadRoute::Search, "your board {$boardId}", $consequence);
        }

        // kanban's search cannot select by assignee id, so the board is walked whole and only the
        // rows assigned to this seat are kept. Only when the roster gave the seat an id: with none
        // there is nothing to match.
        $assignedRead = null;
        if ($scope->kanbanUserId !== null) {
            try {
                $assignedRead = $client->boardRowsRead($boardId);
            } catch (RequestException $e) {
                throw BoardCallRefusal::onRead($e, $tool, $agentName, 'assigned', BoardReadRoute::Search, "the cards assigned to you on your board {$boardId}", $consequence);
            }
        }

        $lane = self::filterSwimlane($laneRows, $swimlaneId, $tool, $agentName, 'own');

        return new self($scope, $lane, $assignedRead, self::seatCards($scope, $lane, $assignedRead->cards ?? [], $swimlaneId));
    }

    /**
     * Drop (and log) any row whose own `swimlane_id` does not match the lane read — the fail-closed
     * read-isolation filter. A row missing the field is dropped too: nothing proves it is in the lane.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function filterSwimlane(array $rows, int $swimlaneId, string $tool, string $agentName, string $leg): array
    {
        $kept = [];
        foreach ($rows as $row) {
            $rowSwimlane = $row['swimlane_id'] ?? null;
            if (is_numeric($rowSwimlane) && (int) $rowSwimlane === $swimlaneId) {
                $kept[] = $row;

                continue;
            }
            Log::warning("{$tool}: dropped a row whose swimlane_id does not match the configured scope — the upstream search returned an out-of-scope card; read isolation is bridge-enforced", [
                'agent' => $agentName,
                'leg' => $leg,
                'expected_swimlane' => $swimlaneId,
                'row_swimlane' => is_scalar($rowSwimlane) ? $rowSwimlane : null,
                'card_id' => is_scalar($row['id'] ?? null) ? $row['id'] : null,
            ]);
        }

        return $kept;
    }

    /**
     * The seat's own cards: the lane rows {@see SeatCardScope} says are its own, then the board-walk
     * rows assigned to it in ANY OTHER lane or in none. A home-lane row from the walk is skipped — the
     * lane read owns that lane, and its isolation filter has already run — and so is an id the lane
     * read already returned.
     *
     * @param  list<array<string, mixed>>  $laneRows
     * @param  list<array<string, mixed>>  $boardRows  the board walk, empty when it did not run
     * @return list<array<string, mixed>>
     */
    private static function seatCards(SeatCardScope $scope, array $laneRows, array $boardRows, int $swimlaneId): array
    {
        $mine = [];
        $seen = [];
        foreach ($laneRows as $row) {
            $seen[(string) ($row['id'] ?? '')] = true;
            if ($scope->claimsLaneRow($row)) {
                $mine[] = $row;
            }
        }
        foreach ($boardRows as $row) {
            $inLane = is_numeric($row['swimlane_id'] ?? null) && (int) $row['swimlane_id'] === $swimlaneId;
            if ($inLane || isset($seen[(string) ($row['id'] ?? '')]) || ! $scope->claimsAssignedRow($row)) {
                continue;
            }
            $seen[(string) ($row['id'] ?? '')] = true;
            $mine[] = $row;
        }

        return $mine;
    }
}
