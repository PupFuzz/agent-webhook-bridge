<?php

namespace Tests\Feature\Console\Check;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Checks\GitHubDeliveryHistoryCheck;
use App\Bridge\Check\CheckTextRenderer;
use App\Bridge\Check\NextStep;
use App\Bridge\Check\NextSteps;
use App\Bridge\Check\NextStepState;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\DbClock;
use App\Bridge\Support\SubscriptionConfig;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Support\AssertsDocPointers;
use Tests\Support\AssertsNoLiveControlByte;
use Tests\Support\CheckGolden\BootsGoldenInstall;
use Tests\Support\CheckGolden\GoldenInstall;
use Tests\Support\MaterializesChecks;
use Tests\TestCase;

/**
 * `bridge:check`'s passive delivery-history leg (DL-382).
 *
 * ⭐ THE DISCRIMINATION EVERY TEST HERE SERVES is *this scope has gone quiet past what its own record calls routine*
 * versus *it is delivering* versus *this run cannot say what routine is*. They take different actions — look at the
 * repo's webhook, nothing, and nothing-but-do-not-read-this-as-healthy — so each arm is asserted by its severity AND by
 * whether it reached the NEXT STEPS block, read out of the `--format=json` document rather than by the absence of a
 * string.
 *
 * ⛔ EVERY VERDICT IS ASSERTED TO CARRY {@see GitHubDeliveryHistoryCheck::DELIVERY_SIDE_ONLY}. The leg cannot see a
 * delivery that is recorded and then dropped before any agent wakes, and a line that did not say so would read as an
 * all-clear for exactly that class.
 */
class GitHubDeliveryHistoryCheckTest extends TestCase
{
    use AssertsDocPointers;
    use AssertsNoLiveControlByte;
    use BootsGoldenInstall;
    use MaterializesChecks;
    use RefreshDatabase;

    private const SCOPE = 'owner/repo';

    private const LOOK_AT_THE_WEBHOOK = "if owner/repo is an active repo, look at its webhook: someone with admin:repo_hook opens the repo's Settings then Webhooks, confirms a hook delivers to <BRIDGE_RECEIVER_BASE_URL>/github?b=owner/repo, and reads its Recent Deliveries; then re-run bridge:check. See ".NextSteps::DELIVERY_DOC;

    private const HOUR = 3600;

    private const DAY = 86400;

    protected function tearDown(): void
    {
        $this->tearDownGoldenInstall();
        parent::tearDown();
    }

    public function test_a_declared_scope_with_no_recorded_delivery_is_loud_and_reaches_next_steps(): void
    {
        $this->bootInstall();

        [$exit, $doc] = $this->runJson();

        $finding = $this->onlyFinding($doc);
        $this->assertSame('warn', $finding['severity']);
        $this->assertStringContainsString('NO delivery', $finding['message']);
        $this->assertStringContainsString(self::SCOPE, $finding['message']);
        $this->assertStringContainsString(GitHubDeliveryHistoryCheck::DELIVERY_SIDE_ONLY, $finding['message']);
        $this->assertStringContainsString('older than 30d', $finding['message'], 'the record it read is bounded by retention, and the line says so');
        $this->assertContains(
            ['agent' => 'gh-agent', 'scope' => self::SCOPE, 'state' => 'github_delivery_silent', 'command' => 'php artisan bridge:check', 'doc' => NextSteps::DELIVERY_DOC],
            $doc['next_steps'],
        );
        $this->assertSame(0, $exit, 'an inference from silence is a warn and must not move the exit code');
        $this->assertSame(self::LOOK_AT_THE_WEBHOOK, $finding['remedy']);
    }

    public function test_the_next_steps_line_names_the_scope_and_points_at_the_finding_with_the_fix(): void
    {
        $this->bootInstall();

        Artisan::call('bridge:check');
        $lines = array_values(array_filter(
            explode("\n", Artisan::output()),
            static fn (string $line): bool => str_starts_with($line, 'next step ') && str_contains($line, self::SCOPE),
        ));

        $this->assertCount(1, $lines, 'the silent scope produced no NEXT STEPS line');
        $this->assertStringContainsString('an inference from SILENCE', $lines[0]);
        $this->assertStringContainsString('the `fix:` line of the "github delivery history: owner/repo" WARN', $lines[0]);
        $this->assertStringContainsString('php artisan bridge:check', $lines[0]);
        $this->assertStringContainsString(NextSteps::DELIVERY_DOC, $lines[0]);
    }

