<?php

namespace App\Bridge\Http;

use App\Bridge\Adapters\WebhookAdapterFactory;
use App\Bridge\Support\FaultMarker;
use App\Bridge\Support\SecretFile;
use App\Bridge\Support\SecretFileState;
use App\Bridge\Support\SecretScrubber;
use App\Bridge\Support\UntrustedText;
use App\Bridge\Support\WebhookSecretFailure;
use App\Bridge\Support\WebhookSecretResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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
 * redacted, escaped to one line and cut to a bound.
 *
 * ⚠ When the cache store cannot count, the line is dropped: without a count nothing bounds how
 * many lines an unauthenticated sender could write.
 */
final class WebhookRefusal
{
    /** Lines written per limiter key in one window. */
    public const MAX_LINES = 10;

    public const WINDOW_SECONDS = 300;

    private const SUPPRESSED_TTL_SECONDS = 86400;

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
        $provider = $request->route('provider') ?? $request->segment(2);
        $provider = is_string($provider) ? $provider : null;
        $scope = $request->query('b');
        $scope = is_string($scope) ? $scope : null;
        $sender = ['event' => $request->header('X-GitHub-Event'), 'delivery' => $request->header('X-GitHub-Delivery')];

        // The application keeps its terminating callbacks, so one that serves several requests
        // runs this again for each.
        $written = false;
        app()->terminating(function () use (&$written, $provider, $scope, $sender, $cause, $status, $detail): void {
            if (! $written) {
                $written = true;
                self::write($provider, $scope, $sender, $cause, $status, $detail);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $sender
     * @param  array<string, int|string>  $detail
     */
    private static function write(?string $provider, ?string $scope, array $sender, WebhookRefusalCause|WebhookSecretFailure $cause, int $status, array $detail): void
    {
        try {
            $suppressed = self::admit(self::limiterKey($provider, $scope, $cause));
            if ($suppressed === null) {
                return;
            }

            [$name, $explanation] = self::isHiddenSecret($provider, $scope, $cause)
                ? ['secret_not_visible', 'the user the receiver runs as cannot enter the directory that holds the webhook secrets, so it cannot tell whether this scope has one (the sender was told unknown_scope)']
                : [$cause->value, self::explain($cause)];

            FaultMarker::log("bridge receiver: {$status} {$name} — {$explanation}", array_map(self::printable(...), [
                'cause' => $name,
                'provider' => $provider,
                'scope' => $scope,
                ...$sender,
                ...$detail,
                'suppressed' => $suppressed,
            ]));
        } catch (Throwable) {
            // The cache store failed. The class docblock says why nothing is written then.
        }
    }

    /**
     * The number of lines suppressed since the last one written, or null when this one is too.
     * Best effort: a store that does not count atomically can lose some.
     */
    private static function admit(string $key): ?int
    {
        $suppressedKey = $key.':suppressed';
        $hits = RateLimiter::hit($key, self::WINDOW_SECONDS);

        // Below 1 the store did not keep the count (the `null` driver).
        if ($hits < 1) {
            return null;
        }
        if ($hits > self::MAX_LINES) {
            RateLimiter::hit($suppressedKey, self::SUPPRESSED_TTL_SECONDS);

            return null;
        }

        $suppressed = (int) RateLimiter::attempts($suppressedKey);
        if ($suppressed > 0) {
            RateLimiter::clear($suppressedKey);
        }

        return $suppressed;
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

    private static function printable(mixed $value): int|string|null
    {
        return match (true) {
            is_int($value) => $value,
            is_string($value) => UntrustedText::forOperator(SecretScrubber::text($value)),
            default => null,
        };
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
            WebhookSecretFailure::UnknownScope => 'this install has no secret file for the scope (run bridge:provision if it should have one)',
            WebhookSecretFailure::SecretUnreadable => 'this scope\'s secret file exists, but the user the receiver runs as cannot read it (make that user its owner, mode 600; the sender was told unknown_scope)',
            WebhookSecretFailure::EmptySecretFile => 'this scope\'s secret file is empty',
        };
    }
}
