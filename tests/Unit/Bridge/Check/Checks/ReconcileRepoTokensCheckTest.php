<?php

namespace Tests\Unit\Bridge\Check\Checks;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Checks\ReconcileRepoTokensCheck;
use App\Bridge\Support\Finding;
use App\Bridge\Support\Severity;
use App\Bridge\Writeback\GitHubTokenResolver;
use App\Bridge\Writeback\WritebackConfig;
use App\Bridge\Writeback\WritebackMapping;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\Support\MaterializesChecks;
use Tests\TestCase;

/**
 * The `Http` and `Network` arms of this check's probe switch, plus the one arm that is
 * deliberately SILENT — none of which the golden suite can reach.
 *
 * The `Unresolvable` arm IS golden-measured (two writeback fixtures land on it), so only its
 * one remedy no fixture reaches — a repo that declares its own `write_token_path` — is tested
 * here; duplicating the rest would not strengthen that measurement. The
 * remaining three arms all need a live-looking token AND a controlled HTTP outcome, which
 * a fixture captured against a real host cannot have.
 *
 * ⚠ A `switch` IS INVISIBLE TO THE COVERAGE MEASUREMENT, not merely unobserved by it:
 * `bin/check-golden-mutate.php` enumerates `if`/`elseif`/`foreach` only, so these arms
 * are absent from `docs/check-golden-coverage.md`'s disclosed-gap list ENTIRELY rather
 * than listed as UNOBSERVED. Absence from that list is therefore not protection for a
 * `switch`, and this test is the only thing standing behind these four arms.
 *
 * A SILENT ARM IS ASSERTED WITH A SENT-REQUEST WITNESS, never by emptiness alone: the
 * probe demonstrably ran and chose to say nothing, which is the actual contract for a
 * token that probed clean. Emptiness on its own would be equally satisfied by a check
 * that returned at its first line — and that indistinguishability is exactly what made
 * the `Network` arm's shared silence a defect (DL-251): only ONE arm is entitled to it.
 */
class ReconcileRepoTokensCheckTest extends TestCase
{
    use MaterializesChecks;

    private const REPO = 'owner/repo';

    private string $dir;

    private string|false $origGhToken;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/reconcile-tokens-check-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        config([
            // No conventional token file and no store (the base TestCase names an absent one),
            // so the token resolves deterministically from GH_TOKEN (source label 'GH_TOKEN').
            'bridge.secret_dir' => $this->dir,
            'bridge.providers.github.token_path' => null,
        ]);

