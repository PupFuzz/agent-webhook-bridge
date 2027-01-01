<?php

namespace App\Bridge\CiAwait;

use App\Bridge\Dispatch\Actor;
use App\Bridge\Dispatch\Intent;
use App\Bridge\Dispatch\IntentLog;
use App\Bridge\Exceptions\CiRunsReadException;
use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Scheduling\Handlers\CiAwaitSweepJob;
use App\Bridge\Scheduling\JobRegistry;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\AuthoredIntentPush;
use App\Bridge\Support\HandlerRegistry;
use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Support\SubscriptionRegistry;
use App\Models\CiAwait;
use App\Models\WebhookEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * The life of a `ci_await`: a seat declares that it waits for CI on one head SHA, and the bridge tells
 * it when CI there has finished, so the seat stops polling GitHub.
 *
 * ⭐ THE GUARANTEE. One terminal event per await (`ci_settled`, `ci_await_unreadable` or
 * `ci_await_expired`), written to the seat's inbox at least once and idempotent by its line id, then
 * pushed live once — the push carries no line id and is unconfirmed, so the inbox line is what
 * reaches a seat whose channel was down. `docs/board-tools.md` § `ci_await` and `ci_await_cancel`
 * defines the id. ⚠ One exception: an await whose inbox still cannot be written
 * {@see EMIT_GIVE_UP_AFTER_SECONDS} past its expiry is deleted UNDELIVERED and logged as an error.
 * `ci_settled` follows CI finishing by at most the time until the sweep next reads the head
 * ({@see sweepUnsettled()}), PROVIDED THE SWEEP RUNS — a pass needs a webhook or `bridge:tick`.
 *
 * ⭐ SETTLED is {@see HeadRuns}' answer over the runs a commit started ({@see HeadRuns::ofCommit()}),
 * ⛔ AND EVERY JOB OF EVERY DECIDING RUN MUST BE `completed` TOO ({@see CiRunsReader::openJobs()}): the
 * run list can say a run is `completed` while its jobs read still lists one `in_progress`, and a
 * `ci_settled` sent then is the await's ONE event, never followed by the real finish. Jobs are read
 * only once the run list says settled; one still open keeps the await, recorded as `open_jobs` for
 * the overdue and expired events to name. The payload's verdict is run-level; the authoritative one
 * is `ci-read`'s, which the summary names.
 *
 * ⭐ LEVEL-TRIGGERED: THE SWEEP CARRIES CORRECTNESS, DELIVERIES ARE ACCELERATORS. A delivery's read
 * settles only the awaits it loaded, a registration's read can see a list that lags, and a final
 * delivery can be lost; any of those leaves an await that no further event will touch. So nothing
 * here depends on an event: the sweep reads every unsettled, unexpired head whose last read is
 * stale. The delivered-run overlay, the registration cooldown, `retry_not_before` and the claim
 * make it sooner or cheaper; none of them is what wakes a seat.
 *
 * ⭐ NO AWAIT, NO READ. {@see onWorkflowRunCompleted()} looks the head up in `ci_awaits` before
 * anything else, so a run completing on a head nobody awaits costs one indexed query and no GitHub
 * request. A head that IS awaited costs one paginated runs read per completed run on it, plus the
 * sweep's reads.
 *
 * ⭐ ONE EVENT PER AWAIT, BY CLAIM. Two `workflow_run.completed` deliveries for the last two runs of
 * one head can both read "all terminal", so each emit first DELETES its await row, and emits only
 * when that delete removed it ({@see claimAndEmit()}). `ci_await_overdue` and `ci_red`
 * ({@see CiRedNotice}) are not terminal: they are claimed on a stamp, and the await stays
 * ({@see claimOnce()}).
 *
 * ⚠ A READ THAT FAILS EMITS NOTHING, unless it says the repo cannot be read ({@see readFailed()}).
 * The await is kept with the error, the sweep reads the head again, and if no read ever answers the
 * seat gets `ci_await_expired` carrying the last error. A list that omits a run already known on the
 * head is a failed read ({@see KnownRuns}). A head with a `retry_not_before` still in the future is
 * not read by anything: not by a delivery, a registration or the sweep.
 *
 * ⚠ `repo` IS STORED LOWER-CASE and every lookup lower-cases its input, so SQLite (case-sensitive
 * `=`) and MariaDB (case-insensitive collation) find the same rows; `repo_name` keeps the configured
 * subscription spelling, which is what the token resolver, the API and the events use.
 */
final class CiAwaitService
{
    public const SETTLED = 'ci_settled';

    public const EXPIRED = 'ci_await_expired';

    /**
     * Sent ONCE per await when it passes its overdue deadline still unsettled. NOT
     * terminal: the await stays stored, and `ci_settled`, `ci_await_unreadable` or
     * `ci_await_expired` still follows. {@see emitOverdue()}.
     */
    public const OVERDUE = 'ci_await_overdue';

    /** Sent instead of waiting out the expiry when GitHub will not let this install read the repo. */
    public const UNREADABLE = 'ci_await_unreadable';

    /** `read_skipped` when the head is waiting for the read that confirms a 401 or 403. */
    public const UNREADABLE_UNCONFIRMED = 'unreadable_unconfirmed';

    /** `read_skipped` when the calling seat's registration read budget is spent. */
    public const SEAT_READ_LIMITED = 'seat_read_limited';

    /** The rate-limiter key prefix of a seat's registration reads; `bridge:check` probes the same store. */
    public const SEAT_READ_LIMITER_PREFIX = 'ci-await-seat-reads:';

