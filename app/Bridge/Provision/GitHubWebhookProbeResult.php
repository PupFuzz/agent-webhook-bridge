<?php

namespace App\Bridge\Provision;

/**
 * The result of {@see GitHubWebhookProbe::probe}: a {@see GitHubWebhookProbeKind} plus the
 * fields that case carries (card#9150).
 *
 * ⛔ IT CARRIES NO URL FROM THE UPSTREAM ANSWER, and that omission is the fleet-leak
 * boundary rather than an oversight. The repo's hook list holds every OTHER install's
 * receiver endpoint; the match is made inside `GitHubReadClient::hasRepoWebhookFor` and only
 * a verdict comes out, so no consumer of this object can put another install's endpoint into
 * an operator log, a finding or a traceback even by accident.
 *
 * ⚠ SINCE card#9717 IT ALSO CARRIES A COUNT, AND THAT SENTENCE ABOVE IS UNNARROWED BY IT.
 * {@see self::$hookCount} is how MANY hooks the repo holds, never WHICH — a property of the
 * list rather than a value out of it, so there is nothing in it to publish. `App\Bridge\Writeback\GitHubHookListAnswer`
 * owns that boundary; what this object adds is carrying the count to the one consumer that
 * needs it, because *the repo has no hooks at all* and *the repo has hooks and none is ours*
 * are the same verdict with OPPOSITE remedies.
 *
 * Non-throwing, for the reason {@see GitHubRepoProbeResult} is: the consumer layers its own
 * severity posture over one resolve+read+classify decision.
 */
final class GitHubWebhookProbeResult
{
    private function __construct(
        public readonly GitHubWebhookProbeKind $kind,
        /**
         * The resolved-token source label (GitHubTokenResolver) — set wherever a token
         * resolved, so a diagnostic can name the leg that won without naming its value.
         */
        public readonly ?string $source = null,
        /** The resolver's fail-loud message — {@see GitHubWebhookProbeKind::Unresolvable} only. */
        public readonly ?string $problem = null,
        /** The read's HTTP status — {@see GitHubWebhookProbeKind::Http} only. */
        public readonly ?int $status = null,
        /** The canonical status→operator hint ('' when the status has none) — Http only. */
        public readonly ?string $hint = null,
        /** Why nothing was read — {@see GitHubWebhookProbeKind::Unreadable} only. */
        public readonly ?string $reason = null,
        /**
         * How many webhooks the repo carries — {@see GitHubWebhookProbeKind::Absent} only, where
         * an enumeration that ran to the END counted them (card#9717). Null on every other kind,
         * because no other kind counted the whole list.
         */
        public readonly ?int $hookCount = null,
        /** {@see GitHubWebhookProbeKind::Present} only (card#11283): is a matching hook active? Null = unread. */
        public readonly ?bool $active = null,
        /** Present only (card#11283): does an active matching hook send `workflow_run` (or `*`)? Null = unread. */
        public readonly ?bool $workflowRun = null,
        /** Present only: does an active matching hook send `workflow_job` (or `*`)? Null = unread. */
        public readonly ?bool $workflowJob = null,
        /** Present only (card#13823): does an active matching hook send `issues` (or `*`)? Null = unread. */
        public readonly ?bool $issues = null,
        /** Present only (card#11579): does an active matching hook send `content_type` json? Null = unread. */
        public readonly ?bool $json = null,
        /** Present only (card#11579): did an active matching hook's most recent delivery get a 2xx? Null = unread. */
        public readonly ?bool $lastDelivery2xx = null,
    ) {}

    public static function present(string $source, ?bool $active = null, ?bool $workflowRun = null, ?bool $workflowJob = null, ?bool $issues = null, ?bool $json = null, ?bool $lastDelivery2xx = null): self
    {
        return new self(GitHubWebhookProbeKind::Present, source: $source, active: $active, workflowRun: $workflowRun, workflowJob: $workflowJob, issues: $issues, json: $json, lastDelivery2xx: $lastDelivery2xx);
    }

    /**
     * @param  ?int  $hookCount  how many hooks the exhausted enumeration counted on the repo —
     *                           the discrimination card#9717 exists for, and nullable only
     *                           because the field it lands in is
     */
    public static function absent(string $source, ?int $hookCount): self
    {
        return new self(GitHubWebhookProbeKind::Absent, source: $source, hookCount: $hookCount);
    }

    public static function unresolvable(string $problem): self
    {
        return new self(GitHubWebhookProbeKind::Unresolvable, problem: $problem);
    }

    public static function http(int $status, string $hint, string $source): self
    {
        return new self(GitHubWebhookProbeKind::Http, source: $source, status: $status, hint: $hint);
    }

    public static function unreadable(string $reason, string $source): self
    {
        return new self(GitHubWebhookProbeKind::Unreadable, source: $source, reason: $reason);
    }
}
