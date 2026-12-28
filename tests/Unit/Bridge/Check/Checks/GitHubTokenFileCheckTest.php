<?php

namespace Tests\Unit\Bridge\Check\Checks;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Checks\GitHubTokenFileCheck;
use App\Bridge\Support\Finding;
use App\Bridge\Support\ProcessIdentity;
use App\Bridge\Support\SecretFile;
use App\Bridge\Support\Severity;
use App\Bridge\Support\SystemProcessIdentity;
use App\Bridge\Writeback\GitHubWriteDebt;
use App\Bridge\Writeback\ProtocolInvalidLabeler;
use App\Bridge\Writeback\WritebackConfig;
use App\Bridge\Writeback\WritebackMapping;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CoordCredentialStoreFixture;
use Tests\Support\FixedHomeProcessIdentity;
use Tests\Support\MakesFilesUnreadable;
use Tests\Support\MaterializesChecks;
use Tests\TestCase;

/**
 * The arms of `github.token_file` the command-level tests do not drive (card#11201): every way
 * the file can fail to resolve, every answer the one GitHub read can give, the owed-writes count,
 * and the store/`GH_TOKEN`-only installs the promote-only probe used to cover before it moved
 * here (`WritebackMappingConfigCheck`, DL-207).
 *
 * ⛔ A SILENT ARM IS ASSERTED WITH A WITNESS — a sent request, or a sibling finding from the same
 * run — never by emptiness alone, which a check returning at its first line would also satisfy.
 */
class GitHubTokenFileCheckTest extends TestCase
{
    use MakesFilesUnreadable;
    use MaterializesChecks;

    private const REPO = 'owner/repo';

    private string $dir;

    private string|false $origGhToken;

