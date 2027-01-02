<?php

namespace App\Bridge\Classifiers;

use App\Bridge\Contracts\Classifier;
use App\Bridge\Contracts\DeclaresConsumedEvents;
use App\Bridge\Contracts\DrivesPrCardMoves;
use App\Bridge\Dispatch\ClassifyContext;
use App\Bridge\Dispatch\ClassifyResult;
use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Handlers\KanbanDependabotCardHandler;
use App\Bridge\Support\CardTokenGrammar;
use App\Bridge\Support\ClassifierConfig;
use App\Bridge\Support\ClosureGrammar;
use App\Bridge\Support\DlTokenGrammar;
use App\Bridge\Support\NoCloseGrammar;
use App\Bridge\Support\RevertGrammar;
use App\Bridge\Support\TitleChangeEvidence;
use App\Bridge\Writeback\BoardMoverScope;
use App\Bridge\Writeback\CardTokenVerdict;
use App\Bridge\Writeback\PrCorrelationComment;
use App\Bridge\Writeback\PrOutcome;
use App\Bridge\Writeback\PullRequestOrigin;
use App\Bridge\Writeback\RevertSourceGuard;
use App\Bridge\Writeback\WritebackClientFactory;
use App\Bridge\Writeback\WritebackConfig;
use App\Bridge\Writeback\WritebackMapping;
use App\Bridge\Writeback\WriteOp;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Correlation classifier for the GitHub-PR → card-move writeback (FR #2016 /
 * DL-021). Deterministic up to one kanban read: it turns a `pull_request` event
 * into a `kanban_move_card` target by (a) deriving the move OUTCOME from
 * GitHub-CONTROLLED fields (the action + `pull_request.merged` + `base.ref`),
 * never the PR title; (b) correlating the card by the native-id card token (FR-7),
 * read beside the `DL-NNN` token in the PR title or head branch, which is resolved
 * against the mapped board's `dl_number`. Which spellings either token accepts is
 * {@see DlTokenGrammar}'s and {@see CardTokenGrammar}'s to say. Which
 * board+stage the move targets is decided by the durable handler from operator
 * config — this classifier only supplies which card + outcome.
 *
 * Token resolution is try-in-order-with-fallback (framework #112), keyed on the
 * OUTCOME of a token not its presence: a `DL-NNN` that resolves wins — UNLESS a
 * co-present explicit `card#` names a DIFFERENT card than the DL resolved to, which
 * is a CONFLICT (DL-218 / card#4811 incident): a descriptive or foreign DL mention
 * in a title must not silently hijack the move to the DL's card and drop the intended
 * card#, so the explicit card# is treated as authoritative — warn loudly, then move +
 * stamp the card# card. A co-present card# that AGREES with the DL is redundant (DL
 * wins, nothing dropped). A `DL-NNN` that resolves to no card falls through to a
 * present `card#`; a token present but resolving to nothing is warned loudly (a
 * decision-logged-but-unstamped card — never a silent no-op).
 *
 * A DL ALONE SELECTS NO CARD (DL-511): with no card token it moves nothing and warns;
 * {@see self::cardTokenVerdict()} owns the rule.
 *
 * A card token that is PRESENT BUT UNREADABLE — a card-shaped spelling this grammar
 * rejects, `card_4811` — is its own state and not "absent" (card#6027 / DL-287): read
 * as absent it switched the conflict guard off for exactly the subject it was written
 * for. Unless it recovers to one of the cards the DL already resolved to (redundant,
 * nothing dropped), the move is REFUSED — the flag rides the target and
 * {@see KanbanMoveCardHandler} refuses it, so the refusal alerts like every other
 * permanent one. The recovered id may refuse or warn, never SELECT.
 *
 * The card# token itself has TWO surfaces with different authority — the head branch
 * (this install's own artifact) outranks the PR title (prose), and a title-only token
 * is passed to the handler marked UNCORROBORATED for a card-side corroboration gate.
 * {@see cardTokenResolution} owns that rule (card#5287 / DL-270).
 *
 * CORRELATION IS NOT COMPLETION (card#7348 / DL-305). A token says WHICH card a PR is
 * about; it never said that merging the PR finishes it — and the merge outcomes are the
 * ones whose stage is terminal or feeds the terminal release sweep. So on a MERGE
 * outcome the card also needs CLOSURE EVIDENCE naming the card that moves — through the
 * same resolution that selected it, so a foreign `Closes DL-NNN` cannot authorize a
 * `card#` the DL-218 guard just ruled authoritative. Absent, the move is WITHHELD and
 * warned: a bare mention is a NO-OP for the stage, deliberately NOT a demotion, because
 * the writeback re-classifies in-window PRs on every pass and returning an earlier stage
 * would mass-demote every already-correct card on the first run.
 *
 * ⛔ THE TITLE IS THE ONLY CLOSURE SURFACE AGAIN (card#10850 / DL-436). DL-308 had added the
 * head branch as a second one — a merge into the integration branch from a branch naming the
 * card closed it with no closing verb — and DL-305's own residual then came true at scale: a
 * multi-PR card promoted at its FIRST merged PR, because every partial leg of a card is built
 * on the card's own branch. A peer's operator found ten safety requirements shipped that way.
 * The branch still SELECTS the card ({@see cardTokenResolution()}); it no longer CLOSES it.
 * {@see ClosureGrammar} is the one closure authority, and {@see PrOutcome::describeClosure()}
 * renders it.
 *
 * THE CARD-SIDE HOLD DL-308 NAMED AS ITS FOLLOW-UP ALREADY EXISTS: `PinGuard` (a `no-automove`
 * tag or a non-empty `block_reason`) is consulted by the move handler on every outcome, merges
 * included (card#8289). A card whose owner wants a manual close carries it.
 *
 * ⚠ AND A REVERT CLOSES NOTHING (card#8306). Once PR titles carry `(closes card#N)`,
 * GitHub's revert — which QUOTES the original's title and WRAPS its branch — inherits a
 * closing form and a card token for work it UNDOES, so the card moved FORWARD on a merge
 * that took the work out. `pr-title-lint` already
 * exempted `revert-*` branches, but that governs what CI DEMANDS, not what the writeback
 * READS. {@see RevertGrammar} owns both shapes and the ruling; {@see ClosureGrammar}
 * applies it, so the reconciler gets it for free.
 *
 * {@see PrOutcome::requiresClosure()} owns which outcomes are gated and why the others
 * are not.
 *
 * A MERGE WHOSE CORRELATION FAILS IS REPORTED ON THE PR (DL-390; a close was too, until DL-436
 * stopped a close moving anything). Every merge's move target carries
 * {@see PrCorrelationComment::evidence()} for the handler's refusals, and the no-op arms that ARE correlation failures — a DL with no parsed card token
 * beside it, whether or not a card carries that DL, and a token present but unreadable — emit a `github_pr_correlation_comment`
 * target of their own — on a merge, only when the PR carries the closure evidence that token would
 * have needed had it resolved ({@see claimsClosure()}). A PR carrying no token at all is not a
 * correlation failure and emits none.
 *
 * A MERGE FROM THE CARD'S OWN BRANCH THAT CLOSES NOTHING IS REPORTED ON THE PR TOO (card#10850 /
 * DL-436), with {@see PrCorrelationComment::NO_CLOSING_FORM}: until DL-436 that merge moved the
 * card, so its author has every reason to expect a move and nothing else would tell them why it
 * did not. A merge that merely CITES a card in its title stays silent — a title citing another
 * card is routine, and that shape never moved a card on either side of DL-436.
 *
 * A MERGE MOVES EVERY CARD ITS TITLE CLOSES (DL-518), not only the card correlation selected:
 * a further `closes card#N` is a target of its own, under the same handler checks as any title
 * token ({@see closingMoveTargets()}).
 *
 * A PR CLOSED WITHOUT MERGING MOVES NOTHING (card#10850 / DL-436, {@see PrOutcome::movesCard()}):
 * no move, no stamp and no correlation comment, since there is nothing to correlate a board write
 * to. Only the dependabot lifecycle still acts on it — it archives the card that PR created
 * (DL-161), a card that IS the pull request rather than a requirement it serves.
 *
 * A PULL REQUEST FROM A FORK DOES NOTHING HERE, whatever its state ({@see PullRequestOrigin}):
 * whoever opened it chose its branch name and title. So "the head branch is this install's own
 * artifact" holds for every pull request the rest of this class reads, except the REVERT of a merged
 * one from a fork: GitHub copies that fork's branch name into a branch of this repository. Nothing in
 * the event tells it from a revert of our own work, so every target of a `revert-<n>` branch carries
 * n ({@see withRevertedPull()}) and the handler that writes asks GitHub about pull request n first.
 *
 * Emits NO intents (the writeback is machine-only, "no agent in the loop"). A PR
 * with no parseable card reference, or a repo with no `writeback.json` mapping →
 * empty result (graceful no-op).
 */
class GitHubPrCardMoveClassifier implements Classifier, DeclaresConsumedEvents, DrivesPrCardMoves
{
    /**
     * The top-level GitHub event types this classifier consumes (card#4183 /
     * DL-196): a `pull_request.<action>` (the move lifecycle) and a `push` (the
     * DL-160 branch-create `started` trigger). Config-independent. Pure map — the
     * HARD CONTRACT on {@see DeclaresConsumedEvents}.
     *
     * @return list<string>
     */
    public function consumedEventTypes(ClassifierConfig $cfg): array
    {
        return ['pull_request', 'push'];
    }

    public function classify(ClassifyContext $ctx): ClassifyResult
    {
        // Before every arm, the release scan included. A `push` has no such case: GitHub delivers
        // a push to a fork to the fork's own webhooks.
        if ($ctx->provider === 'github' && str_starts_with($ctx->eventType, 'pull_request.')
            && PullRequestOrigin::isFork($ctx->payload['pull_request'] ?? null)) {
            return new ClassifyResult(dropReason: PullRequestOrigin::IGNORED);
        }

        // The move/overlay/create classification (many early returns per action + token
        // path). The promote-on-release scan target is appended ONCE below rather than
        // threaded into each of those returns — a single choke point can't grow a
        // dropped-target sibling hole (canon #7), and the scan is independent of the
        // release PR's own card token anyway.
        $result = $this->withRevertedPull($ctx, $this->classifyInner($ctx));

        $promote = $this->promoteOnReleaseTargets($ctx);
        if ($promote === []) {
            return $result;
        }

        return new ClassifyResult(
            targets: array_merge($result->targets, $promote),
            intents: $result->intents,
            reattributedActor: $result->reattributedActor,
        );
    }

    /**
     * The result with the number of the reverted pull request on every target, when the event is about
     * a `revert-<n>` branch. The promote scan is added after this: its cards come from the board, not
     * from the names on this event.
     */
    private function withRevertedPull(ClassifyContext $ctx, ClassifyResult $result): ClassifyResult
    {
        $branch = $ctx->eventType === 'push'
            ? preg_replace('#^refs/heads/#', '', is_string($ctx->payload['ref'] ?? null) ? $ctx->payload['ref'] : '')
            : $this->prHead($ctx->payload);
        $reverted = RevertGrammar::revertedPullNumber((string) $branch);
        if ($reverted === null) {
            return $result;
        }

        return new ClassifyResult(targets: array_map(
            fn (ReactionTarget $target): ReactionTarget => ReactionTarget::make(
                $target->handler, $target->targetId, $target->debounceKey, $target->debounceSeconds,
                $target->payload + [RevertSourceGuard::PAYLOAD_KEY => $reverted],
            ),
            $result->targets,
        ));
    }

    /**
     * The DL-207 promote-on-release scan target — emitted on a release-PR merge into main
     * (a `merged_to_main` outcome) for a `promote_on_release` mapping, INDEPENDENT of
     * whether the release PR itself carries a card token. One `kanban_promote_released`
     * target per event; the durable handler does the board-wide Shipped→Released scan.
     * Reuses {@see outcome()} for the merged_to_main derivation (the same GitHub-controlled
     * fields the move path keys on) so the trigger can't drift from the move outcome.
     *
     * @return list<ReactionTarget>
     */
    private function promoteOnReleaseTargets(ClassifyContext $ctx): array
    {
        if ($ctx->provider !== 'github' || ! str_starts_with($ctx->eventType, 'pull_request.')) {
            return [];
        }
        if ($this->outcome($ctx->eventType, $ctx->payload) !== 'merged_to_main') {
            return [];
        }
        $repo = $ctx->scopeId;
        $writeback = WritebackConfig::loadDefault();
        $mapping = $writeback?->mappingFor($repo);
        if ($mapping === null || ! $mapping->promoteOnRelease) {
            return [];
        }

        return [ReactionTarget::make('kanban_promote_released', $repo, payload: ['repo' => $repo])];
    }

    private function classifyInner(ClassifyContext $ctx): ClassifyResult
    {
        $eventType = $ctx->eventType;
        $payload = $ctx->payload;
        $provider = $ctx->provider;
        $scopeId = $ctx->scopeId;

        if ($provider !== 'github') {
            return new ClassifyResult;
        }

        // Branch-create push → `started` (DL-160). A `push` that CREATED a branch
        // whose ref carries a DL-NNN means work has begun on that card; promote it
        // to In Progress. Separate from the pull_request lifecycle below — the PR
        // path stays byte-identical.
        if ($eventType === 'push') {
            return $this->classifyPush($payload, $scopeId);
        }

        if (! str_starts_with($eventType, 'pull_request.')) {
            return new ClassifyResult;
        }

        $outcome = $this->outcome($eventType, $payload);
        // Draft → block_reason OVERLAY trigger (DL-193), orthogonal to the move
        // outcome: converted_to_draft / opened-as-draft → 'set'; ready_for_review →
        // 'clear'; anything else → null. The pure-overlay actions carry no move
        // outcome (converted_to_draft/ready_for_review), so both being null is the
        // "we act on this event neither way" no-op.
        $overlayAction = $this->draftOverlayAction($eventType, $payload);
        // RETITLE trigger (DL-328): `pull_request.edited` carrying a real title change.
        // Non-null ONLY on that action, so it is mutually exclusive with both of the
        // above by construction — an `edited` event has no move outcome and no draft
        // action, and every action that has one carries no `changes`.
        $retitledFrom = $this->retitledFrom($eventType, $payload);
        if ($outcome === null && $overlayAction === null && $retitledFrom === null) {
            return new ClassifyResult;   // an action we don't act on (synchronize, labeled, …)
        }

        $repo = $scopeId;   // GitHubAdapter sets scope_id = repository.full_name
        $writeback = WritebackConfig::loadDefault();
        $mapping = $writeback?->mappingFor($repo);
        if ($mapping === null) {
            return new ClassifyResult;   // repo not configured for writeback
        }

        // RETITLE of a dependabot PR (DL-328) → a name-restamp target: same handler,
        // same `pr-{N}` target id, a MOVE-LESS outcome. Dependabot retitles its own PR
        // in place on a retarget, and a card whose name was stamped at birth then asserts
        // a version that never shipped. The target carries BOTH sides of the change: the
        // new title to write, and `name_from` — the title the card's name is compared
        // against, byte for byte, before anything is written. That comparison is the whole
        // ownership test, so it is the classifier's job to deliver the evidence rather
        // than the handler's to infer it. ⛔ The head REF is never a source for either
        // string: it is frozen at branch creation while the diff is retargeted, so it
        // names the version the PR no longer bumps (it stays the dependabot DETECTOR,
        // which is a claim about the author, not about the version).
        if ($retitledFrom !== null && $mapping->createDependabotCards && $this->isDependabot($payload)) {
            $prNumber = $this->prNumber($payload);
            $pr = is_array($payload['pull_request'] ?? null) ? $payload['pull_request'] : [];
            $title = $pr['title'] ?? null;
            if ($prNumber === null || ! is_string($title) || $title === '' || $title === $retitledFrom) {
                return new ClassifyResult;
            }

            return new ClassifyResult(targets: [
                ReactionTarget::make('kanban_dependabot_card', "pr-{$prNumber}", payload: [
                    'repo' => $repo,
                    'outcome' => KanbanDependabotCardHandler::RENAMED_OUTCOME,
                    'pr_number' => $prNumber,
                    'pr_title' => $title,
                    'pr_url' => is_string($pr['html_url'] ?? null) ? $pr['html_url'] : '',
                    'name_from' => $retitledFrom,
                ]),
            ]);
        }

        // Dependabot PRs carry no DL and have no pre-existing card. When opted in
        // (per-mapping `create_dependabot_cards`), emit a target keyed by PR NUMBER
        // and detected by dependabot's own branch namespace; the per-event lifecycle
        // it resolves to is owned by KanbanDependabotCardHandler and docs/writeback.md
        // and is deliberately not restated here (this comment said "moves it on close"
        // long after DL-161 made the closed-unmerged arm ARCHIVE instead).
        // Gated on a real MOVE outcome so a null-outcome overlay action (which was
        // previously unreachable here — it early-returned above) can't fall in.
        if ($outcome !== null && $mapping->createDependabotCards && $this->isDependabot($payload)) {
            $prNumber = $this->prNumber($payload);
            if ($prNumber === null) {
                return new ClassifyResult;
            }
            $pr = is_array($payload['pull_request'] ?? null) ? $payload['pull_request'] : [];

            return new ClassifyResult(targets: [
                ReactionTarget::make('kanban_dependabot_card', "pr-{$prNumber}", payload: [
                    'repo' => $repo,
                    'outcome' => $outcome,
                    'pr_number' => $prNumber,
                    'pr_title' => is_string($pr['title'] ?? null) ? $pr['title'] : "Dependabot PR #{$prNumber}",
                    'pr_url' => is_string($pr['html_url'] ?? null) ? $pr['html_url'] : '',
                ]),
            ]);
        }

        // Draft-overlay targets (block_reason set/clear, DL-193) — opt-in per mapping,
        // reusing the SAME DL/card# correlation as the move path. Overlay ONLY: it adds
        // a `kanban_block_reason` target, never a stage move. When the mapping doesn't
        // opt in (or the action isn't a draft trigger) this is [] ⇒ every move return
        // below is byte-identical to today. On an opened-as-draft PR the overlay set
        // target is emitted IN ADDITION to the existing `opened` move target.
        $overlayTargets = ($overlayAction !== null && $mapping->draftOverlay)
            ? $this->blockReasonTargets($payload, $repo, $overlayAction, $mapping, $writeback)
            : [];

        // converted_to_draft / ready_for_review carry no move outcome → overlay only
        // (empty when not opted in, so byte-identical to the previous null-outcome no-op).
        // A PR closed without merging moves nothing, stamps nothing and reports nothing
        // (card#10850 / DL-436): PrOutcome owns the ruling so bridge:reconcile plans no such
        // move either. Asked after the dependabot branch, which archives its own card on close.
        if ($outcome === null || ! PrOutcome::movesCard($outcome)) {
            return new ClassifyResult(targets: $overlayTargets);
        }

        // A `reopened` action reads as the `opened` outcome unless the mapping opts in to revival:
        // then the handler may also bring a card back from the abandon stage, a backward move it
        // refuses for `opened`. Decided after the dependabot branch, whose cards are archived on
        // close and are never in that stage.
        $moveOutcome = ($eventType === 'pull_request.reopened' && $mapping->reviveOnReopen)
            ? PrOutcome::REOPENED
            : $outcome;

        $dl = $this->dlToken($payload);
        $cardResolution = $this->cardTokenResolution($payload);
        $cardToken = $cardResolution['token'];
        if ($dl === null && $cardToken === null) {
            $nearMiss = $this->warnTokenNearMiss($this->titleAndHead($payload), 'PR title/head');

            // no card-first token in the PR → move no-op (overlay may also be empty); an UNREADABLE
            // one on a merge is a correlation failure and says so on the PR (DL-390)
            return new ClassifyResult(targets: array_merge(
                $nearMiss && $this->claimsClosureOfUnreadableToken($payload, $moveOutcome, null)
                    ? $this->correlationCommentTargets($payload, $repo, $moveOutcome, PrCorrelationComment::TOKEN_UNREADABLE, null, false)
                    : [],
                $overlayTargets,
            ));
        }

        // Logged HERE rather than inside the resolver: the draft-overlay path resolves the same
        // two tokens on the same event and would double-log it.
        $this->warnTitleVsBranchConflict($payload, $moveOutcome, $cardResolution);

        // A DL that resolved to a DIFFERENT card than a co-present card# (the DL-218
        // conflict) is FOREIGN to the card# card — it must not be stamped onto it, or
        // the move-hijack simply re-emerges as a correlation-poison (card#4811 would
        // thereafter answer to the foreign DL). Recorded here, excluded at stamp time.
        $conflictDl = null;

        // FR-7 try-in-order-with-fallback (framework #112): resolve on the OUTCOME
        // of a token, not its mere presence. (1) DL resolves and a card# agrees → use
        // the DL; with no card# the DL selects nothing (DL-511). (2) DL unresolved →
        // fall through to a present card#. (4) a token was present but nothing
        // resolved → a high-value miss, warn loudly. The board-scope guard
        // for the card# fallback lives in KanbanMoveCardHandler (it already gates
        // DL and card# moves identically), so the classifier stays classify-time-
        // read-free on that path.
        if ($dl !== null) {
            // Correlation read (deterministic key → card id(s)). A transient failure
            // here is a classify error (treatment A: recorded, ack 200, bridge:replay).
            // A DL/PR can track MULTIPLE cards (bundled PR — DL-148), so move them ALL:
            // one target per card, each with the card id as its distinct target_id so
            // they don't coalesce (DL-003).
            // Repo-qualified (DL-167) ONLY where ambiguity exists (DL-174): on a board
            // SHARED by several repo mappings, the event's repo is sent as kanban's
            // `source` dimension (DL-163) so a colliding DL number (DL-027) resolves to
            // THIS repo's card only. On a 1:1 board the strict `source` filter would
            // exclude cards whose derived refs carry no source (operator-stamped
            // dl_number cards) while protecting nothing — so it is omitted.
            $sourceRepo = $writeback->boardIsShared($mapping->boardId) ? $repo : null;
            $cardIds = $this->correlateDl(WriteOp::Move, $mapping, $dl, $sourceRepo);
            if ($cardIds !== []) {
                // A co-present card# is a CONFLICT only when it names a card the DL
                // did NOT resolve to (DL-218 / card#4811 incident): a descriptive or
                // foreign DL mention in a title — e.g. "Static guard against DL-219
                // re-introduction (card#4811)", where DL-219 resolves to a DIFFERENT
                // card — must not silently hijack the move to the DL's card and drop
                // the intended card#. The explicit card# is the specific, intentional
                // token, so on a conflict it is authoritative: warn LOUDLY and fall
                // through to the card# path below (which builds the move AND stamps
                // refs). When the card# agrees with the DL the DL wins. With no card
                // token that parses, the DL selects nothing (DL-511), and an UNREADABLE
                // one naming a card the DL did not resolve to is DL-287's refusal,
                // immediately below.
                $verdict = $this->cardTokenVerdict($cardResolution, $cardIds);
                if ($verdict === CardTokenVerdict::NearMissRefusal) {
                    // DL-287: a card-SHAPED token that does not parse, naming a card
                    // the DL did not resolve to. We cannot fall through to it (it is
                    // not a token — selecting on it would make every rejected spelling
                    // a correlation channel), and we must not let the DL win either:
                    // that is the card#4811 hijack with the guard switched off. So the
                    // move is REFUSED — carried to the durable handler as a flag rather
                    // than dropped here, because a permanent refusal has to emit a live
                    // signal (DL-274/DL-285) and that primitive is the handler's. No
                    // stamp refs ride it: a refused move writes nothing at all.
                    Log::warning('kanban_move_card: PR carries '.$dl.' (resolves to card(s) '.implode(',', $cardIds).') AND a card-SHAPED token that does not parse ('
                        .CardTokenGrammar::describe()."), which appears to name card#{$cardResolution['nearMissId']} — a DIFFERENT card. The {$dl} move onto card(s) "
                        .implode(',', $cardIds).' is REFUSED so a near-miss spelling cannot hijack it (near-miss card token, DL-287): '.$this->titleAndHead($payload), ['catalog_id' => 'card_move_classifier.pr_dl_near_miss_card_token_refused', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move']);

                    return new ClassifyResult(targets: array_merge(
                        $this->moveTargets($cardIds, $repo, $moveOutcome, cardTokenNearMiss: true, evidence: $this->claimsClosure($this->prTitle($payload), $moveOutcome, $dl, null)
                            || $this->claimsClosureOfUnreadableToken($payload, $moveOutcome, $dl)
                            ? $this->correlationEvidence($payload, $moveOutcome)
                            : []),
                        $overlayTargets,
                    ));
                }
                if ($verdict === CardTokenVerdict::NoCardToken) {
                    // A DL names a decision, not a card: the card it resolves to need not
                    // be the one this PR is about, so with no card token it selects
                    // nothing (DL-511). The near-miss probe runs because nothing moves, so
                    // its "no move" clause is true here.
                    Log::warning('kanban_move_card: PR carries '.$dl.' (resolves to card(s) '.implode(',', $cardIds).') but names no card — a DL alone selects no card, so no move. '
                        .'Name the card this PR is about ('.CardTokenGrammar::describe().') to move it (DL-only subject, DL-511)', ['catalog_id' => 'card_move_classifier.pr_dl_only_no_card_token', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move']);
                    $nearMiss = $this->warnTokenNearMiss($this->titleAndHead($payload), 'PR title/head');

                    return new ClassifyResult(targets: array_merge(
                        $this->dlOnlyCommentTargets($payload, $repo, $mapping, $moveOutcome, $dl, $nearMiss),
                        $overlayTargets,
                    ));
                }
                if ($verdict === CardTokenVerdict::DlWins) {
                    // (1)/(3) DL resolved and the card# names one of its cards → the DL
                    // wins, logged for the ledger (nothing dropped).
                    Log::info("kanban_move_card: PR carries both {$dl} and card#{$cardToken} — DL wins (FR-7 precedence); the card# names the same card, so nothing is dropped", ['catalog_id' => 'card_move_classifier.pr_dl_wins_same_card', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move']);

                    // The DL-resolved card(s) also carry the PR provenance refs, with
                    // the resolved DL EXCLUDED — the card already carries its
                    // `dl_number` (that is HOW it resolved), so re-stamping it delivers
                    // nothing and could poison; only `pr_number`/`pr_url` are stamped
                    // (card#4852), add-if-missing at the handler. Gated on the SOLE-DL
                    // shape: a title carrying 2+ DLs is bundled/descriptive (release-
                    // shaped), so its own PR refs are foreign to this card — without
                    // this gate, add-if-missing would be the only poison guard. The
                    // explicit-card# path below stamps regardless (its card# token
                    // asserts "this PR tracks this card"); here the card# vouches for one
                    // card, and the stamp lands on every card the DL resolved to.
                    $stampRefs = DlTokenGrammar::sole($this->titleAndHead($payload)) !== null
                        ? $this->stampRefs($this->titleAndHead($payload), $this->prNumber($payload), $this->prUrl($payload), $dl)
                        : [];

                    // card#7348 / DL-305 — the closure gate on the DL-selected set. A
                    // `Closes DL-NNN` closes everything that DL tracks (DL-148 makes the
                    // resolution one-to-many, and the claim is made about the DL); a
                    // `Closes card#N` closes only the card it names, so a bundled DL whose
                    // title closes one of its cards moves that one alone.
                    return new ClassifyResult(targets: array_merge(
                        $this->closingMoveTargets($payload, $repo, $mapping, $moveOutcome, $cardIds, $dl, fn (): array => $stampRefs),
                        $overlayTargets,
                    ));
                }
                // States the RULING, never the outcome (card#7348 / DL-305 corrected this).
                // It used to end "moving card#N, not the DL card(s)" — true when the only
                // thing left between here and a move was the handler, and FALSE the moment
                // the closure gate below can withhold it: on a merge with no closing form
                // this line announced a move that never happened, in the same log the
                // operator reads to find out why nothing moved. The title-vs-branch guard
                // above already draws exactly this line, for the DL-148 reason; the ruling
                // is what is unconditionally true at this point, so the ruling is what is
                // said. ⚠ The push path's twin keeps its move claim: `started` is not a
                // gated outcome, so nothing downstream of it can withhold the move.
                Log::warning('kanban_move_card: PR carries '.$dl.' (resolves to card(s) '.implode(',', $cardIds).") AND a DIFFERENT card#{$cardToken} — treating the explicit card# as authoritative (foreign-DL-mention guard, DL-218); the card token in force is card#{$cardToken}, not the DL card(s)", ['catalog_id' => 'card_move_classifier.pr_card_over_foreign_dl', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move']);
                $conflictDl = $dl;   // foreign to the card# card → do not stamp it
                // fall through to the card# path below (do NOT return the DL targets)
            } elseif ($cardToken === null) {
                // (4) DL present but nothing resolved and no card# fallback → a
                // high-value miss (a decision-logged-but-unstamped card is the live
                // footgun this fallback exists for). Warn loudly; never silent no-op.
                Log::warning("kanban_move_card: PR carries {$dl} but no card tracks it and no card# fallback token is present — no move (FR-7 high-value miss)", ['catalog_id' => 'card_move_classifier.pr_dl_without_card', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move']);
                // …and if the "no card# fallback token" was actually an UNREADABLE one,
                // say so (DL-287). The near-miss line's own "no move" clause is TRUE
                // about this subject — nothing moves here — which is precisely the
                // DL-234(e) condition that keeps the probe behind the both-null guard
                // elsewhere. The probe is per-stem, so the DL that just parsed above
                // cannot draw a line claiming it did not.
                $nearMiss = $this->warnTokenNearMiss($this->titleAndHead($payload), 'PR title/head');

                // DL-390: reported when either token carries the closure evidence the gate would need
                // had it resolved. The cause is `dl_unresolved` when the title closes the DL; otherwise
                // `token_unreadable` when the unreadable card token is claimed. The DL and whether the title
                // closes it ride the target, so the comment offers `--dl` only for a DL the title closes.
                $titleClosesDl = ClosureGrammar::closesDl($this->prTitle($payload), $dl);
                $cause = match (true) {
                    $titleClosesDl => PrCorrelationComment::DL_UNRESOLVED,
                    $nearMiss && $this->claimsClosureOfUnreadableToken($payload, $moveOutcome, $dl) => PrCorrelationComment::TOKEN_UNREADABLE,
                    $this->claimsClosure($this->prTitle($payload), $moveOutcome, $dl, null) => PrCorrelationComment::DL_UNRESOLVED,
                    default => null,
                };

                return new ClassifyResult(targets: array_merge(
                    $cause !== null ? $this->correlationCommentTargets($payload, $repo, $moveOutcome, $cause, $dl, $titleClosesDl) : [],
                    $overlayTargets,
                ));
            } else {
                // (2) DL unresolved → fall through to the present card#.
                Log::info("kanban_move_card: {$dl} resolved to no card — falling through to card#{$cardToken} (FR-7 try-in-order)", ['catalog_id' => 'card_move_classifier.pr_dl_no_card_fallthrough', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move']);
            }
        }

        // card#<task-id> (FR-7): direct native-id selection — reached when DL is
        // absent, or present-but-unresolved with a card# fallback. Board+stage stay
        // operator config.
        //
        // What the durable handler REFUSES, stated as the code delivers it rather than
        // as one guarantee (card#5287 — the sentence that stood here claimed only the
        // board guard, and an auditor who read it stopped there): an id that does not
        // RESOLVE on the mapped board is refused before the card is read at all, by the
        // board-scoped check (card#8375), which is what makes a foreign install's card id
        // refusable by this bridge's own code rather than by whatever the writeback token
        // can reach; a card the handler CANNOT READ is then refused by the 4xx arm, which
        // returns BEFORE the board guard ever reads `board_id` — 403 and 404 are split
        // there so the operator gets the right hypothesis (card#5288), and
        // RefusalContext::readReason() owns what each of those statuses does and does not
        // establish (DL-314, card#7846, narrowed for this arm by card#8375); a
        // card it CAN read that is not on the mapped board is refused by the
        // belongs-to-mapped-board guard; and a card reached by an UNCORROBORATED
        // title-only token is refused unless the card tracks no PR yet or already
        // tracks this one. On the same mapped board none of the first two fire, which
        // is why the third exists. The no-regression guards then apply exactly as for a
        // DL move.
        //
        // Carries stamp refs (FR #3866): the card selected by native id is the one that
        // strands unstamped for release-promote correlation. (The DL-win path above
        // also stamps its PR refs — card#4852 — just never the `dl_number` the card
        // already carries.) On a title-vs-branch conflict the sole-DL stamp derives
        // from the head ref ALONE: we have just established that this title is about
        // another card, so a DL sitting in it is foreign to the branch's card too —
        // the DL-218 `$conflictDl` exclusion applied to the SURFACE rather than to one
        // already-resolved token.
        $stampText = $cardResolution['foreignTitleToken'] !== null ? $this->prHead($payload) : $this->titleAndHead($payload);

        // card#7348 / DL-305 — the closure gate on the `card#` path. `$dl` is passed as
        // NULL on purpose, and that is the DL-218 guard staying intact rather than being
        // re-decided here: this path is reached when the DL resolved to nothing, or when
        // it resolved to a DIFFERENT card and the explicit `card#` was ruled
        // authoritative. In both cases the DL did not resolve to THIS card, so a closing
        // form naming it is a claim about someone else's work and must not authorize this
        // move. Only `Closes card#<this id>` does.
        return new ClassifyResult(targets: array_merge(
            $this->closingMoveTargets(
                $payload, $repo, $mapping, $moveOutcome, [$cardToken], null,
                fn (): array => $this->stampRefs($stampText, $this->prNumber($payload), $this->prUrl($payload), $conflictDl),
                $cardResolution['uncorroborated'] ? [$cardToken] : [],
            ),
            $overlayTargets,
        ));
    }

    /**
     * The DL-390 evidence a merge carries to whichever handler reports its correlation
     * failure — `[]` on every other outcome, so those payloads are byte-identical to before.
     *
     * @param  array<mixed>  $payload
     * @return array<string, array{pr_number: int, tokens: list<array{kind: string, id: ?int, parsed: bool, source: string}>}>
     */
    private function correlationEvidence(array $payload, string $outcome): array
    {
        return PrCorrelationComment::evidence($outcome, $this->prNumber($payload), $this->prHead($payload), $this->prTitle($payload));
    }

    /**
     * The comment target for a correlation failure decided HERE, where no move target exists to
     * carry it (DL-390). Keyed `pr-<number>`: one per event, whatever the cause. `dl` is the DL this
     * arm looked up (null where none parsed) and `title_closes_dl` whether the title closes it — the
     * facts the comment renders, so it never re-reads a DL from the token list.
     *
     * @param  array<mixed>  $payload
     * @return list<ReactionTarget>
     */
    private function correlationCommentTargets(array $payload, string $repo, string $outcome, string $cause, ?string $dl, bool $titleClosesDl, ?int $cardId = null): array
    {
        $evidence = $this->correlationEvidence($payload, $outcome);
        if ($evidence === []) {
            return [];
        }

        return [ReactionTarget::make(
            PrCorrelationComment::HANDLER,
            'pr-'.$evidence[PrCorrelationComment::EVIDENCE_KEY]['pr_number'],
            payload: ['repo' => $repo, 'outcome' => $outcome, 'cause' => $cause, 'dl' => $dl, 'title_closes_dl' => $titleClosesDl]
                + ($cardId !== null ? ['card_id' => $cardId] : [])
                + $evidence,
        )];
    }

    /**
     * The PR comment for a merge whose DL resolved but which carries no card token (DL-511).
     *
     * Posted on the same closure evidence as the other classifier-decided causes: a title that only
     * mentions a DL would move nothing with a card token either, and a `[no-close]` title or a
     * revert closes nothing. Not where no declared board maps the outcome to a stage, as for
     * {@see noClosingFormTargets()}: naming a card would move nothing there.
     *
     * `$nearMiss` (a card-shaped token that does not parse is present) changes the cause, not the
     * count: the author did name a card, so they are told its spelling was not read.
     *
     * @param  array<mixed>  $payload
     * @return list<ReactionTarget>
     */
    private function dlOnlyCommentTargets(array $payload, string $repo, WritebackMapping $mapping, string $outcome, string $dl, bool $nearMiss): array
    {
        $title = $this->prTitle($payload);
        if (! $mapping->anyDeclaredBoardMaps($outcome)
            || ! ($this->claimsClosure($title, $outcome, $dl, null) || $this->claimsClosureOfUnreadableToken($payload, $outcome, $dl))) {
            return [];
        }

        return $this->correlationCommentTargets(
            $payload,
            $repo,
            $outcome,
            $nearMiss ? PrCorrelationComment::TOKEN_UNREADABLE : PrCorrelationComment::DL_WITHOUT_CARD_TOKEN,
            $dl,
            ClosureGrammar::closesDl($title, $dl),
        );
    }

    /**
     * The PR comment for a merge from a card's OWN branch whose title closes nothing (card#10850 /
     * DL-436): {@see PrCorrelationComment::NO_CLOSING_FORM}, naming the card the head branch names,
     * when the closure gate withheld exactly that card. `$withheld` is what the gate withheld on
     * this event.
     *
     * WHY THE HEAD BRANCH AND NOT EVERY WITHHELD CARD. A branch naming the card says the PR is
     * that card's own work, so a merge moving nothing is news its author needs — and until DL-436
     * the same merge moved the card, so it is the one shape whose author expects otherwise. A card
     * cited only in the TITLE is routine context; commenting there would put a correction on every
     * PR that cites a peer's card.
     *
     * NOT for a `[no-close]` PR or a revert: the author asked for no move, or the merge undoes the
     * work, and the withheld-merge warning already names both.
     *
     * NOT where no declared board maps this merge's outcome to a stage (an `opened`-only
     * mapping, or a `merged_to_main` merge on a mapping without that stage): a closing form
     * would move nothing there either, so "not moved because the title closes nothing" would
     * be a false cause, published on the PR. Asked through the same primitive the move
     * handler asks, so the comment and the move agree on when a stage exists.
     *
     * @param  array<mixed>  $payload
     * @param  list<int>  $withheld
     * @return list<ReactionTarget>
     */
    private function noClosingFormTargets(array $payload, string $repo, WritebackMapping $mapping, string $outcome, array $withheld): array
    {
        $title = $this->prTitle($payload);
        $head = $this->prHead($payload);
        $branchCard = CardTokenGrammar::parse($head);
        if ($branchCard === null || ! in_array($branchCard, $withheld, true)
            || ! $mapping->anyDeclaredBoardMaps($outcome)
            || NoCloseGrammar::marks($title) || RevertGrammar::isRevert($title, $head)) {
            return [];
        }

        return $this->correlationCommentTargets($payload, $repo, $outcome, PrCorrelationComment::NO_CLOSING_FORM, null, false, $branchCard);
    }

    /**
     * The targets of a merge or other move outcome on a card-selecting path: a move for each
     * `$selected` card the closure gate passes, a move for each further card the title closes,
     * and the {@see PrCorrelationComment::NO_CLOSING_FORM} comment for a withheld branch card.
     *
     * EVERY CARD THE TITLE CLOSES MOVES, NOT ONLY THE ONE CORRELATION SELECTED. Correlation picks
     * one card token (the head branch's, else the title's first) and, beside it, the cards a
     * resolving DL names; a further `closes card#N` is the author's own claim that this merge
     * finishes card N, which is the evidence the closure gate asks of every card it moves. Each
     * such card goes to the move handler under the checks a title token always meets there — the
     * mapped-board and stage guards, and the corroboration gate when the head ref does not name it.
     * A bare mention closes nothing, and a `[no-close]` title or a revert closes nothing at all
     * ({@see ClosureGrammar}), so none of them reaches this list. Opened and other ungated outcomes
     * add nothing: there a title's closing forms are not read.
     *
     * A further card carries this pull request's refs and never `stamp_dl`: it was selected by its
     * closing form, not by a DL, so stamping the subject's DL on it would bind that DL to several
     * cards by the bridge's own hand. `$stampRefs` is called only when a move is emitted, because
     * its lost-DL-stamp warning says a card moves.
     *
     * @param  array<mixed>  $payload
     * @param  list<int>  $selected
     * @param  Closure(): array{stamp_dl?: string, stamp_pr?: int, stamp_pr_url?: string}  $stampRefs
     * @param  list<int>  $uncorroborated  the selected cards the corroboration gate applies to
     * @return list<ReactionTarget>
     */
    private function closingMoveTargets(array $payload, string $repo, WritebackMapping $mapping, string $outcome, array $selected, ?string $dl, Closure $stampRefs, array $uncorroborated = []): array
    {
        $closing = $this->closingCards($payload, $outcome, $selected, $dl);
        $alsoClosed = array_values(array_diff($this->titleClosedCards($payload, $outcome), $selected));
        $withheld = $this->noClosingFormTargets($payload, $repo, $mapping, $outcome, array_values(array_diff($selected, $closing)));
        if ($closing === [] && $alsoClosed === []) {
            return $withheld;
        }

        $refs = $stampRefs();
        $prRefs = $refs;
        unset($prRefs['stamp_dl']);
        $evidence = $this->correlationEvidence($payload, $outcome);
        $head = $this->prHead($payload);

        return array_merge(
            $this->moveTargets($closing, $repo, $outcome, $refs, evidence: $evidence, uncorroborated: $uncorroborated),
            $this->moveTargets(
                $alsoClosed, $repo, $outcome, $prRefs, evidence: $evidence,
                uncorroborated: array_values(array_filter($alsoClosed, fn (int $id): bool => ! $this->refCorroborates($head, $id))),
            ),
            $withheld,
        );
    }

    /**
     * The cards this event's title closes, once each, on an outcome the closure gate applies to;
     * `[]` on every other outcome, whose moves never read a closing form.
     *
     * @param  array<mixed>  $payload
     * @return list<int>
     */
    private function titleClosedCards(array $payload, string $outcome): array
    {
        return PrOutcome::requiresClosure($outcome)
            ? array_values(array_unique(ClosureGrammar::closedCardIds($this->prTitle($payload))))
            : [];
    }

    /**
     * The title-vs-branch card-token CONFLICT (card#5287): the head branch is this install's own
     * artifact and wins; a disagreeing title token is a foreign or descriptive citation and is
     * REFUSED — loudly, never silently picked.
     *
     * Not logged when the title CLOSES that token on a gated outcome: {@see closingMoveTargets()}
     * moves the card on its own closing form, so the line's "refused" would be false.
     *
     * @param  array<mixed>  $payload
     * @param  array{token: ?int, foreignTitleToken: ?int}  $cardResolution
     */
    private function warnTitleVsBranchConflict(array $payload, string $outcome, array $cardResolution): void
    {
        $foreign = $cardResolution['foreignTitleToken'];
        if ($foreign === null || in_array($foreign, $this->titleClosedCards($payload, $outcome), true)) {
            return;
        }

        // Deliberately does NOT claim which card ends up moving: a resolving DL can still win
        // (DL-148 makes that one-to-many), and only the token ruling is decided here.
        Log::warning("kanban_move_card: PR title names card#{$foreign} but the head branch names card#{$cardResolution['token']} — the branch ref is this install's own artifact and is AUTHORITATIVE; the title token is treated as a foreign/descriptive citation and refused (title-vs-branch conflict, card#5287). The card token in force is card#{$cardResolution['token']}", ['catalog_id' => 'card_move_classifier.title_vs_branch_conflict', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move']);
    }

    /**
     * The card-token predicate, shared by all three token-resolution sites (the move
     * path, the branch-create `started` push, and the draft overlay — canon #5): what
     * a co-present `card#` says about a DL that has RESOLVED.
     *
     * THE DL-218 HALF. A resolving DL and a co-present explicit `card#` CONFLICT when
     * the `card#` names a card the DL did NOT resolve to. A descriptive/foreign DL
     * mention in a title or branch ref must not silently hijack the move/overlay to the
     * DL's card and drop the intended `card#`; on a conflict the explicit `card#` is
     * authoritative.
     *
     * THE DL-511 HALF. With no card token that parses, the DL selects NOTHING: a DL names
     * a decision, and the card a board says carries it need not be the card this subject
     * is about. Each caller turns {@see CardTokenVerdict::NoCardToken} into its own no-op.
     *
     * THE DL-287 HALF, and why the token is THREE-state. This predicate used to take a
     * `?int` token, so a card-SHAPED token the grammar rejects (`card_4811`) arrived as
     * null and was read as "no card token" — the guard switched itself off for exactly
     * the subject that needed it, and the DL's card moved and was stamped with a PR
     * that never touched it (card#6027). An UNREADABLE token is now its own state,
     * carrying the id {@see CardTokenGrammar::nearMissCardId} recovers: naming one of
     * the DL's own cards leaves the subject with no card token, and anything else is
     * REFUSED, so the refusal still alerts.
     *
     * HARD BOUND: the recovered id may REFUSE or WARN, never SELECT. It is read here
     * ONLY as a member test against ids the DL resolved on its own; no branch returns
     * it, and no caller may move a card by it.
     *
     * @param  array{token: ?int, nearMissId: ?int}  $cardState
     * @param  list<int>  $cardIds
     */
    private function cardTokenVerdict(array $cardState, array $cardIds): CardTokenVerdict
    {
        if ($cardState['token'] !== null) {
            return in_array($cardState['token'], $cardIds, true)
                ? CardTokenVerdict::DlWins
                : CardTokenVerdict::CardTokenAuthoritative;
        }
        if ($cardState['nearMissId'] !== null && ! in_array($cardState['nearMissId'], $cardIds, true)) {
            return CardTokenVerdict::NearMissRefusal;
        }

        return CardTokenVerdict::NoCardToken;
    }

    /**
     * The card-token STATE of one surface: the id the token names when it parses, else
     * the id a card-SHAPED spelling the grammar rejects appears to name (DL-287). The
     * near-miss id is read only where `parse()` returned null, which is what makes a
     * match a near-miss at all.
     *
     * @return array{token: ?int, nearMissId: ?int}
     */
    private function cardTokenState(string $text): array
    {
        $token = CardTokenGrammar::parse($text);

        return [
            'token' => $token,
            'nearMissId' => $token === null ? CardTokenGrammar::nearMissCardId($text) : null,
        ];
    }

    /**
     * Build one `kanban_move_card` target per resolved card id — each with the card
     * id as its distinct target_id so they don't coalesce (DL-003/DL-148). `$stampRefs`
     * (card#4852) is merged into every target's payload: the DL-win path passes the PR
     * provenance refs (`stamp_pr`/`stamp_pr_url`, never `stamp_dl`); the `started` push
     * path passes none, so `[]` keeps it byte-identical.
     *
     * `$cardTokenNearMiss` flags the target for the handler's DL-287 refusal — the move
     * this classifier will not authorize but must not silently drop, because the
     * refusal has to ALERT and that primitive is the handler's (DL-274/DL-285). It rides
     * every target of the event, since the DL resolved them as one set. A flagged target
     * is refused before anything is read or written, which is why it carries no stamp
     * refs and why no caller passes both.
     *
     * `$evidence` is {@see correlationEvidence()}'s, passed by the pull_request paths only.
     *
     * `$uncorroborated` names the cards reached by a title token the head ref does not back; each
     * carries `card_token_uncorroborated` for the handler's corroboration gate ({@see cardTokenResolution()}).
     *
     * @param  list<int>  $cardIds
     * @param  array{stamp_dl?: string, stamp_pr?: int, stamp_pr_url?: string}  $stampRefs
     * @param  array<string, mixed>  $evidence
     * @param  list<int>  $uncorroborated
     * @return list<ReactionTarget>
     */
    private function moveTargets(array $cardIds, string $repo, string $outcome, array $stampRefs = [], bool $cardTokenNearMiss = false, array $evidence = [], array $uncorroborated = []): array
    {
        $targets = [];
        foreach ($cardIds as $cardId) {
            $targets[] = ReactionTarget::make('kanban_move_card', (string) $cardId, payload: array_merge([
                'card_id' => $cardId,
                'repo' => $repo,
                'outcome' => $outcome,
            ], in_array($cardId, $uncorroborated, true) ? ['card_token_uncorroborated' => true] : [],
                $stampRefs, $cardTokenNearMiss ? ['card_token_near_miss' => true] : [], $evidence));
        }

        return $targets;
    }

    /**
     * The correlated cards this event may move, with every WITHHELD one warned about
     * (card#7348 / DL-305) — the closure gate as both move-emitting paths consume it.
     *
     * IT WARNS ON THE REMAINDER, NOT ON THE EMPTY CASE, and the difference is a whole
     * class of silence. A bundled DL resolving to three cards whose title closes one of
     * them moves that one and drops two — a real event, with no move to notice it by. If
     * the warning hung off "nothing closed" those two would vanish exactly as the defect
     * this card fixes used to move them: without a word. The set difference makes the
     * total-withholding case the ordinary case of one rule rather than a second rule.
     *
     * LOGGED AT THIS LAYER, NOT INSIDE {@see closureFilter()}, for the reason the DL-218
     * conflict diagnostics were split the same way: the predicate is asked as a pure
     * question in tests, and a caller that only wants the answer must be able to ask
     * without emitting operator-facing text. The draft overlay resolves the same tokens on
     * the same event and deliberately does NOT come through here — it is ungated — so
     * there is no double-log to split off in the first place.
     *
     * @param  array<mixed>  $payload
     * @param  list<int>  $cardIds
     * @return list<int>
     */
    private function closingCards(array $payload, string $outcome, array $cardIds, ?string $dl): array
    {
        $closing = $this->closureFilter($this->prTitle($payload), $outcome, $cardIds, $dl);
        $withheld = array_values(array_diff($cardIds, $closing));
        if ($withheld !== []) {
            $this->warnMentionWithoutClosure($payload, $outcome, $withheld);
        }

        return $closing;
    }

    /**
     * WHICH of the correlated cards this event may actually MOVE (card#7348 / DL-305) —
     * the closure gate, in one place, for both move-emitting paths.
     *
     * Correlation answers *which card is this PR about*; nothing in it ever answered
     * *does merging this PR finish that card*. On a merge outcome those are the same
     * question only by accident, and the accident cost a peer 17 wrong-retirement
     * candidates plus one card whose explicit human ruling the writeback reversed. So on
     * an outcome {@see PrOutcome::requiresClosure()} gates, a card moves only when the
     * event carries evidence that this merge FINISHES it.
     *
     * ONE KIND OF EVIDENCE — a closing form in the TITLE ({@see ClosureGrammar}), in the two
     * spellings that mirror the two ways the card was SELECTED:
     *  - `Closes DL-NNN` where that DL is the one that RESOLVED this set — the claim is made
     *    about the DL, and a DL is one-to-many (DL-148), so it closes the whole set;
     *  - `Closes card#<id>` — closes exactly the card it names, which is why the set is
     *    FILTERED rather than accepted or rejected whole.
     *
     * ⛔ THE HEAD BRANCH IS NOT EVIDENCE (card#10850 / DL-436), even when it names the card.
     * DL-308 made it a second, structural route, and it shipped every multi-PR card at the
     * first merged leg built on the card's branch — which is every leg. The branch SELECTS a
     * card; only the author's closing form says the merge finishes it. `bin/measure-branch-only-closures.php`
     * re-derives how many recent merges closed only that way.
     *
     * ⛔ A `[no-close]` TITLE AND A REVERT CLOSE NOTHING (card#8344 / DL-327, card#8306), and
     * this filter is deliberately NOT where either is decided: {@see ClosureGrammar} empties
     * its accept-set for the marker and subtracts a quoted revert title at its one choke
     * point, because `bridge:reconcile` re-derives the same proposition from the same field on
     * a schedule, and a term added here alone would let the backstop re-plan an hour later
     * exactly the move this gate declined (DL-305 §6).
     *
     * `$dl` IS THE RESOLUTION, NOT THE SUBJECT'S TEXT. Callers pass the DL only where it
     * resolved to the cards being filtered; the `card#` path passes null even when a DL
     * is present in the title, because there it either resolved to nothing or resolved to
     * a DIFFERENT card (the DL-218 conflict). A closing form naming a DL that never
     * resolved to this card is a claim about other work.
     *
     * RETURNS THE INPUT UNCHANGED for every ungated outcome, which is what makes
     * `started` / `opened` / `reopened` byte-identical to before.
     *
     * @param  list<int>  $cardIds
     * @return list<int>
     */
    private function closureFilter(string $title, string $outcome, array $cardIds, ?string $dl): array
    {
        return array_values(array_filter(
            $cardIds,
            fn (int $id) => $this->claimsClosure($title, $outcome, $dl, $id),
        ));
    }

    /**
     * Does this event carry the closure evidence the gate needs to move what `$dl` resolved to, or
     * `$cardId`? {@see closureFilter()} asks it per card. The DL-390 report asks it with NO card, for
     * a DL with no parsed card token beside it (so on a merge only `Closes DL-NNN` can answer yes),
     * so a merge that claims to finish nothing is never reported as a correlation failure by a second copy of this gate.
     */
    private function claimsClosure(string $title, string $outcome, ?string $dl, ?int $cardId): bool
    {
        if (! PrOutcome::requiresClosure($outcome)) {
            return true;
        }
        if ($dl !== null && ClosureGrammar::closesDl($title, $dl)) {
            return true;
        }

        return $cardId !== null && ClosureGrammar::closesCard($title, $cardId);
    }

    /**
     * {@see claimsClosure()} for a token that does not parse (DL-390): the evidence the gate would
     * have needed had it been spelled so that it parses — a closing verb flush against the
     * unreadable spelling ({@see ClosureGrammar::closesUnreadableCardToken()}). A card-shaped head
     * ref is not such evidence since card#10850 / DL-436, for the reason a parsed one is not: the
     * branch names the card, it does not claim the work is done. Asked only where no CARD token parses:
     * with no token at all, and beside a DL, whatever it resolved to, where the DL's own claim is
     * asked separately.
     * A closing verb before a DL-SHAPED spelling ({@see ClosureGrammar::closesUnreadableDlToken()})
     * counts only where `$dl` is null: beside a DL that parsed, the unreadable token those arms
     * report is card-shaped, and `Closes DL_7` claims nothing about it.
     *
     * @param  array<mixed>  $payload
     */
    private function claimsClosureOfUnreadableToken(array $payload, string $outcome, ?string $dl): bool
    {
        $title = $this->prTitle($payload);

        return ! PrOutcome::requiresClosure($outcome)
            || ClosureGrammar::closesUnreadableCardToken($title)
            || ($dl === null && ClosureGrammar::closesUnreadableDlToken($title));
    }

    /**
     * The withheld-merge WARNING — never a silent no-op (card#7348 / DL-305).
     *
     * A merge that moves nothing is exactly the high-value miss this classifier warns
     * loudly about everywhere else: the PR publishes, the card never moves, and without a
     * line nobody is told. It says what the subject DID carry (a correlating token), what
     * it did NOT (a closing form), and the remediation — rendered from
     * {@see PrOutcome::describeClosure()} rather than spelled out here, so a move in the
     * underlying authority rewrites the operator-facing text by construction (the DL-239
     * ruling).
     *
     * IT STILL QUOTES THE HEAD REF beside the title, and since card#10850 / DL-436 the default
     * clause says outright that the ref is not closure evidence: DL-308 taught authors that a
     * branch naming the card closed it, and an operator whose card-branch merge stopped
     * moving cards needs the line to say why rather than to leave them comparing the branch
     * against the card id.
     *
     * IT NAMES THE `[no-close]` MARKER WHEN THAT IS THE REASON (card#8344), for the reason
     * the revert arm below exists: the default clause is FALSE about a marked PR, whose title
     * may carry a closing form the marker vetoed. Telling its author the title closes nothing
     * would send them to rewrite prose in order to undo a refusal they deliberately
     * requested. {@see NoCloseGrammar::describeRefusal()} owns the sentence, so
     * `bridge:reconcile`'s skip line renders the identical one.
     *
     * IT NAMES THE REVERT WHEN THAT IS THE REASON (card#8306), because otherwise this line
     * is FALSE about exactly the subject the revert refusal creates: GitHub quotes the
     * original's title, which usually DOES carry a closing form, so the operator would be
     * sent to rewrite prose that already reads correctly. {@see RevertGrammar::describeRefusal()}
     * owns the sentence so `bridge:reconcile`'s skip line renders the same one rather than
     * spelling a second.
     *
     * ONE LINE PER EVENT, not per card: a bundled DL resolving to several cards withholds
     * them as one set for one reason, and N lines would be N copies of one sentence.
     *
     * WHAT IT MAY CLAIM is bounded by where it is emitted — classify time. It says no
     * move is EMITTED, which is unconditionally true here (the target is not built at
     * all), and claims nothing about any other leg of the same event: the draft overlay
     * and the DL-207 promote scan are appended independently and are untouched by this.
     *
     * @param  array<mixed>  $payload
     * @param  list<int>  $cardIds
     */
    private function warnMentionWithoutClosure(array $payload, string $outcome, array $cardIds): void
    {
        $pr = $this->prNumber($payload);
        $where = $pr !== null ? "PR #{$pr}" : 'PR';
        $them = count($cardIds) === 1 ? 'that card' : 'them';
        $title = $this->prTitle($payload);
        $head = $this->prHead($payload);
        // `NO stage move (mention-vs-closure, DL-305/DL-308). stays BYTE-IDENTICAL to the tag
        // DL-305/DL-308 shipped: installs grep it, and coord's `hooks/bin/board-mover-check.py`
        // declares that exact literal as its declined-move marker, so renaming it (even to cite
        // a later DL) leaves every such row unclassified. That is why the reason is spliced as a
        // clause, the revert / marker paragraph is appended after the tag rather than in place
        // of it, and a later ruling is named in the log context instead.
        // THE MARKER ARM IS ASKED FIRST (card#8344), and the order carries a judgement rather
        // than a preference: both arms can be true at once only for a HAND-MADE revert whose
        // author typed the marker OUTSIDE the quotes (GitHub's own mint puts everything it
        // copies inside them, where `NoCloseGrammar` does not read it). There, the author's
        // explicit declaration is the reason the operator needs — the revert sentence would
        // send them to look at a mechanism when the answer is that they asked for this.
        $marked = NoCloseGrammar::marks($title);
        $isRevert = RevertGrammar::isRevert($title, $head);
        $why = match (true) {
            $marked => 'the TITLE declares this PR does not finish '.$them,
            $isRevert => 'a revert closes no card',
            default => 'nothing in this merge claims that work is done: the TITLE carries no closing form naming '
                .$them.' (a head branch ref naming a card is not closure evidence)'
                .', so this PR MENTIONS the card rather than claiming its work is done',
        };
        Log::warning("kanban_move_card: {$where} merged (outcome '{$outcome}') and correlates card(s) "
            .implode(',', $cardIds).' — but '.$why
            .': NO stage move (mention-vs-closure, DL-305/DL-308). '
            .match (true) {
                $marked => NoCloseGrammar::describeRefusal().' ',
                $isRevert => RevertGrammar::describeRefusal().' ',
                default => '',
            }
            .'A merge moves a card on '.PrOutcome::describeClosure().'. '
            ."The card is left where it is, never moved back. Title: {$title} — head ref: {$head}", ['catalog_id' => 'card_move_classifier.mention_without_closure', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'decision' => 'DL-436']);
    }

    /**
     * The draft → block_reason overlay ACTION for a pull_request event (DL-193), or
     * null when the action is not a draft trigger. Overlay only — no stage move:
     *  - `converted_to_draft`                        → 'set'   (add-if-missing marker)
     *  - `opened` / `reopened` with `draft === true` → 'set'   (a PR born a draft;
     *      `converted_to_draft` never fires for it — GitHub sends `opened` with the
     *      draft flag). The existing `opened` move still fires; overlay only adds the set.
     *  - `ready_for_review`                          → 'clear' (clear-if-ours)
     *
     * @param  array<mixed>  $payload
     */
    private function draftOverlayAction(string $eventType, array $payload): ?string
    {
        $action = substr($eventType, strlen('pull_request.'));
        if ($action === 'converted_to_draft') {
            return 'set';
        }
        if ($action === 'ready_for_review') {
            return 'clear';
        }
        if ($action === 'opened' || $action === 'reopened') {
            $pr = is_array($payload['pull_request'] ?? null) ? $payload['pull_request'] : [];

            return ($pr['draft'] ?? null) === true ? 'set' : null;
        }

        return null;
    }

    /**
     * One `kanban_block_reason` overlay target per correlated card (DL-193) — the
     * card id is the distinct target_id so bundled-card targets don't coalesce
     * (DL-003/DL-148), and the payload carries the repo (for the handler's board
     * resolution) and the set/clear action. No card correlates → no target (empty
     * list), exactly like the move path's un-linked no-op.
     *
     * On the uncorroborated title-only residual it ALSO carries the move path's
     * `card_token_uncorroborated` flag plus this event's `pr_number` — the evidence
     * the writeback's shared `CardTokenCorroboration` predicate gates on (card#5953).
     * (Named, not `{@see}`-linked: an FQCN in a docblock becomes a real `use` under
     * pint, and this classifier constructs nothing in that namespace.) Both
     * keys ride together and only on that residual, so an ordinary corroborated overlay
     * payload is byte-identical to before. `pr_number` rather than the move path's
     * `stamp_pr`: this overlay never stamps anything, and `kanban_dependabot_card`
     * already spells a plain event PR number that way.
     *
     * @param  array<mixed>  $payload
     * @return list<ReactionTarget>
     */
    private function blockReasonTargets(array $payload, string $repo, string $action, WritebackMapping $mapping, WritebackConfig $writeback): array
    {
        $resolution = $this->correlatedCardIds($payload, $repo, $mapping, $writeback, clearing: $action === 'clear');
        $corroboration = $resolution['uncorroborated']
            ? ['card_token_uncorroborated' => true, 'pr_number' => $this->prNumber($payload)]
            : [];

        $targets = [];
        foreach ($resolution['ids'] as $cardId) {
            $targets[] = ReactionTarget::make('kanban_block_reason', (string) $cardId, payload: array_merge([
                'repo' => $repo,
                'action' => $action,
            ], $corroboration));
        }

        return $targets;
    }

    /**
     * The DL correlation read, under the write it correlates for, so its shared `kanban_client.*`
     * rows say the op the same read says inside that write's handler (card#11223). No handler
     * runs yet, so `handler` stays null.
     *
     * @return list<int>
     */
    private function correlateDl(WriteOp $op, WritebackMapping $mapping, string $dl, ?string $sourceRepo): array
    {
        return BoardMoverScope::forOp($op, fn (): array => WritebackClientFactory::make()->correlateDl($mapping->boardId, $dl, $sourceRepo));
    }

    /**
     * The card ids a PR correlates to, for the draft overlay — the SAME DL→card /
     * card#-fallback resolution the move path uses (FR-7 try-in-order, incl. the
     * DL-218 conflict rule via {@see self::cardTokenVerdict()}): a DL that resolves wins (all
     * matching cards, one-to-many DL-148) when a co-present `card#` names one of them; a
     * `card#` naming a DIFFERENT card is a conflict, where the explicit `card#` wins (the
     * intended card gets the overlay, not the foreign-DL card); on a set, a DL with no
     * `card#` selects nothing (DL-511); an unresolved DL falls through to a present `card#`;
     * neither → empty. Deliberately does NOT log any FR-7 diagnostic
     * (precedence / conflict / DL-only / high-value-miss / fallthrough) — on an opened-as-draft
     * PR the move path already emits them for the same tokens, so repeating them here
     * would double-log the identical event.
     *
     * A DL-287 near-miss REFUSAL is inherited by a SET through the same predicate and with
     * the same silence: the overlay simply does not land on the DL's card (there is no
     * `card#` to fall through to — the token did not parse), and a pure-overlay action
     * carries no move outcome, so the move path never ran to say why. Naming it here
     * would be the double-log DL-218 split off, and the overlay is the lower-harm
     * surface (a marker, not a stage move) that ruling was made about.
     *
     * It shares {@see cardTokenResolution}, so the title-vs-branch rule (card#5287)
     * applies here too: an overlay never lands on a title's card when the branch names
     * a different one. Since card#5953 it also reports the uncorroborated TITLE-ONLY
     * residual, so {@see blockReasonTargets} can flag the target and the writeback's
     * shared `CardTokenCorroboration` predicate settle it at the handler on
     * the card's own evidence — the same mechanism the move path uses, not a second
     * one. Before that, the overlay inherited the RULE but not the GATE, and a
     * title-only `card#` could overlay a `block_reason` onto a card this PR had only
     * cited; the gate is a change to what the bridge accepts, so it was filed and
     * user-gated rather than widened alongside DL-270.
     *
     * `uncorroborated` describes the returned ids, so it is FALSE whenever a resolving
     * DL selected them: a DL picks its cards out of the board, never out of prose. It
     * is true only on the `card#` fallback with a prose-only token — mirroring the move
     * path, where {@see moveTargets} never carries the flag and only the card# return
     * does. It needs no "and a token was found" clause: {@see cardTokenResolution}
     * reports `uncorroborated` false whenever its `token` is null, and a null token
     * yields no ids for the flag to describe anyway.
     *
     * ONLY A SET IS GATED ON A CARD TOKEN (DL-511). With `$clearing`, a DL with no card token
     * still resolves to its cards, as it did before DL-511: a marker set before DL-511, or while
     * the title still named one of the DL's cards, must come off on `ready_for_review` or it pins
     * the card (DL-178). Every other verdict clears what it did before: the DL-287 refusal
     * nothing, and a `card#` naming a different card that card.
     *
     * @param  array<mixed>  $payload
     * @return array{ids: list<int>, uncorroborated: bool}
     */
    private function correlatedCardIds(array $payload, string $repo, WritebackMapping $mapping, WritebackConfig $writeback, bool $clearing): array
    {
        $dl = $this->dlToken($payload);
        $cardResolution = $this->cardTokenResolution($payload);
        $cardToken = $cardResolution['token'];
        if ($dl !== null) {
            $sourceRepo = $writeback->boardIsShared($mapping->boardId) ? $repo : null;
            $cardIds = $this->correlateDl(WriteOp::Write, $mapping, $dl, $sourceRepo);
            $verdict = $cardIds !== [] ? $this->cardTokenVerdict($cardResolution, $cardIds) : null;
            if ($verdict === CardTokenVerdict::DlWins || ($clearing && $verdict === CardTokenVerdict::NoCardToken)) {
                return ['ids' => $cardIds, 'uncorroborated' => false];
            }
        }

        return [
            'ids' => $cardToken !== null ? [$cardToken] : [],
            'uncorroborated' => $cardResolution['uncorroborated'],
        ];
    }

    /**
     * Branch-create push → `started` move target(s) (DL-160). Fires ONCE on the
     * creation of a branch (`payload.created === true`) whose ref carries a
     * `DL-NNN` or a card token ({@see DlTokenGrammar} / {@see CardTokenGrammar}
     * own which spellings those are — this path runs the very same parses),
     * so it codifies "work has begun"
     * from the artifact (the branch), not from any agent. Uses `created === true`
     * so a subsequent push to the same branch is a no-op (the move would otherwise
     * re-fire on every push). The handler's promote-from guard
     * (`started_from_stages`) makes a re-create / force-push of an old branch a
     * no-op too. Correlates tokens→card exactly as the PR path (FR-7 try-in-order,
     * incl. the DL-218 conflict rule via {@see self::cardTokenVerdict()}): a branch ref that
     * carries a resolving `DL-NNN` AND an explicit `card#` for a DIFFERENT card is a
     * conflict — the explicit `card#` wins (warn loudly, move + stamp the `card#`, and
     * do NOT stamp the foreign DL); a ref whose card token is present but UNREADABLE
     * beside a resolving DL refuses the `started` move instead (DL-287), since nothing
     * here can say which card the branch meant. No target when: not a created-branch
     * push, a dependabot branch, no token in the ref, the repo is unmapped, nothing
     * resolves, or the ref carries a DL and no card token (DL-511, warned).
     *
     * @param  array<mixed>  $payload
     */
    private function classifyPush(array $payload, string $scopeId): ClassifyResult
    {
        if (($payload['created'] ?? null) !== true) {
            return new ClassifyResult;   // not a branch creation → no-op (don't re-fire on every push)
        }
        $ref = is_string($payload['ref'] ?? null) ? $payload['ref'] : '';
        if (! str_starts_with($ref, 'refs/heads/')) {
            return new ClassifyResult;   // a tag or other ref, not a branch
        }
        $branch = substr($ref, strlen('refs/heads/'));
        if (str_starts_with($branch, 'dependabot/')) {
            return new ClassifyResult;   // dependabot branches carry no DL and track no card
        }

        $repo = $scopeId;
        $writeback = WritebackConfig::loadDefault();
        $mapping = $writeback?->mappingFor($repo);
        if ($mapping === null) {
            return new ClassifyResult;   // repo not configured for writeback
        }

        $dl = DlTokenGrammar::parse($branch);
        $cardState = $this->cardTokenState($branch);
        $cardToken = $cardState['token'];
        if ($dl === null && $cardToken === null) {
            $this->warnTokenNearMiss($branch, 'branch ref');

            return new ClassifyResult;   // no card-first token in the branch ref → un-linked, no-op
        }

        // A DL that resolved to a DIFFERENT card than a co-present card# (DL-218) is
        // FOREIGN to the card# card — excluded at stamp time, mirroring the move path.
        $conflictDl = null;

        // FR-7 try-in-order-with-fallback (framework #112): same resolution order as
        // the pull_request path — resolve on the OUTCOME of the DL, not its presence.
        if ($dl !== null) {
            // Repo-qualified (DL-167) only where ambiguity exists (DL-174) — same
            // shared-board conditional as the pull_request path above.
            $sourceRepo = $writeback->boardIsShared($mapping->boardId) ? $repo : null;
            $cardIds = $this->correlateDl(WriteOp::Move, $mapping, $dl, $sourceRepo);
            if ($cardIds !== []) {
                // DL-218 conflict (same rule + harm as the move path): a branch like
                // `card-4811-guard-DL-219` where DL-219 resolves elsewhere must not
                // hijack the `started` move to the DL's card. On a conflict the
                // explicit card# is authoritative — warn LOUDLY and fall through to the
                // card# path below. When the card# agrees the DL wins; when no card
                // token parses the DL starts nothing (DL-511).
                $verdict = $this->cardTokenVerdict($cardState, $cardIds);
                if ($verdict === CardTokenVerdict::NearMissRefusal) {
                    // DL-287 on this surface: a branch like `card_4811-guard-DL-9`.
                    // Same rule, same harm class (a `started` promotion of a card this
                    // branch never named), same plumbing — the handler owns the refusal
                    // so it alerts.
                    Log::warning('kanban_move_card: branch carries '.$dl.' (resolves to card(s) '.implode(',', $cardIds).') AND a card-SHAPED token that does not parse ('
                        .CardTokenGrammar::describe()."), which appears to name card#{$cardState['nearMissId']} — a DIFFERENT card. The {$dl} move onto card(s) "
                        .implode(',', $cardIds).' is REFUSED so a near-miss spelling cannot hijack it (near-miss card token, DL-287): '.$branch, ['catalog_id' => 'card_move_classifier.branch_dl_near_miss_card_token_refused', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move']);

                    return new ClassifyResult(targets: $this->moveTargets($cardIds, $repo, 'started', cardTokenNearMiss: true));
                }
                if ($verdict === CardTokenVerdict::NoCardToken) {
                    // DL-511 on this surface: the branch names a decision and no card, so
                    // it starts none. The near-miss probe runs for the reason the PR arm's does.
                    Log::warning('kanban_move_card: branch carries '.$dl.' (resolves to card(s) '.implode(',', $cardIds).') but names no card — a DL alone selects no card, so no move. '
                        .'Name the card this branch is for ('.CardTokenGrammar::describe().') to start it (DL-only subject, DL-511)', ['catalog_id' => 'card_move_classifier.branch_dl_only_no_card_token', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move']);
                    $this->warnTokenNearMiss($branch, 'branch ref');

                    return new ClassifyResult;
                }
                if ($verdict === CardTokenVerdict::DlWins) {
                    Log::info("kanban_move_card: branch carries both {$dl} and card#{$cardToken} — DL wins (FR-7 precedence); the card# names the same card, so nothing is dropped", ['catalog_id' => 'card_move_classifier.branch_dl_wins_same_card', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move']);

                    return new ClassifyResult(targets: $this->moveTargets($cardIds, $repo, 'started'));
                }
                Log::warning('kanban_move_card: branch carries '.$dl.' (resolves to card(s) '.implode(',', $cardIds).") AND a DIFFERENT card#{$cardToken} — treating the explicit card# as authoritative (foreign-DL-mention guard, DL-218); moving card#{$cardToken}, not the DL card(s)", ['catalog_id' => 'card_move_classifier.branch_card_over_foreign_dl', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move']);
                $conflictDl = $dl;   // foreign to the card# card → do not stamp it
                // fall through to the card# path below (do NOT return the DL targets)
            } elseif ($cardToken === null) {
                Log::warning("kanban_move_card: branch carries {$dl} but no card tracks it and no card# fallback token is present — no move (FR-7 high-value miss)", ['catalog_id' => 'card_move_classifier.branch_dl_without_card', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move']);
                // Nothing moves on this arm, so the near-miss line's "no move" clause
                // is true about this ref and the probe can honestly run (DL-287) —
                // the same honesty fix as the move path's arm.
                $this->warnTokenNearMiss($branch, 'branch ref');

                return new ClassifyResult;
            } else {
                Log::info("kanban_move_card: {$dl} resolved to no card — falling through to card#{$cardToken} (FR-7 try-in-order)", ['catalog_id' => 'card_move_classifier.branch_dl_no_card_fallthrough', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move']);
            }
        }

        // card#<task-id> (FR-7): native-id selection — DL absent, or present-but-
        // unresolved with a card# fallback. The token came from the branch REF, which
        // this install's own tooling minted, so it is corroborated by construction and
        // carries no `card_token_uncorroborated` flag — the title/prose surface that
        // needs the handler's card-side gate (card#5287) does not exist on a push.
        // Handler-guarded on readability + board membership beyond that.
        // Carries stamp refs (FR #3866) off the branch ref (no PR on a push).
        return new ClassifyResult(targets: [
            ReactionTarget::make('kanban_move_card', (string) $cardToken, payload: array_merge([
                'card_id' => $cardToken,
                'repo' => $repo,
                'outcome' => 'started',
            ], $this->stampRefs($branch, null, null, $conflictDl))),
        ]);
    }

    /**
     * Move outcome from GitHub-controlled fields only.
     *
     * @param  array<mixed>  $payload
     */
    private function outcome(string $eventType, array $payload): ?string
    {
        $action = substr($eventType, strlen('pull_request.'));
        if ($action === 'opened' || $action === 'reopened') {
            return 'opened';
        }
        if ($action !== 'closed') {
            return null;
        }
        $pr = is_array($payload['pull_request'] ?? null) ? $payload['pull_request'] : [];
        if (($pr['merged'] ?? false) !== true) {
            return PrOutcome::CLOSED_UNMERGED;
        }
        $base = is_array($pr['base'] ?? null) ? ($pr['base']['ref'] ?? '') : '';

        // The merged→stage decision lives in PrOutcome so the reconciler
        // (bridge:reconcile, DL-183) derives the identical outcome from REST state.
        return PrOutcome::forMergedBase(is_string($base) ? $base : '');
    }

    /**
     * The FLATTENED correlation surface — the PR title plus the head branch ref, as
     * one string — used where the two surfaces genuinely carry equal weight: the
     * `DL-NNN` match ({@see dlToken}), the sole-DL stamp derivation
     * ({@see stampRefs}), and the near-miss probe. The card token deliberately does
     * NOT use it: flattening is exactly what let a title token outrank the branch's,
     * so {@see cardTokenResolution} reads {@see prTitle} and {@see prHead} separately.
     *
     * @param  array<mixed>  $payload
     */
    private function titleAndHead(array $payload): string
    {
        return $this->prTitle($payload).' '.$this->prHead($payload);
    }

    /**
     * The PR title — prose, and one of the two card-token surfaces
     * ({@see cardTokenResolution} says what authority it carries).
     *
     * @param  array<mixed>  $payload
     */
    private function prTitle(array $payload): string
    {
        $pr = is_array($payload['pull_request'] ?? null) ? $payload['pull_request'] : [];

        return is_string($pr['title'] ?? null) ? $pr['title'] : '';
    }

    /**
     * The head branch ref — this install's OWN artifact, and the authoritative
     * card-token surface ({@see cardTokenResolution}).
     *
     * @param  array<mixed>  $payload
     */
    private function prHead(array $payload): string
    {
        $pr = is_array($payload['pull_request'] ?? null) ? $payload['pull_request'] : [];

        return is_array($pr['head'] ?? null) && is_string($pr['head']['ref'] ?? null) ? $pr['head']['ref'] : '';
    }

    /**
     * WHICH card this PR authorizes a write against, and how well corroborated that
     * claim is (card#5287 / DL-270). The card token (FR-7, framework v0.2.229) is the
     * native-kanban-task-id correlation channel for cards that carry no DL; the
     * accepted spellings are {@see CardTokenGrammar}'s, never re-listed here. What
     * this method owns is not the spelling but the AUTHORITY, because the token has
     * TWO surfaces and they do not carry the same weight:
     *
     *  - The HEAD BRANCH ref is minted by this install's own tooling
     *    (`board-card-start` → `card-<id>-slug`), so it is the authoritative referent
     *    for what the PR is work ON.
     *  - The TITLE is prose. A `card#NNNN` in it is as often a DESCRIPTIVE citation of
     *    another card — the normal consequence of agents citing each other's work —
     *    as it is a claim about this PR, and the two are lexically identical.
     *
     * Reading both as ONE string and taking `preg_match`'s single leftmost match let
     * the title (which sits first in the concatenation) silently OUTRANK the branch's
     * own correct token. That is the same hijack DL-218 closed one layer up for
     * DL-vs-`card#`, whose conflict predicate does not reach across the title/branch
     * boundary. So the DL-218 SHAPE is applied here (canon #5): the branch is
     * authoritative, and a DISAGREEING title token is foreign — refused and warned,
     * never silently picked. That refusal is of SELECTION only: on a merge, a card the
     * title CLOSES moves on its own closing form ({@see closingMoveTargets()}).
     *
     * `uncorroborated` marks the residual the branch cannot vouch for: a title token
     * that the head ref does not back — neither as a full token nor as the card's bare
     * id ({@see refCorroborates}), so nothing this install minted agrees with the
     * prose. Corroboration is deliberately WIDER than selection: a bare id in the ref
     * can confirm a token but never produce one. The classifier
     * deliberately does NOT settle that case — it turns on whether the CARD already
     * answers to another PR, which only the durable handler's existing `getCard` read
     * can say — so the flag rides the payload and {@see KanbanMoveCardHandler} gates
     * on it. Costing no read the handler does not already make is precisely why
     * accept-if-the-card-tracks-no-other-PR was the approved residual answer rather
     * than refuse-every-title-only-token.
     *
     * `nearMissId` is the THIRD state (card#6027 / DL-287): no surface produced a
     * token, but one of them carries a card-SHAPED spelling this grammar rejects, and
     * this is the id it appears to name. It is reported ONLY from the both-null arm —
     * a token that parses on either surface settles the question, so a malformed
     * spelling sitting beside it changes nothing about WHICH card is named. The branch
     * is read first for the same reason it outranks the title everywhere else here.
     * What a caller may do with the id is bounded at
     * {@see self::cardTokenVerdict()}: refuse or warn, never select.
     *
     * @param  array<mixed>  $payload
     * @return array{token: ?int, uncorroborated: bool, foreignTitleToken: ?int, nearMissId: ?int}
     */
    private function cardTokenResolution(array $payload): array
    {
        $title = $this->cardTokenState($this->prTitle($payload));
        $head = $this->cardTokenState($this->prHead($payload));
        $titleToken = $title['token'];
        $headToken = $head['token'];

        if ($headToken !== null) {
            return [
                'token' => $headToken,
                'uncorroborated' => false,
                // Null when the title agrees or names nothing — only a DISAGREEING
                // title token is foreign.
                'foreignTitleToken' => $titleToken !== $headToken ? $titleToken : null,
                'nearMissId' => null,
            ];
        }

        if ($titleToken === null) {
            return [
                'token' => null,
                'uncorroborated' => false,
                'foreignTitleToken' => null,
                'nearMissId' => $head['nearMissId'] ?? $title['nearMissId'],
            ];
        }

        return [
            'token' => $titleToken,
            'uncorroborated' => ! $this->refCorroborates($this->prHead($payload), $titleToken),
            'foreignTitleToken' => null,
            'nearMissId' => null,
        ];
    }

    /**
     * Does the head ref carry this card's BARE id — `fix/5287-slug` for a title that
     * says `card#5287`? Corroboration only. A bare number can CONFIRM a token the
     * title already produced; it can never SELECT a card by itself, which is exactly
     * why {@see CardTokenGrammar} requires the `card` prefix (or an ordinary
     * `chore/2026-cleanup` would correlate). Keeping bare ids on the confirm side
     * preserves that and adds no correlation channel.
     *
     * This is load-bearing for the dominant branch convention, and measuring it is
     * what stopped this guard from breaking ordinary work (card#5287): real branches
     * here are overwhelmingly `<type>/<id>-slug` (`fix/5915-…`, `test/5233-…`), which
     * carries NO card token. Requiring a full token in the ref would have made almost
     * every PR uncorroborated, and the handler gate then refuses any SECOND PR against
     * a card that already tracks a first one — which is routine (three merged PRs here
     * track card 5698). The approved residual says "no BRANCH CORROBORATION", and a ref
     * naming the id plainly corroborates it.
     *
     * Bound, stated rather than discovered later: a numeric branch can accidentally
     * corroborate a low-id card (`chore/bump-1-2-3` vs `card#2`). That only ever
     * RELAXES a guard which did not exist at all before this change, and never widens
     * what can be selected — so it is accepted, not defended against (canon #6).
     */
    private function refCorroborates(string $ref, int $cardId): bool
    {
        preg_match_all('/\d+/', $ref, $matches);
        foreach ($matches[0] as $run) {
            if (ltrim($run, '0') === (string) $cardId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Warn when text APPEARS to name a correlation token but the token doesn't
     * parse. An unparsed token is otherwise a silent no-op — the branch
     * publishes, the card never moves, nobody is told — exactly as high-value a
     * miss as an unresolvable DL (roundtable #48). Token-less text stays silent:
     * most branches/PRs legitimately carry neither token, and a bare space
     * before the id (`card 2`, `DL 239`) is deliberately NOT a near-miss — prose
     * like "supports card 2" in a PR title would warn.
     *
     * BOTH tokens are probed (card#5310). DL-234's argument — an unparsed token
     * is as high-value a miss as an unresolvable DL — was made about the DL
     * token BY NAME, and the DL half is the one that never got the fix: until
     * this, `DL_239` / `DL239` / `DLs-239` reached here and warned nothing. A
     * text can be a near-miss on both stems at once and then warns twice, once
     * per grammar; each line names its own accept-set, so a merged line would
     * have to pick one or restate both.
     *
     * WHICH SHAPES those are is each grammar's to say — both the accept-set the
     * warning renders and the probe that decides whether to warn at all
     * (DL-250). A hand-written accept-set here spent two releases telling
     * operators that glued `card123` does not correlate, months after DL-233
     * made it (card#5267); a hand-written probe here was silent on every plural
     * spelling.
     *
     * THE WHOLE-SUBJECT LIMIT (DL-234(e)) is the real gate, and it is a limit on
     * the CALL SITES, not on the both-null guard that used to be its only one: a
     * subject carrying a parsing `card#` beside a malformed `DL_239` moves its
     * card, so it is not in the silent-failure class this exists to catch — and
     * "no move" below would be a false statement about it. That limit STANDS;
     * what changed (card#5961) is that the cost it leaves — such a subject losing
     * its `dl_number` stamp — is no longer silent either. Naming a lost STAMP is a
     * different signal from naming a lost MOVE, so it is emitted where the stamp
     * is built ({@see stampRefs}) rather than by widening this guard.
     *
     * SINCE DL-287 the FR-7 no-move arms call this too — a DL that resolved to
     * nothing with no `card#` fallback moves nothing, so the limit is satisfied
     * there and the arm can finally say that the missing fallback was sitting in
     * the subject all along, misspelled. Those arms reach here with the DL PARSED,
     * which is why the per-stem parse check above is what makes the claim true
     * rather than the caller's guard.
     */
    private function warnTokenNearMiss(string $text, string $surface): bool
    {
        // Each stem is probed only where ITS OWN grammar found nothing. At the
        // both-null call site that is implied by the guard, so this is the same
        // answer it always gave there; what it buys is the DL-287 call sites, where
        // ONE stem resolved to nothing and the other parsed — a probe that asked
        // regardless would tell an operator a token that parsed does not parse.
        $nearMisses = [];
        if (CardTokenGrammar::parse($text) === null && CardTokenGrammar::looksLikeCardToken($text)) {
            $nearMisses['a card'] = CardTokenGrammar::describe();
        }
        if (DlTokenGrammar::parse($text) === null && DlTokenGrammar::looksLikeDlToken($text)) {
            $nearMisses['a DL'] = DlTokenGrammar::describe();
        }

        foreach ($nearMisses as $what => $accepted) {
            Log::warning("kanban_move_card: {$surface} appears to name {$what} but the token does not parse ({$accepted}) — no move (FR-7 near-miss): {$text}", ['catalog_id' => 'card_move_classifier.token_near_miss_no_move', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move']);
        }

        return $nearMisses !== [];
    }

    /**
     * The `DL-NNN` token from the PR title or head branch (the same convention
     * the board automation already uses), or null. The accepted spellings are
     * {@see DlTokenGrammar}'s, never re-listed here.
     *
     * @param  array<mixed>  $payload
     */
    private function dlToken(array $payload): ?string
    {
        return DlTokenGrammar::parse($this->titleAndHead($payload));
    }

    /**
     * The correlation refs to STAMP onto a moved card — the durable handler writes
     * them add-if-missing (FR #3866). Two callers: the `card#` fallback (which may
     * pass a resolving DL to stamp) and the DL-win path (which passes its resolved DL
     * as `$excludeDl` so the card is NOT re-stamped with the `dl_number` it already
     * carries — card#4852). Includes the DL token ONLY when EXACTLY ONE `DL-NNN`
     * appears in $text: a bundled / release-shaped PR carrying several DLs (or a
     * single FOREIGN, unresolved DL alongside a `card#` for a different card) must
     * never stamp one. `$excludeDl` is the same guard for the RESOLVED-foreign case
     * (DL-218) and for the DL-win case: a sole DL that is foreign to (or already on)
     * the target card is passed here to be dropped even though it is the lone match.
     * The PR number and URL are provenance included when present (this card's PR) —
     * add-if-missing at the handler protects an existing value, so a release PR whose
     * title merely names a feature card's DL cannot overwrite that card's own PR refs.
     *
     * THE LOST STAMP IS NOW NAMED (card#5961), and it is a different signal from
     * {@see warnTokenNearMiss}'s. That probe sits behind the both-null guard, so a
     * subject like `feat/card-3410-slug-DL_272` is silent there BY DECISION — this
     * event emits a move rather than no-opping, so the near-miss line's "no move"
     * clause would be false about it (DL-234(e)). What was ALSO silent is the
     * consequence at THIS site: `sole()` returns null on the malformed token and no
     * `stamp_dl` rides the target, so nothing carries a `dl_number` for the next
     * event to correlate by. The warning therefore belongs where the DL result is
     * CONSUMED.
     *
     * WHAT IT MAY CLAIM is bounded by where it is emitted — classify time. It says
     * a move is EMITTED, never that a card ends up moved: `KanbanMoveCardHandler`
     * can still refuse the target (the `getCard` 4xx arm, the
     * belongs-to-mapped-board guard, the uncorroborated-title-token gate, the
     * `started` no-regression guard). That is the same discipline the DL-148 note
     * above states for the conflict warning — what is always true HERE is what gets
     * said. The `dl_number` half needs no such hedge: the stamp is not in the
     * payload at all, so it cannot be written whatever the handler decides.
     *
     * The guard needs no "and a card token parsed" clause, which would defend
     * against an unreachable state (canon #6): both `card#`-path callers are reached
     * only with a non-null card token, and the DL-win caller passes a `$text` its
     * own non-null `$dl` was parsed out of — so `parse($text) === null` here IS the
     * card# path. A DL that parses but is not stamped — not SOLE (a bundled /
     * release-shaped subject), or excluded as `$excludeDl` on the DL-218 conflict
     * path — is deliberately NOT warned either: that DL is foreign to this card
     * by construction, not lost.
     *
     * @return array{stamp_dl?: string, stamp_pr?: int, stamp_pr_url?: string}
     */
    private function stampRefs(string $text, ?int $prNumber, ?string $prUrl = null, ?string $excludeDl = null): array
    {
        $refs = [];
        $sole = DlTokenGrammar::sole($text);
        if ($sole !== null && $sole !== $excludeDl) {
            $refs['stamp_dl'] = $sole;
        }
        if (DlTokenGrammar::parse($text) === null && DlTokenGrammar::looksLikeDlToken($text)) {
            Log::warning('kanban_move_card: a card token correlates, so this event moves a card rather than no-opping (the durable handler may still refuse it) — but the subject also carries a DL-shaped token that does not parse ('
                .DlTokenGrammar::describe().'), so no dl_number is stamped with the move (FR-7 lost DL stamp): '.$text, ['catalog_id' => 'card_move_classifier.dl_token_unparseable_no_dl_stamp', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'stamp']);
        }
        if ($prNumber !== null) {
            $refs['stamp_pr'] = $prNumber;
        }
        if ($prUrl !== null && $prUrl !== '') {
            $refs['stamp_pr_url'] = $prUrl;
        }

        return $refs;
    }

    /**
     * The PREVIOUS title of a retitled pull request (DL-328) — null on every action but
     * `pull_request.edited`, and on an `edited` that changed something else (a body, a
     * base). The ACTION gate is here because it is this classifier's; the payload narrowing
     * and the rule that decides what counts as evidence belong to
     * {@see TitleChangeEvidence}, hoisted there at DL-341's second reader (the coord-card
     * `issues.edited` arm) so the two arms cannot drift on a string a card-name write is
     * gated on. Behaviour is unchanged by that hoist.
     *
     * ⭐ That string is EVIDENCE, not decoration: it is the exact name the bridge stamped
     * on the card it minted for this PR, so a card whose name still equals it byte for byte
     * has not been touched by anyone since. That is the whole authorship test the restamp
     * gates on ({@see KanbanDependabotCardHandler}), and it is why the previous title is
     * carried on the target instead of being recomputed from anything at write time.
     *
     * @param  array<mixed>  $payload
     */
    private function retitledFrom(string $eventType, array $payload): ?string
    {
        if ($eventType !== 'pull_request.edited') {
            return null;
        }

        return TitleChangeEvidence::previousTitle($payload);
    }

    /**
     * A dependabot PR, detected by its own branch namespace (`dependabot/*`).
     *
     * @param  array<mixed>  $payload
     */
    private function isDependabot(array $payload): bool
    {
        return str_starts_with($this->prHead($payload), 'dependabot/');
    }

    /**
     * The PR number (the dependabot-card correlation key), or null.
     *
     * @param  array<mixed>  $payload
     */
    private function prNumber(array $payload): ?int
    {
        $pr = is_array($payload['pull_request'] ?? null) ? $payload['pull_request'] : [];
        $n = $pr['number'] ?? null;

        return is_numeric($n) ? (int) $n : null;
    }

    /**
     * The PR's `html_url` — the `pr_url` correlation ref (card#4852), which drives
     * kanban's multi-repo by-ref `source` derivation. Null when absent (e.g. a push,
     * which carries no PR).
     *
     * @param  array<mixed>  $payload
     */
    private function prUrl(array $payload): ?string
    {
        $pr = is_array($payload['pull_request'] ?? null) ? $payload['pull_request'] : [];
        $url = $pr['html_url'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }
}
