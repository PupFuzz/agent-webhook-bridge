<?php

namespace App\Bridge\ClientUpdate;

/** The one {@see FleetState} of a seat, why, and what to do about it. */
final class SeatVerdict
{
    /**
     * @param  ?string  $remedy  what to do, or null where no action is known
     * @param  ?string  $lead  the words that join the remedy to the cause in {@see self::reason()};
     *                         null leaves the remedy out of that sentence
     */
    public function __construct(
        public readonly FleetState $state,
        public readonly string $cause,
        public readonly ?string $remedy = null,
        private readonly ?string $lead = null,
    ) {}

    /** The one sentence `bridge:client-fleet` and the `client_fleet` op print. */
    public function reason(): string
    {
        return $this->lead === null ? $this->cause : $this->cause.$this->lead.$this->remedy;
    }
}
