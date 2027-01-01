<?php

namespace Tests\Feature\Writeback;

use App\Bridge\Support\ProcessIdentity;
use App\Bridge\Writeback\TokenNameRecord;
use Illuminate\Support\Facades\File;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Tests\Support\TempPath;
use Tests\TestCase;

/**
 * The name record beside a token file, against the framework's `TOKENS.md` § The token name record
 * (version 1). Every case names the row of the table in `docs/writeback.md` it belongs to, and the
 * text it expects is read from that row, so the doc and the reader cannot give different answers.
 * The doc's prose column is not checked.
 */
class TokenNameRecordTest extends TestCase
{
    private const TOKEN = 'not-a-real-token';

    private const NAME = 'myproject-pm-gh-bridge-hooks';

    /** The framework's test vector: the fingerprint of TOKEN. */
    private const VECTOR = '{"version": 1, "name": "myproject-pm-gh-bridge-hooks", "fp": "sha256:c4afaac6"}'."\n";

    private string $dir;

    private string $tokenFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = TempPath::unique('token-name-record');
        File::ensureDirectoryExists($this->dir);
        $this->tokenFile = $this->dir.'/token';
        File::put($this->tokenFile, self::TOKEN."\n");
        chmod($this->tokenFile, 0o600);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_the_frameworks_test_vector_gives_the_name(): void
    {
        $this->assertSame('sha256:c4afaac6', 'sha256:'.substr(hash('sha256', self::TOKEN), 0, 8));
        $this->record(self::VECTOR);

        $this->assertReports('named', $this->describe());
    }

    public function test_no_record(): void
    {
        $this->assertReports('absent', $this->describe());
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function contents(): array
    {
        $record = fn (array $fields): string => (string) json_encode([...['version' => 1, 'name' => self::NAME, 'fp' => 'sha256:c4afaac6'], ...$fields]);
        $without = fn (string $field): string => (string) json_encode(array_diff_key(['version' => 1, 'name' => self::NAME, 'fp' => 'sha256:c4afaac6'], [$field => true]));

        return [
            'an unknown field is ignored' => ['named', $record(['note' => "\u{1b}[31m"])],
            'exactly 512 bytes' => ['named', str_pad($record([]), 512)],
            '513 bytes' => ['malformed', str_pad($record([]), 513)],
            'an empty file' => ['malformed', ''],
            'not JSON' => ['malformed', "\x1b]0;title\x07"],
            'a JSON list' => ['malformed', '['.$record([]).']'],
            'a JSON string' => ['malformed', '"'.self::NAME.'"'],
            'two objects' => ['malformed', $record([])."\n".$record([])],
            'a byte order mark' => ['malformed', "\u{FEFF}".$record([])],
            'not UTF-8' => ['malformed', str_replace('}', ', "note": "'."\xff".'"}', $record([]))],
            'no version' => ['malformed', $without('version')],
            'version true' => ['malformed', $record(['version' => true])],
            'version 1.0' => ['malformed', str_replace('"version":1', '"version":1.0', $record([]))],
            'version as text' => ['malformed', $record(['version' => '1'])],
            'a later version' => ['version', $record(['version' => 2])],
            'a later version is judged before its other fields' => ['version', '{"version": 2}'],
            'no name' => ['malformed', $without('name')],
            'an empty name' => ['malformed', $record(['name' => ''])],
            'a name that is no text' => ['malformed', $record(['name' => 7])],
            'a name with a capital' => ['malformed', $record(['name' => 'Myproject'])],
            'a name with a double hyphen' => ['malformed', $record(['name' => 'a--b'])],
            'a name that ends in a hyphen' => ['malformed', $record(['name' => 'a-'])],
            'a name that ends in a newline' => ['malformed', $record(['name' => self::NAME."\n"])],
            'a name with an escape sequence' => ['malformed', $record(['name' => "a\u{1b}[31m"])],
            'a name of 41 characters' => ['malformed', $record(['name' => str_repeat('a', 41)])],
            'no fp' => ['malformed', $without('fp')],
            'an fp with capitals' => ['malformed', $record(['fp' => 'sha256:C4AFAAC6'])],
            'an fp of 9 digits' => ['malformed', $record(['fp' => 'sha256:c4afaac60'])],
            'an fp that ends in a newline' => ['malformed', $record(['fp' => "sha256:c4afaac6\n"])],
            'the fp of another token' => ['other-token', $record(['fp' => 'sha256:00000000'])],
        ];
    }

    #[DataProvider('contents')]
    public function test_the_content_of_a_record(string $case, string $content): void
    {
        $this->record($content);

        $this->assertReports($case, $this->describe());
    }

    public function test_a_name_of_40_characters_is_accepted(): void
    {
        $name = str_repeat('a', 40);
        $this->record(str_replace(self::NAME, $name, self::VECTOR));

        $this->assertSame($name, $this->describe());
    }

    public function test_a_group_or_other_bit_is_refused_before_the_content_is_judged(): void
    {
        foreach ([0o640, 0o604, 0o610, 0o602] as $mode) {
            $this->record('not JSON', $mode);

            $this->assertReports('refused', $this->describe());
        }
    }

    public function test_a_record_of_another_account_than_the_token_files_is_refused(): void
    {
        $this->record(self::VECTOR);
        $identity = Mockery::mock(ProcessIdentity::class);
        $identity->shouldReceive('ownerOf')->with(realpath($this->tokenFile))->andReturn((int) fileowner($this->tokenFile) + 1);
        $this->app->instance(ProcessIdentity::class, $identity);

        $this->assertReports('refused', $this->describe());
    }

    public function test_a_record_that_is_no_regular_file_is_not_opened(): void
    {
        mkdir($this->tokenFile.'.name', 0o700);
        $this->assertReports('unreadable', $this->describe());
        rmdir($this->tokenFile.'.name');

        posix_mkfifo($this->tokenFile.'.name', 0o600);
        $this->assertReports('unreadable', $this->describe());
    }

    /**
     * The test swaps the record between a regular file and a FIFO while another process reads it,
     * until that process has opened a FIFO that took the file's place after the regular-file check:
     * the only way to `malformed` here. An open that waits for a writer stays in that process and
     * ends at the time limit.
     */
    public function test_a_fifo_that_takes_the_records_place_before_the_open_cannot_hang_the_read(): void
    {
        $file = $this->dir.'/regular';
        $fifo = $this->dir.'/fifo';
        File::put($file, self::VECTOR);
        chmod($file, 0o600);
        posix_mkfifo($fifo, 0o600);
        link($file, $this->tokenFile.'.name');
        $reader = new Process([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1];
            Illuminate\Container\Container::getInstance()->bind(App\Bridge\Support\ProcessIdentity::class, App\Bridge\Support\SystemProcessIdentity::class);
            do {
                $said = App\Bridge\Writeback\TokenNameRecord::describe($argv[2], $argv[3]);
            } while ($said !== 'UNNAMED (record malformed)');
            PHP, base_path('vendor/autoload.php'), $this->tokenFile, self::TOKEN], timeout: 20);

        $reader->start();
        try {
            while ($reader->isRunning()) {
                foreach ([$fifo, $file] as $next) {
                    link($next, $this->dir.'/next');
                    rename($this->dir.'/next', $this->tokenFile.'.name');
                }
                $reader->checkTimeout();
            }
        } catch (ProcessTimedOutException) {
            $this->fail('the reader did not get past a FIFO within the time limit: its open of the record waits for a writer');
        }

        $this->assertSame(0, $reader->getExitCode(), $reader->getErrorOutput());
    }

