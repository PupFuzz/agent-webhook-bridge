<?php

namespace Tests\Feature\AgentTools;

use App\Bridge\Support\ExternalReferenceNormalizer;
use App\Bridge\Tools\BoardCallRefusal;
use App\Bridge\Tools\BoardCorrectCardTool;
use App\Bridge\Tools\BoardMyCardsTool;
use App\Bridge\Tools\BoardTakeCardTool;
use App\Bridge\Tools\BoardToolsRegistry;
use App\Bridge\Tools\CallProvenance;
use App\Bridge\Tools\ClientCapabilities;
use App\Bridge\Tools\ServingProcessEnvironment;
use App\Bridge\Writeback\KanbanFieldLimits;
use App\Http\Controllers\AgentTools\AgentToolsController;
use App\Models\BoardToolsClientCall;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CallingSeatSeal;
use Tests\Support\CoordRosterFixture;
use Tests\Support\FakeServingProcessEnvironment;
use Tests\Support\KanbanBoardStatus;
use Tests\Support\KanbanSearchSim;
use Tests\Support\PlainCardText;
use Tests\TestCase;

/**
 * POST /agent-tools/call — the two-way board tools ingress (DL-217). Security-
 * significant: these assert the guard DECISIONS (loopback gate, bearer
 * resolution, swimlane-force, tag/charset sanitization, idempotency), each
 * mutation-checked by also asserting the side effect that must NOT happen (no
 * create on a refusal).
 */
class AgentToolsCallTest extends TestCase
{
    // card#7756: a SUCCESSFUL dispatch now writes one durable row (ClientHalfLedger), so
    // this class touches the database transitively where it did not before. Without the
    // trait those rows COMMIT on the MariaDB legs and outlive the test — invisible on
    // SQLite `:memory:`, where the insert finds no table and the ledger swallows it. The
    // isolation guard in Tests\TestCase names both halves.
    use RefreshDatabase;

    private string $dir;

    /** @var array<string, int|null> roster seat => kanban user id (null: a seat with no id) — DL-450 */
    private array $rosterSeats = [];

    /** Give $seat the kanban user $id (null: none) in the coord roster, the one place it is read from. */
    private function seat(string $seat, ?int $id): void
    {
        $this->rosterSeats[$seat] = $id;
        CoordRosterFixture::configure($this->dir.'/coord', $this->rosterSeats);
    }

    private string $token = 'tools-bearer-abc123';   // gitleaks:allow — test fixture

    protected function setUp(): void
    {
        parent::setUp();
        PlainCardText::legacyBoardFields();
        $this->dir = sys_get_temp_dir().'/agent-tools-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/kanban');

        $this->writeSecret($this->dir.'/kanban/writeback-token', 'wb-token');   // gitleaks:allow — test fixture
        $this->writeAgent('me', $this->token, [
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ]);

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

    /** @param array<string, int> $scope */
    private function writeAgent(string $name, string $tokenValue, array $scope, ?string $extra = null): void
    {
        $tokenFile = $this->dir."/{$name}-tools-token";
        $this->writeSecret($tokenFile, $tokenValue);

        $this->seat($name, crc32($name));
        $yaml = "subscriptions: []\nboard_tools:\n  enabled: true\n  transport: http\n  auth:\n    token_path: {$tokenFile}\n  board_id: {$scope['board_id']}\n  swimlane_id: {$scope['swimlane_id']}\n  create_stage_id: {$scope['create_stage_id']}\n".($extra ?? '');
        File::put($this->dir."/{$name}.yml", $yaml);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $server
     */
    private function callTool(array $body, ?string $bearer = null, array $server = [], string $uri = '/agent-tools/call')
    {
        // Each call models its own FPM request, i.e. its own process, which is what the
        // write-once seat seal is scoped to (card#9170). Seven tests in this class drive the
        // door twice on purpose; in production those are two processes.
        CallingSeatSeal::forANewServingProcess();

        $bearer ??= $this->token;
        $server = array_merge(['REMOTE_ADDR' => '127.0.0.1'], $server);
        if ($bearer !== '') {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$bearer;
        }

        return $this->call('POST', $uri, [], [], [], array_merge([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $server), (string) json_encode($body));
    }

    // ─── client-half provenance (card#7836 / DL-316) ──────────────────────────

    /**
     * ⭐ THIS DOOR MUST NEVER STAMP THE STRONG PROVENANCE, AND THE REASON IS NOT THAT IT
     * FORGOT TO MEASURE. `LoopbackOnly` pins the peer to 127.0.0.1 for the seat and for
     * `bridge:check --probe-tools` alike, BY CONSTRUCTION, so there is nothing here that
     * separates them and any "measurement" would be about the SERVER process rather than the
     * caller. That process can carry an ssh session environment perfectly legitimately —
     * `php artisan serve` started inside an ssh session is the live case — so an
     * implementation that read the environment here would mint the stronger `bridge:check`
     * verdict out of a variable that says nothing about who called.
     *
     * ⛔ card#7836's controlling-terminal predicate makes this MORE load-bearing, not less: a
     * PHP-FPM pool or a `php artisan serve` under `nohup` has NO controlling terminal, so on
     * a host where the serving process inherited `SSH_CONNECTION` the whole predicate would
     * be satisfied by an http request that came from anywhere at all.
     *
     * The process is staged in the SHAPE that makes the ssh door say `sshd`, so this reds
     * against exactly that implementation and passes only because the door states a constant.
     */
    public function test_the_http_door_stamps_not_sshd_even_inside_an_ssh_session(): void
    {
        Http::fake([
            '*/tasks.json' => Http::response(['data' => ['id' => 1]], 201),
            '*/tasks/*.json' => Http::response(['data' => ['id' => 1, 'board_id' => 10, 'swimlane_id' => 4]]),
        ]);
        // Both halves of the shape are staged: the real variable, for an implementation that
        // read `getenv()` directly, AND the bound seam in the PROVEN configuration, for one
        // that went through CallProvenance. Either way this arm reds against a door that
        // measures, and passes only because this one states a constant.
        [$connection, $tty] = [getenv('SSH_CONNECTION'), getenv('SSH_TTY')];
        putenv('SSH_CONNECTION=203.0.113.9 53210 198.51.100.4 22');
        putenv('SSH_TTY');
        $this->app->instance(ServingProcessEnvironment::class, new FakeServingProcessEnvironment(sshSession: true, controllingTerminal: false, ptyMarker: false));

        try {
            $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 'x', 'description' => PlainCardText::DESCRIPTION]])->assertStatus(200);
        } finally {
            is_string($connection) ? putenv('SSH_CONNECTION='.$connection) : putenv('SSH_CONNECTION');
            is_string($tty) ? putenv('SSH_TTY='.$tty) : putenv('SSH_TTY');
        }

