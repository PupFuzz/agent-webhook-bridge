<?php

namespace Tests\Feature\CiAwait;

use App\Bridge\CiAwait\CiAwaitService;
use App\Bridge\Classifiers\CoordinationClassifier;
use App\Bridge\ClientUpdate\CallerReport;
use App\Bridge\Support\BoardToolsConfig;
use App\Bridge\Tools\BoardToolDispatcher;
use App\Bridge\Tools\BoardToolsRegistry;
use App\Bridge\Tools\CallProvenance;
use App\Bridge\Tools\DispatchOutcome;
use App\Models\AgentDispatch;
use App\Models\CiAwait;
use App\Models\CiHeadRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CallingSeatSeal;
use Tests\TestCase;

/**
 * The per-head aggregate `ci_settled` end to end (card#11667): `workflow_run` deliveries through
 * the real webhook route, the real `CoordinationClassifier` `impl-ci-wake` family, and the
 * dispatcher — with the seat's channel faked and every other request refused
 * (`Tests\TestCase` runs `Http::preventStrayRequests()`), so a GitHub read would fail the test.
 */
class CiHeadAggregateTest extends TestCase
{
    use RefreshDatabase;

    private const REPO = 'octo/widgets';

    private const SHA = '0123456789abcdef0123456789abcdef01234567';

    private const NEW_SHA = 'fedcba9876543210fedcba9876543210fedcba98';

    private const REPO_ID = 7001;

    private const FORK_REPO_ID = 7999;

    private const HOOK_SECRET = 'ci-head-hook-secret'; // gitleaks:allow — test fixture

    private const PORT = 8711;

    private string $dir;

    /** What the faked GitHub runs read answers: a run list, or a status code to fail with. */
    private array|int|null $github = null;

    /** @var array<int, string> each PR's current head, as a delivery's `pull_requests[].head.sha` names it; a PR not listed is at the run's own head */
    private array $prHeads = [];

    /** @var array<int, string> each PR's head branch (`head.ref`); a PR not listed is on `pr-<number>` */
    private array $prBranches = [];

    /** `ref` sends no branch on the run or its PRs, `repo` no head repository, `sha` no PR head SHA, `number` no PR number, `head_sha` no run head SHA; null sends them all */
    private ?string $omit = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/ci-head-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/state');
        File::ensureDirectoryExists($this->dir.'/github');
        foreach (['github/token' => 'gh-read-token', 'github/webhook-secret-scope-octo%2Fwidgets' => self::HOOK_SECRET] as $file => $value) {
            File::put($this->dir.'/'.$file, $value);   // gitleaks:allow — test fixture
            chmod($this->dir.'/'.$file, 0o600);
        }
        $this->writeSeat();
        config([
            'bridge.config_dir' => $this->dir,
            'bridge.secret_dir' => $this->dir,
            'bridge.state_dir' => $this->dir.'/state',
            'bridge.inbox_layout' => 'shared',
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
            'bridge.jobs.enabled' => false,
            'bridge.ci_await.ttl' => 21600,
        ]);
        Http::fake(['127.0.0.1:*' => Http::response('ok', 200)]);
        Carbon::setTestNow('2026-10-10T10:00:00.000Z');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_a_head_with_every_run_green_gets_exactly_one_aggregate_and_no_per_run_success(): void
    {
        $this->requestAll([1 => 'CI', 2 => 'Lint', 3 => 'Docs']);

        $this->complete(1, 'CI', 'success');
        $this->complete(2, 'Lint', 'success');
        $this->assertSame([], $this->kinds(), 'nothing is sent while a run is still open');
        $this->complete(3, 'Docs', 'skipped');

        $this->assertSame(['ci_settled'], $this->kinds());
        $this->assertSame(['ci_settled'], $this->pushedKinds());
        $settled = $this->inbox()[0];
        $this->assertSame('green', $settled['payload']['runs_verdict']);
        $this->assertSame(17, $settled['payload']['pr']);
        $this->assertSame(['CI', 'Lint', 'Docs'], array_column($settled['payload']['runs'], 'workflow'));
        $this->assertSame(['success', 'success', 'skipped'], array_column($settled['payload']['runs'], 'conclusion'));
        $this->assertSame('ci:'.self::REPO.'@'.self::SHA, $settled['subject_id']);
        $this->assertStringContainsString('GREEN', $settled['summary']);
        $this->assertStringContainsString('ci-read stays the authoritative verdict', $settled['summary']);
        $this->assertNoGitHubRead();
    }

    public function test_a_failed_run_still_wakes_at_once_and_the_aggregate_is_red(): void
    {
        $this->requestAll([1 => 'CI', 2 => 'Lint']);

        $this->complete(1, 'CI', 'failure');

        $this->assertSame(['impl_ci_failed'], $this->kinds(), 'the failure is delivered on its own run, before the head settles');
        $this->assertSame(['impl_ci_failed'], $this->pushedKinds());

        $this->complete(2, 'Lint', 'success');

        $this->assertSame(['impl_ci_failed', 'ci_settled'], $this->kinds());
        $this->assertSame('red', $this->inbox()[1]['payload']['runs_verdict']);
        $this->assertEquals([['workflow' => 'CI', 'conclusion' => 'failure', 'html_url' => 'https://github.com/octo/widgets/actions/runs/1']], $this->inbox()[1]['payload']['non_success_runs']);
        $this->assertStringContainsString('RED — CI → failure (https://github.com/octo/widgets/actions/runs/1)', $this->inbox()[1]['summary']);
    }

