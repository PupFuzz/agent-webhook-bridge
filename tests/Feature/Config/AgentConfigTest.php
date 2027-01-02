<?php

namespace Tests\Feature\Config;

use App\Bridge\Classifiers\EventDrivenClassifier;
use App\Bridge\Classifiers\InboxOnlyClassifier;
use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\PastedSecretShape;
use App\Bridge\Support\ProcessIdentity;
use App\Bridge\Support\RedactedErrorText;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FixedHomeProcessIdentity;
use Tests\Support\SetsProcessEnv;
use Tests\TestCase;

class AgentConfigTest extends TestCase
{
    use SetsProcessEnv;

    protected function tearDown(): void
    {
        $this->restoreProcessEnv();
        parent::tearDown();
    }

    private function removeEveryHome(): void
    {
        $this->app->instance(ProcessIdentity::class, new FixedHomeProcessIdentity(null));
        $this->setProcessEnv('HOME', null);
    }

    /**
     * v2 minimal config: the filename is the agent name (no identity.self), and
     * per-install endpoints (receiver / api base urls) are in config/bridge.php,
     * not here.
     *
     * @param  array<mixed>  $overrides
     * @return array<mixed>
     */
    private function raw(array $overrides = []): array
    {
        return array_replace_recursive([
            'identity' => ['github_user_id' => 137],
            'subscriptions' => [['provider' => 'kanban', 'scopes' => [5], 'event_filter' => ['task.*']]],
        ], $overrides);
    }

    /** @return array<string, array{string}> */
    public static function pastedPathSettings(): array
    {
        return [
            'channel.socket' => ['socket'],
            'channel.server_path' => ['server_path'],
        ];
    }

    /**
     * card#11261 — a bearer-shaped value pasted where a path belongs is refused (it is not an
     * absolute path) and the refusal prints a fingerprint of it, not the value. The positive
     * assertion is the fingerprint: an absence check alone would also pass a message that dropped
     * the value entirely.
     */
    #[DataProvider('pastedPathSettings')]
    public function test_a_token_pasted_as_a_channel_path_is_refused_as_a_fingerprint(string $key): void
    {
        $pasted = str_repeat('ab12', 16);

        try {
            AgentConfig::fromArray('prod-agent', $this->raw(['channel' => [$key => $pasted]]));
            $this->fail("channel.{$key} accepted a value that is not an absolute path");
        } catch (ConfigException $e) {
            $this->assertStringNotContainsString($pasted, $e->getMessage());
            $this->assertStringContainsString("channel.{$key} '".PastedSecretShape::displayPathSetting($pasted)."' must be an absolute path", $e->getMessage());
            $this->assertStringContainsString(PastedSecretShape::fingerprint($pasted), $e->getMessage());
            $this->assertStringNotContainsString($pasted, RedactedErrorText::of($e));
        }
    }

    public function test_a_real_channel_path_is_still_printed_as_written(): void
    {
        try {
            AgentConfig::fromArray('prod-agent', $this->raw(['channel' => ['socket' => 'rel/chan.sock']]));
            $this->fail('a relative socket was accepted');
        } catch (ConfigException $e) {
            $this->assertStringContainsString("channel.socket 'rel/chan.sock' must be an absolute path", $e->getMessage());
        }
    }

    public function test_parses_a_valid_config(): void
    {
        $cfg = AgentConfig::fromArray('prod-agent', $this->raw());

        $this->assertSame('prod-agent', $cfg->agentName);
        $this->assertSame(137, $cfg->identity->githubUserId);
        $this->assertNull($cfg->identity->retiredKanbanUserId);
        $this->assertCount(1, $cfg->subscriptions);
        $this->assertSame('kanban', $cfg->subscriptions[0]->provider);
        $this->assertSame('5', $cfg->subscriptions[0]->scopeId);
        $this->assertSame(['137'], $cfg->echoSuppression->treatAsEchoIds);   // auto-seeded from identity.github_user_id
        $this->assertSame(InboxOnlyClassifier::class, $cfg->classifierClass);  // default
        $this->assertNull($cfg->channel->socket);
        $this->assertNull($cfg->channel->url);
        $this->assertFalse($cfg->channel->routeIntents);
        $this->assertNull($cfg->channel->tokenPath);
        $this->assertTrue($cfg->surfaceSilentDropWarnings);
    }

