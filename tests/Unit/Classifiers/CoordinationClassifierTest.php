<?php

namespace Tests\Unit\Classifiers;

use App\Bridge\Classifiers\CoordinationClassifier;
use App\Bridge\Classifiers\CoordMessageFamily;
use App\Bridge\Classifiers\ImplCiWakeFamily;
use App\Bridge\Classifiers\KanbanTriageClassifier;
use App\Bridge\Dispatch\Actor;
use App\Bridge\Dispatch\ClassifyContext;
use App\Bridge\Dispatch\ClassifyResult;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\ClassifierConfig;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CoordinationClassifierTest extends TestCase
{
    private CoordinationClassifier $classifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classifier = new CoordinationClassifier;
    }

    /**
     * @param  array<mixed>  $payload
     * @param  array<mixed>  $classifierConfig
     */
    private function classify(string $eventType, array $payload, string $scopeId, string $me = 'me', array $classifierConfig = [], ?string $actorName = null, bool $routeIntents = false)
    {
        $raw = [
            'identity' => ['github_user_id' => 99],
            'subscriptions' => [],
            'classifier' => array_merge(['class' => CoordinationClassifier::class], $classifierConfig === [] ? [] : ['config' => $classifierConfig]),
        ];
        if ($routeIntents) {
            // route_intents:true requires a socket/url; the dispatcher then routes
            // every staged intent, so wakePush() suppresses each family's hand-emit.
            $raw['channel'] = ['socket' => '/tmp/test-coord-channel.sock', 'route_intents' => true];
        }
        $agent = AgentConfig::fromArray($me, $raw);

        // Shared identity ⇒ Actor.name is null (the whole point of re-attribution).
        return $this->classifier->classify(new ClassifyContext(
            $eventType, $payload, new Actor(id: '99', name: $actorName, isKnownAgent: false), 'github', $scopeId, $agent,
        ));
    }

    /** @param list<array{name:string}>|list<string> $labelNames */
    private function issue(int $number, array $labelNames, string $body = '', string $title = 'T'): array
    {
        $labels = array_map(fn ($n) => ['name' => $n], $labelNames);

        return ['issue' => ['number' => $number, 'title' => $title, 'body' => $body, 'labels' => $labels, 'html_url' => 'https://x/'.$number]];
    }

    // ---- consumedEventTypes (card#4183 / DL-196) ----

    /**
     * The FAMILY declarations, with the family-independent advisory wake opted out so each test
     * reads exactly what its families declare; the advisory's own declaration is tested below.
     *
     * @param  array<mixed>  $config
     */
    private function config(array $config = []): ClassifierConfig
    {
        return ClassifierConfig::fromClassifierSection(['config' => ['advisory_wake' => false] + $config]);
    }

    public function test_consumed_event_types_add_the_advisory_notice_unless_opted_out(): void
    {
        $advisory = ['issues.labeled', 'issues.opened', 'issues.reopened'];

        foreach ([$this->classifier, new KanbanTriageClassifier] as $classifier) {
            $events = $classifier->consumedEventTypes(ClassifierConfig::fromClassifierSection(['config' => ['families' => ['kanban-triage']]]));
            sort($events);
            $this->assertSame($advisory, $events, $classifier::class.': the advisory wake runs whatever the families');
        }
        $this->assertSame([], $this->classifier->consumedEventTypes($this->config(['families' => ['kanban-triage']])));
    }

    public function test_consumed_event_types_loads_only_classes_whose_load_cannot_be_fatal(): void
    {
        // bridge:check calls this in-process, where a fatal while loading a class ends the check. A
        // class that extends, implements and uses nothing cannot raise the incompatible-signature
        // fatal. A fresh process, because here the suite has loaded the classes already.
        $script = <<<'PHP'
            require $argv[1];
            $config = App\Bridge\Support\ClassifierConfig::fromClassifierSection(['config' => ['families' => [
                'coord-message', 'impl-ci-wake', 'kanban-triage', 'coord-card-create', 'coord-card-move', 'coord-card-relane',
            ]]]);
            $classifier = new App\Bridge\Classifiers\CoordinationClassifier;
            $declared = fn () => [...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()];
            $before = $declared();
            $classifier->consumedEventTypes($config);
            $loaded = [];
            foreach (array_diff($declared(), $before) as $class) {
                $loaded[$class] = [...class_parents($class), ...class_implements($class), ...class_uses($class)];
            }
            echo json_encode($loaded);
            PHP;
        $process = new Process([PHP_BINARY, '-r', $script, base_path('vendor/autoload.php')]);
        $process->mustRun();
        $loaded = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey(CoordMessageFamily::class, $loaded);
        $this->assertArrayHasKey(ImplCiWakeFamily::class, $loaded);
        $this->assertSame([], array_filter($loaded));
    }

    public function test_consumed_event_types_default_families_are_coord_message(): void
    {
        // Unset families ⇒ the coord-message default — QUALIFIED entries derived
        // from HANDLED (card #4354): coord-message consumes exactly these actions;
        // other observed actions of the type feed bridge:check's action inventory.
        $events = $this->classifier->consumedEventTypes($this->config());

        sort($events);
        $this->assertSame([
            'issue_comment.created',
            'issues.opened', 'issues.reopened',
            'pull_request.opened', 'pull_request.ready_for_review', 'pull_request.reopened',
        ], $events);
    }

    public function test_consumed_event_types_impl_ci_wake_subset(): void
    {
        $events = $this->classifier->consumedEventTypes($this->config(['families' => ['impl-ci-wake']]));

        sort($events);
        $this->assertSame(['pull_request.closed', 'push', 'workflow_run'], $events);
    }

    public function test_consumed_event_types_union_over_enabled_families(): void
    {
        // Both families enabled ⇒ the DEDUPED union: coord-message QUALIFIED
        // (card #4354) + impl-ci-wake BARE (it consumes every workflow_run action
        // by design — qualifying would inventory requested/in_progress noise).
        $events = $this->classifier->consumedEventTypes($this->config(['families' => ['coord-message', 'impl-ci-wake']]));

        sort($events);
        $this->assertSame([
            'issue_comment.created',
            'issues.opened', 'issues.reopened',
            'pull_request.closed', 'pull_request.opened', 'pull_request.ready_for_review', 'pull_request.reopened',
            'push', 'workflow_run',
        ], $events);
    }

    public function test_consumed_event_types_kanban_triage_has_no_github_events(): void
    {
        // kanban-triage is a kanban-provider family — it consumes NO github event type.
        $this->assertSame([], $this->classifier->consumedEventTypes($this->config(['families' => ['kanban-triage']])));
    }

    public function test_consumed_event_types_triage_shim_default_has_no_github_events(): void
    {
        // The KanbanTriageClassifier shim defaults to [kanban-triage] → no github events.
        $this->assertSame([], (new KanbanTriageClassifier)->consumedEventTypes($this->config()));
    }

    // ---- coord-message family (default; back-compat) ----

    public function test_coord_message_to_me_surfaces_and_reattributes(): void
    {
        // `route_intents` is false here, so this is also the baseline of the wakePush pair: the
        // family emits its own channel_push.
        $r = $this->classify('issues.opened', $this->issue(4, ['to:me', 'from:other'], 'FROM: other'), 'org/coord');

        $this->assertCount(1, $r->intents);
        $this->assertSame('coord_issue', $r->intents[0]->kind);
        $this->assertCount(1, $r->targets);                        // paired channel_push
        $this->assertSame('other', $r->reattributedActor?->name);  // recovered from the from: label
    }

    public function test_coord_message_not_addressed_to_me_is_dropped(): void
    {
        // No disposition is configured, so this is the DEFAULT, `drop`.
        $r = $this->classify('issues.opened', $this->issue(4, ['to:someone-else', 'from:other']), 'org/coord');

        $this->assertSame([], $r->intents);
        $this->assertSame([], $r->targets);
        $this->assertNull($r->reattributedActor);
    }

    public function test_distinct_account_is_not_reattributed(): void
    {
        // Actor.name non-null ⇒ dedicated account ⇒ pre-classify echo handles it.
        $r = $this->classify('issues.opened', $this->issue(4, ['to:me']), 'org/coord', actorName: 'aimla-pm');

        $this->assertCount(1, $r->intents);
        $this->assertNull($r->reattributedActor);
    }

    // ---- coord-message: coord_non_addressed_disposition (DL-215) ----
    //
    // Sibling of impl_non_wake_disposition: the recipient gate softens from
    // gate-drop (default) to durable inbox-stage-without-wake, the PM completeness
    // backstop that doesn't depend on live-wake.

    // ---- coord-message: bare_reply_to_own_thread (DL-235, roundtable #160) ----
    //
    // `reply-dir B`: a BARE reply (no TO: line) falls back to thread membership, so an
    // agent wakes on a reply to a thread IT opened. Measured non-conformant on 6+ seats
    // across 3 installs, none with a digest configured, 112 dropped comments per impl
    // agent on one. The grant is narrow BY CONSTRUCTION — bare only, own-thread only,
    // and echo-guarded — because `from_me` (the wide knob that already existed) was
    // ruled the wrong answer by DL-213 on echo-safety and DL-190 on over-wake.

    public function test_bare_reply_on_own_thread_wakes_by_default(): void
    {
        // The reported gap: thread is `from:me` with no `to:me`, the reply carries no
        // TO: line. Before DL-235 this resolved to $forMe = false and was DROPPED.
        $r = $this->classify('issue_comment.created',
            ['issue' => ['number' => 9, 'title' => 'T', 'body' => 'thread body', 'labels' => [['name' => 'from:me'], ['name' => 'to:other']], 'html_url' => 'https://x/9'],
                'comment' => ['body' => "FROM: other\n\na bare reply, no TO: line"]],
            'org/coord');

        $this->assertCount(1, $r->intents);
        $this->assertCount(1, $r->targets);   // live wake
    }

    public function test_bare_reply_the_agent_authored_itself_does_not_wake(): void
    {
        // THE ECHO GUARD, and the whole reason this is not `from_me`. Under a shared
        // account every seat posts as one identity, so actor id cannot tell my own
        // comment from a counterparty's — the body FROM: line is the only discriminator.
        // Without this clause an authorship-keyed grant self-wakes on its author's own
        // bare follow-up: the cure carrying the disease DL-213 named.
        $r = $this->classify('issue_comment.created',
            ['issue' => ['number' => 9, 'title' => 'T', 'body' => 'b', 'labels' => [['name' => 'from:me'], ['name' => 'to:other']], 'html_url' => 'https://x/9'],
                'comment' => ['body' => "FROM: me\n\nmy own follow-up on my own thread"]],
            'org/coord');

        $this->assertSame([], $r->intents);
        $this->assertSame([], $r->targets);
    }

    public function test_bare_reply_on_someone_elses_thread_still_does_not_wake(): void
    {
        // NARROW: own-thread only. A bare reply on a thread this agent neither opened
        // nor was labelled on is still not its business — that is `to:`/`comment_to`
        // territory, and widening here would be the over-wake DL-190 removed.
        $r = $this->classify('issue_comment.created',
            ['issue' => ['number' => 9, 'title' => 'T', 'body' => 'b', 'labels' => [['name' => 'from:other'], ['name' => 'to:third']], 'html_url' => 'https://x/9'],
                'comment' => ['body' => "FROM: other\n\na bare reply"]],
            'org/coord');

        $this->assertSame([], $r->intents);
    }

    public function test_a_reply_addressed_elsewhere_on_own_thread_still_narrows(): void
    {
        // The unconditional narrow outranks the new grant: an explicit TO: someone-else
        // means NOT for me, even on my own thread. The grant fires only on $addressed
        // === null, never on false.
        $r = $this->classify('issue_comment.created',
            ['issue' => ['number' => 9, 'title' => 'T', 'body' => 'b', 'labels' => [['name' => 'from:me']], 'html_url' => 'https://x/9'],
                'comment' => ['body' => "FROM: other\nTO: third\n\nnot for me"]],
            'org/coord');

        $this->assertSame([], $r->intents);
    }

    public function test_bare_reply_grant_can_be_disabled_by_an_explicit_membership_list(): void
    {
        // An install that deliberately wants the pre-DL-235 behavior sets the list
        // explicitly — the default only reaches installs with no explicit key.
        $r = $this->classify('issue_comment.created',
            ['issue' => ['number' => 9, 'title' => 'T', 'body' => 'b', 'labels' => [['name' => 'from:me'], ['name' => 'to:other']], 'html_url' => 'https://x/9'],
                'comment' => ['body' => "FROM: other\n\nbare"]],
            'org/coord', classifierConfig: ['wake_membership' => ['to_me', 'to_all', 'comment_to']]);

        $this->assertSame([], $r->intents);
    }

    public function test_bare_reply_with_no_from_line_still_grants(): void
    {
        // An unattributable author (no FROM: line) yields null !== 'me', so it grants.
        // Correct: the narrow already denied anything addressed elsewhere, and a bare
        // unattributed reply on a thread I opened is still a reply to me. Fail-open here
        // is the safe direction — the failure this closes is a MISSED wake.
        $r = $this->classify('issue_comment.created',
            ['issue' => ['number' => 9, 'title' => 'T', 'body' => 'b', 'labels' => [['name' => 'from:me'], ['name' => 'to:other']], 'html_url' => 'https://x/9'],
                'comment' => ['body' => 'no addressing lines at all']],
            'org/coord');

        $this->assertCount(1, $r->intents);
    }

    public function test_coord_non_addressed_inbox_stage_stages_without_wake(): void
    {
        // inbox_stage: the same non-addressed event stages a normal coord Intent with
        // NO channel_push — a durable inbox record, never a live wake.
        $r = $this->classify('issues.opened', $this->issue(4, ['to:someone-else', 'from:other'], 'FROM: other'), 'org/coord',
            classifierConfig: ['coord_non_addressed_disposition' => 'inbox_stage']);

        $this->assertCount(1, $r->intents);
        $this->assertSame('coord_issue', $r->intents[0]->kind);
        $this->assertSame([], $r->targets);   // inbox only, no channel_push
        $this->assertSame('other', $r->reattributedActor?->name);  // reattribution still runs
    }

    public function test_coord_addressed_still_wakes_under_inbox_stage(): void
    {
        // The seam softens ONLY the non-addressed path; an addressed event still live-wakes.
        $r = $this->classify('issues.opened', $this->issue(4, ['to:me', 'from:other'], 'FROM: other'), 'org/coord',
            classifierConfig: ['coord_non_addressed_disposition' => 'inbox_stage']);

        $this->assertCount(1, $r->intents);
        $this->assertCount(1, $r->targets);   // wake preserved
    }

    public function test_coord_non_addressed_comment_addressed_elsewhere_inbox_staged(): void
    {
        // A comment whose body TO: names someone else NARROWS the wake (no push) but is
        // still a coordination event — inbox_stage stages it as the durable backstop.
        $r = $this->classify('issue_comment.created', $this->comment(9, ['from:other'], 'TO: third-party'), 'org/coord',
            classifierConfig: ['coord_non_addressed_disposition' => 'inbox_stage']);

        $this->assertCount(1, $r->intents);
        $this->assertSame('coord_comment', $r->intents[0]->kind);
        $this->assertSame([], $r->targets);
    }

    public function test_coord_non_addressed_inbox_stage_still_drops_noise_and_non_subject(): void
    {
        // The earlier drops (a non-coordination action, a drop_title_all_of noise title)
        // still fire under inbox_stage — the seam only softens the RECIPIENT gate.
        $noSubject = $this->classify('issues.closed', $this->issue(4, ['to:someone-else']), 'org/coord',
            classifierConfig: ['coord_non_addressed_disposition' => 'inbox_stage']);
        $this->assertSame([], $noSubject->intents);   // issues.closed is not a handled coord action

        $noise = $this->classify('issues.opened', $this->issue(4, ['to:someone-else'], '', 'Rule E back-merge paper-trail anchor'), 'org/coord',
            classifierConfig: ['coord_non_addressed_disposition' => 'inbox_stage', 'drop_title_all_of' => [['back-merge', 'paper-trail']]]);
        $this->assertSame([], $noise->intents);   // dropped before the recipient gate
    }

    public function test_coord_non_addressed_inbox_stage_on_route_intents_stages_intent(): void
    {
        // Under route_intents:true the intent is still staged (routing owns waking); the
        // seam widens WHICH events reach the inbox, never adds a hand-emit.
        $r = $this->classify('issues.opened', $this->issue(4, ['to:someone-else', 'from:other']), 'org/coord',
            classifierConfig: ['coord_non_addressed_disposition' => 'inbox_stage'], routeIntents: true);

        $this->assertCount(1, $r->intents);
        $this->assertSame([], $r->targets);
    }

    public function test_coord_non_addressed_unknown_value_falls_back_to_drop(): void
    {
        // Any value other than inbox_stage ⇒ drop (mirrors impl_non_wake_disposition).
        $r = $this->classify('issues.opened', $this->issue(4, ['to:someone-else']), 'org/coord',
            classifierConfig: ['coord_non_addressed_disposition' => 'bogus']);

        $this->assertSame([], $r->intents);
        $this->assertSame([], $r->targets);
    }

    // ---- family gating ----

    public function test_impl_ci_family_off_by_default(): void
    {
        // A push with the DEFAULT families (coord-message only) ⇒ no reaction.
        $r = $this->classify('push', ['ref' => 'refs/heads/main', 'head_commit' => ['message' => 'x']], 'org/impl');

        $this->assertSame([], $r->intents);
        $this->assertSame([], $r->targets);
    }

    // ---- impl-ci-wake family (opt-in) ----

    /** @return array<mixed> */
    private function implConfig(array $extra = []): array
    {
        return ['families' => ['impl-ci-wake'], 'scope_author_map' => ['org/impl' => 'device']] + $extra;
    }

    public function test_push_to_release_branch_wakes_release_landed(): void
    {
        $r = $this->classify('push', [
            'ref' => 'refs/heads/main',
            'after' => 'abc1234',
            'head_commit' => ['message' => 'Merge #9', 'id' => 'abc1234', 'url' => 'https://c/1'],
            'commits' => [['id' => 'abc1234'], ['id' => 'def5678']],
        ], 'org/impl', classifierConfig: $this->implConfig());

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_release_landed', $r->intents[0]->kind);
        $this->assertSame('abc1234', $r->intents[0]->subjectId);          // subjectId = landed commit sha (aimla's SHA-chain key)
        $this->assertSame('abc1234', $r->intents[0]->payload['head_sha']);
        $this->assertSame(2, $r->intents[0]->payload['commit_count']);
        $this->assertSame('device', $r->intents[0]->payload['from']);     // §1 scope-map on a label-less event
        $this->assertCount(1, $r->targets);
    }

    /**
     * A `pull_request.closed` payload, merged or not, into `$base`.
     *
     * @return array<mixed>
     */
    private function closedPr(bool $merged, string $base = 'main', array $extra = []): array
    {
        return array_merge([
            'action' => 'closed',
            'number' => 942,
            'pull_request' => [
                'number' => 942,
                'title' => 'release: v0.55.0',
                'html_url' => 'https://github.com/org/impl/pull/942',
                'merged' => $merged,
                'merge_commit_sha' => $merged ? 'abc1234' : 'f00ba12',
                'commits' => 26,
                'base' => ['ref' => $base],
            ],
            'repository' => ['html_url' => 'https://github.com/org/impl'],
        ], $extra);
    }

    public function test_pr_merged_into_release_branch_wakes_release_landed(): void
    {
        $r = $this->classify('pull_request.closed', $this->closedPr(true), 'org/impl', classifierConfig: $this->implConfig());

        $this->assertCount(1, $r->intents);
        $intent = $r->intents[0];
        $this->assertSame('impl_release_landed', $intent->kind);
        // The same subject the push carries for the same merge: the landed commit.
        $this->assertSame('abc1234', $intent->subjectId);
        $this->assertSame('abc1234', $intent->payload['head_sha']);
        $this->assertSame('main', $intent->payload['branch']);
        $this->assertSame(26, $intent->payload['commit_count']);
        $this->assertSame(942, $intent->payload['pr']);
        $this->assertSame('pull_request.closed', $intent->payload['event']);
        $this->assertSame('https://github.com/org/impl/pull/942', $intent->payload['url']);
        $this->assertSame('device', $intent->payload['from']);
        $this->assertStringContainsString('release: v0.55.0', $intent->summary);
        $this->assertCount(1, $r->targets);
    }

    public function test_pr_closed_without_merge_does_not_wake(): void
    {
        $r = $this->classify('pull_request.closed', $this->closedPr(false), 'org/impl', classifierConfig: $this->implConfig());

        $this->assertSame([], $r->intents);
        $this->assertSame([], $r->targets);
    }

    public function test_pr_merged_into_another_branch_does_not_wake(): void
    {
        $r = $this->classify('pull_request.closed', $this->closedPr(true, 'dev'), 'org/impl', classifierConfig: $this->implConfig());

        $this->assertSame([], $r->intents);
        $this->assertSame([], $r->targets);
    }

    public function test_pr_merged_into_a_configured_release_branch_wakes(): void
    {
        $r = $this->classify('pull_request.closed', $this->closedPr(true, 'trunk'), 'org/impl',
            classifierConfig: $this->implConfig(['release_branch' => 'trunk']));

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_release_landed', $r->intents[0]->kind);
    }

    public function test_pr_merge_by_a_denied_actor_does_not_wake(): void
    {
        // The push path keys the deny-list on `sender`; a merge's `sender` is who merged.
        $r = $this->classify('pull_request.closed',
            $this->closedPr(true, extra: ['sender' => ['login' => 'release-bot', 'id' => 7]]), 'org/impl',
            classifierConfig: $this->implConfig(['impl_wake_deny_actors' => ['release-bot']]));

        $this->assertSame([], $r->intents);
        $this->assertSame([], $r->targets);
    }

    public function test_pr_actions_other_than_closed_are_not_release_landings(): void
    {
        $r = $this->classify('pull_request.opened', $this->closedPr(true, extra: ['action' => 'opened']), 'org/impl',
            classifierConfig: $this->implConfig());

        $this->assertSame([], $r->intents);
    }

    public function test_push_to_non_release_branch_does_not_wake(): void
    {
        $r = $this->classify('push', ['ref' => 'refs/heads/feature-x', 'head_commit' => ['message' => 'wip']], 'org/impl', classifierConfig: $this->implConfig());

        $this->assertSame([], $r->intents);
    }

    public function test_branch_delete_push_does_not_wake(): void
    {
        $r = $this->classify('push', ['ref' => 'refs/heads/main', 'deleted' => true], 'org/impl', classifierConfig: $this->implConfig());

        $this->assertSame([], $r->intents);
    }

    public function test_workflow_run_failure_wakes(): void
    {
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'failure', 'name' => 'CI', 'id' => 5, 'html_url' => 'https://r/5']], 'org/impl', classifierConfig: $this->implConfig());

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_ci_failed', $r->intents[0]->kind);
    }

    /**
     * The bot run this knob exists to silence: a FAILING CI run, which without the
     * deny-list wakes (see test_workflow_run_failure_wakes, same payload + config).
     * Keying on WHO rather than the conclusion is the point — a bot's PR is the PM's
     * including its red runs. RED-when-reverted: drop the deny gate and this wakes.
     */
    public function test_denied_actor_does_not_wake_even_on_a_failing_run(): void
    {
        $r = $this->classify('workflow_run.completed', ['workflow_run' => [
            'status' => 'completed', 'conclusion' => 'failure', 'name' => 'CI', 'id' => 5, 'html_url' => 'https://r/5',
            'triggering_actor' => ['login' => 'dependabot[bot]', 'id' => 49699333],
        ]], 'org/impl', classifierConfig: $this->implConfig(['impl_wake_deny_actors' => ['dependabot[bot]']]));

        $this->assertSame([], $r->intents);
        $this->assertSame([], $r->targets);
    }

    public function test_denied_actor_matches_by_numeric_id_too(): void
    {
        // Logins rename; the numeric account id does not. Both spellings must work.
        $r = $this->classify('workflow_run.completed', ['workflow_run' => [
            'status' => 'completed', 'conclusion' => 'failure', 'name' => 'CI', 'id' => 5,
            'triggering_actor' => ['login' => 'renamed-since', 'id' => 49699333],
        ]], 'org/impl', classifierConfig: $this->implConfig(['impl_wake_deny_actors' => ['49699333']]));

        $this->assertSame([], $r->intents);
    }

    /**
     * THE FIELD CHOICE, pinned on a SYNTHETIC payload because it is not observable here:
     * 200 real workflow_run payloads on this install carried 0 actor/triggering_actor
     * divergence and only 2 re-runs, both re-run by the same account — a sample that never
     * contained the condition. So the two are made to differ deliberately.
     *
     * A human re-running a bot's workflow is a human asking for that result: triggering_actor
     * is the human ⇒ WAKES. Keying on `actor` (who triggered the ORIGINAL run) would suppress
     * it. RED-when-reverted: read 'actor' first in ImplCiWakeFamily::actorDenied() and this goes silent.
     */
    public function test_human_rerun_of_a_denied_actors_workflow_still_wakes(): void
    {
        $r = $this->classify('workflow_run.completed', ['workflow_run' => [
            'status' => 'completed', 'conclusion' => 'failure', 'name' => 'CI', 'id' => 5, 'html_url' => 'https://r/5',
            'run_attempt' => 2,
            'actor' => ['login' => 'dependabot[bot]', 'id' => 49699333],   // triggered the ORIGINAL run
            'triggering_actor' => ['login' => 'a-human', 'id' => 4242],    // caused THIS run
        ]], 'org/impl', classifierConfig: $this->implConfig(['impl_wake_deny_actors' => ['dependabot[bot]']]));

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_ci_failed', $r->intents[0]->kind);
    }

    public function test_denied_actor_is_a_non_wake_not_a_drop_under_inbox_stage(): void
    {
        // sola's load-bearing requirement (roundtable #163): the filter must produce a
        // non-wake that flows through impl_non_wake_disposition, never a pre-gate drop —
        // otherwise the knob is lossy by default and un-opt-out-able. Digest, not drop.
        $r = $this->classify('workflow_run.completed', ['workflow_run' => [
            'status' => 'completed', 'conclusion' => 'failure', 'name' => 'CI', 'id' => 5, 'html_url' => 'https://r/5',
            'triggering_actor' => ['login' => 'dependabot[bot]', 'id' => 49699333],
        ]], 'org/impl', classifierConfig: $this->implConfig([
            'impl_wake_deny_actors' => ['dependabot[bot]'],
            'impl_non_wake_disposition' => 'inbox_stage',
        ]));

        $this->assertCount(1, $r->intents);          // the record survives
        $this->assertSame([], $r->targets);          // but no live wake
    }

    public function test_denied_actor_on_a_push_keys_on_sender(): void
    {
        $r = $this->classify('push', [
            'ref' => 'refs/heads/main', 'after' => 'abc1234',
            'head_commit' => ['message' => 'chore(deps): bump lib'],
            'sender' => ['login' => 'dependabot[bot]', 'id' => 49699333],
        ], 'org/impl', classifierConfig: $this->implConfig([
            'release_branch' => 'main',
            'impl_wake_deny_actors' => ['dependabot[bot]'],
        ]));

        $this->assertSame([], $r->intents);
    }

    public function test_non_denied_actor_is_unaffected_by_a_populated_deny_list(): void
    {
        // The negative control that makes the suppressions attributable to the LIST rather
        // than to the gate existing at all.
        $r = $this->classify('workflow_run.completed', ['workflow_run' => [
            'status' => 'completed', 'conclusion' => 'failure', 'name' => 'CI', 'id' => 5, 'html_url' => 'https://r/5',
            'triggering_actor' => ['login' => 'a-human', 'id' => 4242],
        ]], 'org/impl', classifierConfig: $this->implConfig(['impl_wake_deny_actors' => ['dependabot[bot]']]));

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_ci_failed', $r->intents[0]->kind);
    }

    public function test_absent_deny_list_is_byte_identical(): void
    {
        // Absent ⇒ prior behavior, even for an actor an install might want denied.
        $r = $this->classify('workflow_run.completed', ['workflow_run' => [
            'status' => 'completed', 'conclusion' => 'failure', 'name' => 'CI', 'id' => 5, 'html_url' => 'https://r/5',
            'triggering_actor' => ['login' => 'dependabot[bot]', 'id' => 49699333],
        ]], 'org/impl', classifierConfig: $this->implConfig());

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_ci_failed', $r->intents[0]->kind);
    }

    public function test_workflow_run_success_non_provenance_does_not_wake(): void
    {
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'success', 'name' => 'CI', 'id' => 6]], 'org/impl', classifierConfig: $this->implConfig());

        $this->assertSame([], $r->intents);
    }

    public function test_workflow_run_cancelled_is_benign_no_wake(): void
    {
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'cancelled', 'name' => 'CI', 'id' => 6]], 'org/impl', classifierConfig: $this->implConfig());

        $this->assertSame([], $r->intents);
    }

    public function test_workflow_run_unknown_conclusion_wakes_fail_loud(): void
    {
        // A new/unknown GitHub conclusion is NOT in the benign set ⇒ wakes (fail-loud);
        // the pre-fix allow-set would have silently dropped it.
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'action_required', 'name' => 'CI', 'id' => 6]], 'org/impl', classifierConfig: $this->implConfig());

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_ci_failed', $r->intents[0]->kind);
    }

    public function test_workflow_run_provenance_success_wakes(): void
    {
        $r = $this->classify(
            'workflow_run.completed',
            ['workflow_run' => ['status' => 'completed', 'conclusion' => 'success', 'name' => 'SLSA provenance', 'id' => 7]],
            'org/impl',
            classifierConfig: $this->implConfig(['provenance_patterns' => ['slsa']]),
        );

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_provenance_ok', $r->intents[0]->kind);
    }

    public function test_incomplete_workflow_run_does_not_wake(): void
    {
        $r = $this->classify('workflow_run.requested', ['workflow_run' => ['status' => 'in_progress', 'name' => 'CI', 'id' => 8]], 'org/impl', classifierConfig: $this->implConfig());

        $this->assertSame([], $r->intents);
    }

    // ---- impl-ci-wake: ci_failure_workflow_patterns filter (DL-197) ----

    public function test_ci_failure_filter_empty_wakes_any_failure(): void
    {
        // Absent filter ⇒ any workflow's failure wakes (back-compat, byte-identical).
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'failure', 'name' => 'Retention sweep', 'id' => 5]], 'org/impl', classifierConfig: $this->implConfig());

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_ci_failed', $r->intents[0]->kind);
    }

    public function test_ci_failure_filter_matched_name_wakes(): void
    {
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'failure', 'name' => 'Protocol integrity', 'id' => 5]], 'org/impl', classifierConfig: $this->implConfig(['ci_failure_workflow_patterns' => ['protocol integrity']]));

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_ci_failed', $r->intents[0]->kind);
    }

    public function test_ci_failure_filter_unmatched_name_does_not_wake(): void
    {
        // A non-watched workflow's failure is filtered out → non-wake, default drop.
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'failure', 'name' => 'Retention sweep', 'id' => 5]], 'org/impl', classifierConfig: $this->implConfig(['ci_failure_workflow_patterns' => ['protocol integrity']]));

        $this->assertSame([], $r->intents);
        $this->assertSame([], $r->targets);
    }

    public function test_ci_failure_filter_unmatched_name_inbox_staged_when_disposition_set(): void
    {
        // A filtered-out failure is a NON-wake run: with inbox_stage it stages like any
        // benign run (impl_ci, no channel_push) — conclusion-agnostic staging.
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'failure', 'name' => 'Retention sweep', 'id' => 5, 'html_url' => 'https://r/5']], 'org/impl', classifierConfig: $this->implConfig(['ci_failure_workflow_patterns' => ['protocol integrity'], 'impl_non_wake_disposition' => 'inbox_stage']));

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_ci', $r->intents[0]->kind);
        $this->assertSame([], $r->targets);
    }

    public function test_ci_failure_filter_matched_name_unknown_conclusion_still_wakes_fail_loud(): void
    {
        // The filter narrows WHICH workflows, never WHICH conclusions: a matched
        // workflow with an unknown conclusion still wakes fail-loud.
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'stale', 'name' => 'Protocol integrity', 'id' => 5]], 'org/impl', classifierConfig: $this->implConfig(['ci_failure_workflow_patterns' => ['protocol integrity']]));

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_ci_failed', $r->intents[0]->kind);
    }

    public function test_ci_failure_filter_substring_matches_ci_of_ci(): void
    {
        // `protocol integrity` substring-matches `Protocol integrity tests` too — both
        // are oversight gates; substring is the desired behavior (sola/aimla intent).
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'failure', 'name' => 'Protocol integrity tests', 'id' => 5]], 'org/impl', classifierConfig: $this->implConfig(['ci_failure_workflow_patterns' => ['protocol integrity']]));

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_ci_failed', $r->intents[0]->kind);
    }

    public function test_ci_failure_filter_is_case_insensitive(): void
    {
        // Config `Protocol integrity` (mixed case) is lowercased at parse; matching
        // lowercases the name → matches regardless of case.
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'failure', 'name' => 'Protocol integrity', 'id' => 5]], 'org/impl', classifierConfig: $this->implConfig(['ci_failure_workflow_patterns' => ['Protocol integrity']]));

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_ci_failed', $r->intents[0]->kind);
    }

    public function test_ci_failure_filter_empty_name_wakes_fail_loud(): void
    {
        // A failure with NO workflow name can't be matched against the allow-list →
        // it is never filtered, and wakes fail-loud (preserves pre-filter behavior).
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'failure', 'id' => 5]], 'org/impl', classifierConfig: $this->implConfig(['ci_failure_workflow_patterns' => ['protocol integrity']]));

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_ci_failed', $r->intents[0]->kind);
    }

    public function test_ci_failure_filter_multi_pattern_second_match_wakes(): void
    {
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'failure', 'name' => 'Protocol integrity', 'id' => 5]], 'org/impl', classifierConfig: $this->implConfig(['ci_failure_workflow_patterns' => ['alpha', 'protocol integrity']]));

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_ci_failed', $r->intents[0]->kind);
    }

    public function test_ci_failure_filter_does_not_affect_provenance_success(): void
    {
        // The failure filter is applied ONLY in the failure branch — the provenance
        // SUCCESS path is orthogonal. Filter set, provenance_patterns empty, a matched
        // name concluding success ⇒ NO wake (the filter is never consulted here).
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'success', 'name' => 'Protocol integrity', 'id' => 5]], 'org/impl', classifierConfig: $this->implConfig(['ci_failure_workflow_patterns' => ['protocol integrity']]));

        $this->assertSame([], $r->intents);
    }

    // ---- impl-ci-wake: impl_repos gate (R1, DL-189) ----

    public function test_impl_repos_gate_wakes_when_scope_in_list(): void
    {
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'failure', 'name' => 'CI', 'id' => 5]], 'org/impl', classifierConfig: $this->implConfig(['impl_repos' => ['org/impl', 'org/other']]));

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_ci_failed', $r->intents[0]->kind);
    }

    public function test_impl_repos_gate_drops_when_scope_not_in_list(): void
    {
        // A wake-worthy event on a repo OUTSIDE the configured subset is gate-dropped
        // (e.g. a coord-repo push/CI event a PM doesn't want to self-wake on).
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'failure', 'name' => 'CI', 'id' => 5]], 'org/coord', classifierConfig: $this->implConfig(['impl_repos' => ['org/impl']]));

        $this->assertSame([], $r->intents);
        $this->assertSame([], $r->targets);
    }

    public function test_impl_repos_gate_is_case_insensitive(): void
    {
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'failure', 'name' => 'CI', 'id' => 5]], 'ORG/Impl', classifierConfig: $this->implConfig(['impl_repos' => ['org/impl']]));

        $this->assertCount(1, $r->intents);
    }

    public function test_impl_repos_empty_wakes_all_subscribed(): void
    {
        // Absent impl_repos ⇒ v0.50.0 back-compat: every subscribed repo wakes.
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'failure', 'name' => 'CI', 'id' => 5]], 'org/anything', classifierConfig: $this->implConfig());

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_ci_failed', $r->intents[0]->kind);
    }

    // ---- coord-message: drop_title_all_of noise filter (R1, DL-189) ----

    public function test_drop_title_all_of_drops_when_all_substrings_present(): void
    {
        $r = $this->classify(
            'issues.opened',
            $this->issue(9, ['to:me'], '', 'Rule E back-merge sync — paper-trail anchor for v0.50.0'),
            'org/coord',
            classifierConfig: ['drop_title_all_of' => [['Rule E back-merge sync', 'paper-trail anchor']]],
        );

        $this->assertSame([], $r->intents);
        $this->assertSame([], $r->targets);
    }

    public function test_drop_title_all_of_keeps_when_only_partial_match(): void
    {
        // Only one of the two substrings present ⇒ NOT a match ⇒ kept + surfaced.
        $r = $this->classify(
            'issues.opened',
            $this->issue(9, ['to:me'], '', 'Rule E back-merge sync completed'),
            'org/coord',
            classifierConfig: ['drop_title_all_of' => [['Rule E back-merge sync', 'paper-trail anchor']]],
        );

        $this->assertCount(1, $r->intents);
        $this->assertSame('coord_issue', $r->intents[0]->kind);
    }

    public function test_drop_title_all_of_is_case_insensitive(): void
    {
        $r = $this->classify(
            'issues.opened',
            $this->issue(9, ['to:me'], '', 'RULE E BACK-MERGE SYNC — PAPER-TRAIL ANCHOR'),
            'org/coord',
            classifierConfig: ['drop_title_all_of' => [['Rule E back-merge sync', 'paper-trail anchor']]],
        );

        $this->assertSame([], $r->intents);
    }

    public function test_drop_title_all_of_absent_keeps_subject(): void
    {
        // No config ⇒ back-compat: an ordinary addressed subject surfaces unchanged.
        $r = $this->classify('issues.opened', $this->issue(9, ['to:me'], '', 'Rule E back-merge sync — paper-trail anchor'), 'org/coord');

        $this->assertCount(1, $r->intents);
        $this->assertSame('coord_issue', $r->intents[0]->kind);
    }

    public function test_drop_title_all_of_suppresses_comments_on_a_matched_issue(): void
    {
        // Blast radius: for an issue_comment the title is the PARENT issue's, so a
        // matched drop-group suppresses even a to:me-addressed comment on that issue.
        $payload = [
            'issue' => ['number' => 9, 'title' => 'Rule E back-merge sync — paper-trail anchor', 'labels' => [['name' => 'to:me']]],
            'comment' => ['body' => 'TO: me', 'html_url' => 'https://x/9#c1', 'id' => 1, 'created_at' => '2026-07-12T00:00:00Z'],
        ];
        $r = $this->classify('issue_comment.created', $payload, 'org/coord', classifierConfig: ['drop_title_all_of' => [['Rule E back-merge sync', 'paper-trail anchor']]]);

        $this->assertSame([], $r->intents);
        $this->assertSame([], $r->targets);
    }

    // ---- kanban-triage family (opt-in; folded DL-168) ----

    /**
     * @param  array<mixed>  $card
     * @param  list<string>  $families
     */
    private function classifyKanbanCreated(array $card, array $families = ['kanban-triage'], bool $actorIsAgent = false, bool $routeIntents = false): ClassifyResult
    {
        $raw = [
            'identity' => ['kanban_user_id' => 1],
            'subscriptions' => [],
            'classifier' => ['class' => CoordinationClassifier::class, 'config' => ['families' => $families]],
        ];
        if ($routeIntents) {
            $raw['channel'] = ['socket' => '/tmp/test-triage-channel.sock', 'route_intents' => true];
        }
        $agent = AgentConfig::fromArray('pm', $raw);

        return $this->classifier->classify(new ClassifyContext(
            'task.created',
            ['subject_id' => 42, 'board_id' => 5, 'payload' => ['name' => 'Investigate flake'], 'card' => $card],
            new Actor(id: '7', name: 'human', isKnownAgent: $actorIsAgent),
            'kanban', '5', $agent,
        ));
    }

    public function test_kanban_triage_family_wakes_human_untriaged(): void
    {
        $r = $this->classifyKanbanCreated(['tags' => [], 'external_references' => []]);

        $this->assertCount(1, $r->intents);                                    // inbox new_card from the InboxOnly base
        $this->assertSame('new_card', $r->intents[0]->kind);
        $this->assertCount(1, $r->targets);
        $this->assertSame('channel_push', $r->targets[0]->handler);
        $this->assertSame($r->intents[0]->subjectId, $r->targets[0]->targetId); // silent-drop guard
        $this->assertSame($r->intents[0]->toArray(), $r->targets[0]->payload);
    }

    public function test_kanban_triage_suppresses_hand_emit_on_route_intents_true(): void
    {
        // DL-191: on a route_intents channel the triage push is suppressed — the base
        // new_card intent still routes (single wake), so no double-wake and no miss.
        $r = $this->classifyKanbanCreated(['tags' => [], 'external_references' => []], routeIntents: true);

        $this->assertCount(1, $r->intents);                 // base new_card intent routes
        $this->assertSame('new_card', $r->intents[0]->kind);
        $this->assertSame([], $r->targets);                 // no hand-emit
    }

    public function test_kanban_triage_family_suppresses_triaged_card(): void
    {
        $r = $this->classifyKanbanCreated(['tags' => ['triaged'], 'external_references' => []]);

        $this->assertCount(1, $r->intents);   // still inbox-staged
        $this->assertSame([], $r->targets);   // but no wake
    }

    public function test_kanban_triage_family_suppresses_agent_filed_card(): void
    {
        $r = $this->classifyKanbanCreated(['tags' => [], 'external_references' => []], actorIsAgent: true);

        $this->assertCount(1, $r->intents);
        $this->assertSame([], $r->targets);
    }

    public function test_kanban_event_inbox_staged_but_no_wake_when_family_off(): void
    {
        // Default families (coord-message only): a human untriaged kanban card is
        // still inbox-staged by the InboxOnly base, but does NOT wake — the triage
        // wake is gated behind enabling the kanban-triage family.
        $r = $this->classifyKanbanCreated(['tags' => [], 'external_references' => []], families: ['coord-message']);

        $this->assertCount(1, $r->intents);
        $this->assertSame('new_card', $r->intents[0]->kind);
        $this->assertSame([], $r->targets);
    }

    // ---- coord-message: wake_membership (Phase-2, DL-190) — narrow default flip ----

    public function test_wake_membership_narrow_default_drops_from_me_only(): void
    {
        // A thread I opened (from:me) with no to:me / to:all: from_me is OUT of the
        // default (DL-213 added only comment_to), so an own-thread open does not
        // live-wake — from_me stays an opt-in.
        $r = $this->classify('issues.opened', $this->issue(9, ['from:me']), 'org/coord');

        $this->assertSame([], $r->intents);
        $this->assertSame([], $r->targets);
    }

    public function test_wake_membership_from_me_opt_in_surfaces_own_thread(): void
    {
        $r = $this->classify('issues.opened', $this->issue(9, ['from:me']), 'org/coord',
            classifierConfig: ['wake_membership' => ['to_me', 'to_all', 'from_me']]);

        $this->assertCount(1, $r->intents);
        $this->assertSame('coord_issue', $r->intents[0]->kind);
    }

    public function test_wake_membership_default_still_wakes_to_me_and_to_all(): void
    {
        $this->assertCount(1, $this->classify('issues.opened', $this->issue(9, ['to:me']), 'org/coord')->intents);
        $this->assertCount(1, $this->classify('issues.opened', $this->issue(9, ['to:all']), 'org/coord')->intents);
    }

    // ---- coord-message: comment_to (DL-192) — directed body-TO:<self> GRANTS on opt-in ----

    /**
     * An issue_comment payload: the parent issue carries the thread labels, the
     * comment carries the body TO: line the grant/narrow reads.
     *
     * @param  list<string>  $labelNames
     * @return array<string, mixed>
     */
    private function comment(int $number, array $labelNames, string $body): array
    {
        $labels = array_map(static fn (string $n): array => ['name' => $n], $labelNames);

        return [
            'issue' => ['number' => $number, 'title' => 'T', 'labels' => $labels],
            'comment' => ['body' => $body, 'html_url' => 'https://x/'.$number.'#c1', 'id' => 1, 'created_at' => '2026-07-12T00:00:00Z'],
        ];
    }

    public function test_comment_to_grants_a_directed_comment_on_an_unaddressed_thread(): void
    {
        // The cross-thread pull-in: a comment "TO: me" on a thread labelled to:other
        // (I neither opened nor was labelled on) GRANTS when comment_to is opted in.
        $r = $this->classify('issue_comment.created', $this->comment(9, ['from:other', 'to:other'], 'TO: me'),
            'org/coord', classifierConfig: ['wake_membership' => ['to_me', 'to_all', 'comment_to']]);

        $this->assertCount(1, $r->intents);
        $this->assertSame('coord_comment', $r->intents[0]->kind);
    }

    public function test_comment_to_on_by_default_grants_a_directed_comment(): void
    {
        // DL-213: comment_to is now in the fleet DEFAULT. The SAME pull-in comment, with
        // NO explicit wake_membership, now GRANTS — reds against the pre-flip
        // [to_me, to_all] default, which returned no intents.
        $r = $this->classify('issue_comment.created', $this->comment(9, ['from:other', 'to:other'], 'TO: me'), 'org/coord');

        $this->assertCount(1, $r->intents);
        $this->assertSame('coord_comment', $r->intents[0]->kind);
    }

    public function test_wake_membership_explicit_narrow_without_comment_to_stays_dark(): void
    {
        // DL-213: an install that set wake_membership EXPLICITLY and omitted comment_to
        // OVERRIDES the default — its directed-reply pull-ins stay dark. The flip must not
        // silently rewrite a deliberate operator config (bridge:check warns on it instead).
        $r = $this->classify('issue_comment.created', $this->comment(9, ['from:other', 'to:other'], 'TO: me'),
            'org/coord', classifierConfig: ['wake_membership' => ['to_me', 'to_all']]);

        $this->assertSame([], $r->intents);
        $this->assertSame([], $r->targets);
    }

    public function test_comment_to_default_is_echo_safe_on_a_comment_addressed_elsewhere(): void
    {
        // DL-213 property (2): the default grant keys on the directed TO: line, not
        // authorship, so under the shared account a comment TO someone else never wakes —
        // even with comment_to now default-on and even carrying a to:me thread label.
        $r = $this->classify('issue_comment.created', $this->comment(9, ['to:me'], 'TO: other'), 'org/coord');

        $this->assertSame([], $r->intents);
    }

    public function test_comment_to_narrow_still_denies_a_comment_addressed_elsewhere(): void
    {
        // Narrow is UNCONDITIONAL: even with comment_to set AND a to:me label that would
        // otherwise wake, a comment "TO: other" denies membership → no wake.
        $r = $this->classify('issue_comment.created', $this->comment(9, ['to:me'], 'TO: other'),
            'org/coord', classifierConfig: ['wake_membership' => ['to_me', 'to_all', 'comment_to']]);

        $this->assertSame([], $r->intents);
    }

    public function test_comment_to_null_body_falls_back_to_labels(): void
    {
        // A comment with NO TO: line falls back to label membership (comment_to or not):
        // a to:me label wakes; an unaddressed thread does not.
        $cfg = ['wake_membership' => ['to_me', 'to_all', 'comment_to']];
        $this->assertCount(1, $this->classify('issue_comment.created', $this->comment(9, ['to:me'], 'no directive'), 'org/coord', classifierConfig: $cfg)->intents);
        $this->assertSame([], $this->classify('issue_comment.created', $this->comment(9, ['to:other'], 'no directive'), 'org/coord', classifierConfig: $cfg)->intents);
    }

    public function test_comment_to_naming_one_labelled_recipient_does_not_wake_the_other(): void
    {
        // rt#614 item 5: a comment's body TO: line, not the thread's to: labels, decides
        // who wakes. On a thread labelled to:x AND to:y, a comment "TO: x" wakes x only;
        // y's to_me label grant is narrowed away and, under the default
        // coord_non_addressed_disposition (drop), y gets nothing at all.
        $payload = $this->comment(9, ['from:z', 'to:x', 'to:y'], "FROM: z\nTO: x\nfor x only");

        $y = $this->classify('issue_comment.created', $payload, 'org/coord', me: 'y');
        $this->assertSame([], $y->intents);
        $this->assertSame([], $y->targets);

        $x = $this->classify('issue_comment.created', $payload, 'org/coord', me: 'x');
        $this->assertCount(1, $x->intents);
        $this->assertSame('coord_comment', $x->intents[0]->kind);
    }

    // ---- coord-message: coord_extra_actions (Phase-2, DL-190) — allow-list extension ----

    public function test_coord_extra_actions_surfaces_configured_action(): void
    {
        // pull_request.synchronize is NOT in the fail-safe default allow-list.
        $pr = ['pull_request' => ['number' => 5, 'title' => 'T', 'body' => '', 'labels' => [['name' => 'to:me']], 'html_url' => 'https://x/5']];
        $r = $this->classify('pull_request.synchronize', $pr, 'org/coord',
            classifierConfig: ['coord_extra_actions' => ['pull_request' => ['synchronize']]]);

        $this->assertCount(1, $r->intents);
        $this->assertSame('coord_pr', $r->intents[0]->kind);
    }

    public function test_coord_extra_actions_absent_drops_unlisted_action(): void
    {
        // Fail-safe: an unlisted action is dropped when not opted in.
        $pr = ['pull_request' => ['number' => 5, 'title' => 'T', 'labels' => [['name' => 'to:me']], 'html_url' => 'https://x/5']];
        $r = $this->classify('pull_request.synchronize', $pr, 'org/coord');

        $this->assertSame([], $r->intents);
    }

    // ---- impl-ci-wake: impl_non_wake_disposition (Phase-2, DL-190) ----

    public function test_drop_default_gate_drops_non_wake_event(): void
    {
        $r = $this->classify('workflow_run.completed',
            ['workflow_run' => ['status' => 'completed', 'conclusion' => 'success', 'name' => 'CI', 'id' => 6]],
            'org/impl', classifierConfig: $this->implConfig());

        $this->assertSame([], $r->intents);
        $this->assertSame([], $r->targets);
    }

    public function test_inbox_stage_stages_benign_workflow_run_without_wake(): void
    {
        $r = $this->classify('workflow_run.completed',
            ['workflow_run' => ['status' => 'completed', 'conclusion' => 'success', 'name' => 'CI', 'id' => 6, 'html_url' => 'https://r/6']],
            'org/impl', classifierConfig: $this->implConfig(['impl_non_wake_disposition' => 'inbox_stage']));

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_ci', $r->intents[0]->kind);
        $this->assertSame([], $r->targets);   // inbox only, no channel_push
    }

    public function test_inbox_stage_stages_non_release_push_without_wake(): void
    {
        $r = $this->classify('push',
            ['ref' => 'refs/heads/feature-x', 'after' => 'abc123', 'head_commit' => ['message' => 'wip', 'url' => 'https://c/abc'], 'commits' => [['id' => 'abc123']]],
            'org/impl', classifierConfig: $this->implConfig(['impl_non_wake_disposition' => 'inbox_stage']));

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_push', $r->intents[0]->kind);
        $this->assertSame('abc123', $r->intents[0]->subjectId);
        $this->assertSame('feature-x', $r->intents[0]->payload['branch']);
        $this->assertSame([], $r->targets);
    }

    public function test_impl_push_wake_branches_withholds_a_feature_push_only_on_a_route_intents_channel(): void
    {
        // route_intents:false — staging is the quiet digest and never reaches the channel,
        // so the filter does not apply (the test above is the same push on that channel).
        // route_intents:true — staging IS delivering (DL-006), so the push is withheld.
        $push = ['ref' => 'refs/heads/feature-x', 'after' => 'abc123', 'head_commit' => ['message' => 'wip'], 'commits' => []];
        $r = $this->classify('push', $push, 'org/impl',
            classifierConfig: $this->implConfig(['impl_non_wake_disposition' => 'inbox_stage']), routeIntents: true);

        $this->assertSame([], $r->intents);
        $this->assertSame([], $r->targets);
        $this->assertSame(CoordinationClassifier::IMPL_PUSH_NOT_A_WAKE_BRANCH, $r->dropReason);
    }

    public function test_impl_push_wake_branches_withholds_a_tag_push_on_a_route_intents_channel(): void
    {
        $push = ['ref' => 'refs/tags/main', 'after' => 'abc123', 'head_commit' => ['message' => 'tag'], 'commits' => []];
        $r = $this->classify('push', $push, 'org/impl',
            classifierConfig: $this->implConfig(['impl_non_wake_disposition' => 'inbox_stage']), routeIntents: true);

        $this->assertSame([], $r->intents);
    }

    public function test_impl_push_wake_branches_does_not_touch_the_release_landed_wake(): void
    {
        // A release-branch push is a wake signal, not an impl_push: it wakes even when the
        // configured list does not name the release branch.
        $push = ['ref' => 'refs/heads/main', 'after' => 'def456', 'head_commit' => ['message' => 'release'], 'commits' => []];
        $r = $this->classify('push', $push, 'org/impl',
            classifierConfig: $this->implConfig(['impl_non_wake_disposition' => 'inbox_stage', 'impl_push_wake_branches' => ['dev']]), routeIntents: true);

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_release_landed', $r->intents[0]->kind);
    }

    public function test_inbox_stage_skips_non_terminal_workflow_run(): void
    {
        $r = $this->classify('workflow_run.requested',
            ['workflow_run' => ['status' => 'in_progress', 'name' => 'CI', 'id' => 8]],
            'org/impl', classifierConfig: $this->implConfig(['impl_non_wake_disposition' => 'inbox_stage']));

        $this->assertSame([], $r->intents);
    }

    public function test_inbox_stage_skips_branch_delete_push(): void
    {
        $r = $this->classify('push', ['ref' => 'refs/heads/feature-x', 'deleted' => true],
            'org/impl', classifierConfig: $this->implConfig(['impl_non_wake_disposition' => 'inbox_stage']));

        $this->assertSame([], $r->intents);
    }

    public function test_inbox_stage_wake_worthy_still_wakes(): void
    {
        // A release-branch push is wake-worthy in BOTH dispositions.
        $r = $this->classify('push',
            ['ref' => 'refs/heads/main', 'after' => 'def456', 'head_commit' => ['message' => 'release', 'url' => 'https://c/def'], 'commits' => [['id' => 'def456']]],
            'org/impl', classifierConfig: $this->implConfig(['impl_non_wake_disposition' => 'inbox_stage']));

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_release_landed', $r->intents[0]->kind);
        $this->assertCount(1, $r->targets);   // wake preserved
    }

    // ---- wakePush: route_intents suppresses every family's hand-emit (DL-191) ----

    public function test_coord_message_suppresses_hand_emit_on_route_intents_true(): void
    {
        // F-A regression (sola's route_intents:true profile): the intent is still
        // staged (route_intents routes it → single wake), but the classifier emits
        // NO channel_push, so the dispatcher's routed push isn't a double-wake.
        $r = $this->classify('issues.opened', $this->issue(4, ['to:me', 'from:other'], 'FROM: other'), 'org/coord', routeIntents: true);

        $this->assertCount(1, $r->intents);
        $this->assertSame('coord_issue', $r->intents[0]->kind);
        $this->assertSame([], $r->targets);
    }

    public function test_coord_message_narrow_gate_still_drops_non_member_on_route_intents(): void
    {
        // The wake_membership gate returns null (no intent) BEFORE the emit decision,
        // so route_intents cannot widen the wake past the narrow gate — a non-member
        // stages no intent to route.
        $r = $this->classify('issues.opened', $this->issue(4, ['to:someone-else', 'from:other']), 'org/coord', routeIntents: true);

        $this->assertSame([], $r->intents);
        $this->assertSame([], $r->targets);
    }

    public function test_impl_wake_suppresses_hand_emit_on_route_intents_true(): void
    {
        // Wake-worthy impl event on a route_intents channel: Intent staged, no push.
        $r = $this->classify('workflow_run.completed',
            ['workflow_run' => ['status' => 'completed', 'conclusion' => 'failure', 'name' => 'CI', 'id' => 5, 'html_url' => 'https://r/5']],
            'org/impl', classifierConfig: $this->implConfig(), routeIntents: true);

        $this->assertCount(1, $r->intents);
        $this->assertSame('impl_ci_failed', $r->intents[0]->kind);
        $this->assertSame([], $r->targets);
    }

    public function test_sola_profile_inbox_stage_on_route_intents_true(): void
    {
        // The full sola impl profile: inbox_stage + route_intents:true. Every terminal
        // event stages an Intent, none emits a classifier push (routing owns waking).
        $cfg = $this->implConfig(['impl_non_wake_disposition' => 'inbox_stage']);

        $fail = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'failure', 'name' => 'CI', 'id' => 5]], 'org/impl', classifierConfig: $cfg, routeIntents: true);
        $this->assertSame('impl_ci_failed', $fail->intents[0]->kind);
        $this->assertSame([], $fail->targets);

        $benign = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'success', 'name' => 'CI', 'id' => 6]], 'org/impl', classifierConfig: $cfg, routeIntents: true);
        $this->assertSame('impl_ci', $benign->intents[0]->kind);
        $this->assertSame([], $benign->targets);
    }

    // ---- impl-ci-wake: github_user_id-never-on-wake-identity invariant (Phase-2, DL-190) ----

    public function test_impl_wake_identity_is_author_agent_by_name_not_pusher_id(): void
    {
        // scope_author_map attributes to the agent by NAME; the wake payload `from`
        // is the agent (`device`), never the raw pusher github id (`99`) — so the
        // dispatcher echo gate can't drop the agent's own-repo landing.
        $r = $this->classify('workflow_run.completed', ['workflow_run' => ['status' => 'completed', 'conclusion' => 'failure', 'name' => 'CI', 'id' => 5]], 'org/impl', classifierConfig: $this->implConfig());

        $this->assertSame('device', $r->intents[0]->payload['from']);
    }

    // ---- coord-message: actor attribution vs thread authorship (DL-252, card#5721) ----
    //
    // roundtable #209. An action that creates no text — `issues.reopened` and every
    // sibling an install can add — carries nothing the ACTOR wrote, so the pre-DL-252
    // fall-through handed the thread's frozen `from:` label (its OPENER) to the
    // Intent's Actor and to the rendered summary. A seat that had never heard of the
    // defect read one such summary, formed a belief about who reopened the thread,
    // and posted it as fact. Under a shared upstream identity (DL-002) the true actor
    // is UNRECOVERABLE, not merely unimplemented — so the fix is to stop implying
    // one, and to say so where both a machine and a reader can see it.

    public function test_bodyless_issue_action_does_not_report_the_thread_author_as_the_actor(): void
    {
        // The reported shape: `other` OPENED #4; somebody reopened it. Both surfaces
        // that carried `other` before — the Intent's actor and `payload.from` — must
        // now carry nobody.
        $r = $this->classify('issues.reopened', $this->issue(4, ['to:me', 'from:other'], 'FROM: other'), 'org/coord');

        $this->assertCount(1, $r->intents);
        $this->assertNull($r->intents[0]->actor->name);
        $this->assertNull($r->intents[0]->payload['from']);
    }

    public function test_bodyless_issue_action_marks_the_actor_unattributable_in_the_payload(): void
    {
        // PRESENCE, not absence: an absent key and a null one read identically to a
        // careless consumer, and an absence-only assertion would also pass on an
        // implementation that emitted nothing at all. The marker is the fix.
        $r = $this->classify('issues.reopened', $this->issue(4, ['to:me', 'from:other'], 'FROM: other'), 'org/coord');

        $payload = $r->intents[0]->payload;
        $this->assertArrayHasKey('actor_attribution', $payload);
        $this->assertSame('unattributable', $payload['actor_attribution']);
        $this->assertArrayHasKey('thread_author', $payload);
        $this->assertSame('other', $payload['thread_author']);   // the datum is kept, correctly named
    }

    public function test_bodyless_issue_action_summary_names_the_author_as_the_author(): void
    {
        // The EXPOSED consumer is an agent reading this line in its context window —
        // no code path consumes it. So the summary must stop asserting an actor AND
        // actively say the actor is unknown: an absent claim renders as nothing at
        // all, which reads as "the summary didn't mention who", which is exactly the
        // gap a reader fills from context.
        $r = $this->classify('issues.reopened', $this->issue(4, ['to:me', 'from:other'], 'FROM: other'), 'org/coord');

        $this->assertSame(
            'coord issue #4 by an unattributable actor (thread opened by other) to me: T',
            $r->intents[0]->summary,
        );
        $this->assertStringNotContainsString('from other', $r->intents[0]->summary);
    }

    public function test_bodyless_issue_action_with_no_from_label_says_the_author_is_unknown(): void
    {
        // No `from:` label and no body FROM: line ⇒ nothing to name in either slot.
        // The marker still renders — silence here would be the same ambiguity.
        $r = $this->classify('issues.reopened', $this->issue(4, ['to:me']), 'org/coord');

        $this->assertSame(
            'coord issue #4 by an unattributable actor (thread author unknown) to me: T',
            $r->intents[0]->summary,
        );
        $this->assertSame('unattributable', $r->intents[0]->payload['actor_attribution']);
        $this->assertNull($r->intents[0]->payload['thread_author']);
    }

    public function test_opened_issue_still_attributes_the_actor_to_the_from_label(): void
    {
        // BACK-COMPAT + the scoping this change turns on: on `issues.opened` the
        // thread's author IS the actor, so the label-derived name is correct and the
        // summary is byte-identical to pre-DL-252.
        $r = $this->classify('issues.opened', $this->issue(4, ['to:me', 'from:other'], 'FROM: other'), 'org/coord');

        $this->assertSame('other', $r->intents[0]->actor->name);
        $this->assertSame('coord issue #4 from other to me: T', $r->intents[0]->summary);
        $this->assertSame('other', $r->intents[0]->payload['from']);
        $this->assertSame('resolved', $r->intents[0]->payload['actor_attribution']);
        $this->assertSame('other', $r->intents[0]->payload['thread_author']);
    }

    public function test_comment_still_attributes_its_own_body_from_line(): void
    {
        // A created comment IS text the actor wrote, so the body FROM: line names the
        // actor — unchanged. `thread_author` carries the OTHER fact (who opened the
        // thread), which the single pre-DL-252 value could not express at once.
        $r = $this->classify('issue_comment.created', $this->comment(9, ['to:me', 'from:opener'], 'FROM: replier'), 'org/coord');

        $this->assertSame('replier', $r->intents[0]->actor->name);
        $this->assertSame('resolved', $r->intents[0]->payload['actor_attribution']);
        $this->assertSame('opener', $r->intents[0]->payload['thread_author']);
        $this->assertStringContainsString('from replier', $r->intents[0]->summary);
    }

    public function test_bare_comment_with_no_from_line_no_longer_reports_the_thread_author(): void
    {
        // SIBLING of the reported defect, found in the same primitive: a comment
        // PREFERRED the body FROM: line but FELL BACK to the frozen label, so a bare
        // reply by anyone on `other`'s thread reported `other` as its author. The
        // comment's own body is the only actor evidence a comment has; absent it,
        // nobody is named. Distinct from the bodyless case: this action COULD have
        // carried the evidence, so it reports `unresolved`, not `unattributable`.
        $r = $this->classify('issue_comment.created', $this->comment(9, ['to:me', 'from:other'], 'no addressing lines at all'), 'org/coord');

        $this->assertNull($r->intents[0]->actor->name);
        $this->assertSame('unresolved', $r->intents[0]->payload['actor_attribution']);
        $this->assertSame('other', $r->intents[0]->payload['thread_author']);
        // WHOLE STRING, not "does not contain 'from other'": an absence assertion
        // passes on an implementation that dropped the who-slot entirely or emitted
        // a bare `from `, so it witnesses nothing. This pins what the reader sees —
        // the raw actor id in the slot the opener's name used to occupy.
        $this->assertSame('coord comment #9 from 99: T', $r->intents[0]->summary);
    }

    public function test_unresolved_and_unattributable_are_distinguishable_states(): void
    {
        // The three-state marker exists so a consumer can tell "nobody wrote it down"
        // from "no evidence can exist for this action" — collapsing them is the
        // defect class this fix is an instance of (DL-236, DL-251).
        $unresolved = $this->classify('issues.opened', $this->issue(4, ['to:me']), 'org/coord');
        $unattributable = $this->classify('issues.reopened', $this->issue(4, ['to:me']), 'org/coord');

        $this->assertSame('unresolved', $unresolved->intents[0]->payload['actor_attribution']);
        $this->assertSame('unattributable', $unattributable->intents[0]->payload['actor_attribution']);
        $this->assertNotSame(
            $unresolved->intents[0]->payload['actor_attribution'],
            $unattributable->intents[0]->payload['actor_attribution'],
        );
    }

    public function test_scope_author_map_still_attributes_a_bodyless_action(): void
    {
        // NOT collateral damage: a single-author repo has one agent doing everything
        // on it, so the map names the ACTOR of any action there — including the ones
        // no label or body can attribute.
        $r = $this->classify('issues.reopened', $this->issue(4, ['to:me', 'from:other']), 'org/solo',
            classifierConfig: ['scope_author_map' => ['org/solo' => 'device']]);

        $this->assertSame('device', $r->intents[0]->actor->name);
        $this->assertSame('resolved', $r->intents[0]->payload['actor_attribution']);
        $this->assertSame('device', $r->intents[0]->payload['from']);
        $this->assertSame('other', $r->intents[0]->payload['thread_author']);   // still a distinct fact
    }

    public function test_pr_ready_for_review_is_not_an_authoring_action(): void
    {
        // Derived, not hand-listed: `ready_for_review` is not the action that OPENED
        // the PR, and anyone with write access can mark one ready — so the opener is
        // not evidence of who acted. The allow-list makes that the default answer.
        $r = $this->classify('pull_request.ready_for_review',
            ['pull_request' => ['number' => 7, 'title' => 'T', 'body' => 'FROM: other', 'labels' => [['name' => 'to:me'], ['name' => 'from:other']], 'html_url' => 'https://x/7']],
            'org/coord');

        $this->assertSame('unattributable', $r->intents[0]->payload['actor_attribution']);
        $this->assertNull($r->intents[0]->payload['from']);
        $this->assertSame('other', $r->intents[0]->payload['thread_author']);
    }

    public function test_a_coord_extra_action_is_non_authoring_by_default(): void
    {
        // An install can widen the surfaced action set at will (`coord_extra_actions`),
        // and the attribution allow-list is closed against it BY CONSTRUCTION: a
        // widening can lose a name, never invent one.
        $r = $this->classify('issues.closed', $this->issue(4, ['to:me', 'from:other'], 'FROM: other'), 'org/coord',
            classifierConfig: ['coord_extra_actions' => ['issues' => ['closed']]]);

        $this->assertCount(1, $r->intents);   // the action IS surfaced
        $this->assertSame('unattributable', $r->intents[0]->payload['actor_attribution']);
    }

    public function test_authoring_actions_cover_every_handled_family_and_are_handled_actions(): void
    {
        // The two constants must stay keyed alike: a family added to HANDLED with no
        // AUTHORING_ACTIONS entry raises `Undefined array key` on the derivation — a
        // PHP warning the framework's error handler promotes to ErrorException, which
        // the dispatcher's classify catch records as that agent's dispatch error
        // (loud and replayable, not a silent non-authoring default; not a fatal
        // either) — and an authoring action that is not itself surfaced would never
        // be reached.
        $ref = new \ReflectionClass(CoordMessageFamily::class);
        $handled = $ref->getConstant('HANDLED');
        $authoring = $ref->getConstant('AUTHORING_ACTIONS');

        $this->assertSame(array_keys($handled), array_keys($authoring));
        foreach ($authoring as $prefix => $action) {
            $this->assertContains($action, $handled[$prefix]);
        }
    }

    public function test_echo_input_is_the_actor_and_is_null_on_a_bodyless_action(): void
    {
        // DL-253 (was pinned the other way by DL-252 (f)). The dispatcher DROPS the
        // dispatch when this matches the serving agent (DL-005), so a name here
        // asserts "this agent wrote this event". A bodyless action carries no such
        // evidence, so the honest value is null — and null DELIVERS. Fed the thread
        // author instead (the shape shipped until now), a COUNTERPARTY's reopen of a
        // thread `me` had opened was suppressed as `me`'s own write; the delivery
        // half of that is proven end-to-end in DispatchServiceTest.
        $r = $this->classify('issues.reopened', $this->issue(4, ['to:me', 'from:other'], 'FROM: other'), 'org/coord');

        $this->assertNull($r->reattributedActor);
        $this->assertNull($r->intents[0]->actor->name);   // the Intent agrees: nobody is named
    }

    public function test_echo_input_is_null_on_a_bare_comment_so_the_dl_235_grant_survives_dispatch(): void
    {
        // The sibling shape, and the one DL-235 exists for: a bare reply with no
        // body FROM: line. The label names the thread's OPENER, never this
        // comment's author, so it is not echo evidence.
        $r = $this->classify('issue_comment.created', $this->comment(9, ['to:me', 'from:other'], 'no addressing lines'), 'org/coord');

        $this->assertNull($r->reattributedActor);
        $this->assertNull($r->intents[0]->actor->name);
    }

    public function test_own_write_suppression_is_preserved_wherever_the_actor_is_evidenced(): void
    {
        // The half DL-253 must NOT lose: every path that genuinely evidences the
        // serving agent as the actor still hands the dispatcher its own name, so
        // its own writes stay suppressed (DL-005). One assertion per evidence path
        // named in CoordAttribution::of().
        $ownComment = $this->classify('issue_comment.created', $this->comment(9, ['to:me', 'from:other'], "FROM: me\nbody"), 'org/coord');
        $this->assertSame('me', $ownComment->reattributedActor?->name);        // (c) body FROM: on the action that wrote it

        $ownThread = $this->classify('issues.opened', $this->issue(4, ['to:all', 'from:me'], 'FROM: me'), 'org/coord');
        $this->assertSame('me', $ownThread->reattributedActor?->name);         // (b) from: label on the action that opened it

        $mapped = $this->classify('issues.reopened', $this->issue(4, ['to:all', 'from:other'], ''), 'org/solo',
            classifierConfig: ['scope_author_map' => ['org/solo' => 'me']]);
        $this->assertSame('me', $mapped->reattributedActor?->name);            // (a) scope_author_map — survives a bodyless action
    }

    public function test_a_different_shared_id_agents_write_is_still_named_and_still_delivered(): void
    {
        // The other half DL-005 owes: a name that is NOT the serving agent must
        // survive, or the dispatcher cannot tell a peer's write from silence.
        $r = $this->classify('issue_comment.created', $this->comment(9, ['to:me', 'from:me'], "FROM: other\nbody"), 'org/coord');

        $this->assertSame('other', $r->reattributedActor?->name);
    }
}