    public function test_a_head_whose_last_run_fails_settles_red(): void
    {
        $this->requestAll([1 => 'CI', 2 => 'Lint']);

        $this->complete(1, 'CI', 'success');
        $this->complete(2, 'Lint', 'timed_out');

        $this->assertSame(['impl_ci_failed', 'ci_settled'], $this->kinds());
        $this->assertSame('red', $this->lastSettled()['payload']['runs_verdict']);
    }

    public function test_a_cancelled_run_superseded_by_a_newer_run_of_its_workflow_does_not_turn_the_head_red(): void
    {
        $this->deliver('requested', 1, 'CI', null, runNumber: 1);
        $this->deliver('requested', 2, 'Lint', null, workflowId: 2002);
        $this->deliver('requested', 3, 'CI', null, runNumber: 2);
        $this->complete(1, 'CI', 'cancelled', runNumber: 1);
        $this->complete(2, 'Lint', 'success', workflowId: 2002);
        $this->assertNotContains('ci_settled', $this->kinds(), 'the newer CI run decides, and it is still open');

        $this->complete(3, 'CI', 'success', runNumber: 2);

        $settled = $this->lastSettled();
        $this->assertSame('green', $settled['payload']['runs_verdict']);
        $this->assertSame([true, false, false], array_column($settled['payload']['runs'], 'superseded'));
        $this->assertSame(1, count(array_keys($this->kinds(), 'ci_settled')));
        $this->assertNotContains('impl_ci', $this->kinds(), 'a superseded cancelled run is carried by the aggregate, not reported on its own');
    }

    public function test_an_unsuperseded_cancelled_run_makes_the_aggregate_red(): void
    {
        $this->requestAll([1 => 'CI', 2 => 'Lint']);

        $this->complete(1, 'CI', 'cancelled');
        $this->complete(2, 'Lint', 'success');

        $this->assertSame(['impl_ci', 'ci_settled'], $this->kinds(), 'an unsuperseded cancelled run keeps its own impl_ci, and the head settles red as well');
        $settled = $this->lastSettled();
        $this->assertSame('red', $settled['payload']['runs_verdict']);
        $this->assertStringContainsString('CI → cancelled', $settled['summary']);
    }

    public function test_an_unsuperseded_cancelled_run_is_reported_though_its_head_never_settles(): void
    {
        $this->requestAll([1 => 'CI', 2 => 'Lint']);

        $this->complete(1, 'CI', 'cancelled');

        $this->assertSame(['impl_ci'], $this->kinds(), 'the report does not wait on the aggregate: Lint is still open, so no ci_settled yet');
    }

    public function test_an_unsuperseded_cancelled_run_is_reported_when_its_run_was_never_tracked(): void
    {
        // No `requested` delivery and a tracker that holds nothing for the head: nothing says a
        // newer run supersedes it, so it is reported.
        $this->complete(1, 'CI', 'cancelled');

        $this->assertContains('impl_ci', $this->kinds());
    }

    public function test_a_red_aggregate_names_every_run_that_did_not_succeed_with_its_url(): void
    {
        $this->requestAll([1 => 'CI', 2 => 'Lint', 3 => 'Docs', 4 => 'Labels', 5 => 'Build']);

        $this->complete(1, 'CI', 'failure');
        $this->complete(2, 'Lint', 'cancelled');
        $this->complete(3, 'Docs', 'neutral');
        $this->complete(4, 'Labels', 'skipped');
        $this->complete(5, 'Build', 'success');

        $this->assertSame(['impl_ci_failed', 'impl_ci', 'ci_settled'], $this->kinds(), 'the failure and the unsuperseded cancelled run are delivered per run; neutral, skipped and success are not');
        $settled = $this->lastSettled();
        $this->assertSame('red', $settled['payload']['runs_verdict']);
        $this->assertEquals([
            ['workflow' => 'CI', 'conclusion' => 'failure', 'html_url' => 'https://github.com/octo/widgets/actions/runs/1'],
            ['workflow' => 'Lint', 'conclusion' => 'cancelled', 'html_url' => 'https://github.com/octo/widgets/actions/runs/2'],
            ['workflow' => 'Docs', 'conclusion' => 'neutral', 'html_url' => 'https://github.com/octo/widgets/actions/runs/3'],
        ], $settled['payload']['non_success_runs']);
        $this->assertStringContainsString('Lint → cancelled (https://github.com/octo/widgets/actions/runs/2)', $settled['summary']);
    }

    public function test_a_failure_made_non_wake_by_the_workflow_filter_keeps_its_per_run_impl_ci(): void
    {
        File::put($this->dir.'/seat-a.yml', (string) str_replace("    impl_non_wake_disposition: inbox_stage\n", "    impl_non_wake_disposition: inbox_stage\n    ci_failure_workflow_patterns: ['deploy']\n", (string) File::get($this->dir.'/seat-a.yml')));
        $this->requestAll([1 => 'CI']);

        $this->complete(1, 'CI', 'failure');

        $this->assertSame(['impl_ci', 'ci_settled'], $this->kinds());
    }

    public function test_a_run_that_starts_after_the_aggregate_settles_the_head_again(): void
    {
        $this->requestAll([1 => 'CI']);
        $this->complete(1, 'CI', 'success');
        $this->assertSame(['ci_settled'], $this->kinds());

        // An `on: workflow_run` follow-on on the same head, created after the first settle.
        $this->deliver('requested', 9, 'Deploy preview', null, workflowId: 9009);
        $this->assertSame(['ci_settled'], $this->kinds(), 'an open run is not a settled head');
        $this->complete(9, 'Deploy preview', 'success', workflowId: 9009);

        $this->assertSame(['ci_settled', 'ci_settled'], $this->kinds());
        $this->assertSame(['CI', 'Deploy preview'], array_column($this->lastSettled()['payload']['runs'], 'workflow'));
    }

