<?php

namespace App\Bridge\Classifiers;

use App\Bridge\CiAwait\CiHeadRunTracker;
use App\Bridge\Dispatch\ClassifyContext;
use App\Bridge\Dispatch\ClassifyResult;
use App\Bridge\Dispatch\Intent;
use App\Bridge\Dispatch\OnceKey;
use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Handlers\CiHeadAggregateHandler;
use App\Bridge\Support\ClassifierConfig;
use App\Bridge\Support\GithubAccountList;
use Closure;

/**
 * The `impl-ci-wake` family of {@see CoordinationClassifier}: a landing on the release branch and a
 * CI run that needs attention wake the agent. Every other push or completed run is a non-wake, which
 * `impl_non_wake_disposition` drops (the default) or stages without a push.
 *
 * @phpstan-type Signal array{kind: string, ref: string, tail: string, url: string, extra: array<string, mixed>}
 */
final class ImplCiWakeFamily
{
    /**
     * The merge of a pull request. A large release needs it beside the `push`: a push carries the
     * full message of up to 2048 commits, which can exceed the receiver's body cap, and GitHub does
     * not send a refused one again.
     */
    private const MERGE_EVENT = 'pull_request.closed';

    /** What {@see classify()} reads. `workflow_run` is bare because every action of it is considered. */
    public const EVENT_TYPES = ['push', self::MERGE_EVENT, 'workflow_run'];

    /** A conclusion that is not listed wakes, so one that GitHub adds later is never missed. */
    private const DEFAULT_BENIGN_CONCLUSIONS = ['success', 'cancelled', 'skipped', 'neutral'];

    /**
     * The conclusions that the head's one `ci_settled` reports in place of a per-run `impl_ci`.
     * Not `benign_conclusions`: that key says what wakes, and widening it must not hide a run.
     */
    private const AGGREGATED_CONCLUSIONS = ['success', 'skipped', 'neutral'];

    /** Agents share one GitHub account, so a push to a pull request branch would reach all of them. */
    private const DEFAULT_PUSH_WAKE_BRANCHES = ['dev', 'main'];

    /**
     * @param  Closure(Intent, ClassifyContext): list<ReactionTarget>  $wakePush  the classifier's `wakePush()`
     * @param  Closure(string): string  $oneLine  the classifier's `oneLine()`
     */
    public function __construct(private readonly Closure $wakePush, private readonly Closure $oneLine) {}

    public function classify(ClassifyContext $ctx): ?ClassifyResult
    {
        $cfg = $ctx->agent->classifierConfig;
        if ($ctx->provider !== 'github') {
            return null;
        }
        $repos = $cfg->strings('impl_repos');
        if ($repos !== [] && ! in_array(strtolower($ctx->scopeId), $repos, true)) {
            return null;
        }

        $run = self::arrayAt($ctx->payload, 'workflow_run');
        // A denied actor's event and a run on a replaced head are non-wakes, not drops, so that
        // `inbox_stage` still records them.
        $denied = self::actorDenied($ctx, $run);
        $replacedBy = CiHeadRunTracker::headReplacedBy($ctx->scopeId, $run);
        $stages = $cfg->string('impl_non_wake_disposition', 'drop') === 'inbox_stage';
        $aggregate = $stages && $cfg->implCiDelivery === ClassifierConfig::IMPL_CI_AGGREGATE
            ? self::aggregateTargets($ctx, $run, $replacedBy)
            : [];
        // On a `route_intents` channel a staged intent is a delivered one.
        if ($replacedBy !== null && (! $stages || $ctx->agent->channel->routeIntents)) {
            return new ClassifyResult(targets: $aggregate, dropReason: CoordinationClassifier::IMPL_CI_HEAD_REPLACED);
        }

        $signal = $denied || $replacedBy !== null ? null : $this->wakeSignal($ctx, $run);
        if ($signal !== null) {
            $intent = self::intent($signal, $ctx);

            return new ClassifyResult(
                intents: [$intent],
                targets: [...($this->wakePush)($intent, $ctx), ...$aggregate],
                once: self::landingOnce($signal, $ctx),
            );
        }

        return $stages ? $this->stagedNonWake($ctx, $run, $aggregate) : null;
    }

