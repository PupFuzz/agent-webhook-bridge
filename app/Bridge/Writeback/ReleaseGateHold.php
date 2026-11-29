<?php

namespace App\Bridge\Writeback;

use App\Bridge\Support\RefusalContext;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use stdClass;
use UnexpectedValueException;

/**
 * Whether the bridge must withhold a move into a repo's Released stage (`stages.merged_to_main`)
 * because that repo's release gate owns it (card#13936, DL-507).
 *
 * A repo whose `.release-pr.json` on {@see PrOutcome::RELEASE_BASE} declares `line_obligation`
 * owes each card a landing on every product line its oracle names. Only the release gate
 * (`promote-released-cards --require-complete`) can run that oracle; a webhook request has no
 * checkout. So for such a repo the bridge makes no Released move on any route, and when it cannot
 * establish whether the repo declares one it holds too: an unmeasured answer is never Released.
 * A repo without the declaration is not held.
 *
 * The declaration is read from the repo, not restated in `writeback.json`, so the bridge and the
 * gate read one file and cannot disagree about it. A 404 for the file is "no declaration" only once
 * the repo itself answers 200, because GitHub answers 404 for a repo this token cannot see as well.
 * A 5xx, a timeout or a rate limit (a 429, or a 403 GitHub marks as one) propagates, so the
 * caller's owed-write row is kept and the decision retried, not settled.
 */
final class ReleaseGateHold implements GitHubTokenFileConsumer
{
    public const DECLARATION_FILE = '.release-pr.json';

    public const DECLARATION_KEY = 'line_obligation';

    /** Per request: this runs inside a synchronous webhook, as the promote leg's reads do. */
    private const TIMEOUT_SECONDS = 8;

    public function __construct(private readonly WritebackAlertNotifier $alerts = new WritebackAlertNotifier) {}

    public static function fileTokenLeg(): string
    {
        return 'the release-gate hold on the Released stage (DL-507)';
    }

    /** Every repo whose mapping can write the Released stage, on any board it declares. */
    public static function fileTokenRepos(?WritebackConfig $writeback): array
    {
        $repos = [];
        foreach ($writeback === null ? [] : $writeback->mappings as $repo => $mapping) {
            if ($mapping->anyDeclaredBoardMaps(PrOutcome::RELEASE_MERGE)) {
                $repos[] = (string) $repo;
            }
        }

        return $repos;
    }

    public static function fileTokenWrites(): array
    {
        return [];
    }

    /** The `.release-pr.json` read. */
    public static function fileTokenReads(): array
    {
        return [GitHubReadLeg::Contents];
    }

    /**
     * {@see holdsWith()} for a caller that holds no GitHub client: resolves the repo's token the way
     * every receiver leg does. No token is an unmeasured answer, so it holds.
     *
     * @param  string  $arm  the caller's log prefix
     */
    public function holds(WritebackConfig $writeback, string $arm, string $repo, string $outcome, ?int $cardId): bool
    {
        $resolution = GitHubTokenResolver::forWriteback($writeback)->resolveFor($repo);
        if (! $resolution->ok()) {
            $this->reportUnmeasured($arm, $repo, $outcome, $cardId, 'release_gate_no_github_token', [
                'token_problem' => $resolution->problem, 'token_source' => $resolution->sourceLabel(),
            ]);

            return true;
        }

        return $this->holdsWith(new GitHubReadClient((string) $resolution->token, self::TIMEOUT_SECONDS), $resolution->sourceLabel(), $arm, $repo, $outcome, $cardId);
    }

    /**
     * True when the Released move must not be made, and says why: an info line when the repo
     * declares the obligation (the steady state for such a repo), a paired log and alert when the
     * declaration could not be read.
     *
     * @param  string  $arm  the caller's log prefix
     *
     * @throws RequestException a 5xx, a timeout, or a rate limit (a 429, or a 403 GitHub marks as one),
     *                          so the owed-write row is kept and the decision retried
     */
    public function holdsWith(GitHubReadClient $github, string $tokenSource, string $arm, string $repo, string $outcome, ?int $cardId): bool
    {
        try {
            $declared = $this->declares($github, $repo);
        } catch (RequestException $e) {
            // A 403 rate limit reads as permanent to isPermanent(); held, the direct move would be
            // lost, since GitHub never redelivers and reconcile never moves into Released.
            if (GitHubApi::saysRateLimit($e->response) || ! RefusalContext::isPermanent($e)) {
                throw $e;
            }
            $this->reportUnmeasured($arm, $repo, $outcome, $cardId, 'release_gate_read_refused', ['token_source' => $tokenSource] + RefusalContext::from($e));

            return true;
        } catch (UnexpectedValueException $e) {
            $this->reportUnmeasured($arm, $repo, $outcome, $cardId, 'release_gate_declaration_unreadable', ['detail' => $e->getMessage()]);

            return true;
        }
        if (! $declared) {
            return false;
        }

        Log::info("{$arm}: Released move withheld — {$repo} declares `".self::DECLARATION_KEY.'` in '.self::DECLARATION_FILE.' on '.PrOutcome::RELEASE_BASE.', so its release gate owns the Released stage', [
            'catalog_id' => 'release_gate_hold.declared',
            'handler' => BoardMoverScope::handler(),
            'webhook_event_id' => BoardMoverScope::webhookEventId(),
            'op' => 'move',
            'repo' => $repo, 'outcome' => $outcome, 'card_id' => $cardId,
        ]);

        return true;
    }

    /**
     * @throws RequestException GitHub refused or failed the file read or the repo read
     * @throws UnexpectedValueException the file is there and does not say
     */
    private function declares(GitHubReadClient $github, string $repo): bool
    {
        $body = $github->fileAt($repo, self::DECLARATION_FILE, PrOutcome::RELEASE_BASE);
        if ($body === null) {
            $github->probeRepo($repo);   // throws unless this token can see the repo

            return false;
        }

        $config = json_decode($body);
        if (! $config instanceof stdClass) {
            throw new UnexpectedValueException(self::DECLARATION_FILE.' on '.PrOutcome::RELEASE_BASE.' is not a JSON object');
        }
        $value = $config->{self::DECLARATION_KEY} ?? null;
        if ($value === null) {
            return false;
        }
        if (! is_string($value) || $value === '') {
            throw new UnexpectedValueException('`'.self::DECLARATION_KEY.'` in '.self::DECLARATION_FILE.' is not a non-empty string');
        }

        return true;
    }

    /** @param  array<string, mixed>  $context */
    private function reportUnmeasured(string $arm, string $repo, string $outcome, ?int $cardId, string $reason, array $context): void
    {
        $this->alerts->warnAndNotify(
            'release_gate_hold.unmeasured',
            "{$arm}: Released move withheld — could not establish whether {$repo} declares `".self::DECLARATION_KEY.'` in '.self::DECLARATION_FILE.', and an unmeasured answer is never Released (see `reason`)',
            ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'repo' => $repo, 'outcome' => $outcome, 'card_id' => $cardId, 'reason' => $reason] + $context,
            $repo, $outcome, $cardId, $reason,
        );
    }
}
