<?php

namespace App\Bridge\Writeback;

/**
 * What the hooks that deliver to THIS install's receiver say about their delivery settings
 * (card#11283; card#11579 added the last two), folded over every such hook in one walk of a repo's
 * hook list.
 *
 * ⛔ ONLY BOOLEANS COME OUT, for {@see GitHubHookListAnswer}'s fleet-leak reason: the hook
 * list is the whole fleet's, and nothing read from a hook — its id, its URL, its event list — may
 * leave the client. Each is a property OF this install's hooks, not a value from them.
 *
 *  - `active`: is at least one matching hook active? A hook GitHub holds inactive delivers
 *    nothing.
 *  - `workflowRun`: does at least one ACTIVE matching hook send `workflow_run` — subscribed to it
 *    by name, or to every event (`*`)? That event is what settles a seat's `ci_await` without a
 *    poll.
 *  - `workflowJob`: the same for `workflow_job`, which is what sends a waiting seat `ci_red` (DL-523).
 *  - `issues`: does at least one ACTIVE matching hook send `issues` (by name or `*`)? A repo whose
 *    hook does not sends no dependency-advisory notice, nor any coordination issue (DL-506).
 *  - `json`: does at least one ACTIVE matching hook send `config.content_type` `json`? The receiver
 *    parses the body as JSON, so a `form` hook's every delivery is refused (`invalid_envelope`).
 *  - `lastDelivery2xx`: did at least one ACTIVE matching hook's MOST RECENT delivery get a 2xx
 *    (`last_response.code`)? ⛔ A `code: null` is UNKNOWN, never `false`: GitHub answers it for a
 *    hook with no delivery in its 30-day window (`{"code": null, "status": "unused"}` in
 *    github/rest-api-description's list-hooks example), which says nothing about whether the next
 *    delivery would get a 2xx. This is the LAST delivery, not a recency — how long ago is
 *    `github.delivery_history`'s question, off this install's own record.
 *
 * Each is null when a matching hook did not carry the field readably (`active` a strict bool,
 * `events` a list, `content_type` a string, `last_response` an object carrying an integer `code`) and no
 * readable hook already answered `true` — an unknown is never read as `false`. Each is folded on its
 * own, so two hooks whose defects complement each other read as one healthy hook; a repo holding two
 * hooks to one receiver is the case where that bound bites.
 */
final class HookDeliverySettings
{
    private function __construct(
        public readonly ?bool $active,
        public readonly ?bool $workflowRun,
        public readonly ?bool $workflowJob,
        public readonly ?bool $issues,
        public readonly ?bool $json,
        public readonly ?bool $lastDelivery2xx,
    ) {}

    /**
     * Fold one more matching hook (the raw list entry) into what the walk has seen so far.
     */
    public static function fold(?self $seen, mixed $hook): self
    {
        $active = is_array($hook) && is_bool($hook['active'] ?? null) ? $hook['active'] : null;
        $events = is_array($hook) ? ($hook['events'] ?? null) : null;
        $events = is_array($events) && array_is_list($events) ? $events : null;
        $sends = static fn (string $event): ?bool => $events === null ? null : (in_array('*', $events, true) || in_array($event, $events, true));
        $config = is_array($hook) ? ($hook['config'] ?? null) : null;
        $contentType = is_array($config) && is_string($config['content_type'] ?? null) ? $config['content_type'] : null;
        $sendsJson = $contentType === null ? null : $contentType === 'json';
        $last = is_array($hook) ? ($hook['last_response'] ?? null) : null;
        $code = is_array($last) ? ($last['code'] ?? null) : null;
        $delivered2xx = is_int($code) ? $code >= 200 && $code < 300 : null;
        // A hook that is not active sends nothing, whatever its other settings say.
        $ifActive = static fn (?bool $setting): ?bool => $active === false ? false : ($active === null ? null : $setting);
        $had = $seen !== null;

        return new self(
            self::any($seen?->active, $active, $had),
            self::any($seen?->workflowRun, $ifActive($sends('workflow_run')), $had),
            self::any($seen?->workflowJob, $ifActive($sends('workflow_job')), $had),
            self::any($seen?->issues, $ifActive($sends('issues')), $had),
            self::any($seen?->json, $ifActive($sendsJson), $had),
            self::any($seen?->lastDelivery2xx, $ifActive($delivered2xx), $had),
        );
    }

    /** OR over three values: true wins, then an unknown, then false. */
    private static function any(?bool $soFar, ?bool $next, bool $hadOne): ?bool
    {
        if (! $hadOne) {
            return $next;
        }
        if ($soFar === true || $next === true) {
            return true;
        }

        return $soFar === null || $next === null ? null : false;
    }
}