        $this->origGhToken = getenv('GH_TOKEN');
        putenv('GH_TOKEN=ghp_reconcile_probe');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        $this->origGhToken === false ? putenv('GH_TOKEN') : putenv('GH_TOKEN='.$this->origGhToken);
        parent::tearDown();
    }

    public function test_a_401_names_the_source_to_fix(): void
    {
        Http::fake(['https://api.github.com/*' => Http::response([], 401)]);

        $findings = $this->findings();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Warn, $findings[0]['severity']);
        $this->assertStringContainsString(
            'reconcile: '.self::REPO.': token from GH_TOKEN → HTTP 401 (token expired/revoked)',
            $findings[0]['message'],
        );
        $this->assertStringContainsString('bridge:reconcile will SKIP this repo', $findings[0]['message']);
        $this->assertStringContainsString("\n  fix: fix or replace the token at that source (a person, never an agent)", $findings[0]['message']);
    }

    /** A 5xx or a rate limit is no verdict on the token, so the fix must not have it replaced. */
    public function test_a_server_error_does_not_ask_for_another_token(): void
    {
        Http::fake(['https://api.github.com/*' => Http::response([], 502)]);

        $findings = $this->findings();

        $this->assertCount(1, $findings);
        $this->assertStringContainsString("HTTP 502, so bridge:reconcile will SKIP this repo\n  fix: re-run bridge:check later", $findings[0]['message']);
        $this->assertStringNotContainsString('replace the token at that source', $findings[0]['message']);
    }

    /**
     * The 403/404 hint comes from the shared `GitHubRepoProbe::hintFor` table, which is
     * the whole point of the shared probe: bridge:check and bridge:reconcile cannot
     * diagnose one status differently.
     */
    public function test_a_403_carries_the_shared_private_repo_hint(): void
    {
        Http::fake(['https://api.github.com/*' => Http::response([], 403)]);

        $findings = $this->findings();

        $this->assertCount(1, $findings);
        $this->assertStringContainsString(
            'HTTP 403 (token lacks access to this private repo — needs `repo` scope)',
            $findings[0]['message'],
        );
    }

    public function test_a_working_token_reports_nothing(): void
    {
        Http::fake(['https://api.github.com/*' => Http::response(['full_name' => self::REPO])]);

        $this->assertSame([], $this->findings());

        // The witness: the probe ran and chose silence, rather than never running.
        Http::assertSentCount(1);
    }

    /**
     * DL-251: this arm shared `Ok`'s `break` until stage 10's follow-up, so an unreachable
     * GitHub and a token proven good produced the same output — nothing. It is still not
     * a token-validity signal, and the message says so; what changed is that "we never
     * found out" is now reported instead of being indistinguishable from "it is fine".
     */
    public function test_an_unreachable_github_reports_unvalidated_and_never_accuses_the_token(): void
    {
        // A THROWING fake is never recorded, so `assertSentCount` cannot witness this arm
        // (it reads 0 whether the probe ran or not). The handler's own side effect can.
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $findings = $this->findings();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Unvalidated, $findings[0]['severity']);
        $this->assertStringContainsString('reconcile: '.self::REPO.': could NOT reach GitHub', $findings[0]['message']);
        // The three properties the message owes, asserted separately because a single
        // substring would green on a rewording that dropped any one of them: it names the
        // repo (above), it refuses to convict the token, and it names the operator action.
        $this->assertStringContainsString('The token was NOT validated', $findings[0]['message']);
        $this->assertStringContainsString('not evidence that it is bad', $findings[0]['message']);
        $this->assertStringContainsString("\n  fix: re-run bridge:check once this host reaches api.github.com", $findings[0]['message']);

        $this->assertSame(1, $attempts, 'the probe must have run and reported the blip, not been skipped');
    }

    public function test_a_refused_write_token_path_points_only_at_that_entry(): void
    {
        // GH_TOKEN is exported (setUp) and would serve any other repo: the remedy must not
        // offer it, or the store, to a repo whose own entry is the only source it reads.
        Http::fake();

        $findings = $this->findings(mapping: new WritebackMapping(boardId: 8, stages: [], writeTokenPathRefusal: 'writeback.json: mapping for '.self::REPO.' write_token_path must be an absolute path or start with ~/ (not ~user/), naming a token file (chmod 600) — a path, never the token itself'));

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Warn, $findings[0]['severity']);
        $this->assertStringContainsString("\n  fix: set owner/repo's write_token_path in writeback.json to the absolute path of a token file holding a token that can read its pull requests (chmod 600, owned by the config dir's owner), or remove it, then re-run bridge:check", $findings[0]['message']);
        // The file serves the bridge's GitHub writes for the repo too: a read-only token there would end them.
        $this->assertStringNotContainsString('read-only', $findings[0]['message']);
        $this->assertStringEndsWith(GitHubTokenResolver::givenTokenNote(self::REPO, 'Pull requests READ'), $findings[0]['message']);
        $this->assertStringNotContainsString('[git-credential-map]', $findings[0]['message']);
        $this->assertStringNotContainsString('export GH_TOKEN', $findings[0]['message']);
        Http::assertNothingSent();
    }

    /** The single file and the store serve the writes as well, so the fix for a repo with no token of its own has the same bound. */
    public function test_a_repo_with_no_token_is_not_told_to_place_a_read_only_one(): void
    {
        putenv('GH_TOKEN');
        Http::fake();

        $findings = $this->findings();

        $this->assertStringContainsString("\n  fix: place a token that can read its pull requests (chmod 600), map it", $findings[0]['message']);
        $this->assertStringNotContainsString('read-only', $findings[0]['message']);
        $this->assertStringEndsWith(GitHubTokenResolver::givenTokenNote(self::REPO, 'Pull requests READ'), $findings[0]['message']);
    }

    /**
     * The guard, not an arm: with no validated secret dir the token-path legs cannot form
     * a path at all, so the check must short-circuit BEFORE probing — a probe here would
     * spend a network round-trip per mapping to reach a conclusion it cannot act on.
     */
    public function test_no_secret_dir_short_circuits_before_any_probe(): void
    {
        Http::fake();

        $this->assertSame([], $this->findings(secretDir: null));

        Http::assertNothingSent();
    }

    /** @return list<array{severity: Severity, message: string}> */
    private function findings(?string $secretDir = 'set', ?WritebackMapping $mapping = null): array
    {
        $ctx = new CheckContext;
        $ctx->secretDir = $secretDir === null ? null : $this->dir;
        $ctx->writeback = new WritebackConfig(7, [
            self::REPO => $mapping ?? new WritebackMapping(boardId: 8, stages: []),
        ]);

        return array_map(
            fn (Finding $f) => ['severity' => $f->severity, 'message' => $f->message],
            $this->findingsOf((new ReconcileRepoTokensCheck), $ctx),
        );
    }
}
