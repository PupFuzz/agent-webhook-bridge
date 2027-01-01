<?php

namespace Tests\Feature\Console\Check;

use App\Bridge\Check\AgentScopeCoverage;
use App\Bridge\Check\CheckDisposition;
use App\Bridge\Check\CheckInventory;
use App\Bridge\Check\CheckJsonRenderer;
use App\Bridge\Check\CheckResult;
use App\Bridge\Check\EventConsumers\EventConsumerReconciliation;
use App\Bridge\Support\Finding;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Support\CheckGolden\BootsGoldenInstall;
use Tests\Support\CheckGolden\GoldenInstall;
use Tests\TestCase;

/**
 * THE GUARD ON `bridge:check --format=json`'s WRITE CONTRACT (card#5229 / DL-249 stage 9).
 *
 * This is the reason stage 9 was gated. A JSON shape is a write contract: once a machine
 * consumer parses it you cannot un-ship it, so per the fleet write-contract rule the
 * document is VERSIONED ({@see CheckJsonRenderer::SCHEMA_VERSION}) and carries its own
 * guard — this class. The version is what a consumer keys on; this is what stops the
 * shape moving under them without anyone deciding to move it.
 *
 * THE KEY SETS ARE ASSERTED WITH `assertSame` AGAINST LITERALS, at every level, and that
 * strictness is the point rather than an inconvenience: a *contains* assertion greens on
 * a renamed key, and a renamed key is exactly the change that breaks a consumer silently.
 * WHEN THIS REDS, IT IS USUALLY RIGHT — update the literal in the SAME commit as the
 * renderer change so the diff shows both halves, and decide DELIBERATELY whether the
 * change is additive (no bump) or consumer-visible (bump the version).
 *
 * WHAT IT DELIBERATELY DOES NOT ASSERT: the `message` strings. They are operator prose,
 * they are excluded from the contract by name, and pinning them here would re-create the
 * text coupling this whole surface exists to break.
 *
 * The corpus-wide properties — that every one of the golden corpus' install shapes produces a
 * parseable document whose verdict and counts agree with the committed text capture —
 * live in {@see CheckGoldenTest}, which owns the install-shape corpus. Rebuilding that
 * corpus here would be the second copy this program keeps carding.
 */
