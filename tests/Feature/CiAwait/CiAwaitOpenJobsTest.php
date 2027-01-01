<?php

namespace Tests\Feature\CiAwait;

use App\Models\CiAwait;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CiAwaitTestCase;

/**
 * A head whose runs are all completed is still open while a job of a deciding run is not.
 */
class CiAwaitOpenJobsTest extends CiAwaitTestCase
{
    /**
     * The run list can say `completed` / `success` while the run's own jobs read still has a job
     * `in_progress`. A registration then must wait, not send a GREEN ci_settled and forget the await.
     */
    public function test_a_registration_whose_run_is_completed_but_a_job_still_runs_waits_and_sends_nothing(): void
    {
        $this->jobs = [1 => ['completed', 'in_progress']];
        $this->fakeGitHub([[$this->runs([['SAST + secret scan', 'completed', 'success']])]]);

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertSame('waiting', $out->body()['result']['state'], json_encode($out->body()) ?: '');
        $this->assertSame([], $this->inbox());
        $this->assertNoChannelPush();
        $this->assertSame(1, CiAwait::query()->count(), 'the await is kept for the read that sees the job finish');
        $this->assertCount(1, Http::recorded(fn (Request $r): bool => str_contains($r->url(), '/actions/runs/1/jobs')));
    }

    /** @return array<string, array{0: string}> every job status GitHub documents besides `completed` */
    public static function openJobStatuses(): array
    {
        return ['queued' => ['queued'], 'in_progress' => ['in_progress'], 'waiting' => ['waiting'], 'requested' => ['requested'], 'pending' => ['pending']];
    }

