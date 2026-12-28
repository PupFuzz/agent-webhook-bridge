<?php

namespace App\Bridge\Classifiers;

use App\Bridge\Dispatch\ClassifyContext;
use App\Bridge\Dispatch\ClassifyResult;
use App\Bridge\Dispatch\Intent;
use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Support\ClassifierConfig;
use App\Bridge\Support\RecipientAddressing;
use App\Bridge\Support\SubscriptionRegistry;
use App\Bridge\Writeback\PrCorrelationComment;
use App\Bridge\Writeback\ProtocolInvalidLabeler;
use Closure;

/**
 * The `coord-message` family of {@see CoordinationClassifier}: a new issue, comment or pull request
 * on a coordination repo becomes a `coord_*` intent, and wakes the agent it is addressed to.
 *
 * @phpstan-type Subject array{kind: string, number: int|string, title: string, body: string, url: string, authored_by_actor: bool, comment_id?: int|string|null, comment_created_at?: string|null}
 */
final class CoordMessageFamily
{
    /** Event type prefix => the actions that are a new message. An unlisted action never surfaces by itself. */
    private const HANDLED = [
        'issues.' => ['opened', 'reopened'],
        'issue_comment.' => ['created'],
        'pull_request.' => ['opened', 'reopened', 'ready_for_review'],
    ];

    /**
     * The one action per prefix that writes the text {@see subject()} reads, so that its actor is
     * the text's author. An allow-list: an action missing here loses a name and never invents one.
     */
    private const AUTHORING_ACTIONS = [
        'issues.' => 'opened',
        'issue_comment.' => 'created',
        'pull_request.' => 'opened',
    ];

    private const DEFAULT_WAKE_MEMBERSHIP = ['to_me', 'to_all', 'comment_to', 'bare_reply_to_own_thread'];

    /**
     * @param  Closure(Intent, ClassifyContext): list<ReactionTarget>  $wakePush  the classifier's `wakePush()`
     * @param  Closure(string): string  $oneLine  the classifier's `oneLine()`
     */
    public function __construct(private readonly Closure $wakePush, private readonly Closure $oneLine) {}

    /** @return list<string> the qualified event types consumed, from the inputs of {@see subject()}'s action gate */
    public static function eventTypes(ClassifierConfig $cfg): array
    {
        $types = [];
        foreach (self::handledActions($cfg) as $prefix => $actions) {
            foreach (array_unique($actions) as $action) {
                $types[] = $prefix.$action;
            }
        }

        return $types;
    }

    /** @param  list<string>  $labels  the subject's labels, lowercased */
    public function classify(ClassifyContext $ctx, array $labels): ?ClassifyResult
    {
        if ($ctx->provider !== 'github') {
            return null;
        }
        $cfg = $ctx->agent->classifierConfig;
        $subject = self::subject($ctx, $cfg);
        if ($subject === null || self::titleIsDropped($subject['title'], $cfg)) {
            return null;
        }

        $attribution = CoordAttribution::of(
            $ctx->actor, $ctx->scopeId, $labels, $subject['body'],
            isComment: $subject['kind'] === 'comment',
            actorWroteBody: $subject['authored_by_actor'],
            cfg: $cfg,
        );
        // Owed for the event, so it goes out whether or not this agent is addressed.
        $labelTargets = self::protocolInvalidLabelTargets($ctx, $subject, $attribution);

        $forMe = self::isForMe($ctx, $subject, $labels);
        if (! $forMe && $cfg->string('coord_non_addressed_disposition', 'drop') !== 'inbox_stage') {
            return $labelTargets === [] ? null : new ClassifyResult(targets: $labelTargets);
        }

        $intent = $this->intent($ctx, $subject, $labels, $attribution);

        return new ClassifyResult(
            intents: [$intent],
            targets: [...($forMe ? ($this->wakePush)($intent, $ctx) : []), ...$labelTargets],
            reattributedActor: $attribution->actor,
        );
    }

