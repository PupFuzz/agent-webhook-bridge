<?php

namespace Tests\Unit\Support;

use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Support\PathHelper;
use App\Bridge\Support\ProcessIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FixedHomeProcessIdentity;
use Tests\TestCase;

class PathHelperExpandUserTest extends TestCase
{
    private string|false $home;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('posix_getpwuid') || ! function_exists('posix_geteuid')) {
            $this->markTestSkipped('needs the posix extension to know the effective user\'s home');
        }
        $this->home = getenv('HOME');
    }

    protected function tearDown(): void
    {
        putenv($this->home === false ? 'HOME' : 'HOME='.$this->home);
        parent::tearDown();
    }

    private static function passwdHome(): string
    {
        $pw = posix_getpwuid(posix_geteuid());
        self::assertIsArray($pw);

        return $pw['dir'];
    }

    public function test_a_home_that_names_another_directory_is_not_what_tilde_expands_to(): void
    {
        putenv('HOME=/nonexistent/elsewhere');

        $this->assertSame(self::passwdHome().'/.config/coord/github-pat', PathHelper::expandUser('~/.config/coord/github-pat', 'BRIDGE_GITHUB_TOKEN_PATH'));
    }

    public function test_a_process_with_no_home_still_expands_tilde_to_the_effective_users_home(): void
    {
        putenv('HOME');

        $this->assertSame(self::passwdHome().'/.config/coord/github-pat', PathHelper::expandUser('~/.config/coord/github-pat', 'BRIDGE_GITHUB_TOKEN_PATH'));
        $this->assertSame(self::passwdHome(), PathHelper::expandUser('~', 'BRIDGE_GITHUB_TOKEN_PATH'));
    }

    public function test_home_is_the_fallback_when_the_account_database_gives_no_home(): void
    {
        $this->app->instance(ProcessIdentity::class, new FixedHomeProcessIdentity(null));
        putenv('HOME=/home/from-env');

        $this->assertSame('/home/from-env/x', PathHelper::expandUser('~/x', 'S'));
    }

    public function test_no_home_from_either_source_throws_naming_the_setting(): void
    {
        $this->app->instance(ProcessIdentity::class, new FixedHomeProcessIdentity(null));
        putenv('HOME');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessageMatches('/^BRIDGE_GITHUB_TOKEN_PATH starts with `~`.*gives uid \d+ no home directory and HOME is unset/');
        PathHelper::expandUser('~/x', 'BRIDGE_GITHUB_TOKEN_PATH');
    }

    /** @return array<string, array{string}> */
    public static function untouched(): array
    {
        return [
            'absolute' => ['/etc/x'],
            'relative' => ['x/~/y'],
            'another user' => ['~root/x'],
            'tilde not followed by a slash' => ['~x'],
        ];
    }

    #[DataProvider('untouched')]
    public function test_a_path_without_a_leading_tilde_slash_is_returned_unchanged_even_with_no_home(string $path): void
    {
        $this->app->instance(ProcessIdentity::class, new FixedHomeProcessIdentity(null));
        putenv('HOME');

        $this->assertSame($path, PathHelper::expandUser($path, 'S'));
    }
}