    /**
     * How long past `expires_at` an await whose event keeps failing to reach its seat's inbox is
     * kept before it is dropped, logged as an error. Without it one seat's broken inbox would hold
     * its rows, and the expiry pass's work on them, forever.
     */
    public const EMIT_GIVE_UP_AFTER_SECONDS = 86400;

    public function __construct(
        private readonly HandlerRegistry $handlers,
        private readonly IntentLog $intents,
    ) {}

    /** The stored lookup key of a repo: lower-case, as GitHub compares repo names. */
    public static function key(string $repo): string
    {
        return strtolower($repo);
    }

    /**
     * The configured spelling of `$repo` among this install's GitHub subscriptions (compared
     * case-insensitively, as GitHub compares repo names), or null when no agent here subscribes to
     * it — this install receives no GitHub events for that repo, so nothing would ever settle it.
     */
    public static function receivedRepo(string $repo): ?string
    {
        foreach (self::receivedRepos() as $received) {
            if (self::key($received) === self::key($repo)) {
                return $received;
            }
        }

        return null;
    }

    /**
     * Every GitHub repo this install receives events for — the repos `ci_await` accepts, except one
     * declared to have no CI ({@see CiAwaitConfig::noCiRepos()}, which the tool refuses after this
     * lookup) — once each, in the first configured spelling. `$configs` are the agent configs to read
     * (null: load them from the config dir, which throws {@see ConfigException} on one that will not load).
     *
     * @param  ?list<AgentConfig>  $configs
     * @return list<string>
     */
    public static function receivedRepos(?array $configs = null): array
    {
        $repos = [];
        foreach ($configs ?? (new SubscriptionRegistry((string) config('bridge.config_dir')))->agentConfigs() as $cfg) {
            foreach ($cfg->subscriptions as $sub) {
                if ($sub->provider === 'github') {
                    $repos[self::key($sub->scopeId)] ??= $sub->scopeId;
                }
            }
        }

        return array_values($repos);
    }

    /**
     * Whether this install holds a stored `workflow_run` delivery from `$repoName` (the configured
     * spelling, which is the delivered one). TRUE is evidence the repo's webhook sends workflow runs
     * here; FALSE is not evidence it does not — retention may have pruned them, or no run has
     * completed since the webhook was added.
     */
    public static function hasRecordedWorkflowRun(string $repoName): bool
    {
        return WebhookEvent::query()
            ->where('provider', 'github')
            ->where('scope_id', $repoName)
            ->where('event_type', 'like', 'workflow_run.%')
            ->exists();
    }

    /**
     * How many OTHER heads `$agent` is awaiting, and whether it already awaits this one — what the
     * per-seat cap is judged on. A refresh of an existing await is never capped.
     *
     * @return array{others: int, this_head: bool}
     */
    public function seatLoad(string $agent, string $repoName, string $headSha): array
    {
        $mine = CiAwait::query()->where('agent', $agent);
        $thisHead = $mine->clone()->where('repo', self::key($repoName))->where('head_sha', $headSha)->exists();

        return ['others' => $mine->clone()->count() - ($thisHead ? 1 : 0), 'this_head' => $thisHead];
    }

    /**
     * Store (or refresh) `$agent`'s await on the head and make sure the sweep exists. A database
     * failure propagates: until this returns, nothing is stored and the caller may say so.
     *
     * The overdue deadline is `$overdue` from now on a NEW await. A refresh keeps the
     * deadline it has unless `$overdue` is the caller's own ({@see OverdueDeadline::override()}) or
     * it has none (a row stored before the column), and never moves it once its
     * `ci_await_overdue` was sent: one per await.
     *
     * @return bool whether an existing await was refreshed
     */
    public function store(string $agent, string $repoName, string $headSha, ?int $pr, int $ttlSeconds, OverdueDeadline $overdue): bool
    {
        $refreshed = $this->upsert($agent, $repoName, $headSha, $pr, Carbon::now()->addSeconds($ttlSeconds), $overdue);
        $this->declareSweep();

        return $refreshed;
    }

