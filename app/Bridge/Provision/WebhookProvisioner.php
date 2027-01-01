<?php

namespace App\Bridge\Provision;

use App\Bridge\Exceptions\UnreadableSecretException;
use App\Bridge\Exceptions\WebhookNotRecreatedException;
use App\Bridge\Support\BridgePaths;
use App\Bridge\Support\PastedSecretShape;
use App\Bridge\Support\ReceiverUrl;
use App\Bridge\Support\SecretFile;
use App\Bridge\Support\SecretFileState;
use App\Bridge\Support\SecretPath;
use App\Bridge\Support\TokenFile;
use Closure;
use Throwable;

/**
 * Idempotently ensures a single (provider, scope) webhook subscription exists
 * on the upstream, pointing at this bridge's receiver URL. The upstream's live
 * webhook list is the source of truth — a subscription at our receiver URL is
 * "ours", so no local registry is needed (re-runs are safe by URL match).
 *
 * Secret ordering is load-bearing: the per-scope HMAC secret is written BEFORE
 * the subscription is created, so a create-succeeds-but-secret-write-fails
 * window can't leave the upstream delivering events the receiver can't verify.
 * If the create then fails, the orphaned secret is removed so a re-run starts
 * clean.
 */
final class WebhookProvisioner
{
    public function __construct(private string $secretDir) {}

    /** Whether `bridge:provision` provisions this provider; it skips every other one before it reads a token. */
    public static function provisions(string $provider): bool
    {
        return $provider === 'kanban';
    }

    /**
     * @param  ?list<string>  $eventFilter
     */
    public function ensure(
        KanbanProvisionClient $client,
        string $provider,
        string $scopeId,
        string $receiverUrl,
        ?array $eventFilter,
        bool $dryRun,
        bool $reconcile = false,
    ): ProvisionResult {
        $match = null;
        foreach ($client->listWebhooks($scopeId) as $live) {
            // ⛔ BYTE EQUALITY, AND IT DIVERGES FROM `bridge:check`'s PREDICATE ON PURPOSE
            // (card#9150 r1). That command's github leg asks a DIFFERENT question of a repo's
            // hook list — *would this hook deliver here?* — and answers YES for a
            // percent-encoded scope, because the receiver cannot tell the two spellings apart
            // and a `fail` there reds a healthy install. This side WRITES: what counts as an
            // already-existing subscription decides whether one is created, which is a change
            // to what the system accepts and is deliberately NOT widened.
            // `ReceiverUrl::deliversTo()` is the other half and names this one; a test pins
            // that this predicate stays exact.
            $url = $live['url'] ?? null;
            if (ReceiverUrl::matchesExactly(is_string($url) ? $url : null, $receiverUrl)) {
                $match = $live;
                break;
            }
        }

        if ($match !== null) {
            return $this->ensureMatchedSubscription(
                $client, $provider, $scopeId, $receiverUrl, $eventFilter, $dryRun, $reconcile, $match,
            );
        }

        // Missing → create-if-missing.
        if ($dryRun) {
            return ProvisionResult::wouldCreate();
        }

        return ProvisionResult::created(
            (string) ($this->createWithSecret($client, $provider, $scopeId, $receiverUrl, $eventFilter)['id'] ?? '?'),
        );
    }

    /**
     * A live webhook already points at our URL. It is only in order when the secret file it was
     * registered with is usable here, so that is asked first: without it the receiver refuses
     * every delivery, whatever the webhook's own state. kanban also switches a webhook off after
     * repeated refusals, so a missing file is often found behind an inactive webhook.
     *
     * With a usable secret, an active webhook with a matching filter is a no-op. Otherwise it has
     * DRIFTED (inactive, or the event_filter no longer matches config) — reported as `drift`
     * unless --reconcile, which fixes it by delete + recreate REUSING the on-disk secret (no
     * rotation window: the receiver keeps verifying the same key).
     *
     * With no secret at all (absent or blank) there is nothing to reuse, and kanban never shows
     * one again, so --reconcile replaces the webhook with one that has a new secret.
     *
     * @param  ?list<string>  $eventFilter
     * @param  array<string, mixed>  $match
     */
    private function ensureMatchedSubscription(
        KanbanProvisionClient $client,
        string $provider,
        string $scopeId,
        string $receiverUrl,
        ?array $eventFilter,
        bool $dryRun,
        bool $reconcile,
        array $match,
    ): ProvisionResult {
        $id = (string) ($match['id'] ?? '?');
        $secretPath = SecretPath::for($this->secretDir, $provider, $scopeId);

        $secret = $this->usableSecret($secretPath, $id);
        if ($secret instanceof ProvisionResult) {
            if (! $reconcile || $secret->status !== 'secret_missing') {
                return $secret;
            }
            $unwritable = $this->unwritableSecret($secretPath, $id);
            if ($unwritable !== null) {
                return $unwritable;
            }
            if ($dryRun) {
                return ProvisionResult::wouldReplace($id);
            }
            BridgePaths::ensureDir(dirname($secretPath));

            return ProvisionResult::replaced($this->recreate(
                $client, $match['id'] ?? $id,
                fn (): array => $this->createWithSecret($client, $provider, $scopeId, $receiverUrl, $eventFilter),
            ));
        }

        $active = (bool) ($match['active'] ?? true);
        $filterOk = $this->filtersMatch($match['event_filter'] ?? null, $eventFilter);

        if ($active && $filterOk) {
            return ProvisionResult::exists($id);
        }

        $kind = ! $active ? 'inactive' : 'filter_drifted';

        if (! $reconcile) {
            return ProvisionResult::drift($kind, $id);
        }
        if ($dryRun) {
            return ProvisionResult::wouldReconcile($kind);
        }

        return ProvisionResult::reconciled($kind, $this->recreate(
            $client, $match['id'] ?? $id,
            fn (): array => $client->createWebhook($scopeId, $receiverUrl, $secret, $eventFilter),
        ));
    }

