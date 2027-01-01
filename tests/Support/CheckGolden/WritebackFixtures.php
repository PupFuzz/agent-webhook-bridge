<?php

namespace Tests\Support\CheckGolden;

use Illuminate\Support\Facades\Http;

/** The `writeback.json` checks, without and with a board client. */
final class WritebackFixtures
{
    /** A mapping no agent of a kanban-only install covers. */
    private const ORPHANED_MAPPING = ['identity_id' => 4242, 'mappings' => [
        'owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52]],
    ]];

    /** @return list<GoldenFixture> */
    public static function all(): array
    {
        return [...self::file(), ...self::orphans(), ...self::coordConfig(), ...self::board()];
    }

    /** @return list<GoldenFixture> */
    private static function file(): array
    {
        return [
            new GoldenFixture(
                'writeback-malformed',
                function (GoldenInstall $i): void {
                    $i->bootWithKanbanAgent();
                    file_put_contents($i->path('writeback.json'), '{ this is not json');
                },
                subjects: ['is not a valid JSON object'],
            ),
            new GoldenFixture(
                'writeback-without-mappings',
                fn (GoldenInstall $i) => $i->bootWithKanbanAgent()
                    ->json('writeback.json', ['identity_id' => 4242, 'mappings' => new \stdClass]),
                subjects: ['writeback.json declares no repo mappings, so there is no board to probe'],
            ),
            // Settings that load but do nothing, each because something it needs is missing. The agent
            // reads kanban only, so the create setting has no agent that would act on it either.
            new GoldenFixture(
                'writeback-half-configured-triggers',
                function (GoldenInstall $i): void {
                    $i->bootWithKanbanAgent()->json('writeback.json', ['mappings' => [
                        'owner/repo' => [
                            'board_id' => 8,
                            'stages' => ['merged' => 52, 'started' => 49],
                            'revive_on_reopen' => true,
                            'create_coord_cards' => true,
                            'coord_card_stage_id' => 48,
                        ],
                    ]]);
                    Http::fake();
                },
                subjects: [
                    'sets stages.started but not started_from_stages',
                    'sets revive_on_reopen but not stages.opened',
                    'sets create_coord_cards but writeback.json has no identity_id',
                    'no agent enables the coord-card-create family',
                ],
            ),
        ];
    }

    /** @return list<GoldenFixture> */
    private static function orphans(): array
    {
        return [
            // Without a token there is no board client, and the orphan is reported all the same.
            new GoldenFixture(
                'writeback-orphaned-mapping',
                function (GoldenInstall $i): void {
                    $i->bootWithKanbanAgent()->json('writeback.json', self::ORPHANED_MAPPING);
                    Http::fake();
                },
                subjects: ['writeback: mapping for owner/repo is ORPHANED'],
            ),
            // The agent fails after its config was read, and it subscribes to another repo. So it
            // cannot be the missing agent of this mapping, and the report must not get softer.
            new GoldenFixture(
                'writeback-orphan-survives-unrelated-unread-agent',
                function (GoldenInstall $i): void {
                    $i->boot()
                        ->agent('prod-agent', "identity:\n  github_user_id: 555\n"
                            ."subscriptions:\n  - provider: github\n    scopes: [\"other/repo\"]\n"
                            ."classifier:\n  class: App\\Bridge\\Classifiers\\NoSuchClassifier\n")
                        ->json('writeback.json', self::ORPHANED_MAPPING);
                    Http::fake();
                },
                subjects: [
                    'classifier class App\Bridge\Classifiers\NoSuchClassifier not found',
                    'writeback: mapping for owner/repo is ORPHANED',
                ],
            ),
            // The opposite case: the one agent could not be read, so nothing can be said about who
            // covers the mapping. Mapping, token and board stay healthy.
            new GoldenFixture(
                'writeback-move-leg-agent-unread',
                function (GoldenInstall $i): void {
                    self::moveLegInstall($i);
                    $i->agent('prod-agent', "subscriptions: [\n");
                },
                subjects: [
                    'could NOT determine whether the mapping for owner/repo is orphaned',
                    'could NOT determine whether any agent enables the coord-card-move family',
                    'CANNOT VERIFY the terminal against the coordination config',
                ],
            ),
        ];
    }

