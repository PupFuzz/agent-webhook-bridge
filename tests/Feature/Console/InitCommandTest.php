<?php

namespace Tests\Feature\Console;

use App\Bridge\Support\ProcessIdentity;
use App\Bridge\Support\SubscriptionRegistry;
use App\Bridge\Support\SystemProcessIdentity;
use App\Console\Commands\Bridge\InitCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Support\CheckGolden\BootsGoldenInstall;
use Tests\Support\CheckGolden\GoldenInstall;
use Tests\TestCase;

/** `bridge:init`: it creates what one agent is missing, replaces nothing and prints no secret. */
class InitCommandTest extends TestCase
{
    use BootsGoldenInstall;
    use RefreshDatabase;

    private const SECRET = 'github/webhook-secret-scope-acme%2Fapp';

    /** A line only `bridge:check` prints. */
    private const CHECK_OUTPUT = 'are accounted for — nothing was skipped uncounted';

    private const LINE = ['--agent' => 'prod-agent', '--kanban-board' => ['5'], '--github-repo' => ['acme/app'], '--github-user-id' => '555'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGoldenInstall('init', fn (GoldenInstall $install) => $install->boot());
    }

    protected function tearDown(): void
    {
        $this->tearDownGoldenInstall();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{int, string}
     */
    private function init(array $options): array
    {
        $exit = Artisan::call('bridge:init', $options);

        return [$exit, Artisan::output()];
    }

    /** @return array<string, list<int|string>> relative path => inode, mode, mtime and digest of everything in the install */
    private function tree(): array
    {
        clearstatcache();
        $tree = [];
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->install->path(), RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($entries as $entry) {
            $stat = lstat($entry->getPathname());
            $tree[$entries->getSubPathname()] = [$stat['ino'], $stat['mode'], $stat['mtime'], $entry->isFile() ? sha1_file($entry->getPathname()) : ''];
        }
        ksort($tree);

        return $tree;
    }

    /** @param  array<string, mixed>  $options */
    private function assertRefusedUntouched(array $options, string ...$says): string
    {
        $before = $this->tree();

        [$exit, $output] = $this->init($options);

        $this->assertSame(1, $exit, $output);
        $this->assertSame($before, $this->tree());
        $this->assertStringNotContainsString(self::CHECK_OUTPUT, $output);
        foreach ($says as $text) {
            $this->assertStringContainsString($text, $output);
        }

        return $output;
    }

    public function test_the_same_line_runs_twice_and_the_second_run_changes_nothing(): void
    {
        [$firstExit, $first] = $this->init(self::LINE);
        $files = array_flip(['prod-agent.yml', 'github', 'kanban', self::SECRET]);
        $before = array_intersect_key($this->tree(), $files);
        $this->assertCount(4, $before);
        $this->assertSame(0, $firstExit, $first);

        [$exit, $output] = $this->init(self::LINE);

        $this->assertSame($firstExit, $exit);
        $this->assertSame($before, array_intersect_key($this->tree(), $files));
        $this->assertSame(5, substr_count($output, '  exists — left alone: '), $output);
        $this->assertStringNotContainsString('created: ', $output);
        $this->assertStringContainsString(self::CHECK_OUTPUT, $output);
        $this->assertStringContainsString('github:acme/app — Payload URL <BRIDGE_RECEIVER_BASE_URL>/github?b=acme/app · ', $output);
        $this->assertStringContainsString('has been SEEN arriving', $output);
    }

    public function test_everything_created_is_owner_only_under_the_loosest_umask(): void
    {
        config(['bridge.config_dir' => $this->install->path('new/config'), 'bridge.secret_dir' => $this->install->path('new/secrets')]);
        $umask = umask(0);
        try {
            $this->init(self::LINE);
        } finally {
            umask($umask);
        }

        $modes = [];
        foreach ($this->tree() as $path => $stat) {
            if (str_starts_with($path, 'new/')) {
                $modes[$path] = decoct($stat[1] & 0o777);
            }
        }
        $this->assertSame([
            'new/config' => '700',
            'new/config/prod-agent.yml' => '600',
            'new/secrets' => '700',
            'new/secrets/github' => '700',
            'new/secrets/'.self::SECRET => '600',
            'new/secrets/kanban' => '700',
        ], $modes);
    }

    public function test_the_yaml_loads_with_what_the_options_named(): void
    {
        $this->init([...self::LINE, '--kanban-board' => ['5', '8'], '--github-repo' => ['acme/app', 'acme/app']]);

        $this->assertSame(<<<'YAML'
            # Created by bridge:init. Every other key: examples/sample-config/agent.yml.example
            identity:
              github_user_id: 555
            subscriptions:
              - { provider: kanban, scopes: [5, 8] }
              - { provider: github, scopes: [acme/app] }

            YAML, File::get($this->install->path('prod-agent.yml')));
        [$agent] = (new SubscriptionRegistry($this->install->path()))->agentConfigs();
        $this->assertSame(555, $agent->identity->githubUserId);
        $this->assertSame(
            ['kanban:5', 'kanban:8', 'github:acme/app'],
            array_map(fn ($subscription) => "{$subscription->provider}:{$subscription->scopeId}", $agent->subscriptions),
        );
    }

    public function test_options_that_differ_from_the_existing_yaml_are_refused(): void
    {
        $this->init(self::LINE);

        $this->assertRefusedUntouched(
            [...self::LINE, '--github-repo' => ['acme/app', 'acme/other']],
            'bridge:init: prod-agent.yml declares kanban:5, github:acme/app; the options name kanban:5, github:acme/app, github:acme/other.',
            'run: php artisan bridge:init --agent=prod-agent',
        );
        $this->assertRefusedUntouched(
            [...self::LINE, '--github-user-id' => '556'],
            'identity.github_user_id 555; the options name',
            'identity.github_user_id 556.',
        );
    }

    public function test_an_existing_agent_needs_no_options_and_gets_its_missing_secret(): void
    {
        $this->install->agent('prod-agent', "subscriptions:\n  - { provider: github, scopes: [acme/app] }\n");
        $yaml = $this->tree()['prod-agent.yml'];

        [$exit, $output] = $this->init(['--agent' => 'prod-agent']);

        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->install->path(self::SECRET));
        $this->assertSame($yaml, $this->tree()['prod-agent.yml']);
    }