    /**
     * @param  array<mixed>  $run
     * @param  list<ReactionTarget>  $aggregate
     */
    private function stagedNonWake(ClassifyContext $ctx, array $run, array $aggregate): ?ClassifyResult
    {
        $isPush = $ctx->eventType === 'push';
        $signal = match (true) {
            $isPush => $this->pushSignal($ctx->payload),
            self::isRunEvent($ctx) => self::runSignal($run),
            default => null,
        };
        if ($signal === null) {
            return null;
        }
        if ($isPush && ! self::pushIsRouted($ctx)) {
            return new ClassifyResult(dropReason: CoordinationClassifier::IMPL_PUSH_NOT_A_WAKE_BRANCH);
        }
        if ($aggregate !== [] && self::reportedByAggregate($run, $ctx->scopeId)) {
            return new ClassifyResult(targets: $aggregate);
        }

        return new ClassifyResult(intents: [self::intent($signal, $ctx)], targets: $aggregate);
    }

    /**
     * Whether `impl_wake_deny_actors` lists who caused the event. For a run that is
     * `triggering_actor` before `actor`: they differ on a re-run, and a person who re-runs a bot's
     * workflow asks for its result.
     *
     * @param  array<mixed>  $run
     */
    private static function actorDenied(ClassifyContext $ctx, array $run): bool
    {
        $deny = $ctx->agent->classifierConfig->strings('impl_wake_deny_actors');
        if ($deny === []) {
            return false;
        }
        $who = self::isRunEvent($ctx) ? (self::arrayAt($run, 'triggering_actor') ?: self::arrayAt($run, 'actor')) : [];

        return GithubAccountList::matches($deny, $who ?: self::arrayAt($ctx->payload, 'sender'));
    }

    /**
     * @param  array<mixed>  $run
     * @return Signal|null
     */
    private function wakeSignal(ClassifyContext $ctx, array $run): ?array
    {
        $cfg = $ctx->agent->classifierConfig;

        return match (true) {
            $ctx->eventType === 'push' => $this->landingFromPush($ctx->payload, $cfg),
            $ctx->eventType === self::MERGE_EVENT => $this->landingFromMerge($ctx->payload, $cfg),
            self::isRunEvent($ctx) => self::runWakeSignal($run, $cfg),
            default => null,
        };
    }

    /**
     * @param  array<mixed>  $payload
     * @return Signal|null
     */
    private function landingFromPush(array $payload, ClassifierConfig $cfg): ?array
    {
        if (self::textAt($payload, 'ref') !== 'refs/heads/'.$cfg->string('release_branch', 'main')) {
            return null;
        }
        $push = $this->pushSignal($payload);

        return $push === null ? null : ['kind' => 'release_landed'] + $push;
    }

    /**
     * `merge_commit_sha` is the commit the same merge's push names as `after`. `commit_count` is the
     * pull request's own number of commits, not the push's.
     *
     * @param  array<mixed>  $payload
     * @return Signal|null
     */
    private function landingFromMerge(array $payload, ClassifierConfig $cfg): ?array
    {
        $pr = self::arrayAt($payload, 'pull_request');
        $branch = $cfg->string('release_branch', 'main');
        if (($pr['merged'] ?? false) !== true || (self::arrayAt($pr, 'base')['ref'] ?? null) !== $branch) {
            return null;
        }
        $headSha = is_string($pr['merge_commit_sha'] ?? null) ? $pr['merge_commit_sha'] : '';

        return [
            'kind' => 'release_landed',
            'ref' => $headSha !== '' ? $headSha : $branch,
            'tail' => ($this->oneLine)(self::textAt($pr, 'title', $branch)),
            'url' => is_string($pr['html_url'] ?? null) ? $pr['html_url'] : self::textAt(self::arrayAt($payload, 'repository'), 'html_url'),
            'extra' => [
                'branch' => $branch,
                'head_sha' => $headSha,
                'commit_count' => is_int($pr['commits'] ?? null) ? $pr['commits'] : 0,
                'pr' => is_int($pr['number'] ?? null) ? $pr['number'] : null,
            ],
        ];
    }

