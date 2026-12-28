<?php

namespace App\Bridge\Classifiers;

use App\Bridge\Dispatch\ClassifyContext;
use App\Bridge\Dispatch\ClassifyResult;
use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Handlers\KanbanCoordCardHandler;
use App\Bridge\Support\TitleChangeEvidence;
use App\Bridge\Writeback\CoordLaneStages;
use App\Bridge\Writeback\WritebackConfig;
use App\Bridge\Writeback\WritebackMapping;

/**
 * The coord-card families of {@see CoordinationClassifier}: a coordination issue's tracking
 * card is created, renamed, moved and re-laned from the issue's own events.
 *
 * They act on every issue of the repo, addressed to the serving agent or not, and each emits
 * one writeback target with no intent and no wake: a board write is not a message. The
 * handlers find the card by the `id:<sid>` tag, or by its issue reference when `sid` is null.
 * On `issues.reopened` both create and move emit; each handler looks the card up, so only
 * one of them writes.
 */
final class CoordCardFamilies
{
    public const CREATE_EVENT_TYPES = ['issues.opened', 'issues.reopened'];

    /** Belongs to the create family but is its own list: an edit must never create a card. */
    public const RETITLE_EVENT_TYPES = ['issues.edited'];

    public const MOVE_EVENT_TYPES = ['issues.closed', 'issues.reopened'];

    /** Not `issues.unlabeled`: a removed label states no lane, so acting on it would invent one. */
    public const RELANE_EVENT_TYPES = ['issues.labeled'];

    /** @param  list<string>  $labels  the issue's labels, lowercased */
    public static function create(ClassifyContext $ctx, array $labels): ?ClassifyResult
    {
        $retitledFrom = in_array($ctx->eventType, self::RETITLE_EVENT_TYPES, true)
            ? TitleChangeEvidence::previousTitle($ctx->payload)
            : null;
        if (! in_array($ctx->eventType, self::CREATE_EVENT_TYPES, true) && $retitledFrom === null) {
            return null;
        }
        $issue = self::issue($ctx);
        if ($issue === null) {
            return null;
        }
        ['number' => $number, 'title' => $title, 'url' => $url] = $issue;

        // The card carries the tag of the title it was created from, so a retitle that changes
        // the `[PREFIX]` finds it only by the previous title.
        $keyTitle = $retitledFrom ?? $title;
        $sid = self::stableId($keyTitle, $number);
        $mapping = self::mappingFor($ctx, $sid);
        if ($mapping === null || ! $mapping->createCoordCards) {
            return null;
        }

        $payload = [
            'repo' => $ctx->scopeId,
            'issue_number' => $number,
            'sid' => $sid,
            'itype' => self::coordItype($keyTitle),
            'title' => $title,
            'issue_url' => $url,
        ];
        if ($retitledFrom === null) {
            return self::target('kanban_coord_card', $number, [...$payload, 'labels' => $labels]);
        }

        // The rename finds its card by tag alone, so a card without one keeps its first name.
        if ($sid === null || $title === '' || $title === $retitledFrom) {
            return null;
        }

        // `name_from` is the handler's ownership test: it renames only a card whose name still
        // equals the previous title.
        return self::target('kanban_coord_card', $number, [
            ...$payload,
            'disposition' => KanbanCoordCardHandler::RENAMED_DISPOSITION,
            'name_from' => $retitledFrom,
        ]);
    }

    /** @param  list<string>  $labels  the issue's labels, lowercased */
    public static function move(ClassifyContext $ctx, array $labels): ?ClassifyResult
    {
        $disposition = match ($ctx->eventType) {
            'issues.closed' => 'terminal',
            'issues.reopened' => 'revive',
            default => null,
        };

        return $disposition === null ? null : self::moveTarget($ctx, $disposition, $labels);
    }

    /** @param  list<string>  $labels  the issue's labels, lowercased */
    public static function relane(ClassifyContext $ctx, array $labels): ?ClassifyResult
    {
        if (! in_array($ctx->eventType, self::RELANE_EVENT_TYPES, true)) {
            return null;
        }
        // The label this delivery announces, not the issue's label set: that would re-lane an
        // already sequenced issue on every unrelated label.
        $label = is_array($ctx->payload['label'] ?? null) ? $ctx->payload['label'] : [];
        $announced = is_string($label['name'] ?? null) ? strtolower($label['name']) : '';
        if (! CoordLaneStages::isLaneLabel($announced)) {
            return null;
        }

        // Whether `issue.labels` already holds the announced label is unverified, so it is added
        // when missing. A label removed just before can still be listed, and then its lane can win.
        if (! in_array($announced, $labels, true)) {
            $labels[] = $announced;
        }

        return self::moveTarget($ctx, 'relane', $labels);
    }

