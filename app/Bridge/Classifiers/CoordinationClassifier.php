<?php

namespace App\Bridge\Classifiers;

use App\Bridge\CiAwait\CiHeadRunTracker;
use App\Bridge\Contracts\DeclaresConsumedEvents;
use App\Bridge\Contracts\DrivesCoordCards;
use App\Bridge\Dispatch\Actor;
use App\Bridge\Dispatch\ClassifyContext;
use App\Bridge\Dispatch\ClassifyResult;
use App\Bridge\Dispatch\Intent;
use App\Bridge\Dispatch\OnceKey;
use App\Bridge\Dispatch\OnceLedger;
use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Handlers\CiHeadAggregateHandler;
use App\Bridge\Handlers\KanbanCoordCardHandler;
use App\Bridge\Support\AdvisoryNotice;
use App\Bridge\Support\ClassifierConfig;
use App\Bridge\Support\GithubAccountList;
use App\Bridge\Support\RecipientAddressing;
use App\Bridge\Support\SubscriptionRegistry;
use App\Bridge\Support\TitleChangeEvidence;
use App\Bridge\Writeback\CoordLaneStages;
use App\Bridge\Writeback\PrCorrelationComment;
use App\Bridge\Writeback\ProtocolInvalidLabeler;
use App\Bridge\Writeback\WritebackConfig;
use App\Bridge\Writeback\WritebackMapping;

/**
 * Coordination + impl/CI classifier for the Claude Code Coordination Framework —
 * the config-driven, config-gated superset (roundtable #8): one reference
 * classifier that both a project's coordination repo AND a cross-project channel
 * AND (opt-in) an impl code repo route through, parameterized by
 * `classifier.config` ({@see ClassifierConfig}) so no install forks the bridge.
 *
 * NON-FINAL by design: a project ships a THIN subclass carrying only its
 * specifics (repo→agent maps go in config; a custom handler like sola's
 * `registry_append` is the only reason to subclass). The mechanics live here.
 *
 * Extends {@see InboxOnlyClassifier}: `parent::classify()` provides the base
 * inbox-staging for kanban `task.*` events (a GitHub event yields an empty base —
 * InboxOnly handles no GitHub event type), and the config-gated families below
 * layer reactions on top. This is the roundtable-#8 unification: ONE reference
 * classifier for a coord repo, a cross-project channel, an impl code repo, AND a
 * kanban triage board, selected by which families a project enables.
 *
 * Event families (config-gated via `classifier.config.families`; DEFAULT
 * `['coord-message']` so an install that doesn't opt in behaves EXACTLY as the
 * pre-#8 reference — back-compat):
 *   - `coord-message` — github issues/issue_comment/pull_request coordination
 *     messages, addressed per DL-022, shared-identity re-attributed. Optional
 *     `drop_title_all_of` drops a subject whose title contains every substring of
 *     any configured group (bookkeeping-title noise, e.g. a back-merge anchor).
 *     On a repo listed in `bridge.protocol_invalid_label.repos` (DL-408, empty by
 *     default), a created comment it cannot attribute also emits ONE
 *     `github_protocol_invalid_label` target, whether or not the serving agent is
 *     addressed — {@see protocolInvalidLabelTargets()}.
 *   - `impl-ci-wake`  — a landing on the release branch (release-landed: the merged
 *     `pull_request.closed` into it, or the `push` to it — whichever is classified first
 *     for the agent; the other is dropped, card#12576) + workflow_run
 *     wake-worthy CI (failure-class conclusions, provenance-success). DEFAULT
 *     surgical: hand-emits a channel_push ONLY for wake-worthy events, else
 *     gate-dropped. Config: `impl_repos` gates to a repo subset (empty ⇒ all
 *     subscribed); `impl_non_wake_disposition: inbox_stage` keeps a broad CI/push
 *     inbox (no channel_push) instead of gate-dropping non-wake events — on a
 *     `route_intents:true` channel a push is staged only to an
 *     `impl_push_wake_branches` branch (default `[dev, main]`, `[]` = every branch);
 *     `impl_wake_deny_actors` (logins and/or numeric ids) makes an automation account's
 *     CI/push a NON-WAKE — it flows through `impl_non_wake_disposition` rather than being
 *     dropped before the gate, so `inbox_stage` still records it. Keys on WHO, never on
 *     the conclusion: a bot run is non-actionable for an impl seat green or red.
 *     Under `inbox_stage`, `impl_ci_delivery: aggregate` (the default, card#11667) attaches
 *     a `ci_head_aggregate` target to every completed run and stages no per-run `impl_ci`
 *     for one in AGGREGATED_CONCLUSIONS (or a `cancelled` run a newer run supersedes) — the head's one `ci_settled` carries it instead.
 *     A completed `pull_request` run on a head every PR of which a newer push has moved off is a
 *     non-wake ({@see CiHeadRunTracker::headReplacedBy()}); a push, scheduled or dispatched run never is.
 *
 * WAKE-EMIT INVARIANT (DL-191): every family hand-emits its `channel_push` through
 * {@see wakePush()}, which suppresses the push on a `route_intents:true` channel —
 * there the dispatcher routes every staged intent (DL-006), so a hand-emit would
 * double-wake. So: hand-emit ⟺ `route_intents:false`; when the channel routes, the
 * routed push (byte-identical payload) is the single wake.
 *
 *   - `coord_extra_actions` (coord-message) extends the fail-safe action allow-list
 *     per prefix; `wake_membership` (default
 *     `[to_me, to_all, comment_to, bare_reply_to_own_thread]`) selects which label
 *     classes grant coord-message live-wake. `comment_to` (a body-`TO:<self>`
 *     grant for cross-thread pull-ins, DL-192) is default-ON since DL-213 — the
 *     post-a-reply-and-wait flow is otherwise dark out of the box; it is additive-only
 *     and echo-safe (keys on the comment's directed `TO:` line, not authorship).
 *     `from_me` (wake on ALL activity on threads you opened) stays opt-in — it is the
 *     over-wake/self-wake knob. `bare_reply_to_own_thread` (DL-235) is default-ON and is
 *     the NARROW form `from_me` is not: it grants only on a BARE reply (no `TO:` line) to
 *     a thread the agent opened, and only when the body's `FROM:` line is someone else —
 *     that third clause is the echo guard that makes an authorship-keyed grant safe under
 *     a shared account, which is exactly what DL-213 rejected `from_me` for.
 *     `coord_non_addressed_disposition: inbox_stage` (DL-215,
 *     the coord-message sibling of `impl_non_wake_disposition`) softens the recipient
 *     gate: a NON-addressed coordination event, which DEFAULT-DROPS (`drop`), instead
 *     stages a normal coord Intent with NO channel_push — a durable inbox backstop for
 *     a PM whose completeness net is the bridge inbox rather than a SessionStart sweep.
 *   - `kanban-triage` — kanban `task.created` for a HUMAN-filed, UNTRIAGED card
 *     (DL-168): pairs the inbox `new_card` Intent with a channel_push to the
 *     triage owner. Folded in from the retired standalone KanbanTriageClassifier
 *     (now a thin back-compat shim that just enables this family).
 *   - `coord-card-create` — github `issues.opened/reopened` on the coord repo
 *     whose title carries a recognized `[PREFIX]` (DL-198): emits ONE
 *     `kanban_coord_card` writeback target (no intent, no wake) so a tracking card
 *     is created in real time. Runs board-level (independent of the coord-message
 *     recipient gate); own gate is prefix-recognized AND the repo's
 *     `writeback.json` mapping has `create_coord_cards`. Opt-in (not a default).
 *     Since DL-341 the SAME family also acts on `issues.edited` that CHANGED THE
 *     TITLE, emitting the same target with `disposition: renamed` so the handler
 *     can restamp a card name the bridge still owns — one family because the two
 *     arms share the gate, the mapping and the `id:<sid>` correlation key, and
 *     because a rename is not a lifecycle transition the move family carries.
 *   - `coord-card-move` — github `issues.closed/reopened` on the coord repo whose
 *     title carries a recognized `[PREFIX]` (DL-200): emits ONE
 *     `kanban_coord_card_move` writeback target (no intent, no wake) so a tracking
 *     card concludes into the terminal / revives in real time. The create leg's
 *     sibling and its exact `id:<sid>` correlation key; SEPARATELY opt-in (gate is
 *     `move_coord_cards`, NOT `create_coord_cards`). On `issues.reopened` BOTH
 *     families fire — create-if-absent vs revive-if-present resolve by each
 *     handler's tag lookup, so exactly one acts.
 *   - `coord-card-relane` — github `issues.labeled` on the coord repo, filtered to
 *     the delivery's own top-level label naming a lane the model knows —
 *     {@see CoordLaneStages::isLaneLabel} (card#6393): emits ONE
 *     `kanban_coord_card_move` target with `disposition: relane`, so a `[TASK]`
 *     labelled AFTER it was carded is moved to the lane the label declares instead
 *     of having that label converged back by the consumer's lane→label writeback.
 *     Opt-in (not a default) and additionally gated on `move_coord_cards` AND a
 *     configured `coord_card_lane_stage_ids` (with no lane model there is no lane
 *     to write).
 *
 * Outside the families, on every agent: a dependency-advisory notice issue wakes the agent with an
 * `impl_advisory` intent unless `advisory_wake: false` ({@see self::advisoryNotice()}, DL-506), and a
 * kanban card comment wakes its assignee ({@see self::cardCommentWake()}).
 *
 * SCOPE-AGNOSTIC: never branches on `$ctx->scopeId` for routing — it keys on the
 * addressing labels + `$agent->agentName` — so the same instance serves a coord
 * repo and the cross-project channel unchanged.
 *
 * Shared-identity (DL-002): every agent posts under ONE github account, so
 * `Actor.name` is null and attribution must come from the event's own content.
 * {@see attribute()} resolves TWO facts and keeps them apart (DL-252): WHO ACTED
 * (the Intent's `actor`, from the `scope_author_map` — a single-author repo — else
 * the `from:<agent>` label or the body `FROM:` line, and each of those two only on
 * the action that CREATED it, {@see AUTHORING_ACTIONS}) and WHOSE SUBJECT it is
 * (the frozen thread author, carried as `payload.thread_author`). On an action that
 * creates nothing — `reopened`, `closed`, `ready_for_review`, … — the actor is
 * UNRECOVERABLE and the Intent says so explicitly (`payload.actor_attribution`),
 * rather than naming the thread's opener. `ClassifyResult::reattributedActor`
 * carries THAT SAME actor fact (DL-253): the dispatcher DROPS on it (DL-005), and
 * a drop keyed on the thread's author suppressed a counterparty's bodyless action
 * on a thread the serving agent had opened.
 *
 * Stateless: `$agent`/config are read as call-locals (one cached instance serves
 * every agent in the per-agent dispatch loop — never stash on the instance).
 */
class CoordinationClassifier extends InboxOnlyClassifier implements DeclaresConsumedEvents, DrivesCoordCards
{
    /** event_type prefix → the body-actions that represent a NEW coordination message worth waking on. */
    private const HANDLED = [
        'issues.' => ['opened', 'reopened'],
        'issue_comment.' => ['created'],
        'pull_request.' => ['opened', 'reopened', 'ready_for_review'],
    ];

    /**
     * The ONE action per event family on which the event's ACTOR is also the
     * AUTHOR of the text {@see subject} reads — the action that creates that text
     * (and, for an issue/PR, the action the `from:`/`to:` labels freeze at).
     *
     * Every other action leaves author and actor free to differ (anyone with write
     * access reopens, closes, labels, or marks ready-for-review a subject someone
     * else opened), and under a shared upstream identity (DL-002) the webhook
     * `sender` is the same account for every agent — so on those actions NOTHING in
     * the payload identifies who acted. Keyed on the same three prefixes as
     * {@see HANDLED} (pinned by a test, since the two constants must cover the same
     * families) and an ALLOW-LIST, not a deny-list: an action nobody enumerated here
     * — a new GitHub action, or one an install adds via `coord_extra_actions` — is
     * treated as non-authoring, so a widening can only lose a name, never invent
     * one. DL-252.
     */
    private const AUTHORING_ACTIONS = [
        'issues.' => 'opened',
        'issue_comment.' => 'created',
        'pull_request.' => 'opened',
    ];

    /**
     * The GitHub event types the `impl-ci-wake` family consumes (§3): a `push` and a
     * merged `pull_request.closed` (release-landed) and a `workflow_run.<action>` (CI).
     * This is the SINGLE source of truth {@see consumedEventTypes} unions for that
     * family — it mirrors the three dispatch guards in {@see implCiWakeFamily}
     * (`$eventType === 'push'` / `=== self::RELEASE_PR_EVENT` /
     * `str_starts_with($eventType, 'workflow_run.')`); keep them in sync. `push` and
     * `workflow_run` stay bare, `pull_request` is qualified to the one action read.
     * (coord-message derives its types from {@see HANDLED} instead, so it can't
     * drift at all.)
     */
    private const IMPL_CI_WAKE_EVENT_TYPES = ['push', self::RELEASE_PR_EVENT, 'workflow_run'];

