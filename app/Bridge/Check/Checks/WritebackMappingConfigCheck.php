<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\Check;
use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Silence;
use App\Bridge\Support\CoordConfigPath;
use App\Bridge\Support\Finding;
use App\Bridge\Writeback\CoordConfigTerminals;
use App\Bridge\Writeback\PrOutcome;
use App\Bridge\Writeback\WritebackLeg;
use App\Bridge\Writeback\WritebackMapping;

/**
 * Every per-mapping writeback assertion that needs NO board read, migrated out of
 * `CheckCommand::handle()` (DL-242 stage 3a).
 *
 * All the WARNING legs fire on a HALF-CONFIGURED INSTALL — the state where the writeback
 * client cannot be constructed at all — which is both why they are separated from the
 * probe plane and why they matter most: every condition there makes some writeback leg
 * silently INERT, and an inert leg produces no error, no retry, and no card movement.
 *
 * TWO LEGS ARE NOT OF THAT FAMILY and are here deliberately — the mention-vs-closure line
 * (card#7348 / DL-305) and the lane-model-without-the-relane-family line (card#8290). Both
 * speak about a mapping that is entirely CORRECT, both are `ok` rather than `warn` for that
 * reason, and both sit with the others because this is the check that walks the mappings at
 * setup time and because what they report — that a merge move now needs an explicit closing
 * form; that a second, opt-in family exists which closes a race the lane model leaves open —
 * is a property of the CODE the operator is running, which their `writeback.json` cannot
 * tell them however carefully they read it. Their own comments at the sites carry the rest.
 * ⛔ A THIRD SUCH LEG IS NOT AUTOMATICALLY WELCOME: what earns the severity is that the fact
 * is unobtainable from the operator's own config, not that it is interesting.
 *
 * ONE CHECK, NOT ONE PER LEG, BECAUSE OUTPUT ORDER IS THE CONTRACT. The inline code
 * iterates mappings on the OUTSIDE and legs on the inside, so a per-leg decomposition
 * would have to iterate mappings once per leg and would emit all repos' orphan warnings
 * before any repo's DL-160 warning. On a single-mapping install the two orders coincide;
 * on a multi-mapping one they differ, which is exactly the install this check is for.
 * Stage 8's inventory keys on the check id, so the grouping costs granularity there —
 * accepted deliberately over reordering operator-visible output.
 *
 * NO LEG HERE CAN THROW: `stageFor()` is a pure array read, and
 * {@see CoordConfigTerminals::load} returns null for every
 * absent/unreadable/malformed input rather than raising. That is what lets this check
 * yield incrementally across many mappings without the caller's fail-soft envelope being
 * able to swallow findings it had already produced.
 */
final class WritebackMappingConfigCheck implements Check
{
    private const CREATE_DOC = 'docs/writeback.md § Optional: real-time coordination issue → card (DL-198)';

    public function id(): string
    {
        return 'writeback.mapping_config';
    }

    /**
     * @return iterable<Finding|Silence>
     */
    public function run(CheckContext $ctx): iterable
    {
        $writeback = $ctx->writeback;
        if ($writeback === null || $writeback->mappings === []) {
            yield Silence::because('there is no writeback config or it maps no repo, so there is no mapping whose keys could disagree with each other');

            return;
        }

        foreach ($writeback->mappings as $repo => $mapping) {
            // The scope maps are keyed by repo IDENTITY, not by spelling (DL-293) — an
            // agent YAML and writeback.json can name one repo two ways, and a raw compare
            // would call the mapping ORPHANED on an install whose writeback works.
            // `$repo` itself keeps its configured spelling in every message: it is what
            // the operator can find in their own file.
            $repo = (string) $repo;
            $scope = CheckContext::canonicalScope($repo);
            yield from $this->orphan($repo, $scope, $mapping, $ctx);
            yield from $this->scopeSpelling($repo, $scope, $ctx);
            yield from $this->startedTrigger($repo, $mapping);
            yield from $this->revival($repo, $mapping);
            yield from $this->createdCardEcho($repo, $mapping, $writeback->identityId);
            yield from $this->issuePopulation($repo, $mapping);
            yield from $this->moveFamily($repo, $scope, $mapping, $ctx);
            yield from $this->createFamily($repo, $scope, $mapping, $ctx);
            yield from $this->relaneFamily($repo, $scope, $mapping, $ctx);
            yield from $this->promoteOnRelease($repo, $mapping);
            yield from $this->mergeSemantics($repo, $mapping);
        }

        yield Silence::because('no mapping maps a merge outcome on any board it declares — neither its own `stages` nor any `boards.<id>` entry — (so the mention-vs-closure line has nothing to describe), every mapping has a subscribed writeback-emitting classifier spelled as the mapping spells it and a subscribed driver for every leg it configures, and no half-configured optional leg — each of the WARNING legs above speaks only when a key is set without the key it needs, when a coord-card family is enabled without the mapping keys that family reads, or when two files spell one repo two ways');
    }

