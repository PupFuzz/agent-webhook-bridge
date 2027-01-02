<?php

namespace App\Bridge\Provision;

/**
 * Outcome of ensuring one subscription. status is one of:
 *  - exists          a live webhook already points at our receiver URL, active,
 *                    with a matching filter, and its secret file is usable (no-op)
 *  - created         a new webhook was registered
 *  - created_with_existing_secret the same, with the secret of the file that was already here
 *  - would_create    dry-run: a webhook is missing and would be created
 *  - drift           a live webhook at our URL is inactive or filter-drifted,
 *                    and --reconcile was NOT passed (reported, not fixed)
 *  - reconciled      --reconcile fixed the drift (delete + recreate, secret reused)
 *  - would_reconcile dry-run + --reconcile: the drift that would be fixed
 *  - secret_missing  a live webhook is at our URL, but its secret file here is absent or
 *                    blank, so the receiver refuses what it sends, and --reconcile was NOT
 *                    passed (reported, not fixed)
 *  - secret_renewed  --reconcile fixed the missing secret (same webhook, new secret)
 *  - would_renew_secret dry-run + --reconcile: the missing secret that would be fixed
 *  - create_blocked  no webhook is at our URL, and there is a secret file here that this
 *                    process may not use or cannot read, so none was registered
 *  - secret_unusable a live webhook is at our URL, and its secret file here is
 *                    group/world-readable, or this process cannot see, read or (to renew a
 *                    missing one) write it
 *
 * `detail` carries the drift kind (inactive / filter_drifted) for the drift /
 * reconcile statuses, the secret file for created_with_existing_secret, and the whole
 * reason for create_blocked and the secret statuses.
 */
final class ProvisionResult
{
    private function __construct(
        public readonly string $status,
        public readonly string $webhookId,
        public readonly string $detail,
    ) {}

    public static function exists(string $webhookId): self
    {
        return new self('exists', $webhookId, '');
    }

    public static function created(string $webhookId): self
    {
        return new self('created', $webhookId, '');
    }

    public static function createdWithExistingSecret(string $webhookId, string $shownSecretPath): self
    {
        return new self('created_with_existing_secret', $webhookId, $shownSecretPath);
    }

    public static function wouldCreate(): self
    {
        return new self('would_create', '', '');
    }

    public static function createBlocked(string $reason): self
    {
        return new self('create_blocked', '', $reason);
    }

    public static function drift(string $kind, string $webhookId): self
    {
        return new self('drift', $webhookId, $kind);
    }

    public static function reconciled(string $kind, string $webhookId): self
    {
        return new self('reconciled', $webhookId, $kind);
    }

    public static function wouldReconcile(string $kind): self
    {
        return new self('would_reconcile', '', $kind);
    }

    public static function secretMissing(string $webhookId, string $reason): self
    {
        return new self('secret_missing', $webhookId, $reason);
    }

    public static function secretRenewed(string $webhookId): self
    {
        return new self('secret_renewed', $webhookId, '');
    }

    public static function wouldRenewSecret(string $webhookId): self
    {
        return new self('would_renew_secret', $webhookId, '');
    }

    public static function secretUnusable(string $webhookId, string $reason): self
    {
        return new self('secret_unusable', $webhookId, $reason);
    }
}