    public function test_identity_ids_parsed(): void
    {
        $cfg = AgentConfig::fromArray('pm', $this->raw([
            'identity' => ['kanban_user_id' => 100, 'github_user_id' => 9001, 'github_login' => 'pm-bot'],
        ]));

        $this->assertSame(100, $cfg->identity->retiredKanbanUserId, 'parsed for bridge:check\'s migration rows alone (DL-450)');
        $this->assertSame(9001, $cfg->identity->githubUserId);
        $this->assertSame('pm-bot', $cfg->identity->githubLogin);
    }

    public function test_self_echo_ids_are_auto_seeded_from_identity(): void
    {
        // No echo_suppression block at all — the agent's own github id is still
        // suppressed (the operator never hand-lists self ids). The RETIRED kanban id is
        // not seeded: the agent's kanban id is the coord roster's, seeded at dispatch
        // for kanban events (DL-450; RosterAttributionTest).
        $cfg = AgentConfig::fromArray('pm', [
            'identity' => ['kanban_user_id' => 100, 'github_user_id' => 9001],
            'subscriptions' => [],
        ]);

        $this->assertEqualsCanonicalizing(['9001'], $cfg->echoSuppression->treatAsEchoIds);
    }

    public function test_explicit_echo_ids_union_with_self_ids(): void
    {
        $cfg = AgentConfig::fromArray('pm', $this->raw([
            'identity' => ['github_user_id' => 137],
            'echo_suppression' => ['treat_as_echo_ids' => ['50']],
        ]));

        $this->assertEqualsCanonicalizing(['50', '137'], $cfg->echoSuppression->treatAsEchoIds);
    }

    public function test_subscriptions_expand_multiple_scopes(): void
    {
        $cfg = AgentConfig::fromArray('a', $this->raw([
            'subscriptions' => [['provider' => 'kanban', 'scopes' => [5, 6, 7]]],
        ]));

        $this->assertCount(3, $cfg->subscriptions);
        $this->assertSame(['5', '6', '7'], array_map(fn ($s) => $s->scopeId, $cfg->subscriptions));
    }

    public function test_subscription_invalid_scope_throws(): void
    {
        $this->expectException(ConfigException::class);
        AgentConfig::fromArray('a', $this->raw([
            'subscriptions' => [['provider' => 'kanban', 'scopes' => ['../etc/passwd']]],
        ]));
    }

    public function test_subscription_invalid_provider_throws(): void
    {
        $this->expectException(ConfigException::class);
        AgentConfig::fromArray('a', $this->raw([
            'subscriptions' => [['provider' => 'GitLab', 'scopes' => [5]]],
        ]));
    }

    public function test_classifier_class_override_and_backslash_trim(): void
    {
        $cfg = AgentConfig::fromArray('a', $this->raw([
            'classifier' => ['class' => '\\'.EventDrivenClassifier::class],
        ]));

        $this->assertSame(EventDrivenClassifier::class, $cfg->classifierClass);
    }

    public function test_channel_socket_validated(): void
    {
        $cfg = AgentConfig::fromArray('a', $this->raw(['channel' => ['socket' => '/run/user/1000/x.sock']]));
        $this->assertSame('/run/user/1000/x.sock', $cfg->channel->socket);
    }

    public function test_channel_socket_relative_throws(): void
    {
        $this->expectException(ConfigException::class);
        AgentConfig::fromArray('a', $this->raw(['channel' => ['socket' => 'relative/x.sock']]));
    }

