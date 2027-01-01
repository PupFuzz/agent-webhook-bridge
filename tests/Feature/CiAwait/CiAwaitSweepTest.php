<?php

namespace Tests\Feature\CiAwait;

use App\Bridge\CiAwait\CiAwaitService;
use App\Bridge\Scheduling\Handlers\CiAwaitSweepJob;
use App\Bridge\Support\BridgePaths;
use App\Models\CiAwait;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use RuntimeException;
use Tests\Support\CiAwaitTestCase;

/**
 * The sweep job: which heads it reads, the awaits it settles or expires, and what one seat's or one
 * head's failure may not hold back.
 */
class CiAwaitSweepTest extends CiAwaitTestCase
{
    /** A lost final delivery: the read answered `waiting`, nothing else arrives, and the sweep settles it once S has passed. */
    public function test_an_await_whose_final_delivery_is_lost_is_settled_by_the_next_eligible_sweep(): void
    {
        $this->fakeGitHub([[$this->runs([['CI', 'in_progress', null]])], [$this->runs([['CI', 'completed', 'success']])]]);
        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);
        $this->assertSame('waiting', $out->body()['result']['state']);

        $this->runSweep();
        $this->assertSentRunsReads(1);

        Carbon::setTestNow('2026-10-03T10:05:00.000Z');
        $this->runSweep();

