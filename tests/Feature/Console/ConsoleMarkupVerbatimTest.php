<?php

namespace Tests\Feature\Console;

use App\Bridge\Check\CheckTextRenderer;
use App\Bridge\Support\Finding;
use App\Bridge\Tools\ToolsCallStdio;
use App\Console\Commands\Bridge\BridgeCommand;
use App\Models\AgentDispatch;
use App\Models\WebhookEvent;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\ConsoleTable;
use Tests\Support\FakeToolsCallStdio;
use Tests\Support\TempPath;
use Tests\TestCase;

/**
 * Text that looks like Symfony console markup must leave a bridge command as it came in. The
 * formatter answers the three shapes differently: it throws on an unknown colour, it drops the
 * backslash of an escaped bracket (which breaks a JSON document), and it removes a known style tag.
 */
class ConsoleMarkupVerbatimTest extends TestCase
{
    use RefreshDatabase;

    private const UNKNOWN_COLOUR = 'Fix <fg=nosuch>the gate';

    private const ESCAPED_BRACKETS = 'Fix \\<b\\> the gate';

    private const STYLE_TAG = 'Fix <info>the</info> gate';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = TempPath::unique('console-markup');
        File::ensureDirectoryExists($this->dir.'/state');
        config(['bridge.config_dir' => $this->dir, 'bridge.secret_dir' => $this->dir]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function markup(): array
    {
        return [
            'an unknown colour' => [self::UNKNOWN_COLOUR],
            'escaped brackets' => [self::ESCAPED_BRACKETS],
            'a style tag' => [self::STYLE_TAG],
        ];
    }

    /** @return iterable<string, array{string, string, ?string}> */
    public static function inboxMounts(): iterable
    {
        foreach (self::markup() as $name => [$text]) {
            yield "{$name}, plain" => [$text, 'plain', null];
            yield "{$name}, claude-code" => [$text, 'claude-code', null];
            yield "{$name}, auto under a hook" => [$text, 'auto', 'PreToolUse'];
        }
    }

    #[DataProvider('inboxMounts')]
    public function test_the_inbox_hands_over_the_summary_unchanged_and_marks_it_seen(string $text, string $format, ?string $hookEvent): void
    {
        File::put($this->dir.'/state/inbox.jsonl', json_encode(['id' => 'e:1', 'kind' => 'new_card', 'summary' => $text])."\n");
        if ($hookEvent !== null) {
            $this->app->instance(ToolsCallStdio::class, new FakeToolsCallStdio((string) json_encode(['hook_event_name' => $hookEvent])));
        }

        $this->assertSame(0, Artisan::call('bridge:inbox', ['--hook-format' => $format]));

        $output = Artisan::output();
        $context = $format === 'plain'
            ? rtrim($output, "\n")
            : json_decode($output, true, flags: JSON_THROW_ON_ERROR)['hookSpecificOutput']['additionalContext'];
        $this->assertSame("## Kanban bridge — new activity\n- **new_card** — {$text}", $context);
        $this->assertSame(['e:1'], json_decode(File::get($this->dir.'/state/inbox-seen.json'), true));
    }

    #[DataProvider('markup')]
    public function test_inspect_prints_the_payload_and_the_table_cells_unchanged(string $text): void
    {
        $event = WebhookEvent::create([
            'delivery_id' => $text, 'provider' => 'kanban', 'scope_id' => '5', 'event_type' => 'task.created',
            'actor_id' => '999', 'payload' => ['payload' => ['name' => $text]],
        ]);
        AgentDispatch::create(['webhook_event_id' => $event->id, 'agent_name' => 'me', 'error_message' => $text]);

        $this->assertSame(0, Artisan::call('bridge:inspect', ['id' => $event->id]));

        $output = Artisan::output();
        $this->assertSame(1, preg_match('/^payload:\n(\{.*?^\})$/ms', $output, $document), $output);
        $this->assertSame(['payload' => ['name' => $text]], json_decode($document[1], true, flags: JSON_THROW_ON_ERROR));
        ConsoleTable::assertRow($output, 'delivery_id', $text);
        ConsoleTable::assertCells($output, ['me', 'errored', '', $text]);
    }

    /** The unknown colour used to end the run at the first board, so the second one proves it goes on. */
    public function test_provision_relays_an_api_error_and_goes_on_to_the_next_board(): void
    {
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/token', 'placeholder');
        chmod($this->dir.'/kanban/token', 0o600);
        File::put($this->dir.'/prod-agent.yml', "subscriptions:\n  - provider: kanban\n    scopes: [5, 6]\n");
        config([
            'bridge.receiver_base_url' => 'https://bridge.example.com/webhooks',
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
        ]);
        Http::fake(['*' => Http::response(self::UNKNOWN_COLOUR.' '.self::STYLE_TAG, 422)]);

        $this->assertSame(1, Artisan::call('bridge:provision'));

        $output = Artisan::output();
        foreach (['5', '6'] as $board) {
            $this->assertMatchesRegularExpression(
                "/kanban:{$board} API error: .*".preg_quote(self::UNKNOWN_COLOUR.' '.self::STYLE_TAG, '/').'/s',
                $output,
            );
        }
    }

    #[DataProvider('markup')]
    public function test_every_line_method_and_the_database_guard_print_the_text_unchanged(string $text): void
    {
        $command = new class extends BridgeCommand
        {
            protected $signature = 'test:markup';

            public function write(string $text, BufferedOutput $diagnostics): void
            {
                $this->line($text);
                $this->info($text);
                $this->warn($text);
                $this->error($text);
                $this->line($text, null, 'vvv');
                $this->guardDatabase(static fn () => throw new PDOException($text), $diagnostics);
            }
        };
        $command->setOutput(new OutputStyle(new ArrayInput([]), $buffer = new BufferedOutput));

        $command->write($text, $diagnostics = new BufferedOutput);

        $this->assertSame(str_repeat($text."\n", 4), $buffer->fetch(), 'the fifth line is above this verbosity');
        $this->assertStringContainsString("({$text})\n", $diagnostics->fetch());
    }

    #[DataProvider('markup')]
    public function test_the_check_report_prints_a_finding_unchanged(string $text): void
    {
        $renderer = new CheckTextRenderer(new OutputStyle(new ArrayInput([]), $buffer = new BufferedOutput));

        $renderer->emitFinding(Finding::warn($text));

        $this->assertSame("WARN: {$text}\n", $buffer->fetch());
    }
}
