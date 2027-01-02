<?php

namespace Tests\Unit\Bridge\Check\Checks;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Checks\WritebackSourceCoverageCheck;
use App\Bridge\Support\Finding;
use App\Bridge\Support\Severity;
use App\Bridge\Writeback\KanbanClient;
use App\Bridge\Writeback\WritebackConfig;
use App\Bridge\Writeback\WritebackMapping;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\KanbanSearchSim;
use Tests\Support\MaterializesChecks;
use Tests\TestCase;

/**
 * `writeback.source_coverage` in full, because the golden suite reaches NONE of it.
 *
 * Same reason as `writeback.by_ref`: every golden fixture holding a writeback client runs
 * in `scan` correlation, and this check is a no-op outside `ref`.
 *
 * WHAT MAKES THIS LEG WORTH ITS OWN TEST rather than an operator's eye: the failure it
 * names (#3399) is the only writeback failure with NO trace anywhere — the by-ref lookup
 * quietly excludes the card, and the dispatch ledger records a legitimate-looking no-match.
 * So the shared-vs-not distinction is the whole content of the check, and getting it
 * backwards would either nag every 1:1 board or stay silent on the boards that break.
 * Both directions are asserted below, each against the same card.
 */
class WritebackSourceCoverageCheckTest extends TestCase
{
    use MaterializesChecks;

    private const BOARD = 8;

    protected function setUp(): void
    {
        parent::setUp();
        config(['bridge.writeback.correlation' => 'ref']);
    }

