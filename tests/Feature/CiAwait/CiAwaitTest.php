<?php

namespace Tests\Feature\CiAwait;

use App\Bridge\CiAwait\CiAwaitService;
use App\Bridge\Scheduling\Handlers\CiAwaitSweepJob;
use App\Models\CiAwait;
use App\Models\ScheduledJob;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\CiAwaitTestCase;

/**
 * Registering and cancelling a `ci_await` through the board tools: what is stored, what is refused, and
 * the whole answer the seat reads.
 */
class CiAwaitTest extends CiAwaitTestCase
{
    public function test_registration_while_runs_are_in_progress_stores_the_await_and_emits_nothing(): void
    {
        $this->fakeGitHub([[$this->runs([['CI', 'in_progress', null], ['Lint', 'completed', 'success']])]]);

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA, 'pr' => 12]);

        $this->assertTrue($out->ok, json_encode($out->body()) ?: '');
        $result = $out->body()['result'];
        $this->assertSame('waiting', $result['state']);
        $this->assertSame(2, $result['runs_total']);
        $this->assertSame(1, $result['runs_completed']);
        $this->assertSame('2026-10-03T16:00:00.000Z', $result['expires_at']);
        $this->assertSame(1, CiAwait::query()->count());
        $this->assertSame([], $this->inbox());
        $this->assertSentRunsReads(1);
        $this->assertNoChannelPush();
    }

    public function test_registration_when_every_run_is_already_terminal_emits_ci_settled_at_once(): void
    {
        $this->fakeGitHub([[$this->runs([['CI', 'completed', 'failure'], ['Lint', 'completed', 'success']])]]);

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertTrue($out->ok);
        $this->assertSame('settled', $out->body()['result']['state']);
        $this->assertNull($out->body()['result']['expires_at']);
        $this->assertSame(0, CiAwait::query()->count(), 'a settled await is forgotten');
        $this->assertSame(['ci_settled'], array_column($this->inbox(), 'kind'));
        $this->assertChannelPushes(['seat-a' => ['ci_settled']]);
    }

    public function test_a_head_with_no_runs_yet_is_not_settled(): void
    {
        $this->fakeGitHub([[$this->runs([])]]);

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertSame('waiting', $out->body()['result']['state']);
        $this->assertSame(1, CiAwait::query()->count());
        $this->assertSame([], $this->inbox());
    }

    public function test_an_abbreviated_sha_is_refused_and_nothing_is_stored_or_read(): void
    {
        Http::fake();

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => '0123456']);

        $this->assertFalse($out->ok);
        $this->assertSame(422, $out->status);
        $this->assertSame('bad_arguments', $out->body()['reason']);
        $this->assertStringContainsString('abbreviated', $out->body()['error']);
        $this->assertSame(0, CiAwait::query()->count());
        Http::assertNothingSent();
    }

    public function test_a_repo_this_install_receives_no_events_for_is_refused_by_name(): void
    {
        Http::fake();

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => 'octo/elsewhere', 'head_sha' => self::SHA]);

        $this->assertFalse($out->ok);
        $this->assertSame('repo_not_received', $out->body()['reason']);
        $this->assertSame(0, CiAwait::query()->count());
        Http::assertNothingSent();
    }

    public function test_a_repo_declared_to_have_no_ci_is_refused_without_a_read_and_stores_nothing(): void
    {
        config(['bridge.ci_await.no_ci_repos' => ['Octo/Widgets']]);
        Http::fake();

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertFalse($out->ok);
        $this->assertSame('repo_not_ci', $out->body()['reason']);
        $this->assertStringContainsString('BRIDGE_CI_AWAIT_NO_CI_REPOS', (string) $out->body()['error']);
        $this->assertStringContainsString('Nothing was stored', (string) $out->body()['error']);
        $this->assertSame(0, CiAwait::query()->count());
        Http::assertNothingSent();
    }

    public function test_a_no_ci_repo_entry_that_is_not_owner_name_refuses_every_call_as_an_install_fault(): void
    {
        config(['bridge.ci_await.no_ci_repos' => ['agent-roundtable']]);
        Http::fake();

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertFalse($out->ok);
        $this->assertSame('install_fault.ci_await_config_invalid', $out->body()['reason']);
        $this->assertStringContainsString("BRIDGE_CI_AWAIT_NO_CI_REPOS lists 'agent-roundtable'", (string) $out->body()['error']);
        $this->assertSame(0, CiAwait::query()->count());
        Http::assertNothingSent();
    }

    public function test_a_seat_or_identity_argument_is_refused(): void
    {
        Http::fake();

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA, 'agent' => 'seat-b']);

        $this->assertFalse($out->ok);
        $this->assertSame('bad_arguments', $out->body()['reason']);
        $this->assertStringContainsString('belongs to YOU', $out->body()['error']);
        $this->assertSame(0, CiAwait::query()->count());
    }

    public function test_the_repo_is_matched_case_insensitively_and_stored_in_the_configured_spelling(): void
    {
        $this->fakeGitHub([[$this->runs([['CI', 'queued', null]])]]);

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => 'Octo/Widgets', 'head_sha' => strtoupper(self::SHA)]);

        $this->assertSame(self::REPO, $out->body()['result']['repo']);
        $this->assertSame(self::SHA, CiAwait::query()->sole()->head_sha);
        $this->assertSame(self::REPO, CiAwait::query()->sole()->repo);
    }

    public function test_re_registering_refreshes_the_one_await(): void
    {
        $this->fakeGitHub([[$this->runs([['CI', 'queued', null]])], [$this->runs([['CI', 'queued', null]])]]);

        $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA, 'pr' => 7]);
        Carbon::setTestNow('2026-10-03T11:00:00.000Z');
        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertTrue($out->body()['result']['refreshed']);
        $this->assertSame('2026-10-03T17:00:00.000Z', $out->body()['result']['expires_at']);
        $this->assertSame(7, $out->body()['result']['pr'], 'a re-registration without a pr keeps the recorded one');
        $this->assertSame(1, CiAwait::query()->count());
    }

    public function test_a_seat_cannot_cancel_another_seats_await(): void
    {
        $this->seedAwait('seat-b');

        $out = $this->callTool('seat-a', 'ci_await_cancel', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertTrue($out->ok);
        $this->assertFalse($out->body()['result']['cancelled']);
        $this->assertSame(['seat-b'], CiAwait::query()->pluck('agent')->all());

        $mine = $this->callTool('seat-b', 'ci_await_cancel', ['repo' => self::REPO, 'head_sha' => self::SHA]);
        $this->assertTrue($mine->body()['result']['cancelled']);
        $this->assertSame(0, CiAwait::query()->count());
    }

    public function test_a_failure_after_the_await_is_stored_answers_unmeasured_and_keeps_the_await(): void
    {
        $this->fakeGitHub([[$this->runs([['CI', 'completed', 'success']])]]);
        // Every run is terminal, so the registration claims and stages — and the inbox cannot be
        // written: its directory sits under a regular file.
        File::put($this->dir.'/blocker', 'x');
        config(['bridge.state_dir' => $this->dir.'/blocker/state']);

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertTrue($out->ok, json_encode($out->body()) ?: '');
        $this->assertSame('unmeasured', $out->body()['result']['state']);
        $this->assertStringContainsString('ci_settled could not be written to your inbox', $out->body()['result']['read_error']);
        $this->assertSame(1, CiAwait::query()->count(), 'the claim rolled back with the failed stage, so the await is still there');
        $this->assertNotNull(CiAwait::query()->sole()->emit_failed_at);
    }

    public function test_a_store_that_cannot_be_written_is_refused_as_nothing_stored(): void
    {
        Http::fake();
        $migration = require glob(database_path('migrations/*_create_ci_awaits_table.php'))[0];
        $migration->down();
        try {
            $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);
        } finally {
            $migration->up();
        }

        $this->assertFalse($out->ok);
        $this->assertSame('install_fault.ci_await_store_unavailable', $out->body()['reason']);
        Http::assertNothingSent();
    }

    /**
     * Each row: the columns of another seat's await on the head (or null), GitHub's answer (status,
     * runs, headers), and what differs from the answer {@see assertRegistrationAnswers()} starts from.
     *
     * @return array<string, array{0: ?array<string, mixed>, 1: array{0: int, 1: list<array{0: string, 1: string, 2: ?string}>, 2: array<string, string>}, 2: array<string, mixed>}>
     */
    public static function registrationAnswers(): array
    {
        $soon = '2026-10-03T10:10:00.000Z';
        $open = [200, [['CI', 'in_progress', null], ['Lint', 'completed', 'success']], []];

        return [
            'read, still running' => [null, $open, ['state' => 'waiting', 'runs_total' => 2, 'runs_completed' => 1]],
            'read a moment ago' => [['last_read_at' => '2026-10-03T09:59:50.000Z'], $open, ['state' => 'waiting', 'read_skipped' => 'cooldown']],
            'rate limited' => [
                ['retry_not_before' => $soon, 'last_error' => 'limited'], $open,
                ['state' => 'waiting', 'read_skipped' => 'rate_limited', 'retry_not_before' => $soon],
            ],
            'waiting for the read that confirms a 403' => [
                ['retry_not_before' => $soon, 'last_error' => 'refused', 'unconfirmed_status' => 403], $open,
                ['state' => 'waiting', 'read_skipped' => 'unreadable_unconfirmed', 'retry_not_before' => $soon],
            ],
            'the read failed' => [
                null, [502, [], []],
                ['state' => 'unmeasured', 'read_error' => 'GitHub answered HTTP 502 to the workflow-run read'],
            ],
            'the read was rate limited' => [
                null, [429, [], ['Retry-After' => '600']],
                ['state' => 'unmeasured', 'read_error' => "GitHub answered HTTP 429 to the workflow-run read (rate limited until {$soon})", 'retry_not_before' => $soon],
            ],
            'already finished' => [
                null, [200, [['CI', 'completed', 'success']], []],
                ['state' => 'settled', 'expires_at' => null, 'overdue_at' => null, 'overdue_basis' => null, 'runs_total' => 1, 'runs_completed' => 1, 'warning' => null],
            ],
        ];
    }

    /**
     * @param  ?array<string, mixed>  $other
     * @param  array{0: int, 1: list<array{0: string, 1: string, 2: ?string}>, 2: array<string, string>}  $github
     * @param  array<string, mixed>  $expected
     */
    #[DataProvider('registrationAnswers')]
    public function test_a_registration_answers_exactly_this(?array $other, array $github, array $expected): void
    {
        config(['bridge.ci_await.read_cooldown' => 60]);
        if ($other !== null) {
            $this->seedAwait('seat-b');
            CiAwait::query()->sole()->update($other);
        }
        [$status, $runs, $headers] = $github;
        Http::fake([self::RUNS_URL => Http::response($this->runs($runs), $status, $headers), '127.0.0.1:*' => Http::response('ok', 200)]);

        $this->assertRegistrationAnswers($expected);
    }

    public function test_a_registration_past_the_seat_budget_answers_exactly_this(): void
    {
        config(['bridge.ci_await.seat_reads_per_hour' => 1]);
        $this->fakeGitHub([[$this->runs([['CI', 'in_progress', null]], sha: self::OTHER_SHA)]]);
        $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::OTHER_SHA]);

        $this->assertRegistrationAnswers(['state' => 'waiting', 'read_skipped' => 'seat_read_limited', 'retry_not_before' => '2026-10-03T11:00:00.000Z']);
    }

    public function test_a_registration_whose_evaluation_fails_answers_exactly_this(): void
    {
        DB::listen(static function (QueryExecuted $q): void {
            if (str_contains($q->sql, 'ci_head_runs')) {
                throw new RuntimeException('the tracked runs could not be read');
            }
        });
        $this->fakeGitHub([[$this->runs([['CI', 'in_progress', null]])]]);

        $this->assertRegistrationAnswers([
            'state' => 'unmeasured', 'expires_at' => null, 'overdue_at' => null, 'overdue_basis' => null,
            'read_error' => 'the await is stored, but evaluating it failed: the tracked runs could not be read',
        ]);
    }

    public function test_a_registration_whose_settle_cannot_reach_the_inbox_answers_exactly_this(): void
    {
        $this->fakeGitHub([[$this->runs([['CI', 'completed', 'success']])]]);
        File::put($this->dir.'/blocker', 'x');
        config(['bridge.state_dir' => $this->dir.'/blocker/state']);

        $this->assertRegistrationAnswers([
            'state' => 'unmeasured', 'runs_total' => 1, 'runs_completed' => 1,
            'read_error' => 'the await is stored and every run is terminal, but ci_settled could not be written to your inbox — the await is kept and the ci_await sweep emits it again',
        ]);
    }

    public function test_a_refresh_after_the_overdue_event_answers_when_it_was_sent(): void
    {
        $this->seedAwait('seat-a', pr: 12);
        CiAwait::query()->sole()->update(['overdue_at' => '2026-10-03T09:59:00.000Z', 'overdue_basis' => 'history', 'overdue_sent_at' => '2026-10-03T09:59:30.000Z']);
        $this->fakeGitHub([[$this->runs([])]]);

        $this->assertRegistrationAnswers([
            'state' => 'waiting', 'refreshed' => true, 'runs_total' => 0, 'runs_completed' => 0,
            'overdue_at' => '2026-10-03T09:59:00.000Z', 'overdue_basis' => 'history', 'overdue_sent_at' => '2026-10-03T09:59:30.000Z',
        ]);
    }

    /**
     * Register seat-a for the head and compare every key of the answer. `$changes` replaces or adds
     * to the answer of a new await on a head nothing was read for; a null `warning` means none.
     *
     * @param  array<string, mixed>  $changes
     */
    private function assertRegistrationAnswers(array $changes): void
    {
        $expected = $changes + [
            'repo' => self::REPO, 'head_sha' => self::SHA, 'pr' => 12, 'refreshed' => false,
            'expires_at' => '2026-10-03T16:00:00.000Z', 'overdue_at' => '2026-10-03T10:30:00.000Z', 'overdue_basis' => 'default',
            'runs_total' => null, 'runs_completed' => null,
            'warning' => "this bridge holds no stored workflow_run delivery from octo/widgets: if that repo's webhook does not send Workflow runs here, only the ci-await-sweep's own reads settle this await — at least one sweep interval after CI finishes, and only while that sweep runs. (None stored is not proof — retention prunes old deliveries.)",
        ];
        if ($expected['warning'] === null) {
            unset($expected['warning']);
        }

        $answer = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA, 'pr' => 12])->body()['result'];

        ksort($expected);
        ksort($answer);
        $this->assertSame($expected, $answer);
    }

    public function test_a_new_await_past_the_per_seat_cap_is_refused_and_a_refresh_is_not(): void
    {
        config(['bridge.ci_await.max_per_seat' => 2]);
        $this->seedAwait('seat-a', sha: self::OTHER_SHA);
        $this->seedAwait('seat-a', sha: str_repeat('c', 40));
        Http::fake();

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertFalse($out->ok);
        $this->assertSame('too_many_awaits', $out->body()['reason']);
        $this->assertSame(2, CiAwait::query()->count());
        Http::assertNothingSent();

        $this->fakeGitHub([[$this->runs([['CI', 'queued', null]], firstId: 1, sha: self::OTHER_SHA)]]);
        $refresh = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::OTHER_SHA]);
        $this->assertTrue($refresh->ok);
        $this->assertTrue($refresh->body()['result']['refreshed']);
    }

    public function test_repo_spellings_that_differ_only_in_case_name_one_await(): void
    {
        File::put($this->dir.'/seat-a.yml', "subscriptions:\n  - provider: github\n    scopes: [Octo/Widgets]\n");
        Http::fake(fn (Request $r) => stripos($r->url(), 'api.github.com/repos/octo/widgets/actions/runs') !== false
            ? Http::response($this->runs([['CI', 'in_progress', null]]))
            : Http::response('ok', 200));

        $this->callTool('seat-a', 'ci_await', ['repo' => 'octo/WIDGETS', 'head_sha' => self::SHA]);
        $this->callTool('seat-a', 'ci_await', ['repo' => 'OCTO/widgets', 'head_sha' => self::SHA]);

        $await = CiAwait::query()->sole();
        $this->assertSame('octo/widgets', $await->repo);
        $this->assertSame('Octo/Widgets', $await->repo_name);

        // One read at the first registration (the second sits inside the read cooldown), and one for
        // the detector, which is handed a spelling the store never saw — all against the configured one.
        $this->app->make(CiAwaitService::class)->onWorkflowRunCompleted('octo/widgets', self::SHA);
        $this->assertSentRunsReadsMatching('/repos/Octo/Widgets/actions/runs', 2);

        $cancel = $this->callTool('seat-a', 'ci_await_cancel', ['repo' => 'Octo/WIDGETS', 'head_sha' => self::SHA]);
        $this->assertTrue($cancel->body()['result']['cancelled']);
        $this->assertSame(0, CiAwait::query()->count());
    }

    public function test_a_pr_above_the_column_maximum_is_refused_before_any_write(): void
    {
        Http::fake();

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA, 'pr' => 4294967296]);

        $this->assertFalse($out->ok);
        $this->assertSame('bad_arguments', $out->body()['reason']);
        $this->assertSame(0, CiAwait::query()->count());
        Http::assertNothingSent();
    }

    public function test_registration_declares_the_sweep_job(): void
    {
        $this->fakeGitHub([[$this->runs([['CI', 'queued', null]])]]);

        $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $job = ScheduledJob::query()->where('name', CiAwaitSweepJob::INSTANCE)->sole();
        $this->assertSame(CiAwaitSweepJob::NAME, $job->handler);
    }
}
