<?php

namespace App\Bridge\CiAwait;

use App\Bridge\Exceptions\CiRunsReadException;
use App\Bridge\Support\PastedSecretShape;
use App\Bridge\Support\PathVisibility;
use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Support\RefusalContext;
use App\Bridge\Writeback\GitHubApi;
use App\Bridge\Writeback\GitHubReadClient;
use App\Bridge\Writeback\GitHubTokenResolver;
use App\Bridge\Writeback\TokenFileFault;
use App\Bridge\Writeback\TokenResolution;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use UnexpectedValueException;

/**
 * Every GitHub read a `ci_await` makes, with the repo's read token resolved as the receiver resolves it.
 * Each throws {@see CiRunsReadException}, except {@see probeReads()}, which returns what failed.
 */
final class CiRunsReader
{
    /** The wait before the read that confirms a 401 or 403: what GitHub asks of a secondary rate limit that names no reset. */
    public const CONFIRM_AFTER_SECONDS = 60;

    private const RUNS_READ = 'the workflow-run read';

    /** Short: these reads run inside the webhook's after-response callback or a job pass. */
    private const TIMEOUT_SECONDS = 8;

    /** @return list<array{id: int, workflow: string, workflow_id: ?int, run_number: ?int, status: string, conclusion: ?string, html_url: string, event: string, run_attempt: ?int}> */
    public static function runs(string $repoName, string $headSha): array
    {
        return self::githubRead($repoName, self::RUNS_READ, static fn (GitHubReadClient $client): array => $client->workflowRunsForHead($repoName, $headSha));
    }

    /**
     * The jobs not yet `completed` of `$head`'s deciding runs, in run order: one read per run, of its latest attempt.
     *
     * @return list<array{workflow: string, run_id: int, html_url: string, job: string, status: string}>
     */
    public static function openJobs(string $repoName, HeadRuns $head): array
    {
        $open = [];
        foreach ($head->decidingRuns() as $run) {
            $jobs = self::jobsRead($repoName, $run['id'], static fn (GitHubReadClient $client): array => $client->workflowJobsForRun($repoName, $run['id']));
            foreach ($jobs as $job) {
                if ($job['status'] !== 'completed') {
                    $open[] = ['workflow' => $run['workflow'], 'run_id' => $run['id'], 'html_url' => $run['html_url'], 'job' => $job['name'], 'status' => $job['status']];
                }
            }
        }

        return $open;
    }

    /** What started run `$runId` (`push`, `schedule`, …). */
    public static function runEvent(string $repoName, int $runId): string
    {
        return self::githubRead($repoName, "the read of run {$runId}", static fn (GitHubReadClient $client): string => $client->workflowRunEvent($repoName, $runId));
    }

    /** The head run `$runId` ran on, or null when GitHub answers 404 for it: the run is gone. */
    public static function runHeadSha(string $repoName, int $runId): ?string
    {
        return self::githubRead($repoName, "the read of run {$runId}", static fn (GitHubReadClient $client): ?string => $client->workflowRunHeadSha($repoName, $runId));
    }

    /** The two reads an await makes, without a head: `$repoName`'s workflow runs, then the jobs of the run that list names. */
    public static function probeReads(string $repoName): CiReadsProbe
    {
        try {
            $runId = self::githubRead($repoName, self::RUNS_READ, static fn (GitHubReadClient $client): ?int => $client->probeWorkflowRuns($repoName));
        } catch (CiRunsReadException $e) {
            return CiReadsProbe::runsFailed($e);
        }
        if ($runId === null) {
            return CiReadsProbe::noRun();
        }
        try {
            self::jobsRead($repoName, $runId, static fn (GitHubReadClient $client) => $client->probeWorkflowJobs($repoName, $runId));
        } catch (CiRunsReadException $e) {
            return CiReadsProbe::jobsFailed($runId, $e);
        }

        return CiReadsProbe::read($runId);
    }

    /** What an operator does. A repo with its own `write_token_path` is pointed at that entry alone: no other source stands in for it. */
    public static function unreadableRemedy(string $repoName): string
    {
        $tokenFix = (new GitHubTokenResolver)->writeTokenPathRemedyFor($repoName, ' holding a token that can read its workflow runs')
            ?? "map {$repoName} in the coord credential store's [git-credential-map] to a key whose token can read its workflow runs, or set {$repoName}'s write_token_path in writeback.json to a file holding such a token";

        return "{$tokenFix} — or, if {$repoName} has no CI at all, list it in BRIDGE_CI_AWAIT_NO_CI_REPOS and run `php artisan config:cache`, since no token can read runs a repo does not have";
    }

