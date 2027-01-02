<?php

namespace Tests\Feature\Provision;

use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Provision\KanbanProvisionClient;
use App\Bridge\Provision\WebhookProvisioner;
use App\Bridge\Support\ReceiverUrl;
use App\Bridge\Support\SecretPath;
use App\Bridge\Support\UrlValidator;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssertsNoLiveControlByte;
use Tests\Support\MakesFilesUnreadable;
use Tests\TestCase;
use Throwable;

class ProvisionTest extends TestCase
{
    use AssertsNoLiveControlByte;
    use MakesFilesUnreadable;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/provision-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/token', 'secret-token'); // gitleaks:allow — <secret_dir>/<provider>/token convention
        chmod($this->dir.'/kanban/token', 0o600);   // DL-010: bridge:provision FAILs on a group/world-readable token
        File::put($this->dir.'/prod-agent.yml', "subscriptions:\n  - provider: kanban\n    scopes: [5]\n");
        config([
            'bridge.config_dir' => $this->dir,
            'bridge.secret_dir' => $this->dir,
            'bridge.receiver_base_url' => 'https://bridge.example.com/webhooks',
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function putSecret(string $content): void
    {
        $path = SecretPath::for($this->dir, 'kanban', '5');
        File::put($path, $content);
        chmod($path, 0o600);
    }

    private function assertOnlyReadUpstream(): void
    {
        Http::assertSent(fn (Request $r) => $r->method() === 'GET');
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
    }

    /**
     * Board 5 as kanban holds it, with one live webhook. A PATCH changes that webhook for the
     * next request, and is answered as kanban answers it: with the new secret in plain text.
     *
     * @param  array<string, mixed>  $webhook
     * @param  ?string  $patchFault  'refused', 'timeout before', 'timeout after' (kanban took the
     *                               secret), or 'read-only here' (this install's directory becomes
     *                               unwritable once kanban took it)
     */
    private function fakeBoard(array $webhook, ?string $patchFault = null): object
    {
        $board = new class($webhook, $patchFault)
        {
            /** @var list<string> */
            public array $writes = [];

            /** @var list<string> */
            public array $sentSecrets = [];

            public ?string $secretFileAtPatch = null;

            /** @param  array<string, mixed>  $webhook */
            public function __construct(public array $webhook, public ?string $patchFault) {}
        };
        $path = SecretPath::for($this->dir, 'kanban', '5');

        Http::fake(function (Request $r) use ($board, $path) {
            if ($r->method() === 'GET') {
                return Http::response(['data' => [$board->webhook]]);
            }
            $board->writes[] = $r->method().' '.parse_url($r->url(), PHP_URL_PATH);
            $this->assertSame('PATCH', $r->method(), 'kanban drops the events it holds for a webhook that is deleted');
            $board->sentSecrets[] = $r['secret'];
            $board->secretFileAtPatch = is_file($path) ? File::get($path) : null;
            if ($board->patchFault === 'refused') {
                return Http::response(['message' => 'boom', 'input' => $r->data()], 500);
            }
            if ($board->patchFault !== 'timeout before') {
                $board->webhook = $r->data() + $board->webhook;
            }
            if ($board->patchFault === 'read-only here') {
                chmod(dirname($path), 0o500);
            }

            return str_starts_with((string) $board->patchFault, 'timeout')
                ? Http::failedConnection('cURL error 28: Operation timed out')
                : Http::response(['data' => $board->webhook]);
        });

        return $board;
    }

    private string $receiverUrl = 'https://bridge.example.com/webhooks/kanban?b=5';

    /**
     * The forgery a hostile subscription row would carry: erase the line already printed,
     * return the cursor to column 0, then a plausible healthy row. U+202E reorders the rest
     * of the line on a bidi-aware terminal without emitting a control byte at all.
     */
    private const HOSTILE_ROW = "\x1B[2K\r[prod-agent] kanban:5 id=1 active \u{202E}\u{200B}";

    private const ALL_INACTIVE = ['5' => false, '6' => false, '7' => false];

    private const CREATE_ECHOES_URL = 'create-echoes-url';

    private const CREATE_ECHOES_URL_ACROSS_TRUNCATION = 'create-echoes-url-across-truncation';

    private const CREATE_ECHOES_REQUEST = 'create-echoes-request';

    public function test_creates_a_missing_subscription_and_writes_the_secret(): void
    {
        Http::fake(fn (Request $r) => $r->method() === 'GET'
            ? Http::response(['data' => []])
            : Http::response(['data' => ['id' => 7]]));

        $this->artisan('bridge:provision')->assertExitCode(0);

        // POST carried our receiver URL + a freshly written secret.
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && str_contains($r->url(), '/boards/5/webhooks.json')
            && $r['url'] === $this->receiverUrl
            && is_string($r['secret']) && strlen($r['secret']) === 64
            && $r['active'] === true);

        $secretPath = SecretPath::for($this->dir, 'kanban', '5');
        $this->assertFileExists($secretPath);
        $this->assertSame(64, strlen(trim(File::get($secretPath))));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($secretPath)), -4));   // owner-only
    }

    public function test_existing_subscription_is_left_alone(): void
    {
        $this->putSecret('existing-secret-value');
        Http::fake(['*' => Http::response(['data' => [['id' => 3, 'url' => $this->receiverUrl, 'active' => true]]])]);

        $this->artisan('bridge:provision')->expectsOutputToContain('EXISTS')->assertExitCode(0);

        $this->assertOnlyReadUpstream();
        $this->assertSame('existing-secret-value', File::get(SecretPath::for($this->dir, 'kanban', '5')));
    }

    /**
     * Every state of a live webhook that the missing file can sit behind. kanban switches a
     * webhook off after repeated refusals, so `inactive` is where this fault ends up by itself.
     *
     * @return array<string, array{array<string, mixed>, ?string}>
     */
    public static function webhooksWithoutASecret(): array
    {
        $webhooks = [
            'active' => ['active' => true],
            'inactive' => ['active' => false],
            'filter drifted' => ['active' => true, 'event_filter' => ['task.*']],
        ];
        $files = ['absent' => null, 'blank' => "\n"];

        $runs = [];
        foreach ($webhooks as $state => $webhook) {
            foreach ($files as $file => $content) {
                $runs["{$state} webhook, {$file} file"] = [$webhook, $content];
            }
        }

        return $runs;
    }

    /**
     * @param  array<string, mixed>  $webhook
     */
    #[DataProvider('webhooksWithoutASecret')]
    public function test_a_live_webhook_without_its_secret_is_a_fault_that_names_its_repair(array $webhook, ?string $content): void
    {
        $path = SecretPath::for($this->dir, 'kanban', '5');
        if ($content !== null) {
            $this->putSecret($content);
        }
        Http::fake(['*' => Http::response(['data' => [['id' => 3, 'url' => $this->receiverUrl] + $webhook]])]);

        foreach ([[], ['--dry-run' => true]] as $options) {
            $this->assertSame(1, Artisan::call('bridge:provision', $options));

            $out = Artisan::output();
            $this->assertStringContainsString('SECRET MISSING — webhook id=3 ', $out);
            $this->assertStringContainsString($path, $out);
            $this->assertStringContainsString('put it back there with mode 600', $out);
            $this->assertStringContainsString('re-run with --reconcile', $out);
            $this->assertStringNotContainsString('EXISTS', $out);
            $this->assertOnlyReadUpstream();
            $this->assertSame($content, is_file($path) ? File::get($path) : null);
        }
    }

    /**
     * @param  array<string, mixed>  $webhook
     */
    #[DataProvider('webhooksWithoutASecret')]
    public function test_reconcile_gives_a_webhook_without_its_secret_a_new_one(array $webhook, ?string $content): void
    {
        $path = SecretPath::for($this->dir, 'kanban', '5');
        if ($content !== null) {
            $this->putSecret($content);
        }
        $board = $this->fakeBoard(['id' => 3, 'url' => $this->receiverUrl] + $webhook);

        $this->assertSame(0, Artisan::call('bridge:provision', ['--reconcile' => true, '--dry-run' => true]));
        $this->assertStringContainsString('DRY-RUN — would give webhook id=3 a new secret', Artisan::output());
        $this->assertOnlyReadUpstream();
        $this->assertSame($content, is_file($path) ? File::get($path) : null);

        $this->assertSame(0, Artisan::call('bridge:provision', ['--reconcile' => true]));
        $out = Artisan::output();

        $this->assertStringContainsString('REPAIRED (secret was missing) — webhook id=3', $out);
        $this->assertSame(['PATCH /api/v3/webhooks/3.json'], $board->writes);
        $this->assertSame($content, $board->secretFileAtPatch, 'a new secret file beside a webhook that did not take it would pass for a subscription in order');
        [$secret] = $board->sentSecrets;
        $this->assertSame(64, strlen($secret));
        $this->assertEquals(['id' => 3, 'url' => $this->receiverUrl, 'secret' => $secret, 'active' => true, 'event_filter' => null], $board->webhook);
        $this->assertSame($secret, File::get($path));
        $this->assertSame(0o600, fileperms($path) & 0o777);
        $this->assertStringNotContainsString($secret, $out);

        $this->assertSame(0, Artisan::call('bridge:provision'));
        $this->assertStringContainsString('EXISTS — webhook id=3', Artisan::output());
    }

    public function test_a_renewed_webhook_gets_the_configured_filter(): void
    {
        File::put($this->dir.'/prod-agent.yml', "subscriptions:\n  - provider: kanban\n    scopes: [5]\n    event_filter: [task.created, comment.created]\n");
        $board = $this->fakeBoard(['id' => 3, 'url' => $this->receiverUrl, 'active' => true]);

        $this->assertSame(0, Artisan::call('bridge:provision', ['--reconcile' => true]));

        $this->assertSame(['task.created', 'comment.created'], $board->webhook['event_filter']);
    }

    /**
     * @return array<string, array{string, string, string, ?string}>
     */
    public static function failedRenewals(): array
    {
        $unconfirmed = 'the board did not confirm the new secret';
        $faults = [
            'refused' => [$unconfirmed, 'HTTP request returned status code 500'],
            'timeout before' => [$unconfirmed, 'timed out'],
            'timeout after' => [$unconfirmed, 'timed out'],
            'read-only here' => ['the board has a new secret, but it could not be written here', 'failed to create a temp file'],
        ];

        $runs = [];
        foreach ($faults as $fault => [$state, $cause]) {
            $runs["{$fault}, absent file"] = [$fault, $state, $cause, null];
            $runs["{$fault}, blank file"] = [$fault, $state, $cause, "\n"];
        }

        return $runs;
    }

    #[DataProvider('failedRenewals')]
    public function test_a_renewal_that_fails_says_what_is_left_and_the_same_command_repairs_it(string $fault, string $state, string $cause, ?string $content): void
    {
        $path = SecretPath::for($this->dir, 'kanban', '5');
        if ($content !== null) {
            $this->putSecret($content);
        }
        $board = $this->fakeBoard(['id' => 3, 'url' => $this->receiverUrl, 'active' => true], $fault);

        try {
            $exit = Artisan::call('bridge:provision', ['--reconcile' => true]);
        } finally {
            chmod(dirname($path), 0o700);
        }

        $out = Artisan::output();
        $this->assertSame(1, $exit, $out);
        $this->assertStringContainsString("SECRET STILL MISSING — {$state}: ", $out);
        $this->assertStringContainsString($cause, $out);
        $this->assertStringContainsString('run the same command again', $out);
        $this->assertDoesNotMatchRegularExpression('/REPAIRED|EXISTS|API error/', $out);
        $this->assertStringNotContainsString($board->sentSecrets[0], $out);
        $this->assertSame($content, is_file($path) ? File::get($path) : null);

        $board->patchFault = null;
        $this->assertSame(1, Artisan::call('bridge:provision'));
        $this->assertStringContainsString('SECRET MISSING', Artisan::output());
        $this->assertSame(0, Artisan::call('bridge:provision', ['--reconcile' => true]));
        $this->assertSame($board->webhook['secret'], File::get($path));
    }

    public function test_the_secret_is_written_where_the_secret_directory_is_named_through_a_link(): void
    {
        $link = $this->dir.'-link';
        symlink($this->dir, $link);
        config(['bridge.secret_dir' => $link]);
        $board = $this->fakeBoard(['id' => 3, 'url' => $this->receiverUrl, 'active' => true]);

        try {
            $exit = Artisan::call('bridge:provision', ['--reconcile' => true]);
        } finally {
            unlink($link);
        }

        $this->assertSame(0, $exit, Artisan::output());
        $this->assertSame($board->webhook['secret'], File::get(SecretPath::for($this->dir, 'kanban', '5')));
    }

    public function test_a_user_who_cannot_write_the_new_secret_is_refused_before_kanban_is_asked(): void
    {
        $dir = $this->dir.'/kanban';
        $this->fakeBoard(['id' => 3, 'url' => $this->receiverUrl, 'active' => true]);
        chmod($dir, 0o500);
        $this->assertFalse(is_writable($dir), 'this user writes through mode 0500 — run the suite as a non-root user');

        try {
            $exit = Artisan::call('bridge:provision', ['--reconcile' => true]);
        } finally {
            chmod($dir, 0o700);
        }

        $this->assertSame(1, $exit);
        $this->assertStringContainsString("this user cannot write in {$dir}", Artisan::output());
        $this->assertOnlyReadUpstream();
    }

    public function test_reconcile_renews_only_the_board_whose_secret_is_missing(): void
    {
        $labels = $this->multiAgentFixture('https://bridge.example.com/webhooks', ['5' => true, '6' => true, '7' => true]);
        File::delete(SecretPath::for($this->dir, 'kanban', '5'));
        $this->makeUnreadable(SecretPath::for($this->dir, 'kanban', '7'));

        $this->assertSame(1, Artisan::call('bridge:provision', ['--reconcile' => true]));

        $out = Artisan::output();
        $this->assertStringContainsString("{$labels['5']} REPAIRED", $out);
        $this->assertStringContainsString("{$labels['6']} EXISTS", $out);
        $this->assertStringContainsString("{$labels['7']} SECRET NOT USABLE", $out);
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->method() !== 'GET'));
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    /**
     * @return array<string, array{string, string, array<string, bool>}>
     */
    public static function unusableSecretRuns(): array
    {
        $files = [
            'insecure' => 'group/world-readable (mode 0644)',
            'unreadable' => 'could not be read by this process',
            'hidden' => 'cannot see whether there is a secret file',
            'dangling link' => 'is a link, and this user can see no file where it leads',
        ];

        $runs = [];
        foreach ($files as $state => $named) {
            foreach (self::provisioningModes() as $mode => [$options]) {
                $runs["{$state}, {$mode}"] = [$state, $named, $options];
            }
        }

        return $runs;
    }

    /**
     * A file that may hold the good secret is reported, and no option changes its webhook.
     *
     * @param  array<string, bool>  $options
     */
    #[DataProvider('unusableSecretRuns')]
    public function test_a_secret_file_this_run_cannot_use_is_reported_and_never_changed(string $state, string $named, array $options): void
    {
        $path = SecretPath::for($this->dir, 'kanban', '5');
        $token = $this->dir.'/prod-token';
        File::move($this->dir.'/kanban/token', $token);
        File::append($this->dir.'/prod-agent.yml', "api:\n  kanban:\n    token_path: {$token}\n");
        if ($state === 'dangling link') {
            symlink($this->dir.'/elsewhere', $path);
        } else {
            $this->putSecret('existing-secret-value');
        }
        match ($state) {
            'insecure' => chmod($path, 0o644),
            'unreadable' => $this->makeUnreadable($path),
            'hidden' => chmod($this->dir.'/kanban', 0),
            default => null,
        };
        Http::fake(['*' => Http::response(['data' => [['id' => 3, 'url' => $this->receiverUrl, 'active' => true]]])]);

        try {
            $exit = Artisan::call('bridge:provision', $options);
        } finally {
            chmod($this->dir.'/kanban', 0o700);
        }

        $out = Artisan::output();
        $this->assertSame(1, $exit, $out);
        $this->assertStringContainsString('SECRET NOT USABLE — webhook id=3 ', $out);
        $this->assertStringContainsString($named, $out);
        $this->assertStringNotContainsString('EXISTS', $out);
        $this->assertOnlyReadUpstream();
        $this->assertSame($state === 'dangling link', is_link($path));
        $this->assertSame($state !== 'dangling link', is_file($path));
    }

    public function test_one_board_without_its_secret_does_not_hide_or_stop_the_others(): void
    {
        $labels = $this->multiAgentFixture('https://bridge.example.com/webhooks', ['5' => true, '6' => true, '7' => null]);
        File::delete(SecretPath::for($this->dir, 'kanban', '5'));

        $this->assertSame(1, Artisan::call('bridge:provision'));

        $out = Artisan::output();
        $this->assertStringContainsString("{$labels['5']} SECRET MISSING", $out);
        $this->assertStringContainsString("{$labels['6']} EXISTS", $out);
        $this->assertStringContainsString("{$labels['7']} CREATED", $out);
    }

    public function test_dry_run_creates_nothing(): void
    {
        Http::fake(['*' => Http::response(['data' => []])]);

        $this->artisan('bridge:provision', ['--dry-run' => true])->assertExitCode(0);

        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
        $this->assertFileDoesNotExist(SecretPath::for($this->dir, 'kanban', '5'));
    }

    public function test_unknown_provider_is_skipped_with_failure_exit(): void
    {
        File::put($this->dir.'/gh-agent.yml', "subscriptions:\n  - provider: github\n    scopes: [acme-corp/widget]\n");
        Http::fake(['*' => Http::response(['data' => []])]);

        // BOTH HALVES, because the exit code cannot tell them apart (card#7471). `1` is equally
        // what an abort-on-the-first-unprovisionable-provider prints, and that reading is the
        // failure mode worth guarding: a fleet install with one github sub would then silently
        // stop provisioning every kanban sub behind it. So the skip is named…
        $this->artisan('bridge:provision')
            ->expectsOutputToContain("SKIP — provider 'github' is not API-provisionable")
            ->assertExitCode(1);
        // …and prod-agent's kanban sub is witnessed to have provisioned anyway.
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && str_contains($r->url(), '/boards/5/webhooks.json'));
    }

    public function test_missing_token_is_skipped_with_failure_exit(): void
    {
        File::delete($this->dir.'/kanban/token');
        Http::fake(['*' => Http::response(['data' => []])]);

        $this->artisan('bridge:provision')->assertExitCode(1);
        Http::assertNothingSent();
    }

    public function test_insecure_token_perms_fails_the_command(): void
    {
        // DL-010: a group/world-readable API token is a hard failure (any
        // co-tenant could read it and write upstream), not a silent skip.
        chmod($this->dir.'/kanban/token', 0o644);
        Http::fake(['*' => Http::response(['data' => []])]);

        $this->artisan('bridge:provision')
            ->expectsOutputToContain('group/world-readable')
            ->assertExitCode(1);
        Http::assertNothingSent();
    }

    public function test_inactive_subscription_drift_is_reported_without_reconcile(): void
    {
        $this->putSecret('existing-secret-value');
        Http::fake(['*' => Http::response(['data' => [['id' => 3, 'url' => $this->receiverUrl, 'active' => false]]])]);

        // No --reconcile → drift reported, non-zero exit, nothing changed.
        $this->artisan('bridge:provision')->expectsOutputToContain('DRIFT (inactive)')->assertExitCode(1);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' || $r->method() === 'POST');
    }

    public function test_reconcile_reactivates_inactive_subscription_reusing_secret(): void
    {
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put(SecretPath::for($this->dir, 'kanban', '5'), 'existing-secret-value'); // gitleaks:allow — test fixture
        chmod(SecretPath::for($this->dir, 'kanban', '5'), 0o600);   // DL-010: reconcile refuses a group/world-readable secret

        Http::fake(fn (Request $r) => $r->method() === 'GET'
            ? Http::response(['data' => [['id' => 3, 'url' => $this->receiverUrl, 'active' => false]]])
            : Http::response(['data' => ['id' => 9]]));

        $this->artisan('bridge:provision', ['--reconcile' => true])->assertExitCode(0);

        // delete the drifted webhook, then recreate REUSING the on-disk secret (no rotation).
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/webhooks/3.json'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['secret'] === 'existing-secret-value');
    }

    public function test_reconcile_refuses_an_insecure_secret(): void
    {
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put(SecretPath::for($this->dir, 'kanban', '5'), 'existing-secret-value'); // gitleaks:allow — test fixture
        chmod(SecretPath::for($this->dir, 'kanban', '5'), 0o644);   // group/world-readable

        Http::fake(['*' => Http::response(['data' => [['id' => 3, 'url' => $this->receiverUrl, 'active' => false]]])]);

        // DL-010: don't reuse + re-push a co-tenant-readable secret upstream. The refusal
        // detail reuses SecretFile::permsMessage (the mode-bearing form) — the "(mode NNNN)"
        // token distinguishes it from the pre-consolidation "(group/world-readable — chmod 600)".
        $this->artisan('bridge:provision', ['--reconcile' => true])
            ->expectsOutputToContain('group/world-readable (mode 0644)')
            ->assertExitCode(1);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' || $r->method() === 'POST');
    }

    public function test_reconcile_fixes_filter_drift(): void
    {
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put(SecretPath::for($this->dir, 'kanban', '5'), 'existing-secret-value'); // gitleaks:allow — test fixture
        chmod(SecretPath::for($this->dir, 'kanban', '5'), 0o600);   // DL-010: reconcile refuses a group/world-readable secret

        // config has no event_filter (= all); the live sub filters to task.* → drift.
        Http::fake(fn (Request $r) => $r->method() === 'GET'
            ? Http::response(['data' => [['id' => 3, 'url' => $this->receiverUrl, 'active' => true, 'event_filter' => ['task.*']]]])
            : Http::response(['data' => ['id' => 9]]));

        $this->artisan('bridge:provision', ['--reconcile' => true])->assertExitCode(0);
        // BOTH STEPS. "Fixes" is delete-THEN-recreate, and the DELETE alone is the half that
        // does harm: a reconcile that removed the drifted subscription and never recreated it
        // leaves the board with no webhook at all, and this test was green for it (card#7471).
        // The secret is reused, not rotated — the same pairing the inactive-drift leg asserts.
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/webhooks/3.json'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && str_contains($r->url(), '/boards/5/webhooks.json')
            && $r['secret'] === 'existing-secret-value');
    }

    public function test_dry_run_reconcile_previews_without_changing_anything(): void
    {
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put(SecretPath::for($this->dir, 'kanban', '5'), 'existing-secret-value'); // gitleaks:allow — test fixture
        chmod(SecretPath::for($this->dir, 'kanban', '5'), 0o600);   // DL-010: reconcile refuses a group/world-readable secret
        Http::fake(['*' => Http::response(['data' => [['id' => 3, 'url' => $this->receiverUrl, 'active' => false]]])]);

        $this->artisan('bridge:provision', ['--dry-run' => true, '--reconcile' => true])->assertExitCode(0);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' || $r->method() === 'POST');
    }

    /**
     * card#5789: the reconcile read was hand-rolled (`is_file() ? trim(file_get_contents())`),
     * so a present-but-unreadable secret escaped as an ErrorException and ProvisionCommand
     * rendered it as "{label} API error" — attributing a LOCAL permissions fault to the
     * upstream, which sends the operator to the wrong system entirely.
     *
     * Both halves are asserted: that the honest cause appears, AND that the two wrong ones do
     * not. "API error" blames the upstream; "SECRET MISSING" would assert an
     * absence this run did not observe.
     *
     * ON THE CAPTURED OUTPUT rather than the `expectsOutputToContain` chain, deliberately.
     * Those expectations are Mockery `doWrite` matchers, and Mockery dispatches each call to
     * the FIRST expectation whose matcher passes — so several substrings of ONE rendered line
     * cannot all be satisfied (the later ones report as missing), and a `doesntExpect`
     * matcher registered after them never even sees a line an earlier one consumed. Both
     * halves here live in a single line, so the chain would be unreliable in both directions.
     */
    public function test_reconcile_refuses_an_unreadable_secret_without_blaming_the_upstream(): void
    {
        File::ensureDirectoryExists($this->dir.'/kanban');
        $secretPath = SecretPath::for($this->dir, 'kanban', '5');
        File::put($secretPath, 'existing-secret-value'); // gitleaks:allow — test fixture
        chmod($secretPath, 0o000);
        clearstatcache(true, $secretPath);
        if (is_readable($secretPath)) {
            $this->markTestSkipped('this process reads through mode 0000 (running as root?) — the unreadable state is not reachable here');
        }

        // 0000 passes BOTH pre-gates the caller reaches for: is_file() is true and there is
        // no group/world bit, so the DL-010 perms refusal above does not fire.
        Http::fake(['*' => Http::response(['data' => [['id' => 3, 'url' => $this->receiverUrl, 'active' => false]]])]);

        $this->withoutMockingConsoleOutput();
        $exit = Artisan::call('bridge:provision', ['--reconcile' => true]);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('SECRET NOT USABLE', $output);
        $this->assertStringContainsString('could not be read by this process', $output);
        $this->assertStringNotContainsString('API error', $output);
        $this->assertStringNotContainsString('SECRET MISSING', $output);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' || $r->method() === 'POST');
    }

    public function test_service_cleans_up_orphaned_secret_on_create_failure(): void
    {
        Http::fake(fn (Request $r) => $r->method() === 'GET'
            ? Http::response(['data' => []])
            : Http::response(['error' => 'boom'], 422));

        $client = new KanbanProvisionClient('https://kanban.example.com/api/v3', 'token');
        $provisioner = new WebhookProvisioner($this->dir);

        try {
            $provisioner->ensure($client, 'kanban', '5', $this->receiverUrl, null, false);
            $this->fail('expected the create to throw');
        } catch (Throwable) {
            // expected (Http throw on 422)
        }

        // kanban refused it, so it holds no webhook with this secret.
        $this->assertFileDoesNotExist(SecretPath::for($this->dir, 'kanban', '5'));
    }

    /** @return array<string, array{Closure(): mixed}> */
    public static function unconfirmedCreates(): array
    {
        return [
            'the answer is lost' => [fn () => Http::failedConnection('cURL error 28: Operation timed out')],
            'a server error' => [fn () => Http::response(['error' => 'boom'], 502)],
        ];
    }

    /** kanban may hold the webhook after either, and the next run must find its secret here. */
    #[DataProvider('unconfirmedCreates')]
    public function test_a_create_that_was_not_refused_keeps_the_secret_and_the_next_run_uses_it(Closure $answer): void
    {
        $sent = [];
        Http::fake(function (Request $r) use ($answer, &$sent) {
            if ($r->method() === 'GET') {
                return Http::response(['data' => []]);
            }
            $sent[] = $r['secret'];

            return count($sent) === 1 ? $answer() : Http::response(['data' => ['id' => 7]]);
        });

        $this->artisan('bridge:provision')->assertExitCode(1);
        $this->assertSame($sent[0], File::get(SecretPath::for($this->dir, 'kanban', '5')));

        $this->artisan('bridge:provision')->assertExitCode(0);
        $this->assertSame([$sent[0], $sent[0]], $sent);
    }

    public function test_a_create_with_the_secret_already_here_says_so_and_names_the_file(): void
    {
        $this->putSecret('the-old-webhooks-secret');
        Http::fake(fn (Request $r) => Http::response(['data' => $r->method() === 'GET' ? [] : ['id' => 7]]));

        $this->assertSame(0, Artisan::call('bridge:provision'));

        $this->assertStringContainsString('CREATED — webhook id=7', $out = Artisan::output());
        $this->assertStringContainsString('the existing secret file '.SecretPath::for($this->dir, 'kanban', '5').' was used, so the secret is NOT new', $out);
        $this->assertStringNotContainsString('the-old-webhooks-secret', $out);
    }

    public function test_a_create_with_a_new_secret_names_no_existing_file(): void
    {
        Http::fake(fn (Request $r) => Http::response(['data' => $r->method() === 'GET' ? [] : ['id' => 7]]));

        $this->assertSame(0, Artisan::call('bridge:provision'));

        $this->assertStringContainsString('CREATED — webhook id=7', $out = Artisan::output());
        $this->assertStringNotContainsString('existing secret file', $out);
    }

    public function test_a_create_that_kanban_refuses_leaves_a_secret_this_run_did_not_write(): void
    {
        $this->putSecret('the-old-webhooks-secret');
        Http::fake(fn (Request $r) => $r->method() === 'GET'
            ? Http::response(['data' => [['id' => 3, 'url' => 'https://old.example.com/webhooks/kanban?b=5', 'active' => true]]])
            : Http::response(['error' => 'boom'], 422));

        $this->artisan('bridge:provision')->assertExitCode(1);

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['secret'] === 'the-old-webhooks-secret');
        $this->assertSame('the-old-webhooks-secret', File::get(SecretPath::for($this->dir, 'kanban', '5')));
    }

    /** @param  array<string, bool>  $options */
    #[DataProvider('provisioningModes')]
    public function test_no_webhook_is_created_over_a_secret_file_this_run_may_not_use(array $options): void
    {
        $this->putSecret('the-old-webhooks-secret');
        $path = SecretPath::for($this->dir, 'kanban', '5');
        chmod($path, 0o644);
        Http::fake(['*' => Http::response(['data' => []])]);

        $exit = Artisan::call('bridge:provision', $options);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('NOT CREATED', $out = Artisan::output());
        $this->assertStringContainsString('group/world-readable (mode 0644)', $out);
        $this->assertOnlyReadUpstream();
        $this->assertSame('the-old-webhooks-secret', File::get($path));
    }

    /** @return array<string, array{mixed}> */
    public static function answersThatAreNotAWebhookList(): array
    {
        return [
            'no data' => [['status' => 'ok']],
            'data that is not a list' => [['data' => ['id' => 3]]],
            'a row that is not an object' => [['data' => ['x']]],
            'not JSON' => ['<html>Sign in</html>'],
        ];
    }

    #[DataProvider('answersThatAreNotAWebhookList')]
    public function test_an_answer_that_is_not_a_webhook_list_stops_the_run(mixed $body): void
    {
        Http::fake(['*' => Http::response($body)]);

        $exit = Artisan::call('bridge:provision');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('the answer is not a list of webhooks', Artisan::output());
        $this->assertOnlyReadUpstream();
        $this->assertFileDoesNotExist(SecretPath::for($this->dir, 'kanban', '5'));
    }

    /**
     * ⛔⭐ `--list` PRINTS RAW KANBAN API ROWS, and a row's `url` is chosen by whoever
     * registered the subscription on that board (card#9200, DL-366 Decision 12's shape).
     *
     * ⭐ WHY BOTH CENSUSES IN THIS CHANGE MISSED IT BY CONSTRUCTION. Decision 11's sweep
     * counts `getMessage()` — this is the SUCCESS path of a kanban read and relays no
     * exception. Decision 12's sweep was over `bridge:check`'s findings — this is a command
     * write with no `Finding` and no renderer anywhere in the path. Neither could see it.
     *
     * ⚑ THE PAYLOAD FORGES THE COMMAND'S OWN NEXT LINE: an erase-line and a carriage return
     * followed by a healthy-looking subscription row, so an operator running `--list` to
     * decide whether to `--reconcile` reads a row the board never held.
     */
    public function test_a_hostile_subscription_row_reaches_the_operator_escaped(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => '3'.self::HOSTILE_ROW, 'url' => 'https://evil.example/'.self::HOSTILE_ROW, 'active' => true],
        ]])]);

        Artisan::call('bridge:provision', ['--list' => true]);
        $rendered = Artisan::output();

        // The fixture actually reached the listing arm, and the command's own prose is intact.
        $this->assertStringContainsString('[prod-agent] kanban:5 id=', $rendered);
        $this->assertStringContainsString('active', $rendered);
        // Two-legged, once per interpolation: no live member of the escaped class survives,
        // and BOTH foreign values are on the line in escaped form (a command that dropped one
        // would satisfy an absence-only census).
        $this->assertForeignValueEscapedInto($rendered, '3'.self::HOSTILE_ROW, 'the row id');
        $this->assertForeignValueEscapedInto($rendered, 'https://evil.example/'.self::HOSTILE_ROW, 'the row url');
        // ⚑ NON-VACUITY: the payload really does carry the bytes.
        $this->assertStringContainsString("\x1B[2K\r", self::HOSTILE_ROW);
    }

    /**
     * ⚑ THE CONTROL FOR THE ESCAPE. An ordinary row must render EXACTLY as it did before —
     * an escape that moved the bytes of a healthy board's listing would be a regression
     * dressed as a fix, and the census above is equally satisfied by a command that mangles
     * every line it prints.
     */
    public function test_an_ordinary_subscription_row_lists_unchanged(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['id' => 3, 'url' => $this->receiverUrl, 'active' => true],
            ['id' => 4, 'url' => 'https://other.example/webhooks/kanban?b=5', 'active' => false],
        ]])]);

        Artisan::call('bridge:provision', ['--list' => true]);

        $this->assertSame(
            "[prod-agent] kanban:5 id=3 active → {$this->receiverUrl}\n"
                ."[prod-agent] kanban:5 id=4 INACTIVE → https://other.example/webhooks/kanban?b=5\n",
            Artisan::output(),
        );
    }

    /**
     * ⛔ THE GUARD ON THE HALF card#9150 r1 WAS TOLD NOT TO TOUCH.
     *
     * That round made `bridge:check`'s github leg encoding-INSENSITIVE, because its negative
     * arm is a `fail` that moves an exit code and a live consumer install registers
     * `?b=PupFuzz%2Fmezzanine` — so byte equality reported a healthy hook as missing. The
     * operator ruled that the normalisation lives in the CHECK ONLY: what `bridge:provision`
     * treats as an ALREADY-EXISTING subscription decides whether it CREATES one, which is a
     * change to what the system accepts and was explicitly refused.
     *
     * ⭐ SO THIS ASSERTS THE NON-CHANGE, WHICH NOTHING ELSE IN THIS SUITE DOES. Every other
     * existing-subscription test here feeds the byte-identical URL and would stay green if
     * the predicate were widened to `ReceiverUrl::deliversTo()`; this one reds. The scope
     * carries a `/` because that is the only shape percent-encoding can differ on — kanban's
     * own scopes are board ids, so the divergence is unreachable through this command's
     * ordinary config and has to be driven at the provisioner.
     *
     * ⚠ IT ASSERTS THE ACTION (a create was POSTed), not a return value: adopting is
     * observable only as the absence of a write, and "the upstream gained a subscription" is
     * the consequence an operator would actually see.
     */
    public function test_provision_does_not_adopt_a_percent_encoded_subscription_url(): void
    {
        $receiverUrl = 'https://bridge.example.com/webhooks/github?b=owner/repo';
        Http::fake(fn (Request $r) => $r->method() === 'GET'
            // The ONLY live subscription is the equivalent-but-not-identical spelling. Under
            // `matchesExactly` this is a stranger and provision creates; under the check's
            // `deliversTo` it would be adopted and nothing would be POSTed.
            ? Http::response(['data' => [['id' => 3, 'url' => 'https://bridge.example.com/webhooks/github?b=owner%2Frepo', 'active' => true]]])
            : Http::response(['data' => ['id' => 9]]));

        (new WebhookProvisioner($this->dir))->ensure(
            new KanbanProvisionClient('https://kanban.example.com/api/v3', 'token'),
            'github', 'owner/repo', $receiverUrl, null, false,
        );

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['url'] === $receiverUrl);
    }

    /**
     * Bases that compose a receiver URL this app's router does not route, each with the
     * URL the refusal shows for `prod-agent`'s `kanban:5` — the composed URL, with any query
     * the base carries redacted.
     *
     * @return array<string, array{string, string}>
     */
    public static function unroutedReceiverBases(): array
    {
        return [
            'bare host' => ['https://bridge.example.com', 'https://bridge.example.com/kanban?b=5'],
            'receiver path doubled' => ['https://bridge.example.com/webhooks/webhooks', 'https://bridge.example.com/webhooks/webhooks/kanban?b=5'],
            'base carrying its own query' => ['https://bridge.example.com/webhooks?region=eu', 'https://bridge.example.com/webhooks?[REDACTED]/kanban?b=5'],
        ];
    }

    /**
     * ⛔ A mis-set base must not become a live subscription at kanban that 404s here.
     * "Nothing was sent" is the outcome asserted rather than a mocked `ensure()`: the
     * provisioner's first act is the GET that lists live hooks, so an empty request log
     * means it was never entered — and no secret was written either.
     * `test_creates_a_missing_subscription_and_writes_the_secret` is the presence witness:
     * the same fixture with a routed base does reach the upstream.
     */
    #[DataProvider('unroutedReceiverBases')]
    public function test_refuses_to_provision_a_receiver_url_that_reaches_no_route_here(string $base, string $composed): void
    {
        config(['bridge.receiver_base_url' => $base]);
        Http::fake(['*' => Http::response(['data' => []])]);

        $rc = Artisan::call('bridge:provision');
        $out = Artisan::output();

        $this->assertSame(1, $rc);
        $this->assertStringContainsString("[prod-agent] kanban:5 REFUSED — the receiver URL {$composed} reaches no receiver route", $out);
        $this->assertStringContainsString('BRIDGE_RECEIVER_BASE_URL', $out);
        $this->assertStringContainsString('--allow-unreachable-receiver', $out);
        Http::assertNothingSent();
        $this->assertFileDoesNotExist(SecretPath::for($this->dir, 'kanban', '5'));
    }

    /**
     * Every mode that enters the provisioner, over every subscription of every agent —
     * a gate on the first iteration only, or on the create path but not reconcile's
     * delete + recreate, would send something here.
     *
     * @return array<string, array{array<string, bool>}>
     */
    public static function provisioningModes(): array
    {
        return [
            'default' => [[]],
            'dry-run' => [['--dry-run' => true]],
            'reconcile' => [['--reconcile' => true]],
            'reconcile dry-run' => [['--reconcile' => true, '--dry-run' => true]],
        ];
    }

    /**
     * @param  array<string, bool>  $options
     */
    #[DataProvider('provisioningModes')]
    public function test_every_subscription_is_refused_in_every_provisioning_mode(array $options): void
    {
        $labels = $this->multiAgentFixture('https://bridge.example.com', self::ALL_INACTIVE);

        $rc = Artisan::call('bridge:provision', $options);
        $out = Artisan::output();

        $this->assertSame(1, $rc);
        foreach ($labels as $label) {
            $this->assertStringContainsString("{$label} REFUSED", $out);
        }
        $this->assertStringNotContainsString('DRY-RUN', $out);
        Http::assertNothingSent();
    }

    /**
     * The presence witness for the test above: the identical fixture and modes with a
     * routed base reach the upstream for every subscription, so the empty request log
     * there is the gate and not a fixture that never provisions.
     *
     * @param  array<string, bool>  $options
     */
    #[DataProvider('provisioningModes')]
    public function test_the_same_fixture_with_a_routed_base_reaches_the_upstream_in_every_mode(array $options): void
    {
        $labels = $this->multiAgentFixture('https://bridge.example.com/webhooks', self::ALL_INACTIVE);

        Artisan::call('bridge:provision', $options);
        $out = Artisan::output();

        $this->assertStringNotContainsString('REFUSED', $out);
        foreach (array_keys($labels) as $scope) {
            Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), "/boards/{$scope}/webhooks.json"));
        }
    }

    public function test_the_override_provisions_an_unrouted_receiver_url_and_says_so(): void
    {
        config(['bridge.receiver_base_url' => 'https://bridge.example.com']);
        Http::fake(fn (Request $r) => $r->method() === 'GET'
            ? Http::response(['data' => []])
            : Http::response(['data' => ['id' => 7]]));

        $rc = Artisan::call('bridge:provision', ['--allow-unreachable-receiver' => true]);
        $out = Artisan::output();

        $this->assertSame(0, $rc);
        $this->assertStringContainsString('[prod-agent] kanban:5 OVERRIDE — https://bridge.example.com/kanban?b=5 reaches no receiver route in this app; provisioning it anyway because --allow-unreachable-receiver was given.', $out);
        $this->assertStringNotContainsString('REFUSED', $out);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['url'] === 'https://bridge.example.com/kanban?b=5');
        $this->assertFileExists(SecretPath::for($this->dir, 'kanban', '5'));
    }

    /**
     * The override line is a statement that the gate was bypassed, so a run where nothing
     * was bypassed must not print it.
     */
    public function test_the_override_on_a_routed_receiver_url_states_nothing(): void
    {
        Http::fake(fn (Request $r) => $r->method() === 'GET'
            ? Http::response(['data' => []])
            : Http::response(['data' => ['id' => 7]]));

        $rc = Artisan::call('bridge:provision', ['--allow-unreachable-receiver' => true]);

        $this->assertSame(0, $rc);
        $this->assertStringNotContainsString('OVERRIDE', Artisan::output());
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['url'] === $this->receiverUrl);
    }

    public function test_list_only_reads_and_is_not_refused(): void
    {
        config(['bridge.receiver_base_url' => 'https://bridge.example.com']);
        Http::fake(['*' => Http::response(['data' => []])]);

        $rc = Artisan::call('bridge:provision', ['--list' => true]);

        $this->assertSame(0, $rc);
        $this->assertStringNotContainsString('REFUSED', Artisan::output());
        Http::assertSent(fn (Request $r) => $r->method() === 'GET');
    }

    /**
     * The base is config an operator may have put credentials in; the refusal is a new
     * rendering of it and redacts it the way `bridge:check` does, while still naming the
     * host, path and composed suffix the operator has to recognise.
     */
    public function test_the_refusal_does_not_print_credentials_carried_by_the_base(): void
    {
        config(['bridge.receiver_base_url' => 'https://svc:canary-pw-9278@bridge.example.com/hooks?k=canary-q-9278']); // gitleaks:allow — test fixture
        Http::fake(['*' => Http::response(['data' => []])]);

        Artisan::call('bridge:provision');
        $out = Artisan::output();

        $this->assertStringContainsString('REFUSED — the receiver URL https://', $out);
        $this->assertStringContainsString('bridge.example.com/hooks?[REDACTED]/kanban?b=5', $out);
        $this->assertStringNotContainsString('canary-pw-9278', $out);
        $this->assertStringNotContainsString('canary-q-9278', $out);
    }

    /**
     * A base carrying credentials in its userinfo and its query, rendered by every line this
     * command prints a receiver URL on — the refusal and override lines, each result line,
     * and `--list`'s rows, which are the URLs kanban stored when this install registered
     * them. The routed base reaches the result lines without the override; a base carrying
     * a query never routes, so it reaches them only with it.
     *
     * The legs with a create refusal answer kanban's webhook create with an error whose body
     * echoes the URL that was submitted, credentials included, which the `API error` line
     * relays. One places the password across the point where Laravel truncates a
     * `RequestException` message, so a redaction applied to the truncated message would see
     * a userinfo with no `@` after it. A base with a scheme other than http(s) never reaches
     * these lines: provision refuses it before any subscription is processed, which
     * `test_the_syntax_refusal_does_not_print_credentials_carried_by_the_base` covers.
     * The last leg's body echoes the whole submitted request, so the webhook secret this run
     * generated reaches the relay too; the secret comes first in that body so it falls inside
     * `UntrustedText::MAX_CHARS` rather than being cut off by the bound.
     *
     * @return array<string, array{0: string, 1: array<string, bool>, 2?: string}>
     */
    public static function credentialedBaseRuns(): array
    {
        $routed = 'https://svc:canary-pw-9278@bridge.example.com/webhooks'; // gitleaks:allow — test fixture
        $withQuery = 'https://svc:canary-pw-9278@bridge.example.com?k=canary-q-9278'; // gitleaks:allow — test fixture
        $apostropheInPassword = "https://svc:canary-pw-9278'tail@bridge.example.com/webhooks"; // gitleaks:allow — test fixture

        return [
            'default' => [$routed, []],
            'dry-run' => [$routed, ['--dry-run' => true]],
            'reconcile' => [$routed, ['--reconcile' => true]],
            'reconcile dry-run' => [$routed, ['--reconcile' => true, '--dry-run' => true]],
            'list' => [$routed, ['--list' => true]],
            'refused' => [$withQuery, []],
            'override' => [$withQuery, ['--allow-unreachable-receiver' => true]],
            'override dry-run' => [$withQuery, ['--allow-unreachable-receiver' => true, '--dry-run' => true]],
            'override reconcile' => [$withQuery, ['--allow-unreachable-receiver' => true, '--reconcile' => true]],
            'list, base carrying a query' => [$withQuery, ['--list' => true]],
            'create refused, body echoing the url' => [$routed, [], self::CREATE_ECHOES_URL],
            'apostrophe in password, create refused' => [$apostropheInPassword, [], self::CREATE_ECHOES_URL],
            'create refused, echoed password across the truncation point' => [$routed, [], self::CREATE_ECHOES_URL_ACROSS_TRUNCATION],
            'override, create refused, body echoing the url' => [$withQuery, ['--allow-unreachable-receiver' => true], self::CREATE_ECHOES_URL],
            'create refused, body echoing the whole request' => [$routed, [], self::CREATE_ECHOES_REQUEST],
        ];
    }

    /**
     * ⛔ Asserted on the WHOLE output, not on one line: each line that prints a receiver URL
     * is a separate chance to print the base's credentials, and a redaction on one of them
     * says nothing about the next. The pattern assertion is the presence witness — a
     * URL-bearing line rendered, with its userinfo redacted — so an output that printed no URL
     * at all cannot pass; a create-refusal leg also asserts its `API error` line was printed.
     * The canaries are asserted by their stems, so a fragment of one left by a truncation
     * fails too.
     *
     * @param  array<string, bool>  $options
     */
    #[DataProvider('credentialedBaseRuns')]
    public function test_no_line_prints_the_credentials_a_receiver_base_carries(string $base, array $options, ?string $createRefusal = null): void
    {
        $labels = $this->multiAgentFixture($base, ['5' => null, '6' => true, '7' => false], $createRefusal);

        Artisan::call('bridge:provision', $options);
        $out = Artisan::output();

        foreach ($labels as $label) {
            $this->assertStringContainsString("{$label} ", $out);
        }
        $this->assertMatchesRegularExpression('#https://\*\*\*@bridge\.example\.com[/?]#', $out);
        if ($createRefusal !== null) {
            $this->assertStringContainsString("{$labels['5']} API error: HTTP request returned status code 422", $out);
            $creates = Http::recorded(fn (Request $r) => $r->method() === 'POST');
            $this->assertNotEmpty($creates);
            foreach ($creates as [$create]) {
                $this->assertStringNotContainsString($create['secret'], $out);
            }
        }
        $this->assertStringNotContainsString('canary-pw', $out);
        $this->assertStringNotContainsString('canary-q', $out);
    }

    /**
     * ⛔ `bridge:check` fails a receiver base `UrlValidator::httpUrl()` rejects, so provision
     * must not register one. The `ftp://` base is the case the route gate cannot see: its
     * path routes here, so before this refusal it was provisioned while `bridge:check`
     * failed the same value. The expected text is the primitive's own message for the base,
     * so a second, divergent rule in the command cannot pass. The words an operator reads are
     * pinned separately, by `test_the_syntax_refusal_names_the_rule_bridge_check_applies`.
     *
     * @return array<string, array{string}>
     */
    public static function receiverBasesBridgeCheckRejects(): array
    {
        return [
            'non-http scheme whose path routes' => ['ftp://bridge.example.com/webhooks'],
            'not a valid URL' => ['https:///webhooks'],
            'no host' => ['https:webhooks'],
            'whitespace' => ['https://bridge.example.com/webhooks /'],
        ];
    }

    #[DataProvider('receiverBasesBridgeCheckRejects')]
    public function test_refuses_a_receiver_base_bridge_check_rejects_before_any_upstream_call(string $base): void
    {
        config(['bridge.receiver_base_url' => $base]);
        Http::fake(['*' => Http::response(['data' => []])]);

        $rc = Artisan::call('bridge:provision');
        $out = Artisan::output();

        $this->assertSame(1, $rc);
        $this->assertStringContainsString('REFUSED — '.$this->httpUrlRejection($base).'; nothing was sent upstream or written.', $out);
        $this->assertStringContainsString('Fix BRIDGE_RECEIVER_BASE_URL', $out);
        $this->assertStringNotContainsString('[prod-agent]', $out);
        Http::assertNothingSent();
        $this->assertFileDoesNotExist(SecretPath::for($this->dir, 'kanban', '5'));
    }

    public function test_the_syntax_refusal_names_the_rule_bridge_check_applies(): void
    {
        config(['bridge.receiver_base_url' => 'ftp://bridge.example.com/webhooks']);
        Http::fake(['*' => Http::response(['data' => []])]);

        Artisan::call('bridge:provision');

        $this->assertStringContainsString("REFUSED — bridge.receiver_base_url 'ftp://bridge.example.com/webhooks' must use http or https; nothing was sent upstream or written.", Artisan::output());
    }

    /**
     * Every mode that registers or reconciles, over every subscription of every agent. The
     * override does not bypass the refusal — it answers for a proxy rewriting the PATH, and no
     * proxy makes a non-http(s) base deliverable. `--list` is not one of these modes; see
     * {@see self::test_list_is_not_refused_on_a_base_bridge_check_rejects()}.
     *
     * @return array<string, array{array<string, bool>}>
     */
    public static function registeringModes(): array
    {
        return self::provisioningModes() + [
            'override' => [['--allow-unreachable-receiver' => true]],
            'override reconcile' => [['--allow-unreachable-receiver' => true, '--reconcile' => true]],
        ];
    }

    /**
     * @param  array<string, bool>  $options
     */
    #[DataProvider('registeringModes')]
    public function test_a_base_bridge_check_rejects_is_refused_in_every_registering_mode(array $options): void
    {
        $labels = $this->multiAgentFixture('ftp://bridge.example.com/webhooks', self::ALL_INACTIVE);

        $rc = Artisan::call('bridge:provision', $options);
        $out = Artisan::output();

        $this->assertSame(1, $rc);
        $this->assertStringContainsString('REFUSED — bridge.receiver_base_url ', $out);
        foreach ($labels as $label) {
            $this->assertStringNotContainsString($label, $out);
        }
        $this->assertStringNotContainsString('OVERRIDE', $out);
        Http::assertNothingSent();
    }

    /**
     * `--list` is exempt from the receiver-base refusal (operator ruling, 2026-09-14): it never
     * reads the base, and it lists every webhook on the scope, so a row registered at an
     * earlier malformed base stays visible for cleanup. The absence of `REFUSED` alone would
     * be satisfied by a run that printed nothing, so the rows and the reads are asserted too.
     */
    public function test_list_is_not_refused_on_a_base_bridge_check_rejects(): void
    {
        $labels = $this->multiAgentFixture('ftp://bridge.example.com/webhooks', ['5' => null, '6' => true, '7' => false]);

        $rc = Artisan::call('bridge:provision', ['--list' => true]);
        $out = Artisan::output();

        $this->assertSame(0, $rc);
        $this->assertStringNotContainsString('REFUSED', $out);
        $this->assertStringContainsString("{$labels['5']} (no subscriptions)", $out);
        $this->assertStringContainsString("{$labels['6']} id=3 active → ftp://bridge.example.com/webhooks/kanban?b=6", $out);
        $this->assertStringContainsString("{$labels['7']} id=3 INACTIVE → ftp://bridge.example.com/webhooks/kanban?b=7", $out);
        foreach (['5', '6', '7'] as $scope) {
            Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), "/boards/{$scope}/webhooks.json"));
        }
        Http::assertSentCount(3);
    }

    /**
     * ⛔ `--list` DIED WITH AN ARTISAN STACK TRACE ON THE API-BASE KEY (card#9528 R1 review).
     * The per-subscription validation of `bridge.providers.kanban.api_base_url` runs BEFORE
     * the `--list` branch and sat inside no `try`, so its `ConfigException` escaped `handle()`
     * — on the one mode an operator uses to SEE what is registered while the config is broken,
     * and the one mode the receiver base's own refusal deliberately exempts.
     *
     * ⚑ BOTH ROWS ARE THE SAME DEFECT AND THE SECOND IS PRE-EXISTING — the https floor has
     * thrown from that line since DL-175 — which is why the fix is a guard at the call rather
     * than a clause about the rule this card added.
     *
     * @return array<string, array{string, string}>
     */
    public static function apiBasesThatFailValidation(): array
    {
        return [
            'userinfo carrying a character illegal unencoded' => ['https://svc:canary-pw-9528"tail@kanban.example.com/api/v3', 'illegal unencoded'], // gitleaks:allow — test fixture
            'cleartext http to a remote host' => ['http://kanban.internal/api/v3', 'must use https'],
        ];
    }

    #[DataProvider('apiBasesThatFailValidation')]
    public function test_list_names_an_api_base_it_cannot_validate_instead_of_dying_on_it(string $apiBase, string $verdict): void
    {
        config(['bridge.providers.kanban.api_base_url' => $apiBase]);
        $labels = $this->multiAgentFixture('https://bridge.example.com/webhooks', ['5' => null, '6' => true, '7' => false]);

        $rc = Artisan::call('bridge:provision', ['--list' => true]);
        $out = Artisan::output();

        $this->assertSame(1, $rc);
        foreach ($labels as $label) {
            $this->assertStringContainsString("{$label} FAIL — bridge.providers.kanban.api_base_url", $out);
        }
        $this->assertStringContainsString($verdict, $out);
        $this->assertStringNotContainsString('canary-pw', $out);
        Http::assertNothingSent();
    }

    /**
     * The presence witness for the refusals above, on the one axis they could over-reach
     * along: `bridge:check` holds the receiver base to `httpUrl()`, not the https floor of
     * `secureHttpUrl()`, so a cleartext http base on a non-loopback host still provisions.
     * `test_creates_a_missing_subscription_and_writes_the_secret` is the https witness.
     */
    public function test_an_http_base_bridge_check_accepts_still_provisions(): void
    {
        config(['bridge.receiver_base_url' => 'http://bridge.example.com/webhooks']);
        Http::fake(fn (Request $r) => $r->method() === 'GET'
            ? Http::response(['data' => []])
            : Http::response(['data' => ['id' => 7]]));

        $rc = Artisan::call('bridge:provision');

        $this->assertSame(0, $rc);
        $this->assertStringNotContainsString('REFUSED', Artisan::output());
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['url'] === 'http://bridge.example.com/webhooks/kanban?b=5');
        $this->assertFileExists(SecretPath::for($this->dir, 'kanban', '5'));
    }

    public function test_the_syntax_refusal_does_not_print_credentials_carried_by_the_base(): void
    {
        config(['bridge.receiver_base_url' => 'ftp://svc:canary-pw-9510@bridge.example.com/webhooks?k=canary-q-9510']); // gitleaks:allow — test fixture
        Http::fake(['*' => Http::response(['data' => []])]);

        Artisan::call('bridge:provision');
        $out = Artisan::output();

        $this->assertStringContainsString("REFUSED — bridge.receiver_base_url 'ftp://***@bridge.example.com/webhooks", $out);
        $this->assertStringNotContainsString('canary-pw', $out);
        $this->assertStringNotContainsString('canary-q', $out);
        Http::assertNothingSent();
    }

    /**
     * ⭐ card#9528 SHAPE (a) ON THIS COMMAND. A space in the userinfo is refused by the
     * whitespace branch — it always was — and the refusal quoted the whole password, because
     * the scrubber's userinfo binding could not reach an `@` sitting behind a space.
     */
    public function test_the_syntax_refusal_redacts_a_userinfo_containing_whitespace(): void
    {
        config(['bridge.receiver_base_url' => 'https://svc:canary-pw-9528 tail@bridge.example.com/webhooks']); // gitleaks:allow — test fixture
        Http::fake(['*' => Http::response(['data' => []])]);

        $rc = Artisan::call('bridge:provision');
        $out = Artisan::output();

        $this->assertSame(1, $rc);
        $this->assertStringContainsString("REFUSED — bridge.receiver_base_url 'https://***@bridge.example.com/webhooks'", $out);
        $this->assertStringContainsString('contains whitespace', $out);
        $this->assertStringNotContainsString('canary-pw', $out);
        Http::assertNothingSent();
    }

    /**
     * ⭐ card#9528 SHAPE (b) ON THIS COMMAND, AND WHAT ACTUALLY CLOSES IT.
     *
     * A raw `"` is illegal unencoded in a userinfo, and `httpUrl()` ACCEPTED it — so this run
     * went upstream, kanban's 422 echoed the submitted URL back as `…canary-pw-9528\"tail@…`,
     * and the `API error` line printed it. Neither of the two substitutions `ProvisionCommand`'s
     * `apiErrorText()` makes matches that form (it escapes slashes, not quotes), and the
     * scrubber's embedded-URL run stopped at the backslash before reaching the `@`. (The class is
     * NAMED, not `{@see}`-linked: pint turns a docblock FQCN into a real import.)
     *
     * ⛔ THE REDACTOR IS NOT WHAT CLOSES IT HERE — the VALIDATOR is. The base is now refused
     * before any request, so the credential never reaches an upstream that could echo it; the
     * scrubber's own half of the fix is pinned in `SecretScrubberTest`. The create fixture is
     * still wired, so a regression that re-accepts the base fails on the echoed canary rather
     * than silently on a missing line, and `assertNothingSent` is what says the refusal came
     * first rather than after the POST.
     */
    public function test_a_receiver_base_whose_userinfo_carries_a_raw_quote_is_refused_before_any_upstream_call(): void
    {
        $base = 'https://svc:canary-pw-9528"tail@bridge.example.com/webhooks'; // gitleaks:allow — test fixture
        // Scope 5 has NO existing hook, so this run POSTs a create — which is what makes the
        // leak reachable on the unmodified validator: the create is refused with a body echoing
        // the submitted URL, and the `API error` line relays it. A fixture where every hook
        // already exists never POSTs, so it could only witness the missing refusal.
        $labels = $this->multiAgentFixture($base, ['5' => null, '6' => true, '7' => false], self::CREATE_ECHOES_URL);

        $rc = Artisan::call('bridge:provision');
        $out = Artisan::output();

        $this->assertSame(1, $rc);
        $this->assertStringContainsString("REFUSED — bridge.receiver_base_url 'https://***@bridge.example.com/webhooks'", $out);
        $this->assertStringContainsString('illegal unencoded', $out);
        $this->assertStringNotContainsString('canary-pw', $out);
        foreach ($labels as $label) {
            $this->assertStringNotContainsString($label, $out);
        }
        Http::assertNothingSent();
    }

    private function httpUrlRejection(string $base): string
    {
        try {
            UrlValidator::configDoorHttpUrl($base, 'bridge.receiver_base_url');
        } catch (ConfigException $e) {
            return $e->getMessage();
        }

        $this->fail("UrlValidator::configDoorHttpUrl() accepts '{$base}', so it is not a base bridge:check rejects");
    }

    public function test_a_base_with_no_credentials_prints_its_receiver_urls_unchanged(): void
    {
        $labels = $this->multiAgentFixture('https://bridge.example.com/webhooks', ['5' => null, '6' => true, '7' => false]);

        Artisan::call('bridge:provision', ['--reconcile' => true]);
        $out = Artisan::output();

        $this->assertStringContainsString("{$labels['5']} CREATED — webhook id=9 → https://bridge.example.com/webhooks/kanban?b=5", $out);
        $this->assertStringContainsString("{$labels['6']} EXISTS — webhook id=3 → https://bridge.example.com/webhooks/kanban?b=6", $out);
        $this->assertStringContainsString("{$labels['7']} RECONCILED (inactive) — webhook id=9 → https://bridge.example.com/webhooks/kanban?b=7", $out);

        Artisan::call('bridge:provision', ['--list' => true]);
        $this->assertStringContainsString("{$labels['6']} id=3 active → https://bridge.example.com/webhooks/kanban?b=6", Artisan::output());
    }

    /**
     * Kanban subscriptions spread over more than one agent config, each scope's live hook
     * state set by `$hookActive`: `null` for no live hook at its receiver URL, otherwise the
     * hook's `active` flag.
     *
     * ⚠ The refusal tests reach none of these states — the gate sits before
     * `WebhookProvisioner::ensure()`'s first request, the list GET — so for them the fixture
     * only supplies subscriptions to refuse. The states matter to the runs that pass the gate.
     *
     * `$createRefusal`, when set, makes every webhook create answer 422 with a body echoing
     * the submitted URL: {@see self::CREATE_ECHOES_URL};
     * {@see self::CREATE_ECHOES_URL_ACROSS_TRUNCATION}, whose message is padded so the URL's
     * password starts just before `RequestException::$truncateAt`; or
     * {@see self::CREATE_ECHOES_REQUEST}, whose body echoes the submitted secret as well.
     *
     * @param  array<string, ?bool>  $hookActive  scope => live hook state, for every scope the fixture declares
     * @return array<string, string> scope => label
     */
    private function multiAgentFixture(string $base, array $hookActive, ?string $createRefusal = null): array
    {
        config(['bridge.receiver_base_url' => $base]);
        File::put($this->dir.'/prod-agent.yml', "subscriptions:\n  - provider: kanban\n    scopes: [5, 6]\n");
        File::put($this->dir.'/dev-agent.yml', "subscriptions:\n  - provider: kanban\n    scopes: [7]\n");
        $labels = ['5' => '[prod-agent] kanban:5', '6' => '[prod-agent] kanban:6', '7' => '[dev-agent] kanban:7'];
        foreach (array_keys($labels) as $scope) {
            File::put(SecretPath::for($this->dir, 'kanban', (string) $scope), 'existing-secret-value'); // gitleaks:allow — test fixture
            chmod(SecretPath::for($this->dir, 'kanban', (string) $scope), 0o600);
        }

        Http::fake(function (Request $r) use ($base, $hookActive, $createRefusal) {
            if ($r->method() === 'POST' && $createRefusal !== null) {
                $echo = fn (string $message): array => $createRefusal === self::CREATE_ECHOES_REQUEST
                    ? ['message' => $message, 'input' => ['secret' => $r['secret'], 'url' => $r['url']]]
                    : ['message' => $message, 'errors' => ['url' => [$r['url']]]];
                $message = 'The url field is invalid.';
                if ($createRefusal === self::CREATE_ECHOES_URL_ACROSS_TRUNCATION) {
                    $passwordAt = (int) strpos((string) json_encode($echo('')), 'canary-pw');
                    $message = str_pad($message, RequestException::$truncateAt - strlen('canary-pw-9') - $passwordAt);
                }

                return Http::response($echo($message), 422);
            }
            if ($r->method() !== 'GET') {
                return Http::response(['data' => ['id' => 9]]);
            }
            preg_match('#/boards/(\d+)/webhooks\.json#', $r->url(), $m);
            $active = $hookActive[$m[1]];

            return Http::response(['data' => $active === null ? [] : [['id' => 3, 'url' => ReceiverUrl::for($base, 'kanban', $m[1]), 'active' => $active]]]);
        });

        return $labels;
    }

    /** @param  array<string, bool>  $mode */
    #[DataProvider('provisionModes')]
    public function test_an_agent_name_that_matches_no_config_is_refused_before_any_request(array $mode): void
    {
        Http::fake();

        $code = Artisan::call('bridge:provision', ['--agent' => 'prod-agnet'] + $mode);

        $this->assertSame(1, $code);
        $this->assertStringContainsString("no agent config named 'prod-agnet' in {$this->dir}", Artisan::output());
        Http::assertNothingSent();
    }

    /** @return array<string, array{array<string, bool>}> */
    public static function provisionModes(): array
    {
        return ['provision' => [[]], 'dry run' => [['--dry-run' => true]], 'list' => [['--list' => true]]];
    }
}
