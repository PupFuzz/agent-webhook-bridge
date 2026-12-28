<?php

namespace Tests\Feature\Webhook;

use App\Bridge\Http\WebhookRefusal;
use Closure;
use Illuminate\Http\Middleware\ValidatePostSize;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Every refused delivery leaves one log line naming its cause, and the line changes nothing the
 * sender sees. Lines are read both as log events (message and context) and from a real log file.
 */
class WebhookRefusalLogTest extends TestCase
{
    private const SECRET = 'the-secret-of-scope-5'; // gitleaks:allow — fake HMAC secret used only by these tests

    private const BODY_MARK = 'text-only-the-body-holds';

    private string $dir;

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/bridge-refusal-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/kanban');
        $this->putSecret('5', self::SECRET);

        config([
            'bridge.secret_dir' => $this->dir,
            'bridge.config_dir' => $this->dir,
            'logging.default' => 'single',
            'logging.channels.single.path' => $this->dir.'/bridge.log',
        ]);
        Log::listen(function (MessageLogged $event): void {
            $this->logged[] = $event;
        });
    }

    protected function tearDown(): void
    {
        chmod($this->dir.'/kanban', 0o700);
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function putSecret(string $scope, string $secret): void
    {
        $path = $this->dir.'/kanban/webhook-secret-scope-'.$scope;
        File::put($path, $secret);
        chmod($path, 0o600);
    }

    /** @param  array<string, mixed>  $overrides */
    private function body(array $overrides = []): string
    {
        return (string) json_encode($overrides + [
            'event' => 'task.moved',
            'board_id' => 5,
            'delivery_id' => 'delivery-1',
            'payload' => ['text' => self::BODY_MARK],
        ]);
    }

    private function signature(string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $body, self::SECRET);
    }

    /** @param  array<string, string>  $server */
    private function deliver(string $uri, ?string $body = null, ?string $signature = null, array $server = []): TestResponse
    {
        $body ??= $this->body();

        return $this->call('POST', $uri, [], [], [], $server + [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_KANBAN_SIGNATURE' => $signature ?? $this->signature($body),
        ], $body);
    }

    private function assertRefusedWith(TestResponse $response, int $status, string $body): void
    {
        $headers = $response->headers->all();
        unset($headers['date']);

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame($body, $response->getContent());
        $this->assertEquals([
            'content-type' => ['text/plain; charset=utf-8'],
            'cache-control' => ['no-cache, private'],
        ], $headers);
    }

    private function theOneLine(): MessageLogged
    {
        $this->assertCount(1, $this->logged);
        $this->assertCount(1, $this->fileLines());

        return $this->logged[0];
    }

    /** @return list<string> */
    private function fileLines(): array
    {
        return is_file($this->dir.'/bridge.log') ? (array) file($this->dir.'/bridge.log', FILE_IGNORE_NEW_LINES) : [];
    }

    private function skipWhenRoot(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('root reads every file');
        }
    }

    /**
     * @return iterable<string, array{0: Closure(self): TestResponse, 1: int, 2: string, 3: string, 4: ?string, 5: ?string}>
     */
    public static function refusals(): iterable
    {
        yield 'body over the cap' => [function (self $t) {
            config(['bridge.max_body_bytes' => 16]);

            return $t->deliver('/webhooks/kanban?b=5');
        }, 413, 'body_too_large', 'body_too_large', 'kanban', '5'];
        yield 'invalid provider' => [fn (self $t) => $t->deliver('/webhooks/Kan-ban?b=5'), 400, 'invalid_provider', 'invalid_provider', 'Kan-ban', '5'];
        yield 'unknown provider' => [fn (self $t) => $t->deliver('/webhooks/gitlab?b=5'), 400, 'unknown_provider', 'unknown_provider', 'gitlab', '5'];
        yield 'no scope' => [fn (self $t) => $t->deliver('/webhooks/kanban'), 400, 'invalid_scope', 'invalid_scope', 'kanban', null];
        yield 'malformed scope' => [fn (self $t) => $t->deliver('/webhooks/kanban?b=..%2Fetc'), 400, 'invalid_scope', 'invalid_scope', 'kanban', '../etc'];
        yield 'no secret dir' => [function (self $t) {
            config(['bridge.secret_dir' => null]);

            return $t->deliver('/webhooks/kanban?b=5');
        }, 500, 'config_secret_dir_missing', 'config_secret_dir_missing', 'kanban', '5'];
        yield 'relative secret dir' => [function (self $t) {
            config(['bridge.secret_dir' => 'relative/dir']);

            return $t->deliver('/webhooks/kanban?b=5');
        }, 500, 'config_secret_dir_not_absolute', 'config_secret_dir_not_absolute', 'kanban', '5'];
        yield 'secret readable by others' => [function (self $t) {
            chmod($t->dir.'/kanban/webhook-secret-scope-5', 0o644);

            return $t->deliver('/webhooks/kanban?b=5');
        }, 500, 'secret_perms_insecure', 'secret_perms_insecure', 'kanban', '5'];
        yield 'empty secret' => [function (self $t) {
            $t->putSecret('5', "  \n");

            return $t->deliver('/webhooks/kanban?b=5');
        }, 500, 'empty_secret_file', 'empty_secret_file', 'kanban', '5'];
        yield 'no secret for the scope' => [fn (self $t) => $t->deliver('/webhooks/kanban?b=999'), 401, 'unknown_scope', 'unknown_scope', 'kanban', '999'];
        yield 'secret the receiver cannot read' => [function (self $t) {
            $t->skipWhenRoot();
            chmod($t->dir.'/kanban/webhook-secret-scope-5', 0o000);

            return $t->deliver('/webhooks/kanban?b=5');
        }, 401, 'unknown_scope', 'secret_unreadable', 'kanban', '5'];
        yield 'secret directory the receiver cannot enter' => [function (self $t) {
            $t->skipWhenRoot();
            chmod($t->dir.'/kanban', 0o000);

            return $t->deliver('/webhooks/kanban?b=5');
        }, 401, 'unknown_scope', 'secret_not_visible', 'kanban', '5'];
        yield 'wrong signature' => [fn (self $t) => $t->deliver('/webhooks/kanban?b=5', null, 'sha256=deadbeef'), 401, 'sig_mismatch', 'sig_mismatch', 'kanban', '5'];
        yield 'invalid envelope' => [fn (self $t) => $t->deliver('/webhooks/kanban?b=5', '{"event":"task.moved"}'), 400, 'invalid_envelope', 'invalid_envelope', 'kanban', '5'];
        yield 'payload of another scope' => [fn (self $t) => $t->deliver('/webhooks/kanban?b=5', $t->body(['board_id' => 6])), 401, 'scope_mismatch', 'scope_mismatch', 'kanban', '5'];
    }

    #[DataProvider('refusals', validateArgumentCount: false)]
    public function test_a_refusal_logs_one_line_with_its_cause_and_answers_as_before(Closure $refuse, int $status, string $body, string $cause, ?string $provider, ?string $scope): void
    {
        $response = $refuse($this);

        $this->assertRefusedWith($response, $status, $body);
        $line = $this->theOneLine();
        $this->assertSame('warning', $line->level);
        $this->assertStringStartsWith("bridge receiver: {$status} {$cause} — ", $line->message);
        $this->assertSame($cause, $line->context['cause']);
        $this->assertSame($provider, $line->context['provider']);
        $this->assertSame($scope, $line->context['scope']);
        $this->assertSame(0, $line->context['suppressed']);
    }

    /** No secret, signature or body text, in the context or in the line the log file holds. */
    #[DataProvider('refusals', validateArgumentCount: false)]
    public function test_a_refusal_never_logs_the_secret_the_signature_or_the_body(Closure $refuse): void
    {
        $refuse($this);

        $line = $this->theOneLine();
        $text = $line->message.json_encode($line->context).implode('', $this->fileLines());
        foreach ([self::SECRET, self::BODY_MARK, 'task.moved', 'sha256', 'deadbeef', substr($this->signature($this->body()), 7)] as $private) {
            $this->assertStringNotContainsString($private, $text);
        }
    }

    public function test_an_invalid_envelope_logs_what_is_wrong_with_it(): void
    {
        $this->deliver('/webhooks/kanban?b=5', '{"event":"task.moved"}');

        $this->assertSame('missing_field:delivery_id', $this->theOneLine()->context['detail']);
    }

    /** The framework answers this one before a route is bound, so no bridge middleware sees it. */
    public function test_a_body_over_phps_post_max_size_is_logged(): void
    {
        $this->app->bind(ValidatePostSize::class, fn () => new class extends ValidatePostSize
        {
            protected function getPostMaxSize(): int
            {
                return 16;
            }
        });

        $this->deliver('/webhooks/kanban?b=5', null, null, ['CONTENT_LENGTH' => '999'])->assertStatus(413);

        $line = $this->theOneLine();
        $this->assertSame(
            ['cause' => 'post_max_size_exceeded', 'provider' => 'kanban', 'scope' => '5', 'event' => null, 'delivery' => null, 'bytes' => 999, 'suppressed' => 0],
            $line->context,
        );

        $this->call('POST', '/elsewhere', [], [], [], ['CONTENT_LENGTH' => '999'])->assertStatus(413);
        $this->assertCount(1, $this->logged);
    }

    public function test_a_line_break_in_a_senders_value_cannot_forge_a_second_line(): void
    {
        $forged = "x\n[2026-01-01 00:00:00] production.ERROR: forged\r\u{2028}\u{0085}\e[31m";

        $this->deliver('/webhooks/kan'.rawurlencode($forged).'ban?b=5'.rawurlencode($forged).'5', null, null, [
            'HTTP_X_GITHUB_EVENT' => $forged,
            'HTTP_X_GITHUB_DELIVERY' => $forged,
        ])->assertStatus(400);

        $context = $this->theOneLine()->context;
        foreach (['provider', 'scope', 'event', 'delivery'] as $key) {
            $this->assertStringContainsString('forged', $context[$key]);
            $this->assertDoesNotMatchRegularExpression('/[\p{Cc}\p{Zl}\p{Zp}]/u', $context[$key]);
        }
    }

    public function test_a_senders_value_is_cut_to_a_bound(): void
    {
        $this->deliver('/webhooks/kanban?b='.str_repeat('a', 5000))->assertStatus(401);

        $this->assertLessThan(300, strlen($this->theOneLine()->context['scope']));
    }

    public function test_a_flood_of_invented_scopes_shares_one_bounded_run_of_lines(): void
    {
        for ($i = 0; $i < WebhookRefusal::MAX_LINES + 7; $i++) {
            $this->assertRefusedWith($this->deliver("/webhooks/kanban?b=invented-{$i}"), 401, 'unknown_scope');
        }
        $this->assertCount(WebhookRefusal::MAX_LINES, $this->logged);

        $this->travel(WebhookRefusal::WINDOW_SECONDS + 1)->seconds();
        $this->deliver('/webhooks/kanban?b=invented');
        $this->deliver('/webhooks/kanban?b=invented');

        $this->assertCount(WebhookRefusal::MAX_LINES + 2, $this->logged);
        $this->assertSame(7, $this->logged[WebhookRefusal::MAX_LINES]->context['suppressed']);
        $this->assertSame(0, $this->logged[WebhookRefusal::MAX_LINES + 1]->context['suppressed']);
    }

    public function test_invented_providers_share_one_bounded_run_of_lines(): void
    {
        for ($i = 0; $i < WebhookRefusal::MAX_LINES + 3; $i++) {
            $this->deliver("/webhooks/invented{$i}?b=5")->assertStatus(400);
        }

        $this->assertCount(WebhookRefusal::MAX_LINES, $this->logged);
    }

    public function test_one_failing_subscription_does_not_use_up_anothers_lines(): void
    {
        $this->putSecret('6', 'another-secret');
        for ($i = 0; $i < WebhookRefusal::MAX_LINES + 1; $i++) {
            $this->deliver('/webhooks/kanban?b=5', null, 'sha256=deadbeef');
        }
        $this->deliver('/webhooks/kanban?b=6', null, 'sha256=deadbeef');

        $this->assertCount(WebhookRefusal::MAX_LINES + 1, $this->logged);
        $this->assertSame('6', $this->logged[WebhookRefusal::MAX_LINES]->context['scope']);
    }

    #[DataProvider('refusals', validateArgumentCount: false)]
    public function test_a_failing_log_leaves_the_answer_unchanged(Closure $refuse, int $status, string $body): void
    {
        Log::listen(fn () => throw new RuntimeException('the log is down'));

        $this->assertRefusedWith($refuse($this), $status, $body);
        $this->assertCount(1, $this->logged);
    }

    /** With no count there is no bound, so nothing is logged either. */
    #[DataProvider('refusals', validateArgumentCount: false)]
    public function test_a_failing_cache_leaves_the_answer_unchanged_and_logs_nothing(Closure $refuse, int $status, string $body): void
    {
        config(['cache.default' => 'file', 'cache.stores.file.path' => '/dev/null/cache']);

        $this->assertRefusedWith($refuse($this), $status, $body);
        $this->assertSame([], $this->logged);
    }

    public function test_a_cache_that_keeps_nothing_logs_nothing(): void
    {
        config(['cache.default' => 'none', 'cache.stores.none' => ['driver' => 'null']]);

        $this->assertRefusedWith($this->deliver('/webhooks/kanban?b=999'), 401, 'unknown_scope');
        $this->assertSame([], $this->logged);
    }

    /** The line is written once the sender has its answer, so logging cannot delay it. */
    public function test_the_line_is_written_after_the_response(): void
    {
        $linesBefore = null;
        $this->app->terminating(function () use (&$linesBefore): void {
            $linesBefore = count($this->logged);
        });

        $this->deliver('/webhooks/kanban?b=999');

        $this->assertSame(0, $linesBefore);
        $this->theOneLine();
    }
}