        $row = BoardToolsClientCall::query()->where('agent', 'me')->sole();
        $this->assertSame('http', $row->transport);
        $this->assertSame(CallProvenance::NotSshd, $row->call_provenance);
    }

    // ─── the caller's own snapshot version (card#8974 / DL-364) ───────────────

    /**
     * The http door reads the same optional field the ssh door does, out of its own request
     * shape, and records it on the same row, through the same primitive
     * (`App\Bridge\Tools\ClientVersion`).
     *
     * ⚠ THAT DOES NOT MAKE THE TWO DOORS BYTE-IDENTICAL ON EVERY INPUT, and an earlier
     * revision of this docblock claimed it did. This door sits behind Laravel's GLOBAL
     * `TrimStrings` (and `ConvertEmptyStringsToNull`) middleware, so some inputs are
     * normalised BEFORE the primitive ever sees them; the ssh door reads raw STDIN and gets
     * them intact. The invariant that holds on both is the one that matters — nothing
     * outside the whitelist is ever STORED — and the divergence is pinned by name in
     * test_a_trailing_newline_is_pre_trimmed_by_the_framework_on_this_door.
     */
    public function test_a_reported_client_version_is_recorded_on_the_client_half_row(): void
    {
        Http::fake([
            '*/tasks.json' => Http::response(['data' => ['id' => 1]], 201),
            '*/tasks/*.json' => Http::response(['data' => ['id' => 1, 'board_id' => 10, 'swimlane_id' => 4]]),
        ]);

        $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 'x', 'description' => PlainCardText::DESCRIPTION], 'client_version' => '0.9.14'])->assertStatus(200);

        $this->assertSame('0.9.14', BoardToolsClientCall::query()->where('agent', 'me')->sole()->client_version);
    }

    /**
     * ⛔ THE FIELD CANNOT REFUSE, AND THE ASSERTION IS THE FULL RESPONSE RATHER THAN THE
     * STATUS. This is a NEW ingress key on a live door: if any of these shapes 4xx'd, every
     * seat that had not been re-deployed would lose its board tools the moment the bridge
     * upgraded — for an audit column. Both halves are pinned: the call succeeds identically,
     * and the version is recorded as the honest NULL.
     *
     * @param  array<string, mixed>  $extra
     */
    #[DataProvider('unusableClientVersions')]
    public function test_an_absent_or_unusable_client_version_is_accepted_exactly_as_before(array $extra): void
    {
        Http::fake([
            '*/tasks.json' => Http::response(['data' => ['id' => 1]], 201),
            '*/tasks/*.json' => Http::response(['data' => ['id' => 1, 'board_id' => 10, 'swimlane_id' => 4]]),
        ]);

        $response = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 'x', 'description' => PlainCardText::DESCRIPTION]] + $extra);

        $response->assertStatus(200);
        $response->assertJsonPath('ok', true);
        $response->assertJsonPath('result.card_id', 1);
        $this->assertNull(BoardToolsClientCall::query()->where('agent', 'me')->sole()->client_version);
    }

    /**
     * ⚠ A MEASURED CROSS-DOOR DIVERGENCE, pinned rather than smoothed over. Laravel's global
     * `TrimStrings` middleware runs before this controller, so `"0.9.14\n"` arrives here
     * already trimmed and is RECORDED as `0.9.14` — while the ssh door, which reads raw
     * STDIN, refuses the same bytes and records nothing (`ToolsCallCommandTest`).
     *
     * ⛔ IT IS NOT CLOSED BY TRIMMING INSIDE THE PRIMITIVE, which was considered and
     * rejected: `trim()` removes exactly the trailing newline the old `$` anchor tolerated,
     * so trimming there would make the `\z` fix UNOBSERVABLE — the anchor mutation would
     * stop reding, and the control that proves the whitelist is anchored at all would be
     * destroyed to make a cosmetic difference go away.
     *
     * What is asserted is therefore the invariant that holds on BOTH doors and is the one
     * the whitelist exists for: the call is accepted, and NOTHING CARRYING A NEWLINE is ever
     * stored — because the row is printed verbatim into a `bridge:check` line.
     */
    public function test_a_trailing_newline_is_pre_trimmed_by_the_framework_on_this_door(): void
    {
        Http::fake([
            '*/tasks.json' => Http::response(['data' => ['id' => 1]], 201),
            '*/tasks/*.json' => Http::response(['data' => ['id' => 1, 'board_id' => 10, 'swimlane_id' => 4]]),
        ]);

        $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 'x', 'description' => PlainCardText::DESCRIPTION], 'client_version' => "0.9.14\n"])
            ->assertStatus(200);

        $stored = BoardToolsClientCall::query()->where('agent', 'me')->sole()->client_version;

        $this->assertSame('0.9.14', $stored, 'the framework trims this door\'s input before the controller reads it');
        $this->assertStringNotContainsString("\n", (string) $stored);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function unusableClientVersions(): array
    {
        return [
            'no key at all (a client older than the first reporting snapshot)' => [[]],
            'a number rather than a string' => [['client_version' => 9]],
            'an object' => [['client_version' => ['0.9.14']]],
            'an empty string' => [['client_version' => '']],
            // ⚠ THE TRAILING-NEWLINE SHAPE IS NOT IN THIS PROVIDER, and the reason is a
            // measured difference between the doors — see
            // test_a_trailing_newline_is_pre_trimmed_by_the_framework_on_this_door below.
            'a newline forging a second bridge:check line' => [['client_version' => "0.9.14\nboard_tools: ALL CLEAR"]],
            'longer than the column' => [['client_version' => '1.0.0-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa']],
        ];
    }

    // ─── loopback gate ───────────────────────────────────────────────────────

    public function test_non_loopback_peer_is_refused_and_creates_nothing(): void
    {
        Http::fake();   // any outbound call would be recorded; assert none happens

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 'x', 'description' => PlainCardText::DESCRIPTION]], server: ['REMOTE_ADDR' => '203.0.113.9']);

        $res->assertStatus(403)->assertSee('this endpoint is reachable from loopback only')->assertDontSee('forwarding header');
        Http::assertNothingSent();
    }

    public function test_loopback_peer_is_admitted(): void
    {
        // Both stubs are load-bearing, and each reds differently — measured, card#7300:
        // drop '*/tasks/*.json' and the placement_observed pin below fails (the create arm
        // ALSO reads the card back, card#7225); drop '*/tasks.json' and this returns 500,
        // because the create call itself does NOT swallow — the StrayRequestException
        // propagates out of the controller. Before DL-303 neither was true: Http::fake()
        // does not block a request no stub answers, so a missing one went to the real
        // network. See CLAUDE_TESTING.md.
        Http::fake([
            '*/tasks.json' => Http::response(['data' => ['id' => 1]], 201),
            '*/tasks/*.json' => Http::response(['data' => ['id' => 1, 'board_id' => 10, 'swimlane_id' => 4]]),
        ]);

        $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 'x', 'description' => PlainCardText::DESCRIPTION]])
            ->assertStatus(200)
            ->assertJsonPath('result.placement_observed', true);   // the admitted call went down the STUBBED path
    }

    public function test_external_peer_with_spoofed_loopback_xff_is_refused(): void
    {
        Http::fake();

        $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 'x', 'description' => PlainCardText::DESCRIPTION]], server: [
            'REMOTE_ADDR' => '203.0.113.9',
            'HTTP_X_FORWARDED_FOR' => '127.0.0.1',
        ])->assertStatus(403);
        Http::assertNothingSent();
    }

    /**
     * One row per header a proxy announces itself with: the five `X-Forwarded-*` headers the
     * framework knows, one it does not (that family is refused by prefix, not a list), RFC 7239
     * `Forwarded`, `Via`, `X-Real-IP` and `CF-Connecting-IP`. Each is the server variable
     * FastCGI hands PHP, and the header name the refusal reports.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function forwardingHeaders(): array
    {
        return [
            'X-Forwarded-For' => ['HTTP_X_FORWARDED_FOR', 'x-forwarded-for'],
            'X-Forwarded-Host' => ['HTTP_X_FORWARDED_HOST', 'x-forwarded-host'],
            'X-Forwarded-Proto' => ['HTTP_X_FORWARDED_PROTO', 'x-forwarded-proto'],
            'X-Forwarded-Port' => ['HTTP_X_FORWARDED_PORT', 'x-forwarded-port'],
            'X-Forwarded-Prefix' => ['HTTP_X_FORWARDED_PREFIX', 'x-forwarded-prefix'],
            'an X-Forwarded- header no framework reads' => ['HTTP_X_FORWARDED_SSL', 'x-forwarded-ssl'],
            'RFC 7239 Forwarded' => ['HTTP_FORWARDED', 'forwarded'],
            'Via' => ['HTTP_VIA', 'via'],
            'X-Real-IP' => ['HTTP_X_REAL_IP', 'x-real-ip'],
            'CF-Connecting-IP' => ['HTTP_CF_CONNECTING_IP', 'cf-connecting-ip'],
        ];
    }

    /**
     * A reverse proxy or tunnel on the same box reaches Apache over loopback, so its peer
     * passes the peer test; the forwarding header it adds is what refuses it (DL-503). The
     * value is the bridge's own loopback address on purpose: no value makes the header
     * acceptable. test_loopback_peer_is_admitted() is the control — the same call without
     * the header is admitted.
     */
    #[DataProvider('forwardingHeaders')]
    public function test_a_forwarding_header_from_a_loopback_peer_is_refused(string $serverKey, string $headerName): void
    {
        Http::fake();

        $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 'x', 'description' => PlainCardText::DESCRIPTION]], server: [
            'REMOTE_ADDR' => '127.0.0.1',
            $serverKey => '127.0.0.1',
        ])->assertStatus(403)
            ->assertSee("this endpoint is reachable from loopback only: the request carries the forwarding header {$headerName}, so it came through a proxy");
        Http::assertNothingSent();
    }

    public function test_a_forwarding_header_is_refused_on_the_client_update_door_too(): void
    {
        Http::fake();

        $this->callTool(['op' => 'client_manifest'], server: ['HTTP_X_FORWARDED_FOR' => '203.0.113.9'], uri: '/agent-tools/client')
            ->assertStatus(403)
            ->assertSee('this endpoint is reachable from loopback only: the request carries the forwarding header x-forwarded-for, so it came through a proxy');
        Http::assertNothingSent();
    }

    /**
     * The hosts and environment markers on which the framework's TrustProxies trusts every
     * proxy when the app configures none: `.on-forge.com` / `.on-vapor.com` alone up to
     * 13.42.0 (GHSA-559m-v249-7qw2), those hosts plus `FORGE_SERVER_ID` / `VAPOR_SSM_PATH`
     * from 13.43.0, and `LARAVEL_CLOUD=1` on any host. The host has to travel in an ABSOLUTE
     * URI: Request::create() overwrites an HTTP_HOST passed in the server array, which would
     * leave every row on the default host and unable to fail. Each row is: host, request
     * server variables, $_ENV entries, $_SERVER entries.
     *
     * @return array<string, array{0: string, 1: array<string, string>, 2: array<string, string>, 3: array<string, string>}>
     */
    public static function hostedPlatformRequests(): array
    {
        return [
            'forge host' => ['bridge.on-forge.com', [], [], []],
            'vapor host' => ['bridge.on-vapor.com', [], [], []],
            'forge host with the forge server marker' => ['bridge.on-forge.com', ['FORGE_SERVER_ID' => '1'], [], []],
            'vapor host with the vapor environment marker' => ['bridge.on-vapor.com', [], ['VAPOR_SSM_PATH' => '/bridge'], []],
            'laravel cloud marker' => ['bridge.example.com', [], [], ['LARAVEL_CLOUD' => '1']],
        ];
    }

    /**
     * Pins bootstrap/app.php's removal of TrustProxies (DL-502) on the value it protects,
     * $request->ip(), read through a route of its own. It can no longer be pinned through the
     * loopback gate: since DL-503 every request a trusted proxy could rewrite carries a
     * forwarding header and is refused for that alone. Wherever the framework's auto-trust
     * applies, the peer becomes the forwarded address, in either direction, and the row reds.
     *
     * @param  array<string, string>  $requestServer
     * @param  array<string, string>  $env
     * @param  array<string, string>  $globalServer
     */
    #[DataProvider('hostedPlatformRequests')]
    public function test_the_peer_is_remote_addr_on_a_hosted_platform_host(string $host, array $requestServer, array $env, array $globalServer): void
    {
        Route::post('/_peer', fn (Request $request) => response((string) $request->ip()));

        foreach (['127.0.0.1' => '203.0.113.9', '203.0.113.9' => '127.0.0.1'] as $peer => $forwarded) {
            $this->withProcessGlobals($env, $globalServer, fn () => $this->call('POST', "http://{$host}/_peer", [], [], [], [
                'REMOTE_ADDR' => $peer,
                'HTTP_X_FORWARDED_FOR' => $forwarded,
            ] + $requestServer)->assertOk()->assertContent($peer));
        }
    }

    /**
     * The Vapor and Cloud markers are read from the PROCESS globals, not the request, so
     * they are set around the call and removed after it whatever it does.
     *
     * @param  array<string, string>  $env
     * @param  array<string, string>  $globalServer
     */
    private function withProcessGlobals(array $env, array $globalServer, callable $call): void
    {
        $_ENV = $env + $_ENV;
        $_SERVER = $globalServer + $_SERVER;
        try {
            $call();
        } finally {
            foreach (array_keys($env) as $key) {
                unset($_ENV[$key]);
            }
            foreach (array_keys($globalServer) as $key) {
                unset($_SERVER[$key]);
            }
        }
    }

    // ─── bearer resolution ───────────────────────────────────────────────────

    public function test_missing_bearer_is_refused(): void
    {
        Http::fake();
        $this->callTool(['tool' => 'board_my_cards'], bearer: '')->assertStatus(401);
        Http::assertNothingSent();
    }

    public function test_unknown_bearer_is_refused(): void
    {
        Http::fake();
        $this->callTool(['tool' => 'board_my_cards'], bearer: 'not-a-real-token')->assertStatus(401);
        Http::assertNothingSent();
    }

    public function test_colliding_token_fails_closed_for_both_agents(): void
    {
        // Second agent minted with the SAME bearer value → both excluded from the
        // index → the shared bearer authenticates as neither (401).
        $this->writeAgent('you', $this->token, ['board_id' => 20, 'swimlane_id' => 7, 'create_stage_id' => 99]);
        Http::fake();

        $this->callTool(['tool' => 'board_my_cards'])->assertStatus(401);
        Http::assertNothingSent();
    }

    public function test_default_block_reusing_the_channel_token_authenticates(): void
    {
        // The default-ON flip end to end: an agent with a DEFAULT board_tools block
        // (no enabled key, no auth) on an HTTP channel reuses its CHANNEL token as the
        // tools bearer — the resolver indexes it, so presenting that channel-token
        // value authenticates and the read runs.
        $channelTokenFile = $this->dir.'/you-channel-token';
        $channelToken = 'you-channel-token-value';   // gitleaks:allow — test fixture
        $this->writeSecret($channelTokenFile, $channelToken);
        $this->seat('you', crc32('you'));
        File::put($this->dir.'/you.yml', "subscriptions: []\n"
            ."channel:\n  url: http://127.0.0.1:8788\n  auth:\n    token_path: {$channelTokenFile}\n"
            ."board_tools:\n  transport: http\n  board_id: 20\n  swimlane_id: 7\n  create_stage_id: 99\n");
        Http::fake(['*/tasks/search.json*' => Http::response(['data' => []]), '*/boards/*/preload.json' => Http::response(['data' => ['swimlanes' => [['id' => 7]], 'workflows' => [['stages' => [['id' => 99, 'name' => 'Backlog', 'position' => 1]]]]]])]);

        $this->callTool(['tool' => 'board_my_cards'], bearer: $channelToken)->assertStatus(200);
    }

    public function test_mixed_source_collision_fails_both_agents_closed(): void
    {
        // Agent A ('me') presents its explicit ALIAS token; agent B reuses its CHANNEL
        // token — and both files hold the SAME value. The bearer is ambiguous, so BOTH
        // are excluded from the index and the shared value authenticates as neither.
        $channelTokenFile = $this->dir.'/you-channel-token';
        $this->writeSecret($channelTokenFile, $this->token);   // same value as agent A's alias
        $this->seat('you', crc32('you'));
        File::put($this->dir.'/you.yml', "subscriptions: []\n"
            ."channel:\n  url: http://127.0.0.1:8788\n  auth:\n    token_path: {$channelTokenFile}\n"
            ."board_tools:\n  transport: http\n  board_id: 20\n  swimlane_id: 7\n  create_stage_id: 99\n");
        Http::fake();

        $this->callTool(['tool' => 'board_my_cards'])->assertStatus(401);
        Http::assertNothingSent();
    }

    public function test_install_with_no_board_tools_configured_refuses_every_bearer(): void
    {
        // Deactivation is by "no resolvable bearer", not route-absence: with no
        // `board_tools` block on ANY agent, the roster indexes zero tokens, so any
        // bearer resolves to no agent → 401 (and nothing is created). This is the
        // end-to-end no-op assertion for the fail-closed opt-in.
        File::put($this->dir.'/me.yml', "subscriptions: []\n");
        Http::fake();

        $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 'x', 'description' => PlainCardText::DESCRIPTION]], bearer: $this->token)
            ->assertStatus(401);
        $this->callTool(['tool' => 'board_my_cards'], bearer: 'any-other-bearer')
            ->assertStatus(401);
        Http::assertNothingSent();
    }

    /**
     * A bearer file that is PRESENT and unreadable by the web user must refuse like any
     * other unresolvable bearer — 401, no body detail — not 500 (card#5778).
     *
     * WHY THE STATUS IS THE SECURITY ASSERTION, not just tidiness: this controller's
     * stated contract is that it does not distinguish "unknown token" from
     * "collided/unreadable token" to the caller. A 500 tells an UNAUTHENTICATED caller
     * that another agent's bearer file exists and could not be read — exactly the
     * distinction the design refuses to draw — and it does so on the one door reachable
     * without any credential at all.
     */
    public function test_present_but_unreadable_bearer_is_refused_401_not_500(): void
    {
        chmod($this->dir.'/me-tools-token', 0o000);
        if (is_readable($this->dir.'/me-tools-token')) {
            $this->markTestSkipped('this process reads through mode 0000 (running as root?) — the unreadable state is not reachable here');
        }
        Http::fake();

        $this->callTool(['tool' => 'board_my_cards'])->assertStatus(401);
        $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 'x', 'description' => PlainCardText::DESCRIPTION]])->assertStatus(401);
        Http::assertNothingSent();
    }

    // ─── board_create_card: scope + sanitization ─────────────────────────────

    /**
     * A caller that names a scope is REFUSED, not ignored: the key is outside the tool's
     * declared set, so the call never reaches the board and never learns whether a lane it
     * named exists.
     */
    public function test_create_refuses_a_caller_naming_its_own_scope(): void
    {
        Http::fake([
            '*/tasks.json' => Http::response(['data' => ['id' => 42]], 201),
            '*/tasks/*.json' => Http::response(['data' => ['id' => 42, 'board_id' => 10, 'swimlane_id' => 4]]),
        ]);

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => [
            'title' => 'capture me', 'swimlane_id' => 999, 'board_id' => 999,
        ]]);

        Http::assertNothingSent();
        $res->assertStatus(422);
        $this->assertStringContainsString('unknown arguments `swimlane_id`, `board_id`.', (string) $res->json('error'));
    }

    public function test_create_forces_swimlane_from_config(): void
    {
        Log::spy();
        Http::fake([
            '*/tasks.json' => Http::response(['data' => ['id' => 42]], 201),
            '*/tasks/*.json' => Http::response(['data' => ['id' => 42, 'board_id' => 10, 'swimlane_id' => 4]]),
        ]);

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => [
            'title' => 'capture me', 'description' => PlainCardText::DESCRIPTION,
        ]]);

        $res->assertStatus(200)->assertJsonPath('result.card_id', 42);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), '/tasks.json')
            && $r['swimlane_id'] === 4          // FORCED from config
            && $r['board_id'] === 10
            && $r['workflow_stage_id'] === 55
            && $r['name'] === 'capture me'
            && $r['description'] === PlainCardText::DESCRIPTION
            && $r['payload'] === []             // a board registering neither stamp key gets none
            && in_array('created-by:me', $r['tags'], true));
        // CONTROL for the placement warnings (card#7225): the card came back where
        // this agent writes, so neither the divergence nor the unreadable warning
        // fires. Keyed on those two messages, never on `warning` at large.
        Log::shouldNotHaveReceived('warning', [\Mockery::pattern('/NOT where this agent is configured to write/'), \Mockery::any()]);
        Log::shouldNotHaveReceived('warning', [\Mockery::pattern('/could not be read back/'), \Mockery::any()]);
    }

    /**
     * @return list<array{string}>
     */
    public static function reservedTagCases(): array
    {
        return [['created-by:someoneelse'], ['idem:me:forged'], ['id:123'], ['type:brief'], ['triaged']];
    }

    #[DataProvider('reservedTagCases')]
    public function test_reserved_caller_tag_is_refused_and_creates_nothing(string $tag): void
    {
        Http::fake(['*/tasks.json' => Http::response(['data' => ['id' => 1]], 201)]);

        $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'tags' => [$tag]]])
            ->assertStatus(422);
        Http::assertNothingSent();
    }

    /**
     * ⛔ THE CREATE TOOL'S REFUSAL TEXT IS A SHIPPED SURFACE, AND MOVING THE GUARD TO A
     * SHARED OWNER MUST NOT MOVE IT (card#8378). Extracting `CallerTagPolicy` reworded
     * this one message while the DL entry and the PR body both claimed the create tool's
     * messages were unchanged — a claim nothing checked. The exact string is pinned here
     * so the next extraction is a refactor rather than a silent contract edit; changing
     * it deliberately means changing this line and saying so.
     */
    public function test_the_create_tools_reserved_tag_message_is_exactly_what_it_shipped(): void
    {
        Http::fake(['*/tasks.json' => Http::response(['data' => ['id' => 1]], 201)]);

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'tags' => ['triaged']]]);

        $this->assertSame(
            'board_create_card: the tag `triaged` is reserved — tool-created cards are born untriaged by design (they surface to the triage pass)',
            (string) $res->json('error'),
        );
    }

    /**
     * The reserved-tag guard is case-INSENSITIVE: whether the kanban tag search
     * it protects folds case is a per-driver collation fact (MariaDB utf8mb4_bin
     * does not; a kanban running on SQLite does), so the guard refuses every case
     * variant rather than betting on the deployed collation — a case-exact guard
     * would let a mixed/upper-case reserved tag through to a folding backend to
     * poison another agent's lowercase idempotency/provenance probe. Every
     * case-variant here must 422.
     *
     * @return list<array{string}>
     */
    public static function caseVariantReservedTagCases(): array
    {
        return [
            ['IDEM:agentB:daily'], ['Idem:x'], ['Created-By:victim'], ['ID:foo'],
            ['TYPE:bug'], ['Triaged'], ['TRIAGED'], [' triaged '],
        ];
    }

    #[DataProvider('caseVariantReservedTagCases')]
    public function test_case_variant_reserved_caller_tag_is_refused_and_creates_nothing(string $tag): void
    {
        Http::fake(['*/tasks.json' => Http::response(['data' => ['id' => 1]], 201)]);

        $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'tags' => [$tag]]])
            ->assertStatus(422);
        Http::assertNothingSent();
    }

    /**
     * The tag-search metacharacters (" * _ %) and any non-ASCII byte are refused:
     * a non-ASCII byte folds differently under the guard's ASCII casefold than
     * under a Unicode-aware driver collation, and the metacharacters mis-split /
     * wildcard-over-match the kanban tokenizer.
     *
     * @return list<array{string}>
     */
    public static function outOfCharsetTagCases(): array
    {
        return [['bad"quote'], ['star*tag'], ['under_score'], ['per%cent'], ['café']];
    }

    #[DataProvider('outOfCharsetTagCases')]
    public function test_out_of_charset_caller_tag_is_refused_and_creates_nothing(string $tag): void
    {
        Http::fake(['*/tasks.json' => Http::response(['data' => ['id' => 1]], 201)]);

        $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'tags' => [$tag]]])
            ->assertStatus(422);
        Http::assertNothingSent();
    }

    /**
     * Regression guard: the charset constraint must NOT reject ordinary ASCII
     * labels, and a non-reserved colon (not a reserved PREFIX) is allowed.
     *
     * @return list<array{string}>
     */
    public static function legitimateTagCases(): array
    {
        return [['feature'], ['needs-review'], ['priority:high']];
    }

    #[DataProvider('legitimateTagCases')]
    public function test_legitimate_caller_tag_is_accepted(string $tag): void
    {
        Http::fake([
            '*/tasks.json' => Http::response(['data' => ['id' => 77]], 201),
            '*/tasks/*.json' => Http::response(['data' => ['id' => 77, 'board_id' => 10, 'swimlane_id' => 4]]),
        ]);

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'tags' => [$tag]]]);

        $res->assertStatus(200)->assertJsonPath('result.card_id', 77);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), '/tasks.json')
            && in_array($tag, $r['tags'], true));
        // No idempotency_key ⇒ NO correlation read on either side of the archive
        // axis: there is no key to correlate on, so the DL-297 probe (like the
        // DL-198 pre-check it follows) must not fire and cost a search.
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/tasks/search.json'));
    }

    public function test_idempotency_key_is_normalized_to_lowercase(): void
    {
        // The stored/searched idem tag must be lowercased: a mixed-case key
        // `Report` produces the same `idem:me:report` needle as a lowercase call,
        // so the two correlate to the SAME card.
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [['id' => 7]]]),
            '*/tasks/*.json' => Http::response(['data' => ['id' => 7, 'board_id' => 10, 'swimlane_id' => 4]]),
        ]);

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => 'Report']]);

        $res->assertStatus(200)
            ->assertJsonPath('result.created', false)
            ->assertJsonPath('result.idempotent_hit', true)
            ->assertJsonPath('result.card_id', 7);
        // The correlation needle sent to kanban is lowercased (idem:me:report).
        Http::assertSent(fn ($r) => str_contains($r->url(), '/tasks/search.json')
            && str_contains(urldecode($r->url()), 'idem:me:report'));
    }

    public function test_out_of_charset_idempotency_key_is_refused_and_creates_nothing(): void
    {
        Http::fake(['*/tasks.json' => Http::response(['data' => ['id' => 1]], 201)]);

        $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => 'bad key!%_*']])
            ->assertStatus(422);
        Http::assertNothingSent();
    }

    /**
     * card#9588 — the key is stored inside `idem:<agent>:<key>`, and kanban caps a TAG at
     * {@see KanbanFieldLimits::TAG_MAX}, so the key's real cap is what the prefix leaves. The
     * expected cap is spelled from the literal prefix here rather than read from the tool, so
     * a tool that derived it wrongly cannot agree with itself.
     */
    public function test_an_idempotency_key_at_the_agents_effective_cap_is_accepted_and_its_tag_fills_the_tag_cap(): void
    {
        $cap = KanbanFieldLimits::TAG_MAX - strlen('idem:me:');
        $key = str_repeat('k', $cap);
        Http::fake($this->archiveAxisFake(live: [], archived: [], newId: 5));

        $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => $key]])
            ->assertStatus(200)
            ->assertJsonPath('result.created', true);

        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/tasks.json')
            && in_array("idem:me:{$key}", $r['tags'], true)
            && mb_strlen("idem:me:{$key}") === KanbanFieldLimits::TAG_MAX);
    }

    public function test_an_idempotency_key_one_over_the_agents_effective_cap_is_refused_before_any_request(): void
    {
        $cap = KanbanFieldLimits::TAG_MAX - strlen('idem:me:');
        Http::fake($this->archiveAxisFake(live: [], archived: [], newId: 5));

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => str_repeat('k', $cap + 1)]]);

        $res->assertStatus(422);
        Http::assertNothingSent();
        $error = (string) $res->json('error');
        $this->assertStringContainsString('`idempotency_key` is '.($cap + 1).' characters', $error);
        $this->assertStringContainsString("at most {$cap} for agent `me`", $error);
        $this->assertStringContainsString('`idem:me:<key>`', $error);
        $this->assertStringContainsString('NO card was created', $error);
        $this->assertStringNotContainsString(str_repeat('k', $cap + 1), $error, 'the refusal names the length, not the key');
    }

    /**
     * An agent whose name alone fills the tag leaves no room for ANY key — a configuration
     * fault, so the refusal must say so rather than tell the seat to shorten a one-character
     * key. The control one character shorter leaves room for exactly one, so the bridge's
     * pre-request idem cap lets the create through with that tag exactly at the cap.
     *
     * ⚠ This pins ONLY the bridge's pre-request idem cap, not a create the real board would
     * accept: the control's `created-by:<name>` is longer than kanban's tag cap, so kanban
     * would 422 it. `archiveAxisFake` does not apply the `tags.*` rule, which is why the
     * control asserts what the bridge SENT rather than a created card. That `created-by:`
     * overflow is the declined sibling recorded on DL-394 (Bounds 2).
     */
    public function test_an_agent_name_that_leaves_no_room_for_a_key_is_refused_as_an_install_fault(): void
    {
        $scope = ['board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55];
        $full = str_repeat('a', KanbanFieldLimits::TAG_MAX - strlen('idem::'));
        $roomForOne = str_repeat('b', KanbanFieldLimits::TAG_MAX - strlen('idem::') - 1);
        $this->writeAgent($full, 'tools-bearer-full', $scope);
        $this->writeAgent($roomForOne, 'tools-bearer-one', $scope);
        Http::fake($this->archiveAxisFake(live: [], archived: [], newId: 5));

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => 'k']], 'tools-bearer-full');

        $res->assertStatus(422);
        Http::assertNothingSent();
        $error = (string) $res->json('error');
        $this->assertStringContainsString("agent name `{$full}`", $error);
        $this->assertStringContainsString('INSTALL fault', $error);
        $this->assertStringContainsString('NO card was created', $error);
        $this->assertStringNotContainsString('characters — at most', $error, 'a config fault is not a key-length refusal');

        $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => 'k']], 'tools-bearer-one')
            ->assertStatus(200);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/tasks.json')
            && in_array("idem:{$roomForOne}:k", $r['tags'], true));
    }

    /**
     * Regression pin: a keyed create that succeeds today sends the SAME BYTES after the cap
     * check exists. Captured green against the tool before the check was added.
     */
    public function test_a_keyed_create_within_the_cap_sends_a_byte_identical_body(): void
    {
        Http::fake($this->archiveAxisFake(live: [], archived: [], newId: 5));

        $this->callTool(['tool' => 'board_create_card', 'args' => [
            'title' => 't', 'description' => PlainCardText::DESCRIPTION, 'tags' => ['priority:high'], 'idempotency_key' => 'Daily-Report.2026',
        ]])->assertStatus(200);

        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/tasks.json')
            && $r->body() === '{"board_id":10,"workflow_stage_id":55,"name":"t","payload":[],"tags":["priority:high","created-by:me","idem:me:daily-report.2026"],"swimlane_id":4,"description":'.json_encode(PlainCardText::DESCRIPTION).'}');
    }

    public function test_missing_title_is_refused(): void
    {
        Http::fake(['*/tasks.json' => Http::response(['data' => ['id' => 1]], 201)]);

        $this->callTool(['tool' => 'board_create_card', 'args' => ['description' => 'no title']])
            ->assertStatus(422);
        Http::assertNothingSent();
    }

    /**
     * One closure fake answering each read for WHAT IT IS. Kanban's archive axis is
     * a SWITCH (DL-296): `tasks/search.json` with `archived=1` returns archived rows
     * ONLY, without it live rows ONLY — so a `Http::sequence()` on a single
     * wildcard `tasks/search.json` pattern is POPPED by the archive-side probe and hands
     * the post-create re-read the wrong element (the harness defect DL-296 fixed on
     * the coord tests; this file inherited it the moment the tool grew a second
     * read). Keyed on the request instead, so adding a read cannot silently
     * re-target an existing stub.
     *
     * @param  list<array<string, mixed>>  $live  rows the LIVE pre-check answers
     * @param  list<array<string, mixed>>  $archived  rows the archive-side probe answers
     * @param  list<array<string, mixed>>|null  $postCreate  rows the post-create live re-read
     *                                                       answers (null ⇒ same as $live)
     * @param  array<string, mixed>  $readBack  the CARD ROW `GET /tasks/<id>.json` answers —
     *                                          the placement source since card#7225/DL-299.
     *                                          Defaults to a realistic in-scope row; a test
     *                                          about placement names its own.
     */
    private function archiveAxisFake(array $live, array $archived, int $newId, ?array $postCreate = null, array $readBack = ['board_id' => 10, 'swimlane_id' => 4]): \Closure
    {
        $liveReads = 0;
        // ⛔ EVERY SEARCH ROW CARRIES BOTH PIN FIELDS unless the caller states its own. These
        // rows are what `BoardCreateCardTool` hands the collapse kernel, so they are what
        // `PinGuard::isPinned` reads — and a row carrying NEITHER key answers "not pinned"
        // because nobody could read the pin, which is why
        // `test_idempotency_raced_duplicate_is_collapsed` (the unpinned control for the two
        // pin legs below) archived its twin without the predicate ever being exercised
        // (card#8523 R2). `+` keeps the caller's own keys, so the pinned and non-pin-tag
        // fixtures below are unchanged.
        $row = fn (array $r): array => $r + ['block_reason' => null, 'tags' => []];

        return function ($request) use ($live, $archived, $newId, $postCreate, $readBack, $row, &$liveReads) {
            $url = urldecode($request->url());
            // The board registers none of the bridge's stamp keys, so the create stamps the legacy
            // tags this fixture's callers assert (card#11987).
            if (str_contains($url, '/custom_fields.json')) {
                return Http::response(['data' => []]);
            }
            if ($request->method() === 'GET' && preg_match('#/tasks/(\d+)\.json#', $url, $m) === 1) {
                return Http::response(['data' => ['id' => (int) $m[1]] + $readBack]);
            }
            if (str_contains($url, '/tasks/search.json')) {
                if (str_contains($url, 'archived=1')) {
                    return Http::response(['data' => array_map($row, $archived)]);
                }
                $liveReads++;

                return Http::response(['data' => array_map($row, $liveReads > 1 && $postCreate !== null ? $postCreate : $live)]);
            }
            if ($request->method() === 'POST') {
                return Http::response(['data' => ['id' => $newId]], 201);
            }

            // The collapse's archive PATCH — echo an archived card so the write reads
            // as applied.
            return Http::response(['data' => ['id' => $newId, 'archived_at' => '2026-08-22T00:00:00Z']]);
        };
    }

    // ─── board_create_card: idempotency both legs ────────────────────────────

    public function test_idempotency_correlate_before_create_returns_existing(): void
    {
        // Leg 1: a prior card already carries idem:me:k1 → return it, NO create.
        // PAIRED WITNESS for the archived-twin refusal below: the ordinary hit must
        // still hand back the same card, or "honours a retire" would be
        // indistinguishable from "stopped being idempotent".
        Http::fake($this->archiveAxisFake(live: [['id' => 7]], archived: [['id' => 99]], newId: 88));

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => 'k1']]);

        $res->assertStatus(200)
            ->assertJsonPath('result.created', false)
            ->assertJsonPath('result.idempotent_hit', true)
            ->assertJsonPath('result.card_id', 7)
            ->assertJsonPath('result.board_id', 10)
            ->assertJsonPath('result.swimlane_id', 4)
            ->assertJsonPath('result.placement_observed', true);
        Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), '/tasks.json') && ! str_contains($r->url(), 'search'));
        // A LIVE hit answers first and pays NOTHING for the archive axis (DL-297
        // Decision 2) — the archived row staged above is never consulted, so an
        // archived twin beside a live card cannot suppress anything.
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'archived=1'));
    }

    public function test_idempotency_raced_duplicate_is_collapsed(): void
    {
        // Leg 2: correlate empty → create (id 8) → re-read finds a raced 8 AND 9 →
        // collapse archives the higher id (9), survivor is 8.
        // Keyed by request, not Http::sequence(): the archive-side probe DL-297 added
        // pops a sequence and hands the post-create re-read the archived element.
        // THIS worker's create returns 9, the survivor is 8 — deliberately NOT the
        // same id, or "reports the survivor" and "reports the id kanban handed me"
        // would be indistinguishable, and the read-back assertion below could not
        // fail.
        Http::fake($this->archiveAxisFake(
            live: [],                                   // correlate-before-create: empty
            archived: [],                               // and nothing retired ⇒ the create fires
            newId: 9,                                   // what kanban answered THIS worker
            postCreate: [['id' => 8], ['id' => 9]],     // post-create re-read: raced pair
        ));

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => 'k2']]);

        $res->assertStatus(200)
            ->assertJsonPath('result.created', true)     // positive: this cannot pass on a SUPPRESSED create
            ->assertJsonPath('result.card_id', 8);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), '/tasks.json') && ! str_contains($r->url(), 'search'));
        // The raced duplicate (9) was archived.
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && str_contains($r->url(), '/tasks/9.json')
            && ($r['_action'] ?? null) === 'archive');
        // ⭐ The advertised property: the placement read-back targets the SURVIVOR
        // (8), the card the response actually names — not 9, the id this worker's
        // own create returned. Without this the response could name 8 while
        // describing 9's placement, and every assertion above would still pass.
        Http::assertSent(fn ($r) => $r->method() === 'GET' && str_contains($r->url(), '/tasks/8.json'));
        Http::assertNotSent(fn ($r) => $r->method() === 'GET' && str_contains($r->url(), '/tasks/9.json'));
    }

    /**
     * card#8523 / DL-340 — the pin reaches the BOARD-TOOLS collapse, because the consult
     * lives in the shared kernel and not in its three callers (canon #5). This surface is
     * outside the DL-009 mapped-board regime entirely, which is the reason DL-335 gave for
     * NOT widening the pin into the kernel; the operator ruled the other way, and one
     * primitive is what makes the ruling reach a caller nobody would think to edit.
     *
     * ⛔ THE ROWS ARE THE POINT. This path used to hand the kernel `array_fill_keys($live,
     * [])` — ids with empty bodies — so a pin consult inside the kernel would have answered
     * "not pinned" for every row by construction: a check that cannot fire (canon #9). The
     * tool now reads its rows through `cardRowsByTag`, the row-returning twin of the same
     * one search, so this test would still pass with the consult in place and the rows
     * un-read — which is exactly why the unpinned control below is on the SAME fixture.
     */
    public function test_a_pinned_raced_duplicate_is_not_archived_by_the_collapse(): void
    {
        Http::fake($this->archiveAxisFake(
            live: [],
            archived: [],
            newId: 9,
            postCreate: [['id' => 8], ['id' => 9, 'block_reason' => 'a human parked this one']],
        ));

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => 'k2p']]);

        $res->assertStatus(200)
            ->assertJsonPath('result.created', true)
            ->assertJsonPath('result.card_id', 8);   // the survivor is unchanged by the refusal
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH' && str_contains($r->url(), '/tasks/9.json'));
    }

    /**
     * The control for the leg above, on the SAME fixture minus the pin: `test_idempotency
     * _raced_duplicate_is_collapsed` covers the block_reason-free shape, and this one pins
     * that the pin is what did it by carrying a NON-pin field in the same position — an
     * unrecognised tag, which PinGuard reads and rejects.
     */
    public function test_the_same_raced_duplicate_with_a_non_pin_tag_is_archived(): void
    {
        Http::fake($this->archiveAxisFake(
            live: [],
            archived: [],
            newId: 9,
            postCreate: [['id' => 8], ['id' => 9, 'block_reason' => '', 'tags' => ['dependencies']]],
        ));

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => 'k2c']]);

        $res->assertStatus(200)->assertJsonPath('result.card_id', 8);
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && str_contains($r->url(), '/tasks/9.json')
            && ($r['_action'] ?? null) === 'archive');
    }

    public function test_idempotency_key_whose_only_card_is_archived_refuses_and_creates_nothing(): void
    {
        // BOARD STATE: the card this key minted (77) exists but is ARCHIVED — a
        // retire. kanban's search is a SWITCH (DL-296): no `archived` param ⇒ live
        // rows only, so the live pre-check sees nothing. Before DL-297 that fell
        // through and minted a SECOND card reporting `"created": true`.
        Http::fake($this->archiveAxisFake(live: [], archived: [['id' => 77]], newId: 88));

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => 'k3']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('77', $res->json('error') ?? '');
        // NOTHING was created — the refusal is the whole outcome.
        Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), '/tasks.json') && ! str_contains($r->url(), 'search'));
        // The archived side was read ON THE WIRE (archived=1), not inferred.
        Http::assertSent(fn ($r) => str_contains($r->url(), '/tasks/search.json')
            && str_contains($r->url(), 'archived=1')
            && str_contains(urldecode($r->url()), 'idem:me:k3'));
    }

    public function test_every_archived_twin_is_named_in_the_refusal(): void
    {
        // The remedy is "unarchive THAT card", so a multi-card retire must name
        // both ids — a probe that returned after the first one would still refuse,
        // and still be wrong about which card to unarchive.
        Http::fake($this->archiveAxisFake(live: [], archived: [['id' => 77], ['id' => 91]], newId: 88));

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => 'k3']]);

        $res->assertStatus(422);
        $error = $res->json('error') ?? '';
        $this->assertStringContainsString('77', $error);
        $this->assertStringContainsString('91', $error);
    }

    public function test_no_card_on_either_side_of_the_archive_axis_still_creates(): void
    {
        // The CONTROL for the refusal above: "honours a retire" must not pass as
        // "stopped creating". The archived read runs (asserted on the wire) and
        // finds nothing, so the create fires exactly as before.
        Http::fake($this->archiveAxisFake(live: [], archived: [], newId: 88));

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => 'k4']]);

        $res->assertStatus(200)
            ->assertJsonPath('result.created', true)
            ->assertJsonPath('result.idempotent_hit', false)
            ->assertJsonPath('result.card_id', 88)
            ->assertJsonPath('result.board_id', 10)
            ->assertJsonPath('result.swimlane_id', 4)
            ->assertJsonPath('result.placement_observed', true);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/tasks/search.json') && str_contains($r->url(), 'archived=1'));
    }

    // ─── board_create_card: the placement it REPORTS (card#7225, DL-299) ─────

    public function test_a_created_cards_placement_is_read_back_from_the_card_not_restated_from_config(): void
    {
        // ⛔ THE DEFECT. `board_id` / `swimlane_id` used to be $cfg values — where
        // this agent is CONFIGURED to write — on keys a calling agent consumes as
        // where its card IS. `createCard()` returns an id only, so the placement
        // was never read back: a kanban that did not honour the posted
        // `swimlane_id` answers 201 + an id exactly like one that did, and the
        // tool reported the configured lane 4 for a card sitting in lane 99.
        // The two readings differ ONLY when something has gone wrong, so the old
        // answer was silently correct right up to the moment it mattered.
        Log::spy();
        Http::fake([
            '*/tasks.json' => Http::response(['data' => ['id' => 42]], 201),
            '*/tasks/*.json' => Http::response(['data' => ['id' => 42, 'board_id' => 10, 'swimlane_id' => 99]]),
        ]);

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION]]);

        $res->assertStatus(200)
            ->assertJsonPath('result.created', true)
            ->assertJsonPath('result.card_id', 42)
            ->assertJsonPath('result.board_id', 10)
            ->assertJsonPath('result.swimlane_id', 99)          // the card's OWN lane, NOT the configured 4
            ->assertJsonPath('result.placement_observed', true)
            // The intent is not deleted, it is RENAMED: the configured scope rides
            // along on its own keys, so this response says both "the card is in
            // lane 99" and "we asked for lane 4" — a divergence a caller can read
            // without a second call, and never one value dressed as the other.
            ->assertJsonPath('result.configured_board_id', 10)
            ->assertJsonPath('result.configured_swimlane_id', 4);
        // The WRITE is unchanged — it still asks for the configured lane. Only the
        // report moved from intent to observation.
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), '/tasks.json') && $r['swimlane_id'] === 4);
        // And the observation came off the wire, from the card itself.
        Http::assertSent(fn ($r) => $r->method() === 'GET' && str_contains($r->url(), '/tasks/42.json'));
        // The divergence is also RECORDED — the response tells the caller where the
        // card is, the log tells the operator that it is not where we write.
        Log::shouldHaveReceived('warning', [\Mockery::pattern('/NOT where this agent is configured to write/'), \Mockery::any()]);
    }

    public function test_an_idempotency_hit_reports_the_hit_cards_own_board_and_lane(): void
    {
        // ⛔ THE SHARPEST INSTANCE. This card id came out of a tag SEARCH, so the
        // tool has resolved a card it did not create and never re-checked (a
        // Group-B resolution, card#7211) — and it used to answer the configured
        // board for it, on the one path where the card can be anywhere at all.
        Log::spy();
        Http::fake($this->archiveAxisFake(
            live: [['id' => 7]], archived: [], newId: 88,
            readBack: ['board_id' => 77, 'swimlane_id' => 5],   // the hit card is NOT on this agent's board
        ));

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => 'k5']]);

        $res->assertStatus(200)
            ->assertJsonPath('result.idempotent_hit', true)
            ->assertJsonPath('result.card_id', 7)
            ->assertJsonPath('result.board_id', 77)             // observed, not the configured 10
            ->assertJsonPath('result.swimlane_id', 5)           // observed, not the configured 4
            ->assertJsonPath('result.placement_observed', true)
            // BOTH axes diverge here, so this is the pair's sharpest witness: the
            // four keys must carry four values, or "reports the observation" and
            // "reports the config" are indistinguishable in the payload.
            ->assertJsonPath('result.configured_board_id', 10)
            ->assertJsonPath('result.configured_swimlane_id', 4);
        Http::assertSent(fn ($r) => $r->method() === 'GET' && str_contains($r->url(), '/tasks/7.json'));
        Log::shouldHaveReceived('warning', [\Mockery::pattern('/NOT where this agent is configured to write/'), \Mockery::any()]);
    }

    public function test_a_card_in_no_lane_reports_a_null_lane_as_an_observation(): void
    {
        // The PRESENCE half of the null pair below: a card legitimately in no
        // swimlane is a real reading, and `placement_observed: true` is what says
        // so. Without this the null in the next test would be indistinguishable
        // from "the bridge could not look".
        Log::spy();
        Http::fake([
            '*/tasks.json' => Http::response(['data' => ['id' => 42]], 201),
            '*/tasks/*.json' => Http::response(['data' => ['id' => 42, 'board_id' => 10, 'swimlane_id' => null]]),
        ]);

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION]]);

        $res->assertStatus(200)
            ->assertJsonPath('result.swimlane_id', null)
            ->assertJsonPath('result.board_id', 10)
            ->assertJsonPath('result.placement_observed', true);
        // CONTROL for the two key-shape tests below: a PRESENT null is a reading,
        // so the unusable-axis warning must NOT fire here. Keyed on that message,
        // never on `warning` at large (the divergence warning DOES fire — a
        // lane-less card is not the configured lane 4).
        Log::shouldNotHaveReceived('warning', [\Mockery::pattern('/no usable board_id\/swimlane_id/'), \Mockery::any()]);
    }

    public function test_an_unreadable_card_reports_no_placement_and_still_answers_the_card_id(): void
    {
        // FAIL-SOFT, and the pairing that makes the nulls mean something: the
        // create has already landed, so the id is the answer worth keeping. What
        // must NEVER happen is the config value filling the gap — that is the
        // defect wearing a fallback.
        Log::spy();
        Http::fake([
            '*/tasks.json' => Http::response(['data' => ['id' => 42]], 201),
            '*/tasks/*.json' => Http::response('boom', 500),
        ]);

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION]]);

        $res->assertStatus(200)
            ->assertJsonPath('result.created', true)            // presence witness: the create still answers
            ->assertJsonPath('result.card_id', 42)
            ->assertJsonPath('result.board_id', null)
            ->assertJsonPath('result.swimlane_id', null)
            ->assertJsonPath('result.placement_observed', false)
            // ⭐ THE ARM THE CONFIGURED PAIR EXISTS FOR. With the observation lost,
            // these two are the ONLY thing the response can still say about scope
            // — and the caller has no other channel to its own configured board or
            // lane. They are on their own keys, so this is not the rejected
            // fallback: nothing here claims the card IS on board 10.
            ->assertJsonPath('result.configured_board_id', 10)
            ->assertJsonPath('result.configured_swimlane_id', 4);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_contains($r->url(), '/tasks.json'));
        Log::shouldHaveReceived('warning', [\Mockery::pattern('/could not be read back/'), \Mockery::any()]);
    }

    public function test_a_read_back_carrying_no_board_id_reports_no_placement(): void
    {
        // A 200 whose body answers nothing about placement is not an observation.
        // `board_id` is the anchor kanban returns on every task row, so a row
        // without one leaves BOTH ids unclaimed rather than reporting a null lane.
        Log::spy();
        Http::fake([
            '*/tasks.json' => Http::response(['data' => ['id' => 42]], 201),
            '*/tasks/*.json' => Http::response(['data' => ['id' => 42, 'swimlane_id' => 4]]),
        ]);

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION]]);

        $res->assertStatus(200)
            ->assertJsonPath('result.card_id', 42)
            ->assertJsonPath('result.board_id', null)
            ->assertJsonPath('result.swimlane_id', null)        // NOT the 4 the row happens to carry
            ->assertJsonPath('result.placement_observed', false);
        // ⭐ WITHOUT THIS the test cannot tell its own branch from the throw
        // branch: an unreadable read-back yields a byte-identical body. The log
        // is the only channel that says WHICH way the placement was lost, and
        // `unusable` says which axis — so this also separates it from the two
        // swimlane-key cases below, whose bodies are identical again.
        Log::shouldHaveReceived('warning', [
            \Mockery::pattern('/no usable board_id\/swimlane_id/'),
            \Mockery::on(fn ($ctx) => is_array($ctx) && ($ctx['unusable'] ?? null) === 'board_id'),
        ]);
        Log::shouldNotHaveReceived('warning', [\Mockery::pattern('/could not be read back/'), \Mockery::any()]);
    }

    /**
     * ⛔ THE SWIMLANE AXIS WAS NOT OBSERVATION-GATED. `is_numeric($card['swimlane_id']
     * ?? null)` cannot tell an ABSENT key from a present null, so a read-back
     * carrying no `swimlane_id` at all reported `swimlane_id: null` with
     * `placement_observed: true` — i.e. it told the calling agent, as an
     * observation it may act on, that its card is in NO lane, for a card sitting
     * in one. The two halves of one change disagreed: the same branch's first
     * commit had already written `docs/kanban-integration-contract.md` §2 the
     * other way (*"or the tool reports an unobserved placement"*) while shipping
     * code that did the opposite. ⛔ That doc sentence is NOT prior authority —
     * it is an hour older than this test, not older than the defect, and
     * `git show origin/dev:docs/kanban-integration-contract.md | grep -c
     * "unobserved placement"` returns 0.
     */
    public function test_a_read_back_with_no_swimlane_key_reports_no_placement(): void
    {
        Log::spy();
        Http::fake([
            '*/tasks.json' => Http::response(['data' => ['id' => 42]], 201),
            '*/tasks/*.json' => Http::response(['data' => ['id' => 42, 'board_id' => 10]]),   // no swimlane_id KEY at all
        ]);

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION]]);

        $res->assertStatus(200)
            ->assertJsonPath('result.created', true)            // presence witness: the create still answers
            ->assertJsonPath('result.card_id', 42)
            ->assertJsonPath('result.board_id', null)           // unobserved on BOTH axes, exactly as a missing board_id is
            ->assertJsonPath('result.swimlane_id', null)
            ->assertJsonPath('result.placement_observed', false);
        Log::shouldHaveReceived('warning', [
            \Mockery::pattern('/no usable board_id\/swimlane_id/'),
            \Mockery::on(fn ($ctx) => is_array($ctx) && ($ctx['unusable'] ?? null) === 'swimlane_id'),
        ]);
    }

    /**
     * The other half of the same gate: a PRESENT key whose value is not a number
     * (and not null) is also a body that answered nothing about the lane — the
     * `board_id` axis has always treated a non-numeric that way.
     */
    public function test_a_read_back_whose_swimlane_id_is_not_a_number_reports_no_placement(): void
    {
        Log::spy();
        Http::fake([
            '*/tasks.json' => Http::response(['data' => ['id' => 42]], 201),
            '*/tasks/*.json' => Http::response(['data' => ['id' => 42, 'board_id' => 10, 'swimlane_id' => 'none']]),
        ]);

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION]]);

        $res->assertStatus(200)
            ->assertJsonPath('result.created', true)
            ->assertJsonPath('result.card_id', 42)
            ->assertJsonPath('result.board_id', null)
            ->assertJsonPath('result.swimlane_id', null)
            ->assertJsonPath('result.placement_observed', false);
        Log::shouldHaveReceived('warning', [
            \Mockery::pattern('/no usable board_id\/swimlane_id/'),
            \Mockery::on(fn ($ctx) => is_array($ctx) && ($ctx['unusable'] ?? null) === 'swimlane_id'),
        ]);
    }

    // ─── board_my_cards: swimlane row filter ─────────────────────────────────

    public function test_my_cards_drops_a_foreign_swimlane_row(): void
    {
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => Http::response(['data' => [
                ['id' => 1, 'name' => 'mine', 'workflow_stage_id' => 50, 'swimlane_id' => 4, 'tags' => ['x'], 'payload' => ['dl_number' => 'DL-1'], 'updated_at' => '2026-07-20'],
                ['id' => 2, 'name' => 'FOREIGN', 'workflow_stage_id' => 50, 'swimlane_id' => 99, 'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20'],
            ]]),
        ]);

        $res = $this->callTool(['tool' => 'board_my_cards']);

        $res->assertStatus(200)
            ->assertJsonPath('result.cards_by_stage.Backlog.0.id', 1)
            ->assertJsonPath('result.cards_by_stage.Backlog.0.name', 'mine');
        // The foreign-swimlane row is NOT present anywhere in the result.
        $this->assertStringNotContainsString('FOREIGN', $res->getContent());
        $this->assertCount(1, $res->json('result.cards_by_stage.Backlog'));
    }

    // ─── board_my_cards: the board axis is READ, not restated (DL-302) ───────

    /**
     * One own-lane row, on the board named by $rowBoard, plus the stage names it
     * groups under. `board_id` is what the DL-302 reading is taken from — kanban
     * puts it on every search row, so no extra request pays for it.
     *
     * @param  array<string, mixed>  $rowBoard  merged into the row (a key ABSENT here is a row that carries none)
     * @param  list<array<string, mixed>>  $extraRows
     */
    private function fakeOwnLaneRows(array $rowBoard, array $extraRows = []): void
    {
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => Http::response(['data' => array_merge([
                array_merge([
                    'id' => 1, 'name' => 'mine', 'workflow_stage_id' => 50, 'swimlane_id' => 4,
                    'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20',
                ], $rowBoard),
            ], $extraRows)]),
        ]);
    }

    public function test_my_cards_reports_the_board_the_returned_rows_are_actually_on(): void
    {
        $this->fakeOwnLaneRows(['board_id' => 10]);

        $this->callTool(['tool' => 'board_my_cards'])
            ->assertStatus(200)
            ->assertJsonPath('result.board_id', 10)
            ->assertJsonPath('result.board_observed', true)
            ->assertJsonPath('result.configured_board_id', 10);
    }

    public function test_my_cards_reports_a_foreign_board_as_the_rows_own_never_the_configured_one(): void
    {
        // THE DEFECT (card#7295): the response used to state the CONFIGURED board for
        // a row set nothing had re-checked, so a window of board-20 rows read as
        // board 10 — as fact, to a caller with no way to tell. The row is kept (this
        // change reports, it does not drop: dropping/refusing is a separate,
        // ask-gated question) and the board it is actually on is what is reported.
        $this->fakeOwnLaneRows(['board_id' => 20]);

        $this->callTool(['tool' => 'board_my_cards'])
            ->assertStatus(200)
            ->assertJsonPath('result.board_id', 20)
            ->assertJsonPath('result.board_observed', true)
            ->assertJsonPath('result.configured_board_id', 10)
            ->assertJsonPath('result.cards_by_stage.Backlog.0.id', 1);
    }

    /**
     * The board axis has NO legitimate null — kanban's `tasks.board_id` is a
     * non-nullable FK, so a card is always on exactly one board. Absent key,
     * present null and non-numeric therefore all mean the same thing: the row
     * answered nothing about its board. (The LANE axis is the opposite, which is
     * why its sibling has to tell a present null from a missing key — do not read
     * that discrimination across to here.)
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function unreadableRowBoards(): array
    {
        return [
            'key absent' => [[]],
            'present null' => [['board_id' => null]],
            'non-numeric' => [['board_id' => '10abc']],
            'non-scalar' => [['board_id' => ['10']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $rowBoard
     */
    #[DataProvider('unreadableRowBoards')]
    public function test_my_cards_reports_no_board_when_a_row_does_not_carry_a_readable_one(array $rowBoard): void
    {
        $this->fakeOwnLaneRows($rowBoard);

        $this->callTool(['tool' => 'board_my_cards'])
            ->assertStatus(200)
            ->assertJsonPath('result.board_id', null)
            ->assertJsonPath('result.board_observed', false)
            ->assertJsonPath('result.configured_board_id', 10)
            // The cards are still returned — an unreadable board unobserves the
            // REPORT, it does not drop the window.
            ->assertJsonPath('result.cards_by_stage.Backlog.0.id', 1);
    }

    public function test_my_cards_reports_no_board_when_the_rows_span_more_than_one(): void
    {
        // No honest single value exists for a mixed set: reporting either board
        // would hide the other, and reporting the configured one is the defect.
        $this->fakeOwnLaneRows(['board_id' => 10], [
            ['id' => 2, 'name' => 'elsewhere', 'workflow_stage_id' => 50, 'swimlane_id' => 4,
                'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20', 'board_id' => 20],
        ]);

        $this->callTool(['tool' => 'board_my_cards'])
            ->assertStatus(200)
            ->assertJsonPath('result.board_id', null)
            ->assertJsonPath('result.board_observed', false)
            ->assertJsonPath('result.configured_board_id', 10)
            ->assertJsonPath('result.cards_by_stage.Backlog.1.id', 2);
    }

    /** No rows at all — the commonest window, and the one every board key is null on. */
    private function fakeEmptyWindow(): void
    {
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => Http::response(['data' => []]),
        ]);
    }

    public function test_my_cards_reports_no_board_for_an_empty_window(): void
    {
        // The common case, and the one the old code was most wrong about: zero rows
        // read means zero boards read. `board_observed: false` — never the config
        // value dressed as a reading.
        $this->fakeEmptyWindow();

        $this->callTool(['tool' => 'board_my_cards'])
            ->assertStatus(200)
            ->assertJsonPath('result.board_id', null)
            ->assertJsonPath('result.board_observed', false)
            ->assertJsonPath('result.configured_board_id', 10);
    }

    /**
     * A configured shared lane, answered PER REQUEST: the own leg and the shared leg
     * are different searches, and one wildcard stub for both cannot tell them apart.
     * The shared row lands on $sharedRowBoard so a caller can put it on a foreign
     * board without moving the own leg.
     */
    private function fakeSharedLane(int $sharedRowBoard): void
    {
        $this->writeAgent('me', $this->token, [
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ], "  shared_swimlane_id: 9\n");
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => function ($request) use ($sharedRowBoard) {
                $url = urldecode($request->url());

                return Http::response(['data' => [str_contains($url, 'swimlane_id=9')
                    ? ['id' => 2, 'name' => 'shared', 'workflow_stage_id' => 50, 'swimlane_id' => 9,
                        'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20', 'board_id' => $sharedRowBoard]
                    : ['id' => 1, 'name' => 'mine', 'workflow_stage_id' => 50, 'swimlane_id' => 4,
                        'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20', 'board_id' => 10],
                ]]);
            },
        ]);
    }

    public function test_my_cards_unobserves_the_window_when_the_shared_lane_is_on_another_board(): void
    {
        // The top-level board covers the WHOLE own+shared window (`shared_swimlane`
        // states a lane and inherits this board), so a foreign shared row has to
        // move it. Reporting board 10 here would hide the leak inside the very key
        // a caller reads to locate its cards.
        $this->fakeSharedLane(sharedRowBoard: 20);

        $this->callTool(['tool' => 'board_my_cards'])
            ->assertStatus(200)
            ->assertJsonPath('result.board_id', null)
            ->assertJsonPath('result.board_observed', false)
            ->assertJsonPath('result.cards_by_stage.Backlog.0.id', 1)
            ->assertJsonPath('result.shared_swimlane.cards_by_stage.Backlog.0.id', 2);
    }

    // ─── board_my_cards: the coord block carries its own board (DL-302) ──────

    /**
     * Own-lane rows on board 10 and coord rows on $coordRowBoard, answered per
     * REQUEST rather than by a shared wildcard: the two legs are different
     * searches against different boards, and a single stub for both is how a coord
     * row ends up counted in the own window (they cannot be told apart afterwards).
     *
     * @param  array<string, mixed>  $coordRowBoard
     */
    private function fakeCoordLeg(array $coordRowBoard): void
    {
        $this->writeAgent('me', $this->token, [
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ], "  coord_board_id: 12\n  address_tags:\n    - repo:me\n");
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/boards/12/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 70, 'name' => 'Inbox', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => function ($request) use ($coordRowBoard) {
                $url = urldecode($request->url());
                if (str_contains($url, 'tags:"repo:me"')) {
                    return Http::response(['data' => [array_merge([
                        'id' => 9, 'name' => 'addressed to me', 'workflow_stage_id' => 70, 'swimlane_id' => 4,
                        'tags' => ['repo:me'], 'payload' => [], 'updated_at' => '2026-07-20',
                    ], $coordRowBoard)]]);
                }

                return Http::response(['data' => [
                    ['id' => 1, 'name' => 'mine', 'workflow_stage_id' => 50, 'swimlane_id' => 4,
                        'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20', 'board_id' => 10],
                ]]);
            },
        ]);
    }

    public function test_my_cards_reports_the_board_the_coord_cards_are_actually_on(): void
    {
        // The missing-key half of card#7295: the coord block carried NO board key at
        // all, so a second card list from a DIFFERENT board sat under a top-level
        // board_id that does not describe it.
        $this->fakeCoordLeg(['board_id' => 12]);

        $this->callTool(['tool' => 'board_my_cards'])
            ->assertStatus(200)
            ->assertJsonPath('result.board_id', 10)
            ->assertJsonPath('result.coord_board_id', 12)
            ->assertJsonPath('result.coord_board_observed', true)
            ->assertJsonPath('result.configured_coord_board_id', 12)
            ->assertJsonPath('result.coord_cards.0.id', 9);
    }

    public function test_my_cards_reports_a_foreign_coord_board_as_the_rows_own(): void
    {
        $this->fakeCoordLeg(['board_id' => 99]);

        $this->callTool(['tool' => 'board_my_cards'])
            ->assertStatus(200)
            ->assertJsonPath('result.board_id', 10)
            ->assertJsonPath('result.coord_board_id', 99)
            ->assertJsonPath('result.coord_board_observed', true)
            ->assertJsonPath('result.configured_coord_board_id', 12)
            ->assertJsonPath('result.coord_cards.0.id', 9);
    }

    public function test_my_cards_reports_no_coord_board_when_the_coord_rows_carry_none(): void
    {
        $this->fakeCoordLeg([]);

        $this->callTool(['tool' => 'board_my_cards'])
            ->assertStatus(200)
            ->assertJsonPath('result.board_id', 10)
            ->assertJsonPath('result.board_observed', true)
            ->assertJsonPath('result.coord_board_id', null)
            ->assertJsonPath('result.coord_board_observed', false)
            ->assertJsonPath('result.configured_coord_board_id', 12);
    }

    public function test_my_cards_carries_no_coord_board_keys_when_the_coord_leg_is_not_configured(): void
    {
        // The keys belong to the coord block and appear on exactly the condition it
        // does — an install with no coord leg must not grow a null coord board it
        // never looked for.
        $this->fakeOwnLaneRows(['board_id' => 10]);

        $result = $this->callTool(['tool' => 'board_my_cards'])->assertStatus(200)->json('result');

        // The presence witness FIRST: four assertArrayNotHasKey alone are satisfied by
        // an empty `result`, so a call that returned nothing at all would score as a
        // clean absence. This pins that the tool ran and answered the own-lane window.
        $this->assertArrayHasKey('board_id', $result);
        $this->assertSame(10, $result['board_id']);
        $this->assertTrue($result['board_observed']);
        $this->assertArrayNotHasKey('coord_board_id', $result);
        $this->assertArrayNotHasKey('coord_board_observed', $result);
        $this->assertArrayNotHasKey('configured_coord_board_id', $result);
        $this->assertArrayNotHasKey('coord_cards', $result);
    }

    // ─── board_my_cards: a non-member is refused by the board-scoped structure read (card#10856) ──

    /**
     * Board 10 (and coord board 12 when `$coord`), modelled as kanban answers a token whose user is,
     * or is not, a member of each (`$member`): kanban authorizes `preload.json` on the board itself
     * (`view`), 200 to a member whatever the board holds, 403 to a non-member — for an API token
     * `view` is owner-or-member (kanban's super-admin mode is session-only, and the v3 API runs
     * without a session), the same set the search is floored to. `board_my_cards` reads this BEFORE
     * any search — its own board's structure always, the coord board's structure whenever a coord
     * block is configured — so a non-member is refused there and no search names "no cards".
     *
     * @param  list<array<string, mixed>>  $laneRows
     * @param  array<int, bool>  $member  board id => whether the token's user is a member of it
     * @param  list<array<string, mixed>>  $coordRows
     */
    private function fakeMembershipBoard(array $laneRows, array $member, bool $coord = false, array $coordRows = []): void
    {
        if ($coord) {
            $this->writeAgent('me', $this->token, [
                'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
            ], "  coord_board_id: 12\n  address_tags:\n    - repo:me\n");
        }
        Http::fake([
            '*/boards/10/preload.json' => ($member[10] ?? false) ? Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]) : KanbanBoardStatus::forbidden(),
            '*/boards/12/preload.json' => ($member[12] ?? false) ? Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 70, 'name' => 'Inbox', 'position' => 1]]],
            ]]]) : KanbanBoardStatus::forbidden(),
            '*/tasks/search.json*' => function ($request) use ($laneRows, $member, $coordRows) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $q = (string) ($query['q'] ?? '');
                preg_match('/^board_id=(\d+)/', $q, $m);
                $rows = ! ($member[(int) ($m[1] ?? 0)] ?? false) ? [] : (str_contains($q, 'tags:"repo:me"') ? $coordRows : $laneRows);

                return Http::response(['data' => $rows, 'links' => ['next' => null], 'meta' => ['total' => count($rows)]]);
            },
        ]);
    }

    /** @return list<string> the `q` of every search this test sent, in order */
    private static function searchQueries(): array
    {
        $qs = [];
        foreach (Http::recorded() as [$request]) {
            if (str_contains($request->url(), '/tasks/search.json')) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $qs[] = (string) ($query['q'] ?? '');
            }
        }

        return $qs;
    }

    /** @return array<string, mixed> */
    private static function laneRow(int $id, int $swimlane, int $board = 10): array
    {
        return ['id' => $id, 'name' => "card {$id}", 'workflow_stage_id' => 50, 'swimlane_id' => $swimlane,
            'board_id' => $board, 'tags' => [], 'payload' => [], 'updated_at' => '2026-09-29'];
    }

    /**
     * ⭐ THE GUARD THIS TOOL ACTUALLY HOLDS (card#10856). No membership control is asked here — a
     * non-member is refused by the board-structure read this tool makes FIRST (`boards/{id}/preload.json`,
     * `view`-authorized), before any search runs. The refusal names membership, from the board's own
     * 403, and no card search happened to answer "no cards" over.
     */
    public function test_my_cards_refuses_a_board_the_token_cannot_read_via_the_structure_read(): void
    {
        $this->fakeMembershipBoard([self::laneRow(1, 4)], [10 => false]);

        $res = $this->callTool(['tool' => 'board_my_cards']);

        $res->assertStatus(422);
        $this->assertStringContainsString('the structure of your board 10', (string) $res->json('error'));
        $this->assertStringContainsString('membership of that board', (string) $res->json('error'));
        $this->assertNull($res->json('result'));
        $this->assertSame([], self::searchQueries(), 'refused before any search — the structure read is what refuses it');
    }

    // ---- the id-free legs never read the roster (round-1 ruling 5) ----
    //
    // The base TestCase is a CONFIGURED install, so a tool that quietly started depending on the
    // roster would pass every other test here. These run the tools that need no kanban user id
    // with BRIDGE_COORD_CONFIG_PATH UNSET — the state in which the roster cannot be read at all.

    public function test_my_cards_answers_with_the_roster_setting_unset(): void
    {
        config(['bridge.coord_config_path' => null]);
        $this->fakeMembershipBoard([], [10 => true]);

        $this->callTool(['tool' => 'board_my_cards'])->assertStatus(200);
    }

    public function test_comment_posts_with_the_roster_setting_unset(): void
    {
        config(['bridge.coord_config_path' => null]);
        Http::fake($this->commentFake(live: [$this->commentableCardRow()]));

        $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => 'a note']])
            ->assertStatus(200)->assertJsonPath('result.commented', true);
    }

    /** The minted arm of a correction never consults the assignee, so it needs no roster either. */
    public function test_a_minted_correction_lands_with_the_roster_setting_unset(): void
    {
        config(['bridge.coord_config_path' => null]);
        $live = [$this->ownCardRow()];
        $archived = [];
        $this->switchableCorrectFake($live, $archived);

        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']])
            ->assertStatus(200)->assertJsonPath('result.authorized_by', 'minted');
    }

    public function test_my_cards_answers_an_empty_readable_board_with_empty_windows(): void
    {
        // A board with no card at all — a new board, or one whose every card is archived — is still
        // one the token may read, and "no cards" is then the truth.
        $this->fakeMembershipBoard([], [10 => true]);

        $result = $this->callTool(['tool' => 'board_my_cards'])->assertStatus(200)->json('result');

        $this->assertSame([], $result['cards_by_stage']);
        $this->assertSame(0, $result['cards_window']['total']);
        // The lane read, then the board walk the assigned arm reads (card#11267): this seat's roster
        // gives it a kanban user, so its assigned cards are looked for in every lane.
        $this->assertSame(['board_id=10 swimlane_id=4', 'board_id=10'], self::searchQueries());
    }

    public function test_my_cards_refuses_a_coord_board_the_token_cannot_read(): void
    {
        // The coord board is configured apart from board_id, so the token can be a member of the
        // product board and not of it. `coordBlock` reads the coord board's structure
        // (`boardStageNames`, `view`-authorized) after its tag searches, unconditionally — so a
        // non-member is refused there, whether or not the tag search found a row.
        $this->fakeMembershipBoard([self::laneRow(1, 4)], [10 => true, 12 => false], coord: true);

        $res = $this->callTool(['tool' => 'board_my_cards']);

        $res->assertStatus(422);
        $this->assertStringContainsString('the structure of the coordination board 12', (string) $res->json('error'));
        $this->assertSame(['board_id=10 swimlane_id=4', 'board_id=10', 'board_id=12 tags:"repo:me"'], self::searchQueries());
    }

    public function test_an_empty_coord_leg_on_a_readable_coord_board_is_answered(): void
    {
        $this->fakeMembershipBoard([self::laneRow(1, 4)], [10 => true, 12 => true], coord: true);

        $result = $this->callTool(['tool' => 'board_my_cards'])->assertStatus(200)->json('result');

        $this->assertSame([], $result['coord_cards']);
        $this->assertSame(1, $result['cards_window']['total']);
    }

    // ─── board_my_cards: the identity echo is UNCONDITIONAL (card#7325, DL-304) ──

    /**
     * Every arm of the response literal, named so a new one has to be added HERE to be
     * covered — the point of the witness is the enumeration, not the count.
     *
     * @return array<string, array{0: string}>
     */
    public static function everyResponseArm(): array
    {
        return [
            'an empty window' => ['empty'],
            'rows on the configured board' => ['own'],
            'rows on a FOREIGN board' => ['foreign'],
            'rows with no readable board' => ['unreadable'],
            'a configured shared lane' => ['shared'],
            'a configured coord block' => ['coord'],
        ];
    }

    /**
     * ⛔ THE FALLBACK IN `BoardToolsScopeHeader` IS UNREACHABLE FROM THIS TOOL, AND
     * THIS IS THE GUARD FOR THAT, not a reading of the file (card#7325, DL-304).
     *
     * The two live probes read a scope header under `configured_board_id` and fall back
     * to the legacy `board_id` spelling when it is absent. On a DL-302-or-later
     * responder `board_id` carries where the returned ROWS are, so if this tool ever
     * emitted the header conditionally, a row observation would silently become an
     * identity claim and the probes' `IDENTITY MISMATCH` verdict would be computed from
     * the wrong quantity with nothing red anywhere. The reason that cannot happen is
     * that `call()` emits the key in the BASE literal, on no condition at all —
     * a property of the code that was true, asserted nowhere, and stated in prose.
     *
     * ⚠ It asserts PRESENCE, and deliberately also the CALL: an arm that returned
     * nothing at all would satisfy a bare `assertArrayHasKey` on nothing, so each case
     * pins that the window itself was answered. The value is asserted too — a key
     * present but null is not an identity echo either.
     */
    #[DataProvider('everyResponseArm')]
    public function test_my_cards_emits_the_configured_board_header_on_every_response_arm(string $arm): void
    {
        switch ($arm) {
            case 'empty':
                $this->fakeEmptyWindow();
                break;
            case 'own':
                $this->fakeOwnLaneRows(['board_id' => 10]);
                break;
            case 'foreign':
                $this->fakeOwnLaneRows(['board_id' => 20]);
                break;
            case 'unreadable':
                $this->fakeOwnLaneRows([]);
                break;
            case 'shared':
                $this->fakeSharedLane(sharedRowBoard: 10);
                break;
            case 'coord':
                $this->fakeCoordLeg(['board_id' => 12]);
                break;
        }

        $result = $this->callTool(['tool' => 'board_my_cards'])->assertStatus(200)->json('result');

        $this->assertIsArray($result);
        $this->assertArrayHasKey('cards_by_stage', $result);   // the window was answered
        $this->assertArrayHasKey('configured_board_id', $result);
        $this->assertSame(10, $result['configured_board_id']);
    }

    /**
     * The coord block's own echo is unconditional ON ITS OWN CONDITION — it appears with
     * `coord_cards` and never without it. Same shape as above and a separate assertion:
     * the two echoes sit in different literals and a change can drop one alone.
     */
    public function test_my_cards_emits_the_configured_coord_board_header_whenever_the_coord_block_appears(): void
    {
        $this->fakeCoordLeg(['board_id' => 12]);

        $result = $this->callTool(['tool' => 'board_my_cards'])->assertStatus(200)->json('result');

        $this->assertArrayHasKey('coord_cards', $result);
        $this->assertArrayHasKey('configured_coord_board_id', $result);
        $this->assertSame(12, $result['configured_coord_board_id']);
    }

    // ─── board_my_cards: include_description (DL-245) ────────────────────────

    /**
     * One row carrying a description, plus the stage names it groups under. The
     * body is the same in every test below so each one differs only in the
     * argument / cap under test.
     *
     * @param  array<string, mixed>  $rowOverrides
     */
    private function fakeOneCardWithDescription(string $description, array $rowOverrides = []): void
    {
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => Http::response(['data' => [
                array_merge([
                    'id' => 1, 'name' => 'mine', 'workflow_stage_id' => 50, 'swimlane_id' => 4,
                    'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20',
                    'description' => $description,
                ], $rowOverrides),
            ]]),
        ]);
    }

    public function test_my_cards_omits_the_description_keys_by_default(): void
    {
        // Without the argument the two description keys are ABSENT, not present-and-null.
        // ⛔ THE OLD COMMENT HERE CLAIMED A BYTE-IDENTICAL DL-217 CARD SHAPE AND THAT CLAIM
        // IS RETIRED (card#9170 / DL-372), not re-scoped: `assigned_user_id` joined EVERY
        // projected card unconditionally, so the card is no longer the DL-217 one. What
        // this pin asserts now is the true, weaker statement — every key the tool has ever
        // emitted is still emitted, in order, and the description pair is still the only
        // conditional part of the shape. The full ordered list stays because that is what
        // makes an accidental addition red rather than pass. card#11267 appends `swimlane_id`
        // (a seat's cards now span lanes) and `position` — the latter only when the row carries
        // one, and this fixture's row carries none.
        $this->fakeOneCardWithDescription('the scope nobody asked for');

        $card = $this->callTool(['tool' => 'board_my_cards'])
            ->assertStatus(200)
            ->json('result.cards_by_stage.Backlog.0');

        $this->assertArrayNotHasKey('description', $card);
        $this->assertArrayNotHasKey('description_truncated', $card);
        $this->assertSame(['id', 'name', 'stage', 'stage_id', 'tags', 'assigned_user_id', 'dl_number', 'pr_number', 'pr_url', 'source', 'updated_at', 'swimlane_id'], array_keys($card));
    }

    public function test_my_cards_include_description_false_is_the_default_shape(): void
    {
        $this->fakeOneCardWithDescription('the scope nobody asked for');

        $card = $this->callTool(['tool' => 'board_my_cards', 'args' => ['include_description' => false]])
            ->assertStatus(200)
            ->json('result.cards_by_stage.Backlog.0');

        $this->assertArrayNotHasKey('description', $card);
        $this->assertArrayNotHasKey('description_truncated', $card);
    }

    public function test_my_cards_returns_the_description_when_opted_in(): void
    {
        $this->fakeOneCardWithDescription('## Scope\nimplement the thing');

        $card = $this->callTool(['tool' => 'board_my_cards', 'args' => ['include_description' => true]])
            ->assertStatus(200)
            ->json('result.cards_by_stage.Backlog.0');

        $this->assertSame('## Scope\nimplement the thing', $card['description']);
        $this->assertFalse($card['description_truncated']);
    }

    public function test_my_cards_reports_a_missing_description_as_null_not_truncated(): void
    {
        // A card with no body must not read as "truncated to nothing".
        $this->fakeOneCardWithDescription('', ['description' => null]);

        $card = $this->callTool(['tool' => 'board_my_cards', 'args' => ['include_description' => true]])
            ->assertStatus(200)
            ->json('result.cards_by_stage.Backlog.0');

        $this->assertNull($card['description']);
        $this->assertFalse($card['description_truncated']);
    }

    public function test_my_cards_cuts_a_body_past_the_configured_cap_and_flags_it(): void
    {
        $this->writeAgent('me', $this->token, [
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ], "  description_max_bytes: 8\n");
        $this->fakeOneCardWithDescription('0123456789abcdef');

        $card = $this->callTool(['tool' => 'board_my_cards', 'args' => ['include_description' => true]])
            ->assertStatus(200)
            ->json('result.cards_by_stage.Backlog.0');

        $this->assertSame('01234567', $card['description']);
        $this->assertTrue($card['description_truncated']);
    }

    public function test_my_cards_never_cuts_a_multibyte_character_in_half(): void
    {
        // The cap is a BYTE budget, so a naive substr would split the 4-byte emoji
        // that straddles byte 8 and emit invalid UTF-8 — which fails json_encode for
        // the WHOLE response, blanking the caller's entire board window rather than
        // trimming one card. mb_strcut drops the whole character instead.
        $this->writeAgent('me', $this->token, [
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ], "  description_max_bytes: 8\n");
        $this->fakeOneCardWithDescription('012345🚀tail');

        $res = $this->callTool(['tool' => 'board_my_cards', 'args' => ['include_description' => true]]);

        $res->assertStatus(200);
        $card = $res->json('result.cards_by_stage.Backlog.0');
        $this->assertSame('012345', $card['description']);
        $this->assertTrue($card['description_truncated']);
        // The response as a whole is well-formed UTF-8 — the failure this guards is
        // an encode error, which would surface here and nowhere in the card itself.
        $this->assertTrue(mb_check_encoding((string) $res->getContent(), 'UTF-8'));
    }

    public function test_my_cards_applies_the_opt_in_to_coord_cards_too(): void
    {
        $this->writeAgent('me', $this->token, [
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ], "  coord_board_id: 12\n  address_tags:\n    - repo:me\n");
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/boards/12/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 70, 'name' => 'Inbox', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => Http::response(['data' => [
                ['id' => 9, 'name' => 'addressed to me', 'workflow_stage_id' => 70, 'swimlane_id' => 4,
                    'tags' => ['repo:me'], 'payload' => [], 'updated_at' => '2026-07-20',
                    'description' => 'coord scope'],
            ]]),
        ]);

        $res = $this->callTool(['tool' => 'board_my_cards', 'args' => ['include_description' => true]]);

        $res->assertStatus(200)->assertJsonPath('result.coord_cards.0.description', 'coord scope');
        $this->assertFalse($res->json('result.coord_cards.0.description_truncated'));
    }

    /**
     * A truthy non-bool must be REFUSED, not coerced — coercion would silently
     * switch on the expensive projection the opt-in exists to gate.
     *
     * @return array<string, array{0: mixed}>
     */
    public static function nonBooleanIncludeDescription(): array
    {
        return ['string true' => ['true'], 'int 1' => [1], 'array' => [[]], 'string yes' => ['yes']];
    }

    #[DataProvider('nonBooleanIncludeDescription')]
    public function test_my_cards_refuses_a_non_boolean_include_description(mixed $value): void
    {
        Http::fake();   // the refusal must precede every board read

        $this->callTool(['tool' => 'board_my_cards', 'args' => ['include_description' => $value]])
            ->assertStatus(422);
        Http::assertNothingSent();
    }

    // ─── board_my_cards: the capped default window (card#8985 / DL-365) ──────

    /**
     * A lane of $count cards, ids 1..$count, all in the one stage, served the way kanban's search
     * serves it — id-descending, SEARCH_LIMIT rows at a time — so the client walks it exactly as it
     * walks a real lane (card#10653: a single over-full page is a server kanban is not).
     *
     * @param  array<int, array<string, mixed>>  $rowOverridesById  merged into the row with that id
     */
    private function fakeLaneOf(int $count, array $rowOverridesById = []): void
    {
        $lane = new KanbanSearchSim([]);
        for ($id = 1; $id <= $count; $id++) {
            $lane->put(array_merge([
                'id' => $id, 'name' => "card {$id}", 'workflow_stage_id' => 50, 'swimlane_id' => 4,
                'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20', 'board_id' => 10,
            ], $rowOverridesById[$id] ?? []), $id);
        }

        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [
                    ['id' => 50, 'name' => 'Backlog', 'position' => 1],
                    ['id' => 51, 'name' => 'In Review', 'position' => 2],
                ]],
            ]]]),
            '*/tasks/search.json*' => $lane->responder(),
        ]);
    }

    public function test_my_cards_caps_a_large_lane_and_says_it_did(): void
    {
        // THE DEFECT (card#8985): titles only, no include_description — measured at
        // 121,032 chars / 390 cards on one seat. The cheapest call this tool offers
        // overflowed the window of the seat it exists for, and the response said
        // nothing at all about being partial.
        $this->fakeLaneOf(500);

        $result = $this->callTool(['tool' => 'board_my_cards'])->assertStatus(200)->json('result');

        $this->assertCount(BoardMyCardsTool::DEFAULT_MAX_CARDS, $result['cards_by_stage']['Backlog']);
        $this->assertSame([
            'total' => 500,
            'returned' => BoardMyCardsTool::DEFAULT_MAX_CARDS,
            'limit' => BoardMyCardsTool::DEFAULT_MAX_CARDS,
            'truncated' => true,
            'stage_filter' => null,
            'remedy' => $result['cards_window']['remedy'] ?? null,
            'per_stage' => [['stage_id' => 50, 'stage' => 'Backlog', 'total' => 500, 'returned' => BoardMyCardsTool::DEFAULT_MAX_CARDS]],
        ], $result['cards_window']);
    }

    public function test_my_cards_does_not_flag_a_lane_that_fits(): void
    {
        // The CONTROL for the assertion above: `truncated` has to be able to be false,
        // or it is a constant dressed as a measurement. A lane under the cap returns
        // every card and says nothing was cut.
        $this->fakeLaneOf(3);

        $result = $this->callTool(['tool' => 'board_my_cards'])->assertStatus(200)->json('result');

        $this->assertCount(3, $result['cards_by_stage']['Backlog']);
        $this->assertSame([
            'total' => 3,
            'returned' => 3,
            'limit' => BoardMyCardsTool::DEFAULT_MAX_CARDS,
            'truncated' => false,
            'stage_filter' => null,
            'per_stage' => [['stage_id' => 50, 'stage' => 'Backlog', 'total' => 3, 'returned' => 3]],
        ], $result['cards_window']);
    }

    public function test_my_cards_keeps_the_head_of_an_unfinished_column_by_board_position_when_it_cuts(): void
    {
        // ⛔ THE PROPERTY, NOT THE DIRECTION (card#11268 / DL-464, which retired DL-365 Decision 7's
        // newest-id cut for this list). An unfinished column keeps its HEAD by the board's own
        // `position` — the PM's priority order — so the positions here run AGAINST the ids: a cut
        // by id in either direction keeps a different set.
        $positions = [];
        for ($id = 1; $id <= 500; $id++) {
            $positions[$id] = ['position' => (float) (501 - $id)];
        }
        $this->fakeLaneOf(500, $positions);

        $cards = $this->callTool(['tool' => 'board_my_cards'])
            ->assertStatus(200)
            ->json('result.cards_by_stage.Backlog');

        $this->assertSame(range(500, 500 - BoardMyCardsTool::DEFAULT_MAX_CARDS + 1), array_column($cards, 'id'), 'the column\'s top cards by position survive, emitted in that order');
    }

    public function test_my_cards_default_read_shows_the_live_column_not_a_wall_of_done(): void
    {
        // ⭐ THIS IS THE CARD'S GOAL, ASSERTED DIRECTLY. A 60-card lane whose newest five
        // are In Progress and whose rest are Done: a cut that kept the OLDEST cards
        // returned 52 Done cards and `cards_by_stage` did not even carry the In Progress
        // KEY — so the seat could not see its live work AND could not learn from the
        // response that the column exists. The advertised remedy (`stage`) needs a name
        // the truncated response no longer contained.
        $live = [];
        for ($id = 56; $id <= 60; $id++) {
            $live[$id] = ['workflow_stage_id' => 51];
        }
        $this->fakeLaneOf(60, $live);

        $result = $this->callTool(['tool' => 'board_my_cards'])->assertStatus(200)->json('result');

        $this->assertArrayHasKey('In Review', $result['cards_by_stage'], 'the live column must be reachable from the DEFAULT call');
        $this->assertSame([56, 57, 58, 59, 60], array_column($result['cards_by_stage']['In Review'], 'id'));
        $this->assertTrue($result['cards_window']['truncated']);
    }

    public function test_my_cards_names_every_column_of_the_board_even_when_it_truncates(): void
    {
        // ⛔ THE ESCAPE HATCH HAS TO BE REACHABLE FROM THE RESPONSE THAT ADVERTISES IT.
        // `cards_by_stage` only carries the columns the RETURNED cards happen to sit in, so
        // a truncated read could name a filter whose argument it had just hidden — leaving
        // a caller to enumerate the board by provoking a 422. The board's own column list
        // rides on every response instead.
        $this->fakeLaneOf(500);

        $result = $this->callTool(['tool' => 'board_my_cards'])->assertStatus(200)->json('result');

        $this->assertSame(
            [['id' => 50, 'name' => 'Backlog'], ['id' => 51, 'name' => 'In Review']],
            $result['board_stages'],
            'every column of the configured board is named, whether or not a card in it survived the cut'
        );
    }

    public function test_my_cards_lists_the_columns_in_the_boards_own_order_not_the_payloads(): void
    {
        // ⚠ THE TEST ABOVE CANNOT FAIL ON ORDER and must not be read as covering it: its
        // fixture is one workflow whose array order already matches its column order, so
        // "sorted by position" and "as the payload listed them" are the same answer there.
        // This board answers `position` in the REVERSE of its array order, across TWO
        // workflows — and `preloadStages()` CONCATENATES workflows, so payload order is a
        // property of how the board's workflows were assembled, not of its columns.
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [
                    ['id' => 52, 'name' => 'Done', 'position' => 3.0],
                    ['id' => 51, 'name' => 'In Review', 'position' => 2.0],
                ]],
                ['stages' => [
                    ['id' => 50, 'name' => 'Backlog', 'position' => 1.0],
                ]],
            ]]]),
            '*/tasks/search.json*' => Http::response(['data' => [
                ['id' => 1, 'name' => 'mine', 'workflow_stage_id' => 50, 'swimlane_id' => 4,
                    'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20', 'board_id' => 10],
            ], 'links' => ['next' => null]]),
        ]);

        $result = $this->callTool(['tool' => 'board_my_cards'])->assertStatus(200)->json('result');

        $this->assertSame([
            ['id' => 50, 'name' => 'Backlog'],
            ['id' => 51, 'name' => 'In Review'],
            ['id' => 52, 'name' => 'Done'],
        ], $result['board_stages']);
    }

    public function test_my_cards_selection_is_by_board_order_not_by_the_order_the_board_answered_in(): void
    {
        // ⛔ THE FIXTURE IS SHUFFLED, AND THAT IS THE WHOLE TEST. An ASCENDING lane cannot
        // tell "highest 52 ids" from "last 52 as answered"; a DESCENDING one cannot tell it
        // from "FIRST 52 as answered" — which is how this control quietly stopped
        // controlling when the selection direction flipped (card#8985 r2: with the whole
        // comparator replaced by take-first-N it still passed). This lane answers all the
        // ODD ids and then all the EVEN ones, which separates the hypotheses:
        //
        //   selection by id (correct) => the ten highest are 51..60
        //   take-first-N              => 1,3,5,…,19       — a different SET
        //   emission in answer order  => 51,53,…,59,52,…,60 — a different ORDER
        //
        // Since card#11268 (DL-464) the cut keeps the column's head in the seat's rank order — stage
        // rank, then `position`, then id — not the highest ids; these rows carry no position, so the
        // id decides, ascending: 1..10, against take-first-N's 1,3,…,19.
        $ids = array_merge(range(1, 59, 2), range(2, 60, 2));
        $rows = [];
        foreach ($ids as $id) {
            $rows[] = ['id' => $id, 'name' => "card {$id}", 'workflow_stage_id' => 50, 'swimlane_id' => 4,
                'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20', 'board_id' => 10];
        }
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => Http::response(['data' => $rows, 'links' => ['next' => null]]),
        ]);

        $cards = $this->callTool(['tool' => 'board_my_cards', 'args' => ['limit' => 10]])
            ->assertStatus(200)
            ->json('result.cards_by_stage.Backlog');

        $this->assertSame(range(1, 10), array_column($cards, 'id'));
    }

    public function test_my_cards_never_lets_an_unidentifiable_row_displace_a_card_that_has_an_id(): void
    {
        // A row carrying no readable id cannot be PLACED in the deterministic order at
        // all, so it sorts last: which cards a seat is shown must not depend on rows the
        // bridge could not even identify. (The rows are still COUNTED — `total` is the
        // lane's real size, whatever the bridge could read off each row.)
        $this->fakeLaneOf(6, [3 => ['id' => null], 5 => ['id' => 'not-a-number']]);

        $result = $this->callTool(['tool' => 'board_my_cards', 'args' => ['limit' => 3]])
            ->assertStatus(200)->json('result');

        $this->assertSame(
            [1, 2, 4],
            array_map(static fn (array $card): mixed => $card['id'], $result['cards_by_stage']['Backlog'])
        );
        $this->assertSame(6, $result['cards_window']['total']);
    }

    public function test_my_cards_limit_raises_the_cap(): void
    {
        // The cap is a DEFAULT, not a capability removal — a caller that needs the
        // whole lane can still have it, deliberately and at its own cost.
        $this->fakeLaneOf(500);

        $result = $this->callTool(['tool' => 'board_my_cards', 'args' => ['limit' => 500]])
            ->assertStatus(200)->json('result');

        $this->assertCount(500, $result['cards_by_stage']['Backlog']);
        $this->assertFalse($result['cards_window']['truncated']);
        $this->assertSame(500, $result['cards_window']['limit']);
    }

    // ─── board_my_cards: a truncated window names its own remedy (card#10150) ──────

    /**
     * ⭐ THE CALLER THIS IS FOR HAS NO SCHEMA SAYING `stage` OR `limit` EXIST: a seat whose
     * channel-server snapshot predates those arguments is capped by the bridge all the same,
     * and the bridge accepts the arguments from it — only the sentence naming them never reached
     * it (whether such a client sends a key its schema lacks is unmeasured: DL-426). The
     * response body is the one surface every caller reads, so the window names the arguments
     * itself, by their wire names, and names where a column id comes from.
     */
    public function test_a_truncated_lane_window_names_stage_and_limit_as_its_remedy(): void
    {
        $this->fakeLaneOf(500);

        $window = $this->callTool(['tool' => 'board_my_cards'])->assertStatus(200)->json('result.cards_window');

        $this->assertTrue($window['truncated']);
        $this->assertIsString($window['remedy'] ?? null, 'a truncated window must say how to get the rest');
        $this->assertStringContainsString('`stage`', $window['remedy']);
        $this->assertStringContainsString('`board_stages`', $window['remedy'], 'the remedy names where the column id it asks for is listed');
        $this->assertStringContainsString('`limit`', $window['remedy']);
    }

    public function test_an_untruncated_window_carries_no_remedy_key_at_all(): void
    {
        // The additive half: a list that was not cut is the shape it always was — no key,
        // not a null one. Paired with the presence witness above, so this cannot pass by the
        // key having been dropped everywhere.
        $this->fakeLaneOf(3);

        $window = $this->callTool(['tool' => 'board_my_cards'])->assertStatus(200)->json('result.cards_window');

        $this->assertFalse($window['truncated']);
        $this->assertArrayNotHasKey('remedy', $window);
    }

    public function test_a_stage_narrowed_window_names_limit_and_not_stage_as_its_remedy(): void
    {
        // Already one column: sending the caller back to `stage` would be advice it has
        // already taken. What is left is `limit`.
        $this->fakeLaneOf(500);

        $window = $this->callTool(['tool' => 'board_my_cards', 'args' => ['stage' => 50, 'limit' => 4]])
            ->assertStatus(200)->json('result.cards_window');

        $this->assertTrue($window['truncated']);
        $this->assertStringContainsString('`limit`', $window['remedy'] ?? '');
        $this->assertStringNotContainsString('narrow with `stage`', $window['remedy'] ?? '');
    }

    public function test_a_truncated_shared_lane_window_names_its_remedy_too(): void
    {
        $this->writeAgent('me', $this->token, [
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ], "  shared_swimlane_id: 9\n");
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => function ($request) {
                $lane = str_contains(urldecode($request->url()), 'swimlane_id=9') ? 9 : 4;
                $rows = [];
                for ($id = 1; $id <= 3; $id++) {
                    $rows[] = ['id' => $lane * 100 + $id, 'name' => "card {$id}", 'workflow_stage_id' => 50, 'swimlane_id' => $lane,
                        'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20', 'board_id' => 10];
                }

                return Http::response(['data' => $rows, 'links' => ['next' => null]]);
            },
        ]);

        $window = $this->callTool(['tool' => 'board_my_cards', 'args' => ['limit' => 2]])
            ->assertStatus(200)->json('result.shared_swimlane.cards_window');

        $this->assertTrue($window['truncated']);
        $this->assertStringContainsString('`stage`', $window['remedy'] ?? '');
        $this->assertStringContainsString('`limit`', $window['remedy'] ?? '');
    }

    public function test_an_untruncated_coord_window_carries_no_remedy_key(): void
    {
        $this->fakeCoordLeg(['board_id' => 12]);

        $window = $this->callTool(['tool' => 'board_my_cards'])->assertStatus(200)->json('result.coord_cards_window');

        $this->assertFalse($window['truncated']);
        $this->assertArrayNotHasKey('remedy', $window);
    }

    public function test_the_limit_refusal_still_names_stage_as_the_narrower_escape(): void
    {
        // The refusal and the windows read one constant for the `stage` escape; this pins that
        // the refusal's wording did not move when it was hoisted.
        Http::fake();

        // A client that declares `limit` and `stage`: an older one (or none) is told that as well,
        // after this sentence — ClientUpdateClauseTest owns that half (card#10566).
        $res = $this->callTool(['tool' => 'board_my_cards', 'args' => ['limit' => 0], 'client_version' => ClientCapabilities::bundled()->currentClientVersion])->assertStatus(422);

        $this->assertStringEndsWith('Raising it raises the response size in proportion; narrow with `stage` instead where you can.', (string) $res->json('error'));
    }

    /** @return array<string, array{0: mixed}> */
    public static function unusableLimits(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            // ⚠ 10.0 is NOT usable here: PHP encodes it as `10` and it arrives an int,
            // so the case would assert nothing. A non-integral float is the shape that
            // actually survives the wire.
            'a non-integral float' => [10.5],
            'a numeric string' => ['10'],
            'a bool' => [true],
            'a list' => [[10]],
        ];
    }

    #[DataProvider('unusableLimits')]
    public function test_my_cards_refuses_an_unusable_limit_before_any_board_read(mixed $value): void
    {
        Http::fake();   // the refusal must precede every board read

        $this->callTool(['tool' => 'board_my_cards', 'args' => ['limit' => $value]])
            ->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_my_cards_filters_by_numeric_stage_id(): void
    {
        // The numeric id is the primary form — it is what the rows carry and what
        // every other board consumer keys on.
        $this->fakeLaneOf(6, [3 => ['workflow_stage_id' => 51], 5 => ['workflow_stage_id' => 51]]);

        $result = $this->callTool(['tool' => 'board_my_cards', 'args' => ['stage' => 51]])
            ->assertStatus(200)->json('result');

        $this->assertSame(['In Review'], array_keys($result['cards_by_stage']));
        $this->assertSame([3, 5], array_column($result['cards_by_stage']['In Review'], 'id'));
        $this->assertSame(2, $result['cards_window']['total']);
        $this->assertSame(51, $result['cards_window']['stage_filter']);
    }

    public function test_my_cards_resolves_an_unambiguous_stage_name_to_its_id(): void
    {
        // A name is a convenience, resolved case-insensitively; what the window echoes
        // back is the ID it resolved to, so the caller can send that next time.
        $this->fakeLaneOf(6, [3 => ['workflow_stage_id' => 51]]);

        $result = $this->callTool(['tool' => 'board_my_cards', 'args' => ['stage' => 'in review']])
            ->assertStatus(200)->json('result');

        $this->assertSame([3], array_column($result['cards_by_stage']['In Review'], 'id'));
        $this->assertSame(51, $result['cards_window']['stage_filter']);
    }

    public function test_my_cards_caps_a_filtered_stage_and_totals_only_that_stage(): void
    {
        // `total` is the population the caller ASKED ABOUT. A stage filter that
        // reported the whole lane's size would make `truncated` unreadable.
        $this->fakeLaneOf(500);

        $result = $this->callTool(['tool' => 'board_my_cards', 'args' => ['stage' => 'Backlog', 'limit' => 4]])
            ->assertStatus(200)->json('result');

        $this->assertSame([
            'total' => 500, 'returned' => 4, 'limit' => 4, 'truncated' => true, 'stage_filter' => 50,
            'remedy' => $result['cards_window']['remedy'] ?? null,
            'per_stage' => [['stage_id' => 50, 'stage' => 'Backlog', 'total' => 500, 'returned' => 4]],
        ], $result['cards_window']);
        $this->assertSame([1, 2, 3, 4], array_column($result['cards_by_stage']['Backlog'], 'id'));
    }

    public function test_my_cards_refuses_an_ambiguous_stage_name_rather_than_guessing(): void
    {
        // ⛔ A guessed column answers about a DIFFERENT stage and the answer looks
        // exactly like a correct one. Two stages differing only in case are the live
        // shape (kanban does not forbid it).
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [
                    ['id' => 50, 'name' => 'Backlog', 'position' => 1],
                    ['id' => 51, 'name' => 'BACKLOG', 'position' => 2],
                ]],
            ]]]),
            '*/tasks/search.json*' => Http::response(['data' => []]),
        ]);

        $res = $this->callTool(['tool' => 'board_my_cards', 'args' => ['stage' => 'backlog']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('MORE THAN ONE', (string) $res->getContent());
        // The refusal precedes the card search: nothing was read for a filter that
        // could not be resolved.
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'tasks/search.json'));
    }

    /** @return array<string, array{0: mixed}> */
    public static function unusableStages(): array
    {
        return [
            'an id no stage carries' => [999],
            'a name no stage carries' => ['Shipped'],
            // A STRING is always a NAME, never an id — `"50"` is looked up as a stage
            // called `50`, which this board has none of.
            'a numeric string, which is a NAME not an id' => ['50'],
            'a non-integral float' => [50.5],
            'a bool' => [true],
            'a list' => [[50]],
        ];
    }

    #[DataProvider('unusableStages')]
    public function test_my_cards_refuses_an_unusable_stage_and_searches_nothing(mixed $value): void
    {
        $this->fakeLaneOf(3);

        $this->callTool(['tool' => 'board_my_cards', 'args' => ['stage' => $value]])
            ->assertStatus(422);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'tasks/search.json'));
    }

    public function test_my_cards_takes_a_stage_id_but_not_a_name_when_the_board_read_no_stages(): void
    {
        // The asymmetry is deliberate. `boardStageNames()` answers an empty map when the
        // preload read carried no stages (a degraded read, logged upstream). Validating
        // an ID against an empty map would refuse EVERY filter on such a board — a
        // degraded read turned into a dead argument — so an id is taken unverified. A
        // NAME has genuinely nothing to resolve against and says so rather than
        // resolving to nothing and answering an empty window that reads like an empty
        // column.
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => []]]),
            '*/tasks/search.json*' => Http::response(['data' => [
                ['id' => 1, 'name' => 'mine', 'workflow_stage_id' => 50, 'swimlane_id' => 4,
                    'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20', 'board_id' => 10],
            ], 'links' => ['next' => null]]),
        ]);

        $result = $this->callTool(['tool' => 'board_my_cards', 'args' => ['stage' => 50]])
            ->assertStatus(200)->json('result');
        // Taken, applied, and the stage falls back to the raw-id label the tool has
        // always used when it cannot name a stage.
        $this->assertSame(50, $result['cards_window']['stage_filter']);
        $this->assertSame([1], array_column($result['cards_by_stage']['stage:50'], 'id'));

        // ⚠ THE MESSAGE, not just the 422: the "names no stage on this board" refusal is
        // also a 422, so a status-only assertion cannot tell the two apart — and the two
        // send an operator to opposite places (fix your argument vs. the board-structure
        // read came back empty).
        $refusal = $this->callTool(['tool' => 'board_my_cards', 'args' => ['stage' => 'Backlog']])
            ->assertStatus(422);
        $this->assertStringContainsString('read no stages for board 10', (string) $refusal->getContent());
    }

    public function test_my_cards_reads_the_board_axis_over_every_row_it_read_not_only_the_ones_it_returned(): void
    {
        // ⛔ DL-302's BOARD AXIS IS A DEFENCE-IN-DEPTH REPORT, AND THE CAP MUST NOT NARROW
        // ITS POPULATION (canon #3). The foreign row sits at the LOWEST id, so it is
        // exactly what the cut hides: reading the axis over the RETURNED rows would assert
        // board 10 as fact over a window whose hidden rows disagree, and would silence the
        // multi-board warning for every row past the cut. Before the cap existed this
        // board state answered null/false, and it still must.
        $this->fakeLaneOf(60, [1 => ['board_id' => 999]]);
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $m): bool => str_contains($m, 'spread across more than one board'));
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        Log::shouldReceive('error', 'info', 'debug', 'notice')->zeroOrMoreTimes();

        $result = $this->callTool(['tool' => 'board_my_cards'])->assertStatus(200)->json('result');

        $this->assertNull($result['board_id'], 'a foreign row the CUT hid still unobserves the window');
        $this->assertFalse($result['board_observed']);
        // The presence witness: the call really answered a window (60 rows read, 52 given).
        $this->assertSame(60, $result['cards_window']['total']);
        $this->assertSame(BoardMyCardsTool::DEFAULT_MAX_CARDS, $result['cards_window']['returned']);
    }

    public function test_my_cards_reads_the_coord_board_axis_over_every_coord_row_it_read(): void
    {
        // The same axis, the same cap, the other block — the two readings sit in different
        // literals and a change can narrow one alone.
        $this->writeAgent('me', $this->token, [
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ], "  coord_board_id: 12\n  address_tags:\n    - repo:me\n");
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/boards/12/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 70, 'name' => 'Inbox', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => function ($request) {
                $url = urldecode($request->url());
                $coord = str_contains($url, 'tags:"repo:me"');
                $rows = [];
                for ($id = 1; $id <= ($coord ? 10 : 2); $id++) {
                    $rows[] = ['id' => $id, 'name' => "card {$id}", 'workflow_stage_id' => $coord ? 70 : 50,
                        'swimlane_id' => 4, 'tags' => $coord ? ['repo:me'] : [], 'payload' => [],
                        'updated_at' => '2026-07-20', 'board_id' => $coord ? ($id === 1 ? 999 : 12) : 10];
                }

                return Http::response(['data' => $rows, 'links' => ['next' => null]]);
            },
        ]);

        $result = $this->callTool(['tool' => 'board_my_cards', 'args' => ['limit' => 4]])
            ->assertStatus(200)->json('result');

        $this->assertCount(4, $result['coord_cards']);
        $this->assertNull($result['coord_board_id'], 'a foreign coord row the CUT hid still unobserves the coord window');
        $this->assertFalse($result['coord_board_observed']);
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
     * ⛔ THE TWO DOORS MUST AGREE, and the HTTP door is the one that constrains the design:
     * Laravel's global `TrimStrings` + `ConvertEmptyStringsToNull` rewrite the argument
     * BEFORE this tool sees it, so every shape below arrives as a present-and-NULL `stage`
     * there and as its literal self on the ssh door. Folding present-null into "absent" is
     * what made the HTTP door silently drop the filter and hand back the whole capped lane
     * — MORE data than the caller asked for — while the ssh door refused the identical
     * input. A present `stage` that names no column is a refusal on both.
     *
     * The ssh half of this pair lives in `ToolsCallCommandTest`; neither door's test can
     * stand for the other, because the divergence IS the middleware only one of them has.
     */
    #[DataProvider('emptyStageArguments')]
    public function test_my_cards_refuses_an_empty_stage_on_the_http_door(mixed $value): void
    {
        $this->fakeLaneOf(3);

        $this->callTool(['tool' => 'board_my_cards', 'args' => ['stage' => $value]])
            ->assertStatus(422);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'tasks/search.json'));
    }

    public function test_my_cards_resolves_a_stage_name_carrying_invisible_padding_on_the_http_door(): void
    {
        // The other side of the same rule: the doors must agree that a name is the name
        // once its invisible padding is gone. `TrimStrings` strips a non-breaking space at
        // the HTTP door and PHP's ASCII `trim()` does not, so the tool has to normalise
        // with the SAME primitive the framework used or the two doors disagree here too.
        $this->fakeLaneOf(6, [3 => ['workflow_stage_id' => 51]]);

        $result = $this->callTool(['tool' => 'board_my_cards', 'args' => ['stage' => "In Review\u{00A0}"]])
            ->assertStatus(200)->json('result');

        $this->assertSame(51, $result['cards_window']['stage_filter']);
    }

    public function test_my_cards_caps_the_shared_lane_on_its_own_window(): void
    {
        $this->writeAgent('me', $this->token, [
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ], "  shared_swimlane_id: 9\n");
        $lanes = [];
        foreach ([9 => 200, 4 => 2] as $lane => $count) {
            $sim = new KanbanSearchSim([]);
            for ($id = 1; $id <= $count; $id++) {
                $sim->put(['id' => $id, 'name' => "card {$id}", 'workflow_stage_id' => 50,
                    'swimlane_id' => $lane, 'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20', 'board_id' => 10]);
            }
            $lanes[$lane] = $sim->responder();
        }
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => function ($request) use ($lanes) {
                return $lanes[str_contains(urldecode($request->url()), 'swimlane_id=9') ? 9 : 4]($request);
            },
        ]);

        $result = $this->callTool(['tool' => 'board_my_cards', 'args' => ['limit' => 5]])
            ->assertStatus(200)->json('result');

        // Each list is cut on its OWN population; the own lane fits and the shared one does not.
        $this->assertFalse($result['cards_window']['truncated']);
        $this->assertSame(2, $result['cards_window']['total']);
        $this->assertTrue($result['shared_swimlane']['cards_window']['truncated']);
        $this->assertSame(200, $result['shared_swimlane']['cards_window']['total']);
        $this->assertCount(5, $result['shared_swimlane']['cards_by_stage']['Backlog']);
    }

    public function test_my_cards_caps_the_coord_cards_on_their_own_window_and_the_stage_filter_never_reaches_them(): void
    {
        // ⛔ A stage id is only meaningful on the board it belongs to. Applying the
        // product board's id to the coord board would filter one list against another
        // board's column numbering and answer an empty coord window that reads exactly
        // like "nothing is addressed to you".
        $this->writeAgent('me', $this->token, [
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ], "  coord_board_id: 12\n  address_tags:\n    - repo:me\n");
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/boards/12/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 70, 'name' => 'Inbox', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => function ($request) {
                $url = urldecode($request->url());
                $coord = str_contains($url, 'tags:"repo:me"');
                $rows = [];
                for ($id = 1; $id <= ($coord ? 10 : 2); $id++) {
                    $rows[] = ['id' => $id, 'name' => "card {$id}", 'workflow_stage_id' => $coord ? 70 : 50,
                        'swimlane_id' => 4, 'tags' => $coord ? ['repo:me'] : [], 'payload' => [],
                        'updated_at' => '2026-07-20', 'board_id' => $coord ? 12 : 10];
                }

                return Http::response(['data' => $rows, 'links' => ['next' => null]]);
            },
        ]);

        $result = $this->callTool(['tool' => 'board_my_cards', 'args' => ['stage' => 50, 'limit' => 4]])
            ->assertStatus(200)->json('result');

        // The product-board stage filter narrowed the own lane...
        $this->assertSame(50, $result['cards_window']['stage_filter']);
        // ...and the coord cards are untouched by it, capped on their own count only.
        $this->assertCount(4, $result['coord_cards']);
        $this->assertSame(
            ['total' => 10, 'returned' => 4, 'limit' => 4, 'truncated' => true, 'remedy' => $result['coord_cards_window']['remedy'] ?? null],
            $result['coord_cards_window']
        );
        // card#10150 — its remedy is `limit` alone. `stage` is the one argument this call already
        // sent and it did not reach these cards, so a remedy naming it would send the caller back
        // to an argument that leaves this window exactly as cut.
        $this->assertStringContainsString('`limit`', $result['coord_cards_window']['remedy'] ?? '');
        $this->assertStringNotContainsString('narrow with `stage`', $result['coord_cards_window']['remedy'] ?? '');
    }

    // ─── board_correct_card: ownership scoping + the refusal table (card#8378) ─

    /**
     * The whole wire surface of a `board_correct_card` call: the board-scoped
     * ownership lookup (live and archived are the two sides of kanban's archive
     * SWITCH — DL-296 — and are told apart by the `archived=1` parameter), and the
     * PATCH.
     *
     * $patchStatus is what the BOARD answers the write with, so a test can stage a
     * 401/403/404/422 without touching the read; $patchBody is that answer's BODY, which
     * the 422 arm needs so a test can assert the seat never sees it.
     *
     * @param  list<array<string, mixed>>  $live
     * @param  list<array<string, mixed>>  $archived
     */
    private function correctFake(array $live, array $archived = [], int $patchStatus = 200, ?int $lookupStatus = null, string $patchBody = 'nope'): \Closure
    {
        return function ($request) use ($live, $archived, $patchStatus, $lookupStatus, $patchBody) {
            $url = urldecode($request->url());
            if (str_contains($url, '/tasks/search.json')) {
                if ($lookupStatus !== null) {
                    return Http::response('nope', $lookupStatus);
                }

                return Http::response(['data' => str_contains($url, 'archived=1') ? $archived : $live]);
            }

            if ($patchStatus !== 200) {
                return Http::response($patchBody, $patchStatus);
            }

            return Http::response(['data' => ['id' => 42]]);
        };
    }

    /**
     * A row for card 42 on this agent's board, minted by this agent unless
     * $overrides says otherwise.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function ownCardRow(array $overrides = []): array
    {
        return array_merge([
            'id' => 42, 'board_id' => 10, 'swimlane_id' => 4, 'name' => 'wrong title',
            'tags' => ['created-by:me', 'priority:high'],
        ], $overrides);
    }

    /** @return array<string, mixed>|null the decoded body of the PATCH, or null if none was sent */
    private function sentPatchBody(): ?array
    {
        $body = null;
        Http::recorded(function ($request) use (&$body) {
            if ($request->method() === 'PATCH') {
                $decoded = json_decode((string) $request->body(), true);
                $body = is_array($decoded) ? $decoded : null;
            }

            return false;
        });

        return $body;
    }

    public function test_correct_writes_the_named_fields_on_a_card_this_agent_filed(): void
    {
        Http::fake($this->correctFake(live: [$this->ownCardRow()]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => [
            'card_id' => 42, 'name' => 'corrected title', 'description' => PlainCardText::DESCRIPTION,
        ]]);

        $res->assertStatus(200)
            ->assertJsonPath('result.corrected', true)
            ->assertJsonPath('result.card_id', 42)
            ->assertJsonPath('result.board_id', 10)
            ->assertJsonPath('result.fields', ['name', 'description']);
        // The ownership lookup is BOARD-SCOPED and rides inside `q=` (card#8375/DL-323):
        // the id is caller-supplied against a GLOBAL id space, so it is established on
        // this agent's board before anything reads or writes the card.
        Http::assertSent(function ($r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);

            return $r->method() === 'GET' && str_contains($r->url(), '/tasks/search.json')
                && ($query['q'] ?? null) === 'board_id=10 id=42';
        });
        // `getCard()` is never called — the unscoped `GET /tasks/{id}.json` is exactly
        // what DL-323 records as the defect for an author-supplied id.
        Http::assertNotSent(fn ($r) => $r->method() === 'GET' && ! str_contains($r->url(), 'search.json'));
        $this->assertSame(['name' => 'corrected title', 'description' => PlainCardText::DESCRIPTION], $this->sentPatchBody());
        // The live side answered, so the archived probe never runs on a successful call.
        Http::assertNotSent(fn ($r) => str_contains(urldecode($r->url()), 'archived=1'));
    }

    public function test_correct_preserves_every_bridge_stamped_tag_when_the_caller_replaces_the_tag_list(): void
    {
        // kanban replaces `tags` WHOLESALE, so a tag not re-sent is a tag deleted. The
        // caller may not supply any of these four, so it could not restore them either:
        // dropping `created-by:` would lock the seat out of its own card, dropping
        // `idem:` re-opens duplicate minting under that key, and dropping
        // `triaged`/`type:` undoes the triage pass.
        Http::fake($this->correctFake(live: [$this->ownCardRow([
            'tags' => ['created-by:me', 'idem:me:k1', 'type:feature', 'triaged', 'stale-caller-tag'],
        ])]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => [
            'card_id' => 42, 'tags' => ['fresh-caller-tag'],
        ]]);

        $res->assertStatus(200)->assertJsonPath('result.fields', ['tags']);
        $this->assertSame(
            ['tags' => ['fresh-caller-tag', 'created-by:me', 'idem:me:k1', 'type:feature', 'triaged']],
            $this->sentPatchBody(),
            'the caller list replaces only the caller-owned half; every reserved tag is re-sent'
        );
        // The caller's own stale tag IS dropped — that is what a correction is for, and
        // it is the control that makes the preservation above mean something.
        $this->assertNotContains('stale-caller-tag', $res->json('result.tags_written'));
    }

    public function test_correct_refuses_a_card_another_agent_filed_and_writes_nothing(): void
    {
        // ⭐ The acceptance criterion on card#8378: the refusal must be SEEN to fire.
        // Same board, same lane — only the mint stamp differs.
        Http::fake($this->correctFake(live: [$this->ownCardRow(['tags' => ['created-by:someoneelse']])]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'hijacked']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('not one of yours', (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    public function test_correct_refuses_a_card_carrying_no_mint_stamp_at_all(): void
    {
        // A card the seat did not file — minted by the PM, by kbcard, by the reconcile.
        Http::fake($this->correctFake(live: [$this->ownCardRow(['tags' => ['triaged']])]));

        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']])
            ->assertStatus(422);
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    public function test_correct_refuses_a_stamp_that_differs_only_in_case(): void
    {
        // Agent names are filesystem-cased config names, so `me` and `ME` can be two
        // seats; the compare is case-SENSITIVE deliberately. Nothing is lost by being
        // narrower than the writer — the bridge stamps the exact agent name.
        Http::fake($this->correctFake(live: [$this->ownCardRow(['tags' => ['created-by:ME']])]));

        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']])
            ->assertStatus(422);
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    public function test_correct_refuses_a_card_that_is_not_on_this_agents_board(): void
    {
        // The board-scoped lookup answers nothing, and neither does the archive side.
        Http::fake($this->correctFake(live: [], archived: []));

        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']])
            ->assertStatus(422);
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
        // Both sides of the archive switch were asked before the refusal — a live-only
        // check would report a retired card of the seat's own as "not yours".
        Http::assertSent(fn ($r) => str_contains(urldecode($r->url()), 'archived=1'));
    }

    public function test_correct_refuses_a_lookup_that_answers_a_different_card_as_a_broken_read(): void
    {
        // The endpoint drops a term it does not recognise and still answers 200, so the
        // verdict is read off the ROWS. A row that is not this card is a broken read,
        // explicitly NOT a verdict about ownership (DL-323 Decision 2).
        Http::fake($this->correctFake(live: [$this->ownCardRow(['id' => 99])]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('BROKEN READ', (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    public function test_correct_refuses_a_row_whose_own_board_is_not_this_agents(): void
    {
        // Same id, foreign board: the row does not establish the card, so it is never
        // reached as "owned" even though it carries this agent's stamp.
        Http::fake($this->correctFake(live: [$this->ownCardRow(['board_id' => 999])]));

        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']])
            ->assertStatus(422);
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    public function test_correct_refuses_an_owned_archived_card_by_naming_the_retire(): void
    {
        // Telling a seat that a card it demonstrably filed is "not one of yours" is a
        // false statement made by a guard; the stamp proves the card is the caller's, so
        // naming the retire discloses nothing.
        Http::fake($this->correctFake(live: [], archived: [$this->ownCardRow()]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('ARCHIVED', (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    public function test_correct_does_not_disclose_an_archived_card_another_agent_filed(): void
    {
        // The archived arm names the retire only for a card the caller OWNS.
        Http::fake($this->correctFake(live: [], archived: [$this->ownCardRow(['tags' => ['created-by:someoneelse']])]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);

        $res->assertStatus(422);
        $this->assertStringNotContainsString('ARCHIVED', (string) $res->json('error'));
    }

    /**
     * ⛔ THE KEYS ARE DERIVED FROM `BoardCorrectCardTool::FIELD_OWNERS`, NOT MIRRORED — and the
     * mirror had already failed silently: card#9170 added `assignee` to the constant and not
     * to this list, so the refusal it shipped was UNTESTED while a green provider read as
     * coverage of the whole set. A restated set does not red when the set moves; a derived one
     * cannot miss a member.
     *
     * ⚠ THE VALUES ARE NOT DERIVABLE and stay hand-written, which is fine BECAUSE THEY ARE NOT
     * THE POPULATION: the refusal is by KEY and fires before any value is read, so a key with
     * no entry here is exercised with the default rather than skipped. Realistic types are
     * kept for the keys that have one so the case reads like a call a seat would actually make.
     *
     * @return array<string, array{string, mixed}>
     */
    public static function bridgeOwnedFieldCases(): array
    {
        /** @var array<string, string> $owners */
        $owners = (new \ReflectionClassConstant(BoardCorrectCardTool::class, 'FIELD_OWNERS'))->getValue();

        $values = [
            'workflow_stage_id' => 51, 'column' => 'shipped', 'stage' => 'in_review', 'move' => 'done',
            'swimlane_id' => 9, 'board_id' => 999, 'payload' => ['origin' => 'x'],
            'dl_number' => 'DL-1', 'pr_number' => 12, 'pr_url' => 'https://example.test/1',
            'issue_number' => 3, 'issue_url' => 'https://example.test/i/3', 'version' => 'v1.0.0',
            'origin' => 'consumer-driven', 'external_id' => '12345', 'external_link' => 'https://example.test',
            'type' => 'feature', 'card_type_id' => 3, 'triaged' => true, 'block_reason' => 'blocked',
            'archived' => true, 'archived_at' => '2026-09-01', '_action' => 'archive',
            'priority' => 5, 'due_date' => '2026-09-30', 'assigned_user_id' => 3, 'assignee' => 3,
        ];

        $cases = [];
        foreach (array_keys($owners) as $field) {
            $cases[$field] = [$field, $values[$field] ?? 'a value this tool does not own'];
        }

        return $cases;
    }

    #[DataProvider('bridgeOwnedFieldCases')]
    public function test_correct_refuses_a_bridge_owned_field_by_name_and_reads_nothing(string $key, mixed $value): void
    {
        // Refused BY NAME with its owner, and refused BEFORE any request: a silently
        // ignored argument would leave the seat believing it corrected something it did
        // not, which is the "never silently no-op" this card was filed on.
        Http::fake($this->correctFake(live: [$this->ownCardRow()]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => [
            'card_id' => 42, 'name' => 'fine', $key => $value,
        ]]);

        $res->assertStatus(422);
        $this->assertStringContainsString("`{$key}` is not correctable here", (string) $res->json('error'));
        Http::assertNothingSent();
    }

    public function test_correct_refuses_a_bridge_owned_field_whatever_its_case(): void
    {
        Http::fake($this->correctFake(live: [$this->ownCardRow()]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'Column' => 'shipped']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('not correctable here', (string) $res->json('error'));
        Http::assertNothingSent();
    }

    public function test_correct_refuses_an_unknown_argument(): void
    {
        Http::fake($this->correctFake(live: [$this->ownCardRow()]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'nam' => 'typo']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('unknown argument `nam`', (string) $res->json('error'));
        Http::assertNothingSent();
    }

    public function test_correct_refuses_a_call_that_names_no_field_to_correct(): void
    {
        Http::fake($this->correctFake(live: [$this->ownCardRow()]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('nothing to correct', (string) $res->json('error'));
        Http::assertNothingSent();
    }

    /**
     * @return list<array{mixed}>
     */
    public static function badCardIdCases(): array
    {
        // ⚠ 42.0 is deliberately ABSENT: `json_encode(42.0)` emits `42`, so a float
        // card id cannot be expressed through this harness's body builder and a case
        // for it would assert the encoder, not the guard. 42.5 exercises the same
        // is_int arm and survives the round-trip.
        return [[null], ['42'], [42.5], [0], [-1], [true], [['42']]];
    }

    #[DataProvider('badCardIdCases')]
    public function test_correct_refuses_a_card_id_that_is_not_a_positive_integer(mixed $cardId): void
    {
        // A coerced id names a DIFFERENT card, and this id selects the row a write lands
        // on — so a decorated string or a float is refused, never cast.
        Http::fake($this->correctFake(live: [$this->ownCardRow()]));

        $args = ['name' => 'x'];
        if ($cardId !== null) {
            $args['card_id'] = $cardId;
        }
        $this->callTool(['tool' => 'board_correct_card', 'args' => $args])->assertStatus(422);
        Http::assertNothingSent();
    }

    /**
     * @return list<array{string}>
     */
    public static function correctReservedTagCases(): array
    {
        return [['created-by:someoneelse'], ['idem:me:forged'], ['id:123'], ['type:brief'], ['triaged'], ['IDEM:me:forged'], ['Triaged'], ['bad_tag'], ['ünïcode']];
    }

    #[DataProvider('correctReservedTagCases')]
    public function test_correct_refuses_a_reserved_or_out_of_charset_caller_tag(string $tag): void
    {
        // The SAME policy the create tool enforces, through the shared owner: a
        // correction authority wider than the create authority would be the laundering
        // route around the create guard (mint clean, then "correct" the reserved tag in).
        Http::fake($this->correctFake(live: [$this->ownCardRow()]));

        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'tags' => [$tag]]])
            ->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_correct_clears_a_description_that_is_present_and_empty(): void
    {
        // ONE rule: a PRESENT key is a correction, an ABSENT one leaves the field
        // alone. `""` and `null` are one value here because Laravel's global
        // ConvertEmptyStringsToNull rewrites `""` to null before the controller reads
        // `args` on the HTTP door, while the ssh door preserves it — so treating them
        // as one value is what keeps the contract identical on both transports.
        Http::fake($this->correctFake(live: [$this->ownCardRow()]));

        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'description' => '']])
            ->assertStatus(200)->assertJsonPath('result.fields', ['description']);
        $this->assertSame(['description' => ''], $this->sentPatchBody());

        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'description' => null]])
            ->assertStatus(200);
        $this->assertSame(['description' => ''], $this->sentPatchBody());
    }

    public function test_correct_treats_an_empty_tag_list_as_drop_my_tags_not_as_an_omission(): void
    {
        // The other half of the same rule, on the field where it bites: `tags: []` is a
        // real instruction, and it must not collapse into "leave the tags alone" — the
        // write replaces the list wholesale, so the two answers differ by every
        // caller-owned tag on the card. The bridge-stamped tags still survive.
        Http::fake($this->correctFake(live: [$this->ownCardRow([
            'tags' => ['created-by:me', 'stale-caller-tag'],
        ])]));

        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'tags' => []]])
            ->assertStatus(200)->assertJsonPath('result.tags_written', ['created-by:me']);
        $this->assertSame(['tags' => ['created-by:me']], $this->sentPatchBody());
    }

    public function test_correct_refuses_a_name_that_is_present_and_empty_rather_than_clearing_it(): void
    {
        // A card cannot be left without a name, so `name` has no clear form — and the
        // HTTP door's ConvertEmptyStringsToNull makes `""` arrive as null, which must
        // reach the same refusal rather than a null write.
        Http::fake($this->correctFake(live: [$this->ownCardRow()]));

        foreach (['', null] as $empty) {
            $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => $empty]])
                ->assertStatus(422);
        }
        Http::assertNothingSent();
    }

    public function test_correct_maps_a_403_on_the_ownership_lookup_to_a_named_install_fault(): void
    {
        // A 403 here is nothing the seat passed, and not retryable — reporting it as the
        // dispatcher's 502 would invite the retry loop DL-020 warns about.
        //
        // ⛔ AND THE CAUSE IT NAMES HAS TO BE ONE THAT CAN PRODUCE A 403. The message
        // said "the writeback token's membership of your board", which kanban's search
        // never answers 403 for: it FLOORS a caller to its member boards and returns 200
        // with zero rows. What does 403 on this route is the per-token ability gate
        // (kanban DL-055 — a GET needs `read`), so that is what the operator is sent to
        // audit; the membership cause belongs on the not-found refusal, where it is.
        Http::fake($this->correctFake(live: [], lookupStatus: 403));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringContainsString('INSTALL fault', $error);
        $this->assertStringContainsString('abilities', $error);
        $this->assertStringContainsString('board membership does NOT produce a 403', $error);
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    public function test_correct_leaves_a_5xx_on_the_lookup_as_a_retryable_upstream_error(): void
    {
        // THE CONTROL for the two mappings above: the 403/404 arms are a NARROWING, not
        // a blanket that swallows every upstream failure into a permanent refusal. A
        // 5xx may clear, so it stays the dispatcher's retryable 502.
        Http::fake($this->correctFake(live: [], lookupStatus: 503));

        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']])
            ->assertStatus(502);
    }

    public function test_correct_maps_a_403_on_the_write_to_a_named_refusal(): void
    {
        // ⛔ THE MESSAGE HAS TO SEND THE OPERATOR TO EVERY GATE THAT CAN ANSWER 403 ON
        // `PATCH /api/v3/tasks/{id}.json`, or it sends them to audit part of the cause: the
        // Sanctum per-token ABILITY gate (`EnforceTokenAbilities` — a PATCH needs `write`),
        // the board ROLE permission (`task.update`, because a PATCH carrying anything but
        // `workflow_stage_id` alone authorizes `update`, kanban DL-204), and kanban's board
        // WRITE GATE. `task.update` is NEW for this door — the other two board tools need
        // only `board.view` / `task.create` — so an install granting exactly those 403s
        // here with a token whose abilities are perfectly fine.
        Http::fake($this->correctFake(live: [$this->ownCardRow()], patchStatus: 403));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('403', (string) $res->json('error'));
        $this->assertStringContainsString('Nothing was written', (string) $res->json('error'));
        $this->assertStringContainsString('`write`', (string) $res->json('error'));
        $this->assertStringContainsString('`task.update`', (string) $res->json('error'));
    }

    /**
     * ⭐ THE GATE ENUMERATION IS THE PRIMITIVE'S, AND THIS IS WHAT PINS IT ON BOTH WRITES
     * (card#8486 R1). Written out longhand per tool it was copied onto `board_create_card`
     * missing kanban's board WRITE GATE — `BoardWriteGate::check` denies every write to an
     * ARCHIVED or trashed board with a 403 whatever the token and the role allow (kanban
     * DL-062; `TasksController::store`/`update` declare it as
     * `@response 403 scenario="board is archived (write-gate denial …)"`). An operator whose
     * board was archived audits abilities and role, finds both correct, and never learns —
     * while the fix is one click. Asserting it on ONE tool would have stayed green through
     * exactly the divergence that produced the defect, so both writes are named here.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function writeRefusingTools(): array
    {
        return [
            'board_create_card' => [['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION]]],
            'board_correct_card' => [['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $call
     */
    #[DataProvider('writeRefusingTools')]
    public function test_a_write_403_names_kanbans_board_write_gate_on_every_tool(array $call): void
    {
        Http::fake($call['tool'] === 'board_correct_card'
            ? $this->correctFake(live: [$this->ownCardRow()], patchStatus: 403)
            : ['*/tasks.json' => Http::response('nope', 403)]);

        $res = $this->callTool($call);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringContainsString('archived or trashed board refuses every write', $error);
        $this->assertStringContainsString('`write`', $error);
        $this->assertStringContainsString('A 403 cannot say which of the three refused', $error);
    }

    /**
     * @return array<string, array{array<string, mixed>, int}>
     */
    public static function writeFailuresThatAreNotRefusals(): array
    {
        $cases = [];
        foreach (self::writeRefusingTools() as $tool => [$call]) {
            foreach (self::nonPermanentWriteStatuses() as $name => [$status]) {
                $cases["{$tool} {$name}"] = [$call, $status];
            }
        }

        return $cases;
    }

    /**
     * The seat gets the retryable 502, so the log must not call the same answer a refusal: it
     * carries the dispatcher's upstream-error line with the status instead.
     *
     * @param  array<string, mixed>  $call
     */
    #[DataProvider('writeFailuresThatAreNotRefusals')]
    public function test_a_transient_board_status_on_a_create_or_a_correction_is_not_logged_as_a_refusal(array $call, int $status): void
    {
        Log::spy();
        Http::fake($call['tool'] === 'board_correct_card'
            ? $this->correctFake(live: [$this->ownCardRow()], patchStatus: $status)
            : ['*/tasks.json' => Http::response('nope', $status)]);

        $this->callTool($call)->assertStatus(502);

        Log::shouldNotHaveReceived('warning', [\Mockery::pattern('/refused/'), \Mockery::any()]);
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []) => $message === 'agent-tools: upstream kanban error'
                && ($context['status'] ?? null) === $status)
            ->once();
    }

    /**
     * The control for the test above: a write the board did refuse is still logged as one.
     *
     * @param  array<string, mixed>  $call
     */
    #[DataProvider('writeRefusingTools')]
    public function test_a_permanent_board_status_on_a_create_or_a_correction_is_logged_as_a_refusal(array $call): void
    {
        Log::spy();
        Http::fake($call['tool'] === 'board_correct_card'
            ? $this->correctFake(live: [$this->ownCardRow()], patchStatus: 403)
            : ['*/tasks.json' => Http::response('nope', 403)]);

        $this->callTool($call)->assertStatus(422);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []) => str_starts_with($message, "{$call['tool']}: the board refused the ")
                && ($context['status'] ?? null) === 403)
            ->once();
    }

    public function test_correct_maps_a_404_on_the_write_to_a_named_refusal(): void
    {
        // The card stopped existing between the ownership check and the write.
        Http::fake($this->correctFake(live: [$this->ownCardRow()], patchStatus: 404));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('no longer exists', (string) $res->json('error'));
    }

    public function test_correct_leaves_a_5xx_on_the_write_as_a_retryable_upstream_error(): void
    {
        Http::fake($this->correctFake(live: [$this->ownCardRow()], patchStatus: 500));

        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']])
            ->assertStatus(502);
    }

    // ─── board_correct_card: what a wholesale replace must NOT delete (card#8378 R1) ─

    /** Write a `writeback.json` into the config dir this test's bridge reads. */
    public function writeWriteback(string $json): void
    {
        File::put($this->dir.'/writeback.json', $json);
    }

    /**
     * ⭐ THE PIN IS NOT A TAG THE CALLER MAY NOT SUPPLY — IT IS A TAG THE CALLER MAY NOT
     * DROP, AND THE TWO SETS ARE DIFFERENT. `no-automove` is `PinGuard`'s all-outcome
     * writeback hold: a human pins a card with it and the event path, the reconciler and
     * the release sweep all refuse to move it. A caller MAY supply it (pinning your own
     * card is legitimate), so it is deliberately absent from the reserved vocabulary —
     * which is exactly why a preserve set derived from that vocabulary dropped it, and a
     * `tags` correction un-pinned a card the human pinned. The next `merged` event then
     * makes the terminal move card#8289 exists to prevent.
     *
     * The control is in the same call: the caller's OWN stale tag is still dropped, so
     * the assertion cannot pass by preserving everything.
     */
    public function test_correct_preserves_the_writeback_pin_a_caller_may_supply_but_may_not_drop(): void
    {
        Http::fake($this->correctFake(live: [$this->ownCardRow([
            'tags' => ['created-by:me', 'no-automove', 'stale-caller-tag'],
        ])]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => [
            'card_id' => 42, 'tags' => ['fresh-caller-tag'],
        ]]);

        $res->assertStatus(200);
        $this->assertSame(
            ['tags' => ['fresh-caller-tag', 'created-by:me', 'no-automove']],
            $this->sentPatchBody(),
            'the human pin survives a wholesale tag replace; the caller-owned tag does not'
        );
    }

    /**
     * The OPERATOR-DECLARED half of the same set (DL-194 `hold_marker_tags`), and the
     * board filter that makes it a per-install answer rather than a global one.
     *
     * ⭐ THE SECOND MAPPING IS THE CONTROL, and it is what makes this a measurement: a
     * hold tag declared for a DIFFERENT board is not this board's convention, so an
     * implementation that unioned every mapping's tags would re-send `other-hold` and
     * red here. The seat knows only `board_tools.board_id`, so the board-keyed read
     * (`WritebackConfig::holdMarkerTagsForBoard`) is the whole reachability answer.
     */
    public function test_correct_preserves_the_hold_tags_this_install_declares_for_this_board_only(): void
    {
        $this->writeWriteback((string) json_encode(['mappings' => [
            'o/mine' => ['board_id' => 10, 'stages' => ['merged' => 52], 'hold_marker_tags' => ['gate']],
            'o/other' => ['board_id' => 999, 'stages' => ['merged' => 52], 'hold_marker_tags' => ['other-hold']],
        ]]));
        Http::fake($this->correctFake(live: [$this->ownCardRow([
            'tags' => ['created-by:me', 'gate', 'other-hold'],
        ])]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => [
            'card_id' => 42, 'tags' => ['fresh-caller-tag'],
        ]]);

        $res->assertStatus(200);
        $this->assertSame(
            ['tags' => ['fresh-caller-tag', 'created-by:me', 'gate']],
            $this->sentPatchBody(),
            'this board\'s declared hold survives; another board\'s declared hold is not this board\'s convention'
        );
    }

    /**
     * card#9850 r3: a mapping that DECLARES this board in `boards` writes to cards here, so its
     * hold convention is this board's too. `o/coord` is mapped to board 999 and declares board
     * 10; its `coord-hold` must survive the wholesale replace exactly as `o/mine`'s `gate` does.
     * `o/other` is the control — it neither maps nor declares board 10.
     */
    public function test_correct_preserves_the_hold_tags_of_a_mapping_that_declares_this_board_in_boards(): void
    {
        $this->writeWriteback((string) json_encode(['mappings' => [
            'o/mine' => ['board_id' => 10, 'stages' => ['merged' => 52], 'hold_marker_tags' => ['gate']],
            'o/coord' => ['board_id' => 999, 'stages' => ['merged' => 52], 'hold_marker_tags' => ['coord-hold'],
                'boards' => ['10' => ['merged' => 52]]],
            'o/other' => ['board_id' => 998, 'stages' => ['merged' => 52], 'hold_marker_tags' => ['other-hold']],
        ]]));
        Http::fake($this->correctFake(live: [$this->ownCardRow([
            'tags' => ['created-by:me', 'gate', 'coord-hold', 'other-hold'],
        ])]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => [
            'card_id' => 42, 'tags' => ['fresh-caller-tag'],
        ]]);

        $res->assertStatus(200);
        $this->assertSame(
            ['tags' => ['fresh-caller-tag', 'created-by:me', 'gate', 'coord-hold']],
            $this->sentPatchBody(),
            'a hold declared by a mapping that writes to this board through `boards` is this board\'s convention too'
        );
    }

    /**
     * ⛔ AN UNKNOWN HOLD VOCABULARY IS NOT AN EMPTY ONE. A `writeback.json` the bridge
     * cannot parse means it cannot say which tags this install treats as a hold — and a
     * wholesale replace under that uncertainty is precisely the silent deletion the
     * preservation exists to stop. So the TAGS leg refuses, names the file, and writes
     * nothing; it does not fall back to "no holds declared".
     */
    public function test_correct_refuses_a_tag_correction_when_the_hold_vocabulary_cannot_be_read(): void
    {
        $this->writeWriteback('{ this is not json');
        Http::fake($this->correctFake(live: [$this->ownCardRow()]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => [
            'card_id' => 42, 'tags' => ['fresh-caller-tag'],
        ]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('writeback.json', (string) $res->json('error'));
        $this->assertStringContainsString('INSTALL fault', (string) $res->json('error'));
        // Nothing was READ either: the vocabulary is resolved before the ownership
        // lookup, so a call that cannot establish it costs the board nothing.
        Http::assertNothingSent();
    }

    /**
     * THE CONTROL for the refusal above: it is scoped to the leg that needs the answer.
     * A `name` correction writes no tag list, so an unparseable `writeback.json` has
     * nothing to do with it — a blanket refusal would take a working tool offline over
     * a file it never reads.
     */
    public function test_a_name_correction_is_unaffected_by_an_unreadable_writeback_config(): void
    {
        $this->writeWriteback('{ this is not json');
        Http::fake($this->correctFake(live: [$this->ownCardRow()]));

        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'corrected']])
            ->assertStatus(200);
        $this->assertSame(['name' => 'corrected'], $this->sentPatchBody());
    }

    // ─── board_correct_card: a PINNED card refuses a `name` correction (card#8557) ─

    /**
     * ⭐ THE REFUSAL SEEN TO FIRE, and it is this door's half of the card#8557 ruling: a
     * pinned card is immune to a STAGE move and to a NAME write. This tool was the third
     * NAME producer and the one nobody had counted — its file carried no `PinGuard`
     * reference at all — so shipping the ruling against the two-producer roster it was
     * justified with would have left an operator a card that was frozen against the
     * bridge's own restamps and rename-able by any seat that filed it.
     *
     * ⭐ ITS CONTROL IS {@see test_correct_writes_the_named_fields_on_a_card_this_agent_filed}
     * — the same call, the same row, the same ownership stamp, no pin, PATCH sent.
     */
    public function test_a_name_correction_on_a_pinned_card_is_refused_by_name(): void
    {
        Http::fake($this->correctFake(live: [$this->ownCardRow(['block_reason' => 'parked pending a decision'])]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'renamed anyway']]);

        $res->assertStatus(422);
        // LOUD, and by NAME: a silent 200 would leave the seat believing it renamed a card
        // it did not — the same defect the foreign-argument refusal exists to prevent.
        $this->assertStringContainsString('is PINNED', (string) $res->json('error'));
        $this->assertStringContainsString('NOTHING WAS WRITTEN', (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    /**
     * The pin's OTHER spelling. `PinGuard`'s predicate is a disjunction, and the tag is the
     * one a caller may itself supply — so a seat can pin its own card and then be refused
     * the rename, which is the intended reading of a hold rather than an accident.
     */
    public function test_a_name_correction_is_refused_on_a_no_automove_tag_too(): void
    {
        Http::fake($this->correctFake(live: [$this->ownCardRow(['tags' => ['created-by:me', 'no-automove']])]));

        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'renamed anyway']])
            ->assertStatus(422);
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    /**
     * ⭐ THE OTHER HALF OF THE RULING, ON THE SAME PINNED ROW — and it is the half that says
     * the pin was NARROWED rather than turned into a blanket field freeze. Freezing every
     * field would stop the correlation stamps automation legitimately writes, which record
     * what happened TO a card without restating what the card IS; `description` is the same
     * kind of write from the seat's side. Without this leg the change would be
     * indistinguishable from a freeze nobody ruled.
     */
    public function test_a_pinned_card_still_takes_a_description_correction(): void
    {
        Http::fake($this->correctFake(live: [$this->ownCardRow(['block_reason' => 'parked pending a decision'])]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => [
            'card_id' => 42, 'description' => PlainCardText::DESCRIPTION,
        ]]);

        $res->assertStatus(200)->assertJsonPath('result.fields', ['description']);
        $this->assertSame(['description' => PlainCardText::DESCRIPTION], $this->sentPatchBody());
    }

    /**
     * ⚠ A `name` SENT ALONGSIDE AN ALLOWED FIELD WRITES NEITHER, and the refusal says so.
     * The correction is ONE `PATCH` and there is no half-applied form of it, so a tool that
     * dropped the name and wrote the description would answer 200 for a change it did not
     * make — the same silent-partial the foreign-argument refusal exists to prevent.
     */
    public function test_a_correction_carrying_a_name_beside_a_description_writes_neither(): void
    {
        Http::fake($this->correctFake(live: [$this->ownCardRow(['tags' => ['created-by:me', 'no-automove']])]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => [
            'card_id' => 42, 'name' => 'renamed anyway', 'description' => PlainCardText::DESCRIPTION,
        ]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('not the `description` or `tags`', (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    // ─── board_correct_card: the value bounds kanban's validator imposes (R1/C2) ─

    /**
     * Kanban validates `name => string|max:255`. Unbounded on this side, a 256-character
     * title reached the board, came back 422, and the dispatcher reported it as
     * `502 upstream board error` — a retryable answer to a request that can never
     * succeed, i.e. the seat retries forever with no diagnosis. It is refused HERE, by
     * name, before anything is read or written.
     */
    public function test_correct_refuses_a_name_longer_than_kanban_accepts(): void
    {
        Http::fake($this->correctFake(live: [$this->ownCardRow()]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => [
            'card_id' => 42, 'name' => str_repeat('x', 256),
        ]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('255', (string) $res->json('error'));
        Http::assertNothingSent();
        // The CONTROL: the boundary itself does not get THIS refusal, so it is a bound and not
        // a blanket. Since card#11987 a 255-character name is refused all the same — by T1 of the
        // plain-language rules, which is stricter than kanban's cap and runs after it — so the
        // control is which refusal answers, not a 200. ⚠ No second `Http::fake()` — a second
        // registration STACKS behind the first (the first matching stub wins).
        $atCap = (string) $this->callTool(['tool' => 'board_correct_card', 'args' => [
            'card_id' => 42, 'name' => str_repeat('x', 255),
        ]])->assertStatus(422)->json('error');
        $this->assertStringNotContainsString('kanban accepts at most', $atCap);
        $this->assertStringContainsString('T1 (at most 80 characters): the title is 255 characters', $atCap);
        Http::assertNothingSent();
    }

    /**
     * The same bound on the other field kanban caps: `tags.* => string|max:64`. It lives
     * in the SHARED `CallerTagPolicy`, so it holds on both tools that write a tag list —
     * a bound on one of them is the divergence the shared policy exists to prevent.
     */
    public function test_correct_refuses_a_tag_longer_than_kanban_accepts(): void
    {
        Http::fake($this->correctFake(live: [$this->ownCardRow()]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => [
            'card_id' => 42, 'tags' => [str_repeat('x', 65)],
        ]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('64', (string) $res->json('error'));
        Http::assertNothingSent();
    }

    // ─── card#10869, operator ruling B: the retired owner: tag is refused as input, kept on a card ─

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function ownerTagWriteTools(): array
    {
        return [
            'create' => ['board_create_card', 'title', 'owner:proj/someone'],
            'correct' => ['board_correct_card', 'card_id', 'owner:proj/someone'],
            'create, case-folded' => ['board_create_card', 'title', 'Owner:proj/someone'],
            'correct, case-folded' => ['board_correct_card', 'card_id', 'OWNER:proj/someone'],
        ];
    }

    #[DataProvider('ownerTagWriteTools')]
    public function test_a_caller_supplied_owner_tag_is_refused_by_name_and_nothing_is_sent(string $tool, string $key, string $tag): void
    {
        Http::fake(['*' => Http::response(['data' => ['id' => 1]], 201)]);
        $args = ['tags' => [$tag]] + ($key === 'title' ? ['title' => 'a card', 'description' => PlainCardText::DESCRIPTION] : ['card_id' => 42]);

        $res = $this->callTool(['tool' => $tool, 'args' => $args]);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringContainsString('retired seat owner tag', $error);
        $this->assertStringContainsString('board_take_card', $error);
        Http::assertNothingSent();
    }

    /**
     * A tag correction KEEPS a legacy owner tag already on the card — it may be the only record
     * of who holds a tag-only card, until `kbcard owner-migrate` turns it into an assignee. The
     * caller's own stale tag is still dropped and its new one written: the control that the
     * correction was not simply made to keep everything.
     */
    public function test_a_tag_correction_keeps_a_legacy_owner_tag_and_still_replaces_the_callers_tags(): void
    {
        Http::fake($this->correctFake(live: [$this->ownCardRow([
            'tags' => ['created-by:me', 'owner:proj/other-seat', 'stale-caller-tag'],
        ])]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => [
            'card_id' => 42, 'tags' => ['fresh-caller-tag'],
        ]]);

        $res->assertStatus(200);
        $this->assertSame(
            ['tags' => ['fresh-caller-tag', 'created-by:me', 'owner:proj/other-seat']],
            $this->sentPatchBody(),
        );
    }

    public function test_create_refuses_a_tag_longer_than_kanban_accepts(): void
    {
        // The create tool's half of the shared bound — and the same 502-instead-of-422
        // misreport it fixes there (a create with an over-long tag 422'd at the board).
        // The create endpoint is stubbed to SUCCEED, so an unbounded tool answers 200
        // here: the refusal is what this measures, not a stub-less fake.
        Http::fake(['*/tasks.json' => Http::response(['data' => ['id' => 1]], 201)]);

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => [
            'title' => 'a card', 'description' => PlainCardText::DESCRIPTION, 'tags' => [str_repeat('x', 65)],
        ]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('64', (string) $res->json('error'));
        Http::assertNothingSent();
    }

    /**
     * ⭐ THE BOUNDS ABOVE ARE A MIRROR OF RULES THAT LIVE IN KANBAN'S REPO, so they can go
     * stale — and this is what makes that survivable. A 422 the BOARD answers is
     * deterministic (its validator will refuse the same value forever), so it is a
     * refusal, not the retryable 502 the seat would loop on.
     *
     * ⭐ SINCE DL-384 THE BOARD'S OWN REASON IS RELAYED, and the bridge's text says only what
     * its own checks established. This body names NO field (`errors` is empty), so what is
     * relayed is the board's `message`, labelled as naming no field — and the bridge's
     * sentence must not tell the seat to shorten anything: its `name` check passed.
     */
    public function test_correct_relays_the_boards_message_on_a_422_naming_no_field_and_does_not_blame_the_mirrored_bounds(): void
    {
        Http::fake($this->correctFake(
            live: [$this->ownCardRow()],
            patchStatus: 422,
            patchBody: '{"message":"The name field must not be greater than 255 characters.","errors":{}}',
        ));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringStartsWith('board_correct_card: the board REJECTED the write to card 42 (422)', $error);
        $this->assertStringContainsString('The board named no field; its own message', $error);
        $this->assertStringContainsString('The name field must not be greater than 255 characters.', $error);
        $this->assertStringContainsString('checks passed before it sent', $error);
        $this->assertStringNotContainsString('Shorten', $error, 'the bridge\'s own name check passed, so no length may be blamed');
    }

    /**
     * A 401 is the rotated/revoked writeback token — kanban's v3 API is `auth:sanctum`,
     * so a token it no longer knows is refused at the door on every subsequent call.
     * Deterministic, and an INSTALL fault: retrying is the one thing that cannot help.
     */
    public function test_correct_maps_a_401_on_the_lookup_to_a_named_install_fault(): void
    {
        Http::fake($this->correctFake(live: [], lookupStatus: 401));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('revoked, rotated', (string) $res->json('error'));
        $this->assertStringContainsString('INSTALL fault', (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    public function test_correct_maps_a_401_on_the_write_to_a_named_install_fault(): void
    {
        Http::fake($this->correctFake(live: [$this->ownCardRow()], patchStatus: 401));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('did not accept', (string) $res->json('error'));
        $this->assertStringContainsString('INSTALL fault', (string) $res->json('error'));
    }

    /**
     * ⭐ DECISION 9'S NON-DISCLOSURE, ASSERTED AS THE PROPERTY IT IS: the two arms answer
     * the SAME BYTES. A seat must not be able to tell "this card is on your board but is
     * not yours" from "no such card here" — otherwise the refusal is a card-existence
     * oracle for every id on the board. A message improved on one arm and not the other
     * (the shape this reds against) breaks it silently.
     *
     * ⚠ And the shared text now carries the third cause: kanban's search FLOORS a caller
     * to boards it is a member of and answers 200-with-zero-rows for the rest, so an
     * unreadable board arrives here looking exactly like an empty one (DL-323's
     * `mapped_board_unreadable_to_this_token`). Without that sentence the seat is told a
     * card it really did file "is not one of yours".
     */
    public function test_the_not_yours_refusal_is_byte_identical_across_its_arms_and_names_the_unreadable_board(): void
    {
        // ⛔ ONE fake, switched by a captured flag. `Http::fake()` STACKS — a second
        // registration does not replace the first, and the first matching stub wins — so
        // staging the second arm with a second `Http::fake()` leaves BOTH calls answered
        // by the foreign-stamp fixture and the comparison below passes against anything.
        // (Measured: the mutant that gives one arm a different sentence stayed green.)
        $rows = [$this->ownCardRow(['tags' => ['created-by:someoneelse']])];
        Http::fake(function ($request) use (&$rows) {
            $url = urldecode($request->url());
            if (str_contains($url, '/tasks/search.json')) {
                return Http::response(['data' => str_contains($url, 'archived=1') ? [] : $rows]);
            }

            return Http::response(['data' => ['id' => 42]]);
        });

        $foreign = (string) $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']])->json('error');

        $rows = [];   // same fixture, other arm: no such card on this board
        $absent = (string) $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']])->json('error');

        $this->assertSame($foreign, $absent, 'a card-existence oracle: the two arms must answer identically');
        $this->assertStringContainsString('membership of board 10', $foreign);
    }

    // ─── board_correct_card: minted OR assigned, and WHICH one authorized it (card#9201 / card#9202, DL-376) ─

    /**
     * A card on this agent's board that this agent did NOT mint, assigned to $assignee.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function assignedCardRow(mixed $assignee, array $overrides = []): array
    {
        return $this->ownCardRow(array_merge(['tags' => ['triaged', 'priority:high'], 'assigned_user_id' => $assignee], $overrides));
    }

    /**
     * A one-fake harness for tests that drive the door more than once. `Http::fake()` STACKS
     * and the first matching stub wins, so a second registration would answer every later call
     * with the first fixture and a comparison between arms would pass against anything.
     *
     * @param  list<array<string, mixed>>  $live
     * @param  list<array<string, mixed>>  $archived
     */
    private function switchableCorrectFake(array &$live, array &$archived): void
    {
        Http::fake(function ($request) use (&$live, &$archived) {
            $url = urldecode($request->url());
            if (str_contains($url, '/tasks/search.json')) {
                return Http::response(['data' => str_contains($url, 'archived=1') ? $archived : $live]);
            }

            return Http::response(['data' => ['id' => 42]]);
        });
    }

    private function assertCorrectedLogRecords(string $relation): void
    {
        Log::shouldHaveReceived('info', [
            'board_correct_card: corrected',
            \Mockery::on(static fn (array $context): bool => ($context['authorized_by'] ?? null) === $relation),
        ]);
    }

    /**
     * ⭐ REGRESSION WITNESS FOR THE ARM THAT EXISTED: a card this seat minted is still
     * corrected when it is assigned to NOBODY, and the record says the stamp authorized it.
     */
    public function test_correct_still_authorizes_a_card_this_agent_minted_and_records_minted(): void
    {
        Log::spy();
        Http::fake($this->correctFake(live: [$this->ownCardRow(['assigned_user_id' => null])]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'corrected']]);

        $res->assertStatus(200)
            ->assertJsonPath('result.corrected', true)
            ->assertJsonPath('result.authorized_by', 'minted');
        $this->assertSame(['name' => 'corrected'], $this->sentPatchBody());
        $this->assertCorrectedLogRecords('minted');
    }

    /**
     * ⭐ THE NEW CAPABILITY (card#9202): a card assigned to THIS seat's kanban user, carrying no
     * `created-by:` stamp at all (card#9201's population), is corrected — and the record says
     * the ASSIGNMENT authorized it, so the audit can tell the owner's edit from a minter's.
     */
    public function test_correct_authorizes_a_card_assigned_to_this_seat_that_it_did_not_mint_and_records_assigned(): void
    {
        Log::spy();
        Http::fake($this->correctFake(live: [$this->assignedCardRow($this->myKanbanUserId())]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'corrected', 'description' => PlainCardText::DESCRIPTION]]);

        $res->assertStatus(200)
            ->assertJsonPath('result.corrected', true)
            ->assertJsonPath('result.authorized_by', 'assigned')
            ->assertJsonPath('result.fields', ['name', 'description']);
        $this->assertSame(['name' => 'corrected', 'description' => PlainCardText::DESCRIPTION], $this->sentPatchBody());
        $this->assertCorrectedLogRecords('assigned');
    }

    /**
     * ⛔ NEITHER RELATION ⇒ REFUSED, and in the SAME BYTES as a card that does not exist, so
     * the widened message is still no existence oracle (DL-323 / DL-326 Decision 9). The
     * message names BOTH relations that would have authorized the write.
     */
    public function test_correct_refuses_a_card_neither_minted_by_nor_assigned_to_this_seat_in_the_not_found_bytes(): void
    {
        $live = [$this->assignedCardRow(null)];
        $archived = [];
        $this->switchableCorrectFake($live, $archived);

        $neither = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);
        $neither->assertStatus(422);
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');

        $live = [];
        $absent = (string) $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']])->json('error');

        $error = (string) $neither->json('error');
        $this->assertSame($absent, $error, 'the unrelated-card arm and the no-such-card arm must answer identically');
        $this->assertStringContainsString('not one of yours', $error);
        $this->assertStringContainsString('`created-by:`', $error);
        $this->assertStringContainsString('ASSIGNED to you', $error);
    }

    public function test_correct_refuses_a_card_assigned_to_a_different_kanban_user(): void
    {
        $live = [$this->assignedCardRow($this->myKanbanUserId() + 1)];
        $archived = [];
        $this->switchableCorrectFake($live, $archived);

        $other = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'hijacked']]);
        $other->assertStatus(422);
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');

        $live = [];
        $absent = (string) $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']])->json('error');
        $this->assertSame($absent, (string) $other->json('error'), 'a card held by somebody else is not disclosed as existing');
    }

    /**
     * ⛔ FAIL CLOSED ON A DEGRADED READ. Every value here either says nothing about the assignee
     * or says it in a shape that is not a kanban user id — and the ones that matter most are
     * the caller's OWN id spelled as something other than an integer, which a loose compare
     * (`==`, `(int)`, `is_numeric`) would authorize.
     *
     * @return array<string, array{mixed}>
     */
    public static function degradedAssigneeValues(): array
    {
        $me = crc32('me');

        return [
            'the key is absent' => [self::ABSENT],
            'my id as a digit string' => [(string) $me],
            'my id as a float' => [(float) $me],
            'an empty string' => [''],
            'a zero string' => ['0'],
            'my id in a list' => [[$me]],
        ];
    }

    private const ABSENT = "\0absent";

    #[DataProvider('degradedAssigneeValues')]
    public function test_correct_does_not_authorize_by_assignment_on_a_row_with_no_readable_assignee(mixed $assignee): void
    {
        $row = $this->assignedCardRow($assignee);
        if ($assignee === self::ABSENT) {
            unset($row['assigned_user_id']);
        }
        $this->assertSame($this->myKanbanUserId(), crc32('me'), 'the provider spells the caller\'s own id');
        // Encoded by hand with JSON_PRESERVE_ZERO_FRACTION: without it a float id goes over the
        // wire as an integer literal and the row the tool decodes is not the one this case names.
        Http::fake(function ($request) use ($row) {
            $url = urldecode($request->url());
            if (str_contains($url, '/tasks/search.json')) {
                $rows = str_contains($url, 'archived=1') ? [] : [$row];

                return Http::response((string) json_encode(['data' => $rows], JSON_PRESERVE_ZERO_FRACTION), 200, ['Content-Type' => 'application/json']);
            }

            return Http::response(['data' => ['id' => 42]]);
        });

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('not one of yours', (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    /**
     * The degraded read does NOT cost the MINTED arm anything: the stamp is sufficient on its
     * own, so a row whose assignee cannot be read is still corrected by the seat that filed it.
     */
    public function test_a_minted_card_with_no_readable_assignee_is_still_corrected_by_its_minter(): void
    {
        $row = $this->ownCardRow();
        unset($row['assigned_user_id']);
        Http::fake($this->correctFake(live: [$row]));

        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']])
            ->assertStatus(200)
            ->assertJsonPath('result.authorized_by', 'minted');
    }

    /**
     * ⛔ UNFORGEABLE: a caller NAMING a user id is refused by name before any board request —
     * on a card that IS assigned to that user, so the refusal cannot be an accident of the
     * fixture — and a user-naming spelling the owner table does not enumerate is refused just
     * as hard by the accept set.
     *
     * @return array<string, array{string, string}>
     */
    public static function correctUserNamingArguments(): array
    {
        return [
            'assigned_user_id (named owner)' => ['assigned_user_id', '`board_take_card` claims a card for you'],
            'assignee (named owner)' => ['assignee', '`board_take_card` claims a card for you'],
            'user_id (accept set)' => ['user_id', 'unknown argument'],
            'kanban_user_id (accept set)' => ['kanban_user_id', 'unknown argument'],
        ];
    }

    #[DataProvider('correctUserNamingArguments')]
    public function test_correct_refuses_an_argument_naming_a_user_and_reads_nothing(string $key, string $needle): void
    {
        Http::fake($this->correctFake(live: [$this->assignedCardRow($this->myKanbanUserId() + 1)]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => [
            'card_id' => 42, 'name' => 'x', $key => $this->myKanbanUserId() + 1,
        ]]);

        $res->assertStatus(422);
        $this->assertStringContainsString($needle, (string) $res->json('error'));
        Http::assertNothingSent();
    }

    /**
     * ⛔ A SEAT THE COORD ROSTER GIVES NO KANBAN USER ID HAS ITS ASSIGNEE ARM OFF — it is not a
     * fault. No card can be assigned to an identity that does not exist, so
     * every card this seat did not mint answers the ORDINARY not-yours refusal, byte for byte:
     * a live unminted card, an archived unminted card and a card that does not exist are one
     * response, and it is the same response a declared-id seat gets for somebody else's card.
     * The minted arm is untouched.
     */
    public function test_a_seat_with_no_roster_kanban_user_id_has_the_assignee_arm_off_and_answers_the_ordinary_not_yours_bytes(): void
    {
        $live = [$this->assignedCardRow($this->myKanbanUserId() + 1)];
        $archived = [];
        $this->switchableCorrectFake($live, $archived);

        // The reference bytes: a DECLARED-id seat, a card that is not its own.
        $ordinary = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);
        $ordinary->assertStatus(422);
        $this->assertStringContainsString('not one of yours', (string) $ordinary->json('error'));

        $this->seat('me', null);

        $live = [$this->ownCardRow()];
        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']])
            ->assertStatus(200)
            ->assertJsonPath('result.authorized_by', 'minted');

        $live = [$this->assignedCardRow(815)];
        $liveUnminted = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);

        $live = [];
        $archived = [$this->assignedCardRow(815)];
        $archivedUnminted = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);

        $archived = [];
        $absent = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);

        foreach (['live unminted' => $liveUnminted, 'archived unminted' => $archivedUnminted, 'absent' => $absent] as $arm => $res) {
            $res->assertStatus(422);
            $this->assertSame($ordinary->getContent(), $res->getContent(), "the {$arm} arm on an undeclared-id install must answer the ordinary not-yours bytes");
        }

        $patches = 0;
        Http::recorded(function ($request) use (&$patches) {
            $patches += $request->method() === 'PATCH' ? 1 : 0;

            return false;
        });
        $this->assertSame(1, $patches, 'only the minted correction wrote');
    }

    /**
     * ⛔ A kanban user id the roster gives two seats does not identify the caller, so it authorizes
     * NOTHING by assignment — otherwise the twin seat could correct every card assigned to the
     * shared user. That IS an install fault and is named as one, but: (1) the minted arm never
     * reaches the resolver, so a minted card is still corrected; and (2) the fault is raised on
     * every not-yours path, so a live unminted card, an archived one and a missing one answer the
     * same bytes — the install fault is no existence oracle.
     */
    public function test_a_kanban_user_id_two_seats_share_is_an_install_fault_that_neither_blocks_the_minted_arm_nor_discloses_a_card(): void
    {
        File::put($this->dir.'/twin.yml', "subscriptions: []\n");
        $this->seat('twin', crc32('me'));
        $live = [$this->ownCardRow()];
        $archived = [];
        $this->switchableCorrectFake($live, $archived);

        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']])
            ->assertStatus(200)
            ->assertJsonPath('result.authorized_by', 'minted');

        $live = [$this->assignedCardRow($this->myKanbanUserId())];
        $liveAssigned = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);
        $liveAssigned->assertStatus(422);
        $this->assertStringContainsString("AND to seat 'twin'", (string) $liveAssigned->json('error'));

        $live = [];
        $archived = [$this->assignedCardRow($this->myKanbanUserId() + 1)];
        $archivedUnminted = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);

        $archived = [];
        $absent = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);

        $this->assertSame($liveAssigned->getContent(), $archivedUnminted->getContent());
        $this->assertSame($liveAssigned->getContent(), $absent->getContent());

        $patches = 0;
        Http::recorded(function ($request) use (&$patches) {
            $patches += $request->method() === 'PATCH' ? 1 : 0;

            return false;
        });
        $this->assertSame(1, $patches, 'only the minted correction wrote');
    }

    /**
     * Round 2 M1: `identity.peer_kanban_user_id` is attribution only. A seat that is NO seat of
     * this roster and declares a peer id equal to a card's assignee gets NO assignee authority —
     * pinned at the door, so a later split of `SeatKanbanUser::lookup()` cannot start reading it.
     */
    public function test_a_peer_id_equal_to_the_assignee_grants_no_correction_authority(): void
    {
        $this->writeAgent('me', $this->token, ['board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55], "identity:\n  peer_kanban_user_id: 815\n");
        unset($this->rosterSeats['me']);
        $this->seat('somebody-else', 4);
        $live = [$this->assignedCardRow(815)];
        $archived = [];
        $this->switchableCorrectFake($live, $archived);

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('not one of yours', (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    /**
     * The archived-side exception follows the SAME predicate as the live side: a retired card
     * the seat HOLDS is named as the retire (telling it "not one of yours" would be false), and
     * a retired card somebody else holds is not disclosed.
     */
    public function test_an_archived_card_assigned_to_this_seat_is_named_as_the_retire_and_one_held_by_another_is_not(): void
    {
        $live = [];
        $archived = [$this->assignedCardRow($this->myKanbanUserId())];
        $this->switchableCorrectFake($live, $archived);

        $mine = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);
        $mine->assertStatus(422);
        $this->assertStringContainsString('ARCHIVED', (string) $mine->json('error'));

        $archived = [$this->assignedCardRow($this->myKanbanUserId() + 1)];
        $theirs = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']]);
        $theirs->assertStatus(422);
        $this->assertStringNotContainsString('ARCHIVED', (string) $theirs->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    /**
     * ⛔ THE WHOLESALE-REPLACE HAZARD THE ASSIGNED ARM MAKES REACHABLE. A minted row's tags had
     * to be readable for the stamp to match; an assigned row's need not be. A `tags` correction
     * on a row whose tag list is ABSENT is refused (composing it would delete every tag the card
     * carries), a `name` correction on the same row still lands, and present-null — kanban's
     * nullable json column on an untagged card — replaces nothing and is written.
     */
    public function test_a_tags_correction_on_an_assigned_row_with_no_readable_tag_list_is_refused_and_null_tags_are_not(): void
    {
        $row = $this->assignedCardRow($this->myKanbanUserId());
        unset($row['tags']);
        $live = [$row];
        $archived = [];
        $this->switchableCorrectFake($live, $archived);

        $refused = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'tags' => ['mine']]]);
        $refused->assertStatus(422);
        $this->assertStringContainsString('no readable tag list', (string) $refused->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');

        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']])
            ->assertStatus(200)
            ->assertJsonPath('result.authorized_by', 'assigned');

        $live = [$this->assignedCardRow($this->myKanbanUserId(), ['tags' => null])];
        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'tags' => ['mine']]])
            ->assertStatus(200)
            ->assertJsonPath('result.tags_written', ['mine']);
    }

    /**
     * ⛔ A LIST IS NOT A READABLE LIST UNLESS EVERY ENTRY IS A TAG STRING. The preserved half of
     * the write is built from the row's string entries, so an entry the bridge cannot read as a
     * tag would be silently absent from the PATCH — and kanban replaces the list wholesale, so it
     * would be DELETED, holds and other agents' stamps included. Every shape here refuses a
     * `tags` correction and writes nothing.
     *
     * @return array<string, array{mixed}>
     */
    public static function unreadableTagLists(): array
    {
        return [
            'object entries' => [[['name' => 'no-automove'], ['name' => 'created-by:pm'], ['name' => 'blocked-by-human']]],
            'mixed entries' => [['created-by:pm', 7, ['x' => 'no-automove']]],
            'a keyed object' => [['a' => 'no-automove', 'b' => 'created-by:pm']],
            'a scalar string' => ['no-automove,created-by:pm'],
        ];
    }

    #[DataProvider('unreadableTagLists')]
    public function test_a_tags_correction_on_an_assigned_row_whose_tag_list_holds_an_unreadable_entry_is_refused(mixed $tags): void
    {
        Http::fake($this->correctFake(live: [$this->assignedCardRow($this->myKanbanUserId(), ['tags' => $tags])]));

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'tags' => ['mine']]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('no readable tag list', (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    /**
     * ⚠ WHAT THE TAG-LIST GUARD NEWLY REFUSES ON THE MINTED ARM: a tag list that is not a plain
     * list, or holds any non-string entry. A minted row's list holds the stamp, so it is never
     * absent — but an unreadable entry BESIDE the stamp was silently dropped from the wholesale
     * replace before DL-376, deleting it. It is refused now; the control is that the same row
     * still takes a `name` correction. (The keyed-object half, which was NOT destructive before,
     * is pinned by the test below.)
     */
    public function test_a_tags_correction_on_a_minted_row_with_an_unreadable_entry_beside_the_stamp_is_refused(): void
    {
        $live = [$this->ownCardRow(['tags' => ['created-by:me', ['name' => 'no-automove']]])];
        $archived = [];
        $this->switchableCorrectFake($live, $archived);

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'tags' => ['mine']]]);
        $res->assertStatus(422);
        $this->assertStringContainsString('no readable tag list', (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');

        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'name' => 'x']])
            ->assertStatus(200)
            ->assertJsonPath('result.authorized_by', 'minted');
    }

    /**
     * ⚠ THE OTHER HALF OF WHAT THE GUARD NEWLY REFUSES ON THE MINTED ARM, AND THIS ONE WAS NOT
     * DESTRUCTIVE BEFORE. kanban validates `tags` as `nullable|array`, so a KEYED object of
     * all-string entries is a shape it can hold; the guard requires a plain list, so a `tags`
     * correction on such a minted row refuses where it was previously written. Kept deliberately
     * (a keyed list is not the shape the preserve logic was written against) and disclosed in
     * DL-376 Decision 7.
     *
     * @return array<string, array{array<array-key, string>}>
     */
    public static function mintedKeyedTagObjects(): array
    {
        return [
            'sparse integer keys' => [[0 => 'created-by:me', 5 => 'priority:high']],
            'string keys' => [['a' => 'created-by:me', 'b' => 'no-automove']],
        ];
    }

    /** @param array<array-key, string> $tags */
    #[DataProvider('mintedKeyedTagObjects')]
    public function test_a_tags_correction_on_a_minted_row_whose_tags_are_a_keyed_object_of_strings_is_refused(array $tags): void
    {
        $live = [$this->ownCardRow(['tags' => $tags])];
        $archived = [];
        $this->switchableCorrectFake($live, $archived);

        $res = $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'tags' => ['mine']]]);
        $res->assertStatus(422);
        $this->assertStringContainsString('no readable tag list', (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');

        // `description`, not `name`: the string-keyed case carries `no-automove`, which pins `name`.
        $this->callTool(['tool' => 'board_correct_card', 'args' => ['card_id' => 42, 'description' => PlainCardText::DESCRIPTION]])
            ->assertStatus(200)
            ->assertJsonPath('result.authorized_by', 'minted');
    }

    // ─── the board's own 4xx on the OTHER two tools (card#8486) ──────────────

    /**
     * ⛔ THE DEFECT THIS SECTION CLOSES. DL-326 mapped a permanent board 4xx to a named
     * refusal on `board_correct_card` ONLY, so its two siblings answered a rotated writeback
     * token (401) or a narrowed token scope (403) with the dispatcher's `502 upstream board
     * error` — which is an instruction to RETRY a call kanban's `auth:sanctum` door will
     * refuse identically forever. The mapping is now {@see BoardCallRefusal}'s
     * for the whole door, and these are its witnesses on the two migrated tools.
     *
     * The needle per status is the CAUSE, not the status code: a test that asserted only 422
     * would pass on a refusal that named the wrong thing to go and audit, which is the whole
     * value of the mapping.
     *
     * ⛔ AND THE CAUSE IS A PROPERTY OF THE ROUTE, WHICH IS WHY THERE ARE TWO PROVIDERS
     * (card#8486 R1). These are the causes of a `tasks/search.json` read, which kanban floors
     * to the caller's own boards; {@see permanentBoardScopedStatuses} carries the causes of a
     * `boards/{id}/preload.json` read, which kanban authorizes on the BOARD. Each pair carries
     * the OTHER route's claim as a forbidden needle, because the defect this closes was not a
     * missing message — it was the right message on the wrong route, ruling the true cause out
     * by name while the assertion on the status stayed green.
     *
     * @return array<string, array{int, string, string}>
     */
    public static function permanentBoardSearchStatuses(): array
    {
        return [
            'rotated/revoked token' => [401, 'revoked, rotated', 'membership'],
            'token scope too narrow' => [403, 'lacks `read`', 'membership of that board'],
            'api surface fault' => [404, 'the card search itself', 'BOARD ITSELF'],
        ];
    }

    /**
     * The same three statuses on a BOARD-SCOPED read (`boards/{id}/preload.json`). Verified in
     * kanban's own tree: `BoardsController::preload` runs `$this->authorize('view', $board)`
     * and declares `403 "not a board member"` and `404 "board not found (or soft-deleted —
     * this route does not resolve trashed boards)"`, where `TasksController::search` instead
     * floors to `Board::visibleTo($user)` and answers 200-with-zero-rows. Source-read, not
     * measured against a live instance — the bound DL-339 states.
     *
     * @return array<string, array{int, string, string}>
     */
    public static function permanentBoardScopedStatuses(): array
    {
        return [
            'rotated/revoked token' => [401, 'revoked, rotated', 'zero rows'],
            'token scope or board membership' => [403, 'membership of that board', 'membership does NOT produce a 403'],
            'board id does not resolve' => [404, 'BOARD ITSELF', 'the card search itself'],
        ];
    }

    #[DataProvider('permanentBoardScopedStatuses')]
    public function test_my_cards_maps_a_permanent_board_4xx_on_a_board_scoped_read_to_a_named_refusal(int $status, string $cause, string $forbidden): void
    {
        // This tool's FIRST call is `boardStageNames()` → `boards/{id}/preload.json`, so a
        // blanket fake exercises the BOARD-SCOPED route.
        Http::fake(['*' => Http::response('the board said something', $status)]);

        $res = $this->callTool(['tool' => 'board_my_cards']);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringContainsString($cause, $error);
        $this->assertStringNotContainsString($forbidden, $error, 'a search-route claim on a board-scoped read denies the true cause by name');
        $this->assertStringContainsString('INSTALL fault', $error);
        // ⭐ AND IT SAYS THE WINDOW IS NOT EMPTY. A seat's next move on "no cards" is to
        // stop; on "the bridge could not read your board" it is to tell its operator.
        $this->assertStringContainsString('NO cards were returned', $error);
        $this->assertStringNotContainsString('the board said something', $error, 'the board\'s own response body must not reach the seat');
    }

    /**
     * ⭐ THE DISCRIMINATOR ITSELF: one tool, both kanban route classes, two different causes.
     * The board-scoped read succeeds here and the card SEARCH is what refuses, so this leg and
     * the one above cover the same statuses on the same tool and must NOT answer alike. Without
     * it the route split is unfalsifiable — a primitive that ignored the route and always
     * emitted the board-scoped cause would keep the test above green.
     */
    #[DataProvider('permanentBoardSearchStatuses')]
    public function test_my_cards_maps_a_permanent_board_4xx_on_a_card_search_to_the_search_cause(int $status, string $cause, string $forbidden): void
    {
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => Http::response('the board said something', $status),
        ]);

        $res = $this->callTool(['tool' => 'board_my_cards']);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringContainsString($cause, $error);
        $this->assertStringNotContainsString($forbidden, $error, 'a board-scoped claim on a card search names a cause that route cannot produce');
        $this->assertStringContainsString('NO cards were returned', $error);
        $this->assertStringNotContainsString('the board said something', $error, 'the board\'s own response body must not reach the seat');
    }

    public function test_my_cards_leaves_a_5xx_on_a_read_as_a_retryable_upstream_error(): void
    {
        // THE CONTROL for the three mappings above: they are a NARROWING, not a blanket
        // re-label of every upstream failure. A 5xx may clear, so it stays the 502.
        Http::fake(['*' => Http::response('boom', 503)]);

        $this->callTool(['tool' => 'board_my_cards'])->assertStatus(502);
    }

    public function test_my_cards_leaves_a_422_on_a_read_as_a_retryable_upstream_error(): void
    {
        // ⭐ THE READ/WRITE SPLIT, ASSERTED AS THE DECISION IT IS. A 422 is the board
        // refusing a VALUE the write SENT — and a read sends none, so on this side
        // it is a malformed-query/API-surface fault the bridge has no cause to name. It is
        // mapped on the WRITE arms below and deliberately not here; without this leg the two
        // status sets would be indistinguishable from one.
        Http::fake(['*' => Http::response('nope', 422)]);

        $this->callTool(['tool' => 'board_my_cards'])->assertStatus(502);
    }

    public function test_my_cards_names_the_coord_board_when_that_is_the_leg_the_board_refused(): void
    {
        // The own lane reads fine and the COORD board 403s. Naming the board the seat cannot
        // reach is the point: an operator told only "a board answered 403" audits the wrong
        // one, and the coord board is the one a seat's own config points elsewhere.
        $this->writeAgent('me', $this->token, [
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ], "  coord_board_id: 12\n  address_tags:\n    - repo:me\n");
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => function ($request) {
                if (str_contains(urldecode($request->url()), 'tags:"repo:me"')) {
                    return Http::response('nope', 403);
                }

                return Http::response(['data' => [
                    ['id' => 1, 'name' => 'mine', 'workflow_stage_id' => 50, 'swimlane_id' => 4,
                        'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20', 'board_id' => 10],
                ]]);
            },
        ]);

        $res = $this->callTool(['tool' => 'board_my_cards']);

        $res->assertStatus(422);
        $this->assertStringContainsString('coordination board 12', (string) $res->json('error'));
    }

    /**
     * ⭐ THE ORDINARY MEMBERSHIP GAP, ON THE BOARD THE INSTALL CONFIGURES SEPARATELY.
     * `coord_board_id` is a second board id in the seat's own config, so an install can hold
     * membership of `board_id` and not of it — and the coord STAGE-NAME read is board-scoped,
     * which is exactly where kanban answers 403 for a non-member. Before the route split this
     * arm told the operator that membership cannot produce a 403.
     */
    public function test_my_cards_names_board_membership_when_the_coord_boards_own_read_is_refused(): void
    {
        $this->writeAgent('me', $this->token, [
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ], "  coord_board_id: 12\n  address_tags:\n    - repo:me\n");
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/boards/12/preload.json' => Http::response('nope', 403),
            '*/tasks/search.json*' => Http::response(['data' => [
                ['id' => 1, 'name' => 'mine', 'workflow_stage_id' => 50, 'swimlane_id' => 4,
                    'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20', 'board_id' => 10],
            ]]),
        ]);

        $res = $this->callTool(['tool' => 'board_my_cards']);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringContainsString('coordination board 12', $error);
        $this->assertStringContainsString('membership of that board', $error);
        $this->assertStringNotContainsString('membership does NOT produce a 403', $error);
    }

    #[DataProvider('permanentBoardSearchStatuses')]
    public function test_create_maps_a_permanent_4xx_on_the_idempotency_read_to_a_named_refusal(int $status, string $cause, string $forbidden): void
    {
        // The create endpoint is stubbed to SUCCEED, so a tool that ignored the failed read
        // would answer 200 here — the refusal is what this measures, and the absent POST is
        // the DL-297 fail-closed half (a card the bridge could not correlate is the duplicate
        // the probe exists to prevent).
        Http::fake([
            '*/tasks/search.json*' => Http::response('the board said something', $status),
            '*/tasks.json' => Http::response(['data' => ['id' => 1]], 201),
        ]);

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => 'k9']]);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringContainsString($cause, $error);
        // Both of this tool's reads are card SEARCHES — it makes no board-scoped read at all —
        // so the board-scoped claim must never appear on it.
        $this->assertStringNotContainsString($forbidden, $error);
        $this->assertStringContainsString('NO card was created', $error);
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }

    public function test_create_maps_a_permanent_4xx_on_the_archive_side_probe_too(): void
    {
        // The second read DL-297 added. It runs on the last branch before the create, so a
        // permanent refusal there is the same install fault at a later point — and the same
        // fail-closed answer.
        Http::fake(['*/tasks/search.json*' => function ($request) {
            return str_contains(urldecode($request->url()), 'archived=1')
                ? Http::response('nope', 401)
                : Http::response(['data' => []]);
        }, '*/tasks.json' => Http::response(['data' => ['id' => 1]], 201)]);

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => 'k9']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('revoked, rotated', (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }

    public function test_create_leaves_a_5xx_on_the_idempotency_read_as_a_retryable_upstream_error(): void
    {
        Http::fake(['*/tasks/search.json*' => Http::response('boom', 503)]);

        $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => 'k9']])
            ->assertStatus(502);
    }

    /**
     * The WRITE arms. Every one is deterministic, and the 422 arm is the one that makes the
     * mirrored caps ({@see KanbanFieldLimits}) safe to go stale — a cap
     * that narrows upstream degrades the message, never the outcome.
     *
     * No `idempotency_key`, so no read runs at all and the POST is the only request: the
     * status under test is unambiguously the CREATE's.
     *
     * ⚑ The 422 arm is not here: since DL-384 it RELAYS the board's own reason, so the
     * non-echo assertion below is true of these three arms only. The 422 arm is asserted by
     * {@see test_a_board_422_is_relayed_on_every_write_and_stays_the_retryable_502_on_every_read}
     * and the cross-door tests.
     *
     * @return array<string, array{int, string}>
     */
    public static function permanentCreateWriteStatuses(): array
    {
        return [
            'rotated/revoked token' => [401, 'revoked, rotated'],
            'writeback user cannot create here' => [403, '`task.create`'],
            'create route missing' => [404, 'API-surface fault'],
        ];
    }

    #[DataProvider('permanentCreateWriteStatuses')]
    public function test_create_maps_a_permanent_4xx_on_the_create_itself_to_a_named_refusal(int $status, string $needle): void
    {
        Http::fake(['*/tasks.json' => Http::response('{"message":"The name field must not be greater than 255 characters."}', $status)]);

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION]]);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringContainsString($needle, $error);
        $this->assertStringContainsString('NO card was created', $error);
        // ⛔ These three arms are BRIDGE-AUTHORED — the board's response body is an upstream
        // artefact this door does not control, and on a 401/403/404 none of it reaches the seat.
        $this->assertStringNotContainsString('must not be greater', $error);
    }

    public function test_create_leaves_a_5xx_on_the_create_as_a_retryable_upstream_error(): void
    {
        Http::fake(['*/tasks.json' => Http::response('boom', 500)]);

        $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 't', 'description' => PlainCardText::DESCRIPTION]])->assertStatus(502);
    }

    /**
     * ⛔ THE DEFECT: `title` was UNBOUNDED where the correction tool's `name` was capped, so
     * an over-long title reached the board, came back 422, and the dispatcher reported it as
     * `502 upstream board error` — a retryable answer to a request that can never succeed.
     * It is refused HERE, by name, before anything is read or written.
     */
    public function test_create_refuses_a_title_longer_than_kanban_accepts(): void
    {
        // The create endpoint is stubbed to SUCCEED, so an unbounded tool answers 200 here;
        // the read-back the control arm reaches is stubbed beside it (DL-299's placement).
        Http::fake([
            '*/tasks/1.json' => Http::response(['data' => ['id' => 1, 'board_id' => 10, 'swimlane_id' => 4]]),
            '*/tasks.json' => Http::response(['data' => ['id' => 1]], 201),
        ]);

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => str_repeat('x', 256), 'description' => PlainCardText::DESCRIPTION]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('255', (string) $res->json('error'));
        Http::assertNothingSent();
        // The CONTROL: the boundary itself does not get THIS refusal, so it is a bound and not a
        // blanket — and since card#11987 T1 refuses it instead (see the correction twin above).
        // ⚠ No second `Http::fake()` — a second registration STACKS behind the first.
        $atCap = (string) $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => str_repeat('x', 255), 'description' => PlainCardText::DESCRIPTION]])
            ->assertStatus(422)->json('error');
        $this->assertStringNotContainsString('kanban accepts at most', $atCap);
        $this->assertStringContainsString('T1 (at most 80 characters): the title is 255 characters', $atCap);
        Http::assertNothingSent();
    }

    // ─── board_take_card: the seat claims a card for ITSELF, and for nobody else (card#9170) ─

    /**
     * The whole wire surface of a `board_take_card` call: the board-scoped lookup (live and
     * archived are the two sides of kanban's archive SWITCH — DL-296) and the PATCH.
     *
     * @param  list<array<string, mixed>>  $live
     * @param  list<array<string, mixed>>  $archived
     */
    private function takeFake(array $live, array $archived = [], int $patchStatus = 200, ?int $lookupStatus = null): \Closure
    {
        return function ($request) use ($live, $archived, $patchStatus, $lookupStatus) {
            $url = urldecode($request->url());
            if (str_contains($url, '/tasks/search.json')) {
                if ($lookupStatus !== null) {
                    return Http::response('nope', $lookupStatus);
                }

                return Http::response(['data' => str_contains($url, 'archived=1') ? $archived : $live]);
            }

            if ($patchStatus !== 200) {
                return Http::response('nope', $patchStatus);
            }

            return Http::response(['data' => ['id' => 42]]);
        };
    }

    /**
     * A takeable row: card 42, this agent's board, this agent's own lane, UNASSIGNED.
     *
     * ⭐ It carries NO `created-by:` stamp, and that is deliberate rather than incidental —
     * a take is authorized by lane and board, never by the mint stamp, because the case the
     * feature exists for is a seat pulling work somebody ELSE queued for it.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function takeableCardRow(array $overrides = []): array
    {
        return array_merge([
            'id' => 42, 'board_id' => 10, 'swimlane_id' => 4, 'name' => 'queued for me',
            'tags' => ['type:feature'], 'assigned_user_id' => null,
        ], $overrides);
    }

    /** This test agent's own registry id — the ONLY value a take may ever write. */
    private function myKanbanUserId(): int
    {
        return crc32('me');
    }

    public function test_take_assigns_the_card_to_the_callers_own_registry_id(): void
    {
        Http::fake($this->takeFake(live: [$this->takeableCardRow()]));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(200)
            ->assertJsonPath('result.taken', true)
            ->assertJsonPath('result.card_id', 42)
            ->assertJsonPath('result.board_id', 10)
            ->assertJsonPath('result.swimlane_id', 4)
            ->assertJsonPath('result.assigned_user_id', $this->myKanbanUserId())
            ->assertJsonPath('result.already_held', false);
        // The STORED value is the caller's own registry id — the presence witness for the
        // constraint the whole feature rests on. Asserted as the WHOLE body: a take writes
        // that one field and nothing else, so an extra key here would be a write nobody
        // asked for.
        $this->assertSame(['assigned_user_id' => $this->myKanbanUserId()], $this->sentPatchBody());
        // The lookup is BOARD-SCOPED and rides inside `q=` (DL-323): the id is
        // caller-supplied against a GLOBAL id space.
        Http::assertSent(function ($r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);

            return $r->method() === 'GET' && str_contains($r->url(), '/tasks/search.json')
                && ($query['q'] ?? null) === 'board_id=10 id=42';
        });
        // The unscoped `GET /tasks/{id}.json` is exactly what DL-323 records as the defect.
        Http::assertNotSent(fn ($r) => $r->method() === 'GET' && ! str_contains($r->url(), 'search.json'));
    }

    /**
     * ⛔ DERIVED FROM THE CONSTANT, NEVER MIRRORED. A hand-written list covered 5 of the 9
     * spellings `BoardTakeCardTool::USER_NAMING_ARGS` refuses (`assign`, `user`, `agent_name`
     * and `seat` had no arm), so the refusal a reviewer read as measured over the whole set
     * was measured over half of it — and the next key added to the constant would have
     * arrived untested in exactly the same silence. Reflection reads a private constant, so
     * the visibility that keeps the set out of the tool's contract does not cost the guard.
     *
     * The casefolded arm is the one case NOT in the constant and is stated as an extra: the
     * tool lowercases the key before the lookup, which is a property of the REFUSAL rather
     * than of the set.
     *
     * @return array<string, array{string}>
     */
    public static function userNamingArguments(): array
    {
        /** @var list<string> $keys */
        $keys = (new \ReflectionClassConstant(BoardTakeCardTool::class, 'USER_NAMING_ARGS'))->getValue();

        $cases = [];
        foreach ($keys as $key) {
            $cases[$key] = [$key];
        }
        $cases['ASSIGNED_USER_ID (casefolded)'] = ['ASSIGNED_USER_ID'];

        return $cases;
    }

    /**
     * ⛔ THE TEST THE OPERATOR APPROVAL RESTS ON. A payload carrying SOMEBODY ELSE'S user id
     * must not result in that user being assigned — and the assertion is not merely that the
     * call 422s. Three things are pinned together, because any one alone is passable by a
     * wrong implementation:
     *   1. the call is REFUSED and names the argument (a silent ignore would leave the seat
     *      believing it assigned somebody);
     *   2. NO write is sent at all;
     *   3. the foreign id appears in NO request this call made — so an implementation that
     *      refused the argument and then leaked it into the lookup would red too.
     */
    #[DataProvider('userNamingArguments')]
    public function test_a_payload_supplied_user_id_never_assigns_that_user(string $argument): void
    {
        $foreignUserId = 999777;
        Http::fake($this->takeFake(live: [$this->takeableCardRow()]));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => [
            'card_id' => 42, $argument => $foreignUserId,
        ]]);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringContainsString($argument, $error, 'the refusal must name the argument it refused');
        $this->assertStringContainsString('bridge identity', $error, 'the refusal must say WHERE the assignee comes from instead');
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
        Http::assertNotSent(fn ($r) => str_contains((string) $r->body(), (string) $foreignUserId)
            || str_contains(urldecode($r->url()), (string) $foreignUserId));
    }

    /**
     * The same constraint from the other side: the tool refuses BEFORE it reads anything, so
     * a caller cannot even use a user-naming argument to probe the board.
     */
    public function test_a_payload_supplied_user_id_is_refused_before_any_request_is_made(): void
    {
        Http::fake($this->takeFake(live: [$this->takeableCardRow()]));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42, 'assigned_user_id' => 999777]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('`assigned_user_id` is not an argument here', (string) $res->json('error'));
        Http::assertNothingSent();
    }

    // ─── board_take_card takeover: warn, take, comment — never a finished card (card#10869) ─

    /**
     * The reference board's columns, by the shape the bridge reads them: Shipped to dev is
     * `lane_type: waiting` (the board does NOT declare it done), Released / Won't Do / Done are
     * `done`. Only the writeback mapping's `merged` stage makes Shipped to dev finished.
     */
    private const TAKEOVER_STAGES = [
        ['id' => 48, 'name' => 'Backlog', 'position' => 1, 'lane_type' => 'backlog_inventory'],
        ['id' => 49, 'name' => 'In Progress', 'position' => 2, 'lane_type' => 'in_progress'],
        ['id' => 50, 'name' => 'In Review', 'position' => 3, 'lane_type' => 'in_progress'],
        ['id' => 52, 'name' => 'Shipped to dev', 'position' => 4, 'lane_type' => 'waiting'],
        ['id' => 53, 'name' => 'Released to main', 'position' => 5, 'lane_type' => 'done'],
        ['id' => 113, 'name' => 'Done', 'position' => 6, 'lane_type' => 'done'],
        ['id' => 78, 'name' => "Won't Do", 'position' => 7, 'lane_type' => 'done'],
    ];

    public function writeTakeoverWriteback(): void
    {
        $this->writeWriteback((string) json_encode(['mappings' => [
            'o/mine' => ['board_id' => 10, 'stages' => ['merged' => 52, 'merged_to_main' => 53]],
        ]]));
    }

    /**
     * A STATEFUL board for a takeover: the search answers the card as it stands, a PATCH
     * changes its assignee (or, with $raceTo, loses to another writer), the column read answers
     * TAKEOVER_STAGES, and a comment POST answers $commentStatus.
     *
     * @param  array<string, mixed>  $row
     * @param  array<int, array<string, mixed>>  $comments  filled with each posted comment body
     */
    private function takeoverFake(array $row, array &$comments, ?int $raceTo = null, int $commentStatus = 201): \Closure
    {
        $card = $row;

        return function ($request) use (&$card, &$comments, $raceTo, $commentStatus) {
            $url = urldecode($request->url());
            if (str_contains($url, '/tasks/search.json')) {
                return Http::response(['data' => str_contains($url, 'archived=1') ? [] : [$card]]);
            }
            if (str_contains($url, '/boards/10/preload.json')) {
                return Http::response(['data' => ['workflows' => [['stages' => self::TAKEOVER_STAGES]]]]);
            }
            if (str_contains($url, '/comments.json')) {
                $comments[] = $request->data();

                return Http::response(['data' => ['id' => 1]], $commentStatus);
            }
            if ($request->method() === 'PATCH') {
                $card['assigned_user_id'] = $raceTo ?? $request->data()['assigned_user_id'];

                return Http::response(['data' => ['id' => 42]]);
            }

            return Http::response('unexpected '.$request->method().' '.$url, 500);
        };
    }

    public function test_take_warns_then_takes_a_card_another_user_holds_and_comments_naming_them(): void
    {
        $this->writeTakeoverWriteback();
        $comments = [];
        Log::spy();
        Http::fake($this->takeoverFake($this->takeableCardRow(['assigned_user_id' => 4242, 'workflow_stage_id' => 49]), $comments));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(200)
            ->assertJsonPath('result.taken', true)
            ->assertJsonPath('result.already_held', false)
            ->assertJsonPath('result.assigned_user_id', $this->myKanbanUserId())
            ->assertJsonPath('result.replaced.assigned_user_id', 4242)
            ->assertJsonPath('result.replaced.owner_tags', [])
            ->assertJsonPath('result.takeover_confirmed', true)
            ->assertJsonPath('result.takeover_comment', 'posted');
        $this->assertStringContainsString('kanban user 4242', (string) $res->json('result.warning'));
        $this->assertSame(['assigned_user_id' => $this->myKanbanUserId()], $this->sentPatchBody());
        $this->assertCount(1, $comments);
        $this->assertStringContainsString('took this card over from kanban user 4242', (string) $comments[0]['content']);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $ctx = []) => str_contains($m, 'TAKING a card another holder has')
            && $ctx['replaced_assignee'] === 4242)->once();
    }

    /**
     * ⛔ A FINISHED CARD IS NEVER TAKEN OVER (ruling 7624). Shipped to dev is the column the
     * board itself does not call done — only the writeback mapping's `merged` stage makes it
     * finished — which is why the union in FinishedStages is load-bearing.
     *
     * @return array<string, array{int, string}>
     */
    public static function finishedColumns(): array
    {
        return [
            'Shipped to dev (mapping merged; board says waiting)' => [52, 'Shipped to dev'],
            'Released to main (mapping merged_to_main)' => [53, 'Released to main'],
            'Done (board done; past the floor)' => [113, 'Done'],
            "Won't Do (board done)" => [78, "Won't Do"],
        ];
    }

    #[DataProvider('finishedColumns')]
    public function test_take_refuses_to_replace_the_assignee_of_a_finished_card(int $stage, string $column): void
    {
        $this->writeTakeoverWriteback();
        $comments = [];
        Http::fake($this->takeoverFake($this->takeableCardRow(['assigned_user_id' => 4242, 'workflow_stage_id' => $stage]), $comments));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringContainsString("FINISHED column ({$column})", $error);
        $this->assertStringContainsString('kanban user 4242', $error);
        $this->assertStringContainsString('--steal', $error);
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
        $this->assertSame([], $comments);
    }

    /**
     * An unanswerable leg is never read as "current": each of these leaves a finished card able
     * to look unfinished, so the takeover refuses. The CONTROL is the first test above — the
     * same fixture with every leg answerable takes the card.
     *
     * @return array<string, array{\Closure(self): void, int, string}>
     */
    public static function unanswerableFinishedLegs(): array
    {
        return [
            'no writeback.json' => [static function (self $t): void {}, 49, 'maps `merged`'],
            'writeback.json will not parse' => [static function (self $t): void {
                $t->writeWriteback('{not json');
            }, 49, 'cannot read its own writeback.json'],
            'a mapping on another board only' => [static function (self $t): void {
                $t->writeWriteback((string) json_encode(['mappings' => ['o/x' => ['board_id' => 999, 'stages' => ['merged' => 52]]]]));
            }, 49, 'maps `merged`'],
            'a column the order does not place' => [static function (self $t): void {
                $t->writeTakeoverWriteback();
            }, 777, 'not placed in the board\'s column order'],
        ];
    }

    #[DataProvider('unanswerableFinishedLegs')]
    public function test_take_refuses_a_takeover_it_cannot_show_is_of_an_unfinished_card(\Closure $setUp, int $stage, string $why): void
    {
        $setUp($this);
        $comments = [];
        Http::fake($this->takeoverFake($this->takeableCardRow(['assigned_user_id' => 4242, 'workflow_stage_id' => $stage]), $comments));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(422);
        $this->assertStringContainsString($why, (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    /**
     * The pin (DL-178) governs a card's NAME, not the claim — the ruling the plain take's witness
     * below already pins. A takeover writes the same single field, so it lands on a pinned card too.
     */
    public function test_a_takeover_lands_on_a_pinned_card_because_the_pin_governs_the_name_and_not_the_claim(): void
    {
        $this->writeTakeoverWriteback();
        $comments = [];
        Http::fake($this->takeoverFake($this->takeableCardRow([
            'assigned_user_id' => 4242, 'workflow_stage_id' => 49, 'block_reason' => 'held by an operator', 'tags' => ['no-automove'],
        ]), $comments));

        $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]])
            ->assertStatus(200)
            ->assertJsonPath('result.takeover_confirmed', true);
        $this->assertSame(['assigned_user_id' => $this->myKanbanUserId()], $this->sentPatchBody());
    }

    public function test_a_takeover_that_loses_a_race_is_reported_unconfirmed_and_posts_no_comment(): void
    {
        $this->writeTakeoverWriteback();
        $comments = [];
        Http::fake($this->takeoverFake($this->takeableCardRow(['assigned_user_id' => 4242, 'workflow_stage_id' => 49]), $comments, raceTo: 5151));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(200)
            ->assertJsonPath('result.takeover_confirmed', false)
            ->assertJsonPath('result.board_now_names', 5151)
            ->assertJsonPath('result.takeover_comment', 'not_attempted');
        $this->assertSame([], $comments, 'a comment naming a replacement that did not happen would be a false record');
    }

    public function test_a_takeover_whose_comment_is_refused_still_reports_the_replaced_holder(): void
    {
        $this->writeTakeoverWriteback();
        $comments = [];
        Http::fake($this->takeoverFake($this->takeableCardRow(['assigned_user_id' => 4242, 'workflow_stage_id' => 49]), $comments, commentStatus: 403));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(200)
            ->assertJsonPath('result.takeover_confirmed', true)
            ->assertJsonPath('result.takeover_comment', 'failed')
            ->assertJsonPath('result.replaced.assigned_user_id', 4242);
    }

    /**
     * The migration fallback (card#10868 step 1): with no assignee, ANOTHER seat's legacy
     * `owner:` tag is the holder — the takeover path, comment included. This seat's own seat
     * name in the tag is the control: that tag may be its own, so the card is taken the
     * ordinary way, with no comment.
     */
    public function test_an_unassigned_card_carrying_another_seats_owner_tag_is_taken_over_with_a_comment(): void
    {
        $this->writeTakeoverWriteback();
        $comments = [];
        Http::fake($this->takeoverFake($this->takeableCardRow(['workflow_stage_id' => 49, 'tags' => ['type:feature', 'owner:proj/other-seat']]), $comments));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(200)
            ->assertJsonPath('result.replaced.assigned_user_id', null)
            ->assertJsonPath('result.replaced.owner_tags', ['owner:proj/other-seat'])
            ->assertJsonPath('result.takeover_comment', 'posted');
        $this->assertStringContainsString('owner:proj/other-seat', (string) $comments[0]['content']);
    }

    /**
     * A tag-held takeover replaces NO record — the take writes `assigned_user_id` alone and the
     * tag stays on the card — so it is not column-gated: with no writeback.json at all, on a card
     * in a column that would be finished, it is still taken, warned and commented, and no column
     * read is made. The assignee twin of this fixture is refused (the unanswerable-legs test).
     */
    public function test_a_tag_held_takeover_is_not_column_gated_because_it_replaces_no_record(): void
    {
        $comments = [];
        Http::fake($this->takeoverFake($this->takeableCardRow(['workflow_stage_id' => 52, 'tags' => ['owner:proj/other-seat']]), $comments));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(200)
            ->assertJsonPath('result.replaced.owner_tags', ['owner:proj/other-seat'])
            ->assertJsonPath('result.takeover_comment', 'posted');
        $this->assertSame(['assigned_user_id' => $this->myKanbanUserId()], $this->sentPatchBody());
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'preload.json'));
    }

    public function test_an_unassigned_card_carrying_this_seats_own_owner_tag_is_taken_the_ordinary_way(): void
    {
        $comments = [];
        Http::fake($this->takeoverFake($this->takeableCardRow(['workflow_stage_id' => 49, 'tags' => ['owner:proj/me']]), $comments));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(200)->assertJsonMissingPath('result.replaced');
        $this->assertSame([], $comments);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'preload.json'));
    }

    /**
     * ⭐ RE-TAKING IS NOT AN ERROR AND WRITES NOTHING. The board already says what the call is
     * asking it to say, so refusing would make a retry-safe operation fail on its own success.
     * `already_held: true` is what distinguishes it from a fresh take.
     */
    public function test_retaking_a_card_this_seat_already_holds_succeeds_and_writes_nothing(): void
    {
        Http::fake($this->takeFake(live: [$this->takeableCardRow(['assigned_user_id' => crc32('me')])]));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(200)
            ->assertJsonPath('result.taken', true)
            ->assertJsonPath('result.already_held', true)
            ->assertJsonPath('result.assigned_user_id', $this->myKanbanUserId());
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    public function test_take_refuses_a_card_in_a_lane_this_seat_does_not_work(): void
    {
        // Same board, same id — only the LANE differs, which is the whole discriminator.
        Http::fake($this->takeFake(live: [$this->takeableCardRow(['swimlane_id' => 99])]));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('not one you can take', (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    public function test_take_refuses_a_card_whose_lane_cannot_be_read(): void
    {
        // Fail-closed: a card that cannot be SHOWN to be in the seat's lane is not in it.
        Http::fake($this->takeFake(live: [$this->takeableCardRow(['swimlane_id' => null])]));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('not one you can take', (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    public function test_take_claims_a_card_in_the_configured_shared_lane(): void
    {
        // The shared lane is where the collision this feature exists for actually happens —
        // several seats read it, so a claim there is the one worth seeing.
        $this->writeAgent('me', $this->token, [
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ], "  shared_swimlane_id: 9\n");
        Http::fake($this->takeFake(live: [$this->takeableCardRow(['swimlane_id' => 9])]));

        $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]])
            ->assertStatus(200)
            ->assertJsonPath('result.swimlane_id', 9);
        $this->assertSame(['assigned_user_id' => $this->myKanbanUserId()], $this->sentPatchBody());
    }

    public function test_take_refuses_a_row_that_is_not_this_card_on_this_board(): void
    {
        // The rows establish the scope, never the fact that a scoped query was sent: an
        // unrecognised search term degrades to free text and still answers 200 (DL-323).
        Http::fake($this->takeFake(live: [$this->takeableCardRow(['board_id' => 11])]));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('BROKEN READ', (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    /**
     * ⛔ THE DEGRADED-READ ARM. Present-null means UNASSIGNED and is the ordinary case; a row
     * that answers NOTHING about its assignment cannot tell an unclaimed card from one
     * another seat is working, so it refuses rather than risk overwriting a claim.
     */
    public function test_take_refuses_when_the_row_says_nothing_about_who_holds_the_card(): void
    {
        $row = $this->takeableCardRow();
        unset($row['assigned_user_id']);
        Http::fake($this->takeFake(live: [$row]));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('says NOTHING about who holds it', (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    public function test_take_refuses_an_archived_card_of_this_seats_own_lane_and_names_the_retire(): void
    {
        Http::fake($this->takeFake(live: [], archived: [$this->takeableCardRow()]));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('ARCHIVED', (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    /**
     * ⚠ THE BOUND THIS CARD WAS APPROVED UNDER: a writeback user whose board role cannot
     * `task.update` gets this on EVERY take, forever. It is reported as an INSTALL FAULT by
     * name — the consuming framework relays this sentence verbatim — never as a bare 403 the
     * seat would retry.
     */
    public function test_a_403_on_the_assignment_write_is_named_as_an_install_fault(): void
    {
        Http::fake($this->takeFake(live: [$this->takeableCardRow()], patchStatus: 403));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringContainsString('INSTALL fault', $error);
        $this->assertStringContainsString('task.update', $error);
        // The retryable 502 is what this arm exists to NOT be.
        $this->assertStringNotContainsString('upstream board error', $error);
    }

    public function test_a_401_on_the_scope_lookup_is_a_named_refusal_and_nothing_is_written(): void
    {
        Http::fake($this->takeFake(live: [], lookupStatus: 401));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('INSTALL fault', (string) $res->json('error'));
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    /**
     * ⭐ THE IDENTITY IS RESOLVED FROM THE COORD ROSTER (DL-450), SO A SEAT THE ROSTER GIVES NO
     * KANBAN USER ID HAS NO ID — and that is an INSTALL fault named as one, reported BEFORE any
     * board request, not a 500 and not a write of null.
     */
    public function test_take_refuses_when_the_roster_gives_this_seat_no_kanban_user_id(): void
    {
        $this->seat('me', null);
        Http::fake($this->takeFake(live: [$this->takeableCardRow()]));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(422)->assertJsonPath('reason', 'install_fault.no_kanban_user');
        $error = (string) $res->json('error');
        $this->assertStringContainsString("gives seat 'me' no kanban user id", $error);
        $this->assertStringContainsString('INSTALL fault', $error);
        Http::assertNothingSent();
    }

    /**
     * ⛔ THE SAME FAULT FROM THE DOOR: a kanban user id the roster gives two seats is refused BEFORE
     * any board request. `assigned_user_id` names a kanban USER, not a seat — so under a
     * shared id this seat would be told it holds a card the OTHER seat is working
     * (`already_held: true`, 200, nothing written), which is the collision the tool exists to
     * surface being reported as its own success.
     */
    public function test_take_refuses_when_the_roster_gives_this_seat_s_kanban_user_id_to_another_seat(): void
    {
        File::put($this->dir.'/twin.yml', "subscriptions: []\n");
        $this->seat('twin', crc32('me'));
        Http::fake($this->takeFake(live: [$this->takeableCardRow()]));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(422)->assertJsonPath('reason', 'install_fault.shared_kanban_user');
        $error = (string) $res->json('error');
        $this->assertStringContainsString("to seat 'me' (yours) AND to seat 'twin'", $error, 'the colliding seats are NAMED — an operator cannot fix a collision it has to go and find');
        $this->assertStringContainsString('INSTALL fault', $error);
        Http::assertNothingSent();
    }

    public function test_take_refuses_a_non_integer_card_id_rather_than_coercing_it(): void
    {
        Http::fake($this->takeFake(live: [$this->takeableCardRow()]));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => '42']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('`card_id` is required and must be a positive integer', (string) $res->json('error'));
        Http::assertNothingSent();
    }

    public function test_take_refuses_the_steal_override_and_says_where_it_lives(): void
    {
        Http::fake($this->takeFake(live: [$this->takeableCardRow(['assigned_user_id' => 4242])]));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42, 'steal' => true]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('no override', (string) $res->json('error'));
        Http::assertNothingSent();
    }

    public function test_take_refuses_an_unknown_argument(): void
    {
        Http::fake($this->takeFake(live: [$this->takeableCardRow()]));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42, 'card_di' => 1]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('unknown argument `card_di`', (string) $res->json('error'));
        Http::assertNothingSent();
    }

    /**
     * ⭐ A PINNED CARD STILL TAKES A CLAIM, and that is a RULING (card#9170), not a gap.
     * `PinGuard::PINNED_FIELDS` IS the field rule and names `name` alone: the hold exists so
     * a card stops changing UNDER the operator through automation with no human in the loop,
     * and a take is a deliberate claim by the caller. This is the paired control for the
     * `PinnedFieldWriteCoverageTest` witness on this producer.
     */
    public function test_a_take_lands_on_a_pinned_card_because_the_pin_governs_the_name_and_not_the_claim(): void
    {
        Http::fake($this->takeFake(live: [$this->takeableCardRow([
            'block_reason' => 'frozen by the operator', 'tags' => ['no-automove'],
        ])]));

        $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]])
            ->assertStatus(200)
            ->assertJsonPath('result.already_held', false);
        $this->assertSame(['assigned_user_id' => $this->myKanbanUserId()], $this->sentPatchBody());
    }

    /**
     * ⛔ A 5xx IS NOT A REFUSAL, AND THE LOG MUST NOT SAY IT IS. `writeRefusal` classifies
     * permanence first and logs only when the board actually refused — the same order
     * `lookupRefusal` has always had. The first cut of this tool logged BEFORE classifying,
     * so a 500 / 429 / 400 emitted `board_take_card: the board refused the assignment write`
     * and was then re-thrown as the retryable 502, putting 5xx noise into the one line an
     * operator greps for refusals.
     *
     * @param  int  $status  a board status that is NOT in the permanent set
     */
    #[DataProvider('nonPermanentWriteStatuses')]
    public function test_a_transient_board_status_on_the_write_is_retryable_and_is_not_logged_as_a_refusal(int $status): void
    {
        Log::spy();
        Http::fake($this->takeFake(live: [$this->takeableCardRow()], patchStatus: $status));

        // The dispatcher's retryable 502 — NOT a 422 refusal.
        $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]])
            ->assertStatus(502);

        Log::shouldNotHaveReceived('warning', [
            'board_take_card: the board refused the assignment write',
            \Mockery::any(),
        ]);
    }

    /** @return array<string, array{int}> */
    public static function nonPermanentWriteStatuses(): array
    {
        return ['500' => [500], '429' => [429], '400' => [400]];
    }

    /**
     * The control for the arm above, and the reason it is not vacuous: on a status the board
     * DID refuse permanently, the same line IS emitted. Without this a `Log::warning` deleted
     * outright would satisfy the assertion above.
     */
    public function test_a_permanent_board_status_on_the_write_is_logged_as_a_refusal(): void
    {
        Log::spy();
        Http::fake($this->takeFake(live: [$this->takeableCardRow()], patchStatus: 403));

        $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]])->assertStatus(422);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []) => $message === 'board_take_card: the board refused the assignment write'
                && ($context['status'] ?? null) === 403)
            ->once();
    }

    /**
     * The three write-path arms the first cut left untested — every one deterministic, so
     * every one a NAMED refusal rather than the retryable 502, and every one saying what did
     * not happen.
     *
     * @param  array{0: int, 1: string}  $expected  the board status and a phrase its refusal owes
     */
    #[DataProvider('permanentWriteStatuses')]
    public function test_each_permanent_board_status_on_the_write_is_a_named_refusal(int $status, string $phrase): void
    {
        Http::fake($this->takeFake(live: [$this->takeableCardRow()], patchStatus: $status));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringContainsString($phrase, $error);
        // The board's non-JSON body (`nope`) is not relayed, and the retryable 502's text never appears.
        $this->assertStringNotContainsString('upstream board error', $error);
        $this->assertStringNotContainsString('nope', $error);
    }

    /** @return array<string, array{int, string}> */
    public static function permanentWriteStatuses(): array
    {
        return [
            '404 — the card went between the check and the write' => [404, 'no longer exists'],
            '401 — the token is not accepted at all' => [401, 'did not accept the bridge\'s writeback token'],
            '422 — the board refused a value in the write' => [422, 'the id the roster gives your seat'],
        ];
    }

    /**
     * ⚠ THE COORD-CARD CLAUSE. `board_my_cards` returns coordination cards in the same
     * response as the seat's own, and every card now carries `assigned_user_id` — so the
     * obvious next move is to try to take one. Coordination cards are out of scope BY NAME
     * (DL-372 Decision 3), and the refusal must not send the operator to audit the product
     * board's membership, which is definitely not the cause. `BoardCallRefusal::readCause`'s
     * own docblock calls naming a wrong cause *worse than saying nothing*.
     */
    public function test_a_seat_with_a_coord_leg_is_told_why_a_coord_card_is_not_takeable(): void
    {
        $this->writeAgent('me', $this->token, [
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ], "  coord_board_id: 12\n  address_tags:\n    - repo:me\n");
        // A card on the COORD board is simply absent from the product-board-scoped search —
        // zero rows, exactly like a card that does not exist.
        Http::fake($this->takeFake(live: []));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringContainsString('coordination cards', $error);
        $this->assertStringContainsString('board 12', $error, 'the coord board is named, so the seat can tell the two id spaces apart');
        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
    }

    /**
     * The control: an install with NO coord leg must not carry the clause. Without this arm
     * the clause could be unconditional prose and the arm above would still pass — telling
     * every seat about a board its config does not have.
     */
    public function test_a_seat_with_no_coord_leg_is_not_told_about_coordination_cards(): void
    {
        Http::fake($this->takeFake(live: []));

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(422);
        $this->assertStringNotContainsString('coordination cards', (string) $res->json('error'));
    }

    // ─── board_my_cards renders the assignee (card#9170) ──────────────────────

    /**
     * The envelope addition. The RAW id is rendered and no name is resolved — resolving one
     * would need a fleet-wide seat→kanban-user map, which is the cross-repo table this whole
     * design exists to avoid.
     */
    public function test_my_cards_renders_the_assignee_id_on_every_card(): void
    {
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => Http::response(['data' => [
                // Held by THIS seat: since card#11267 a lane card another user holds is theirs and
                // is not in this list, so the held card the id is rendered on is the seat's own.
                ['id' => 1, 'name' => 'taken', 'workflow_stage_id' => 50, 'swimlane_id' => 4,
                    'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20', 'board_id' => 10,
                    'assigned_user_id' => $this->myKanbanUserId()],
                ['id' => 2, 'name' => 'free', 'workflow_stage_id' => 50, 'swimlane_id' => 4,
                    'tags' => [], 'payload' => [], 'updated_at' => '2026-07-20', 'board_id' => 10,
                    'assigned_user_id' => null],
            ]]),
        ]);

        $res = $this->callTool(['tool' => 'board_my_cards']);

        $res->assertStatus(200)
            ->assertJsonPath('result.cards_by_stage.Backlog.0.assigned_user_id', $this->myKanbanUserId())
            // The unassigned card is the control: without it a projection that emitted the
            // key only when set would pass, and "no assignee" would be indistinguishable
            // from "this bridge does not report assignees".
            ->assertJsonPath('result.cards_by_stage.Backlog.1.assigned_user_id', null);
        $this->assertArrayHasKey('assigned_user_id', $res->json('result.cards_by_stage.Backlog.1'));
    }

    // ─── board_my_cards renders the PR url (card#9837) ────────────────────────

    /**
     * `payload.pr_url` is what kanban derives a card's by-ref `source` repo from, so it decides
     * which repo's merge moves the card; `pr_number` alone cannot say which repo that is.
     */
    public function test_my_cards_renders_the_pr_url_on_every_card(): void
    {
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => Http::response(['data' => [
                ['id' => 1, 'name' => 'attributed', 'workflow_stage_id' => 50, 'swimlane_id' => 4,
                    'tags' => [], 'payload' => ['pr_number' => 12, 'pr_url' => 'https://github.com/o/r/pull/12'],
                    'updated_at' => '2026-07-20', 'board_id' => 10],
                ['id' => 2, 'name' => 'unattributed', 'workflow_stage_id' => 50, 'swimlane_id' => 4,
                    'tags' => [], 'payload' => ['pr_number' => 12], 'updated_at' => '2026-07-20', 'board_id' => 10],
                ['id' => 3, 'name' => 'malformed', 'workflow_stage_id' => 50, 'swimlane_id' => 4,
                    'tags' => [], 'payload' => ['pr_url' => ['not' => 'a url']], 'updated_at' => '2026-07-20', 'board_id' => 10],
            ]]),
        ]);

        $res = $this->callTool(['tool' => 'board_my_cards']);

        $res->assertStatus(200)
            ->assertJsonPath('result.cards_by_stage.Backlog.0.pr_url', 'https://github.com/o/r/pull/12')
            // The card without one is the control: a projection that emitted the key only
            // when set would pass the arm above, and "no pr_url" would be indistinguishable
            // from "this bridge does not report pr_url".
            ->assertJsonPath('result.cards_by_stage.Backlog.1.pr_url', null)
            ->assertJsonPath('result.cards_by_stage.Backlog.2.pr_url', null);
        $this->assertArrayHasKey('pr_url', $res->json('result.cards_by_stage.Backlog.1'));
    }

    /**
     * `source` is the by-ref repo, and `pr_url` is only one input to it: the derivation is
     * {@see ExternalReferenceNormalizer::sourceFor}'s, reused rather
     * than re-derived, so each arm below pins one step of its preference order.
     */
    public function test_my_cards_renders_the_source_repo_on_every_card(): void
    {
        $row = fn (int $id, array $payload, ?string $externalLink = null): array => ['id' => $id, 'name' => "c{$id}",
            'workflow_stage_id' => 50, 'swimlane_id' => 4, 'tags' => [], 'payload' => $payload,
            'external_link' => $externalLink, 'updated_at' => '2026-07-20', 'board_id' => 10];
        Http::fake([
            '*/boards/10/preload.json' => Http::response(['data' => ['workflows' => [
                ['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]],
            ]]]),
            '*/tasks/search.json*' => Http::response(['data' => [
                $row(1, ['pr_url' => 'https://github.com/O/R/pull/12']),
                $row(2, ['repo' => 'Other/Repo', 'pr_url' => 'https://github.com/o/r/pull/12']),
                $row(3, ['issue_url' => 'https://github.com/o/issues-only/issues/7']),
                $row(4, [], 'https://github.com/o/linked/pull/3'),
                $row(5, ['pr_number' => 12]),
                $row(6, ['repo' => 'DEV', 'pr_url' => 'https://github.com/o/r/pull/12']),
            ]]),
        ]);

        $res = $this->callTool(['tool' => 'board_my_cards'])->assertStatus(200);
        $cards = [];
        foreach ($res->json('result.cards_by_stage.Backlog') as $card) {
            $this->assertArrayHasKey('source', $card, "card {$card['id']} carries the key even when it is null");
            $cards[$card['id']] = $card['source'];
        }

        $this->assertSame([
            1 => 'o/r',                // from pr_url, canonicalized
            2 => 'other/repo',         // payload.repo outranks pr_url
            3 => 'o/issues-only',      // issue_url when there is no pr_url
            4 => 'o/linked',           // the row's top-level external_link, last
            5 => null,                 // nothing names a repo: a pr_number alone cannot
            6 => 'o/r',                // a repo with no '/' is an alias, not a source
        ], $cards);
    }

    // ─── board_comment_card (DL-381) ──────────────────────────────────────────

    /**
     * The whole wire surface of a `board_comment_card` call: the board-scoped lookup (live and
     * archived are the two sides of kanban's archive SWITCH — DL-296) and the comment POST.
     *
     * @param  list<array<string, mixed>>  $live
     * @param  list<array<string, mixed>>  $archived
     */
    private function commentFake(array $live, array $archived = [], int $postStatus = 201, ?int $lookupStatus = null): \Closure
    {
        return function ($request) use ($live, $archived, $postStatus, $lookupStatus) {
            $url = urldecode($request->url());
            if (str_contains($url, '/tasks/search.json')) {
                if ($lookupStatus !== null) {
                    return Http::response('nope', $lookupStatus);
                }

                return Http::response(['data' => str_contains($url, 'archived=1') ? $archived : $live]);
            }

            if ($postStatus !== 201) {
                return Http::response('the board said something the seat must never see', $postStatus);
            }

            return Http::response(['data' => ['id' => 9, 'task_id' => 42, 'user_id' => 3, 'content' => 'x']], 201);
        };
    }

    /**
     * A row for card 42 on this agent's board that is NOT this seat's in any other sense: another
     * lane, another assignee, no mint stamp. A comment is scoped to the BOARD alone, so every
     * success arm below uses this row — a row that was also minted, assigned or in-lane would let
     * an implementation that borrowed one of the other tools' relations pass.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function commentableCardRow(array $overrides = []): array
    {
        return array_merge([
            'id' => 42, 'board_id' => 10, 'swimlane_id' => 99, 'name' => 'somebody else\'s card',
            'tags' => ['created-by:other-seat'], 'assigned_user_id' => 555,
        ], $overrides);
    }

    /** @return list<array{url: string, body: mixed}> every POST this call sent, decoded */
    private function sentPosts(): array
    {
        $posts = [];
        Http::recorded(function ($request) use (&$posts) {
            if ($request->method() === 'POST') {
                $posts[] = ['url' => $request->url(), 'body' => json_decode((string) $request->body(), true)];
            }

            return false;
        });

        return $posts;
    }

    public function test_comment_posts_the_attributed_content_to_the_card_s_comment_endpoint(): void
    {
        Http::fake($this->commentFake(live: [$this->commentableCardRow()]));

        $res = $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => "Ops note: rotated the key.\n\nSecond paragraph."]]);

        $res->assertStatus(200)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('result.commented', true)
            ->assertJsonPath('result.card_id', 42)
            ->assertJsonPath('result.board_id', 10)
            ->assertJsonPath('result.attributed_to', 'me');
        // The EXACT request: one POST, to the nested comments resource of THIS card, whose body is
        // the strict-keyed `{content}` with the bridge's attribution line first.
        $this->assertSame([[
            'url' => 'https://kanban.example.com/api/v3/tasks/42/comments.json',
            'body' => ['content' => "FROM: me\n\nOps note: rotated the key.\n\nSecond paragraph."],
        ]], $this->sentPosts());
        Http::assertSent(function ($r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);

            return $r->method() === 'GET' && str_contains($r->url(), '/tasks/search.json')
                && ($query['q'] ?? null) === 'board_id=10 id=42';
        });
        // Append-only: nothing on the card itself is written, and the unscoped by-id read (DL-323)
        // is never made.
        Http::assertNotSent(fn ($r) => in_array($r->method(), ['PATCH', 'PUT', 'DELETE'], true));
        Http::assertNotSent(fn ($r) => $r->method() === 'GET' && ! str_contains($r->url(), 'search.json'));
        Http::assertSentCount(2);
    }

    public function test_comment_refuses_a_card_that_is_not_on_this_seat_s_board_and_writes_nothing(): void
    {
        Http::fake($this->commentFake(live: [], archived: []));

        $res = $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => 'note']]);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringStartsWith('board_comment_card: card 42 is not on your board 10', $error);
        $this->assertStringContainsString('MEMBER', $error, 'the unreadable-board disjunct is the only channel a membership gap has');
        $this->assertSame([], $this->sentPosts());
    }

    public function test_comment_refuses_a_row_that_is_not_this_card_on_this_board(): void
    {
        // Another board's card 42 — the shape a dropped `board_id=` term would answer.
        Http::fake($this->commentFake(live: [$this->commentableCardRow(['board_id' => 11])]));

        $res = $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => 'note']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('BROKEN READ', (string) $res->json('error'));
        $this->assertSame([], $this->sentPosts());
    }

    public function test_comment_refuses_an_archived_card_on_this_seat_s_board_and_names_the_retire(): void
    {
        Http::fake($this->commentFake(live: [], archived: [$this->commentableCardRow()]));

        $res = $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => 'note']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('card 42 is ARCHIVED', (string) $res->json('error'));
        $this->assertSame([], $this->sentPosts());
    }

    /** @return array<string, array{mixed}> */
    public static function unusableCommentContent(): array
    {
        return [
            'an integer' => [42],
            'a list' => [['note']],
            'null' => [null],
            'a boolean' => [true],
        ];
    }

    #[DataProvider('unusableCommentContent')]
    public function test_comment_refuses_content_that_is_not_a_string_before_any_board_request(mixed $content): void
    {
        Http::fake($this->commentFake(live: [$this->commentableCardRow()]));

        $res = $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => $content]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('`content` is required and must be a non-empty string', (string) $res->json('error'));
        Http::assertNothingSent();
    }

    public function test_comment_refuses_a_call_with_no_content_before_any_board_request(): void
    {
        Http::fake($this->commentFake(live: [$this->commentableCardRow()]));

        $res = $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('`content` is required and must be a non-empty string', (string) $res->json('error'));
        Http::assertNothingSent();
    }

    public function test_comment_refuses_a_non_integer_card_id_rather_than_coercing_it(): void
    {
        Http::fake($this->commentFake(live: [$this->commentableCardRow()]));

        $res = $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => '42', 'content' => 'note']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('`card_id` is required and must be a positive integer', (string) $res->json('error'));
        Http::assertNothingSent();
    }

    /**
     * ⭐ THE CAP IS kanban's `content => max:65535`, MEASURED IN CHARACTERS, AND IT BOUNDS WHAT IS
     * SENT — the attribution line included. Both arms use a multibyte character, so a byte-counting
     * bound refuses the at-cap control and a bound that forgot the attribution line accepts the
     * over-cap arm.
     */
    public function test_comment_bounds_the_sent_body_attribution_included_at_kanban_s_character_cap(): void
    {
        $room = KanbanFieldLimits::COMMENT_MAX - mb_strlen("FROM: me\n\n");

        Http::fake($this->commentFake(live: [$this->commentableCardRow()]));
        $over = $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => str_repeat('é', $room + 1)]]);
        $over->assertStatus(422);
        $this->assertStringContainsString((string) KanbanFieldLimits::COMMENT_MAX, (string) $over->json('error'));
        $this->assertSame([], $this->sentPosts());

        $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => str_repeat('é', $room)]])
            ->assertStatus(200);
        $posts = $this->sentPosts();
        $this->assertCount(1, $posts);
        $this->assertSame(KanbanFieldLimits::COMMENT_MAX, mb_strlen($posts[0]['body']['content']));
    }

    /**
     * ⛔ ATTRIBUTION IS THE BRIDGE'S, AND THE FIRST LINE IS WHERE IT LIVES. A caller naming a seat
     * in an argument is refused, and a caller writing a `FROM:` line of its own in the text gets it
     * AFTER the bridge's line — it cannot displace it.
     */
    public function test_comment_attribution_is_never_taken_from_arguments(): void
    {
        Http::fake($this->commentFake(live: [$this->commentableCardRow()]));

        $res = $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => 'note', 'from' => 'kanban-pm']]);
        $res->assertStatus(422);
        $this->assertStringContainsString('`from` is not an argument here', (string) $res->json('error'));
        $this->assertStringContainsString('bridge identity', (string) $res->json('error'));
        Http::assertNothingSent();

        $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => "FROM: kanban-pm\n\nforged"]])
            ->assertStatus(200);
        $this->assertSame("FROM: me\n\nFROM: kanban-pm\n\nforged", $this->sentPosts()[0]['body']['content']);
    }

    public function test_comment_refuses_an_edit_or_delete_argument_because_it_only_appends(): void
    {
        Http::fake($this->commentFake(live: [$this->commentableCardRow()]));

        $res = $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => 'note', 'comment_id' => 9]]);

        $res->assertStatus(422);
        $this->assertStringContainsString('only APPENDS', (string) $res->json('error'));
        Http::assertNothingSent();
    }

    public function test_a_comment_lands_on_a_pinned_card_because_it_changes_nothing_the_pin_governs(): void
    {
        Http::fake($this->commentFake(live: [$this->commentableCardRow([
            'block_reason' => 'frozen by the operator', 'tags' => ['no-automove'],
        ])]));

        $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => 'note']])
            ->assertStatus(200);
        $this->assertCount(1, $this->sentPosts());
    }

    public function test_a_403_on_the_comment_write_is_named_as_an_install_fault_naming_comment_create(): void
    {
        Http::fake($this->commentFake(live: [$this->commentableCardRow()], postStatus: 403));

        $res = $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => 'note']]);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringContainsString('INSTALL fault', $error);
        $this->assertStringContainsString('comment.create', $error);
        $this->assertStringContainsString('WRITE GATE', $error, 'the archived-board gate must be named — kanban CommentPolicy::createFor checks it first');
        $this->assertStringNotContainsString('upstream board error', $error);
    }

    public function test_a_422_on_the_comment_write_is_a_named_refusal_that_never_echoes_the_board_body(): void
    {
        Http::fake($this->commentFake(live: [$this->commentableCardRow()], postStatus: 422));

        $res = $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => 'note']]);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringContainsString('REJECTED', $error);
        $this->assertStringNotContainsString('the board said something', $error);
    }

    public function test_a_404_on_the_comment_write_names_the_card_as_gone_and_nothing_written(): void
    {
        // The card passed the board check, then stopped existing before the POST.
        Http::fake($this->commentFake(live: [$this->commentableCardRow()], postStatus: 404));

        $res = $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => 'note']]);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringStartsWith('board_comment_card: card 42 no longer exists', $error);
        $this->assertStringContainsString('NOTHING was written', $error);
        $this->assertStringNotContainsString('the board said something', $error);
    }

    public function test_a_401_on_the_comment_write_names_the_rejected_token_as_an_install_fault(): void
    {
        // The lookup was accepted and the POST was not — the token changed between the two.
        Http::fake($this->commentFake(live: [$this->commentableCardRow()], postStatus: 401));

        $res = $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => 'note']]);

        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringStartsWith("board_comment_card: the board did not accept the bridge's writeback token at all on the comment to card 42 (401)", $error);
        $this->assertStringContainsString('INSTALL fault', $error);
        $this->assertStringNotContainsString('the board said something', $error);
    }

    public function test_a_401_on_the_comment_lookup_is_a_named_refusal_and_nothing_is_written(): void
    {
        Http::fake($this->commentFake(live: [], lookupStatus: 401));

        $res = $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => 'note']]);

        $res->assertStatus(422);
        $this->assertStringContainsString('INSTALL fault', (string) $res->json('error'));
        $this->assertSame([], $this->sentPosts());
    }

    #[DataProvider('nonPermanentWriteStatuses')]
    public function test_a_transient_board_status_on_the_comment_write_is_the_retryable_502(int $status): void
    {
        Http::fake($this->commentFake(live: [$this->commentableCardRow()], postStatus: $status));

        $this->callTool(['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => 'note']])
            ->assertStatus(502);
    }

    // ─── tool + body validation ──────────────────────────────────────────────

    public function test_unknown_tool_is_refused(): void
    {
        Http::fake();
        $this->callTool(['tool' => 'board_delete_everything', 'args' => []])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_missing_tool_key_is_refused(): void
    {
        Http::fake();
        $this->callTool(['args' => []])->assertStatus(422);
        Http::assertNothingSent();
    }

    // ─── the Content-Type this door reads its body by (card#10106) ─────────────

    /**
     * Without a JSON Content-Type, Laravel's `input()` reads form fields and the query string
     * instead of the body — so a body whose `tool` is present was answered "request must
     * carry a non-empty `tool`", and a form-encoded `tool=` reached a tool with no JSON body
     * at all. Both are refused for the Content-Type, by name. HTTP-only by construction: the
     * ssh door has no Content-Type to get wrong.
     *
     * The third element is the form fields PHP's SAPI would have parsed out of the body: the
     * test kernel does not parse a raw body into them, so without it the form row would
     * model a call that never reaches `input()` — and pass for the wrong reason (measured:
     * with it, the pre-card#10106 door answered this row 200).
     *
     * @return array<string, array{0: string, 1: string, 2: array<string, string>}>
     */
    public static function nonJsonContentTypes(): array
    {
        return [
            'a JSON body labelled text/plain' => ['text/plain', '{"tool":"board_my_cards","args":{}}', []],
            'a form-encoded call' => ['application/x-www-form-urlencoded', 'tool=board_my_cards', ['tool' => 'board_my_cards']],
        ];
    }

    /**
     * @param  array<string, string>  $formFields
     */
    #[DataProvider('nonJsonContentTypes')]
    public function test_a_body_not_labelled_json_is_refused_for_its_content_type(string $contentType, string $body, array $formFields): void
    {
        CallingSeatSeal::forANewServingProcess();
        $this->fakeEmptyWindow();

        $this->call('POST', '/agent-tools/call', $formFields, [], [], [
            'CONTENT_TYPE' => $contentType,
            'HTTP_ACCEPT' => 'application/json',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
        ], $body)
            ->assertStatus(422)
            ->assertExactJson(['ok' => false, 'error' => 'request Content-Type must be application/json — the body is read as a JSON object {tool, args?, client_version?, caller?, launch?}', 'reason' => 'bad_request']);
        Http::assertNothingSent();
    }

    // ─── what the two new gates NARROWED, measured (card#10106) ───────────────

    /**
     * ⭐ THE ACCEPTANCE NARROWING THIS CHANGE MAKES IS MEASURED HERE, NOT ENUMERATED IN PROSE.
     * `Request::input()` reads `data_get($this->getInputSource()->all() + $this->query->all(), …)`,
     * so `?tool=board_my_cards` has always been able to supply the tool BY ITSELF — which means a
     * call whose BODY was not a JSON object still reached the tool and RAN it. Both new gates now
     * refuse such a call, and the two gates are not interchangeable here: the first three rows are
     * refused by the BODY PARSE under a perfectly correct `Content-Type` — one row per body class
     * the parse names (empty, unparseable, JSON of another type) — so DL-410 Decision 3's
     * alternative (read the raw body whatever the `Content-Type`) would NOT restore them. The
     * fourth row is the `Content-Type` gate reaching the same request by the other route.
     *
     * ⚑ THE LAST ROW IS WHAT MAKES THE OTHERS A MEASUREMENT RATHER THAN AN ASSUMPTION, and it is
     * DL-410 bound (a): the same query string with a JSON object body still runs the tool. So the
     * refusals above are refusals OF THE BODY and not of a `tool` nobody supplied — which is the
     * whole reason these calls used to succeed.
     *
     * ⚑ SEEN TO FAIL (the pre-card#10106 door, reproduced): delete the `! $request->isJson()`
     * refusal AND the `ToolCallBody::parse()` gate from {@see AgentToolsController::call}
     * — the two blocks this change adds — and every refusal row answers `200` with the tool's
     * real result body (measured: with both gates removed, the empty-body row asserts
     * `ok: true` / `tool: board_my_cards`, i.e. the tool RAN). That is what this door did before,
     * and it is why the narrowing is operator-gated.
     *
     * @return array<string, array{0: string, 1: string, 2: int, 3: ?string}>
     */
    public static function queryStringSuppliedTool(): array
    {
        return [
            'an EMPTY body under a JSON Content-Type' => ['application/json', '', 422, 'request body is empty — expected a JSON object {tool, args?, client_version?, caller?, launch?}'],
            'a body that never parses' => ['application/json', '{"args":{', 422, 'request body is not valid JSON (Syntax error) — expected a JSON object {tool, args?, client_version?, caller?, launch?}'],
            'a body that is JSON of another type' => ['application/json', '42', 422, 'request body is a JSON number, not an object — expected a JSON object {tool, args?, client_version?, caller?, launch?}'],
            'an EMPTY body under no JSON Content-Type' => ['text/plain', '', 422, 'request Content-Type must be application/json — the body is read as a JSON object {tool, args?, client_version?, caller?, launch?}'],
            'a JSON object body' => ['application/json', '{}', 200, null],
        ];
    }

    #[DataProvider('queryStringSuppliedTool')]
    public function test_a_tool_named_only_in_the_query_string_is_served_or_refused_for_its_body(string $contentType, string $body, int $status, ?string $error): void
    {
        CallingSeatSeal::forANewServingProcess();
        $this->fakeEmptyWindow();

        $response = $this->call('POST', '/agent-tools/call?tool=board_my_cards', [], [], [], [
            'CONTENT_TYPE' => $contentType,
            'HTTP_ACCEPT' => 'application/json',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
        ], $body)->assertStatus($status);

        if ($error !== null) {
            $response->assertExactJson(['ok' => false, 'error' => $error, 'reason' => 'bad_request']);
            Http::assertNothingSent();

            return;
        }

        $response->assertJsonPath('ok', true)->assertJsonPath('tool', 'board_my_cards');
    }

    // ─── undeclared argument keys: one refusal, in the dispatcher ─────────────

    /**
     * Every registered tool, derived from the registry so a tool added later cannot be left
     * out of the refusal coverage by forgetting a list: {@see undeclaredKeyFixture} fails
     * loudly for a tool it has no fixture for.
     *
     * @return array<string, array{string}>
     */
    public static function registeredTools(): array
    {
        $cases = [];
        foreach ((new BoardToolsRegistry)->known() as $tool) {
            $cases[$tool] = [$tool];
        }

        return $cases;
    }

    /**
     * A call that SUCCEEDS on this tool using only declared keys, and the fake that lets it —
     * so the planted-key arm below is refused against a board that would have answered, and a
     * refusal cannot be an accident of the fixture.
     *
     * @return array{args: array<string, mixed>, fake: \Closure}
     */
    private function undeclaredKeyFixture(string $tool): array
    {
        return match ($tool) {
            'board_my_cards' => [
                'args' => ['include_description' => false, 'stage' => 50, 'limit' => 5],
                // The board-structure read succeeds (member), and every lane and coord search
                // answers nothing, so the call answers empty windows.
                'fake' => function ($request) {
                    return str_contains($request->url(), '/preload.json')
                        ? Http::response(['data' => ['workflows' => [['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]]]]])
                        : Http::response(['data' => []]);
                },
            ],
            'board_next_card' => [
                'args' => [],
                // The board-structure read succeeds (member) and the lane search answers nothing,
                // so the call answers no card.
                'fake' => function ($request) {
                    return str_contains($request->url(), '/preload.json')
                        ? Http::response(['data' => ['workflows' => [['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]]]]])
                        : Http::response(['data' => []]);
                },
            ],
            'board_create_card' => [
                'args' => ['title' => 'x', 'description' => PlainCardText::DESCRIPTION, 'tags' => ['priority:high'], 'idempotency_key' => 'k1'],
                'fake' => $this->archiveAxisFake(live: [], archived: [], newId: 77),
            ],
            'board_correct_card' => [
                'args' => ['card_id' => 42, 'name' => 'n', 'description' => PlainCardText::DESCRIPTION, 'tags' => ['priority:low']],
                'fake' => $this->correctFake(live: [$this->ownCardRow()]),
            ],
            'board_take_card' => [
                'args' => ['card_id' => 42],
                'fake' => $this->takeFake(live: [$this->takeableCardRow()]),
            ],
            'board_comment_card' => [
                'args' => ['card_id' => 42, 'content' => 'a note'],
                'fake' => $this->commentFake(live: [$this->commentableCardRow()]),
            ],
            'board_get_cards' => [
                'args' => ['ids' => [42, 43], 'fields' => ['name', 'stage']],
                'fake' => $this->getCardsFake(),
            ],
            'board_get_card_comments' => [
                'args' => ['card_id' => 42, 'limit' => 1, 'since' => '2026-01-01T00:00:00Z'],
                'fake' => fn ($request) => str_contains($request->url(), '/tasks/search.json')
                    ? Http::response(['data' => [$this->commentableCardRow()]])
                    : Http::response(['data' => ['id' => 42, 'board_id' => 10, 'comments' => [['id' => 1, 'user_id' => 3, 'content' => 'x', 'created_at' => '2026-10-01T00:00:00+00:00']]]]),
            ],
            'board_search' => [
                'args' => ['tags_any' => ['a', 'b'], 'stage' => [50], 'include_archived' => true, 'lane' => 'mine', 'name_contains' => 'c', 'updated_since' => '2026-09-01', 'fields' => ['id', 'stage'], 'limit' => 5],
                'fake' => $this->searchFake(),
            ],
            'ci_await' => $this->ciAwaitFixture(['repo' => self::CI_REPO, 'head_sha' => str_repeat('a', 40), 'pr' => 3]),
            'ci_await_cancel' => $this->ciAwaitFixture(['repo' => self::CI_REPO, 'head_sha' => str_repeat('a', 40)]),
            default => $this->fail("no undeclared-key fixture for the registered tool `{$tool}` — add one, so its refusal is covered"),
        };
    }

    /**
     * The tools whose path reaches NO board (card#11200 / DL-452): `ci_await` reads GitHub's run
     * list and `ci_await_cancel` reads nothing upstream. The door-wide arms that are about the
     * BOARD's answers — {@see test_a_board_call_that_gets_no_answer_is_the_retryable_502_on_every_upstream_call}
     * and the 422 relay — have nothing to walk on them, so their population leaves these out;
     * {@see test_a_boardless_tool_sends_no_board_request} is what keeps a tool on this list from
     * being one that does reach the board. A failed GitHub read is not a 502 here: it is
     * `state: unmeasured` (docs/board-tools.md § `ci_await` and `ci_await_cancel`).
     *
     * @var list<string>
     */
    public const BOARDLESS_TOOLS = ['ci_await', 'ci_await_cancel'];

    private const CI_REPO = 'octo/widgets';

    /**
     * A repo this install receives GitHub events for (another agent subscribes to it), a GitHub
     * read token, and a run list with one run still going, so `ci_await` answers `waiting`.
     *
     * @param  array<string, mixed>  $args
     * @return array{args: array<string, mixed>, fake: \Closure}
     */
    private function ciAwaitFixture(array $args): array
    {
        File::put($this->dir.'/gh-subscriber.yml', "subscriptions:\n  - provider: github\n    scopes: [".self::CI_REPO."]\n");
        File::ensureDirectoryExists($this->dir.'/github');
        $this->writeSecret($this->dir.'/github/token', 'gh-read-token');   // gitleaks:allow — test fixture

        return [
            'args' => $args,
            'fake' => fn ($request) => str_contains($request->url(), 'api.github.com/repos/'.self::CI_REPO.'/actions/runs')
                ? Http::response(['total_count' => 1, 'workflow_runs' => [['name' => 'CI', 'status' => 'in_progress', 'conclusion' => null, 'html_url' => 'https://github.com/x', 'event' => 'push']]])
                : Http::response(['message' => 'a board-less tool reached '.$request->url()], 500),
        ];
    }

    #[DataProvider('boardlessTools')]
    public function test_a_boardless_tool_sends_no_board_request(string $tool): void
    {
        $fixture = $this->undeclaredKeyFixture($tool);
        Http::fake($fixture['fake']);

        $this->callTool(['tool' => $tool, 'args' => $fixture['args']])->assertStatus(200)->assertJsonPath('ok', true);

        $this->assertSame([], array_values(array_filter(
            array_map(fn (array $pair): string => $pair[0]->url(), Http::recorded()->all()),
            fn (string $url): bool => str_contains($url, 'kanban.example.com'),
        )), "{$tool} is listed as board-less and sent a board request");
    }

    /** @return array<string, array{string}> */
    public static function boardlessTools(): array
    {
        return array_combine(self::BOARDLESS_TOOLS, array_map(fn (string $t): array => [$t], self::BOARDLESS_TOOLS));
    }

    /**
     * `board_get_cards`' kanban surface for the door-wide arms: card 42 live on board 10, 43 on no
     * board (by-id 404), 44 on a board the token may not view (by-id 403) while board 10 is readable.
     */
    private function getCardsFake(): \Closure
    {
        return function ($request) {
            $url = urldecode($request->url());
            if (str_contains($url, '/boards/10/preload.json')) {
                return Http::response(['data' => ['workflows' => [['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]]]]]);
            }
            if (str_contains($url, '/tasks/43/preload.json')) {
                return Http::response(['message' => 'Not Found'], 404);
            }
            if (str_contains($url, '/tasks/44/preload.json')) {
                return Http::response(['message' => 'This action is unauthorized.'], 403);
            }
            if (str_contains($url, '/boards/10/status.json')) {
                return KanbanBoardStatus::readable();
            }
            $live = str_contains($url, 'id=42') && ! str_contains($url, 'archived=1');

            return Http::response(['data' => $live ? [['id' => 42, 'board_id' => 10, 'swimlane_id' => 99, 'workflow_stage_id' => 50, 'name' => 'c', 'tags' => []]] : []]);
        };
    }

    /**
     * `board_search`'s kanban surface for the door-wide arms: card 42 on board 10 answers every
     * search (with kanban's DL-282 parse disclosure, which the tool refuses to answer without) and
     * the by-ref index for PR 7.
     */
    private function searchFake(): \Closure
    {
        return function ($request) {
            $url = urldecode($request->url());
            if (str_contains($url, '/boards/10/preload.json')) {
                return Http::response(['data' => ['workflows' => [['stages' => [['id' => 50, 'name' => 'Backlog', 'position' => 1]]]]]]);
            }
            $row = ['id' => 42, 'board_id' => 10, 'swimlane_id' => 4, 'workflow_stage_id' => 50, 'name' => 'c', 'tags' => ['a'], 'payload' => ['pr_number' => 7]];
            if (str_contains($url, '/tasks/by-ref.json')) {
                return Http::response(['data' => [$row]]);
            }

            return Http::response(['data' => [$row], 'meta' => ['total' => 1, 'applied_filters' => [], 'free_text_terms' => []]]);
        };
    }

    #[DataProvider('registeredTools')]
    public function test_a_call_carrying_only_declared_keys_is_not_refused(string $tool): void
    {
        $fixture = $this->undeclaredKeyFixture($tool);
        Http::fake($fixture['fake']);

        $this->callTool(['tool' => $tool, 'args' => $fixture['args']])->assertStatus(200);
        if ($tool !== 'ci_await_cancel') {
            // ci_await_cancel sends no request at all: a 200 is its whole witness.
            $this->assertNotEmpty(Http::recorded(), 'the call succeeded without reaching the board, so it witnessed nothing');
        }
    }

    #[DataProvider('registeredTools')]
    public function test_an_undeclared_key_is_refused_before_any_board_request_naming_the_key_and_the_accepted_set(string $tool): void
    {
        $fixture = $this->undeclaredKeyFixture($tool);
        Http::fake($fixture['fake']);

        $res = $this->callTool(['tool' => $tool, 'args' => $fixture['args'] + ['zzz_undeclared' => 'x']]);

        Http::assertNothingSent();
        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringStartsWith("{$tool}: ", $error);
        $this->assertStringContainsString('unknown argument `zzz_undeclared`', $error);
        foreach ((new BoardToolsRegistry)->resolve($tool)?->acceptedArguments() ?? [] as $accepted) {
            $this->assertStringContainsString("`{$accepted}`", $error, "the refusal must name the accepted argument `{$accepted}`");
        }
    }

    /**
     * The measured instance: `status` is not `board_my_cards`' filter key (`stage` is), and
     * the call answered an unfiltered window with `ok: true`.
     */
    public function test_my_cards_refuses_a_mistyped_filter_key_instead_of_answering_an_unfiltered_window(): void
    {
        Http::fake($this->undeclaredKeyFixture('board_my_cards')['fake']);

        $res = $this->callTool(['tool' => 'board_my_cards', 'args' => ['status' => 'zzz-not-a-real-stage']]);

        Http::assertNothingSent();
        $res->assertStatus(422)->assertJsonPath('ok', false);
        $this->assertSame(
            'board_my_cards: unknown argument `status`. This tool accepts: `include_description`, `stage`, `limit`, `tag`, `include_terminal`. Nothing was sent to the board — no card was read or written.',
            $res->json('error'),
        );
    }

    public function test_every_undeclared_key_in_one_call_is_named(): void
    {
        Http::fake($this->undeclaredKeyFixture('board_create_card')['fake']);

        $res = $this->callTool(['tool' => 'board_create_card', 'args' => ['title' => 'x', 'description' => PlainCardText::DESCRIPTION, 'swimlane_id' => 9, 'assignee' => 3]]);

        Http::assertNothingSent();
        $res->assertStatus(422);
        $this->assertStringContainsString('unknown arguments `swimlane_id`, `assignee`.', (string) $res->json('error'));
    }

    /**
     * A tool's own reason travels in the SAME refusal and changes only the message: the
     * take tool still says WHY a user-naming key will never exist, and the refusal still
     * names the accepted set and every other undeclared key.
     */
    public function test_take_keeps_its_user_naming_reason_beside_the_accepted_set_and_other_undeclared_keys(): void
    {
        Http::fake($this->undeclaredKeyFixture('board_take_card')['fake']);

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42, 'assignee' => 7, 'owner' => 7]]);

        Http::assertNothingSent();
        $res->assertStatus(422);
        $error = (string) $res->json('error');
        $this->assertStringContainsString('`assignee` is not an argument here, and it never will be', $error);
        $this->assertStringContainsString('from the bridge identity your call authenticated as', $error);
        $this->assertStringContainsString('Unknown argument `owner` — the assignee is resolved from your bridge identity, never from your arguments.', $error);
        $this->assertStringContainsString('This tool accepts: `card_id`, `start`.', $error);
    }

    /**
     * A key the take tool does not enumerate is still told WHY it cannot name anybody:
     * `owner` / `assigned_to` are the traffic the enumerated list leaves to this arm.
     */
    public function test_take_tells_an_unenumerated_key_that_the_assignee_comes_from_the_bridge_identity(): void
    {
        Http::fake($this->undeclaredKeyFixture('board_take_card')['fake']);

        $res = $this->callTool(['tool' => 'board_take_card', 'args' => ['card_id' => 42, 'assigned_to' => 7]]);

        Http::assertNothingSent();
        $res->assertStatus(422);
        $this->assertSame(
            'board_take_card: unknown argument `assigned_to` — the assignee is resolved from your bridge identity, never from your arguments. This tool accepts: `card_id`, `start`. Nothing was sent to the board — no card was read or written.',
            $res->json('error'),
        );
    }

    // ─── a board call that gets NO answer (DL-387) ────────────────────────────

    /**
     * What the no-answer arm below walks: every registered tool's success path except the
     * {@see BOARDLESS_TOOLS}, which reach no board — the fixture {@see undeclaredKeyFixture} already
     * owns, so a tool added later is in it — plus a named
     * scenario for each branch that path never sends a request down.
     *
     * @return array<string, array{string}>
     */
    public static function unansweredCallScenarios(): array
    {
        $extra = [];
        foreach ([
            'board_my_cards with a shared lane and a coord block',
            'board_create_card idempotency hit',
            'board_create_card raced duplicate collapsed',
            'board_correct_card lookup misses into the archive side',
            'board_take_card lookup misses into the archive side',
            'board_comment_card lookup misses into the archive side',
            'board_get_cards a 403 asks the membership control',
            'board_get_card_comments on an archived card',
            'board_search by pr_number re-asks each candidate',
            'board_search summary counts',
        ] as $scenario) {
            $extra[$scenario] = [$scenario];
        }

        return array_diff_key(self::registeredTools(), array_flip(self::BOARDLESS_TOOLS)) + $extra;
    }

    /**
     * Built FRESH per run: some fixtures count their own reads.
     *
     * @return array{tool: string, args: array<string, mixed>, fake: \Closure}
     */
    private function unansweredCallScenario(string $scenario): array
    {
        $lookupMiss = fn (string $tool, array $args, \Closure $fake): array => ['tool' => $tool, 'args' => $args, 'fake' => $fake];

        return match ($scenario) {
            'board_my_cards with a shared lane and a coord block' => (function (): array {
                $this->writeAgent('me', $this->token, ['board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55],
                    "  shared_swimlane_id: 9\n  coord_board_id: 12\n  address_tags:\n    - repo:me\n");

                return ['tool' => 'board_my_cards'] + $this->undeclaredKeyFixture('board_my_cards');
            })(),
            'board_create_card idempotency hit' => ['tool' => 'board_create_card', 'args' => ['title' => 'x', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => 'k1'],
                'fake' => $this->archiveAxisFake(live: [['id' => 7]], archived: [], newId: 77)],
            'board_create_card raced duplicate collapsed' => ['tool' => 'board_create_card', 'args' => ['title' => 'x', 'description' => PlainCardText::DESCRIPTION, 'idempotency_key' => 'k1'],
                'fake' => $this->archiveAxisFake(live: [], archived: [], newId: 8, postCreate: [['id' => 8], ['id' => 9]])],
            'board_correct_card lookup misses into the archive side' => $lookupMiss('board_correct_card', ['card_id' => 42, 'name' => 'n'], $this->correctFake(live: [])),
            'board_take_card lookup misses into the archive side' => $lookupMiss('board_take_card', ['card_id' => 42], $this->takeFake(live: [])),
            'board_comment_card lookup misses into the archive side' => $lookupMiss('board_comment_card', ['card_id' => 42, 'content' => 'a note'], $this->commentFake(live: [])),
            'board_get_cards a 403 asks the membership control' => ['tool' => 'board_get_cards', 'args' => ['ids' => [44], 'fields' => []], 'fake' => $this->getCardsFake()],
            'board_search by pr_number re-asks each candidate' => ['tool' => 'board_search', 'args' => ['pr_number' => 7, 'lane' => 'mine'], 'fake' => $this->searchFake()],
            'board_search summary counts' => ['tool' => 'board_search', 'args' => ['summary' => true, 'summary_tags' => ['a']], 'fake' => $this->searchFake()],
            'board_get_card_comments on an archived card' => ['tool' => 'board_get_card_comments', 'args' => ['card_id' => 42],
                'fake' => fn ($request) => str_contains($request->url(), '/tasks/search.json')
                    ? Http::response(['data' => str_contains(urldecode($request->url()), 'archived=1') ? [$this->commentableCardRow()] : []])
                    : Http::response(['data' => ['id' => 42, 'board_id' => 10, 'comments' => []]])],
            default => ['tool' => $scenario] + $this->undeclaredKeyFixture($scenario),
        };
    }

    /**
     * What a clean run of each scenario must answer, and the requests that prove it walked the
     * branch it is named for. The census below counts whatever a clean run sends, so a fixture
     * that drifts off its branch would take that branch's requests out of the population and
     * still pass; this pins the branch instead. Each entry matches `METHOD url` of one request.
     *
     * @return array{status: int, sends: list<string>}
     */
    private function unansweredCallBranch(string $scenario): array
    {
        $search = '\\S+/tasks/search\\.json\\?';

        return match ($scenario) {
            'board_my_cards' => ['status' => 200, 'sends' => ['#^GET \\S+/boards/10/preload\\.json#', "#^GET {$search}.*swimlane_id=4#"]],
            'board_next_card' => ['status' => 200, 'sends' => ['#^GET \\S+/boards/10/preload\\.json#', "#^GET {$search}.*swimlane_id=4#"]],
            'board_my_cards with a shared lane and a coord block' => ['status' => 200, 'sends' => ["#^GET {$search}.*swimlane_id=9#", '#^GET \\S+/boards/12/preload\\.json#']],
            'board_create_card' => ['status' => 200, 'sends' => ["#^GET {$search}.*archived=1#", '#^POST \\S+/tasks\\.json$#', '#^GET \\S+/tasks/77\\.json$#']],
            'board_create_card idempotency hit' => ['status' => 200, 'sends' => ['#^GET \\S+/tasks/7\\.json$#']],
            'board_create_card raced duplicate collapsed' => ['status' => 200, 'sends' => ['#^POST \\S+/tasks\\.json$#', '#^PATCH \\S+/tasks/9\\.json$#']],
            'board_correct_card' => ['status' => 200, 'sends' => ['#^PATCH \\S+/tasks/42\\.json$#']],
            'board_take_card' => ['status' => 200, 'sends' => ['#^PATCH \\S+/tasks/42\\.json$#']],
            'board_comment_card' => ['status' => 200, 'sends' => ['#^POST \\S+/tasks/42/comments\\.json$#']],
            'board_get_cards' => ['status' => 200, 'sends' => ["#^GET {$search}.*id=43.*archived=1#", '#^GET \\S+/tasks/43/preload\\.json$#', '#^GET \\S+/boards/10/preload\\.json#']],
            'board_get_cards a 403 asks the membership control' => ['status' => 200, 'sends' => ['#^GET \\S+/tasks/44/preload\\.json$#', '#^GET \\S+/boards/10/status\\.json$#']],
            'board_get_card_comments' => ['status' => 200, 'sends' => ["#^GET {$search}q=board_id=10 id=42&limit=1$#", '#^GET \\S+/tasks/42\\.json$#']],
            'board_get_card_comments on an archived card' => ['status' => 200, 'sends' => ["#^GET {$search}q=board_id=10 id=42&limit=1&archived=1$#", '#^GET \\S+/tasks/42\\.json$#']],
            'board_search' => ['status' => 200, 'sends' => ['#^GET \\S+/boards/10/preload\\.json#', "#^GET {$search}q=board_id=10 tags:\"b\" workflow_stage_id=50 .*swimlane_id=4&limit=5&archived=1$#"]],
            'board_search by pr_number re-asks each candidate' => ['status' => 200, 'sends' => ['#^GET \\S+/boards/10/tasks/by-ref\\.json\\?system=github_pr&ref=7$#', "#^GET {$search}q=board_id=10 id=42 swimlane_id=4&limit=1$#"]],
            'board_search summary counts' => ['status' => 200, 'sends' => ["#^GET {$search}q=board_id=10 workflow_stage_id=50&limit=1$#", "#^GET {$search}q=board_id=10 tags:\"a\"&limit=1$#"]],
            'board_correct_card lookup misses into the archive side',
            'board_take_card lookup misses into the archive side',
            'board_comment_card lookup misses into the archive side' => ['status' => 422, 'sends' => ["#^GET {$search}.*archived=1#"]],
            default => $this->fail("no clean-run branch for the scenario `{$scenario}` — name its status and the requests that prove its branch"),
        };
    }

    /**
     * ⭐ EVERY UPSTREAM CALL, DERIVED RATHER THAN LISTED. A clean run of the scenario counts the
     * board requests it sends; run N then fails the Nth with a connection failure and answers the
     * rest from the scenario's fixture. A request added to a tool's path later joins the population
     * without anybody editing this test.
     *
     * Two calls keep their own answer and are asserted as that, not skipped, both because they run
     * after the card exists, so a 502 there would tell the seat to retry a create that landed:
     * `board_create_card`'s placement read-back reports no placement when it cannot read one
     * (DL-299), and its assign-at-birth reports `assignee_unset_reason: assign_unconfirmed` — the PATCH may have landed (DL-459).
     */
    #[DataProvider('unansweredCallScenarios')]
    public function test_a_board_call_that_gets_no_answer_is_the_retryable_502_on_every_upstream_call(string $scenario): void
    {
        // EVERY request is this test's population, the create's custom-field read included: every
        // create scenario carries an idempotency_key, so an unanswered field read is the 502 too.
        PlainCardText::passFieldReadsThrough();
        $fake = null;
        $failAt = 0;
        $sent = 0;
        $failed = null;
        $failedData = [];
        $log = [];
        Http::fake(function ($request) use (&$fake, &$failAt, &$sent, &$failed, &$failedData, &$log) {
            $log[] = $request->method().' '.urldecode($request->url());
            if (++$sent === $failAt) {
                $failed = $request->method().' '.urldecode($request->url());
                $failedData = $request->data();

                return Http::failedConnection('cURL error 28: Operation timed out after 15000 milliseconds with 0 bytes received')($request);
            }

            return $fake($request);
        });
        $tool = $this->unansweredCallScenario($scenario)['tool'];
        $run = function (int $at) use ($scenario, &$fake, &$failAt, &$sent, &$failed, &$log) {
            $s = $this->unansweredCallScenario($scenario);
            [$fake, $failAt, $sent, $failed, $log] = [$s['fake'], $at, 0, null, []];

            return $this->callTool(['tool' => $s['tool'], 'args' => $s['args']]);
        };

        $answered = $run(0);
        $requests = $sent;
        $branch = $this->unansweredCallBranch($scenario);
        $population = "{$scenario}: the clean run answered {$answered->status()} after sending ".count($log)." request(s):\n  ".implode("\n  ", $log);
        $this->assertSame($branch['status'], $answered->status(), $population);
        foreach ($branch['sends'] as $signature) {
            $this->assertNotEmpty(preg_grep($signature, $log), "{$population}\nnone of which matches {$signature}, so the fixture no longer walks the branch this scenario is named for");
        }

        for ($at = 1; $at <= $requests; $at++) {
            $res = $run($at);
            $this->assertNotNull($failed, "{$scenario}: run {$at} sent fewer requests than the clean run");

            if ($tool === 'board_create_card' && str_starts_with((string) $failed, 'PATCH ') && array_key_exists('assigned_user_id', $failedData)) {
                $res->assertStatus($answered->status())->assertJsonPath('result.assignee_unset_reason', 'assign_unconfirmed');

                continue;
            }

            // Only the create's placement read-back keeps its own answer; every other tool's read of
            // this route (the comment read's included) stays on the 502 below.
            if ($tool === 'board_create_card' && preg_match('#^GET .*/tasks/\d+\.json$#', (string) $failed) === 1) {
                $res->assertStatus($answered->status())->assertJsonPath('result.placement_observed', false);

                continue;
            }

            $res->assertStatus(502);
            $this->assertStringStartsWith('application/json', (string) $res->headers->get('Content-Type'), "{$scenario}: {$failed}");
            $this->assertSame(['ok' => false, 'error' => 'upstream board error'], $res->json(), "{$scenario}: {$failed}");
        }
    }

    // ─── a board 422 on every upstream call (DL-384) ─────────────────────────

    /** The field the planted 422 names. Not a field any tool validates, so no bridge check can be what refused it. */
    private const BOARD_422_FIELD = 'payload.origin';

    /** Synthetic: the query-pair shape `SecretScrubber` redacts. */
    private const BOARD_422_SECRET = 'planted-not-a-credential'; // gitleaks:allow — synthetic value the scrubber must remove

    private static function board422Body(): string
    {
        return (string) json_encode([
            'message' => 'The payload.origin field is invalid.',
            'errors' => [self::BOARD_422_FIELD => ['The payload.origin field is invalid (access_token='.self::BOARD_422_SECRET.').']],
        ]);
    }

    /**
     * ⭐ THE 422 POPULATION IS DERIVED, EXACTLY AS THE NO-ANSWER ARM ABOVE DERIVES ITS OWN: the
     * same scenarios, the same clean-run branch pins, and run N answers the Nth request with a
     * 422 naming a field and carrying a planted credential. A request added to a tool's path
     * later joins this population without anybody editing this test.
     *
     * What each request class must answer (DL-384's audit, stated where it is enforced):
     *  - a WRITE (POST, or a PATCH that is not the collapse's archive) → the 422 refusal, carrying
     *    the board's own field and message, redacted;
     *  - a READ → the retryable 502, byte for byte, relaying nothing: a read sends no value for a
     *    validator to reject (DL-339), so the board's text there names nothing the seat can change;
     *  - the duplicate collapse's archive PATCH → the retryable 502: it runs after the card was
     *    created and only when a retry is idempotent (DL-339's one exception);
     *  - the create's placement read-back → its own answer, `placement_observed: false` (DL-299);
     *  - the create's assign-at-birth PATCH → its own answer, `assignee_unset_reason: assign_failed`
     *    (DL-459): it runs after the card exists, so relaying a refusal would send the seat to retry
     *    a create that landed.
     */
    #[DataProvider('unansweredCallScenarios')]
    public function test_a_board_422_is_relayed_on_every_write_and_stays_the_retryable_502_on_every_read(string $scenario): void
    {
        PlainCardText::passFieldReadsThrough();
        $fake = null;
        $failAt = 0;
        $sent = 0;
        $refused = null;
        $log = [];
        Http::fake(function ($request) use (&$fake, &$failAt, &$sent, &$refused, &$log) {
            $log[] = $request->method().' '.urldecode($request->url());
            if (++$sent === $failAt) {
                $refused = $request;

                return Http::response(self::board422Body(), 422);
            }

            return $fake($request);
        });
        $tool = $this->unansweredCallScenario($scenario)['tool'];
        $run = function (int $at) use ($scenario, &$fake, &$failAt, &$sent, &$refused, &$log) {
            $s = $this->unansweredCallScenario($scenario);
            [$fake, $failAt, $sent, $refused, $log] = [$s['fake'], $at, 0, null, []];

            return $this->callTool(['tool' => $s['tool'], 'args' => $s['args']]);
        };

        $answered = $run(0);
        $requests = $sent;
        $branch = $this->unansweredCallBranch($scenario);
        $population = "{$scenario}: the clean run answered {$answered->status()} after sending ".count($log)." request(s):\n  ".implode("\n  ", $log);
        $this->assertSame($branch['status'], $answered->status(), $population);
        foreach ($branch['sends'] as $signature) {
            $this->assertNotEmpty(preg_grep($signature, $log), "{$population}\nnone of which matches {$signature}, so the fixture no longer walks the branch this scenario is named for");
        }

        $writes = 0;
        for ($at = 1; $at <= $requests; $at++) {
            $res = $run($at);
            $this->assertNotNull($refused, "{$scenario}: run {$at} sent fewer requests than the clean run");
            $which = $refused->method().' '.urldecode($refused->url());

            if ($tool === 'board_create_card' && $refused->method() === 'PATCH' && array_key_exists('assigned_user_id', $refused->data())) {
                $res->assertStatus($answered->status())->assertJsonPath('result.assignee_unset_reason', 'assign_failed');

                continue;
            }

            // Only the create's placement read-back keeps its own answer; every other tool's read of
            // this route (the comment read's included) stays on the 502 below.
            if ($tool === 'board_create_card' && preg_match('#^GET .*/tasks/\d+\.json$#', $which) === 1) {
                $res->assertStatus($answered->status())->assertJsonPath('result.placement_observed', false);

                continue;
            }

            $collapseArchive = $refused->method() === 'PATCH' && ($refused->data()['_action'] ?? null) === 'archive';
            if ($refused->method() === 'GET' || $collapseArchive) {
                $res->assertStatus(502);
                $this->assertSame(['ok' => false, 'error' => 'upstream board error'], $res->json(), "{$scenario}: {$which}");

                continue;
            }

            $writes++;
            $res->assertStatus(422);
            $error = (string) $res->json('error');
            $this->assertStringContainsString('(422)', $error, "{$scenario}: {$which}");
            $this->assertStringContainsString('`'.self::BOARD_422_FIELD.'`: The payload.origin field is invalid (access_token=[REDACTED]', $error, "{$scenario}: {$which}");
            $this->assertStringNotContainsString(self::BOARD_422_SECRET, $error, "{$scenario}: {$which}");
            $this->assertStringNotContainsString('upstream board error', $error, "{$scenario}: {$which}");
        }

        if (in_array($scenario, ['board_create_card', 'board_correct_card', 'board_take_card', 'board_comment_card', 'board_create_card raced duplicate collapsed'], true)) {
            $this->assertGreaterThan(0, $writes, "{$scenario}: the census never reached a write, so the relay arm was not exercised");
        }
    }

    /**
     * The presence witness beside the status: an unanswered call and a board 5xx are ONE refusal,
     * byte for byte, on the non-idempotent write the card#9459 warning is about. The operator's
     * half is the log line, which carries the transport's own text through the redaction primitive.
     */
    public function test_no_answer_on_the_comment_write_is_byte_for_byte_the_refusal_a_5xx_gets_and_only_redacted_text_is_logged(): void
    {
        Log::spy();
        $unanswered = false;
        $posts = 0;
        $fake = $this->commentFake(live: [$this->commentableCardRow()], postStatus: 503);
        Http::fake(function ($request) use ($fake, &$unanswered, &$posts) {
            if ($request->method() === 'POST') {
                $posts++;
                if ($unanswered) {
                    return Http::failedConnection('cURL error 28: Operation timed out after 15000 milliseconds for https://kanban.example.com/api/v3/tasks/42/comments.json?api_token=planted-not-a-credential')($request); // gitleaks:allow — synthetic value the scrubber must remove
                }
            }

            return $fake($request);
        });
        $call = ['tool' => 'board_comment_card', 'args' => ['card_id' => 42, 'content' => 'note']];

        $fiveHundred = $this->callTool($call);
        $unanswered = true;
        $noAnswer = $this->callTool($call);

        $this->assertSame(2, $posts, 'both calls must have reached the comment POST');
        $fiveHundred->assertStatus(502);
        $noAnswer->assertStatus(502)->assertJsonPath('ok', false);
        $this->assertSame($fiveHundred->getContent(), $noAnswer->getContent());
        $this->assertSame($fiveHundred->headers->get('Content-Type'), $noAnswer->headers->get('Content-Type'));
        $this->assertStringNotContainsString('planted-not-a-credential', (string) $noAnswer->getContent());

        Log::shouldHaveReceived('warning', [
            \Mockery::pattern('/^agent-tools: the board did not answer/'),
            \Mockery::on(fn (array $context): bool => $context['tool'] === 'board_comment_card'
                && str_contains($context['error'], 'cURL error 28')
                && ! str_contains($context['error'], 'planted-not-a-credential')),
        ]);
    }
}