    /** @param  list<string>  $labels */
    private static function moveTarget(ClassifyContext $ctx, string $disposition, array $labels): ?ClassifyResult
    {
        $issue = self::issue($ctx);
        if ($issue === null) {
            return null;
        }
        $sid = self::stableId($issue['title'], $issue['number']);
        $mapping = self::mappingFor($ctx, $sid);
        if ($mapping === null || ! $mapping->moveCoordCards) {
            return null;
        }
        // The handler tests this too, but only after two kanban reads, and `issues.labeled` is a
        // high-volume event.
        if ($disposition === 'relane' && $mapping->coordCardLaneStageIds === null) {
            return null;
        }

        return self::target('kanban_coord_card_move', $issue['number'], [
            'repo' => $ctx->scopeId,
            'issue_number' => $issue['number'],
            'sid' => $sid,
            'disposition' => $disposition,
            'title' => $issue['title'],
            'labels' => $labels,
        ]);
    }

    /** @return array{number: int, title: string, url: string}|null  null when the event carries no GitHub issue */
    private static function issue(ClassifyContext $ctx): ?array
    {
        if ($ctx->provider !== 'github') {
            return null;
        }
        $issue = is_array($ctx->payload['issue'] ?? null) ? $ctx->payload['issue'] : null;
        if ($issue === null || ! is_numeric($issue['number'] ?? null)) {
            return null;
        }

        return [
            'number' => (int) $issue['number'],
            'title' => is_string($issue['title'] ?? null) ? $issue['title'] : '',
            'url' => is_string($issue['html_url'] ?? null) ? $issue['html_url'] : '',
        ];
    }

    /**
     * The repo's writeback mapping, or null when it has none or its `issue_population` leaves
     * this issue without a card. One rule for all families: what is never created is never moved.
     */
    private static function mappingFor(ClassifyContext $ctx, ?string $sid): ?WritebackMapping
    {
        $mapping = WritebackConfig::loadDefault()?->mappingFor($ctx->scopeId);
        if ($sid === null && $mapping?->issuePopulation !== WritebackMapping::POPULATION_ALL) {
            return null;
        }

        return $mapping;
    }

    /** @param  array<string, mixed>  $payload */
    private static function target(string $handler, int $number, array $payload): ClassifyResult
    {
        return new ClassifyResult(targets: [ReactionTarget::make($handler, "issue-{$number}", payload: $payload)]);
    }

    /**
     * The `<PREFIX>-<number>` key in the card's `id:` tag, or null without a recognized prefix.
     * For these five prefixes the consumer's periodic reconcile derives the same key
     * (`coord_stable_id`) and adopts cards by it; it also has keys for `[PROPOSAL]` and unprefixed
     * titles. No boundary after `]`: the reconcile accepts `[QUERY]x`, so a stricter match here
     * would leave out a card it creates. Its `.strip()` also removes Unicode whitespace, which
     * `trim()` keeps: a title led by a no-break space has a key there and none here.
     */
    private static function stableId(string $title, int $number): ?string
    {
        return preg_match('/^\[(BRIEF|ANNOUNCE|QUERY|REVIEW|TASK)\]/i', trim($title), $m) === 1
            ? strtoupper($m[1]).'-'.$number
            : null;
    }

    /**
     * The card's `type:` value, a port of the reconcile's `_itype`: unanchored and in priority
     * order, so `[REVIEW] of [BRIEF]` is `brief` while its key is `REVIEW-<number>`. One known
     * difference: `[PROPOSAL]` is `proposal` there and `task` here.
     */
    private static function coordItype(string $title): string
    {
        $upper = strtoupper($title);
        foreach (['BRIEF' => 'brief', 'ANNOUNCE' => 'announce', 'QUERY' => 'query', 'REVIEW' => 'review'] as $bracket => $mapped) {
            if (str_contains($upper, "[{$bracket}]")) {
                return $mapped;
            }
        }

        return 'task';
    }
}