    /**
     * #2162: a writeback.json mapping is INERT unless some agent runs a
     * writeback-emitting classifier subscribed to its github scope. INDEPENDENT
     * of the board probe in the sibling slot — it must fire even when the
     * writeback client can't be constructed (no token / base URL), which is
     * exactly the half-configured install where an orphan is most likely.
     *
     * @return iterable<Finding>
     */
    private function orphan(string $repo, string $scope, WritebackMapping $mapping, CheckContext $ctx): iterable
    {
        if (! isset($ctx->writebackEmittingScopes[$scope])) {
            // card#5698: the map is accumulated only by agents that got past both
            // per-agent aborts, so on a run where one did not, ORPHANED and "the agent
            // that drives it was never read" are the same value. Naming the orphan
            // there sends the operator to add an agent for a fault a line above already
            // attributed to the agent they have.
            if ($ctx->agentScopeCoverage->mayCover($scope)) {
                yield Finding::unvalidated("writeback: could NOT determine whether the mapping for {$repo} is orphaned — ".$ctx->agentScopeCoverage->gapClause($scope))
                    ->withDetail("an agent this run never finished reading could be the one running a writeback-emitting classifier (App\\Bridge\\Contracts\\EmitsWritebackReactions) on github:{$repo}; until it is read, this says nothing about whether the mapping is inert");
            } else {
                yield Finding::warn("writeback: mapping for {$repo} is ORPHANED — no agent runs a writeback-emitting classifier subscribed to github:{$repo}, so the mapping is inert (no card will ever move)")
                    ->withRemedy("subscribe an agent to github:{$repo} with a classifier that implements App\\Bridge\\Contracts\\EmitsWritebackReactions (shipped: ".implode(', ', array_map(
                        fn (WritebackLeg $leg): string => "{$leg->shippedDriver()} for the {$leg->label()}",
                        WritebackLeg::cases(),
                    )).'), then re-run bridge:check');
            }
        } else {
            yield from $this->undrivenLegs($repo, $scope, $mapping, $ctx);
        }
    }

    /**
     * ⛔ card#7124 review — THE SPELLING SPLIT, and the reason canonicalizing the
     * compare in {@see self::orphan()} is not the whole answer. The writeback matches a repo by
     * IDENTITY since DL-293; the DISPATCHER does not. `SubscriptionRegistry::
     * subscribedTo` compares `$sub->scopeId === $scopeId` raw against the
     * delivery's scope, so an agent subscribed as `pupfuzz/x` receives NOTHING for
     * a delivery spelled `PupFuzz/x` — no dispatch, no log, no alert. Left
     * unreported, that canonicalization would have turned that install's
     * ORPHANED warn into SILENCE: every delivery reaching no agent at all, and
     * `bridge:check` exiting 0 (the DL-265 shape — a leg that examined nothing
     * stops reporting `ok`, re-minted by the fix meant to close a silent-failure
     * class).
     *
     * Strictly MORE informative than the ORPHANED warn it replaces here: that one
     * said "add an agent" for an install that HAS one. This names both spellings
     * and the layer that still splits them. It is scoped to a genuine divergence —
     * same repo, different spelling — so an install whose two files agree stays
     * quiet, which is every install that has not hit this.
     *
     * @return iterable<Finding>
     */
    private function scopeSpelling(string $repo, string $scope, CheckContext $ctx): iterable
    {
        $divergent = array_values(array_unique(array_filter(
            $ctx->githubScopeSpellings[$scope] ?? [],
            fn (string $spelling): bool => $spelling !== $repo,
        )));
        if ($divergent !== []) {
            yield Finding::warn("writeback: github scope SPELLING SPLIT for {$repo} — writeback.json keys it \"{$repo}\" while an agent subscribes to \"".implode('", "', $divergent).'", so a delivery spelled any other way than its subscription reaches NO agent, with no log, no finding and no alert')
                ->withRemedy('spell the agent YAML `scopes:` entry and the writeback.json mapping key the same way GitHub sends the repo (`repository.full_name`), then re-run bridge:check')
                ->withDetail('same repo; GitHub owner/repo is case-insensitive. The WRITEBACK matches these as one repo (DL-293), but the DISPATCHER does not: it matches a subscription by EXACT spelling, so a delivery is dispatched only when its `repository.full_name` matches the SUBSCRIPTION byte-for-byte');
        }
    }

    /**
     * #2652: the DL-160 branch-create `started` trigger is fail-closed — it needs
     * BOTH `stages.started` AND `started_from_stages`. With exactly one set the
     * move is silently INERT (the `stages.started`-only half is refused for lack
     * of a promote-from set; the `started_from_stages`-only half has no `started`
     * outcome to fire). Asked of EVERY declared board (card#9850 / DL-404): an added
     * board's `started` move promotes only from that board's OWN set, so it is inert
     * on exactly the same terms, and is named by its own `boards.<id>` keys. The
     * mapped board is the first element and keeps its keys and message unchanged.
     *
     * @return iterable<Finding>
     */
    private function startedTrigger(string $repo, WritebackMapping $mapping): iterable
    {
        foreach ($mapping->perDeclaredBoard() as $declared) {
            $keys = $declared->isOnAdditionalDeclaredBoard()
                ? ['stage' => "boards.{$declared->boardId}.started", 'from' => "boards.{$declared->boardId}.started_from_stages"]
                : ['stage' => 'stages.started', 'from' => 'started_from_stages'];
            $hasStartedStage = $declared->stageFor('started') !== null;
            $hasStartedFrom = $declared->startedFromStages !== null && $declared->startedFromStages !== [];
            if ($hasStartedStage !== $hasStartedFrom) {
                $present = $hasStartedStage ? $keys['stage'] : $keys['from'];
                $missing = $hasStartedStage ? $keys['from'] : $keys['stage'];
                yield Finding::warn("writeback: mapping for {$repo} sets {$present} but not {$missing}, so the branch-create `started` trigger (DL-160) is silently INERT (never fires)")
                    ->withRemedy("set {$missing} in that mapping (the trigger needs BOTH), then re-run bridge:check");
            }
        }
    }