    public function test_the_command_the_check_names_for_a_missing_github_secret_ends_that_finding(): void
    {
        $this->install->agent('prod-agent', "subscriptions:\n  - { provider: github, scopes: [acme/app] }\n");
        Artisan::call('bridge:check');
        $before = Artisan::output();
        $this->assertStringContainsString('github:acme/app has no secret at', $before);
        $this->assertSame(1, preg_match('/^  fix: run `php artisan (bridge:init [^`]+)`/m', $before, $command), $before);

        Artisan::call($command[1]);
        Artisan::output();
        Artisan::call('bridge:check');

        $this->assertStringNotContainsString('has no secret at', Artisan::output());
    }

    public function test_an_agent_yaml_that_does_not_load_is_refused(): void
    {
        $this->install->agent('prod-agent', "subscriptions: nonsense\n");

        $this->assertRefusedUntouched(['--agent' => 'prod-agent'], 'bridge:init: subscriptions must be a list');
    }

    public function test_a_credential_in_the_broken_line_of_a_yaml_is_not_printed(): void
    {
        $this->install->agent('prod-agent', "api_token: aaaabbbbcccc : not yaml\n");

        $output = $this->assertRefusedUntouched(['--agent' => 'prod-agent'], 'is not valid YAML', 'at line 1');

        $this->assertStringNotContainsString('aaaabbbbcccc', $output);
    }

    public function test_a_failure_part_way_keeps_and_names_what_was_created(): void
    {
        $this->skipAsRoot();
        $configDir = $this->install->path('config');
        mkdir($configDir, 0o500);
        config(['bridge.config_dir' => $configDir, 'bridge.secret_dir' => $this->install->path('secrets')]);

        [$exit, $output] = $this->init(self::LINE);

        $secret = $this->install->path('secrets/'.self::SECRET);
        $this->assertSame(1, $exit);
        $this->assertSame([], File::files($configDir), 'no YAML and no temp file');
        $this->assertStringContainsString("This run created, and leaves in place:\n", $output);
        $this->assertStringContainsString("\n  {$secret}\n", $output);
        $this->assertSame(0o600, fileperms($secret) & 0o777);
        $this->assertStringNotContainsString(self::CHECK_OUTPUT, $output);
    }