    /**
     * One merge arrives as a `push` and as a merged pull request, in either order. This key makes
     * the dispatcher deliver the first and drop the second. Without a full SHA they cannot be matched.
     *
     * @param  Signal  $signal
     */
    private static function landingOnce(array $signal, ClassifyContext $ctx): ?OnceKey
    {
        $headSha = $signal['extra']['head_sha'] ?? null;
        if ($signal['kind'] !== 'release_landed' || ! self::isFullSha($headSha)) {
            return null;
        }

        return new OnceKey(
            key: 'impl_release_landed:'.strtolower($ctx->scopeId).'@'.$headSha,
            holder: explode('.', $ctx->eventType, 2)[0],
            subjectId: $signal['ref'],
            lostReason: CoordinationClassifier::IMPL_RELEASE_LANDED_ALREADY_CARRIED,
        );
    }

    /**
     * A failed run wakes, and so does a successful one that `provenance_patterns` names.
     * `ci_failure_workflow_patterns` narrows which workflows wake, never which conclusions, and a
     * run without a name cannot be matched, so it wakes.
     *
     * @param  array<mixed>  $run
     * @return Signal|null
     */
    private static function runWakeSignal(array $run, ClassifierConfig $cfg): ?array
    {
        $signal = self::runSignal($run);
        if ($signal === null) {
            return null;
        }
        $name = self::textAt($run, 'name');
        $conclusion = self::conclusion($run);
        $tail = "{$name} → {$conclusion}";
        if (! in_array($conclusion, $cfg->strings('benign_conclusions', self::DEFAULT_BENIGN_CONCLUSIONS), true)) {
            $patterns = $cfg->strings('ci_failure_workflow_patterns');
            $excluded = $patterns !== [] && $name !== '' && ! self::nameMatches($name, $patterns);

            return $excluded ? null : ['kind' => 'ci_failed', 'tail' => $tail] + $signal;
        }
        if ($conclusion === 'success' && self::nameMatches($name, $cfg->strings('provenance_patterns'))) {
            return ['kind' => 'provenance_ok', 'tail' => $tail] + $signal;
        }

        return null;
    }

    /**
     * @param  array<mixed>  $run
     * @return Signal|null null for a run that is not completed
     */
    private static function runSignal(array $run): ?array
    {
        if (($run['status'] ?? null) !== 'completed') {
            return null;
        }
        $name = self::textAt($run, 'name');
        $conclusion = self::conclusion($run);

        return [
            'kind' => 'ci',
            'ref' => self::textAt($run, 'id', $name),
            'tail' => $conclusion !== '' ? "{$name} → {$conclusion}" : $name,
            'url' => self::textAt($run, 'html_url'),
            'extra' => [],
        ];
    }

    /**
     * @param  array<mixed>  $payload
     * @return Signal|null null for a deleted branch
     */
    private function pushSignal(array $payload): ?array
    {
        if (($payload['deleted'] ?? false) === true) {
            return null;
        }
        $branch = self::pushBranch($payload);
        $head = self::arrayAt($payload, 'head_commit');
        $headSha = self::textAt($payload, 'after', self::textAt($head, 'id'));

        return [
            'kind' => 'push',
            'ref' => $headSha !== '' ? $headSha : ($branch !== '' ? $branch : 'push'),
            'tail' => ($this->oneLine)(self::textAt($head, 'message', $branch)),
            'url' => self::textAt($head, 'url', self::textAt(self::arrayAt($payload, 'repository'), 'html_url')),
            'extra' => [
                'branch' => $branch,
                'head_sha' => $headSha,
                'commit_count' => count(self::arrayAt($payload, 'commits')),
            ],
        ];
    }

    /**
     * The pushed branch. A tag keeps its full `refs/tags/` ref, so it matches no branch name.
     *
     * @param  array<mixed>  $payload
     */
    private static function pushBranch(array $payload): string
    {
        $ref = self::textAt($payload, 'ref');

        return str_starts_with($ref, 'refs/heads/') ? substr($ref, strlen('refs/heads/')) : $ref;
    }

    /** The dispatcher delivers all that is staged on a `route_intents` channel, so only there is the branch tested. */
    private static function pushIsRouted(ClassifyContext $ctx): bool
    {
        if (! $ctx->agent->channel->routeIntents) {
            return true;
        }
        $branches = $ctx->agent->classifierConfig->strings('impl_push_wake_branches', self::DEFAULT_PUSH_WAKE_BRANCHES);

        return $branches === [] || in_array(strtolower(self::pushBranch($ctx->payload)), $branches, true);
    }

