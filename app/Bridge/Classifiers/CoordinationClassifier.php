<?php

namespace App\Bridge\Classifiers;

use App\Bridge\CiAwait\CiHeadRunTracker;
use App\Bridge\Contracts\DeclaresConsumedEvents;
use App\Bridge\Contracts\DrivesCoordCards;
use App\Bridge\Dispatch\ClassifyContext;
use App\Bridge\Dispatch\ClassifyResult;
use App\Bridge\Dispatch\Intent;
use App\Bridge\Dispatch\OnceKey;
use App\Bridge\Dispatch\OnceLedger;
use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Support\AdvisoryNotice;
use App\Bridge\Support\ClassifierConfig;

/**
 * The classifier for a coordination repo, an impl code repo, a cross-project channel and a kanban
 * triage board. `classifier.config.families` selects what it does:
 *
 *   - `coord-message` (the default): {@see CoordMessageFamily}
 *   - `impl-ci-wake`: {@see ImplCiWakeFamily}
 *   - `coord-card-create`, `coord-card-move`, `coord-card-relane`: {@see CoordCardFamilies}
 *   - `kanban-triage`: {@see kanbanTriage()}
 *
 * Whatever the families, kanban events are staged by {@see InboxOnlyClassifier}, a comment on a card
 * wakes the card's assignee, and a dependency-advisory notice wakes the agent unless
 * `advisory_wake` is false.
 *
 * Every wake goes through {@see wakePush()}, which pushes nothing on a `route_intents` channel: the
 * dispatcher delivers each staged intent there, and a push would wake the agent twice.
 *
 * Not final: an install may subclass it for what config cannot express. It keeps no state, because
 * one instance serves every agent of a delivery.
 */
class CoordinationClassifier extends InboxOnlyClassifier implements DeclaresConsumedEvents, DrivesCoordCards
{
    private const DEFAULT_FAMILIES = ['coord-message'];

    /** The dropped reason for a push to a branch outside `impl_push_wake_branches`. */
    public const IMPL_PUSH_NOT_A_WAKE_BRANCH = 'impl push: branch is not in impl_push_wake_branches (route_intents channel)';

    /** The dropped reason for a run on a head every PR of which a newer push has moved off ({@see CiHeadRunTracker::headReplacedBy()}). */
    public const IMPL_CI_HEAD_REPLACED = 'impl ci: the run is on a head every pull request of which a newer push has moved off — not a wake';

    /** The dropped reason for a release landing the other delivery of the same merge already carried ({@see OnceLedger}). */
    public const IMPL_RELEASE_LANDED_ALREADY_CARRIED = 'impl release_landed: this landing was already carried to this agent by the other delivery of the same merge (push / pull_request.closed)';

    public function classify(ClassifyContext $ctx): ClassifyResult
    {
        $base = parent::classify($ctx);
        $advisory = $this->advisoryNotice($ctx);
        $labels = self::labels($ctx);

        $results = [$base, new ClassifyResult(targets: $this->cardCommentWake($base, $ctx)), $advisory];
        foreach ($this->families($ctx->agent->classifierConfig) as $family) {
            $results[] = match ($family) {
                // A notice has its own intent. As a message it would be staged twice, and
                // `scope_author_map` could name this agent as its author and drop it as an echo.
                'coord-message' => $advisory === null
                    ? (new CoordMessageFamily($this->wakePush(...), $this->oneLine(...)))->classify($ctx, $labels)
                    : null,
                'impl-ci-wake' => (new ImplCiWakeFamily($this->wakePush(...), $this->oneLine(...)))->classify($ctx),
                'kanban-triage' => $this->kanbanTriage($ctx, $base),
                'coord-card-create' => CoordCardFamilies::create($ctx, $labels),
                'coord-card-move' => CoordCardFamilies::move($ctx, $labels),
                'coord-card-relane' => CoordCardFamilies::relane($ctx, $labels),
                default => null,
            };
        }

        return self::merge(array_filter($results));
    }

    /**
     * Everything the results carry, in order; of the values a result has once, the first one set.
     *
     * @param  array<ClassifyResult>  $results
     */
    private static function merge(array $results): ClassifyResult
    {
        $intents = $targets = [];
        $actor = $dropReason = $once = null;
        foreach ($results as $result) {
            $intents = [...$intents, ...$result->intents];
            $targets = [...$targets, ...$result->targets];
            $actor ??= $result->reattributedActor;
            $dropReason ??= $result->dropReason;
            $once ??= $result->once;
        }

        return new ClassifyResult(intents: $intents, targets: $targets, reattributedActor: $actor, dropReason: $dropReason, once: $once);
    }

    /** @return list<string> */
    private function families(ClassifierConfig $cfg): array
    {
        return $cfg->enabledFamilies !== [] ? $cfg->enabledFamilies : $this->defaultFamilies();
    }

    /**
     * The families run when `classifier.config.families` is unset. A subclass overrides this to pin
     * another default.
     *
     * @return list<string>
     */
    protected function defaultFamilies(): array
    {
        return self::DEFAULT_FAMILIES;
    }

