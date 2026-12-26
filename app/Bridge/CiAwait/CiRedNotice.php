<?php

namespace App\Bridge\CiAwait;

use App\Bridge\Dispatch\Intent;
use App\Bridge\Exceptions\CiRunsReadException;
use App\Bridge\Support\RedactedErrorText;
use App\Models\CiAwait;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `ci_red`: tells each seat awaiting a head, once, that a job of a run on it has failed, without
 * waiting for the other jobs (DL-523). Not terminal: the await stays, and nothing here changes when
 * or how its other events are sent.
 *
 * Nothing retries it. A notice that could not be decided or written is not sent for that job;
 * `ci_settled` still covers the head.
 */
final class CiRedNotice
{
    public const KIND = 'ci_red';

    /** GitHub documents `startup_failure` for a run, not for a job; accepted in case a job reports it. */
    public const CONCLUSIONS = ['failure', 'timed_out', 'startup_failure'];

    public function __construct(private readonly CiAwaitService $service) {}

    /**
     * Never throws: it runs after the response, where nothing would report a throw.
     *
     * @param  array{head_sha: string, run_id: int, run_attempt: ?int, workflow: string, job: string, conclusion: string, html_url: string}  $job
     */
    public function onJobFailed(string $repo, array $job): void
    {
        try {
            $awaits = CiAwait::query()->where('repo', CiAwaitService::key($repo))->where('head_sha', $job['head_sha'])->orderBy('id')->get();
            $now = Carbon::now();
            $untold = $awaits->filter(static fn (CiAwait $a): bool => $a->red_sent_at === null && $a->expires_at->isAfter($now));
            if ($untold->isEmpty() || ! $this->startedByCommit($repo, $job, $awaits)) {
                return;
            }
            foreach ($untold as $await) {
                $this->service->claimOnce($await, self::intent($await, $job), 'red_sent_at', Carbon::now());
            }
        } catch (Throwable $e) {
            Log::warning('bridge ci_await: a failed job could not be handled, so no ci_red was sent for it — any await on this head is kept, and ci_settled still follows', [
                'repo' => $repo, 'head_sha' => $job['head_sha'], 'run_id' => $job['run_id'],
            ] + RedactedErrorText::logContext($e));
        }
    }

    /**
     * Whether a commit started the job's run ({@see HeadRuns::COMMIT_EVENTS}). The job payload does
     * not say, so it is read off the run's own tracked delivery, else asked of GitHub once; no
     * answer is no. The awaits hold the outcome of the settle's own reads, so this one's is not kept.
     *
     * @param  array{head_sha: string, run_id: int}  $job
     * @param  Collection<int, CiAwait>  $awaits  every await on the head
     */
    private function startedByCommit(string $repo, array $job, Collection $awaits): bool
    {
        $event = CiHeadRunTracker::eventOf($job['run_id']);
        if ($event === null) {
            $context = ['repo' => $repo, 'head_sha' => $job['head_sha'], 'run_id' => $job['run_id']];
            if ($awaits->contains(static fn (CiAwait $a): bool => $a->retry_not_before?->isFuture() === true)) {
                Log::info('bridge ci_await: no ci_red for a failed job — what started its run is not known, and GitHub may not be asked before the head\'s retry_not_before', $context);

                return false;
            }
            try {
                $event = CiAwaitService::runEvent($repo, $job['run_id']);
            } catch (CiRunsReadException $e) {
                Log::warning('bridge ci_await: no ci_red for a failed job — what started its run could not be read', $context + ['error' => $e->getMessage()]);

                return false;
            }
        }

        return in_array($event, HeadRuns::COMMIT_EVENTS, true);
    }

    /** @param  array{head_sha: string, run_id: int, run_attempt: ?int, workflow: string, job: string, conclusion: string, html_url: string}  $job */
    private static function intent(CiAwait $await, array $job): Intent
    {
        return CiAwaitService::intent(
            $await,
            self::KIND,
            "A job failed on {$await->repo_name}@".substr($await->head_sha, 0, 12).($await->pr === null ? '' : " (PR #{$await->pr})")
                .": {$job['job']} → {$job['conclusion']} in {$job['workflow']} run {$job['run_id']} ({$job['html_url']})."
                .' This is an early notice, not a verdict: other jobs may still be running, and a job its workflow allows to fail (continue-on-error) reads the same while its run can still succeed.'
                .' The wait stays registered, and its ending event (ci_settled, ci_await_unreadable or ci_await_expired) still follows. This notice is sent once per wait, so a later failure or a re-run sends no other.',
            [
                'repo' => $await->repo_name,
                'head_sha' => $await->head_sha,
                'pr' => $await->pr,
                'workflow' => $job['workflow'],
                'run_id' => $job['run_id'],
                'run_attempt' => $job['run_attempt'],
                'job' => $job['job'],
                'conclusion' => $job['conclusion'],
                'html_url' => $job['html_url'],
            ],
        );
    }
}
