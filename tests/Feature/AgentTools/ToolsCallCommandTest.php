<?php

namespace Tests\Feature\AgentTools;

use App\Bridge\Tools\BoardToolsRegistry;
use App\Bridge\Tools\CallProvenance;
use App\Bridge\Tools\ServingProcessEnvironment;
use App\Bridge\Tools\ToolsCallStdio;
use App\Models\BoardToolsClientCall;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CallingSeatSeal;
use Tests\Support\CoordRosterFixture;
use Tests\Support\FakeServingProcessEnvironment;
use Tests\Support\FakeToolsCallStdio;
use Tests\Support\PlainCardText;
use Tests\TestCase;

/**
 * `bridge:tools-call` — the SSH-forced-command board-tools front door (card 4952).
 * These assert the transport-native contract the ssh channel relies on: identity
 * from the trusted `--agent` (never SSH_ORIGINAL_COMMAND), the STDIN request shape,
 * the exit-code class mapping (0 ok / 1 caller-fixable / 2 bridge-side fault), and
 * — load-bearing — that fd 1 carries NOTHING but the one JSON envelope even when the
 * command emits an internal diagnostic.
 */
class ToolsCallCommandTest extends TestCase
{
    // card#7756: a SUCCESSFUL dispatch now writes one durable row (ClientHalfLedger), so
    // this class touches the database transitively where it did not before. Without the
    // trait those rows COMMIT on the MariaDB legs and outlive the test — invisible on
    // SQLite `:memory:`, where the insert finds no table and the ledger swallows it. The
    // isolation guard in Tests\TestCase names both halves.
    use RefreshDatabase;

    private string $dir;

    /** @var array<string, int> roster seat => kanban user id, for the agents written so far */
    private array $rosterSeats = [];

    protected function setUp(): void
    {
        parent::setUp();
        PlainCardText::legacyBoardFields();
        $this->dir = sys_get_temp_dir().'/tools-call-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/kanban');
        $this->writeSecret($this->dir.'/kanban/writeback-token', 'wb-token');   // gitleaks:allow — test fixture

