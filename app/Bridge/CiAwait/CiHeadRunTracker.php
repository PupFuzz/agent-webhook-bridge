<?php

namespace App\Bridge\CiAwait;

use App\Bridge\Support\RedactedErrorText;
use App\Models\CiHeadRun;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Records every `workflow_run` delivery — `requested`, `in_progress`, `completed` — as the run's
 * row in `ci_head_runs` (card#11667), so whether a head is settled is decided from what GitHub
 * already TOLD the bridge, with no GitHub read.
 *
 * ⭐ RUN BEFORE DISPATCH, IN THE REQUEST. The aggregate is decided by a handler inside the dispatch
 * loop, which must see the run this delivery reports; and the write is one indexed statement.
 *
 * ⭐ A ROW NEVER MOVES BACKWARDS. Deliveries are not ordered: a `requested` can arrive after its
 * `completed`, and an operator can redeliver an old one. A delivery is applied only when its
 * `run_attempt` is later than the row's, or equal with a status at least as far along
 * (`requested`/`queued`/`waiting` < `in_progress` < `completed`). The test is the UPDATE's own
 * WHERE clause, so two concurrent deliveries for one run cannot interleave a read and a write.
 */
final class CiHeadRunTracker
{
    public const EVENT_PREFIX = 'workflow_run.';

    private const FULL_SHA = '/\A[0-9a-f]{40}\z/';

    /** @param  array<mixed>  $payload */
    public function record(string $provider, string $eventType, string $scopeId, array $payload): void
    {
        if ($provider !== 'github' || ! str_starts_with($eventType, self::EVENT_PREFIX)) {
            return;
        }
        $row = self::row($scopeId, $payload);
        if ($row === null) {
            return;
        }

        try {
            if (CiHeadRun::query()->insertOrIgnore([$row + ['created_at' => now(), 'updated_at' => now()]]) === 1) {
                return;
            }

            $attempt = $row['run_attempt'] ?? 0;
            $rank = self::statusRank($row['status']);
            $update = $row;
            if ($update['pr'] === null) {
                unset($update['pr']);
            }
            CiHeadRun::query()->where('run_id', $row['run_id'])
                ->where(fn ($q) => $q->whereRaw('coalesce(run_attempt, 0) < ?', [$attempt])
                    ->orWhere(fn ($q) => $q->whereRaw('coalesce(run_attempt, 0) = ?', [$attempt])
                        ->whereRaw("(case status when 'completed' then 2 when 'in_progress' then 1 else 0 end) <= ?", [$rank])))
                ->update($update + ['updated_at' => now()]);
        } catch (Throwable $e) {
            // Never the delivery's 5xx: the dispatch that follows answers for the database. A run
            // missed here is a run the aggregate does not count, and this line is what says so.
            Log::warning('bridge ci_head: the workflow run could not be recorded — the per-head ci_settled for its head cannot count it', [
                'repo' => $scopeId, 'head_sha' => $row['head_sha'], 'run_id' => $row['run_id'],
            ] + RedactedErrorText::logContext($e));
        }
    }

    /**
     * The tracked runs of one head, in the shape {@see HeadRuns::of()} takes.
     *
     * @return list<array{id: int, workflow: string, workflow_id: ?int, run_number: ?int, status: string, conclusion: ?string, html_url: string, event: string, run_attempt: ?int}>
     */
    public static function runsOf(string $repo, string $headSha): array
    {
        return array_values(CiHeadRun::query()->where('repo', CiAwaitService::key($repo))->where('head_sha', $headSha)->orderBy('run_id')->get()
            ->map(static fn (CiHeadRun $r): array => [
                'id' => $r->run_id,
                'workflow' => $r->workflow,
                'workflow_id' => $r->workflow_id,
                'run_number' => $r->run_number,
                'status' => $r->status,
                'conclusion' => $r->conclusion,
                'html_url' => $r->html_url,
                'event' => $r->event,
                'run_attempt' => $r->run_attempt,
            ])->all());
    }

    /** What started run `$runId`, as its deliveries said — null when none did. */
    public static function eventOf(int $runId): ?string
    {
        $event = CiHeadRun::query()->where('run_id', $runId)->value('event');

        return is_string($event) && $event !== '' ? $event : null;
    }

    /** Whether a tracked run of the head is superseded by a newer run of its workflow. */
    public static function isSuperseded(string $repo, string $headSha, int $runId): bool
    {
        return HeadRuns::of(self::runsOf($repo, $headSha))->supersedes($runId);
    }

    /**
     * The pull requests a newer push has moved off the delivered run's head, each
     * `{pr, head_sha}` with the PR's current head — or null unless EVERY pull request the head
     * belongs to has moved. Decided from the delivery itself: GitHub sends each entry of
     * `workflow_run.pull_requests` with that PR's head as it is when the delivery is made.
     *
     * ⛔ GitHub lists a PR whose head SHA OR head BRANCH matches the run, and does not say the
     * match is limited to the run's own repository, so an entry with another head SHA is not by
     * itself a PR that moved off this run's commit: a same-repo PR on the branch name a fork's run
     * came from looks exactly like it. An entry counts as moved only when its head is the run's own
     * branch in the run's own head repository and its head SHA is another commit — the one way a
     * PR this run belongs to can be listed after it moved. Any other entry, or one missing a field
     * that match reads, keeps the head current. So does a PR a tracked run of the head recorded and
     * the delivery does not name ({@see trackedPullRequestsAmong()}).
     *
     * Only a `pull_request` run qualifies; a push, scheduled or dispatched run — how a base
     * branch's CI runs — never does, and neither does a run that names no pull request.
     *
     * @param  array<mixed>  $run  the delivered `workflow_run`
     * @return ?list<array{pr: int, head_sha: string}>
     */
    public static function headReplacedBy(string $repo, array $run): ?array
    {
        $headSha = $run['head_sha'] ?? null;
        $named = is_array($run['pull_requests'] ?? null) ? $run['pull_requests'] : [];
        if (($run['event'] ?? null) !== 'pull_request' || ! is_string($headSha) || $named === []) {
            return null;
        }
        $moved = self::movedPullRequests($named, $run);
        if ($moved === null || ! self::trackedPullRequestsAmong($repo, $headSha, $moved)) {
            return null;
        }

        return array_map(static fn (int $pr, string $sha): array => ['pr' => $pr, 'head_sha' => $sha], array_keys($moved), array_values($moved));
    }

    /**
     * Each named PR's current head, keyed by PR number — or null when any entry is not one that
     * moved off the run's commit ({@see movedHead()}).
     *
     * @param  array<mixed>  $named  a delivery's `workflow_run.pull_requests`
     * @param  array<mixed>  $run  the delivered `workflow_run`
     * @return ?array<int, string>
     */
    private static function movedPullRequests(array $named, array $run): ?array
    {
        $moved = [];
        foreach ($named as $pr) {
            $entry = self::movedHead($pr, $run);
            if ($entry === null) {
                return null;
            }
            $moved[$entry[0]] = $entry[1];
        }

        return $moved;
    }

    /**
     * A `pull_requests` entry's number and current head SHA when it is a PR that moved off the
     * run's commit: same head branch, same head repository, another head SHA. Else null.
     *
     * @param  array<mixed>  $run
     * @return ?array{0: int, 1: string}
     */
    private static function movedHead(mixed $pr, array $run): ?array
    {
        $head = is_array($pr) && is_array($pr['head'] ?? null) ? $pr['head'] : [];
        $sha = $head['sha'] ?? null;
        $number = is_array($pr) ? ($pr['number'] ?? null) : null;
        if (! is_int($number) || ! is_string($sha) || $sha === $run['head_sha']) {
            return null;
        }

        return self::onRunsBranch($head, $run) ? [$number, $sha] : null;
    }

    /**
     * Whether a PR head is the run's own branch in the run's own head repository.
     *
     * @param  array<mixed>  $head  a `pull_requests` entry's `head`
     * @param  array<mixed>  $run
     */
    private static function onRunsBranch(array $head, array $run): bool
    {
        $ref = $head['ref'] ?? null;
        $repoId = is_array($head['repo'] ?? null) ? ($head['repo']['id'] ?? null) : null;
        $runRepoId = is_array($run['head_repository'] ?? null) ? ($run['head_repository']['id'] ?? null) : null;

        return is_string($ref) && $ref === ($run['head_branch'] ?? null)
            && is_int($repoId) && $repoId === $runRepoId;
    }

    /**
     * Whether every PR a tracked run of the head recorded is among `$moved` — the backstop for a
     * PR the delivery did not name, which cannot be shown to have moved.
     *
     * @param  array<int, string>  $moved
     */
    private static function trackedPullRequestsAmong(string $repo, string $headSha, array $moved): bool
    {
        $tracked = CiHeadRun::query()->where('repo', CiAwaitService::key($repo))->where('head_sha', $headSha)
            ->whereNotNull('pr')->distinct()->pluck('pr');
        foreach ($tracked as $pr) {
            if (! isset($moved[(int) $pr])) {
                return false;
            }
        }

        return true;
    }

    /** The PR a tracked run of the head named, or null when none did. */
    public static function prOf(string $repo, string $headSha): ?int
    {
        $pr = CiHeadRun::query()->where('repo', CiAwaitService::key($repo))->where('head_sha', $headSha)->whereNotNull('pr')->orderByDesc('run_id')->value('pr');

        return $pr === null ? null : (int) $pr;
    }

    /**
     * @param  array<mixed>  $payload
     * @return ?array{run_id: int, repo: string, repo_name: string, head_sha: string, workflow_id: ?int, workflow: string, run_number: ?int, run_attempt: ?int, event: string, status: string, conclusion: ?string, html_url: string, pr: ?int}
     */
    private static function row(string $scopeId, array $payload): ?array
    {
        $run = $payload['workflow_run'] ?? null;
        if (! is_array($run) || ! is_int($run['id'] ?? null) || ! is_string($run['status'] ?? null)) {
            return null;
        }
        $headSha = $run['head_sha'] ?? null;
        if (! is_string($headSha) || preg_match(self::FULL_SHA, $headSha) !== 1) {
            return null;
        }
        $prs = is_array($run['pull_requests'] ?? null) ? $run['pull_requests'] : [];
        $first = is_array($prs[0] ?? null) ? $prs[0] : [];

        return [
            'run_id' => $run['id'],
            'repo' => CiAwaitService::key($scopeId),
            'repo_name' => $scopeId,
            'head_sha' => $headSha,
            'workflow_id' => is_int($run['workflow_id'] ?? null) ? $run['workflow_id'] : null,
            'workflow' => mb_substr(is_string($run['name'] ?? null) ? $run['name'] : '', 0, 255),
            'run_number' => is_int($run['run_number'] ?? null) ? $run['run_number'] : null,
            'run_attempt' => is_int($run['run_attempt'] ?? null) ? $run['run_attempt'] : null,
            'event' => mb_substr(is_string($run['event'] ?? null) ? $run['event'] : '', 0, 64),
            'status' => mb_substr($run['status'], 0, 32),
            'conclusion' => is_string($run['conclusion'] ?? null) ? mb_substr($run['conclusion'], 0, 32) : null,
            'html_url' => mb_substr(is_string($run['html_url'] ?? null) ? $run['html_url'] : '', 0, 512),
            'pr' => is_int($first['number'] ?? null) ? $first['number'] : null,
        ];
    }

    private static function statusRank(string $status): int
    {
        return match ($status) {
            'completed' => 2,
            'in_progress' => 1,
            default => 0,
        };
    }
}
