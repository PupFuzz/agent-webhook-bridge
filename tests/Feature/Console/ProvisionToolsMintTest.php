<?php

namespace Tests\Feature\Console;

use App\Bridge\Support\ProcessIdentity;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\Support\OwnedFilesProcessIdentity;
use Tests\TestCase;

/** Who may mint a board-tools bearer, and what the mint may write over. */
class ProvisionToolsMintTest extends TestCase
{
    private string $dir;

    private string $token;

    private string $webhookSecret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/provision-tools-mint-'.uniqid();
        $this->token = $this->dir.'/tokens/impl';
        $this->webhookSecret = $this->dir.'/kanban/webhook-secret-scope-5';
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->webhookSecret, 'made-up');
        File::put($this->dir.'/impl.yml', "subscriptions: []\nboard_tools:\n  enabled: true\n  transport: http\n  auth:\n    token_path: {$this->token}\n  board_id: 10\n  swimlane_id: 4\n  create_stage_id: 55\n");
        config(['bridge.config_dir' => $this->dir, 'bridge.secret_dir' => $this->dir]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function runAs(int $euid, int $receiver): void
    {
        $this->app->instance(ProcessIdentity::class, new OwnedFilesProcessIdentity($euid, [$this->webhookSecret => $receiver]));
    }

    private function assertRefusedUntouched(string $reason, bool $dryRun = false): void
    {
        $this->assertSame(1, Artisan::call('bridge:provision-tools', ['--dry-run' => $dryRun]));
        $this->assertStringContainsString($reason, Artisan::output());
        $this->assertDirectoryDoesNotExist(dirname($this->token));
    }

    public function test_root_is_refused_before_anything_is_written_and_told_whom_to_run_as(): void
    {
        $this->runAs(0, receiver: 33);

        $this->assertRefusedUntouched("{$this->webhookSecret} is owned by www-data: run it as www-data");
        $this->assertRefusedUntouched('this process runs as root', dryRun: true);
    }

    public function test_root_is_refused_on_an_install_with_no_webhook_secret(): void
    {
        File::delete($this->webhookSecret);
        $this->app->instance(ProcessIdentity::class, new OwnedFilesProcessIdentity(0, [$this->dir => 33]));

        $this->assertRefusedUntouched("{$this->dir} is owned by www-data: run it as www-data");
    }

    public function test_a_user_who_does_not_own_the_webhook_secrets_is_refused(): void
    {
        $this->runAs(1000, receiver: 33);

        $this->assertRefusedUntouched("{$this->webhookSecret} is owned by www-data and this process runs as bridge");
    }

    public function test_a_user_who_cannot_list_the_receivers_secret_folders_is_refused(): void
    {
        $folder = dirname($this->webhookSecret);
        $this->app->instance(ProcessIdentity::class, new OwnedFilesProcessIdentity(1000, [$folder => 33]));
        chmod($folder, 0);
        try {
            if (@scandir($folder) !== false) {
                $this->markTestSkipped('this user can list a folder of mode 000 (root)');
            }
            $this->assertRefusedUntouched("{$folder} is owned by www-data and this process runs as bridge");
        } finally {
            chmod($folder, 0o700);
        }
    }

    public function test_a_user_who_does_not_own_the_secret_directory_is_refused(): void
    {
        $this->app->instance(ProcessIdentity::class, new OwnedFilesProcessIdentity(1000, [$this->dir => 33]));

        $this->assertRefusedUntouched("{$this->dir} is owned by www-data and this process runs as bridge");
    }

    public function test_the_owner_of_the_webhook_secrets_mints_an_owner_only_bearer(): void
    {
        $this->runAs(33, receiver: 33);

        $this->assertSame(0, Artisan::call('bridge:provision-tools'));
        $this->assertSame(0o600, fileperms($this->token) & 0o777);
        $this->assertSame(64, strlen((string) file_get_contents($this->token)));
    }

    public function test_a_dangling_link_at_the_bearer_path_is_not_written_through(): void
    {
        $this->runAs(33, receiver: 33);
        mkdir(dirname($this->token), 0o700);
        symlink($this->dir.'/elsewhere', $this->token);

        $this->assertSame(1, Artisan::call('bridge:provision-tools'));
        $this->assertStringContainsString('something that is not a regular file is already at', Artisan::output());
        $this->assertFileDoesNotExist($this->dir.'/elsewhere');
    }
}
