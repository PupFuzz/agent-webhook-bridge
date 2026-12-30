<?php

namespace Tests\Feature\Console\Check;

use App\Bridge\Exceptions\StateDirNotConfiguredException;
use App\Bridge\Support\BridgePaths;
use App\Console\Commands\Bridge\CheckCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CheckGolden\BootsGoldenInstall;
use Tests\Support\CheckGolden\GoldenInstall;
use Tests\TestCase;

/**
 * `bridge:check` on an install whose directory settings are missing: the run ends, names the
 * setting, says which checks could not look, and still runs the others.
 *
 * The directory settings go through `config/bridge.php` itself, because which `BRIDGE_*` line
 * stands in for which other one is decided there.
 */
class MissingDirectorySettingsTest extends TestCase
{
    use BootsGoldenInstall;
    use RefreshDatabase;

    private const SETTINGS = ['BRIDGE_DIR', 'BRIDGE_CONFIG_DIR', 'BRIDGE_SECRET_DIR', 'BRIDGE_STATE_DIR'];

    private const NO_STATE_DIR = 'reads the state directory of the bridge, and none is configured';

    protected function tearDown(): void
    {
        $this->tearDownGoldenInstall();
        parent::tearDown();
    }

    /** @return array<string, array{array<string, string>}> */
    public static function noDirectoryAtAll(): array
    {
        return [
            'the lines are absent' => [[]],
            'the lines are blank' => [array_fill_keys(self::SETTINGS, '')],
        ];
    }

    /** @param  array<string, string>  $env */
    #[DataProvider('noDirectoryAtAll')]
    public function test_with_no_directory_configured_the_run_names_the_setting_and_goes_on(array $env): void
    {
        $this->bootWith($env);

        [$exit, $doc] = $this->runJson();

        $this->assertSame(1, $exit);
        $config = $this->findingsOf($doc, 'install.config_dir');
        $this->assertSame(['fail'], array_column($config, 'severity'));
        $this->assertStringContainsString('set BRIDGE_DIR in .env', $config[0]['remedy']);

        $limits = $this->findingsOf($doc, 'install.receiver_post_max_size');
        $this->assertSame(['unvalidated'], array_column($limits, 'severity'));
        $this->assertStringContainsString(self::NO_STATE_DIR, $limits[0]['summary']);
        $this->assertStringContainsString('"bridge.config_dir (BRIDGE_CONFIG_DIR) is not set" FAIL line', $limits[0]['detail']);
        $this->assertStringStartsWith('bridge.config_dir (BRIDGE_CONFIG_DIR) is not set', $config[0]['summary']);

        $this->assertLaterChecksRan($doc);
    }

    public function test_the_text_report_reaches_its_inventory_line(): void
    {
        $this->bootWith([]);

        $exit = Artisan::call('bridge:check');
        $out = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('FAIL: bridge.config_dir (BRIDGE_CONFIG_DIR) is not set', $out);
        $this->assertStringContainsString('UNVALIDATED: install.receiver_post_max_size: UNMEASURED', $out);
        $this->assertStringContainsString('are accounted for', $out);
    }

    /**
     * Every setting missing alone, and the state directory as the only one present. None of them
     * leaves the state directory unknown, so no check may say that it is.
     *
     * @return array<string, array{array<string, string>, list<string>}>
     */
    public static function oneDirectoryStillKnown(): array
    {
        return [
            'BRIDGE_DIR missing' => [['BRIDGE_CONFIG_DIR' => '', 'BRIDGE_SECRET_DIR' => '', 'BRIDGE_STATE_DIR' => '/state'], []],
            'BRIDGE_DIR missing, and no secret dir' => [['BRIDGE_CONFIG_DIR' => '', 'BRIDGE_STATE_DIR' => '/state'], ['install.secret_dir']],
            'BRIDGE_CONFIG_DIR missing' => [['BRIDGE_DIR' => '', 'BRIDGE_SECRET_DIR' => '', 'BRIDGE_STATE_DIR' => '/state'], []],
            'BRIDGE_SECRET_DIR missing' => [['BRIDGE_DIR' => '', 'BRIDGE_CONFIG_DIR' => '', 'BRIDGE_STATE_DIR' => '/state'], []],
            'BRIDGE_STATE_DIR missing' => [['BRIDGE_DIR' => '', 'BRIDGE_CONFIG_DIR' => '', 'BRIDGE_SECRET_DIR' => ''], []],
            'only BRIDGE_STATE_DIR set' => [['BRIDGE_STATE_DIR' => '/state'], ['install.config_dir', 'install.secret_dir']],
        ];
    }

    /**
     * @param  array<string, string>  $under  setting => path below the install's root
     * @param  list<string>  $failing
     */
    #[DataProvider('oneDirectoryStillKnown')]
    public function test_with_one_setting_missing_only_the_check_of_that_directory_fails(array $under, array $failing): void
    {
        $this->bootWith($under, belowRoot: true);

        [$exit, $doc] = $this->runJson();

        $this->assertSame($failing, $this->failing($doc));
        $this->assertSame($failing === [] ? 0 : 1, $exit);
        $this->assertStringNotContainsString(self::NO_STATE_DIR, (string) json_encode($doc));
        $this->assertStringContainsString('has not recorded its limits yet', $this->findingsOf($doc, 'install.receiver_post_max_size')[0]['summary']);
        $this->assertLaterChecksRan($doc);
    }

