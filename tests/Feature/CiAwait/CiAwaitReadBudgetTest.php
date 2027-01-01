<?php

namespace Tests\Feature\CiAwait;

use App\Models\CiAwait;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Tests\Support\CiAwaitTestCase;

/**
 * When GitHub is not read: a seat's hourly budget, the cooldown after another read of the head, and a
 * rate limit until its reset.
 */
class CiAwaitReadBudgetTest extends CiAwaitTestCase
{
    /**
     * A seat that loops register/cancel spends no GitHub quota past its
     * budget. The cooldown cannot stop it — it keys on stored rows, and cancel deletes the row —
     * so the per-seat bound does, and it STORES the await rather than refusing it.
     */
    public function test_a_register_cancel_loop_past_the_seat_budget_is_stored_and_not_read(): void
    {
        config(['bridge.ci_await.seat_reads_per_hour' => 1]);
        $this->fakeGitHub([[$this->runs([['CI', 'in_progress', null]])]]);

        $openedAt = Carbon::now()->getTimestamp();
        $first = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);
        $this->assertTrue($first->ok);
        $this->assertArrayNotHasKey('read_skipped', $first->body()['result']);
        $this->callTool('seat-a', 'ci_await_cancel', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $again = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertTrue($again->ok, json_encode($again->body()) ?: '');
        $result = $again->body()['result'];
        $this->assertSame('waiting', $result['state']);
        $this->assertSame('seat_read_limited', $result['read_skipped']);
        // The window is an hour, opened by the first counted read: the budget frees about an hour
        // after it, not seconds later.
        $freesIn = Carbon::parse($result['retry_not_before'])->getTimestamp() - $openedAt;
        $this->assertGreaterThanOrEqual(3590, $freesIn, (string) $result['retry_not_before']);
        $this->assertLessThanOrEqual(3600, $freesIn, (string) $result['retry_not_before']);
        $this->assertSame(1, CiAwait::query()->count(), 'the await is stored, never refused');
        $this->assertNull(CiAwait::query()->firstOrFail()->retry_not_before, 'the seat budget is never written to the head');
        $this->assertSentRunsReads(1);
    }