    /**
     * DL-195: Won't-Do-revival needs BOTH stages.opened (the revive-to target)
     * AND stages.closed_unmerged (the abandon stage the revival is scoped from).
     * With revive_on_reopen on but either missing, a reopened PR's revival is
     * silently INERT. Asked of EVERY declared board (card#9850 r3), through the same
     * loop and key naming as {@see self::startedTrigger()}: a narrowed `reopened` move revives
     * from THAT board's own abandon stage to THAT board's own `opened`. ONE ASYMMETRY,
     * deliberate: an ADDED board that maps NEITHER half takes no part in the
     * close/reopen cycle (no close ever parked one of its cards), so there is nothing
     * for a reopen to fail to revive and it is not accused; the mapped board — whose
     * keys `revive_on_reopen` was written against — keeps its unconditional rule.
     *
     * @return iterable<Finding>
     */
    private function revival(string $repo, WritebackMapping $mapping): iterable
    {
        if ($mapping->reviveOnReopen) {
            foreach ($mapping->perDeclaredBoard() as $declared) {
                $prefix = $declared->isOnAdditionalDeclaredBoard() ? "boards.{$declared->boardId}" : 'stages';
                $missingRevive = [];
                if ($declared->stageFor('opened') === null) {
                    $missingRevive[] = "{$prefix}.opened";
                }
                if ($declared->stageFor(PrOutcome::CLOSED_UNMERGED) === null) {
                    $missingRevive[] = "{$prefix}.closed_unmerged";
                }
                if ($missingRevive === [] || (count($missingRevive) === 2 && $declared->isOnAdditionalDeclaredBoard())) {
                    continue;
                }
                $missingKeys = implode(' / ', $missingRevive);
                yield Finding::warn("writeback: mapping for {$repo} sets revive_on_reopen but not {$missingKeys}, so Won't-Do-revival (DL-195) is silently INERT")
                    ->withRemedy("set {$missingKeys} in that mapping, then re-run bridge:check")
                    ->withDetail("the revival needs BOTH {$prefix}.opened (revive-to) and {$prefix}.closed_unmerged (abandon stage)");
            }
        }
    }

    /**
     * DL-198: a created coord card's task.created webhook would echo back to the
     * bridge; only the global-echo gate (identity_id) stops it from self-waking a
     * kanban-triage session. With no identity_id that guard is absent — surface
     * the concrete hazard, which the generic no-identity_id warn does not name.
     *
     * @return iterable<Finding>
     */
    private function createdCardEcho(string $repo, WritebackMapping $mapping, ?int $identityId): iterable
    {
        if ($mapping->createCoordCards && $identityId === null) {
            yield Finding::warn("writeback: mapping for {$repo} sets create_coord_cards but writeback.json has no identity_id, so a created coord card's task.created webhook echoes back and could self-wake a kanban-triage session")
                ->withRemedy('set identity_id (the "writeback.json: no identity_id" WARN line says how)')
                ->withDetail('the global-echo gate, which identity_id switches on, is the sole guard');
        }
    }

    /**
     * #4553: under population=all the bridge is the SOLE real-time mover for the
     * NON-PREFIXED coord-issue set — the prefix/tag-keyed reconcile ignores those
     * issues, so unless the consumer extends its reconcile to correlate them by
     * github_issue by-ref, a bridge-missed non-prefixed event self-heals NOWHERE.
     * Gated on create OR move — the move leg (create off) also correlates
     * non-prefixed cards by-ref, so it carries the same backstop stake.
     *
     * @return iterable<Finding>
     */
    private function issuePopulation(string $repo, WritebackMapping $mapping): iterable
    {
        if (($mapping->createCoordCards || $mapping->moveCoordCards) && $mapping->issuePopulation === WritebackMapping::POPULATION_ALL) {
            yield Finding::warn("writeback: issue_population=all for {$repo} — the bridge is the SOLE real-time mover for NON-PREFIXED coord issues, so a non-prefixed event it misses has NO backstop unless the consumer's reconcile correlates those issues too")
                ->withRemedy("make sure the consumer's reconcile is extended to correlate non-prefixed issues by github_issue by-ref")
                ->withDetail('the prefix/tag-keyed reconcile does not card them. Prefixed issues remain backstopped via the shared id: tag');
            // by-ref correlation is only correct in `ref` mode — scan mode does a bare
            // issue-number match with NO repo/source disambiguation, so on a multi-repo
            // board it correlates the wrong repo's issue #N.
            if (config('bridge.writeback.correlation') !== 'ref') {
                yield Finding::warn("writeback: issue_population=all for {$repo} but BRIDGE_WRITEBACK_CORRELATION is not `ref`, so on a multi-repo board the github_issue correlation can correlate the wrong repo's issue #N")
                    ->withRemedy(WritebackByRefCheck::switchToRefRemedy())
                    ->withDetail('the by-ref correlation degrades to a bare issue-number scan with NO repo disambiguation');
            }
            yield from $this->issuePopulationAgreement($repo, $mapping);
        }
    }

