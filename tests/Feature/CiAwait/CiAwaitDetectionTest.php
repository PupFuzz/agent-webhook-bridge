<?php

namespace Tests\Feature\CiAwait;

use App\Bridge\CiAwait\CiAwaitService;
use App\Models\CiAwait;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Support\CiAwaitTestCase;

/**
 * A `workflow_run` delivery settles the awaited head once every run a commit started is finished, and
 * sends one `ci_settled` to each waiting seat.
 */
class CiAwaitDetectionTest extends CiAwaitTestCase
{
    public function test_a_completed_run_while_others_are_still_running_emits_nothing(): void
    {
        $this->seedAwait('seat-a');
        $this->fakeGitHub([[$this->runs([['CI', 'completed', 'success'], ['E2E', 'in_progress', null]])]]);

        $this->postRunCompleted(self::SHA)->assertOk();

        $this->assertSentRunsReads(1);
        $this->assertSame([], $this->inbox());
        $this->assertNoChannelPush();
        $await = CiAwait::query()->sole();
        $this->assertNotNull($await->last_read_at);
        $this->assertNull($await->last_error);
    }

    public function test_the_last_run_completing_emits_exactly_one_ci_settled_to_each_awaiting_seat_and_forgets_the_awaits(): void
    {
        $this->seedAwait('seat-a', pr: 12);
        $this->seedAwait('seat-b');
        $this->fakeGitHub([[$this->runs([['CI', 'completed', 'success'], ['E2E', 'completed', 'failure']])]]);

        $this->postRunCompleted(self::SHA)->assertOk();

        $this->assertSentRunsReads(1);
        $this->assertSame(0, CiAwait::query()->count());
        $lines = $this->inbox();
        $this->assertCount(2, $lines);
        $a = collect($lines)->firstWhere('agent', 'seat-a');
        $this->assertEquals([
            'authored_push' => true,
            'kind' => 'ci_settled',
            'subject_id' => 'ci:octo/widgets@'.self::SHA,
            'provider' => 'bridge',
            'actor' => ['id' => null, 'name' => null, 'is_known_agent' => false],
            'summary' => "CI settled on octo/widgets@0123456789ab (PR #12): RED — E2E → failure (https://github.com/octo/widgets/actions/runs/2). Run-level only: ci-read stays the authoritative verdict (it reads jobs and the branch's required checks).",
            'payload' => [
                'repo' => self::REPO,
                'head_sha' => self::SHA,
                'pr' => 12,
                'replaced_by' => null,
                'basis' => 'github_read',
                'runs' => [
                    ['workflow' => 'CI', 'conclusion' => 'success', 'html_url' => 'https://github.com/octo/widgets/actions/runs/1', 'superseded' => false],
                    ['workflow' => 'E2E', 'conclusion' => 'failure', 'html_url' => 'https://github.com/octo/widgets/actions/runs/2', 'superseded' => false],
                ],
                'all_terminal' => true,
                'runs_verdict' => 'red',
                'non_success_runs' => [['workflow' => 'E2E', 'conclusion' => 'failure', 'html_url' => 'https://github.com/octo/widgets/actions/runs/2']],
                'measured_at' => '2026-10-03T10:00:00.000Z',
                'source' => 'wait',
            ],
        ], array_diff_key($a, ['id' => 1, 'ts' => 1, 'agent' => 1]));
        $this->assertChannelPushes(['seat-a' => ['ci_settled'], 'seat-b' => ['ci_settled']]);
    }

    public function test_two_concurrent_last_completions_emit_exactly_once(): void
    {
        $this->seedAwait('seat-a');
        $service = $this->app->make(CiAwaitService::class);
        $reentered = false;
        // The FIRST evaluation's read is where the second evaluation runs to completion: the first
        // has already loaded the await, exactly as a second FPM worker would have, and only the
        // claim stands between it and a second emit.
        Http::fake([
            self::RUNS_URL => function () use ($service, &$reentered) {
                if (! $reentered) {
                    $reentered = true;
                    $service->onWorkflowRunCompleted(self::REPO, self::SHA);
                }

                return Http::response($this->runs([['CI', 'completed', 'success']]));
            },
            '127.0.0.1:*' => Http::response('ok', 200),
        ]);

        $service->onWorkflowRunCompleted(self::REPO, self::SHA);

        $this->assertTrue($reentered, 'the interleaving never happened, so this measured nothing');
        $this->assertSentRunsReads(2);
        $this->assertSame(['ci_settled'], array_column($this->inbox(), 'kind'));
        $this->assertChannelPushes(['seat-a' => ['ci_settled']]);
    }