    public function test_channel_socket_expands_xdg_runtime_dir_token(): void
    {
        // DL-039: a uid-agnostic literal resolves to the concrete path the rest of
        // the pipeline stores, so the uid drops out of config (survives a restore).
        $this->setProcessEnv('XDG_RUNTIME_DIR', '/run/user/4242');
        $cfg = AgentConfig::fromArray('a', $this->raw(['channel' => ['socket' => '${XDG_RUNTIME_DIR}/agent-webhook-bridge-channel-x.sock']]));
        $this->assertSame('/run/user/4242/agent-webhook-bridge-channel-x.sock', $cfg->channel->socket);
    }

    public function test_channel_socket_xdg_token_falls_back_to_run_user_uid_when_env_unset(): void
    {
        // PHP-FPM usually doesn't inherit XDG_RUNTIME_DIR, so the bridge derives
        // /run/user/<uid> from the running uid — the robust resolution (DL-039).
        if (! function_exists('posix_getuid')) {
            $this->markTestSkipped('posix extension required');
        }
        $this->setProcessEnv('XDG_RUNTIME_DIR', null);
        $cfg = AgentConfig::fromArray('a', $this->raw(['channel' => ['socket' => '${XDG_RUNTIME_DIR}/x.sock']]));
        $this->assertSame('/run/user/'.posix_getuid().'/x.sock', $cfg->channel->socket);
    }

    public function test_channel_socket_expands_uid_token(): void
    {
        if (! function_exists('posix_getuid')) {
            $this->markTestSkipped('posix extension required');
        }
        $cfg = AgentConfig::fromArray('a', $this->raw(['channel' => ['socket' => '/run/user/${uid}/x.sock']]));
        $this->assertSame('/run/user/'.posix_getuid().'/x.sock', $cfg->channel->socket);
    }

    public function test_channel_socket_unrecognized_placeholder_throws(): void
    {
        // A typo'd token (e.g. ${XDG_RUNTIME} missing _DIR) fails closed at load,
        // not as a confusing literal-dir error at push time (DL-039). The path around the token
        // is absolute, so the absolute-path check does not refuse it.
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('unrecognized');
        AgentConfig::fromArray('a', $this->raw(['channel' => ['socket' => '/run/${XDG_RUNTIME}/x.sock']]));
    }

    /**
     * ⭐ REDACTED AT THE INTERPOLATION (card#8433, canon #20). `channel.url` exists for the
     * SSH-tunnelled remote-host case, which is exactly where an operator writes
     * `https://user:token@…`; the shape refusal quoted the whole value straight back.
     * ⛔ Both directions: the credential is gone AND the endpoint the operator has to go
     * and fix is still named.
     */
    public function test_a_refused_channel_url_is_redacted_but_still_identifiable(): void
    {
        $canary = 'CANARY8433SYNTHETICVALUE';

        try {
            AgentConfig::fromArray('a', $this->raw(['channel' => ['url' => 'https://svc:'.$canary.'@remote host:8787']]));
            $this->fail('a whitespace-bearing channel.url was accepted');
        } catch (ConfigException $e) {
            $this->assertStringNotContainsString($canary, $e->getMessage());
            $this->assertStringContainsString("channel.url 'https://***@remote host:8787'", $e->getMessage());
            $this->assertStringContainsString('no whitespace', $e->getMessage());
        }
    }

    public function test_channel_server_path_defaults_null(): void
    {
        // Absent ⇒ null; bridge:check does not run the snapshot legs and reports
        // them at severity `unvalidated` (DL-236) rather than inferring a path it
        // cannot read (DL-229).
        $cfg = AgentConfig::fromArray('a', $this->raw(['channel' => ['socket' => '/run/x.sock']]));
        $this->assertNull($cfg->channel->serverPath);
    }

    public function test_channel_server_path_directory_kept_as_is(): void
    {
        $cfg = AgentConfig::fromArray('a', $this->raw(['channel' => ['server_path' => '/opt/deploy/channel-servers']]));
        $this->assertSame('/opt/deploy/channel-servers', $cfg->channel->serverPath);
    }

    public function test_channel_server_path_entry_mjs_normalizes_to_its_directory(): void
    {
        $cfg = AgentConfig::fromArray('a', $this->raw([
            'channel' => ['server_path' => '/opt/deploy/channel-servers/agent-webhook-bridge-channel.mjs'],
        ]));
        $this->assertSame('/opt/deploy/channel-servers', $cfg->channel->serverPath);
    }

