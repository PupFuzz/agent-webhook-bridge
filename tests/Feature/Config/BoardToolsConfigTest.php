<?php

namespace Tests\Feature\Config;

use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\BoardToolsConfig;
use App\Bridge\Support\ProcessIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FixedHomeProcessIdentity;
use Tests\TestCase;

/**
 * DL-217 default-ON (v7) truth table. Classification precedes parsing: an EXPLICIT
 * block (enabled: true) is fail-loud at load; a DEFAULT-class block (no enabled key,
 * or a non-array / non-bool one) NEVER throws — it either enables (when satisfiable)
 * or suppresses (enabled=false + suppressedReason, which bridge:check FAILs on).
 */
class BoardToolsConfigTest extends TestCase
{
    /**
     * An HTTP channel that carries a channel token — the default tools bearer.
     *
     * @var array<string, mixed>
     */
    private array $httpChannel = [
        'url' => 'http://127.0.0.1:8788',
        'auth' => ['token_path' => '/secrets/channel-token'],
    ];

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, mixed>|null  $channel
     */
    private function config(array $extra, ?array $channel = null): AgentConfig
    {
        $base = [
            'identity' => ['kanban_user_id' => 1],
            'subscriptions' => [],
        ];
        if ($channel !== null) {
            $base['channel'] = $channel;
        }

        return AgentConfig::fromArray('me', array_merge($base, $extra));
    }

    // ─── row 1: absent (PRESERVED, byte-identical) ───────────────────────────

    public function test_absent_board_tools_is_a_no_op(): void
    {
        $this->assertNull($this->config([])->boardTools);
    }

    // ─── row 2: enabled:false → disabled no-op ───────────────────────────────

    public function test_disabled_block_needs_no_scope_fields(): void
    {
        $bt = $this->config(['board_tools' => ['enabled' => false]])->boardTools;
        $this->assertNotNull($bt);
        $this->assertFalse($bt->enabled);
        $this->assertNull($bt->tokenPath);
        $this->assertNull($bt->suppressedReason);
    }

    // ─── row 3 / default-flip: default block on HTTP channel → ON, channel bearer ─