    /**
     * The pull_request delivery that reports a merge (card#12576). Its size is bounded by one
     * PR's body, where a push to the release branch carries every pushed commit's full message
     * (up to 2048 of them) and can exceed the receiver's body cap — a 413 GitHub never retries.
     */
    private const RELEASE_PR_EVENT = 'pull_request.closed';

    /**
     * The issue actions each coord-card family acts on — single source for BOTH
     * the family dispatch guards and the qualified {@see consumedEventTypes}
     * declaration (card #4354), so neither can drift from the other.
     */
    private const COORD_CARD_CREATE_ACTIONS = ['opened', 'reopened'];

    private const COORD_CARD_MOVE_ACTIONS = ['closed', 'reopened'];

    /**
     * The issue action the coord-card RETITLE arm acts on (DL-341) — the sibling of
     * DL-328's `pull_request.edited`. It belongs to the `coord-card-create` family
     * rather than to a family of its own because it shares that family's gate
     * (`create_coord_cards`), its handler and its `id:<sid>` correlation key; it is a
     * SEPARATE constant from {@see COORD_CARD_CREATE_ACTIONS} because the two arms are
     * mutually exclusive by construction — `edited` never creates and
     * `opened`/`reopened` never carry `changes` — and folding `edited` into the create
     * list would widen the CREATE guard onto an action that must never mint a card.
     */
    private const COORD_CARD_RETITLE_ACTIONS = ['edited'];

    /**
     * The issue action the `coord-card-relane` family acts on (card#6393). ONLY
     * `labeled`: `unlabeled` is deliberately absent — removing a `stage:*` label states
     * no lane, and re-deriving on it would move the card to the `later` DEFAULT_LANE,
     * inventing a sequencing decision nobody made.
     */
    private const COORD_CARD_RELANE_ACTIONS = ['labeled'];

    /** Families run when `classifier.config.families` is unset — the pre-#8 behavior. */
    private const DEFAULT_FAMILIES = ['coord-message'];

    /**
     * workflow_run conclusions treated as BENIGN (no wake) by default; override via
     * `classifier.config.benign_conclusions`. The gate is fail-LOUD: a completed run
     * wakes UNLESS its conclusion is in this set — so a NEW GitHub conclusion type
     * never silently escapes CI oversight (a missed failure is worse than a spurious
     * wake). `success` is benign here for the CI-failure signal, but still wakes as a
     * provenance cue when its workflow NAME matches `provenance_patterns`.
     */
    private const DEFAULT_BENIGN_CONCLUSIONS = ['success', 'cancelled', 'skipped', 'neutral'];

    /**
     * The completed-run conclusions whose per-run `impl_ci` is NOT staged under
     * `impl_ci_delivery: aggregate` (card#11667, sola-pm on rt#614): the head's one `ci_settled`
     * carries them. A `cancelled` run is aggregated away ONLY while a newer run of its workflow on
     * the head supersedes it ({@see concludedAggregated()}); an unsuperseded one keeps its own
     * `impl_ci`, because the report that it happened must not rest on the best-effort aggregate
     * alone. A fixed set, not
     * {@see DEFAULT_BENIGN_CONCLUSIONS}' configurable one: `benign_conclusions` decides what WAKES,
     * and widening it must not start hiding runs from the inbox. Any conclusion outside it — a
     * failure the deny-list or `ci_failure_workflow_patterns` made a non-wake, or one GitHub adds
     * later — keeps its per-run `impl_ci`.
     */
    private const AGGREGATED_CONCLUSIONS = ['success', 'skipped', 'neutral'];

    /**
     * Branches whose non-wake push is still staged — and so routed — on a
     * `route_intents:true` channel; override via `classifier.config.impl_push_wake_branches`,
     * an explicit `[]` turns the filter off. Seats share one GitHub account, so every
     * PR-branch push echoes back to every seat on the repo; the PR's author learns of it
     * through that push's CI run instead.
     */
    private const DEFAULT_IMPL_PUSH_WAKE_BRANCHES = ['dev', 'main'];

    /** The dropped reason for a push {@see pushRoutesToChannel()} withheld. */
    public const IMPL_PUSH_NOT_A_WAKE_BRANCH = 'impl push: branch is not in impl_push_wake_branches (route_intents channel)';

    /** The dropped reason for a run on a head every PR of which a newer push has moved off ({@see CiHeadRunTracker::headReplacedBy()}). */
    public const IMPL_CI_HEAD_REPLACED = 'impl ci: the run is on a head every pull request of which a newer push has moved off — not a wake';

    /** The dropped reason for a release landing the other delivery of the same merge already carried ({@see OnceLedger}). */
    public const IMPL_RELEASE_LANDED_ALREADY_CARRIED = 'impl release_landed: this landing was already carried to this agent by the other delivery of the same merge (push / pull_request.closed)';

    public function classify(ClassifyContext $ctx): ClassifyResult
    {
        // InboxOnly base: kanban `task.*` events stage to the agent inbox; a GitHub
        // event yields an empty base (InboxOnly handles no GitHub event type). The
        // config-gated families below layer reactions onto this base.
        $base = parent::classify($ctx);

        $cfg = $ctx->agent->classifierConfig;
        $families = $cfg->enabledFamilies !== [] ? $cfg->enabledFamilies : $this->defaultFamilies();

        // Run each enabled family; merge results onto the inbox base. SEVERAL families
        // can contribute to ONE event: `issues.reopened` reaches both coord-card-create
        // (create-if-absent) and coord-card-move (revive-if-present), which resolve
        // against each other on the `id:<sid>` tag at handler time, not here. The merge
        // is additive and order-independent, so no family can suppress another's targets
        // — a family that must not act has to self-guard. Each github family self-guards
        // its provider (the class serves both github and kanban events).
        $intents = $base->intents;
        $targets = [...$base->targets, ...$this->cardCommentWake($base, $ctx)];
        $reattributed = $base->reattributedActor;
        $dropReason = $base->dropReason;
        $once = $base->once;

        // An advisory notice wakes whatever families are enabled, and it is that issue's only
        // agent surface: coord-message would otherwise stage a second intent for it under
        // `inbox_stage` or a `to:` label, and its `scope_author_map` attribution would name the
        // serving agent as the author of a bot's issue and have the dispatcher drop it as an echo.
        $advisory = $this->advisoryNotice($ctx);
        if ($advisory !== null) {
            $intents = [...$intents, ...$advisory->intents];
            $targets = [...$targets, ...$advisory->targets];
            $once ??= $advisory->once;
        }

        foreach ($families as $family) {
            if ($advisory !== null && $family === 'coord-message') {
                continue;
            }
            $result = match ($family) {
                'coord-message' => $this->coordMessageFamily($ctx, $cfg),
                'impl-ci-wake' => $this->implCiWakeFamily($ctx, $cfg),
                'kanban-triage' => $this->kanbanTriageFamily($ctx, $base),
                'coord-card-create' => $this->coordCardCreateFamily($ctx),
                'coord-card-move' => $this->coordCardMoveFamily($ctx),
                'coord-card-relane' => $this->coordCardRelaneFamily($ctx),
                default => null,   // unknown family: ignore (forward-compat; bridge:check can warn)
            };
            if ($result === null) {
                continue;
            }
            $intents = [...$intents, ...$result->intents];
            $targets = [...$targets, ...$result->targets];
            $reattributed ??= $result->reattributedActor;
            $dropReason ??= $result->dropReason;
            $once ??= $result->once;
        }

        return new ClassifyResult(intents: $intents, targets: $targets, reattributedActor: $reattributed, dropReason: $dropReason, once: $once);
    }

    /**
     * A `card_comment` is ADDRESSED: the base staged it only for the agent the card is
     * assigned to (card#11581 / DL-467), so it wakes that agent whatever families are
     * enabled — the kanban sibling of a coordination message addressed to this seat.
     * Through {@see wakePush()}, so a `route_intents:true` channel gets one push, not two.
     *
     * @return list<ReactionTarget>
     */
    private function cardCommentWake(ClassifyResult $base, ClassifyContext $ctx): array
    {
        $targets = [];
        foreach ($base->intents as $intent) {
            if ($intent->kind === self::CARD_COMMENT_KIND) {
                $targets = [...$targets, ...$this->wakePush($intent, $ctx)];
            }
        }

        return $targets;
    }

    /**
     * The `impl_advisory` wake for a dependency-advisory notice issue ({@see AdvisoryNotice},
     * DL-506), or null when this event is not one for this agent. The issue's opening can arrive
     * as both `issues.opened` and `issues.labeled` — GitHub sends a `labeled` for each label an
     * issue is created with — so those two share a once key and wake the agent once. A reopen
     * carries none: a notice the producer closed and reopened is news again.
     */
    private function advisoryNotice(ClassifyContext $ctx): ?ClassifyResult
    {
        $notice = AdvisoryNotice::of($ctx->agent, $ctx->provider, $ctx->scopeId, $ctx->eventType, $ctx->payload);
        if ($notice === null) {
            return null;
        }

        $intent = new Intent(
            kind: AdvisoryNotice::KIND,
            subjectId: $notice->subjectId,
            provider: $ctx->provider,
            actor: $ctx->actor,
            summary: sprintf('dependency advisory %s on %s #%d: %s', $notice->action, $ctx->scopeId, $notice->number, $this->oneLine($notice->title)),
            payload: [
                'repo' => $ctx->scopeId,
                'event' => $ctx->eventType,
                'action' => $notice->action,
                'number' => $notice->number,
                'url' => $notice->url,
                'title' => $notice->title,
                'label' => $ctx->agent->classifierConfig->advisoryLabel,
            ],
        );

        $once = $notice->action === 'reopened' ? null : new OnceKey(
            key: AdvisoryNotice::KIND.':'.strtolower($notice->subjectId),
            holder: $notice->action,
            subjectId: $notice->subjectId,
            lostReason: AdvisoryNotice::ALREADY_CARRIED,
        );

        return new ClassifyResult(intents: [$intent], targets: $this->wakePush($intent, $ctx), once: $once);
    }

    /**
     * The families run when `classifier.config.families` is unset. The base default
     * is the pre-#8 coord-message-only behavior; a subclass overrides this to pin a
     * different default (e.g. the {@see KanbanTriageClassifier} shim → kanban-triage).
     *
     * @return list<string>
     */
    protected function defaultFamilies(): array
    {
        return self::DEFAULT_FAMILIES;
    }

    /**
     * The union of top-level GitHub event types over the ENABLED families
     * (card#4183 / DL-196) — the same `$cfg->enabledFamilies` gate `classify()`
     * applies, falling back to {@see defaultFamilies()}. Derived from the SAME
     * source of truth the classify pipeline uses so the two can't drift:
     * coord-message from {@see HANDLED}, impl-ci-wake from
     * {@see IMPL_CI_WAKE_EVENT_TYPES}, coord-card-create → `issues` (DL-198),
     * coord-card-move → `issues` (DL-200), coord-card-relane → `issues` (card#6393),
     * plus the family-independent advisory notice's `issues.*` actions while it is on (DL-506).
     * kanban-triage (and any unknown family) is a kanban-provider family that
     * consumes NO GitHub event type → contributes nothing. Pure `$cfg` → map, no
     * class-loading (the HARD CONTRACT on {@see DeclaresConsumedEvents}).
     *
     * @return list<string>
     */
    public function consumedEventTypes(ClassifierConfig $cfg): array
    {
        $families = $cfg->enabledFamilies !== [] ? $cfg->enabledFamilies : $this->defaultFamilies();

        $events = AdvisoryNotice::eventTypes($cfg);
        foreach ($families as $family) {
            $events = [...$events, ...match ($family) {
                'coord-message' => self::coordMessageEventTypes($cfg),
                // impl-ci-wake stays BARE: it consumes EVERY workflow_run.<action>
                // (non-terminal runs are considered-and-dropped by design), so a
                // qualified set would inventory requested/in_progress — one arrival
                // per CI run, all deliberate no-ops (card #4354 design review F3).
                'impl-ci-wake' => self::IMPL_CI_WAKE_EVENT_TYPES,
                // DL-198 + DL-341: one family, two action sets — the create arm's and the
                // retitle arm's — declared as their union, from the same two constants
                // the family's own dispatch guard reads.
                'coord-card-create' => [...self::qualify('issues.', self::COORD_CARD_CREATE_ACTIONS), ...self::qualify('issues.', self::COORD_CARD_RETITLE_ACTIONS)],
                'coord-card-move' => self::qualify('issues.', self::COORD_CARD_MOVE_ACTIONS),       // DL-200
                'coord-card-relane' => self::qualify('issues.', self::COORD_CARD_RELANE_ACTIONS), // card#6393
                default => [],   // kanban-triage (kanban provider) + unknown families: no github event type
            }];
        }

        return array_values(array_unique($events));
    }

