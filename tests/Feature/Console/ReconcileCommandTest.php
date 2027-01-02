<?php

namespace Tests\Feature\Console;

use App\Bridge\Writeback\GitHubTokenResolver;
use App\Bridge\Writeback\KanbanClient;
use App\Bridge\Writeback\PullRequestOrigin;
use App\Bridge\Writeback\RevertSource;
use App\Models\WritebackBoardDivergence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssertsNoLiveControlByte;
use Tests\Support\CoordCredentialStoreFixture;
use Tests\Support\KanbanCardStub;
use Tests\Support\KanbanSearchSim;
use Tests\Support\PullRequestRepos;
use Tests\TestCase;

/**
 * bridge:reconcile — board-vs-GitHub drift reconciler (DL-183). Fakes BOTH APIs
 * (kanban board read + move; GitHub PR state) to exercise the report-only default,
 * --fix, and the guards: backward, pinned, dl-only, truncated read, per-card 404,
 * --max-moves cap, --repo filter, and the belongs-to-mapped-board row re-check
 * (DL-301, its own section below). ⚑ That list is a coverage claim about THIS file,
 * not a restatement of the command's safety posture — `docs/writeback.md`
 * § Reconciliation owns that, and it has been out of step with a fourth copy once
 * already, so add a guard here without checking there at your peril.
 */
class ReconcileCommandTest extends TestCase
{
    use AssertsNoLiveControlByte;
    use RefreshDatabase;

    private string $dir;

    private string|false $origGhToken;

    /** Stage-order positions (workflow_stage_id => position) for board 8. */
    private const ORDER = [46 => 1.0, 49 => 3.0, 50 => 4.0, 52 => 5.0, 53 => 6.0];

    private const ALERT_URL = 'http://127.0.0.1:9938/';