    /**
     * The comparison of the terminal stage with the coordination config. Where the bridge's own
     * setting is empty, `$COORD_CONFIG` decides; unset and unreadable are two diagnoses with two
     * different instructions, so they are two fixtures.
     *
     * @return list<GoldenFixture>
     */
    private static function coordConfig(): array
    {
        return [
            new GoldenFixture(
                'writeback-move-leg-coord-config-unset',
                function (GoldenInstall $i): void {
                    self::moveLegInstall($i);
                    config(['bridge.coord_config_path' => null]);
                },
                subjects: ['$COORD_CONFIG is not set'],
            ),
            new GoldenFixture(
                'writeback-move-leg-coord-config-unreadable',
                function (GoldenInstall $i): array {
                    self::moveLegInstall($i);
                    config(['bridge.coord_config_path' => null]);

                    return ['coordConfig' => $i->path('absent-coord.json')];
                },
                subjects: ['is absent, unreadable, or malformed'],
            ),
            new GoldenFixture(
                'writeback-move-leg-coord-config-agrees',
                function (GoldenInstall $i): array {
                    self::moveLegInstall($i);
                    $i->json('coordination.config.json', ['kanban' => ['boards' => [
                        ['key' => 'issues', 'board_id' => 8, 'reference_type' => 'product', 'user_lanes' => ['Now']],
                    ]]]);

                    return ['coordConfig' => $i->path('coordination.config.json')];
                },
                subjects: ['coord config agrees'],
            ),
        ];
    }

    /** @return list<GoldenFixture> */
    private static function board(): array
    {
        return [
            // Only the board reads fail. A 500 for every URL would also fail the GitHub token probe and
            // put a second, unrelated diagnosis into the file.
            new GoldenFixture(
                'writeback-board-unreadable',
                fn (GoldenInstall $i) => self::moveLegInstall($i, [
                    '*/tasks/search.json*' => Http::response(['message' => 'nope'], 500),
                    '*/boards/8/preload.json' => Http::response(['message' => 'nope'], 500),
                ]),
                subjects: ['writeback: could not read board 8'],
            ),
            // The mapping names a lane and the board's answer has no list of lanes. Its list of stages
            // is well-formed, so only the line about the lane can differ.
            new GoldenFixture(
                'writeback-swimlane-collection-absent',
                function (GoldenInstall $i): void {
                    self::moveLegInstall($i);
                    $i->json('writeback.json', ['identity_id' => 4242, 'mappings' => [
                        'owner/repo' => [
                            'board_id' => 8,
                            'swimlane_id' => 4,
                            'stages' => ['opened' => 50],
                        ],
                    ]]);
                },
                subjects: ['could NOT check swimlane_id 4', 'carried no swimlane collection'],
            ),
        ];
    }

    /**
     * An install whose writeback checks reach the board and the coordination config.
     *
     * @param  array<string, mixed>  $stubs  HTTP stubs that win over the ones here. They must be passed
     *                                       in: the first matching stub answers, so a later
     *                                       `Http::fake()` never does (CLAUDE_GOTCHAS.md G-020).
     */
    private static function moveLegInstall(GoldenInstall $i, array $stubs = []): void
    {
        $i->boot()
            ->agent('prod-agent', "identity:\n  github_user_id: 555\n"
                ."subscriptions:\n  - provider: kanban\n    scopes: [5]\n"
                ."  - provider: github\n    scopes: [\"owner/repo\"]\n"
                ."classifier:\n  class: App\\Bridge\\Classifiers\\CoordinationClassifier\n"
                ."  config:\n    families: [coord-message, coord-card-move]\n")
            ->json('writeback.json', ['identity_id' => 4242, 'mappings' => [
                'owner/repo' => [
                    'board_id' => 8,
                    'stages' => ['opened' => 50],
                    'move_coord_cards' => true,
                    'coord_card_stage_id' => 50,
                    'coord_card_terminal_stage_id' => 53,
                ],
            ]])
            ->secret('kanban/writeback-token', 'wb-token')
            ->secret('github/token', 'gh-token');
        config(['bridge.writeback.correlation' => 'scan']);
        Http::fake($stubs + [
            // The answers of GitHub (hooks and user) keep the webhook and token checks healthy; the
            // catch-all has the wrong shape for both. The hook URL must deliver to this install.
            '*/repos/owner/repo/hooks*' => Http::response([['id' => 1, 'config' => ['url' => 'https://bridge.example.com/webhooks/github?b=owner/repo']]]),
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 1, 'payload' => []]]]),
            '*/boards/8/preload.json' => Http::response(['data' => ['workflows' => [['stages' => [
                ['id' => 50, 'name' => 'In Progress', 'position' => 1024.0],
                ['id' => 53, 'name' => 'Done', 'position' => 2048.0],
                ['id' => 54, 'name' => "Won't Do", 'position' => 3072.0],
            ]]]]]),
            'https://api.github.com/user' => Http::response(['login' => 'gh-bot']),
            '*' => Http::response(['data' => []]),
        ]);
    }
}