    /**
     * The QUALIFIED GitHub event types the `coord-message` family consumes
     * (`issues.opened`-style, card #4354), derived from {@see HANDLED} UNIONED
     * with the install's `coord_extra_actions` allow-list extension (DL-190) —
     * both are the exact inputs of {@see subject}'s action gate, so the
     * declaration cannot drift from the dispatch surface, including on installs
     * that customized. Pure `$cfg` read (already-parsed YAML) — the
     * DeclaresConsumedEvents hard contract holds.
     *
     * @return list<string>
     */
    private static function coordMessageEventTypes(ClassifierConfig $cfg): array
    {
        $extra = $cfg->stringListMap('coord_extra_actions');
        $out = [];
        foreach (self::HANDLED as $prefix => $actions) {
            $merged = array_values(array_unique(array_merge($actions, $extra[rtrim($prefix, '.')] ?? [])));
            $out = [...$out, ...self::qualify($prefix, $merged)];
        }

        return $out;
    }

    /**
     * Qualify a `type.` prefix with each action: (`issues.`, [opened]) → [`issues.opened`].
     *
     * @param  list<string>  $actions
     * @return list<string>
     */
    private static function qualify(string $prefix, array $actions): array
    {
        return array_map(static fn (string $a): string => $prefix.$a, $actions);
    }

    // The wake-emit point ({@see InboxOnlyClassifier::wakePush()}) is inherited from
    // the base so its DL-191 route_intents guard lives in exactly one place (card #4494).

    // =====================================================================
    // Family: coord-message (the pre-#8 CoordinationClassifier behavior + §1)
    // =====================================================================

    private function coordMessageFamily(ClassifyContext $ctx, ClassifierConfig $cfg): ?ClassifyResult
    {
        if ($ctx->provider !== 'github') {
            return null; // coordination addressing convention is GitHub-only
        }

        $eventType = $ctx->eventType;
        $payload = $ctx->payload;
        $actor = $ctx->actor;
        $agent = $ctx->agent;

        $subject = $this->subject($eventType, $payload, $cfg);
        if ($subject === null) {
            return null; // unhandled / contentless coordination event
        }

        // Noise drop (config-gated): a subject whose title contains EVERY substring
        // of any `drop_title_all_of` group is bookkeeping churn (e.g. a back-merge
        // paper-trail anchor) — drop it for everyone before the recipient gate. Empty
        // config ⇒ no-op.
        if ($this->titleMatchesDropGroup($subject['title'], $cfg)) {
            return null;
        }

        $labels = $this->labels($eventType, $payload);
        $me = $agent->agentName;

        // §1 shared-identity attribution — TWO facts, kept apart (DL-252): who
        // ACTED (null ⇒ this event carries no evidence of it) and whose SUBJECT
        // this is. The dispatcher's echo check reads the FIRST (DL-253) — a drop
        // claims this agent wrote the event, which only `actor` can evidence.
        //
        // Computed BEFORE the recipient gate (DL-408) because it is a fact about the
        // EVENT, not about this agent: it reads nothing the gate decides, and the
        // `protocol:invalid` label below is owed whether or not this agent is addressed.
        $attribution = $this->attribute(
            $actor, $ctx->scopeId, $labels, $subject['body'],
            subjectIsComment: $subject['kind'] === 'comment',
            actorAuthoredSubject: $subject['authored_by_actor'],
            cfg: $cfg,
        );
        $acting = $attribution['actor'];
        $threadAuthor = $attribution['thread_author'];

        // THE ATTRIBUTION MARKER IS A VALUE, NEVER AN ABSENT KEY. `actor.name` is
        // already nullable and null there means "the registry could not resolve it",
        // so an absent field and a null one read identically — and to a reading
        // agent an absent field renders as nothing at all, which is indistinguishable
        // from a summary that simply did not mention who acted. That ambiguity is
        // what let a seat supply an actor from context and post it as fact
        // (roundtable #209). Three states, always present, always one of these:
        //   resolved       — `from` names the agent that performed THIS event
        //   unresolved     — this action could carry actor evidence; none was present
        //   unattributable — this action carries NO evidence of who acted, and under
        //                    a shared identity none exists to find
        $actingName = $acting->name ?? $actor->name;   // null ⇒ nobody is named for this event
        $attributionState = match (true) {
            $actingName !== null => 'resolved',
            $subject['authored_by_actor'] => 'unresolved',
            default => 'unattributable',
        };
        $labelTargets = $this->protocolInvalidLabelTargets($ctx, $subject, $attributionState);

        // Recipient gate (DL-022): membership is label-authoritative. Which label
        // classes grant live-wake membership is config-driven via `wake_membership`
        // — DEFAULT `[to_me, to_all, comment_to, bare_reply_to_own_thread]` (DL-235 added
        // the fourth). `from_me` stays OUT of the default
        // (it is the over-wake knob: a coordinator opening many threads would wake on
        // every reply to them; it is the opt-in for waking on all activity on your own
        // threads).
        //
        // A comment's body TO: line is three-state (RecipientAddressing::addresses):
        // it always NARROWS (a comment addressed to someone else denies membership),
        // and — with `comment_to` (DL-192; default-ON since DL-213) — a comment
        // addressed TO the agent GRANTS membership even when the thread labels don't,
        // closing the cross-thread pull-in gap (a loop-in on a thread the agent neither
        // opened nor was labelled on). The narrow is unconditional; the grant keys on
        // the directed TO: line (not authorship), so it is echo-safe under a shared
        // account: a comment the agent itself authored TO someone else does not wake it.
        $membership = $cfg->strings('wake_membership', ['to_me', 'to_all', 'comment_to', 'bare_reply_to_own_thread']);
        $forMe = (in_array('to_me', $membership, true) && in_array("to:{$me}", $labels, true))
            || (in_array('to_all', $membership, true) && in_array('to:all', $labels, true))
            || (in_array('from_me', $membership, true) && in_array("from:{$me}", $labels, true));
        if ($subject['kind'] === 'comment') {
            $addressed = RecipientAddressing::addresses($subject['body'], $me);
            if ($addressed === true && in_array('comment_to', $membership, true)) {
                $forMe = true;   // directed TO:<self> grants membership (opt-in)
            } elseif ($addressed === false) {
                $forMe = false;  // addressed to someone else — narrow, unconditional
            } elseif ($addressed === null
                && in_array('bare_reply_to_own_thread', $membership, true)
                && in_array("from:{$me}", $labels, true)
                && RecipientAddressing::author($subject['body']) !== $me) {
                // DL-235 / roundtable #160 — the `reply-dir B` grant, and NOTHING wider.
                // A BARE reply (no TO: line at all, $addressed === null) on a thread this
                // agent OPENED is addressed to it by construction — that is what a thread
                // is — so dropping it is a silent miss. Measured across three installs:
                // 6+ seats non-conformant, none with a digest configured, 112 dropped
                // coordination comments per impl agent on one of them.
                //
                // WHY NOT `from_me`, which already exists and looks like the answer:
                // `from_me` grants on ALL activity on an authored thread, which is
                // strictly wider than the conformance target, and DL-213 ruled it the
                // wrong knob on ECHO-SAFETY — it keys on thread membership, and under a
                // shared account (every seat posting as one identity) actor id cannot
                // tell this agent's own comment from a counterparty's. Flipping it into
                // the default would also revert DL-190's deliberate wide→narrow flip.
                //
                // THE THIRD CLAUSE IS THAT ECHO GUARD, and it is why this grant is safe
                // where `from_me` is not: it keys on the body's FROM: line — the same
                // discriminator shared-account attribution already relies on everywhere
                // else — so the agent's own bare follow-up on its own thread does NOT
                // wake it. Without it, an authorship-keyed grant is the cure carrying the
                // disease. A bare comment with NO FROM: line yields null !== $me, so an
                // unattributable author still grants; the narrow above already denied
                // anything addressed elsewhere.
                $forMe = true;
            }
        }
        // Recipient gate → wake disposition. An ADDRESSED event ($forMe) live-wakes.
        // A NON-addressed event DEFAULT-DROPS (`drop` — lean inbox, byte-identical to
        // the pre-seam behavior). `coord_non_addressed_disposition: inbox_stage` instead
        // stages it to the durable inbox with NO channel_push — the PM completeness
        // backstop that does not depend on live-wake (the coord-message sibling of
        // `impl_non_wake_disposition`; DL-215). Only the recipient gate softens: the
        // earlier subject/noise drops already returned null for both dispositions.
        if (! $forMe && $cfg->string('coord_non_addressed_disposition', 'drop') !== 'inbox_stage') {
            // Not this agent's message — but the label is the event's, so it still goes out
            // (DL-408). With the label off this is `null`, exactly as before.
            return $labelTargets === [] ? null : new ClassifyResult(targets: $labelTargets);
        }

        $who = $this->displayName($acting, $actor);

        // The rendered summary is the ONLY surface a reading agent consumes, so it
        // draws the ACTOR-vs-AUTHOR distinction whose absence misled one: on
        // `unattributable` it names the thread author AS the thread author instead
        // of putting them in the slot a reader reads as "who did this". It carries
        // TWO of the payload's three states, not all three: `resolved` and
        // `unresolved` both render `from <x>` (a recovered name, or the raw actor
        // id / `?` when nobody is named), so `payload.actor_attribution` is the
        // only surface that separates those two.
        $by = $attributionState === 'unattributable'
            ? ($threadAuthor !== null
                ? "by an unattributable actor (thread opened by {$threadAuthor})"
                : 'by an unattributable actor (thread author unknown)')
            : "from {$who}";

        if ($subject['kind'] === 'comment') {
            $to = RecipientAddressing::recipients($subject['body']);   // list<string>|null
        } else {
            $to = $this->addressees($labels);                          // list<string>
        }
        $toStr = is_array($to) ? implode(',', $to) : '';

        $intent = new Intent(
            kind: 'coord_'.$subject['kind'],
            subjectId: (string) $subject['number'],
            provider: $ctx->provider,
            actor: $acting ?? $actor,
            summary: sprintf(
                'coord %s #%s %s%s: %s',
                $subject['kind'],
                $subject['number'],
                $by,
                $toStr !== '' ? " to {$toStr}" : '',
                $this->oneLine($subject['title'] !== '' ? $subject['title'] : $subject['body']),
            ),
            payload: [
                'repo' => $ctx->scopeId,
                'event' => $eventType,
                'url' => $subject['url'],
                'comment_id' => $subject['comment_id'] ?? null,
                'comment_created_at' => $subject['comment_created_at'] ?? null,
                'labels' => $labels,
                'from' => $attributionState === 'unattributable' ? null : $who,
                'actor_attribution' => $attributionState,
                'thread_author' => $threadAuthor,
                'to' => $to,
            ],
        );

        return new ClassifyResult(
            intents: [$intent],
            targets: [...($forMe ? $this->wakePush($intent, $ctx) : []), ...$labelTargets],   // non-addressed inbox_stage: staged, never woken
            reattributedActor: $acting,   // the ACTOR fact, never the thread author (DL-253)
        );
    }

    /**
     * The `protocol:invalid` label target (card#10218 / DL-408): one, for a COMMENT whose attribution
     * is `unresolved`, on a repo `bridge.protocol_invalid_label.repos` lists; otherwise none.
     *
     * ⛔ THE DECISION IS THE INSTALL'S, NOT THE SERVING AGENT'S, and that is what makes the label
     * honest. Every subscribed agent classifies the event independently, the write is repo-global,
     * and the label is never removed (DL-408 decision 4) — so a predicate keyed on the serving
     * agent's own config is an OR across agents: one agent that cannot attribute would label a
     * comment another agent attributes fine, permanently, in the very queue the seats sweep. So the
     * two per-agent inputs are read over EVERY agent subscribed to this scope ({@see installExempts}),
     * which makes this a function of the EVENT and the INSTALL only: every agent computes the same
     * answer, and `bridge:replay --agent x` computes it too.
     *
     * The serving agent's `$attributionState` is the cheap half, and it is necessary but not
     * sufficient: `unresolved` on a comment means the action wrote the body ({@see AUTHORING_ACTIONS}
     * — `created`, so an `edited` or `deleted` comment is never this state) and this agent named
     * nobody. Of the three attribution inputs two are install-level already (the body `FROM:` line
     * and the registry, built from every agent YAML); only `scope_author_map` is per-agent, so it is
     * the one attribution leg {@see installExempts} widens to every agent. No protocol rule is checked anywhere:
     * the label asserts "the install could not attribute this" and nothing else.
     *
     * The bridge's OWN comment — the DL-390 correlation report, the only COMMENT it posts to GitHub
     * (its other GitHub write adds a label, which carries no body to attribute) — has no `FROM:`
     * line and would otherwise be labelled wherever a writeback repo is also a coordination scope;
     * it is recognised by the marker it starts with.
     *
     * Every subscribed agent emits this same target for the same comment; the labeler writes once.
     *
     * @param  array{kind:string,number:int|string,title:string,body:string,comment_id?:int|string|null}  $subject
     * @return list<ReactionTarget>
     */
    private function protocolInvalidLabelTargets(ClassifyContext $ctx, array $subject, string $attributionState): array
    {
        if ($subject['kind'] !== 'comment' || $attributionState !== 'unresolved') {
            return [];
        }
        if (PrCorrelationComment::isBridgePost($subject['body']) || ! ProtocolInvalidLabeler::enabledFor($ctx->scopeId)) {
            return [];
        }
        if (! is_int($subject['number']) || $subject['number'] < 1) {
            return [];   // no issue to label
        }
        // LAST, deliberately: with the opt-in unset `enabledFor()` above already returned, so an
        // install that has not asked for the label reads no agent config here. What that does and
        // does not establish about byte-identity with a pre-DL-408 build is bounded in DL-408 2a.
        if ($this->installExempts($ctx, $subject['title'])) {
            return [];
        }

        return [ReactionTarget::make(
            ProtocolInvalidLabeler::HANDLER,
            $ctx->scopeId.'#'.$subject['number'],
            payload: ['repo' => $ctx->scopeId, 'number' => $subject['number'], 'comment_id' => $subject['comment_id'] ?? null],
        )];
    }

