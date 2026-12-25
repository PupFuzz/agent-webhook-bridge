<?php

namespace Tests\Feature\Writeback;

use App\Bridge\Support\ProcessIdentity;
use App\Bridge\Support\SystemProcessIdentity;
use App\Bridge\Writeback\GitHubTokenResolver;
use App\Bridge\Writeback\TokenResolution;
use App\Bridge\Writeback\TokenSource;
use App\Bridge\Writeback\WritebackConfig;
use App\Bridge\Writeback\WritebackMapping;
use Closure;
use Illuminate\Support\Facades\File;
use Tests\Support\CoordCredentialStoreFixture;
use Tests\Support\TempPath;
use Tests\TestCase;

/**
 * The token file rules table in `docs/writeback.md` § *Which GitHub token a repo uses*, run
 * against `GitHubTokenResolver`. Each documented row is a case built in {@see cases()}, asked of
 * the resolver as its "Asked by" column says, and the source that answers must be the one its
 * "Token from" column names. A row with no case, or a case with no row, reds.
 *
 * What this holds: the row ids, each row's caller and outcome. What it does not: the prose of the
 * "Case" column, which a reader checks against the closure of the same id, and any rule written
 * outside the table.
 */
class GitHubTokenFileRulesDocTest extends TestCase
{
    private const DOC = 'docs/writeback.md';

    private const REPO = 'owner/repo';

    private const OTHER_UID = 4242;

    private const OUTCOMES = [
        '`write_token_path`' => TokenSource::WriteTokenPath,
        '`store`' => TokenSource::Store,
        '`single file`' => TokenSource::TokenFile,
        '`GH_TOKEN`' => TokenSource::Ambient,
        '`refused`' => null,
    ];

    private string $dir;

    private string|false $origGhToken;

    private CoordCredentialStoreFixture $store;