    public function test_channel_server_path_relative_throws(): void
    {
        $this->expectException(ConfigException::class);
        AgentConfig::fromArray('a', $this->raw(['channel' => ['server_path' => 'relative/channel-servers']]));
    }

    public function test_channel_server_path_with_dotdot_segment_throws(): void
    {
        $this->expectException(ConfigException::class);
        AgentConfig::fromArray('a', $this->raw(['channel' => ['server_path' => '/opt/deploy/../channel-servers']]));
    }

    public function test_channel_server_path_with_null_byte_throws(): void
    {
        $this->expectException(ConfigException::class);
        AgentConfig::fromArray('a', $this->raw(['channel' => ['server_path' => "/opt/deploy\x00/channel-servers"]]));
    }

    public function test_idle_nudge_seat_record_defaults_null(): void
    {
        $this->assertNull(AgentConfig::fromArray('a', $this->raw())->idleNudgeSeatRecord);
        $this->assertNull(AgentConfig::fromArray('a', $this->raw(['idle_nudge' => null]))->idleNudgeSeatRecord);
        $this->assertNull(AgentConfig::fromArray('a', $this->raw(['idle_nudge' => []]))->idleNudgeSeatRecord);
    }

    public function test_idle_nudge_seat_record_absolute_path_kept(): void
    {
        $cfg = AgentConfig::fromArray('a', $this->raw(['idle_nudge' => ['seat_record' => '/home/seat/.cache/coord/pm-lane-wake-offer.json']]));
        $this->assertSame('/home/seat/.cache/coord/pm-lane-wake-offer.json', $cfg->idleNudgeSeatRecord);
    }

    public function test_idle_nudge_seat_record_tilde_is_kept_as_declared_not_expanded_at_load(): void
    {
        $cfg = AgentConfig::fromArray('a', $this->raw(['idle_nudge' => ['seat_record' => '~/.cache/coord/pm-lane-wake-offer.json']]));
        $this->assertSame('~/.cache/coord/pm-lane-wake-offer.json', $cfg->idleNudgeSeatRecord);
    }

    /**
     * The webhook receiver loads this YAML too, and a YAML that does not load fails every
     * delivery, so a process with no home must still load it.
     */
    public function test_idle_nudge_seat_record_tilde_loads_in_a_process_with_no_home(): void
    {
        $this->removeEveryHome();
        $cfg = AgentConfig::fromArray('a', $this->raw(['idle_nudge' => ['seat_record' => '~/.cache/coord/pm-lane-wake-offer.json']]));
        $this->assertSame('~/.cache/coord/pm-lane-wake-offer.json', $cfg->idleNudgeSeatRecord);
    }

    /** @return array<string, array{mixed}> */
    public static function badSeatRecords(): array
    {
        return [
            'relative' => ['.cache/coord/pm-lane-wake-offer.json'],
            'bare tilde' => ['~'],
            'another user\'s tilde' => ['~seat/.cache/coord/pm-lane-wake-offer.json'],
            'tilde with a dotdot segment' => ['~/../seat/offer.json'],
            'dotdot segment' => ['/home/seat/../other/offer.json'],
            'null byte' => ["/home/seat\x00/offer.json"],
            'empty' => ['  '],
            'not a string' => [['/home/seat/offer.json']],
            'a number' => [42],
        ];
    }