    /**
     * DL-204 (#4357): the move leg fires only where BOTH gates are on — the
     * coord-card-move family (gate 1) AND the mapping's move_coord_cards (gate 2,
     * a guarded fleet default: on where coord_card_terminal_stage_id is present).
     * An install that enabled the family but never set the terminal gets
     * issues.closed/reopened classified with NO card move — silent-inert. Scoped
     * to family-enabled scopes so a pure PR-writeback mapping stays quiet.
     *
     * @return iterable<Finding>
     */
    private function moveFamily(string $repo, string $scope, WritebackMapping $mapping, CheckContext $ctx): iterable
    {
        if (isset($ctx->coordCardMoveScopes[$scope]) && $mapping->coordCardTerminalStageId === null) {
            yield Finding::warn("writeback: github:{$repo} enables the coord-card-move family but its writeback mapping has no coord_card_terminal_stage_id, so the real-time coord-issue close/reopen → card move (DL-200) is INERT")
                ->withRemedy('set coord_card_terminal_stage_id in that mapping (with coord_card_stage_id, without which the config does not load), or '.self::dropFamily('coord-card-move').'; then re-run bridge:check')
                ->withDetail('issues.closed/reopened are classified but no card moves. The fleet default (DL-204) activates the leg where the key is present, unless the mapping sets move_coord_cards to false');
        }
        // NO card#5698 DISCLOSURE ON THE ARM ABOVE, and the omission is a ruling rather
        // than an oversight (the sibling arm below and `WritebackBoardStateCheck`'s
        // gate both carry one). It is a map-fed leg that asserts NOTHING when the scope
        // is absent — EVERY arm below whose map term is a POSITIVE is of that shape and
        // inherits this ruling. NO COUNT AND NO LIST IS STATED for that set: the criterion
        // above re-derives it, which a naming does not. The map-fed legs here
        // have grown twice since this paragraph was written (card#6393, card#8292), and
        // a number in a comment is a second copy of a list nothing re-derives. The arm
        // is scoped to family-enabled scopes precisely so a pure PR-writeback mapping
        // stays quiet, so an unread agent costs it no false claim — only the same
        // silence it already keeps for every install that does not use coord cards. A
        // disclosure here would print on EVERY mapping of every run with an unreadable
        // agent config, including the majority that carry no coord-card config at all.
        // That is the silent-LEG class (DL-251 stage 10), whose members answered nothing
        // while their siblings answered; this arm has no answering sibling.
        // DL-204 MIRROR: the other silent-inert direction. Gate 2 on but gate 1 off —
        // the handler-side gate is on, but the classifier never emits a move to hand
        // it. This is the DL-204 adoption path ("set the terminal, no flag needed")
        // dying when the operator sets the terminal but never enables the family.
        if ($mapping->moveCoordCards && ! isset($ctx->coordCardMoveScopes[$scope]) && $ctx->agentScopeCoverage->mayCover($scope)) {
            // card#5698: same map, opposite direction. "No agent enables the family" is
            // the accusation, and an unread agent is indistinguishable from an absent
            // one — so the operator would be sent to edit a families list that may
            // already be correct in the config that failed to load.
            yield Finding::unvalidated("writeback: could NOT determine whether any agent enables the coord-card-move family on github:{$repo} — ".$ctx->agentScopeCoverage->gapClause($scope))
                ->withDetail('this mapping has coord_card_terminal_stage_id set (the move leg is on), so if none does, the leg cannot fire');
        } elseif ($mapping->moveCoordCards && ! isset($ctx->coordCardMoveScopes[$scope])) {
            yield Finding::warn("writeback: github:{$repo} has coord_card_terminal_stage_id set but no agent enables the coord-card-move family on that scope, so the move leg cannot fire (nothing classifies issues.closed/reopened into a move)")
                ->withRemedy(self::addFamily('coord-card-move').', or set move_coord_cards to false in the mapping'.self::withUnreadLanes($mapping, $mapping->createCoordCards).' to disable the move leg; then re-run bridge:check')
                ->withDetail('the move leg is on explicitly (move_coord_cards) or by the DL-204 default, which coord_card_terminal_stage_id switches on');
        }
    }