    public function test_a_scope_heard_from_recently_is_ok_and_shows_its_derivation(): void
    {
        $this->bootInstall();
        $this->recordDeliveries(self::SCOPE, $this->every(6 * self::HOUR, 15 * self::DAY, endingAgo: self::HOUR));

        [$exit, $doc] = $this->runJson();

        $finding = $this->onlyFinding($doc);
        $this->assertSame('ok', $finding['severity']);
        $this->assertStringContainsString('Derivation:', $finding['message']);
        $this->assertStringContainsString('3d (259200s)', $finding['message']);
        $this->assertStringContainsString(GitHubDeliveryHistoryCheck::DELIVERY_SIDE_ONLY, $finding['message']);
        $this->assertNotContains('github_delivery_silent', array_column($doc['next_steps'], 'state'));
        $this->assertSame(0, $exit);
    }

    public function test_a_scope_past_its_derived_threshold_is_loud_with_the_derivation_shown(): void
    {
        $this->bootInstall();
        $this->recordDeliveries(self::SCOPE, $this->every(6 * self::HOUR, 15 * self::DAY, endingAgo: 5 * self::DAY));

        [$exit, $doc] = $this->runJson();

        $finding = $this->onlyFinding($doc);
        $this->assertSame('warn', $finding['severity']);
        $this->assertStringContainsString('SILENT since the last recorded delivery at', $finding['message']);
        $this->assertStringContainsString('Derivation:', $finding['message']);
        $this->assertStringContainsString('the SECOND-longest gap', $finding['message']);
        $this->assertStringContainsString('3d (259200s)', $finding['message']);
        $this->assertStringContainsString(GitHubDeliveryHistoryCheck::DELIVERY_SIDE_ONLY, $finding['message']);
        $this->assertContains('github_delivery_silent', array_column($doc['next_steps'], 'state'));
        $this->assertSame(0, $exit);
        $this->assertSame(self::LOOK_AT_THE_WEBHOOK, $finding['remedy']);
    }

    public function test_a_record_too_short_to_derive_from_is_a_named_state_and_never_ok(): void
    {
        $this->bootInstall();
        $this->recordDeliveries(self::SCOPE, $this->every(12 * self::HOUR, self::DAY, endingAgo: self::HOUR));

        [, $doc] = $this->runJson();

        $finding = $this->onlyFinding($doc);
        $this->assertSame('unvalidated', $finding['severity']);
        $this->assertStringContainsString('CANNOT DERIVE', $finding['message']);
        $this->assertStringContainsString('NOT a healthy verdict', $finding['message']);
        $this->assertStringContainsString(GitHubDeliveryHistoryCheck::DELIVERY_SIDE_ONLY, $finding['message']);
        $this->assertNotContains('github_delivery_silent', array_column($doc['next_steps'], 'state'));
        $this->assertNull($finding['remedy']);
    }

    public function test_a_record_too_short_to_derive_from_is_still_loud_past_the_floor(): void
    {
        $this->bootInstall();
        $this->recordDeliveries(self::SCOPE, $this->every(12 * self::HOUR, self::DAY, endingAgo: 4 * self::DAY));

        [, $doc] = $this->runJson();

        $finding = $this->onlyFinding($doc);
        $this->assertSame('warn', $finding['severity']);
        $this->assertStringContainsString('CANNOT DERIVE', $finding['message']);
        $this->assertStringContainsString('only the floor', $finding['message']);
        $this->assertStringContainsString(GitHubDeliveryHistoryCheck::DELIVERY_SIDE_ONLY, $finding['message']);
        $this->assertContains('github_delivery_silent', array_column($doc['next_steps'], 'state'));
        $this->assertSame(self::LOOK_AT_THE_WEBHOOK, $finding['remedy']);
    }

    public function test_a_delivery_recorded_under_another_spelling_of_the_repo_does_not_count(): void
    {
        // The dispatcher matches a subscription's spelling EXACTLY, so a row recorded as `Owner/Repo` wakes nothing
        // subscribed as `owner/repo`. A case-insensitive collation must not make this leg disagree with it.
        $this->bootInstall();
        $this->recordDeliveries('Owner/Repo', $this->every(6 * self::HOUR, 10 * self::DAY, endingAgo: self::HOUR));

        [, $doc] = $this->runJson();

        $finding = $this->onlyFinding($doc);
        $this->assertSame('warn', $finding['severity']);
        $this->assertStringContainsString('NO delivery', $finding['message']);
    }