    /**
     * Whether the event is addressed to the serving agent, by the `wake_membership` classes.
     *
     * A comment's `TO:` line outranks the labels, which are fixed when the thread is opened: it
     * denies when it names others. A comment without one goes to the agent that opened the thread,
     * unless its `FROM:` line names that agent: on a shared account only that line tells an agent's
     * own follow-up from a reply (DL-235). `from_me` has no such guard, so it is not a default.
     *
     * @param  Subject  $subject
     * @param  list<string>  $labels
     */
    private static function isForMe(ClassifyContext $ctx, array $subject, array $labels): bool
    {
        $me = $ctx->agent->agentName;
        $membership = $ctx->agent->classifierConfig->strings('wake_membership', self::DEFAULT_WAKE_MEMBERSHIP);
        $myThread = in_array("from:{$me}", $labels, true);
        $byLabel = (in_array('to_me', $membership, true) && in_array("to:{$me}", $labels, true))
            || (in_array('to_all', $membership, true) && in_array('to:all', $labels, true))
            || (in_array('from_me', $membership, true) && $myThread);
        if ($subject['kind'] !== 'comment') {
            return $byLabel;
        }

        return match (RecipientAddressing::addresses($subject['body'], $me)) {
            true => $byLabel || in_array('comment_to', $membership, true),
            false => false,
            null => $byLabel || ($myThread && in_array('bare_reply_to_own_thread', $membership, true)
                && RecipientAddressing::author($subject['body']) !== $me),
        };
    }

    /**
     * @param  Subject  $subject
     * @param  list<string>  $labels
     */
    private function intent(ClassifyContext $ctx, array $subject, array $labels, CoordAttribution $attribution): Intent
    {
        $actor = $attribution->actor ?? $ctx->actor;
        $who = $actor->name ?? $actor->id ?? '?';
        $unattributable = $attribution->state === CoordAttribution::UNATTRIBUTABLE;
        // An agent reads the summary alone, so it must not show the thread author as the actor.
        $by = match (true) {
            ! $unattributable => "from {$who}",
            $attribution->threadAuthor !== null => "by an unattributable actor (thread opened by {$attribution->threadAuthor})",
            default => 'by an unattributable actor (thread author unknown)',
        };
        $to = $subject['kind'] === 'comment' ? RecipientAddressing::recipients($subject['body']) : self::addressees($labels);
        $toStr = implode(',', $to ?? []);

        return new Intent(
            kind: 'coord_'.$subject['kind'],
            subjectId: (string) $subject['number'],
            provider: $ctx->provider,
            actor: $actor,
            summary: sprintf(
                'coord %s #%s %s%s: %s',
                $subject['kind'],
                $subject['number'],
                $by,
                $toStr !== '' ? " to {$toStr}" : '',
                ($this->oneLine)($subject['title'] !== '' ? $subject['title'] : $subject['body']),
            ),
            payload: [
                'repo' => $ctx->scopeId,
                'event' => $ctx->eventType,
                'url' => $subject['url'],
                'comment_id' => $subject['comment_id'] ?? null,
                'comment_created_at' => $subject['comment_created_at'] ?? null,
                'labels' => $labels,
                'from' => $unattributable ? null : $who,
                'actor_attribution' => $attribution->state,
                'thread_author' => $attribution->threadAuthor,
                'to' => $to,
            ],
        );
    }

    /**
     * The `protocol:invalid` label target for a comment nothing this install declares can attribute.
     *
     * The label is on the repo for everyone and is never removed, so every serving agent has to
     * reach the same answer: {@see installExempts()} reads all of them (DL-408).
     *
     * @param  Subject  $subject
     * @return list<ReactionTarget>
     */
    private static function protocolInvalidLabelTargets(ClassifyContext $ctx, array $subject, CoordAttribution $attribution): array
    {
        if ($subject['kind'] !== 'comment' || $attribution->state !== CoordAttribution::UNRESOLVED) {
            return [];
        }
        // The bridge's own correlation comment has no `FROM:` line.
        if (PrCorrelationComment::isBridgePost($subject['body']) || ! ProtocolInvalidLabeler::enabledFor($ctx->scopeId)) {
            return [];
        }
        if (! is_int($subject['number']) || $subject['number'] < 1 || self::installExempts($ctx, $subject['title'])) {
            return [];
        }

        return [ReactionTarget::make(
            ProtocolInvalidLabeler::HANDLER,
            $ctx->scopeId.'#'.$subject['number'],
            payload: ['repo' => $ctx->scopeId, 'number' => $subject['number'], 'comment_id' => $subject['comment_id'] ?? null],
        )];
    }