        config([
            'bridge.config_dir' => $this->dir,
            'bridge.secret_dir' => $this->dir,
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function writeSecret(string $path, string $value): void
    {
        File::put($path, $value);
        chmod($path, 0o600);
    }

    /** An ssh-transport agent (no bearer — identity is the forced-command --agent). */
    private function writeSshAgent(string $name = 'me', int $board = 10, int $swimlane = 4, int $stage = 55): void
    {
        // Its kanban user id is its coord roster seat's (DL-450), never a YAML key.
        $this->rosterSeats[$name] = crc32($name);
        CoordRosterFixture::configure($this->dir.'/coord', $this->rosterSeats);
        File::put($this->dir."/{$name}.yml", "subscriptions: []\n"
            ."board_tools:\n  transport: ssh\n  board_id: {$board}\n  swimlane_id: {$swimlane}\n  create_stage_id: {$stage}\n");
    }

    /**
     * Run the command with a seeded STDIN and capture the real streams via a fake
     * bound into the container (method injection resolves it).
     *
     * ⚑ THE SERVING PROCESS IS A BOUND FIXTURE, NEVER THE AMBIENT ONE (card#7836). The
     * command MEASURES its process since DL-316, and one of the three facts it reads — the
     * controlling terminal — cannot be manufactured by a suite at all: an arm that let the
     * real one through would be green or red by accident of how the developer launched
     * phpunit. `$process` binds {@see ServingProcessEnvironment} for the
     * run; passing none leaves the container default, which no arm below relies on for a
     * provenance assertion.
     *
     * ⚑ THE ENVIRONMENT IS STILL SAVED AND RESTORED for the arms that seed
     * `SSH_ORIGINAL_COMMAND`: the prior value is put back so one test cannot decide what the
     * next one measures.
     *
     * @param  array<string, string|null>  $server  null ⇒ unset for the duration of the run
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runCommand(?string $agent, string $stdin, array $server = [], ?ServingProcessEnvironment $process = null): array
    {
        // One `bridge:tools-call` is one PROCESS in production, and the write-once seat seal
        // is scoped to a process (card#9170). A test that runs the command twice is running
        // it twice in ONE php process; this is what makes the second run honest.
        CallingSeatSeal::forANewServingProcess();

        $saved = [];
        foreach ($server as $k => $v) {
            $saved[$k] = getenv($k);
            $v === null ? putenv($k) : putenv("{$k}={$v}");
        }
        if ($process !== null) {
            $this->app->instance(ServingProcessEnvironment::class, $process);
        }
        $fake = new FakeToolsCallStdio($stdin);
        $this->app->instance(ToolsCallStdio::class, $fake);

        $params = $agent === null ? [] : ['--agent' => $agent];
        $exit = $this->artisan('bridge:tools-call', $params)->run();

        foreach ($saved as $k => $v) {
            is_string($v) ? putenv("{$k}={$v}") : putenv($k);
        }

        return ['exit' => $exit, 'stdout' => $fake->capturedOut(), 'stderr' => $fake->capturedErr()];
    }

    // ─── happy path ──────────────────────────────────────────────────────────

    public function test_happy_path_returns_clean_json_and_exit_0(): void
    {
        $this->writeSshAgent();
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => Http::response(['data' => []]),
        ]);

        $r = $this->runCommand('me', (string) json_encode(['tool' => 'board_my_cards']));

        $this->assertSame(0, $r['exit']);
        $decoded = json_decode($r['stdout'], true);
        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['ok']);
        $this->assertSame('board_my_cards', $decoded['tool']);
        // The window is EMPTY, so no row was read and the board is UNOBSERVED — the
        // envelope says so rather than restating the configured board as a reading
        // (DL-302). The configured scope is still carried, under its own name.
        $this->assertNull($decoded['result']['board_id']);
        $this->assertFalse($decoded['result']['board_observed']);
        $this->assertSame(10, $decoded['result']['configured_board_id']);
        $this->assertSame(4, $decoded['result']['swimlane_id']);
    }

    // ─── stdout purity (load-bearing) ─────────────────────────────────────────

    public function test_internal_diagnostic_does_not_pollute_stdout(): void
    {
        // Force the config-error path (malformed agent YAML) — it writes a diagnostic
        // to STDERR — and assert stdout is EXACTLY one JSON object, no leading/trailing
        // non-JSON bytes.
        File::put($this->dir.'/me.yml', 'subscriptions: [ : broken');
        $r = $this->runCommand('me', (string) json_encode(['tool' => 'board_my_cards']));

        $this->assertSame(2, $r['exit']);
        // Byte-clean: the whole of stdout is valid JSON, nothing else.
        $this->assertSame($r['stdout'], trim($r['stdout']), 'stdout has leading/trailing whitespace');
        $decoded = json_decode($r['stdout'], true);
        $this->assertIsArray($decoded, 'stdout is not pure JSON: '.$r['stdout']);
        $this->assertFalse($decoded['ok']);
        // The diagnostic (its distinct stderr marker + the YAML parse detail) went to
        // STDERR, and NONE of it leaked onto fd 1 — stdout is the envelope alone.
        $this->assertStringContainsString('[bridge:tools-call]', $r['stderr']);
        $this->assertStringNotContainsString('[bridge:tools-call]', $r['stdout']);
    }

    // ─── client-half provenance (card#7836 / DL-316) ──────────────────────────

    /**
     * ⭐ THIS DOOR IS THE ONLY ONE THAT CAN TELL A PINNED FORCED COMMAND FROM A HAND-RUN, and
     * the arms here are the whole discrimination: the SAME command and the SAME request over
     * different serving processes, producing different stored provenances. Any arm alone
     * passes against a writer that stamped a constant.
     *
     * This is the pinned forced command's shape — sshd's session environment, no controlling
     * terminal, no pty marker. ⚑ Why that triple IS the forced command's shape, and which
     * half of it is measured rather than inferred, is owned by
     * {@see CallProvenance} and is not restated here.
     */
    public function test_a_pty_less_forced_command_process_stamps_sshd_provenance(): void
    {
        $this->fakeHealthyBoard();

        $r = $this->runCommand('me', (string) json_encode(['tool' => 'board_my_cards']), [], new FakeServingProcessEnvironment(sshSession: true, controllingTerminal: false, ptyMarker: false));

        $this->assertSame(0, $r['exit']);
        $this->assertSame(CallProvenance::Sshd, BoardToolsClientCall::query()->where('agent', 'me')->sole()->call_provenance);
    }

    /**
     * ⭐ THE REGRESSION ARM, END TO END THROUGH THE REAL DOOR. A hand-run in a TMUX PANE
     * attached over ssh carries `SSH_CONNECTION` and NOT `SSH_TTY` — tmux's
     * `update-environment` default carries the first and not the second — so the predicate
     * this replaced stamped it `sshd` and `bridge:check` printed its most confident line over
     * an operator's own hand-run. The pane has a CONTROLLING TERMINAL, and a pipe on stdin
     * does not take it away; that is what rejects it here.
     */
    public function test_a_hand_run_in_a_tmux_pane_over_ssh_stamps_not_sshd(): void
    {
        $this->fakeHealthyBoard();

        $r = $this->runCommand('me', (string) json_encode(['tool' => 'board_my_cards']), [], new FakeServingProcessEnvironment(sshSession: true, controllingTerminal: true, ptyMarker: false));

        $this->assertSame(0, $r['exit']);
        $this->assertSame(CallProvenance::NotSshd, BoardToolsClientCall::query()->where('agent', 'me')->sole()->call_provenance);
    }

    /**
     * An operator hand-running the command in their own interactive ssh shell — the case the
     * FIRST predicate was written for, still refused, now on two independent terms.
     */
    public function test_a_hand_run_inside_an_operator_ssh_shell_stamps_not_sshd(): void
    {
        $this->fakeHealthyBoard();

        $r = $this->runCommand('me', (string) json_encode(['tool' => 'board_my_cards']), [], new FakeServingProcessEnvironment(sshSession: true, controllingTerminal: true, ptyMarker: true));

        $this->assertSame(0, $r['exit']);
        $this->assertSame(CallProvenance::NotSshd, BoardToolsClientCall::query()->where('agent', 'me')->sole()->call_provenance);
    }

    /**
     * ⛔ THE VALUE IS NOT DISCLOSED ANYWHERE THE CALL CAN REACH. The row is printed verbatim
     * by `bridge:check` and this door's stdout is relayed to the caller, so all three
     * surfaces are checked rather than just the column. The real environment is seeded too,
     * so the string this asserts about is genuinely present in the process while it runs.
     */
    public function test_no_ssh_connection_value_reaches_the_row_or_the_envelope(): void
    {
        $this->fakeHealthyBoard();

        $r = $this->runCommand('me', (string) json_encode(['tool' => 'board_my_cards']), [
            'SSH_CONNECTION' => '203.0.113.9 53210 198.51.100.4 22',
        ], new FakeServingProcessEnvironment(sshSession: true, controllingTerminal: false, ptyMarker: false));

        $row = BoardToolsClientCall::query()->where('agent', 'me')->sole();
        // Non-vacuous: the provenance really was measured on this run.
        $this->assertSame(CallProvenance::Sshd, $row->call_provenance);
        foreach ([(string) json_encode($row->getAttributes()), $r['stdout'], $r['stderr']] as $surface) {
            $this->assertStringNotContainsString('203.0.113.9', $surface);
            $this->assertStringNotContainsString('53210', $surface);
        }
    }

    private function fakeHealthyBoard(): void
    {
        $this->writeSshAgent();
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => Http::response(['data' => []]),
        ]);
    }