    /**
     * Read the head once for a just-stored await, so CI that finished before the seat registered
     * settles it now. NEVER THROWS: the await is already stored, so a failure here — the read, the
     * claim, the database — is reported as `unmeasured`, never as "nothing was stored".
     *
     * The read is skipped, and the answer's `read_skipped` says why, when a read of the head ANSWERED
     * within `$cooldownSeconds` (`cooldown`), while the head waits for a known instant (`rate_limited`
     * or {@see UNREADABLE_UNCONFIRMED}), and when the seat has spent its `$seatReadsPerHour`
     * ({@see SEAT_READ_LIMITED}). That changes nothing for the await: a recent read of the head need not
     * have included it, and the sweep reads the head like any other ({@see sweepUnsettled()}).
     *
     * ⛔ A READ THAT SAYS THE REPO CANNOT BE READ ends this seat's await with NO event, because the
     * caller refuses the registration; any other seat's await on the head gets `ci_await_unreadable`.
     */
    public function evaluateRegistration(string $agent, string $repoName, string $headSha, ?int $pr, int $cooldownSeconds, int $seatReadsPerHour): RegistrationAnswer
    {
        $key = self::key($repoName);
        $head = HeadEvaluation::notRead();
        $skipped = null;
        $seatRetryAt = null;
        try {
            $cooling = $cooldownSeconds > 0 && CiAwait::query()->where('repo', $key)->where('head_sha', $headSha)
                ->whereNull('last_error')->where('last_read_at', '>=', Carbon::now()->subSeconds($cooldownSeconds))->exists();
            if ($cooling) {
                $skipped = 'cooldown';
            } elseif (! self::seatMayRead($agent, $seatReadsPerHour, $seatRetryAt)) {
                // The instant goes in the answer and never in the `retry_not_before` column, which is
                // the head's GitHub rate-limit record and would stop delivery and sweep reads too.
                $skipped = self::SEAT_READ_LIMITED;
            } else {
                $mineId = CiAwait::query()->where('agent', $agent)->where('repo', $key)->where('head_sha', $headSha)->value('id');
                $head = $this->evaluate($key, $headSha, null, $mineId === null ? null : (int) $mineId);
                $skipped = ! $head->read && $head->retryNotBefore !== null ? ($head->unconfirmed ? self::UNREADABLE_UNCONFIRMED : 'rate_limited') : null;
            }
            $mine = CiAwait::query()->where('agent', $agent)->where('repo', $key)->where('head_sha', $headSha)->first();
        } catch (Throwable $e) {
            Log::warning('bridge ci_await: the await is stored, but evaluating it at registration failed — the ci_await sweep reads its head again', [
                'agent' => $agent, 'repo' => $repoName, 'head_sha' => $headSha,
            ] + RedactedErrorText::logContext($e));

            return RegistrationAnswer::unmeasured($pr, 'the await is stored, but evaluating it failed: '.RedactedErrorText::of($e));
        }
        if ($head->unreadable) {
            return RegistrationAnswer::unreadable($pr, $head->error);
        }
        $retryNotBefore = $seatRetryAt ?? $head->retryNotBefore;

        return $mine === null
            ? RegistrationAnswer::settled($pr, $head, $skipped, $retryNotBefore)
            : RegistrationAnswer::stored($mine, $head, $skipped, $retryNotBefore);
    }

    /**
     * Whether `$agent`'s registration may read GitHub now, under its per-agent budget of
     * `$perHour` reads, counting this read when it may. When it may not,
     * `$retryAt` is when the budget frees — or stays null when the limiter itself failed, which
     * is logged and also skips the read: an unmeasured budget is not read as an unbounded one.
     */
    private static function seatMayRead(string $agent, int $perHour, ?Carbon &$retryAt): bool
    {
        $limiterKey = self::SEAT_READ_LIMITER_PREFIX.$agent;
        try {
            if (RateLimiter::tooManyAttempts($limiterKey, $perHour)) {
                $retryAt = Carbon::now()->addSeconds(RateLimiter::availableIn($limiterKey));

                return false;
            }
            RateLimiter::hit($limiterKey, 3600);

            return true;
        } catch (Throwable $e) {
            Log::warning('bridge ci_await: the per-agent read limiter could not be read, so this registration skips its own runs read — the sweep and a workflow_run delivery still settle the await', [
                'agent' => $agent,
            ] + RedactedErrorText::logContext($e));

            return false;
        }
    }

    /**
     * Remove `$agent`'s own await on the head. Returns whether there was one. When there was, the
     * cancel is recorded in the same transaction ({@see CiAwaitCancellations}), so the per-head
     * aggregate sends this agent no `ci_settled` for the head either.
     */
    public function cancel(string $agent, string $repo, string $headSha): bool
    {
        return DB::transaction(static function () use ($agent, $repo, $headSha): bool {
            $removed = CiAwait::query()
                ->where('agent', $agent)
                ->where('repo', self::key($repo))
                ->where('head_sha', $headSha)
                ->delete() > 0;
            if ($removed) {
                CiAwaitCancellations::record($agent, $repo, $headSha);
            }

            return $removed;
        });
    }

    /**
     * A `workflow_run.completed` arrived for `$repo` at `$headSha`, delivering `$deliveredRun`
     * (null when the payload named no readable run id). `$workflowRun` is the delivered
     * `workflow_run` whole, from which a `ci_settled` learns whether every PR of the head moved on.
     * Never throws: it runs after the response, where nothing would report a throw.
     *
     * @param  ?array{id: int, workflow: string, workflow_id: ?int, run_number: ?int, conclusion: ?string, html_url: string, event: string, run_attempt: ?int}  $deliveredRun
     * @param  array<mixed>  $workflowRun
     */
    public function onWorkflowRunCompleted(string $repo, string $headSha, ?array $deliveredRun = null, array $workflowRun = []): void
    {
        try {
            $this->evaluate(self::key($repo), $headSha, $deliveredRun, replacedBy: CiHeadRunTracker::headReplacedBy($repo, $workflowRun));
        } catch (Throwable $e) {
            Log::warning('bridge ci_await: evaluating a completed workflow run failed — any await on this head is kept, and the ci_await sweep reads it again', [
                'repo' => $repo, 'head_sha' => $headSha,
            ] + RedactedErrorText::logContext($e));
        }
    }