    public function test_a_measured_missing_hook_and_a_silent_record_give_one_next_step_not_two(): void
    {
        // The active leg READ the hook list and found nothing: that is the cause, and it already carries the remedy.
        $this->bootInstall(withToken: true);
        Http::fake(['*/repos/owner/repo/hooks*' => Http::response([], 200), 'https://api.github.com/user' => Http::response(['login' => 'gh-bot'])]);

        [, $doc] = $this->runJson();

        $this->assertSame('warn', $this->onlyFinding($doc)['severity']);
        $this->assertSame(['no_block', 'github_webhook_missing'], array_column($doc['next_steps'], 'state'));
    }

    public function test_a_delivery_record_that_cannot_be_read_is_unvalidated(): void
    {
        // NOT `Schema::drop('webhook_events')`: on MariaDB that FK-errors (`agent_dispatches` references it), and DDL
        // commits the RefreshDatabase transaction there, so a drop that did succeed would leave later tests without
        // the table. Refusing every read of the table at the connection fails the leg's query the same way on both
        // drivers and changes no schema.
        $this->bootInstall();
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_contains($query, 'webhook_events')) {
                throw new RuntimeException('webhook_events is unreadable (test fault)');
            }
        });

        [, $doc] = $this->runJson();

        $finding = $this->onlyFinding($doc);
        $this->assertSame('unvalidated', $finding['severity']);
        $this->assertStringContainsString('COULD NOT READ', $finding['message']);
        $this->assertStringContainsString(self::SCOPE, $finding['message']);
        $this->assertNotContains('github_delivery_silent', array_column($doc['next_steps'], 'state'));
    }

    public function test_a_scope_string_reaches_the_operator_terminal_escaped(): void
    {
        // ⚠ NOT REACHABLE THROUGH AN AGENT YAML: `SubscriptionConfig::expand()` refuses a scope outside
        // `ScopeId::PATTERN`, so this constructs the subscription directly. What it pins is that the leg's own
        // interpolations go through the escape, so a scope arriving by any other door cannot reach a terminal raw.
        $hostile = "owner/repo\x1B[2K\r\u{202E}github delivery history: ok";
        $base = AgentConfig::fromArray('gh-agent', []);
        $ctx = new CheckContext;
        $ctx->configs = [new AgentConfig(
            agentName: $base->agentName,
            identity: $base->identity,
            subscriptions: [new SubscriptionConfig('github', $hostile, [])],
            echoSuppression: $base->echoSuppression,
            classifierClass: $base->classifierClass,
            classifierConfig: $base->classifierConfig,
            channel: $base->channel,
            tokenPathOverrides: $base->tokenPathOverrides,
            surfaceSilentDropWarnings: $base->surfaceSilentDropWarnings,
            raw: $base->raw,
        )];

        $findings = $this->findingsOf(new GitHubDeliveryHistoryCheck, $ctx);

        $this->assertCount(1, $findings);
        $this->assertForeignValueEscapedInto($findings[0]->message, $hostile, 'finding');

        $renderer = new CheckTextRenderer(new OutputStyle(new ArrayInput([]), new NullOutput));
        [, $sentence] = $renderer->nextStepsOutput([new NextStep(
            agent: 'gh-agent',
            state: NextStepState::GithubDeliverySilent,
            command: 'php artisan bridge:check',
            doc: NextSteps::DELIVERY_DOC,
            scope: $hostile,
        )]);
        $this->assertForeignValueEscapedInto($sentence, $hostile, 'next step');
    }

    // ---- card#11579: a repo that delivers here and that no agent subscribes to ----

    /**
     * A recorded delivery passed the receiver's HMAC gate, so a webhook for that repo works — but the
     * event is recorded BEFORE the subscription match, so with no agent subscribed it wakes nobody,
     * and `ci_await` on that repo is refused as `repo_not_received`. Warn, naming the repo.
     */
    public function test_a_repo_delivering_here_that_no_agent_subscribes_to_warns(): void
    {
        $this->bootInstall();
        $this->recordDeliveries(self::SCOPE, $this->every(6 * self::HOUR, 20 * self::DAY, endingAgo: self::HOUR));
        $this->recordDeliveries('other/framework', [3 * self::DAY, 2 * self::DAY]);

        [$exit, $doc] = $this->runJson();

        $findings = $this->legFindings($doc);
        $this->assertSame(['ok', 'warn'], array_column($findings, 'severity'));
        $this->assertStringContainsString('other/framework', $findings[1]['message']);
        $this->assertStringContainsString('2 delivery(ies) for it in the last 30d', $findings[1]['message'], 'the window read is the retention window, stated in the line');
        $this->assertStringContainsString('no agent', $findings[1]['message']);
        $this->assertStringContainsString('repo_not_received', $findings[1]['message']);
        $this->assertSame(0, $exit, 'a warn must not move the exit code');
        $this->assertSame('if an agent here should follow other/framework, add a github subscription for it to that agent\'s YAML; if none should, remove the repo\'s webhook that delivers to this install, <BRIDGE_RECEIVER_BASE_URL>/github?b=other/framework, and no other (someone with admin:repo_hook on other/framework); then re-run bridge:check', $findings[1]['remedy']);
    }

    /** An agent this run could not read may be the subscriber, so its webhook must not be removed on this line alone. */
    public function test_the_unsubscribed_repo_fix_first_sends_the_reader_to_an_agent_that_did_not_load(): void
    {
        $this->bootInstall();
        File::put(config('bridge.config_dir').'/broken-agent.yml', '[unclosed');
        $this->recordDeliveries('other/framework', [self::DAY]);

        [, $doc] = $this->runJson();

        $remedy = array_column($this->legFindings($doc), 'remedy', 'summary');
        $this->assertSame(
            'first fix the agent this run could not read, which may subscribe to it: the config of agent broken-agent did not load (see the "agent config broken-agent:" FAIL line); then, if an agent here should follow other/framework, add a github subscription for it to that agent\'s YAML; if none should, remove the repo\'s webhook that delivers to this install, <BRIDGE_RECEIVER_BASE_URL>/github?b=other/framework, and no other (someone with admin:repo_hook on other/framework); then re-run bridge:check',
            end($remedy),
        );
    }

    /**
     * The unsubscribed read is bounded to the retention window (default 30d): a row older than that — one the
     * receiver's after-response prune has not yet reached — is not a repo delivering here now, so it does not warn.
     */
    public function test_an_unsubscribed_repo_s_delivery_outside_the_retention_window_does_not_warn(): void
    {
        $this->bootInstall();
        $this->recordDeliveries(self::SCOPE, $this->every(6 * self::HOUR, 20 * self::DAY, endingAgo: self::HOUR));
        $this->recordDeliveries('other/framework', [40 * self::DAY]);

        [, $doc] = $this->runJson();

        $this->assertSame(['ok'], array_column($this->legFindings($doc), 'severity'));
    }

    /** The window is the install's OWN retention window, not a constant: a 90d retention reads 90 days back. */
    public function test_the_unsubscribed_window_follows_a_longer_retention_window(): void
    {
        $this->bootInstall();
        config(['bridge.retention.older_than' => '90d']);
        $this->recordDeliveries(self::SCOPE, $this->every(6 * self::HOUR, 20 * self::DAY, endingAgo: self::HOUR));
        $this->recordDeliveries('other/framework', [45 * self::DAY]);

        [, $doc] = $this->runJson();

        $findings = $this->legFindings($doc);
        $this->assertSame(['ok', 'warn'], array_column($findings, 'severity'));
        $this->assertStringContainsString('in the last 90d', $findings[1]['message']);
    }

    /**
     * With retention OFF the record is never pruned, so an unbounded read would warn forever about a webhook removed
     * long ago. The read is bounded to a stated window instead, and the line says which.
     */
    public function test_with_retention_off_the_unsubscribed_read_uses_its_stated_window(): void
    {
        $this->bootInstall();
        config(['bridge.retention.enabled' => false]);
        $this->recordDeliveries(self::SCOPE, $this->every(6 * self::HOUR, 20 * self::DAY, endingAgo: self::HOUR));
        $this->recordDeliveries('gone/repo', [(GitHubDeliveryHistoryCheck::UNSUBSCRIBED_WINDOW_DAYS + 10) * self::DAY]);
        $this->recordDeliveries('live/repo', [self::DAY]);

        [, $doc] = $this->runJson();

        $findings = $this->legFindings($doc);
        $this->assertSame(['ok', 'warn'], array_column($findings, 'severity'));
        $this->assertStringContainsString('live/repo', $findings[1]['message']);
        $this->assertStringContainsString('in the last '.GitHubDeliveryHistoryCheck::UNSUBSCRIBED_WINDOW_DAYS.'d', $findings[1]['message']);
        $this->assertStringNotContainsString('gone/repo', json_encode($findings, JSON_THROW_ON_ERROR));
    }

    /** The population is every recorded github scope, so it is measured even where no agent declares one. */
    public function test_the_unsubscribed_repo_warning_needs_no_github_subscription_at_all(): void
    {
        $this->bootGoldenInstall('github-delivery-history', function (GoldenInstall $i) {
            $i->boot()->agent('kb-agent', "subscriptions:\n  - provider: kanban\n    scopes: [5]\n");
        });
        $this->recordDeliveries('other/framework', [self::DAY]);

        [, $doc] = $this->runJson();

        $findings = $this->legFindings($doc);
        $this->assertSame(['warn'], array_column($findings, 'severity'));
        $this->assertStringContainsString('other/framework', $findings[0]['message']);
    }

    /** The other direction's read failing is unvalidated too — never a silence read as "nothing unsubscribed". */
    public function test_an_unreadable_record_leaves_the_unsubscribed_question_unvalidated(): void
    {
        $this->bootGoldenInstall('github-delivery-history', function (GoldenInstall $i) {
            $i->boot()->agent('kb-agent', "subscriptions:\n  - provider: kanban\n    scopes: [5]\n");
        });
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_contains($query, 'webhook_events')) {
                throw new RuntimeException('webhook_events is unreadable (test fault)');
            }
        });

        [, $doc] = $this->runJson();

        $findings = $this->legFindings($doc);
        $this->assertSame(['unvalidated'], array_column($findings, 'severity'));
        $this->assertStringContainsString('no agent subscribes to was NOT checked', $findings[0]['message']);
    }

    /**
     * Control: a repo subscribed in another letter case is NOT unsubscribed — `ci_await` compares
     * ignoring case (`CiAwaitService::key`), and the declared spelling's own silence is the
     * per-scope verdict's to report.
     */
    public function test_a_repo_subscribed_in_another_letter_case_is_not_reported_unsubscribed(): void
    {
        $this->bootInstall();
        $this->recordDeliveries('Owner/Repo', [self::DAY]);

        [, $doc] = $this->runJson();

        $this->assertCount(1, $this->legFindings($doc));
    }

    /**
     * @param  array<string, mixed>  $doc
     * @return list<array<string, mixed>>
     */
    private function legFindings(array $doc): array
    {
        foreach ($doc['checks'] as $check) {
            if ($check['id'] === GitHubDeliveryHistoryCheck::ID) {
                return $check['findings'];
            }
        }
        $this->fail('the delivery-history leg is not in the check inventory at all');
    }

    public function test_the_delivery_doc_pointer_names_a_real_heading(): void
    {
        $this->assertDocPointerNamesARealHeading(NextSteps::DELIVERY_DOC);
    }

    private function bootInstall(bool $withToken = false): void
    {
        $this->bootGoldenInstall('github-delivery-history', function (GoldenInstall $i) use ($withToken) {
            $i->boot()->agent('gh-agent', "identity:\n  github_user_id: 555\n"
                ."subscriptions:\n  - provider: github\n    scopes: [\"".self::SCOPE."\"]\n");
            if ($withToken) {
                $i->secret('github/token', 'gh-token');
            }
        });
    }

    /**
     * Seconds-before-now of one delivery every `$step` seconds across `$span`, the latest `$endingAgo` seconds ago.
     *
     * @return list<int>
     */
    private function every(int $step, int $span, int $endingAgo): array
    {
        return array_reverse(range($endingAgo, $endingAgo + $span, $step));
    }

    /**
     * @param  list<int>  $agesSeconds
     */
    private function recordDeliveries(string $scope, array $agesSeconds): void
    {
        $now = DbClock::now();
        foreach ($agesSeconds as $n => $age) {
            DB::table('webhook_events')->insert([
                'delivery_id' => hash('sha256', $scope.'|'.$n),
                'provider' => 'github',
                'scope_id' => $scope,
                'event_type' => 'issues.opened',
                'actor_id' => null,
                'payload' => null,
                'received_at' => $now->subSeconds($age)->format('Y-m-d H:i:s'),
            ]);
        }
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function runJson(): array
    {
        $exit = Artisan::call('bridge:check', ['--format' => 'json']);
        $decoded = json_decode(trim(Artisan::output()), true);
        $this->assertIsArray($decoded, 'bridge:check --format=json did not emit a JSON object');

        return [$exit, $decoded];
    }

    /**
     * @param  array<string, mixed>  $doc
     * @return array<string, mixed>
     */
    private function onlyFinding(array $doc): array
    {
        $entry = null;
        foreach ($doc['checks'] as $check) {
            if ($check['id'] === GitHubDeliveryHistoryCheck::ID) {
                $entry = $check;
            }
        }
        $this->assertIsArray($entry, 'the delivery-history leg is not in the check inventory at all');
        $this->assertSame('reported', $entry['disposition']);
        $this->assertCount(1, $entry['findings']);

        return $entry['findings'][0];
    }
}
