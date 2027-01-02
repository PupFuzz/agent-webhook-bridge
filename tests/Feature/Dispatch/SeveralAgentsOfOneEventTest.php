<?php

namespace Tests\Feature\Dispatch;

use App\Bridge\Classifiers\GitHubPrCardMoveClassifier;
use App\Bridge\Dispatch\OnceLedger;
use App\Bridge\Support\ClassifierResolver;
use App\Models\AgentDispatch;
use App\Models\WebhookEvent;
use App\Models\WritebackOwedWrite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\LogIntentClassifier;
use Tests\Fixtures\OwedWriteProbeClassifier;
use Tests\Support\KanbanCardStub;
use Tests\Support\PreloadStub;
use Tests\Support\PullRequestRepos;
use Tests\Support\ScopeLookupStub;
use Tests\TestCase;

/**
 * One GitHub event, sent through the webhook route, for several agents of one repository. Agents
 * run in the order of their file names: `a-writer` moves card 5, `b-reader` gets an inbox entry
 * and a push.
 */
class SeveralAgentsOfOneEventTest extends TestCase
{
    use RefreshDatabase;

    private const SEAT_URL = 'http://127.0.0.1:9931/';

    private string $dir;

    /** @var list<int> the statuses the next moves of card 5 are refused with */
    private array $failures = [];