    public function test_an_unawaited_head_makes_no_read(): void
    {
        $this->seedAwait('seat-a', sha: self::OTHER_SHA);
        Http::fake();

        $this->postRunCompleted(self::SHA)->assertOk();

        Http::assertNothingSent();
        $this->assertSame(1, CiAwait::query()->count());
    }

    public function test_a_run_that_is_not_completed_is_not_evaluated(): void
    {
        $this->seedAwait('seat-a');
        Http::fake();

        $this->postWorkflowRun('in_progress', self::SHA)->assertOk();

        Http::assertNothingSent();
    }

    public function test_the_run_list_is_read_to_its_last_page(): void
    {
        $this->seedAwait('seat-a');
        $page1 = array_fill(0, 100, ['CI', 'completed', 'success']);
        $this->fakeGitHub([[$this->runs($page1, total: 101), $this->runs([['Late', 'in_progress', null]], total: 101, firstId: 101), $this->runs($page1, total: 101)]]);

        $this->postRunCompleted(self::SHA)->assertOk();

        $this->assertSame([], $this->inbox(), 'the one unfinished run is on page 2, and it must hold the settle');
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), '/actions/runs') && (string) $r['page'] === '2' && $r['head_sha'] === self::SHA);
    }

    public function test_a_settle_spanning_two_pages_carries_every_run(): void
    {
        $this->seedAwait('seat-a');
        $page1 = array_fill(0, 100, ['CI', 'completed', 'success']);
        $this->fakeGitHub([[$this->runs($page1, total: 101), $this->runs([['Late', 'completed', 'cancelled']], total: 101, firstId: 101), $this->runs($page1, total: 101)]]);

        $this->postRunCompleted(self::SHA)->assertOk();

        $this->assertSentRunsReads(3);
        $lines = $this->inbox();
        $this->assertCount(1, $lines);
        $this->assertCount(101, $lines[0]['payload']['runs']);
        $this->assertSame('cancelled', $lines[0]['payload']['runs'][100]['conclusion']);
    }

    /**
     * The row's own times do not move when a read is recorded on it. ⚠ SQLite cannot fail this: the
     * hazard is MariaDB's implicit `ON UPDATE CURRENT_TIMESTAMP` on a TIMESTAMP column declared
     * without a default (the `ci_awaits` migration says why), which only the MariaDB CI legs run.
     */
    public function test_recording_a_read_moves_neither_the_registration_time_nor_the_expiry(): void
    {
        $this->seedAwait('seat-a');
        $before = CiAwait::query()->sole();
        $this->fakeGitHub([[$this->runs([['CI', 'in_progress', null]])]]);

        Carbon::setTestNow('2026-10-03T10:05:00.000Z');
        $this->app->make(CiAwaitService::class)->onWorkflowRunCompleted(self::REPO, self::SHA);

        $after = CiAwait::query()->sole();
        $this->assertNotNull($after->last_read_at, 'the read was not recorded, so this measured nothing');
        $this->assertSame($before->expires_at->toIso8601String(), $after->expires_at->toIso8601String());
        $this->assertSame($before->created_at->toIso8601String(), $after->created_at->toIso8601String());
    }

    public function test_the_delivered_run_counts_as_completed_where_the_list_still_says_in_progress(): void
    {
        $this->seedAwait('seat-a');
        $this->fakeGitHub([[$this->runs([['CI', 'completed', 'success'], ['E2E', 'in_progress', null]])]]);

        $this->postRunCompleted(self::SHA, runId: 2, conclusion: 'failure')->assertOk();

        $lines = $this->inbox();
        $this->assertSame(['ci_settled'], array_column($lines, 'kind'));
        $this->assertSame(['success', 'failure'], array_column($lines[0]['payload']['runs'], 'conclusion'));
    }

    /** A delivery for attempt 1 must not finish attempt 2 of the same run. */
    public function test_a_delivery_for_an_earlier_attempt_does_not_complete_a_re_run(): void
    {
        $this->seedAwait('seat-a');
        $this->fakeGitHub([[$this->runs([['CI', 'completed', 'success'], ['E2E', 'in_progress', null, 2]])]]);

        $this->postRunCompleted(self::SHA, runId: 2, conclusion: 'failure', attempt: 1)->assertOk();

        $this->assertSame([], $this->inbox(), 'the list shows attempt 2 still running; the delivery is for attempt 1');
        $this->assertSame(1, CiAwait::query()->count());
    }

    public function test_a_delivery_for_a_later_attempt_than_the_list_shows_is_overlaid(): void
    {
        $this->seedAwait('seat-a');
        $this->fakeGitHub([[$this->runs([['CI', 'completed', 'success'], ['E2E', 'in_progress', null, 1]])]]);

        $this->postRunCompleted(self::SHA, runId: 2, conclusion: 'success', attempt: 2)->assertOk();

        $this->assertSame(['ci_settled'], array_column($this->inbox(), 'kind'));
    }

    /** A nightly run still going on the awaited head is not this commit's CI and holds nothing open. */
    public function test_a_scheduled_run_still_in_progress_does_not_hold_the_settle(): void
    {
        $this->fakeGitHub([[$this->runs([['CI', 'completed', 'success', 1, 1, 'push'], ['Nightly', 'in_progress', null, 1, 2, 'schedule']])]]);

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertSame('settled', $out->body()['result']['state'], json_encode($out->body()) ?: '');
        $lines = $this->inbox();
        $this->assertSame(['ci_settled'], array_column($lines, 'kind'));
        $this->assertSame('green', $lines[0]['payload']['runs_verdict']);
        $this->assertSame(['CI'], array_column($lines[0]['payload']['runs'], 'workflow'), 'a run no commit started is not listed');
    }

    /** A scheduled audit can fail for a reason the awaited commit did not cause, so its wait is not red. */
    public function test_scheduled_and_dispatched_failures_do_not_turn_the_verdict_red(): void
    {
        $this->seedAwait('seat-a');
        $this->fakeGitHub([[$this->runs([
            ['CI', 'completed', 'success', 1, 1, 'pull_request'],
            ['Security', 'completed', 'failure', 1, 2, 'schedule'],
            ['Matrix', 'completed', 'failure', 1, 3, 'workflow_dispatch'],
        ])]]);

        $this->postRunCompleted(self::SHA)->assertOk();

        $lines = $this->inbox();
        $this->assertSame(['ci_settled'], array_column($lines, 'kind'));
        $this->assertSame('green', $lines[0]['payload']['runs_verdict']);
        $this->assertSame([], $lines[0]['payload']['non_success_runs']);
        $this->assertStringContainsString('2 run(s) no commit started (not push or pull_request) not counted', $lines[0]['summary']);
    }

    /**
     * No run a commit started is no CI of this commit's yet — the same as a head with no runs at
     * all, which keeps waiting (the overdue cue, then the expiry, end it).
     */
    public function test_a_head_whose_only_runs_are_scheduled_or_dispatched_keeps_waiting(): void
    {
        $this->fakeGitHub([[$this->runs([['Security', 'completed', 'failure', 1, 1, 'schedule'], ['Matrix', 'completed', 'success', 1, 2, 'workflow_dispatch']])]]);

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertSame('waiting', $out->body()['result']['state']);
        $this->assertSame(0, $out->body()['result']['runs_total'], 'runs_total counts the runs the settle counts');
        $this->assertSame(1, CiAwait::query()->count());
        $this->assertSame([], $this->inbox());
    }

    /**
     * One workflow on `push` AND `schedule`: the nightly run is the newer
     * run of the workflow on main's tip. It must not supersede the push run that judged the commit —
     * the commit's own failure still turns the wait red.
     */
    public function test_a_commit_runs_failure_is_red_though_a_newer_scheduled_run_of_its_workflow_passed(): void
    {
        $this->fakeGitHub([[$this->runs([
            ['Security', 'completed', 'failure', 1, 1, 'push'],
            ['CI', 'completed', 'success', 1, 2, 'pull_request'],
            ['Security', 'completed', 'success', 1, 3, 'schedule'],
        ])]]);

        $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $lines = $this->inbox();
        $this->assertSame(['ci_settled'], array_column($lines, 'kind'));
        $this->assertSame('red', $lines[0]['payload']['runs_verdict']);
        $this->assertEquals([['workflow' => 'Security', 'conclusion' => 'failure', 'html_url' => 'https://github.com/octo/widgets/actions/runs/1']], $lines[0]['payload']['non_success_runs']);
    }

    /** The delivered run carries its event: a scheduled failure the list does not show yet is not counted either. */
    public function test_a_delivered_scheduled_run_the_list_does_not_carry_yet_is_not_counted(): void
    {
        $this->seedAwait('seat-a');
        $this->fakeGitHub([[$this->runs([['CI', 'completed', 'success', 1, 1, 'push']])]]);

        $this->postRunCompleted(self::SHA, runId: 7, conclusion: 'failure', event: 'schedule')->assertOk();

        $lines = $this->inbox();
        $this->assertSame(['ci_settled'], array_column($lines, 'kind'));
        $this->assertSame('green', $lines[0]['payload']['runs_verdict']);
        $this->assertCount(1, $lines[0]['payload']['runs']);
    }
}