    /**
     * A 404 here is retryable, never an unreadable repo: the same token has just listed the run.
     *
     * @template T
     *
     * @param  callable(GitHubReadClient): T  $read
     * @return T
     */
    private static function jobsRead(string $repoName, int $runId, callable $read): mixed
    {
        return self::githubRead($repoName, "the jobs read of run {$runId}", static function (GitHubReadClient $client) use ($read, $runId): mixed {
            try {
                return $read($client);
            } catch (RequestException $e) {
                if ($e->response->status() === 404) {
                    throw new UnexpectedValueException("GitHub answered HTTP 404 to the jobs read of run {$runId}, which the run list read with the same token had just listed — read again, not taken as an unreadable repo");
                }

                throw $e;
            }
        });
    }

    /**
     * Every failure becomes a {@see CiRunsReadException} of one of its classes, whose message names the
     * read by `$label` and a token by its source and file, never its value.
     *
     * @template T
     *
     * @param  callable(GitHubReadClient): T  $read
     * @return T
     */
    private static function githubRead(string $repoName, string $label, callable $read): mixed
    {
        $token = (new GitHubTokenResolver)->resolveFor($repoName);
        if (! $token->ok()) {
            throw new CiRunsReadException('no GitHub read token: '.$token->problem.' ('.self::tokenOrigin($token).')', repoUnreadable: self::noTokenForAnyReader($token));
        }

        try {
            return $read(new GitHubReadClient((string) $token->token, self::TIMEOUT_SECONDS));
        } catch (RequestException $e) {
            $status = $e->response->status();
            $headerLimited = GitHubApi::headerSaysRateLimit($e->response);
            $bodyLimited = ! $headerLimited && GitHubApi::bodySaysRateLimit($e->response);
            $limited = $headerLimited || $bodyLimited;
            // A limit only the body names carries no reset; GitHub asks for at least a minute.
            $resetAt = $headerLimited ? self::rateLimitReset($e) : ($bodyLimited ? Carbon::now()->addSeconds(self::CONFIRM_AFTER_SECONDS) : null);
            $unreadable = $status === 404;
            $confirm = ! $limited && in_array($status, [401, 403], true);

            throw new CiRunsReadException(
                "GitHub answered HTTP {$status} to {$label}"
                    .($limited ? ' (rate limited'.($resetAt === null ? '' : ' until '.HeadRuns::instant($resetAt)).')' : '')
                    .($unreadable || $confirm ? ' ('.self::tokenOrigin($token).')' : ''),
                $confirm ? Carbon::now()->addSeconds(self::CONFIRM_AFTER_SECONDS) : $resetAt,
                repoUnreadable: $unreadable,
                status: $status,
                needsConfirmation: $confirm,
            );
        } catch (ConnectionException $e) {
            throw new CiRunsReadException("GitHub did not answer {$label}: ".RedactedErrorText::of($e));
        } catch (UnexpectedValueException $e) {
            throw new CiRunsReadException(RedactedErrorText::of($e));
        }
    }

    /**
     * Whether an unresolved token is missing for EVERY process. The sweep also runs from `bridge:tick`,
     * whose OS user may not be the receiver's: what this process cannot read or reach says nothing about
     * the receiver's read, so it stays retryable instead of ending awaits the receiver can settle.
     */
    private static function noTokenForAnyReader(TokenResolution $token): bool
    {
        if ($token->fileFault === TokenFileFault::Absent) {
            return $token->path !== null && PathVisibility::ancestorIsTraversable($token->path);
        }

        return in_array($token->fileFault, [TokenFileFault::Empty, TokenFileFault::NotAFile, TokenFileFault::InsecurePermissions, TokenFileFault::Misconfigured], true);
    }

    /** Where a repo's token came from, or was looked for. A store key's file is not printed: the key is what the operator fixes. */
    private static function tokenOrigin(TokenResolution $token): string
    {
        return 'token source: '.$token->sourceLabel().($token->path === null || $token->storeKey !== null ? '' : ', file '.PastedSecretShape::displayPathSetting($token->path));
    }

    /**
     * `Retry-After` wins: a secondary-limit 403 can also carry a primary `X-RateLimit-Reset` an hour out.
     * That reset counts only beside a spent quota; otherwise it says nothing about this refusal.
     */
    private static function rateLimitReset(RequestException $e): ?Carbon
    {
        $after = RefusalContext::retryAfterSeconds($e);
        if ($after !== null) {
            return Carbon::now()->addSeconds($after);
        }
        $reset = $e->response->header('X-RateLimit-Reset');
        if ($e->response->header('X-RateLimit-Remaining') === '0' && preg_match('/\A[0-9]{1,12}\z/', $reset) === 1) {
            return Carbon::createFromTimestamp((int) $reset, 'UTC');
        }

        return null;
    }
}
