<?php

namespace Tests\Support;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A CI wait driven through the board tools, the webhook route and the sweep, with two seats waiting and
 * GitHub faked: the run list by the test ({@see fakeGitHub()}), each run's jobs and its own read by the
 * properties here. `Tests\TestCase` refuses every other request.
 */
abstract class CiAwaitTestCase extends TestCase
{
    use CiAwaitFixture;
    use RefreshDatabase;

    protected const OTHER_SHA = 'fedcba9876543210fedcba9876543210fedcba98';

    /** The run list only — `?` is literal to `Str::is`, so a run's jobs read is not matched. */
    protected const RUNS_URL = 'api.github.com/repos/octo/widgets/actions/runs?*';

    protected const JOBS_URL = 'api.github.com/repos/octo/widgets/actions/runs/*/jobs*';

    /**
     * What a run's jobs read answers: `run id => [job status, …]`. A run not named here answers one
     * completed job, so a test that is not about jobs reads every job as finished.
     *
     * @var array<int, list<string>>
     */
    protected array $jobs = [];

    /** @var array<int, int> run id => the HTTP status its jobs read is refused with; 0: no answer at all */
    protected array $jobsRefused = [];

    /**
     * What a one-run read (`GET …/actions/runs/{id}`) answers: `run id => HTTP status`.
     * A run not named here answers 200 on {@see SHA} — it still exists.
     *
     * @var array<int, int>
     */
    protected array $runReads = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->useCiAwaitInstall('2026-10-03T10:00:00.000Z');
        foreach (['seat-a' => 8701, 'seat-b' => 8702] as $agent => $port) {
            $this->writeSecretFile("{$agent}-token", "tok-{$agent}");
            $this->writeAgentFile($agent, $port, "  auth:\n    token_path: {$this->dir}/{$agent}-token\n");
        }
        // Registered first, so it answers every jobs read: a later fake's catch-all cannot take one.
        Http::fake([self::JOBS_URL => function (Request $r) {
            $runId = (int) explode('/', (string) parse_url($r->url(), PHP_URL_PATH))[6];

            if (($this->jobsRefused[$runId] ?? null) === 0) {
                throw new ConnectionException('cURL error 28: Operation timed out');
            }

            return isset($this->jobsRefused[$runId])
                ? Http::response(['message' => 'refused'], $this->jobsRefused[$runId])
                : Http::response($this->jobsOf($runId));
        }]);
        // A run's own read; registered after the jobs fake, so a jobs URL never reaches it.
        Http::fake(['api.github.com/repos/octo/widgets/actions/runs/*' => function (Request $r) {
            $runId = (int) explode('/', (string) parse_url($r->url(), PHP_URL_PATH))[6];
            $status = $this->runReads[$runId] ?? 200;

            return Http::response($status === 200 ? ['id' => $runId, 'head_sha' => self::SHA, 'status' => 'in_progress'] : ['message' => 'Not Found'], $status);
        }]);
    }

    /**
     * One GitHub fake for the whole test: each element is one runs read, answered page by page.
     *
     * @param  list<list<array<string, mixed>>>  $reads
     */
    protected function fakeGitHub(array $reads): void
    {
        $pages = [];
        foreach ($reads as $read) {
            array_push($pages, ...$read);
        }
        $sequence = Http::sequence();
        foreach ($pages as $page) {
            $sequence->push($page);
        }
        Http::fake([self::RUNS_URL => $sequence, '127.0.0.1:*' => Http::response('ok', 200)]);
    }

    /**
     * Runs `[name, status, conclusion, run_attempt = 1, id = $firstId + index, event = 'pull_request']`.
     *
     * @param  list<array{0: string, 1: string, 2: ?string, 3?: int, 4?: int, 5?: string}>  $runs
     * @return array<string, mixed>
     */
    protected function runs(array $runs, ?int $total = null, int $firstId = 1, string $sha = self::SHA): array
    {
        $list = [];
        foreach (array_values($runs) as $i => $run) {
            [$name, $status, $conclusion] = $run;
            $id = $run[4] ?? $firstId + $i;
            $list[] = ['id' => $id, 'name' => $name, 'head_sha' => $sha, 'status' => $status, 'conclusion' => $conclusion, 'event' => $run[5] ?? 'pull_request', 'run_attempt' => $run[3] ?? 1, 'html_url' => "https://github.com/octo/widgets/actions/runs/{$id}"];
        }

        return ['total_count' => $total ?? count($list), 'workflow_runs' => $list];
    }

    /** @return array<string, mixed> run `$runId`'s jobs, as GitHub's jobs read answers them ({@see $jobs}) */
    protected function jobsOf(int $runId): array
    {
        $list = [];
        foreach ($this->jobs[$runId] ?? ['completed'] as $i => $status) {
            $id = $runId * 1000 + $i;
            $list[] = ['id' => $id, 'run_id' => $runId, 'name' => "job-{$i}", 'status' => $status, 'conclusion' => $status === 'completed' ? 'success' : null, 'html_url' => "https://github.com/octo/widgets/actions/runs/{$runId}/job/{$id}"];
        }

        return ['total_count' => count($list), 'jobs' => $list];
    }

    /**
     * A delivery for run `$runId` — by default run 1, which every list fixture here carries, so the
     * overlay of the delivered run changes nothing unless a test means it to.
     */
    protected function postRunCompleted(string $sha, int $runId = 1, string $conclusion = 'success', int $attempt = 1, string $event = 'pull_request'): TestResponse
    {
        return $this->postWorkflowRun('completed', $sha, $runId, $conclusion, $attempt, $event);
    }

    protected function postWorkflowRun(string $action, string $sha, int $runId = 1, string $conclusion = 'success', int $attempt = 1, string $event = 'pull_request'): TestResponse
    {
        return $this->postGitHubWebhook('workflow_run', [
            'action' => $action,
            'workflow_run' => ['id' => $runId, 'name' => 'CI', 'head_sha' => $sha, 'event' => $event, 'status' => $action, 'conclusion' => $action === 'completed' ? $conclusion : null, 'run_attempt' => $attempt, 'html_url' => "https://github.com/octo/widgets/actions/runs/{$runId}"],
        ]);
    }

    protected function assertSentRunsReads(int $n, string $message = ''): void
    {
        $this->assertCount($n, Http::recorded(fn (Request $r): bool => str_contains($r->url(), '/repos/octo/widgets/actions/runs?')), $message);
    }

    protected function assertSentRunsReadsMatching(string $path, int $n): void
    {
        $this->assertCount($n, Http::recorded(fn (Request $r): bool => str_contains($r->url(), $path)));
    }

    protected function assertNoChannelPush(): void
    {
        $this->assertCount(0, Http::recorded(fn (Request $r): bool => str_starts_with($r->url(), 'http://127.0.0.1:')));
    }

    /** @param  array<string, list<string>>  $expected  agent => kinds pushed to it, in order */
    protected function assertChannelPushes(array $expected): void
    {
        $ports = ['seat-a' => 8701, 'seat-b' => 8702];
        $seen = [];
        foreach (Http::recorded(fn (Request $r): bool => str_starts_with($r->url(), 'http://127.0.0.1:')) as [$request]) {
            $agent = array_search((int) parse_url($request->url(), PHP_URL_PORT), $ports, true);
            $seen[$agent][] = json_decode($request->body(), true)['intent']['kind'];
        }
        ksort($seen);
        ksort($expected);
        $this->assertSame($expected, $seen);
    }
}
