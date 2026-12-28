<?php

namespace App\Bridge\Support;

use App\Bridge\Exceptions\InsecureSecretPermsException;

/**
 * The one place the SSH-style `mode & 0o077` perms gate for an at-rest secret
 * file lives (DL-010). DL-008 established that a group/world-readable secret on
 * a multi-tenant host is no boundary at all — a co-tenant who can *read* the
 * HMAC secret forges signed webhooks, and one who can read an API/writeback
 * token writes directly upstream. The provisioner *writes* 0600, but nothing
 * *enforced* it on read (a cp/umask accident leaves a token 0644), and the
 * check was applied only to the lower-value channel token. This unifies it:
 * every secret reader consults the same predicate, fail-closed.
 *
 * Callers map the failure to their own surface:
 *  - HMAC receiver (VerifyHmacSignature) — isInsecure() → 500 secret_perms_insecure
 *  - API/writeback token (bridge:provision) — read() throws → command error
 *  - channel token (ChannelToken) — isInsecure() → ChannelTokenException (DL-008 contract)
 */
final class SecretFile
{
    /**
     * True when the file exists and is group/world-readable. A missing file is
     * NOT insecure (returns false) — the caller decides what an absent secret
     * means (unknown_scope / skip / throw), so this gate never converts
     * "absent" into "insecure".
     */
    public static function isInsecure(string $path): bool
    {
        if (! is_file($path)) {
            return false;
        }
        // Read live perms, not a cached stat: a fail-closed security gate must
        // reflect the file's current mode. PHP's per-process stat cache persists
        // across FPM requests, so a worker that cached the old mode could keep
        // trusting a since-loosened secret (or rejecting a since-fixed one).
        clearstatcache(true, $path);
        $perms = @fileperms($path);

        return $perms !== false && ($perms & 0o077) !== 0;
    }

    /**
     * The one classification for a check that reports on a secret file it does not read.
     *
     * Insecure is asked before readable because that is the order {@see self::read()} and
     * the receiver apply, so a file that is both is reported as the fault they stop on.
     * Readability is a real open: `is_readable()` answers for the real uid (see
     * {@see FileContents}).
     */
    public static function state(string $path): SecretFileState
    {
        if (! is_file($path)) {
            return PathVisibility::ancestorIsTraversable($path) ? SecretFileState::Missing : SecretFileState::NotVisible;
        }
        if (self::isInsecure($path)) {
            return SecretFileState::Insecure;
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return SecretFileState::Unreadable;
        }
        fclose($handle);

        return SecretFileState::Usable;
    }

    /**
     * Perms-enforced trimmed read for the general secret/token case. THREE outcomes,
     * and the third is the one a caller forgets (card#5778):
     *  - null when the file is absent or blank (caller decides whether that is fatal);
     *  - throws InsecureSecretPermsException when it is present but group/world-readable;
     *  - throws UnreadableSecretException when it is present and THIS process could not
     *    read it — which is NOT the same claim as either of the others, and is not a
     *    claim about any other reader (see that exception's docblock).
     *
     * Neither pre-gate a caller reaches for defends against the third: `is_file()` is
     * true and `isInsecure()` is false on a 0600 secret owned by another OS user, the
     * exact state correct provisioning produces on the same-box topology (DL-227).
     *
     * Trimming stays in TokenFile (the single trim primitive, DL-008) so the "how is it
     * trimmed" edge can't drift; the unreadable classification lives there too, at the
     * open that actually fails.
     */
    public static function read(string $path): ?string
    {
        if (self::isInsecure($path)) {
            throw new InsecureSecretPermsException(self::permsMessage($path));
        }

        return TokenFile::readTrimmed($path);
    }

    public static function permsMessage(string $path): string
    {
        return self::permsFault($path).' — chmod 600';
    }

    public static function permsRemedy(string $path): string
    {
        return 'chmod 600 '.PastedSecretShape::displayPathSetting($path);
    }

    /** What {@see self::permsMessage()} reports, without its fix. */
    public static function permsFault(string $path): string
    {
        $perms = @fileperms($path);

        return sprintf(
            'secret file at %s is group/world-readable (mode %04o)',
            PastedSecretShape::displayPathSetting($path),
            $perms === false ? 0 : ($perms & 0o777),
        );
    }

    /**
     * The {@see SecretFileState::Unreadable} counterpart of {@see self::permsMessage()}.
     */
    public static function unreadableMessage(string $path, string $reader): string
    {
        return self::unreadableFault($path).' — '.self::unreadableRemedy($reader);
    }

    public static function unreadableFault(string $path): string
    {
        return 'secret file at '.PastedSecretShape::displayPathSetting($path).' exists but the user running bridge:check cannot read it';
    }

    /**
     * @param  string  $reader  the user who has to be able to read the file, as a noun phrase.
     *                          It differs per secret, and naming the wrong one would have the
     *                          operator give the file to a user who never reads it.
     */
    public static function unreadableRemedy(string $reader): string
    {
        return "make {$reader} its owner (chown) with mode 600, or, if it already is, re-run bridge:check as that user";
    }
}