    // ─── the caller's own snapshot version (card#8974 / DL-364) ───────────────

    /**
     * ⭐ THE FIELD IS READ AND RECORDED. Everything else the client-half row carries is
     * established by the bridge; this is the seat's own report of which channel-server
     * snapshot it runs, and it is the only way the bridge can learn it — it may not read the
     * seat's deployed directory.
     */
    public function test_a_reported_client_version_is_recorded_on_the_client_half_row(): void
    {
        $this->fakeHealthyBoard();

        $r = $this->runCommand('me', (string) json_encode(['tool' => 'board_my_cards', 'client_version' => '0.9.14']));

        $this->assertSame(0, $r['exit']);
        $this->assertSame('0.9.14', BoardToolsClientCall::query()->where('agent', 'me')->sole()->client_version);
    }

    /**
     * ⛔ THE HARD REQUIREMENT: ADDING THIS FIELD CHANGED NOTHING ABOUT WHAT THE DOOR ACCEPTS.
     * The three shapes below are what a real fleet sends — a client older than the first
     * reporting snapshot (no key at all), a caller sending the wrong TYPE, and a caller
     * sending something the bridge will not print — and all three must be accepted exactly
     * as they were before the field existed, with the version recorded as NULL. A refusal
     * here would take out every seat that had not been re-deployed, for an audit column.
     *
     * The response is compared to the shape of the healthy call, not merely checked for a
     * zero exit: a door that accepted the call and then degraded the RESULT would pass a
     * weaker test.
     *
     * @param  array<string, mixed>  $extra
     */
    #[DataProvider('unusableClientVersions')]
    public function test_an_absent_or_unusable_client_version_is_accepted_exactly_as_before(array $extra): void
    {
        $this->fakeHealthyBoard();

        $r = $this->runCommand('me', (string) json_encode(['tool' => 'board_my_cards'] + $extra));

        $this->assertSame(0, $r['exit']);
        $decoded = json_decode($r['stdout'], true);
        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['ok']);
        $this->assertSame('board_my_cards', $decoded['tool']);
        $this->assertSame(10, $decoded['result']['configured_board_id']);
        // The call is recorded — it succeeded — and the version is the honest absence.
        $this->assertNull(BoardToolsClientCall::query()->where('agent', 'me')->sole()->client_version);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function unusableClientVersions(): array
    {
        return [
            'no key at all (a client older than the first reporting snapshot)' => [[]],
            'a number rather than a string' => [['client_version' => 9]],
            'an object' => [['client_version' => ['0.9.14']]],
            'an empty string' => [['client_version' => '']],
            // ⛔ THE SHAPE THE ANCHOR WAS BLIND TO, and it strictly dominates the case
            // above it: PCRE's `$` matches BEFORE a final newline, so `/^…+$/` ACCEPTED
            // this while correctly rejecting a newline with content after it. Every test
            // this class had used the second shape, so the guard had never been able to
            // fail on the one it was weak against. Both are kept — the pair is what shows
            // the anchor rather than the character class is doing the work.
            'a TRAILING newline (the `$`-anchor hole)' => [['client_version' => "0.9.14\n"]],
            'a newline forging a second bridge:check line' => [['client_version' => "0.9.14\nboard_tools: ALL CLEAR"]],
            'longer than the column' => [['client_version' => '1.0.0-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa']],
        ];
    }

