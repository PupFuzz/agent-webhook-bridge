<?php

namespace Tests\Support;

/**
 * Puts a file into the "present, not insecure, this user cannot read it" state that a 0600
 * file owned by another user is in — a suite cannot `chown`.
 *
 * It fails rather than skips where the state cannot be made (a root run), so a run that did
 * not measure the state is never green.
 */
trait MakesFilesUnreadable
{
    protected function makeUnreadable(string $path): void
    {
        $this->assertTrue(chmod($path, 0));
        $this->assertFalse(@fopen($path, 'rb'), "this user reads {$path} through mode 0000, so the unreadable state cannot be made here — run the suite as a non-root user");
    }
}
