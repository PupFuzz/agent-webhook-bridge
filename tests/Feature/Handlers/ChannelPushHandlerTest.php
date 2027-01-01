<?php

namespace Tests\Feature\Handlers;

use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Exceptions\HandlerException;
use App\Bridge\Handlers\ChannelPushHandler;
use App\Bridge\Support\AgentConfig;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use ReflectionClassConstant;
use Tests\Support\BundledChannelServer;
use Tests\Support\PastedTokenFixture;
use Tests\Support\TempPath;
use Tests\TestCase;

class ChannelPushHandlerTest extends TestCase
{
    private function agent(?string $channelSocket = null): AgentConfig
    {
        $raw = [
            'identity' => ['kanban_user_id' => 137],
            'subscriptions' => [],
        ];
        if ($channelSocket !== null) {
            $raw['channel'] = ['socket' => $channelSocket];
        }

        return AgentConfig::fromArray('prod-agent', $raw);
    }

    private function push(array $payload, ?string $channelSocket = null): void
    {
        (new ChannelPushHandler)->handle(
            ReactionTarget::make('channel_push', 'card-1', payload: $payload),
            $this->agent($channelSocket),
        );
    }

    /**
     * Calls $test with a directory and a real listening socket in it. Every send is answered by
     * a fake, so a refusal that is missing shows as a push that succeeds, not as another error.
     *
     * @param  callable(string $dir, string $socket): void  $test
     */
    private function withListeningSocket(callable $test): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);
        $dir = TempPath::unique('chan');
        File::makeDirectory($dir, 0o700);
        $socket = $dir.'/real.sock';
        $server = null;
        try {
            $server = stream_socket_server('unix://'.$socket, $errno, $errstr);
            $this->assertNotFalse($server, "failed to bind UDS: {$errstr}");
            $test($dir, $socket);
        } finally {
            if (is_resource($server)) {
                fclose($server);
            }
            File::deleteDirectory($dir);
        }
    }

    private function assertSocketRefused(string $message, string $socket, array $payload = []): void
    {
        try {
            $this->push(['socket' => $socket] + $payload);
        } catch (HandlerException $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return;
        }
        $this->fail("the handler pushed to {$socket} instead of refusing it");
    }

    public function test_reports_the_receipt_status_the_endpoint_declares(): void
    {
        // card#9172, canon #7 CHECK leg: the declaring end is the channel server, and the
        // bridge READS its declaration rather than restating a belief about it. The
        // shipped server answers `X-Channel-Delivery-Receipt: none` on its 202 — a 202
        // means the notification was written to the stdio transport and nothing more.
        Log::spy();
        Http::fake(['*' => Http::response('forwarded', 202, ['X-Channel-Delivery-Receipt' => 'none'])]);

        $this->push(['url' => 'http://localhost:8788/', 'kind' => 'new_card', 'subject_id' => '42']);

        Http::assertSent(fn ($request) => $request->url() === 'http://localhost:8788/');
        Log::shouldHaveReceived('info')->withArgs(
            fn (string $m, array $ctx) => str_contains($m, 'bridge channel_push: accepted by transport (unconfirmed)')
                && $ctx['target_id'] === 'card-1'
                && str_contains($ctx['endpoint_declares'], 'X-Channel-Delivery-Receipt: none')
        );
    }

    public function test_the_declared_value_is_scrubbed_and_bounded_before_it_is_logged(): void
    {
        // `$declared` is a header the ENDPOINT controls, and this line runs once per push
        // — the busiest operator-facing stream the bridge has. `SecretScrubber`'s own
        // docblock states the invariant: every surface putting text the bridge did not
        // compose into an operator-facing stream passes through it first. A raw header
        // reaching Log::info() breaks it, and an unbounded one turns each push into
        // whatever length the far end chose. This asserts the handler's call site only.
        Log::spy();
        $declared = 'Bearer sk-live-abcdefghijklmnopqrstuvwxyz0123456789 '.str_repeat('A', 500);
        Http::fake(['*' => Http::response('forwarded', 202, ['X-Channel-Delivery-Receipt' => $declared])]);

        $this->push(['url' => 'http://localhost:8788/', 'kind' => 'new_card', 'subject_id' => '42']);

        Log::shouldHaveReceived('info')->withArgs(function (string $m, array $ctx): bool {
            $logged = $ctx['endpoint_declares'];

            return str_contains($m, 'bridge channel_push: accepted by transport (unconfirmed)')
                // Bounded: the far end does not get to choose the line length.
                && mb_strlen($logged) <= 200
                // Scrubbed: the credential-shaped run is gone, and the header NAME still
                // reads, so the bound is not doing the redacting by accident.
                && ! str_contains($logged, 'sk-live-abcdefghijklmnopqrstuvwxyz0123456789')
                && str_contains($logged, 'X-Channel-Delivery-Receipt:');
        });
    }

    public function test_names_an_endpoint_that_declares_nothing_instead_of_assuming_for_it(): void
    {
        // THE OTHER HALF, and the one canon #7 calls NAME WHAT YOU CANNOT VERIFY: an
        // operator-supplied channel server that sends no declaration has told the bridge
        // nothing, and "no declaration" must not be rendered as either answer. Paired with
        // the case above so a fix that hard-codes one string for both reds here.
        Log::spy();
        Http::fake(['*' => Http::response('forwarded', 202)]);

        $this->push(['url' => 'http://localhost:8788/', 'kind' => 'new_card', 'subject_id' => '42']);

        Log::shouldHaveReceived('info')->withArgs(
            fn (string $m, array $ctx) => str_contains($m, 'bridge channel_push: accepted by transport (unconfirmed)')
                && str_contains($ctx['endpoint_declares'], 'declared nothing')
                && ! str_contains($ctx['endpoint_declares'], 'X-Channel-Delivery-Receipt: none')
        );
    }

    public function test_the_bundled_channel_server_sends_the_header_this_handler_parses(): void
    {
        // The bridge reads the far end's declaration (DL-370 Decision 4), but both ends write
        // the header NAME. Renamed on the server alone, the push still succeeds and the bridge
        // reports the shipped server as having "declared nothing".
        //
        // The name is taken by reflection, not retyped: a literal here would be a third copy
        // of the same string, and the assertion is that the name THIS HANDLER PARSES is the
        // one the shipped server sends.
        $header = (new ReflectionClassConstant(ChannelPushHandler::class, 'RECEIPT_HEADER'))->getValue();

        $this->assertIsString($header);
        $this->assertNotSame('', $header, 'the handler parses an empty header name, so the assertion below would pass on any file');
        // assertTrue over str_contains, not assertStringContainsString: the haystack is a
        // 50 KB source file and PHPUnit prints a failed haystack in full.
        $this->assertTrue(
            str_contains(BundledChannelServer::source(), "'{$header}'"),
            "the bundled channel server does not send the {$header} header this handler parses, so the bridge would report the server this repo SHIPS as having declared nothing — rename it on both ends or neither",
        );
    }

    public function test_both_socket_and_url_throws(): void
    {
        $this->withListeningSocket(function (string $dir, string $socket): void {
            config(['bridge.channel.allowed_socket_dir' => $dir]);
            $this->assertSocketRefused("exactly one of 'socket' or 'url', not both", $socket, ['url' => 'http://localhost:8788']);
        });
    }

    public function test_neither_and_no_default_throws(): void
    {
        $this->expectException(HandlerException::class);
        $this->push(['intent' => ['kind' => 'new_card']]);
    }

    public function test_missing_socket_parent_dir_names_the_uid_mismatch(): void
    {
        // DL-039: a channel.socket whose PARENT dir is gone is the classic
        // uid-mismatch-after-restore break (the path pins /run/user/<uid>). The
        // error must name it, not the misleading "start the channel server first".
        try {
            $this->push(['intent' => ['kind' => 'new_card']], '/run/user/999999/nonexistent-dir/x.sock');
            $this->fail('expected HandlerException');
        } catch (HandlerException $e) {
            $this->assertStringContainsString('parent dir', $e->getMessage());
            $this->assertStringContainsString('uid mismatch', $e->getMessage());
        }
    }

    public function test_missing_socket_with_existing_parent_dir_says_start_the_server(): void
    {
        // Parent dir exists but no socket → the server just isn't up; the message
        // must point there, NOT at a uid mismatch (DL-039).
        try {
            $this->push(['intent' => ['kind' => 'new_card']], sys_get_temp_dir().'/chan-absent-'.uniqid().'.sock');
            $this->fail('expected HandlerException');
        } catch (HandlerException $e) {
            $this->assertStringContainsString('start the channel server first', $e->getMessage());
            $this->assertStringNotContainsString('uid mismatch', $e->getMessage());
        }
    }

    public function test_classifier_socket_missing_parent_dir_uses_generic_message(): void
    {
        // A CLASSIFIER-supplied socket missing its parent dir must NOT be blamed on
        // a uid restore / channel.socket — that narrative only fits the operator's
        // agent socket (DL-039, canon #10 honest attribution).
        config(['bridge.channel.allowed_socket_dir' => '/run']);
        try {
            $this->push(['socket' => '/run/user/999999/nonexistent-dir/x.sock', 'intent' => ['kind' => 'new_card']]);
            $this->fail('expected HandlerException');
        } catch (HandlerException $e) {
            $this->assertStringContainsString('parent dir', $e->getMessage());
            $this->assertStringNotContainsString('uid mismatch', $e->getMessage());
            $this->assertStringNotContainsString('channel.socket', $e->getMessage());
        }
    }

    public function test_non_localhost_url_rejected_ssrf(): void
    {
        $this->expectException(HandlerException::class);
        $this->push(['url' => 'http://evil.example.com/steal']);
    }

    public function test_userinfo_url_rejected(): void
    {
        $this->expectException(HandlerException::class);
        $this->push(['url' => 'http://user:pass@localhost:8788/']);
    }

    public function test_https_url_rejected(): void
    {
        $this->expectException(HandlerException::class);
        $this->push(['url' => 'https://localhost:8788/']);
    }

    public function test_bad_method_rejected(): void
    {
        $this->expectException(HandlerException::class);
        $this->push(['url' => 'http://localhost:8788/', 'method' => 'DELETE']);
    }

    public function test_non_positive_timeout_rejected(): void
    {
        $this->expectException(HandlerException::class);
        $this->push(['url' => 'http://localhost:8788/', 'timeout_seconds' => 0]);
    }

    public function test_relative_socket_rejected(): void
    {
        $this->assertSocketRefused('is not a valid absolute path', 'relative/x.sock');
    }

    public function test_nonexistent_socket_rejected(): void
    {
        $this->withListeningSocket(function (string $dir): void {
            config(['bridge.channel.allowed_socket_dir' => $dir]);
            $this->assertSocketRefused('does not exist (start the channel server first)', $dir.'/absent.sock');
        });
    }

    public function test_classifier_socket_rejected_when_no_allowed_dir(): void
    {
        // DL-014: a classifier-supplied socket is fail-closed unless the operator
        // configures an allowed dir.
        config(['bridge.channel.allowed_socket_dir' => null]);
        $this->expectException(HandlerException::class);
        $this->expectExceptionMessageMatches('/allowed_socket_dir/');
        $this->push(['socket' => '/run/some/'.uniqid().'.sock']);
    }

    public function test_classifier_socket_outside_allowed_dir_rejected(): void
    {
        config(['bridge.channel.allowed_socket_dir' => '/run/agent-bridge']);
        $this->expectException(HandlerException::class);
        $this->expectExceptionMessageMatches('/outside the allowed dir/');
        $this->push(['socket' => '/run/other/'.uniqid().'.sock']);
    }

    /** card#11261 — a token pasted as BRIDGE_CHANNEL_ALLOWED_SOCKET_DIR is not in the refusal. */
    public function test_a_token_pasted_as_the_allowed_socket_dir_is_not_in_the_refusal(): void
    {
        $pasted = PastedTokenFixture::value();
        config(['bridge.channel.allowed_socket_dir' => $pasted]);

        try {
            $this->push(['socket' => '/run/other/'.uniqid().'.sock']);
            $this->fail('expected the handler to refuse');
        } catch (HandlerException $e) {
            $this->assertStringNotContainsString($pasted, $e->getMessage());
            $this->assertMatchesRegularExpression('/outside the allowed dir <a credential-shaped value, sha256:[0-9a-f]{8}>$/', $e->getMessage());
        }
    }

    public function test_classifier_socket_traversal_rejected(): void
    {
        // The path starts with the allowed dir and `..` leads out of it to a socket that exists,
        // so nothing after the `..` check refuses it.
        $this->withListeningSocket(function (string $dir): void {
            File::makeDirectory($dir.'/allowed');
            config(['bridge.channel.allowed_socket_dir' => $dir.'/allowed']);
            $this->assertSocketRefused("(no '..')", $dir.'/allowed/../real.sock');
        });
    }

    public function test_agent_config_socket_is_exempt_from_allowed_dir(): void
    {
        // No allowed_socket_dir set, but the socket comes from the AGENT's config
        // (operator-authored) → the DL-014 prefix gate is skipped; it fails later
        // at the does-not-exist check, NOT at the allowed_socket_dir gate.
        config(['bridge.channel.allowed_socket_dir' => null]);
        try {
            $this->push([], '/nonexistent/'.uniqid().'.sock');   // agent channel.socket
            $this->fail('expected HandlerException');
        } catch (HandlerException $e) {
            $this->assertStringNotContainsString('allowed_socket_dir', $e->getMessage());
            $this->assertStringContainsString('does not exist', $e->getMessage());
        }
    }

    public function test_regular_file_socket_rejected(): void
    {
        $this->withListeningSocket(function (string $dir): void {
            config(['bridge.channel.allowed_socket_dir' => $dir]);
            File::put($dir.'/file.sock', '');
            $this->assertSocketRefused('is not a Unix domain socket', $dir.'/file.sock');
        });
    }

    public function test_symlink_socket_rejected_toctou(): void
    {
        // The link leads to a real socket: its target could be swapped between check and connect.
        $this->withListeningSocket(function (string $dir, string $socket): void {
            config(['bridge.channel.allowed_socket_dir' => $dir]);
            symlink($socket, $dir.'/link.sock');
            $this->assertSocketRefused('must not be a symlink', $dir.'/link.sock');
        });
    }

    public function test_localhost_url_dispatch_sends_default_intent_envelope(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);

        $this->push(['url' => 'http://localhost:8788/', 'kind' => 'new_card', 'subject_id' => '42']);

        Http::assertSent(function ($request) {
            $body = $request->data();

            return $request->url() === 'http://localhost:8788/'
                && $request->method() === 'POST'
                // Default envelope wraps the payload-minus-handler-fields under "intent".
                && $body === ['intent' => ['kind' => 'new_card', 'subject_id' => '42']];
        });
    }

    public function test_explicit_body_passed_through(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);

        $this->push(['url' => 'http://localhost:8788/', 'body' => ['custom' => true]]);

        Http::assertSent(fn ($request) => $request->data() === ['custom' => true]);
    }

    public function test_falls_back_to_agent_channel_url_when_no_socket(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);

        $agent = AgentConfig::fromArray('prod-agent', [
            'identity' => ['kanban_user_id' => 137],
            'subscriptions' => [],
            'channel' => ['url' => 'http://127.0.0.1:8788/'],
        ]);

        // Payload carries neither socket nor url → falls back to channel.url.
        (new ChannelPushHandler)->handle(
            ReactionTarget::make('channel_push', '42', payload: ['kind' => 'new_card', 'subject_id' => '42']),
            $agent,
        );

        Http::assertSent(fn ($request) => $request->url() === 'http://127.0.0.1:8788/'
            && $request->data() === ['intent' => ['kind' => 'new_card', 'subject_id' => '42']]);
    }

    private function agentWithUrlAndToken(string $tokenPath): AgentConfig
    {
        return AgentConfig::fromArray('prod-agent', [
            'identity' => ['kanban_user_id' => 137],
            'subscriptions' => [],
            'channel' => ['url' => 'http://127.0.0.1:8789/', 'auth' => ['token_path' => $tokenPath]],
        ]);
    }

    public function test_config_token_attached_as_bearer_on_fallback_push(): void
    {
        Http::fake(['*' => Http::response('ok', 202)]);
        $tokenFile = tempnam(sys_get_temp_dir(), 'chtok');   // tempnam → 0600
        file_put_contents($tokenFile, "s3cr3t-value\n");     // trailing newline trimmed
        try {
            // Payload omits socket+url → endpoint AND auth come from agent config.
            (new ChannelPushHandler)->handle(
                ReactionTarget::make('channel_push', '42', payload: ['kind' => 'new_card', 'subject_id' => '42']),
                $this->agentWithUrlAndToken($tokenFile),
            );
            Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer s3cr3t-value')
                // Secret rides the header only — never the JSON body.
                && $request->data() === ['intent' => ['kind' => 'new_card', 'subject_id' => '42']]);
        } finally {
            @unlink($tokenFile);
        }
    }

    public function test_config_token_not_attached_to_classifier_supplied_url(): void
    {
        Http::fake(['*' => Http::response('ok', 202)]);
        $tokenFile = tempnam(sys_get_temp_dir(), 'chtok');
        file_put_contents($tokenFile, 'should-not-be-sent');
        try {
            // Payload sets its OWN url → not the agent-config endpoint, so the
            // agent's token must NOT ride along (it wasn't minted for this url).
            (new ChannelPushHandler)->handle(
                ReactionTarget::make('channel_push', '42', payload: ['url' => 'http://localhost:8788/', 'kind' => 'x']),
                $this->agentWithUrlAndToken($tokenFile),
            );
            Http::assertSent(fn ($request) => ! $request->hasHeader('Authorization'));
        } finally {
            @unlink($tokenFile);
        }
    }

    public function test_config_token_overrides_case_variant_payload_authorization(): void
    {
        Http::fake(['*' => Http::response('ok', 202)]);
        $tokenFile = tempnam(sys_get_temp_dir(), 'chtok');
        file_put_contents($tokenFile, 's3cr3t-value');
        try {
            // A classifier-emitted fallback target (no url/socket) that tries to
            // smuggle its own lowercase Authorization must NOT ride alongside the
            // config token — config auth is authoritative.
            (new ChannelPushHandler)->handle(
                ReactionTarget::make('channel_push', '42', payload: [
                    'kind' => 'x',
                    'headers' => ['authorization' => 'Bearer attacker'],
                ]),
                $this->agentWithUrlAndToken($tokenFile),
            );
            Http::assertSent(function ($request) {
                return $request->header('Authorization') === ['Bearer s3cr3t-value']
                    && ! str_contains(implode(',', $request->header('Authorization')), 'attacker');
            });
        } finally {
            @unlink($tokenFile);
        }
    }

    public function test_group_readable_token_file_rejected_fail_closed(): void
    {
        $tokenFile = tempnam(sys_get_temp_dir(), 'chtok');
        file_put_contents($tokenFile, 'secret');
        chmod($tokenFile, 0o640);   // group-readable → boundary defeated
        try {
            $this->expectException(HandlerException::class);
            (new ChannelPushHandler)->handle(
                ReactionTarget::make('channel_push', '42', payload: ['kind' => 'x']),
                $this->agentWithUrlAndToken($tokenFile),
            );
        } finally {
            @unlink($tokenFile);
        }
    }

    public function test_missing_token_file_rejected_fail_closed(): void
    {
        $this->expectException(HandlerException::class);
        (new ChannelPushHandler)->handle(
            ReactionTarget::make('channel_push', '42', payload: ['kind' => 'x']),
            $this->agentWithUrlAndToken('/nonexistent/'.uniqid().'.token'),
        );
    }

    public function test_non_array_body_rejected(): void
    {
        $this->expectException(HandlerException::class);
        $this->push(['url' => 'http://localhost:8788/', 'body' => 'not-an-object']);
    }

    public function test_list_body_rejected(): void
    {
        // The channel wire contract is a JSON object, not an array.
        $this->expectException(HandlerException::class);
        $this->push(['url' => 'http://localhost:8788/', 'body' => [1, 2, 3]]);
    }

    public function test_ipv6_and_uppercase_loopback_accepted(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);

        $this->push(['url' => 'http://[::1]:8788/', 'kind' => 'x']);
        $this->push(['url' => 'HTTP://LOCALHOST:8788/', 'kind' => 'x']);

        Http::assertSentCount(2);   // both normalize to the loopback whitelist
    }

    public function test_channel_socket_fallback_used_when_neither_key_present(): void
    {
        $this->withListeningSocket(function (string $dir, string $socket): void {
            $this->push(['kind' => 'new_card', 'subject_id' => '42'], channelSocket: $socket);
            Http::assertSent(fn ($request) => $request->data() === ['intent' => ['kind' => 'new_card', 'subject_id' => '42']]);
        });
    }
}