    /** @var array<string, int> path => owner the fake identity reports */
    private array $owners = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = TempPath::unique('token-file-rules');
        File::ensureDirectoryExists($this->dir.'/secret/github');
        File::ensureDirectoryExists($this->dir.'/config');
        config([
            'bridge.secret_dir' => $this->dir.'/secret',
            'bridge.config_dir' => $this->dir.'/config',
            'bridge.providers.github.token_path' => null,
        ]);
        $this->store = (new CoordCredentialStoreFixture($this->dir.'/coord'))->use();
        $this->origGhToken = getenv('GH_TOKEN');
        putenv('GH_TOKEN');
        $owners = &$this->owners;
        $this->app->instance(ProcessIdentity::class, new class($owners) implements ProcessIdentity
        {
            /** @param  array<string, int>  $owners */
            public function __construct(private array &$owners) {}

            public function euid(): ?int
            {
                return (new SystemProcessIdentity)->euid();
            }

            public function ownerOf(string $path): ?int
            {
                return $this->owners[$path] ?? (new SystemProcessIdentity)->ownerOf($path);
            }

            public function accountName(int $uid): ?string
            {
                return null;
            }

            public function homeOf(int $uid): ?string
            {
                return null;
            }
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        $this->origGhToken === false ? putenv('GH_TOKEN') : putenv('GH_TOKEN='.$this->origGhToken);
        parent::tearDown();
    }

    public function test_every_documented_rule_is_a_case_and_every_case_is_documented(): void
    {
        $rows = self::rows();

        $this->assertNotSame([], $rows, 'no row was read between the token-file-rules markers in '.self::DOC.' — the parse is broken or the table moved');
        $this->assertEqualsCanonicalizing(array_keys($this->cases()), array_keys($rows), 'the rule ids in '.self::DOC.' and the cases in this test differ: a rule added on one side needs the other');
    }

    public function test_each_documented_rule_resolves_as_the_doc_says(): void
    {
        $cases = $this->cases();
        foreach (self::rows() as $id => [$askedBy, $tokenFrom]) {
            $this->assertArrayHasKey($id, $cases, "{$id} has no case");
            $this->resetInstall();
            $resolver = $cases[$id]();
            $resolution = match ($askedBy) {
                'receiver' => $resolver->resolveFor(self::REPO),
                'artisan' => $resolver->resolveForCli(self::REPO),
                default => $this->fail("{$id}: Asked by `{$askedBy}` is neither receiver nor artisan"),
            };
            $this->assertArrayHasKey($tokenFrom, self::OUTCOMES, "{$id}: Token from {$tokenFrom} is not one of the documented outcomes");
            $this->assertSame(self::OUTCOMES[$tokenFrom], self::answered($resolution), "{$id}: the doc says {$tokenFrom}; the resolver answered ".($resolution->ok() ? $resolution->sourceLabel() : "a problem: {$resolution->problem}"));
        }
    }

    public function test_the_trimmed_row_sends_the_trimmed_token(): void
    {
        $resolution = $this->cases()['content.trimmed']()->resolveFor(self::REPO);

        $this->assertSame('ghp_override', $resolution->token);
    }

    public function test_the_row_parser_reads_a_row_and_skips_the_header(): void
    {
        $doc = "x\n<!-- token-file-rules:begin -->\n| Rule | Case | Asked by | Token from |\n| --- | --- | --- | --- |\n| `a.b` | words, with `code` | artisan | `refused` |\n<!-- token-file-rules:end -->\n| `outside` | x | receiver | `store` |\n";

        $this->assertSame(['a.b' => ['artisan', '`refused`']], self::rowsOf($doc));
    }

    /** The source that answered, or null for a problem. */
    private static function answered(TokenResolution $resolution): ?TokenSource
    {
        return $resolution->ok() ? $resolution->sourceKind : null;
    }

    /** @return array<string, array{0: string, 1: string}> id => [asked by, token from] */
    private static function rows(): array
    {
        return self::rowsOf((string) file_get_contents(base_path(self::DOC)));
    }

    /** @return array<string, array{0: string, 1: string}> */
    private static function rowsOf(string $doc): array
    {
        if (preg_match('/<!-- token-file-rules:begin -->\n(.*?)<!-- token-file-rules:end -->/s', $doc, $m) !== 1) {
            return [];
        }
        $rows = [];
        foreach (explode("\n", $m[1]) as $line) {
            if (preg_match('/^\| `([a-z0-9.-]+)` \|.*\| ([a-z]+) \| (`[^`]+`) \|$/', $line, $cell) === 1) {
                $rows[$cell[1]] = [$cell[2], $cell[3]];
            }
        }

        return $rows;
    }

    /**
     * One closure per documented rule: it builds the install the row describes and returns the
     * resolver to ask.
     *
     * @return array<string, Closure(): GitHubTokenResolver>
     */
    private function cases(): array
    {
        return [...$this->sourceCases(), ...$this->fileCases()];
    }

    /**
     * The rows about which source answers, and the settings that pick one.
     *
     * @return array<string, Closure(): GitHubTokenResolver>
     */
    private function sourceCases(): array
    {
        return [
            'order.write-token-path' => function () {
                $this->singleFile('ghp_single');
                $this->storeMaps('ghp_store');

                return $this->withOverride($this->overrideFile('ghp_override'));
            },
            'order.store' => function () {
                $this->singleFile('ghp_single');
                $this->storeMaps('ghp_store');

                return $this->plain();
            },
            'order.single-file' => function () {
                $this->singleFile('ghp_single');

                return $this->plain();
            },
            'order.gh-token' => function () {
                putenv('GH_TOKEN=ghp_ambient');

                return $this->plain();
            },
            'order.gh-token-receiver' => function () {
                putenv('GH_TOKEN=ghp_ambient');

                return $this->plain();
            },
            'order.write-token-path-absent' => function () {
                $this->singleFile('ghp_single');
                $this->storeMaps('ghp_store');

                return $this->withOverride($this->dir.'/config/absent-token');
            },
            'order.store-key-absent' => function () {
                $this->singleFile('ghp_single');
                $this->store->write(['github.com/owner' => 'k'], ['k_file' => $this->store->dir.'/absent']);

                return $this->plain();
            },
            'write-token-path.relative' => function () {
                $this->singleFile('ghp_single');
                File::put($this->dir.'/config/writeback.json', (string) json_encode(['mappings' => [self::REPO => ['board_id' => 8, 'stages' => ['merged' => 52], 'write_token_path' => 'relative/token']]]));

                return new GitHubTokenResolver;
            },
            'writeback.unloaded' => function () {
                $this->singleFile('ghp_single');

                File::put($this->dir.'/config/writeback.json', '[not json');

                return new GitHubTokenResolver;
            },
            'store.absent' => function () {
                $this->singleFile('ghp_single');

                return $this->plain();
            },
            'store.symlink' => function () {
                $this->singleFile('ghp_single');
                $real = new CoordCredentialStoreFixture($this->dir.'/real-coord');
                $real->write(['github.com/another-owner' => 'k'], ['k_file' => $real->tokenFile('k-token', 'ghp_k')]);
                symlink($real->path(), $this->store->path());

                return $this->plain();
            },
            'store.unparseable' => function () {
                $this->singleFile('ghp_single');
                $this->store->raw("[github]\nnot an ini line\n");

                return $this->plain();
            },
            'token-path.set-absent' => function () {
                config(['bridge.providers.github.token_path' => $this->dir.'/absent-override']);
                putenv('GH_TOKEN=ghp_ambient');

                return $this->plain();
            },
            'token-path.default-absent' => function () {
                putenv('GH_TOKEN=ghp_ambient');

                return $this->plain();
            },
            'token-path.default-refused' => function () {
                $this->singleFile('ghp_single', 0o640);
                putenv('GH_TOKEN=ghp_ambient');

                return $this->plain();
            },
        ];
    }

    /**
     * The rows about a token file itself: its mode, content, owner and symlinks.
     *
     * @return array<string, Closure(): GitHubTokenResolver>
     */
    private function fileCases(): array
    {
        return [
            'mode.0600' => fn () => $this->singleFileOnly(0o600),
            'mode.0400' => fn () => $this->singleFileOnly(0o400),
            'mode.0640' => fn () => $this->singleFileOnly(0o640),
            'mode.0604' => fn () => $this->singleFileOnly(0o604),
            'content.trimmed' => fn () => $this->withOverride($this->overrideFile("  ghp_override \n")),
            'content.blank' => function () {
                $this->singleFile('ghp_single');

                return $this->withOverride($this->overrideFile(" \n\t"));
            },
            'content.placeholder' => function () {
                $this->singleFile('ghp_single');

                return $this->withOverride($this->overrideFile('REPLACE_ME'));
            },
            'content.not-a-file' => function () {
                $this->singleFile('ghp_single');
                File::ensureDirectoryExists($this->dir.'/config/a-dir');

                return $this->withOverride($this->dir.'/config/a-dir');
            },
            'owner.write-token-path' => function () {
                $this->singleFile('ghp_single');
                $path = $this->overrideFile('ghp_override');
                $this->owners[$path] = self::OTHER_UID;

                return $this->withOverride($path);
            },
            'owner.store-key' => function () {
                $this->singleFile('ghp_single');
                $path = $this->storeMaps('ghp_store');
                $this->owners[$path] = self::OTHER_UID;

                return $this->plain();
            },
            'owner.single-file' => function () {
                $path = $this->singleFile('ghp_single');
                $this->owners[$path] = self::OTHER_UID;

                return $this->plain();
            },
            'symlink.followed' => function () {
                $target = $this->overrideFile('ghp_override');
                symlink($target, $this->dir.'/config/link');

                return $this->withOverride($this->dir.'/config/link');
            },
            'symlink.target-mode' => function () {
                $this->singleFile('ghp_single');
                $target = $this->overrideFile('ghp_override', 0o644);
                symlink($target, $this->dir.'/config/link');

                return $this->withOverride($this->dir.'/config/link');
            },
        ];
    }

    /** Clear every file and setting a previous case left, so each row starts from an empty install. */
    private function resetInstall(): void
    {
        foreach ([$this->dir.'/secret/github/token', $this->dir.'/config/link', $this->dir.'/config/writeback.json', $this->store->path()] as $path) {
            if (is_link($path) || is_file($path)) {
                unlink($path);
            }
        }
        File::deleteDirectory($this->dir.'/config/a-dir');
        $this->owners = [];
        config(['bridge.providers.github.token_path' => null]);
        putenv('GH_TOKEN');
    }

    private function plain(): GitHubTokenResolver
    {
        return GitHubTokenResolver::forWriteback(new WritebackConfig(null, [self::REPO => new WritebackMapping(8, ['merged' => 52])]));
    }

    private function withOverride(string $path): GitHubTokenResolver
    {
        return GitHubTokenResolver::forWriteback(new WritebackConfig(null, [self::REPO => new WritebackMapping(8, ['merged' => 52], writeTokenPath: $path)]));
    }

    private function singleFile(string $token, int $mode = 0o600): string
    {
        $path = $this->dir.'/secret/github/token';
        File::put($path, $token);
        chmod($path, $mode);

        return $path;
    }

    private function singleFileOnly(int $mode): GitHubTokenResolver
    {
        $this->singleFile('ghp_single', $mode);

        return $this->plain();
    }

    private function overrideFile(string $token, int $mode = 0o600): string
    {
        $path = $this->dir.'/config/override-'.$mode;
        File::put($path, $token);
        chmod($path, $mode);

        return $path;
    }

    /** The store maps the repo's owner to a key whose file holds `$token`; returns that file. */
    private function storeMaps(string $token): string
    {
        $path = $this->store->tokenFile('k-token', $token);
        $this->store->write(['github.com/owner' => 'k'], ['k_file' => $path]);

        return $path;
    }
}
