<?php

namespace Tests\Support\CheckGolden;

use App\Models\WebhookEvent;
use Illuminate\Support\Facades\Http;

/** The events that reach the install: whether an agent consumes them, and whether GitHub sends any. */
final class EventFixtures
{
    /** @return list<GoldenFixture> */
    public static function all(): array
    {
        return [...self::consumers(), ...self::webhooks()];
    }

    /** @return list<GoldenFixture> */
    private static function consumers(): array
    {
        return [
            new GoldenFixture(
                'event-consumer-unconsumed-type',
                function (GoldenInstall $i): void {
                    $i->boot()->agent('wb', GoldenInstall::CARD_MOVE_AGENT_YAML);
                    self::receive('pull_request.opened', 'e1');
                    self::receive('issues.closed', 'e2');
                },
                subjects: ["event-consumer: github:owner/repo has received 'issues'"],
            ),
            new GoldenFixture(
                'event-consumer-nothing-arrived',
                fn (GoldenInstall $i) => $i->boot()->agent('wb', GoldenInstall::CARD_MOVE_AGENT_YAML),
                subjects: ['agent config ok: wb'],
                absent: ['event-consumer:'],
            ),
            // The unconsumed event of the first fixture, but the classifier cannot say what it
            // consumes: the output says so and accuses nobody.
            new GoldenFixture(
                'event-consumer-declaration-unreadable',
                function (GoldenInstall $i): void {
                    $i->boot()->agent('wb', GoldenInstall::GITHUB_AGENT_YAML
                        ."classifier:\n  class: Tests\\Fixtures\\UnreadableDeclarationClassifier\n");
                    self::receive('issues.closed', 'e1');
                },
                subjects: [
                    'threw when asked which events it consumes',
                    'could not be determined',
                ],
            ),
        ];
    }

    /** @return list<GoldenFixture> */
    private static function webhooks(): array
    {
        return [
            // The list of hooks is empty and was read, which is not the same as one that could not be
            // read. Everything else about the subscription is healthy, so the next step counts too.
            new GoldenFixture(
                'github-webhook-missing',
                function (GoldenInstall $i): void {
                    $i->boot()
                        ->agent('gh-agent', GoldenInstall::GITHUB_AGENT_YAML)
                        ->secret('github/token', 'gh-token');
                    Http::fake([
                        '*/repos/owner/repo/hooks*' => Http::response([]),
                        'https://api.github.com/user' => Http::response(['login' => 'gh-bot']),
                    ]);
                },
                subjects: [
                    "github webhook: owner/repo has NO repo webhook delivering to this install's receiver",
                    'bridge:provision CANNOT fix this',
                    'next step 2/2 — gh-agent:',
                ],
            ),
        ];
    }

    private static function receive(string $eventType, string $delivery): void
    {
        $event = WebhookEvent::create([
            'delivery_id' => $delivery, 'provider' => 'github', 'scope_id' => 'owner/repo',
            'event_type' => $eventType, 'actor_id' => '1', 'payload' => ['x' => 1],
        ]);
        // The output shows this time, and it is not fillable: left alone, it is the clock of the run.
        $event->forceFill(['received_at' => '2026-01-01 00:00:00'])->save();
    }
}