    /**
     * card#8292: the DL-204 mirror one family EARLIER — `create_coord_cards` set
     * (gate 2) while no agent enables coord-card-create (gate 1). The classifier
     * dispatches on the family before it ever reads the mapping, so this install
     * classifies nothing: issues.opened/reopened are delivered, the create family
     * never runs, and no coordination issue on the repo is carded in real time.
     *
     * ⚠ A `warn`, WHERE ITS TWO NEIGHBOURS ARE `ok`, AND THE DIFFERENCE IS THE WHOLE
     * POINT — read this before copying either shape. card#8290's lane-model line
     * below and the card#7348 / DL-305 line in {@see self::mergeSemantics()} are `ok` because
     * NOTHING THE OPERATOR CONFIGURED IS DEAD there: a lane model with no relane
     * family is a valid, fully-firing install that merely cannot learn from its own
     * `writeback.json` that a second opt-in family exists. Here a leg the operator
     * explicitly turned on is INERT, which is exactly the condition this check's
     * WARNING family is defined by (see the class docblock), so a warn accuses
     * nothing correct. The severity follows the deadness of the leg, never the
     * interestingness of the fact.
     *
     * NOT gated on `issue_population`: both populations are carded by this family
     * and by nothing else in the bridge, so the leg is equally dead under either.
     *
     * @return iterable<Finding>
     */
    private function createFamily(string $repo, string $scope, WritebackMapping $mapping, CheckContext $ctx): iterable
    {
        if ($mapping->createCoordCards && ! isset($ctx->coordCardCreateScopes[$scope])) {
            // card#5698, and the same limb as the DL-204 mirror above: "no agent enables
            // the family" IS the accusation, so an agent this run never finished reading
            // is indistinguishable from an absent one and the operator would be sent to
            // edit a families list that may already be correct in the config that failed
            // to load. A disclosure, therefore, and deliberately carrying no remediation.
            if ($ctx->agentScopeCoverage->mayCover($scope)) {
                yield Finding::unvalidated("writeback: could NOT determine whether any agent enables the coord-card-create family on github:{$repo} — ".$ctx->agentScopeCoverage->gapClause($scope))
                    ->withDetail('this mapping sets create_coord_cards, so if none does, no coordination issue on this repo is ever carded in real time');
            } else {
                yield Finding::warn("writeback: github:{$repo} sets create_coord_cards but no agent enables the coord-card-create family on that scope, so the real-time coordination issue → card create (DL-198) is INERT and no card is ever created")
                    ->withRemedy(self::addFamily('coord-card-create').', or remove create_coord_cards from the mapping'.self::withUnreadLanes($mapping, $mapping->moveCoordCards).' if the create leg is not wanted; then re-run bridge:check. See '.self::CREATE_DOC)
                    ->withDetail('issues.opened/reopened arrive and nothing is classified. Where a periodic reconcile runs it still backstops the PREFIXED set (not in real time), and under issue_population=all the non-prefixed set is carded by nothing at all');
            }
        }
        // card#8305: the create family's OTHER silent-inert direction, and the cell the
        // gate1/gate2 matrix was missing — gate 1 ON (an agent enables coord-card-create
        // on this scope) with gate 2 OFF (the mapping does not set create_coord_cards).
        // The family runs and `CoordCardFamilies::create()` then returns null at its
        // own mapping gate, so issues.opened/reopened are delivered, the family
        // classifies nothing, and no coordination issue on this
        // repo is carded in real time. Its two neighbours already report the same
        // deadness from the opposite side (the mirror above; the DL-204 pair for the
        // move family), which is why the asymmetry was an omission and not a ruling.
        //
        // ⚠ IT CAN ACCUSE A MULTI-SCOPE AGENT'S OTHER REPOS, and that exposure is not
        // new here: `classifier.config.families` is per AGENT, so an agent serving two
        // repos enables the family on BOTH, and a mapping that deliberately cards no
        // coord issues draws this line. The DL-204 arm above carries exactly that and
        // its ruling settled it — the remediation names the scope, so an operator who
        // wants the leg off on one repo is told which config says so.
        //
        // NO card#5698 DISCLOSURE, INHERITED BY NAME from the DL-204 arm's ruling above
        // rather than re-argued: this is a map-fed leg whose map term is a POSITIVE, so
        // an unread agent cannot make it speak — it can only leave it SILENT, which is
        // the same silence it keeps for every install that does not enable the family.
        // Both terms of a line it does print are established facts: the family is in a
        // config this run read to completion, and `create_coord_cards` is absent from a
        // `writeback.json` that parsed. A disclosure here would need a NEGATIVE map read
        // it does not perform, and would print on every mapping that does not card coord
        // issues — the majority — on any run with one unreadable agent config.
        if (isset($ctx->coordCardCreateScopes[$scope]) && ! $mapping->createCoordCards) {
            yield Finding::warn("writeback: github:{$repo} enables the coord-card-create family but its writeback mapping does not set create_coord_cards, so the real-time coordination issue → card create (DL-198) is INERT")
                ->withRemedy('set create_coord_cards (with coord_card_stage_id, without which the config does not load), or '.self::dropFamily('coord-card-create').'; then re-run bridge:check. See '.self::CREATE_DOC)
                ->withDetail('issues.opened/reopened are delivered, the create family returns at its own mapping gate, and no coordination issue on this repo is ever carded in real time');
        }
    }

