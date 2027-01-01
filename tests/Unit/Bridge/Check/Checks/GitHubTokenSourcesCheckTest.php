<?php

namespace Tests\Unit\Bridge\Check\Checks;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Checks\GitHubTokenSourcesCheck;
use App\Bridge\Support\Finding;
use App\Bridge\Support\Severity;
use App\Bridge\Writeback\WritebackConfig;
use App\Bridge\Writeback\WritebackMapping;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\Support\CoordCredentialStoreFixture;
use Tests\Support\MaterializesChecks;
use Tests\Support\TempPath;
use Tests\TestCase;

/**
 * `github.token_sources`: per token source, the file, the token's recorded name (the record's own
 * cases are `TokenNameRecordTest`'s), the repos routed to it and the login
 * `GET /user` answers. Every login comes from `Http::fake`, keyed on the bearer, so a line that
 * printed another source's login would red.
 */
class GitHubTokenSourcesCheckTest extends TestCase
{
    use MaterializesChecks;

    private string $dir;

    private string|false $origGhToken;

    private CoordCredentialStoreFixture $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = TempPath::unique('github-token-sources');
        File::ensureDirectoryExists($this->dir.'/github');
        config([
            'bridge.secret_dir' => $this->dir,
            'bridge.config_dir' => $this->dir,
            'bridge.providers.github.token_path' => null,
            'bridge.protocol_invalid_label.repos' => [],
        ]);
        $this->store = (new CoordCredentialStoreFixture($this->dir.'/coord'))->use();
        $this->origGhToken = getenv('GH_TOKEN');
        putenv('GH_TOKEN');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        $this->origGhToken === false ? putenv('GH_TOKEN') : putenv('GH_TOKEN='.$this->origGhToken);
        parent::tearDown();
    }

    public function test_each_source_names_its_file_its_repos_and_the_login_it_authenticates_as(): void
    {
        $single = $this->singleFile('ghp_single');
        $keyFile = $this->store->tokenFile('owner-b-token', 'ghp_owner_b');
        $this->store->write(['github.com/owner-b' => 'owner_b'], ['owner_b_file' => $keyFile]);
        $override = $this->dir.'/override-token';
        File::put($override, 'ghp_override');
        chmod($override, 0o600);
        $this->fakeLogins(['ghp_single' => 'single-bot', 'ghp_owner_b' => 'owner-b-bot', 'ghp_override' => 'override-bot']);

        $findings = $this->runOn([
            'owner-a/one' => $this->mapping(),
            'owner-b/two' => $this->mapping(),
            'owner-b/three' => $this->mapping(),
            'owner-c/four' => $this->mapping($override),
        ]);

        $this->assertSame([
            "github token source: source single token file; file {$single}; name UNNAMED; repos owner-a/one; authenticates as single-bot",
            "github token source: source store key owner_b; file {$keyFile}; name UNNAMED; repos owner-b/two, owner-b/three; authenticates as owner-b-bot",
            "github token source: source write_token_path; file {$override}; name UNNAMED; repos owner-c/four; authenticates as override-bot",
        ], array_map(fn (Finding $f): string => $f->message, $findings));
        foreach ($findings as $finding) {
            $this->assertSame(Severity::Ok, $finding->severity);
            $this->assertStringNotContainsString('ghp_', $finding->message);
        }
        Http::assertSentCount(3);
    }

    public function test_each_source_prints_the_name_recorded_beside_its_own_file(): void
    {
        $this->record($this->singleFile('ghp_single'), 'acme-pm-gh-bridge', 'ghp_single');
        $keyFile = $this->store->tokenFile('owner-b-token', 'ghp_owner_b');
        $this->store->write(['github.com/owner-b' => 'owner_b'], ['owner_b_file' => $keyFile]);
        $this->record($keyFile, 'acme-pm-gh-owner-b', 'ghp_owner_b');
        $this->fakeLogins(['ghp_single' => 'single-bot', 'ghp_owner_b' => 'owner-b-bot']);

        $findings = $this->runOn(['owner-a/one' => $this->mapping(), 'owner-b/two' => $this->mapping()]);

        $this->assertCount(2, $findings);
        $this->assertStringContainsString('; name acme-pm-gh-bridge; repos owner-a/one;', $findings[0]->message);
        $this->assertStringContainsString('; name acme-pm-gh-owner-b; repos owner-b/two;', $findings[1]->message);
    }

    public function test_a_record_that_cannot_be_accepted_changes_neither_the_severity_nor_the_rest_of_the_line(): void
    {
        $single = $this->singleFile('ghp_single');
        $this->fakeLogins(['ghp_single' => 'single-bot']);
        File::put($single.'.name', "\x1b[31mnot a record");
        chmod($single.'.name', 0o600);

        $finding = $this->onlyFinding($this->runOn(['owner-a/one' => $this->mapping()]));

        $this->assertSame(Severity::Ok, $finding->severity);
        $this->assertSame("github token source: source single token file; file {$single}; name UNNAMED (record malformed); repos owner-a/one; authenticates as single-bot", $finding->message);
    }

    public function test_the_name_is_printed_when_get_user_is_refused(): void
    {
        $this->record($this->singleFile('ghp_revoked'), 'acme-pm-gh-bridge', 'ghp_revoked');
        Http::fake(['https://api.github.com/user' => Http::response(['message' => 'Bad credentials'], 401)]);

        $finding = $this->onlyFinding($this->runOn(['owner-a/one' => $this->mapping()]));

        $this->assertSame(Severity::Unvalidated, $finding->severity);
        $this->assertStringContainsString('; name acme-pm-gh-bridge; repos owner-a/one;', $finding->message);
    }

    public function test_repos_sharing_one_write_token_path_file_share_one_line(): void
    {
        $override = $this->dir.'/shared-override';
        File::put($override, 'ghp_shared');
        chmod($override, 0o600);
        $this->fakeLogins(['ghp_shared' => 'shared-bot']);

        $finding = $this->onlyFinding($this->runOn([
            'owner-a/one' => $this->mapping($override),
            'owner-a/two' => $this->mapping($override),
        ]));

        $this->assertSame("github token source: source write_token_path; file {$override}; name UNNAMED; repos owner-a/one, owner-a/two; authenticates as shared-bot", $finding->message);
        Http::assertSentCount(1);
    }

    public function test_two_map_patterns_routing_to_one_store_key_share_one_line(): void
    {
        $keyFile = $this->store->tokenFile('owner-b-token', 'ghp_owner_b');
        $this->store->write(
            ['github.com/owner-b' => 'owner_b', 'github.com/owner-b/special' => 'owner_b'],
            ['owner_b_file' => $keyFile],
        );
        $this->fakeLogins(['ghp_owner_b' => 'owner-b-bot']);

        $finding = $this->onlyFinding($this->runOn([
            'owner-b/two' => $this->mapping(),
            'owner-b/special' => $this->mapping(),
        ]));

        $this->assertSame("github token source: source store key owner_b; file {$keyFile}; name UNNAMED; repos owner-b/two, owner-b/special; authenticates as owner-b-bot", $finding->message);
        Http::assertSentCount(1);
    }

    public function test_the_single_file_is_listed_when_no_repo_is_routed_to_it(): void
    {
        $single = $this->singleFile('ghp_single');
        $this->fakeLogins(['ghp_single' => 'single-bot']);

        $finding = $this->onlyFinding($this->runOn([]));

        $this->assertSame(Severity::Ok, $finding->severity);
        $this->assertSame("github token source: source single token file; file {$single}; name UNNAMED; repos none of the repos this install maps; authenticates as single-bot", $finding->message);
    }

    public function test_a_refused_get_user_is_unvalidated_and_still_names_the_file_and_repos(): void
    {
        $single = $this->singleFile('ghp_revoked');
        Http::fake(['https://api.github.com/user' => Http::response(['message' => 'Bad credentials'], 401)]);

        $finding = $this->onlyFinding($this->runOn(['owner-a/one' => $this->mapping()]));

        $this->assertSame(Severity::Unvalidated, $finding->severity);
        $this->assertSame("github token source: source single token file; file {$single}; name UNNAMED; repos owner-a/one; authenticates as NOT measured: GitHub answered HTTP 401 to GET /user", $finding->message);
    }

    public function test_an_answer_without_a_login_is_unvalidated_never_a_pass(): void
    {
        $this->singleFile('ghp_single');
        Http::fake(['https://api.github.com/user' => Http::response(['id' => 1], 200)]);

        $finding = $this->onlyFinding($this->runOn(['owner-a/one' => $this->mapping()]));

        $this->assertSame(Severity::Unvalidated, $finding->severity);
        $this->assertStringContainsString('authenticates as NOT measured: GET /user failed (GitHub answered GET /user with no login)', $finding->message);
    }

    public function test_a_repo_whose_token_does_not_resolve_is_not_listed(): void
    {
        // The witness: the single file serves owner-a/one and is listed; owner-b/two's key file is
        // missing, which github.token_file reports, and the single file never stands in for it.
        $this->singleFile('ghp_single');
        $this->store->write(['github.com/owner-b' => 'owner_b'], ['owner_b_file' => $this->store->dir.'/missing']);
        $this->fakeLogins(['ghp_single' => 'single-bot']);

        $finding = $this->onlyFinding($this->runOn(['owner-a/one' => $this->mapping(), 'owner-b/two' => $this->mapping()]));

        $this->assertStringContainsString('repos owner-a/one;', $finding->message);
        $this->assertStringNotContainsString('owner-b/two', $finding->message);
    }

    public function test_nothing_resolves_and_nothing_is_sent(): void
    {
        Http::fake();

        $this->assertSame([], $this->runOn(['owner-a/one' => $this->mapping()]));
        Http::assertNothingSent();
    }

    public function test_an_unread_writeback_is_silent_and_sends_nothing(): void
    {
        $this->singleFile('ghp_single');
        Http::fake();
        $ctx = new CheckContext;
        $ctx->writebackUnread = true;

        $this->assertSame([], $this->findingsOf(new GitHubTokenSourcesCheck, $ctx));
        Http::assertNothingSent();
    }

    /** @param  array<string, string>  $logins  token => login */
    private function fakeLogins(array $logins): void
    {
        Http::fake(function (Request $request) use ($logins) {
            foreach ($logins as $token => $login) {
                if ($request->url() === 'https://api.github.com/user' && $request->hasHeader('Authorization', "Bearer {$token}")) {
                    return Http::response(['login' => $login], 200);
                }
            }

            return Http::response([], 500);
        });
    }

    /**
     * @param  array<string, WritebackMapping>  $mappings
     * @return list<Finding>
     */
    private function runOn(array $mappings): array
    {
        $ctx = new CheckContext;
        $ctx->writeback = new WritebackConfig(null, $mappings);

        return $this->findingsOf(new GitHubTokenSourcesCheck, $ctx);
    }

    private function mapping(?string $writeTokenPath = null): WritebackMapping
    {
        return new WritebackMapping(8, ['merged' => 52], writeTokenPath: $writeTokenPath);
    }

    private function singleFile(string $token): string
    {
        $path = $this->dir.'/github/token';
        File::put($path, $token);
        chmod($path, 0o600);

        return $path;
    }

    private function record(string $tokenFile, string $name, string $token): void
    {
        File::put($tokenFile.'.name', json_encode(['version' => 1, 'name' => $name, 'fp' => 'sha256:'.substr(hash('sha256', $token), 0, 8)])."\n");
        chmod($tokenFile.'.name', 0o600);
    }

    /** @param  list<Finding>  $findings */
    private function onlyFinding(array $findings): Finding
    {
        $this->assertCount(1, $findings);

        return $findings[0];
    }
}