    /**
     * Does ANY agent subscribed to this scope declare something that exempts this subject from the
     * `protocol:invalid` label (card#10218 / DL-408)? The two per-agent declarations the label's
     * contract states at install level:
     *
     *   - `scope_author_map[<scope>]` — "one agent does everything on this repo". An agent that
     *     declares it ATTRIBUTES every comment here, so the install can attribute this one, whoever
     *     is serving. ({@see attribute} applies the serving agent's own entry; this sees the rest.)
     *   - `drop_title_all_of` — "a subject with this title is not a coordination message". The
     *     declaring agent drops the event before the label is considered; an agent that does not
     *     declare it must not label what the install already called noise.
     *
     * Read from the agents' own YAMLs through the SAME registry the dispatcher subscribes from, so
     * the population is every agent SUBSCRIBED to this scope — the set `DispatchService` serves,
     * including on a `bridge:replay --agent <one>`, which serves one agent and must not thereby
     * change what the label MEANS. Deliberately NOT narrowed to "agents running this classifier":
     * a declaration is read from an agent's config whatever classifier it names, which needs no
     * classifier-class introspection and errs toward NOT writing a permanent label.
     * ⛔ THE DELIVERY'S REGISTRY, NOT A FRESH ONE. `SubscriptionRegistry` memoizes its parse per
     * INSTANCE, so constructing one here would re-glob the config dir and re-parse every agent YAML
     * once per SERVING agent — N agents on a scope, N² `AgentConfig::load()` calls per label-eligible
     * event, on the FPM request path — while the dispatcher is holding an instance that already
     * parsed exactly these files at the top of this delivery (that read is what found the agents
     * being served). So the config dir is walked once per DELIVERY. Outside the dispatch loop
     * `$ctx->subscriptions` is null and this builds its own, which is the same answer at the old
     * cost. Either way a malformed config fails the delivery closed before any classify runs, so
     * these are known-good parses; one rewritten malformed mid-delivery would throw here and be
     * treated as any classify throw is — recorded against this agent's dispatch, acked 200,
     * replayable — never a new failure class.
     */
    private function installExempts(ClassifyContext $ctx, string $title): bool
    {
        $registry = $ctx->subscriptions ?? new SubscriptionRegistry((string) config('bridge.config_dir'));
        $agents = $registry->subscribedTo($ctx->provider, $ctx->scopeId);
        foreach ($agents as $agent) {
            if ($this->scopeAuthor($agent->classifierConfig, $ctx->scopeId) !== null
                || $this->titleMatchesDropGroup($title, $agent->classifierConfig)) {
                return true;
            }
        }

        return false;
    }

    // =====================================================================
    // Family: impl-ci-wake (§3 — AIMLA push-landing + sola workflow_run gating)
    // =====================================================================
    //
    // Field-validated (roundtable #8; aimla second-install). Surgical: a wake-worthy
    // event gets an Intent + channel_push; a non-wake impl event returns null and is
    // GATE-DROPPED by the dispatcher (no intent — the InboxOnly base is empty for a
    // GitHub event), never a live wake and never an inbox row.

    /**
     * True iff this impl-ci-wake event's actor is on the `impl_wake_deny_actors` list.
     *
     * WHICH ACTOR FIELD, stated rather than left to whichever the test payload carried
     * (roundtable #163): for a `workflow_run` the identity is `triggering_actor` — who
     * caused THIS run — falling back to `actor` then `sender`. The two diverge only on a
     * RE-RUN, and the divergence is the point: a human re-running a bot's workflow is a
     * human asking for that result and must still wake, which keying on `actor` (who
     * triggered the ORIGINAL run) would wrongly suppress. A `push` has no such split, so
     * it keys on `sender`.
     *
     * Entries match as {@see GithubAccountList} states (login or numeric id). It is a
     * general deny-list, not a Dependabot special case — renovate/mergify//own automation
     * cost the same to express and need no second knob.
     *
     * NOTE the divergence case is NOT observable on this install: 200 recent
     * `workflow_run` payloads carried 0 `actor` !== `triggering_actor` and only 2 re-runs,
     * both re-run by the same account. That is a sample that never contained the
     * condition, NOT evidence the fields agree — so the behavior is pinned by SYNTHETIC
     * payloads in the tests, and the GitHub semantics above remain the documented premise.
     *
     * @param  array<mixed>  $payload
     */
    private function implWakeActorDenied(string $eventType, array $payload, ClassifierConfig $cfg): bool
    {
        $deny = $cfg->strings('impl_wake_deny_actors');
        if ($deny === []) {
            return false;
        }

        $who = [];
        if (str_starts_with($eventType, 'workflow_run.')) {
            $run = is_array($payload['workflow_run'] ?? null) ? $payload['workflow_run'] : [];
            foreach (['triggering_actor', 'actor'] as $field) {
                $who = is_array($run[$field] ?? null) ? $run[$field] : [];
                if ($who !== []) {
                    break;
                }
            }
        }
        if ($who === []) {
            $who = is_array($payload['sender'] ?? null) ? $payload['sender'] : [];
        }

        return GithubAccountList::matches($deny, $who);
    }

    private function implCiWakeFamily(ClassifyContext $ctx, ClassifierConfig $cfg): ?ClassifyResult
    {
        if ($ctx->provider !== 'github') {
            return null; // push / workflow_run CI convention is GitHub-only
        }

        // impl_repos gate (optional): when non-empty, wake only for these scopes;
        // empty/absent ⇒ every subscribed repo (v0.50.0 back-compat). Keys on the
        // already-available scopeId — a PM scopes the wake to its impl-repo subset so
        // a coord-repo push/CI event doesn't self-wake.
        $implRepos = $cfg->strings('impl_repos');
        if ($implRepos !== [] && ! in_array(strtolower($ctx->scopeId), $implRepos, true)) {
            return null;
        }

        $eventType = $ctx->eventType;
        $payload = $ctx->payload;

        // Actor deny-list (optional). An automation account's CI/push is non-actionable
        // for an impl seat whether the run is GREEN or RED — the PM owns those PRs
        // including the failing ones — so this keys on WHO, never on the conclusion.
        // Empty/absent ⇒ byte-identical prior behavior.
        //
        // Deliberately a NON-WAKE, not a drop: a denied event skips only the wake-signal
        // computation and falls through to `impl_non_wake_disposition` below, so an
        // `inbox_stage` install still keeps the record (digest, not drop) and an install
        // that genuinely wants them gone stays on the default `drop`. Returning null here
        // instead would make the knob lossy by default and un-opt-out-able.
        $denied = $this->implWakeActorDenied($eventType, $payload, $cfg);
        // Nobody acts on the CI of a head every PR of which has moved on, so that run is a non-wake
        // too. A seat that does want it registered a `ci_await`, which this family does not answer.
        $replacedBy = CiHeadRunTracker::headReplacedBy($ctx->scopeId, is_array($payload['workflow_run'] ?? null) ? $payload['workflow_run'] : []);

        // card#11667: the per-head aggregate rides every completed run this agent is staged CI
        // for — which is what `inbox_stage` decides — whatever the run's conclusion or actor.
        $inboxStage = $cfg->string('impl_non_wake_disposition', 'drop') === 'inbox_stage';
        $aggregate = $inboxStage && $cfg->implCiDelivery === ClassifierConfig::IMPL_CI_AGGREGATE
            ? $this->ciHeadAggregateTargets($eventType, $payload, $ctx, $replacedBy)
            : [];
        $held = $this->replacedHeadResult($replacedBy, $inboxStage, $aggregate, $ctx);
        if ($held !== null) {
            return $held;
        }

        $signal = $denied || $replacedBy !== null ? null : $this->wakeSignal($eventType, $payload, $cfg);

        if ($signal !== null) {
            // Wake-worthy event → surgical channel_push (suppressed on a route_intents
            // channel by wakePush(), DL-191). The Intent is staged either way.
            $intent = $this->makeImplIntent($signal, $ctx, $cfg);

            return new ClassifyResult(intents: [$intent], targets: [...$this->wakePush($intent, $ctx), ...$aggregate], once: $this->releaseLandingOnce($signal, $eventType, $ctx));
        }

        // Non-wake terminal impl event. DEFAULT `drop` = gate-drop (lean inbox — no
        // intent). `impl_non_wake_disposition: inbox_stage` keeps a broad CI/push
        // SessionStart history: build a normal Intent with NO channel_push (a
        // broad-wake install routes it via the channel's route_intents; a surgical
        // install stays on `drop` and never reaches here).
        if (! $inboxStage) {
            return null;
        }
        $staged = null;
        if ($eventType === 'push') {
            $staged = $this->pushInboxSignal($payload);
            if ($staged !== null && ! $this->pushRoutesToChannel($this->pushBranch($payload), $ctx, $cfg)) {
                return new ClassifyResult(dropReason: self::IMPL_PUSH_NOT_A_WAKE_BRANCH);
            }
        } elseif (str_starts_with($eventType, 'workflow_run.')) {
            $staged = $this->workflowRunInboxSignal($payload);
        }
        if ($staged === null) {
            return null; // a branch-delete push / a non-terminal workflow_run is not inbox-worthy
        }
        // Under `impl_ci_delivery: aggregate` a run that ended in one of
        // AGGREGATED_CONCLUSIONS is carried by the head's one `ci_settled` instead of its own
        // `impl_ci`. Any other conclusion keeps its per-run `impl_ci`.
        if ($aggregate !== [] && $this->concludedAggregated($payload, $ctx->scopeId)) {
            return new ClassifyResult(targets: $aggregate);
        }

        return new ClassifyResult(intents: [$this->makeImplIntent($staged, $ctx, $cfg)], targets: $aggregate);
    }

    /**
     * The result for a run on a head every PR of which has moved on ({@see CiHeadRunTracker::headReplacedBy()}),
     * where it differs from any other non-wake run's, else null. Under `drop` it is dropped with
     * {@see IMPL_CI_HEAD_REPLACED}. On a `route_intents:true` channel staging is routing (DL-006),
     * so it stages nothing of its own there and keeps only the aggregate target, whose `ci_settled`
     * is staged unpushed. Under `inbox_stage` on any other channel it is staged like any non-wake
     * run, so null.
     *
     * @param  ?list<array{pr: int, head_sha: string}>  $replacedBy
     * @param  list<ReactionTarget>  $aggregate
     */
    private function replacedHeadResult(?array $replacedBy, bool $inboxStage, array $aggregate, ClassifyContext $ctx): ?ClassifyResult
    {
        if ($replacedBy === null) {
            return null;
        }
        if (! $inboxStage) {
            return new ClassifyResult(dropReason: self::IMPL_CI_HEAD_REPLACED);
        }

        return $ctx->agent->channel->routeIntents ? new ClassifyResult(targets: $aggregate, dropReason: self::IMPL_CI_HEAD_REPLACED) : null;
    }

    /**
     * The wake signal of an event the family wakes on, or null.
     *
     * @param  array<mixed>  $payload
     * @return array{kind:string,ref:string,tail:string,url:string,extra:array<string,mixed>}|null
     */
    private function wakeSignal(string $eventType, array $payload, ClassifierConfig $cfg): ?array
    {
        return match (true) {
            $eventType === 'push' => $this->pushSignal($payload, $cfg),
            $eventType === self::RELEASE_PR_EVENT => $this->mergedPrSignal($payload, $cfg),
            str_starts_with($eventType, 'workflow_run.') => $this->workflowRunSignal($payload, $cfg),
            default => null,
        };
    }

    /**
     * The `ci_head_aggregate` target for a COMPLETED `workflow_run` on a full head SHA, or none
     * (card#11667). A run that is not complete cannot settle its head, and a head the tracker
     * cannot key (no 40-hex `head_sha`) is never tracked. `$replacedBy` rides along, so the head's
     * `ci_settled` says whether this delivery showed every PR of the head moved on.
     *
     * @param  array<mixed>  $payload
     * @param  ?list<array{pr: int, head_sha: string}>  $replacedBy
     * @return list<ReactionTarget>
     */
    private function ciHeadAggregateTargets(string $eventType, array $payload, ClassifyContext $ctx, ?array $replacedBy): array
    {
        $run = is_array($payload['workflow_run'] ?? null) ? $payload['workflow_run'] : [];
        $headSha = $run['head_sha'] ?? null;
        if (! str_starts_with($eventType, 'workflow_run.') || ($run['status'] ?? null) !== 'completed'
            || ! is_string($headSha) || preg_match('/\A[0-9a-f]{40}\z/', $headSha) !== 1) {
            return [];
        }

        return [ReactionTarget::make(
            handler: CiHeadAggregateHandler::NAME,
            targetId: "ci:{$ctx->scopeId}@{$headSha}",
            payload: ['repo' => $ctx->scopeId, 'head_sha' => $headSha, 'replaced_by' => $replacedBy],
        )];
    }