    /**
     * Whether any agent subscribed to this repo attributes every comment on it (`scope_author_map`)
     * or calls this title noise (`drop_title_all_of`).
     *
     * The delivery's registry has every agent file parsed already. A new one parses them all again
     * for each serving agent, so it is built only outside the dispatch loop.
     */
    private static function installExempts(ClassifyContext $ctx, string $title): bool
    {
        $registry = $ctx->subscriptions ?? new SubscriptionRegistry((string) config('bridge.config_dir'));
        foreach ($registry->subscribedTo($ctx->provider, $ctx->scopeId) as $agent) {
            if (CoordAttribution::scopeAuthor($agent->classifierConfig, $ctx->scopeId) !== null
                || self::titleIsDropped($title, $agent->classifierConfig)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, list<string>> {@see HANDLED} with the install's `coord_extra_actions` */
    private static function handledActions(ClassifierConfig $cfg): array
    {
        $extra = $cfg->stringListMap('coord_extra_actions');
        $handled = [];
        foreach (self::HANDLED as $prefix => $actions) {
            $handled[$prefix] = [...$actions, ...$extra[rtrim($prefix, '.')] ?? []];
        }

        return $handled;
    }

    /** @return Subject|null null when the event is not a new coordination message */
    private static function subject(ClassifyContext $ctx, ClassifierConfig $cfg): ?array
    {
        foreach (self::handledActions($cfg) as $prefix => $actions) {
            if (! str_starts_with($ctx->eventType, $prefix)) {
                continue;
            }
            $action = substr($ctx->eventType, strlen($prefix));
            if (! in_array($action, $actions, true)) {
                return null;
            }
            $authored = $action === self::AUTHORING_ACTIONS[$prefix];

            return $prefix === 'issue_comment.'
                ? self::commentSubject($ctx->payload, $authored)
                : self::threadSubject($ctx->payload, $prefix === 'pull_request.' ? 'pull_request' : 'issue', $authored);
        }

        return null;
    }

    /**
     * @param  array<mixed>  $payload
     * @return Subject|null
     */
    private static function commentSubject(array $payload, bool $authored): ?array
    {
        $comment = $payload['comment'] ?? null;
        $issue = $payload['issue'] ?? null;
        if (! is_array($comment) || ! is_array($issue)) {
            return null;
        }

        return [
            'kind' => 'comment',
            'number' => $issue['number'] ?? '',
            'title' => (string) ($issue['title'] ?? ''),
            'body' => (string) ($comment['body'] ?? ''),
            'url' => (string) ($comment['html_url'] ?? ''),
            'authored_by_actor' => $authored,
            'comment_id' => $comment['id'] ?? null,
            'comment_created_at' => isset($comment['created_at']) ? (string) $comment['created_at'] : null,
        ];
    }

    /**
     * @param  array<mixed>  $payload
     * @return Subject|null
     */
    private static function threadSubject(array $payload, string $key, bool $authored): ?array
    {
        $thread = $payload[$key] ?? null;
        if (! is_array($thread)) {
            return null;
        }

        return [
            'kind' => $key === 'pull_request' ? 'pr' : 'issue',
            'number' => $thread['number'] ?? ($payload['number'] ?? ''),
            'title' => (string) ($thread['title'] ?? ''),
            'body' => (string) ($thread['body'] ?? ''),
            'url' => (string) ($thread['html_url'] ?? ''),
            'authored_by_actor' => $authored,
        ];
    }

    /**
     * @param  list<string>  $labels
     * @return list<string>
     */
    private static function addressees(array $labels): array
    {
        $to = [];
        foreach ($labels as $label) {
            if (str_starts_with($label, 'to:')) {
                $to[] = substr($label, 3);
            }
        }

        return $to;
    }

    /** Whether the title holds every substring of one `drop_title_all_of` group. */
    private static function titleIsDropped(string $title, ClassifierConfig $cfg): bool
    {
        $title = strtolower($title);
        foreach ($cfg->stringGroups('drop_title_all_of') as $group) {
            if (array_all($group, static fn (string $needle): bool => str_contains($title, $needle))) {
                return true;
            }
        }

        return false;
    }
}
