<?php

namespace Tests\Support;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Assert;

/**
 * Runs a real `php artisan` child process to its end, cut off from the checkout's settings.
 *
 * ⛔ A child loads the `.env` of its checkout, and nothing set in this process reaches it: on a
 * deployed checkout it would work on the live install. Laravel never overwrites a variable that the
 * process already has, an empty one included, so the child gets every setting a config file reads.
 * Its config cache path keeps it off a live `bootstrap/cache/config.php` as well. Empty is not
 * unset: `bridge:check` reports some settings as wrong or off in such a child.
 */
final class ArtisanSubprocess
{
    public const CONFIG_CACHE = '/config-cache.php';

    /** The settings that need an entry of their own. Every other one a config file reads is passed empty. */
    private const SETTINGS = [
        'APP_ENV' => 'production',
        'CACHE_STORE' => 'array',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => ':memory:',
        // Quoted: Laravel reads a bare `null` as no channel, and logs to the checkout's storage/.
        'LOG_CHANNEL' => '"null"',
        'LOG_DEPRECATIONS_CHANNEL' => '"null"',
        // App code reads these three with getenv(), so no config file names them.
        'BRIDGE_TOOLS_SSH_KEY' => '',
        'COORD_CONFIG' => '',
        'GH_TOKEN' => '',
    ];

    /**
     * @param  string  $dir  the calling test's own directory: the child's home and bridge directory
     * @param  array<string, string>  $env  variables to add or set differently
     * @return array{int, string, string} [exit code, stdout, stderr]
     */
    public static function run(
        array $args,
        string $dir,
        array $env = [],
        string $stdin = '',
        array $phpFlags = [],
        ?string $checkout = null,
    ): array {
        $checkout ??= base_path();
        $variables = $env + self::environment($dir);

        $process = proc_open(
            [PHP_BINARY, ...$phpFlags, $checkout.'/artisan', ...$args],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $checkout,
            // `NAME=value` strings, because proc_open() silently drops an empty value from a
            // name => value array, and the `.env` would then supply it.
            array_map(
                static fn (string $name, string $value): string => $name.'='.$value,
                array_keys($variables),
                $variables,
            ),
        );
        Assert::assertIsResource($process, 'could not start the artisan subprocess');

        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    /** @return array<string, string> */
    private static function environment(string $dir): array
    {
        return [
            'PATH' => (string) getenv('PATH'),
            'HOME' => $dir,
            'APP_CONFIG_CACHE' => $dir.self::CONFIG_CACHE,
            'BRIDGE_DIR' => $dir,
            'BRIDGE_CONFIG_DIR' => $dir,
            'BRIDGE_SECRET_DIR' => $dir,
            'BRIDGE_STATE_DIR' => $dir.'/state',
        ] + self::SETTINGS + array_fill_keys(self::settingNames(), '');
    }

    /** @return list<string> */
    private static function settingNames(): array
    {
        $names = [];
        // Laravel merges the framework's own config files under those of this app.
        foreach ([...File::files(base_path('config')), ...File::files(base_path('vendor/laravel/framework/config'))] as $file) {
            preg_match_all('/\b(?:env|BoolEnv::get)\(\s*[\'"](\w+)[\'"]/', $file->getContents(), $matches);
            array_push($names, ...$matches[1]);
        }

        return $names;
    }
}
