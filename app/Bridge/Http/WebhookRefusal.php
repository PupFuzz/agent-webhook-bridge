<?php

namespace App\Bridge\Http;

use App\Bridge\Adapters\WebhookAdapterFactory;
use App\Bridge\Support\BridgePaths;
use App\Bridge\Support\FaultMarker;
use App\Bridge\Support\FileContents;
use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Support\SecretFile;
use App\Bridge\Support\SecretFileState;
use App\Bridge\Support\SecretScrubber;
use App\Bridge\Support\UntrustedText;
use App\Bridge\Support\WebhookSecretFailure;
use App\Bridge\Support\WebhookSecretResolver;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Refuses a webhook delivery: the sender's answer, and the operator's log line saying why.
 *
 * The two may differ on purpose. The sender is unauthenticated and learns only the wire reason;
 * the line names the real cause (a secret file nobody can read is `unknown_scope` on the wire).
 *
 * The line is written after the response is sent, and neither the rate limiter nor the log can
 * change that response. It takes nothing from the body, the signature header or the secret. The
 * URL's provider and scope and GitHub's event and delivery headers are the sender's text: each is
 * escaped to one line and cut to a bound, and the token shapes {@see SecretScrubber} knows are
 * redacted. Any other secret a sender puts there is logged as it came.
 *
 * When the cache store cannot count, a stamp file in the state directory bounds the lines instead:
 * one per window for the whole install, saying so. When that fails too, nothing is written,
 * because nothing would bound how many lines an unauthenticated sender could cause.
 */
final class WebhookRefusal
{
    /** Lines written per limiter key in one window. */
    public const MAX_LINES = 10;

    public const WINDOW_SECONDS = 300;

    /** Holds the time of the last line written without the cache store. */
    public const STAMP_FILE = 'webhook-refusal-uncounted.stamp';

    private const SUPPRESSED_TTL_SECONDS = 86400;

    private const UNCOUNTED_NOTE = '. THE CACHE STORE FAILED (`cache_error`), so refusals cannot be counted: only one is logged per '.self::WINDOW_SECONDS.' seconds and all others are not, whatever their cause. Repair the cache store';

    /**
     * @param  array<string, int|string>  $detail  extra log context; never anything from the body
     */
    public static function respond(Request $request, WebhookRefusalCause|WebhookSecretFailure $cause, string $wireReason, int $status, array $detail = []): Response
    {
        self::record($request, $cause, $status, $detail);

        return PlainTextResponse::make($wireReason, $status);
    }

    /**
     * Queue the log line for a refusal whose response is built elsewhere.
     *
     * @param  array<string, int|string>  $detail  as for {@see self::respond()}
     */
    public static function record(Request $request, WebhookRefusalCause|WebhookSecretFailure $cause, int $status, array $detail = []): void
    {
        // No route is bound when the framework refuses first; the path still names the provider.
        $provider = self::stringOrNull($request->route('provider') ?? $request->segment(2));
        $scope = self::stringOrNull($request->query('b'));
        $detail = [
            'event' => self::stringOrNull($request->header('X-GitHub-Event')),
            'delivery' => self::stringOrNull($request->header('X-GitHub-Delivery')),
        ] + $detail;

        // The application keeps its terminating callbacks, so one that serves several requests
        // runs this again for each.
        $written = false;
        app()->terminating(function () use (&$written, $provider, $scope, $cause, $status, $detail): void {
            if (! $written) {
                $written = true;
                self::write($provider, $scope, $cause, $status, $detail);
            }
        });
    }

    /**
     * @param  array<string, int|string|null>  $detail
     */
    private static function write(?string $provider, ?string $scope, WebhookRefusalCause|WebhookSecretFailure $cause, int $status, array $detail): void
    {
        try {
            $cacheFault = null;
            try {
                $suppressed = self::admit(self::limiterKey($provider, $scope, $cause));
                if ($suppressed === null) {
                    return;
                }
            } catch (Throwable $e) {
                if (! self::claimStamp()) {
                    return;
                }
                $suppressed = null;
                $cacheFault = $e;
            }

            [$name, $explanation] = self::isHiddenSecret($provider, $scope, $cause)
                ? ['secret_not_visible', 'the user the receiver runs as cannot enter the directory that holds the webhook secrets, so it cannot tell whether this scope has one (the sender was told unknown_scope)']
                : [$cause->value, self::explain($cause)];

            $note = $cacheFault === null ? '' : self::UNCOUNTED_NOTE;

            FaultMarker::log("bridge receiver: {$status} {$name} — {$explanation}{$note}", array_map(self::printable(...), [
                'cause' => $name,
                'provider' => $provider,
                'scope' => $scope,
                ...$detail,
                'suppressed' => $suppressed,
            ]) + ($cacheFault === null ? [] : ['cache_error' => RedactedErrorText::note($cacheFault)]));
        } catch (Throwable) {
            // Neither the cache store nor the stamp file can bound the lines, so none is written.
        }
    }

    /**
     * The number of lines suppressed since the last one written, or null when this one is too.
     * Best effort: a store that does not count atomically can lose some.
     *
     * @throws Throwable when the cache store does not keep a count
     */
    private static function admit(string $key): ?int
    {
        $suppressedKey = $key.':suppressed';
        $limiter = self::limiter();
        $hits = $limiter->hit($key, self::WINDOW_SECONDS);

        if ($hits < 1) {
            throw new RuntimeException('the cache store keeps nothing (the `null` driver)');
        }
        if ($hits > self::MAX_LINES) {
            $limiter->hit($suppressedKey, self::SUPPRESSED_TTL_SECONDS);

            return null;
        }

        $suppressed = (int) $limiter->attempts($suppressedKey);
        if ($suppressed > 0) {
            $limiter->clear($suppressedKey);
        }

        return $suppressed;
    }

