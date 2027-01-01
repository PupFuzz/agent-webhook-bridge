<?php

namespace App\Bridge\Writeback;

/**
 * A {@see CardMoveRequest} whose card has been read and found on a board the operator declares: the
 * request, the card as it was BEFORE any write, and the stage it is to move to.
 */
final class CardMove
{
    /** What the card's stored refs name relative to this event; every surface that reports on them reads this one. */
    public readonly StoredPrRef $storedRef;

    /**
     * @param  WritebackMapping  $mapping  narrowed onto the board the card is on, never the repo's own
     * @param  array<string, mixed>  $card  as read by getCard()
     */
    public function __construct(
        public readonly CardMoveRequest $request,
        public readonly WritebackMapping $mapping,
        public readonly KanbanClient $client,
        public readonly array $card,
        public readonly int $stageId,
    ) {
        $this->storedRef = StoredPrRef::of($card, $request->repo, $request->payload['stamp_pr'] ?? null);
    }

    /** As kanban answered it, so not always an int. */
    public function currentStage(): mixed
    {
        return $this->card['workflow_stage_id'] ?? null;
    }

    /** Work began on a parked card: a `started` move out of an `unpark_from_stages` stage. */
    public function isUnpark(): bool
    {
        return $this->request->outcome === 'started'
            && in_array($this->currentStage(), $this->mapping->unparkFromStages ?? [], true);
    }

    /**
     * A reopened pull request whose card sits in the abandon stage (`stages.closed_unmerged`). Never
     * a shipped or released card: those are not in that stage.
     */
    public function isRevive(): bool
    {
        $abandon = $this->mapping->stageFor(PrOutcome::CLOSED_UNMERGED);

        return $this->request->outcome === PrOutcome::REOPENED && $abandon !== null && $this->currentStage() === $abandon;
    }
}