    /** @param  array<string, int>  $owners  path relative to the install => uid; every other present file is $euid's */
    private function runAs(int $euid, array $owners = []): void
    {
        $absolute = [];
        foreach ($owners as $path => $uid) {
            $absolute[$this->install->path($path)] = $uid;
        }
        $this->app->instance(ProcessIdentity::class, new class($euid, $absolute) implements ProcessIdentity
        {
            /** @param  array<string, int>  $owners */
            public function __construct(private readonly int $euid, private readonly array $owners) {}

            public function euid(): ?int
            {
                return $this->euid;
            }

            public function ownerOf(string $path): ?int
            {
                return (new SystemProcessIdentity)->ownerOf($path) === null ? null : ($this->owners[$path] ?? $this->euid);
            }

            public function accountName(int $uid): ?string
            {
                return [0 => 'root', 33 => 'www-data', 1000 => 'bridge'][$uid] ?? null;
            }

            public function homeOf(int $uid): ?string
            {
                return null;
            }
        });
    }

    public function test_only_the_owner_of_the_existing_files_may_run_it_and_never_root(): void
    {
        $this->install->agent('sibling', "subscriptions:\n  - { provider: kanban, scopes: [5] }\n")
            ->secret('kanban/webhook-secret-scope-5', 'sibling-secret');

        $this->runAs(0);
        $this->assertRefusedUntouched(self::LINE, 'runs as root', 'the receiver cannot open what root creates');

        $this->runAs(1000, ['sibling.yml' => 33]);
        $this->assertRefusedUntouched(self::LINE, 'sibling.yml is owned by www-data');

        $this->runAs(1000, ['kanban/webhook-secret-scope-5' => 33]);
        $this->assertRefusedUntouched(self::LINE, 'webhook-secret-scope-5 is owned by www-data');

        config(['bridge.config_dir' => $this->install->path('config'), 'bridge.secret_dir' => $this->install->path('secrets')]);
        mkdir($this->install->path('config'), 0o700);
        mkdir($this->install->path('secrets/github'), 0o700, true);
        foreach (['config', 'secrets', 'secrets/github'] as $directory) {
            $this->runAs(1000, [$directory => 33]);
            $this->assertRefusedUntouched(self::LINE, $this->install->path($directory).' is owned by www-data');
        }

        $this->runAs(1000);
        [, $output] = $this->init(self::LINE);
        $this->assertStringContainsString('Files are owned by bridge. The receiver (the PHP-FPM pool that serves this install) must run as bridge.', $output);
        $this->assertFileExists($this->install->path('config/prod-agent.yml'));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refusedOptions(): array
    {
        return [
            'user id that is a login' => [['--github-user-id' => 'my-bot'], "--github-user-id must be a numeric GitHub user id; got 'my-bot'"],
            'empty user id' => [['--github-user-id' => ''], '--github-user-id must be'],
            'board that is a name' => [['--kanban-board' => ['foo']], "got 'foo'"],
            'repo without an owner' => [['--github-repo' => ['myrepo']], "got 'myrepo'"],
            'repo with a third segment' => [['--github-repo' => ['a/b/c']], "got 'a/b/c'"],
            'repo that climbs' => [['--github-repo' => ['../app']], "got '../app'"],
            'agent name with a capital' => [['--agent' => 'Prod'], "got 'Prod'"],
            'agent name that climbs' => [['--agent' => '../prod'], "got '../prod'"],
            'no agent' => [['--agent' => null], '--agent must be'],
            'no subscription' => [['--kanban-board' => [], '--github-repo' => []], 'prod-agent.yml does not exist yet'],
        ];
    }

    /** @param  array<string, mixed>  $options */
    #[DataProvider('refusedOptions')]
    public function test_a_bad_option_is_refused_before_anything_is_written(array $options, string $says): void
    {
        $this->assertRefusedUntouched([...self::LINE, ...$options], $says);
    }

    public function test_an_install_without_usable_directories_is_refused(): void
    {
        config(['bridge.config_dir' => null]);
        $this->assertRefusedUntouched(self::LINE, 'set BRIDGE_DIR');

        config(['bridge.config_dir' => $this->install->path(), 'bridge.secret_dir' => 'relative/secrets']);
        $this->assertRefusedUntouched(self::LINE, 'bridge.secret_dir must be an absolute path');
    }

    /** @return array<string, array{string, int}> */
    public static function receiverUrls(): array
    {
        return ['a passing install' => ['https://bridge.example.com/webhooks', 0], 'a failing install' => ['not-a-url', 1]];
    }

    #[DataProvider('receiverUrls')]
    public function test_the_check_is_passed_through_whole_with_its_exit_code(string $receiverUrl, int $expected): void
    {
        config(['bridge.receiver_base_url' => $receiverUrl]);

        [$exit, $output] = $this->init(self::LINE);

        $this->assertSame($expected, Artisan::call('bridge:check'));
        $this->assertSame($expected, $exit);
        $this->assertStringContainsString(Artisan::output(), $output);
        $this->assertStringContainsString("bridge:init: the agent files are in place; bridge:check exited {$expected}.", $output);
    }

    /** @return array<string, array{string}> */
    public static function blankContents(): array
    {
        return ['empty' => [''], 'a newline' => ["\n"]];
    }

    #[DataProvider('blankContents')]
    public function test_a_blank_secret_is_reported_and_left_alone(string $content): void
    {
        $this->install->secret(self::SECRET, $content);
        $before = $this->tree()[self::SECRET];
        $fault = 'bridge:init: FAULT — '.$this->install->path(self::SECRET).' exists and is blank';

        [$exit, $output] = $this->init(self::LINE);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('bridge:check exited 0.', $output, 'the check alone does not see it');
        $this->assertStringContainsString($fault, $output);
        $this->assertSame($before, $this->tree()[self::SECRET]);

        $this->assertRefusedUntouched([...self::LINE, '--dry-run' => true], $fault);
    }

    public function test_a_dangling_link_at_a_secret_name_is_left_alone(): void
    {
        $this->install->secret('github/token', 'x');
        File::delete($this->install->path('github/token'));
        symlink($this->install->path('elsewhere'), $this->install->path(self::SECRET));

        [, $output] = $this->init(self::LINE);

        $this->assertStringContainsString('exists — left alone: '.$this->install->path(self::SECRET), $output);
        $this->assertTrue(is_link($this->install->path(self::SECRET)));
        $this->assertFileDoesNotExist($this->install->path('elsewhere'));
    }

    public function test_the_generated_secret_reaches_only_its_file(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
            $logged[] = $message->message.json_encode($message->context);
        });