    /**
     * The union over the enabled families, each from the list its own code reads.
     *
     * The classes loaded here must extend, implement and use nothing: loading one can then not
     * raise the fatal that the contract on {@see DeclaresConsumedEvents} guards against.
     *
     * @return list<string>
     */
    public function consumedEventTypes(ClassifierConfig $cfg): array
    {
        $events = AdvisoryNotice::eventTypes($cfg);
        foreach ($this->families($cfg) as $family) {
            $events = [...$events, ...match ($family) {
                'coord-message' => CoordMessageFamily::eventTypes($cfg),
                'impl-ci-wake' => ImplCiWakeFamily::EVENT_TYPES,
                'coord-card-create' => [...CoordCardFamilies::CREATE_EVENT_TYPES, ...CoordCardFamilies::RETITLE_EVENT_TYPES],
                'coord-card-move' => CoordCardFamilies::MOVE_EVENT_TYPES,
                'coord-card-relane' => CoordCardFamilies::RELANE_EVENT_TYPES,
                default => [],
            }];
        }

        return array_values(array_unique($events));
    }

    /**
     * The base stages a card comment only for the card's assignee, so it is addressed to this agent.
     *
     * @return list<ReactionTarget>
     */
    private function cardCommentWake(ClassifyResult $base, ClassifyContext $ctx): array
    {
        $targets = [];
        foreach ($base->intents as $intent) {
            if ($intent->kind === self::CARD_COMMENT_KIND) {
                $targets = [...$targets, ...$this->wakePush($intent, $ctx)];
            }
        }

        return $targets;
    }

    /**
     * GitHub sends a `labeled` for each label an issue is created with, so `opened` and `labeled`
     * share a once key. `reopened` has none: a notice that comes back is news again.
     */
    private function advisoryNotice(ClassifyContext $ctx): ?ClassifyResult
    {
        $notice = AdvisoryNotice::of($ctx->agent, $ctx->provider, $ctx->scopeId, $ctx->eventType, $ctx->payload);
        if ($notice === null) {
            return null;
        }

        $intent = new Intent(
            kind: AdvisoryNotice::KIND,
            subjectId: $notice->subjectId,
            provider: $ctx->provider,
            actor: $ctx->actor,
            summary: sprintf('dependency advisory %s on %s #%d: %s', $notice->action, $ctx->scopeId, $notice->number, $this->oneLine($notice->title)),
            payload: [
                'repo' => $ctx->scopeId,
                'event' => $ctx->eventType,
                'action' => $notice->action,
                'number' => $notice->number,
                'url' => $notice->url,
                'title' => $notice->title,
                'label' => $ctx->agent->classifierConfig->advisoryLabel,
            ],
        );

        $once = $notice->action === 'reopened' ? null : new OnceKey(
            key: AdvisoryNotice::KIND.':'.strtolower($notice->subjectId),
            holder: $notice->action,
            subjectId: $notice->subjectId,
            lostReason: AdvisoryNotice::ALREADY_CARRIED,
        );

        return new ClassifyResult(intents: [$intent], targets: $this->wakePush($intent, $ctx), once: $once);
    }

    /**
     * Wakes the triage owner for a card a person filed and nobody has triaged. The base has staged
     * its `new_card` intent already.
     *
     * The dispatcher keeps the bridge's own cards out only while a global echo id is configured (in
     * practice `identity_id` in `writeback.json`). The event's `card` snapshot answers without a
     * kanban read; a kanban too old to send one reads as untriaged. Both cost an extra wake, never a
     * missed one.
     */
    private function kanbanTriage(ClassifyContext $ctx, ClassifyResult $base): ?ClassifyResult
    {
        if ($ctx->provider !== 'kanban'
            || $ctx->eventType !== 'task.created'
            || $ctx->actor->isKnownAgent
            || self::isTriaged($ctx->payload)) {
            return null;
        }

        return new ClassifyResult(targets: $this->wakePush($base->intents[0], $ctx));
    }

    /**
     * Whether the card has a `triaged` tag, an `id:pr:*` tag or a `dl` reference.
     *
     * @param  array<mixed>  $payload
     */
    private static function isTriaged(array $payload): bool
    {
        $card = is_array($payload['card'] ?? null) ? $payload['card'] : [];
        $tags = is_array($card['tags'] ?? null) ? $card['tags'] : [];
        $refs = is_array($card['external_references'] ?? null) ? $card['external_references'] : [];

        return array_any($tags, static fn (mixed $tag): bool => $tag === 'triaged' || (is_string($tag) && str_starts_with($tag, 'id:pr:')))
            || array_any($refs, static fn (mixed $ref): bool => is_array($ref) && ($ref['system'] ?? null) === 'dl');
    }

    /** @return list<string> the labels of the event's issue or pull request, lowercased */
    private static function labels(ClassifyContext $ctx): array
    {
        $thread = $ctx->payload[str_starts_with($ctx->eventType, 'pull_request.') ? 'pull_request' : 'issue'] ?? null;
        $labels = is_array($thread) && is_array($thread['labels'] ?? null) ? $thread['labels'] : [];

        $names = [];
        foreach ($labels as $label) {
            $name = is_array($label) ? ($label['name'] ?? null) : null;
            if (is_string($name) && $name !== '') {
                $names[] = strtolower($name);
            }
        }

        return $names;
    }
}