    protected function setUp(): void
    {
        parent::setUp();
        ClassifierResolver::flush();
        $this->dir = sys_get_temp_dir().'/several-agents-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::ensureDirectoryExists($this->dir.'/github');
        File::put($this->dir.'/github/webhook-secret-scope-owner%2Frepo', 'hook-secret');
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');
        foreach (File::allFiles($this->dir) as $file) {
            chmod($file->getPathname(), 0o600);
        }
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['opened' => 50, 'merged' => 52]]],
        ]));
        config([
            'bridge.secret_dir' => $this->dir,
            'bridge.config_dir' => $this->dir,
            'bridge.state_dir' => $this->dir.'/state',
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
        ]);
        $this->agent('a-writer', GitHubPrCardMoveClassifier::class);
        $this->agent('b-reader', LogIntentClassifier::class, "channel:\n  url: ".self::SEAT_URL."\n  route_intents: true\n");

        $cards = new KanbanCardStub([5 => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'block_reason' => null, 'tags' => [], 'payload' => []]]);
        $refuse = fn (Request $request) => $request->method() === 'PATCH' && $this->failures !== []
            ? Http::response('proxy https://svc:hunter2-secret@proxy.internal/ refused', array_shift($this->failures)) // gitleaks:allow — test fixture
            : null;
        Http::fake([self::SEAT_URL.'*' => Http::response('ok')]
            + array_map(static fn (\Closure $stub): \Closure => static fn (Request $r) => $refuse($r) ?? $stub($r), $cards->stub())
            + PreloadStub::stub(8, [49 => 1, 50 => 2, 52 => 3]) + ScopeLookupStub::onMappedBoard(8));
    }

    protected function tearDown(): void
    {
        WritebackOwedWrite::flushEventListeners();
        ClassifierResolver::flush();
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** @return array<string, array{0: bool}> */
    public static function waysToRunItAgain(): array
    {
        return ['a redelivery' => [false], 'a replay' => [true]];
    }

    #[DataProvider('waysToRunItAgain')]
    public function test_the_next_agent_gets_the_event_and_a_second_run_reaches_only_the_one_that_failed(bool $replay): void
    {
        $this->failures = [502];

        $this->assertSame(500, $this->deliver());
        $this->assertSame(['a-writer' => null, 'b-reader' => 'delivered'], $this->outcomes());
        $this->assertSame([1, 1], [$this->pushes(), $this->inboxEntries()]);

        if ($replay) {
            $this->assertSame(0, Artisan::call('bridge:replay', ['id' => WebhookEvent::query()->sole()->id]));
            $this->assertStringContainsString('for agent a-writer: delivered', $out = Artisan::output());
            $this->assertStringNotContainsString('for agent b-reader', $out);
        } else {
            $this->assertSame(200, $this->deliver());
        }

        $this->assertSame(['a-writer' => 'delivered', 'b-reader' => 'delivered'], $this->outcomes());
        $this->assertSame([1, 1], [$this->pushes(), $this->inboxEntries()]);
        $this->assertSame(0, WritebackOwedWrite::query()->count());
    }

    public function test_the_first_failure_is_the_answer_and_the_one_of_a_later_agent_is_logged_without_its_secret(): void
    {
        $this->agent('c-writer', GitHubPrCardMoveClassifier::class);
        $this->failures = [502, 503];
        $logged = [];
        Log::listen(function (MessageLogged $e) use (&$logged): void {
            $logged[] = ['message' => $e->message] + $e->context;
        });
        $this->withoutExceptionHandling();

        try {
            $this->deliver();
            $this->fail('the delivery has to fail');
        } catch (RequestException $e) {
            $this->assertSame(502, $e->response->status());
        }

        $this->assertSame(['a-writer' => null, 'b-reader' => 'delivered', 'c-writer' => null], $this->outcomes());
        $further = array_values(array_filter($logged, static fn (array $line): bool => str_contains($line['message'], 'a further agent')));
        $this->assertCount(1, $further);
        $this->assertSame(['c-writer', 503], [$further[0]['agent'], $further[0]['status']]);
        $this->assertStringNotContainsString('hunter2-secret', (string) json_encode($logged));
    }

    public function test_an_agent_named_on_a_replay_fails_alone_and_the_others_keep_their_result(): void
    {
        $this->failures = [502, 503];
        $this->assertSame(500, $this->deliver());

        try {
            Artisan::call('bridge:replay', ['id' => WebhookEvent::query()->sole()->id, '--agent' => 'a-writer', '--force' => true]);
            $this->fail('the replay has to fail');
        } catch (RequestException $e) {
            $this->assertSame(503, $e->response->status());
        }

        $this->assertSame(['a-writer' => null, 'b-reader' => 'delivered'], $this->outcomes());
        $this->assertSame(1, $this->pushes());
    }

    public function test_the_next_agent_gets_the_event_after_a_brief_database_error_in_a_write(): void
    {
        $failed = false;
        WritebackOwedWrite::deleting(static function () use (&$failed): void {
            if (! $failed) {
                $failed = true;
                throw new PDOException('database is locked');
            }
        });

        $this->assertSame(500, $this->deliver());

        $this->assertTrue($failed);
        $this->assertSame(['a-writer' => null, 'b-reader' => 'delivered'], $this->outcomes());
        $this->assertSame([1, 1], [$this->pushes(), $this->inboxEntries()]);
    }

    public function test_an_error_of_the_install_after_a_failed_write_ends_the_delivery_with_the_failed_write(): void
    {
        $this->failures = [502];
        config(['bridge.inbox_layout' => 'bogus']);
        $this->agent('c-reader', LogIntentClassifier::class);
        $this->withoutExceptionHandling();

        try {
            $this->deliver();
            $this->fail('the delivery has to fail');
        } catch (RequestException $e) {
            $this->assertSame(502, $e->response->status());
        }

        $this->assertSame(['a-writer' => null, 'b-reader' => null], $this->outcomes());
    }

    public function test_the_agent_that_failed_gives_its_once_key_back_and_the_next_one_keeps_its_own(): void
    {
        $this->agent('a-writer', OwedWriteProbeClassifier::class);
        $this->agent('b-reader', OwedWriteProbeClassifier::class);
        $this->failures = [502];

        $this->assertSame(500, $this->deliver(['probe' => ['once' => 'landing']]));

        $this->assertSame(['b-reader'], DB::table(OnceLedger::TABLE)->pluck('agent')->all());
    }

    private function agent(string $name, string $classifier, string $extra = ''): void
    {
        File::put($this->dir."/{$name}.yml", "subscriptions:\n  - provider: github\n    scopes: [owner/repo]\nclassifier:\n  class: '{$classifier}'\n{$extra}");
    }

    /** @param  array<string, mixed>  $extra */
    private function deliver(array $extra = []): int
    {
        $body = (string) json_encode($extra + [
            'action' => 'opened',
            'pull_request' => PullRequestRepos::same([
                'number' => 14, 'html_url' => 'https://github.com/owner/repo/pull/14', 'title' => 'work',
                'merged' => false, 'draft' => false, 'head' => ['ref' => 'card-5-x'], 'base' => ['ref' => 'dev'],
            ]),
            'repository' => ['full_name' => 'owner/repo'],
            'sender' => ['id' => 99, 'login' => 'someone'],
        ]);

        return $this->call('POST', '/webhooks/github?b=owner/repo', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'hook-secret'),
            'HTTP_X_GITHUB_DELIVERY' => 'several-agents',
            'HTTP_X_GITHUB_EVENT' => 'pull_request',
        ], $body)->status();
    }

    /** @return array<string, ?string> agent => outcome, of every agent the event reached */
    private function outcomes(): array
    {
        return AgentDispatch::query()->orderBy('agent_name')->pluck('outcome', 'agent_name')->all();
    }

    private function pushes(): int
    {
        return Http::recorded(static fn (Request $r): bool => str_starts_with($r->url(), self::SEAT_URL))->count();
    }

    private function inboxEntries(): int
    {
        return count(array_filter(explode("\n", (string) @file_get_contents($this->dir.'/state/inbox.jsonl'))));
    }
}
