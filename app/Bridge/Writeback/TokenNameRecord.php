<?php

namespace App\Bridge\Writeback;

use App\Bridge\Support\ProcessIdentity;
use SensitiveParameter;

/**
 * The name recorded for a token file, read from the file `<token file>.name` beside it.
 *
 * The coordination framework owns the format and writes the record: `plugins/coord/docs/TOKENS.md`
 * § The token name record, version 1. This class is the bridge's whole knowledge of it. A record
 * only names a token: whatever is wrong with one is a phrase to print, never a fault of the token
 * file, so nothing here throws.
 */
final class TokenNameRecord
{
    private const VERSION = 1;

    private const MAX_BYTES = 512;

    private const MAX_NAME_LENGTH = 40;

    private const ABSENT = 'UNNAMED';

    private const UNREADABLE = 'UNNAMED (record not readable)';

    private const REFUSED = 'UNNAMED (record refused)';

    private const MALFORMED = 'UNNAMED (record malformed)';

    private const OTHER_TOKEN = 'UNNAMED (record is for another token)';

    /**
     * The token's recorded name, or `UNNAMED` with the reason. Safe to print: a name has passed the
     * format's character rule, and no other text of the record is returned.
     *
     * @param  string  $tokenFile  the path the token was read from; its symlinks are followed here
     * @param  string  $token  the trimmed token read from it
     */
    public static function describe(string $tokenFile, #[SensitiveParameter] string $token): string
    {
        clearstatcache(true);
        $file = realpath($tokenFile);
        if ($file === false || @lstat($file.'.name') === false) {
            return self::ABSENT;
        }
        // Asked before the open, because opening a device can act on it.
        if (! is_file($file.'.name')) {
            return self::UNREADABLE;
        }
        // `n` is O_NONBLOCK: a FIFO put there after the check above cannot hang the open.
        $handle = @fopen($file.'.name', 'rbn');
        if ($handle === false) {
            return self::UNREADABLE;
        }
        $stat = fstat($handle);
        $raw = (string) @stream_get_contents($handle, self::MAX_BYTES + 1);
        fclose($handle);

        if ($stat === false || $stat['uid'] !== app(ProcessIdentity::class)->ownerOf($file) || ($stat['mode'] & 0o077) !== 0) {
            return self::REFUSED;
        }

        return strlen($raw) > self::MAX_BYTES ? self::MALFORMED : self::nameIn($raw, $token);
    }

    private static function nameIn(string $raw, #[SensitiveParameter] string $token): string
    {
        // A JSON list decodes to an array too, and is refused below because it has no `version`.
        $record = json_decode($raw, true);
        $version = is_array($record) ? ($record['version'] ?? null) : null;
        if (! is_int($version)) {
            return self::MALFORMED;
        }
        if ($version !== self::VERSION) {
            return "UNNAMED (record version {$version})";
        }
        $name = $record['name'] ?? null;
        $fingerprint = $record['fp'] ?? null;
        if (! is_string($name) || strlen($name) > self::MAX_NAME_LENGTH || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $name) !== 1
            || ! is_string($fingerprint) || preg_match('/\Asha256:[0-9a-f]{8}\z/', $fingerprint) !== 1) {
            return self::MALFORMED;
        }

        return $fingerprint === 'sha256:'.substr(hash('sha256', $token), 0, 8) ? $name : self::OTHER_TOKEN;
    }
}