    /**
     * card#6393: the coord-card-relane family's silent-inert shape, the DL-204 pair
     * above one family over. The relane leg needs gate 1 (the family) AND BOTH keys
     * of gate 2 — `move_coord_cards` (a relane IS the bridge moving a coord card)
     * and a `coord_card_lane_stage_ids` lane model to move it INTO. With either
     * missing the classifier emits nothing at all, so this install is silent in a
     * way none of the legs above reports: no config error (a lane-less mapping is
     * valid for every other leg), no board write, and nothing even classified.
     * Missing keys are collected rather than reported one per run (the DL-195 shape)
     * — an operator who set neither should be told so once.
     *
     * @return iterable<Finding>
     */
    private function relaneFamily(string $repo, string $scope, WritebackMapping $mapping, CheckContext $ctx): iterable
    {
        if (isset($ctx->coordCardRelaneScopes[$scope])) {
            $missingRelane = [];
            if (! $mapping->moveCoordCards) {
                $missingRelane[] = 'move_coord_cards';
            }
            if ($mapping->coordCardLaneStageIds === null) {
                $missingRelane[] = 'coord_card_lane_stage_ids';
            }
            if ($missingRelane !== []) {
                $moveKeys = $mapping->moveCoordCards ? '' : ' (move_coord_cards does not load without coord_card_terminal_stage_id and coord_card_stage_id)';
                yield Finding::warn("writeback: github:{$repo} enables the coord-card-relane family but its writeback mapping has no ".implode(' / ', $missingRelane).', so the label-driven coord-card re-lane (card#6393) is INERT and no card moves')
                    ->withRemedy('set '.implode(' and ', $missingRelane)." in that mapping{$moveKeys}, or ".self::dropFamily('coord-card-relane').'; then re-run bridge:check')
                    ->withDetail('issues.labeled arrives and nothing is classified. A relane needs both the permission to move a coord card and a lane model to move it into');
            }
        }
        // NO card#5698 DISCLOSURE for the leg above, and that omission is a ruling: it is
        // family-scoped exactly like the DL-204 arm it mirrors, so an absent scope asserts
        // nothing and an unread agent costs it no false claim — the DL-204 arm's own
        // no-disclosure ruling above owns that reasoning and this arm inherits it unchanged.
        //
        // card#8290: THE OTHER DIRECTION — a lane model, and no family to close the race it
        // leaves open. It was declined on card#6393 as a WARN, and THAT HALF OF THE DECLINE
        // STANDS: `coord_card_lane_stage_ids` is read by every coord-card write (create
        // since card#6371, revive and relane since card#6393) and, since DL-294, is accepted
        // with EITHER family, so it declares no family in particular. Nothing here is inert —
        // every leg this operator configured fires — and every warning in this check means
        // "something you configured cannot fire", so a warn would accuse a correct config
        // and would do it on every lane-model install, the reference one included.
        //
        // WHAT THE DECLINE WEIGHED WAS THE COST OF THE NOISE; WHAT IT DID NOT WEIGH IS THE
        // COST OF THE SILENCE, and that one has since been measured on a peer install: an
        // operator ran the birth half for weeks, watched coord cards keep landing in the
        // wrong lane, diagnosed it as a missing mechanism and wrote a fix proposal — for a
        // family this bridge had already shipped and released. Nothing in their own config
        // could tell them it existed. That is the card#7348 / DL-305 shape exactly (a
        // property of the CODE they are running which their `writeback.json` cannot state),
        // so it gets that shape's severity rather than its own: a green setup-time line that
        // names the race, what closes it, and what closing it costs — never a verdict on a
        // config that is allowed to stay exactly as it is.
        if ($mapping->coordCardLaneStageIds !== null && ! isset($ctx->coordCardRelaneScopes[$scope])) {
            // The absence of the family is the whole predicate, so an agent this run never
            // read makes the claim unavailable rather than merely doubtful — corollary (A):
            // an `ok` may disclose what its measurement IMPLIES, never that the measurement
            // may not have happened.
            if ($ctx->agentScopeCoverage->mayCover($scope)) {
                yield Finding::unvalidated("writeback: could NOT determine whether any agent enables the coord-card-relane family on github:{$repo} — ".$ctx->agentScopeCoverage->gapClause($scope))
                    ->withDetail('this mapping sets coord_card_lane_stage_ids, so if none does, a `stage:*` label added after a coord card exists moves nothing');
            } else {
                // `move_coord_cards` is named ONLY when it is actually missing: the relane
                // family additionally requires it, so on a create-only lane model (valid
                // since DL-294) the family alone would still classify nothing, and a line
                // that asked only for the family would send the operator to a config that
                // stays silent.
                $alsoNeeded = $mapping->moveCoordCards ? '' : ' and set move_coord_cards (a relane IS the bridge moving a coord card, and the family classifies nothing without it)';
                yield Finding::ok("writeback: github:{$repo} has a lane model (coord_card_lane_stage_ids) but no agent enables the coord-card-relane family on that scope — the lane a coord card sits in is written when the card is CREATED and on a revive, never when a `stage:*` label arrives afterwards. A `[TASK]` labelled after its card exists therefore keeps the lane it was created in (`later` for an issue opened with no lane label), and on an install whose consumer writes a card's lane back onto the issue as a `stage:*` label, the label the operator just set is converged BACK to that lane — the sequencing ruling silently overwritten. Closing that race is the opt-in coord-card-relane family: ".self::addFamily('it').$alsoNeeded.'. Leaving it off stays a valid choice — it is the only family that reacts to a label edit, and issues.labeled is a high-volume action — but it is a choice this mapping cannot show you, which is why this line exists. See docs/writeback.md § Following a label added after the card exists.');
            }
        }
    }

    /**
     * DL-207: promote-on-release health. WritebackConfig::load already fails
     * closed on a missing shipped/released stage, so this catches the silent-inert
     * shape load cannot: both stages mapped to ONE column (the promote is a no-op).
     * The leg's other inert shape — no token FILE, the only token the FPM runtime
     * resolves — is `GitHubTokenFileCheck`'s, with the other legs that need that file
     * (card#11201): one probe, not one per consumer.
     *
     * @return iterable<Finding>
     */
    private function promoteOnRelease(string $repo, WritebackMapping $mapping): iterable
    {
        if ($mapping->promoteOnRelease && $mapping->stageFor('merged') !== null && $mapping->stageFor('merged') === $mapping->stageFor('merged_to_main')) {
            yield Finding::warn("writeback: mapping for {$repo} sets promote_on_release but stages.merged and stages.merged_to_main are the same stage, so the Shipped→Released promote is a no-op (nothing to move)")
                ->withRemedy('map them to distinct columns, or remove promote_on_release; then re-run bridge:check');
        }
    }

