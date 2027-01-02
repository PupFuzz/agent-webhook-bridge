<?php

namespace App\Bridge\Writeback;

use App\Bridge\Support\RefusalContext;
use Illuminate\Http\Client\RequestException;

/**
 * Refuses a board write that a revert of a fork's pull request asked for, and one whose source could
 * not be read ({@see RevertSource}). Asked by the handlers and not by the classifier: a durable write
 * stays owed and is retried when GitHub fails for a while, and a failed classification is not.
 */
final class RevertSourceGuard implements GitHubTokenFileConsumer
{
    /** The target payload's key for the number in a `revert-<n>` branch; absent on any other branch. */
    public const PAYLOAD_KEY = 'reverted_pr';

    public const TIMEOUT_SECONDS = 8;

    public function __construct(private readonly WritebackAlertNotifier $alerts) {}

    public static function fileTokenLeg(): string
    {
        return 'the source check of a revert (DL-DLNUM)';
    }

    public static function fileTokenRepos(?WritebackConfig $writeback): array
    {
        return array_map(strval(...), array_keys($writeback === null ? [] : $writeback->mappings));
    }

    public static function fileTokenWrites(): array
    {
        return [];
    }

    public static function fileTokenReads(): array
    {
        return [GitHubReadLeg::Pulls];
    }

    /**
     * @param  array<mixed>  $payload  the reaction target's
     * @param  string  $arm  the caller's log prefix
     *
     * @throws RequestException as {@see refusesRevertOf()}
     */
    public function refuses(WritebackConfig $writeback, array $payload, string $arm, string $repo, string $outcome, int $cardId): bool
    {
        $reverted = $payload[self::PAYLOAD_KEY] ?? null;
        if (! is_int($reverted)) {
            return false;
        }
        $token = GitHubTokenResolver::forWriteback($writeback)->resolveFor($repo);
        $context = ['card_id' => $cardId, 'repo' => $repo, 'outcome' => $outcome, 'token_source' => $token->sourceLabel()];
        if (! $token->ok()) {
            return $this->refuseUnread($arm, 'revert_source_no_github_token', $context + ['reverted_pr' => $reverted, 'token_problem' => $token->problem]);
        }

        return $this->refusesRevertOf($reverted, new GitHubReadClient((string) $token->token, self::TIMEOUT_SECONDS), $arm, $context);
    }

    /**
     * @param  ?int  $reverted  null is no revert and is never refused
     * @param  array{card_id: int, repo: string, outcome: string, token_source: string}  $context
     *
     * @throws RequestException a 5xx or a rate limit (a 429, or a 403 GitHub marks as one), so the
     *                          write stays owed and is tried again
     */
    public function refusesRevertOf(?int $reverted, GitHubReadClient $github, string $arm, array $context): bool
    {
        $logged = $context + ['reverted_pr' => $reverted];
        try {
            $source = RevertSource::trace($github, $context['repo'], $reverted);
        } catch (RequestException $e) {
            if (GitHubApi::saysRateLimit($e->response) || ! RefusalContext::isPermanent($e)) {
                throw $e;
            }

            return $this->refuseUnread($arm, 'revert_source_read_refused', $logged + RefusalContext::from($e));
        }
        $refusal = $source->refusal();
        if ($refusal === null) {
            return false;
        }

        return $this->refuse("{$arm}: {$refusal}", $source === RevertSource::Fork ? 'revert_of_fork' : 'revert_chain_too_long', $logged);
    }

    /** @param  array<string, mixed>  $context */
    private function refuseUnread(string $arm, string $reason, array $context): bool
    {
        return $this->refuse("{$arm}: this is a revert, and the pull request it reverts could not be read, so whether that came from a fork is not known and nothing is changed on a board (see `reason`)", $reason, $context);
    }

    /** @param  array<string, mixed>  $context */
    private function refuse(string $message, string $reason, array $context): bool
    {
        $this->alerts->warnAndNotifyCardIdWithheld(
            'revert_source_guard.refused',   // no card id: a fork may have chosen it, and no board was asked
            $message.' — move or mark the card by hand if it needs it',
            ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => BoardMoverScope::op(), 'reason' => $reason] + $context,
            $context['repo'], $context['outcome'], $reason,
        );

        return true;
    }
}
