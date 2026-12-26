<?php

namespace Tests\Support;

use App\Models\WebhookEvent;

/** The using class defines `SCOPE` and `PINNED`, the scope and arrival time of each event. */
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
        // Not fillable, defaulted to the insert clock, and read by the assertions: pin it.
        $event->forceFill(['received_at' => self::PINNED])->save();
    }
}
