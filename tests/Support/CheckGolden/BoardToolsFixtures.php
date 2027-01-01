<?php

namespace Tests\Support\CheckGolden;

use App\Models\BoardToolsClientCall;
use Illuminate\Support\Facades\Http;

/** Board tools over http, and the opt-in probes. {@see SshFixtures} has the ssh transport. */
final class BoardToolsFixtures
{
    /** @return list<GoldenFixture> */
    public static function all(): array
    {
        return [...self::http(), ...self::optInProbes()];
    }

    /** @return list<GoldenFixture> */
    private static function http(): array
    {
        return [
            // Nothing in the output is specific to http, so the subject is that the checks ran at all.
            new GoldenFixture(
                'board-tools-http-enabled',
                fn (GoldenInstall $i) => self::httpInstall($i),
                subjects: ['board_tools: agent prod-agent:'],
            ),
            // The same install after the seat made a call.
            new GoldenFixture(
                'board-tools-client-half-wired',
                function (GoldenInstall $i): void {
                    self::httpInstall($i);
                    self::recordCall(['transport' => 'http']);
                },
                subjects: ['client half REPORTED — a successful board-tools call for this agent was recorded 3h ago, over http'],
            ),
            new GoldenFixture(
                'board-tools-without-board-scope',
                fn (GoldenInstall $i) => $i->boot()
                    ->agent('prod-agent', GoldenInstall::KANBAN_AGENT_YAML
                        ."board_tools:\n  enabled: true\n  transport: http\n".self::bearerYaml($i))
                    ->secret('tools-bearer', 'bearer-value'),
                subjects: ['every enabled board_tools agent is scope-less (CI tools only), so there is no board to read'],
            ),
        ];
    }

    /** @return list<GoldenFixture> */
    private static function optInProbes(): array
    {
        return [
            // The flag was given, so the probe owes an answer even with nothing to probe.
            new GoldenFixture(
                'probe-tools-with-no-enabled-agent',
                function (GoldenInstall $i): array {
                    $i->bootWithKanbanAgent();

                    return ['args' => ['--probe-tools' => 'https://bridge.example.com/agent-tools/call']];
                },
                subjects: ['--probe-tools was given but no agent has an enabled board_tools block'],
            ),
            // The pair of the fixture above, without the flag. Its output is that of `minimal` on
            // purpose; `CheckGoldenTest::CONTROL_PAIRS` declares it.
            new GoldenFixture(
                'no-opt-in-probes-requested',
                fn (GoldenInstall $i) => $i->bootWithKanbanAgent()->secret('kanban/writeback-token', 'wb-token'),
                subjects: ['agent config ok: prod-agent'],
                absent: ['board_tools probe:'],
            ),
        ];
    }

    /**
     * An install with one agent whose board tools are on, a token, and a board that answers.
     *
     * @param  string  $transport  the `transport:` line, or '' to leave the setting out
     * @param  string  $auth  the `auth:` block, which only http takes
     */
    public static function install(GoldenInstall $i, string $transport, string $auth = ''): void
    {
        $i->boot()
            ->agent('prod-agent', GoldenInstall::KANBAN_AGENT_YAML
                ."board_tools:\n{$transport}  board_id: 10\n  swimlane_id: 4\n  create_stage_id: 55\n{$auth}")
            ->secret('kanban/writeback-token', 'wb-token');
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [], 'meta' => ['total' => 0]]),
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [['stages' => [
                ['id' => 55, 'name' => 'Backlog', 'position' => 1024.0],
            ]]], 'swimlanes' => [['id' => 4, 'name' => 'Default']], 'permissions' => ['board.view', 'task.move', 'task.update']]]),
        ]);
    }

    /**
     * A successful call by the agent. The output shows its age, so the time is relative to now, and
     * the half hour keeps it at `3h` for as long as a run takes.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function recordCall(array $attributes): void
    {
        BoardToolsClientCall::query()->create($attributes + [
            'agent' => 'prod-agent',
            'last_success_at' => now()->subHours(3)->subMinutes(30),
        ]);
    }

    private static function httpInstall(GoldenInstall $i): void
    {
        self::install($i, "  transport: http\n", self::bearerYaml($i));
        $i->secret('tools-bearer', 'bearer-value');
    }

    /** Under `board_tools`, not `channel`: a channel bearer without a `channel.url` is refused. */
    private static function bearerYaml(GoldenInstall $i): string
    {
        return "  auth:\n    token_path: ".$i->path('tools-bearer')."\n";
    }
}