    public function test_a_record_this_user_may_not_read(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('root reads a file of any mode');
        }
        $this->record(self::VECTOR, 0o000);

        $this->assertReports('unreadable', $this->describe());
    }

    public function test_a_record_link_is_judged_by_the_file_it_leads_to(): void
    {
        $target = $this->dir.'/elsewhere';
        symlink($target, $this->tokenFile.'.name');
        $this->assertReports('unreadable', $this->describe());

        File::put($target, self::VECTOR);
        chmod($target, 0o644);
        $this->assertReports('refused', $this->describe());

        chmod($target, 0o600);
        $this->assertReports('named', $this->describe());
    }

    public function test_the_record_is_beside_the_file_a_token_link_leads_to(): void
    {
        $link = $this->dir.'/link';
        symlink($this->tokenFile, $link);
        $this->record(str_replace(self::NAME, 'beside-the-link', self::VECTOR), 0o600, $link);
        $this->assertReports('absent', TokenNameRecord::describe($link, self::TOKEN));

        $this->record(self::VECTOR);
        $this->assertReports('named', TokenNameRecord::describe($link, self::TOKEN));
    }

    private function describe(): string
    {
        return TokenNameRecord::describe($this->tokenFile, self::TOKEN);
    }

    private function record(string $content, int $mode = 0o600, ?string $tokenFile = null): void
    {
        $path = ($tokenFile ?? $this->tokenFile).'.name';
        File::put($path, $content);
        chmod($path, $mode);
    }

    /** What the doc's row `$case` says the line prints, for the record of {@see NAME} and version 2. */
    private function assertReports(string $case, string $actual): void
    {
        $doc = (string) file_get_contents(base_path('docs/writeback.md'));
        $this->assertSame(1, preg_match('/<!-- token-name-record:begin -->\n(.*?)<!-- token-name-record:end -->/s', $doc, $table), 'the token-name-record table is gone from docs/writeback.md');
        $this->assertSame(1, preg_match('/^\| `'.preg_quote($case, '/').'` \|.*\| `([^`]+)` \|$/m', $table[1], $row), "docs/writeback.md has no row `{$case}`");

        $this->assertSame(strtr($row[1], ['<name>' => self::NAME, '<n>' => '2']), $actual);
    }
}