    public function test_fresh_shas_past_the_seat_budget_are_stored_and_not_read_and_another_seat_is_unaffected(): void
    {
        config(['bridge.ci_await.seat_reads_per_hour' => 1]);
        $this->fakeGitHub([[$this->runs([['CI', 'in_progress', null]])], [$this->runs([['CI', 'in_progress', null]], sha: self::OTHER_SHA)]]);

        $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);
        $second = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::OTHER_SHA]);
        $other = $this->callTool('seat-b', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::OTHER_SHA]);

        $this->assertSame('seat_read_limited', $second->body()['result']['read_skipped']);
        $this->assertArrayNotHasKey('read_skipped', $other->body()['result'], 'the budget is per agent');
        $this->assertSame(3, CiAwait::query()->count());
        $this->assertSentRunsReads(2);
    }

    public function test_a_limiter_that_does_not_answer_skips_the_read_and_still_stores(): void
    {
        RateLimiter::shouldReceive('tooManyAttempts')->andThrow(new RuntimeException('cache store down'));
        Http::fake(['127.0.0.1:*' => Http::response('ok', 200)]);
        Log::spy();

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertTrue($out->ok);
        $this->assertSame('seat_read_limited', $out->body()['result']['read_skipped']);
        $this->assertArrayNotHasKey('retry_not_before', $out->body()['result'], 'no instant is known when the limiter did not answer');
        $this->assertSame(1, CiAwait::query()->count());
        $this->assertSentRunsReads(0);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => str_contains($m, 'per-agent read limiter could not be read'))->once();
    }

    public function test_an_out_of_range_seat_budget_is_an_install_fault(): void
    {
        config(['bridge.ci_await.seat_reads_per_hour' => 0]);
        Http::fake();

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertFalse($out->ok);
        $this->assertSame('install_fault.ci_await_config_invalid', $out->body()['reason']);
        $this->assertSame(0, CiAwait::query()->count());
    }

    public function test_a_cooled_registration_whose_await_a_concurrent_settle_claimed_answers_settled(): void
    {
        config(['bridge.ci_await.read_cooldown' => 60]);
        $this->seedAwait('seat-b');
        CiAwait::query()->update(['last_read_at' => Carbon::now()->subSeconds(10)]);
        Http::fake();
        $claimed = false;
        DB::listen(function (QueryExecuted $q) use (&$claimed): void {
            if (! $claimed && str_contains($q->sql, 'exists') && str_contains($q->sql, 'last_read_at')) {
                $claimed = true;
                CiAwait::query()->where('agent', 'seat-a')->delete();
            }
        });

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertTrue($claimed, 'the cooldown query never ran, so this measured nothing');
        $this->assertSame('settled', $out->body()['result']['state']);
        $this->assertNull($out->body()['result']['expires_at']);
    }

    public function test_a_registration_whose_own_read_is_rate_limited_answers_when_it_is_read_again(): void
    {
        Http::fake([self::RUNS_URL => Http::response(['message' => 'secondary rate limit'], 403, ['Retry-After' => '120']), '127.0.0.1:*' => Http::response('ok', 200)]);

        $result = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA])->body()['result'];

        $this->assertSame('unmeasured', $result['state']);
        $this->assertArrayNotHasKey('read_skipped', $result, 'the read was made, so it was not skipped');
        $this->assertSame('2026-10-03T10:02:00.000Z', $result['retry_not_before'] ?? null);
    }

    public function test_a_registration_inside_the_read_cooldown_answers_waiting_without_a_read(): void
    {
        config(['bridge.ci_await.read_cooldown' => 60]);
        $this->seedAwait('seat-b');
        CiAwait::query()->update(['last_read_at' => Carbon::now()->subSeconds(10)]);
        Http::fake();

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertSame('waiting', $out->body()['result']['state']);
        $this->assertSame('cooldown', $out->body()['result']['read_skipped']);
        $this->assertSame(2, CiAwait::query()->count());
        Http::assertNothingSent();
    }

    public function test_a_registration_past_the_read_cooldown_reads(): void
    {
        config(['bridge.ci_await.read_cooldown' => 60]);
        $this->seedAwait('seat-b');
        CiAwait::query()->update(['last_read_at' => Carbon::now()->subSeconds(120)]);
        $this->fakeGitHub([[$this->runs([['CI', 'queued', null]])]]);

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertArrayNotHasKey('read_skipped', $out->body()['result']);
        $this->assertSentRunsReads(1);
    }

    public function test_the_sweep_does_not_retry_a_rate_limited_head_before_its_reset(): void
    {
        $this->seedAwait('seat-a');
        $reset = Carbon::now()->addSeconds(600);
        Http::fake([
            self::RUNS_URL => Http::sequence()
                ->push(['message' => 'API rate limit exceeded'], 403, ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => (string) $reset->getTimestamp()])
                ->push($this->runs([['CI', 'completed', 'success']])),
            '127.0.0.1:*' => Http::response('ok', 200),
        ]);
        $this->postRunCompleted(self::SHA)->assertOk();
        $this->assertStringContainsString('(rate limited until 2026-10-03T10:10:00.000Z)', (string) CiAwait::query()->sole()->last_error);

        $this->runSweep();
        $this->assertSentRunsReads(1);

        Carbon::setTestNow('2026-10-03T10:10:01.000Z');
        $this->runSweep();
        $this->assertSentRunsReads(2);
        $this->assertSame(['ci_settled'], array_column($this->inbox(), 'kind'));
    }

    /** A secondary limit is a 403 whose Remaining is not 0 but which says Retry-After. */
    public function test_a_403_carrying_retry_after_is_a_rate_limit_with_its_reset(): void
    {
        $this->seedAwait('seat-a');
        Http::fake([
            self::RUNS_URL => Http::response(['message' => 'You have exceeded a secondary rate limit'], 403, ['X-RateLimit-Remaining' => '4000', 'Retry-After' => '120']),
            '127.0.0.1:*' => Http::response('ok', 200),
        ]);

        $this->postRunCompleted(self::SHA)->assertOk();

        $await = CiAwait::query()->sole();
        $this->assertSame('GitHub answered HTTP 403 to the workflow-run read (rate limited until 2026-10-03T10:02:00.000Z)', $await->last_error);
        $this->assertSame('2026-10-03T10:02:00+00:00', $await->retry_not_before?->toIso8601String());
    }

    public function test_a_delivery_does_not_read_a_head_before_its_rate_limit_resets(): void
    {
        $this->seedAwait('seat-a');
        CiAwait::query()->update(['last_error' => 'GitHub answered HTTP 429 to the workflow-run read (rate limited until 2026-10-03T10:10:00.000Z)', 'retry_not_before' => Carbon::now()->addSeconds(600)]);
        $this->fakeGitHub([[$this->runs([['CI', 'completed', 'success']])]]);

        $this->postRunCompleted(self::SHA)->assertOk();

        $this->assertSentRunsReads(0);
        $this->assertSame([], $this->inbox());
        $this->assertSame(1, CiAwait::query()->count());
    }

    public function test_a_registration_on_a_rate_limited_head_answers_waiting_with_the_reason_and_makes_no_read(): void
    {
        $this->seedAwait('seat-b');
        CiAwait::query()->update(['last_error' => 'GitHub answered HTTP 429 to the workflow-run read (rate limited until 2026-10-03T10:10:00.000Z)', 'retry_not_before' => Carbon::now()->addSeconds(600)]);
        $this->fakeGitHub([[$this->runs([['CI', 'completed', 'success']])]]);

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $result = $out->body()['result'];
        $this->assertSame('waiting', $result['state']);
        $this->assertSame('rate_limited', $result['read_skipped'] ?? null);
        $this->assertSame('2026-10-03T10:10:00.000Z', $result['retry_not_before'] ?? null);
        $this->assertSentRunsReads(0);
        $mine = CiAwait::query()->where('agent', 'seat-a')->sole();
        $this->assertNotNull($mine->retry_not_before, 'the new await must carry the reset, or the sweep could not retry it as part of the head');

        $this->runSweep();
        $this->assertSentRunsReads(0);

        Carbon::setTestNow('2026-10-03T10:10:01.000Z');
        $this->runSweep();
        $this->assertSentRunsReads(1);
        $this->assertSame(0, CiAwait::query()->count(), 'a registration skipped by a rate limit is read by the sweep after the reset');
    }

    /** A secondary-limit 403 carries Retry-After AND a primary reset an hour out; the short one is the wait. */
    public function test_retry_after_wins_over_a_far_primary_reset_on_a_secondary_limit(): void
    {
        $this->seedAwait('seat-a');
        Http::fake([
            self::RUNS_URL => Http::response(['message' => 'secondary rate limit'], 403, ['X-RateLimit-Remaining' => '4000', 'X-RateLimit-Reset' => (string) Carbon::now()->addHour()->getTimestamp(), 'Retry-After' => '60']),
            '127.0.0.1:*' => Http::response('ok', 200),
        ]);

        $this->postRunCompleted(self::SHA)->assertOk();

        $this->assertSame('2026-10-03T10:01:00+00:00', CiAwait::query()->sole()->retry_not_before?->toIso8601String());
    }

    public function test_a_primary_reset_is_honoured_only_when_the_quota_is_spent(): void
    {
        $this->seedAwait('seat-a');
        Http::fake([
            self::RUNS_URL => Http::response(['message' => 'forbidden'], 429, ['X-RateLimit-Remaining' => '12', 'X-RateLimit-Reset' => (string) Carbon::now()->addHour()->getTimestamp()]),
            '127.0.0.1:*' => Http::response('ok', 200),
        ]);

        $this->postRunCompleted(self::SHA)->assertOk();

        $this->assertNull(CiAwait::query()->sole()->retry_not_before);
    }

    public function test_an_http_date_retry_after_is_understood(): void
    {
        $this->seedAwait('seat-a');
        Http::fake([
            self::RUNS_URL => Http::response(['message' => 'secondary rate limit'], 403, ['Retry-After' => Carbon::now()->addSeconds(90)->utc()->format(DATE_RFC7231)]),
            '127.0.0.1:*' => Http::response('ok', 200),
        ]);

        $this->postRunCompleted(self::SHA)->assertOk();

        $this->assertSame('2026-10-03T10:01:30+00:00', CiAwait::query()->sole()->retry_not_before?->toIso8601String());
    }
}