    /**
     * The framework's limiter over a store that outlives the request. An `array` store starts at
     * zero in every request, and a `failover` store can fall back to one without saying so, so a
     * failover store is replaced by its first member.
     */
    private static function limiter(): RateLimiter
    {
        $store = config('cache.limiter') ?? config('cache.default');
        while (config("cache.stores.{$store}.driver") === 'failover') {
            $store = config("cache.stores.{$store}.stores.0");
        }
        if (config("cache.stores.{$store}.driver") === 'array') {
            throw new RuntimeException('the `array` cache store keeps no count between requests');
        }

        return new RateLimiter(Cache::store($store));
    }

    /** Whether this refusal may write the one line per window that is allowed without a cache store. */
    private static function claimStamp(): bool
    {
        $path = BridgePaths::stateDir().'/'.self::STAMP_FILE;
        $claimed = false;
        BridgePaths::withLockIfFree($path, function () use ($path, &$claimed): void {
            $now = now()->getTimestamp();
            // abs(): a stamp left in the future by a clock that was set back must not hold for long.
            if (abs($now - (int) FileContents::read($path, 'webhook refusal stamp')) < self::WINDOW_SECONDS) {
                return;
            }
            BridgePaths::writeFileAtomic($path, (string) $now);
            $claimed = true;
        });

        return $claimed;
    }

    /**
     * Every part comes from a bounded set. The scope is in the key only where a secret file exists
     * for it, so one failing subscription does not use up another's lines and a sender who invents
     * scopes shares one key.
     */
    private static function limiterKey(?string $provider, ?string $scope, WebhookRefusalCause|WebhookSecretFailure $cause): string
    {
        $scopeHasSecretFile = in_array($cause, [
            WebhookSecretFailure::SecretPermsInsecure,
            WebhookSecretFailure::SecretUnreadable,
            WebhookSecretFailure::EmptySecretFile,
            WebhookRefusalCause::SigMismatch,
            WebhookRefusalCause::InvalidEnvelope,
            WebhookRefusalCause::ScopeMismatch,
        ], true);

        return implode(':', [
            'bridge-webhook-refusal',
            $cause->value,
            $provider !== null && WebhookAdapterFactory::supports($provider) ? $provider : '',
            $scopeHasSecretFile ? $scope : '',
        ]);
    }

    /** `unknown_scope` is also what the resolver answers for a path it was not allowed to look at. */
    private static function isHiddenSecret(?string $provider, ?string $scope, WebhookRefusalCause|WebhookSecretFailure $cause): bool
    {
        if ($cause !== WebhookSecretFailure::UnknownScope) {
            return false;
        }
        $path = WebhookSecretResolver::pathFor((string) $provider, (string) $scope);

        return $path !== null && SecretFile::state($path) === SecretFileState::NotVisible;
    }

    private static function printable(int|string|null $value): int|string|null
    {
        return is_string($value) ? UntrustedText::forOperator(SecretScrubber::text($value)) : $value;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function explain(WebhookRefusalCause|WebhookSecretFailure $cause): string
    {
        return match ($cause) {
            WebhookRefusalCause::PostMaxSizeExceeded => 'the delivery is larger than the web PHP\'s post_max_size, was refused unread and will not be retried by the sender (raise post_max_size, and BRIDGE_MAX_BODY_BYTES with it, to accept it)',
            WebhookRefusalCause::BodyTooLarge => 'the delivery was refused unread and will not be retried by the sender (raise BRIDGE_MAX_BODY_BYTES to accept it)',
            WebhookRefusalCause::InvalidProvider => 'the provider in the URL path is not a lowercase name (correct the webhook URL)',
            WebhookRefusalCause::UnknownProvider => 'this bridge has no adapter for the provider in the URL path (correct the webhook URL)',
            WebhookRefusalCause::InvalidScope => 'the ?b= scope in the URL is missing or malformed (correct the webhook URL)',
            WebhookRefusalCause::SigMismatch => 'the signature is missing, or was not made with this scope\'s secret (set the sender\'s webhook secret and this install\'s secret file to the same value)',
            WebhookRefusalCause::InvalidEnvelope => 'the signature is valid but the envelope is not (`detail` says what is wrong with it)',
            WebhookRefusalCause::ScopeMismatch => 'the signature is valid but the payload names another scope than ?b=, or none',
            WebhookSecretFailure::ConfigSecretDirMissing => 'bridge.secret_dir is not configured, so no delivery can be verified (set BRIDGE_SECRET_DIR or BRIDGE_DIR)',
            WebhookSecretFailure::ConfigSecretDirNotAbsolute => 'bridge.secret_dir is not an absolute path, so no delivery can be verified (correct BRIDGE_SECRET_DIR or BRIDGE_DIR)',
            WebhookSecretFailure::SecretPermsInsecure => 'this scope\'s secret file is readable by other users, so it is not trusted (chmod 600)',
            WebhookSecretFailure::UnknownScope => 'this install has no secret file for the scope (if it should have one: bridge:provision for a kanban board, bridge:init for a GitHub repository)',
            WebhookSecretFailure::SecretUnreadable => 'this scope\'s secret file exists, but the user the receiver runs as cannot read it (make that user its owner, mode 600; the sender was told unknown_scope)',
            WebhookSecretFailure::EmptySecretFile => 'this scope\'s secret file is empty',
        };
    }
}