        [, $output] = $this->init(self::LINE);
        [, $again] = $this->init(self::LINE);

        $secret = File::get($this->install->path(self::SECRET));
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $secret);
        $this->assertStringNotContainsString($secret, $output.$again.implode("\n", $logged));
        $this->assertStringNotContainsString($secret, File::get($this->install->path('prod-agent.yml')));
    }

    public function test_each_repo_gets_a_secret_of_its_own(): void
    {
        $this->init([...self::LINE, '--github-repo' => ['acme/app', 'acme/other']]);

        $this->assertNotSame(
            File::get($this->install->path(self::SECRET)),
            File::get($this->install->path('github/webhook-secret-scope-acme%2Fother')),
        );
    }

    public function test_a_dry_run_prints_the_plan_and_writes_nothing(): void
    {
        $before = $this->tree();

        [$exit, $output] = $this->init([...self::LINE, '--dry-run' => true]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame($before, $this->tree());
        $this->assertStringContainsString('  create: '.$this->install->path(self::SECRET), $output);
        $this->assertStringContainsString('  create: '.$this->install->path('prod-agent.yml'), $output);
        $this->assertStringNotContainsString(self::CHECK_OUTPUT, $output);
    }

    public function test_no_option_takes_a_secret(): void
    {
        $this->assertSame(
            ['agent', 'kanban-board', 'github-repo', 'github-user-id', 'dry-run'],
            array_keys((new InitCommand)->getDefinition()->getOptions()),
        );
    }

    public function test_the_receiver_base_url_is_printed_as_a_shape_only(): void
    {
        $this->assertStringNotContainsString(
            'https://bridge.example.com',
            $this->init([...self::LINE, '--dry-run' => true])[1],
        );
    }

    public function test_the_checklist_is_the_rest_of_the_install_page(): void
    {
        preg_match_all('/^## (.+)$/m', File::get(base_path('docs/install.md')), $headings);
        $own = array_search('4. Agent files: bridge:init', $headings[1], true);

        $this->assertIsInt($own);
        $this->assertSame(InitCommand::REMAINING_STEPS, array_slice($headings[1], $own + 1));
    }
}
