<?php

namespace Tests\Feature\Support;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Tests\Support\ArtisanSubprocess;
use Tests\Support\TempPath;
use Tests\TestCase;

/**
 * An `artisan` child started through {@see ArtisanSubprocess} takes no setting from the `.env` of
 * the checkout it runs in. Measured on the config that a real `config:cache` child resolves, in a
 * throwaway checkout whose `.env` holds a made-up marker for every setting; this checkout's own
 * `.env` is never involved.
 *
 * Bounds: a setting that the config casts to a number shows no marker, and neither does a name that
 * only other code reads with `getenv()`.
 */
class ArtisanSubprocessTest extends TestCase
{
    private const MARKER = 'marker-from-dotenv';

    private string $checkout;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->checkout = TempPath::unique('artisan-subprocess-checkout');
        $this->dir = $this->checkout.'/child';
        File::makeDirectory($this->dir, 0o700, recursive: true);
        $this->buildCheckoutWithMarkerDotenv();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->checkout);
        parent::tearDown();
    }

    public function test_no_setting_comes_from_the_dotenv_of_the_checkout(): void
    {
        [$exit, $stdout, $stderr] = ArtisanSubprocess::run(['config:cache'], $this->dir, checkout: $this->checkout);
        $this->assertSame(0, $exit, $stdout.$stderr);

        $this->assertSame([], $this->markedKeys(), 'these config keys took their value from the .env');

        $config = $this->cachedConfig();
        $this->assertSame('null', $config['logging.default']);
        $this->assertSame('null', $config['logging.deprecations.channel']);
        $this->assertSame('sqlite', $config['database.default']);
        $this->assertSame(':memory:', $config['database.connections.sqlite.database']);
        $this->assertSame('', $config['database.connections.sqlite.url']);
        $this->assertSame($this->dir, $config['bridge.config_dir']);
        $this->assertSame($this->dir, $config['bridge.secret_dir']);
        $this->assertSame($this->dir.'/state', $config['bridge.state_dir']);
    }

    /** The witness for the test above: the same child without the helper does read that `.env`. */
    public function test_the_same_child_without_the_helper_reads_that_dotenv(): void
    {
        exec(sprintf(
            'cd %s && env -i PATH=%s APP_CONFIG_CACHE=%s %s artisan config:cache 2>&1',
            escapeshellarg($this->checkout),
            escapeshellarg((string) getenv('PATH')),
            escapeshellarg($this->dir.ArtisanSubprocess::CONFIG_CACHE),
            escapeshellarg(PHP_BINARY),
        ), $output, $exit);
        $this->assertSame(0, $exit, implode("\n", $output));

        $marked = $this->markedKeys();
        foreach (['app.key', 'database.connections.mysql.password', 'mail.mailers.smtp.password', 'bridge.secret_dir'] as $key) {
            $this->assertContains($key, $marked);
        }
    }

    /**
     * `artisan` and `bootstrap/app.php` are copied because they take the checkout from their own
     * place; links do for the rest.
     */
    private function buildCheckoutWithMarkerDotenv(): void
    {
        File::makeDirectory($this->checkout.'/bootstrap/cache', recursive: true);
        foreach (['artisan', 'bootstrap/app.php', 'bootstrap/providers.php'] as $file) {
            File::copy(base_path($file), $this->checkout.'/'.$file);
        }
        foreach (['app', 'composer.json', 'config', 'routes', 'vendor'] as $entry) {
            symlink(base_path($entry), $this->checkout.'/'.$entry);
        }

        File::put($this->checkout.'/.env', implode('', array_map(
            static fn (string $name): string => $name.'='.self::MARKER."\n",
            $this->settingNames(),
        )));
    }

    /**
     * Every upper-case string literal in a config file: on purpose not the helper's own list, so
     * that a way of reading a setting which the helper does not know leaves a marker behind.
     *
     * @return list<string>
     */
    private function settingNames(): array
    {
        $names = [];
        foreach ([...File::files(base_path('config')), ...File::files(base_path('vendor/laravel/framework/config'))] as $file) {
            preg_match_all('/[\'"]([A-Z][A-Z0-9_]+)[\'"]/', $file->getContents(), $matches);
            array_push($names, ...$matches[1]);
        }

        return array_values(array_unique($names));
    }

    /** @return array<string, mixed> */
    private function cachedConfig(): array
    {
        return Arr::dot(require $this->dir.ArtisanSubprocess::CONFIG_CACHE);
    }

    /** @return list<string> the config keys whose value holds the marker */
    private function markedKeys(): array
    {
        return array_keys(array_filter(
            $this->cachedConfig(),
            static fn (mixed $value): bool => is_string($value) && str_contains($value, self::MARKER),
        ));
    }
}