    /** @param  array<mixed>  $payload */
    private function concludedAggregated(array $payload, string $scopeId): bool
    {
        $run = is_array($payload['workflow_run'] ?? null) ? $payload['workflow_run'] : [];
        $conclusion = is_string($run['conclusion'] ?? null) ? strtolower($run['conclusion']) : '';
        if (in_array($conclusion, self::AGGREGATED_CONCLUSIONS, true)) {
            return true;
        }

        // A cancelled run is carried by the aggregate only once the tracker shows a newer run of its
        // workflow. The tracker is written before dispatch, so this run is already in it; a run it
        // could not record, or a successor whose `requested` has not arrived yet, reads as
        // unsuperseded and keeps its `impl_ci` — an extra event, never a missing one.
        return $conclusion === 'cancelled' && is_int($run['id'] ?? null) && is_string($run['head_sha'] ?? null)
            && CiHeadRunTracker::isSuperseded($scopeId, $run['head_sha'], $run['id']);
    }

    /**
     * Build the impl Intent shared by the wake path and the inbox_stage path. The
     * actor is re-attributed via the scope→author map (§1) — the wake identity is
     * the author AGENT (by name), NEVER the raw pusher github id. Invariant: a
     * wake-purposed agent config must not set `identity.github_user_id`, or the
     * dispatcher's pre-classify echo gate would drop the agent's own-repo landing.
     *
     * @param  array{kind:string,ref:string,tail:string,url:string,extra:array<string,mixed>}  $signal
     */
    private function makeImplIntent(array $signal, ClassifyContext $ctx, ClassifierConfig $cfg): Intent
    {
        // No labels and no body ⇒ the scope→author map is the ONLY resolver here,
        // and it names the actor on any action by its own single-author premise. So
        // this family cannot stamp a thread author into an actor (DL-252 does not
        // reach it) and the two flags below are inert — both inputs they gate are
        // empty by construction.
        $attribution = $this->attribute(
            $ctx->actor, $ctx->scopeId, [], '',
            subjectIsComment: false,
            actorAuthoredSubject: false,
            cfg: $cfg,
        );
        $who = $this->displayName($attribution['actor'], $ctx->actor);

        return new Intent(
            kind: 'impl_'.$signal['kind'],
            subjectId: $signal['ref'],
            provider: $ctx->provider,
            actor: $ctx->actor,
            summary: sprintf('impl %s on %s (%s): %s', $signal['kind'], $ctx->scopeId, $who, $signal['tail']),
            payload: array_merge([
                'repo' => $ctx->scopeId,
                'event' => $ctx->eventType,
                'url' => $signal['url'],
                'from' => $who,
            ], $signal['extra']),
        );
    }

    /**
     * A push to the release branch = release-landed (aimla's push-landing wake) — kept beside
     * {@see mergedPrSignal} for a landing no PR reports (a direct push) and for a repo webhook
     * that does not send *Pull requests*; for a PR merge the two are de-duplicated.
     * Non-release-branch pushes and branch-delete pushes are not wake-worthy. The
     * subjectId is the landed commit SHA (aimla's plane-5 SHA-chain keys on the
     * commit, not the branch name); `head_sha` + `commit_count` ride the payload.
     *
     * @param  array<mixed>  $payload
     * @return array{kind:string,ref:string,tail:string,url:string,extra:array<string,mixed>}|null
     */
    private function pushSignal(array $payload, ClassifierConfig $cfg): ?array
    {
        $ref = is_scalar($payload['ref'] ?? null) ? (string) $payload['ref'] : '';
        $releaseBranch = $cfg->string('release_branch', 'main');
        if ($ref !== "refs/heads/{$releaseBranch}") {
            return null;
        }
        // A branch DELETE arrives as a push with deleted=true — not a landing.
        if (($payload['deleted'] ?? false) === true) {
            return null;
        }
        $repo = is_array($payload['repository'] ?? null) ? $payload['repository'] : [];
        $head = is_array($payload['head_commit'] ?? null) ? $payload['head_commit'] : [];
        $headSha = is_scalar($payload['after'] ?? null) ? (string) $payload['after']
            : (is_scalar($head['id'] ?? null) ? (string) $head['id'] : '');
        $commits = is_array($payload['commits'] ?? null) ? $payload['commits'] : [];

        return [
            'kind' => 'release_landed',
            'ref' => $headSha !== '' ? $headSha : $releaseBranch,   // subjectId = the landed commit; branch as fallback
            'tail' => $this->oneLine(is_scalar($head['message'] ?? null) ? (string) $head['message'] : $releaseBranch),
            'url' => is_scalar($head['url'] ?? null) ? (string) $head['url']
                : (is_scalar($repo['html_url'] ?? null) ? (string) $repo['html_url'] : ''),
            'extra' => [
                'branch' => $releaseBranch,
                'head_sha' => $headSha,
                'commit_count' => count($commits),
            ],
        ];
    }

    /**
     * A PR merged into the release branch = release-landed (card#12576): the same signal as
     * {@see pushSignal}, read from the delivery whose size does not grow with the release.
     * `subjectId`/`head_sha` is `merge_commit_sha` — the commit the merge put on the branch
     * (the merge commit, the squashed commit, or the last rebased one), which is the push's
     * `after` for the same merge. `commit_count` is the PR's own `commits`, not the push's
     * commit list; `pr` is added. An unmerged close, or a merge into another branch, is no
     * landing.
     *
     * @param  array<mixed>  $payload
     * @return array{kind:string,ref:string,tail:string,url:string,extra:array<string,mixed>}|null
     */
    private function mergedPrSignal(array $payload, ClassifierConfig $cfg): ?array
    {
        $pr = is_array($payload['pull_request'] ?? null) ? $payload['pull_request'] : [];
        $base = is_array($pr['base'] ?? null) ? $pr['base'] : [];
        $releaseBranch = $cfg->string('release_branch', 'main');
        if (($pr['merged'] ?? false) !== true || ($base['ref'] ?? null) !== $releaseBranch) {
            return null;
        }
        $repo = is_array($payload['repository'] ?? null) ? $payload['repository'] : [];
        $headSha = is_string($pr['merge_commit_sha'] ?? null) ? $pr['merge_commit_sha'] : '';
        $number = is_int($pr['number'] ?? null) ? $pr['number'] : null;

        return [
            'kind' => 'release_landed',
            'ref' => $headSha !== '' ? $headSha : $releaseBranch,
            'tail' => $this->oneLine(is_scalar($pr['title'] ?? null) ? (string) $pr['title'] : $releaseBranch),
            'url' => is_string($pr['html_url'] ?? null) ? $pr['html_url']
                : (is_scalar($repo['html_url'] ?? null) ? (string) $repo['html_url'] : ''),
            'extra' => [
                'branch' => $releaseBranch,
                'head_sha' => $headSha,
                'commit_count' => is_int($pr['commits'] ?? null) ? $pr['commits'] : 0,
                'pr' => $number,
            ],
        ];
    }

    /**
     * The once key of a release landing (card#12576): one merge reaches the bridge as a `push` AND
     * a merged `pull_request.closed`, in either order, naming the same landed commit. The
     * dispatcher delivers it from whichever is first past its gates for the agent and drops the
     * other's landing with {@see IMPL_RELEASE_LANDED_ALREADY_CARRIED} ({@see OnceLedger}) — a
     * release push that loses never falls through to the broad-inbox `impl_push`, because it
     * returns here as a wake signal. A landing with no full commit SHA cannot be matched to its
     * twin and carries no key.
     *
     * @param  array{kind:string,ref:string,tail:string,url:string,extra:array<string,mixed>}  $signal
     */
    private function releaseLandingOnce(array $signal, string $eventType, ClassifyContext $ctx): ?OnceKey
    {
        $headSha = $signal['extra']['head_sha'] ?? null;
        if ($signal['kind'] !== 'release_landed' || ! is_string($headSha) || preg_match('/\A[0-9a-f]{40}\z/', $headSha) !== 1) {
            return null;
        }

        return new OnceKey(
            key: 'impl_release_landed:'.strtolower($ctx->scopeId).'@'.$headSha,
            holder: explode('.', $eventType, 2)[0],
            subjectId: $signal['ref'],
            lostReason: self::IMPL_RELEASE_LANDED_ALREADY_CARRIED,
        );
    }

    /**
     * A completed workflow_run that wakes: any conclusion NOT in the benign set
     * (fail-loud CI-failure oversight), OR a name-matched provenance workflow that
     * SUCCEEDED (archival cue — sola's SLSA/Auto-tag). A benign, non-provenance
     * conclusion is not wake-worthy. The failure wake is optionally narrowed to a
     * workflow-NAME allow-list (`ci_failure_workflow_patterns`, DL-197) — empty ⇒ any
     * workflow; the narrowing is on workflow NAME only, never on conclusion.
     *
     * @param  array<mixed>  $payload
     * @return array{kind:string,ref:string,tail:string,url:string,extra:array<string,mixed>}|null
     */
    private function workflowRunSignal(array $payload, ClassifierConfig $cfg): ?array
    {
        $run = is_array($payload['workflow_run'] ?? null) ? $payload['workflow_run'] : [];
        if (($run['status'] ?? null) !== 'completed') {
            return null; // only terminal runs
        }
        $name = is_scalar($run['name'] ?? null) ? (string) $run['name'] : '';
        $concl = strtolower(is_scalar($run['conclusion'] ?? null) ? (string) $run['conclusion'] : '');
        $url = is_scalar($run['html_url'] ?? null) ? (string) $run['html_url'] : '';
        $runId = is_scalar($run['id'] ?? null) ? (string) $run['id'] : $name;

        // Fail-LOUD: wake on ANY conclusion not in the benign set — so a new/unknown
        // GitHub conclusion (e.g. a future `action_required`, `stale`) is surfaced,
        // never silently dropped (both sola + aimla gated the PR on this — an
        // allow-set fails silent on a conclusion it doesn't enumerate).
        $benign = $cfg->strings('benign_conclusions', self::DEFAULT_BENIGN_CONCLUSIONS);
        if (! in_array($concl, $benign, true)) {
            // Optional workflow-NAME filter on the FAILURE wake (DL-197). Empty
            // (default) ⇒ any workflow's failure wakes (byte-identical). Non-empty ⇒
            // only a name-matched workflow wakes — narrows WHICH workflows, never
            // WHICH conclusions (the fail-loud gate above is untouched: for a matched
            // workflow, EVERY non-benign conclusion still wakes). A run with NO name
            // ($name === '') is never filtered — it can't be matched against the
            // allow-list, so it wakes fail-loud, preserving the pre-filter behavior
            // for a malformed payload. A filtered-out failure becomes a NON-wake run
            // (drop / inbox_stage per `impl_non_wake_disposition`), same as a benign run.
            $failurePatterns = $cfg->strings('ci_failure_workflow_patterns');
            if ($failurePatterns !== [] && $name !== '' && ! $this->nameMatchesAnyPattern($name, $failurePatterns)) {
                return null;
            }

            return ['kind' => 'ci_failed', 'ref' => $runId, 'tail' => "{$name} → {$concl}", 'url' => $url, 'extra' => []];
        }

        // A benign conclusion — only a name-matched provenance SUCCESS is a (positive)
        // wake. Patterns are sola-specific config (e.g. SLSA / Auto-tag); absent ⇒
        // no provenance wake.
        if ($concl === 'success' && $this->nameMatchesAnyPattern($name, $cfg->strings('provenance_patterns'))) {
            return ['kind' => 'provenance_ok', 'ref' => $runId, 'tail' => "{$name} → success", 'url' => $url, 'extra' => []];
        }

        return null;
    }

