<?php

namespace App\Bridge\CiAwait;

use App\Bridge\Exceptions\CiRunsReadException;
use App\Models\CiAwait;

/**
 * The payload and summary of each event a seat gets about a stored await, `ci_settled`
 * ({@see HeadRuns}) and `ci_red` ({@see CiRedNotice}) excepted. An agent acts on the words of a summary.
 */
final class CiAwaitMessages
{
    /** @return array<string, mixed> */
    public static function expiredPayload(CiAwait $await): array
    {
        return [
            'repo' => $await->repo_name,
            'head_sha' => $await->head_sha,
            'pr' => $await->pr,
            'registered_at' => HeadRuns::instant($await->created_at),
            'expires_at' => HeadRuns::instant($await->expires_at),
            'last_read_at' => $await->last_read_at === null ? null : HeadRuns::instant($await->last_read_at),
            'last_error' => $await->last_error,
            'open_jobs' => $await->open_jobs,
        ];
    }

    public static function expiredSummary(CiAwait $await): string
    {
        return 'Stopped waiting for CI on '.self::head($await)
            .' — the await expired before every run and job was seen terminal'
            .self::openJobsClause($await)
            .self::lastErrorClause($await)
            .'. Run ci-read on this head, or re-register with ci_await.';
    }

    /**
     * @param  ?list<array{id: int, workflow: string, workflow_id: ?int, run_number: ?int, status: string, conclusion: ?string, html_url: string, event: string, run_attempt: ?int}>  $runs  null when the tracked runs could not be read
     * @return array<string, mixed>
     */
    public static function overduePayload(CiAwait $await, ?array $runs): array
    {
        return [
            'repo' => $await->repo_name,
            'head_sha' => $await->head_sha,
            'pr' => $await->pr,
            'registered_at' => HeadRuns::instant($await->created_at),
            'overdue_at' => $await->overdue_at === null ? null : HeadRuns::instant($await->overdue_at),
            'overdue_basis' => $await->overdue_basis,
            'expires_at' => HeadRuns::instant($await->expires_at),
            'last_read_at' => $await->last_read_at === null ? null : HeadRuns::instant($await->last_read_at),
            'last_error' => $await->last_error,
            'open_jobs' => $await->open_jobs,
            'runs_seen' => $runs === null ? null : array_map(static fn (array $r): array => [
                'workflow' => $r['workflow'], 'status' => $r['status'], 'conclusion' => $r['conclusion'], 'html_url' => $r['html_url'],
            ], $runs),
        ];
    }

    /** @param  ?list<array{status: string, workflow: string, html_url: string}>  $runs  null when the tracked runs could not be read */
    public static function overdueSummary(CiAwait $await, ?array $runs): string
    {
        $open = $runs === null ? [] : array_values(array_filter($runs, static fn (array $r): bool => $r['status'] !== 'completed'));
        $seen = match (true) {
            $runs === null => 'the runs its workflow_run deliveries reported could not be read',
            $runs === [] => 'no workflow_run delivery for this head has reached the bridge',
            $open === [] => 'every run its workflow_run deliveries reported is completed'.($await->open_jobs === null ? ', but no read has settled the head yet' : ''),
            default => 'by the workflow_run deliveries the bridge received, still open: '.implode(', ', array_map(static fn (array $r): string => "{$r['workflow']} ({$r['status']}, {$r['html_url']})", $open)),
        };

        return 'CI on '.self::head($await)
            .' is OVERDUE — past '.($await->overdue_basis === OverdueDeadline::BASIS_OVERRIDE ? 'the deadline you set' : "this repo's normal CI time")
            .' and not yet seen with every run and job finished; '.$seen
            .self::openJobsClause($await)
            .self::lastErrorClause($await)
            .'. Check it once now with ci-read. The wait stays registered, and its ending event (ci_settled, ci_await_unreadable or ci_await_expired) still follows.';
    }

    /** @return array<string, mixed> */
    public static function unreadablePayload(CiAwait $await, CiRunsReadException $e, string $error): array
    {
        return [
            'repo' => $await->repo_name,
            'head_sha' => $await->head_sha,
            'pr' => $await->pr,
            'registered_at' => HeadRuns::instant($await->created_at),
            'status' => $e->status,
            'error' => $error,
            'remedy' => CiRunsReader::unreadableRemedy($await->repo_name),
        ];
    }

    public static function unreadableSummary(CiAwait $await, string $error): string
    {
        return 'Stopped waiting for CI on '.self::head($await)
            ." — this bridge's GitHub token cannot read that repo's workflow runs ({$error}), so no read would ever settle the wait. Tell your operator, who can "
            .CiRunsReader::unreadableRemedy($await->repo_name).'.';
    }

    /** @param  array{workflow: string, run_id: int, html_url: string, job: string, status: string}  $job */
    public static function describeJob(array $job): string
    {
        return "{$job['job']} ({$job['status']}) in {$job['workflow']} run {$job['run_id']} ({$job['html_url']})";
    }

    private static function head(CiAwait $await): string
    {
        return HeadRuns::headLabel($await->repo_name, $await->head_sha, $await->pr);
    }

    /** What the await's last read found holding it, or '' when nothing was recorded. */
    private static function openJobsClause(CiAwait $await): string
    {
        $open = $await->open_jobs;
        if ($open === null) {
            return '';
        }
        $more = $open['count'] - 1;

        return "; the bridge's last read found every run completed but {$open['count']} job".($open['count'] === 1 ? '' : 's').' still open: '
            .self::describeJob($open['first']).($more > 0 ? ", plus {$more} more" : '');
    }

    private static function lastErrorClause(CiAwait $await): string
    {
        return $await->last_error === null ? '' : " (last read failed: {$await->last_error})";
    }
}
