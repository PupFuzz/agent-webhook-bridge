<?php

namespace Tests\Feature\CiAwait;

use App\Models\CiAwait;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Support\CiAwaitTestCase;

/**
 * A GitHub read that fails settles nothing: the await is kept with the error, and read again.
 */
class CiAwaitReadFailureTest extends CiAwaitTestCase
{
    public function test_a_failed_read_keeps_the_await_emits_nothing_and_is_retried(): void
    {
        $this->seedAwait('seat-a');
        Http::fake([
            self::RUNS_URL => Http::sequence()
                ->push(['message' => 'API rate limit exceeded'], 403, ['X-RateLimit-Remaining' => '0'])
                ->push($this->runs([['CI', 'completed', 'success']])),
            '127.0.0.1:*' => Http::response('ok', 200),
        ]);

        $this->postRunCompleted(self::SHA)->assertOk();

        $await = CiAwait::query()->sole();
        $this->assertSame('GitHub answered HTTP 403 to the workflow-run read (rate limited)', $await->last_error);
        $this->assertSame([], $this->inbox());
        $this->assertNoChannelPush();

        Carbon::setTestNow('2026-10-03T10:05:00.000Z');
        $this->runSweep();

        $this->assertSame(0, CiAwait::query()->count());
        $this->assertSame(['ci_settled'], array_column($this->inbox(), 'kind'));
    }

    public function test_a_read_that_never_answers_ends_in_ci_await_expired_carrying_the_last_error(): void
    {
        $this->seedAwait('seat-a');
        Http::fake([
            self::RUNS_URL => Http::response(['message' => 'boom'], 502),
            '127.0.0.1:*' => Http::response('ok', 200),
        ]);
        $this->postRunCompleted(self::SHA)->assertOk();

        Carbon::setTestNow('2026-10-03T16:00:01.000Z');
        $this->runSweep();

        $lines = $this->inbox();
        $this->assertSame(['ci_await_expired'], array_column($lines, 'kind'));
        $this->assertSame('GitHub answered HTTP 502 to the workflow-run read', $lines[0]['payload']['last_error']);
        $this->assertSame(0, CiAwait::query()->count());
    }

    public function test_a_200_whose_body_is_not_a_run_list_is_a_failed_read_not_a_settle(): void
    {
        $this->seedAwait('seat-a');
        Http::fake([self::RUNS_URL => Http::response(['workflow_runs' => 'nope']), '127.0.0.1:*' => Http::response('ok', 200)]);

        $this->postRunCompleted(self::SHA)->assertOk();

        $this->assertStringContainsString('is not a run list with a total_count', (string) CiAwait::query()->sole()->last_error);
        $this->assertSame([], $this->inbox());
    }

    public function test_a_run_list_that_does_not_end_within_the_page_bound_is_a_failed_read(): void
    {
        $this->seedAwait('seat-a');
        Http::fake([self::RUNS_URL => Http::response($this->runs(array_fill(0, 100, ['CI', 'completed', 'success']), total: 5000)), '127.0.0.1:*' => Http::response('ok', 200)]);

        $this->postRunCompleted(self::SHA)->assertOk();

        $this->assertSentRunsReads(10);
        $this->assertStringContainsString('did not end within 10 pages', (string) CiAwait::query()->sole()->last_error);
        $this->assertSame([], $this->inbox());
    }

    public function test_a_registration_whose_read_is_rate_limited_by_a_403_is_stored_and_waits(): void
    {
        Http::fake([self::RUNS_URL => Http::response(['message' => 'API rate limit exceeded'], 403, ['X-RateLimit-Remaining' => '0']), '127.0.0.1:*' => Http::response('ok', 200)]);

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertTrue($out->ok, json_encode($out->body()) ?: '');
        $this->assertSame(1, CiAwait::query()->count());
        $this->assertSame([], $this->inbox());
    }

    public function test_a_registration_whose_read_answers_5xx_is_stored_and_waits(): void
    {
        Http::fake([self::RUNS_URL => Http::response(['message' => 'boom'], 503), '127.0.0.1:*' => Http::response('ok', 200)]);

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertTrue($out->ok, json_encode($out->body()) ?: '');
        $this->assertSame(1, CiAwait::query()->count());
        $this->assertSame([], $this->inbox());
    }
}