        $this->assertSentRunsReads(2);
        $this->assertSame(0, CiAwait::query()->count(), 'the await is stranded until it expires');
        $this->assertChannelPushes(['seat-a' => ['ci_settled']]);
    }

    /**
     * Seat B registers while the final delivery's read is in flight, reads
     * for itself while the list still lags (`in_progress`), and the delivery claims only the await it
     * loaded. Nothing marks B; the sweep reads its head once the read is S old.
     */
    public function test_a_registration_that_read_in_progress_during_the_final_deliverys_read_is_settled_by_the_sweep(): void
    {
        config(['bridge.ci_await.read_cooldown' => 60]);
        $this->seedAwait('seat-a');
        $service = $this->app->make(CiAwaitService::class);
        $reads = 0;
        $bAnswer = null;
        Http::fake([
            self::RUNS_URL => function () use (&$reads, &$bAnswer) {
                $n = ++$reads;
                if ($n === 1) {
                    $bAnswer = $this->callTool('seat-b', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA])->body()['result'];
                }

                return Http::response($this->runs([['CI', $n === 2 ? 'in_progress' : 'completed', $n === 2 ? null : 'success']]));
            },
            '127.0.0.1:*' => Http::response('ok', 200),
        ]);

        $service->onWorkflowRunCompleted(self::REPO, self::SHA);

        $this->assertSame('waiting', $bAnswer['state'] ?? null, 'seat B did not register mid-read, so this measured nothing');
        $this->assertArrayNotHasKey('read_skipped', $bAnswer, 'seat B must have read for itself');
        $this->assertSame(['seat-b'], CiAwait::query()->pluck('agent')->all());
        $this->assertNull(CiAwait::query()->sole()->last_error);

        Carbon::setTestNow('2026-10-03T10:05:00.000Z');
        $this->runSweep();

        $this->assertSame(0, CiAwait::query()->count(), 'seat B is stranded until it expires');
        $this->assertChannelPushes(['seat-a' => ['ci_settled'], 'seat-b' => ['ci_settled']]);
    }

    public function test_the_sweep_reads_at_most_its_cap_oldest_read_first_and_never_a_head_read_within_s(): void
    {
        config(['bridge.ci_await.sweep_reads' => 2]);
        $heads = ['fresh' => [str_repeat('1', 40), 60], 'old' => [str_repeat('2', 40), 600], 'never' => [str_repeat('3', 40), null], 'older' => [str_repeat('4', 40), 3600]];
        foreach ($heads as [$sha, $age]) {
            $this->seedAwait('seat-a', sha: $sha);
            CiAwait::query()->where('head_sha', $sha)->update(['last_read_at' => $age === null ? null : Carbon::now()->subSeconds($age)]);
        }
        Http::fake([self::RUNS_URL => Http::response($this->runs([['CI', 'in_progress', null]])), '127.0.0.1:*' => Http::response('ok', 200)]);

        $this->runSweep();
        $this->assertSame([$heads['never'][0], $heads['older'][0]], $this->readHeads());

        $this->runSweep();
        $this->assertSame([$heads['never'][0], $heads['older'][0], $heads['old'][0]], $this->readHeads(), 'a head read within S is not read again');
    }

    /** A rate-limited head is left out of the pass's query, so the pass does not count it as read. */
    public function test_a_head_any_of_whose_awaits_is_rate_limited_is_neither_read_nor_counted_by_the_sweep(): void
    {
        $this->seedAwait('seat-a');
        $this->seedAwait('seat-b');
        CiAwait::query()->where('agent', 'seat-a')->update(['last_error' => 'GitHub answered HTTP 502 to the workflow-run read', 'last_read_at' => Carbon::now()->subSeconds(900)]);
        CiAwait::query()->where('agent', 'seat-b')->update(['last_error' => 'GitHub answered HTTP 429 to the workflow-run read (rate limited until 2026-10-03T10:10:00.000Z)', 'retry_not_before' => Carbon::now()->addSeconds(600)]);
        Http::fake(['127.0.0.1:*' => Http::response('ok', 200)]);

        $outcome = $this->runSweep();

        $this->assertSentRunsReads(0);
        $this->assertStringContainsString('read 0 head(s)', $outcome->summary);
    }

    public function test_a_rate_limited_head_does_not_take_a_sweep_slot_from_a_readable_one(): void
    {
        config(['bridge.ci_await.sweep_reads' => 1]);
        $this->seedAwait('seat-a', sha: self::OTHER_SHA);
        CiAwait::query()->update(['last_read_at' => Carbon::now()->subSeconds(3600), 'last_error' => 'GitHub answered HTTP 429 to the workflow-run read', 'retry_not_before' => Carbon::now()->addSeconds(600)]);
        $this->seedAwait('seat-a');
        CiAwait::query()->where('head_sha', self::SHA)->update(['last_read_at' => Carbon::now()->subSeconds(900)]);
        Http::fake([self::RUNS_URL => Http::response($this->runs([['CI', 'in_progress', null]])), '127.0.0.1:*' => Http::response('ok', 200)]);

        $this->runSweep();

        $this->assertSame([self::SHA], $this->readHeads());
    }

    public function test_an_inbox_that_cannot_be_written_holds_back_only_its_own_seat(): void
    {
        config(['bridge.inbox_layout' => 'per-agent']);
        $blocked = $this->dir.'/state/inbox-seat-a.jsonl';
        File::ensureDirectoryExists($blocked);   // a directory where seat-a's inbox file goes
        $this->seedAwait('seat-a');
        $this->seedAwait('seat-b');
        $this->fakeGitHub([[$this->runs([['CI', 'completed', 'success']])], [$this->runs([['CI', 'completed', 'success']])]]);

        $this->app->make(CiAwaitService::class)->onWorkflowRunCompleted(self::REPO, self::SHA);

        $this->assertSame(['seat-a'], CiAwait::query()->pluck('agent')->all(), "seat-a's unwritable inbox kept seat-b from settling");
        $this->assertSame(['ci_settled'], array_column($this->inbox('seat-b'), 'kind'));
        $this->assertChannelPushes(['seat-b' => ['ci_settled']]);
        $this->assertNotNull(CiAwait::query()->sole()->emit_failed_at);

        File::deleteDirectory($blocked);
        Carbon::setTestNow('2026-10-03T10:05:00.000Z');
        $this->runSweep();

        $this->assertSame(0, CiAwait::query()->count());
        $this->assertSame(['ci_settled'], array_column($this->inbox('seat-a'), 'kind'));
        $this->assertChannelPushes(['seat-a' => ['ci_settled'], 'seat-b' => ['ci_settled']]);
    }

    public function test_expiries_whose_inbox_cannot_be_written_block_no_other_expiry_and_are_dropped_past_the_ceiling(): void
    {
        config(['bridge.inbox_layout' => 'per-agent']);
        File::ensureDirectoryExists($this->dir.'/state/inbox-seat-a.jsonl');
        for ($i = 1; $i <= CiAwaitSweepJob::MAX_EXPIRED_PER_PASS; $i++) {
            $this->seedAwait('seat-a', sha: sprintf('%040x', $i), expiresIn: 60);
        }
        $this->seedAwait('seat-b', expiresIn: 120);
        Http::fake(['127.0.0.1:*' => Http::response('ok', 200)]);

        Carbon::setTestNow('2026-10-03T10:05:00.000Z');
        $this->runSweep();
        $this->assertSame(1, CiAwait::query()->where('agent', 'seat-b')->count(), 'the poison rows did not fill the pass, so this measured nothing');
        $this->assertSame(CiAwaitSweepJob::MAX_EXPIRED_PER_PASS, CiAwait::query()->whereNotNull('emit_failed_at')->count());

        // A late pass, past the retry interval: the failed rows are due again and must not fill it.
        Carbon::setTestNow('2026-10-03T10:12:00.000Z');
        $this->runSweep();
        $this->assertSame(['ci_await_expired'], array_column($this->inbox('seat-b'), 'kind'));

        // Within the interval of their last failure the failed rows are not tried again.
        $recent = CiAwait::query()->where('emit_failed_at', Carbon::parse('2026-10-03T10:12:00.000Z'))->pluck('id')->all();
        $this->assertNotEmpty($recent, 'the late pass retried no failed row, so this measures nothing');
        Carbon::setTestNow('2026-10-03T10:13:00.000Z');
        $this->runSweep();
        $this->assertSame($recent, CiAwait::query()->where('emit_failed_at', Carbon::parse('2026-10-03T10:12:00.000Z'))->pluck('id')->all(), 'a row that failed within the interval was tried again');

        Log::spy();
        Carbon::setTestNow(Carbon::parse('2026-10-03T10:01:00.000Z')->addSeconds(CiAwaitService::EMIT_GIVE_UP_AFTER_SECONDS + 1));
        $this->runSweep();
        $this->assertSame(0, CiAwait::query()->count(), 'a row whose inbox never takes the line is dropped past the ceiling');
        Log::shouldHaveReceived('error')->with(Mockery::pattern('/gave up/'), Mockery::on(fn (array $c): bool => ($c['agent'] ?? null) === 'seat-a'))->atLeast()->once();
    }

    public function test_an_inbox_line_id_is_ci_await_and_the_rows_uuid_so_a_recreated_table_cannot_reissue_it(): void
    {
        $this->seedAwait('seat-a', expiresIn: 60);
        $uuid = CiAwait::query()->sole()->uuid;
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $uuid);
        Http::fake(['127.0.0.1:*' => Http::response('ok', 200)]);
        Carbon::setTestNow('2026-10-03T10:05:00.000Z');
        $this->runSweep();

        $this->assertSame(["ci_await:{$uuid}"], array_column($this->inbox(), 'id'));

        // The table is recreated and its auto-increment restarts at 1: the new row has the SAME
        // numeric id as the one just emitted, and must not have the same line id.
        $migration = require glob(database_path('migrations/*_create_ci_awaits_table.php'))[0];
        $migration->down();
        $migration->up();
        $this->seedAwait('seat-a', expiresIn: 60);
        $second = CiAwait::query()->sole();
        $this->assertSame(1, (int) $second->id, 'the id did not restart, so this measured nothing');
        $this->assertNotSame($uuid, $second->uuid);
    }

    public function test_a_settle_that_reached_only_part_of_the_inbox_and_then_an_expiry_leave_one_terminal_event(): void
    {
        config(['bridge.inbox_layout' => 'both']);
        $blocked = $this->dir.'/state/inbox-seat-a.jsonl';
        File::ensureDirectoryExists($blocked);
        $this->seedAwait('seat-a', expiresIn: 600);
        Http::fake([self::RUNS_URL => Http::response($this->runs([['CI', 'completed', 'success']])), '127.0.0.1:*' => Http::response('ok', 200)]);
        $this->runSweep();
        $this->assertSame(1, CiAwait::query()->count(), 'the settle did not fail on the per-agent file, so this measured nothing');
        $this->assertSame(['ci_settled'], array_column($this->inbox(), 'kind'), 'the shared file did not take the first half of the append, so this measured nothing');

        File::deleteDirectory($blocked);
        Http::fake([self::RUNS_URL => Http::response($this->runs([['CI', 'in_progress', null]])), '127.0.0.1:*' => Http::response('ok', 200)]);
        Carbon::setTestNow(Carbon::now()->addSeconds(601));
        $this->runSweep();

        $this->assertSame(['ci_settled', 'ci_await_expired'], array_column($this->inbox(), 'kind'), 'the expiry was not written, so this measured nothing');
        $terminal = array_values(array_filter(BridgePaths::unseenInboxLines(null), fn (array $l): bool => str_starts_with((string) ($l['kind'] ?? ''), 'ci_')));
        $this->assertCount(1, $terminal, 'a shared-inbox reader sees both ci_settled and ci_await_expired for one await: '.implode(', ', array_column($terminal, 'kind')));
    }

    public function test_a_row_past_the_ceiling_whose_inbox_is_writable_again_is_emitted_not_dropped(): void
    {
        config(['bridge.inbox_layout' => 'per-agent']);
        $blocked = $this->dir.'/state/inbox-seat-a.jsonl';
        File::ensureDirectoryExists($blocked);
        $this->seedAwait('seat-a', expiresIn: 60);
        Http::fake(['127.0.0.1:*' => Http::response('ok', 200)]);
        Carbon::setTestNow('2026-10-03T10:05:00.000Z');
        $this->runSweep();
        $this->assertNotNull(CiAwait::query()->sole()->emit_failed_at, 'the first pass did not fail the emit, so this measured nothing');

        File::deleteDirectory($blocked);
        Carbon::setTestNow(Carbon::parse('2026-10-03T10:01:00.000Z')->addSeconds(CiAwaitService::EMIT_GIVE_UP_AFTER_SECONDS + 1));
        $this->runSweep();

        $this->assertSame(0, CiAwait::query()->count());
        $this->assertSame(['ci_await_expired'], array_column($this->inbox('seat-a'), 'kind'), 'dropped without a final attempt although the inbox is writable');
    }

    public function test_one_head_whose_read_throws_does_not_starve_the_heads_behind_it(): void
    {
        config(['bridge.ci_await.sweep_reads' => 10]);
        $this->seedAwait('seat-a', sha: self::OTHER_SHA);
        CiAwait::query()->update(['last_read_at' => Carbon::now()->subSeconds(3600)]);
        $this->seedAwait('seat-a');
        CiAwait::query()->where('head_sha', self::SHA)->update(['last_read_at' => Carbon::now()->subSeconds(900)]);
        Http::fake([self::RUNS_URL => function (Request $r) {
            if (str_contains($r->url(), self::OTHER_SHA)) {
                throw new RuntimeException('boom');
            }

            return Http::response($this->runs([['CI', 'completed', 'success']]));
        }, '127.0.0.1:*' => Http::response('ok', 200)]);

        Carbon::setTestNow('2026-10-03T10:10:00.000Z');
        $thrown = null;
        try {
            $this->runSweep();
        } catch (RuntimeException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'the pass reported success although a head read threw, so the registry would record it as ok');
        $this->assertStringContainsString('head(s) threw', $thrown->getMessage());
        $this->assertStringContainsString('boom', (string) CiAwait::query()->where('head_sha', self::OTHER_SHA)->sole()->last_error, 'the throwing head carries no error, so bridge:check cannot name why it never settles');
        $this->assertSame(0, CiAwait::query()->where('head_sha', self::SHA)->count(), 'the all-terminal head behind a throwing one was not settled in the same pass');
        $this->assertTrue(CiAwait::query()->where('head_sha', self::OTHER_SHA)->sole()->last_read_at->isAfter(Carbon::now()->subSeconds(60)), 'the throwing head was not stamped, so it would head the next pass again');
    }

    public function test_an_await_whose_settle_failed_is_tried_as_an_expiry_before_it_can_be_dropped(): void
    {
        $this->seedAwait('seat-a', expiresIn: 60);
        CiAwait::query()->update(['emit_failed_at' => Carbon::now()]);
        Http::fake(['127.0.0.1:*' => Http::response('ok', 200)]);

        Carbon::setTestNow(Carbon::parse('2026-10-03T10:01:00.000Z')->addSeconds(CiAwaitService::EMIT_GIVE_UP_AFTER_SECONDS + 60));
        $this->runSweep();

        $this->assertSame(['ci_await_expired'], array_column($this->inbox(), 'kind'), 'dropped without its expiry ever being tried');
    }

    public function test_a_read_half_that_throws_does_not_skip_the_expiry_half(): void
    {
        config(['bridge.ci_await.sweep_reads' => 0]);
        $this->seedAwait('seat-a', expiresIn: 60);
        Http::fake(['127.0.0.1:*' => Http::response('ok', 200)]);
        Carbon::setTestNow('2026-10-03T10:05:00.000Z');

        $thrown = null;
        try {
            $this->runSweep();
        } catch (RuntimeException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'a pass whose read half failed must report it');
        $this->assertStringContainsString('BRIDGE_CI_AWAIT_SWEEP_READS', $thrown->getMessage());
        $this->assertSame(['ci_await_expired'], array_column($this->inbox(), 'kind'));
    }

    public function test_expiry_emits_ci_await_expired_exactly_once(): void
    {
        $this->seedAwait('seat-a', pr: 3);
        Http::fake([self::RUNS_URL => Http::response($this->runs([['CI', 'in_progress', null]])), '127.0.0.1:*' => Http::response('ok', 200)]);

        $this->runSweep();
        $this->assertSame([], $this->inbox(), 'not yet expired');
        $this->assertSentRunsReads(1);

        Carbon::setTestNow('2026-10-03T16:00:00.000Z');
        $this->runSweep();
        $this->runSweep();

        $lines = $this->inbox();
        $this->assertSame(['ci_await_expired'], array_column($lines, 'kind'));
        $this->assertEquals([
            'repo' => self::REPO,
            'head_sha' => self::SHA,
            'pr' => 3,
            'registered_at' => '2026-10-03T10:00:00.000Z',
            'expires_at' => '2026-10-03T16:00:00.000Z',
            'last_read_at' => '2026-10-03T10:00:00.000Z',
            'last_error' => null,
            'open_jobs' => null,
        ], $lines[0]['payload']);
        $this->assertChannelPushes(['seat-a' => ['ci_await_expired']]);
        $this->assertSame(0, CiAwait::query()->count());
    }

    /** @return list<string> the head SHAs the runs reads asked for, in order */
    private function readHeads(): array
    {
        return array_values(array_map(static function (array $pair): string {
            parse_str((string) parse_url($pair[0]->url(), PHP_URL_QUERY), $query);

            return (string) $query['head_sha'];
        }, Http::recorded(fn (Request $r): bool => str_contains($r->url(), '/repos/octo/widgets/actions/runs?'))->all()));
    }
}
