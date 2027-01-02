<?php

namespace Tests\Feature\Writeback;

use App\Bridge\Support\ForeignText;
use App\Bridge\Writeback\GitHubReadClient;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * GitHubReadClient — the read-only GitHub PR-state client (bridge:reconcile).
 * Token resolution lives in GitHubTokenResolver (see GitHubTokenResolverTest); the
 * client is constructed with an already-resolved token, so these tests cover only
 * the request shape (auth header, UA, endpoint) and the PR-state parsing.
 */
class GitHubReadClientTest extends TestCase
{
    public function test_get_pull_parses_state_and_sends_auth_and_ua(): void
    {
        Http::fake(['https://api.github.com/*' => Http::response([
            'state' => 'closed', 'merged' => true, 'base' => ['ref' => 'main'], 'html_url' => 'https://github.com/o/r/pull/7',
            'merge_commit_sha' => 'abc123def456', 'head' => ['ref' => 'card-4811-widget'], 'title' => 'work, follows card#4811',
        ])]);

        $pr = (new GitHubReadClient('ghp_x'))->getPull('o/r', 7);

        $this->assertSame('closed', $pr['state']);
        $this->assertTrue($pr['merged']);
        $this->assertSame('main', $pr['base_ref']);
        // The two CLOSURE surfaces (card#7348 — DL-305 the title, DL-308 the head ref).
        // The reconciler must read the same two fields the event path reads off the
        // webhook body, and this is the only place that knows the GitHub response shape.
        // ⛔ AND THEY LEAVE AS `ForeignText`, NOT AS `string` (card#9200): they are the two
        // fields on this projection a STRANGER chooses, so an interpolation of either is a
        // phpstan error and a runtime `Error` rather than a line on root's terminal.
        // `ForeignTextTest` owns that pair of properties; asserted here is only that the
        // door hands back the type, with the bytes intact for the matchers.
        $this->assertInstanceOf(ForeignText::class, $pr['title']);
        $this->assertInstanceOf(ForeignText::class, $pr['head_ref']);
        $this->assertSame('work, follows card#4811', $pr['title']->rawForMatching());
        $this->assertSame('card-4811-widget', $pr['head_ref']->rawForMatching());
        $this->assertSame('https://github.com/o/r/pull/7', $pr['html_url']);
        $this->assertSame('abc123def456', $pr['merge_commit_sha']);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.github.com/repos/o/r/pulls/7'
            && $r->hasHeader('Authorization', 'Bearer ghp_x')
            && $r->hasHeader('User-Agent', 'agent-webhook-bridge'));
    }

    /**
     * ⭐ ALSO THE QUIET HALF OF THE card#8787 PAIR (see the loud twin below). An HONEST
     * `merged: false` says something true about the PR, so it gets no line — the whole value
     * of the new one is that it fires on a body that said nothing, and a warning here would
     * train an operator to ignore it.
     */
    public function test_get_pull_defaults_merge_commit_sha_to_empty_when_absent(): void
    {
        Log::shouldReceive('warning')->never();
        Http::fake(['https://api.github.com/*' => Http::response([
            'state' => 'open', 'merged' => false, 'base' => ['ref' => 'dev'], 'html_url' => 'https://github.com/o/r/pull/8',
        ])]);

        $pr = (new GitHubReadClient('ghp_x'))->getPull('o/r', 8);

        $this->assertFalse($pr['merged']);
        $this->assertSame('', $pr['merge_commit_sha']);
        // An absent head/title reads as '' — which names no card and carries no closing
        // form, so a malformed response withholds a move rather than authorizing one on a
        // field nobody sent. The SAFE direction, asserted rather than assumed.
        $this->assertSame('', $pr['head_ref']->rawForMatching());
        $this->assertSame('', $pr['title']->rawForMatching());
    }

    public function test_issue_comment_prefix_read_matches_a_comment_that_starts_with_it_not_one_that_quotes_it(): void
    {
        Http::fake(['https://api.github.com/*' => Http::response([
            ['body' => 'quoting <!-- m --> in passing'],
            ['body' => "<!-- m -->\nthe real one"],
        ])]);

        $this->assertTrue((new GitHubReadClient('ghp_x'))->hasIssueCommentStartingWith('o/r', 7, '<!-- m -->'));

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.github.com/repos/o/r/issues/7/comments?per_page=100&page=1'
            && $r->hasHeader('Authorization', 'Bearer ghp_x'));
    }

    public function test_issue_comment_prefix_read_answers_false_only_on_an_exhausted_readable_list(): void
    {
        Log::shouldReceive('warning')->never();
        Http::fake(['https://api.github.com/*' => Http::response([['body' => 'quoting <!-- m --> in passing']])]);

        $this->assertFalse((new GitHubReadClient('ghp_x'))->hasIssueCommentStartingWith('o/r', 7, '<!-- m -->'));
    }

    public function test_issue_comment_prefix_read_is_unknown_at_the_page_bound_not_absent(): void
    {
        Http::fake(['https://api.github.com/*' => Http::response(array_fill(0, 100, ['body' => 'unrelated']))]);

        $this->assertNull((new GitHubReadClient('ghp_x'))->hasIssueCommentStartingWith('o/r', 7, '<!-- m -->'));
        Http::assertSentCount(10);
    }

    public function test_issue_comment_prefix_read_is_unknown_on_an_unreadable_body_or_entry(): void
    {
        Log::shouldReceive('warning')->twice()->withArgs(fn (string $m) => str_contains($m, 'comment-list read for o/r#7') && str_contains($m, 'UNKNOWN, not false'));
        Http::fakeSequence('https://api.github.com/*')
            ->push(['message' => 'a proxy answered'])
            ->push([['user' => ['login' => 'x']]]);
        $client = new GitHubReadClient('ghp_x');

        $this->assertNull($client->hasIssueCommentStartingWith('o/r', 7, '<!-- m -->'));
        $this->assertNull($client->hasIssueCommentStartingWith('o/r', 7, '<!-- m -->'));
    }

    public function test_compare_status_reads_status_and_builds_the_triple_dot_range(): void
    {
        Http::fake(['https://api.github.com/*' => Http::response([
            'status' => 'ahead', 'ahead_by' => 3, 'behind_by' => 0, 'commits' => [],
        ])]);

        $status = (new GitHubReadClient('ghp_c'))->compareStatus('o/r', 'deadbeef', 'main');

        $this->assertSame('ahead', $status);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.github.com/repos/o/r/compare/deadbeef...main'
            && $r->hasHeader('Authorization', 'Bearer ghp_c')
            && $r->hasHeader('User-Agent', 'agent-webhook-bridge'));
    }

    /**
     * card#8787 — THE PAIR IS THE TEST, NOT EITHER HALF. This leg and its twin above drive
     * `getPull` with the same arguments and both project a falsy `merged`; the only things that
     * separate them are the null and the log line. Lose either and "GitHub answered a body this
     * projection could not read" collapses back into "the PR is not merged yet", which is the
     * 15-day silent no-op this card exists to end.
     */
    public function test_get_pull_names_a_body_that_carries_no_merged_flag_and_projects_null_not_false(): void
    {
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $m, array $c) => str_contains($m, 'carries no readable `merged` flag')
                && str_contains($m, 'the pull read for o/r#8')
                && str_contains($m, "GitHub's response shape may have changed")
                && $c['repo'] === 'o/r' && $c['pr'] === 8 && $c['read'] === 'get-pull');
        Http::fake(['https://api.github.com/*' => Http::response([
            'state' => 'closed', 'base' => ['ref' => 'dev'], 'html_url' => 'https://github.com/o/r/pull/8',
        ])]);

        $pr = (new GitHubReadClient('ghp_x'))->getPull('o/r', 8);

        // NULL, not false — the third fact, previously unsayable. Every consumer's falsy test
        // reads it exactly as it read the collapsed false, so nothing any caller decides moves.
        $this->assertNull($pr['merged']);
        $this->assertFalse((bool) $pr['merged']);
    }

    /**
     * A PRESENT-but-not-boolean `merged` is the same unreadable body, not a truthy merge: the
     * predicate is the TYPE, not the key, so a shape change that starts sending `"true"` cannot
     * walk through the guard the absent key trips.
     */
    public function test_get_pull_treats_a_non_boolean_merged_as_unreadable(): void
    {
        Log::shouldReceive('warning')->once()->withArgs(fn (string $m) => str_contains($m, 'carries no readable `merged` flag'));
        Http::fake(['https://api.github.com/*' => Http::response(['state' => 'closed', 'merged' => 'true'])]);

        $this->assertNull((new GitHubReadClient('ghp_x'))->getPull('o/r', 8)['merged']);
    }

    public function test_compare_status_defaults_to_empty_when_absent(): void
    {
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $m, array $c) => str_contains($m, 'carries no readable `status`')
                && str_contains($m, 'the compare read for o/r sha...main')
                && str_contains($m, "GitHub's response shape may have changed")
                && $c['repo'] === 'o/r' && $c['base'] === 'sha' && $c['head'] === 'main' && $c['read'] === 'compare');
        Http::fake(['https://api.github.com/*' => Http::response(['ahead_by' => 0])]);

        $this->assertSame('', (new GitHubReadClient('ghp_c'))->compareStatus('o/r', 'sha', 'main'));
    }

    /**
     * The quiet half of that pair: `diverged` is a real answer about a real sha, and the caller
     * acts on it as a normal negative. A line here would make the degraded read indistinguishable
     * from the dominant everyday case, which is the defect, not the fix.
     */
    public function test_compare_status_is_quiet_on_a_genuine_not_reachable_answer(): void
    {
        Log::shouldReceive('warning')->never();
        Http::fake(['https://api.github.com/*' => Http::response(['status' => 'diverged'])]);

        $this->assertSame('diverged', (new GitHubReadClient('ghp_c'))->compareStatus('o/r', 'sha', 'main'));
    }

    public function test_compare_status_throws_on_404_unknown_sha(): void
    {
        Http::fake(['https://api.github.com/*' => Http::response(['message' => 'Not Found'], 404)]);

        $this->expectException(RequestException::class);
        (new GitHubReadClient('ghp_c'))->compareStatus('o/r', 'nope', 'main');
    }

    public function test_probe_repo_sends_auth_and_ua(): void
    {
        Http::fake(['https://api.github.com/*' => Http::response(['full_name' => 'o/r'])]);

        (new GitHubReadClient('ghp_probe'))->probeRepo('o/r');

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.github.com/repos/o/r'
            && $r->hasHeader('Authorization', 'Bearer ghp_probe'));
    }

    public function test_get_pull_throws_on_404(): void
    {
        Http::fake(['https://api.github.com/*' => Http::response(['message' => 'Not Found'], 404)]);

        $this->expectException(RequestException::class);
        (new GitHubReadClient('ghp_x'))->getPull('o/r', 999);
    }

    // --- card#9850 / DL-404: the merged-pull-request sample the exposure audit reads. ---

    /**
     * The sample keeps ONLY the pull requests that actually merged, and hands back the two
     * surfaces a card citation can live on. A closed-unmerged PR carries a card token just as
     * often as a merged one and says nothing about work that shipped, so including it would
     * report exposure for a repo whose merged history cites nothing off-board.
     */
    public function test_recently_merged_pull_requests_keeps_only_merged_rows_and_both_citation_surfaces(): void
    {
        Http::fake(['https://api.github.com/*' => Http::response([
            ['number' => 11, 'merged_at' => '2026-09-03T00:00:00Z', 'title' => 'feat (closes card#900)', 'head' => ['ref' => 'feat/card-900-x']],
            ['number' => 12, 'merged_at' => null, 'title' => 'abandoned (card#901)', 'head' => ['ref' => 'feat/card-901-y']],
            ['number' => 13, 'merged_at' => '2026-09-02T00:00:00Z', 'title' => 'chore', 'head' => ['ref' => 'chore/z']],
        ])]);

        $pulls = (new GitHubReadClient('ghp_x'))->recentlyMergedPullRequests('o/r', 50);

        $this->assertSame([11, 13], array_column($pulls, 'number'));
        $this->assertSame('feat (closes card#900)', $pulls[0]['title']->rawForMatching());
        $this->assertSame('feat/card-900-x', $pulls[0]['head_ref']->rawForMatching());
        $this->assertInstanceOf(ForeignText::class, $pulls[0]['title'],
            'the title and head ref are chosen by a STRANGER, so they leave as ForeignText like every other '
            .'author-controlled projection on this client (card#9200)');
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.github.com/repos/o/r/pulls?')
            && str_contains($r->url(), 'state=closed')
            && str_contains($r->url(), 'per_page=50')
            && $r->hasHeader('Authorization', 'Bearer ghp_x'));
    }

    /**
     * ⛔ AN UNREADABLE 200 IS NOT AN EMPTY REPO. A body that is not a list of pull requests
     * yields no rows AND says so, because the consumer's whole question is "does this repo
     * cite cards off its declared boards?" — and a silent empty there reads as "no, it does
     * not", which is a clean bill issued over a read that failed.
     */
    public function test_an_unreadable_list_body_reports_rather_than_answering_an_empty_history(): void
    {
        Log::spy();
        Http::fake(['https://api.github.com/*' => Http::response(['message' => 'something else entirely'])]);

        $this->assertSame([], (new GitHubReadClient('ghp_x'))->recentlyMergedPullRequests('o/r', 50));

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $msg) => str_contains($msg, 'is not a list of pull requests')
                && str_contains($msg, 'UNMEASURED, not empty'),
        );
    }

    /** Answers `/pulls` from `$total` merged pull requests numbered from 1, capping `per_page` at 100 as GitHub does. */
    private static function fakePullHistory(int $total): void
    {
        Http::fake(function (Request $r) use ($total) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
            $size = min((int) $query['per_page'], 100);
            $numbers = array_slice($total === 0 ? [] : range(1, $total), ((int) ($query['page'] ?? 1) - 1) * $size, $size);

            return Http::response(array_map(self::mergedPull(...), $numbers));
        });
    }

    /** @return array<string, mixed> */
    private static function mergedPull(int $number): array
    {
        return ['number' => $number, 'merged_at' => '2026-09-03T00:00:00Z', 'title' => "pr {$number}", 'head' => ['ref' => "b-{$number}"]];
    }

    #[DataProvider('pullSamples')]
    public function test_recently_merged_pull_requests_reads_as_many_as_asked_for(int $total, int $limit, int $expected, int $requests): void
    {
        self::fakePullHistory($total);

        $pulls = (new GitHubReadClient('ghp_x'))->recentlyMergedPullRequests('o/r', $limit);

        $this->assertSame($expected === 0 ? [] : range(1, $expected), array_column($pulls, 'number'));
        Http::assertSentCount($requests);
    }

    /** @return array<string, array{int, int, int, int}> total, limit, rows expected, requests expected */
    public static function pullSamples(): array
    {
        return [
            'three full pages' => [500, 300, 300, 3],
            'a limit inside a page' => [500, 250, 250, 3],
            'a history shorter than the limit' => [130, 300, 130, 2],
            'one page' => [500, 50, 50, 1],
            'no pull requests' => [0, 300, 0, 1],
        ];
    }

    public function test_a_pull_request_that_moves_to_the_next_page_during_the_read_is_returned_once(): void
    {
        Http::fake(['https://api.github.com/*' => Http::sequence()
            ->push(array_map(self::mergedPull(...), range(1, 100)))
            ->push(array_map(self::mergedPull(...), range(100, 150)))]);

        $pulls = (new GitHubReadClient('ghp_x'))->recentlyMergedPullRequests('o/r', 200);

        $this->assertSame(range(1, 150), array_column($pulls, 'number'));
    }

    public function test_an_unreadable_later_page_keeps_the_pages_before_it_and_reports(): void
    {
        Log::spy();
        Http::fake(['https://api.github.com/*' => Http::sequence()
            ->push(array_map(self::mergedPull(...), range(1, 100)))
            ->push(['message' => 'something else entirely'])]);

        $pulls = (new GitHubReadClient('ghp_x'))->recentlyMergedPullRequests('o/r', 300);

        $this->assertSame(range(1, 100), array_column($pulls, 'number'));
        Http::assertSentCount(2);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $msg, array $context): bool => str_contains($msg, 'page 2 of') && $context['page'] === 2,
        );
    }

    public function test_recently_merged_pull_requests_throws_on_404(): void
    {
        Http::fake(['https://api.github.com/*' => Http::response(['message' => 'Not Found'], 404)]);

        $this->expectException(RequestException::class);
        (new GitHubReadClient('ghp_x'))->recentlyMergedPullRequests('o/r', 50);
    }
    // ---- a run's jobs (card#12072) ------------------------------------------------------

    /** @return list<array<string, mixed>> `$n` jobs numbered from `$from` */
    private static function jobs(int $from, int $n, string $status = 'completed'): array
    {
        return array_map(static fn (int $i): array => ['id' => $i, 'name' => "job-{$i}", 'status' => $status], range($from, $from + $n - 1));
    }

    public function test_a_runs_jobs_are_read_to_the_last_page_of_its_latest_attempt(): void
    {
        Http::fake(['https://api.github.com/repos/o/r/actions/runs/5/jobs*' => Http::sequence()
            ->push(['total_count' => 101, 'jobs' => self::jobs(1, 100)])
            ->push(['total_count' => 101, 'jobs' => self::jobs(101, 1, 'in_progress')])
            ->push(['total_count' => 101, 'jobs' => self::jobs(1, 100)])]);

        $jobs = (new GitHubReadClient('ghp_x'))->workflowJobsForRun('o/r', 5);

        $this->assertCount(101, $jobs);
        $this->assertSame(['id' => 101, 'name' => 'job-101', 'status' => 'in_progress'], $jobs[100]);
        Http::assertSent(fn (Request $r): bool => (string) $r['page'] === '2' && ! isset($r['filter']));
        $this->assertCount(2, Http::recorded(fn (Request $r): bool => (string) $r['page'] === '1'), 'a walk of more than one page reads page 1 again (card#12088)');
    }

    public function test_job_pages_that_do_not_add_up_to_their_total_are_a_failed_read(): void
    {
        Http::fake(['https://api.github.com/*' => Http::response(['total_count' => 2, 'jobs' => self::jobs(1, 1)])]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('reported total_count 2 and its pages carried 1 distinct job(s)');
        (new GitHubReadClient('ghp_x'))->workflowJobsForRun('o/r', 5);
    }

    public function test_job_pages_whose_total_changes_between_pages_are_a_failed_read(): void
    {
        Http::fake(['https://api.github.com/*' => Http::sequence()
            ->push(['total_count' => 101, 'jobs' => self::jobs(1, 100)])
            ->push(['total_count' => 102, 'jobs' => self::jobs(101, 2)])]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('changed while it was being read');
        (new GitHubReadClient('ghp_x'))->workflowJobsForRun('o/r', 5);
    }

    /**
     * card#12088: a run of more than 100 jobs re-run between the page-1 and page-2 reads. GitHub's
     * default `filter=latest` then answers page 2 from the new attempt, whose job count and therefore
     * `total_count` match the old one, so the per-page total and the distinct count both hold while
     * page 1's rows are the OLD attempt's — all finished, where the new attempt's page 1 still runs.
     * Only reading page 1 again tells the two apart.
     */
    public function test_a_run_re_run_between_job_pages_is_a_failed_read_not_a_mix_of_two_attempts(): void
    {
        Http::fake(['https://api.github.com/*' => Http::sequence()
            ->push(['total_count' => 150, 'jobs' => self::jobs(1, 100)])
            ->push(['total_count' => 150, 'jobs' => self::jobs(251, 50)])
            ->push(['total_count' => 150, 'jobs' => self::jobs(151, 100, 'in_progress')])]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('page 1, read again after the last page, no longer lists the same jobs');
        (new GitHubReadClient('ghp_x'))->workflowJobsForRun('o/r', 5);
    }

    public function test_a_job_with_no_readable_status_is_a_failed_read(): void
    {
        Http::fake(['https://api.github.com/*' => Http::response(['total_count' => 1, 'jobs' => [['id' => 1, 'name' => 'x']]])]);

        $this->expectException(\UnexpectedValueException::class);
        (new GitHubReadClient('ghp_x'))->workflowJobsForRun('o/r', 5);
    }
}
