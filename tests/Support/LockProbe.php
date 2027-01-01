<?php

namespace Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * Asks whether an exclusive lock on a file is free, without waiting for it. A separate open file
 * description contends for `flock` exactly as another process would, so a test can probe, from
 * inside a callback, the lock its own process holds.
 */
final class LockProbe
{
    public static function isFree(string $path): bool
    {
        $handle = fopen($path, 'c+');
        Assert::assertNotFalse($handle, "the lock probe could not open {$path}");

        try {
            return flock($handle, LOCK_EX | LOCK_NB);
        } finally {
            fclose($handle);
        }
    }
}
