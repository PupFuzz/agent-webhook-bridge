<?php

namespace Tests\Feature\Support;

use App\Bridge\Exceptions\InsecureSecretPermsException;
use App\Bridge\Exceptions\UnreadableSecretException;
use App\Bridge\Support\SecretFile;
use App\Bridge\Support\SecretFileState;
use Tests\Support\MakesFilesUnreadable;
use Tests\TestCase;

class SecretFileTest extends TestCase
{
    use MakesFilesUnreadable;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = tempnam(sys_get_temp_dir(), 'secf');   // tempnam → 0600
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    public function test_is_insecure_false_for_0600(): void
    {
        file_put_contents($this->path, 'x');
        chmod($this->path, 0o600);
        $this->assertFalse(SecretFile::isInsecure($this->path));
    }

    public function test_is_insecure_true_for_group_or_world_readable(): void
    {
        file_put_contents($this->path, 'x');
        chmod($this->path, 0o640);
        $this->assertTrue(SecretFile::isInsecure($this->path));
        chmod($this->path, 0o644);
        $this->assertTrue(SecretFile::isInsecure($this->path));
        chmod($this->path, 0o604);
        $this->assertTrue(SecretFile::isInsecure($this->path));
    }

    public function test_is_insecure_false_for_missing_file(): void
    {
        // A missing secret is the caller's concern (unknown_scope / skip), never
        // converted into "insecure".
        $this->assertFalse(SecretFile::isInsecure('/nonexistent/'.uniqid()));
    }

    public function test_state_names_each_state_of_the_file(): void
    {
        $this->assertSame(SecretFileState::Missing, SecretFile::state($this->path.'-absent'));
        $this->assertSame(SecretFileState::Usable, SecretFile::state($this->path));
        chmod($this->path, 0o640);
        $this->assertSame(SecretFileState::Insecure, SecretFile::state($this->path));
        $this->makeUnreadable($this->path);
        $this->assertSame(SecretFileState::Unreadable, SecretFile::state($this->path));
    }

    /** Insecure wins, as it does in {@see SecretFile::read()}: 0040 is both. */
    public function test_state_of_an_insecure_file_this_user_cannot_read_is_insecure(): void
    {
        $this->makeUnreadable($this->path);
        chmod($this->path, 0o040);

        $this->assertSame(SecretFileState::Insecure, SecretFile::state($this->path));
    }

    public function test_state_under_an_untraversable_directory_is_not_visible(): void
    {
        $dir = $this->path.'-dir';
        mkdir($dir);
        touch($dir.'/secret');
        chmod($dir, 0);

        try {
            $this->assertFalse(is_file($dir.'/secret'), 'this user traverses a mode 0000 directory — run the suite as a non-root user');
            $this->assertSame(SecretFileState::NotVisible, SecretFile::state($dir.'/secret'));
        } finally {
            chmod($dir, 0o700);
            unlink($dir.'/secret');
            rmdir($dir);
        }
    }

    public function test_read_returns_trimmed_for_0600(): void
    {
        file_put_contents($this->path, "  tok\n");
        chmod($this->path, 0o600);
        $this->assertSame('tok', SecretFile::read($this->path));
    }

    public function test_read_null_for_missing_or_blank(): void
    {
        $this->assertNull(SecretFile::read('/nonexistent/'.uniqid()));
        file_put_contents($this->path, "   \n");
        chmod($this->path, 0o600);
        $this->assertNull(SecretFile::read($this->path));
    }

    public function test_read_throws_on_insecure_perms(): void
    {
        file_put_contents($this->path, 'super-secret-value');
        chmod($this->path, 0o644);
        $this->expectException(InsecureSecretPermsException::class);
        SecretFile::read($this->path);
    }

    /**
     * THE THIRD OUTCOME (card#5778). Present, owner-only, and unreadable by this process
     * is a state BOTH pre-gates a caller reaches for pass in: `is_file()` is true and
     * `isInsecure()` is false, because 0000 has no group/world bit. It used to surface as
     * an undocumented `ErrorException`.
     */
    public function test_read_throws_when_present_but_unreadable_by_this_process(): void
    {
        file_put_contents($this->path, 'super-secret-value');
        chmod($this->path, 0o000);
        $this->skipIfStillReadable();

        // Pinned, not assumed: if either of these flipped, the test would be exercising a
        // different state than the one the callers get caught by.
        $this->assertTrue(is_file($this->path), 'precondition: the file is present');
        $this->assertFalse(SecretFile::isInsecure($this->path), 'precondition: 0000 passes the perms gate');

        $this->expectException(UnreadableSecretException::class);
        SecretFile::read($this->path);
    }

    public function test_unreadable_message_carries_path_never_value(): void
    {
        file_put_contents($this->path, 'super-secret-value');
        chmod($this->path, 0o000);
        $this->skipIfStillReadable();

        try {
            SecretFile::read($this->path);
            $this->fail('expected UnreadableSecretException');
        } catch (UnreadableSecretException $e) {
            $this->assertStringContainsString($this->path, $e->getMessage());
            $this->assertStringNotContainsString('super-secret-value', $e->getMessage());
        }
    }

    /**
     * Root reads through mode bits, so on a root runner the state above is not reachable
     * and the assertions would pass vacuously. Skip loudly instead — a test that cannot
     * fail must not report as a pass. CI runs as a non-root user, so this is a local /
     * container guard, not the normal path.
     */
    private function skipIfStillReadable(): void
    {
        clearstatcache(true, $this->path);
        if (is_readable($this->path)) {
            $this->markTestSkipped('this process reads through mode 0000 (running as root?) — the unreadable state is not reachable here');
        }
    }

    public function test_perms_message_carries_path_never_value(): void
    {
        file_put_contents($this->path, 'super-secret-value');
        chmod($this->path, 0o640);
        try {
            SecretFile::read($this->path);
            $this->fail('expected InsecureSecretPermsException');
        } catch (InsecureSecretPermsException $e) {
            $this->assertStringContainsString($this->path, $e->getMessage());
            $this->assertStringNotContainsString('super-secret-value', $e->getMessage());
        }
    }
}
