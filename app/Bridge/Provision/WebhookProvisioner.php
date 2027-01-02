<?php

namespace App\Bridge\Provision;

use App\Bridge\Exceptions\UnreadableSecretException;
use App\Bridge\Exceptions\WebhookSecretRepairException;
use App\Bridge\Support\BridgePaths;
use App\Bridge\Support\PastedSecretShape;
use App\Bridge\Support\ReceiverUrl;
use App\Bridge\Support\SecretFile;
use App\Bridge\Support\SecretFileState;
use App\Bridge\Support\SecretPath;
use App\Bridge\Support\TokenFile;
use Illuminate\Http\Client\RequestException;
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
 * A secret file that is already there is used, never replaced: a webhook registered
 * under another receiver URL may still sign with it. A file this run wrote is removed
 * only when the upstream refused the create. After any other failure the upstream may
 * hold the webhook, and it never shows a secret again.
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
        $secretPath = SecretPath::for($this->secretDir, $provider, $scopeId);
        $secret = $this->usableSecret($secretPath, '');
        if ($secret instanceof ProvisionResult) {
            if ($secret->status !== 'secret_missing') {
                return ProvisionResult::createBlocked($secret->detail);
            }
            $secret = null;
        }
        if ($dryRun) {
            return ProvisionResult::wouldCreate();
        }

        $id = (string) ($this->createWithSecret($client, $scopeId, $receiverUrl, $eventFilter, $secretPath, $secret)['id'] ?? '?');

        return $secret === null
            ? ProvisionResult::created($id)
            : ProvisionResult::createdWithExistingSecret($id, PastedSecretShape::displayPathSetting($secretPath));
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
     * one again, so --reconcile gives the same webhook a new secret, switched on and with the
     * configured filter.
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
                return ProvisionResult::wouldRenewSecret($id);
            }
            $this->renewSecret($client, $match['id'] ?? $id, $secretPath, $eventFilter);

            return ProvisionResult::secretRenewed($id);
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

        $client->deleteWebhook($match['id'] ?? $id);
        $created = $client->createWebhook($scopeId, $receiverUrl, $secret, $eventFilter);

        return ProvisionResult::reconciled($kind, (string) ($created['id'] ?? '?'));
    }

    /**
     * Give the live webhook a new secret, then write that secret here. The webhook stays, so
     * kanban still sends the events it holds for it, signed with the new secret.
     *
     * The file is written last. A run that stops before that leaves it absent or blank, which the
     * next run reports and can repair; written first, it could stay beside a webhook that never
     * took the secret, which every later run takes for a subscription in order.
     *
     * @param  ?list<string>  $eventFilter
     *
     * @throws WebhookSecretRepairException when either step fails
     */
    private function renewSecret(KanbanProvisionClient $client, int|string $webhookId, string $secretPath, ?array $eventFilter): void
    {
        BridgePaths::ensureDir(dirname($secretPath));
        $secret = self::newSecret();

        try {
            $client->renewWebhookSecret($webhookId, $secret, $eventFilter);
        } catch (Throwable $e) {
            throw WebhookSecretRepairException::notConfirmed($e);
        }

        try {
            $this->writeSecret($secretPath, $secret);
        } catch (Throwable $e) {
            throw WebhookSecretRepairException::notWritten($e);
        }
    }

    /**
     * Asked before kanban is given a new secret: a user who cannot write the file is refused with
     * nothing changed.
     */
    private function unwritableSecret(string $path, string $webhookId): ?ProvisionResult
    {
        $dir = dirname($path);
        if (! is_dir($dir) || is_writable($dir)) {
            return null;
        }

        return ProvisionResult::secretUnusable($webhookId, 'this user cannot write in '.PastedSecretShape::displayPathSetting($dir).', so it cannot make a new secret file — run this command as the user the receiver runs as');
    }

    /**
     * The secret the live webhook $webhookId ('' when there is none yet) is verified with, or the result that says why this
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
     * Create the subscription with $secret, or with a new one written to $secretPath first.
     *
     * @param  ?list<string>  $eventFilter
     * @param  ?string  $secret  the one already at $secretPath; null = there is none
     * @return array<string, mixed>
     */
    private function createWithSecret(
        KanbanProvisionClient $client,
        string $scopeId,
        string $receiverUrl,
        ?array $eventFilter,
        string $secretPath,
        #[\SensitiveParameter] ?string $secret,
    ): array {
        $wroteFile = $secret === null;
        if ($wroteFile) {
            $secret = self::newSecret();
            $this->writeSecret($secretPath, $secret);
        }

        try {
            return $client->createWebhook($scopeId, $receiverUrl, $secret, $eventFilter);
        } catch (RequestException $e) {
            if ($wroteFile && $e->response->clientError()) {
                @unlink($secretPath);
            }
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

    private static function newSecret(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** The file is mode 0600 from its first byte on. */
    private function writeSecret(string $path, string $secret): void
    {
        $dir = dirname($path);
        BridgePaths::ensureDir($dir);
        // The atomic write refuses a directory that is named through a link.
        BridgePaths::writeFileAtomic(realpath($dir).'/'.basename($path), $secret);
    }
}