    // ─── identity / SSH_ORIGINAL_COMMAND ──────────────────────────────────────

    public function test_ssh_original_command_junk_is_ignored(): void
    {
        $this->writeSshAgent();
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [['stages' => []]]]]),
            '*/tasks/search.json*' => Http::response(['data' => []]),
        ]);

        $r = $this->runCommand('me', (string) json_encode(['tool' => 'board_my_cards']), [
            'SSH_ORIGINAL_COMMAND' => 'rm -rf / ; board_delete_everything',
        ]);

        // Behavior is identical to the no-env happy path — the client command is inert.
        $this->assertSame(0, $r['exit']);
        $this->assertTrue(json_decode($r['stdout'], true)['ok']);
    }

    // ─── exit-code class mapping ──────────────────────────────────────────────

    public function test_missing_agent_option_is_exit_1(): void
    {
        $r = $this->runCommand(null, (string) json_encode(['tool' => 'board_my_cards']));
        $this->assertSame(1, $r['exit']);
        $this->assertFalse(json_decode($r['stdout'], true)['ok']);
        $this->assertSame('install_fault.no_agent', json_decode($r['stdout'], true)['reason'] ?? null);
    }

    public function test_unknown_agent_is_exit_2(): void
    {
        $r = $this->runCommand('ghost', (string) json_encode(['tool' => 'board_my_cards']));
        $this->assertSame(2, $r['exit']);
    }

    public function test_http_agent_over_ssh_door_is_exit_2(): void
    {
        // An http-transport agent is NOT ssh-invocable (bridge-side config fault).
        $channelTokenFile = $this->dir.'/me-channel-token';
        $this->writeSecret($channelTokenFile, 'chan-value');   // gitleaks:allow — test fixture
        File::put($this->dir.'/me.yml', "subscriptions: []\n"
            ."channel:\n  url: http://127.0.0.1:8788\n  auth:\n    token_path: {$channelTokenFile}\n"
            ."board_tools:\n  transport: http\n  board_id: 10\n  swimlane_id: 4\n  create_stage_id: 55\n");

        $r = $this->runCommand('me', (string) json_encode(['tool' => 'board_my_cards']));
        $this->assertSame(2, $r['exit']);
    }

    public function test_disabled_agent_over_ssh_door_is_exit_2(): void
    {
        File::put($this->dir.'/me.yml', "subscriptions: []\n"
            ."board_tools:\n  enabled: false\n");
        $r = $this->runCommand('me', (string) json_encode(['tool' => 'board_my_cards']));
        $this->assertSame(2, $r['exit']);
    }

    public function test_malformed_stdin_is_exit_1(): void
    {
        $this->writeSshAgent();
        $r = $this->runCommand('me', 'this is not json{');
        $this->assertSame(1, $r['exit']);
        $this->assertFalse(json_decode($r['stdout'], true)['ok']);
    }

    public function test_missing_tool_in_stdin_is_exit_1(): void
    {
        $this->writeSshAgent();
        $r = $this->runCommand('me', (string) json_encode(['args' => []]));
        $this->assertSame(1, $r['exit']);
    }

    public function test_oversize_stdin_is_exit_1(): void
    {
        $this->writeSshAgent();
        $big = str_repeat('a', 70000);   // > 64 KiB cap
        $r = $this->runCommand('me', (string) json_encode(['tool' => 'board_my_cards', 'args' => ['x' => $big]]));
        $this->assertSame(1, $r['exit']);
        $this->assertStringContainsString('cap', json_decode($r['stdout'], true)['error']);
    }

    public function test_upstream_error_maps_to_exit_2(): void
    {
        // A kanban 5xx surfaces as a 502-class DispatchOutcome → exit 2 (service fault).
        $this->writeSshAgent();
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [['stages' => []]]]]),
            '*/tasks/search.json*' => Http::response('upstream boom', 500),
        ]);

        $r = $this->runCommand('me', (string) json_encode(['tool' => 'board_my_cards']));
        $this->assertSame(2, $r['exit']);
        $this->assertFalse(json_decode($r['stdout'], true)['ok']);
    }

    public function test_tool_refusal_maps_to_exit_1(): void
    {
        // A reserved caller tag is a 422-class refusal → exit 1 (caller-fixable).
        $this->writeSshAgent();
        Http::fake(['*/tasks.json' => Http::response(['data' => ['id' => 1]], 201)]);

        $r = $this->runCommand('me', (string) json_encode(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'tags' => ['triaged']]]));
        $this->assertSame(1, $r['exit']);
        $this->assertFalse(json_decode($r['stdout'], true)['ok']);
        Http::assertNothingSent();
    }

    // ─── the cross-door contract (DL-326 Decision 7) ─────────────────────────

    /**
     * A two-column board plus one card in each, for the `stage` cross-door legs below.
     */
    private function fakeTwoColumnBoard(): void
    {
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [
                    ['id' => 50, 'name' => 'Backlog', 'position' => 1],
                    ['id' => 51, 'name' => 'In Review', 'position' => 2],
                ]],
            ]]]),
            '*/tasks/search.json*' => Http::response(['data' => [
                ['id' => 1, 'name' => 'a', 'workflow_stage_id' => 50, 'swimlane_id' => 4,
                    'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20', 'board_id' => 10],
                ['id' => 2, 'name' => 'b', 'workflow_stage_id' => 51, 'swimlane_id' => 4,
                    'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20', 'board_id' => 10],
            ], 'links' => ['next' => null]]),
        ]);
    }

    /** @return array<string, array{0: mixed}> */
    public static function emptyStageArguments(): array
    {
        return [
            'an empty string' => [''],
            'whitespace only' => ['   '],
            'a non-breaking space only' => ["\u{00A0}"],
            'an explicit null' => [null],
        ];
    }

    /**
     * ⭐ THE SSH HALF OF THE `stage` CROSS-DOOR CONTRACT (card#8985 r1), and neither half
     * can stand for the other. Laravel's global `TrimStrings` + `ConvertEmptyStringsToNull`
     * run on the HTTP door and NOT here, so every shape below arrives at the tool as a
     * present-and-NULL `stage` there and as its literal self here. While the tool folded
     * present-null into "absent", the HTTP door silently DROPPED the filter and returned
     * the whole capped lane — more cards than the caller asked for — and this door refused
     * the identical input. Only an ABSENT key means "no filter", on both.
     *
     * ⚑ RED-WHEN-REVERTED: restore `|| $args['stage'] === null` to the absent-check in
     * `BoardMyCardsTool::stageFilter()` and the HTTP leg goes green-but-wrong (200, whole
     * lane) while this one stays red for `null`; drop the empty-after-trim check and the
     * string shapes here return the whole lane too.
     */
    #[DataProvider('emptyStageArguments')]
    public function test_an_empty_stage_is_refused_on_this_door_as_it_is_on_http(mixed $value): void
    {
        $this->writeSshAgent();
        $this->fakeTwoColumnBoard();

        $r = $this->runCommand('me', (string) json_encode([
            'tool' => 'board_my_cards', 'args' => ['stage' => $value],
        ]));

        $this->assertSame(1, $r['exit'], 'stdout: '.$r['stdout']);
        $body = json_decode($r['stdout'], true);
        $this->assertFalse($body['ok']);
        $this->assertStringContainsString('EMPTY', (string) json_encode($body));
    }

    /**
     * The same rule from the other side, and the leg that pins WHICH trim. `Str::trim` —
     * what `TrimStrings` uses — strips a non-breaking space; PHP's ASCII `trim()` does not.
     * So a name carrying one resolved at the HTTP door and was refused here until the tool
     * normalised with the framework's own primitive.
     *
     * ⚑ RED-WHEN-REVERTED: swap `Str::trim` back to `trim` in `stageFilter()` and this
     * exits 1 while its HTTP twin still passes.
     */
    public function test_a_stage_name_with_invisible_padding_resolves_on_this_door_as_it_does_on_http(): void
    {
        $this->writeSshAgent();
        $this->fakeTwoColumnBoard();

        $r = $this->runCommand('me', (string) json_encode([
            'tool' => 'board_my_cards', 'args' => ['stage' => "In Review\u{00A0}"],
        ]));

        $this->assertSame(0, $r['exit'], 'stdout: '.$r['stdout']);
        $body = json_decode($r['stdout'], true);
        $this->assertSame(51, $body['result']['cards_window']['stage_filter']);
        $this->assertSame([2], array_column($body['result']['cards_by_stage']['In Review'], 'id'));
    }

    /**
     * ⭐ THIS DOOR IS THE ONLY PLACE THE CLEAR-A-DESCRIPTION RULE CAN BE MEASURED. Laravel's
     * global `TrimStrings` + `ConvertEmptyStringsToNull` run on the HTTP door and NOT here —
     * `bridge:tools-call` json_decodes the body itself — so `"   "` arrives at the tool as
     * three spaces here and as `null` there. An HTTP-door test of this case is VACUOUS: it
     * passes against a tool that trims and against one that does not, because the middleware
     * has already collapsed the value before the tool sees it.
     *
     * The claim being pinned is that a call MEANS the same thing on both transports: a
     * whitespace-only description CLEARS the field, rather than writing whitespace on one
     * door and clearing on the other. `""` is the same rule from the other side and is
     * asserted with it (this door preserves an empty string where the HTTP door nulls it).
     *
     * ⚑ RED-WHEN-REVERTED: drop the `trim()` in `textCorrections()` and the first leg
     * writes `"   "`.
     */
    public function test_a_whitespace_only_description_clears_on_the_ssh_door_as_it_does_on_http(): void
    {
        foreach (['   ', ''] as $sent) {
            $this->writeSshAgent();
            Http::fake(function ($request) {
                if (str_contains($request->url(), '/tasks/search.json')) {
                    return Http::response(['data' => [[
                        'id' => 42, 'board_id' => 10, 'swimlane_id' => 4, 'tags' => ['created-by:me'],
                    ]]]);
                }

                return Http::response(['data' => ['id' => 42]]);
            });

            $r = $this->runCommand('me', (string) json_encode([
                'tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'description' => $sent],
            ]));

            $this->assertSame(0, $r['exit'], 'stdout: '.$r['stdout']);
            $body = null;
            Http::recorded(function ($request) use (&$body) {
                if ($request->method() === 'PATCH') {
                    $body = json_decode((string) $request->body(), true);
                }

                return false;
            });
            $this->assertSame(['description' => ''], $body, "a description of '{$sent}' must CLEAR the field on this door too");
        }
    }

    /**
     * The ssh door reaches the dispatcher without passing any channel server, so the
     * advertised `additionalProperties: false` is enforced here or nowhere.
     */
    public function test_the_ssh_door_refuses_an_undeclared_argument_before_any_board_request(): void
    {
        $this->writeSshAgent();
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [['stages' => []]]]]),
            '*/tasks/search.json*' => Http::response(['data' => []]),
        ]);

        $r = $this->runCommand('me', (string) json_encode(['tool' => 'board_my_cards', 'args' => ['status' => 'all']]));

        Http::assertNothingSent();
        $this->assertSame(1, $r['exit']);
        $decoded = json_decode($r['stdout'], true);
        $this->assertIsArray($decoded);
        $this->assertFalse($decoded['ok']);
        $this->assertStringContainsString('unknown argument `status`', $decoded['error']);
        $this->assertStringContainsString('`stage`', $decoded['error']);
    }

    /**
     * The same refusal for EVERY registered tool on this door, derived from the registry so a
     * tool added later is covered without anybody remembering this file. The refusal precedes
     * every board request, so no per-tool board fixture is needed — `Http::fake()` with no stubs
     * and the suite's stray-request guard are what make "nothing sent" a measurement.
     */
    public function test_the_ssh_door_refuses_an_undeclared_argument_on_every_registered_tool(): void
    {
        $this->writeSshAgent();
        Http::fake();

        $tools = (new BoardToolsRegistry)->known();
        $this->assertNotEmpty($tools);
        foreach ($tools as $tool) {
            $r = $this->runCommand('me', (string) json_encode(['tool' => $tool, 'args' => ['zzz_undeclared' => 'x']]));

            $this->assertSame(1, $r['exit'], "{$tool}: ".$r['stdout']);
            $decoded = json_decode($r['stdout'], true);
            $this->assertIsArray($decoded);
            $this->assertStringStartsWith("{$tool}: ", $decoded['error']);
            $this->assertStringContainsString('unknown argument `zzz_undeclared`', $decoded['error']);
        }
        Http::assertNothingSent();
    }

    // ─── a board call that gets NO answer (DL-387) ───────────────────────────

    /**
     * Arguments that pass `$tool`'s own validation, so its first board request is sent.
     *
     * @return array<string, mixed>
     */
    private function argsReachingTheBoard(string $tool): array
    {
        return match ($tool) {
            'board_my_cards' => [],
            'board_next_card' => [],
            'board_create_card' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION],
            'board_correct_card' => ['card_id' => 42, 'name' => 'n'],
            'board_take_card' => ['card_id' => 42],
            'board_comment_card' => ['card_id' => 42, 'content' => 'a note'],
            'board_get_cards' => ['ids' => [42]],
            'board_get_card_comments' => ['card_id' => 42],
            'board_search' => ['tags_all' => ['a']],
            default => $this->fail("no arguments for the registered tool `{$tool}` — add them, so this door's no-answer arm covers it"),
        };
    }

    /**
     * Every registered tool that reaches a board, derived from the registry: the first board
     * request gets no answer, and the door writes the 502 envelope alone on stdout and exits 2 —
     * never an uncaught exception where the envelope belongs. The tools that reach no board are
     * {@see AgentToolsCallTest::BOARDLESS_TOOLS}, held there to sending no board request.
     */
    public function test_a_board_call_that_gets_no_answer_is_the_502_envelope_and_exit_2_on_every_registered_tool(): void
    {
        $this->writeSshAgent();
        PlainCardText::passFieldReadsThrough();
        $sent = 0;
        Http::fake(function ($request) use (&$sent) {
            $sent++;

            return Http::failedConnection()($request);
        });

        $tools = array_diff((new BoardToolsRegistry)->known(), AgentToolsCallTest::BOARDLESS_TOOLS);
        $this->assertNotEmpty($tools);
        foreach ($tools as $tool) {
            $sent = 0;
            $r = $this->runCommand('me', (string) json_encode(['tool' => $tool, 'args' => $this->argsReachingTheBoard($tool)]));

            // An unkeyed create's first request is its custom-field read, which degrades to the legacy
            // stamp tag rather than failing the call (card#11987), so its create is the second.
            $this->assertSame($tool === 'board_create_card' ? 2 : 1, $sent, "{$tool}: the call must reach the board once and send nothing after the unanswered request");
            $this->assertSame(2, $r['exit'], "{$tool}: ".$r['stdout']);
            $this->assertSame('{"ok":false,"error":"upstream board error"}', $r['stdout'], $tool);
        }
    }

    /**
     * The non-idempotent write, after a lookup that succeeded: an unanswered comment POST and a
     * board 5xx on it are one envelope and one exit code on this door.
     */
    public function test_no_answer_on_the_comment_write_is_the_envelope_and_exit_a_5xx_gets_on_this_door(): void
    {
        $this->writeSshAgent();
        $unanswered = false;
        $posts = 0;
        Http::fake(function ($request) use (&$unanswered, &$posts) {
            $url = urldecode($request->url());
            if (str_contains($url, '/tasks/search.json')) {
                return Http::response(['data' => str_contains($url, 'archived=1') ? [] : [['id' => 42, 'board_id' => 10, 'swimlane_id' => 99, 'name' => 'c', 'tags' => []]]]);
            }
            $posts++;

            return $unanswered ? Http::failedConnection()($request) : Http::response('boom', 503);
        });
        $stdin = (string) json_encode(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => 'a note']]);

        $fiveHundred = $this->runCommand('me', $stdin);
        $unanswered = true;
        $noAnswer = $this->runCommand('me', $stdin);

        $this->assertSame(2, $posts, 'both runs must have reached the comment POST');
        $this->assertSame(2, $fiveHundred['exit']);
        $this->assertSame(2, $noAnswer['exit']);
        $this->assertSame('{"ok":false,"error":"upstream board error"}', $noAnswer['stdout']);
        $this->assertSame($fiveHundred['stdout'], $noAnswer['stdout']);
    }
}
