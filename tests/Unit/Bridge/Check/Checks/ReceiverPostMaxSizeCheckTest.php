<?php

namespace Tests\Unit\Bridge\Check\Checks;

use App\Bridge\Check\Checks\ReceiverPostMaxSizeCheck;
use App\Bridge\Support\Finding;
use App\Bridge\Support\ReceiverPhpLimits;
use App\Bridge\Support\Severity;
use Illuminate\Support\Facades\File;
use Tests\Support\MaterializesChecks;
use Tests\TestCase;

/**
 * The web SAPI's post_max_size against bridge.max_body_bytes (card#12576): warn below the cap,
 * silent-ok at or above it and at 0 (no limit), and UNMEASURED — never `ok` — with no record.
 */
class ReceiverPostMaxSizeCheckTest extends TestCase
{
    use MaterializesChecks;

    private string $state;

    protected function setUp(): void
    {
        parent::setUp();
        $this->state = sys_get_temp_dir().'/rpms-'.uniqid();
        File::ensureDirectoryExists($this->state);
        config(['bridge.state_dir' => $this->state, 'bridge.max_body_bytes' => 1048576]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->state);
        parent::tearDown();
    }

    private function recorded(string $postMaxSize, string $sapi = 'fpm-fcgi'): void
    {
        ReceiverPhpLimits::observe($sapi, '8.5', '/etc/php/8.5/fpm/php.ini', ['post_max_size' => $postMaxSize]);
    }

    private function only(): Finding
    {
        $findings = $this->findingsOf(new ReceiverPostMaxSizeCheck);
        $this->assertCount(1, $findings);

        return $findings[0];
    }

    public function test_a_web_value_below_the_cap_warns_with_the_value_the_file_and_the_reload(): void
    {
        $this->recorded('512K');

        $f = $this->only();

        $this->assertSame(Severity::Warn, $f->severity);
        $this->assertStringContainsString('512K (524288 B)', $f->message);
        $this->assertStringContainsString('below bridge.max_body_bytes 1048576 B', $f->message);
        $this->assertStringStartsWith('raise post_max_size to at least 1M in /etc/php/8.5/fpm/php.ini', (string) $f->remedy);
        $this->assertStringContainsString('`sudo grep -rn post_max_size /etc/php/8.5/fpm/`', (string) $f->remedy);
        $this->assertStringContainsString('`sudo systemctl reload php8.5-fpm`', (string) $f->remedy);
        // Only a served webhook rewrites the record, so a re-run before it repeats this line.
        $this->assertStringEndsWith('re-run bridge:check after the next webhook delivery, which records the new limit', (string) $f->remedy);
    }

    public function test_the_warning_says_a_delivery_over_the_limit_is_refused_and_how_the_log_names_it(): void
    {
        $this->recorded('512K');

        $message = $this->only()->message;

        $this->assertStringContainsString('a delivery over it is refused with 413 before the bridge reads it, and the sender does not retry it', $message);
        $this->assertStringContainsString('`bridge receiver: 413 post_max_size_exceeded`', $message);
    }

    public function test_the_minimum_named_is_the_cap_rounded_up_to_whole_mebibytes(): void
    {
        config(['bridge.max_body_bytes' => 1048577]);
        $this->recorded('1M');

        $this->assertStringContainsString('at least 2M', $this->only()->message);
    }

    public function test_apache_mod_php_is_told_to_reload_apache(): void
    {
        $this->recorded('256K', 'apache2handler');

        $this->assertStringContainsString('sudo systemctl reload apache2', $this->only()->message);
    }

    public function test_a_web_value_at_or_above_the_cap_is_ok(): void
    {
        $this->recorded('1M');
        $this->assertSame(Severity::Ok, $this->only()->severity);

        $this->recorded('8M');
        $this->assertSame(Severity::Ok, $this->only()->severity);
    }

    public function test_zero_is_no_limit_and_ok(): void
    {
        $this->recorded('0');

        $f = $this->only();
        $this->assertSame(Severity::Ok, $f->severity);
        $this->assertStringContainsString('no limit', $f->message);
    }

    public function test_no_record_is_unmeasured_with_the_commands_and_never_ok(): void
    {
        $f = $this->only();

        $this->assertSame(Severity::Unvalidated, $f->severity);
        $this->assertStringContainsString('UNMEASURED', $f->message);
        $this->assertStringContainsString("-i | grep -E '^(Loaded Configuration File|post_max_size)'", $f->message);
        $this->assertStringContainsString('at least 1M', $f->summary);
        $this->assertSame('re-run bridge:check after the next webhook delivery; if this line stays, the log says why (`could not record the web PHP limits`)', $f->remedy);
    }

    public function test_a_size_the_check_cannot_read_is_unmeasured_and_says_how_to_write_it(): void
    {
        $this->recorded('lots');

        $f = $this->only();

        $this->assertSame(Severity::Unvalidated, $f->severity);
        $this->assertStringContainsString("reported post_max_size 'lots'", $f->summary);
        $this->assertStringStartsWith('write post_max_size as a whole number of bytes, K, M or G, at least 1M, in /etc/php/8.5/fpm/php.ini', (string) $f->remedy);
    }

    public function test_this_cli_process_never_records_itself(): void
    {
        ReceiverPhpLimits::observeThisProcess();

        $this->assertNull(ReceiverPhpLimits::read());
        $this->assertSame(Severity::Unvalidated, $this->only()->severity);
    }

    public function test_a_record_this_user_cannot_read_asks_for_a_run_as_its_writer(): void
    {
        $this->recorded('8M');
        chmod(ReceiverPhpLimits::path(), 0);

        $f = $this->only();

        $this->assertSame(Severity::Unvalidated, $f->severity);
        $this->assertStringStartsWith('re-run bridge:check as the user the receiver runs as', (string) $f->remedy);
    }

    public function test_an_unreadable_size_is_unmeasured(): void
    {
        $this->recorded('lots');

        $this->assertSame(Severity::Unvalidated, $this->only()->severity);
    }
}