    /**
     * Delete the old webhook, then create its replacement, and answer the new id.
     *
     * The delete comes before a new secret is written, never after. A run that is stopped between
     * the two leaves no webhook, which the next run creates; in the other order it would leave the
     * old webhook beside a secret it was not registered with, which every later run takes for a
     * subscription in order.
     *
     * @param  Closure(): array<string, mixed>  $create
     *
     * @throws WebhookNotRecreatedException when the old webhook is gone and the create failed
     */
    private function recreate(KanbanProvisionClient $client, int|string $oldId, Closure $create): string
    {
        $client->deleteWebhook($oldId);

        try {
            return (string) ($create()['id'] ?? '?');
        } catch (Throwable $e) {
            throw new WebhookNotRecreatedException($e);
        }
    }

    /**
     * Asked before the old webhook is deleted: a user who cannot write the new secret file is
     * refused with the webhook still there.
     */
    private function unwritableSecret(string $path, string $webhookId): ?ProvisionResult
    {
        $target = is_file($path) ? $path : dirname($path);
        if (! file_exists($target) || is_writable($target)) {
            return null;
        }

        return ProvisionResult::secretUnusable($webhookId, 'this user cannot write '.PastedSecretShape::displayPathSetting($target).', so it cannot make a new secret file — run this command as the user the receiver runs as');
    }

    /**
     * The secret the live webhook $webhookId is verified with, or the result that says why this
     * run has none. `secret_missing` is given only when the file is known to be absent or blank;
     * a file that may hold a good secret this user cannot see or read is `secret_unusable`.
     */
    private function usableSecret(string $path, string $webhookId): string|ProvisionResult
    {
        $shown = PastedSecretShape::displayPathSetting($path);

        $problem = match (SecretFile::state($path)) {
            SecretFileState::Missing => is_link($path)
                ? ProvisionResult::secretUnusable($webhookId, "the secret file at {$shown} is a link, and this user can see no file where it leads — repair the link, or run this command as the user that owns the file")
                : ProvisionResult::secretMissing($webhookId, "there is no secret file at {$shown}"),
            SecretFileState::NotVisible => ProvisionResult::secretUnusable($webhookId, "this user cannot see whether there is a secret file at {$shown}, because a directory above it is closed to this user — run this command as the user that owns it"),
            SecretFileState::Insecure => ProvisionResult::secretUnusable($webhookId, SecretFile::permsMessage($path)),
            SecretFileState::Unreadable, SecretFileState::Usable => null,
        };
        if ($problem !== null) {
            return $problem;
        }

        try {
            return TokenFile::readTrimmed($path) ?? ProvisionResult::secretMissing($webhookId, "the secret file at {$shown} is empty");
        } catch (UnreadableSecretException $e) {
            return ProvisionResult::secretUnusable($webhookId, $e->getMessage());
        }
    }

    /**
     * Generate a secret, write it BEFORE creating the subscription, and clean
     * it up if the create fails.
     *
     * @param  ?list<string>  $eventFilter
     * @return array<string, mixed>
     */
    private function createWithSecret(
        KanbanProvisionClient $client,
        string $provider,
        string $scopeId,
        string $receiverUrl,
        ?array $eventFilter,
    ): array {
        $secretPath = SecretPath::for($this->secretDir, $provider, $scopeId);
        $secret = bin2hex(random_bytes(32));
        $this->writeSecret($secretPath, $secret);

        try {
            return $client->createWebhook($scopeId, $receiverUrl, $secret, $eventFilter);
        } catch (Throwable $e) {
            @unlink($secretPath);   // create failed → don't leave a secret the upstream never saw
            throw $e;
        }
    }

    /**
     * Compare a live event_filter (null/list) to the configured one. null or
     * empty on either side means "all events"; otherwise compare as a set.
     *
     * @param  mixed  $live
     * @param  ?list<string>  $expected
     */
    private function filtersMatch($live, ?array $expected): bool
    {
        $liveSet = is_array($live) ? array_map(strval(...), array_values($live)) : [];
        $expectedSet = $expected ?? [];
        sort($liveSet);
        sort($expectedSet);

        return $liveSet === $expectedSet;
    }

    private function writeSecret(string $path, string $secret): void
    {
        BridgePaths::ensureDir(dirname($path));
        BridgePaths::writeFile($path, $secret, LOCK_EX);
        chmod($path, 0600);
    }
}