    /**
     * Case-insensitive substring match of a workflow-run NAME against a pattern list.
     * Patterns come from {@see ClassifierConfig::strings} → already lowercased and
     * guaranteed non-empty (parseStringList rejects empty entries), so no per-entry
     * empty guard is needed. Empty list ⇒ false. One matcher, two callers: the
     * CI-failure name filter (DL-197) and the provenance-success cue.
     *
     * @param  list<string>  $patterns
     */
    private function nameMatchesAnyPattern(string $name, array $patterns): bool
    {
        $lower = strtolower($name);
        foreach ($patterns as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A non-wake push staged for the broad inbox (`impl_non_wake_disposition:
     * inbox_stage`): any non-delete push on any branch. A branch-delete carries no
     * landed content, so it is not staged. A release-branch push never reaches here —
     * it is wake-worthy via {@see pushSignal}.
     *
     * @param  array<mixed>  $payload
     * @return array{kind:string,ref:string,tail:string,url:string,extra:array<string,mixed>}|null
     */
    private function pushInboxSignal(array $payload): ?array
    {
        if (($payload['deleted'] ?? false) === true) {
            return null;
        }
        $branch = $this->pushBranch($payload);
        $repo = is_array($payload['repository'] ?? null) ? $payload['repository'] : [];
        $head = is_array($payload['head_commit'] ?? null) ? $payload['head_commit'] : [];
        $headSha = is_scalar($payload['after'] ?? null) ? (string) $payload['after']
            : (is_scalar($head['id'] ?? null) ? (string) $head['id'] : '');
        $commits = is_array($payload['commits'] ?? null) ? $payload['commits'] : [];

        return [
            'kind' => 'push',
            'ref' => $headSha !== '' ? $headSha : ($branch !== '' ? $branch : 'push'),
            'tail' => $this->oneLine(is_scalar($head['message'] ?? null) ? (string) $head['message'] : $branch),
            'url' => is_scalar($head['url'] ?? null) ? (string) $head['url']
                : (is_scalar($repo['html_url'] ?? null) ? (string) $repo['html_url'] : ''),
            'extra' => [
                'branch' => $branch,
                'head_sha' => $headSha,
                'commit_count' => count($commits),
            ],
        ];
    }

    /**
     * The pushed ref with `refs/heads/` stripped; any other ref (a tag) is returned whole.
     *
     * @param  array<mixed>  $payload
     */
    private function pushBranch(array $payload): string
    {
        $ref = is_scalar($payload['ref'] ?? null) ? (string) $payload['ref'] : '';

        return str_starts_with($ref, 'refs/heads/') ? substr($ref, strlen('refs/heads/')) : $ref;
    }

    /**
     * Whether a non-wake push to `$branch` may be staged. Only a `route_intents:true`
     * channel is filtered: there the dispatcher routes every staged intent (DL-006) and has
     * no stage-without-route path, so not staging is the only way not to deliver. On a
     * `route_intents:false` channel staging is the quiet inbox digest and never reaches
     * the channel, so it is left as it was. A tag push keeps its full `refs/tags/…` ref
     * from {@see pushBranch()}, so it matches no branch name.
     */
    private function pushRoutesToChannel(string $branch, ClassifyContext $ctx, ClassifierConfig $cfg): bool
    {
        if (! $ctx->agent->channel->routeIntents) {
            return true;
        }
        $branches = $cfg->strings('impl_push_wake_branches', self::DEFAULT_IMPL_PUSH_WAKE_BRANCHES);

        return $branches === [] || in_array(strtolower($branch), $branches, true);
    }

    /**
     * A non-wake completed workflow_run staged for the broad inbox (inbox_stage).
     * Only TERMINAL (completed) runs are staged; a non-terminal run is filtered,
     * same as the wake path. Wake-worthy completed runs (failure / provenance success)
     * normally do not reach here — they are handled by {@see workflowRunSignal} — EXCEPT
     * a FAILURE whose workflow name is excluded by `ci_failure_workflow_patterns`
     * (DL-197): it becomes a non-wake run and is inbox-staged here like any benign run
     * (conclusion-agnostic — the `{name} → {concl}` tail carries whatever conclusion it has).
     *
     * @param  array<mixed>  $payload
     * @return array{kind:string,ref:string,tail:string,url:string,extra:array<string,mixed>}|null
     */
    private function workflowRunInboxSignal(array $payload): ?array
    {
        $run = is_array($payload['workflow_run'] ?? null) ? $payload['workflow_run'] : [];
        if (($run['status'] ?? null) !== 'completed') {
            return null;
        }
        $name = is_scalar($run['name'] ?? null) ? (string) $run['name'] : '';
        $concl = strtolower(is_scalar($run['conclusion'] ?? null) ? (string) $run['conclusion'] : '');
        $url = is_scalar($run['html_url'] ?? null) ? (string) $run['html_url'] : '';
        $runId = is_scalar($run['id'] ?? null) ? (string) $run['id'] : $name;

        return [
            'kind' => 'ci',
            'ref' => $runId,
            'tail' => $concl !== '' ? "{$name} → {$concl}" : $name,
            'url' => $url,
            'extra' => [],
        ];
    }

    // =====================================================================
    // Family: kanban-triage (DL-168 — wake the triage owner on a human-filed,
    // untriaged card; folded in from the retired standalone KanbanTriageClassifier)
    // =====================================================================

    /**
     * A card a HUMAN filed directly on the board that is still UNTRIAGED wakes the
     * serving (triage-owner) session via a channel_push — instead of waiting for the
     * SessionStart untriaged-snapshot at the next session. Everything else (agent-
     * filed, already-classified, non-`task.created`) stays inbox-only: the `new_card`
     * Intent the InboxOnly parent already produced in `$base`.
     *
     * The wake fires ONLY for a `task.created` that is:
     *   - human-filed — the actor is NOT a known agent, and
     *   - untriaged — no `triaged` tag, no `id:pr:*` tag, no `dl` external reference.
     *
     * No-self-wake — two overlapping mechanisms suppress the automated creators,
     * NOT a single `isKnownAgent` check (which only covers registered agents):
     *   - the dedicated writeback `identity_id` user's events are dropped PRE-classify
     *     by the dispatcher global-echo gate (`DispatchService`/`globalEchoIds`,
     *     active only when a global echo id is configured — in practice
     *     `writeback.json`'s `identity_id`; `BRIDGE_GLOBAL_ECHO_IDS` also seeds
     *     it). ALL THREE of the bridge's card-CREATE paths write through the one
     *     writeback client as that user — the DL-024 dependabot cards, the
     *     DL-198 coord cards, and the DL-217 `board_create_card` tool (whose
     *     cards are deliberately born untriaged);
     *   - independently of that config, the dependabot creations carry `triaged`
     *     at create, and the poll adapter's auto-`triaged` backstops carry
     *     `triaged` → dropped by the untriaged filter. The coord and
     *     tool-created cards have no such second layer: with no global echo id
     *     configured they can over-wake (like the pre-snapshot case below — at
     *     worst minor noise, never a miss).
     *
     * The filter reads the DL-164 `card` snapshot the `task.created` webhook carries,
     * so it runs at classify time with NO API call and NO read token. On a kanban that
     * predates the snapshot, `card` is absent → reads untriaged → wakes (SessionStart
     * snapshot is the durable backstop, so an over-wake is at worst minor noise, never
     * a miss).
     */
    private function kanbanTriageFamily(ClassifyContext $ctx, ClassifyResult $base): ?ClassifyResult
    {
        if ($ctx->provider !== 'kanban'
            || $ctx->eventType !== 'task.created'
            || $base->intents === []
            || $ctx->actor->isKnownAgent          // registered agents only; bridge/dependabot/writeback suppressed elsewhere (see docblock)
            || $this->isAlreadyClassified($ctx->payload)) {
            return null;
        }

        // targetId === the base new_card Intent's subjectId so the dispatcher's
        // silent-drop guard never warns; payload is that Intent's wire shape (the
        // handler sends {"intent": <toArray()>}); transport is the agent's cfg-default
        // channel — so the triage owner IS the recipient by configuration. Suppressed
        // on a route_intents channel (DL-191) — the base new_card intent routes there.
        return new ClassifyResult(
            targets: $this->wakePush($base->intents[0], $ctx),
        );
    }

    /**
     * Whether the new card is ALREADY classified — a `triaged` tag, an `id:pr:*` tag,
     * or a `dl` external reference — read from the DL-164 `card` snapshot on the
     * `task.created` webhook (no API call). Such a card is not a fresh human triage
     * item, so it must NOT wake the triage owner.
     *
     * @param  array<mixed>  $payload
     */
    private function isAlreadyClassified(array $payload): bool
    {
        $card = is_array($payload['card'] ?? null) ? $payload['card'] : [];

        $tags = is_array($card['tags'] ?? null) ? $card['tags'] : [];
        foreach ($tags as $tag) {
            if ($tag === 'triaged' || (is_string($tag) && str_starts_with($tag, 'id:pr:'))) {
                return true;
            }
        }

        $refs = is_array($card['external_references'] ?? null) ? $card['external_references'] : [];
        foreach ($refs as $ref) {
            if (is_array($ref) && ($ref['system'] ?? null) === 'dl') {
                return true;
            }
        }

        return false;
    }

    // =====================================================================
    // Family: coord-card-create (DL-198 — real-time coordination issue → card)
    // =====================================================================
    //
    // A coordination issue opened/reopened with a recognized `[PREFIX]` title gets a
    // tracking card CREATED in real time (the bridge is the primary mover; the
    // periodic reconcile is the backstop that adopts it by the `id:<sid>` tag). Runs
    // INDEPENDENTLY of the coord-message recipient gate — it cards EVERY
    // recognized-prefix issue on the coord repo (board-level, not addressed-to-me);
    // its own gate is prefix-recognized AND the repo's `writeback.json` mapping has
    // `create_coord_cards`. Emits ONE writeback target, NO intent, NO wake.

    private function coordCardCreateFamily(ClassifyContext $ctx): ?ClassifyResult
    {
        if ($ctx->provider !== 'github') {
            return null; // coordination issues are GitHub-only
        }
        $isCreate = in_array($ctx->eventType, self::qualify('issues.', self::COORD_CARD_CREATE_ACTIONS), true);
        // RETITLE trigger (DL-341): an `issues.edited` carrying a real title change.
        // Non-null ONLY on that action, so it is mutually exclusive with the create arm
        // by construction — `opened`/`reopened` carry no `changes`, and `edited` is in
        // neither create action list.
        $retitledFrom = $this->retitledFrom($ctx->eventType, $ctx->payload);
        if (! $isCreate && $retitledFrom === null) {
            return null; // opened + reopened + a real retitle (a pre-ship issue backfills on its next reopen)
        }
        $issue = is_array($ctx->payload['issue'] ?? null) ? $ctx->payload['issue'] : null;
        if ($issue === null || ! is_numeric($issue['number'] ?? null)) {
            return null;
        }
        $num = (int) $issue['number'];
        $title = is_string($issue['title'] ?? null) ? $issue['title'] : '';

        // ⭐ ON A RETITLE THE CORRELATION KEY IS DERIVED FROM THE *PREVIOUS* TITLE, not the
        // one the event now carries. The `id:<sid>` tag on the card is the one the bridge
        // stamped when it minted it, and `stableId` reads the anchored `[PREFIX]` — so an
        // edit that CHANGES the prefix (`[QUERY] x` → `[TASK] x`) moves the sid, and keying
        // on the new title would look for a tag no card carries and restamp nothing.
        // ⚠ It also means the tag is left STALE by a prefix-changing retitle: this leg
        // writes `name` and nothing else (see the handler), so the card keeps `id:QUERY-N`
        // while its name says `[TASK]`. ⚠ That NAME-vs-TAG disagreement is NEW here rather
        // than inherited: before this leg a prefix edit left BOTH stale together, and only a
        // name write moves one without the other. It is left because it is INERT — nothing
        // correlates on a card's name. This arm and the create arm both resolve by the tag,
        // and the consumer's reconcile keys on the `id:` tag, force-preserves it, and writes
        // a coord card's `name` only when it creates the card. Re-tagging is a
        // correlation-key rewrite shared with that reconcile, not a name write. Recorded in
        // docs/writeback.md rather than smuggled in here.
        $sid = $this->stableId($retitledFrom ?? $title, $num);   // null for a non-prefixed issue (#4553)

        // Own gate: the repo must opt into coord-card creation. Loaded like the
        // PR-move classifier does — absent mapping / opt-out ⇒ byte-identical no-op.
        $writeback = WritebackConfig::loadDefault();
        $mapping = $writeback?->mappingFor($ctx->scopeId);
        if ($mapping === null || ! $mapping->createCoordCards) {
            return null;
        }

        // Per-issue population gate (#4553): a non-prefixed issue (null sid) is carded
        // ONLY under population=all, keyed by github_issue by-ref. Under the default
        // (prefixed) a non-prefixed issue is skipped — byte-identical DL-198. A prefixed
        // issue cards under both populations (tag key), so it is never gated here.
        if ($sid === null && $mapping->issuePopulation !== WritebackMapping::POPULATION_ALL) {
            return null; // un-prefixed / PROPOSAL / unrecognized under prefixed ⇒ not carded
        }

        $itype = $this->coordItype($retitledFrom ?? $title);   // mirror the reconcile's _itype (see method) — NOT the anchored sid prefix
        $url = is_string($issue['html_url'] ?? null) ? $issue['html_url'] : '';

        // RETITLE (DL-341) → a NAME-restamp target: same handler, same `issue-{N}` target
        // id, and `name_from` — the title the card's name is compared against, byte for
        // byte, before anything is written. That comparison is the whole ownership test, so
        // the classifier DELIVERS the evidence rather than leaving the handler to infer it
        // (it cannot: `changes.title.from` exists only on this event).
        //
        // ⛔ A NULL SID IS REFUSED HERE, and the refusal is a STATED GAP rather than an
        // oversight: under `issue_population: all` a non-prefixed issue's card is correlated
        // by the github_issue by-ref key and carries no `id:` tag, so this leg has no key to
        // resolve it with — the tag is the only correlation the restamp uses. Those cards
        // keep their birth name after a retitle. docs/writeback.md states it; widening the
        // restamp onto the by-ref population is its own change (it costs a per-card
        // unscoped read the tag search does not).
        if ($retitledFrom !== null) {
            if ($sid === null || $title === '' || $title === $retitledFrom) {
                return null;
            }

            return new ClassifyResult(targets: [
                ReactionTarget::make('kanban_coord_card', "issue-{$num}", payload: [
                    'repo' => $ctx->scopeId,
                    'issue_number' => $num,
                    'sid' => $sid,
                    'itype' => $itype,
                    'title' => $title,
                    'issue_url' => $url,
                    'disposition' => KanbanCoordCardHandler::RENAMED_DISPOSITION,
                    'name_from' => $retitledFrom,
                ]),
            ]);
        }

        return new ClassifyResult(targets: [
            ReactionTarget::make('kanban_coord_card', "issue-{$num}", payload: [
                'repo' => $ctx->scopeId,
                'issue_number' => $num,
                'sid' => $sid,
                'itype' => $itype,
                'title' => $title,
                'issue_url' => $url,
                // The issue's own labels (card#6371), carried so the handler can derive the
                // create stage from the `stage:*` priority the webhook ALREADY delivered.
                // Passed through rather than re-read from the API: the label set is part of
                // the very event being classified, so a re-read would answer a later question
                // than the one this delivery asks — and would put an API call, its failure
                // modes and its token on the create path for a datum already in hand. Shares
                // the family-wide {@see labels()} reader, so the `stage:*` names are lowercased
                // by the same rule the addressing labels are.
                'labels' => $this->labels($ctx->eventType, $ctx->payload),
            ]),
        ]);
    }

    // =====================================================================
    // Family: coord-card-move (DL-200 — real-time coordination issue → card move)
    // =====================================================================
    //
    // The unshipped sibling of coord-card-create (roundtable #18(b)). A coordination
    // issue CLOSING moves its tracking card to the mapping's terminal stage; a REOPEN
    // revives it back to the create stage. Correlated by the same `id:<sid>` tag the
    // create leg writes, so the two legs share one key and never need a registry.
    //
    // The partition (roundtable #18, aimla): this bridge leg is the real-time PRIMARY,
    // so each consumer's periodic reconcile DEFERS to it and becomes the backstop.
    // That makes the bridge a coord-card COLUMN mover for the first time — deliberately
    // reversing the create leg's "the reconcile owns column/lifecycle" scope.
    //
    // REOPEN COMPOSITION: `issues.reopened` reaches BOTH families. create-if-absent is
    // coord-card-create's; revive-if-present is this one's. Each handler self-gates on
    // the `id:<sid>` tag lookup, so exactly one acts — never both.
    //
    // Separately opt-in from create_coord_cards ("opt-in first") — gated on the repo's
    // `writeback.json` mapping having `move_coord_cards`. Emits ONE writeback target,
    // NO intent, NO wake (a board write is not a message).

    private function coordCardMoveFamily(ClassifyContext $ctx): ?ClassifyResult
    {
        if ($ctx->provider !== 'github') {
            return null; // coordination issues are GitHub-only
        }
        // closed → terminal, reopened → revive. `opened` belongs to the create leg
        // (moving a just-created card is a no-op at best); `edited` is not a lifecycle
        // transition. An unlisted action never auto-surfaces.
        // COORD_CARD_MOVE_ACTIONS is the declared surface; the mapping to a
        // disposition stays explicit here (closed → terminal, reopened → revive).
        $disposition = match ($ctx->eventType) {
            'issues.closed' => 'terminal',
            'issues.reopened' => 'revive',
            default => null,
        };
        if ($disposition === null) {
            return null;
        }
        $issue = is_array($ctx->payload['issue'] ?? null) ? $ctx->payload['issue'] : null;
        if ($issue === null || ! is_numeric($issue['number'] ?? null)) {
            return null;
        }
        $num = (int) $issue['number'];
        $title = is_string($issue['title'] ?? null) ? $issue['title'] : '';

        // The move-set MUST equal the create-set: a card that was never created under
        // this key can't be correlated by it. Same anchored helper, no second rule.
        // sid is null for a non-prefixed issue (#4553) — carded (and thus movable) only
        // under population=all, where the handler correlates it by github_issue by-ref.
        $sid = $this->stableId($title, $num);

        $writeback = WritebackConfig::loadDefault();
        $mapping = $writeback?->mappingFor($ctx->scopeId);
        if ($mapping === null || ! $mapping->moveCoordCards) {
            return null;
        }
        // Per-issue population gate (#4553), mirroring the create leg so the move-set
        // stays equal to the create-set: a non-prefixed issue moves ONLY under population=all.
        if ($sid === null && $mapping->issuePopulation !== WritebackMapping::POPULATION_ALL) {
            return null; // un-prefixed / PROPOSAL / unrecognized under prefixed → never carded → nothing to move
        }

        return new ClassifyResult(targets: [
            ReactionTarget::make('kanban_coord_card_move', "issue-{$num}", payload: [
                'repo' => $ctx->scopeId,
                'issue_number' => $num,
                'sid' => $sid,
                'disposition' => $disposition,
                // The lane inputs (card#6393). A REVIVE writes a stage, and on a
                // lane-model board writing the fixed one rewrites the issue's `stage:*`
                // label through the consumer's lane→label pass — so the revive needs the
                // same title + labels the create leg derives from. `issues.reopened` and
                // `issues.closed` both carry `issue.title` and `issue.labels`, so this
                // costs no API read; the terminal leg ignores both.
                'title' => $title,
                'labels' => $this->labels($ctx->eventType, $ctx->payload),
            ]),
        ]);
    }

    // =====================================================================
    // Family: coord-card-relane (card#6393 — a `stage:*` label added after the card exists)
    // =====================================================================
    //
    // The create leg fires at `issues.opened` and derives the lane from the labels THAT
    // delivery carried. A `[TASK]` opened unlabelled is therefore carded in the `later`
    // default, and when it is labelled `stage:now` a moment later the consumer's
    // lane→label writeback converges the issue's brand-new label BACK to `later` — the
    // bridge silently overriding a written sequencing ruling. Closing that needs a MOVE:
    // re-running the create family on `issues.labeled` would hit its `id:<sid>` tag
    // pre-check, find the card, and skip.
    //
    // OPT-IN, never a default: it is the only family that reacts to a label edit, and on
    // a live coord repo `issues.labeled` is a high-volume action — 641 such deliveries
    // had ALREADY arrived on the reference install and been dropped as action-undeclared
    // (operator measurement, last delivery 2026-08-20 15:31:53 UTC), so enabling this
    // family needs no subscription change and turns a stream that already exists into
    // board writes. Only the lane-naming labels among them mean anything here, which is
    // what makes the trigger filter the load-bearing part. Gated on the mapping's
    // `move_coord_cards` as well — a relane IS the bridge moving a coord card, and that
    // flag is where an operator says the bridge may — and on a lane model existing at
    // all, since without one there is no lane to write.
    //
    // Emits ONE writeback target with `disposition: relane`, NO intent, NO wake.

    private function coordCardRelaneFamily(ClassifyContext $ctx): ?ClassifyResult
    {
        if ($ctx->provider !== 'github') {
            return null; // coordination issues are GitHub-only
        }
        if (! in_array($ctx->eventType, self::qualify('issues.', self::COORD_CARD_RELANE_ACTIONS), true)) {
            return null;
        }
        // The TRIGGER filter, and the only permissive-direction risk this family has: it
        // runs on a live `issues.labeled` stream, so a filter that is too wide does not
        // misfire once, it misfires on every delivery it should have declined.
        //
        // Read from the delivery's OWN top-level `label` — the one label this event
        // announces — not from the issue's label set, which cannot say which one changed;
        // filtering on "the issue HAS a stage label" would re-lane on every unrelated
        // edit to an already-sequenced issue.
        //
        // And the label must NAME A LANE, not merely sit in the `stage:` namespace. Every
        // other label an issue gains — `from:`/`to:` addressing, topic labels, an
        // install's own `stage:`-prefixed vocabulary — leaves the sequencing ruling
        // untouched. `CoordLaneStages` owns that vocabulary; see its `isLaneLabel` for
        // why the prefix alone is the wrong question on a MOVE.
        $label = is_array($ctx->payload['label'] ?? null) ? $ctx->payload['label'] : [];
        $labelName = is_string($label['name'] ?? null) ? strtolower($label['name']) : '';
        if (! CoordLaneStages::isLaneLabel($labelName)) {
            return null;
        }
        $issue = is_array($ctx->payload['issue'] ?? null) ? $ctx->payload['issue'] : null;
        if ($issue === null || ! is_numeric($issue['number'] ?? null)) {
            return null;
        }
        $num = (int) $issue['number'];
        $title = is_string($issue['title'] ?? null) ? $issue['title'] : '';

        // The relane-set is a subset of the create-set, by the same key: a card that was
        // never created under this key cannot be correlated by it.
        $sid = $this->stableId($title, $num);

        $writeback = WritebackConfig::loadDefault();
        $mapping = $writeback?->mappingFor($ctx->scopeId);
        // Both handler-side gates, tested HERE because a target emitted for an inert leg is
        // not free: the handler pays a cardsByTag search plus a getCard per correlated card
        // before it can discover there is no lane to write. On `issues.labeled` — the
        // high-volume stream this family opts into — that is two kanban reads per delivery,
        // permanently, for no board write. The lane map is already in hand, so asking here
        // costs nothing. The handler keeps its own lane test (it does not author the targets
        // it is handed); this one keeps the common path from reaching it.
        if ($mapping === null || ! $mapping->moveCoordCards || $mapping->coordCardLaneStageIds === null) {
            return null;
        }
        if ($sid === null && $mapping->issuePopulation !== WritebackMapping::POPULATION_ALL) {
            return null; // un-prefixed / PROPOSAL / unrecognized → never carded → nothing to re-lane
        }

        // The lane is derived from the issue's labels UNIONED with the one this delivery
        // announces. Whether `issue.labels` on a `labeled` delivery already reflects the
        // just-added label is UNVERIFIED here — no delivery corpus was reachable from this
        // branch to measure it on, and nothing was read that states it either way. The
        // union settles the ADD direction and only that one: a `labeled` event's label set
        // IS "the issue's labels, including the one being announced", and the trigger label
        // is already in hand from the filter above, so stating it costs nothing. Both
        // shapes — snapshot carrying the announced label, snapshot missing it — are
        // exercised in CoordinationCardRelaneClassifierTest.
        //
        // THE REMOVE DIRECTION STILL RIDES THAT UNPINNED SNAPSHOT, and this is a BOUND, not
        // a closure. A relabel (`stage:now` off, `stage:later` on) delivers `unlabeled` —
        // which this family deliberately does not consume — and `labeled` separately; if
        // the `labeled` delivery's `issue.labels` still lists the removed `stage:now`, the
        // set resolves to `now` by LANES order and the operator's demotion is dropped. A
        // union cannot subtract, so nothing here fixes that; it is the same unpinned
        // ordering, in the direction the union does not reach.
        $labels = $this->labels($ctx->eventType, $ctx->payload);
        if (! in_array($labelName, $labels, true)) {
            $labels[] = $labelName;
        }

        return new ClassifyResult(targets: [
            ReactionTarget::make('kanban_coord_card_move', "issue-{$num}", payload: [
                'repo' => $ctx->scopeId,
                'issue_number' => $num,
                'sid' => $sid,
                'disposition' => 'relane',
                'title' => $title,
                'labels' => $labels,
            ]),
        ]);
    }

    /**
     * The PREVIOUS title of a retitled coordination issue (DL-341) — null on every action
     * but {@see COORD_CARD_RETITLE_ACTIONS}, and on an `edited` that changed something else
     * (a body). The ACTION gate is here because it is this family's; the payload narrowing
     * and the rule that decides what counts as evidence belong to
     * {@see TitleChangeEvidence}, shared with DL-328's `pull_request.edited` reader so the
     * two arms cannot drift on a string a card-name write is gated on.
     *
     * ⭐ That string is EVIDENCE, not decoration: it is the exact name the bridge stamped on
     * the card it minted for this issue, so a card whose name still equals it byte for byte
     * has not been touched by anyone since. That is the whole authorship test the restamp
     * gates on ({@see KanbanCoordCardHandler}), and it is why the previous title is carried
     * on the target instead of being recomputed from anything at write time.
     *
     * @param  array<mixed>  $payload
     */
    private function retitledFrom(string $eventType, array $payload): ?string
    {
        if (! in_array($eventType, self::qualify('issues.', self::COORD_CARD_RETITLE_ACTIONS), true)) {
            return null;
        }

        return TitleChangeEvidence::previousTitle($payload);
    }

    /**
     * The card adoption key `sid` (DL-198) — byte-exact to the reconcile's Python
     * `_stable_id` recognized-prefix branch: an anchored, case-insensitive `[PREFIX]`
     * at the START of the trimmed title (`PREFIX ∈ {BRIEF, ANNOUNCE, QUERY, REVIEW,
     * TASK}`), emitting `"<PREFIX_UPPER>-<num>"` (un-padded). NO trailing boundary —
     * `[QUERY]x` matches → `QUERY-<num>` (the reconcile does too; a `(?=\s|$)` guard
     * would make PHP MORE restrictive and orphan a card the reconcile creates).
     * `trim()` approximates Python's `.strip()` (ASCII whitespace; the Unicode-ws / NUL
     * edge cases where they differ are unreachable in a deliverable GitHub issue title,
     * and the reachable direction fails safe — the reconcile backstops). Un-prefixed /
     * PROPOSAL / unrecognized → null → NOT carded (the create-set equals the reconcile's
     * own-prefix set, so a carded issue is always one the periodic pass backstops).
     */
    private function stableId(string $title, int $num): ?string
    {
        if (preg_match('/^\[(BRIEF|ANNOUNCE|QUERY|REVIEW|TASK)\]/i', trim($title), $m) === 1) {
            return strtoupper($m[1]).'-'.$num;
        }

        return null;
    }

    /**
     * The `type:` tag value — a port of the reconcile's `_itype` (coord.kanban_common
     * reference): an UNANCHORED, priority-ordered substring scan (`[BRIEF]` >
     * `[ANNOUNCE]` > `[QUERY]` > `[REVIEW]`, else `task`), deliberately distinct from the
     * ANCHORED first-prefix {@see stableId} uses for the adoption key. They diverge on a
     * multi-bracket title (`[REVIEW] of [BRIEF]` → sid `REVIEW-N`, itype `brief`) —
     * matching the reconcile's own divergence so its next pass does not update-churn the
     * `type:` tag / `priority`. (The adoption key stays exact either way.)
     *
     * NOT byte-exact, and the gap is one member: the reconcile derives its map from
     * `COORD_PREFIXES`, which also carries `PROPOSAL`, so `[PROPOSAL] …` is `proposal`
     * there and `task` here. Unreachable under the default `issue_population: prefixed`
     * (a `[PROPOSAL]` has no sid and is not carded at all); under `all` it is reachable
     * and the two movers would write different `type:` values for that one prefix. Do not
     * restate this port as byte-exact — card#6371 found the claim restated in two other
     * places, DL-198 in `CLAUDE_DECISIONS.md` and the v0.55.0 `docs/CHANGELOG.md` entry
     * for #281; both now carry a bracketed correction in place (history is not rewritten).
     */
    private function coordItype(string $title): string
    {
        $upper = strtoupper($title);
        foreach (['BRIEF' => 'brief', 'ANNOUNCE' => 'announce', 'QUERY' => 'query', 'REVIEW' => 'review'] as $bracket => $mapped) {
            if (str_contains($upper, "[{$bracket}]")) {
                return $mapped;
            }
        }

        return 'task';
    }

    // =====================================================================
    // Shared mechanics
    // =====================================================================

    /**
     * Map the event family to a normalized subject, or null if not a handled
     * "new coordination message" event.
     *
     * `authored_by_actor` is derived HERE, from the same `$prefix`/`$action` pair
     * that selects the subject, so it cannot drift from the event it describes: it
     * is true iff this action created the returned `body` ({@see AUTHORING_ACTIONS}),
     * which is what makes the event's actor its author. {@see attribute()} is its
     * only reader.
     *
     * @param  array<mixed>  $payload
     * @return array{kind:string,number:int|string,title:string,body:string,url:string,authored_by_actor:bool,comment_id?:int|string|null,comment_created_at?:string|null}|null
     */
    private function subject(string $eventType, array $payload, ClassifierConfig $cfg): ?array
    {
        // Per-install allow-list extension: `coord_extra_actions: { pull_request:
        // [synchronize] }` surfaces additional actions beyond the fail-safe default.
        // An unlisted action still returns null — a new GitHub action never
        // auto-surfaces (allow-list, not deny-list).
        $extra = $cfg->stringListMap('coord_extra_actions');
        foreach (self::HANDLED as $prefix => $actions) {
            if (! str_starts_with($eventType, $prefix)) {
                continue;
            }
            $action = substr($eventType, strlen($prefix));
            $allowed = array_merge($actions, $extra[rtrim($prefix, '.')] ?? []);
            if (! in_array($action, $allowed, true)) {
                return null;
            }
            $authoredByActor = $action === self::AUTHORING_ACTIONS[$prefix];

            if ($prefix === 'issue_comment.') {
                $comment = $payload['comment'] ?? null;
                $issue = $payload['issue'] ?? null;
                if (! is_array($comment) || ! is_array($issue)) {
                    return null;
                }

                return [
                    'kind' => 'comment',
                    'number' => $issue['number'] ?? '',
                    'title' => (string) ($issue['title'] ?? ''),
                    'body' => (string) ($comment['body'] ?? ''),
                    'url' => (string) ($comment['html_url'] ?? ''),
                    'authored_by_actor' => $authoredByActor,
                    'comment_id' => $comment['id'] ?? null,
                    'comment_created_at' => isset($comment['created_at']) ? (string) $comment['created_at'] : null,
                ];
            }

            $key = $prefix === 'pull_request.' ? 'pull_request' : 'issue';
            $obj = $payload[$key] ?? null;
            if (! is_array($obj)) {
                return null;
            }

            return [
                'kind' => $key === 'pull_request' ? 'pr' : 'issue',
                'number' => $obj['number'] ?? ($payload['number'] ?? ''),
                'title' => (string) ($obj['title'] ?? ''),
                'body' => (string) ($obj['body'] ?? ''),
                'url' => (string) ($obj['html_url'] ?? ''),
                'authored_by_actor' => $authoredByActor,
            ];
        }

        return null;
    }

    /**
     * The parent issue's / PR's labels, lowercased.
     *
     * @param  array<mixed>  $payload
     * @return list<string>
     */
    private function labels(string $eventType, array $payload): array
    {
        $container = str_starts_with($eventType, 'pull_request.')
            ? ($payload['pull_request'] ?? [])
            : ($payload['issue'] ?? []);
        $labels = is_array($container) ? ($container['labels'] ?? []) : [];

        $out = [];
        if (is_array($labels)) {
            foreach ($labels as $label) {
                $name = is_array($label) ? ($label['name'] ?? null) : null;
                if (is_string($name) && $name !== '') {
                    $out[] = strtolower($name);
                }
            }
        }

        return $out;
    }

    /**
     * The three attribution facts a shared-identity coordination event supports.
     * Pre-DL-252 this method returned ONE value that was all three at once, and
     * placing it in an `Actor` made every bodyless action report its thread's
     * opener as the agent that acted (roundtable #209 — a seat read one such
     * summary and posted the wrong agent as fact).
     *
     * `actor` — WHO PERFORMED THIS EVENT as RECOVERED FROM THE EVENT'S OWN
     * CONTENT, or null. Null has two causes, and the caller tells them apart by
     * reading `$actor->name`: either the event carries no evidence of who acted
     * (the case below), or the registry ALREADY named the actor — a distinct,
     * non-shared upstream account — so there is nothing to recover and the
     * caller keeps that name, which reports `resolved` on ANY action, authoring
     * or not. Evidence this method reads, in precedence order:
     *   (a) `scope_author_map[scope]` — one agent does everything on that repo, so
     *       it names the actor of ANY action there, and it is the only resolver for
     *       a LABEL-LESS impl event;
     *   (b) the `from:<agent>` label — ONLY on the action that OPENED the labelled
     *       subject. The label freezes at thread-open (DL-035), so on every later
     *       action it names the opener, who need not be the actor;
     *   (c) the body `FROM:` line — ONLY on the action that WROTE that body (an
     *       opened issue/PR, a created comment); on any other action the body is
     *       older text somebody else wrote.
     * Both gates are {@see AUTHORING_ACTIONS} via `$actorAuthoredSubject`. Null is
     * NOT "not implemented": under a shared upstream identity (DL-002) the webhook
     * `sender` is one account for every agent, so on those actions the true actor
     * is unrecoverable and the honest report is that nobody may be named.
     *
     * `thread_author` — WHOSE SUBJECT THIS IS: the frozen `from:` label, else — for
     * an issue/PR, whose body IS the opening post — that body's `FROM:` line. A
     * comment's body names the COMMENTER, so it is deliberately not a fallback
     * here. A real datum; never evidence of who acted on a later event.
     *
     * `actor` IS ALSO THE ECHO INPUT (DL-253). It is what the caller hands to
     * `ClassifyResult::reattributedActor`, on which the dispatcher re-runs the
     * per-agent echo check and DROPS the dispatch (DL-005) — and a drop is a claim
     * that THIS AGENT WROTE THIS EVENT, which is exactly what `actor` means and
     * what `thread_author` does not. Until DL-253 a third value unioned the two, so
     * on a thread the serving agent had opened a COUNTERPARTY's bodyless action was
     * suppressed as that agent's own write and never delivered. Null therefore
     * DELIVERS: under a shared identity a bodyless event carries no evidence of who
     * acted, and the honest disposition of "cannot tell" is to deliver, since the
     * alternative silently drops other people's events. `thread_author` MUST NOT be
     * fed to an echo check — that is the defect, not a fallback.
     *
     * @param  list<string>  $labels
     * @return array{actor: ?Actor, thread_author: ?string}
     */
    private function attribute(Actor $actor, string $scopeId, array $labels, string $body, bool $subjectIsComment, bool $actorAuthoredSubject, ClassifierConfig $cfg): array
    {
        $fromLabel = $this->fromLabel($labels);
        $fromBody = $this->fromBodyLine($body);
        $threadAuthor = $fromLabel ?? ($subjectIsComment ? null : $fromBody);

        if ($actor->name !== null) {
            // A distinct account: the registry named the actor and the pre-classify
            // echo gate already acted on it — there is nothing to recover.
            return ['actor' => null, 'thread_author' => $threadAuthor];
        }

        $mapped = $this->scopeAuthor($cfg, $scopeId);

        $actorEvidence = null;
        if ($actorAuthoredSubject) {
            $actorEvidence = ($subjectIsComment ? null : $fromLabel) ?? $fromBody;
        }

        return [
            'actor' => $this->named($actor, $mapped ?? $actorEvidence),
            'thread_author' => $threadAuthor,
        ];
    }

    /**
     * The agent a `scope_author_map` entry declares as the sole author on `$scopeId`, or null. The
     * map's keys are lowercased at parse ({@see ClassifierConfig}), so the lookup lowercases too —
     * in ONE place, because two readers apply it now: this classifier's own attribution and the
     * install-level read {@see installExempts} makes over every subscribed agent's map.
     */
    private function scopeAuthor(ClassifierConfig $cfg, string $scopeId): ?string
    {
        return $cfg->scopeAuthorMap[strtolower($scopeId)] ?? null;
    }

    /**
     * The first `from:<agent>` label's agent, or null (a bare `from:` names nobody).
     * Labels arrive lowercased from {@see labels()}.
     *
     * @param  list<string>  $labels
     */
    private function fromLabel(array $labels): ?string
    {
        foreach ($labels as $label) {
            if (str_starts_with($label, 'from:')) {
                $name = substr($label, 5);

                return $name === '' ? null : $name;
            }
        }

        return null;
    }

    /** The first body `FROM:` line's agent, lowercased, or null. */
    private function fromBodyLine(string $body): ?string
    {
        return preg_match('/^\s*FROM:\s*(\S+)/mi', $body, $m) === 1
            ? strtolower($m[1])
            : null;
    }

    /**
     * A recovered name as a shared-identity Actor; a name nobody supplied is no
     * Actor. The pre-DL-252 empty-string guard here is gone rather than carried
     * forward: every input is non-empty-or-null at its own source — `scope_author_map`
     * values are refused empty at config parse ({@see ClassifierConfig}), {@see fromLabel}
     * maps a bare `from:` to null, and {@see fromBodyLine}'s `\S+` cannot match empty.
     */
    private function named(Actor $actor, ?string $name): ?Actor
    {
        return $name === null ? null : new Actor(id: $actor->id, name: $name, isKnownAgent: true);
    }

    /**
     * @param  list<string>  $labels
     * @return list<string>
     */
    private function addressees(array $labels): array
    {
        $to = [];
        foreach ($labels as $label) {
            if (str_starts_with($label, 'to:')) {
                $to[] = substr($label, 3);
            }
        }

        return $to;
    }

    /**
     * The human display name for whoever ACTED: the recovered agent name when a
     * shared identity resolved one, else the actor's own name/id, else '?'. Never
     * null — so a caller with nothing to name still renders something, which is
     * exactly why a caller that must not IMPLY an actor cannot use this (DL-252).
     */
    private function displayName(?Actor $acting, Actor $actor): string
    {
        if ($acting !== null && $acting->name !== null) {
            return $acting->name;
        }

        return $actor->name ?? $actor->id ?? '?';
    }

    /**
     * Whether a subject title matches any `drop_title_all_of` group — it contains
     * every (case-insensitive) substring of that group. Empty config ⇒ false (no
     * subject is dropped). Substrings are pre-lowercased by the accessor.
     */
    private function titleMatchesDropGroup(string $title, ClassifierConfig $cfg): bool
    {
        $haystack = strtolower($title);
        foreach ($cfg->stringGroups('drop_title_all_of') as $group) {
            $matchesAll = true;
            foreach ($group as $needle) {
                if (! str_contains($haystack, $needle)) {
                    $matchesAll = false;
                    break;
                }
            }
            if ($matchesAll) {
                return true;
            }
        }

        return false;
    }
}