    public function test_default_block_on_http_channel_defaults_enabled_reusing_channel_token(): void
    {
        // transport: http is explicit here (DL-225 flipped the unset default to ssh) so
        // this still exercises the HTTP default-enabled channel-token-reuse path.
        $bt = $this->config(
            ['board_tools' => ['transport' => 'http', 'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55]],
            $this->httpChannel,
        )->boardTools;

        $this->assertNotNull($bt);
        $this->assertTrue($bt->enabled);
        $this->assertSame('/secrets/channel-token', $bt->tokenPath);
        $this->assertTrue($bt->bearerFromChannel);
        $this->assertNull($bt->suppressedReason);
        $this->assertSame(10, $bt->boardId);
        $this->assertSame(4, $bt->swimlaneId);
        $this->assertSame(55, $bt->createStageId);
    }

    // ─── row 4: default HTTP, no bearer → suppressed (INERT, not a throw) ─────

    public function test_default_block_http_no_bearer_suppresses_with_reason(): void
    {
        $bt = $this->config(
            ['board_tools' => ['transport' => 'http', 'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55]],
            ['url' => 'http://127.0.0.1:8788'],   // HTTP, but no channel token, no alias
        )->boardTools;

        $this->assertNotNull($bt);
        $this->assertFalse($bt->enabled);
        $this->assertNull($bt->tokenPath);
        $this->assertNotNull($bt->suppressedReason);
        $this->assertStringContainsString('no bearer', $bt->suppressedReason);
    }

    // ─── row 5: default block, no HTTP channel → suppressed (UDS never defaults on) ─

    public function test_default_block_without_http_channel_suppresses(): void
    {
        $bt = $this->config(
            ['board_tools' => ['transport' => 'http', 'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55]],
            // no channel block → no url, no token
        )->boardTools;

        $this->assertNotNull($bt);
        $this->assertFalse($bt->enabled);
        $this->assertStringContainsString('no channel token', (string) $bt->suppressedReason);
    }

    // ─── row 6: explicit enabled:true + alias → enabled, bearer = alias ───────

    public function test_enabled_block_parses_the_full_scope(): void
    {
        $bt = $this->config(['board_tools' => [
            'enabled' => true,
            'transport' => 'http',
            'auth' => ['token_path' => '/secrets/tools-token'],
            'board_id' => 10,
            'swimlane_id' => 4,
            'create_stage_id' => 55,
            'shared_swimlane_id' => 9,
            'coord_board_id' => 11,
            'address_tags' => ['repo:me'],
        ]])->boardTools;

        $this->assertNotNull($bt);
        $this->assertTrue($bt->enabled);
        $this->assertSame('/secrets/tools-token', $bt->tokenPath);
        $this->assertFalse($bt->bearerFromChannel);
        $this->assertSame(10, $bt->boardId);
        $this->assertSame(4, $bt->swimlaneId);
        $this->assertSame(55, $bt->createStageId);
        $this->assertSame(9, $bt->sharedSwimlaneId);
        $this->assertSame(11, $bt->coordBoardId);
        $this->assertSame(['repo:me'], $bt->addressTags);
    }

    public function test_alias_token_path_wins_over_channel_token(): void
    {
        $bt = $this->config(
            ['board_tools' => [
                'enabled' => true,
                'transport' => 'http',
                'auth' => ['token_path' => '/secrets/alias-token'],
                'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
            ]],
            $this->httpChannel,
        )->boardTools;

        $this->assertSame('/secrets/alias-token', $bt->tokenPath);   // alias honored FIRST
        $this->assertFalse($bt->bearerFromChannel);
    }

    public function test_alias_token_path_tilde_is_expanded(): void
    {
        $this->app->instance(ProcessIdentity::class, new FixedHomeProcessIdentity('/home/fixture'));
        $bt = $this->config(['board_tools' => [
            'enabled' => true,
            'transport' => 'http',
            'auth' => ['token_path' => '~/secrets/tools-token'],
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ]])->boardTools;

        $this->assertSame('/home/fixture/secrets/tools-token', $bt->tokenPath);
    }

    public function test_alias_token_path_tilde_with_no_home_throws_naming_the_setting(): void
    {
        $this->app->instance(ProcessIdentity::class, new FixedHomeProcessIdentity(null));
        $home = getenv('HOME');
        putenv('HOME');
        try {
            $this->config(['board_tools' => [
                'enabled' => true,
                'transport' => 'http',
                'auth' => ['token_path' => '~/secrets/tools-token'],
                'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
            ]]);
            $this->fail('expected a ConfigException');
        } catch (ConfigException $e) {
            $this->assertStringStartsWith('board_tools.auth.token_path starts with `~`', $e->getMessage());
        } finally {
            putenv($home === false ? 'HOME' : 'HOME='.$home);
        }
    }

    // ─── row 7: explicit enabled:true + no alias + HTTP channel token → channel bearer ─

    public function test_explicit_enabled_reuses_channel_token_when_no_alias(): void
    {
        $bt = $this->config(
            ['board_tools' => ['enabled' => true, 'transport' => 'http', 'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55]],
            $this->httpChannel,
        )->boardTools;

        $this->assertTrue($bt->enabled);
        $this->assertSame('/secrets/channel-token', $bt->tokenPath);
        $this->assertTrue($bt->bearerFromChannel);
    }

    // ─── row 8: explicit enabled:true, no alias, no HTTP channel → THROW ──────

    public function test_enabled_without_token_path_throws_at_load(): void
    {
        // requireBearer semantics (was requireTokenPath): an EXPLICIT enabled block
        // with no alias and no channel token to reuse is unsatisfiable → fail-loud.
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('no channel token exists to reuse');
        $this->config(['board_tools' => [
            'enabled' => true,
            'transport' => 'http',
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ]]);
    }

    // ─── row 12: explicit enabled:true, HTTP channel, no bearer → THROW ──────

    public function test_explicit_enabled_http_no_bearer_throws(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('no bearer');
        $this->config(
            ['board_tools' => ['enabled' => true, 'transport' => 'http', 'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55]],
            ['url' => 'http://127.0.0.1:8788'],   // HTTP, no token, no alias
        );
    }

    // ─── row 10a: explicit + incomplete scope → THROW ────────────────────────

    public function test_enabled_without_swimlane_throws_at_load(): void
    {
        $this->expectException(ConfigException::class);
        $this->config(['board_tools' => [
            'enabled' => true,
            'transport' => 'http',
            'auth' => ['token_path' => '/t'],
            'board_id' => 10, 'create_stage_id' => 55,
        ]]);
    }

    // ─── row 10b: default + incomplete scope → suppressed ────────────────────

    public function test_default_block_incomplete_scope_suppresses_with_reason(): void
    {
        $bt = $this->config(
            ['board_tools' => ['board_id' => 10, 'create_stage_id' => 55]],   // no swimlane_id
            $this->httpChannel,
        )->boardTools;

        $this->assertNotNull($bt);
        $this->assertFalse($bt->enabled);
        $this->assertStringContainsString('swimlane_id', (string) $bt->suppressedReason);
    }

    // ─── row 9 (v7 INVERSION): non-bool enabled → suppressed, NOT a throw ─────

    public function test_non_boolean_enabled_suppresses(): void
    {
        // v7 reclassifies a non-bool enabled from throw → suppress: a "false"-string
        // classifying as default-then-on would fail OPEN on a typo, so it suppresses.
        $bt = $this->config(['board_tools' => [
            'enabled' => 'true',
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ]], $this->httpChannel)->boardTools;

        $this->assertNotNull($bt);
        $this->assertFalse($bt->enabled);
        $this->assertStringContainsString('boolean', (string) $bt->suppressedReason);
    }

    public function test_bare_enabled_null_suppresses(): void
    {
        // bare `enabled:` → YAML null. array_key_exists discriminates absent (attempt)
        // from present-null (suppress); `??` would misclassify null as absent.
        $bt = $this->config(['board_tools' => [
            'enabled' => null,
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ]], $this->httpChannel)->boardTools;

        $this->assertNotNull($bt);
        $this->assertFalse($bt->enabled);
        $this->assertStringContainsString('boolean', (string) $bt->suppressedReason);
    }

    // ─── non-mapping block (v7 INVERSION): suppressed, NOT a throw ────────────

    public function test_non_mapping_block_suppresses(): void
    {
        $bt = $this->config(['board_tools' => 'yes'])->boardTools;

        $this->assertNotNull($bt);
        $this->assertFalse($bt->enabled);
        $this->assertStringContainsString('must be a mapping', (string) $bt->suppressedReason);
    }

    // ─── explicit-block malformations stay fail-loud (unchanged) ─────────────

    public function test_address_tags_without_coord_board_throws(): void
    {
        $this->expectException(ConfigException::class);
        $this->config(['board_tools' => [
            'enabled' => true,
            'transport' => 'http',
            'auth' => ['token_path' => '/t'],
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
            'address_tags' => ['repo:me'],
        ]]);
    }

    public function test_string_id_field_throws(): void
    {
        $this->expectException(ConfigException::class);
        $this->config(['board_tools' => [
            'enabled' => true,
            'transport' => 'http',
            'auth' => ['token_path' => '/t'],
            'board_id' => '10', 'swimlane_id' => 4, 'create_stage_id' => 55,
        ]]);
    }

    // ─── transport (card 4952) ───────────────────────────────────────────────

    public function test_transport_defaults_to_ssh_when_absent(): void
    {
        // DL-225 (v0.68.0) flipped the unset default from http → ssh. An absent
        // transport key now reads as ssh, and transportExplicit is false (the advisory
        // in bridge:check keys on that). An ssh block needs no bearer/channel, so this
        // enables even with an HTTP channel present.
        $bt = $this->config(
            ['board_tools' => ['board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55]],
            $this->httpChannel,
        )->boardTools;
        $this->assertSame('ssh', $bt->transport);
        $this->assertFalse($bt->transportExplicit);
        $this->assertTrue($bt->enabled);
    }

    public function test_transport_explicit_flag_is_true_when_key_present(): void
    {
        $http = $this->config(
            ['board_tools' => ['transport' => 'http', 'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55]],
            $this->httpChannel,
        )->boardTools;
        $this->assertSame('http', $http->transport);
        $this->assertTrue($http->transportExplicit);

        $ssh = $this->config(['board_tools' => [
            'transport' => 'ssh', 'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ]])->boardTools;
        $this->assertSame('ssh', $ssh->transport);
        $this->assertTrue($ssh->transportExplicit);
    }

    public function test_ssh_transport_enables_without_a_bearer_or_channel(): void
    {
        // ssh identity is the forced-command --agent — no bearer, no channel needed. A
        // default-class ssh block ENABLES even with no channel (unlike http, which
        // suppresses without a bearer).
        $bt = $this->config(['board_tools' => [
            'transport' => 'ssh', 'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ]])->boardTools;

        $this->assertNotNull($bt);
        $this->assertTrue($bt->enabled);
        $this->assertSame('ssh', $bt->transport);
        $this->assertNull($bt->tokenPath);
        $this->assertFalse($bt->bearerFromChannel);
        $this->assertNull($bt->suppressedReason);
    }

    public function test_ssh_transport_keeps_int_checks_fail_loud(): void
    {
        // The narrow-load-shape: ssh lifts ONLY the bearer — a bad board_id still throws.
        $this->expectException(ConfigException::class);
        $this->config(['board_tools' => [
            'enabled' => true, 'transport' => 'ssh', 'board_id' => 'x', 'swimlane_id' => 4, 'create_stage_id' => 55,
        ]]);
    }

    public function test_bad_transport_value_throws_on_explicit_path(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('transport');
        $this->config(['board_tools' => [
            'enabled' => true, 'transport' => 'grpc', 'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ]], $this->httpChannel);
    }

    public function test_bad_transport_value_suppresses_on_default_path(): void
    {
        $bt = $this->config(['board_tools' => [
            'transport' => 'grpc', 'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ]], $this->httpChannel)->boardTools;

        $this->assertNotNull($bt);
        $this->assertFalse($bt->enabled);
        $this->assertStringContainsString('transport', (string) $bt->suppressedReason);
    }

    // ─── description_max_bytes (DL-245) ──────────────────────────────────────

    public function test_description_max_bytes_defaults_when_absent(): void
    {
        $bt = $this->config(['board_tools' => [
            'transport' => 'ssh', 'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ]])->boardTools;

        $this->assertNotNull($bt);
        $this->assertSame(16384, $bt->descriptionMaxBytes);
        $this->assertSame(BoardToolsConfig::DEFAULT_DESCRIPTION_MAX_BYTES, $bt->descriptionMaxBytes);
    }

    public function test_description_max_bytes_is_read_from_the_block(): void
    {
        $bt = $this->config(['board_tools' => [
            'transport' => 'ssh', 'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
            'description_max_bytes' => 512,
        ]])->boardTools;

        $this->assertNotNull($bt);
        $this->assertSame(512, $bt->descriptionMaxBytes);
    }

    /**
     * A cap that cannot mean what it says must FAIL, not fall back to the default
     * (a silent fallback would read as honored). 0 and negatives would return every
     * description as an empty string flagged truncated; a non-int is the ordinary
     * malformation.
     *
     * @return array<string, array{0: mixed}>
     */
    public static function badDescriptionCaps(): array
    {
        return ['zero' => [0], 'negative' => [-1], 'string' => ['16384'], 'float' => [16384.0]];
    }

    #[DataProvider('badDescriptionCaps')]
    public function test_bad_description_max_bytes_throws_on_explicit_path(mixed $cap): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('description_max_bytes');
        $this->config(['board_tools' => [
            'enabled' => true, 'transport' => 'ssh', 'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
            'description_max_bytes' => $cap,
        ]]);
    }

    #[DataProvider('badDescriptionCaps')]
    public function test_bad_description_max_bytes_suppresses_on_default_path(mixed $cap): void
    {
        $bt = $this->config(['board_tools' => [
            'transport' => 'ssh', 'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
            'description_max_bytes' => $cap,
        ]])->boardTools;

        $this->assertNotNull($bt);
        $this->assertFalse($bt->enabled);
        $this->assertStringContainsString('description_max_bytes', (string) $bt->suppressedReason);
    }

    // ─── DR2-1 contradiction predicate: ssh + ANY auth key fails-closed ───────

    /**
     * The four `auth` shapes that must ALL trip the ssh contradiction (an ssh block
     * carries no bearer): bare `auth:` (null), `auth: {}`, `auth: {token_path: null}`,
     * and a real token_path.
     *
     * @return array<string, array{0: mixed}>
     */
    public static function sshAuthShapes(): array
    {
        return [
            'bare auth null' => [null],
            'empty auth map' => [[]],
            'auth token_path null' => [['token_path' => null]],
            'auth real token_path' => [['token_path' => '/secrets/tools-token']],
        ];
    }

    #[DataProvider('sshAuthShapes')]
    public function test_ssh_with_any_auth_key_throws_on_explicit_path(mixed $auth): void
    {
        $this->expectException(ConfigException::class);
        $this->config(['board_tools' => [
            'enabled' => true, 'transport' => 'ssh', 'auth' => $auth,
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ]]);
    }

    #[DataProvider('sshAuthShapes')]
    public function test_ssh_with_any_auth_key_suppresses_on_default_path(mixed $auth): void
    {
        $bt = $this->config(['board_tools' => [
            'transport' => 'ssh', 'auth' => $auth,
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ]])->boardTools;

        $this->assertNotNull($bt);
        $this->assertFalse($bt->enabled, 'an ssh+auth contradiction must not enable');
        $this->assertNull($bt->tokenPath);
        $this->assertNotNull($bt->suppressedReason);
    }

    #[DataProvider('sshAuthShapes')]
    public function test_http_with_the_same_auth_shapes_never_fires_the_ssh_rule(mixed $auth): void
    {
        // The contradiction is ssh-only: under http, these auth shapes keep their
        // existing behavior (bare/empty/null → fall through to the channel token; a
        // real token_path → that alias). None throws for the ssh reason.
        $bt = $this->config(
            ['board_tools' => [
                'enabled' => true, 'transport' => 'http', 'auth' => $auth,
                'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
            ]],
            $this->httpChannel,
        )->boardTools;

        $this->assertNotNull($bt);
        $this->assertTrue($bt->enabled);
        $this->assertSame('http', $bt->transport);
    }

    // ─── the fleet-outage regression: every default-class malformation LOADS ─
    // ─── (no throw) + carries a case-specific suppressedReason ───────────────

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>|null, 2: string}>
     */
    public static function defaultClassMalformations(): array
    {
        $http = ['url' => 'http://127.0.0.1:8788', 'auth' => ['token_path' => '/secrets/channel-token']];
        $scope = ['board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55];

        return [
            // null block + scalar block SHARE one path (non-array → "must be a mapping"),
            // kept as two inputs deliberately.
            'null block' => [['board_tools' => null], $http, 'must be a mapping'],
            'scalar block' => [['board_tools' => 'yes'], $http, 'must be a mapping'],
            'non-bool enabled' => [['board_tools' => array_merge(['enabled' => 'nope'], $scope)], $http, 'boolean'],
            'partial scope' => [['board_tools' => ['board_id' => 10, 'create_stage_id' => 55]], $http, 'swimlane_id'],
            // transport: http is explicit — under the DL-225 ssh default an unset block
            // needs no bearer and would enable; this case pins the HTTP no-bearer suppress.
            'no bearer' => [['board_tools' => array_merge(['transport' => 'http'], $scope)], ['url' => 'http://127.0.0.1:8788'], 'no bearer'],
            'bad optional int' => [['board_tools' => array_merge($scope, ['shared_swimlane_id' => 'x'])], $http, 'shared_swimlane_id'],
            'bad address_tags' => [['board_tools' => array_merge($scope, ['coord_board_id' => 11, 'address_tags' => 'x'])], $http, 'address_tags'],
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, mixed>|null  $channel
     */
    #[DataProvider('defaultClassMalformations')]
    public function test_default_class_malformation_loads_without_throwing_and_suppresses(array $extra, ?array $channel, string $expected): void
    {
        // The fleet-outage guarantee: a default-class malformation must NOT throw at
        // load (a throw reaches DispatchService via the all-or-nothing
        // SubscriptionRegistry → a 5xx storm for EVERY agent). It suppresses instead,
        // carrying a case-specific reason bridge:check renders as a FAIL.
        $bt = $this->config($extra, $channel)->boardTools;

        $this->assertNotNull($bt);
        $this->assertFalse($bt->enabled, 'a default-class malformation must not enable');
        $this->assertNull($bt->tokenPath);
        $this->assertNotNull($bt->suppressedReason);
        $this->assertStringContainsString($expected, $bt->suppressedReason);
    }

    // ─── row 3a (card#8973 / DL-360): the `retired` key ──────────────────────

    public function test_a_retired_block_is_a_no_op_that_keeps_the_operators_reason(): void
    {
        $bt = $this->config(['board_tools' => ['retired' => '2026-09-08 — seat decommissioned']], $this->httpChannel)->boardTools;

        $this->assertNotNull($bt);
        $this->assertFalse($bt->enabled);
        $this->assertSame('2026-09-08 — seat decommissioned', $bt->retiredReason);
        // ⛔ NOT SUPPRESSED, and the discriminator is load-bearing: `suppressedReason`
        // non-null means "a default-on block that could not satisfy itself", which
        // `BoardToolsSuppressedCheck` FAILs on and `NextSteps` reads as unfinished work. A
        // retirement is a DECISION, so it owes neither.
        $this->assertNull($bt->suppressedReason);
    }

    public function test_a_retired_block_beside_an_explicit_enabled_false_is_still_retired(): void
    {
        $bt = $this->config(['board_tools' => ['enabled' => false, 'retired' => '2026-09-08 — decommissioned']], $this->httpChannel)->boardTools;

        $this->assertNotNull($bt);
        $this->assertFalse($bt->enabled);
        $this->assertSame('2026-09-08 — decommissioned', $bt->retiredReason);
    }

    public function test_a_retired_block_beside_enabled_true_throws(): void
    {
        // Consistent with every other explicit-assertion malformation in this file: an
        // operator asserting both "this seat is live" and "this seat is retired" has written
        // config that cannot be satisfied, and guessing which half they meant is how a
        // decommission silently un-decommissions itself.
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('board_tools.retired contradicts enabled: true — remove one');

        $this->config(['board_tools' => [
            'enabled' => true, 'retired' => '2026-09-08 — decommissioned',
            'transport' => 'ssh', 'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ]], $this->httpChannel);
    }

    /**
     * ⭐ A MALFORMED `enabled` BEATS A `retired` KEY, and this is the arm the whole guard is
     * shaped around. `enabled: yes` is the exact typo the non-bool arm exists to catch —
     * symfony/yaml does not booleanize it — and a strict `enabled !== true` guard would let
     * it fall THROUGH to the retired arm, turning a typo into a durable tombstone that
     * silences the seat forever where today it suppresses and `bridge:check` FAILs.
     *
     * Presence and absence are pinned together: asserting only that it suppresses would pass
     * against an implementation that also recorded the retirement.
     */
    public function test_a_non_bool_enabled_suppresses_and_is_not_read_as_a_retirement(): void
    {
        $bt = $this->config(['board_tools' => [
            'enabled' => 'yes', 'retired' => '2026-09-08 — decommissioned',
            'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55,
        ]], $this->httpChannel)->boardTools;

        $this->assertNotNull($bt);
        $this->assertFalse($bt->enabled);
        $this->assertStringContainsString('boolean', (string) $bt->suppressedReason);
        $this->assertNull($bt->retiredReason, 'a non-bool `enabled` was read past and the typo became a durable tombstone');
    }

    public function test_a_malformed_retired_value_suppresses_fail_closed(): void
    {
        // Fail-closed, and the block is still PRESENT — so the lost-block leg stays silent
        // for this agent and the operator gets ONE failure to fix rather than a suppression
        // FAIL plus a LOST FAIL for one defect.
        $bt = $this->config(['board_tools' => ['retired' => '   ']], $this->httpChannel)->boardTools;

        $this->assertNotNull($bt);
        $this->assertFalse($bt->enabled);
        $this->assertNull($bt->retiredReason);
        $this->assertSame(
            'board_tools.retired must be a non-empty string naming the date and reason, e.g. "2026-09-08 — seat decommissioned" — default-on suppressed',
            $bt->suppressedReason,
        );
    }

    public function test_a_retired_block_is_not_in_the_enabled_subset(): void
    {
        // The subset `CheckCommand` derives, and every board-tools leg below the suppression
        // scan is bounded by — a retired seat must not appear in it, or the bearer, board
        // state and ssh planes would all start asking about a decommissioned agent.
        $configs = [
            $this->config(['board_tools' => ['retired' => '2026-09-08 — decommissioned']], $this->httpChannel),
            $this->config(['board_tools' => ['transport' => 'ssh', 'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55]]),
        ];

        $enabled = array_values(array_filter(
            $configs,
            fn (AgentConfig $c) => $c->boardTools !== null && $c->boardTools->enabled,
        ));

        $this->assertCount(1, $enabled);
        $this->assertSame('ssh', $enabled[0]->boardTools?->transport);
    }

    // ─── card#10567 B4: fleet_view and client_update.approval_required ─────────

    /**
     * @param  array<string, mixed>  $extra
     */
    private function sshBlock(array $extra, bool $explicit = true): array
    {
        return ['board_tools' => array_merge(['transport' => 'ssh', 'board_id' => 10, 'swimlane_id' => 4, 'create_stage_id' => 55], $explicit ? ['enabled' => true] : [], $extra)];
    }

    public function test_fleet_view_and_approval_default_to_false(): void
    {
        $bt = $this->config($this->sshBlock([]))->boardTools;

        $this->assertNotNull($bt);
        $this->assertFalse($bt->fleetView);
        $this->assertFalse($bt->clientUpdateApprovalRequired);
    }

    public function test_fleet_view_and_approval_parse_when_true(): void
    {
        $bt = $this->config($this->sshBlock(['fleet_view' => true, 'client_update' => ['approval_required' => true]]))->boardTools;

        $this->assertNotNull($bt);
        $this->assertTrue($bt->fleetView);
        $this->assertTrue($bt->clientUpdateApprovalRequired);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function malformedClientUpdateKeys(): array
    {
        return [
            'fleet_view as a yes string' => [['fleet_view' => 'yes'], 'board_tools.fleet_view must be true or false when set'],
            'fleet_view as 1' => [['fleet_view' => 1], 'board_tools.fleet_view must be true or false when set'],
            'client_update as a scalar' => [['client_update' => true], 'board_tools.client_update must be a mapping when set'],
            'approval_required as a string' => [['client_update' => ['approval_required' => 'true']], 'board_tools.client_update.approval_required must be true or false when set'],
        ];
    }

    /**
     * An explicit block fails loud on a malformed key, like every other malformation here…
     *
     * @param  array<string, mixed>  $extra
     */
    #[DataProvider('malformedClientUpdateKeys')]
    public function test_a_malformed_client_update_key_throws_on_an_explicit_block(array $extra, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);
        $this->config($this->sshBlock($extra));
    }

    /**
     * …and suppresses a default-class block, never reading a typo as either value.
     *
     * @param  array<string, mixed>  $extra
     */
    #[DataProvider('malformedClientUpdateKeys')]
    public function test_a_malformed_client_update_key_suppresses_a_default_block(array $extra, string $message): void
    {
        $bt = $this->config($this->sshBlock($extra, false))->boardTools;

        $this->assertNotNull($bt);
        $this->assertFalse($bt->enabled);
        $this->assertSame($message, $bt->suppressedReason);
    }
}
