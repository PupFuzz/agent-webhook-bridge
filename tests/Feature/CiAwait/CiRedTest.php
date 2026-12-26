<?php

namespace Tests\Feature\CiAwait;

use App\Bridge\CiAwait\CiAwaitService;
use App\Bridge\CiAwait\CiRedNotice;
use App\Bridge\CiAwait\OverdueDeadline;
use App\Bridge\Classifiers\CoordinationClassifier;
use App\Bridge\Classifiers\EventDrivenClassifier;
use App\Bridge\Classifiers\GitHubPrCardMoveClassifier;
use App\Bridge\Classifiers\InboxOnlyClassifier;
use App\Bridge\Classifiers\KanbanTriageClassifier;
use App\Models\AgentDispatch;
use App\Models\CiAwait;
use App\Models\CiHeadRun;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `ci_red`: the first failed job of a run on an awaited head is told to the waiting seat at once,
 * through the real webhook route. GitHub and the seats' channels are faked; `Tests\TestCase` refuses
 * every other request.
 */
class CiRedTest extends TestCase
{
    use RefreshDatabase;

    private const REPO = 'octo/widgets';

    private const SHA = '0123456789abcdef0123456789abcdef01234567';

    private const SECRET = 'ci-red-hook-secret'; // gitleaks:allow — test fixture

    private string $dir;

    /** What GitHub answers to the read of one run: a body, an HTTP status to refuse with, or a callable. */
    private mixed $runRead = ['id' => 7, 'head_sha' => self::SHA, 'event' => 'pull_request'];

    /** Counted here because a request that gets no answer is not in `Http::recorded()`. */
    private int $runReads = 0;

