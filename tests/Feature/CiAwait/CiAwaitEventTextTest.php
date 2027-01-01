<?php

namespace Tests\Feature\CiAwait;

use App\Bridge\CiAwait\CiAwaitService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\CiAwaitFixture;
use Tests\TestCase;

/**
 * The whole text and payload of `ci_await_overdue`, `ci_await_expired` and `ci_await_unreadable`, as
 * the seat reads them in its inbox: an agent acts on these words, so each is compared whole.
 */
class CiAwaitEventTextTest extends TestCase
{
    use CiAwaitFixture;
    use RefreshDatabase;

    private const RUN_URL = 'https://github.com/octo/widgets/actions/runs/';

    private const ONE_OPEN_JOB = ['count' => 1, 'first' => ['workflow' => 'CI', 'run_id' => 1, 'html_url' => self::RUN_URL.'1', 'job' => 'build', 'status' => 'in_progress']];

    private const THREE_OPEN_JOBS = ['count' => 3] + self::ONE_OPEN_JOB;

    private const OVERDUE_END = '. Check it once now with ci-read. The wait stays registered, and its ending event (ci_settled, ci_await_unreadable or ci_await_expired) still follows.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->useCiAwaitInstall('2026-10-03T10:00:00.000Z');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: list<array{0: string, 1: string}>, 2: string}> await columns, tracked runs, summary */
    public static function overdueTexts(): array
    {
        return [
            'no delivery, a PR, the repo\'s own time' => [
                ['pr' => 12], [],
                'CI on octo/widgets@0123456789ab (PR #12) is OVERDUE — past this repo\'s normal CI time and not yet seen with every run and job finished; no workflow_run delivery for this head has reached the bridge'.self::OVERDUE_END,
            ],
            'no delivery, no PR, the seat\'s deadline' => [
                ['overdue_basis' => 'override'], [],
                'CI on octo/widgets@0123456789ab is OVERDUE — past the deadline you set and not yet seen with every run and job finished; no workflow_run delivery for this head has reached the bridge'.self::OVERDUE_END,
            ],
            'runs still open' => [
                [], [['CI', 'in_progress'], ['Lint', 'completed'], ['E2E', 'queued']],
                'CI on octo/widgets@0123456789ab is OVERDUE — past this repo\'s normal CI time and not yet seen with every run and job finished; by the workflow_run deliveries the bridge received, still open: CI (in_progress, '.self::RUN_URL.'1), E2E (queued, '.self::RUN_URL.'3)'.self::OVERDUE_END,
            ],
            'every run completed, the last read failed' => [
                ['last_error' => 'GitHub answered HTTP 502 to the workflow-run read'], [['CI', 'completed']],
                'CI on octo/widgets@0123456789ab is OVERDUE — past this repo\'s normal CI time and not yet seen with every run and job finished; every run its workflow_run deliveries reported is completed, but no read has settled the head yet (last read failed: GitHub answered HTTP 502 to the workflow-run read)'.self::OVERDUE_END,
            ],
            'every run completed, one job open' => [
                ['open_jobs' => self::ONE_OPEN_JOB], [['CI', 'completed']],
                'CI on octo/widgets@0123456789ab is OVERDUE — past this repo\'s normal CI time and not yet seen with every run and job finished; every run its workflow_run deliveries reported is completed; the bridge\'s last read found every run completed but 1 job still open: build (in_progress) in CI run 1 ('.self::RUN_URL.'1)'.self::OVERDUE_END,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $columns
     * @param  list<array{0: string, 1: string}>  $runs  workflow and status, run ids from 1
     */
    #[DataProvider('overdueTexts')]
    public function test_an_overdue_event_says_exactly_this(array $columns, array $runs, string $summary): void
    {
        $this->seedOverdueAwait($columns);
        foreach ($runs as $i => [$workflow, $status]) {
            $this->insertHeadRun($i + 1, ['workflow' => $workflow, 'status' => $status]);
        }

        $this->service()->emitOverdue(50, 300);

        $this->assertSoleEvent('ci_await_overdue', $summary, [
            'repo' => self::REPO,
            'head_sha' => self::SHA,
            'pr' => $columns['pr'] ?? null,
            'registered_at' => '2026-10-03T10:00:00.000Z',
            'overdue_at' => '2026-10-03T09:59:00.000Z',
            'overdue_basis' => $columns['overdue_basis'] ?? 'history',
            'expires_at' => '2026-10-03T16:00:00.000Z',
            'last_read_at' => '2026-10-03T09:58:00.000Z',
            'last_error' => $columns['last_error'] ?? null,
            'open_jobs' => $columns['open_jobs'] ?? null,
            'runs_seen' => array_map(static fn (array $run, int $i): array => [
                'workflow' => $run[0], 'status' => $run[1], 'conclusion' => $run[1] === 'completed' ? 'success' : null, 'html_url' => self::RUN_URL.($i + 1),
            ], $runs, array_keys($runs)),
        ]);
    }

    public function test_an_overdue_event_whose_tracked_runs_cannot_be_read_says_so(): void
    {
        $this->seedOverdueAwait(['last_read_at' => null]);
        $refused = false;
        DB::listen(function (QueryExecuted $query) use (&$refused): void {
            if (str_contains($query->sql, 'ci_head_runs')) {
                $refused = true;
                throw new RuntimeException('the tracked runs could not be read');
            }
        });

        $this->service()->emitOverdue(50, 300);

        $this->assertTrue($refused, 'the tracked runs were never read, so this measured nothing');
        $line = $this->soleEvent();
        $this->assertSame(
            'CI on octo/widgets@0123456789ab is OVERDUE — past this repo\'s normal CI time and not yet seen with every run and job finished; the runs its workflow_run deliveries reported could not be read'.self::OVERDUE_END,
            $line['summary'],
        );
        $this->assertNull($line['payload']['runs_seen']);
        $this->assertNull($line['payload']['last_read_at']);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> await columns, summary */
    public static function expiredTexts(): array
    {
        return [
            'nothing recorded, no PR' => [
                [],
                'Stopped waiting for CI on octo/widgets@0123456789ab — the await expired before every run and job was seen terminal. Run ci-read on this head, or re-register with ci_await.',
            ],
            'three jobs open, a PR' => [
                ['pr' => 12, 'open_jobs' => self::THREE_OPEN_JOBS],
                'Stopped waiting for CI on octo/widgets@0123456789ab (PR #12) — the await expired before every run and job was seen terminal; the bridge\'s last read found every run completed but 3 jobs still open: build (in_progress) in CI run 1 ('.self::RUN_URL.'1), plus 2 more. Run ci-read on this head, or re-register with ci_await.',
            ],
            'the last read failed' => [
                ['last_error' => 'GitHub answered HTTP 502 to the workflow-run read'],
                'Stopped waiting for CI on octo/widgets@0123456789ab — the await expired before every run and job was seen terminal (last read failed: GitHub answered HTTP 502 to the workflow-run read). Run ci-read on this head, or re-register with ci_await.',
            ],
        ];
    }

    /** @param  array<string, mixed>  $columns */
    #[DataProvider('expiredTexts')]
    public function test_an_expired_event_says_exactly_this(array $columns, string $summary): void
    {
        $this->seedAwait(expiresIn: 0)->update($columns);

        $this->service()->expireDue(50, 300);

        $this->assertSoleEvent('ci_await_expired', $summary, [
            'repo' => self::REPO,
            'head_sha' => self::SHA,
            'pr' => $columns['pr'] ?? null,
            'registered_at' => '2026-10-03T10:00:00.000Z',
            'expires_at' => '2026-10-03T10:00:00.000Z',
            'last_read_at' => null,
            'last_error' => $columns['last_error'] ?? null,
            'open_jobs' => $columns['open_jobs'] ?? null,
        ]);
    }

    /** @return array<string, array{0: ?int, 1: string}> */
    public static function unreadablePrs(): array
    {
        return ['no PR' => [null, ''], 'a PR' => [12, ' (PR #12)']];
    }

    #[DataProvider('unreadablePrs')]
    public function test_an_unreadable_event_says_exactly_this(?int $pr, string $named): void
    {
        $this->seedAwait(pr: $pr);
        Http::fake(['api.github.com/repos/octo/widgets/actions/runs?*' => Http::response(['message' => 'Not Found'], 404)]);

        $this->service()->onWorkflowRunCompleted(self::REPO, self::SHA);

        $error = 'GitHub answered HTTP 404 to the workflow-run read (token source: single token file, file '.$this->dir.'/github/token)';
        $remedy = 'map octo/widgets in the coord credential store\'s [git-credential-map] to a key whose token can read its workflow runs, or set octo/widgets\'s write_token_path in writeback.json to a file holding such a token'
            .' — or, if octo/widgets has no CI at all, list it in BRIDGE_CI_AWAIT_NO_CI_REPOS and run `php artisan config:cache`, since no token can read runs a repo does not have';
        $this->assertSoleEvent('ci_await_unreadable', "Stopped waiting for CI on octo/widgets@0123456789ab{$named} — this bridge's GitHub token cannot read that repo's workflow runs ({$error}), so no read would ever settle the wait. Tell your operator, who can {$remedy}.", [
            'repo' => self::REPO,
            'head_sha' => self::SHA,
            'pr' => $pr,
            'registered_at' => '2026-10-03T10:00:00.000Z',
            'status' => 404,
            'error' => $error,
            'remedy' => $remedy,
        ]);
    }

    private function service(): CiAwaitService
    {
        return $this->app->make(CiAwaitService::class);
    }

    /** @param  array<string, mixed>  $columns */
    private function seedOverdueAwait(array $columns): void
    {
        $this->seedAwait()->update($columns + ['overdue_at' => Carbon::now()->subMinute(), 'overdue_basis' => 'history', 'last_read_at' => Carbon::now()->subMinutes(2)]);
    }

    /**
     * The inbox line sorts the payload's keys, so the payload is compared as JSON: exact values and
     * types, in any key order.
     *
     * @param  array<string, mixed>  $payload
     */
    private function assertSoleEvent(string $kind, string $summary, array $payload): void
    {
        $event = $this->soleEvent();
        $this->assertSame([$kind, $summary], [$event['kind'], $event['summary']]);
        $this->assertJsonStringEqualsJsonString(json_encode($payload, JSON_THROW_ON_ERROR), json_encode($event['payload'], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function soleEvent(): array
    {
        $lines = $this->inbox();
        $this->assertCount(1, $lines);

        return $lines[0];
    }
}