    /**
     * The target that reports the head's CI once it settles, on every completed run.
     *
     * @param  array<mixed>  $run
     * @param  ?list<array{pr: int, head_sha: string}>  $replacedBy
     * @return list<ReactionTarget>
     */
    private static function aggregateTargets(ClassifyContext $ctx, array $run, ?array $replacedBy): array
    {
        $headSha = $run['head_sha'] ?? null;
        if (! self::isRunEvent($ctx) || ($run['status'] ?? null) !== 'completed' || ! self::isFullSha($headSha)) {
            return [];
        }

        return [ReactionTarget::make(
            handler: CiHeadAggregateHandler::NAME,
            targetId: "ci:{$ctx->scopeId}@{$headSha}",
            payload: ['repo' => $ctx->scopeId, 'head_sha' => $headSha, 'replaced_by' => $replacedBy],
        )];
    }

    /**
     * Whether the head's `ci_settled` stands in for this run's own `impl_ci`. For a cancelled run
     * only once a newer run of its workflow is tracked; one the tracker cannot place keeps its
     * `impl_ci`, which costs an extra event and never a missing one.
     *
     * @param  array<mixed>  $run
     */
    private static function reportedByAggregate(array $run, string $scopeId): bool
    {
        $conclusion = is_string($run['conclusion'] ?? null) ? strtolower($run['conclusion']) : '';

        return in_array($conclusion, self::AGGREGATED_CONCLUSIONS, true)
            || ($conclusion === 'cancelled' && is_int($run['id'] ?? null) && is_string($run['head_sha'] ?? null)
                && CiHeadRunTracker::isSuperseded($scopeId, $run['head_sha'], $run['id']));
    }

    /**
     * The intent names the author agent from `scope_author_map`, never the pusher's account id. An
     * agent that this family wakes must not set `identity.github_user_id`: the dispatcher would
     * then drop the landing on the agent's own repo as an echo (DL-190).
     *
     * @param  Signal  $signal
     */
    private static function intent(array $signal, ClassifyContext $ctx): Intent
    {
        $who = $ctx->actor->name
            ?? CoordAttribution::scopeAuthor($ctx->agent->classifierConfig, $ctx->scopeId)
            ?? $ctx->actor->id
            ?? '?';

        return new Intent(
            kind: 'impl_'.$signal['kind'],
            subjectId: $signal['ref'],
            provider: $ctx->provider,
            actor: $ctx->actor,
            summary: sprintf('impl %s on %s (%s): %s', $signal['kind'], $ctx->scopeId, $who, $signal['tail']),
            payload: array_merge([
                'repo' => $ctx->scopeId,
                'event' => $ctx->eventType,
                'url' => $signal['url'],
                'from' => $who,
            ], $signal['extra']),
        );
    }

    /** @param  list<string>  $patterns  lowercased and never empty strings */
    private static function nameMatches(string $name, array $patterns): bool
    {
        $name = strtolower($name);

        return array_any($patterns, static fn (string $pattern): bool => str_contains($name, $pattern));
    }

    private static function isRunEvent(ClassifyContext $ctx): bool
    {
        return str_starts_with($ctx->eventType, 'workflow_run.');
    }

    /** @phpstan-assert-if-true string $sha */
    private static function isFullSha(mixed $sha): bool
    {
        return is_string($sha) && preg_match('/\A[0-9a-f]{40}\z/', $sha) === 1;
    }

    /** @param  array<mixed>  $run */
    private static function conclusion(array $run): string
    {
        return strtolower(self::textAt($run, 'conclusion'));
    }

    /**
     * @param  array<mixed>  $from
     * @return array<mixed>
     */
    private static function arrayAt(array $from, string $key): array
    {
        return is_array($from[$key] ?? null) ? $from[$key] : [];
    }

    /** @param  array<mixed>  $from */
    private static function textAt(array $from, string $key, string $default = ''): string
    {
        return is_scalar($from[$key] ?? null) ? (string) $from[$key] : $default;
    }
}