    /** @var array<string, string> headers beside a refused read */
    private array $refusalHeaders = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-26T10:00:00.000Z');
        $this->dir = sys_get_temp_dir().'/ci-red-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/state');
        $this->secretFile('token', 'gh-read-token');
        $this->secretFile('webhook-secret-scope-octo%2Fwidgets', self::SECRET);
        $this->seat('seat-a', 8731);
        config(['bridge.config_dir' => $this->dir, 'bridge.secret_dir' => $this->dir, 'bridge.state_dir' => $this->dir.'/state', 'bridge.inbox_layout' => 'shared', 'bridge.jobs.enabled' => false]);
        Http::fake([
            'api.github.com/repos/octo/widgets/actions/runs/7/jobs*' => Http::response(['total_count' => 1, 'jobs' => [['id' => 70, 'name' => 'build', 'status' => 'completed']]]),
            'api.github.com/repos/octo/widgets/actions/runs/7' => fn () => $this->answerRunRead(),
            'api.github.com/repos/octo/widgets/actions/runs?*' => Http::response(['total_count' => 1, 'workflow_runs' => [$this->runRow('completed', 'failure')]]),
            '127.0.0.1:*' => Http::response('ok', 200),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    // ---- what sends it --------------------------------------------------------------------

    /** @return array<string, array{string}> */
    public static function failedConclusions(): array
    {
        return ['failure' => ['failure'], 'timed_out' => ['timed_out'], 'startup_failure' => ['startup_failure']];
    }

    #[DataProvider('failedConclusions')]
    public function test_a_failed_job_on_an_awaited_head_sends_one_ci_red_and_keeps_the_await(string $conclusion): void
    {
        $await = $this->await(pr: 12);
        $this->deliverRun('requested');

        $this->deliverJob(['conclusion' => $conclusion])->assertOk();

        $line = $this->onlyLine();
        $this->assertSame('ci_red', $line['kind']);
        $this->assertSame("ci_red:{$await->uuid}", $line['id']);
        $this->assertSame('ci:'.self::REPO.'@'.self::SHA, $line['subject_id']);
        $this->assertEquals([
            'repo' => self::REPO, 'head_sha' => self::SHA, 'pr' => 12, 'workflow' => 'CI', 'run_id' => 7, 'run_attempt' => 1,
            'job' => 'build', 'conclusion' => $conclusion, 'html_url' => 'https://github.com/octo/widgets/actions/runs/7/job/70',
        ], $line['payload']);
        foreach (['build', $conclusion, 'https://github.com/octo/widgets/actions/runs/7/job/70', 'early notice', 'not a verdict', 'other jobs may still be running', 'continue-on-error', 'ci_settled'] as $said) {
            $this->assertStringContainsString($said, $line['summary']);
        }
        $this->assertSame(['ci_red'], $this->pushedKinds());
        $this->assertNotNull(CiAwait::query()->sole()->red_sent_at, 'the await is kept, stamped');
        $this->assertGitHubRequests(0, 'the run\'s own workflow_run delivery already said what started it');
    }

    public function test_every_seat_awaiting_the_head_is_told_once(): void
    {
        $this->seat('seat-b', 8732);
        $this->await();
        $this->await('seat-b');

        $this->deliverJob();

        $this->assertSame(['seat-a', 'seat-b'], array_column($this->inbox(), 'agent'));
        $this->assertGitHubRequests(1, 'one read for the job, however many seats wait');
    }

    /** @return array<string, array{?string}> */
    public static function otherConclusions(): array
    {
        return ['success' => ['success'], 'cancelled' => ['cancelled'], 'skipped' => ['skipped'], 'neutral' => ['neutral'], 'action_required' => ['action_required'], 'none' => [null]];
    }

    #[DataProvider('otherConclusions')]
    public function test_any_other_conclusion_sends_nothing_and_reads_nothing(?string $conclusion): void
    {
        $this->await();

        $this->deliverJob(['conclusion' => $conclusion])->assertOk();

        $this->assertNothingSent();
        $this->assertGitHubRequests(0);
    }

    // ---- once per await ---------------------------------------------------------------------

    public function test_a_second_failed_job_a_re_run_and_a_refresh_send_nothing_more(): void
    {
        $this->await();
        $this->deliverJob();

        $this->deliverJob(['id' => 71, 'name' => 'lint']);
        $this->deliverJob(['id' => 72, 'run_attempt' => 2]);
        $refreshed = app(CiAwaitService::class)->store('seat-a', self::REPO, self::SHA, null, 600, OverdueDeadline::override(600));
        $this->deliverJob(['id' => 73, 'run_attempt' => 3]);

        $this->assertTrue($refreshed);
        $this->assertCount(1, $this->inbox());
        $this->assertSame(['ci_red'], $this->pushedKinds());
        $this->assertGitHubRequests(1, 'once every await on the head was told, no further failed job is read for');
    }

    public function test_a_new_await_after_a_cancel_can_be_told_again(): void
    {
        $this->await();
        $this->deliverJob();
        app(CiAwaitService::class)->cancel('seat-a', self::REPO, self::SHA);
        $this->await();

        $this->deliverJob(['id' => 71]);

        $this->assertSame(['ci_red', 'ci_red'], array_column($this->inbox(), 'kind'));
        $this->assertCount(2, array_unique(array_column($this->inbox(), 'id')));
    }

    /** A second failed job is handled whole while the first one's run is being read: both loaded the untold await. */
    public function test_two_concurrent_deliveries_send_one(): void
    {
        $this->await();
        $entered = 0;
        $this->runRead = function () use (&$entered): array {
            if ($entered++ === 0) {
                app(CiRedNotice::class)->onJobFailed(self::REPO, ['head_sha' => self::SHA, 'run_id' => 7, 'run_attempt' => 1, 'workflow' => 'CI', 'job' => 'lint', 'conclusion' => 'failure', 'html_url' => 'https://github.com/octo/widgets/actions/runs/7/job/71']);
            }

            return ['id' => 7, 'head_sha' => self::SHA, 'event' => 'push'];
        };

        $this->deliverJob();

        $this->assertSame(2, $entered, 'both passed the untold check before either claimed');
        $this->assertSame('lint', $this->onlyLine()['payload']['job']);
        $this->assertSame(['ci_red'], $this->pushedKinds());
    }

    public function test_an_await_that_ends_while_the_run_is_read_gets_no_ci_red(): void
    {
        $this->await();
        $this->runRead = function (): array {
            CiAwait::query()->delete();

            return ['id' => 7, 'head_sha' => self::SHA, 'event' => 'push'];
        };

        $this->deliverJob();

        $this->assertNothingSent();
    }

    // ---- the other events are unchanged -----------------------------------------------------

    public function test_ci_settled_still_follows_ci_red(): void
    {
        $this->await(pr: 12);
        $this->deliverRun('requested');
        $this->deliverJob();

        $this->deliverRun('completed', 'failure');

        $this->assertSame(['ci_red', 'ci_settled'], array_column($this->inbox(), 'kind'));
        $this->assertSame(['ci_red', 'ci_settled'], $this->pushedKinds());
        $this->assertSame('red', $this->inbox()[1]['payload']['runs_verdict']);
        $this->assertSame(0, CiAwait::query()->count());
    }

    public function test_an_expired_await_gets_no_ci_red(): void
    {
        $this->await(expiresIn: 0);

        $this->deliverJob();

        $this->assertNothingSent();
        $this->assertGitHubRequests(0);
    }

    public function test_an_inbox_that_cannot_be_written_leaves_the_await_as_it_was_and_the_next_failed_job_sends(): void
    {
        $this->await();
        File::ensureDirectoryExists($this->dir.'/state/inbox.jsonl');
        $this->deliverJob()->assertOk();
        $before = CiAwait::query()->sole();
        $this->assertNull($before->red_sent_at, 'the claim is rolled back');
        $this->assertNull($before->emit_failed_at, 'the back-off of the overdue and expiry events is not ci_red\'s to set');
        $this->assertSame([], $this->pushedKinds());
        File::deleteDirectory($this->dir.'/state/inbox.jsonl');

        $this->deliverJob(['id' => 71, 'name' => 'lint']);

        $this->assertSame('lint', $this->onlyLine()['payload']['job']);
    }

    // ---- no await, no request -------------------------------------------------------------

    public function test_a_failed_job_on_a_head_nobody_awaits_makes_no_request(): void
    {
        $this->await(sha: str_repeat('f', 40));

        $this->deliverJob()->assertOk();

        $this->assertNothingSent();
        Http::assertNothingSent();
    }

    // ---- only runs a commit started ---------------------------------------------------------

    /** @return array<string, array{string, bool}> */
    public static function startedByNoCommit(): array
    {
        return ['schedule, told by delivery' => ['schedule', true], 'workflow_run, told by delivery' => ['workflow_run', true], 'schedule, read' => ['schedule', false], 'workflow_run, read' => ['workflow_run', false]];
    }

    #[DataProvider('startedByNoCommit')]
    public function test_a_run_no_commit_started_sends_nothing(string $event, bool $delivered): void
    {
        $this->await();
        $this->runRead = ['id' => 7, 'head_sha' => self::SHA, 'event' => $event];
        if ($delivered) {
            $this->deliverRun('requested', event: $event);
        }

        $this->deliverJob();

        $this->assertNothingSent();
        $this->assertNull(CiAwait::query()->sole()->red_sent_at);
        $this->assertGitHubRequests($delivered ? 0 : 1);
    }

    /** @return array<string, array{mixed, array<string, string>}> */
    public static function failedRunReads(): array
    {
        return [
            'rate limited' => [403, ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => '1798000000']],
            'not found' => [404, []],
            'server error' => [502, []],
            'no answer' => [0, []],
            'a body without event' => [['id' => 7, 'head_sha' => self::SHA], []],
        ];
    }

    /** @param  array<string, string>  $headers */
    #[DataProvider('failedRunReads')]
    public function test_a_run_that_cannot_be_read_sends_nothing_is_logged_and_leaves_the_await_alone(mixed $answer, array $headers): void
    {
        $this->await();
        $before = CiAwait::query()->sole()->getAttributes();
        $this->runRead = $answer;
        $this->refusalHeaders = $headers;
        Log::spy();

        $this->deliverJob()->assertOk();

        $this->assertNothingSent();
        $this->assertSame(1, $this->runReads);
        $this->assertSame($before, CiAwait::query()->sole()->getAttributes());
        Log::shouldHaveReceived('warning')->with(Mockery::pattern('/no ci_red/'), Mockery::on(static fn (array $c): bool => $c['run_id'] === 7 && $c['error'] !== ''))->once();
    }

    public function test_a_rate_limited_head_is_not_read(): void
    {
        $this->await()->update(['retry_not_before' => Carbon::now()->addMinutes(10)]);

        $this->deliverJob();

        $this->assertNothingSent();
        $this->assertGitHubRequests(0);
    }

    // ---- the delivery itself ----------------------------------------------------------------

    /** @return array<string, array{mixed}> */
    public static function malformedJobs(): array
    {
        return [
            'no job' => [null],
            'a string' => ['build'],
            'no head_sha' => [['head_sha' => null]],
            'a short head_sha' => [['head_sha' => '0123456']],
            'a string run_id' => [['run_id' => '7']],
            'no name' => [['name' => null]],
            'no url' => [['html_url' => ['x']]],
            'a list for a conclusion' => [['conclusion' => ['failure']]],
        ];
    }

    #[DataProvider('malformedJobs')]
    public function test_a_malformed_job_is_answered_and_sends_nothing(mixed $job): void
    {
        $this->await();

        $response = is_array($job) ? $this->deliverJob($job) : $this->deliver('workflow_job', ['action' => 'completed', 'workflow_job' => $job]);

        $response->assertOk();
        $this->assertNothingSent();
        $this->assertGitHubRequests(0);
    }

    public function test_text_from_github_is_bounded_as_the_tracked_runs_is(): void
    {
        $this->await();

        $this->deliverJob(['name' => str_repeat('é', 400), 'workflow_name' => null, 'html_url' => 'https://github.com/'.str_repeat('u', 600)]);

        $payload = $this->onlyLine()['payload'];
        $this->assertSame(255, mb_strlen($payload['job']));
        $this->assertSame(512, mb_strlen($payload['html_url']));
        $this->assertSame('', $payload['workflow']);
    }

    /** Every shipped classifier drops the event, with every CI family on and non-wakes staged. */
    public function test_job_deliveries_wake_and_stage_nothing_through_any_classifier_and_feed_no_aggregate(): void
    {
        foreach ([InboxOnlyClassifier::class, EventDrivenClassifier::class, GitHubPrCardMoveClassifier::class, KanbanTriageClassifier::class, CoordinationClassifier::class] as $i => $class) {
            $this->seat('seat-'.$i, 8740 + $i, "classifier:\n  class: {$class}\n  config:\n    families: [coord-message, impl-ci-wake, coord-card-create, coord-card-move]\n    impl_non_wake_disposition: inbox_stage\n", 'route_intents: true');
        }

        foreach (['queued' => null, 'in_progress' => null, 'completed' => 'failure'] as $action => $conclusion) {
            $this->deliverJob(['status' => $action, 'conclusion' => $conclusion], $action)->assertOk();
        }

        $this->assertNothingSent();
        Http::assertNothingSent();
        $this->assertSame(0, CiHeadRun::query()->count());
        $this->assertSame(3, WebhookEvent::query()->count());
        $this->assertSame(['dropped'], AgentDispatch::query()->distinct()->pluck('outcome')->all());
        $this->assertSame(3 * 6, AgentDispatch::query()->count(), 'one row per delivery and subscribed agent');
    }

    // ---- helpers ------------------------------------------------------------------------------

    private function await(string $agent = 'seat-a', ?int $pr = null, string $sha = self::SHA, int $expiresIn = 3600): CiAwait
    {
        return CiAwait::query()->create(['agent' => $agent, 'repo' => self::REPO, 'repo_name' => self::REPO, 'head_sha' => $sha, 'pr' => $pr, 'expires_at' => Carbon::now()->addSeconds($expiresIn)])->refresh();
    }

    private function seat(string $agent, int $port, string $classifier = '', string $channel = 'route_intents: false'): void
    {
        File::put("{$this->dir}/{$agent}.yml", 'subscriptions: [{provider: github, scopes: ['.self::REPO."]}]\nchannel: {url: 'http://127.0.0.1:{$port}/', {$channel}}\n{$classifier}");
    }

    private function secretFile(string $name, string $value): void
    {
        File::ensureDirectoryExists($this->dir.'/github');
        File::put("{$this->dir}/github/{$name}", $value);
        chmod("{$this->dir}/github/{$name}", 0o600);
    }

    private function answerRunRead(): mixed
    {
        $this->runReads++;
        $answer = is_callable($this->runRead) ? ($this->runRead)() : $this->runRead;
        if ($answer === 0) {
            throw new ConnectionException('cURL error 28: Operation timed out');
        }

        return is_int($answer) ? Http::response(['message' => 'refused'], $answer, $this->refusalHeaders) : Http::response($answer);
    }

    /** @return array<string, mixed> */
    private function runRow(string $status, ?string $conclusion, string $event = 'pull_request'): array
    {
        return ['id' => 7, 'name' => 'CI', 'workflow_id' => 77, 'run_number' => 1, 'run_attempt' => 1, 'head_sha' => self::SHA, 'event' => $event, 'status' => $status, 'conclusion' => $conclusion, 'html_url' => 'https://github.com/octo/widgets/actions/runs/7'];
    }

    private function deliverRun(string $action, ?string $conclusion = null, string $event = 'pull_request'): void
    {
        $this->deliver('workflow_run', ['action' => $action, 'workflow_run' => $this->runRow($action === 'completed' ? 'completed' : 'queued', $conclusion, $event)])->assertOk();
    }

    /** @param  array<string, mixed>  $job  what differs from a failed `build` job of run 7 */
    private function deliverJob(array $job = [], string $action = 'completed'): TestResponse
    {
        return $this->deliver('workflow_job', ['action' => $action, 'workflow_job' => $job + [
            'id' => 70, 'run_id' => 7, 'run_attempt' => 1, 'workflow_name' => 'CI', 'name' => 'build', 'head_sha' => self::SHA, 'status' => 'completed',
            'conclusion' => 'failure', 'html_url' => 'https://github.com/octo/widgets/actions/runs/7/job/70',
        ]]);
    }

    /** @param  array<string, mixed>  $payload */
    private function deliver(string $event, array $payload): TestResponse
    {
        // One app serves every request of a test, and it keeps the callbacks an earlier one queued.
        (function (): void {
            $this->terminatingCallbacks = [];
        })->call($this->app);
        $body = (string) json_encode($payload + ['repository' => ['full_name' => self::REPO], 'sender' => ['id' => 4242]]);

        return $this->call('POST', '/webhooks/github?b='.self::REPO, server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_GITHUB_EVENT' => $event, 'HTTP_X_GITHUB_DELIVERY' => uniqid('d', true),
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, self::SECRET),
        ], content: $body);
    }

    /** @return list<array<string, mixed>> */
    private function inbox(): array
    {
        $path = $this->dir.'/state/inbox.jsonl';

        return is_file($path) ? array_map(static fn (string $l): array => (array) json_decode($l, true), file($path, FILE_IGNORE_NEW_LINES)) : [];
    }

    /** @return array<string, mixed> */
    private function onlyLine(): array
    {
        $this->assertCount(1, $this->inbox());

        return $this->inbox()[0];
    }

    /** @return list<string> */
    private function pushedKinds(): array
    {
        return array_values(Http::recorded(static fn (Request $r): bool => str_starts_with($r->url(), 'http://127.0.0.1:'))
            ->map(static fn (array $pair): string => json_decode($pair[0]->body(), true)['intent']['kind'])->all());
    }

    private function assertNothingSent(): void
    {
        $this->assertSame([], $this->inbox());
        $this->assertSame([], $this->pushedKinds());
    }

    private function assertGitHubRequests(int $n, string $message = ''): void
    {
        $this->assertCount($n, Http::recorded(static fn (Request $r): bool => str_contains($r->url(), 'api.github.com')), $message);
    }
}
