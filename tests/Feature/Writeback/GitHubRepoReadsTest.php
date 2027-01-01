<?php

namespace Tests\Feature\Writeback;

use App\Bridge\Check\Check;
use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Checks\GitHubRepoAccessCheck;
use App\Bridge\Check\Checks\ReconcileRepoTokensCheck;
use App\Bridge\Support\Finding;
use App\Bridge\Writeback\GitHubRepoReads;
use App\Bridge\Writeback\WritebackConfig;
use App\Bridge\Writeback\WritebackMapping;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MaterializesChecks;
use Tests\TestCase;

/**
 * One `bridge:check` run asks GitHub for a repo once ({@see GitHubRepoReads}), and the two checks that
 * read the shared answer say what each says when it asks alone, for the answers
 * {@see self::repoAnswers()} lists.
 *
 * Requests are counted inside the stub, because `Http::recorded()` leaves out one that throws.
 */
class GitHubRepoReadsTest extends TestCase
{
    use MaterializesChecks;

    private const REPO = 'owner/repo';

    private const REPO_URL = 'https://api.github.com/repos/owner/repo';

    private string $dir;

    /** @var array<string, int> "METHOD url" => times asked */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/repo-reads-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/github');
        File::put($this->dir.'/github/token', 'ghp_synthetic');
        chmod($this->dir.'/github/token', 0o600);
        config(['bridge.config_dir' => $this->dir, 'bridge.secret_dir' => $this->dir, 'bridge.providers.github.token_path' => null, 'bridge.protocol_invalid_label.repos' => []]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /**
     * The answer to the repo read, then the severity `reconcile.repo_tokens` (null: silent) and
     * `github.repo_access` give it.
     *
     * @return array<string, array{0: Closure, 1: ?string, 2: string}>
     */
    public static function repoAnswers(): array
    {
        return [
            'readable' => [fn () => Http::response(['default_branch' => 'main', 'private' => true]), null, 'Ok'],
            'malformed body' => [fn () => Http::response('<html>not json'), null, 'Ok'],
            '401' => [fn () => Http::response(['message' => 'Bad credentials'], 401), 'Warn', 'Unvalidated'],
            '403 permission refusal' => [fn () => Http::response(['message' => 'Resource not accessible by personal access token'], 403), 'Warn', 'Warn'],
            '403 SAML' => [fn () => Http::response(['message' => 'Resource protected by organization SAML enforcement.'], 403), 'Warn', 'Warn'],
            '403 rate limit by header' => [fn () => Http::response(['message' => 'slow down'], 403, ['X-RateLimit-Remaining' => '0']), 'Warn', 'Unvalidated'],
            '403 rate limit by body' => [fn () => Http::response(['message' => 'You have exceeded a secondary rate limit'], 403), 'Warn', 'Unvalidated'],
            '404' => [fn () => Http::response(['message' => 'Not Found'], 404), 'Warn', 'Warn'],
            '429' => [fn () => Http::response([], 429), 'Warn', 'Unvalidated'],
            '502' => [fn () => Http::response('bad gateway', 502), 'Warn', 'Unvalidated'],
            'timeout' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out'), 'Unvalidated', 'Unvalidated'],
        ];
    }

    #[DataProvider('repoAnswers')]
    public function test_one_run_reads_the_repo_once_and_both_checks_answer_as_if_they_asked_alone(Closure $answer, ?string $tokensSeverity, string $accessSeverity): void
    {
        $this->fakeGitHub($answer);
        $tokensAlone = $this->reported(new ReconcileRepoTokensCheck, $this->context());
        $accessAlone = $this->reported(new GitHubRepoAccessCheck, $this->context());
        $this->assertSame(2, $this->asked['GET '.self::REPO_URL], 'two runs must not share an answer');

        $this->asked = [];
        $run = $this->context();
        $tokens = $this->reported(new ReconcileRepoTokensCheck, $run);
        $access = $this->reported(new GitHubRepoAccessCheck, $run);

        $this->assertSame(1, $this->asked['GET '.self::REPO_URL], 'one run must ask GitHub for the repo once');
        $this->assertSame($tokensAlone, $tokens);
        $this->assertSame($accessAlone, $access);
        $this->assertSame($tokensSeverity === null ? [] : [$tokensSeverity], array_column($tokens, 0));
        $this->assertSame([$accessSeverity], array_column($access, 0));
    }

    /** GitHub ignores case in a repo name, so a label list that spells a mapped repo another way names the same repo. */
    public function test_two_spellings_of_one_repo_are_one_read(): void
    {
        config(['bridge.protocol_invalid_label.repos' => ['Owner/Repo']]);
        $this->fakeGitHub(fn () => Http::response(['default_branch' => 'main', 'private' => true]));

        $this->assertCount(2, $this->reported(new GitHubRepoAccessCheck, $this->context()));

        $this->assertSame(1, ($this->asked['GET '.self::REPO_URL] ?? 0) + ($this->asked['GET https://api.github.com/repos/Owner/Repo'] ?? 0));
    }

    public function test_an_answer_is_never_shared_between_tokens_or_repos(): void
    {
        $this->fakeGitHub(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer ghp_refused')
            ? Http::response([], 404)
            : Http::response(['default_branch' => basename($request->url())]));
        $reads = new GitHubRepoReads;

        $this->assertSame('repo', $reads->view('ghp_accepted', self::REPO)->defaultBranch);
        $this->assertSame('other', $reads->view('ghp_accepted', 'owner/other')->defaultBranch);
        $this->assertSame('repo', $reads->view('ghp_accepted', self::REPO)->defaultBranch);
        try {
            $reads->view('ghp_refused', self::REPO);
            $this->fail('a token GitHub refuses was given the answer another token got');
        } catch (RequestException $e) {
            $this->assertSame(404, $e->response->status());
        }

        $this->assertSame(['GET '.self::REPO_URL => 2, 'GET https://api.github.com/repos/owner/other' => 1], $this->asked);
    }

    private function fakeGitHub(Closure $repoAnswer): void
    {
        Http::fake(function (Request $request) use ($repoAnswer) {
            $key = $request->method().' '.$request->url();
            $this->asked[$key] = ($this->asked[$key] ?? 0) + 1;

            return match (true) {
                $request->method() === 'POST' => Http::response(['message' => 'Validation Failed'], 422),
                str_contains($request->url(), '/issues/comments') => Http::response([]),
                str_contains($request->url(), '/pulls?'), str_contains($request->url(), '/issues?') => Http::response([['number' => 7, 'locked' => false]]),
                default => $repoAnswer($request),
            };
        });
    }

    private function context(): CheckContext
    {
        $ctx = new CheckContext;
        $ctx->secretDir = $this->dir;
        $ctx->writeback = new WritebackConfig(7, [self::REPO => new WritebackMapping(boardId: 8, stages: [])]);

        return $ctx;
    }

    /** @return list<array{0: string, 1: string}> severity and message of each finding */
    private function reported(Check $check, CheckContext $ctx): array
    {
        return array_map(fn (Finding $finding): array => [$finding->severity->name, $finding->message], $this->findingsOf($check, $ctx));
    }
}