    public function test_the_same_settled_state_is_never_sent_twice(): void
    {
        $this->deliver('requested', 1, 'CI', null, runNumber: 1);
        $this->deliver('requested', 3, 'CI', null, runNumber: 2);
        $this->complete(3, 'CI', 'success', runNumber: 2);
        $this->assertSame(['ci_settled'], $this->kinds(), 'the newer run decides; the older one is superseded');

        // The superseded run finishes after the head settled: another completed delivery for the
        // head, and the same deciding runs — the same state. (A byte-identical redelivery never
        // gets this far: its delivery id is the body's hash, deduped before dispatch.)
        $this->complete(1, 'CI', 'cancelled', runNumber: 1);
        $this->deliver('requested', 3, 'CI', null, runNumber: 2);

        $this->assertSame(['ci_settled'], $this->kinds(), 'no per-run impl_ci for the cancelled run, and no second ci_settled');
        $this->assertSame('completed', CiHeadRun::query()->where('run_id', 3)->value('status'), 'a late requested never moves the run backwards');
    }

    public function test_a_re_run_that_turns_green_settles_the_head_again(): void
    {
        $this->requestAll([1 => 'CI']);
        $this->complete(1, 'CI', 'failure');
        $this->deliver('requested', 1, 'CI', null, attempt: 2);
        $this->complete(1, 'CI', 'success', attempt: 2);

        $this->assertSame(['impl_ci_failed', 'ci_settled', 'ci_settled'], $this->kinds());
        $this->assertSame(['red', 'green'], array_map(static fn (array $l): string => $l['payload']['runs_verdict'], array_values(array_filter($this->inbox(), static fn (array $l): bool => $l['kind'] === 'ci_settled'))));
    }

    public function test_per_run_delivery_keeps_the_old_behaviour_and_sends_no_aggregate(): void
    {
        $this->writeSeat(delivery: 'per_run');
        $this->requestAll([1 => 'CI', 2 => 'Lint']);

        $this->complete(1, 'CI', 'success');
        $this->complete(2, 'Lint', 'success');

        $this->assertSame(['impl_ci', 'impl_ci'], $this->kinds());
        $this->assertSame(['impl_ci', 'impl_ci'], $this->pushedKinds());
    }

    public function test_an_agent_that_drops_non_wake_ci_gets_no_aggregate_either(): void
    {
        $this->writeSeat(disposition: null);
        $this->requestAll([1 => 'CI']);

        $this->complete(1, 'CI', 'success');

        $this->assertSame([], $this->kinds(), 'the aggregate goes only where per-run impl_ci went');
    }

    public function test_without_route_intents_the_aggregate_is_staged_and_not_pushed_like_impl_ci(): void
    {
        $this->writeSeat(routeIntents: false);
        $this->requestAll([1 => 'CI']);

        $this->complete(1, 'CI', 'success');

        $this->assertSame(['ci_settled'], $this->kinds());
        $this->assertSame([], $this->pushedKinds());
    }

    public function test_the_aggregate_names_its_basis_and_does_not_say_every_run_on_the_head_is_terminal(): void
    {
        // card#11938's shape: GitHub holds a second workflow, queued, that no delivery has told the bridge of.
        $this->requestAll([1 => 'CI']);

        $this->complete(1, 'CI', 'success');

        $settled = $this->lastSettled();
        $this->assertStringStartsWith('ci_head:', $settled['id']);
        $this->assertSame('delivered_runs', $settled['payload']['basis']);
        $this->assertArrayHasKey('all_terminal', $settled['payload']);
        $this->assertNull($settled['payload']['all_terminal'], 'the aggregate read no run list, so it cannot say every run on the head is terminal');
        $this->assertStringNotContainsString('CI settled on', $settled['summary']);
        $this->assertStringContainsString('every workflow run delivered so far is complete', $settled['summary']);
        $this->assertNoGitHubRead();
    }

    public function test_an_awaited_head_with_a_partial_delivered_set_gets_no_aggregate_and_settles_from_the_awaits_read(): void
    {
        $this->awaitHead();
        $this->githubLists([[1, 'CI', 'completed', 'success'], [2, 'Lint', 'queued', null]]);
        $this->requestAll([1 => 'CI']);

        $this->complete(1, 'CI', 'success');

        $this->assertSame([], $this->kinds(), 'every run delivered so far is complete, but GitHub lists one that is not, and the seat waits on GitHub\'s list');
        $this->assertSame([], $this->pushedKinds());
        $this->assertSame(1, CiAwait::query()->count());
        $this->assertSame(0, DB::table('ci_head_settlements')->count(), 'nothing is recorded as sent to the awaiting seat');

        $this->githubLists([[1, 'CI', 'completed', 'success'], [2, 'Lint', 'completed', 'success']]);
        $this->complete(2, 'Lint', 'success');

        $this->assertSame(['ci_settled'], $this->kinds());
        $this->assertSame(['ci_settled'], $this->pushedKinds());
        $settled = $this->lastSettled();
        $this->assertStringStartsWith('ci_await:', $settled['id'], 'the await\'s own event');
        $this->assertSame('github_read', $settled['payload']['basis']);
        $this->assertTrue($settled['payload']['all_terminal']);
        $this->assertSame(['CI', 'Lint'], array_column($settled['payload']['runs'], 'workflow'));
        $this->assertSame(0, CiAwait::query()->count());
    }

