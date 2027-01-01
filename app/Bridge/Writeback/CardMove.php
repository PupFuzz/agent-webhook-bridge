<?php

namespace App\Bridge\Writeback;

/** A {@see CardMoveRequest} with its card, as read BEFORE any write, and the stage the card is to move to. */
final class CardMove
{
    /** What the card's stored refs name relative to this event. */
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

    public function currentStage(): mixed
    {
        return $this->card['workflow_stage_id'] ?? null;
    }

    /** Work began on a parked card. */
    public function isUnpark(): bool
    {
        return $this->request->outcome === 'started'
            && in_array($this->currentStage(), $this->mapping->unparkFromStages ?? [], true);
    }

    /** The pull request of an abandoned card was reopened. Never a shipped card: those are not in that stage. */
    public function isRevive(): bool
    {
        $abandon = $this->mapping->stageFor(PrOutcome::CLOSED_UNMERGED);

        return $this->request->outcome === PrOutcome::REOPENED && $abandon !== null && $this->currentStage() === $abandon;
    }
}