    public function test_a_relative_directory_is_reported_by_the_checks_that_judge_it(): void
    {
        $this->bootWith(['BRIDGE_DIR' => 'no/such/relative-dir']);

        [$exit, $doc] = $this->runJson();

        $this->assertSame(1, $exit);
        $this->assertSame(['install.config_dir', 'install.secret_dir'], $this->failing($doc));
        $this->assertStringNotContainsString(self::NO_STATE_DIR, (string) json_encode($doc));
        $this->assertLaterChecksRan($doc);
    }

    /** The other two checks that read the state directory while no agent config is loaded. */
    public function test_a_check_keeps_what_it_found_before_it_needed_the_state_directory(): void
    {
        $this->bootWith([]);
        config([
            'bridge.idle_nudge.enabled' => true,
            'bridge.protocol_invalid_label.repos' => ['owner/repo'],
        ]);

        [$exit, $doc] = $this->runJson();

        $this->assertSame(1, $exit);
        $token = $this->findingsOf($doc, 'github.token_file');
        $this->assertSame(['fail', 'unvalidated'], array_column($token, 'severity'));
        $this->assertStringContainsString('INERT on this install', $token[0]['summary']);
        $this->assertStringContainsString(self::NO_STATE_DIR, $token[1]['summary']);

        $nudge = $this->findingsOf($doc, 'idle_nudge.posture');
        $this->assertSame(['warn', 'unvalidated'], array_column($nudge, 'severity'));
        $this->assertStringContainsString(self::NO_STATE_DIR, $nudge[1]['summary']);
        $this->assertLaterChecksRan($doc);
    }

    public function test_the_state_directory_itself_is_still_refused_when_none_is_configured(): void
    {
        config(['bridge.config_dir' => null, 'bridge.state_dir' => null]);

        $this->expectException(StateDirNotConfiguredException::class);
        $this->expectExceptionMessage('bridge.config_dir is not configured (set BRIDGE_CONFIG_DIR)');

        BridgePaths::stateDir();
    }

    /** @param  array<string, string>  $env */
    private function bootWith(array $env, bool $belowRoot = false): void
    {
        $this->bootGoldenInstall('missing-dirs', function (GoldenInstall $i) use ($env, $belowRoot) {
            $i->boot()->agent('prod-agent', "subscriptions:\n  - provider: kanban\n    scopes: [5]\n");
            $i->secret('kanban/webhook-secret-scope-5', 'fixture-secret');
            Http::fake(['*' => Http::response(['data' => []])]);
            config(['bridge.idle_nudge.enabled' => false]);

            $dirs = $this->directoriesFrom($belowRoot ? array_map(fn (string $p): string => $i->path().$p, $env) : $env);
            config(['bridge.config_dir' => $dirs['config_dir'], 'bridge.secret_dir' => $dirs['secret_dir'], 'bridge.state_dir' => $dirs['state_dir']]);
        });
    }

    /**
     * What `config/bridge.php` resolves when exactly these directory settings are in the environment.
     *
     * @param  array<string, string>  $env
     * @return array<string, mixed>
     */
    private function directoriesFrom(array $env): array
    {
        $saved = [];
        foreach (self::SETTINGS as $name) {
            $saved[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            putenv(isset($env[$name]) ? "{$name}={$env[$name]}" : $name);
            unset($_ENV[$name], $_SERVER[$name]);
            if (isset($env[$name])) {
                $_ENV[$name] = $_SERVER[$name] = $env[$name];
            }
        }
        try {
            return require base_path('config/bridge.php');
        } finally {
            foreach ($saved as $name => [$process, $envValue, $server]) {
                putenv($process === false ? $name : "{$name}={$process}");
                unset($_ENV[$name], $_SERVER[$name]);
                if ($envValue !== null) {
                    $_ENV[$name] = $envValue;
                }
                if ($server !== null) {
                    $_SERVER[$name] = $server;
                }
            }
        }
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function runJson(): array
    {
        $exit = Artisan::call('bridge:check', ['--format' => 'json']);
        $doc = json_decode(trim(Artisan::output()), true);
        $this->assertIsArray($doc, 'bridge:check --format=json did not emit a JSON object');

        return [$exit, $doc];
    }

    /**
     * @param  array<string, mixed>  $doc
     * @return list<array<string, mixed>>
     */
    private function findingsOf(array $doc, string $id): array
    {
        return array_column($doc['checks'], 'findings', 'id')[$id];
    }

    /**
     * @param  array<string, mixed>  $doc
     * @return list<string>
     */
    private function failing(array $doc): array
    {
        return array_values(array_column(array_filter(
            $doc['checks'],
            fn (array $check): bool => in_array('fail', array_column($check['findings'], 'severity'), true),
        ), 'id'));
    }

    /**
     * One check from each of the slots {@see CheckCommand} runs unconditionally after the install
     * slot, the last one included.
     *
     * @param  array<string, mixed>  $doc
     */
    private function assertLaterChecksRan(array $doc): void
    {
        $dispositions = array_column($doc['checks'], 'disposition', 'id');
        foreach (['database.connectivity', 'install.inbox_config', 'retention.posture', 'jobs.posture', 'standup.posture', 'idle_nudge.posture', 'install.endpoint_urls', 'agent.shared_identities', 'github.token_file', 'event.follows_consumer', 'github.delivery_history', 'board_tools.suppressed', 'board_tools.lost'] as $id) {
            $this->assertContains($dispositions[$id] ?? 'not registered', ['reported', 'silent'], "{$id} did not run");
        }
        $this->assertSame('reported', $dispositions['database.connectivity']);
        $this->assertSame('not-requested', $dispositions['board_tools.ssh_live_probe'] ?? null);
    }
}
