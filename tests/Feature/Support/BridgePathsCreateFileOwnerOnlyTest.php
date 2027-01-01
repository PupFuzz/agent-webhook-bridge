<?php

namespace Tests\Feature\Support;

use App\Bridge\Support\BridgePaths;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\Support\TempPath;
use Tests\TestCase;

class BridgePathsCreateFileOwnerOnlyTest extends TestCase
{
    private string $dir;

    private int $umask;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = TempPath::unique('bp-create');
        // The loosest umask: a mode that comes out right here was set, not inherited.
        $this->umask = umask(0);
    }

    protected function tearDown(): void
    {
        umask($this->umask);
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** @return list<string> */
    private function entries(): array
    {
        return array_values(array_diff(scandir($this->dir), ['.', '..']));
    }

    private static function mode(string $path): int
    {
        clearstatcache();

        return fileperms($path) & 0o777;
    }

    public function test_the_file_is_owner_only_and_unpublished_when_its_content_is_produced(): void
    {
        $seen = [];

        $created = BridgePaths::createFileOwnerOnly($this->dir.'/secret', function () use (&$seen): string {
            foreach ($this->entries() as $name) {
                $seen[$name] = [self::mode($this->dir.'/'.$name), filesize($this->dir.'/'.$name)];
            }

            return 'content';
        });

        $this->assertTrue($created);
        $this->assertCount(1, $seen, 'exactly one file waits for the content');
        $this->assertArrayNotHasKey('secret', $seen);
        $this->assertSame([0o600, 0], array_values($seen)[0]);
    }

    public function test_the_published_file_and_a_new_directory_are_owner_only(): void
    {
        BridgePaths::createFileOwnerOnly($this->dir.'/github/secret', fn (): string => 'content');

        $this->assertSame('content', file_get_contents($this->dir.'/github/secret'));
        $this->assertSame(0o600, self::mode($this->dir.'/github/secret'));
        $this->assertSame(0o700, self::mode($this->dir.'/github'));
        $this->assertSame(['.', '..', 'secret'], scandir($this->dir.'/github'), 'no temp file is left');
    }

    public function test_an_existing_file_is_never_replaced(): void
    {
        mkdir($this->dir, 0o700);
        file_put_contents($this->dir.'/secret', 'the first value');
        touch($this->dir.'/secret', 1_000_000);
        clearstatcache();
        $before = stat($this->dir.'/secret');

        $this->assertFalse(BridgePaths::createFileOwnerOnly($this->dir.'/secret', fn (): string => 'another'));

        clearstatcache();
        $after = stat($this->dir.'/secret');
        $this->assertSame('the first value', file_get_contents($this->dir.'/secret'));
        $this->assertSame([$before['ino'], $before['mtime']], [$after['ino'], $after['mtime']]);
        $this->assertSame(['secret'], $this->entries());
    }

    public function test_a_dangling_link_counts_as_taken_and_is_not_written_through(): void
    {
        mkdir($this->dir, 0o700);
        symlink($this->dir.'/elsewhere', $this->dir.'/secret');

        $this->assertFalse(BridgePaths::createFileOwnerOnly($this->dir.'/secret', fn (): string => 'content'));

        $this->assertSame(['secret'], $this->entries());
        $this->assertTrue(is_link($this->dir.'/secret'));
    }

    public function test_a_failure_while_the_content_is_produced_leaves_nothing(): void
    {
        try {
            BridgePaths::createFileOwnerOnly($this->dir.'/secret', fn (): string => throw new RuntimeException('no entropy'));
            $this->fail('the failure must reach the caller');
        } catch (RuntimeException $e) {
            $this->assertSame('no entropy', $e->getMessage());
        }

        $this->assertSame([], $this->entries());
    }

    public function test_a_name_that_cannot_be_created_throws_with_the_reason_and_without_the_content(): void
    {
        try {
            BridgePaths::createFileOwnerOnly($this->dir.'/'.str_repeat('n', 256), fn (): string => 'the-content');
            $this->fail('a name that is not taken and cannot be created is a failure, not "already there"');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('File name too long', $e->getMessage());
            $this->assertStringNotContainsString('the-content', $e->getMessage());
        }

        $this->assertSame([], $this->entries());
    }

    public function test_a_directory_reached_through_a_link_works(): void
    {
        mkdir($this->dir.'/real', 0o700, true);
        symlink($this->dir.'/real', $this->dir.'/link');

        $this->assertTrue(BridgePaths::createFileOwnerOnly($this->dir.'/link/secret', fn (): string => 'content'));

        $this->assertSame('content', file_get_contents($this->dir.'/real/secret'));
        $this->assertSame(0o600, self::mode($this->dir.'/real/secret'));
    }
}
