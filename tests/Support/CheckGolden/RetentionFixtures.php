<?php

namespace Tests\Support\CheckGolden;

use App\Bridge\Retention\RetentionFootprint;
use App\Bridge\Retention\RetentionGate;
use App\Bridge\Retention\RetentionStoreProbe;
use App\Bridge\Standup\StandupGate;
use Illuminate\Support\Facades\Cache;

/** The background work of an install: retention, what its store holds, and the standup digest. */
final class RetentionFixtures
{
    /** A literal: the output shows it, so a clock read would make the golden file expire. */
    private const FAILED_AT = '2026-01-01T00:00:00+00:00';

    /** @return list<GoldenFixture> */
    public static function all(): array
    {
        return [...self::retention(), ...self::store(), ...self::standup()];
    }

    /** @return list<GoldenFixture> */
    private static function retention(): array
    {
        return [
            self::configured(
                'retention-disabled',
                ['bridge.retention.enabled' => false],
                subjects: ['retention: DISABLED (BRIDGE_RETENTION_ENABLED=false)'],
            ),
            self::configured(
                'retention-misconfigured',
                ['bridge.retention.older_than' => 'not-a-window'],
                subjects: ['retention: enabled but MISCONFIGURED'],
            ),
            // One leg switched off, in each direction. The subject is the whole line, because what
            // matters is that the other leg is not in it; `minimal-fpm-present` shows both legs.
            self::configured(
                'retention-payload-leg-off',
                ['bridge.retention.null_payloads_older_than' => ''],
                subjects: ['retention: on (delete >30d, every 86400s, 500 rows/pass)'],
                absent: ['null payloads'],
            ),
            self::configured(
                'retention-row-leg-off',
                ['bridge.retention.older_than' => ''],
                subjects: ['retention: on (null payloads >7d, every 86400s, 500 rows/pass)'],
                absent: ['delete >', 'MISCONFIGURED'],
            ),
            new GoldenFixture(
                'retention-last-pass-failed',
                function (GoldenInstall $i): void {
                    $i->bootWithKanbanAgent();
                    Cache::put(RetentionGate::ERROR_KEY, [
                        'exception' => 'RuntimeException',
                        'error' => 'disk full',
                        'at' => self::FAILED_AT,
                    ], 60);
                },
                subjects: ['retention: the LAST PASS FAILED'],
            ),
        ];
    }

    /**
     * What the store holds, where it differs from the loaded store every other fixture runs on
     * ({@see GoldenRetentionStore::loaded()}). Each subject is the verdict and never a figure, since
     * the figures are the harness's own.
     *
     * @return list<GoldenFixture>
     */
    private static function store(): array
    {
        return [
            self::holding('retention-store-empty', GoldenRetentionStore::drained(), 'webhook_events is EMPTY (0 rows)'),
            // Differs from the loaded store in the age only.
            self::holding(
                'retention-store-past-window',
                GoldenRetentionStore::holding(new RetentionFootprint(
                    rows: 12345,
                    rowsWithPayload: 11987,
                    payloadBytes: 937426944,
                    storeBytes: 1288490188,
                    storeBytesContainsPayloadBytes: true,
                    oldestRowAgeDays: 47.2,
                )),
                'PAST the 30d delete window',
            ),
            self::holding('retention-store-share-withheld', GoldenRetentionStore::shareWithheld(), 'share of the database NOT shown'),
            self::holding('retention-store-unmeasurable', GoldenRetentionStore::unreadable(), 'could NOT measure what the store is holding'),
        ];
    }

    /**
     * An install without a recipient is `minimal`. The switched-off digest prints nothing and is
     * covered by `StandupPostureCheckTest`.
     *
     * @return list<GoldenFixture>
     */
    private static function standup(): array
    {
        $enabled = ['bridge.standup.enabled' => true, 'bridge.standup.agent' => 'prod-agent'];

        return [
            // The pair of `standup-last-pass-failed`: the same install without a failure, so a check
            // that always reports one is caught.
            self::configured(
                'standup-enabled',
                $enabled,
                subjects: ['standup: on (push to prod-agent, every 86400s (on the first delivery after))'],
                absent: ['LAST PASS FAILED'],
            ),
            new GoldenFixture(
                'standup-last-pass-failed',
                function (GoldenInstall $i) use ($enabled): void {
                    $i->bootWithKanbanAgent();
                    config($enabled);
                    Cache::put(StandupGate::ERROR_KEY, [
                        'exception' => 'App\\Bridge\\Exceptions\\HandlerException',
                        'error' => 'channel_push: connection refused',
                        'at' => self::FAILED_AT,
                    ], 60);
                },
                subjects: [
                    'standup: the LAST PASS FAILED and no digest has been pushed since',
                    'App\\Bridge\\Exceptions\\HandlerException: channel_push: connection refused at '.self::FAILED_AT,
                ],
            ),
            // A recipient that is not a name. An empty one counts as not set up, which is `minimal`.
            self::configured(
                'standup-misconfigured',
                ['bridge.standup.enabled' => true, 'bridge.standup.agent' => '../pm'],
                subjects: ['standup: enabled but MISCONFIGURED, so NOTHING is pushed', "standup.agent '../pm' is not an agent name"],
                absent: ['standup: on (', 'NOT SET UP'],
            ),
        ];
    }

    /**
     * The `minimal` install with these settings.
     *
     * @param  array<string, mixed>  $settings
     * @param  list<string>  $subjects
     * @param  list<string>  $absent
     */
    private static function configured(string $name, array $settings, array $subjects, array $absent = []): GoldenFixture
    {
        return new GoldenFixture($name, function (GoldenInstall $i) use ($settings): void {
            $i->bootWithKanbanAgent();
            config($settings);
        }, $subjects, $absent);
    }

    /** The `minimal` install with this store. */
    private static function holding(string $name, GoldenRetentionStore $store, string $subject): GoldenFixture
    {
        return new GoldenFixture($name, function (GoldenInstall $i) use ($store): void {
            $i->bootWithKanbanAgent();
            app()->instance(RetentionStoreProbe::class, $store);
        }, [$subject]);
    }
}