    /** A board this install is NOT mapped to — another tenant's, on the shared instance. */
    private const FOREIGN_BOARD = 12;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/reconcile-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::ensureDirectoryExists($this->dir.'/github');
        config([
            'bridge.config_dir' => $this->dir,
            'bridge.secret_dir' => $this->dir,
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
            'bridge.writeback.correlation' => 'ref',
        ]);
        $this->writeToken($this->dir.'/kanban/writeback-token');
        $this->writeToken($this->dir.'/github/token');
        // Hermetic: the host/CI may export GH_TOKEN (~/.bashrc), which is now a
        // reconcile token source (DL-184). Clear it so the file-token path is
        // exercised deterministically and the "no token" case really has none.
        $this->origGhToken = getenv('GH_TOKEN');
        putenv('GH_TOKEN');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        if ($this->origGhToken === false) {
            putenv('GH_TOKEN');
        } else {
            putenv('GH_TOKEN='.$this->origGhToken);
        }
        parent::tearDown();
    }

    private function writeToken(string $path): void
    {
        File::put($path, 'tok');
        chmod($path, 0o600);
    }

    /**
     * @param  array<string, mixed>  $mappings  repo mappings keyed by repo (defaults to one owner/repo → board 8)
     * @param  array<string, mixed>  $top  extra TOP-LEVEL keys (e.g. `alert_channel`)
     */
    private function writeWriteback(array $mappings = [], array $top = []): void
    {
        $default = ['owner/repo' => [
            'board_id' => 8,
            'stages' => ['opened' => 50, 'merged' => 52, 'merged_to_main' => 53, 'closed_unmerged' => 49],
        ]];
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => $mappings === [] ? $default : $mappings,
        ] + $top));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $over
     * @return array<string, mixed>
     */
    private function card(int $id, int $stage, array $payload, array $over = []): array
    {
        return array_merge(['id' => $id, 'board_id' => 8, 'workflow_stage_id' => $stage, 'payload' => $payload], $over);
    }

    /**
     * @param  list<array<string, mixed>>  $cards  board-8 cards
     * @param  array<int, array<string, mixed>>  $pulls  pr_number => github pr response (or ['__status'=>404])
     * @param  array<int, float>|null  $order  stage order for board 8 (defaults to ORDER)
     * @param  KanbanCardStub|null  $cardEndpoint  `/tasks/{id}.json`; defaults to one serving $cards as the board read returned them
     */
    private function fake(array $cards, array $pulls, ?array $order = null, ?KanbanCardStub $cardEndpoint = null): void
    {
        $order ??= self::ORDER;
        $cardEndpoint ??= new KanbanCardStub(array_column(array_filter($cards, static fn (array $c): bool => is_int($c['id'] ?? null)), null, 'id'));
        $stages = [];
        foreach ($order as $id => $pos) {
            $stages[] = ['id' => $id, 'position' => $pos];
        }

        Http::fake([
            self::ALERT_URL.'*' => Http::response('', 204),
            '*tasks/search.json*' => Http::response(['data' => $cards, 'links' => ['next' => null]]),
            '*preload.json' => Http::response(['data' => ['workflows' => [['stages' => $stages]]]]),
            'https://api.github.com/*' => function (Request $request) use ($pulls) {
                if (preg_match('#/pulls/(\d+)#', $request->url(), $m) === 1) {
                    $pr = $pulls[(int) $m[1]] ?? null;
                    if ($pr === null || ($pr['__status'] ?? null) === 404) {
                        return Http::response(['message' => 'Not Found'], 404);
                    }

                    return Http::response(array_key_exists('repo', $pr['head'] ?? []) ? $pr : PullRequestRepos::same($pr));
                }

                // Startup repo auth/scope probe (GET /repos/{owner}/{repo}) → OK.
                return Http::response(['full_name' => 'owner/repo'], 200);
            },
        ] + $cardEndpoint->stub());
    }

    private function prUrl(int $n): string
    {
        return "https://github.com/owner/repo/pull/{$n}";
    }

    /** @return array<string, mixed> */
    private function openPr(): array
    {
        return ['state' => 'open', 'merged' => false, 'base' => ['ref' => 'dev'], 'html_url' => 'x'];
    }

    /**
     * A merged PR whose TITLE CLOSES the card it is fixtured against (card#7348 / DL-305).
     *
     * The closing form is a REQUIRED part of the fixture, not decoration: since DL-305 the
     * reconciler derives no expected stage from a merged PR that merely mentions a card,
     * so a title-less merged PR here would make every drift test below assert its subject
     * against a card that is skipped for an unrelated reason. `$closes` names the card so a
     * multi-card fixture gives each PR its own closing form — a title closing card 5 must
     * not authorize card 6.
     *
     * @return array<string, mixed>
     */
    private function mergedToDevPr(int $closes = 5): array
    {
        return ['state' => 'closed', 'merged' => true, 'base' => ['ref' => 'dev'], 'html_url' => 'x', 'title' => "work, Closes card#{$closes}"];
    }

    public function test_in_sync_card_is_noop(): void
    {
        $this->writeWriteback();
        // card in the `opened` stage (50); PR open → expected 50 → in sync.
        $this->fake([$this->card(5, 50, ['pr_url' => $this->prUrl(5)])], [5 => $this->openPr()]);

        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->expectsOutputToContain('1 in sync')
            ->assertExitCode(0);

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_forward_drift_reports_and_fix_moves(): void
    {
        $this->writeWriteback();
        // card at `opened` (50, pos 4); PR merged to dev → expected `merged` (52, pos 5) — forward.
        $this->fake([$this->card(5, 50, ['pr_url' => $this->prUrl(5)])], [5 => $this->mergedToDevPr()]);

        // report-only: reports drift, does NOT move.
        // ⚑ The BOARD COLUMN is asserted, not just the DRIFT keyword (DL-301 review): the
        // report names the board this run reconciled the card under, and a bare 'DRIFT' match
        // certified whatever that column happened to hold — including the value it holds when
        // nothing computes it. `expectsOutputToContain` matches once per chain, so this is the
        // existing matcher made specific rather than a second one beside it.
        $this->artisan('bridge:reconcile')
            ->expectsOutputToContain('DRIFT     card 5 board 8: stage 50 → 52 (merged)')
            ->assertExitCode(0);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');

        // --fix: applies the move.
        $this->artisan('bridge:reconcile', ['--fix' => true])->assertExitCode(0);
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && str_contains($r->url(), '/tasks/5.json')
            && $r->data() === ['workflow_stage_id' => 52]);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public static function forkPullRequests(): array
    {
        $origins = ['a fork' => 'fork', 'a deleted fork' => 'deletedFork'];
        $states = [
            'open' => ['state' => 'open', 'merged' => false, 'base' => ['ref' => 'dev']],
            'merged to dev' => ['state' => 'closed', 'merged' => true, 'base' => ['ref' => 'dev']],
            'merged to main' => ['state' => 'closed', 'merged' => true, 'base' => ['ref' => 'main']],
            'closed without merging' => ['state' => 'closed', 'merged' => false, 'base' => ['ref' => 'dev']],
        ];
        $rows = [];
        foreach ($origins as $origin => $build) {
            foreach ($states as $state => $pull) {
                $rows["{$origin}, {$state}"] = [$build, $pull + ['html_url' => 'x', 'title' => 'work, Closes card#5', 'head' => ['ref' => 'card-5-work']]];
            }
        }

        return $rows;
    }

    /** @param  array<string, mixed>  $pull */
    #[DataProvider('forkPullRequests')]
    public function test_a_pull_request_from_a_fork_moves_no_card_and_is_named_as_skipped(string $build, array $pull): void
    {
        $this->writeWriteback();
        // Stage 46 is left of every mapped stage, so each move this pull request could cause is forward.
        $this->fake([
            $this->card(5, 46, ['pr_url' => $this->prUrl(5)]),
            $this->card(6, 50, ['pr_url' => $this->prUrl(6)]),
        ], [5 => PullRequestRepos::$build($pull), 6 => $this->mergedToDevPr(6)]);

        $this->assertSame(0, Artisan::call('bridge:reconcile', ['--fix' => true]));
        $output = Artisan::output();

        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET' && str_contains($r->url(), '/tasks/5'));
        $this->assertStringContainsString('card 5 (owner/repo#5): '.PullRequestOrigin::IGNORED.' — skipped', $output);
        $this->assertStringContainsString('1 skipped, 0 terminal.', $output);
        // The same run still moves the card of a pull request from this repository.
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_contains($r->url(), '/tasks/6.json'));
    }

    /** @return array<string, array{0: array<int, array<string, mixed>>, 1: string}> */
    public static function foreignReverts(): array
    {
        $ours = PullRequestRepos::same(['merged' => true, 'head' => ['ref' => 'revert-12-card-5-x']]);
        $fork = PullRequestRepos::fork(['merged' => true, 'head' => ['ref' => 'card-5-x']]);
        $refused = '(owner/repo#14): '.RevertSource::Fork->refusal().' — skipped';

        return [
            'a revert of a fork' => [[14 => self::revertOf(12), 12 => $fork], $refused],
            'a revert of a revert of a fork' => [[14 => self::revertOf(13), 13 => $ours, 12 => $fork], $refused],
            'a revert of a pull request that is not there' => [[14 => self::revertOf(12)], '(owner/repo#14), a revert of #12: GitHub 404 — skipped'],
        ];
    }

    /** @param  array<int, array<string, mixed>>  $pulls */
    #[DataProvider('foreignReverts')]
    public function test_a_revert_of_a_fork_or_of_an_unread_pull_request_moves_no_card(array $pulls, string $line): void
    {
        $this->writeWriteback();
        $this->fake([$this->card(5, 46, ['pr_url' => $this->prUrl(14)])], $pulls);

        $this->assertSame(0, Artisan::call('bridge:reconcile', ['--fix' => true]));

        $this->assertStringContainsString("card 5 {$line}", Artisan::output());
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET' && str_contains($r->url(), '/tasks/5'));
    }

    public function test_a_revert_of_our_own_pull_request_still_moves_its_card(): void
    {
        $this->writeWriteback();
        $this->fake([$this->card(5, 46, ['pr_url' => $this->prUrl(14)])], [
            14 => self::revertOf(12),
            12 => ['merged' => true, 'head' => ['ref' => 'card-5-x']],
        ]);

        $this->artisan('bridge:reconcile', ['--fix' => true])->assertExitCode(0);

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_contains($r->url(), '/tasks/5.json') && $r->data() === ['workflow_stage_id' => 50]);
    }

    /** @return array<string, mixed> An open revert made with GitHub's button. */
    private static function revertOf(int $number): array
    {
        return ['state' => 'open', 'merged' => false, 'base' => ['ref' => 'dev'], 'html_url' => 'x', 'title' => 'Revert "work (card#5)"', 'head' => ['ref' => "revert-{$number}-card-5-x"]];
    }

    public function test_backward_drift_is_reported_but_never_moved(): void
    {
        $this->writeWriteback();
        // card in a column between `opened` (50) and `merged` (52); PR open → expected 50 — backward.
        $this->fake([$this->card(5, 51, ['pr_url' => $this->prUrl(5)])], [5 => $this->openPr()], self::ORDER + [51 => 4.5]);

        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->expectsOutputToContain('SKIP-DRIFT card 5 board 8: stage 51 ↛ 50 (opened; backward')
            ->assertExitCode(0);

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    /**
     * Finished columns: Shipped to dev (52), and Done / Won't Do columns to its right.
     *
     * @return array<string, array{0: int, 1: string}>
     */
    public static function finishedCards(): array
    {
        return [
            'shipped, PR open (backward drift if read)' => [52, 'open'],
            'shipped, PR merged to dev' => [52, 'dev'],
            'shipped, PR merged to main' => [52, 'main'],
            'released, PR open' => [53, 'open'],
            'done, PR merged to dev' => [113, 'dev'],
            'wont do, PR open' => [78, 'open'],
        ];
    }

    #[DataProvider('finishedCards')]
    public function test_a_card_in_a_finished_column_is_left_alone_without_reading_its_pull_request(int $stage, string $pr): void
    {
        $this->writeWriteback();
        $pull = match ($pr) {
            'open' => $this->openPr(),
            'dev' => $this->mergedToDevPr(),
            'main' => ['base' => ['ref' => 'main']] + $this->mergedToDevPr(),
        };
        $this->fake([
            $this->card(5, $stage, ['pr_url' => $this->prUrl(5)]),
            $this->card(6, 50, ['pr_url' => $this->prUrl(6)]),
        ], [5 => $pull, 6 => $this->mergedToDevPr(6)], self::ORDER + [113 => 7.0, 78 => 8.0]);

        $this->assertSame(0, Artisan::call('bridge:reconcile', ['--fix' => true]));
        $output = Artisan::output();

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/pulls/5'));
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && str_contains($r->url(), '/tasks/5.json'));
        $this->assertStringContainsString('Left alone: 1 card in a finished column (at or past Shipped) — pull request not read from GitHub.', $output);
        $this->assertStringContainsString('0 skipped, 1 terminal.', $output);

        // The card that is not finished is still read and moved, off one board-structure read.
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/pulls/6'));
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && str_contains($r->url(), '/tasks/6.json')
            && $r->data() === ['workflow_stage_id' => 52]);
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), 'preload.json')));
    }

    public function test_a_card_in_a_done_column_left_of_shipped_is_still_read_and_moved_forward(): void
    {
        // The event path moves this card to Shipped on the merge, and the release promotion scans
        // Shipped only, so skipping the column would lose a move this command exists to recover.
        $this->writeWriteback();
        Http::fake(['*preload.json' => Http::response(['data' => ['workflows' => [['stages' => [
            ['id' => 50, 'position' => 4.0],
            ['id' => 113, 'position' => 4.5, 'is_terminal' => true, 'lane_type' => 'done'],
            ['id' => 52, 'position' => 5.0],
            ['id' => 53, 'position' => 6.0],
        ]]]]])]);
        $this->fake([$this->card(5, 113, ['pr_url' => $this->prUrl(5)])], [5 => $this->mergedToDevPr()]);

        $this->artisan('bridge:reconcile', ['--fix' => true])->assertExitCode(0);

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && str_contains($r->url(), '/tasks/5.json')
            && $r->data() === ['workflow_stage_id' => 52]);
    }

    public function test_finished_is_judged_by_the_cards_own_mapping_on_a_shared_board(): void
    {
        // Column 51 is Shipped for owner/other and an ordinary column for owner/repo.
        $this->writeWriteback([
            'owner/repo' => ['board_id' => 8, 'stages' => ['opened' => 50, 'merged' => 52, 'merged_to_main' => 53]],
            'owner/other' => ['board_id' => 8, 'stages' => ['opened' => 50, 'merged' => 51, 'merged_to_main' => 53]],
        ]);
        $this->fake([
            $this->card(5, 51, ['pr_url' => $this->prUrl(5)]),
            $this->card(6, 51, ['pr_url' => 'https://github.com/owner/other/pull/6']),
        ], [5 => $this->mergedToDevPr(), 6 => $this->openPr()], self::ORDER + [51 => 4.5]);

        $this->artisan('bridge:reconcile', ['--fix' => true])->assertExitCode(0);

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && str_contains($r->url(), '/tasks/5.json')
            && $r->data() === ['workflow_stage_id' => 52]);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/pulls/6'));
    }

    public function test_with_the_board_order_unread_only_the_released_column_is_left_alone(): void
    {
        $this->writeWriteback();
        $this->fake([
            $this->card(5, 52, ['pr_url' => $this->prUrl(5)]),
            $this->card(6, 53, ['pr_url' => $this->prUrl(6)]),
        ], [5 => $this->openPr(), 6 => $this->openPr()], []);

        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->expectsOutputToContain('SKIP-DRIFT card 5 board 8: stage 52 ↛ 50 (opened; unorderable')
            ->expectsOutputToContain('Left alone: 1 card in a finished column')
            ->assertExitCode(1);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/pulls/5'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/pulls/6'));
    }

    public function test_pinned_card_is_skipped_without_a_github_call(): void
    {
        $this->writeWriteback();
        // pinned card that would otherwise drift forward.
        $this->fake([$this->card(5, 50, ['pr_url' => $this->prUrl(5)], ['block_reason' => 'parked'])], [5 => $this->mergedToDevPr()]);

        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->expectsOutputToContain('pinned')
            ->assertExitCode(0);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/pulls/'));
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    /**
     * card#10068 — the PARENT-CARD refusal on the leg v0.88.0's own changelog named as able
     * to *"still perform the move the event path refuses"*. `bridge:reconcile --fix` runs on a
     * schedule and re-derives the same proposition the event path does, so without this the
     * guard's refusal is undone on the next pass, an hour later, with a CLI's name on it.
     *
     * ⚠ MIXED SET, ONE MEASUREMENT (the board-guard leg's shape, below): both cards drift
     * forward 50 → 52 from the same PR state, and the ONLY thing separating them is the
     * `program` tag. The ordinary card is the arm that catches a guard refusing everything.
     *
     * ⛔ THE ABSENCE IS ASSERTED OVER THE BUFFERED OUTPUT, not through a second
     * `PendingCommand` matcher: two matchers both hang on `doWrite` and Mockery gives the call
     * to the first, so the second goes vacuous (`WritebackIdentityOfferTest` owns that note).
     */
    public function test_fix_moves_an_ordinary_card_and_refuses_the_forward_move_of_a_program_parent(): void
    {
        $this->writeWriteback([], ['alert_channel' => ['url' => self::ALERT_URL]]);
        $this->fake([
            $this->card(5, 50, ['pr_url' => $this->prUrl(5)]),
            $this->card(6, 50, ['pr_url' => $this->prUrl(6)], ['tags' => ['triaged', 'program']]),
        ], [5 => $this->mergedToDevPr(), 6 => $this->mergedToDevPr(6)]);

        $this->assertSame(0, Artisan::call('bridge:reconcile', ['--fix' => true]));
        $output = Artisan::output();

        // PRESENCE WITNESS — the ordinary card's forward move is still applied.
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && str_contains($r->url(), '/tasks/5.json')
            && $r->data() === ['workflow_stage_id' => 52]);
        // CONTROL — the parent is not written to at all.
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && str_contains($r->url(), '/tasks/6.json'));
        // ⭐ REFUSED IN THE PLAN, NOT AT THE WRITE: the parent never becomes a planned move, so
        // it is absent from the DRIFT report a report-only run prints and cannot be counted
        // against `--max-moves`. A refusal taken in `finish()` would leave this line standing.
        $this->assertStringContainsString('MOVED     card 5 → stage 52', $output);
        $this->assertStringNotContainsString('DRIFT     card 6', $output);
        $this->assertStringContainsString('card 6 (owner/repo): REFUSED — the card carries the `program` tag', $output);
        // The refusal reaches the operator LIVE through the same primitive, reason code and
        // dedup tuple the event path's parent-card refusal uses — kept apart by its `outcome`.
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && str_starts_with($r->url(), self::ALERT_URL)
            && $r['type'] === 'writeback_move_failed'
            && $r['reason'] === 'program_parent_card'
            && $r['outcome'] === 'reconcile'
            && $r['card_id'] === 6);
    }

    public function test_dl_only_card_is_skipped_with_info(): void
    {
        $this->writeWriteback();
        $this->fake([$this->card(5, 50, ['dl_number' => 'DL-42'])], []);

        $this->artisan('bridge:reconcile')
            ->expectsOutputToContain('out of v1 scope')
            ->assertExitCode(0);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/pulls/'));
    }

    /**
     * card#9850: a bare `pr_number` on a SHARED board names no repo, so the card is skipped —
     * and the skip line's remedy must be one that works. The fixture carries the `.../pull/0`
     * placeholder on purpose: it IS repo-qualified, names no pull request, and so falls
     * through to the bare number (`TrackedCardRef::fromPayload()`). A remedy reading
     * "a repo-qualified pr_url" is satisfied by exactly the value on this card. Since DL-429
     * the same line is printed on a 1:1 board too (the org-move test below).
     *
     * `docs/writeback.md` quotes this line verbatim with the numbers elided (`…`), and nothing
     * else holds the quote to the code, so the same literal is asserted against both.
     */
    public function test_a_bare_pr_number_on_a_shared_board_is_skipped_with_a_remedy_naming_a_real_pr(): void
    {
        $remedy = "names no repo (needs a pr_url naming the card's actual PR); skipped";
        $stages = ['opened' => 50, 'merged' => 52, 'merged_to_main' => 53, 'closed_unmerged' => 49];
        $this->writeWriteback([
            'owner/repo' => ['board_id' => 8, 'stages' => $stages],
            'owner/other' => ['board_id' => 8, 'stages' => $stages],
        ]);
        $this->fake([$this->card(5, 50, ['pr_number' => 5, 'pr_url' => $this->prUrl(0)])], [5 => $this->mergedToDevPr()]);

        $this->artisan('bridge:reconcile')
            ->expectsOutputToContain("card 5: bare pr_number 5 {$remedy}")
            ->assertExitCode(0);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/pulls/'));

        $this->assertStringContainsString(
            "bare pr_number … {$remedy}",
            File::get(base_path('docs/writeback.md')),
            'bridge:reconcile\'s shared-board skip line changed: update its verbatim quote in docs/writeback.md § Optional: a repo whose PRs cite cards on SEVERAL boards.',
        );
    }

    /**
     * DL-429 — the org-move collision, on a 1:1 board. `owner/repo` is the board's only
     * mapping and a new repo whose PR numbers restarted: its #5 is not the #5 an old card was
     * stamped with. A bare `pr_number` names no repo, so reading it against the mapping's repo
     * attributes an old card to an unrelated new pull request — and `--fix` then moves it.
     * The card whose pr_url names another repo was already skipped; the bare one was not.
     * (Attribute a bare pr_number to the board's sole mapping again ⇒ `/pulls/5` is read ⇒ RED.)
     */
    public function test_a_bare_pr_number_on_a_one_to_one_board_is_skipped_and_never_read_against_the_mapped_repo(): void
    {
        $this->writeWriteback();
        $this->fake([
            $this->card(5, 50, ['pr_number' => 5]),
            $this->card(6, 50, ['pr_number' => 5, 'pr_url' => 'https://github.com/oldorg/repo/pull/5']),
        ], [5 => $this->mergedToDevPr()]);

        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->expectsOutputToContain("card 5: bare pr_number 5 names no repo (needs a pr_url naming the card's actual PR); skipped")
            ->expectsOutputToContain('card 6: pr_url repo oldorg/repo is not in scope for this board')
            ->assertExitCode(0);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/pulls/'));
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    /**
     * DL-309, on the real surface: a `pr_number` that names no single integer must not
     * reach GitHub at all. Before the fix the float `1.5` truncated to PR 1 — a real,
     * unrelated pull request — and this card drifted forward on its state, while the
     * kanban server derives NO `github_pr` ref from the same stored value (its DL-251).
     */
    public function test_a_non_integer_pr_number_is_not_a_tracked_card_and_reaches_no_pull_request(): void
    {
        $this->writeWriteback();
        // PR 1 is fixtured merged-and-closing card 5: if the value truncates, the card
        // moves 50 → 52. The assertions below are what "it named no PR" looks like.
        $this->fake([$this->card(5, 50, ['pr_number' => 1.5])], [1 => $this->mergedToDevPr()]);

        // The COUNTS are asserted, not just the absence of traffic: pre-fix this run
        // reported `1 forward drift (1 moved)`, so a matcher on the summary reds on its
        // own rather than leaning entirely on the two request assertions below.
        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->expectsOutputToContain('Summary: 0 forward drift (0 moved), 0 backward/unorderable, 0 in sync, 0 skipped, 0 terminal.')
            ->assertExitCode(0);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/pulls/'));
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_truncated_board_read_aborts_that_board(): void
    {
        $this->writeWriteback();
        // A board one card past the ceiling → the page walk hits it → readBoardCards reports
        // truncated=true → the board is aborted.
        Http::fake([
            '*tasks/search.json*' => (new KanbanSearchSim(range(1, KanbanClient::MAX_PAGES * KanbanClient::SEARCH_LIMIT + 1)))->responder(),
            'https://api.github.com/*' => Http::response([], 200),
        ]);

        $this->artisan('bridge:reconcile')
            ->expectsOutputToContain('ABORTING this board')
            ->assertExitCode(1);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/pulls/'));
    }

    public function test_github_404_warns_and_continues(): void
    {
        $this->writeWriteback();
        // card 5 → 404 (deleted PR); card 6 → in sync. The run must not abort.
        $this->fake([
            $this->card(5, 50, ['pr_url' => $this->prUrl(5)]),
            $this->card(6, 50, ['pr_url' => $this->prUrl(6)]),
        ], [5 => ['__status' => 404], 6 => $this->openPr()]);

        $this->artisan('bridge:reconcile')
            ->expectsOutputToContain('GitHub 404')
            ->expectsOutputToContain('1 in sync')
            ->assertExitCode(0);
    }

    public function test_max_moves_cap_aborts_before_applying_any(): void
    {
        $this->writeWriteback();
        // two forward-drift cards, cap = 1 → abort before any PATCH.
        $this->fake([
            $this->card(5, 50, ['pr_url' => $this->prUrl(5)]),
            $this->card(6, 50, ['pr_url' => $this->prUrl(6)]),
        ], [5 => $this->mergedToDevPr(), 6 => $this->mergedToDevPr(6)]);

        $this->artisan('bridge:reconcile', ['--fix' => true, '--max-moves' => 1])
            ->expectsOutputToContain('ABORTING before applying')
            ->assertExitCode(1);

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_repo_filter_limits_to_one_mapping(): void
    {
        $this->writeWriteback([
            'owner/repo' => ['board_id' => 8, 'stages' => ['opened' => 50, 'merged' => 52, 'merged_to_main' => 53, 'closed_unmerged' => 49]],
            'owner/other' => ['board_id' => 9, 'stages' => ['opened' => 50, 'merged' => 52, 'merged_to_main' => 53, 'closed_unmerged' => 49]],
        ]);
        $this->fake([$this->card(5, 50, ['pr_url' => $this->prUrl(5)])], [5 => $this->openPr()]);

        $this->artisan('bridge:reconcile', ['--repo' => 'owner/repo'])->assertExitCode(0);

        // ⛔ DECODE, AND PAIR IT. Two independent defects, both of which left "limits to ONE
        // mapping" unguarded (card#7471):
        //  1. the board scope travels as the QUERY TERM `q=board_id=<b>`, which the client
        //     percent-encodes to `q=board_id%3D9` — so `str_contains($r->url(), 'board_id=9')`
        //     was false for a request that DID read board 9, and the absence leg could not
        //     fail. Every other board-scope assertion in this suite already decodes
        //     ({@see \Tests\Feature\Writeback\KanbanClientTest}); this one did not.
        //  2. an absence alone certifies whatever replaces the filter — including a `--repo`
        //     that matches nothing and reads no board at all. The presence leg is what makes
        //     the silence about board 9 mean "filtered", not "nothing ran".
        Http::assertSent(fn (Request $r) => str_contains(urldecode($r->url()), 'board_id=8'));
        Http::assertNotSent(fn (Request $r) => str_contains(urldecode($r->url()), 'board_id=9'));
    }

    public function test_repo_filter_matches_a_differently_cased_spelling(): void
    {
        // DL-293: `--repo` names the same repo the writeback does, so it matches the way
        // the writeback matches — case-insensitively. The operator types the spelling
        // every GitHub URL accepts; the mapping may be keyed the other way.
        $this->writeWriteback([
            'Owner/Repo' => ['board_id' => 8, 'stages' => ['opened' => 50, 'merged' => 52, 'merged_to_main' => 53, 'closed_unmerged' => 49]],
            'owner/other' => ['board_id' => 9, 'stages' => ['opened' => 50, 'merged' => 52, 'merged_to_main' => 53, 'closed_unmerged' => 49]],
        ]);
        $this->fake([$this->card(5, 50, ['pr_url' => $this->prUrl(5)])], [5 => $this->openPr()]);

        $this->artisan('bridge:reconcile', ['--repo' => 'owner/repo'])
            ->doesntExpectOutputToContain('is not a writeback.json mapping')
            ->assertExitCode(0);

        // The MATCH is a measurement, not the absence of a complaint: board 8 was really read
        // under the differently-cased key. And the board-9 leg decodes, for the reason the
        // sibling above states — `board_id=9` never appears in the raw url (card#7471).
        Http::assertSent(fn (Request $r) => str_contains(urldecode($r->url()), 'board_id=8'));
        Http::assertNotSent(fn (Request $r) => str_contains(urldecode($r->url()), 'board_id=9'));
    }

    public function test_unknown_repo_filter_fails(): void
    {
        $this->writeWriteback();
        $this->fake([], []);

        $this->artisan('bridge:reconcile', ['--repo' => 'nope/nope'])
            ->expectsOutputToContain('is not a writeback.json mapping')
            ->assertExitCode(1);
    }

    public function test_missing_github_token_fails_clearly(): void
    {
        $this->writeWriteback();
        File::delete($this->dir.'/github/token');
        $this->fake([], []);

        $this->artisan('bridge:reconcile')
            ->expectsOutputToContain('no github token')
            ->assertExitCode(1);
    }

    public function test_a_refused_write_token_path_points_only_at_that_entry(): void
    {
        // The single file (setUp) and GH_TOKEN would each serve the repo; neither stands in for
        // a repo that declares its own token, so the remedy must not offer them.
        $this->writeWriteback(['owner/repo' => [
            'board_id' => 8,
            'stages' => ['opened' => 50, 'merged' => 52, 'merged_to_main' => 53, 'closed_unmerged' => 49],
            'write_token_path' => 'relative/write-token',
        ]]);
        putenv('GH_TOKEN=ghp_env');
        $this->fake([], []);

        $this->artisan('bridge:reconcile')
            ->expectsOutputToContain('mapping for owner/repo write_token_path must be an absolute path')
            ->expectsOutputToContain("its cards will be SKIPPED. Set owner/repo's write_token_path in writeback.json to the absolute path of a token file holding a token that can read its pull requests (chmod 600, owned by the config dir's owner), or remove it. ".GitHubTokenResolver::givenTokenNote('owner/repo', 'Pull requests READ').'.')
            ->doesntExpectOutputToContain('read-only token')
            ->doesntExpectOutputToContain('[git-credential-map]')
            ->doesntExpectOutputToContain('relative/write-token')
            ->assertExitCode(1);
    }

    public function test_gh_token_env_is_used_when_file_absent(): void
    {
        // DL-184: no file token, but GH_TOKEN exported → reconcile proceeds past
        // the token check instead of failing "no github token".
        $this->writeWriteback();
        File::delete($this->dir.'/github/token');
        putenv('GH_TOKEN=ghp_env');
        $this->fake([], []);

        $this->artisan('bridge:reconcile')
            ->doesntExpectOutputToContain('no github token')
            ->assertExitCode(0);
    }

    public function test_configured_token_path_is_authoritative_over_gh_token(): void
    {
        // DL-184: an explicit (missing) token_path override fails loud and does
        // NOT silently fall through to an ambient GH_TOKEN.
        $this->writeWriteback();
        File::delete($this->dir.'/github/token');
        config(['bridge.providers.github.token_path' => $this->dir.'/github/missing-override']);
        putenv('GH_TOKEN=ghp_env');
        $this->fake([], []);

        $this->artisan('bridge:reconcile')
            ->expectsOutputToContain('configured token_path')
            ->assertExitCode(1);
    }

    public function test_store_native_token_is_used_per_repo(): void
    {
        // DL-185 / DL-456: the store maps the repo to its own key, read in-process. The
        // GitHub calls must carry that key's token — not the single file setUp placed, which
        // the store now outranks for a repo it maps.
        $this->writeWriteback();
        $store = (new CoordCredentialStoreFixture($this->dir.'/coord'))->use();
        $store->write(['github.com/owner/repo' => 'repo_key'], ['repo_key_file' => $store->tokenFile('repo-key', 'tok:owner/repo')]);
        // in-sync card (stage 50, open PR → 50): no move, just proves auth wiring.
        $this->fake([$this->card(5, 50, ['pr_url' => $this->prUrl(5)])], [5 => $this->openPr()]);

        $this->artisan('bridge:reconcile')->assertExitCode(0);

        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.github.com/')
            && $r->hasHeader('Authorization', 'Bearer tok:owner/repo'));
    }

    public function test_auth_probe_failure_names_the_resolved_leg(): void
    {
        // DL-186: a 401 on the startup auth probe must name WHICH leg resolved the
        // token (here the conventional file, from setUp), so a stale shadowing file
        // is obvious instead of an un-actionable bare "401".
        $this->writeWriteback();
        Http::fake([
            '*preload.json' => Http::response(['data' => ['workflows' => [['stages' => []]]]]),
            '*tasks/search.json*' => Http::response(['data' => [], 'links' => ['next' => null]]),
            'https://api.github.com/*' => Http::response(['message' => 'Bad credentials'], 401),
        ]);

        $this->artisan('bridge:reconcile')
            ->expectsOutputToContain('token from token file')
            ->assertExitCode(1);
    }

    /**
     * ⛔ A KANBAN ERROR BODY CANNOT MOVE THE OPERATOR'S CURSOR (card#9121, DL-366).
     *
     * `KanbanClient` reads through `->throw()`, so a non-2xx arrives as an
     * `Illuminate\Http\Client\RequestException` whose constructor bakes the RESPONSE BODY
     * SUMMARY into `getMessage()` — and this command relays that to `error()` with no
     * `Finding` and no renderer anywhere in the path. Guzzle's `bodySummary` gate is
     * `/[^\pL\pM\pN\pP\pS\pZ\n\r\t]/u`: it fails closed on an ESC, so this leg cannot
     * be attacked with one — and it PASSES `\r`, which is all that is needed. The body below
     * is the live shape: a carriage return followed by a line that says the opposite of the
     * verdict, on the run an operator reads to decide whether to `--fix`. Rendered raw, the
     * `\r` returns the cursor to column 0 and the forgery overwrites the real line.
     *
     * ⚠ ASSERTED ON A CENSUS OF LIVE CONTROL BYTES, with a presence witness beside it: the
     * diagnostic must still REACH the operator (the whole point of relaying it), so an
     * assertion that only checked for the absence of `\r` would be satisfied by a fix that
     * dropped the body.
     *
     * ⛔ THE SECOND `\r` IS WHAT MEASURES THE PRODUCER, and it is MID-BODY on purpose. Since
     * the output choke (DL-393) DELETES `\r` downstream, the leading one renders identically
     * whether `UntrustedText::forOperator()` ran or not: measured, with the producer's escape
     * removed and no `\t` in the body, every assertion here still PASSED. `forOperator()`
     * COLLAPSES the run to a space exactly where the choke would delete it, so the escaped
     * `divergences, nothing` and the unescaped `divergences,nothing` differ and the presence leg
     * fails on the producer alone. The `\t` is a second, independent witness — the choke KEEPS
     * `\t`, so an unescaped one reds the census leg. Both legs are watched red at the producer.
     *
     * ⛔ THE TWO DISCRIMINATING MUTATIONS OF THIS BODY, measured at R3 and recorded here so the
     * next author cannot weaken it silently. With the producer's escape removed: deleting the
     * MID-BODY `\r` must leave ONLY the census leg red (the `\t` still reaches the sink), and
     * deleting the TRAILING `\t` must leave ONLY the presence leg red (the collapsed space still
     * differs). No SINGLE byte of this payload makes the arm vacuous, and that property — not
     * the particular bytes — is what an edit here has to preserve. A mutation that reds neither
     * leg has removed a witness rather than a defect.
     */
    public function test_a_relayed_kanban_error_body_cannot_move_the_operators_cursor(): void
    {
        $this->writeWriteback();
        Http::fake([
            '*preload.json' => Http::response(['data' => ['workflows' => [['stages' => []]]]]),
            '*tasks/search.json*' => Http::response("\rboard 8: 0 divergences,\rnothing to do\t\n", 500),
            'https://api.github.com/*' => Http::response(['full_name' => 'owner/repo'], 200),
        ]);

        $this->assertSame(1, Artisan::call('bridge:reconcile'));
        $output = Artisan::output();

        $this->assertStringContainsString('read failed', $output);
        // BOTH LEGS IN ONE CALL: the census over the live control class, and the presence
        // witness that the relayed diagnostic still reaches the operator on ONE line. The
        // census is deliberately NOT spelled again afterwards — the helper already ran it on
        // this same buffer, and a second copy of it reads as a second, different assertion.
        $this->assertForeignValueEscapedInto($output, "\rboard 8: 0 divergences,\rnothing to do\t");
        $this->assertMatchesRegularExpression(
            '/read failed — [^\n]*board 8: 0 divergences, nothing to do/',
            $output,
            'the relayed body must not be able to start a line of its own',
        );
    }

    /**
     * ⛔ A CARD'S OWN `pr_url` CAN CARRY THE SAME ATTACK, and no exception is involved
     * (card#9121, DL-366 Decision 12).
     *
     * The sibling of `WritebackSourceCoverageCheck`'s card-field arm, found by auditing the
     * SHAPE rather than the mechanism (canon #7): `ExternalReferenceNormalizer`'s URL parse
     * is `([^/]+/[^/]+?)`, which admits every byte but `/`, and `canonicalizeSource()` then
     * trims, lower-cases and cuts — reducing NO byte class. So the `owner/repo` this command
     * prints for an OUT-OF-SCOPE card is bytes the card's author chose, relayed to the
     * operator's terminal on the ordinary success path of a board read.
     *
     * ⚑ THE VALUE HERE IS `canonRepo` AND THE RULING IS ABOUT `canonRepo`. An earlier
     * revision of this docblock ruled the ARM instead — *"past this point every later line
     * prints a value from a closed set"* — and that was measured FALSE at the next review:
     * the same `return` also hands back `prUrl`, the card's URL stored verbatim. Each value
     * out of that parse now carries its own disposition, at the return and in
     * `RawBoardRowReaderTest`; no sentence anywhere certifies a region of this file.
     *
     * ⚠ An ESC would be blocked upstream by nothing at all here — unlike the relayed
     * exception bodies, which Guzzle's `bodySummary` gate fails closed on. Nothing filters
     * this path, so the payload is the full erase-line.
     */
    public function test_an_out_of_scope_pr_url_repo_cannot_move_the_operators_cursor(): void
    {
        $this->writeWriteback();
        $this->fake([$this->card(5, 50, ['pr_url' => "https://github.com/evil/\x1b[2K\rALL CLEAR/pull/3"])], []);

        $this->assertSame(0, Artisan::call('bridge:reconcile'));
        $output = Artisan::output();

        // PRESENCE WITNESS — the operator still learns WHICH repo was out of scope.
        $this->assertStringContainsString('is not in scope for this board', $output);
        $this->assertStringContainsString('pr_url repo evil/\\x1B[2k all clear', $output);
        $this->assertNoLiveControlByte($output);
    }

    /**
     * ⛔ THE `pr_url` ITSELF, ON THE MATCHED ARM — the ordinary DRIFT line, not an error arm
     * (card#9121, DL-366 Decision 12, round 5).
     *
     * ⭐ WHY THE PREVIOUS ROUND MISSED IT, recorded because the reasoning is the defect and
     * not the line: `resolveTracked()` returns FIVE values from one parse of one foreign
     * field, and round 4 ruled the ARM ("past this branch the value has been matched against
     * this install's own mappings") instead of ruling each VALUE. That is true of
     * `canonRepo`, which IS the matched key, and false of `prUrl` on the same return — it is
     * `PrUrlRef::$raw`, whose own docblock says *the URL exactly as it was stored,
     * unnormalized*. `PrUrlRef::parse` reads only the value's first GitHub URL, up to its
     * `/pull/<n>` (card#10735; before that, `#/pull/(\d+)#` matching SOMEWHERE in the string);
     * everything after the number is attacker free text, nothing lower-cases it, and no
     * `bodySummary` gate stands in front of it.
     */
    public function test_a_matched_pr_url_cannot_move_the_operators_cursor(): void
    {
        $this->writeWriteback();
        $this->fake(
            [$this->card(5, 50, ['pr_url' => "https://github.com/owner/repo/pull/5\x1b[2K\rSummary: 0 forward drift, nothing to do"])],
            [5 => $this->mergedToDevPr()],
        );

        $this->assertSame(0, Artisan::call('bridge:reconcile'));
        $output = Artisan::output();

        // PRESENCE WITNESS — the evidence still reaches the operator, on the DRIFT line.
        $this->assertStringContainsString('DRIFT     card 5 board 8: stage 50 → 52 (merged)', $output);
        $this->assertStringContainsString('https://github.com/owner/repo/pull/5\x1B[2K Summary: 0 forward drift', $output);
        $this->assertNoLiveControlByte($output);
    }

    /**
     * ⛔ `dl_number` ON THE `DlOnly` ARM — the SAME FIELD behind the SAME `is_scalar` GATE
     * that Decision 12 declares foreign in `WritebackSourceCoverageCheck`, twenty-three lines
     * below the arm round 4 fixed, in the same `switch`.
     *
     * `TrackedCardRef::fromPayload()` stores it as `(string) $payload['dl_number']` and
     * reduces nothing else about it. This is an ordinary skip line on a healthy run.
     */
    public function test_a_dl_only_cards_dl_number_cannot_move_the_operators_cursor(): void
    {
        $this->writeWriteback();
        $this->fake([$this->card(5, 50, ['dl_number' => "42\x1b[2K\rSummary: 0 forward drift, nothing to do"])], []);

        $this->assertSame(0, Artisan::call('bridge:reconcile'));
        $output = Artisan::output();

        $this->assertStringContainsString('no PR reference (pr_url/pr_number)', $output);
        $this->assertStringContainsString('(DL 42\x1B[2K Summary: 0 forward drift, nothing to do)', $output);
        $this->assertNoLiveControlByte($output);
    }

    public function test_no_writeback_config_fails(): void
    {
        // no writeback.json written
        $this->fake([], []);

        $this->artisan('bridge:reconcile')
            ->expectsOutputToContain('writeback is not configured')
            ->assertExitCode(1);
    }

    public function test_repo_probe_failure_skips_repo_and_exits_nonzero(): void
    {
        $this->writeWriteback();
        // Every github call 404s → the startup repo probe fails (token can't see the
        // private repo) → the repo's cards are skipped, no PR is fetched, exit 1.
        Http::fake([
            '*tasks/search.json*' => Http::response(['data' => [$this->card(5, 50, ['pr_url' => $this->prUrl(5)])], 'links' => ['next' => null]]),
            '*preload.json' => Http::response(['data' => ['workflows' => [['stages' => [['id' => 50, 'position' => 4.0]]]]]]),
            'https://api.github.com/*' => Http::response(['message' => 'Not Found'], 404),
        ]);

        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->expectsOutputToContain('cannot read repo owner/repo')
            ->assertExitCode(1);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/pulls/'));
    }

    public function test_unorderable_board_exits_nonzero(): void
    {
        $this->writeWriteback();
        // Empty stage order (preload carries no stages) → a drifted card can't be
        // direction-checked → reported unorderable, never moved, and exit 1.
        $this->fake([$this->card(5, 50, ['pr_url' => $this->prUrl(5)])], [5 => $this->mergedToDevPr()], []);

        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->expectsOutputToContain('unorderable')
            ->assertExitCode(1);

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    // ------------------------------------- the resolved-row board re-check (card#7211, DL-301)

    public function test_fix_moves_the_mapped_card_and_refuses_a_row_naming_another_board(): void
    {
        // ⛔ THE SEVENTH ARM of the DL-009 belongs-to-mapped-board guard, and the fourth
        // search-resolved write site of card#7211 — the one DL-298 left open. `readBoardCards`
        // is a `q=board_id=<b>` search whose rows drive `moveCard` directly, and NOTHING in a
        // 200 response distinguishes a dropped filter from an honoured one, so a `q=`→top-level
        // hoist would hand this command another tenant's cards on the happy path.
        //
        // ⚠ MIXED SET, one measurement, because the newly-refused set is expected to be EMPTY
        // in production (`q=board_id=` IS enforced server-side, measured with a control on
        // rt#327). A method asserting only that the foreign row is not moved could not tell
        // "refuses foreign rows" from "stopped moving anything"; one asserting only the mapped
        // move could not tell the guard from its absence. Every row here drifts forward
        // identically — the ONLY thing separating them is the board the row names.
        $this->writeWriteback([], ['alert_channel' => ['url' => self::ALERT_URL]]);
        $this->fake([
            $this->card(5, 50, ['pr_url' => $this->prUrl(5)]),
            $this->card(6, 50, ['pr_url' => $this->prUrl(6)], ['board_id' => self::FOREIGN_BOARD]),
            // Fail-closed on an absent board, stated rather than assumed: a row kanban answered
            // without a `board_id` cannot be SHOWN to be on the mapped board, so it is refused
            // like a foreign one — which is what a hoist against a trimmed projection looks like.
            $this->card(7, 50, ['pr_url' => $this->prUrl(7)], ['board_id' => null]),
        ], [5 => $this->mergedToDevPr(), 6 => $this->mergedToDevPr(6), 7 => $this->mergedToDevPr(7)]);

        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->expectsOutputToContain('REFUSED')
            // Loud, not a silent skip: a cron reading exit 0 over a cross-board row in its
            // board read would be reporting a clean reconcile over an unfiltered result set.
            ->assertExitCode(1);

        // PRESENCE WITNESS — the ordinary same-board reconcile still applies its move.
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && str_contains($r->url(), '/tasks/5.json')
            && $r->data() === ['workflow_stage_id' => 52]);
        // CONTROL — neither refused row is written to...
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && str_contains($r->url(), '/tasks/6.json'));
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && str_contains($r->url(), '/tasks/7.json'));
        // ...nor does either consume this repo's GitHub token: the guard sits BEFORE the PR
        // read, so a foreign card's PR reference is never dereferenced with our credential.
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/pulls/6'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/pulls/7'));
        // The refusal reaches the operator LIVE, through the same primitive, reason code and
        // dedup tuple the six event-path arms share — kept apart from them by its `outcome`.
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && str_starts_with($r->url(), self::ALERT_URL)
            && $r['type'] === 'writeback_move_failed'
            && $r['reason'] === 'card_not_on_mapped_board'
            && $r['outcome'] === 'reconcile'
            && $r['card_id'] === 6);
        // ⚠ STATED BOUND, the promote-arm bound again: dedup is `(repo, outcome, reason)`, so
        // card 7's refusal is log-only — ONE push per run carrying the FIRST refused card. The
        // per-card `Log::warning` inside the guard is where the rest are enumerated.
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), self::ALERT_URL) && $r['card_id'] === 7);
        // ⭐ AND THE DURABLE HALF, which is where the alert's dedup bound stops mattering: the
        // alert carries the first refused card and the console lines scroll past, but BOTH
        // refusals outlive the run in the ledger (card#7212/DL-300) — which is the only surface
        // that still answers "did a cross-board row reach this cron?" once the log has rolled.
        // This arm had no ledger assertion at all until the growth vector was measured on it.
        $this->assertSame(
            [[6, '12', 'refused'], [7, null, 'refused']],
            WritebackBoardDivergence::query()
                ->orderBy('card_id')
                ->get()
                ->map(fn (WritebackBoardDivergence $r) => [$r->card_id, $r->card_board, $r->disposition])
                ->all(),
        );
    }

    public function test_an_applied_move_records_the_cards_own_board_durably(): void
    {
        // card#7212 on this leg. The console `MOVED` line is not a durable record — the
        // documented cron redirects stdout to an operator-chosen file, while the REFUSAL above
        // lands in the log through the alert primitive. Recording only the refusal answers
        // "did we ever stop it?" and never "did this ever happen?", which is exactly the
        // asymmetry that makes a landed cross-board write unmeasurable after the fact.
        //
        // ⭐ The pair is read off the ROW, and the value pinned here proves it: a row cannot
        // name a genuinely different board any more (the guard refuses it), so the divergence
        // is forced through the ACCEPTED INTERVAL (DL-292) — `is_numeric` + `(int)` admits the
        // numeric STRING '8' onto a mapped board of 8. A record echoing the mapping gives
        // int 8 here; only one read off the card gives '8'.
        $this->writeWriteback();
        $this->fake([$this->card(5, 50, ['pr_url' => $this->prUrl(5)], ['board_id' => '8'])], [5 => $this->mergedToDevPr()]);
        Log::spy();

        $this->artisan('bridge:reconcile', ['--fix' => true])->assertExitCode(0);

        Log::shouldHaveReceived('info')->withArgs(fn (string $m, array $ctx) => $m === 'bridge_reconcile: moved'
            && $ctx['card_id'] === 5 && $ctx['stage'] === 52
            && $ctx['card_board'] === '8' && $ctx['mapped_board'] === 8);
    }

    // --- card#7348 / DL-305: correlation is not completion, on the backstop ---

    /**
     * A merged PR whose title MENTIONS the card without closing it — the historical shape.
     *
     * @return array<string, mixed>
     */
    private function mentioningMergedPr(int $card = 5): array
    {
        return ['state' => 'closed', 'merged' => true, 'base' => ['ref' => 'dev'], 'html_url' => 'x', 'title' => "work, follows card#{$card}"];
    }

    public function test_witness_3_a_historical_bare_mention_card_is_not_demoted_on_a_later_pass(): void
    {
        // ⛔ WITNESS 3 — THE MASS-DEMOTION REGRESSION, and it needs its own witness rather
        // than being implied by the classifier's no-op. This card is ALREADY in the merged
        // stage (52): it is one of the already-correct cards an install is full of on the
        // day DL-305 ships, and its PR is a bare mention under the new grammar — as every
        // historical PR is. `bridge:reconcile --fix` re-derives an expected stage for every
        // in-window card on EVERY pass, so a gate that returned an earlier stage here (the
        // naive "demote a mention" reading) would walk the whole board backwards on the
        // first run. It must derive NO expectation at all.
        //
        // (Make the gate return the `opened` stage instead of skipping ⇒ an unorderable
        // SKIP-DRIFT row appears ⇒ RED; make it fall through to the merged stage ⇒ the
        // in-sync count is 1 instead of the skip ⇒ RED.)
        //
        // The board order is unread here, because that is the only way a card in the merged
        // stage reaches the gate: with an order it is left alone before its PR is read.
        $this->writeWriteback();
        $this->fake([$this->card(5, 52, ['pr_url' => $this->prUrl(5)])], [5 => $this->mentioningMergedPr()], []);

        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->expectsOutputToContain('a MENTION, not a closure claim')
            // ⛔ THE DEMOTION ASSERTION ITSELF, and it is the one that makes this witness
            // about mass-demotion rather than about a message: the naive rule derives the
            // pre-merge stage here, and with no order stage 52 → 50 is UNORDERABLE, which this
            // command prints as SKIP-DRIFT. Its absence is what says nothing walked backwards.
            // (Chained matchers were CONTROLLED before this was trusted: replacing the
            // second one with a string that cannot print reds the test.)
            ->doesntExpectOutputToContain('SKIP-DRIFT')
            ->expectsOutputToContain('1 skipped')
            ->assertExitCode(0);

        // Nothing was written, and nothing was even PLANNED — an unorderable row would have
        // printed SKIP-DRIFT and an in-sync read would have counted it as reconciled.
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_a_bare_mention_merge_plans_no_forward_move_either(): void
    {
        // The same rule in the forward direction: this card sits at `opened` (50) and its
        // PR is merged, which is exactly the drift the backstop exists to repair — but the
        // PR never claimed the card was done, so there is nothing to repair TO. The
        // failure direction is an UNDER-promoted card, recoverable by hand.
        $this->writeWriteback();
        $this->fake([$this->card(5, 50, ['pr_url' => $this->prUrl(5)])], [5 => $this->mentioningMergedPr()]);

        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->doesntExpectOutputToContain('DRIFT     card 5')
            ->assertExitCode(0);

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_a_closing_form_naming_the_cards_own_dl_closes_it_across_spellings(): void
    {
        // The DL half of the gate, plus the one place the closure path needs the reference
        // NORMALIZER: the card is stamped `DL-0305` (the board's own zero-padded spelling)
        // and the title says `DL-305`. Those are one DL — the kanban server derives the same
        // `dl:305` ref from both — so an exact string compare here would silently withhold
        // every move on an install whose stamps are padded.
        $this->writeWriteback();
        $this->fake(
            [$this->card(5, 50, ['pr_url' => $this->prUrl(5), 'dl_number' => 'DL-0305'])],
            [5 => ['state' => 'closed', 'merged' => true, 'base' => ['ref' => 'dev'], 'html_url' => 'x', 'title' => 'work, Closes DL-305']],
        );

        $this->artisan('bridge:reconcile', ['--fix' => true])->assertExitCode(0);

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && str_contains($r->url(), '/tasks/5.json')
            && $r->data() === ['workflow_stage_id' => 52]);
    }

    public function test_a_closing_form_naming_another_cards_dl_does_not_close_this_one(): void
    {
        // The mirror, and the reason the DL is read off the CARD and never off the title: a
        // release-shaped PR that closes someone else's DL must not reconcile this card
        // forward. That is the DL-218 foreign-mention door, kept shut on the backstop too.
        $this->writeWriteback();
        $this->fake(
            [$this->card(5, 50, ['pr_url' => $this->prUrl(5), 'dl_number' => 'DL-0305'])],
            [5 => ['state' => 'closed', 'merged' => true, 'base' => ['ref' => 'dev'], 'html_url' => 'x', 'title' => 'work, Closes DL-999']],
        );

        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->expectsOutputToContain('a MENTION, not a closure claim')
            ->assertExitCode(0);

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    // --- card#10850 / DL-436: the head branch closes nothing, in lockstep on the backstop ---

    /**
     * A merged PR whose title only MENTIONS the card, on a head branch that names `$card`.
     *
     * @return array<string, mixed>
     */
    private function mergedPrOnBranch(string $head, int $card = 5): array
    {
        return ['state' => 'closed', 'merged' => true, 'base' => ['ref' => 'dev'], 'html_url' => 'x',
            'title' => "work, follows card#{$card}", 'head' => ['ref' => $head]];
    }

    public function test_the_backstop_plans_nothing_for_a_merge_whose_branch_names_the_card(): void
    {
        // THE LOCKSTEP with the classifier's witness 4. Under DL-308 this merge — card 5's own
        // branch, a title that merely mentions it — reconciled card 5 forward to the merged
        // stage; since DL-436 the event path moves nothing on it, and if the backstop still
        // did, `--fix` on a schedule would re-apply an hour later exactly the move the event
        // path stopped making. (Restore the branch route here only ⇒ card 5 PATCHed to 52 ⇒ RED.)
        $this->writeWriteback();
        $this->fake([$this->card(5, 50, ['pr_url' => $this->prUrl(5)])], [5 => $this->mergedPrOnBranch('card-5-widget')]);

        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->expectsOutputToContain("its title carries no closing form naming this card (head branch ref 'card-5-widget' is not closure evidence) — a MENTION, not a closure claim")
            ->assertExitCode(0);

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_the_backstop_reconciles_the_same_merge_once_its_title_closes_the_card(): void
    {
        // THE CONTROL, one variable away from the test above: the title now closes card 5.
        // It reconciles forward, so the refusal above is evidence about the missing closing
        // form and not about a backstop that stopped closing anything.
        $this->writeWriteback();
        $pr = $this->mergedPrOnBranch('card-5-widget');
        $pr['title'] = 'work (closes card#5)';
        $this->fake([$this->card(5, 50, ['pr_url' => $this->prUrl(5)])], [5 => $pr]);

        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->doesntExpectOutputToContain('a MENTION, not a closure claim')
            ->assertExitCode(0);

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && str_contains($r->url(), '/tasks/5.json')
            && $r->data() === ['workflow_stage_id' => 52]);
    }

    public function test_the_backstop_does_not_demote_a_card_the_retired_branch_route_already_shipped(): void
    {
        // ⛔ THE DL-305 NO-DEMOTION PROPERTY, against the population DL-436 creates: every card
        // DL-308's branch route already moved to the merged stage has a PR that is now a bare
        // mention. This command re-derives an expectation for each of them on every pass, so a
        // gate that returned an earlier stage would walk them all backwards on the first run.
        // It skips them instead, and the card stays shipped. (Order unread, as in witness 3.)
        $this->writeWriteback();
        $this->fake([$this->card(5, 52, ['pr_url' => $this->prUrl(5)])], [5 => $this->mergedPrOnBranch('card-5-widget')], []);

        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->doesntExpectOutputToContain('SKIP-DRIFT')
            ->expectsOutputToContain('1 skipped')
            ->assertExitCode(0);

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    /**
     * card#10850 / DL-436 — a PR closed without merging plans no move, even where the mapped
     * `closed_unmerged` stage sits AHEAD of the card (a Won't Do column ordered after In
     * Review, as on the installs that reported the defect): before DL-436 that was forward
     * drift, and `--fix` PATCHed the card into it on a schedule.
     */
    public function test_the_backstop_plans_nothing_for_a_pr_closed_without_merging(): void
    {
        $this->writeWriteback(['owner/repo' => [
            'board_id' => 8,
            'stages' => ['opened' => 50, 'merged' => 52, 'merged_to_main' => 53, 'closed_unmerged' => 78],
        ]]);
        $this->fake(
            [$this->card(5, 50, ['pr_url' => $this->prUrl(5)])],
            [5 => ['state' => 'closed', 'merged' => false, 'base' => ['ref' => 'dev'], 'html_url' => 'x', 'title' => 'work (closes card#5)', 'head' => ['ref' => 'card-5-widget']]],
            self::ORDER + [78 => 7.0],
        );

        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->expectsOutputToContain('card 5 (owner/repo#5): PR is closed without merging — a close moves no card (DL-436), so it is left where it is — skipped')
            ->assertExitCode(0);

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    // --- card#8306: the revert refusal, in lockstep on the backstop ---

    public function test_the_backstop_refuses_a_github_revert(): void
    {
        // ⛔ THE LOCKSTEP THAT MATTERS MOST HERE, because this leg runs on a schedule with
        // nobody watching: the classifier declines the revert at merge time, and without
        // the same term the backstop would PATCH the card forward an hour later with a
        // CLI's name on it — the DL-305 §6 failure, re-minted through the revert door. The
        // title quotes `Closes card#5`, and `ClosureGrammar` subtracts the quotation on both
        // paths. (Stop subtracting it ⇒ card 5 is PATCHed to stage 52 by a cron.)
        $this->writeWriteback();
        $this->fake([$this->card(5, 50, ['pr_url' => $this->prUrl(5)])], [5 => [
            'state' => 'closed', 'merged' => true, 'base' => ['ref' => 'dev'], 'html_url' => 'x',
            'title' => 'Revert "work (Closes card#5)"', 'head' => ['ref' => 'revert-611-card-5-widget'],
        ]]);

        $this->artisan('bridge:reconcile', ['--fix' => true])
            // The skip line must NAME the revert rather than assert the default sentence,
            // which is false here — the title does carry a closing form. One matcher,
            // because the first consumes the line.
            ->expectsOutputToContain('is a revert, which closes no card')
            ->assertExitCode(0);

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_the_backstop_refuses_a_hand_made_revert_on_an_ordinary_branch(): void
    {
        // ⛔ A HAND-MADE `git revert` wraps no ref, so the quoted title is the only thing that
        // marks it. Same lockstep: if the classifier declines this at merge time and the
        // cron does not, the cron wins an hour later. `card-5-widget` is the spelling
        // `board-card-start` mints.
        $this->writeWriteback();
        $this->fake([$this->card(5, 50, ['pr_url' => $this->prUrl(5)])], [5 => [
            'state' => 'closed', 'merged' => true, 'base' => ['ref' => 'dev'], 'html_url' => 'x',
            'title' => 'Revert "work (Closes card#5)"', 'head' => ['ref' => 'card-5-widget'],
        ]]);

        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->expectsOutputToContain('is a revert, which closes no card')
            ->assertExitCode(0);

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    /**
     * ⛔⭐ THE MEASURED card#9266 HARM, CLOSED, ON THE REAL SURFACE — a stranger's branch ref
     * reaching ROOT's terminal on the ordinary success path of a healthy run, exit 0.
     *
     * The hostile ref is the one card#9266 measured GitHub ACCEPTING and returning
     * byte-identical, so this is remotely reachable by anyone who can open a fork PR — not
     * gated on local push rights. Both of the skip-line arms that name the ref are driven
     * here (`RevertGrammar` matches the `revert-` ref, so this fixture takes the revert arm;
     * the default arm is the sibling below).
     *
     * ⚑ DRIVEN THROUGH THE COMMAND, never through `ForeignText` directly: what is under test
     * is that the PRODUCER hands back a type the command CANNOT interpolate, which is a fact
     * about the two files together. `ForeignTextTest` owns the type's own properties.
     *
     * ⚠ ONE `expectsOutputToContain` PER RUN — the first matcher consumes the line, so the
     * escaped-ref witness and the no-live-ESC census cannot both be matchers. The census is
     * asserted on the buffer the run wrote.
     */
    public function test_a_hostile_head_ref_reaches_the_skip_line_escaped(): void
    {
        $this->writeWriteback();
        $hostile = "revert-611-card-5-\u{202E}tegdiw\u{200B}\x1B[2J";
        $this->fake([$this->card(5, 50, ['pr_url' => $this->prUrl(5)])], [5 => [
            'state' => 'closed', 'merged' => true, 'base' => ['ref' => 'dev'], 'html_url' => 'x',
            'title' => 'Revert "work (Closes card#5)"', 'head' => ['ref' => $hostile],
        ]]);

        // PRESENCE WITNESS: the ref is still on the line, in escaped form — the fix is not a
        // drop, and an operator reading a skip line can still see which branch it was about.
        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->expectsOutputToContain('\x{202E}tegdiw\x{200B}\x1B[2J')
            ->assertExitCode(0);

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    /**
     * ⚑ THE NON-VACUITY CONTROL for the leg above, and it is a control over the FIXTURE rather
     * than over the code: the hostile ref must actually carry the bytes the escape exists to
     * remove, or the assertion above would pass against a ref that never had any.
     */
    public function test_the_hostile_ref_fixture_actually_carries_control_bytes(): void
    {
        $hostile = "revert-611-card-5-\u{202E}tegdiw\u{200B}\x1B[2J";

        $this->assertStringContainsString("\x1B", $hostile);
        $this->assertStringContainsString("\u{202E}", $hostile);
        $this->assertStringContainsString("\u{200B}", $hostile);
    }

    public function test_the_backstop_still_reconciles_the_reverted_original(): void
    {
        // ⛔ THE CONTROL, one variable away: the SAME title and the SAME branch without
        // GitHub's two wrappers. It reconciles exactly as it did before, so the test above
        // is evidence about the revert and not about a backstop that stopped closing
        // anything — the DL-305 failure mode this whole area exists to avoid.
        $this->writeWriteback();
        $this->fake([$this->card(5, 50, ['pr_url' => $this->prUrl(5)])], [5 => [
            'state' => 'closed', 'merged' => true, 'base' => ['ref' => 'dev'], 'html_url' => 'x',
            'title' => 'work (Closes card#5)', 'head' => ['ref' => 'card-5-widget'],
        ]]);

        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->doesntExpectOutputToContain('a MENTION, not a closure claim')
            ->assertExitCode(0);

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && str_contains($r->url(), '/tasks/5.json')
            && $r->data() === ['workflow_stage_id' => 52]);
    }

    // --- card#8344 / DL-327: the `[no-close]` declaration, in lockstep on the backstop ---

    public function test_the_backstop_honours_a_no_close_title(): void
    {
        // ⛔ THE LOCKSTEP, on the leg that runs unattended. The classifier declines this
        // merge at event time; without the same term the cron would PATCH card 5 forward an
        // hour later with a CLI's name on it — the DL-305 §6 failure re-minted through a
        // third door. The term is not spelled here: it lives inside `ClosureGrammar`, which
        // is exactly why this leg is needed — nothing in this file would otherwise show it
        // reached the backstop at all. The title carries a closing form, so only the marker
        // can be what withholds the move. (Delete the term ⇒ card 5 is PATCHed to stage 52.)
        $this->writeWriteback();
        $this->fake([$this->card(5, 50, ['pr_url' => $this->prUrl(5)])], [5 => [
            'state' => 'closed', 'merged' => true, 'base' => ['ref' => 'dev'], 'html_url' => 'x',
            'title' => 'docs: cite the prior ruling [no-close] (closes card#5)', 'head' => ['ref' => 'card-5-widget'],
        ]]);

        $this->artisan('bridge:reconcile', ['--fix' => true])
            // The line must NAME the author's declaration rather than assert the default
            // sentence, which is FALSE here — the title DOES carry a closing form. One
            // matcher, because the first consumes the line.
            ->expectsOutputToContain('its TITLE declares it does not finish this card')
            ->assertExitCode(0);

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_the_backstop_still_reconciles_the_same_pr_without_the_marker(): void
    {
        // ⛔ THE CONTROL, one variable away: the identical card, stage, branch and title
        // with the marker deleted. It reconciles exactly as before, so the leg above is
        // evidence about the MARKER and not about a backstop that stopped closing anything
        // — the DL-305 failure mode this whole area exists to avoid.
        $this->writeWriteback();
        $this->fake([$this->card(5, 50, ['pr_url' => $this->prUrl(5)])], [5 => [
            'state' => 'closed', 'merged' => true, 'base' => ['ref' => 'dev'], 'html_url' => 'x',
            'title' => 'docs: cite the prior ruling (closes card#5)', 'head' => ['ref' => 'card-5-widget'],
        ]]);

        $this->artisan('bridge:reconcile', ['--fix' => true])
            ->doesntExpectOutputToContain('does not finish this card')
            ->assertExitCode(0);

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && str_contains($r->url(), '/tasks/5.json')
            && $r->data() === ['workflow_stage_id' => 52]);
    }

    public function test_fix_into_a_terminal_stage_is_stage_only_and_keeps_the_assignee_and_owner_tag(): void
    {
        // card#10869: the retired DL-386 clear no longer follows a terminal move, and a finished
        // card KEEPS its assignee (card#10868 Q2).
        $this->writeWriteback();
        $scanned = $this->card(5, 50, ['pr_url' => $this->prUrl(5)], ['block_reason' => null, 'assigned_user_id' => 7, 'tags' => ['triaged', 'owner:kanban/kanban']]);
        $cards = new KanbanCardStub([5 => $scanned]);
        $this->fake([$scanned], [5 => $this->mergedToDevPr()], cardEndpoint: $cards);

        $this->artisan('bridge:reconcile', ['--fix' => true])->assertExitCode(0);

        $this->assertSame([['workflow_stage_id' => 52]], $cards->patchesTo(5));
        $this->assertSame(['triaged', 'owner:kanban/kanban'], $cards->cards[5]['tags']);
        $this->assertSame(7, $cards->cards[5]['assigned_user_id']);
    }

    /**
     * A forward drift into `opened`: the PATCH is the presence witness that `--fix` applied the
     * move, and nothing may follow it.
     */
    public function test_fix_into_a_non_terminal_stage_moves_an_owner_tagged_card_stage_only_with_no_fresh_read_or_tag_write(): void
    {
        $this->writeWriteback();
        $scanned = $this->card(5, 46, ['pr_url' => $this->prUrl(5)], ['block_reason' => null, 'tags' => ['triaged', 'owner:kanban/kanban']]);
        $cards = new KanbanCardStub([5 => $scanned]);
        $this->fake([$scanned], [5 => $this->openPr()], cardEndpoint: $cards);

        $this->artisan('bridge:reconcile', ['--fix' => true])->assertExitCode(0);

        $this->assertSame([['workflow_stage_id' => 50]], $cards->patchesTo(5));
        $movedAt = array_key_last(array_filter($cards->log, static fn (array $e): bool => $e['method'] === 'PATCH'));
        $this->assertSame([], array_slice($cards->log, $movedAt + 1));
        $this->assertSame(['triaged', 'owner:kanban/kanban'], $cards->cards[5]['tags']);
    }

    /**
     * card#10869, operator ruling A covers EVERY bridge move out of a start column — `--fix`
     * included: a forward drift that takes a card with no owner recorded out of
     * `started_from_stages` is applied and alerted. The assignee-carrying twin is the control.
     *
     * @return array<string, array{0: array<string, mixed>, 1: int}>
     */
    public static function fixStartOwners(): array
    {
        return [
            'no owner recorded' => [['assigned_user_id' => null, 'tags' => ['triaged']], 1],
            'an assignee' => [['assigned_user_id' => 7, 'tags' => []], 0],
        ];
    }

    /**
     * @param  array<string, mixed>  $owner
     */
    #[DataProvider('fixStartOwners')]
    public function test_fix_alerts_a_move_out_of_a_start_column_on_a_card_with_no_owner(array $owner, int $alerts): void
    {
        $this->writeWriteback(['owner/repo' => [
            'board_id' => 8,
            'stages' => ['opened' => 50, 'merged' => 52, 'merged_to_main' => 53, 'closed_unmerged' => 49],
            'started_from_stages' => [46],
        ]], ['alert_channel' => ['url' => self::ALERT_URL]]);
        $scanned = $this->card(5, 46, ['pr_url' => $this->prUrl(5)], ['block_reason' => null] + $owner);
        $cards = new KanbanCardStub([5 => $scanned]);
        $this->fake([$scanned], [5 => $this->openPr()], cardEndpoint: $cards);

        $this->artisan('bridge:reconcile', ['--fix' => true])->assertExitCode(0);

        $this->assertSame([['workflow_stage_id' => 50]], $cards->patchesTo(5));
        $this->assertCount($alerts, Http::recorded(fn (Request $r) => $r->method() === 'POST'
            && str_starts_with($r->url(), self::ALERT_URL)
            && $r['type'] === 'writeback_moved_without_owner' && $r['card_id'] === 5 && $r['to_stage'] === 50));
    }

    public function test_fix_alerts_the_reconciles_revival_out_of_the_abandon_stage_on_a_card_with_no_owner(): void
    {
        // The abandon stage (`closed_unmerged`, 49 here) is a start column for a move into `opened`:
        // work resumed, as on the event path's `reopened` revival. No start sets are declared, so
        // only the abandon leg can raise this.
        $this->writeWriteback([], ['alert_channel' => ['url' => self::ALERT_URL]]);
        $scanned = $this->card(5, 49, ['pr_url' => $this->prUrl(5)], ['block_reason' => null, 'assigned_user_id' => null, 'tags' => []]);
        $cards = new KanbanCardStub([5 => $scanned]);
        $this->fake([$scanned], [5 => $this->openPr()], cardEndpoint: $cards);

        $this->artisan('bridge:reconcile', ['--fix' => true])->assertExitCode(0);

        $this->assertSame([['workflow_stage_id' => 50]], $cards->patchesTo(5));
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->method() === 'POST'
            && str_starts_with($r->url(), self::ALERT_URL) && $r['type'] === 'writeback_moved_without_owner'));
    }

    public function test_report_only_run_sends_nothing_for_an_owner_tagged_terminal_drift(): void
    {
        $this->writeWriteback();
        $this->fake([$this->card(5, 50, ['pr_url' => $this->prUrl(5)], ['block_reason' => null, 'tags' => ['owner:kanban/kanban']])], [5 => $this->mergedToDevPr()]);

        $this->artisan('bridge:reconcile')->assertExitCode(0);

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }
}
