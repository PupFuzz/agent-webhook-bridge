<?php

namespace App\Bridge\Writeback;

/**
 * What a `kanban_move_card` target asks for, once its payload has been read. The board and the stage
 * are not in it: those come from `writeback.json` alone, and an id for either in the payload is ignored.
 */
final class CardMoveRequest
{
    /** @param  array<string, mixed>  $payload  the whole target payload, with the refs to stamp and the PR evidence */
    public function __construct(
        public readonly int $cardId,
        public readonly string $repo,
        public readonly string $outcome,
        public readonly array $payload,
    ) {}

    /** The `stages` key this outcome moves to: a reopened pull request goes back to `opened`. */
    public function stageOutcome(): string
    {
        return $this->outcome === PrOutcome::REOPENED ? 'opened' : $this->outcome;
    }
}
