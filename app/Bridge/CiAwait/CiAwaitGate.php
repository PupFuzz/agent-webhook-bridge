<?php

namespace App\Bridge\CiAwait;

use App\Bridge\Check\EventConsumers\EventConsumerReconciler;
use Illuminate\Contracts\Foundation\Application;

/**
 * Where an inbound `workflow_run.completed` reaches the `ci_settled` detector (card#11200 /
 * DL-452), and a failed `workflow_job.completed` reaches `ci_red` ({@see CiRedNotice}, DL-523).
 * Install-wide rather than per agent: the seat awaiting a head need not be one of the agents
 * subscribed to its repo, so this runs once per delivery, beside the dispatch loop.
 *
 * ⭐ AFTER THE RESPONSE. Either may read GitHub, and GitHub does not retry a failed delivery on its
 * own (DL-183), so nothing they do is worth delaying or failing the delivery's answer —
 * {@see CiAwaitService::onWorkflowRunCompleted()} and {@see CiRedNotice::onJobFailed()} never
 * throw. (An operator CAN redeliver one by hand from the webhook's settings; that is why the
 * delivered run carries its `run_attempt`.)
 */
final class CiAwaitGate
{
    /**
     * The events this gate acts on — also what `bridge:check`'s event-consumer
     * reconciliation counts it as consuming ({@see EventConsumerReconciler::installWideConsumed()}),
     * so the two cannot disagree.
     */
    public const CONSUMED_EVENT_TYPES = [self::RUN_COMPLETED, self::JOB_COMPLETED];

    private const RUN_COMPLETED = 'workflow_run.completed';

    private const JOB_COMPLETED = 'workflow_job.completed';

    private const FULL_SHA = '/\A[0-9a-f]{40}\z/';

    public function __construct(
        private readonly Application $app,
        private readonly CiAwaitService $awaits,
        private readonly CiRedNotice $red,
    ) {}

    /** @param  array<mixed>  $payload */
    public function schedule(string $provider, string $eventType, string $scopeId, array $payload): void
    {
        if ($provider !== 'github') {
            return;
        }
        if ($eventType === self::RUN_COMPLETED) {
            $this->scheduleSettle($scopeId, $payload);
        } elseif ($eventType === self::JOB_COMPLETED && ($job = self::failedJob($payload)) !== null) {
            $this->app->terminating(fn () => $this->red->onJobFailed($scopeId, $job));
        }
    }

    /** @param  array<mixed>  $payload */
    private function scheduleSettle(string $scopeId, array $payload): void
    {
        $run = $payload['workflow_run'] ?? null;
        $headSha = is_array($run) ? ($run['head_sha'] ?? null) : null;
        if (! is_string($headSha) || preg_match(self::FULL_SHA, $headSha) !== 1) {
            return;
        }

        // The delivered run, so the read for this delivery can count its listed row completed even
        // where the list API still lags the webhook (CiAwaitService's overlay), and refuses a list
        // that does not carry it at all as partial (card#12197). No readable id, neither.
        $delivered = is_int($run['id'] ?? null) ? [
            'id' => $run['id'],
            'workflow' => is_string($run['name'] ?? null) ? $run['name'] : '',
            'workflow_id' => is_int($run['workflow_id'] ?? null) ? $run['workflow_id'] : null,
            'run_number' => is_int($run['run_number'] ?? null) ? $run['run_number'] : null,
            'conclusion' => is_string($run['conclusion'] ?? null) ? $run['conclusion'] : null,
            'html_url' => is_string($run['html_url'] ?? null) ? $run['html_url'] : '',
            'event' => is_string($run['event'] ?? null) ? $run['event'] : '',
            'run_attempt' => is_int($run['run_attempt'] ?? null) ? $run['run_attempt'] : null,
        ] : null;

        $this->app->terminating(fn () => $this->awaits->onWorkflowRunCompleted($scopeId, $headSha, $delivered, $run));
    }

    /**
     * The delivered job when it failed and names what a `ci_red` says of it, else null. Its strings
     * are bounded as {@see CiHeadRunTracker} bounds a run's.
     *
     * @param  array<mixed>  $payload
     * @return ?array{head_sha: string, run_id: int, run_attempt: ?int, workflow: string, job: string, conclusion: string, html_url: string}
     */
    private static function failedJob(array $payload): ?array
    {
        $job = $payload['workflow_job'] ?? null;
        if (! is_array($job) || ! in_array($job['conclusion'] ?? null, CiRedNotice::CONCLUSIONS, true)
            || ! is_int($job['run_id'] ?? null) || ! is_string($job['name'] ?? null) || ! is_string($job['html_url'] ?? null)
            || ! is_string($job['head_sha'] ?? null)) {
            return null;
        }

        return [
            'head_sha' => $job['head_sha'],
            'run_id' => $job['run_id'],
            'run_attempt' => is_int($job['run_attempt'] ?? null) ? $job['run_attempt'] : null,
            'workflow' => mb_substr(is_string($job['workflow_name'] ?? null) ? $job['workflow_name'] : '', 0, 255),
            'job' => mb_substr($job['name'], 0, 255),
            'conclusion' => $job['conclusion'],
            'html_url' => mb_substr($job['html_url'], 0, 512),
        ];
    }
}