    /**
     * Emit `ci_await_expired` for up to `$limit` awaits past their expiry, then drop the awaits whose
     * `ci_await_expired` could NOT be written on this attempt and that are
     * {@see EMIT_GIVE_UP_AFTER_SECONDS} past their expiry. An await is never dropped without an
     * attempt in the same pass: an inbox that was fixed since the last failure takes the line.
     *
     * An await whose emit failed within the last `$retryAfterSeconds` is not tried again on this
     * pass, and one that has failed before is tried only after every never-failed due await — so a
     * seat whose inbox cannot be written, however many awaits it holds, never fills the pass ahead
     * of anyone else's expiry, whatever the jitter between passes. One whose settle failed before
     * it expired is tried as an expiry like any other.
     *
     * @return array{emitted: int, failed: int, dropped: int}
     */
    public function expireDue(int $limit, int $retryAfterSeconds): array
    {
        $now = Carbon::now();
        $due = CiAwait::query()->where('expires_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('emit_failed_at')->orWhere('emit_failed_at', '<', $now->copy()->subSeconds($retryAfterSeconds)))
            ->orderByRaw('emit_failed_at is not null')->orderBy('expires_at')->orderBy('id')
            ->limit($limit)->get();
        $emitted = 0;
        $failed = 0;
        $dropped = 0;
        $giveUpBefore = $now->copy()->subSeconds(self::EMIT_GIVE_UP_AFTER_SECONDS);
        foreach ($due as $await) {
            $result = $this->claimAndEmit($await, self::EXPIRED, CiAwaitMessages::expiredPayload($await), CiAwaitMessages::expiredSummary($await));
            $emitted += $result === EmitResult::Emitted ? 1 : 0;
            if ($result !== EmitResult::Failed) {
                continue;
            }
            $failed++;
            if ($await->expires_at->lessThanOrEqualTo($giveUpBefore) && CiAwait::query()->whereKey($await->id)->delete() === 1) {
                $dropped++;
                Log::error('bridge ci_await: gave up on an await whose ci_await_expired could not be written to its seat\'s inbox — it is deleted UNDELIVERED; fix that inbox (bridge:check names it)', [
                    'agent' => $await->agent, 'repo' => $await->repo_name, 'head_sha' => $await->head_sha,
                    'expires_at' => HeadRuns::instant($await->expires_at),
                ]);
            }
        }

        return ['emitted' => $emitted, 'failed' => $failed, 'dropped' => $dropped];
    }

    /**
     * Send ONE `ci_await_overdue` to each of up to `$limit` unexpired awaits past their
     * overdue deadline that were not sent one yet, deadline first. The await is KEPT: it still ends
     * in `ci_settled`, `ci_await_unreadable` or `ci_await_expired`.
     *
     * ⭐ ONE PER AWAIT, BY CLAIM on `overdue_sent_at` ({@see claimOnce()}).
     *
     * An inbox that cannot be written rolls the stamp back and marks `emit_failed_at`, as any emit
     * does: that await is tried again after `$retryAfterSeconds`, and only after every never-failed
     * due one, so one seat's broken inbox never fills the pass ahead of anyone else's. A send that
     * reached the inbox clears the mark — that inbox takes lines again.
     *
     * The event carries what the bridge last saw: the await's own last read (its error, and the job
     * it found holding the head — `open_jobs`), and the runs the
     * head's `workflow_run` deliveries reported ({@see CiHeadRunTracker}) — no GitHub read is made.
     *
     * @return array{emitted: int, failed: int}
     */
    public function emitOverdue(int $limit, int $retryAfterSeconds): array
    {
        $now = Carbon::now();
        $due = CiAwait::query()->where('overdue_at', '<=', $now)->whereNull('overdue_sent_at')->where('expires_at', '>', $now)
            ->where(fn ($q) => $q->whereNull('emit_failed_at')->orWhere('emit_failed_at', '<', $now->copy()->subSeconds($retryAfterSeconds)))
            ->orderByRaw('emit_failed_at is not null')->orderBy('overdue_at')->orderBy('id')
            ->limit($limit)->get();
        $emitted = 0;
        $failed = 0;
        foreach ($due as $await) {
            $result = $this->claimOverdue($await, $now);
            $emitted += $result === EmitResult::Emitted ? 1 : 0;
            $failed += $result === EmitResult::Failed ? 1 : 0;
        }

        return ['emitted' => $emitted, 'failed' => $failed];
    }

    /** {@see emitOverdue()}'s send for one await, through {@see claimOnce()}. Never throws. */
    private function claimOverdue(CiAwait $await, Carbon $now): EmitResult
    {
        try {
            $runs = CiHeadRunTracker::runsOf($await->repo_name, $await->head_sha);
        } catch (Throwable $e) {
            Log::warning('bridge ci_await: the head\'s tracked runs could not be read, so ci_await_overdue carries none', [
                'agent' => $await->agent, 'repo' => $await->repo_name, 'head_sha' => $await->head_sha,
            ] + RedactedErrorText::logContext($e));
            $runs = null;
        }

        $result = $this->claimOnce($await, self::intent($await, self::OVERDUE, CiAwaitMessages::overdueSummary($await, $runs), CiAwaitMessages::overduePayload($await, $runs)), 'overdue_sent_at', $now, ['emit_failed_at' => null]);
        if ($result === EmitResult::Failed) {
            self::markEmitFailed($await);
        }

        return $result;
    }

    /**
     * Send `$intent` for an await that STAYS stored, at most once per await: `$stamp` is set to `$at`
     * (with `$also`) by an UPDATE that matches only a row where it is still null, in the transaction
     * that stages the inbox line, and the line is staged only when that update changed the row. So two
     * concurrent callers send one, an await that ended meanwhile (its row gone) sends none, and an
     * inbox that cannot be written rolls the stamp back. A refresh never clears a stamp. The live
     * push follows the commit and is best-effort. Never throws.
     *
     * @param  'overdue_sent_at'|'red_sent_at'  $stamp
     * @param  array<string, null>  $also
     */
    public function claimOnce(CiAwait $await, Intent $intent, string $stamp, Carbon $at, array $also = []): EmitResult
    {
        try {
            $claimed = DB::transaction(function () use ($await, $intent, $stamp, $at, $also): bool {
                if (CiAwait::query()->whereKey($await->id)->whereNull($stamp)->update([$stamp => $at] + $also) !== 1) {
                    return false;
                }
                $this->intents->stageAuthored($await->agent, "{$intent->kind}:{$await->uuid}", microtime(true), $intent, pushed: true);

                return true;
            });
        } catch (Throwable $e) {
            Log::warning("bridge ci_await: {$intent->kind} could not be written to the seat's inbox — the await is kept and still counts as not told", [
                'agent' => $await->agent, 'repo' => $await->repo_name, 'head_sha' => $await->head_sha,
            ] + RedactedErrorText::logContext($e));

            return EmitResult::Failed;
        }
        if (! $claimed) {
            return EmitResult::ClaimedElsewhere;
        }
        $this->push($await, $intent);

        return EmitResult::Emitted;
    }

    /** @param  array<string, mixed>  $payload */
    public static function intent(CiAwait $await, string $kind, string $summary, array $payload): Intent
    {
        return new Intent(
            kind: $kind,
            subjectId: "ci:{$await->repo_name}@{$await->head_sha}",
            provider: 'bridge',
            actor: new Actor(id: null),
            summary: $summary,
            payload: $payload,
        );
    }

    /** Log an event that is staged, and push it live; the push is best-effort and never throws. */
    private function push(CiAwait $await, Intent $intent): void
    {
        $context = ['agent' => $await->agent, 'repo' => $await->repo_name, 'head_sha' => $await->head_sha];
        Log::info("bridge ci_await: {$intent->kind} emitted", $context);
        try {
            (new AuthoredIntentPush($this->handlers))->send($intent, $await->agent);
        } catch (Throwable $e) {
            Log::warning("bridge ci_await: the live push of {$intent->kind} failed — the intent is staged in the agent's inbox, which bridge:inbox surfaces", $context + RedactedErrorText::logContext($e));
        }
    }

    /** Record that this await's event did not reach its seat's inbox, so later passes back off from it. */
    private static function markEmitFailed(CiAwait $await): void
    {
        try {
            CiAwait::query()->whereKey($await->id)->update(['emit_failed_at' => Carbon::now()]);
        } catch (Throwable $e) {
            Log::warning('bridge ci_await: the failed emit could not be recorded on its await either', [
                'agent' => $await->agent, 'repo' => $await->repo_name, 'head_sha' => $await->head_sha,
            ] + RedactedErrorText::logContext($e));
        }
    }

    /**
     * Read up to `$limit` unexpired heads whose oldest READ is at least `$staleSeconds` old, or none
     * of whose awaits was ever read (a head with one unread await beside read ones counts by its
     * oldest read: the aggregate ignores the unread row), those never read first and then oldest
     * read first; a head any of whose awaits is rate limited past now is left out. Each read is
     * {@see evaluate()}, so an all-terminal head settles every await on it. This is what makes every
     * await settle without depending on any event.
     *
     * ⚑ ONE HEAD THAT THROWS DOES NOT STARVE THE REST. A head whose read raises anything the read
     * itself does not already catch is logged, its awaits are stamped as read now with the error
     * (so it takes its turn behind the others instead of heading the next pass), and the pass goes
     * on — the way {@see claimAndEmit()} isolates one await.
     *
     * @return array{read: int, failed: int} the heads actually read, and the heads whose read threw
     */
    public function sweepUnsettled(int $limit, int $staleSeconds): array
    {
        $now = Carbon::now();
        $heads = CiAwait::query()
            ->where('expires_at', '>', $now)
            ->select('repo', 'head_sha')
            ->selectRaw('min(last_read_at) as oldest_read')
            ->groupBy('repo', 'head_sha')
            ->havingRaw('(max(retry_not_before) is null or max(retry_not_before) <= ?)', [$now])
            ->havingRaw('(min(last_read_at) is null or min(last_read_at) <= ?)', [$now->copy()->subSeconds($staleSeconds)])
            ->orderByRaw('min(last_read_at) is not null')->orderBy('oldest_read')->orderBy('repo')->orderBy('head_sha')
            ->limit($limit)
            ->get();
        $read = 0;
        $failed = 0;
        foreach ($heads as $head) {
            try {
                $read += $this->evaluate((string) $head->repo, (string) $head->head_sha, null)->read ? 1 : 0;
            } catch (Throwable $e) {
                $failed++;
                Log::warning('bridge ci_await: the sweep\'s read of a head threw — it is stamped as read and the pass goes on to the next head', [
                    'repo' => $head->repo, 'head_sha' => $head->head_sha,
                ] + RedactedErrorText::logContext($e));
                try {
                    CiAwait::query()->where('repo', $head->repo)->where('head_sha', $head->head_sha)
                        ->update(['last_read_at' => Carbon::now(), 'last_error' => mb_substr(RedactedErrorText::of($e), 0, 1000), 'open_jobs' => null]);
                } catch (Throwable $stamp) {
                    Log::warning('bridge ci_await: the failed read of a head could not be stamped, so it stays first in line', [
                        'repo' => $head->repo, 'head_sha' => $head->head_sha,
                    ] + RedactedErrorText::logContext($stamp));
                }
            }
        }

        return ['read' => $read, 'failed' => $failed];
    }

    /**
     * Read the head once and settle every await on it when every deciding run, and every job of
     * each, is terminal. A jobs read that fails is a failed read like the runs read
     * ({@see readFailed()}).
     *
     * ⚠ The awaits are loaded BEFORE the read, deliberately: the read is slow, and a concurrent
     * evaluation of the same head may claim them meanwhile — {@see claimAndEmit()} is what makes
     * that safe, not the order. An await stored while the read runs is NOT in that set and is not
     * settled by it; the sweep reads its head later ({@see sweepUnsettled()}).
     *
     * @param  ?array{id: int, workflow: string, workflow_id: ?int, run_number: ?int, conclusion: ?string, html_url: string, event: string, run_attempt: ?int}  $deliveredRun
     * @param  ?int  $silentAwaitId  the await of the registration making this read: if the repo turns out unreadable it ends WITHOUT an event, because that seat is answered by the `repo_unreadable` refusal
     * @param  ?list<array{pr: int, head_sha: string}>  $replacedBy  what the delivery that led here showed; null from a sweep or a registration, which have no delivery
     */
    private function evaluate(string $key, string $headSha, ?array $deliveredRun, ?int $silentAwaitId = null, ?array $replacedBy = null): HeadEvaluation
    {
        $awaits = CiAwait::query()->where('repo', $key)->where('head_sha', $headSha)->orderBy('id')->get();
        if ($awaits->isEmpty()) {
            return HeadEvaluation::notRead();
        }

        $repoName = $awaits->first()->repo_name;
        $measuredAt = Carbon::now();
        $held = self::heldBack($awaits, $measuredAt);
        if ($held !== null) {
            return $held;
        }
        $known = KnownRuns::on($repoName, $headSha, $awaits, $deliveredRun);
        try {
            $runs = CiRunsReader::runs($repoName, $headSha);
            // Before the overlay: the delivered run is a known run, so a list that does not carry it is partial.
            $known->acceptList($runs);
            if ($deliveredRun !== null) {
                $runs = self::overlay($runs, $deliveredRun);
            }
            $head = HeadRuns::ofCommit($runs);
            $openJobs = $head->settled() ? CiRunsReader::openJobs($repoName, $head) : [];
        } catch (CiRunsReadException $e) {
            return $this->readFailed($awaits, $e, $measuredAt, $silentAwaitId);
        }
        $openRecord = $openJobs === [] ? null : ['count' => count($openJobs), 'first' => $openJobs[0]];
        CiAwait::query()->whereKey($awaits->modelKeys())->update(['last_read_at' => $measuredAt, 'last_error' => null, 'open_jobs' => $openRecord === null ? null : json_encode($openRecord, JSON_THROW_ON_ERROR),
            'retry_not_before' => null, 'unconfirmed_status' => null]);

        if ($openRecord !== null) {
            Log::info('bridge ci_await: every deciding run reads completed, but a job of one is still running — not settled; the ci_await sweep reads the head again', [
                'repo' => $repoName, 'head_sha' => $headSha, 'open_jobs' => $openRecord['count'], 'first_open_job' => CiAwaitMessages::describeJob($openRecord['first']),
            ]);
        }
        $emitFailed = [];
        if ($head->settled() && $openJobs === []) {
            foreach ($awaits as $await) {
                $settled = $head->settledPayload($await->repo_name, $await->head_sha, $await->pr, $measuredAt, HeadRuns::BASIS_GITHUB_READ, HeadRuns::SOURCE_WAIT, $replacedBy);
                if ($this->claimAndEmit($await, self::SETTLED, $settled, $head->settledSummary($await->repo_name, $await->head_sha, $await->pr, HeadRuns::BASIS_GITHUB_READ, $replacedBy), $head->fingerprint()) === EmitResult::Failed) {
                    $emitFailed[] = $await->id;
                }
            }
        }

        return HeadEvaluation::answered($head->runs, $emitFailed);
    }

    /**
     * The answer for a head that may not be read yet, null for one that may: while any of its awaits
     * carries a `retry_not_before` still in the future, every await on it is given that instant and
     * the error that set it.
     *
     * @param  Collection<int, CiAwait>  $awaits
     */
    private static function heldBack(Collection $awaits, Carbon $now): ?HeadEvaluation
    {
        $limiting = $awaits->filter(static fn (CiAwait $a): bool => $a->retry_not_before !== null && $a->retry_not_before->isAfter($now))
            ->sortByDesc(static fn (CiAwait $a): int => $a->retry_not_before->getTimestamp())->first();
        if ($limiting === null) {
            return null;
        }
        CiAwait::query()->whereKey($awaits->modelKeys())->update(['retry_not_before' => $limiting->retry_not_before, 'last_error' => $limiting->last_error, 'unconfirmed_status' => $limiting->unconfirmed_status]);
        Log::info('bridge ci_await: the head is rate limited, so it was not read — the sweep reads it after the reset', [
            'repo' => $awaits->first()?->repo_name, 'head_sha' => $limiting->head_sha, 'retry_not_before' => HeadRuns::instant($limiting->retry_not_before),
        ]);

        return HeadEvaluation::heldUntil($limiting->retry_not_before, $limiting->unconfirmed_status !== null);
    }

    /**
     * Record a failed read on every await it was made for, and keep them for the next one.
     *
     * ⛔ A READ THAT SAYS THE REPO CANNOT BE READ ENDS THEM INSTEAD ({@see forgetUnreadable()}):
     * reading again would answer the same, so the seats are told now and not at expiry. A 404 or a
     * missing token says so at once; a 401 or a non-rate-limited 403 is recorded as
     * `unconfirmed_status`, and says so only when a read at least
     * {@see CiRunsReader::CONFIRM_AFTER_SECONDS} later answers the same status with no other outcome
     * between them.
     *
     * @param  Collection<int, CiAwait>  $awaits
     */
    private function readFailed(Collection $awaits, CiRunsReadException $e, Carbon $measuredAt, ?int $silentAwaitId): HeadEvaluation
    {
        // The column holds 1000 characters; a longer error would fail the write that records it.
        $error = mb_substr($e->getMessage(), 0, 1000);
        $confirmed = $e->needsConfirmation && $awaits->contains(static fn (CiAwait $a): bool => $a->unconfirmed_status === $e->status
            && $a->last_read_at !== null && $a->last_read_at->lte($measuredAt->copy()->subSeconds(CiRunsReader::CONFIRM_AFTER_SECONDS)));
        CiAwait::query()->whereKey($awaits->modelKeys())->update(['last_read_at' => $measuredAt, 'last_error' => $error, 'open_jobs' => null, 'retry_not_before' => $e->retryNotBefore,
            'unconfirmed_status' => $e->needsConfirmation ? $e->status : null]);
        if ($e->repoUnreadable || $confirmed) {
            return HeadEvaluation::unreadable($error, $this->forgetUnreadable($awaits, $e, $error, $silentAwaitId));
        }
        Log::warning('bridge ci_await: a GitHub read of the head (its run list, or a deciding run\'s jobs — the error names which) failed, so nothing was emitted — the await is kept, the ci_await sweep reads the head again, and it expires with this error if no read answers', [
            'repo' => $awaits->first()?->repo_name, 'head_sha' => $awaits->first()?->head_sha, 'awaits' => $awaits->count(), 'error' => $error,
        ]);

        return HeadEvaluation::failed($e, $error);
    }

    /**
     * End every await in `$awaits` because GitHub will not let this install read the repo: each is
     * claimed and gets ONE `ci_await_unreadable` — by {@see claimAndEmit()}, so a concurrent
     * reader of the same head cannot emit a second — except `$silentAwaitId`, which is claimed with
     * no event (its seat is being answered by a refusal). An await whose event could not be written
     * is kept, as for any emit, and the next read of its head tries again.
     *
     * @param  Collection<int, CiAwait>  $awaits
     * @return list<int> the awaits whose event could not be written
     */
    private function forgetUnreadable(Collection $awaits, CiRunsReadException $e, string $error, ?int $silentAwaitId): array
    {
        $first = $awaits->first();
        Log::warning('bridge ci_await: GitHub will not let this install read the repo\'s workflow runs, so every await on this head is ended now with ci_await_unreadable instead of being left to expire', [
            'repo' => $first?->repo_name, 'head_sha' => $first?->head_sha, 'awaits' => $awaits->count(), 'error' => $error,
        ]);
        $failed = [];
        foreach ($awaits as $await) {
            if ($await->id === $silentAwaitId) {
                CiAwait::query()->whereKey($await->id)->delete();

                continue;
            }
            if ($this->claimAndEmit($await, self::UNREADABLE, CiAwaitMessages::unreadablePayload($await, $e, $error), CiAwaitMessages::unreadableSummary($await, $error)) === EmitResult::Failed) {
                $failed[] = $await->id;
            }
        }

        return $failed;
    }

    /**
     * The list as it stands once the delivered run is known to be completed, which the list API can
     * lag the webhook in showing: its row is marked completed (taking the delivery's conclusion where
     * the list has none). A listed row whose `run_attempt` is LATER than the delivered one, or where either attempt is unknown, is left as
     * listed: the delivery may be for an earlier attempt of a run that has since been re-run.
     *
     * ⛔ A DELIVERED RUN THE LIST DOES NOT CARRY IS NOT ADDED. A run a commit started is refused before
     * this as a partial list unless GitHub says it is gone ({@see KnownRuns}); one no commit started is
     * not counted by the settle either way. Appending it would turn an EMPTY list read for a delivery
     * into a one-run list, completed, and settle the head GREEN with its other runs still queued.
     *
     * @param  list<array{id: int, workflow: string, workflow_id: ?int, run_number: ?int, status: string, conclusion: ?string, html_url: string, event: string, run_attempt: ?int}>  $runs
     * @param  array{id: int, workflow: string, workflow_id: ?int, run_number: ?int, conclusion: ?string, html_url: string, event: string, run_attempt: ?int}  $delivered
     * @return list<array{id: int, workflow: string, workflow_id: ?int, run_number: ?int, status: string, conclusion: ?string, html_url: string, event: string, run_attempt: ?int}>
     */
    private static function overlay(array $runs, array $delivered): array
    {
        foreach ($runs as $i => $run) {
            if ($run['id'] === $delivered['id']) {
                if ($run['run_attempt'] === null || $delivered['run_attempt'] === null || $run['run_attempt'] > $delivered['run_attempt']) {
                    return $runs;
                }
                $runs[$i]['status'] = 'completed';
                $runs[$i]['conclusion'] = $delivered['conclusion'] ?? $run['conclusion'];

                return $runs;
            }
        }

        return $runs;
    }

    /**
     * Claim the await by deleting it, and emit only if this call's delete removed it. The inbox
     * line is written inside the same transaction, so a staging failure rolls the claim back and
     * the await survives; the live push runs after the commit and is best-effort.
     *
     * ⭐ NEVER THROWS. A failure to claim or stage is THIS await's: it is logged naming the seat,
     * recorded on this row only (`emit_failed_at`) and answered {@see EmitResult::Failed}, so the
     * caller's loop goes on to the next await — one seat's unwritable inbox holds back no one
     * else's. The row is emitted again on a later pass: the sweep reads its head again, and expiry
     * retries it ({@see expireDue()}).
     *
     * `$settledState` is a `ci_settled`'s {@see HeadRuns::fingerprint()}: it is recorded in
     * {@see CiHeadSettlementLedger} in the same transaction, so the per-head aggregate does not send
     * this seat the same settled state again once the await is gone. ⛔ The ledger is
     * written here, never consulted: the await promises a push, and a row already there
     * — the aggregate's, from before the await existed, or an earlier settled await's on the same
     * head — may have reached the seat only as an inbox line (a `route_intents: false` channel), so
     * the await sends its own `ci_settled` from its GitHub read. Cost: a `route_intents: true` seat
     * that registers after the aggregate's event gets the same state pushed twice.
     *
     * @param  array<string, mixed>  $payload
     */
    private function claimAndEmit(CiAwait $await, string $kind, array $payload, string $summary, ?string $settledState = null): EmitResult
    {
        $intent = self::intent($await, $kind, $summary, $payload);

        try {
            $claimed = DB::transaction(function () use ($await, $intent, $settledState): bool {
                if (CiAwait::query()->whereKey($await->id)->delete() !== 1) {
                    return false;
                }
                if ($settledState !== null) {
                    CiHeadSettlementLedger::claim($await->agent, $await->repo, $await->head_sha, $settledState);
                }
                $this->intents->stageAuthored($await->agent, "ci_await:{$await->uuid}", microtime(true), $intent, pushed: true);

                return true;
            });
        } catch (Throwable $e) {
            Log::warning("bridge ci_await: {$kind} could not be written to the seat's inbox — the await is kept and emitted again on a later pass", [
                'agent' => $await->agent, 'repo' => $await->repo_name, 'head_sha' => $await->head_sha,
            ] + RedactedErrorText::logContext($e));
            self::markEmitFailed($await);

            return EmitResult::Failed;
        }
        if (! $claimed) {
            return EmitResult::ClaimedElsewhere;
        }

        $this->push($await, $intent);

        return EmitResult::Emitted;
    }

    private function upsert(string $agent, string $repoName, string $headSha, ?int $pr, Carbon $expiresAt, OverdueDeadline $overdue): bool
    {
        // ⛔ attempts: 2. The transaction makes a refused refresh store nothing, but its UPDATE holds a
        // gap lock until commit, so two same-head registrations by one seat can deadlock on MariaDB
        // (error 1213). Laravel rolls the loser back and runs this again; by then the winner's row
        // exists, so the retry's UPDATE matches it and takes the refresh path. A second deadlock
        // propagates and is refused as a store fault, which is what it then is.
        return DB::transaction(fn (): bool => $this->upsertRow($agent, $repoName, $headSha, $pr, $expiresAt, $overdue), attempts: 2);
    }

    private function upsertRow(string $agent, string $repoName, string $headSha, ?int $pr, Carbon $expiresAt, OverdueDeadline $overdue): bool
    {
        // Registering again on a head this seat cancelled on means it wants events for it again.
        CiAwaitCancellations::clear($agent, $repoName, $headSha);
        $mine = CiAwait::query()->where('agent', $agent)->where('repo', self::key($repoName))->where('head_sha', $headSha);
        // A re-registration WITHOUT a pr keeps the one already recorded; one with a pr replaces it.
        $refresh = ['expires_at' => $expiresAt] + ($pr === null ? [] : ['pr' => $pr]);
        $deadline = ['overdue_at' => Carbon::now()->addSeconds($overdue->seconds), 'overdue_basis' => $overdue->basis];
        if ($mine->clone()->update($refresh) > 0) {
            $this->refreshDeadline($mine, $deadline, $overdue);

            return true;
        }
        try {
            CiAwait::query()->create(['agent' => $agent, 'repo' => self::key($repoName), 'repo_name' => $repoName, 'head_sha' => $headSha, 'pr' => $pr, 'expires_at' => $expiresAt] + $deadline);

            return false;
        } catch (UniqueConstraintViolationException) {
            // A concurrent registration of the same head by the same seat created it first.
            $mine->clone()->update($refresh);
            $this->refreshDeadline($mine, $deadline, $overdue);

            return true;
        }
    }

    /**
     * On a refresh, the caller's own deadline replaces the stored one, and a row with none gets
     * one; a derived or default deadline never moves a stored one. ⛔ Never once the await's
     * `ci_await_overdue` was sent — the `whereNull` is the guard, in the same statement.
     *
     * @param  Builder<CiAwait>  $mine
     * @param  array{overdue_at: Carbon, overdue_basis: string}  $deadline
     */
    private function refreshDeadline(Builder $mine, array $deadline, OverdueDeadline $overdue): void
    {
        $q = $mine->clone()->whereNull('overdue_sent_at');
        if ($overdue->basis !== OverdueDeadline::BASIS_OVERRIDE) {
            $q->whereNull('overdue_at');
        }
        $q->update($deadline);
    }

    /**
     * Make sure the sweep that emits `ci_await_expired` and reads unsettled heads has an instance
     * to run. Never fails the registration: the await is stored either way, and `bridge:check`'s
     * `ci_await.awaits` leg names a sweep that cannot run.
     */
    private function declareSweep(): void
    {
        try {
            app(JobRegistry::class)->declareIfAbsent(CiAwaitSweepJob::spec());
        } catch (Throwable $e) {
            Log::warning('bridge ci_await: could not declare the ci_await sweep job — awaits will not expire, and no head is read on a clock, until it exists', [
                'error' => RedactedErrorText::of($e),
                'remedy' => 'php artisan bridge:jobs add '.CiAwaitSweepJob::INSTANCE.' --handler='.CiAwaitSweepJob::NAME.' (docs/periodic-jobs.md)',
            ]);
        }
    }
}
