<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\Check;
use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Silence;
use App\Bridge\CiAwait\CiAwaitConfig;
use App\Bridge\CiAwait\CiAwaitService;
use App\Bridge\Exceptions\CiRunsReadException;
use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Scheduling\Handlers\CiAwaitSweepJob;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\Finding;
use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Support\SubscriptionRegistry;
use App\Bridge\Tools\ServedToolsRule;
use App\Models\CiAwait;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Can a seat's `ci_await` be settled or expired on this install (card#11200 / DL-452)?
 *
 * While any agent is served the CI tools, reads each repo this install receives GitHub events for
 * once, and the jobs of the run it lists (card#11600, card#12968, {@see repoReads()}): `ok` when GitHub answers, FAIL on a 404 or no token
 * (every `ci_await` there is refused `repo_unreadable`), UNVALIDATED on a single 401 or 403 and
 * when the read did not measure it. A repo declared in `BRIDGE_CI_AWAIT_NO_CI_REPOS` is not read
 * (card#11696, {@see declaredNoCi()}): `ok`, or a WARN when this install holds a `workflow_run`
 * delivery from it.
 *
 * FAILs on a `BRIDGE_CI_AWAIT_*` value the bridge refuses — every `ci_await` call refuses with it.
 * WARNs when the per-agent read limiter's cache store does not answer (card#11283).
 * WARNs when the `ci_awaits` table is missing (every `ci_await` refuses until `php artisan
 * migrate`). With awaits stored, WARNs for each thing that would leave one waiting until it
 * expires or forever: no clock to read or expire them ({@see CiAwaitSweepJob::clockGap()}); a runs
 * read that last failed; a seat whose inbox the bridge could not write an await's event to, naming
 * the seat; and an awaited repo this install holds no stored `workflow_run` delivery from — the
 * evidence that the repo's webhook sends Workflow runs here at all. ⚠ That last one is the
 * bridge's own record, not the webhook's configuration: none stored means none RETAINED, so a
 * correctly configured repo whose deliveries were pruned, or whose runs have not completed since
 * the hook was added, warns too. Silent with nothing stored, nothing misconfigured, and no agent
 * served the CI tools.
 */
final class CiAwaitsCheck implements Check
{
    private const RELOAD = 'run `php artisan config:cache` again if the config is cached, and re-run bridge:check';

    public function id(): string
    {
        return 'ci_await.awaits';
    }

    /**
     * @return iterable<Finding|Silence>
     */
    public function run(CheckContext $ctx): iterable
    {
        yield from $this->configValues();
        yield from $this->readLimiter();
        yield from $this->repoReads();
        yield from $this->storedAwaits();
    }

    /**
     * @return iterable<Finding>
     */
    private function configValues(): iterable
    {
        foreach ([CiAwaitConfig::ttlSeconds(...), CiAwaitConfig::maxPerSeat(...), CiAwaitConfig::readCooldownSeconds(...), CiAwaitConfig::sweepReads(...), CiAwaitConfig::seatReadsPerHour(...), CiAwaitConfig::overdueDefaultSeconds(...), CiAwaitConfig::noCiRepos(...)] as $read) {
            try {
                $read();
            } catch (ConfigException $e) {
                yield Finding::fail('ci_await: '.$e->getMessage().' — every ci_await call refuses (install_fault.ci_await_config_invalid)')
                    ->withRemedy('correct that value in .env, '.self::RELOAD);
            }
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function readLimiter(): iterable
    {
        // card#11283: the per-seat registration read budget lives in the cache store. A store that
        // does not answer makes EVERY registration skip its own read (logged at the call, which
        // this run cannot see), so it is measured here, against the same key prefix.
        try {
            RateLimiter::attempts(CiAwaitService::SEAT_READ_LIMITER_PREFIX.'bridge-check-probe');
        } catch (Throwable $e) {
            yield Finding::warn('ci_await: the per-agent read limiter\'s cache store did not answer, so every ci_await registration skips its own runs read')
                ->withRemedy('make the cache store that CACHE_STORE in .env names answer (its server, table or directory), then re-run bridge:check')
                ->withDetail('the store answered: '.RedactedErrorText::of($e).'. Awaits are still stored, and the sweep and workflow_run deliveries settle them');
        }
    }

    /**
     * @return iterable<Finding|Silence>
     */
    private function storedAwaits(): iterable
    {
        try {
            $present = Schema::hasTable('ci_awaits');
            $awaits = $present ? CiAwait::query()->count() : 0;
        } catch (Throwable $e) {
            yield Finding::unvalidated('ci_await: the await store could NOT be checked — the database did not answer ('.RedactedErrorText::of($e).')');

            return;
        }

        if (! $present) {
            yield Finding::warn('ci_await: the `ci_awaits` table is MISSING, so every ci_await call refuses (install_fault.ci_await_store_unavailable) and seats keep polling GitHub for CI')
                ->withRemedy('run `php artisan migrate`, then re-run bridge:check');

            return;
        }
        if ($awaits === 0) {
            yield Silence::because('no seat is awaiting CI on this install, so nothing can be left waiting');

            return;
        }

        yield from $this->waitingAwaits($awaits);
    }

    /**
     * What would leave one of the stored awaits waiting: no clock, a failed read, an inbox that takes no
     * line, or a repo that has delivered no workflow run here.
     *
     * @return iterable<Finding|Silence>
     */
    private function waitingAwaits(int $awaits): iterable
    {
        $gap = CiAwaitSweepJob::clockGap();
        if ($gap !== null) {
            yield Finding::warn("ci_await: {$awaits} await(s) stored and nothing reads or expires them on a clock — {$gap->cause}")
                ->withRemedy($gap->command !== null ? "run `{$gap->command}`, then re-run bridge:check" : 'remove what stops the ci-await-sweep (the first line names it after the dash: a setting, a periodic job or an error), then re-run bridge:check')
                ->withDetail('until then only a completed-run delivery on its head can settle an await: one whose final delivery is lost, or whose CI never finishes, waits silently');
        }

        try {
            $failing = CiAwait::query()->whereNotNull('last_error')->orderByDesc('last_read_at')->get(['repo_name', 'head_sha', 'last_error']);
            $undeliverable = CiAwait::query()->toBase()->whereNotNull('emit_failed_at')->selectRaw('agent, count(*) as awaits, max(emit_failed_at) as latest')->groupBy('agent')->orderBy('agent')->get();
            $repos = CiAwait::query()->distinct()->pluck('repo_name')->all();
            $silentRepos = array_values(array_filter($repos, static fn (string $repo): bool => ! CiAwaitService::hasRecordedWorkflowRun($repo)));
        } catch (Throwable $e) {
            yield Finding::unvalidated('ci_await: the stored awaits could NOT be read ('.RedactedErrorText::of($e).')');

            return;
        }

        if ($failing->isNotEmpty()) {
            $latest = $failing->first();
            yield Finding::warn("ci_await: the last GitHub read of the head FAILED for {$failing->count()} await(s), so none of them can settle until a read answers")
                ->withDetail("the read is of the head's run list, or of a deciding run's jobs. Most recent: {$latest->repo_name}@{$latest->head_sha}: {$latest->last_error}. The ci_await sweep reads each head again, and an await expires with the error if no read answers");
        }
        foreach ($undeliverable as $row) {
            yield Finding::warn("ci_await: the bridge could not write to the inbox of agent `{$row->agent}` for {$row->awaits} await(s) (last attempt {$row->latest}), so that agent is not told about its CI")
                ->withRemedy('make that agent\'s inbox file and state directory writable by the user the bridge runs as; the `bridge ci_await:` warnings in the log that name the agent hold the error')
                ->withDetail('the event is a ci_settled, ci_await_unreadable, ci_await_expired or ci_await_overdue. Each is kept and retried every sweep pass, and dropped undelivered '.CiAwaitService::EMIT_GIVE_UP_AFTER_SECONDS.' s past its expiry');
        }
        foreach ($silentRepos as $repo) {
            yield Finding::warn("ci_await: an await is stored on {$repo}, and this install holds no stored workflow_run delivery from it, so the await may settle late, by the ci-await-sweep's own reads only")
                ->withRemedy("look at the repo webhook that delivers here, and tick its \"Workflow runs\" event if it is not ticked (someone with admin:repo_hook on {$repo})")
                ->withDetail('those reads come at least one sweep interval after CI finishes, and only while the sweep runs. None stored is not proof of a missing event: retention prunes deliveries, and a new hook has sent none yet');
        }

        if ($gap === null && $failing->isEmpty() && $undeliverable->isEmpty() && $silentRepos === []) {
            yield Silence::because('every stored await has a clock to read and expire it, its last read answered, its seat\'s inbox took every event written to it, and its repo has delivered workflow runs here');
        }
    }

    /**
     * Can each repo `ci_await` accepts be read for workflow runs and their jobs (card#11600,
     * card#12968)? One runs read per repo this install receives GitHub events for — and one jobs read
     * of the run it lists, where it lists one — made by {@see CiAwaitService::probeReads()} —
     * the token resolution and failure classes an await's own read uses — and only while some agent
     * is served the CI tools: with none, no seat can call `ci_await`, and the leg asks GitHub nothing.
     * A repo declared to have no CI is not read ({@see declaredNoCi()}).
     *
     * A read whose failure an await would end on at once (a 404, no token for any reader) FAILS,
     * naming the repo, the token source and file, and the remedy. A 401 or a non-rate-limited 403 is
     * UNVALIDATED naming its status: one read cannot confirm it, and this leg makes one. One an
     * await would retry — a rate limit, a 5xx, no answer, a token this process could not read — is
     * UNVALIDATED too, never a pass; a 2xx is `ok`. A jobs-read failure is named as the jobs read and
     * is never a FAIL: the runs read has answered, so an await treats a jobs 404 as retryable (a run
     * deleted between the reads), and a 401 or 403 there, like one on the runs read, ends an await
     * only once a confirming read repeats it. A repo that lists no run yet is `ok`, saying its jobs
     * read was not made.
     * Cost: up to two requests per received repo per run (no GitHub read budget governs `bridge:check`).
     *
     * @return iterable<Finding>
     */
    private function repoReads(): iterable
    {
        try {
            $configs = (new SubscriptionRegistry((string) config('bridge.config_dir')))->agentConfigs();
        } catch (ConfigException $e) {
            yield Finding::unvalidated('ci_await: the agent configs could not be read, so which repos ci_await accepts, and whether GitHub lets this install read their workflow runs, was NOT checked')
                ->withDetail(RedactedErrorText::of($e).' (the "agent config" FAIL line for that file has the fix)');

            return;
        }
        $served = array_filter($configs, static fn (AgentConfig $cfg): bool => ServedToolsRule::servesCiTools($cfg->boardTools));
        if ($served === []) {
            return;
        }

        try {
            $noCi = CiAwaitConfig::noCiRepos();
        } catch (ConfigException) {
            // Already a FAIL from run()'s config pass, and every ci_await refuses until it is fixed.
            $noCi = [];
        }

        foreach (CiAwaitService::receivedRepos($configs) as $repo) {
            if (in_array(CiAwaitService::key($repo), $noCi, true)) {
                yield from $this->declaredNoCi($repo);

                continue;
            }
            $probe = CiAwaitService::probeReads($repo);
            $failure = $probe->runsFailure;
            $jobs = $probe->jobsFailure;
            if ($failure !== null) {
                yield from $this->runsReadFailed($repo, $failure);
            } elseif ($jobs !== null && $jobs->needsConfirmation) {
                yield Finding::unvalidated("ci_await: GitHub answered HTTP {$jobs->status} to the jobs read of run {$probe->runId} on {$repo}, after the workflow-runs read answered, so an await there may not be able to settle")
                    ->withRemedy('re-run bridge:check in '.CiAwaitService::CONFIRM_AFTER_SECONDS." s or more; if it answers the same, give the token {$repo}'s Actions READ (".self::tokenRemedy($repo).')')
                    ->withDetail(RedactedErrorText::of($jobs).'. One such answer is not final, and an await reads the jobs of every run it waits on: ci_await reads them again at least '.CiAwaitService::CONFIRM_AFTER_SECONDS.' s later, and if that answers the same, the await ends with ci_await_unreadable');
            } elseif ($jobs !== null) {
                yield Finding::unvalidated("ci_await: whether this install can read the jobs of {$repo}'s workflow runs was NOT measured — ".RedactedErrorText::of($jobs))
                    ->withRemedy('re-run bridge:check')
                    ->withDetail('the workflow-runs read answered. This is not a pass and not evidence the token is bad; ci_await keeps an await whose jobs read fails this way and reads it again');
            } elseif ($probe->runId === null) {
                yield Finding::ok("ci_await: GitHub lets this install read {$repo}'s workflow runs, so a ci_await there can be answered — it lists no run yet, so the jobs read was not made.");
            } else {
                yield Finding::ok("ci_await: GitHub lets this install read {$repo}'s workflow runs and their jobs, so a ci_await there can be answered.");
            }
        }
    }

    /**
     * {@see CiAwaitService::unreadableRemedy()}, plus what a token for reading alone would break: the
     * bridge resolves one token per repo, so the token named here also makes its comments and labels.
     */
    private static function tokenRemedy(string $repo): string
    {
        return CiAwaitService::unreadableRemedy($repo).". The bridge uses the same token for its writes on {$repo}, so it also needs Issues and Pull requests WRITE if this install comments or labels there";
    }

    /**
     * The workflow-runs read failed: what an await does with the same failure.
     *
     * @return iterable<Finding>
     */
    private function runsReadFailed(string $repo, CiRunsReadException $failure): iterable
    {
        if ($failure->needsConfirmation) {
            yield Finding::unvalidated("ci_await: GitHub answered HTTP {$failure->status} to one read of {$repo}'s workflow runs, so whether a ci_await there can be answered is not known yet")
                ->withRemedy('re-run bridge:check in '.CiAwaitService::CONFIRM_AFTER_SECONDS.' s or more; if it answers the same, '.self::tokenRemedy($repo))
                ->withDetail(RedactedErrorText::of($failure).'. One such answer is not final: a secondary rate limit can answer 403 naming no reset, and a token being rotated can answer 401 briefly, so ci_await needs a confirming read at least '.CiAwaitService::CONFIRM_AFTER_SECONDS.' s later before it treats the repo as unreadable');
        } elseif ($failure->repoUnreadable) {
            yield Finding::fail("ci_await: this install cannot read {$repo}'s workflow runs, so every ci_await on {$repo} is refused as repo_unreadable")
                ->withRemedy(self::tokenRemedy($repo).'; then re-run bridge:check')
                ->withDetail(RedactedErrorText::of($failure).'. An await stored before this ends with ci_await_unreadable');
        } else {
            yield Finding::unvalidated("ci_await: whether this install can read {$repo}'s workflow runs was NOT measured — ".RedactedErrorText::of($failure))
                ->withRemedy('re-run bridge:check')
                ->withDetail('this is not a pass and not evidence the token is bad; ci_await keeps such an await and reads it again');
        }
    }

    /**
     * A received repo the operator declared to have no CI (card#11696): its runs are not read, so
     * whether its token could read them is not reported either way. The declaration is held against
     * the one evidence of CI this install keeps — a stored `workflow_run` delivery from the repo —
     * and a repo that has delivered one is a WARN: the declaration is then turning ci_await off on a
     * repo that does run CI, which is what this leg's FAIL exists to surface. No delivery stored is
     * not proof of no CI (a hook that does not send Workflow runs, retention), which is why this is
     * a declaration and not derived from it.
     *
     * @return iterable<Finding>
     */
    private function declaredNoCi(string $repo): iterable
    {
        try {
            $hasRuns = CiAwaitService::hasRecordedWorkflowRun($repo);
        } catch (Throwable $e) {
            yield Finding::unvalidated("ci_await: {$repo} is declared to have no CI (BRIDGE_CI_AWAIT_NO_CI_REPOS), and whether this install holds a workflow_run delivery from it, which would contradict that, could NOT be read (".RedactedErrorText::of($e).')')
                ->withDetail('its workflow runs were not read, and every ci_await there is refused as repo_not_ci');

            return;
        }
        if ($hasRuns) {
            yield Finding::warn("ci_await: {$repo} is declared to have no CI (BRIDGE_CI_AWAIT_NO_CI_REPOS), but this install holds a workflow_run delivery from it: it does run CI, and every ci_await there is refused as repo_not_ci")
                ->withRemedy("if seats should wait on its CI, remove {$repo} from BRIDGE_CI_AWAIT_NO_CI_REPOS in .env, ".self::RELOAD)
                ->withDetail('bridge:check then reads its workflow runs');

            return;
        }
        yield Finding::ok("ci_await: {$repo} is declared to have no CI (BRIDGE_CI_AWAIT_NO_CI_REPOS), so its workflow runs are not read and every ci_await there is refused as repo_not_ci.");
    }
}