    private CoordCredentialStoreFixture $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/github-token-file-check-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/github');
        config([
            'bridge.secret_dir' => $this->dir,
            'bridge.config_dir' => $this->dir,
            'bridge.state_dir' => $this->dir.'/state',
            'bridge.providers.github.token_path' => null,
            'bridge.protocol_invalid_label.repos' => [],
        ]);
        $this->store = (new CoordCredentialStoreFixture($this->dir.'/coord'))->use();
        $this->origGhToken = getenv('GH_TOKEN');
        putenv('GH_TOKEN');
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir.'/locked')) {
            chmod($this->dir.'/locked', 0o700);
        }
        File::deleteDirectory($this->dir);
        $this->origGhToken === false ? putenv('GH_TOKEN') : putenv('GH_TOKEN='.$this->origGhToken);
        parent::tearDown();
    }

    // ---- the file does not resolve ----

    public function test_a_directory_where_the_token_file_belongs_fails(): void
    {
        File::ensureDirectoryExists($this->dir.'/github/token');

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Fail, $finding->severity);
        $this->assertStringContainsString($this->dir.'/github/token is not a regular file', $finding->message);
    }

    public function test_a_group_readable_token_file_fails_because_the_receiver_refuses_it_too(): void
    {
        $path = $this->tokenFile('ghp_x', 0o644);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Fail, $finding->severity);
        $this->assertStringContainsString('group/world-readable', $finding->summary);
        $this->assertStringStartsWith("chmod 600 {$path}, then run `php artisan bridge:github-owed --fix`", (string) $finding->remedy);
        $this->assertStringNotContainsString('place a token', (string) $finding->remedy);
    }

    public function test_a_token_file_this_process_cannot_read_is_unvalidated_and_never_convicts_the_receiver(): void
    {
        $path = $this->tokenFile('ghp_x', 0o000);
        clearstatcache(true, $path);
        if (is_readable($path)) {
            $this->markTestSkipped('this process reads through mode 0000 (running as root?) — the unreadable state is not reachable here');
        }

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Unvalidated, $finding->severity);
        $this->assertStringContainsString('THIS process could not read it', $finding->summary);
        $this->assertSame(SecretFile::unreadableRemedy('the user the receiver runs as'), $finding->remedy);
        $this->assertStringContainsString('PR correlation comments (DL-390) on owner/repo', $finding->message);
        $this->assertStringNotContainsString('INERT', $finding->message);
    }

    public function test_a_secret_dir_this_process_cannot_traverse_is_unvalidated_rather_than_absent(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('root bypasses directory permission checks');
        }
        File::ensureDirectoryExists($this->dir.'/locked/github');
        config(['bridge.secret_dir' => $this->dir.'/locked']);
        chmod($this->dir.'/locked', 0o000);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Unvalidated, $finding->severity);
        $this->assertStringContainsString('is not visible to this user', $finding->message);
    }

    public function test_a_gh_token_only_install_fails_because_the_receiver_never_sees_gh_token(): void
    {
        // The sharp case the promote-only probe was written for (DL-207), now for every consumer:
        // the token RESOLVES for bridge:reconcile, and the FPM receiver resolves nothing.
        putenv('GH_TOKEN=ghp_ambient');

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Fail, $finding->severity);
        $this->assertStringContainsString('absent', $finding->message);
    }

    // ---- per repo, by source (card#11208 / DL-456) ----

    public function test_a_credential_store_only_install_is_judged_on_the_file_the_store_names(): void
    {
        // Until DL-456 the store was a CLI-only helper and this install FAILED; the receiver now
        // reads the store in-process, so the check judges the file it names.
        $this->runAs($this->realEuid());
        $path = $this->storeKey('github.com/owner', 'framework', 'ghp_from_the_store');
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Ok, $finding->severity, $finding->message);
        $this->assertStringContainsString("store key framework ([git-credential-map] github.com/owner) ({$path})", $finding->message);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer ghp_from_the_store'));
    }

    public function test_repos_on_two_sources_get_one_finding_and_one_read_each(): void
    {
        $this->runAs($this->realEuid());
        $this->tokenFile('ghp_owner_a');
        $this->storeKey('github.com/owner-b', 'owner_b', 'ghp_owner_b');
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $findings = $this->runCheckOn(['owner-a/one' => $this->mapping(), 'owner-b/two' => $this->mapping(), 'owner-b/three' => $this->mapping()]);

        $this->assertCount(2, $findings);
        $this->assertStringContainsString('token file ('.$this->dir.'/github/token)', $findings[0]->message);
        $this->assertStringContainsString('PR correlation comments (DL-390) on owner-a/one need', $findings[0]->message);
        $this->assertStringContainsString('store key owner_b ([git-credential-map] github.com/owner-b)', $findings[1]->message);
        $this->assertStringContainsString('on owner-b/two, owner-b/three', $findings[1]->message);
        Http::assertSentCount(2);
    }

    public function test_a_mapped_repo_whose_key_file_is_missing_fails_by_name_and_is_never_judged_on_the_single_file(): void
    {
        // THE CONTROL for a wrongly scoped fall-through: the single file is present and good, and
        // a resolver that let it stand in for the mapped repo would print an `ok` for it here.
        $this->runAs($this->realEuid());
        $this->tokenFile('ghp_owner_a');
        $this->store->write(['github.com/owner-b' => 'owner_b'], ['owner_b_file' => $this->store->dir.'/owner-b-token']);
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $findings = $this->runCheckOn(['owner-a/one' => $this->mapping(), 'owner-b/two' => $this->mapping()]);

        $this->assertCount(2, $findings);
        $this->assertSame(Severity::Ok, $findings[0]->severity, 'the witness: the single file serves the unmapped repo');
        $this->assertStringContainsString('owner-a/one', $findings[0]->message);
        $this->assertStringNotContainsString('owner-b/two', $findings[0]->message);
        $this->assertSame(Severity::Fail, $findings[1]->severity);
        $this->assertStringContainsString('the file store key owner_b ([git-credential-map] github.com/owner-b) names for owner-b/two', $findings[1]->message);
        $this->assertStringContainsString($this->store->dir.'/owner-b-token absent', $findings[1]->message);
        $this->assertStringContainsString('the single token file does not stand in for a repo the store maps; these legs reach GitHub with no token', (string) $findings[1]->detail);
        $this->assertStringContainsString('or correct the pointer in the coord credential store, or give each of these repos a write_token_path', (string) $findings[1]->remedy);
        Http::assertSentCount(1);
    }

    public function test_a_store_the_bridge_cannot_parse_is_one_named_failure_over_every_repo(): void
    {
        $this->tokenFile('ghp_single');
        $this->store->raw("[github]\nghp_a_bare_token\n");
        Http::fake();

        $findings = $this->runCheckOn(['owner-a/one' => $this->mapping(), 'owner-b/two' => $this->mapping()]);

        $finding = $this->onlyFinding($findings);
        $this->assertSame(Severity::Fail, $finding->severity);
        $this->assertStringContainsString('the coord credential store at '.$this->store->path().' is not in the shape the bridge reads (line 2', $finding->message);
        $this->assertStringStartsWith('correct what this error names (the coord credential store', (string) $finding->remedy);
        $this->assertStringContainsString('on owner-a/one, owner-b/two', $finding->message);
        $this->assertStringNotContainsString('ghp_a_bare_token', $finding->message);
        Http::assertNothingSent();
    }

    public function test_a_store_this_process_cannot_read_is_unvalidated_never_ok_or_failed(): void
    {
        $this->tokenFile('ghp_single');
        $this->store->write(['github.com/o' => 'k'], ['k_file' => '/x']);
        chmod($this->store->path(), 0o000);
        clearstatcache();
        if (is_readable($this->store->path())) {
            $this->markTestSkipped('this process reads through mode 0000 (running as root?)');
        }

        $finding = $this->onlyFinding($this->runCheck());

        chmod($this->store->path(), 0o600);
        $this->assertSame(Severity::Unvalidated, $finding->severity);
        $this->assertStringContainsString('could not be read by this OS user', $finding->summary);
        $this->assertStringStartsWith('re-run bridge:check as the user the receiver runs as; if that user cannot read the store either, set BRIDGE_COORD_CREDENTIALS_PATH', (string) $finding->remedy);
        $this->assertStringNotContainsString('chown', (string) $finding->remedy);
    }

    /** @return array<string, array{0: string}> */
    public static function retiredHelperValues(): array
    {
        return ['empty (it used to keep the store out)' => [''], 'a path' => ['/usr/local/bin/git-credential-coord']];
    }

    #[DataProvider('retiredHelperValues')]
    public function test_a_leftover_credential_helper_setting_is_a_warning_and_never_read(string $value): void
    {
        $this->runAs($this->realEuid());
        $this->storeKey('github.com/owner', 'k', 'ghp_from_the_store');
        config(['bridge.providers.github.credential_helper' => $value]);
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $findings = $this->runCheckOn(['owner/repo' => $this->mapping()]);

        $warns = array_values(array_filter($findings, fn (Finding $f) => $f->severity === Severity::Warn && str_contains($f->message, 'BRIDGE_GITHUB_CREDENTIAL_HELPER')));
        $this->assertCount(1, $warns);
        $this->assertStringEndsWith('has NO effect', $warns[0]->summary);
        $this->assertStringStartsWith('remove it from .env and run `php artisan config:cache` again if the config is cached;', (string) $warns[0]->remedy);
        $this->assertStringNotContainsString($value === '' ? "\0" : $value, $warns[0]->message, 'the value is not printed');
        $this->assertNotEmpty(array_filter($findings, fn (Finding $f) => $f->severity === Severity::Ok), 'the witness: the store still resolved the repo');
    }

    public function test_an_unset_credential_helper_setting_says_nothing(): void
    {
        $this->runAs($this->realEuid());
        $this->storeKey('github.com/owner', 'k', 'ghp_from_the_store');
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $findings = $this->runCheckOn(['owner/repo' => $this->mapping()]);

        $this->assertSame([], array_filter($findings, fn (Finding $f) => str_contains($f->message, 'BRIDGE_GITHUB_CREDENTIAL_HELPER')));
        $this->assertNotEmpty($findings);
    }

    public function test_a_write_token_path_is_named_as_the_source(): void
    {
        $this->runAs($this->realEuid());
        $this->tokenFile('ghp_single');
        $write = $this->store->tokenFile('write-token', 'ghp_write');
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck(new WritebackMapping(8, ['merged' => 52], writeTokenPath: $write)));

        $this->assertSame(Severity::Ok, $finding->severity);
        $this->assertStringContainsString('write_token_path for owner/repo ('.$write.')', $finding->message);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer ghp_write'));
    }

    public function test_a_home_write_token_path_is_judged_at_the_file_it_expands_to(): void
    {
        $this->tokenFile('ghp_single');
        File::ensureDirectoryExists($this->dir.'/seat');
        File::put($this->dir.'/seat/write-token', 'ghp_write');
        chmod($this->dir.'/seat/write-token', 0o600);
        $this->app->instance(ProcessIdentity::class, new FixedHomeProcessIdentity($this->dir.'/seat'));
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck(new WritebackMapping(8, ['merged' => 52], writeTokenPath: '~/write-token')));

        $this->assertSame(Severity::Ok, $finding->severity);
        $this->assertStringContainsString("write_token_path for owner/repo ({$this->dir}/seat/write-token)", $finding->message);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer ghp_write'));
    }

    public function test_a_home_write_token_path_with_no_home_is_unvalidated_and_the_single_file_does_not_stand_in(): void
    {
        $this->tokenFile('ghp_single');
        $this->app->instance(ProcessIdentity::class, new FixedHomeProcessIdentity(null));
        Http::fake();
        $home = getenv('HOME');
        putenv('HOME');
        try {
            $finding = $this->onlyFinding($this->runCheck(new WritebackMapping(8, ['merged' => 52], writeTokenPath: '~/write-token')));
        } finally {
            putenv($home === false ? 'HOME' : 'HOME='.$home);
        }

        $this->assertSame(Severity::Unvalidated, $finding->severity);
        $this->assertStringContainsString('write_token_path starts with `~`, and this process has no home to expand it against', $finding->message);
        $this->assertStringContainsString('was NOT determined', $finding->message);
        Http::assertNothingSent();
    }

    public function test_a_missing_write_token_path_fails_and_names_writeback_json(): void
    {
        $this->tokenFile('ghp_single');

        $finding = $this->onlyFinding($this->runCheck(new WritebackMapping(8, ['merged' => 52], writeTokenPath: $this->dir.'/missing')));

        $this->assertSame(Severity::Fail, $finding->severity);
        $this->assertStringContainsString('remove the repo\'s write_token_path from writeback.json', (string) $finding->remedy);
        $this->assertStringContainsString("owned by the config dir's owner, who must be the user the receiver runs as", (string) $finding->remedy);
    }

    /** The resolver refuses the file until the config dir's owner owns it, whoever the receiver runs as. */
    public function test_a_write_token_path_file_of_another_owner_names_the_owner_the_resolver_asks_for(): void
    {
        $path = $this->store->tokenFile('own-token', 'ghp_x');
        $me = $this->realEuid();
        $this->runAs($me, [], [$this->dir => $me + 1]);

        $finding = $this->onlyFinding($this->runCheck(new WritebackMapping(8, ['merged' => 52], writeTokenPath: $path)));

        $this->assertSame(Severity::Fail, $finding->severity);
        $this->assertStringContainsString('is owned by', $finding->summary);
        $this->assertStringContainsString("owned by the config dir's owner, who must be the user the receiver runs as), or remove it", (string) $finding->remedy);
        $this->assertStringNotContainsString("place a token at {$path}", (string) $finding->remedy);
    }

    public function test_an_unreadable_write_token_path_file_keeps_the_owner_the_resolver_asks_for(): void
    {
        $path = $this->store->tokenFile('own-token', 'ghp_x');
        $this->makeUnreadable($path);
        $this->runAs($this->realEuid());

        $finding = $this->onlyFinding($this->runCheck(new WritebackMapping(8, ['merged' => 52], writeTokenPath: $path)));

        $this->assertSame(Severity::Unvalidated, $finding->severity);
        $this->assertSame("chmod 600 {$path}, or, if it already has that mode, re-run bridge:check as the config dir's owner, who must be the user the receiver runs as", $finding->remedy);
    }

    /** @return array<string, array{0: bool, 1: string}> */
    public static function ownerBoundSources(): array
    {
        return [
            'write_token_path' => [true, "if the config dir's owner is not the user the receiver runs as, remove the repo's write_token_path from writeback.json"],
            'store key' => [false, "if the store's owner is not the user the receiver runs as, give each of these repos a write_token_path"],
        ];
    }

    /** A chown of such a file alone makes the resolver refuse it, so the fix may not ask for one. */
    #[DataProvider('ownerBoundSources')]
    public function test_a_file_the_receiver_cannot_read_is_never_chowned_away_from_the_owner_its_source_asks_for(bool $writeTokenPath, string $expected): void
    {
        $this->owedForAnotherReason();
        $path = $writeTokenPath ? $this->store->tokenFile('own-token', 'ghp_x') : $this->storeKey('github.com/owner', 'k', 'ghp_x');
        $me = $this->realEuid();
        $this->runAs($me, [$me => 'operator', $me + 1 => 'www-data'], [GitHubWriteDebt::path() => $me + 1, dirname(GitHubWriteDebt::path()) => $me + 1]);
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck($writeTokenPath ? new WritebackMapping(8, ['merged' => 52], writeTokenPath: $path) : null));

        $this->assertSame(Severity::Unvalidated, $finding->severity, $finding->message);
        $this->assertStringStartsWith($expected, (string) $finding->remedy);
        $this->assertStringNotContainsString('chown it to', (string) $finding->remedy);
        $this->assertStringContainsString('sudo -u <pool user> php artisan bridge:check', (string) $finding->remedy);
    }

    public function test_a_refused_write_token_path_fails_for_its_repo_alone_and_says_how_to_fix_it(): void
    {
        $this->runAs($this->realEuid());
        $this->tokenFile('ghp_single');
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $findings = $this->runCheckOn([
            'owner/good' => $this->mapping(),
            'owner/bad' => new WritebackMapping(8, ['merged' => 52], writeTokenPathRefusal: 'writeback.json: mapping for owner/bad write_token_path must be an absolute path or start with ~/ (not ~user/), naming a token file (chmod 600) — a path, never the token itself'),
        ]);

        $this->assertCount(2, $findings);
        $this->assertSame(Severity::Ok, $findings[0]->severity, 'the witness: the single file serves the other repo');
        $this->assertStringContainsString('on owner/good', $findings[0]->message);
        $this->assertStringNotContainsString('owner/bad', $findings[0]->message);
        $this->assertSame(Severity::Fail, $findings[1]->severity);
        $this->assertStringContainsString('mapping for owner/bad write_token_path must be an absolute path', $findings[1]->message);
        $this->assertStringContainsString('PR correlation comments (DL-390) on owner/bad', $findings[1]->message);
        $this->assertStringContainsString("set the repo's write_token_path in writeback.json to the absolute path of a token file", (string) $findings[1]->remedy);
        Http::assertSentCount(1);
    }

    public function test_a_token_path_override_whose_file_is_missing_fails_even_with_a_gh_token(): void
    {
        // The override is authoritative: a missing file resolves nothing, and GH_TOKEN is not consulted.
        config(['bridge.providers.github.token_path' => $this->dir.'/no-such-override-token']);
        putenv('GH_TOKEN=ghp_ambient');

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Fail, $finding->severity);
        $this->assertStringContainsString('the configured token_path: '.$this->dir.'/no-such-override-token absent', $finding->message);
    }

    public function test_a_token_path_override_counts_as_the_token_file(): void
    {
        $this->runAs($this->realEuid());
        $override = $this->dir.'/override-token';
        File::put($override, 'ghp_override');
        chmod($override, 0o600);
        config(['bridge.providers.github.token_path' => $override]);
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Ok, $finding->severity);
        $this->assertStringContainsString("token_path override ({$override})", $finding->message);
    }

    public function test_a_placed_token_file_is_the_one_tried_beside_a_gh_token(): void
    {
        $this->runAs($this->realEuid());
        $this->tokenFile('ghp_from_a_file');
        putenv('GH_TOKEN=ghp_ambient');
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $this->assertSame(Severity::Ok, $this->onlyFinding($this->runCheck())->severity);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer ghp_from_a_file'));
    }

    public function test_a_writeback_json_that_did_not_load_is_disclosed_rather_than_read_as_off(): void
    {
        $ctx = new CheckContext;
        $ctx->writebackUnread = true;

        $findings = $this->findingsOf(new GitHubTokenFileCheck, $ctx);

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Unvalidated, $findings[0]->severity);
        $this->assertStringContainsString('writeback.json did not load', $findings[0]->message);
    }

    public function test_a_resolved_token_with_writeback_json_unread_and_no_leg_on_is_unvalidated_not_silent(): void
    {
        // Review r1 MINOR: "no leg that uses it is switched on" is unknowable when writeback.json,
        // which switches legs on, did not load.
        $this->tokenFile('ghp_x');
        Http::fake();
        $ctx = new CheckContext;
        $ctx->writebackUnread = true;

        $findings = $this->findingsOf(new GitHubTokenFileCheck, $ctx);

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Unvalidated, $findings[0]->severity);
        $this->assertStringContainsString('a token file resolves (token file ('.$this->dir.'/github/token))', $findings[0]->message);
        $this->assertStringContainsString('writeback.json did not load', $findings[0]->message);
        Http::assertNothingSent();
    }

    public function test_with_writeback_json_unread_a_leg_switched_on_elsewhere_is_unvalidated_because_an_override_may_apply(): void
    {
        // Since DL-456 a repo's own write_token_path, in writeback.json, outranks every other
        // source — so with writeback.json unread, which file the label leg's repo uses is unknown,
        // and the receiver resolves nothing for it either.
        $this->tokenFile('ghp_x');
        Http::fake();
        config(['bridge.protocol_invalid_label.repos' => ['owner/other']]);
        $ctx = new CheckContext;
        $ctx->writebackUnread = true;

        $findings = $this->findingsOf(new GitHubTokenFileCheck, $ctx);

        $this->assertCount(2, $findings);
        $this->assertSame(Severity::Unvalidated, $findings[0]->severity);
        $this->assertStringContainsString('whether owner/other declares a write_token_path was NOT determined', $findings[0]->message);
        $this->assertStringContainsString('protocol:invalid labels (DL-408) on owner/other', $findings[0]->message);
        $this->assertSame(Severity::Unvalidated, $findings[1]->severity);
        $this->assertStringContainsString('writeback.json did not load', $findings[1]->message);
        Http::assertNothingSent();
    }

    // ---- the file resolves: the one GitHub read ----

    public function test_a_token_github_refuses_fails(): void
    {
        $this->tokenFile('ghp_dead');
        Http::fake(['https://api.github.com/rate_limit' => Http::response(['message' => 'Bad credentials'], 401)]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Fail, $finding->severity);
        $this->assertStringContainsString('HTTP 401', $finding->summary);
        $this->assertSame('replace the token, then re-run bridge:check', $finding->remedy);
        $this->assertStringContainsString('PR correlation comments (DL-390) on owner/repo', $finding->message);
    }

    public function test_any_other_status_is_unvalidated(): void
    {
        $this->tokenFile('ghp_x');
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 503)]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Unvalidated, $finding->severity);
        $this->assertStringContainsString('HTTP 503', $finding->summary);
        $this->assertSame('re-run bridge:check', $finding->remedy);
        $this->assertStringContainsString('not evidence the token is bad', $finding->message);
    }

    public function test_an_unreachable_github_is_unvalidated(): void
    {
        $this->tokenFile('ghp_x');
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Unvalidated, $finding->severity);
        $this->assertStringContainsString('could NOT reach GitHub', $finding->summary);
        $this->assertSame('re-run bridge:check once api.github.com is reachable', $finding->remedy);
        $this->assertSame(1, $attempts);
    }

    public function test_a_token_with_no_scopes_header_has_its_write_scope_reported_unmeasured(): void
    {
        $this->tokenFile('github_pat_fine_grained');
        Http::fake(['https://api.github.com/rate_limit' => Http::response(['resources' => []])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Unvalidated, $finding->severity);
        $this->assertStringContainsString('write scope UNMEASURED', $finding->message);
        $this->assertStringStartsWith('check on GitHub that the token has Issues and Pull requests WRITE', (string) $finding->remedy);
        $this->assertStringContainsString('X-OAuth-Scopes', (string) $finding->detail);
        Http::assertSentCount(1);
    }

    public function test_a_classic_token_with_public_repo_only_warns(): void
    {
        $this->tokenFile('ghp_x');
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'public_repo, gist'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Warn, $finding->severity);
        $this->assertStringContainsString('PUBLIC repo only', $finding->summary);
        $this->assertStringStartsWith('add the `repo` scope', (string) $finding->remedy);
        $this->assertStringContainsString('scopes: public_repo, gist', $finding->message);
    }

    public function test_a_classic_token_with_no_repo_scope_fails(): void
    {
        $this->tokenFile('ghp_x');
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => ''])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Fail, $finding->severity);
        $this->assertStringContainsString('neither `repo` nor `public_repo` (no scope at all)', $finding->message);
    }

    public function test_an_oauth_app_token_naming_no_scope_fails_as_classic(): void
    {
        $this->tokenFile('gho_oauth');
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => ''])]);

        $this->assertSame(Severity::Fail, $this->onlyFinding($this->runCheck())->severity);
    }

    public function test_an_empty_scopes_header_on_a_token_that_is_not_classic_is_unmeasured_never_failed(): void
    {
        // Review r1 MINOR: an empty X-OAuth-Scopes is "no scope" only for a classic token; on a
        // fine-grained one (which writeback.md recommends) it would false-FAIL a working install.
        $this->tokenFile('github_pat_SECRETPART');
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => ''])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Unvalidated, $finding->severity, $finding->message);
        $this->assertStringContainsString('write scope UNMEASURED', $finding->message);
        $this->assertStringContainsString('names no scope', $finding->message);
        $this->assertStringNotContainsString('SECRETPART', $finding->message);
        $this->assertStringNotContainsString('github_pat_', $finding->message);
    }

    public function test_the_repo_ok_names_what_a_scope_read_does_not_measure(): void
    {
        $this->runAs($this->realEuid());
        $this->tokenFile('ghp_x');
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Ok, $finding->severity);
        $this->assertStringContainsString('scope only; repo access and SSO authorisation not measured', $finding->message);
    }

    public function test_a_scope_verdict_names_only_the_legs_that_write(): void
    {
        // promote-on-release only READS, so a token without write scope does not make it inert;
        // the comment leg on the same mapping writes, and is the one the verdict names.
        $this->tokenFile('ghp_x');
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => ''])]);

        $finding = $this->onlyFinding($this->runCheck(new WritebackMapping(8, ['merged' => 52, 'merged_to_main' => 53], promoteOnRelease: true)));

        $this->assertSame(Severity::Fail, $finding->severity);
        $this->assertStringEndsWith('INERT on this install: PR correlation comments (DL-390) on owner/repo', $finding->summary);
        $this->assertStringContainsString('a token carrying `repo`', (string) $finding->remedy);
        $this->assertStringNotContainsString('promote-on-release', $finding->message);
    }

    public function test_a_missing_file_names_a_reading_leg_beside_the_writing_one(): void
    {
        $finding = $this->onlyFinding($this->runCheck(new WritebackMapping(8, ['merged' => 52, 'merged_to_main' => 53], promoteOnRelease: true), labelRepos: ['owner/other']));

        $this->assertSame(Severity::Fail, $finding->severity);
        $this->assertStringContainsString('PR correlation comments (DL-390) on owner/repo; protocol:invalid labels (DL-408) on owner/other; promote-on-release (DL-207) on owner/repo', $finding->message);
    }

    public function test_a_valid_token_with_every_consumer_off_is_not_put_to_github(): void
    {
        $this->tokenFile('ghp_x');
        Http::fake();

        $findings = $this->findingsOf(new GitHubTokenFileCheck, new CheckContext);

        $this->assertSame([], $findings);
        Http::assertNothingSent();
    }

    // ---- the file resolves: can the RECEIVER's user read it? ----

    public function test_a_token_file_owned_by_another_user_than_the_receivers_own_record_is_never_ok(): void
    {
        // The review's MAJOR (PR #854 r1): a 0600 file placed by the operator's login user reads fine
        // here and is unreadable to the receiver. The owed-writes record, in a state dir only its
        // owner can write, is the receiver's — the receiver must write there.
        $token = $this->tokenFile('ghp_x');
        $this->owedForAnotherReason();
        $me = $this->realEuid();
        $this->runAs($me, [$me => 'operator', $me + 1 => 'www-data'], [GitHubWriteDebt::path() => $me + 1, dirname(GitHubWriteDebt::path()) => $me + 1]);
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Unvalidated, $finding->severity, $finding->message);
        $this->assertStringContainsString("{$token} is owned by operator", $finding->message);
        $this->assertStringContainsString(GitHubWriteDebt::path().' — in a state dir only www-data can write, where the receiver must write — is owned by www-data', $finding->message);
        $this->assertStringContainsString('sudo -u <pool user> php artisan bridge:check', $finding->message);
    }

    public function test_matching_owners_with_a_receiver_owned_record_still_carry_the_disclosure_on_the_ok(): void
    {
        // Review r4: ownership is inference, and an inference may only LOWER the verdict. A
        // matching owner cannot see an open_basedir or a service-unit sandbox, so its ok says
        // what was not measured, exactly as the ok with no record to compare does.
        $this->tokenFile('ghp_x');
        $this->owedForAnotherReason();
        $me = $this->realEuid();
        $this->runAs($me, [$me => 'www-data']);
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Ok, $finding->severity, $finding->message);
        $this->assertStringContainsString("Whether the receiver's PHP-FPM pool user can read it was not measured: run `sudo -u <pool user> php artisan bridge:check`", $finding->message);
        $this->assertStringNotContainsString('so it reads the token file as its owner', $finding->message);
    }

    public function test_with_no_receiver_owned_file_to_compare_the_ok_discloses_the_pool_user_it_did_not_measure(): void
    {
        $this->tokenFile('ghp_x');
        $this->runAs($this->realEuid());
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Ok, $finding->severity, $finding->message);
        $this->assertStringContainsString("Whether the receiver's PHP-FPM pool user can read it was not measured: run `sudo -u <pool user> php artisan bridge:check`", $finding->message);
    }

    public function test_a_root_run_with_no_receiver_owned_file_to_compare_is_never_ok(): void
    {
        $this->tokenFile('ghp_x');
        $this->runAs(0, [], [], tokenOwner: 1000);
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Unvalidated, $finding->severity, $finding->message);
        $this->assertStringContainsString('this run is root, which reads any file', $finding->message);
        $this->assertStringContainsString('sudo -u <pool user> php artisan bridge:check', $finding->message);
    }

    public function test_a_root_owned_token_file_is_never_ok_because_the_receiver_never_runs_as_root(): void
    {
        // The sudo-placed file: root reads it, and a 0600 file root owns is closed to every other user.
        $token = $this->tokenFile('ghp_x');
        $this->runAs(0, [0 => 'root'], [], tokenOwner: 0);
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Unvalidated, $finding->severity, $finding->message);
        $this->assertStringContainsString("{$token} is owned by root", $finding->summary);
        $this->assertStringStartsWith('chown it to the user the receiver runs as, then run `sudo -u <pool user>', (string) $finding->remedy);
        $this->assertStringStartsWith('what this run did measure:', (string) $finding->detail);
    }

    public function test_a_root_run_is_never_ok_even_where_the_token_file_and_the_receivers_record_share_an_owner(): void
    {
        // Review r2: root traverses a root:root 0700 directory above a token the receiver cannot
        // reach, so a shared owner is not enough under root.
        $this->tokenFile('ghp_x');
        $this->owedForAnotherReason();
        $this->runAs(0, [1000 => 'www-data'], [GitHubWriteDebt::path() => 1000, dirname(GitHubWriteDebt::path()) => 1000], tokenOwner: 1000);
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Unvalidated, $finding->severity, $finding->message);
        $this->assertStringContainsString('this run is root', $finding->message);
        $this->assertStringContainsString('`sudo -u <pool user> php artisan bridge:check`', $finding->message);
    }

    public function test_a_record_in_a_group_writable_state_dir_is_no_evidence_of_the_receivers_user(): void
    {
        // Review r2 MAJOR: StateWriterRefusal does not refuse the FIRST write of an absent record,
        // so in a group-writable state dir the operator (say, `bridge:replay --force`) can own it.
        // Matching owners there prove nothing; the run falls through to the disclosure.
        $this->tokenFile('ghp_x');
        $this->owedForAnotherReason();
        chmod(dirname(GitHubWriteDebt::path()), 0o770);
        $me = $this->realEuid();
        $this->runAs($me, [$me => 'operator']);
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertStringNotContainsString('the owner of', $finding->message, 'the record must not be cited as evidence');
        $this->assertStringContainsString("Whether the receiver's PHP-FPM pool user can read it was not measured: run `sudo -u <pool user> php artisan bridge:check`", $finding->message);
    }

    public function test_a_record_whose_state_dir_another_user_owns_is_no_evidence_of_the_receivers_user(): void
    {
        $this->tokenFile('ghp_x');
        $this->owedForAnotherReason();
        $me = $this->realEuid();
        $this->runAs($me, [$me => 'operator'], [dirname(GitHubWriteDebt::path()) => $me + 1]);
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertStringNotContainsString('the owner of', $finding->message);
        $this->assertStringContainsString('was not measured', $finding->message);
    }

    public function test_a_root_run_with_a_group_writable_state_dir_is_unvalidated(): void
    {
        $this->tokenFile('ghp_x');
        $this->owedForAnotherReason();
        chmod(dirname(GitHubWriteDebt::path()), 0o770);
        $this->runAs(0, [1000 => 'operator'], [GitHubWriteDebt::path() => 1000, dirname(GitHubWriteDebt::path()) => 1000], tokenOwner: 1000);
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Unvalidated, $finding->severity, $finding->message);
        $this->assertStringNotContainsString('the owner of', $finding->message);
    }

    public function test_a_state_dir_this_run_cannot_traverse_means_it_is_not_the_receivers_user(): void
    {
        // The review's scenario as it most often lands: the operator's login user owns the token,
        // the receiver owns a 0700 state dir the operator cannot enter. And the owed-record count
        // must not read that blindness as "nothing owed".
        if ($this->realEuid() === 0) {
            $this->markTestSkipped('root bypasses directory permission checks');
        }
        $this->tokenFile('ghp_x');
        File::ensureDirectoryExists($this->dir.'/locked/state');
        config(['bridge.state_dir' => $this->dir.'/locked/state']);
        chmod($this->dir.'/locked/state', 0o000);
        $this->runAs($this->realEuid());
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        try {
            $findings = $this->runCheck();
        } finally {
            chmod($this->dir.'/locked/state', 0o700);
        }

        $this->assertCount(2, $findings);
        $this->assertSame(Severity::Unvalidated, $findings[0]->severity, $findings[0]->message);
        $this->assertStringContainsString('this run cannot see into '.$this->dir.'/locked/state', $findings[0]->message);
        $this->assertSame(Severity::Unvalidated, $findings[1]->severity, $findings[1]->message);
        $this->assertStringContainsString('the record of GitHub writes this install owes', $findings[1]->message);
        $this->assertStringContainsString('is not visible to this user', $findings[1]->message);
    }

    // ---- an identity this run cannot measure is never evidence (review r3) ----

    public function test_a_run_that_cannot_identify_its_own_user_is_never_ok(): void
    {
        // `sudo php artisan bridge:check` on a host without the posix extension: euid() is null,
        // which is not "not root".
        $this->tokenFile('ghp_x');
        $this->runAs(null);
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Unvalidated, $finding->severity, $finding->message);
        $this->assertStringContainsString('this run could not identify its own user (no posix extension)', $finding->message);
        $this->assertStringContainsString('`sudo -u <pool user> php artisan bridge:check`', $finding->message);
    }

    public function test_a_run_that_cannot_identify_its_own_user_is_never_ok_even_with_matching_owners(): void
    {
        $this->tokenFile('ghp_x');
        $this->owedForAnotherReason();
        $this->runAs(null);
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Unvalidated, $finding->severity, $finding->message);
        $this->assertStringContainsString('could not identify its own user', $finding->message);
    }

    public function test_a_token_file_whose_owner_this_run_cannot_read_is_never_ok(): void
    {
        $token = $this->tokenFile('ghp_x');
        $this->runAs($this->realEuid(), [], [], unknownOwners: [$token]);
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Unvalidated, $finding->severity, $finding->message);
        $this->assertStringContainsString("could not read the owner of {$token}", $finding->message);
    }

    public function test_a_state_dir_whose_owner_this_run_cannot_read_is_never_ok(): void
    {
        $this->tokenFile('ghp_x');
        $this->owedForAnotherReason();
        $dir = dirname(GitHubWriteDebt::path());
        $this->runAs($this->realEuid(), [], [], unknownOwners: [$dir]);
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Unvalidated, $finding->severity, $finding->message);
        $this->assertStringContainsString("could not read the mode or owner of {$dir}", $finding->message);
    }

    public function test_a_present_record_whose_owner_this_run_cannot_read_is_never_ok(): void
    {
        // Without the rule the LOCK would be read next and, matching, would pass.
        $this->tokenFile('ghp_x');
        $this->owedForAnotherReason();
        $this->runAs($this->realEuid(), [], [], unknownOwners: [GitHubWriteDebt::path()]);
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Unvalidated, $finding->severity, $finding->message);
        $this->assertStringContainsString('could not read the owner of '.GitHubWriteDebt::path(), $finding->message);
    }

    public function test_a_present_lock_whose_owner_this_run_cannot_read_is_never_ok(): void
    {
        $this->tokenFile('ghp_x');
        $this->owedForAnotherReason();
        unlink(GitHubWriteDebt::path());
        $lock = GitHubWriteDebt::path().'.lock';
        $this->assertFileExists($lock);
        $this->runAs($this->realEuid(), [], [], unknownOwners: [$lock]);
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Unvalidated, $finding->severity, $finding->message);
        $this->assertStringContainsString("could not read the owner of {$lock}", $finding->message);
    }

    public function test_an_owner_mismatch_is_named_on_an_unmeasured_scope_line_too(): void
    {
        $this->tokenFile('github_pat_fine_grained');
        $this->owedForAnotherReason();
        $me = $this->realEuid();
        $this->runAs($me, [$me => 'operator', $me + 1 => 'www-data'], [GitHubWriteDebt::path() => $me + 1, dirname(GitHubWriteDebt::path()) => $me + 1]);
        Http::fake(['https://api.github.com/rate_limit' => Http::response(['resources' => []])]);

        $finding = $this->onlyFinding($this->runCheck());

        $this->assertSame(Severity::Unvalidated, $finding->severity);
        $this->assertStringContainsString('write scope UNMEASURED', $finding->summary);
        $this->assertStringContainsString('is owned by www-data', (string) $finding->detail);
        $this->assertOwnershipStepIsInTheRemedy($finding);
    }

    /** @return array<string, array{0: int, 1: array<string, string>}> */
    public static function answersThatAreNoPass(): array
    {
        return ['public_repo only' => [200, ['X-OAuth-Scopes' => 'public_repo']], 'HTTP 503' => [503, []]];
    }

    /** @param  array<string, string>  $headers */
    #[DataProvider('answersThatAreNoPass')]
    public function test_an_owner_mismatch_is_part_of_the_fix_on_every_answer_that_is_no_pass(int $status, array $headers): void
    {
        $this->mismatchedOwner();
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], $status, $headers)]);

        $this->assertOwnershipStepIsInTheRemedy($this->onlyFinding($this->runCheck()));
    }

    public function test_an_owner_mismatch_is_part_of_the_fix_where_github_cannot_be_reached(): void
    {
        $this->mismatchedOwner();
        Http::fake(fn () => throw new ConnectionException('no route'));

        $this->assertOwnershipStepIsInTheRemedy($this->onlyFinding($this->runCheck()));
    }

    /** @return array<string, array{0: string}> */
    public static function scopesThatDoNotServeEveryRepo(): array
    {
        return ['public_repo only' => ['public_repo'], 'neither' => ['read:org']];
    }

    /** Every seat that reads the key gets what the bridge's token gets, so the fix offers the repo's own file too. */
    #[DataProvider('scopesThatDoNotServeEveryRepo')]
    public function test_a_store_key_without_the_scope_is_not_the_only_place_the_fix_names(string $scopes): void
    {
        $this->runAs($this->realEuid());
        $this->storeKey('github.com/owner', 'impl_readonly', 'ghp_x');
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => $scopes])]);

        $this->assertStringContainsString('if that store key must stay read-only, give each of these repos a write_token_path', (string) $this->onlyFinding($this->runCheck())->remedy);

        $this->store->write([], []);
        $this->tokenFile('ghp_x');
        $this->assertStringNotContainsString('store key', (string) $this->onlyFinding($this->runCheck())->remedy);
    }

    private function mismatchedOwner(): void
    {
        $this->tokenFile('ghp_x');
        $this->owedForAnotherReason();
        $me = $this->realEuid();
        $this->runAs($me, [$me => 'operator', $me + 1 => 'www-data'], [GitHubWriteDebt::path() => $me + 1, dirname(GitHubWriteDebt::path()) => $me + 1]);
    }

    private function assertOwnershipStepIsInTheRemedy(Finding $finding): void
    {
        $this->assertStringContainsString('; chown it to www-data if that is the user the receiver runs as, then run `sudo -u <pool user>', (string) $finding->remedy);
        $this->assertStringNotContainsString('chown', (string) $finding->detail);
    }

    // ---- what a missing file already cost ----

    public function test_writes_dropped_for_want_of_a_token_are_counted_from_the_owed_record(): void
    {
        $this->runAs($this->realEuid());
        $this->tokenFile('ghp_x');
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);
        GitHubWriteDebt::settle(GitHubWriteDebt::KIND_LABEL, self::REPO, 7, ['comment_id' => '7'], ProtocolInvalidLabeler::REASON_TOKEN_UNRESOLVED, null, true);
        GitHubWriteDebt::settle(GitHubWriteDebt::KIND_LABEL, self::REPO, 8, ['comment_id' => '8'], ProtocolInvalidLabeler::REASON_TOKEN_UNRESOLVED, null, true);
        // A write owed for another reason is not a token-file drop.
        GitHubWriteDebt::settle(GitHubWriteDebt::KIND_LABEL, self::REPO, 9, ['comment_id' => '9'], ProtocolInvalidLabeler::REASON_ADD_FAILED, null, true);

        $findings = $this->runCheck();

        $this->assertCount(2, $findings);
        $this->assertSame(Severity::Ok, $findings[0]->severity, 'the witness: the token verdict still leads');
        $this->assertSame(Severity::Warn, $findings[1]->severity, $findings[1]->message);
        $this->assertStringContainsString('2 GitHub write(s) decided since', $findings[1]->summary);
        $this->assertStringContainsString('then run `php artisan bridge:github-owed --fix`', (string) $findings[1]->remedy);
        $this->assertStringContainsString('bridge:github-owed', $findings[1]->message);
    }

    public function test_an_unreadable_owed_record_is_unvalidated_and_never_counted_as_zero(): void
    {
        $this->tokenFile('ghp_x');
        Http::fake(['https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo'])]);
        File::ensureDirectoryExists($this->dir.'/state');
        File::put($this->dir.'/state/'.GitHubWriteDebt::FILE, '{ not json');

        $findings = $this->runCheck();

        $this->assertCount(2, $findings);
        $this->assertSame(Severity::Unvalidated, $findings[1]->severity);
        $this->assertStringEndsWith('were NOT counted', $findings[1]->summary);
        $this->assertStringContainsString('bridge:github-owed', (string) $findings[1]->remedy);
    }

    /**
     * @param  list<string>  $labelRepos
     * @return list<Finding>
     */
    private function runCheck(?WritebackMapping $mapping = null, array $labelRepos = []): array
    {
        config(['bridge.protocol_invalid_label.repos' => $labelRepos]);

        return $this->runCheckOn([self::REPO => $mapping ?? $this->mapping()]);
    }

    /**
     * @param  array<string, WritebackMapping>  $mappings
     * @return list<Finding>
     */
    private function runCheckOn(array $mappings): array
    {
        $ctx = new CheckContext;
        $ctx->writeback = new WritebackConfig(null, $mappings);

        return $this->findingsOf(new GitHubTokenFileCheck, $ctx);
    }

    private function mapping(): WritebackMapping
    {
        return new WritebackMapping(8, ['merged' => 52]);
    }

    /** The store maps `$coordinate` to `$key`, whose file holds `$token`; returns that file. */
    private function storeKey(string $coordinate, string $key, string $token): string
    {
        $path = $this->store->tokenFile($key.'-token', $token);
        $this->store->write([$coordinate => $key], ["{$key}_file" => $path]);

        return $path;
    }

    /** @param  list<Finding>  $findings */
    private function onlyFinding(array $findings): Finding
    {
        $this->assertCount(1, $findings);

        return $findings[0];
    }

    /** A record of owed writes that holds no token-file drop, so the leg's drop count stays silent. */
    private function owedForAnotherReason(): void
    {
        GitHubWriteDebt::settle(GitHubWriteDebt::KIND_LABEL, self::REPO, 9, ['comment_id' => '9'], ProtocolInvalidLabeler::REASON_ADD_FAILED, null, true);
        $this->assertFileExists(GitHubWriteDebt::path());
    }

    private function realEuid(): int
    {
        $euid = (new SystemProcessIdentity)->euid();
        if ($euid === null) {
            $this->markTestSkipped('no posix extension: this suite cannot name its own uid');
        }

        return $euid;
    }

    /**
     * Run the rest of the test as $euid (null: no posix extension). An EXISTING file's owner is its
     * real one unless overridden per path; $tokenOwner overrides the token file's; a path in
     * $unknownOwners answers null — an owner this run could not read — though the file is there.
     *
     * @param  array<int, string>  $names
     * @param  array<string, int>  $owners
     * @param  list<string>  $unknownOwners
     */
    private function runAs(?int $euid, array $names = [], array $owners = [], ?int $tokenOwner = null, array $unknownOwners = []): void
    {
        if ($tokenOwner !== null) {
            $owners[$this->dir.'/github/token'] = $tokenOwner;
        }
        $this->app->instance(ProcessIdentity::class, new class($euid, $names, $owners, $unknownOwners) implements ProcessIdentity
        {
            /**
             * @param  array<int, string>  $names
             * @param  array<string, int>  $owners
             * @param  list<string>  $unknownOwners
             */
            public function __construct(private ?int $euid, private array $names, private array $owners, private array $unknownOwners) {}

            public function euid(): ?int
            {
                return $this->euid;
            }

            public function ownerOf(string $path): ?int
            {
                $real = (new SystemProcessIdentity)->ownerOf($path);
                if ($real === null || in_array($path, $this->unknownOwners, true)) {
                    return null;
                }

                return $this->owners[$path] ?? $real;
            }

            public function accountName(int $uid): ?string
            {
                return $this->names[$uid] ?? null;
            }

            public function homeOf(int $uid): ?string
            {
                return null;
            }
        });
    }

    private function tokenFile(string $contents, int $mode = 0o600): string
    {
        $path = $this->dir.'/github/token';
        File::put($path, $contents);
        chmod($path, $mode);

        return $path;
    }
}