    public function test_an_awaited_head_whose_delivered_runs_match_github_is_settled_by_the_awaits_event_not_the_aggregates(): void
    {
        $this->awaitHead();
        // The list lags the last delivery; the await's read counts the delivered run as completed.
        $this->githubLists([[1, 'CI', 'completed', 'success'], [2, 'Lint', 'in_progress', null]]);
        $this->requestAll([1 => 'CI', 2 => 'Lint']);

        $this->complete(1, 'CI', 'success');
        $this->complete(2, 'Lint', 'success');

        $this->assertSame(['ci_settled'], $this->kinds());
        $this->assertSame(['ci_settled'], $this->pushedKinds());
        $settled = $this->lastSettled();
        $this->assertStringStartsWith('ci_await:', $settled['id'], 'the aggregate recorded no state for the awaited seat, so the await\'s settle was not silenced as already sent');
        $this->assertSame('github_read', $settled['payload']['basis']);
        $this->assertSame(0, CiAwait::query()->count());
    }

    public function test_a_ci_await_registered_after_the_aggregate_gets_its_own_ci_settled_from_its_read(): void
    {
        $this->requestAll([1 => 'CI']);
        $this->complete(1, 'CI', 'success');
        $this->githubLists([[1, 'CI', 'completed', 'success']]);

        $out = $this->callTool('ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertTrue($out->ok, json_encode($out->body()) ?: '');
        $this->assertSame('settled', $out->body()['result']['state']);
        $this->assertSame(['ci_settled', 'ci_settled'], $this->kinds(), 'the aggregate\'s event, then the await\'s answer from GitHub\'s list');
        $this->assertSame(['delivered_runs', 'github_read'], $this->settledBases());
        $this->assertSame(0, CiAwait::query()->count());
    }

    public function test_a_ci_await_whose_registration_read_failed_is_still_sent_its_ci_settled_after_the_aggregate_staged_the_same_state(): void
    {
        $this->writeSeat(routeIntents: false);   // the aggregate is staged only: nothing reaches the seat live
        $this->requestAll([1 => 'CI']);
        $this->complete(1, 'CI', 'success');
        $this->githubFails();
        $out = $this->callTool('ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);
        $this->assertNotSame('settled', $out->body()['result']['state']);
        $this->assertSame(1, CiAwait::query()->count());

        $this->githubLists([[1, 'CI', 'completed', 'success']]);
        $this->app->make(CiAwaitService::class)->sweepUnsettled(10, 0);

        $this->assertSame(0, CiAwait::query()->count());
        $this->assertSame(['delivered_runs', 'github_read'], $this->settledBases(), 'the sweep\'s settle of the same state is sent, not dropped as already sent');
        $this->assertSame(['ci_settled'], $this->pushedKinds(), 'the await promises a push');
    }

    public function test_a_ci_await_that_settled_first_is_not_followed_by_the_aggregate_for_the_same_state(): void
    {
        $this->requestAll([1 => 'CI', 2 => 'Lint']);
        $this->complete(1, 'CI', 'success');
        // The list is ahead of the webhook: it already shows run 2 finished.
        $this->githubLists([[1, 'CI', 'completed', 'success'], [2, 'Lint', 'completed', 'success']]);
        $out = $this->callTool('ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);
        $this->assertSame('settled', $out->body()['result']['state']);
        $this->assertSame(['ci_settled'], $this->kinds());

        $this->complete(2, 'Lint', 'success');

        $this->assertSame(['ci_settled'], $this->kinds(), 'the delivery that settles the tracked runs finds the state already sent');
    }

    public function test_after_an_await_is_answered_a_new_state_of_the_head_is_sent_by_the_aggregate_naming_its_basis(): void
    {
        $this->awaitHead();
        $this->githubLists([[1, 'CI', 'completed', 'success']]);
        $this->requestAll([1 => 'CI']);
        $this->complete(1, 'CI', 'success');
        $this->assertSame(['github_read'], $this->settledBases());

        // A re-run once the await is gone: the seat is an agent with no await on the head again.
        $this->deliver('requested', 1, 'CI', null, attempt: 2);
        $this->complete(1, 'CI', 'success', attempt: 2);

        $this->assertSame(['github_read', 'delivered_runs'], $this->settledBases());
        $this->assertSame(['ci_settled', 'ci_settled'], $this->pushedKinds());
    }

    public function test_a_cancelled_await_silences_the_aggregate_for_that_seat_but_not_for_a_seat_that_never_waited(): void
    {
        $this->writeSeat(name: 'seat-b');
        $this->awaitHead();
        $cancel = $this->callTool('ci_await_cancel', ['repo' => self::REPO, 'head_sha' => self::SHA]);
        $this->assertTrue($cancel->ok, json_encode($cancel->body()) ?: '');
        $this->assertTrue($cancel->body()['result']['cancelled']);

        $this->requestAll([1 => 'CI', 2 => 'Lint']);
        $this->complete(1, 'CI', 'success');
        $this->complete(2, 'Lint', 'success');
        // A re-run is a new settled state of the head: still nothing for the seat that cancelled.
        $this->deliver('requested', 1, 'CI', null, attempt: 2);
        $this->complete(1, 'CI', 'success', attempt: 2);

        $this->assertSame([], $this->kinds('seat-a'), 'the seat cancelled its wait on this head, so no ci_settled reaches it from either sender');
        $this->assertSame(['ci_settled', 'ci_settled'], $this->kinds('seat-b'), 'a seat that never waited still gets the aggregate, once per settled state');
        $this->assertSame(['aggregate', 'aggregate'], $this->settledSources('seat-b'));
        $this->assertSame(['ci_settled', 'ci_settled'], $this->pushedKinds(), 'only seat-b\'s events are pushed');
        $this->assertSame(0, DB::table('ci_head_settlements')->where('agent', 'seat-a')->count(), 'nothing is recorded as sent to the seat that cancelled');
    }

    public function test_a_cancel_that_removed_nothing_does_not_silence_the_aggregate(): void
    {
        $cancel = $this->callTool('ci_await_cancel', ['repo' => self::REPO, 'head_sha' => self::SHA]);
        $this->assertFalse($cancel->body()['result']['cancelled']);

        $this->requestAll([1 => 'CI']);
        $this->complete(1, 'CI', 'success');

        $this->assertSame(['ci_settled'], $this->kinds('seat-a'), 'a hook may cancel unconditionally: cancelled: false mutes nothing');
        $this->assertSame(['aggregate'], $this->settledSources('seat-a'));
    }

    public function test_a_new_ci_await_after_a_cancel_gets_events_again_from_both_senders(): void
    {
        $this->awaitHead();
        $this->assertTrue($this->callTool('ci_await_cancel', ['repo' => self::REPO, 'head_sha' => self::SHA])->body()['result']['cancelled']);
        $this->githubLists([[1, 'CI', 'queued', null]]);
        $out = $this->callTool('ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);
        $this->assertSame('waiting', $out->body()['result']['state'], json_encode($out->body()) ?: '');

        $this->githubLists([[1, 'CI', 'completed', 'success']]);
        $this->requestAll([1 => 'CI']);
        $this->complete(1, 'CI', 'success');
        $this->assertSame(['wait'], $this->settledSources('seat-a'), 'the new wait is answered from its own read');
        $this->assertSame(['github_read'], $this->settledBases());

        // The wait is answered and gone; registering again cleared the cancel, so the seat is like
        // any other agent of the aggregate's and a new state of the head reaches it.
        $this->deliver('requested', 1, 'CI', null, attempt: 2);
        $this->complete(1, 'CI', 'success', attempt: 2);

        $this->assertSame(['wait', 'aggregate'], $this->settledSources('seat-a'));
        $this->assertSame(['ci_settled', 'ci_settled'], $this->pushedKinds());
    }

    public function test_a_failure_on_a_pr_head_a_newer_push_replaced_does_not_wake_a_surgical_seat(): void
    {
        // The seat shape that wakes on every CI failure: default `drop`, channel not routed, so the
        // family hand-emits the push.
        $this->writeSeat(disposition: null, routeIntents: false);
        $this->requestAll([1 => 'Security', 2 => 'CI']);
        $this->replaceHead();

        $this->complete(1, 'Security', 'failure');

        $this->assertSame([], $this->kinds(), 'nobody acts on the CI of a head its PR has replaced');
        $this->assertSame([], $this->pushedKinds());
        $this->assertSame(CoordinationClassifier::IMPL_CI_HEAD_REPLACED, AgentDispatch::query()->latest('id')->value('reason'));
    }

    public function test_on_a_routed_seat_a_replaced_head_stages_no_per_run_event_and_its_ci_settled_is_not_pushed(): void
    {
        // The 2026-12-16 shape: the push cancels the old head's runs, and one of them failed first.
        $this->requestAll([1 => 'CI', 2 => 'Lint', 3 => 'Docs']);
        $this->replaceHead();

        $this->complete(1, 'CI', 'cancelled');
        $this->complete(2, 'Lint', 'failure');
        $this->complete(3, 'Docs', 'success');

        $this->assertSame(['ci_settled'], $this->kinds(), 'no impl_ci_failed and no impl_ci for an unsuperseded cancel: staging is routing on this channel');
        $this->assertSame([], $this->pushedKinds(), 'the head\'s ci_settled is the inbox record, not a wake');
        $settled = $this->lastSettled();
        $this->assertSame('aggregate', $settled['payload']['source']);
        $this->assertEquals([['pr' => 17, 'head_sha' => self::NEW_SHA]], $settled['payload']['replaced_by']);
        $this->assertStringContainsString('Newer pushes moved every PR off this head (PR #17 is now at '.substr(self::NEW_SHA, 0, 12).')', $settled['summary']);
    }

    public function test_on_an_unrouted_inbox_stage_seat_a_replaced_heads_failure_is_staged_as_a_quiet_impl_ci(): void
    {
        $this->writeSeat(routeIntents: false);
        $this->requestAll([1 => 'CI']);
        $this->replaceHead();

        $this->complete(1, 'CI', 'failure');

        $this->assertSame(['impl_ci', 'ci_settled'], $this->kinds(), 'kept in the inbox digest like any other non-wake run');
        $this->assertSame([], $this->pushedKinds());
    }

    public function test_the_replacing_heads_own_failure_still_wakes(): void
    {
        foreach (['surgical' => [null, false], 'routed' => ['inbox_stage', true]] as $seat => [$disposition, $routed]) {
            $this->writeSeat(disposition: $disposition, routeIntents: $routed, name: "seat-{$seat}");
        }
        File::delete($this->dir.'/seat-a.yml');
        $this->requestAll([1 => 'CI']);
        $this->replaceHead();

        $this->deliver('completed', 101, 'CI', 'failure', headSha: self::NEW_SHA);

        $this->assertSame(['impl_ci_failed'], $this->kinds('seat-surgical'));
        $this->assertSame(['impl_ci_failed', 'ci_settled'], $this->kinds('seat-routed'), 'the new head\'s only run is complete, so it settles too');
        $this->assertEqualsCanonicalizing(['impl_ci_failed', 'impl_ci_failed', 'ci_settled'], $this->pushedKinds());
    }

    public function test_a_head_pushed_again_after_it_was_replaced_is_current_again(): void
    {
        $this->writeSeat(disposition: null, routeIntents: false);
        $this->requestAll([1 => 'CI']);
        $this->replaceHead();
        // The branch is reset back to the old commit, which is the PR's head again.
        $this->prHeads[17] = self::SHA;
        $this->deliver('requested', 102, 'CI', null);

        $this->complete(102, 'CI', 'failure');

        $this->assertSame(['impl_ci_failed'], $this->pushedKinds());
    }

    public function test_an_explicit_ci_await_on_a_replaced_head_is_still_answered_and_says_it_was_replaced(): void
    {
        $this->writeSeat(disposition: null, routeIntents: false);
        $this->awaitHead();
        $this->githubLists([[1, 'CI', 'completed', 'cancelled']]);
        $this->requestAll([1 => 'CI']);
        $this->replaceHead();

        $this->complete(1, 'CI', 'cancelled');

        $this->assertSame(['ci_settled'], $this->kinds());
        $this->assertSame(['ci_settled'], $this->pushedKinds(), 'the seat asked: its answer is pushed whatever became of the head');
        $settled = $this->lastSettled();
        $this->assertSame('wait', $settled['payload']['source']);
        $this->assertSame('red', $settled['payload']['runs_verdict']);
        $this->assertEquals([['pr' => 17, 'head_sha' => self::NEW_SHA]], $settled['payload']['replaced_by']);
        $this->assertSame(0, CiAwait::query()->count());
    }

    public function test_a_failure_on_a_commit_another_open_pr_still_has_as_its_head_wakes(): void
    {
        // PR #17 and PR #18 both sit on SHA; #17's run is the newer. #17 then moves on; #18 has not.
        $this->writeSeat(disposition: null, routeIntents: false);
        $this->deliver('requested', 1, 'CI', null, prs: [18], branch: 'pr-18');
        $this->deliver('requested', 2, 'CI', null, prs: [17]);
        $this->replaceHead();

        $this->complete(1, 'CI', 'failure', prs: [18], branch: 'pr-18');

        $this->assertSame(['impl_ci_failed'], $this->kinds(), 'SHA is still PR #18\'s head');
        $this->assertSame(['impl_ci_failed'], $this->pushedKinds());
    }

    public function test_a_run_naming_two_prs_of_which_only_one_moved_wakes(): void
    {
        $this->writeSeat(disposition: null, routeIntents: false);
        $this->requestAll([1 => 'CI'], prs: [17, 18]);
        $this->replaceHead();

        $this->complete(1, 'CI', 'failure', prs: [17, 18]);

        $this->assertSame(['impl_ci_failed'], $this->pushedKinds());
    }

    public function test_a_run_naming_two_prs_that_both_moved_does_not_wake(): void
    {
        // Two PRs from one branch, to two bases: a push to the branch moves both. No run on the new
        // head has been delivered yet: the completing delivery's own `pull_requests` says so.
        $this->writeSeat(disposition: null, routeIntents: false);
        $this->prBranches = [17 => 'pr-17', 18 => 'pr-17'];
        $this->requestAll([1 => 'CI'], prs: [17, 18]);
        $this->prHeads = [17 => self::NEW_SHA, 18 => self::NEW_SHA];

        $this->complete(1, 'CI', 'failure', prs: [17, 18]);

        $this->assertSame([], $this->kinds());
        $this->assertSame([], $this->pushedKinds());
        $this->assertSame(CoordinationClassifier::IMPL_CI_HEAD_REPLACED, AgentDispatch::query()->latest('id')->value('reason'));
    }

    public function test_a_fork_run_listing_a_same_named_branchs_moved_pr_wakes(): void
    {
        // A fork's PR from `patch-1` fails while this repository's own `patch-1` PR (#17) has moved
        // on. GitHub can list #17 on the fork's run by branch name alone, and its tracked runs
        // recorded #17 too: nothing but the head repository tells them apart.
        $this->writeSeat(disposition: null, routeIntents: false);
        $this->prBranches = [17 => 'patch-1'];
        $this->deliver('requested', 1, 'CI', null, branch: 'patch-1', headRepoId: self::FORK_REPO_ID);
        $this->prHeads = [17 => self::NEW_SHA];

        $this->deliver('completed', 1, 'CI', 'failure', branch: 'patch-1', headRepoId: self::FORK_REPO_ID);

        $this->assertSame(['impl_ci_failed'], $this->kinds());
        $this->assertSame(['impl_ci_failed'], $this->pushedKinds());
    }

    public function test_a_listed_pr_from_another_branch_of_this_repository_wakes(): void
    {
        // A PR listed by head SHA alone whose head has since moved elsewhere is not one this run's
        // branch belongs to, so it says nothing about this run's commit.
        $this->writeSeat(disposition: null, routeIntents: false);
        $this->prBranches = [17 => 'other-branch'];
        $this->requestAll([1 => 'CI']);
        $this->prHeads = [17 => self::NEW_SHA];

        $this->complete(1, 'CI', 'failure');

        $this->assertSame(['impl_ci_failed'], $this->pushedKinds());
    }

    /**
     * A delivery the match cannot read cannot show the PR moved off this run's commit: no branch, no
     * head repository (`head.repo` is null for a deleted fork), no PR head SHA or number, no run head
     * SHA. The earlier delivery names no PR, so no tracked PR stands in for the check under test.
     */
    #[DataProvider('unmatchableFields')]
    public function test_a_run_whose_listed_pr_cannot_be_matched_wakes(string $field): void
    {
        $this->writeSeat(disposition: null, routeIntents: false);
        $this->deliver('requested', 1, 'CI', null, prs: []);
        $this->prHeads = [17 => self::NEW_SHA];
        $this->omit = $field;

        $this->complete(1, 'CI', 'failure');

        $this->assertSame(['impl_ci_failed'], $this->pushedKinds());
    }

    /** @return array<string, array{string}> */
    public static function unmatchableFields(): array
    {
        return ['branch' => ['ref'], 'repository' => ['repo'], 'pr head SHA' => ['sha'], 'pr number' => ['number'], 'run head SHA' => ['head_sha']];
    }

    public function test_a_pull_request_run_listing_no_pr_wakes(): void
    {
        $this->writeSeat(disposition: null, routeIntents: false);
        $this->deliver('requested', 1, 'CI', null, prs: []);

        $this->deliver('completed', 1, 'CI', 'failure', prs: []);

        $this->assertSame(['impl_ci_failed'], $this->kinds());
        $this->assertSame(['impl_ci_failed'], $this->pushedKinds());
    }

    public function test_a_pr_a_tracked_run_of_the_head_named_and_the_delivery_does_not_keeps_the_wake(): void
    {
        // The delivery names only the PR that moved; an earlier run of the same commit named PR #18,
        // which nothing says has moved.
        $this->writeSeat(disposition: null, routeIntents: false);
        $this->deliver('requested', 2, 'Lint', null, prs: [18]);
        $this->requestAll([1 => 'CI']);
        $this->replaceHead();

        $this->complete(1, 'CI', 'failure');

        $this->assertSame(['impl_ci_failed'], $this->pushedKinds());
    }

    public function test_a_ci_settled_for_a_head_nobody_replaced_says_so(): void
    {
        $this->requestAll([1 => 'CI']);

        $this->complete(1, 'CI', 'success');

        $this->assertArrayHasKey('replaced_by', $this->lastSettled()['payload']);
        $this->assertNull($this->lastSettled()['payload']['replaced_by']);
        $this->assertSame(['ci_settled'], $this->pushedKinds());
    }

    /**
     * A base-branch run is never held back, even when its delivery names a PR whose head has moved
     * off the commit — GitHub lists a PR on a run by head branch as well as head SHA.
     */
    #[DataProvider('baseBranchEvents')]
    public function test_a_base_branch_failure_always_wakes(string $event): void
    {
        $this->writeSeat(disposition: null, routeIntents: false);
        $this->requestAll([1 => 'CI']);
        $this->deliver('requested', 50, 'Dependency advisory ref matrix', null, event: $event);
        $this->replaceHead();

        $this->deliver('completed', 50, 'Dependency advisory ref matrix', 'failure', event: $event);

        $this->assertSame(['impl_ci_failed'], $this->kinds());
        $this->assertSame(['impl_ci_failed'], $this->pushedKinds());
    }

    /** @return array<string, array{string}> */
    public static function baseBranchEvents(): array
    {
        return ['scheduled' => ['schedule'], 'push' => ['push'], 'dispatched' => ['workflow_dispatch']];
    }

    // ---- helpers -------------------------------------------------------------------------

    /** A newer push to PR #17: its head moves to {@see NEW_SHA}, whose first run is requested. */
    private function replaceHead(): void
    {
        $this->prHeads[17] = self::NEW_SHA;
        $this->deliver('requested', 101, 'CI', null, headSha: self::NEW_SHA);
    }

    private function awaitHead(): void
    {
        CiAwait::query()->create(['agent' => 'seat-a', 'repo' => self::REPO, 'repo_name' => self::REPO, 'head_sha' => self::SHA, 'pr' => 17, 'expires_at' => Carbon::now()->addHour()]);
    }

    /** @param  list<array{0: int, 1: string, 2: string, 3: ?string}>  $runs  [id, name, status, conclusion] */
    private function githubLists(array $runs): void
    {
        $this->fakeGitHub();
        $this->github = $this->listOf($runs);
    }

    private function githubFails(int $status = 503): void
    {
        $this->fakeGitHub();
        $this->github = $status;
    }

    private function fakeGitHub(): void
    {
        if ($this->github === null) {
            Http::fake([
                // Every run's jobs are finished (card#12072): the await's jobs read is not this file's subject.
                'api.github.com/repos/octo/widgets/actions/runs/*/jobs*' => Http::response(['total_count' => 1, 'jobs' => [['id' => 1001, 'name' => 'build', 'status' => 'completed', 'conclusion' => 'success']]]),
                'api.github.com/repos/octo/widgets/actions/runs?*' => fn () => is_int($this->github) ? Http::response('unavailable', $this->github) : Http::response($this->github),
            ]);
        }
    }

    /** @return list<?string> the `basis` of each staged `ci_settled`, in inbox order */
    private function settledBases(): array
    {
        return array_values(array_map(
            static fn (array $l): ?string => $l['payload']['basis'] ?? null,
            array_filter($this->inbox(), static fn (array $l): bool => $l['kind'] === 'ci_settled'),
        ));
    }

    /** @return list<?string> the `source` of each `ci_settled` staged to `$agent`, in inbox order */
    private function settledSources(string $agent): array
    {
        return array_values(array_map(
            static fn (array $l): ?string => $l['payload']['source'] ?? null,
            array_filter($this->inbox(), static fn (array $l): bool => $l['kind'] === 'ci_settled' && $l['agent'] === $agent),
        ));
    }

    private function writeSeat(?string $disposition = 'inbox_stage', bool $routeIntents = true, ?string $delivery = null, string $name = 'seat-a'): void
    {
        File::put($this->dir."/{$name}.yml", "subscriptions:\n  - provider: github\n    scopes: [".self::REPO."]\n"
            ."classifier:\n  class: '".CoordinationClassifier::class."'\n  config:\n    families: ['impl-ci-wake']\n"
            .($disposition === null ? '' : "    impl_non_wake_disposition: {$disposition}\n")
            .($delivery === null ? '' : "    impl_ci_delivery: {$delivery}\n")
            ."channel:\n  url: http://127.0.0.1:".self::PORT."/\n  route_intents: ".($routeIntents ? 'true' : 'false')."\n");
    }

    /** @param  array<int, string>  $runs  run id => workflow name */
    /** @param  list<int>  $prs */
    private function requestAll(array $runs, array $prs = [17], string $branch = 'pr-17'): void
    {
        foreach ($runs as $id => $name) {
            $this->deliver('requested', $id, $name, null, prs: $prs, branch: $branch);
        }
    }

    /** @param  list<int>  $prs */
    private function complete(int $runId, string $name, string $conclusion, ?int $runNumber = null, ?int $workflowId = null, int $attempt = 1, array $prs = [17], string $branch = 'pr-17'): void
    {
        $this->deliver('completed', $runId, $name, $conclusion, $runNumber, $workflowId, $attempt, prs: $prs, branch: $branch);
    }

    /**
     * A run's workflow id defaults to one per name, so two names are two workflows. A run defaults to
     * PR #17 on {@see SHA}, from branch `pr-17` in this repository. Each PR in `$prs` is sent as
     * GitHub sends it: its current head SHA from {@see $prHeads}, its branch from
     * {@see $prBranches} and this repository as its head repository; `$prs` empty sends an empty
     * `pull_requests`.
     *
     * @param  list<int>  $prs
     */
    private function deliver(string $action, int $runId, string $name, ?string $conclusion, ?int $runNumber = null, ?int $workflowId = null, int $attempt = 1, string $headSha = self::SHA, array $prs = [17], string $event = 'pull_request', string $branch = 'pr-17', int $headRepoId = self::REPO_ID): TestResponse
    {
        $body = (string) json_encode([
            'action' => $action,
            'workflow_run' => [
                'id' => $runId, 'name' => $name, 'workflow_id' => $workflowId ?? crc32($name), 'run_number' => $runNumber ?? $runId,
                'head_sha' => $this->omit === 'head_sha' ? null : $headSha, 'status' => $action, 'conclusion' => $conclusion, 'run_attempt' => $attempt, 'event' => $event,
                'html_url' => "https://github.com/octo/widgets/actions/runs/{$runId}",
                'head_branch' => $this->omit === 'ref' ? null : $branch,
                'head_repository' => $this->omit === 'repo' ? null : ['id' => $headRepoId],
                'pull_requests' => array_map(fn (int $pr): array => ['number' => $this->omit === 'number' ? null : $pr, 'head' => [
                    'sha' => $this->omit === 'sha' ? null : ($this->prHeads[$pr] ?? $headSha),
                    'ref' => $this->omit === 'ref' ? null : ($this->prBranches[$pr] ?? "pr-{$pr}"),
                    'repo' => $this->omit === 'repo' ? null : ['id' => self::REPO_ID],
                ]], $prs),
            ],
            'repository' => ['full_name' => self::REPO],
            'sender' => ['id' => 4242],
        ]);

        return $this->call('POST', '/webhooks/github?b='.self::REPO, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, self::HOOK_SECRET),
            'HTTP_X_GITHUB_DELIVERY' => uniqid('d', true),
            'HTTP_X_GITHUB_EVENT' => 'workflow_run',
        ], $body)->assertOk();
    }

    /**
     * @param  list<array{0: int, 1: string, 2: string, 3: ?string}>  $runs  [id, name, status, conclusion]
     * @return array<string, mixed>
     */
    private function listOf(array $runs): array
    {
        $list = [];
        foreach ($runs as [$id, $name, $status, $conclusion]) {
            $list[] = ['id' => $id, 'name' => $name, 'workflow_id' => crc32($name), 'run_number' => $id, 'head_sha' => self::SHA, 'status' => $status, 'conclusion' => $conclusion, 'event' => 'pull_request', 'run_attempt' => 1, 'html_url' => "https://github.com/octo/widgets/actions/runs/{$id}"];
        }

        return ['total_count' => count($list), 'workflow_runs' => $list];
    }

    private function callTool(string $tool, array $args): DispatchOutcome
    {
        CallingSeatSeal::forANewServingProcess();
        $cfg = new BoardToolsConfig(
            enabled: true, tokenPath: null, boardId: 10, swimlaneId: 4, createStageId: 55,
            sharedSwimlaneId: null, coordBoardId: null, addressTags: [], transport: 'ssh',
        );

        return (new BoardToolDispatcher(new BoardToolsRegistry))->dispatch($tool, $args, $cfg, 'seat-a', CallProvenance::NotSshd, null, CallerReport::unreported());
    }

    /** @return list<array<string, mixed>> */
    private function inbox(): array
    {
        $path = $this->dir.'/state/inbox.jsonl';

        return is_file($path) ? array_map(fn (string $l): array => (array) json_decode($l, true), file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
    }

    /** @return list<string> every staged kind, or only `$agent`'s */
    private function kinds(?string $agent = null): array
    {
        return array_column(array_filter($this->inbox(), static fn (array $l): bool => $agent === null || $l['agent'] === $agent), 'kind');
    }

    /** @return array<string, mixed> */
    private function lastSettled(): array
    {
        $settled = array_values(array_filter($this->inbox(), static fn (array $l): bool => $l['kind'] === 'ci_settled'));
        $this->assertNotSame([], $settled, 'no ci_settled was staged');

        return $settled[count($settled) - 1];
    }

    /** @return list<string> */
    private function pushedKinds(): array
    {
        return array_values(array_map(
            static fn (array $pair): string => json_decode($pair[0]->body(), true)['intent']['kind'],
            Http::recorded(fn (Request $r): bool => str_starts_with($r->url(), 'http://127.0.0.1:'.self::PORT))->all(),
        ));
    }

    private function assertNoGitHubRead(): void
    {
        $this->assertCount(0, Http::recorded(fn (Request $r): bool => str_contains($r->url(), 'api.github.com')));
    }
}