    /** Any status but `completed` holds the await: the test is "is it completed", not a list of open ones. */
    #[DataProvider('openJobStatuses')]
    public function test_a_job_in_any_status_but_completed_holds_the_await(string $status): void
    {
        $this->jobs = [1 => [$status]];
        $this->fakeGitHub([[$this->runs([['CI', 'completed', 'success']])]]);

        $this->assertSame('waiting', $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA])->body()['result']['state']);
        $this->assertSame([], $this->inbox());
    }

    /** The same sequence on a delivery: the run's completion arrives while its job still runs. */
    public function test_a_delivery_whose_run_is_completed_but_a_job_still_runs_sends_nothing(): void
    {
        $this->seedAwait('seat-a');
        $this->jobs = [1 => ['in_progress']];
        $this->fakeGitHub([[$this->runs([['SAST + secret scan', 'completed', 'success']])]]);

        $this->postRunCompleted(self::SHA)->assertOk();

        $this->assertSame([], $this->inbox());
        $this->assertNoChannelPush();
        $await = CiAwait::query()->sole();
        $this->assertNotNull($await->last_read_at);
        $this->assertNull($await->last_error);
    }

    /**
     * Nothing more is delivered once the run has said `completed`,
     * so the sweep's read after the job finishes is what settles it — exactly once, and a later
     * pass and a re-delivery send nothing more.
     */
    public function test_once_the_job_finishes_the_sweep_sends_exactly_one_ci_settled(): void
    {
        $this->jobs = [1 => ['completed', 'in_progress']];
        $this->fakeGitHub(array_fill(0, 4, [$this->runs([['SAST + secret scan', 'completed', 'success']])]));
        $this->assertSame('waiting', $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA])->body()['result']['state']);

        Carbon::setTestNow('2026-10-03T10:05:00.000Z');
        $this->runSweep();
        $this->assertSame([], $this->inbox(), 'the job is still running at this pass');

        $this->jobs = [1 => ['completed', 'completed']];
        Carbon::setTestNow('2026-10-03T10:10:00.000Z');
        $this->runSweep();
        Carbon::setTestNow('2026-10-03T10:15:00.000Z');
        $this->runSweep();
        $this->postRunCompleted(self::SHA)->assertOk();

        $this->assertSame(0, CiAwait::query()->count());
        $lines = $this->inbox();
        $this->assertSame(['ci_settled'], array_column($lines, 'kind'));
        $this->assertSame('green', $lines[0]['payload']['runs_verdict']);
        $this->assertChannelPushes(['seat-a' => ['ci_settled']]);
    }

    /**
     * A job that holds the wait is recorded on the await, and the expiry names it — it
     * does not say a run was unfinished, nor that a read failed.
     */
    public function test_an_await_held_by_an_open_job_records_it_and_its_expiry_names_the_job(): void
    {
        $this->seedAwait('seat-a', pr: 3);
        $this->jobs = [1 => ['completed', 'in_progress', 'queued']];
        $this->fakeGitHub([[$this->runs([['SAST + secret scan', 'completed', 'success']])]]);

        $this->runSweep();

        $open = ['count' => 2, 'first' => [
            'workflow' => 'SAST + secret scan', 'run_id' => 1, 'html_url' => 'https://github.com/octo/widgets/actions/runs/1', 'job' => 'job-1', 'status' => 'in_progress',
        ]];
        $await = CiAwait::query()->sole();
        $this->assertNull($await->last_error);
        $this->assertEquals($open, $await->open_jobs);

        Carbon::setTestNow('2026-10-03T16:00:00.000Z');
        $this->runSweep();

        $lines = $this->inbox();
        $this->assertSame(['ci_await_expired'], array_column($lines, 'kind'));
        $this->assertEquals($open, $lines[0]['payload']['open_jobs']);
        $this->assertNull($lines[0]['payload']['last_error']);
        $summary = $lines[0]['summary'];
        $this->assertStringContainsString('every run and job', $summary);
        $this->assertStringContainsString('job-1 (in_progress)', $summary);
        $this->assertStringContainsString('SAST + secret scan', $summary);
        $this->assertStringContainsString('1 more', $summary);
        $this->assertStringNotContainsString('every workflow run', $summary);
        $this->assertStringNotContainsString('failed', $summary);
    }

    /** The record is the LAST read's: a later read that finds no job open, or that fails, clears it. */
    public function test_a_later_read_that_finds_no_open_job_or_fails_clears_the_record(): void
    {
        $this->seedAwait('seat-a');
        $this->jobs = [1 => ['in_progress']];
        $completed = [$this->runs([['CI', 'completed', 'success']])];
        $this->fakeGitHub([$completed, $completed, $completed, [$this->runs([['CI', 'in_progress', null, 2]])]]);

        $this->sweepAt('2026-10-03T10:00:00.000Z');
        $this->assertSame(1, CiAwait::query()->sole()->open_jobs['count'] ?? null);

        $this->jobsRefused = [1 => 502];
        $this->sweepAt('2026-10-03T10:05:00.000Z');
        $await = CiAwait::query()->sole();
        $this->assertNull($await->open_jobs, 'a failed read found nothing open');
        $this->assertNotNull($await->last_error);

        $this->jobsRefused = [];
        $this->sweepAt('2026-10-03T10:10:00.000Z');
        $this->assertSame(1, CiAwait::query()->sole()->open_jobs['count'] ?? null);

        $this->sweepAt('2026-10-03T10:15:00.000Z');
        $this->assertNull(CiAwait::query()->sole()->open_jobs, 'a re-run holds the head open by its run, not by the old job');
        $this->assertSame([], $this->inbox());
    }

    /** Only the deciding runs' jobs are read, and only once the run list already says settled. */
    public function test_jobs_are_read_only_for_deciding_runs_of_a_head_the_run_list_says_is_settled(): void
    {
        $this->seedAwait('seat-a');
        $this->fakeGitHub([
            [$this->runs([['CI', 'in_progress', null]])],
            [$this->runs([['CI', 'completed', 'failure', 1, 1], ['CI', 'completed', 'success', 1, 2], ['Nightly', 'completed', 'success', 1, 3, 'schedule']])],
        ]);

        $this->runSweep();
        $this->assertSentRunsReads(1);
        $this->assertCount(0, Http::recorded(fn (Request $r): bool => str_contains($r->url(), '/jobs')), 'a head the run list holds open needs no jobs read');

        CiAwait::query()->update(['last_read_at' => null]);
        $this->runSweep();

        $jobReads = array_map(static fn (array $pair): string => (string) parse_url($pair[0]->url(), PHP_URL_PATH), Http::recorded(fn (Request $r): bool => str_contains($r->url(), '/jobs'))->all());
        $this->assertSame(['/repos/octo/widgets/actions/runs/2/jobs'], array_values($jobReads), 'run 1 is superseded by run 2 and run 3 no commit started');
        $this->assertSame(['ci_settled'], array_column($this->inbox(), 'kind'));
    }

    /** A jobs read that fails is a failed read: nothing is sent and the await is kept with the error. */
    public function test_a_jobs_read_that_fails_keeps_the_await_and_sends_nothing(): void
    {
        $this->seedAwait('seat-a');
        $this->jobsRefused = [1 => 502];
        $this->fakeGitHub([[$this->runs([['CI', 'completed', 'success']])]]);

        $this->postRunCompleted(self::SHA)->assertOk();

        $this->assertSame([], $this->inbox());
        $this->assertSame('GitHub answered HTTP 502 to the jobs read of run 1', CiAwait::query()->sole()->last_error);
    }

    public function test_a_jobs_read_github_does_not_answer_names_the_jobs_read(): void
    {
        $this->seedAwait('seat-a');
        $this->jobsRefused = [1 => 0];
        $this->fakeGitHub([[$this->runs([['CI', 'completed', 'success']])]]);

        $this->postRunCompleted(self::SHA)->assertOk();

        $this->assertSame([], $this->inbox());
        $this->assertSame('GitHub did not answer the jobs read of run 1: cURL error 28: Operation timed out', CiAwait::query()->sole()->last_error);
    }

    /**
     * A 404 on a jobs read is NOT the repo being unreadable: the same token just listed the run, so
     * the run went away between the reads. It is retried, never ended as `ci_await_unreadable`.
     */
    public function test_a_jobs_read_answering_404_is_retried_not_ended_as_unreadable(): void
    {
        $this->seedAwait('seat-a');
        $this->jobsRefused = [1 => 404];
        $this->fakeGitHub([[$this->runs([['CI', 'completed', 'success']])]]);

        $this->postRunCompleted(self::SHA)->assertOk();

        $this->assertSame([], $this->inbox(), 'no ci_await_unreadable');
        $this->assertStringContainsString('404', (string) CiAwait::query()->sole()->last_error);
    }
}