class CheckJsonContractTest extends TestCase
{
    use BootsGoldenInstall;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->tearDownGoldenInstall();
        parent::tearDown();
    }

    public function test_the_document_declares_its_schema_and_exactly_these_top_level_keys(): void
    {
        $doc = $this->document('minimal');

        $this->assertSame(1, CheckJsonRenderer::SCHEMA_VERSION, 'the shipped schema version moved — is that deliberate?');
        $this->assertSame(CheckJsonRenderer::SCHEMA_VERSION, $doc['schema']);
        $this->assertSame(
            ['schema', 'ok', 'agent_scope_coverage', 'checks', 'findings_outside_registry', 'inventory', 'event_consumers', 'next_steps'],
            array_keys($doc),
        );
    }

    public function test_a_next_steps_entry_carries_exactly_these_keys(): void
    {
        // card#8959 / DL-352. The `minimal` install is one agent with no `board_tools:`
        // block, so it is the smallest shape that reaches the array at all — which is also
        // why the assertion is here and not on a fixture that happens to be empty: an
        // `assertSame([], …)` would pin the key set of nothing.
        //
        // The full three-state discrimination lives in CheckNextStepsTest; what this class
        // owns is the SHAPE, asserted against literals for the reason the class docblock
        // gives — a renamed key breaks a consumer silently, and a `contains` assertion
        // greens on it.
        $doc = $this->document('minimal');

        $this->assertCount(1, $doc['next_steps']);
        // `scope` joined in card#9150 on §2's ADDED-KEY row; it is null on every board-tools
        // state and non-null only on the github states, and it is ALWAYS PRESENT — a
        // consumer telling an absent key from a null would handle two shapes for one field.
        $this->assertSame(['agent', 'scope', 'state', 'command', 'doc'], array_keys($doc['next_steps'][0]));
        $this->assertNull($doc['next_steps'][0]['scope']);
        $this->assertSame('prod-agent', $doc['next_steps'][0]['agent']);
        $this->assertContains($doc['next_steps'][0]['state'], ['no_block', 'bridge_side_incomplete', 'seat_side_unreported']);
    }

    public function test_next_steps_is_present_and_empty_for_an_agent_whose_config_never_parsed(): void
    {
        // TWO THINGS AT ONCE, and they belong together.
        //
        // ⛔ PRESENT AND EMPTY, NEVER ABSENT — a consumer that had to tell a missing key from
        // an empty list would be handling two types for one field, which is the rule §7
        // applies to every possibly-empty map.
        //
        // ⚠ AND THE POPULATION BOUND: this install HAS an agent YAML, and it did not parse.
        // The run knows nothing about its `board_tools` block, so it gets no entry rather
        // than a guessed one — the cause is in `findings_outside_registry`, which is asserted
        // here beside the emptiness so the empty array cannot be read as "this install has
        // one agent and it is fine".
        $doc = $this->document('agent-yaml-malformed');

        $this->assertSame([], $doc['next_steps']);
        $this->assertCount(1, $doc['findings_outside_registry']);
        $this->assertSame('fail', $doc['findings_outside_registry'][0]['severity']);
    }

    public function test_agent_scope_coverage_is_complete_on_an_install_whose_agents_all_parsed(): void
    {
        $doc = $this->document('minimal');

        $this->assertSame(['complete', 'unread_agents'], array_keys($doc['agent_scope_coverage']));
        $this->assertTrue($doc['agent_scope_coverage']['complete']);
        $this->assertSame([], $doc['agent_scope_coverage']['unread_agents']);
    }

    public function test_agent_scope_coverage_names_an_agent_whose_config_did_not_parse(): void
    {
        // The document's half of card#5698: `event_consumers.scopes[].unconsumed` and every
        // scope-keyed negative in `checks[]` are derived from maps this agent never reached,
        // so the run has to SAY it is short — a `complete: true` here would be the
        // machine-readable form of the false clean the prose legs stopped printing.
        $doc = $this->document('agent-yaml-malformed');

        $this->assertFalse($doc['agent_scope_coverage']['complete']);
        $this->assertSame(
            [['agent' => 'prod-agent', 'github_scopes' => null]],
            $doc['agent_scope_coverage']['unread_agents'],
            'a config that did not parse knows no scopes, so `github_scopes` must be null and not an empty list',
        );
    }

    public function test_a_classifier_abort_records_the_github_scopes_it_knows_and_only_those(): void
    {
        // The precision half, and the ONLY witness the provider filter has: the golden
        // corpus cannot see it, because a kanban scope id (`5`) can never collide with a
        // repo full_name, so including one changes no finding on any install shape. What it
        // WOULD change is this field, which is named `github_scopes` and would be lying.
        $doc = $this->document('agent-classifier-missing-mixed-subscriptions');

        $this->assertFalse($doc['agent_scope_coverage']['complete']);
        $this->assertSame(
            [['agent' => 'prod-agent', 'github_scopes' => ['owner/repo']]],
            $doc['agent_scope_coverage']['unread_agents'],
            'the config PARSED, so the scope set is a real answer — and it is the github half of it',
        );
    }

    public function test_every_registered_check_is_one_entry_of_a_pinned_shape(): void
    {
        $doc = $this->document('minimal');

        // Driven by the inventory, not by what ran: the 13-of-37 that never got to look
        // are rows with a disposition, not absences. A results-driven document would omit
        // them, which is the green-because-never-looked shape one level up.
        $this->assertSame($doc['inventory']['registered'], count($doc['checks']));
        $this->assertGreaterThan(0, $doc['inventory']['not_run']);

        foreach ($doc['checks'] as $entry) {
            $this->assertSame(['id', 'disposition', 'not_run_reason', 'findings'], array_keys($entry));
            $this->assertContains($entry['disposition'], ['reported', 'silent', 'not-requested', 'not-run']);
            foreach ($entry['findings'] as $finding) {
                $this->assertSame(['severity', 'agent', 'message', 'summary', 'remedy', 'detail'], array_keys($finding));
                $this->assertContains($finding['severity'], ['fail', 'warn', 'unvalidated', 'ok']);
            }
        }

        $ids = array_column($doc['checks'], 'id');
        $this->assertSame(array_values(array_unique($ids)), $ids, 'a check id appears twice — per-agent results must group under one entry');
    }

    public function test_the_inventory_block_shape_is_pinned_and_self_conserving(): void
    {
        $inventory = $this->document('minimal')['inventory'];

        $this->assertSame(
            ['registered', 'ran', 'reported', 'silent', 'not_requested', 'not_run', 'not_run_reasons', 'unexplained_not_run', 'undeclared_silent'],
            array_keys($inventory),
        );
        // The same arithmetic the text line carries, asserted on the document so the two
        // renderers cannot drift into disagreeing about one run.
        $this->assertSame($inventory['ran'], $inventory['reported'] + $inventory['silent']);
        $this->assertSame(
            $inventory['registered'],
            $inventory['ran'] + $inventory['not_requested'] + $inventory['not_run'],
        );
        $this->assertSame([], $inventory['unexplained_not_run']);
        // Not a shape assertion — an assertion that the corpus reaches no undeclared silent
        // path. It is what makes the text renderer's "no fixture reaches it" claim true
        // rather than assumed (card#5596).
        $this->assertSame([], $inventory['undeclared_silent']);
    }

    public function test_the_opt_in_dispositions_are_per_check_where_the_text_line_only_counts_them(): void
    {
        // The resolved opt-in-probe decision's third bullet, which is a stage-9 deliverable
        // in its own right: the text renderer says "2 opt-in probes not requested" and the
        // document says WHICH two. A consumer cannot recover the names from the count.
        $notRequested = array_column(
            array_filter($this->document('minimal')['checks'], fn (array $c): bool => $c['disposition'] === 'not-requested'),
            'id',
        );

        $this->assertSame(['board_tools.http_live_probe', 'board_tools.ssh_live_probe'], array_values($notRequested));
    }

    public function test_a_not_run_check_carries_its_envelope_reason(): void
    {
        $byId = array_column($this->document('minimal')['checks'], null, 'id');

        $this->assertSame('not-run', $byId['writeback.config']['disposition']);
        $this->assertSame(
            'this install has no readable writeback.json, so the PR-to-card writeback is off',
            $byId['writeback.config']['not_run_reason'],
        );
        // A check that RAN carries no reason — the field is not a slot for prose.
        // NOTE this fixture cannot prove the gate: `install.config_dir` has no reason
        // RECORDED, so it is null either way. The proof is the next test.
        $this->assertNull($byId['install.config_dir']['not_run_reason']);
    }

    public function test_a_recorded_reason_is_suppressed_for_any_check_that_did_not_end_up_not_run(): void
    {
        // THE REASON MAP IS NOT THE DISPOSITION, and a document that conflates them
        // contradicts itself. `CheckRunner::noteNotRun()` attaches a reason to every check
        // in a slot without knowing whether that slot will go on to run — a per-agent check
        // noted for the agents that aborted, then run for one that did not, holds a reason
        // AND reports. Observed on a live install: `channel.server_snapshot`, disposition
        // `reported` with a finding, carrying "every parsed agent aborted before this leg".
        // A consumer keying on a non-null reason to mean DID NOT RUN is precisely wrong
        // there, which is the false-signal shape this whole program exists to remove.
        //
        // Driven through the renderer directly rather than through a fixture install: the
        // state is a property of the two inputs disagreeing, and building an install shape
        // that happens to produce it would pin the fixture, not the rule.
        $inventory = new CheckInventory(
            [
                'ran.reported' => CheckDisposition::Reported,
                'ran.silent' => CheckDisposition::Silent,
                'probe.not_requested' => CheckDisposition::NotRequested,
                'never.ran' => CheckDisposition::NotRun,
            ],
            // Every id carries one, including the three that ran.
            [
                'ran.reported' => 'the slot was noted before it ran',
                'ran.silent' => 'the slot was noted before it ran',
                'probe.not_requested' => 'the slot was noted before it ran',
                'never.ran' => 'the envelope never opened',
            ],
        );

        $checks = array_column(
            (new CheckJsonRenderer)->document(
                true,
                [new CheckResult('ran.reported', [Finding::ok('it ran and spoke')], 'alpha')],
                $inventory,
                [],
                new EventConsumerReconciliation,
                new AgentScopeCoverage,
                [],
            )['checks'],
            null,
            'id',
        );

        $this->assertNull($checks['ran.reported']['not_run_reason'], 'a reported check must not carry a not-run reason');
        $this->assertNull($checks['ran.silent']['not_run_reason'], 'a silent check must not carry a not-run reason');
        $this->assertNull($checks['probe.not_requested']['not_run_reason'], 'an unrequested probe must not carry a not-run reason');
        $this->assertSame('the envelope never opened', $checks['never.ran']['not_run_reason']);
    }

    public function test_an_envelope_failure_is_in_the_document_and_the_verdict_agrees_with_it(): void
    {
        // THE FALSE-CLEAN GUARD. A malformed agent YAML is reported by a fail-soft
        // envelope in `checkAgents()`, not by any registered check. Omitting it would produce
        // a document whose every check is clean and whose `ok` is false, with nothing in
        // it naming the cause — machine-readable false clean, which is the exact defect
        // this program exists to remove.
        $doc = $this->document('agent-yaml-malformed');

        $this->assertFalse($doc['ok']);
        $this->assertCount(1, $doc['findings_outside_registry']);
        $this->assertSame(['severity', 'agent', 'message', 'summary', 'remedy', 'detail'], array_keys($doc['findings_outside_registry'][0]));
        $this->assertSame('fail', $doc['findings_outside_registry'][0]['severity']);
        $this->assertStringContainsString('is not valid YAML', $doc['findings_outside_registry'][0]['message']);
    }

    public function test_a_finding_carries_its_parts_and_null_for_a_part_it_lacks(): void
    {
        $doc = (new CheckJsonRenderer)->document(
            false,
            [new CheckResult('some.check', [
                Finding::fail('absent')->withRemedy('place it')->withDetail('looked once'),
                Finding::warn('one sentence'),
            ], 'alpha')],
            new CheckInventory(['some.check' => CheckDisposition::Reported], []),
            [],
            new EventConsumerReconciliation,
            new AgentScopeCoverage,
            [],
        );

        $this->assertSame([
            [
                'severity' => 'fail',
                'agent' => 'alpha',
                'message' => "absent\n  fix: place it\n  detail: looked once",
                'summary' => 'absent',
                'remedy' => 'place it',
                'detail' => 'looked once',
            ],
            [
                'severity' => 'warn',
                'agent' => 'alpha',
                'message' => 'one sentence',
                'summary' => 'one sentence',
                'remedy' => null,
                'detail' => null,
            ],
        ], $doc['checks'][0]['findings']);
    }

    public function test_a_fail_anywhere_forces_ok_false(): void
    {
        // The invariant that makes `emitUnattributed()` safe to leave out of the `$ok`
        // decision: a future envelope that forgets its `$ok = false` reds HERE rather
        // than shipping a document that contradicts itself.
        foreach (['minimal', 'agent-yaml-malformed'] as $shape) {
            $doc = $this->document($shape);
            $severities = array_merge(
                array_column($doc['findings_outside_registry'], 'severity'),
                array_merge(...array_map(
                    fn (array $c): array => array_column($c['findings'], 'severity'),
                    $doc['checks'],
                ) ?: [[]]),
            );

            $this->assertSame(
                ! in_array('fail', $severities, true),
                $doc['ok'],
                "shape '{$shape}': the document's verdict disagrees with the findings it carries",
            );
        }
    }

    public function test_a_per_agent_check_is_one_entry_whose_findings_name_their_agent(): void
    {
        // THE ONE ATTRIBUTION THE TEXT RENDERER HAS NO PLACE FOR. A check yields
        // display-ready messages and nothing frames them per check, so the operator reads
        // the agent name only because the message happens to contain it. The document
        // carries it as a field — and carries it WITHOUT breaking the id keying the
        // inventory uses, which is why a per-agent check is ONE entry with N findings
        // rather than N entries.
        //
        // ADDED BECAUSE MUTATION FOUND IT UNWITNESSED: dropping per-agent results from
        // `CheckRunner::results()` left the entire suite green, so nothing was asserting
        // that half of the document at all.
        $byId = array_column($this->document('two-agents-missing-secrets')['checks'], null, 'id');

        $secrets = $byId['agent.webhook_secrets'];
        $this->assertSame('reported', $secrets['disposition']);
        $this->assertSame(['alpha', 'beta'], array_column($secrets['findings'], 'agent'));
        foreach ($secrets['findings'] as $finding) {
            $this->assertSame('warn', $finding['severity']);
        }

        // A GLOBAL check's findings carry a null agent — the field distinguishes the two
        // scopes rather than being a decorative copy of something in the message.
        $this->assertNull($byId['install.endpoint_urls']['findings'][0]['agent'] ?? null);
    }

    public function test_a_leg_that_could_not_measure_carries_unvalidated_in_the_document(): void
    {
        // DL-251's JSON CONSEQUENCE, witnessed here because nothing else can witness it.
        // No golden file can: no JSON document is committed, so the corpus witnesses this
        // document's `severity` field nowhere at all. (⚠ The reason stated here until DL-393
        // — that an undecorated capture renders all four severities as the same bytes — is
        // no longer true of a FINDING line: Decision 8's `FAIL: `/`WARN: `/`UNVALIDATED: `/
        // `OK: ` marker is in the committed text corpus. It was never the load-bearing half:
        // the text corpus holds no JSON document either way.) And this class asserted only that `severity` is one of
        // four values — true before the sweep and after it.
        //
        // BOTH HALVES OF THE DOCUMENT, because the sweep touches both: a REGISTERED
        // check's finding (`channel.transport`, the no-port arm) and a finding from one of
        // the command's own fail-soft envelopes (the skipped board-visibility probe, which
        // belongs to no check and reaches the document only through
        // `findings_outside_registry`).
        $doc = $this->document('unmeasurable-legs');
        $byId = array_column($doc['checks'], null, 'id');

        $transport = $byId['channel.transport']['findings'];
        $this->assertCount(1, $transport);
        $this->assertSame('unvalidated', $transport[0]['severity']);
        $this->assertStringContainsString('cannot liveness-probe', $transport[0]['message']);

        $this->assertCount(1, $doc['findings_outside_registry']);
        $this->assertSame('unvalidated', $doc['findings_outside_registry'][0]['severity']);
        $this->assertStringContainsString('skipped board-visibility probe', $doc['findings_outside_registry'][0]['message']);

        // WHAT THIS DOES NOT CLAIM. `unvalidated` here says the leg reported that it could
        // not measure — not that every unmeasured leg in the run says so. The residual is
        // named in §9 of the stage and in `check-json-contract.md` §4.
        $this->assertTrue($doc['ok'], 'neither leg may flip the verdict — only `fail` does');
    }

    public function test_the_event_consumer_reconciliation_is_data_not_prose(): void
    {
        // card#5229's deliverable, end to end. Everything a consumer needs is a field:
        // nothing here requires matching a sentence, which is what breaks — toward a
        // FALSE CLEAN — the next time a finding is reworded.
        $block = $this->document('event-consumer-unconsumed-type')['event_consumers'];

        $this->assertSame(['error', 'scopes'], array_keys($block));
        $this->assertNull($block['error']);
        $this->assertCount(1, $block['scopes']);

        $scope = $block['scopes'][0];
        $this->assertSame(
            ['scope', 'agents', 'observed', 'observed_actions', 'consumed', 'bare', 'qualified', 'undeclared', 'unreadable', 'unconsumed', 'unlisted_actions'],
            array_keys($scope),
        );
        $this->assertSame('owner/repo', $scope['scope']);
        $this->assertSame(['wb'], $scope['agents']);
        $this->assertSame(['issues'], $scope['unconsumed']);
        $this->assertContains('pull_request', $scope['consumed']);
        $this->assertContains('pull_request', $scope['bare']);
        $this->assertSame(['count' => 1, 'last' => '2026-01-01 00:00:00'], $scope['observed']['issues']);
        $this->assertSame([], $scope['undeclared']);
        // Distinct from `undeclared` and emitted on its own key (card#5698): a consumer
        // that only ever saw `undeclared` would read a classifier whose declarations the
        // run could not obtain as one that has none.
        $this->assertSame([], $scope['unreadable']);
    }

    public function test_a_possibly_empty_map_encodes_as_an_object_rather_than_an_empty_list(): void
    {
        // PHP encodes an empty array as `[]`, so a map field would change JSON TYPE
        // depending on whether it happened to have entries — and a consumer indexing it
        // would have to handle both. Asserted on the encoded bytes, because the array the
        // renderer builds cannot express the difference: this is a property of the
        // ENCODING, and a test on the value would pass under the defect.
        $encoded = $this->encoded('event-consumer-unconsumed-type');

        $this->assertStringContainsString('"qualified": {}', $encoded);
        $this->assertStringContainsString('"unlisted_actions": {}', $encoded);
        $this->assertStringNotContainsString('"qualified": []', $encoded);
        $this->assertStringNotContainsString('"observed": []', $encoded);
    }

    public function test_the_document_is_the_only_thing_on_stdout_even_when_an_envelope_reported(): void
    {
        // The parse guarantee, on the shape most likely to break it: `agent-yaml-malformed`
        // is the one whose diagnosis comes from OUTSIDE the registry, which in text mode
        // is a bare `error()` line. If any emitter were left ungated, the stream would
        // carry that line beside the document and `json_decode` would refuse the lot.
        $raw = $this->encoded('agent-yaml-malformed');

        $this->assertSame('{', $raw[0]);
        $this->assertNotNull(json_decode($raw, true), 'stdout is not a single JSON document: '.substr($raw, 0, 200));
        // ⚑ MATCHED ON ITS SHAPE, NOT ON TODAY'S TOTAL. This pinned the literal
        // `checks: 37 registered` until card#7756 registered a 38th check — at which point
        // the string it forbids became one nothing could emit, and the assertion would have
        // gone on passing while asserting nothing at all. A negative assertion carrying a
        // count is a decoration on a timer; the count belongs to
        // `CheckCommandRegistrationTest`, and what leaks here is the LINE.
        $this->assertDoesNotMatchRegularExpression('/^checks: \d+ registered/m', $raw, 'the text inventory line leaked into the json stream');
    }

    public function test_an_unknown_format_fails_closed_without_emitting_a_report(): void
    {
        // Fail-closed rather than defaulting to text: a typo'd --format that silently
        // produced the operator report on stdout with a zero exit is the same false-clean
        // shape one layer up — the consumer's parser would see nothing and report nothing.
        $this->build('minimal');
        $exit = Artisan::call('bridge:check', ['--format' => 'yaml']);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString("unknown --format 'yaml'", $output);
        $this->assertStringNotContainsString('agent config ok:', $output);
    }

    // ---- fixture plumbing ----

    /**
     * The install shapes this class asserts against, deliberately few and named for what
     * each one proves. Breadth over the whole corpus is {@see CheckGoldenTest}'s.
     */
    private function build(string $name): void
    {
        // The pin set, its ordering, and the tear-down-before-nesting rule are all
        // {@see BootsGoldenInstall}'s — including the channel-probe binding this method
        // used to omit. `fpm` and `coordConfig` take the trait's defaults (absent, unset),
        // which is what the hand-rolled `apply()` here passed explicitly.
        $this->bootGoldenInstall('json-'.$name, function (GoldenInstall $install) use ($name): void {
            $kanbanAgent = "subscriptions:\n  - provider: kanban\n    scopes: [5]\n";

            switch ($name) {
                case 'minimal':
                    $install->boot()->agent('prod-agent', $kanbanAgent);
                    break;

                case 'agent-yaml-malformed':
                    $install->boot()->agent('prod-agent', "subscriptions: [\n");
                    break;

                case 'agent-classifier-missing-mixed-subscriptions':
                    // A classifier-gate abort — the one that happens with `$cfg` already
                    // parsed — on an agent subscribed to BOTH providers. The ledger's scope
                    // set must carry the github scope and NOT the kanban one, which is the
                    // only shape that can tell the provider filter from its absence.
                    $install->boot()->agent('prod-agent', "identity:\n  github_user_id: 555\n"
                        ."subscriptions:\n  - provider: kanban\n    scopes: [5]\n"
                        ."  - provider: github\n    scopes: [\"owner/repo\"]\n"
                        ."classifier:\n  class: App\\Bridge\\Classifiers\\NoSuchClassifier\n");
                    break;

                case 'two-agents-missing-secrets':
                    // Two agents, each with a github subscription and no secret file: the
                    // per-agent secret/token legs report once PER AGENT, which is the only
                    // shape that can tell one grouped entry from two.
                    $githubAgent = "identity:\n  github_user_id: 555\n"
                        ."subscriptions:\n  - provider: github\n    scopes: [\"owner/repo\"]\n"
                        ."classifier:\n  class: App\\Bridge\\Classifiers\\GitHubPrCardMoveClassifier\n";
                    $install->boot()->agent('alpha', $githubAgent)->agent('beta', $githubAgent);
                    break;

                case 'unmeasurable-legs':
                    // Two legs that cannot answer, one on each side of the registry boundary:
                    // a `channel.url` with no port (nothing to connect to ⇒ the liveness leg
                    // never runs) and a `writeback.json` with mappings but no writeback token
                    // (the board client cannot be constructed ⇒ the fail-soft envelope of
                    // `CheckCommand::probeWritebackBoards()` fires and the whole WritebackProbe slot is skipped).
                    $install->boot()
                        ->agent('prod-agent', "subscriptions:\n  - provider: kanban\n    scopes: [5]\n"
                            ."channel:\n  url: http://127.0.0.1/push\n")
                        ->json('writeback.json', ['identity_id' => 4242, 'mappings' => [
                            'owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52]],
                        ]])
                        // A usable GitHub token file, so the one leg that FAILS such an install
                        // without one (`github.token_file`, card#11201) leaves the verdict to
                        // the two legs this fixture is about.
                        ->secret('github/token', 'ghp_usable');
                    Http::fake([
                        'https://api.github.com/rate_limit' => Http::response([], 200, ['X-OAuth-Scopes' => 'repo']),
                        'https://api.github.com/user' => Http::response(['login' => 'gh-bot']),
                        'https://api.github.com/repos/owner/repo' => Http::response(['full_name' => 'owner/repo']),
                        // github.repo_access (card#12968): a token that reads and writes, so that
                        // leg passes and stays out of the two this fixture is about.
                        'https://api.github.com/repos/owner/repo/issues/comments*' => Http::response([]),
                        'https://api.github.com/repos/owner/repo/pulls?*' => Http::response([['number' => 7, 'locked' => false]]),
                        'https://api.github.com/repos/owner/repo/issues/7/comments' => Http::response(['message' => 'Validation Failed'], 422),
                    ]);
                    break;

                case 'event-consumer-unconsumed-type':
                    $install->boot()->agent('wb', "identity:\n  github_user_id: 555\n"
                        ."subscriptions:\n  - provider: github\n    scopes: [\"owner/repo\"]\n"
                        ."classifier:\n  class: App\\Bridge\\Classifiers\\GitHubPrCardMoveClassifier\n");
                    $event = WebhookEvent::create([
                        'delivery_id' => 'e1', 'provider' => 'github', 'scope_id' => 'owner/repo',
                        'event_type' => 'issues.closed', 'actor_id' => '1', 'payload' => ['x' => 1],
                    ]);
                    // Pinned: the arrival timestamp is asserted, so a clock read here would
                    // make the assertion expire overnight.
                    $event->forceFill(['received_at' => '2026-01-01 00:00:00'])->save();
                    break;

                default:
                    $this->fail("unknown json-contract shape: {$name}");
            }
        });
    }

    private function encoded(string $name): string
    {
        $this->build($name);
        Artisan::call('bridge:check', ['--format' => 'json']);

        return trim(Artisan::output());
    }

    /** @return array<string, mixed> */
    private function document(string $name): array
    {
        $decoded = json_decode($this->encoded($name), true);
        $this->assertIsArray($decoded, "bridge:check --format=json did not emit a JSON object for '{$name}'");

        return $decoded;
    }
}
