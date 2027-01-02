<?php

namespace Tests\Feature\Handlers;

use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Handlers\KanbanPromoteReleasedHandler;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Writeback\KanbanClient;
use App\Bridge\Writeback\PullRequestOrigin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CoordCredentialStoreFixture;
use Tests\Support\KanbanCardStub;
use Tests\Support\KanbanSearchSim;
use Tests\Support\PastedTokenFixture;
use Tests\Support\PullRequestRepos;
use Tests\Support\ReleaseGateDeclarationStub;
use Tests\TestCase;

/**
 * KanbanPromoteReleasedHandler (DL-207) — the board-wide Shipped→Released scan on a
 * release merge to main. shipped=52, released=53, board=8.
 *
 * ⚠ EVERY board row here carries `board_id` (DL-298, card#7211): a candidate is now
 * re-checked against the mapped board before it is promoted, so a row that does not name
 * board 8 is refused — and kanban returns `board_id` on every task row, so a fixture
 * omitting it was never a realistic search result. The refusal leg itself lives in
 * `tests/Feature/Writeback/ResolvedRowBoardGuardTest.php`, with its paired witness.
 *
 * `RefreshDatabase` (DL-429): a foreign-`board_id` row here is now genuinely REFUSED
 * (the ordering fix that runs `MappedBoardGuard::refuses` before the bare-`pr_number`
 * alert), which is a DL-300 write to `writeback_board_divergences` — the first row this
 * class's tests ever committed. Without the trait that row OUTLIVES this class on a real
 * DB connection (MariaDB CI legs; SQLite `:memory:` never shows it) — CLAUDE_TESTING.md
 * § Isolation.
 */
class KanbanPromoteReleasedHandlerTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/promo-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::ensureDirectoryExists($this->dir.'/github');
        config([
            'bridge.config_dir' => $this->dir,
            'bridge.secret_dir' => $this->dir,
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
        ]);
        $this->writeWriteback(['promote_on_release' => true]);
        $this->writeTokens();
        // Registered first, so it answers before any stub a test adds: none of these repos
        // declares a release-gate obligation (ReleaseGateHold), so each scans as before.
        Http::fake(ReleaseGateDeclarationStub::absent() + ReleaseGateDeclarationStub::absent('Owner/repo'));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** @param array<string,mixed> $extra */
    private function writeWriteback(array $extra): void
    {
        $this->writeWritebackKeyed('owner/repo', $extra);
    }

    /** @param array<string,mixed> $extra */
    private function writeWritebackKeyed(string $key, array $extra): void
    {
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => [$key => array_merge([
                'board_id' => 8, 'stages' => ['merged' => 52, 'merged_to_main' => 53],
            ], $extra)],
        ]));
    }

    private const ALERT_URL = 'http://127.0.0.1:9932/';

    /**
     * The same mapping WITH an alert channel — this handler's fixture had none, so its
     * three pre-existing notify() calls were never exercised (card#5312).
     *
     * @param  array<string,mixed>  $extra
     */
    private function writeWritebackWithAlert(array $extra): void
    {
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'alert_channel' => ['url' => self::ALERT_URL],
            'mappings' => ['owner/repo' => array_merge([
                'board_id' => 8, 'stages' => ['merged' => 52, 'merged_to_main' => 53],
            ], $extra)],
        ]));
    }

    private function isAlertPush(Request $r): bool
    {
        return $r->method() === 'POST' && str_starts_with($r->url(), self::ALERT_URL);
    }

    private function writeTokens(): void
    {
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        File::put($this->dir.'/github/token', 'ghp_read');
        chmod($this->dir.'/github/token', 0o600);
    }

    /**
     * `$extra` is registered AHEAD of the defaults below. `+` keeps the LEFT operand's
     * entries and their positions, which is the only order that reaches a request the
     * defaults would otherwise answer (`CLAUDE_GOTCHAS.md` G-020).
     *
     * @param  list<array<string,mixed>>  $cards
     * @param  array<string, mixed>  $extra
     */
    private function fakeBoard(array $cards, array $extra = []): void
    {
        Http::fake($extra + [
            '*/tasks/search.json*' => Http::response(['data' => $cards, 'links' => ['next' => null]]),
            'https://api.github.com/repos/owner/repo/pulls/100' => Http::response(PullRequestRepos::same(['merged' => true, 'merge_commit_sha' => 'SHA5', 'state' => 'closed', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/pulls/101' => Http::response(PullRequestRepos::same(['merged' => true, 'merge_commit_sha' => 'SHA6', 'state' => 'closed', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/pulls/102' => Http::response(PullRequestRepos::same(['merged' => false, 'merge_commit_sha' => 'TESTMERGE', 'state' => 'open', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/compare/SHA5...main' => Http::response(['status' => 'ahead']),
            'https://api.github.com/repos/owner/repo/compare/SHA6...main' => Http::response(['status' => 'diverged']),
        ] + (new KanbanCardStub(array_column(array_filter($cards, static fn (array $c): bool => is_int($c['id'] ?? null)), null, 'id')))->stub());   // the move + the owner-clear read (last: least specific)
    }

    private function handle(string $repo = 'owner/repo'): void
    {
        (new KanbanPromoteReleasedHandler)->handle(
            ReactionTarget::make('kanban_promote_released', $repo, payload: ['repo' => $repo]),
            AgentConfig::fromArray('prod-agent', ['identity' => ['kanban_user_id' => 1], 'subscriptions' => []]),
        );
    }

    private function assertMoved(int $cardId, int $stage): void
    {
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && str_contains($r->url(), "/tasks/{$cardId}.json")
            && ! isset($r['task'])   // DL-219: flat move body, no task wrapper
            && $r['workflow_stage_id'] === $stage);
    }

    private function assertNotMoved(int $cardId): void
    {
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && str_contains($r->url(), "/tasks/{$cardId}.json"));
    }

    /**
     * Where a pasted token can sit: the store's map value (round 1), or a path setting the store or
     * the single file is read from (round 2) — every one must reach no log line.
     *
     * @return array<string, array{0: callable(CoordCredentialStoreFixture, string): void}>
     */
    public static function pastedTokenPlaces(): array
    {
        return [
            'the store map value' => [fn ($s, $t) => $s->write(['github.com/owner/repo' => $t], [])],
            'BRIDGE_COORD_CREDENTIALS_PATH' => [fn ($s, $t) => config(['bridge.coord_credentials_path' => $t])],
            'BRIDGE_GITHUB_TOKEN_PATH' => [function ($s, $t): void {
                $s->write([], []);
                config(['bridge.providers.github.token_path' => $t]);
            }],
        ];
    }

    /** @param  callable(CoordCredentialStoreFixture, string): void  $arrange */
    #[DataProvider('pastedTokenPlaces')]
    public function test_a_pasted_token_is_in_no_log_line_and_no_alert(callable $arrange): void
    {
        $pasted = PastedTokenFixture::value();
        $this->writeWritebackWithAlert(['promote_on_release' => true, 'stages' => ['merged' => 52, 'merged_to_main' => 53]]);
        $arrange((new CoordCredentialStoreFixture($this->dir.'/coord'))->use(), $pasted);
        $this->fakeBoard(
            [['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']]],
            [self::ALERT_URL.'*' => Http::response('ok')],
        );
        $logged = [];
        Log::listen(function (MessageLogged $e) use (&$logged): void {
            $logged[] = $e->message.' '.json_encode($e->context);
        });

        $this->handle();

        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.github.com/'));
        Http::assertSent(fn (Request $r) => $this->isAlertPush($r));
        foreach ($logged as $line) {
            $this->assertStringNotContainsString($pasted, $line);
        }
        $this->assertNotEmpty(array_filter($logged, fn (string $line) => str_contains($line, 'no GitHub read token') && str_contains($line, 'credential-shaped')), 'the witness: the skip is logged, with the elided name');
        Http::assertNotSent(fn (Request $r) => str_contains($r->body(), $pasted) || str_contains(json_encode($r->headers()) ?: '', $pasted));
    }

    public function test_the_github_token_is_resolved_with_the_configured_repo_spelling(): void
    {
        // ⛔ card#7124 review — MAJOR 1. Until DL-293, reaching the resolver required
        // mappingFor() to have matched BYTE-FOR-BYTE, so the payload spelling WAS the
        // configured key and passing `$repo` was safe by construction. DL-293 removed that
        // guarantee: this leg now runs for a payload spelled differently from the key, and
        // the store's `[git-credential-map]` is case-SENSITIVE (DL-185), so probing the
        // payload spelling resolves a DIFFERENT credential (in practice: none) from the one
        // `bridge:check` verifies, which iterates the configured keys.
        //
        // Proven on a REAL store (DL-456): the configured spelling and the payload spelling
        // are each mapped to their own key, so the Bearer the GitHub read carries names which
        // spelling the case-sensitive store was asked with.
        $this->writeWritebackKeyed('owner/Repo', ['promote_on_release' => true]);
        $store = (new CoordCredentialStoreFixture($this->dir.'/coord'))->use();
        $store->write(
            ['github.com/owner/Repo' => 'configured', 'github.com/Owner/repo' => 'payload'],
            ['configured_file' => $store->tokenFile('configured', 'tok:owner/Repo'), 'payload_file' => $store->tokenFile('payload', 'tok:Owner/repo')],
        );
        // ⚑ The GitHub read is addressed with the PAYLOAD spelling, so `fakeBoard`'s
        // `…/repos/owner/repo/…` defaults do not answer it — `Str::is` is case-SENSITIVE.
        // Until card#7300 that left the request UNSTUBBED, and `Http::fake()` does not block
        // one: it went to the real api.github.com on every suite run with this Bearer
        // attached, and the assertion below passed on whatever GitHub answered.
        $this->fakeBoard(
            [['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']]],
            [
                // BOTH GitHub reads this card takes are addressed with the payload spelling,
                // not just the first — the compare only became visible once the pulls read
                // was stubbed and the promote could get past it (card#7300, pass 2).
                'https://api.github.com/repos/Owner/repo/pulls/100' => Http::response(
                    PullRequestRepos::same(['merged' => true, 'merge_commit_sha' => 'SHA5', 'state' => 'closed', 'base' => ['ref' => 'dev']]),
                ),
                'https://api.github.com/repos/Owner/repo/compare/SHA5...main' => Http::response(['status' => 'ahead']),
            ],
        );

        $this->handle('Owner/repo');   // the PAYLOAD spelling, which is not the key

        // The URL is pinned, not just its host: the spelling the read is addressed with is
        // what makes the stub above the one that answers, so a test that asserted only the
        // host could go green on a request no stub had answered.
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.github.com/repos/Owner/repo/pulls/100'
            && $r->hasHeader('Authorization', 'Bearer tok:owner/Repo'));
        Http::assertNotSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer tok:Owner/repo'));
    }

    public function test_promotes_only_shipped_cards_whose_merge_is_on_main(): void
    {
        $this->fakeBoard([
            ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [], 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']],   // on main → promote
            ['id' => 6, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['pr_number' => 101, 'pr_url' => 'https://github.com/owner/repo/pull/101']],   // diverged → leave
            ['id' => 7, 'board_id' => 8, 'workflow_stage_id' => 50, 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']],   // not shipped → skip
            ['id' => 8, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['dl_number' => 'DL-1']],   // no PR → skip
            ['id' => 9, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['pr_number' => 102, 'pr_url' => 'https://github.com/owner/repo/pull/102']],   // open PR → skip
        ]);

        $this->handle();

        $this->assertMoved(5, 53);
        $this->assertNotMoved(6);
        $this->assertNotMoved(7);
        $this->assertNotMoved(8);
        $this->assertNotMoved(9);
    }

    /** @return array<string, array{0: string}> */
    public static function forkOrigins(): array
    {
        return ['a fork' => ['fork'], 'a deleted fork' => ['deletedFork']];
    }

    #[DataProvider('forkOrigins')]
    public function test_a_shipped_card_that_tracks_a_merged_pull_request_from_a_fork_is_not_promoted(string $build): void
    {
        $this->promoteBesideAForkCandidate($build, 'ahead');

        Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx = []) => ($ctx['catalog_id'] ?? null) === 'promote_released.pr_from_fork'
            && ($ctx['card_id'] ?? null) === 5 && ($ctx['pr'] ?? null) === 103 && str_contains($msg, PullRequestOrigin::IGNORED))->once();
        Http::assertSent(fn (Request $r) => $this->isAlertPush($r) && str_contains($r->body(), 'promote_pr_from_fork'));
    }

    /** The alert is sent once per repo and reason, so one sent too early would silence the one that is due. */
    #[DataProvider('forkOrigins')]
    public function test_a_fork_candidate_that_is_not_on_main_yet_is_skipped_without_a_warning(string $build): void
    {
        $this->promoteBesideAForkCandidate($build, 'diverged');

        Log::shouldNotHaveReceived('warning');
        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r));
    }

    private function promoteBesideAForkCandidate(string $build, string $compareStatus): void
    {
        $this->promoteBeside(PullRequestRepos::$build(
            ['merged' => true, 'merge_commit_sha' => 'SHA7', 'state' => 'closed', 'base' => ['ref' => 'dev']],
        ), $compareStatus);

        $this->assertNotMoved(5);
    }

    /** @return array<string, array{0: string, 1: int, 2: ?string}> */
    public static function reverts(): array
    {
        return [
            'of a fork' => ['fork', 200, 'revert_of_fork'],
            'of a deleted fork' => ['deletedFork', 200, 'revert_of_fork'],
            'of a pull request GitHub does not show' => ['same', 404, 'revert_source_read_refused'],
            'of our own pull request' => ['same', 200, null],
        ];
    }

    /** Card 5 tracks a merged and released revert of pull request 90. */
    #[DataProvider('reverts')]
    public function test_a_released_revert_promotes_its_card_only_when_it_reverts_our_own_work(string $origin, int $status, ?string $refusal): void
    {
        $this->promoteBeside(PullRequestRepos::same(
            ['merged' => true, 'merge_commit_sha' => 'SHA7', 'state' => 'closed', 'base' => ['ref' => 'dev'], 'head' => ['ref' => 'revert-90-card-5-x']],
        ), 'ahead', ['https://api.github.com/repos/owner/repo/pulls/90' => Http::response(PullRequestRepos::$origin(['merged' => true, 'head' => ['ref' => 'card-5-x']]), $status)]);

        if ($refusal === null) {
            $this->assertMoved(5, 53);

            return;
        }
        $this->assertNotMoved(5);
        Http::assertSent(fn (Request $r) => $this->isAlertPush($r) && str_contains($r->body(), $refusal));
    }

    public function test_a_rate_limit_on_the_reverted_pull_request_keeps_the_scan_owed(): void
    {
        $this->expectException(RequestException::class);

        try {
            $this->promoteBeside(PullRequestRepos::same(
                ['merged' => true, 'merge_commit_sha' => 'SHA7', 'state' => 'closed', 'base' => ['ref' => 'dev'], 'head' => ['ref' => 'revert-90-card-5-x']],
            ), 'ahead', ['https://api.github.com/repos/owner/repo/pulls/90' => Http::response([], 429)]);
        } finally {
            $this->assertNotMoved(5);
        }
    }

    /**
     * Runs the scan over card 5, whose pull request is `$pull`, and card 7, whose comes from this repository.
     *
     * @param  array<string, mixed>  $pull
     * @param  array<string, mixed>  $github
     */
    private function promoteBeside(array $pull, string $compareStatus, array $github = []): void
    {
        $this->writeWritebackWithAlert(['promote_on_release' => true]);
        $this->fakeBoard([
            ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [], 'payload' => ['pr_url' => 'https://github.com/owner/repo/pull/103']],
            ['id' => 7, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [], 'payload' => ['pr_url' => 'https://github.com/owner/repo/pull/100']],
        ], $github + [
            self::ALERT_URL.'*' => Http::response('ok'),
            'https://api.github.com/repos/owner/repo/pulls/103' => Http::response($pull),
            'https://api.github.com/repos/owner/repo/compare/SHA7...main' => Http::response(['status' => $compareStatus]),
        ]);
        Log::spy();

        $this->handle();

        $this->assertMoved(7, 53);   // control: a pull request from this repository still promotes
    }

    /**
     * DL-429 — the org-move collision. `owner/repo` is the new repo; its PR numbers restarted,
     * so its #100 is not the #100 the old repo's cards were stamped with. Three Shipped cards
     * carry the number 100; only the one whose pr_url names THIS repo's #100 may be promoted.
     * The bare-number card names no repo at all, so it must not even be read against this
     * repo's #100 — that read is what attributed an old card to an unrelated new PR.
     * (Attribute a bare pr_number to the mapped repo again ⇒ card 6 is promoted ⇒ RED.)
     */
    public function test_a_card_is_promoted_only_by_the_pull_request_its_own_repo_and_number_name(): void
    {
        $this->fakeBoard([
            ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [],
                'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/oldorg/repo/pull/100']],
            ['id' => 6, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [],
                'payload' => ['pr_number' => 100]],
            ['id' => 7, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [],
                'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']],
        ]);
        Log::spy();

        $this->handle();

        $this->assertNotMoved(5);
        $this->assertNotMoved(6);
        $this->assertMoved(7, 53);   // control: the same fixture DOES promote a card naming this repo's PR
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), '/pulls/100')), 'only card 7 may read this repo\'s #100');
        // The bare card is SAID to be skipped — this leg has no reconcile backstop, so a card
        // left at Shipped in silence is the failure. Card 5 names another repo: not ours, quiet.
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx = []) => ($ctx['catalog_id'] ?? null) === 'promote_released.bare_pr_number'
            && ($ctx['card_id'] ?? null) === 6)->once();
        Log::shouldNotHaveReceived('warning', [\Mockery::any(), \Mockery::on(fn ($ctx) => ($ctx['card_id'] ?? null) === 5)]);
    }

    /**
     * The DL-429 bare-number alert must run AFTER `MappedBoardGuard::refuses` — a row this
     * guard has not yet cleared must never be spoken about, on the same boundary discipline
     * as every other guard in this scan (DL-298, card#7211). A card the board-scoped search
     * should never have returned (another tenant's board) is refused SILENTLY by that guard;
     * it must not ALSO get the bare-number alert, which would speak about a row the board
     * gate exists to keep this handler from ever touching.
     * (Move the bare-number check above the board guard again ⇒ the bare-number alert fires
     * for card 6 ⇒ RED.)
     */
    public function test_the_bare_pr_number_alert_never_fires_for_a_row_off_the_mapped_board(): void
    {
        $this->fakeBoard([
            ['id' => 6, 'board_id' => 99, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [],
                'payload' => ['pr_number' => 100]],
        ]);
        Log::spy();

        $this->handle();

        $this->assertNotMoved(6);
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx = []) => ($ctx['catalog_id'] ?? null) === 'mapped_board_guard.card_not_on_mapped_board')->once();
        Log::shouldNotHaveReceived('warning', [\Mockery::any(), \Mockery::on(fn ($ctx) => ($ctx['catalog_id'] ?? null) === 'promote_released.bare_pr_number')]);
    }

    public function test_skips_pinned_shipped_card(): void
    {
        $this->fakeBoard([
            ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100'], 'block_reason' => 'human hold'],
        ]);

        $this->handle();

        $this->assertNotMoved(5);
    }

    public function test_no_github_token_is_a_noop_no_move(): void
    {
        // Authoritative token_path override to a missing file → resolve fails loud with NO
        // store/env fallback (GitHubTokenResolver leg 1), deterministically unresolvable.
        File::delete($this->dir.'/github/token');
        config(['bridge.providers.github.token_path' => $this->dir.'/github/absent-token']);
        $this->fakeBoard([
            ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [], 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']],
        ]);

        $this->handle();

        $this->assertNotMoved(5);
        // No board read either — the token gate is before the scan.
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/tasks/search.json'));
    }

    public function test_flag_off_is_a_noop(): void
    {
        $this->writeWriteback([]);   // promote_on_release absent
        $this->fakeBoard([
            ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [], 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']],
        ]);

        $this->handle();

        $this->assertNotMoved(5);
    }

    public function test_unconfigured_repo_is_a_noop(): void
    {
        $this->fakeBoard([]);

        $this->handle('other/unmapped');

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_truncated_board_read_is_loud_but_still_promotes_the_visible_cards(): void
    {
        $row = ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']];
        // A board one card past the ceiling drives readBoardCards to MAX_PAGES → truncated=true.
        // The scan must proceed on the partial view AND warn (no reconcile backstop for this leg).
        Log::spy();
        $board = (new KanbanSearchSim(range(1, KanbanClient::MAX_PAGES * KanbanClient::SEARCH_LIMIT + 1)))->put($row);
        Http::fake([
            '*/tasks/search.json*' => $board->responder(),
            'https://api.github.com/repos/owner/repo/pulls/100' => Http::response(PullRequestRepos::same(['merged' => true, 'merge_commit_sha' => 'SHA5', 'state' => 'closed', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/compare/SHA5...main' => Http::response(['status' => 'ahead']),
        ] + (new KanbanCardStub([5 => $row]))->stub());

        $this->handle();

        $this->assertMoved(5, 53);   // partial view is still scanned + promoted
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $m) => str_contains($m, 'hit the page ceiling'))->once();
    }

    public function test_transient_getpull_5xx_propagates_for_redelivery(): void
    {
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => [
                ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [], 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']],
            ], 'links' => ['next' => null]]),
            'https://api.github.com/repos/owner/repo/pulls/100' => Http::response(['message' => 'boom'], 503),
        ]);

        $this->expectException(RequestException::class);
        $this->handle();
    }

    public function test_permanent_getpull_4xx_skips_the_card(): void
    {
        $rows = [
            5 => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [], 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']],
            6 => ['id' => 6, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['pr_number' => 101, 'pr_url' => 'https://github.com/owner/repo/pull/101']],
        ];
        Http::fake([
            '*/tasks/search.json*' => Http::response(['data' => array_values($rows), 'links' => ['next' => null]]),
            'https://api.github.com/repos/owner/repo/pulls/100' => Http::response(['message' => 'Not Found'], 404),
            'https://api.github.com/repos/owner/repo/pulls/101' => Http::response(PullRequestRepos::same(['merged' => true, 'merge_commit_sha' => 'SHA6', 'state' => 'closed', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/compare/SHA6...main' => Http::response(['status' => 'identical']),
        ] + (new KanbanCardStub($rows))->stub());

        $this->handle();   // 404 on card 5 must not abort; card 6 still promotes

        $this->assertMoved(6, 53);
        $this->assertNotMoved(5);
    }

    // --- card#5312 / DL-274: this leg's three permanent-refusal arms became live signals ---

    public function test_getpull_4xx_alerts_and_skips_the_card(): void
    {
        $this->writeWritebackWithAlert(['promote_on_release' => true]);
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/search.json*' => Http::response(['data' => [
                ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [], 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']],
            ], 'links' => ['next' => null]]),
            'https://api.github.com/repos/owner/repo/pulls/100' => Http::response(['message' => 'Not Found'], 404),
        ]);
        Log::spy();

        $this->handle();

        // card#12968: the refusal names the token source that was refused.
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c = []) => ($c['catalog_id'] ?? null) === 'promote_released.getpull_4xx'
            && ($c['token_source'] ?? null) === 'single token file')->once();
        // FLAT reason: GitHub answers 404 for a private repo this token cannot see, so a
        // named 403/404 split here would be wrong-but-specific.
        Http::assertSent(fn (Request $r) => $this->isAlertPush($r)
            && $r['type'] === 'writeback_move_failed'
            && $r['reason'] === 'promote_getpull_4xx'
            && $r['outcome'] === 'promote_on_release'
            && $r['card_id'] === 5);
        $this->assertNotMoved(5);
    }

    public function test_compare_status_4xx_alerts_and_skips_the_card(): void
    {
        $this->writeWritebackWithAlert(['promote_on_release' => true]);
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/search.json*' => Http::response(['data' => [
                ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [], 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']],
            ], 'links' => ['next' => null]]),
            'https://api.github.com/repos/owner/repo/pulls/100' => Http::response(PullRequestRepos::same(['merged' => true, 'merge_commit_sha' => 'SHA5', 'state' => 'closed', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/compare/SHA5...main' => Http::response(['message' => 'No common ancestor'], 404),
        ]);
        Log::spy();

        $this->handle();

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r) && $r['reason'] === 'promote_compare_4xx');
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c = []) => ($c['catalog_id'] ?? null) === 'promote_released.compare_4xx'
            && ($c['token_source'] ?? null) === 'single token file')->once();
        $this->assertNotMoved(5);
    }

    public function test_promote_move_422_alerts_the_only_arm_of_this_class_observed_in_production(): void
    {
        // The 2026-07-21 incident: a 422 ("this endpoint does not use a resource wrapper")
        // no-op'd the promote leg silently for 15 days. This leg has NO reconcile backstop,
        // so its failure paths are the ones that most need to be loud.
        $this->writeWritebackWithAlert(['promote_on_release' => true]);
        Log::spy();
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/search.json*' => Http::response(['data' => [
                ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [], 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']],
            ], 'links' => ['next' => null]]),
            'https://api.github.com/repos/owner/repo/pulls/100' => Http::response(PullRequestRepos::same(['merged' => true, 'merge_commit_sha' => 'SHA5', 'state' => 'closed', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/compare/SHA5...main' => Http::response(['status' => 'ahead']),
            '*/tasks/*.json' => Http::response(['message' => 'This endpoint does not use a resource wrapper'], 422),
        ]);

        $this->handle();

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r)
            && $r['reason'] === 'promote_movecard_4xx'
            && $r['card_id'] === 5);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $msg, array $ctx) => str_contains($msg, 'kanban refused the move')
            && $ctx['status'] === 422
            && str_contains($ctx['body'], 'resource wrapper'));
    }

    public function test_promote_move_403_alerts_the_read_but_not_write_reason(): void
    {
        $this->writeWritebackWithAlert(['promote_on_release' => true]);
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/search.json*' => Http::response(['data' => [
                ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [], 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']],
            ], 'links' => ['next' => null]]),
            'https://api.github.com/repos/owner/repo/pulls/100' => Http::response(PullRequestRepos::same(['merged' => true, 'merge_commit_sha' => 'SHA5', 'state' => 'closed', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/compare/SHA5...main' => Http::response(['status' => 'ahead']),
            '*/tasks/*.json' => Http::response(['message' => 'forbidden'], 403),
        ]);

        $this->handle();

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r)
            && $r['reason'] === 'promote_movecard_403_not_writable_by_this_token');
    }

    public function test_no_github_token_alerts_now_that_the_fixture_has_a_channel(): void
    {
        // A pre-existing notify() call that no test could see: this handler's fixture
        // carried no alert_channel, so all three of its alerts were unasserted.
        $this->writeWritebackWithAlert(['promote_on_release' => true]);
        File::delete($this->dir.'/github/token');
        config(['bridge.providers.github.token_path' => $this->dir.'/github/absent-token']);
        Http::fake([self::ALERT_URL.'*' => Http::response(['ok' => true])]);
        Log::spy();

        $this->handle();

        Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c = []) => ($c['catalog_id'] ?? null) === 'promote_released.no_github_token'
            && ($c['token_source'] ?? null) === 'single token file')->once();
        Http::assertSent(fn (Request $r) => $this->isAlertPush($r)
            && $r['reason'] === 'promote_no_github_token'
            && $r['card_id'] === null);
    }

    public function test_truncated_board_read_alerts(): void
    {
        $row = ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']];
        $this->writeWritebackWithAlert(['promote_on_release' => true]);
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/search.json*' => (new KanbanSearchSim(range(1, KanbanClient::MAX_PAGES * KanbanClient::SEARCH_LIMIT + 1)))->put($row)->responder(),
            'https://api.github.com/repos/owner/repo/pulls/100' => Http::response(PullRequestRepos::same(['merged' => true, 'merge_commit_sha' => 'SHA5', 'state' => 'closed', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/compare/SHA5...main' => Http::response(['status' => 'ahead']),
        ] + (new KanbanCardStub([5 => $row]))->stub());

        $this->handle();

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r) && $r['reason'] === 'promote_board_truncated');
        $this->assertMoved(5, 53);   // the partial view is still promoted
    }

    // --- card#5968 / DL-285: the three PRE-SCAN gaps join the signalling set ---

    public function test_missing_payload_repo_alerts_on_the_empty_repo_key(): void
    {
        // The repo IS the dedup tuple's first element and it is what is missing, so the
        // arm degrades to '' rather than staying silent — the shape the move handler's
        // payload arms already use. The alert_channel loads from writeback.json, which
        // exists here (the mapping is simply never consulted).
        $this->writeWritebackWithAlert(['promote_on_release' => true]);
        Log::spy();
        Http::fake([self::ALERT_URL.'*' => Http::response(['ok' => true])]);

        (new KanbanPromoteReleasedHandler)->handle(
            ReactionTarget::make('kanban_promote_released', 'owner/repo', payload: ['repo' => null]),
            AgentConfig::fromArray('prod-agent', ['identity' => ['kanban_user_id' => 1], 'subscriptions' => []]),
        );

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r)
            && $r['type'] === 'writeback_move_failed'
            && $r['reason'] === 'promote_repo_invalid'
            && $r['repo'] === ''
            && $r['outcome'] === 'promote_on_release'
            && $r['card_id'] === null
            && $r['issue_number'] === null);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $m) => str_contains($m, 'payload.repo is missing'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/tasks/search.json'));
    }

    public function test_a_promote_mapping_missing_a_stage_is_refused_at_load_not_at_the_handler(): void
    {
        // The disposition of the third pre-scan gap, asserted rather than asserted-about:
        // its `Log::warning` stays log-only because the branch is TYPE-NARROWING, and the
        // reason it is unreachable is this fail-closed load. If that guard is ever relaxed,
        // this test reds and the handler branch becomes a real refusal needing a signal.
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52], 'promote_on_release' => true]],
        ]));

        $this->expectException(ConfigException::class);
        $this->handle();
    }

    public function test_absent_writeback_json_still_logs_and_cannot_push(): void
    {
        // The Branch-#3 degradation, asserted rather than assumed: the arm routes through
        // the paired primitive, but the notifier loads its channel from the very file that
        // is absent, so no push is structurally possible. The durable log is the record.
        File::delete($this->dir.'/writeback.json');
        Log::spy();
        Http::fake([self::ALERT_URL.'*' => Http::response(['ok' => true])]);

        $this->handle();

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $m) => str_contains($m, 'writeback is not configured'));
        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r));
    }

    // --- card#5968: promote_candidate_cap, the one DL-274 arm no test could reach ---

    public function test_candidate_overflow_alerts_and_processes_exactly_the_cap(): void
    {
        $this->writeWritebackWithAlert(['promote_on_release' => true]);
        $over = self::cap() + 1;
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/search.json*' => Http::response(['data' => $this->shippedCards($over), 'links' => ['next' => null]]),
            // Unmerged ⇒ each candidate costs exactly one getPull and promotes nothing, so
            // the getPull count IS the number of candidates the cap let through.
            'https://api.github.com/repos/owner/repo/pulls/*' => Http::response(PullRequestRepos::same(['merged' => false, 'merge_commit_sha' => 'TESTMERGE', 'state' => 'open', 'base' => ['ref' => 'dev']])),
        ]);

        $this->handle();

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r)
            && $r['reason'] === 'promote_candidate_cap'
            && $r['outcome'] === 'promote_on_release'
            && $r['card_id'] === null);
        $this->assertSame(self::cap(), $this->getPullCount(), 'the cap must truncate the candidate list, not merely warn about it');
    }

    public function test_exactly_the_cap_is_not_an_overflow(): void
    {
        // The negative control for the leg above: `>` not `>=`. Without it, "an alert
        // fired" could be true for any board at or near the cap, and the truncation
        // assertion would hold trivially.
        $this->writeWritebackWithAlert(['promote_on_release' => true]);
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/search.json*' => Http::response(['data' => $this->shippedCards(self::cap()), 'links' => ['next' => null]]),
            'https://api.github.com/repos/owner/repo/pulls/*' => Http::response(PullRequestRepos::same(['merged' => false, 'merge_commit_sha' => 'TESTMERGE', 'state' => 'open', 'base' => ['ref' => 'dev']])),
        ]);

        $this->handle();

        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r));
        $this->assertSame(self::cap(), $this->getPullCount());
    }

    private static function cap(): int
    {
        return KanbanPromoteReleasedHandler::MAX_CANDIDATES;
    }

    /**
     * $n Shipped, unpinned, PR-referenced cards — the candidate shape the scan collects.
     *
     * @return list<array<string, mixed>>
     */
    private function shippedCards(int $n): array
    {
        return array_map(
            fn (int $i) => ['id' => 1000 + $i, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['pr_number' => 200 + $i, 'pr_url' => 'https://github.com/owner/repo/pull/'.(200 + $i)]],
            range(1, $n),
        );
    }

    private function getPullCount(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'api.github.com') && str_contains($r->url(), '/pulls/'))->count();
    }

    public function test_transient_5xx_on_the_promote_move_throws_and_never_alerts(): void
    {
        $this->writeWritebackWithAlert(['promote_on_release' => true]);
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/search.json*' => Http::response(['data' => [
                ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [], 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']],
            ], 'links' => ['next' => null]]),
            'https://api.github.com/repos/owner/repo/pulls/100' => Http::response(PullRequestRepos::same(['merged' => true, 'merge_commit_sha' => 'SHA5', 'state' => 'closed', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/compare/SHA5...main' => Http::response(['status' => 'ahead']),
            '*/tasks/*.json' => Http::response('upstream error', 503),
        ]);

        try {
            $this->handle();
            $this->fail('a 5xx on the promote move must propagate for redelivery');
        } catch (RequestException) {
            // expected
        }
        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r));
    }

    /**
     * Two promotable candidates, in board order: card 5 (PR 100) and card 7 (PR 103), both merged
     * and on main.
     *
     * @return list<array<string, mixed>>
     */
    private function twoPromotableCards(): array
    {
        return [
            ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [], 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']],
            ['id' => 7, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [], 'payload' => ['pr_number' => 103, 'pr_url' => 'https://github.com/owner/repo/pull/103']],
        ];
    }

    // --- card#10849 / DL-440 § 3b: a rate limit stops the scan's calls, once, for the whole target ---

    public function test_a_github_rate_limit_on_the_first_candidate_pauses_github_only_and_nothing_can_still_move(): void
    {
        // Before card#10849 this 429 was a PERMANENT per-card refusal: alerted, skipped, and the
        // scan went on hammering GitHub for every later candidate. Now GitHub is called no
        // further THIS RUN once it refuses — but every candidate here needs GitHub BEFORE
        // kanban, so pausing GitHub alone still means no candidate reaches a move; the sibling
        // test below proves the "other source keeps running" half on a KANBAN-first refusal,
        // where GitHub genuinely has independent work left to do.
        $this->writeWritebackWithAlert(['promote_on_release' => true]);
        Log::spy();
        $this->fakeBoard($this->twoPromotableCards(), [
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            'https://api.github.com/repos/owner/repo/pulls/100' => Http::response(['message' => 'API rate limit exceeded'], 429, ['Retry-After' => '60']),
            'https://api.github.com/repos/owner/repo/pulls/103' => Http::response(PullRequestRepos::same(['merged' => true, 'merge_commit_sha' => 'SHA7', 'state' => 'closed', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/compare/SHA7...main' => Http::response(['status' => 'ahead']),
        ]);

        try {
            $this->handle();
            $this->fail('a GitHub rate limit must reach the owed-write queue');
        } catch (RequestException $e) {
            $this->assertSame(429, $e->response->status());
        }

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/pulls/103') || str_contains($r->url(), '/compare/'));
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r));
        // Named in the scan's own output, never silently dropped.
        Log::shouldHaveReceived('info')->withArgs(fn (string $m, array $ctx) => $m === 'kanban_promote_released: scan complete'
            && $ctx['rate_limited_sources'] === ['github'])->once();
    }

    /**
     * The "other source keeps running" half of the operator ruling, on its only exercisable
     * shape: kanban refuses candidate 1's MOVE, after GitHub already cleared it — so GitHub
     * has independent work left (deciding candidate 2's eligibility) that a kanban pause must
     * not stop. Candidate 2's GitHub calls succeed; its kanban move is never attempted.
     */
    public function test_a_kanban_rate_limit_on_a_promote_move_pauses_kanban_only_and_github_keeps_deciding_other_candidates(): void
    {
        // card#10849: swallowing this as `promote_movecard_4xx` stranded the card at Shipped for
        // good — this leg has no reconcile backstop.
        $this->writeWritebackWithAlert(['promote_on_release' => true]);
        Log::spy();
        $this->fakeBoard($this->twoPromotableCards(), [
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            'https://api.github.com/repos/owner/repo/pulls/103' => Http::response(PullRequestRepos::same(['merged' => true, 'merge_commit_sha' => 'SHA7', 'state' => 'closed', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/compare/SHA7...main' => Http::response(['status' => 'ahead']),
            '*/tasks/*.json' => fn (Request $r) => $r->method() === 'PATCH'
                ? Http::response(['message' => 'Too Many Attempts.'], 429, ['Retry-After' => '37'])
                : Http::response(['message' => 'no card read is expected on this leg'], 405),
        ]);

        try {
            $this->handle();
            $this->fail('a kanban rate limit must reach the owed-write queue');
        } catch (RequestException $e) {
            $this->assertSame(429, $e->response->status());
        }

        // ⭐ Source B: GitHub is STILL processed for candidate 2 after kanban (source A) 429'd
        // on candidate 1 — the operator's condition, proved directly rather than inferred.
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/pulls/103'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/compare/SHA7...main'));
        // But kanban is paused: exactly one PATCH (candidate 1's refused move), none for candidate 2.
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->method() === 'PATCH'), 'one refused move, and no move for the next candidate');
        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r));
        Log::shouldHaveReceived('info')->withArgs(fn (string $m, array $ctx) => $m === 'kanban_promote_released: scan complete'
            && $ctx['rate_limited_sources'] === ['kanban'])->once();
    }

    // --- card#7212: the success record names the board the write LANDED on ---

    public function test_a_promote_records_the_cards_own_board_beside_the_mapped_one(): void
    {
        // PRESENCE on a GROUP-B arm (card#7211): the candidate row came out of a board-scoped
        // search, so the row's own board is the only reading of where the write went. The
        // DL-298 gate at candidacy decides WHETHER the row may be written to; this record says
        // WHAT board it landed on — and only the record fires on the path the gate passes.
        $this->fakeBoard([['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']]]);
        Log::spy();

        $this->handle();

        $this->assertMoved(5, 53);
        Log::shouldHaveReceived('info')->withArgs(fn (string $m, array $ctx) => $m === 'kanban_promote_released: promoted Shipped→Released'
            && $ctx['card_board'] === 8 && $ctx['mapped_board'] === 8);
    }

    public function test_the_promote_record_reads_the_rows_own_board_and_is_not_a_second_copy_of_the_mapped_one(): void
    {
        // ⭐ THE DIVERGENCE CONTROL on this arm, and the value it pins is CARRIED: the row's
        // board is captured at scan time and travels to a promote two calls later.
        //
        // ⛔ A row on a genuinely different board cannot reach this record any more —
        // MappedBoardGuard refuses it at candidacy (DL-298, card#7211), which is why the
        // divergence is forced through the accepted INTERVAL (DL-292) instead, exactly as the
        // token-path arms do: `is_numeric` + `(int)` admits the numeric STRING '8' onto a
        // mapped board of 8, so a reading of the ROW gives '8' where an echo of the mapping
        // gives int 8. The gate does not make this record redundant — a gate emits evidence
        // only when it REFUSES, and this is what answers "did this ever happen?" on the path
        // the gate passes.
        //
        // ⛔ Seen to fail: before the fix this line carried no board at all, so `card_board`
        // was absent; a fix echoing the mapped board twice gives int 8 here, not '8'.
        $this->fakeBoard([['id' => 5, 'board_id' => '8', 'workflow_stage_id' => 52, 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']]]);
        Log::spy();

        $this->handle();

        $this->assertMoved(5, 53);
        Log::shouldHaveReceived('info')->withArgs(fn (string $m, array $ctx) => $m === 'kanban_promote_released: promoted Shipped→Released'
            && $ctx['card_board'] === '8' && $ctx['mapped_board'] === 8);
    }

    // --- card#8787: the two SILENT return-false arms become three named causes, and the two
    //     genuine negatives stay quiet. The CONTRAST is the finding, not either half.

    /** A Shipped candidate row, shaped so PinGuard's unrelated pin_row_unreadable cannot pollute the counts. */
    private function shippedRow(int $cardId, int $prNumber): array
    {
        return ['id' => $cardId, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => [], 'payload' => ['pr_number' => $prNumber, 'pr_url' => "https://github.com/owner/repo/pull/{$prNumber}"]];
    }

    private function assertPromoteAlert(string $reason, int $cardId): void
    {
        Http::assertSent(fn (Request $r) => $this->isAlertPush($r)
            && $r['type'] === 'writeback_move_failed'
            && $r['outcome'] === 'promote_on_release'
            && $r['reason'] === $reason
            && $r['card_id'] === $cardId);
    }

    /**
     * SIX candidates through ONE scan, differing only in what GitHub answered:
     *
     * | card | GitHub's answer                              | promoted | handler `reason`                    | client line |
     * |------|----------------------------------------------|----------|-------------------------------------|-------------|
     * | 5    | pull 200 with NO `merged` key                | no       | `promote_pr_merge_state_unreadable` | ✅ get-pull |
     * | 6    | pull 200, honest `merged: false`             | no       | ❌ quiet                            | ❌ quiet    |
     * | 7    | merged; compare 200 with NO `status` key     | no       | `promote_compare_status_unreadable` | ✅ compare  |
     * | 8    | merged; compare `diverged`                   | no       | ❌ quiet                            | ❌ quiet    |
     * | 9    | `merged: true` with NO `merge_commit_sha`    | no       | `promote_merged_without_merge_sha`  | ❌ quiet    |
     * | 10   | merged; compare `identical`                  | **YES**  | ❌ quiet                            | ❌ quiet    |
     *
     * ⭐ ROW 10 IS THE REGRESSION WITNESS. Without it the five above are all satisfied by a
     * change that stopped this leg promoting anything at all — which is the failure the card
     * is about, arrived at from the other side. Rows 6 and 8 are the second witness: they are
     * the ONLY thing separating "the leg now reports a degraded read" from "the leg now
     * reports every card it did not promote", and the second is worthless — most Shipped
     * candidates legitimately are not on `main` yet, so a line on them would bury the one that
     * matters. `reason` is asserted BY VALUE for the same reason: a test happy with any reason
     * would certify the very collapse it exists to detect.
     *
     * ⛔ NOTHING HERE ASSERTS A CHANGED PROMOTE. Every one of the five non-promotions was
     * already a non-promotion before this change; only the saying-so is new.
     */
    public function test_a_github_answer_that_cannot_be_read_is_told_apart_from_a_genuine_negative_by_reason(): void
    {
        $this->writeWritebackWithAlert(['promote_on_release' => true]);
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/search.json*' => Http::response(['data' => [
                $this->shippedRow(5, 100), $this->shippedRow(6, 101), $this->shippedRow(7, 102),
                $this->shippedRow(8, 103), $this->shippedRow(9, 104), $this->shippedRow(10, 105),
            ], 'links' => ['next' => null]]),
            // A 200 whose body carries no `merged` at all — indistinguishable from `merged: false`
            // before this change, and it carries a sha so nothing else could have caught it.
            'https://api.github.com/repos/owner/repo/pulls/100' => Http::response(PullRequestRepos::same(['state' => 'closed', 'merge_commit_sha' => 'SHA100', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/pulls/101' => Http::response(PullRequestRepos::same(['merged' => false, 'state' => 'open', 'merge_commit_sha' => 'TESTMERGE', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/pulls/102' => Http::response(PullRequestRepos::same(['merged' => true, 'state' => 'closed', 'merge_commit_sha' => 'SHA102', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/compare/SHA102...main' => Http::response(['ahead_by' => 0]),   // no `status`
            'https://api.github.com/repos/owner/repo/pulls/103' => Http::response(PullRequestRepos::same(['merged' => true, 'state' => 'closed', 'merge_commit_sha' => 'SHA103', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/compare/SHA103...main' => Http::response(['status' => 'diverged']),
            'https://api.github.com/repos/owner/repo/pulls/104' => Http::response(PullRequestRepos::same(['merged' => true, 'state' => 'closed', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/pulls/105' => Http::response(PullRequestRepos::same(['merged' => true, 'state' => 'closed', 'merge_commit_sha' => 'SHA105', 'base' => ['ref' => 'dev']])),
            'https://api.github.com/repos/owner/repo/compare/SHA105...main' => Http::response(['status' => 'identical']),
        ] + (new KanbanCardStub([10 => $this->shippedRow(10, 105)]))->stub());
        Log::spy();

        $this->handle();

        // ── The regression witness, first: promotion behaviour is byte-identical.
        $this->assertMoved(10, 53);
        foreach ([5, 6, 7, 8, 9] as $notPromoted) {
            $this->assertNotMoved($notPromoted);
        }

        // ── The DECISION layer names which card and which cause, and pushes on each.
        $this->assertPromoteAlert('promote_pr_merge_state_unreadable', 5);
        $this->assertPromoteAlert('promote_compare_status_unreadable', 7);
        $this->assertPromoteAlert('promote_merged_without_merge_sha', 9);
        foreach ([[5, 100, 'promote_pr_merge_state_unreadable'], [7, 102, 'promote_compare_status_unreadable'], [9, 104, 'promote_merged_without_merge_sha']] as [$card, $pr, $reason]) {
            Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c) => $m === 'kanban_promote_released: GitHub answered, but the answer does not say whether this card is released — skipping card (see `reason`)'
                && $c['card_id'] === $card && $c['repo'] === 'owner/repo' && $c['pr'] === $pr && $c['reason'] === $reason)->once();
        }

        // ── The CAUSE layer names the read, once per unreadable body and only there — card 9's
        //    body was perfectly readable, it just carried no sha, so the client stays out of it.
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c) => str_contains($m, 'the pull read for owner/repo#100')
            && str_contains($m, 'carries no readable `merged` flag') && $c['read'] === 'get-pull')->once();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c) => str_contains($m, 'the compare read for owner/repo SHA102...main')
            && str_contains($m, 'carries no readable `status`') && $c['read'] === 'compare')->once();

        // ── THE CONTRAST. Exactly five warnings left the scan — the three decisions and the two
        //    causes named above — so cards 6, 8 and 10 emitted NOTHING at either layer. This is
        //    the assertion that makes the five above mean "a degraded read is loud" rather than
        //    "everything is loud", and no push named a card that had a real answer.
        Log::shouldHaveReceived('warning')->times(5);
        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r) && in_array($r['card_id'], [6, 8, 10], true));
    }

    public function test_the_promote_is_stage_only_and_the_released_card_keeps_its_assignee_and_owner_tag(): void
    {
        // card#10869: a released card is finished, and a finished card KEEPS its assignee
        // (card#10868 Q2). The promote writes the stage and nothing else — no fresh read, no tag
        // write, no key naming the assignee.
        $scanned = ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'assigned_user_id' => 7, 'tags' => ['triaged', 'owner:kanban/kanban'], 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']];
        $cards = new KanbanCardStub([5 => $scanned]);
        $this->fakeBoard([$scanned], $cards->stub());

        $this->handle();

        $this->assertSame([['workflow_stage_id' => 53]], $cards->patchesTo(5));
        $this->assertSame(['triaged', 'owner:kanban/kanban'], $cards->cards[5]['tags']);
        $this->assertSame(7, $cards->cards[5]['assigned_user_id']);
    }

    /**
     * card#10068 — the PARENT-CARD refusal at the writer that ACTUALLY FIRES on this
     * install's releases. `ProgramCardGuard` shipped consulted by the GitHub-PR event path
     * alone, and this scan is the leg that moved every card of the release that prompted the
     * measurement; a predicate enforced at one writer of a terminal stage is not enforced.
     *
     * ⚠ MIXED SET, ONE MEASUREMENT — the shape
     * `Tests\Feature\Console\ReconcileCommandTest` uses on the board guard, for the same
     * reason. Both cards are Shipped, both cite the SAME merged-and-on-main PR, both are
     * unpinned and on the mapped board: the ONLY thing separating them is the `program` tag.
     * A test asserting only the refusal could not tell "refuses parents" from "promotes
     * nothing any more", which is the arm that matters most here — a guard that refuses
     * everything passes a one-armed test.
     */
    public function test_a_program_parent_is_refused_at_the_candidate_scan_while_an_ordinary_card_still_promotes(): void
    {
        $this->writeWritebackWithAlert(['promote_on_release' => true]);
        $this->fakeBoard([
            ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => ['triaged'], 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']],
            ['id' => 6, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => ['triaged', 'program'], 'payload' => ['pr_number' => 100, 'pr_url' => 'https://github.com/owner/repo/pull/100']],
        ], [self::ALERT_URL.'*' => Http::response(['ok' => true])]);

        $this->handle();

        $this->assertMoved(5, 53);   // PRESENCE WITNESS — an ordinary card still promotes
        $this->assertNotMoved(6);
        $this->assertPromoteAlert('program_parent_card', 6);
        // ⭐ REFUSED AT THE SCAN, NOT AT THE MOVE, and this is what measures it: the two cards
        // cite ONE pull request, so a refusal taken after the GitHub reads would leave TWO
        // `/pulls/100` reads on the wire. The row is already in hand at the scan, so the
        // refusal costs no request — and the parent's PR is never dereferenced at all.
        $this->assertSame(
            1,
            collect(Http::recorded())->filter(fn (array $pair) => str_contains($pair[0]->url(), '/pulls/100'))->count(),
            'the parent card reached the GitHub read — the refusal is not at the candidate scan',
        );
    }
}