    #[DataProvider('badSeatRecords')]
    public function test_idle_nudge_seat_record_malformed_throws(mixed $value): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('idle_nudge.seat_record');
        AgentConfig::fromArray('a', $this->raw(['idle_nudge' => ['seat_record' => $value]]));
    }

    public function test_idle_nudge_seat_agent_defaults_null(): void
    {
        $this->assertNull(AgentConfig::fromArray('a', $this->raw())->idleNudgeSeatAgent);
        $this->assertNull(AgentConfig::fromArray('a', $this->raw(['idle_nudge' => ['seat_record' => '/home/seat/offer.json']]))->idleNudgeSeatAgent);
    }

    public function test_idle_nudge_seat_agent_is_kept(): void
    {
        $cfg = AgentConfig::fromArray('kanban-solo', $this->raw(['idle_nudge' => ['seat_record' => '/home/seat/offer.json', 'seat_agent' => 'kanban']]));
        $this->assertSame('kanban', $cfg->idleNudgeSeatAgent);
    }

    /**
     * One whitespace rule for the section: a quoted value padded by accident is trimmed, never a
     * load failure — which would fail every delivery — nor a value the compare can only miss.
     */
    public function test_idle_nudge_padded_seat_record_and_seat_agent_are_both_trimmed(): void
    {
        $cfg = AgentConfig::fromArray('kanban-solo', $this->raw(['idle_nudge' => ['seat_record' => ' /home/seat/offer.json ', 'seat_agent' => " kanban\t"]]));
        $this->assertSame('/home/seat/offer.json', $cfg->idleNudgeSeatRecord);
        $this->assertSame('kanban', $cfg->idleNudgeSeatAgent);
    }

    /** @return array<string, array{mixed}> */
    public static function badSeatAgents(): array
    {
        return [
            'empty' => [''],
            'blank' => ['  '],
            'not a string' => [['kanban']],
            'a number' => [42],
            'a boolean' => [true],
        ];
    }

    #[DataProvider('badSeatAgents')]
    public function test_idle_nudge_seat_agent_malformed_throws(mixed $value): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('idle_nudge.seat_agent');
        AgentConfig::fromArray('a', $this->raw(['idle_nudge' => ['seat_record' => '/home/seat/offer.json', 'seat_agent' => $value]]));
    }

    public function test_idle_nudge_seat_agent_without_a_seat_record_is_warned_not_fatal(): void
    {
        Log::spy();
        $cfg = AgentConfig::fromArray('a', $this->raw(['idle_nudge' => ['seat_agent' => 'kanban']]));

        $this->assertNull($cfg->idleNudgeSeatRecord);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, 'idle_nudge.seat_agent')
            && str_contains($message, 'has no effect without idle_nudge.seat_record'));
    }

    public function test_idle_nudge_seat_id_is_trimmed_and_defaults_null(): void
    {
        $this->assertNull(AgentConfig::fromArray('a', $this->raw())->idleNudgeSeatId);
        $this->assertSame('seat-9', AgentConfig::fromArray('a', $this->raw(['idle_nudge' => ['seat_id' => ' seat-9 ']]))->idleNudgeSeatId);
    }

    #[DataProvider('badSeatAgents')]
    public function test_idle_nudge_seat_id_malformed_throws(mixed $value): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('idle_nudge.seat_id');
        AgentConfig::fromArray('a', $this->raw(['idle_nudge' => ['seat_id' => $value]]));
    }

    public function test_idle_nudge_seat_id_beside_a_seat_record_is_warned_not_fatal(): void
    {
        Log::spy();
        AgentConfig::fromArray('a', $this->raw(['idle_nudge' => ['seat_record' => '/home/seat/offer.json', 'seat_id' => 'seat-9']]));

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, 'idle_nudge.seat_id has no effect beside idle_nudge.seat_record'));
    }

    public function test_idle_nudge_section_must_be_a_mapping(): void
    {
        $this->expectException(ConfigException::class);
        AgentConfig::fromArray('a', $this->raw(['idle_nudge' => '/home/seat/offer.json']));
    }

    public function test_idle_nudge_is_a_known_top_level_key(): void
    {
        Log::spy();
        AgentConfig::fromArray('a', $this->raw(['idle_nudge' => ['seat_record' => '/home/seat/offer.json']]));

        Log::shouldNotHaveReceived('warning');
    }

    public function test_channel_url_parsed(): void
    {
        $cfg = AgentConfig::fromArray('a', $this->raw(['channel' => ['url' => 'http://127.0.0.1:8788/']]));
        $this->assertSame('http://127.0.0.1:8788/', $cfg->channel->url);
        $this->assertNull($cfg->channel->socket);
    }

    public function test_channel_url_with_whitespace_throws(): void
    {
        $this->expectException(ConfigException::class);
        AgentConfig::fromArray('a', $this->raw(['channel' => ['url' => 'http://127.0.0.1 :8788/']]));
    }

    public function test_channel_socket_and_url_mutually_exclusive_throws(): void
    {
        $this->expectException(ConfigException::class);
        AgentConfig::fromArray('a', $this->raw(['channel' => ['socket' => '/run/x.sock', 'url' => 'http://127.0.0.1:8788/']]));
    }

    public function test_channel_route_intents_defaults_false(): void
    {
        $cfg = AgentConfig::fromArray('a', $this->raw());
        $this->assertFalse($cfg->channel->routeIntents);
    }

    public function test_channel_route_intents_parsed_with_socket(): void
    {
        $cfg = AgentConfig::fromArray('a', $this->raw(['channel' => ['socket' => '/run/user/1000/x.sock', 'route_intents' => true]]));
        $this->assertTrue($cfg->channel->routeIntents);
    }

    public function test_channel_auth_token_path_parsed_and_expanded(): void
    {
        $this->app->instance(ProcessIdentity::class, new FixedHomeProcessIdentity('/home/fixture'));
        $cfg = AgentConfig::fromArray('a', $this->raw(['channel' => [
            'url' => 'http://127.0.0.1:8789/',
            'auth' => ['token_path' => '~/secrets/channel-token'],
        ]]));
        $this->assertSame('/home/fixture/secrets/channel-token', $cfg->channel->tokenPath);
    }

    public function test_channel_auth_token_path_tilde_with_no_home_throws_naming_the_setting(): void
    {
        $this->removeEveryHome();
        try {
            AgentConfig::fromArray('a', $this->raw(['channel' => [
                'url' => 'http://127.0.0.1:8789/',
                'auth' => ['token_path' => '~/secrets/channel-token'],
            ]]));
            $this->fail('expected a ConfigException');
        } catch (ConfigException $e) {
            $this->assertStringStartsWith('channel.auth.token_path starts with `~`', $e->getMessage());
        }
    }

    public function test_channel_auth_token_path_empty_throws(): void
    {
        $this->expectException(ConfigException::class);
        AgentConfig::fromArray('a', $this->raw(['channel' => ['url' => 'http://127.0.0.1:8789/', 'auth' => ['token_path' => '']]]));
    }

    public function test_channel_auth_non_mapping_throws(): void
    {
        $this->expectException(ConfigException::class);
        AgentConfig::fromArray('a', $this->raw(['channel' => ['url' => 'http://127.0.0.1:8789/', 'auth' => 'nope']]));
    }

    public function test_channel_auth_token_path_requires_url_not_socket(): void
    {
        // A Bearer token is for the HTTP transport; a UDS uses filesystem perms.
        $this->expectException(ConfigException::class);
        AgentConfig::fromArray('a', $this->raw(['channel' => [
            'socket' => '/run/user/1000/x.sock',
            'auth' => ['token_path' => '~/secrets/channel-token'],
        ]]));
    }

    public function test_channel_route_intents_non_bool_throws(): void
    {
        $this->expectException(ConfigException::class);
        AgentConfig::fromArray('a', $this->raw(['channel' => ['socket' => '/run/x.sock', 'route_intents' => 'yes']]));
    }

    public function test_channel_route_intents_without_target_throws(): void
    {
        $this->expectException(ConfigException::class);
        AgentConfig::fromArray('a', $this->raw(['channel' => ['route_intents' => true]]));
    }

    public function test_token_path_convention_and_override(): void
    {
        $cfg = AgentConfig::fromArray('pm', $this->raw());
        $this->assertSame('/secrets/kanban/token', $cfg->tokenPath('/secrets', 'kanban'));

        $overridden = AgentConfig::fromArray('pm', $this->raw(['api' => ['kanban' => ['token_path' => '/custom/tok']]]));
        $this->assertSame('/custom/tok', $overridden->tokenPath('/secrets', 'kanban'));
    }

    public function test_api_token_path_tilde_is_expanded(): void
    {
        $this->app->instance(ProcessIdentity::class, new FixedHomeProcessIdentity('/home/fixture'));
        $cfg = AgentConfig::fromArray('pm', $this->raw(['api' => ['kanban' => ['token_path' => '~/secrets/kanban-token']]]));
        $this->assertSame('/home/fixture/secrets/kanban-token', $cfg->tokenPath('/secrets', 'kanban'));
    }

    public function test_api_token_path_tilde_with_no_home_throws_naming_the_setting(): void
    {
        $this->removeEveryHome();
        try {
            AgentConfig::fromArray('pm', $this->raw(['api' => ['kanban' => ['token_path' => '~/secrets/kanban-token']]]));
            $this->fail('expected a ConfigException');
        } catch (ConfigException $e) {
            $this->assertStringStartsWith('api.kanban.token_path starts with `~`', $e->getMessage());
        }
    }

    public function test_surface_silent_drop_warnings_bool(): void
    {
        $cfg = AgentConfig::fromArray('a', $this->raw(['surface' => ['silent_drop_warnings' => false]]));
        $this->assertFalse($cfg->surfaceSilentDropWarnings);
    }

    public function test_surface_silent_drop_warnings_non_bool_throws(): void
    {
        $this->expectException(ConfigException::class);
        AgentConfig::fromArray('a', $this->raw(['surface' => ['silent_drop_warnings' => 'yes']]));
    }

    public function test_surface_inbox_reader_defaults_to_true(): void
    {
        $this->assertTrue(AgentConfig::fromArray('a', $this->raw([]))->surfaceInboxReader);
    }

    public function test_surface_inbox_reader_false_is_read(): void
    {
        $cfg = AgentConfig::fromArray('a', $this->raw(['surface' => ['inbox_reader' => false]]));
        $this->assertFalse($cfg->surfaceInboxReader);
    }

    public function test_surface_inbox_reader_non_bool_throws(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('surface.inbox_reader must be a boolean');
        AgentConfig::fromArray('a', $this->raw(['surface' => ['inbox_reader' => 'none']]));
    }

    public function test_non_mapping_classifier_section_throws(): void
    {
        // A plausible typo: `classifier: SomeName` instead of `{class: SomeName}`.
        // The strict-mapping message names the bare top-level key (no prefix).
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('classifier must be a mapping');
        AgentConfig::fromArray('a', $this->raw(['classifier' => 'SomeClassName']));
    }

    public function test_non_mapping_surface_section_throws(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('surface must be a mapping');
        AgentConfig::fromArray('a', $this->raw(['surface' => 'yes']));
    }

    public function test_non_mapping_channel_section_throws(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('channel must be a mapping');
        AgentConfig::fromArray('a', $this->raw(['channel' => 'notamap']));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function wronglyTypedLimitsAndKeys(): array
    {
        return [
            'treat_as_signal: one name' => [['echo_suppression' => ['treat_as_signal' => 'peer']], 'echo_suppression.treat_as_signal must be a list'],
            'treat_as_signal: a mapping' => [['echo_suppression' => ['treat_as_signal' => ['peer' => true]]], 'echo_suppression.treat_as_signal must be a list'],
            'treat_as_signal: false' => [['echo_suppression' => ['treat_as_signal' => false]], 'echo_suppression.treat_as_signal must be a list'],
            'treat_as_signal: a nested list' => [['echo_suppression' => ['treat_as_signal' => [['peer']]]], 'echo_suppression.treat_as_signal entries must be names or ids'],
            'treat_as_echo: one name' => [['echo_suppression' => ['treat_as_echo' => 'peer']], 'echo_suppression.treat_as_echo must be a list'],
            'treat_as_echo: an empty entry' => [['echo_suppression' => ['treat_as_echo' => [null]]], 'echo_suppression.treat_as_echo entries must be names or ids'],
            'treat_as_echo_ids: one id' => [['echo_suppression' => ['treat_as_echo_ids' => 42]], 'echo_suppression.treat_as_echo_ids must be a list'],
            'echo_suppression: a string' => [['echo_suppression' => 'peer'], 'echo_suppression must be a mapping'],
            'echo_suppression: a list' => [['echo_suppression' => [['treat_as_signal' => ['peer']]]], 'echo_suppression must be a mapping, not a list'],
            'identity: a string' => [['identity' => 'oops'], 'identity must be a mapping'],
            'api: a string' => [['api' => '/srv/token'], 'api must be a mapping'],
            'api.kanban: a path' => [['api' => ['kanban' => '/srv/token']], 'api.kanban must be a mapping'],
            'api.kanban.token_path: a list' => [['api' => ['kanban' => ['token_path' => ['/srv/token']]]], 'api.kanban.token_path must be a path'],
            'api.kanban.token_path: a number' => [['api' => ['kanban' => ['token_path' => 7]]], 'api.kanban.token_path must be a path'],
        ];
    }

    /** @param  array<string, mixed>  $section */
    #[DataProvider('wronglyTypedLimitsAndKeys')]
    public function test_a_wrongly_typed_limit_or_key_is_refused_by_name(array $section, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);
        AgentConfig::fromArray('a', array_replace($this->raw(), $section));
    }

    public function test_a_limit_or_key_without_a_value_reads_as_absent(): void
    {
        $cfg = AgentConfig::fromArray('a', array_replace($this->raw(), [
            'identity' => null,
            'echo_suppression' => ['treat_as_signal' => null, 'treat_as_echo' => []],
            'api' => ['kanban' => null, 'github' => ['token_path' => '']],
        ]));

        $this->assertNull($cfg->identity->githubUserId);
        $this->assertSame([], $cfg->echoSuppression->treatAsSignal);
        $this->assertSame([], $cfg->tokenPathOverrides);
    }

    public function test_unquoted_numbers_in_an_echo_list_are_read_as_text(): void
    {
        $cfg = AgentConfig::fromArray('a', array_replace($this->raw(), ['echo_suppression' => ['treat_as_echo_ids' => [42, '43']]]));

        $this->assertSame(['42', '43', '137'], $cfg->echoSuppression->treatAsEchoIds);
    }

    public function test_unknown_top_level_key_warns(): void
    {
        Log::spy();
        AgentConfig::fromArray('prod-agent', $this->raw(['identitiy' => ['kanban_user_id' => 1]]));

        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $msg) => str_contains($msg, 'identitiy') && str_contains($msg, 'unknown top-level key')
        )->once();
    }

    public function test_load_reads_yaml_file(): void
    {
        $dir = sys_get_temp_dir().'/agentcfg-'.uniqid();
        File::ensureDirectoryExists($dir);
        File::put($dir.'/prod-agent.yml', <<<'YAML'
        identity:
          kanban_user_id: 137
        subscriptions:
          - provider: kanban
            scopes: [5]
        YAML);

        $cfg = AgentConfig::load('prod-agent', $dir);
        $this->assertSame('prod-agent', $cfg->agentName);
        $this->assertSame(137, $cfg->identity->retiredKanbanUserId);
        $this->assertSame('5', $cfg->subscriptions[0]->scopeId);

        File::deleteDirectory($dir);
    }

    public function test_load_missing_file_throws(): void
    {
        // Absent by construction, not by luck: the shared temp root is
        // world-writable, so a co-tenant's nope.yml would be found and parsed.
        $dir = sys_get_temp_dir().'/agentcfg-'.uniqid();
        File::ensureDirectoryExists($dir);

        try {
            $this->expectException(ConfigException::class);
            $this->expectExceptionMessage('config file not found');
            AgentConfig::load('nope', $dir);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_load_invalid_yaml_throws(): void
    {
        $dir = sys_get_temp_dir().'/agentcfg-'.uniqid();
        File::ensureDirectoryExists($dir);
        File::put($dir.'/bad.yml', "identity:\n  kanban_user_id: 1\n :\n  - broken: [unclosed");

        try {
            $this->expectException(ConfigException::class);
            AgentConfig::load('bad', $dir);
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