    /**
     * card#7348 / DL-305: the MENTION-vs-CLOSURE semantics, said at setup time.
     * The only leg here that speaks about a mapping which is entirely CORRECT —
     * and it earns the line because what it reports is not in the operator's file.
     * `writeback.json` says which stage a merge lands on; it cannot say that since
     * DL-305 a merge lands there only when something CLAIMS the card is done. A
     * peer wired a brand-new board into this classifier hours before the defect
     * surfaced and nothing in the setup path told them what they were inheriting;
     * this is that sentence, on the surface that actually runs.
     *
     * ⚠ THE ACCEPT-SET IS COMPOSED AT `PrOutcome::describeClosure()`, never here: it
     * has already moved twice (DL-308 added a head-branch route, card#10850 / DL-436
     * retired it), and a restated accept-set on a surface whose job is telling
     * operators what they inherited is the DL-239 defect on the worst possible surface.
     *
     * SCOPED TO MAPPINGS THAT HAVE A MERGE LEG AT ALL, so a started/opened-only
     * mapping stays silent — the emptiness there is the operator's own config
     * (Severity corollary (B)) and the gate has nothing to describe. The mapped
     * outcomes are NAMED rather than counted, so an install that maps only one of
     * the two is told which one.
     * The gated set is READ from the authority, never re-listed: `PrOutcome` decides
     * which outcomes require a closing form, and a literal pair here would be a
     * second copy free to disagree with the runtime the day the set moves — which is
     * precisely the failure mode this check exists to report on other people's
     * config.
     *
     * EVERY DECLARED BOARD'S merge outcomes are named (card#9850 r3), each by its own
     * key — `stages.<outcome>` on the mapped board, `boards.<id>.<outcome>` on an added
     * one — because a merge moves a card on whichever declared board it is on. A
     * coordination mapping whose own `stages` maps no merge outcome is exactly the
     * shape `boards` exists for, and reading `stages` alone left it silent.
     *
     * @return iterable<Finding>
     */
    private function mergeSemantics(string $repo, WritebackMapping $mapping): iterable
    {
        $gated = [];
        foreach ($mapping->perDeclaredBoard() as $declared) {
            $prefix = $declared->isOnAdditionalDeclaredBoard() ? "boards.{$declared->boardId}" : 'stages';
            foreach (PrOutcome::MERGE_OUTCOMES as $mergeOutcome) {
                if ($declared->stageFor($mergeOutcome) !== null) {
                    $gated[] = "{$prefix}.{$mergeOutcome} (".$declared->stageFor($mergeOutcome).')';
                }
            }
        }
        if ($gated !== []) {
            yield Finding::ok("writeback: mapping for {$repo} moves a card on MERGE only when the merge CLAIMS that card is done — "
                .implode(' and ', $gated).' '.(count($gated) === 1 ? 'is' : 'are')
                .' gated this way (card#7348 / DL-305; the head-branch route DL-308 added is retired, DL-436). A PR that merely MENTIONS a card#/DL token is a NO-OP for the stage: the card is left exactly where it is, never moved back — so nothing needs backfilling, and a missing claim costs an UNDER-promoted card you can move by hand. '
                .'Accepted: '.PrOutcome::describeClosureAccepted()
                .'. The token — in the title or the head branch — still selects WHICH card; the claim is what says the merge finishes it. (The REJECTED side — the title shapes that name a card without claiming it done — is rendered by the runtime warning at the moment one is seen, where it is diagnostic rather than noise.)');
        }
    }

    /**
     * card#12050: the ORPHANED question asked PER LEG, for a mapping some writeback-emitting
     * classifier IS subscribed to. Before this, any such classifier counted as covering the
     * whole mapping — so a repo served only by `CoordinationClassifier` read clean while its
     * `stages` moved no card as PRs merged. Nothing at runtime reports that: the PR mover that
     * is not subscribed never sees the event, so this setup-time line is the only place the
     * gap can surface.
     *
     * THREE ANSWERS, by what this run established. A classifier on the scope that implements
     * only the bare marker may be this leg's driver, and an agent this run did not finish
     * reading may be too — both `unvalidated` (the leg could not answer, `Severity`'s rule).
     * Otherwise every emitter on the scope declared its legs and none declared this one, which
     * is a measured `warn`.
     *
     * Reached only where the whole-mapping ORPHANED arm did not fire, so a mapping with no
     * emitter at all gets that one line and not one per leg as well.
     *
     * ⛔ THE ONLY REMEDY IS TO SUBSCRIBE THE LEG'S DRIVER. `stages` / `boards` are also read
     * by the board tools' start and finished columns and by `bridge:reconcile`, so "remove the
     * keys" would trade this warning for a broken board tool (DL-489, which also records the
     * accepted bound: a mapping keeping them only for those readers keeps this warning).
     *
     * @return iterable<Finding>
     */
    private function undrivenLegs(string $repo, string $scope, WritebackMapping $mapping, CheckContext $ctx): iterable
    {
        foreach (WritebackLeg::cases() as $leg) {
            $keys = $leg->configuredKeys($mapping);
            if ($keys === [] || isset($ctx->writebackLegScopes[$leg->value][$scope])) {
                continue;
            }
            $sets = implode(' / ', $keys);
            $marker = $leg->marker();
            $undeclared = array_values(array_unique($ctx->writebackUndeclaredLegClassifiers[$scope] ?? []));
            if ($undeclared !== []) {
                yield Finding::unvalidated("writeback: could NOT determine whether the {$leg->label()} of the mapping for {$repo} is ORPHANED — the classifier(s) subscribed to github:{$repo} (".implode(', ', $undeclared).') do not say which writeback leg they drive')
                    ->withRemedy("in each of these classifiers, implement the marker of each leg it drives ({$marker} for this one), then re-run bridge:check")
                    ->withDetail("the mapping sets {$sets}. These classifiers implement only the bare App\\Bridge\\Contracts\\EmitsWritebackReactions marker; until they implement more, this says nothing about whether that leg is inert");
            } elseif ($ctx->agentScopeCoverage->mayCover($scope)) {
                yield Finding::unvalidated("writeback: could NOT determine whether the {$leg->label()} of the mapping for {$repo} is ORPHANED — ".$ctx->agentScopeCoverage->gapClause($scope))
                    ->withDetail("an agent this run never finished reading could be the one running a classifier that drives it ({$marker}) on github:{$repo}; until it is read, this says nothing about whether that leg is inert");
            } else {
                yield Finding::warn("writeback: the {$leg->label()} of the mapping for {$repo} is ORPHANED — no classifier subscribed to github:{$repo} drives it, so {$leg->inertEffect()}")
                    ->withRemedy("subscribe an agent running {$leg->shippedDriver()} (or another classifier implementing {$marker}) to github:{$repo}, then re-run bridge:check")
                    ->withDetail(trim("the mapping sets {$sets}, whose effect on this leg needs a subscribed driver, and every writeback-emitting classifier subscribed there drives only the other writeback leg. ".($leg->otherReaders() ?? '')));
            }
        }
    }

