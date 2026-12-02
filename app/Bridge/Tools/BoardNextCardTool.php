<?php

namespace App\Bridge\Tools;

use App\Bridge\Support\BoardToolsConfig;
use App\Bridge\Writeback\BoardStructure;
use App\Bridge\Writeback\KanbanClient;
use Illuminate\Http\Client\RequestException;

/**
 * board_next_card — the ONE card the calling seat should work next, and why; or no card, and why not.
 * A read tool on the board-tools door; {@see BoardToolsRegistry} is the set that door offers.
 *
 * ⭐ THE POPULATION IS `board_my_cards`' OWN LIST, read by the same primitive ({@see SeatCardsRead}),
 * so the two tools cannot disagree about which cards are the seat's. The candidates are the cards in
 * the In Progress column and the pull columns ({@see BoardCardRank}'s, from the writeback mapping);
 * a column keyed In Review or Blocked/Gated ({@see StageKey}) is never a candidate, even where a
 * mapping lists it as a pull column — those cards are counted instead (`in_review`, `held`).
 *
 * ⭐ THE ORDER IS {@see BoardCardRank}'s ALONE — In Progress, then the pull columns (Prioritized
 * before Backlog), then board `position`, then id — the coordination framework's ruled pick order
 * (`PICK_PRECEDENCE`), which never reads the board's priority field. So this is NOT `board_my_cards`'
 * `triage.order`: that view lifts High-priority cards to the top (DL-464) and this pick does not (DL-509).
 *
 * It writes nothing. The seat claims the card with `board_take_card`; the code says what needs
 * attention and why, and the seat decides.
 */
final class BoardNextCardTool implements Tool
{
    /** No card is a candidate because the mapping names no In Progress or pull column on this board. */
    public const REASON_COLUMNS_UNMAPPED = 'columns_unmapped';

    /** The seat has no cards at all. */
    public const REASON_NO_CARDS = 'no_cards';

    /** The seat has cards, but none in In Progress or a pull column. */
    public const REASON_NOTHING_TO_PULL = 'nothing_to_pull';

    private const NO_CARD_CHOSEN = 'so NO card was chosen — this is not an empty queue';

    public function name(): string
    {
        return 'board_next_card';
    }

    public function acceptedArguments(): array
    {
        return [];
    }

    public function refusedArgumentReason(string $key): ?string
    {
        return null;
    }

    public function call(array $args, BoardToolsConfig $cfg, KanbanClient $client, string $agentName): array
    {
        $boardId = (int) $cfg->boardId;
        try {
            $structure = $client->boardStructure($boardId);
        } catch (RequestException $e) {
            throw BoardCallRefusal::onRead($e, $this->name(), $agentName, 'stages', BoardReadRoute::BoardScoped, "the structure of your board {$boardId}", self::NO_CARD_CHOSEN);
        }
        $seat = SeatCardsRead::read($this->name(), $client, $boardId, (int) $cfg->swimlaneId, $agentName, self::NO_CARD_CHOSEN);
        $rank = BoardCardRank::forBoard($structure, $boardId, $this->name(), $agentName);

        $columns = $this->candidateColumns($rank, $structure);
        $candidates = array_values(array_filter(
            $rank->sort($seat->mine),
            static fn (array $row): bool => in_array(self::stageOf($row), $columns, true),
        ));
        $selection = $seat->scope->block($seat->assignedRead?->truncated);

        if ($candidates === []) {
            $counts = $this->heldAndInReview($seat->mine, $structure);

            return [
                'card' => null,
                'reason' => match (true) {
                    $columns === [] => self::REASON_COLUMNS_UNMAPPED,
                    $seat->mine === [] => self::REASON_NO_CARDS,
                    default => self::REASON_NOTHING_TO_PULL,
                },
                'unmapped_reason' => $rank->unmappedReason,
                'in_review' => $counts['in_review'],
                'held' => $counts['held'],
                'selection' => $selection,
            ];
        }

        $next = $candidates[0];
        $card = BoardCardProjection::withPosition(BoardCardProjection::withSwimlane(BoardCardProjection::project($next, $structure->stageNames, null), $next), $next);
        $card['why'] = $this->why((int) self::stageOf($next), $card['assigned_user_id'], $rank, $structure, $seat->scope);

        return [
            'card' => $card,
            'remaining' => $this->remaining(array_slice($candidates, 1), $columns, $structure),
            'unmapped_reason' => $rank->unmappedReason,
            'selection' => $selection,
        ];
    }

    /**
     * The In Progress column, then the pull columns, in rank order — less any column keyed In Review
     * or Blocked/Gated.
     *
     * @return list<int>
     */
    private function candidateColumns(BoardCardRank $rank, BoardStructure $structure): array
    {
        $pullable = array_merge($rank->inProgress === null ? [] : [$rank->inProgress], $rank->pull);
        $ordered = array_values(array_filter($rank->stageOrder(), static fn (int $stage): bool => in_array($stage, $pullable, true)));

        return array_values(array_filter(
            $ordered,
            static fn (int $stage): bool => ! in_array(StageKey::of($structure, $stage), [StageKey::IN_REVIEW, StageKey::BLOCKED_GATED], true),
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{in_review: int, held: int}
     */
    private function heldAndInReview(array $rows, BoardStructure $structure): array
    {
        $counts = ['in_review' => 0, 'held' => 0];
        foreach ($rows as $row) {
            $stage = self::stageOf($row);
            $key = $stage === null ? null : StageKey::of($structure, $stage);
            if ($key === StageKey::IN_REVIEW) {
                $counts['in_review']++;
            } elseif ($key === StageKey::BLOCKED_GATED) {
                $counts['held']++;
            }
        }

        return $counts;
    }

    /**
     * The cards left in each candidate column after the one returned, one entry per column in rank
     * order — a list, not a map keyed by name, because two columns can share a name.
     *
     * @param  list<array<string, mixed>>  $rest
     * @param  list<int>  $columns
     * @return list<array{stage_id: int, stage: string, count: int}>
     */
    private function remaining(array $rest, array $columns, BoardStructure $structure): array
    {
        return array_map(static fn (int $stage): array => [
            'stage_id' => $stage,
            'stage' => BoardCardProjection::stageLabel($stage, $structure->stageNames),
            'count' => count(array_filter($rest, static fn (array $row): bool => self::stageOf($row) === $stage)),
        ], $columns);
    }

    /**
     * Why this card is next: its column's place in the order, and who holds it. A card another user
     * holds reaches here only under a selection arm that keeps the whole lane (`selection` says which).
     */
    private function why(int $stage, ?int $holder, BoardCardRank $rank, BoardStructure $structure, SeatCardScope $scope): string
    {
        $place = $stage === $rank->inProgress
            ? 'in progress'
            : 'top of '.BoardCardProjection::stageLabel($stage, $structure->stageNames);
        $held = match (true) {
            $holder === null => 'nobody holds it',
            $holder === $scope->kanbanUserId => 'yours',
            default => "held by kanban user {$holder}",
        };

        return "{$place}, {$held}";
    }

    /** @param  array<string, mixed>  $row */
    private static function stageOf(array $row): ?int
    {
        return is_numeric($row['workflow_stage_id'] ?? null) ? (int) $row['workflow_stage_id'] : null;
    }
}
