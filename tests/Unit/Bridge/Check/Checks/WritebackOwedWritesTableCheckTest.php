<?php

namespace Tests\Unit\Bridge\Check\Checks;

use App\Bridge\Check\Checks\WritebackOwedWritesTableCheck;
use App\Bridge\Scheduling\Handlers\OwedWriteRetryJob;
use App\Bridge\Scheduling\JobRegistry;
use App\Bridge\Support\Severity;
use App\Models\WebhookEvent;
use App\Models\WritebackOwedWrite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MaterializesChecks;
use Tests\TestCase;

/**
 * The owed-write table leg (card#10849 / DL-440). Every golden fixture install has the table,
 * so the golden suite pins only this leg's silence; the FAIL arm — the one an unmigrated
 * upgrade reaches — and the could-not-ask arm are measured here.
 */
class WritebackOwedWritesTableCheckTest extends TestCase
{
    use MaterializesChecks;
    use RefreshDatabase;

    public function test_a_present_table_says_nothing(): void
    {
        $this->assertSame([], $this->findingsOf(new WritebackOwedWritesTableCheck));
    }

    public function test_owed_writes_with_no_clock_retry_warn_naming_the_key(): void
    {
        $this->oweOne();
        config(['bridge.jobs.enabled' => false]);

        $findings = $this->findingsOf(new WritebackOwedWritesTableCheck);

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Warn, $findings[0]->severity);
        $this->assertStringContainsString('BRIDGE_JOBS_ENABLED=false', $findings[0]->summary);
        $this->assertSame(
            'remove what stops the retry sweep (the first line names it after the dash: a setting, a periodic job or an error); after a change to .env, run `php artisan config:cache` again if the config is cached; then re-run bridge:check',
            $findings[0]->remedy,
        );
        $this->assertStringContainsString('given up loudly after 6 hours', (string) $findings[0]->detail);
    }

    public function test_owed_writes_with_the_retry_sweep_in_place_say_nothing(): void
    {
        $this->oweOne();
        app(JobRegistry::class)->insert(OwedWriteRetryJob::spec());

        $this->assertSame([], $this->findingsOf(new WritebackOwedWritesTableCheck));
    }

    public function test_a_gap_with_nothing_owed_says_nothing(): void
    {
        config(['bridge.jobs.enabled' => false]);

        $this->assertSame([], $this->findingsOf(new WritebackOwedWritesTableCheck));
    }

    private function oweOne(): void
    {
        $event = WebhookEvent::query()->create([
            'delivery_id' => 'check-owed-1', 'provider' => 'kanban', 'scope_id' => '5', 'event_type' => 'task.moved', 'payload' => [],
        ]);
        WritebackOwedWrite::query()->create([
            'subject_key' => sha1('check-owed'), 'provider' => 'kanban', 'scope_id' => '5', 'handler' => 'probe_write',
            'debounce_key' => '', 'target_id' => '1', 'agent_name' => 'prod-agent', 'payload' => [],
            'webhook_event_id' => $event->id, 'queued_at' => now(), 'attempts' => 1,
        ]);
    }

    public function test_a_missing_table_fails_and_names_the_remedy(): void
    {
        $file = glob(database_path('migrations/*_create_writeback_owed_writes_table.php'));
        $this->assertCount(1, $file, 'the owed-write migration has been renamed or split');
        $migration = require $file[0];

        // Through the migration's own down()/up(): DDL commits RefreshDatabase's transaction on
        // MariaDB, so an unrestored drop would take the table from every later test.
        $migration->down();
        try {
            $findings = $this->findingsOf(new WritebackOwedWritesTableCheck);
        } finally {
            $migration->up();
        }

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Fail, $findings[0]->severity);
        $this->assertStringContainsString('writeback_owed_writes', $findings[0]->summary);
        $this->assertStringContainsString('php artisan migrate', (string) $findings[0]->remedy);
    }

    public function test_a_database_that_cannot_be_asked_is_unvalidated_not_missing(): void
    {
        $default = config('database.default');
        config([
            'database.default' => 'checktest',
            'database.connections.checktest' => ['driver' => 'sqlite', 'database' => '/nonexistent-directory-for-a-bridge-check-test/bridge.sqlite'],
        ]);
        try {
            $findings = $this->findingsOf(new WritebackOwedWritesTableCheck);
        } finally {
            // Back before teardown, which rolls back and audits the DEFAULT connection.
            config(['database.default' => $default]);
        }

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Unvalidated, $findings[0]->severity);
    }
}