    /** `families` has a default, and a list replaces it: a first entry on its own would stop the message wakes. */
    private static function addFamily(string $family): string
    {
        return "add {$family} to the serving agent's classifier.config.families (if that key is not set yet, list coord-message too: a list replaces the default)";
    }

    /** The way out for a leg that is not wanted. `families` is per agent, so it covers every repo that agent serves. */
    private static function dropFamily(string $family): string
    {
        return "remove {$family} from the serving agent's classifier.config.families if no repo it serves wants that leg (if it is the only entry, the empty list turns on the default, coord-message)";
    }

    /** The key that has to go with a coord-card leg when no other leg reads it: the config does not load with it alone. */
    private static function withUnreadLanes(WritebackMapping $mapping, bool $otherLegOn): string
    {
        return $mapping->coordCardLaneStageIds === null || $otherLegOn ? '' : ' (and remove coord_card_lane_stage_ids, which does not load on its own)';
    }

    /**
     * The cross-config three-state compare (converged w/ sola): bind the bridge's runtime
     * `issue_population` (writeback.json) to the reconcile's (`$COORD_CONFIG`, its source
     * of truth) so `bridge-on-all + reconcile-on-prefixed` — the exact non-prefixed
     * no-backstop gap — is a CHECKABLE DISAGREE, not silence. Three-state (agree /
     * DISAGREE / CANNOT-VERIFY), never-fail — and since DL-251 the three states carry
     * three severities: `ok`, `warn`, and `unvalidated` for CANNOT-VERIFY, which had been
     * a second `warn`. CANNOT-VERIFY is kept DISTINCT from
     * agreement: an unset/unreadable `$COORD_CONFIG` is "could not ask," not "they agree."
     * Called only when the bridge side is already `all` (the direction that can strand
     * cards); the mirror (reconcile=all, bridge=prefixed) is a lesser not-real-time gap
     * and is not force-checked.
     *
     * CLI-ONLY BY NATURE: the FPM webhook env has no `$COORD_CONFIG` (the whole reason the
     * compare lives in `bridge:check`), and `getenv()` is read live (cache-immune) so
     * `php artisan optimize` cannot freeze a deploy-time value.
     *
     * @return iterable<Finding>
     */
    private function issuePopulationAgreement(string $repo, WritebackMapping $mapping): iterable
    {
        $mine = $mapping->issuePopulation;   // 'all' (only reached under `all`)
        $prefix = "writeback: issue_population ({$repo}, board {$mapping->boardId})";
        $tail = 'a bridge on `all` with a reconcile on `prefixed` is the no-backstop gap — the non-prefixed set self-heals nowhere';

        $path = CoordConfigPath::resolve();
        $config = CoordConfigTerminals::load($path);
        if ($config === null) {
            $where = CoordConfigPath::unreadableClause($path);

            yield Finding::unvalidated("{$prefix}: CANNOT VERIFY against the reconcile's issue_population — {$where}")
                ->withRemedy(CoordConfigPath::unreadableRemedy())
                ->withDetail($tail);

            return;
        }
        $theirs = CoordConfigTerminals::issuePopulationsForBoardId($config, $mapping->boardId);
        if ($theirs === []) {
            yield Finding::unvalidated("{$prefix}: CANNOT VERIFY against the reconcile's issue_population — the coordination config has no kanban.boards[] entry for board {$mapping->boardId}")
                ->withDetail($tail);

            return;
        }
        if (count($theirs) > 1) {
            yield Finding::unvalidated("{$prefix}: CANNOT VERIFY — the coordination config resolves multiple issue_population values for board {$mapping->boardId} (".implode(', ', $theirs).')')
                ->withDetail($tail);

            return;
        }
        if ($theirs[0] === $mine) {
            yield Finding::ok("{$prefix}: coord config agrees — reconcile issue_population is '{$mine}', so the non-prefixed set is backstopped by the reconcile's by-ref correlation.");

            return;
        }

        yield Finding::warn("{$prefix}: the two movers DISAGREE on issue_population — this bridge is 'all', but the coordination config's value for that board is '{$theirs[0]}', so a non-prefixed event the bridge misses has NO reconcile backstop")
            ->withRemedy('set kanban.boards[].issue_population=all for that board in the coordination config (and extend the reconcile to correlate by github_issue by-ref), or set issue_population=prefixed in this mapping; then re-run bridge:check')
            ->withDetail('on `all` this bridge real-times NON-PREFIXED issues');
    }
}
