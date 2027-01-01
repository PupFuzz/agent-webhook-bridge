<?php

namespace Tests\Feature\Config;

use Illuminate\Support\Facades\File;
use Tests\Support\ArtisanSubprocess;
use Tests\Support\TempPath;
use Tests\TestCase;

/**
 * An unreadable on/off value is reported by `bridge:check` on a `config:cache`d install
 * (card#11029), measured on two real `php artisan` subprocesses: `config:cache` writes a cache
 * file, then `bridge:check` boots from it.
 *
 * ⭐ THE LIVE ENVIRONMENT AT CHECK TIME DISAGREES WITH THE CACHE ON PURPOSE, both ways. A cached
 * install never loads its `.env`, so the value it runs with is the one frozen into the cache, and
 * that is the value the leg must report: cache `nope` and check under `on` → reported; cache `on`
 * and check under `nope` → not reported. A leg that re-read the live environment would pass
 * neither.
 *
 * {@see ArtisanSubprocess} keeps both children off the checkout's `.env` and writes the cache to
 * this test's own directory, never `bootstrap/cache/`. `bridge:check` on that bare install fails
 * for other reasons too; only the flag line and its absence are asserted.
 */
class BoolEnvConfigCacheTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = TempPath::unique('bool-env-config-cache');
        mkdir($this->dir, 0o700);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_the_cached_unreadable_value_is_reported_whatever_the_live_env_says(): void
    {
        $this->cacheConfigWith('nope');

        [$exit, $out] = $this->runArtisan(['bridge:check'], 'on');

        $this->assertStringContainsString("FAIL: BRIDGE_SPAWN_ENABLED='nope' is not an on/off value", $out);
        $this->assertNotSame(0, $exit);
    }

    public function test_a_cached_readable_value_is_not_reported_whatever_the_live_env_says(): void
    {
        $this->cacheConfigWith('on');

        [, $out] = $this->runArtisan(['bridge:check'], 'nope');

        // The witness that the check RAN and rendered: the install-suffix leg always prints.
        $this->assertStringContainsString('install-suffix DSN check', $out);
        $this->assertStringNotContainsString('BRIDGE_SPAWN_ENABLED', $out);
    }

    private function cacheConfigWith(string $value): void
    {
        [$exit, $out] = $this->runArtisan(['config:cache'], $value);

        $this->assertSame(0, $exit, "config:cache failed:\n{$out}");
        $this->assertFileExists($this->dir.ArtisanSubprocess::CONFIG_CACHE);
    }

    /**
     * @param  list<string>  $args
     * @return array{int, string} [exit code, stdout + stderr]
     */
    private function runArtisan(array $args, string $spawnEnabled): array
    {
        [$exit, $stdout, $stderr] = ArtisanSubprocess::run($args, $this->dir, ['BRIDGE_SPAWN_ENABLED' => $spawnEnabled]);

        return [$exit, $stdout.$stderr];
    }
}