    /**
     * DL-174: on a 1:1 board the by-ref lookup omits the repo qualifier, so a source-less
     * DL card correlates fine. The ok line is the witness that the check read the board and
     * examined the card — an absence alone would also be satisfied by a check that ran
     * against nothing.
     */
    public function test_a_source_less_dl_card_on_a_non_shared_board_is_not_flagged(): void
    {
        $this->fakeBoard(self::BOARD, [$this->dlCard(1, [])]);

        $findings = $this->findings();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Ok, $findings[0]['severity']);
        $this->assertStringContainsString('dl_number cards on board 8 all have a mapped source', $findings[0]['message']);
    }

    /** The same card on a SHARED board is excluded by the qualifier, so its DL number does not find it. */
    public function test_the_same_card_on_a_shared_board_is_flagged_as_not_moved_by_its_dl_number(): void
    {
        $this->fakeBoard(self::BOARD, [$this->dlCard(1, [])]);

        $findings = $this->findings($this->sharedBoardMappings());

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Warn, $findings[0]['severity']);
        $this->assertStringContainsString('card 1 (DL 42) on SHARED board 8 has dl_number but source=null', $findings[0]['message']);
        $this->assertStringContainsString('a merge titled `Closes DL-<n>` will not move it; one titled `closes card#<id>` can', $findings[0]['summary']);
        $this->assertStringContainsString('the repo-qualified by-ref lookup EXCLUDES a card', (string) $findings[0]['detail']);
        $this->assertStringNotContainsString('all have a mapped source', $this->joined($findings));
    }

    /**
     * card#10734: with no `pr_number` the `.../pull/0` placeholder is still the remedy — it
     * names a repo and no pull request, and there is no number on the card for a URL to name.
     * A stored blank is no `pr_number` too.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function noPrNumber(): array
    {
        return ['key absent' => [[]], 'blank string' => [['pr_number' => '']]];
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('noPrNumber')]
    public function test_a_source_less_card_holding_no_pr_number_is_told_to_stamp_the_placeholder(array $payload): void
    {
        $this->fakeBoard(self::BOARD, [$this->dlCard(1, $payload)]);

        $findings = $this->findings($this->sharedBoardMappings());

        $this->assertCount(1, $findings);
        $this->assertSame(
            'stamp a repo-qualified pr_url (kbcard patch --task 1 --pr-url https://github.com/<owner>/<repo>/pull/0)',
            $findings[0]['remedy'],
        );
    }

    /**
     * card#10734: a card holding a `pr_number` may not be given the `.../pull/0` placeholder —
     * kbcard (toolkit v0.38.0) refuses a write leaving a `pr_number` no `pr_url` names — so the
     * remedy names that pull request by the pair. The number is the canonical one
     * (`BareRefNumber::canonical`), so a stored `'085'` and a JSON number both name 85.
     *
     * @return array<string, array{mixed}>
     */
    public static function prNumberSpellings(): array
    {
        return ['string with a leading zero' => ['085'], 'json number' => [85]];
    }

    #[DataProvider('prNumberSpellings')]
    public function test_a_source_less_card_holding_a_pr_number_is_told_to_stamp_that_pull_requests_pair(mixed $prNumber): void
    {
        $this->fakeBoard(self::BOARD, [$this->dlCard(1, ['pr_number' => $prNumber])]);

        $findings = $this->findings($this->sharedBoardMappings());

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Warn, $findings[0]['severity']);
        $this->assertSame(
            'stamp the pr_url naming the pull request whose pr_number it holds, 85 (kbcard patch --task 1 --pr 85 --pr-url https://github.com/<owner>/<repo>/pull/85)',
            $findings[0]['remedy'],
        );
        $this->assertStringNotContainsString('/pull/0', $findings[0]['message']);
    }

    /**
     * card#10734: a `pr_number` that names no pull request (`BareRefNumber::canonical` is null)
     * gets no number of its own in the remedy — printing one would assert a pull request the
     * bridge reads the card as not naming — and no `.../pull/0` either: kbcard reads `#148` as
     * 148 and refuses the placeholder over it. Both refs, by hand, is the write kbcard accepts
     * over every such value, and is the remedy `CardNote` already gives for this shape.
     *
     * @return array<string, array{mixed}>
     */
    public static function notAPrNumber(): array
    {
        return ['several digit runs' => ['PR 12 of 34'], 'decorated' => ['#148'], 'zero' => [0], 'negative' => [-5]];
    }

    #[DataProvider('notAPrNumber')]
    public function test_a_source_less_card_whose_pr_number_is_not_a_pr_number_is_told_to_correct_both_refs(mixed $prNumber): void
    {
        $this->fakeBoard(self::BOARD, [$this->dlCard(1, ['pr_number' => $prNumber])]);

        $findings = $this->findings($this->sharedBoardMappings());

        $this->assertCount(1, $findings);
        $this->assertSame(
            'correct both refs, because its pr_number is not a pull-request number (kbcard patch --task 1 --pr <number> --pr-url https://github.com/<owner>/<repo>/pull/<number>)',
            $findings[0]['remedy'],
        );
        $this->assertStringNotContainsString('/pull/0', $findings[0]['message']);
    }

    /**
     * A source that derives but names an unmapped repo is operator error and warns
     * EVERYWHERE — shared or not — which is the one asymmetry with the case above.
     */
    public function test_a_source_naming_an_unmapped_repo_is_flagged_on_a_non_shared_board_too(): void
    {
        $this->fakeBoard(self::BOARD, [
            $this->dlCard(1, ['pr_url' => 'https://github.com/someone/elsewhere/pull/7']),
        ]);

        $findings = $this->findings();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Warn, $findings[0]['severity']);
        $this->assertStringContainsString('card 1 (DL 42) on board 8 has source=someone/elsewhere', $findings[0]['message']);
        $this->assertStringContainsString('matches no repo mapped to that board (owner/repo)', $findings[0]['message']);
        $this->assertStringContainsString('can move this card', $findings[0]['message']);
    }

    /** A pr_url on a mapped repo is the healthy shape, and it is what the ok line means. */
    public function test_a_card_whose_source_matches_a_mapped_repo_is_eligible(): void
    {
        $this->fakeBoard(self::BOARD, [
            $this->dlCard(1, ['pr_url' => 'https://github.com/Owner/Repo/pull/7']),
        ]);

        $findings = $this->findings($this->sharedBoardMappings());

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Ok, $findings[0]['severity']);
    }

    /**
     * Only DL cards are in scope. The ok line is again the witness — it proves the board
     * WAS read and this card examined and skipped, not that the read never happened.
     *
     * SINCE DL-258 THIS ALSO PINS THE DISCRIMINATOR of the withheld all-clear above: the
     * withholding keys on an EMPTY READ, never on "no DL cards were found". This board's
     * population was fully measured and simply contains no DL card, so the claim over it is
     * true and stays `ok`. Keying the new branch on the DL count instead would red here —
     * and in production would print a cannot-verify line on every healthy board that has no
     * DL cards yet.
     */
    public function test_a_card_with_no_dl_number_is_not_examined(): void
    {
        $this->fakeBoard(self::BOARD, [['id' => 9, 'payload' => ['pr_number' => 3], 'external_link' => null]]);

        $findings = $this->findings($this->sharedBoardMappings());

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Ok, $findings[0]['severity']);
    }

    /**
     * THE STAGE-3b THROW CONSTRAINT, on this check's own loop. `CheckRunner` materializes
     * findings before rendering, so a board read that threw past the per-board catch would
     * discard every finding already yielded for earlier boards — where the inline code had
     * already printed them.
     *
     * The failure sits BETWEEN two readable boards deliberately: a trailing failure cannot
     * tell the catch's `continue` apart from a `return`, so only a board read AFTER it
     * witnesses that the loop resumes rather than concluding early.
     */
    public function test_one_unreadable_board_does_not_erase_the_findings_of_the_boards_around_it(): void
    {
        Http::fake(function (Request $request) {
            return str_contains(urldecode($request->url()), 'board_id=9')
                ? Http::response(['message' => 'nope'], 500)
                : Http::response(['data' => [$this->dlCard(1, [])], 'links' => ['next' => null]]);
        });

        $findings = $this->findings([
            'owner/repo' => new WritebackMapping(boardId: self::BOARD, stages: []),
            'owner/other' => new WritebackMapping(boardId: 9, stages: []),
            'owner/third' => new WritebackMapping(boardId: 10, stages: []),
        ]);

        $this->assertCount(3, $findings);
        $this->assertStringContainsString('dl_number cards on board 8 all have a mapped source', $findings[0]['message']);
        $this->assertSame(Severity::Unvalidated, $findings[1]['severity']);
        $this->assertStringContainsString('could not read board 9 to check dl source coverage', $findings[1]['message']);
        $this->assertStringContainsString('dl_number cards on board 10 all have a mapped source', $findings[2]['message']);
    }

    /**
     * A read that hit the page ceiling saw only part of the board, so the all-clear must
     * NOT be printed — an incomplete measurement reported as a pass is the exact shape this
     * program exists to remove.
     */
    public function test_a_truncated_board_read_reports_incomplete_and_withholds_the_all_clear(): void
    {
        // A board one card past the page ceiling, so the walk stops there and says so.
        $board = (new KanbanSearchSim(range(1, KanbanClient::MAX_PAGES * KanbanClient::SEARCH_LIMIT)))
            ->put($this->dlCard(KanbanClient::MAX_PAGES * KanbanClient::SEARCH_LIMIT + 1, ['pr_url' => 'https://github.com/owner/repo/pull/7']));
        Http::fake(['*/tasks/search.json*' => $board->responder()]);

        $findings = $this->findings();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Unvalidated, $findings[0]['severity']);
        $this->assertStringContainsString('source-coverage check on board 8 is INCOMPLETE', $findings[0]['message']);
        $this->assertStringNotContainsString('all have a mapped source', $this->joined($findings));
    }

    /**
     * card#5701 / DL-258: a board read that SUCCEEDS and returns nothing measured nothing,
     * so the all-clear is withheld. kanban answers 200-with-no-rows identically for an empty
     * board and for one whose cards the token's user cannot see, and no read available to
     * this leg separates them — so `flagged === 0` here is reached by examining no card at
     * all, which is precisely the "green because never looked" that `Severity::Ok`'s stated
     * invariant forbids.
     *
     * THE CONTROL IS THE SECOND BOARD IN THE SAME RUN, and it is load-bearing: without it, a
     * check that had simply stopped emitting `ok` at all would satisfy the empty-board half
     * and read as a pass. Both boards are answered by one stub and walked by one loop, so the
     * two verdicts differ only in what the read returned.
     */
    public function test_a_board_read_returning_no_cards_withholds_the_all_clear(): void
    {
        Http::fake(function (Request $request) {
            return str_contains(urldecode($request->url()), 'board_id=10')
                ? Http::response(['data' => [$this->dlCard(1, [])], 'links' => ['next' => null]])
                : Http::response(['data' => [], 'links' => ['next' => null]]);
        });

        $findings = $this->findings([
            'owner/repo' => new WritebackMapping(boardId: self::BOARD, stages: []),
            'owner/other' => new WritebackMapping(boardId: 10, stages: []),
        ]);

        $this->assertCount(2, $findings);
        $this->assertSame(Severity::Unvalidated, $findings[0]['severity']);
        $this->assertStringContainsString('dl source-coverage on board 8 is UNVERIFIED', $findings[0]['message']);
        $this->assertStringContainsString('returned 0 cards', $findings[0]['summary']);
        $this->assertStringStartsWith('if you expect cards on that board, verify `board_id`', (string) $findings[0]['remedy']);
        $this->assertStringContainsString('kanban answers identically', (string) $findings[0]['detail']);
        $this->assertStringNotContainsString('board 8 all have a mapped source', $this->joined($findings));

        // control: same run, same loop, a board whose read DID return a card.
        $this->assertSame(Severity::Ok, $findings[1]['severity']);
        $this->assertStringContainsString('dl_number cards on board 10 all have a mapped source', $findings[1]['message']);
    }

    /**
     * Scan mode does not repo-qualify, so there is no coverage gap to find. Asserted with
     * its positive control — the identical setup in `ref` mode speaks.
     */
    public function test_scan_mode_reads_no_board_at_all(): void
    {
        $this->fakeBoard(self::BOARD, [$this->dlCard(1, [])]);

        config(['bridge.writeback.correlation' => 'scan']);
        $this->assertSame([], $this->findings($this->sharedBoardMappings()));
        Http::assertNothingSent();

        config(['bridge.writeback.correlation' => 'ref']);
        $this->assertCount(1, $this->findings($this->sharedBoardMappings()));
    }

    // ---- helpers ----

    /** Two repos on ONE board — the shape `WritebackConfig::boardIsShared` reports true for. */
    private function sharedBoardMappings(): array
    {
        return [
            'owner/repo' => new WritebackMapping(boardId: self::BOARD, stages: []),
            'owner/second' => new WritebackMapping(boardId: self::BOARD, stages: []),
        ];
    }

    /** @param  array<string, mixed>  $payload */
    private function dlCard(int $id, array $payload): array
    {
        return ['id' => $id, 'payload' => ['dl_number' => '42'] + $payload, 'external_link' => null];
    }

    /** @param  list<array<string, mixed>>  $cards */
    private function fakeBoard(int $boardId, array $cards): void
    {
        Http::fake(function (Request $request) use ($boardId, $cards) {
            return str_contains(urldecode($request->url()), "board_id={$boardId}")
                ? Http::response(['data' => $cards, 'links' => ['next' => null]])
                : Http::response(['data' => [], 'links' => ['next' => null]]);
        });
    }

    /**
     * @param  array<string, WritebackMapping>|null  $mappings
     * @return list<array{severity: Severity, message: string, summary: string, remedy: ?string, detail: ?string}>
     */
    private function findings(?array $mappings = null): array
    {
        $ctx = new CheckContext;
        $ctx->writeback = new WritebackConfig(7, $mappings ?? [
            'owner/repo' => new WritebackMapping(boardId: self::BOARD, stages: []),
        ]);
        $ctx->client = new KanbanClient('https://kanban.test', 'wb-token');

        return array_map(
            fn (Finding $f) => ['severity' => $f->severity, 'message' => $f->message, 'summary' => $f->summary, 'remedy' => $f->remedy, 'detail' => $f->detail],
            $this->findingsOf((new WritebackSourceCoverageCheck), $ctx),
        );
    }

    /** @param  list<array{severity: Severity, message: string, summary: string, remedy: ?string, detail: ?string}>  $findings */
    private function joined(array $findings): string
    {
        return implode("\n", array_column($findings, 'message'));
    }

    /**
     * `boards` of owner/hub names BOARD, so that board serves both repos.
     *
     * @return array<string, WritebackMapping>
     */
    private function boardSharedThroughBoards(): array
    {
        return [
            'owner/repo' => new WritebackMapping(boardId: self::BOARD, stages: []),
            'owner/hub' => new WritebackMapping(boardId: 2, stages: [], boards: [
                self::BOARD => ['stages' => ['merged' => 31], 'started_from_stages' => null, 'unpark_from_stages' => null],
            ]),
        ];
    }

    public function test_a_card_of_a_repo_that_names_the_board_only_in_boards_is_flagged_without_calling_the_repo_unmapped(): void
    {
        $this->fakeBoard(self::BOARD, [$this->dlCard(1, ['pr_url' => 'https://github.com/owner/hub/pull/7'])]);

        $findings = $this->findings($this->boardSharedThroughBoards());

        $this->assertSame([Severity::Warn, Severity::Unvalidated], array_column($findings, 'severity'));
        $this->assertStringContainsString('card 1 (DL 42) on board 8 has source=owner/hub, which names this board only in `boards`', $findings[0]['summary']);
        $this->assertStringContainsString('looks a DL number up only on the `board_id`', (string) $findings[0]['detail']);
        $this->assertNull($findings[0]['remedy']);
        $this->assertStringNotContainsString('matches no repo', $this->joined($findings));
        $this->assertStringNotContainsString('self-move-eligible', $this->joined($findings));
    }

    /** A `pr_url` would not help here, so the card is not told to stamp one. */
    public function test_a_source_less_card_on_a_board_no_repo_has_as_its_board_id_is_flagged_without_the_stamp(): void
    {
        $this->fakeBoard(self::BOARD, [$this->dlCard(1, [])]);

        $findings = $this->findings(['owner/hub' => $this->boardSharedThroughBoards()['owner/hub']]);

        $this->assertSame(Severity::Warn, $findings[1]['severity']);
        $this->assertStringContainsString('card 1 (DL 42) on board 8 has dl_number, but the repos mapped to this board (owner/hub) name it only in `boards`', $findings[1]['summary']);
        $this->assertNull($findings[1]['remedy']);
    }

    public function test_an_unmapped_source_on_a_shared_board_says_which_merge_can_move_the_card(): void
    {
        $this->fakeBoard(self::BOARD, [$this->dlCard(1, ['pr_url' => 'https://github.com/someone/elsewhere/pull/7'])]);

        $message = $this->findings($this->boardSharedThroughBoards())[0]['message'];

        $this->assertStringContainsString('matches no repo mapped to that board (owner/repo, owner/hub)', $message);
        $this->assertStringContainsString('a merge titled `Closes DL-<n>` will not move it; one titled `closes card#<id>` can', $message);
    }

    public function test_a_board_declared_only_through_boards_is_read_and_named_by_its_own_key(): void
    {
        Http::fake(fn () => Http::response(['data' => [], 'links' => ['next' => null]]));

        $findings = $this->findings(['owner/hub' => $this->boardSharedThroughBoards()['owner/hub']]);

        $this->assertCount(2, $findings);
        $this->assertStringContainsString('verify `board_id`', (string) $findings[0]['remedy']);
        $this->assertStringContainsString('board 8 is UNVERIFIED', $findings[1]['message']);
        $this->assertStringContainsString('verify `boards.8`', (string) $findings[1]['remedy']);
    }
}
