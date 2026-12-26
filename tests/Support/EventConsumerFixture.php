<?php

namespace Tests\Support;

use App\Models\WebhookEvent;

/**
 * The two inputs of the event-consumer reconciliation: a consumer row and an arrived github event.
 * The using class defines `SCOPE` and `PINNED`, the scope and arrival time of each event.
 */
trait EventConsumerFixture
{
    /**
     * @param  list<string>  $consumed
     * @return array{agent: string, class: string, consumed: list<string>, declared: ?bool}
     */
    private function consumer(string $agent, array $consumed, ?bool $declared = true): array
    {
        return [
            'agent' => $agent,
            'class' => 'App\Bridge\Classifiers\Custom',
            'consumed' => $consumed,
            'declared' => $declared,
        ];
    }

    private function arrived(string $eventType, string $scope = self::SCOPE): void
    {
        $event = WebhookEvent::create([
            'delivery_id' => uniqid('d-', true),
            'provider' => 'github',
            'scope_id' => $scope,
            'event_type' => $eventType,
            'payload' => ['x' => 1],
        ]);
        // `received_at` is not fillable (DB-defaulted to the insert clock) and assertions read
        // it, so leaving it at the clock would make them depend on the minute the suite ran in.
        $event->forceFill(['received_at' => self::PINNED])->save();
    }
}
