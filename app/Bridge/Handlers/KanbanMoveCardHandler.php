<?php

namespace App\Bridge\Handlers;

use App\Bridge\Contracts\DeclaresWriteOp;
use App\Bridge\Contracts\DurableReaction;
use App\Bridge\Contracts\Handler;
use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Support\RefusalContext;
use App\Bridge\Writeback\BoardMoverScope;
use App\Bridge\Writeback\CardMove;
use App\Bridge\Writeback\CardMoveRequest;
use App\Bridge\Writeback\CardNote;
use App\Bridge\Writeback\CardNoteRecorder;
use App\Bridge\Writeback\CardTokenCorroboration;
use App\Bridge\Writeback\CorrelationRefStamper;
use App\Bridge\Writeback\KanbanClient;
use App\Bridge\Writeback\MappedBoardGuard;
use App\Bridge\Writeback\OwnerlessStart;
use App\Bridge\Writeback\PinGuard;
use App\Bridge\Writeback\PrCorrelationCommenter;
use App\Bridge\Writeback\ProgramCardGuard;
use App\Bridge\Writeback\PrOutcome;
use App\Bridge\Writeback\ReleaseGateHold;
use App\Bridge\Writeback\WritebackAlertNotifier;
use App\Bridge\Writeback\WritebackClientFactory;
use App\Bridge\Writeback\WritebackConfig;
use App\Bridge\Writeback\WritebackMapping;
use App\Bridge\Writeback\WriteOp;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Move a kanban card to a workflow stage — the bridge's first WRITEBACK
 * (FR #2016 / DL-009/020). DURABLE: a failed move must not be silently dropped,
 * so it implements DurableReaction (runs first, through the owed-write queue,
 * which keeps a write whose throw escapes owed — see the TRANSIENT arm below), and
 * it is IDEMPOTENT (no-op when the card is already in the target stage), as the
 * marker contract requires.
 *
 * The classifier (correlation) supplies WHICH card + the repo + the
 * GitHub-controlled outcome in the payload; the BOARD + STAGE come exclusively
 * from operator config (`writeback.json`), keyed on the outcome — the webhook
 * body can't choose a board or stage (DL-009).
 *
 * ⭐ Since card#9850 / DL-404 the BOARD is chosen from among the boards that config
 * DECLARES, by asking which of them the card is on. A coordination repo's pull requests
 * cite cards on several boards, so a mapping's single `board_id` could not name the right
 * destination and the sprint card a branch cited was never moved; the mapping now supplies
 * the declared SET and the per-board stage semantics, and the card supplies which member of
 * that set. It is still config that decides — the set is closed, the lookups are
 * board-scoped, and a card in none of them is REFUSED rather than written to a fallback
 * board. A mapping declaring one board behaves exactly as it did.
 *
 * Two failure modes, treated
 * differently:
 *  - TRANSIENT / operator-fixable (missing-or-insecure writeback token, a
 *    kanban API error that is not a permanent refusal) → THROW out of handle()
 *    to the owed-write queue (card#10849 / DL-440, `OwedWriteQueue`), which
 *    keeps the write OWED either way. ⭐ A RATE LIMIT (408/429) on ANY call
 *    here — the board-scoped lookup, getCard, the no-regression order read,
 *    the move PATCH, the ref stamp — answers 200 and the bridge retries the
 *    write itself. Any other transient failure that leaves handle() answers
 *    5xx; the subject's next event or the retry sweep retries it, and so does
 *    a redelivery where the upstream redelivers — GitHub, which delivers this
 *    handler's events, never does (DL-183).
 *  - PERMANENT / refused (writeback off, no repo mapping, no stage for the
 *    outcome, the card id does not RESOLVE on the mapped board (refused by the board-scoped
 *    check before the card is read at all — card#8375), the card kanban handed back is NOT on
 *    the mapped board, the card is PINNED against
 *    auto-movement on an outcome that is not one of the two operator-ruled overrides
 *    (DL-178, card#8289 — see the consult in handle()), the card carries the `program` tag and
 *    is therefore a PARENT naming several legs that no one pull request may speak for
 *    (card#9929 — {@see ProgramCardGuard}, the one refusal here that withholds the STAMP as
 *    well as the move), an uncorroborated title-only
 *    `card#` names a card that already tracks a PR not provably this one (DL-270/DL-429),
 *    or the subject carried an unreadable card-shaped token naming some other card —
 *    DL-287) → alert + log + NO-OP.
 *    These can never succeed, so 5xx-retrying would storm; the dispatch acks (a refused
 *    move is not a delivery failure). The card-not-on-mapped-board case is the
 *    security guard (belongs-to-mapped-board) and is logged as a refusal. Every
 *    permanent refusal here pairs its log with a live signal via one primitive
 *    (WritebackAlertNotifier::warnAndNotify — or, on the arms that must withhold an
 *    unverified card id from the push, its identically-pairing twin
 *    warnAndNotifyCardIdWithheld, DL-314 — rather than opting in per site, DL-274).
 *
 * Payload: card_id (int), repo ("owner/repo"), outcome (one of
 * WritebackConfig::OUTCOMES, PLUS the handler-internal `reopened` — DL-195 — which
 * has no config stage of its own and reuses the `opened` stage), and the optional
 * `card_token_uncorroborated` flag (card#5287 / DL-270 — the classifier found the
 * `card#` in the PR TITLE only, with nothing agreeing in the head branch, so this
 * handler corroborates it against the pull request the card already tracks — its
 * `pr_url`'s repo AND number (DL-429), never a bare `pr_number` alone — before writing
 * anything: {@see CardTokenCorroboration}, shared with the draft-overlay handler since
 * card#5953) and the optional `card_token_near_miss` flag (card#6027 / DL-287 — the
 * classifier could not tell whether the subject's UNREADABLE card token named this
 * card, so the move is refused here, where a permanent refusal alerts). Any payload
 * board_id/stage_id is IGNORED — the config mapping is authoritative.
 *
 * A `merged_to_main` move is withheld, after every other guard, for a repo whose release gate
 * owns Released or whose declaration cannot be read ({@see ReleaseGateHold}, DL-507).
 *
 * The `started` outcome (branch-create push, DL-160) carries its own no-regression
 * guard: it only promotes a card whose current stage is in the mapping's
 * `started_from_stages` (the board's Backlog/Prioritized stages).
 *
 * The four PR outcomes (opened / merged / merged_to_main / closed_unmerged) carry a
 * generalized no-regression guard (#2935, DL-163): a stale or redelivered
 * pull_request event — or a release PR whose title carries a card's DL-NNN — must
 * not drag a card backward (e.g. opened→In-Review on a card already Released). The
 * board's workflow-stage ORDER (positions, read from preload) is the authority;
 * `closed_unmerged` is the lone legitimately-backward outcome AMONG THE FOUR PR
 * outcomes and is allowed to regress UNLESS the card has reached a terminal
 * (Shipped/Released) stage. Fail-open when the order can't be read, so the guard
 * never breaks the writeback — except a RATE-LIMITED read, which requeues the move instead
 * (card#10849 / DL-440). (The opt-in `reopened` outcome below is a fifth,
 * handler-internal, deliberately-backward move — scoped to the abandon stage.)
 * ⚠ Since card#10850 / DL-436 the built-in classifier emits no `closed_unmerged` move
 * ({@see PrOutcome::movesCard()}); its arms here serve only a custom classifier that still
 * emits one.
 *
 * The `reopened` outcome (opt-in `revive_on_reopen`, DL-195) is the writeback's other
 * legitimately-backward move: a reopened PR revives its card from the mapped
 * `closed_unmerged` (abandon) stage back to the `opened` stage — a stage the writeback no
 * longer parks a card in since DL-436, so what it revives was put there by a person or
 * before DL-436. The guard allows that backward move ONLY from the abandon stage
 * (terminal-safe — a Shipped/Released card is never there); elsewhere `reopened` is
 * forward-only like `opened`. A marker-gated override alert (notifyRevive) fires after
 * the move.
 *
 * A refusal about WHICH CARD an event is about — a near-miss token, a card id off the mapped board,
 * a card on another board, an uncorroborated title token, a correlation ref not stamped — is ALSO
 * reported on the pull request itself (DL-390), through {@see PrCorrelationCommenter} at the site
 * that decided it. That report never throws and never changes the outcome decided here.
 */
final class KanbanMoveCardHandler implements DeclaresWriteOp, DurableReaction, Handler
{
    private WritebackAlertNotifier $alerts;

    /**
     * Per-instance memo of a board's stage order (the no-regression guard's
     * preload read), keyed by boardId. A bundled PR/DL correlating to N cards
     * emits N `kanban_move_card` targets that all resolve through THIS singleton
     * handler (HandlerRegistry holds one instance) in one request — and, being on
     * the same mapped board, would each re-fetch the identical `/preload.json`.
     * Memoizing collapses that to one read per board. Request-scoped: the bridge
     * runs synchronously per PHP-FPM request, so the singleton — and this memo —
     * lives exactly one request, within which the board's stage order is stable.
     * (This is the handler's only mutable request-state; a future Octane migration
     * — which persists singletons across requests — would need to reset it between
     * requests to avoid serving a stale order.)
     *
     * @var array<int, array<int, float>>
     */
    private array $stageOrderMemo = [];

    private PrCorrelationCommenter $comments;

    private ReleaseGateHold $releaseGate;

    private CardNoteRecorder $notes;

    private CorrelationRefStamper $stamper;

    public function __construct(?WritebackAlertNotifier $alerts = null, ?PrCorrelationCommenter $comments = null)
    {
        $this->alerts = $alerts ?? new WritebackAlertNotifier;
        $this->comments = $comments ?? new PrCorrelationCommenter;
        $this->releaseGate = new ReleaseGateHold($this->alerts);
        $this->notes = new CardNoteRecorder($this->alerts);
        $this->stamper = new CorrelationRefStamper($this->alerts, $this->comments, $this->notes);
    }

    public function writeOp(ReactionTarget $target): WriteOp
    {
        return WriteOp::Move;
    }

    public function handle(ReactionTarget $target, AgentConfig $agent): void
    {
        $payload = $target->payload;
        $cardId = $payload['card_id'] ?? null;
        $repo = $payload['repo'] ?? null;
        $outcome = $payload['outcome'] ?? null;
        // A malformed payload is a deterministic CLASSIFIER bug — permanent, so it
        // must NOT throw (a durable throw → 5xx → ~11-day retry-storm of an event
        // that fails identically every time). Log + no-op; the operator fixes the
        // classifier (the event couldn't be moved anyway — we don't know the card).
        if (! is_int($cardId) && ! (is_string($cardId) && ctype_digit($cardId))) {
            $this->alerts->warnAndNotify(
                'move_card.card_id_not_int',
                'kanban_move_card: payload.card_id is not an integer; ignoring',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'payload' => $payload],
                is_string($repo) ? $repo : '', is_string($outcome) ? $outcome : '', null, 'card_id_not_int',
            );

            return;
        }
        $cardId = (int) $cardId;
        if (! is_string($repo) || $repo === '' || ! is_string($outcome) || $outcome === '') {
            $this->alerts->warnAndNotify(
                'move_card.repo_or_outcome_invalid',
                'kanban_move_card: payload.repo and payload.outcome must be non-empty strings; ignoring',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $cardId],
                is_string($repo) ? $repo : '', is_string($outcome) ? $outcome : '', $cardId, 'repo_or_outcome_invalid',
            );

            return;
        }

        $writeback = WritebackConfig::loadDefault();
        if ($writeback === null) {
            // No writeback.json — the move can't be configured; a target reached
            // us anyway. Permanent: log + no-op (don't 5xx-retry a config gap).
            // Degrades to log-only: with no writeback.json the notifier has no
            // alert_channel to load, so this branch is inherently quiet (documented
            // in docs/writeback.md). The call is kept for symmetry/correctness.
            $this->alerts->warnAndNotify(
                'move_card.writeback_not_configured',
                'kanban_move_card: writeback is not configured (no writeback.json); ignoring move',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $cardId, 'repo' => $repo],
                $repo, $outcome, $cardId, 'writeback_not_configured',
            );

            return;
        }

        $mapping = $writeback->mappingFor($repo);
        if ($mapping === null) {
            Log::info('kanban_move_card: no writeback mapping for repo; ignoring', ['catalog_id' => 'move_card.repo_not_mapped', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'repo' => $repo, 'card_id' => $cardId]);

            return;
        }
        // Won't-Do-revival (DL-195): the `reopened` move outcome has NO config stage of its
        // own — it reuses the `opened` (In-Review) stage. Resolve it explicitly so
        // stageFor('reopened')===null doesn't no-op the revival at the guard below.
        $stageOutcome = $outcome === PrOutcome::REOPENED ? 'opened' : $outcome;
        // The CHEAP necessary condition, asked before a client exists so a repo that maps no
        // stage for this outcome still no-ops with no request and no token resolution — which
        // is what it has always done. On a single-board mapping this IS `stageFor() !== null`;
        // on a multi-board one (card#9850 / DL-404) it asks the same question of the union,
        // because WHICH stage this move writes is not knowable until the board the card is
        // actually on has been established below. The sufficient condition is re-asked there.
        if (! $mapping->anyDeclaredBoardMaps($stageOutcome)) {
            Log::info('kanban_move_card: no stage mapped for outcome; ignoring', ['catalog_id' => 'move_card.no_stage_mapped', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'repo' => $repo, 'outcome' => $outcome, 'card_id' => $cardId]);

            return;
        }

        // A NEAR-MISS card token (card#6027 / DL-287): the classifier resolved this
        // move from a DL while the subject also carried a card-SHAPED token that does
        // not parse and does not name any card the DL resolved to. It cannot select on
        // that spelling (it is not a token) and must not let the DL win either — that
        // is the card#4811 hijack with the conflict guard switched off — so the move is
        // permanently REFUSED here, where the refusal pairs its log with a live signal.
        // Refused before the client is built: this needs no card read, and a
        // missing/insecure token must not 5xx-retry an event that is refused anyway.
        if (($payload['card_token_near_miss'] ?? null) === true) {
            $this->alerts->warnAndNotify(
                'move_card.card_token_near_miss',
                'kanban_move_card: REFUSED — the subject carries a card-shaped token that does not parse and names a card the DL did not resolve to, so which card this event is about is unknown (near-miss card token)',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $cardId, 'repo' => $repo, 'outcome' => $outcome],
                $repo, $outcome, $cardId, 'card_token_near_miss',
            );
            $this->comments->report($payload, 'card_token_near_miss', $mapping);

            return;
        }

        $client = WritebackClientFactory::make();   // throws (→ 5xx) on a missing/insecure token or base url

        // SECURITY (tenant scope, card#8375): establish that this card id is on the
        // operator-mapped board BEFORE reading the card at all. `payload.card_id` is a
        // literal parsed out of author-controlled text against a kanban id space that is
        // GLOBAL across every board on the instance, and `getCard` below names no board —
        // so without this the boundary's precondition was a SUCCESSFUL CROSS-TENANT READ,
        // and what actually stopped a foreign id was whatever the writeback token's scope
        // happened to be rather than anything in this file. The rule, the board-scoped
        // lookup and the refusal report live in MappedBoardGuard with the post-read compare
        // below, which stays: this one decides whether we may READ the card, that one
        // decides whether we may WRITE the row we got, and only that one can record the
        // (card board, mapped board) divergence pair — a refusal here never learns the
        // card's board, which is the point of refusing before the read.
        //
        // ⭐ AND IT IS ALSO WHERE THE DESTINATION BOARD IS DECIDED (card#9850 / DL-404). A
        // coordination repo's PRs cite cards on SEVERAL boards, so the repo cannot supply the
        // board: the repo mapping supplies the STAGE SEMANTICS and the CARD supplies the
        // BOARD. The guard asks each board the mapping declares, in order, with the same
        // board-scoped lookup, and NARROWS $mapping IN PLACE onto the one the card was
        // established on — so `$mapping->stageFor()`, `$mapping->boardId`, the `started`
        // promote-from / unpark sets and the board-order read below all speak about the board
        // actually written to. On a mapping with one
        // declared board (every mapping written before that key existed) it narrows onto the
        // same object and issues the same single request.
        $refusal = '';
        if (MappedBoardGuard::refusesCardIdOutsideMappedBoard($this->alerts, $client, $mapping, 'kanban_move_card', $cardId, $repo, $outcome, $refusal)) {
            // Only the foreign-id verdict is the PR's to hear about; the commenter drops the
            // install-fault reasons this guard can also refuse under.
            $this->comments->report($payload, $refusal, $mapping);

            return;
        }

        // The SUFFICIENT condition, now that the board is known: a declared board need not map
        // every outcome (a board whose cards this repo only ever ships, say), and a stage id is
        // meaningful only on its own board — so the stage comes from the RESOLVED board's map
        // and nowhere else. Unreachable on a single-board mapping, where the check above
        // already answered for the one board there is.
        $stageId = $mapping->stageFor($stageOutcome);
        if ($stageId === null) {
            Log::info('kanban_move_card: no stage mapped for this outcome on the declared board the card is on; ignoring', [
                'catalog_id' => 'move_card.no_stage_mapped_on_card_board',
                'handler' => BoardMoverScope::handler(),
                'webhook_event_id' => BoardMoverScope::webhookEventId(),
                'op' => 'move',
                'repo' => $repo, 'outcome' => $outcome, 'card_id' => $cardId, 'board' => $mapping->boardId,
            ]);

            return;
        }

        // A kanban 4xx (deleted card, a stage that doesn't exist on the card's
        // board) is PERMANENT — log + no-op, never 5xx-retry it. A rate limit
        // (408/429), a 5xx, a timeout or a connection error is transient: throw,
        // and the owed-write queue keeps the write owed (class docblock).
        try {
            $card = $client->getCard($cardId);
        } catch (RequestException $e) {
            if (RefusalContext::isPermanent($e)) {
                // 404 and 403 are DIFFERENT operator hypotheses. What each status does and
                // does NOT establish is owned by RefusalContext::readReason()'s docblock; read it
                // there rather than from a second copy that can drift out of step with the
                // message below.
                //
                // ⭐ THE FOREIGN-CARD-ID HYPOTHESIS IS RULED OUT ON THIS ARM (card#8375), and
                // by a measurement rather than by an assumption: the board-scoped check above
                // has already read this id back off the mapped board, so a 403 here can no
                // longer mean "somebody else's card". That is what the deferred option in
                // DL-314 was for. Since card#8415 the draft-overlay twin makes the same check
                // and narrows the same way.
                //
                // ⛔ THE CHANNEL COPY STILL CARRIES NO CARD ID (DL-314, card#7846). The
                // withholding is keyed on THE READ FAILED, not on the foreign hypothesis:
                // this arm holds an id whose card it could not read, and the `Log::warning`
                // context is the local operator's surface for it while the channel is the one
                // that can reach a party the id is not about.
                $refusal = RefusalContext::from($e);
                $message = match ($refusal['status']) {
                    404 => 'kanban_move_card: getCard 404 — no such card (deleted, or an id that never existed); ignoring (see `body` for the reason kanban gave)',
                    403 => 'kanban_move_card: getCard 403 — this writeback token could not read a card the board-scoped check above just read back off the mapped board, so a foreign install\'s card id is EXCLUDED here: what is left is this token\'s own access to this card (a per-card authorization the board-scoped search does not apply, or a card that changed board between the two reads). Ignoring (see `body` for the reason kanban gave); the card id is in this log line only, never in the alert channel',
                    default => 'kanban_move_card: getCard refused by kanban (4xx) — ignoring (see `body` for the reason kanban gave)',
                };
                $this->alerts->warnAndNotifyCardIdWithheld(
                    'move_card.getcard_4xx',
                    $message,
                    ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $cardId] + $refusal,
                    $repo, $outcome, RefusalContext::readReason('getcard', $e),
                );

                return;
            }
            throw $e;   // transient → stays owed (class docblock)
        }

        // SECURITY (belongs-to-mapped-board, DL-009): refuse to move a card that isn't
        // on the operator-mapped board for this repo. Permanent refusal — alert + log +
        // no-op, never retry. The compare AND its report live in one primitive shared
        // with the block-reason and coord-move arms (DL-292, card#7138), so the rule
        // cannot diverge across the three the way its severity once did (card#7133).
        // NOT redundant with the board-scoped check above (card#8375), and kept for two
        // reasons: it decides on the ROW ACTUALLY WRITTEN TO rather than on a row read a
        // request earlier, and it is the only arm that records the (card board, mapped
        // board) divergence. Its refused set on this path is expected to be EMPTY.
        if (MappedBoardGuard::refuses($this->alerts, $card, $mapping, 'kanban_move_card', $cardId, $repo, $outcome)) {
            $this->comments->report($payload, MappedBoardGuard::REASON, $mapping);

            return;
        }

        // PARENT-CARD refusal (card#9929, rt#522 ask 3): the card carries the `program` tag,
        // so it names SEVERAL LEGS rather than one deliverable and no single pull request's
        // outcome may speak for it. Permanent refusal — alert + log + NO write of any kind.
        //
        // ⛔ PLACED UPSTREAM OF EVERY STAMP CALL SITE, and that is the point rather than a
        // preference. The stamp sites below are reached from the already-in-stage
        // self-heal, the PIN refusal, the release-gate hold and the completed move — so the pin,
        // which is the only thing an operator can put on a parent today, leaves the stamp half
        // of this defect wide open by design (it governs the STAGE, not the refs; see the
        // consult's own comment below). Consulting beside the pin would inherit exactly that.
        // Placed after the two board guards, which are the security boundary and stay first,
        // and before the DL-270 corroboration arm, which writes a card NOTE: on a parent the
        // accurate report is "cite a leg", not "this card already tracks another PR".
        if (ProgramCardGuard::refuses($this->alerts, $card, 'kanban_move_card', "{$outcome} move and correlation stamp", $cardId, $repo, $outcome, ['current_stage' => $card['workflow_stage_id'] ?? null])) {
            return;
        }

        // What the card's stored refs name relative to this event (DL-429 r4) — classified
        // ONCE, here, for every surface below that reports on them: the refusal's log, note
        // and PR comment, and the stamp's decision and drop note on the three stamp paths.
        $move = new CardMove(new CardMoveRequest($cardId, $repo, $outcome, $payload), $mapping, $client, $card, $stageId);

        // An UNCORROBORATED title-only `card#` (card#5287 / DL-270). The classifier
        // found the token in the PR TITLE and nothing agreeing with it in the head
        // branch — the only surface this install mints itself — so the PR's prose is
        // the sole claim that this PR is work on this card. A descriptive citation of
        // ANOTHER card ("… — supersedes card#5139") is lexically identical to that
        // claim, and when the cited card is on the SAME mapped board every guard above
        // passes: the read succeeds, the board matches, and somebody else's card moves.
        // So corroborate with evidence the card already carries — accept only when it
        // tracks NO PR yet, or already tracks THIS one. Placed before the
        // already-in-stage self-heal because that branch STAMPS, and a refused move
        // must set no FIELD at all — not the stage, not a correlation ref. The card
        // NOTE below is the one thing it does write (card#7064), and deliberately:
        // it appends a comment ROW, touching no value any correlation reader keys on,
        // so the refusal is reported without being weakened. Reachable only when the
        // card already tracks a pull request not provably THIS one — a different one, or
        // a bare pr_number equal to this PR's whose repo nothing confirms (DL-429); the
        // gate's own predicate — so a title citing an uncorrelated card still writes
        // nothing whatsoever.
        // Permanent refusal: log + no-op, never retry.
        if (CardTokenCorroboration::refuses($payload['card_token_uncorroborated'] ?? null, $card, $repo, $payload['stamp_pr'] ?? null)) {
            $this->alerts->warnAndNotify(
                'move_card.card_token_uncorroborated',
                'kanban_move_card: REFUSED — the card# token appears only in the PR title, with no corroborating token in the head branch, and '.CardTokenCorroboration::refusalCause($move->storedRef),
                [
                    'handler' => BoardMoverScope::handler(),
                    'webhook_event_id' => BoardMoverScope::webhookEventId(),
                    'op' => 'move',
                    'card_id' => $cardId, 'repo' => $repo, 'outcome' => $outcome,
                    'card_pr_number' => CardTokenCorroboration::cardPr($card),
                    'card_pr_url' => CardTokenCorroboration::cardPrUrl($card),
                    'event_pr_number' => $payload['stamp_pr'] ?? null,
                ],
                $repo, $outcome, $cardId, 'card_token_uncorroborated',
            );
            // The alert wakes the operator and the log is the durable record; neither is
            // visible to somebody reading the CARD, which is where the missing correlation
            // is looked for (card#7064). Recorded after the log, and never instead of it.
            $this->notes->record(CardNote::refusedUncorroboratedMove($cardId, $repo, $card, $payload['stamp_pr'] ?? null, $move->storedRef), $move);
            $this->comments->report($payload, 'card_token_uncorroborated', $mapping, ['stored' => $move->storedRef]);

            return;
        }

        if (($card['workflow_stage_id'] ?? null) === $stageId) {
            // Self-heal: the move is a no-op (already here), but a card# fallback card
            // may still be missing its correlation refs — stamp add-if-missing (#3866).
            $this->stamper->stamp($move);

            return;   // idempotent: already in the target stage
        }

        // Auto-unpark (DL-194): from an `unpark_from_stages` stage a branch-cut is an
        // unambiguous "work has begun" signal, so a `started` move promotes a pinned
        // card anyway (a compensating alert fires after the move). Computed HERE rather
        // than inside the `started` block below because it is one of the two exceptions
        // the pin consult takes — a pure read of the card already in hand, no request.
        $unparkStages = $mapping->unparkFromStages ?? [];
        $current = $card['workflow_stage_id'] ?? null;
        $isUnpark = $outcome === 'started' && in_array($current, $unparkStages, true);

        // Won't-Do-revival (DL-195): a `reopened` PR whose card CURRENTLY sits in the
        // mapped `closed_unmerged` (abandon) stage is revived to the `opened` (In-Review)
        // stage — the backward move the DL-163 guard below otherwise refuses. Detected
        // here so the post-move alert can fire; the guard carve-out is in isRegressiveMove.
        // Terminal-safe by construction: a Shipped/Released card is never in the abandon
        // stage (and GitHub can't reopen a merged PR). `reopened` reaches the handler only
        // when the mapping opted in (the classifier emits `opened` otherwise), so revive-off
        // is byte-identical. Anywhere else, a `reopened` move behaves exactly like `opened`.
        $isRevive = false;
        if ($outcome === PrOutcome::REOPENED) {
            $abandon = $mapping->stageFor(PrOutcome::CLOSED_UNMERGED);
            $isRevive = is_int($current) && $abandon !== null && $current === $abandon;
        }

        // Pinned-card opt-out (cross-mover contract, agent-board-framework PR #113 /
        // DL-178): never auto-move a card a human has parked — a non-empty block_reason
        // OR a `no-automove` tag. ON EVERY OUTCOME (card#8289): this consult used to sit
        // INSIDE the `started` block below, so a merge PATCHed a pinned card to the
        // shipped stage while `bridge:reconcile` (unconditional, all outcomes) and the
        // release-promote sweep both skipped it — the backstop could not even repair what
        // the event path had done. The predicate is a property of the CARD, not of the
        // event, so it is consulted once for all six outcomes the handler can receive
        // (`started` / `opened` / `merged` / `merged_to_main` / `closed_unmerged`, plus
        // the handler-internal `reopened`). `closed_unmerged` is included deliberately:
        // it is the lone legitimately-backward outcome, and a hold holds in both
        // directions — a pin that blocked forward moves only would be this same defect
        // one layer down.
        //
        // TWO exceptions, both operator-ruled, both alerting after the move they
        // override: the DL-194 unpark and the DL-195 revive (DL-195 alternative (b),
        // "respect the pin (refuse + alert)", was REJECTED by the operator in favour of
        // override+alert — a reopen is a "work resumed" signal). A non-revival `reopened`
        // is forward-only like `opened` and is held like one.
        //
        // The pin governs the card's STAGE, not its correlation refs, so the refusal
        // STAMPS and returns rather than returning bare. `bridge:reconcile` reconciles
        // only a card carrying a resolvable (repo, PR); dropping the stamp too would put
        // the pinned card outside that population, and since GitHub delivers each PR
        // event exactly once the backstop could never repair the move after the human
        // lifted the pin — the hold would be a severance, not a pause. This is the one
        // refusal here that stamps, and it is the one whose reason casts no doubt on
        // WHICH card the event is about (contrast the DL-270 arm above, which must set no
        // field at all precisely because card identity is what is in question).
        // Loud so a refused move stays visible — and the report lives in the predicate's
        // own class since card#8523 (`PinGuard::refuses`, the MappedBoardGuard pairing), so no
        // writer that consults the pin can drift on reason code or log level. `PinGuard`'s
        // docblock owns that population and the grep that re-derives it; no count here. The
        // two overrides are tested FIRST, before the consult: `refuses()` REPORTS as well as
        // answers, so asking it about a move we are about to make anyway would alert on it.
        if (! $isUnpark && ! $isRevive
            && PinGuard::refuses($this->alerts, $card, 'kanban_move_card', "{$outcome} move", $cardId, $repo, $outcome, ['current_stage' => $current])) {
            $this->stamper->stamp($move);

            return;
        }

        // No-stage-regression guard for the branch-create `started` outcome
        // (DL-160). A `started` move must only PROMOTE a card from the board's
        // Backlog/Prioritized stages — never drag an already-progressed
        // (In-Review/Shipped/Released) card backward. Re-creating or force-pushing
        // an old branch re-fires the push event; this keeps that a no-op. The
        // allowed source stages are operator config (`started_from_stages`); with
        // none set we can't know what's safe to promote from, so we refuse
        // (fail-closed, mirroring the DL-026 "don't silently do the wrong thing").
        if ($outcome === 'started') {
            // The promote-from set is the union of the (refuse-if-pinned) started
            // stages and the (move-if-pinned) unpark stages — both null-coalesced to
            // []. Both absent ⇒ [] ⇒ refuse (DL-160 fail-closed preserved).
            $allowed = array_merge($mapping->startedFromStages ?? [], $unparkStages);
            if ($allowed === [] || ! in_array($current, $allowed, true)) {
                Log::info('kanban_move_card: started move skipped — card is not in an allowed promote-from stage (no regression)', [
                    'catalog_id' => 'move_card.started_not_promotable',
                    'handler' => BoardMoverScope::handler(),
                    'webhook_event_id' => BoardMoverScope::webhookEventId(),
                    'op' => 'move',
                    'card_id' => $cardId, 'repo' => $repo, 'current_stage' => $current,
                    'started_from_stages' => $mapping->startedFromStages, 'unpark_from_stages' => $mapping->unparkFromStages,
                ]);

                return;
            }
        }

        // No-regression guard for the four PR-driven outcomes (#2935), generalizing
        // the DL-160 `started` guard above. A stale / redelivered pull_request event
        // — or a RELEASE PR whose title carries a card's DL-NNN — can re-fire an
        // outcome on a card that has already advanced past it, dragging it backward
        // (e.g. opened→In-Review on a card already Released). The board's workflow
        // stage ORDER (positions) is the authority. `closed_unmerged` is the lone
        // legitimately-backward outcome (In-Review→In-Progress when a PR is
        // abandoned), so it is allowed to regress UNLESS the card has already
        // reached a terminal (Shipped/Released) stage — a stale close must not
        // resurrect a shipped card. `reopened` (DL-195) allows the backward move ONLY
        // from the abandon stage (the revival), else is forward-only like `opened`.
        // Fail-open: when the order can't be read (preload down, or a stage not on the
        // board) the move proceeds as it did pre-guard — except on a rate limit, which
        // requeues the move (card#10849; isRegressiveMove says why).
        if (in_array($outcome, ['opened', 'merged', 'merged_to_main', PrOutcome::CLOSED_UNMERGED, PrOutcome::REOPENED], true)) {
            if (is_int($current) && $this->isRegressiveMove($outcome, $current, $stageId, $mapping, $client)) {
                Log::info('kanban_move_card: move skipped — would regress the card to an earlier stage (no regression)', [
                    'catalog_id' => 'move_card.would_regress',
                    'handler' => BoardMoverScope::handler(),
                    'webhook_event_id' => BoardMoverScope::webhookEventId(),
                    'op' => 'move',
                    'card_id' => $cardId, 'repo' => $repo, 'outcome' => $outcome, 'current_stage' => $current, 'target_stage' => $stageId,
                ]);

                return;
            }
        }

        // Asked last, so it speaks only about a Released move every other guard let through. The
        // card is held at its stage, not severed: its refs still stamp, as on the pin (DL-507).
        if ($outcome === PrOutcome::RELEASE_MERGE && $this->releaseGate->holds($writeback, 'kanban_move_card', $repo, $outcome, $cardId)) {
            $this->stamper->stamp($move);

            return;
        }

        try {
            $client->moveCard($cardId, $stageId);
        } catch (RequestException $e) {
            if (RefusalContext::isPermanent($e)) {
                // A PERMANENT refusal (authz, a stage not on the board, a
                // deleted card, …): log + no-op rather than 5xx-storm. Hand over what
                // the server actually said (`body`) instead of guessing the cause —
                // status alone can't tell a 403 authz refusal from a config typo.
                // A token that can READ but not WRITE fails HERE and nowhere earlier
                // (getCard above succeeded), so this arm is the operator's only signal
                // for the scope-narrowed-token shape (card#5312 / DL-274).
                $this->alerts->warnAndNotify(
                    'move_card.move_4xx',
                    'kanban_move_card: kanban refused the move (4xx) — see `body` for the reason kanban gave',
                    ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $cardId, 'board' => $mapping->boardId, 'stage' => $stageId] + RefusalContext::from($e),
                    $repo, $outcome, $cardId, RefusalContext::writeReason('movecard', $e),
                );

                return;
            }
            throw $e;   // transient → stays owed (class docblock)
        }
        // The landing is recorded the moment the move succeeds, BEFORE anything that can throw after it
        // (the stamp below). A stamp that fails transiently re-throws and the write stays owed; its retries
        // find the card already at the stage and log no landing (the guard above), so this row is the ONLY
        // record that the move landed.
        // `card_board` + `mapped_board`, the same pair the refusal arm emits and from the
        // same primitive (card#7212). The old single `board` key was the CONFIG's board —
        // the one we intended to write to — so a write that landed on an out-of-mapping
        // card logged identically to a correct one, and "has a cross-board write ever
        // landed?" was unanswerable from the record rather than merely unanswered.
        Log::info('kanban_move_card: moved', ['catalog_id' => 'move_card.moved', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $cardId, 'stage' => $stageId, 'outcome' => $outcome] + MappedBoardGuard::boardContext($card, $mapping));
        OwnerlessStart::noteAfterMove($this->alerts, $card, $mapping, $isRevive, $cardId, $repo, $outcome, $stageId);
        // Auto-unpark alert (DL-194): after a CONFIRMED move from an unpark stage, and
        // BEFORE the stamp (which may 5xx-throw), emit the compensating "we overrode a
        // human hold" signal — durable Log::warning first (the record; mirrors every
        // other alert caller), then the additive live wake (notifyUnpark can't throw).
        // Placed here so a first delivery that later 5xx-throws on the stamp still
        // alerted once, and a partial-failure redelivery short-circuits at the
        // already-in-stage guard above (before this line) rather than re-alerting.
        if ($outcome === 'started' && $isUnpark) {
            $signal = $this->shouldAlertUnpark($card, $mapping);
            if ($signal !== null) {
                $fromStage = $card['workflow_stage_id'] ?? null;
                Log::warning('kanban_move_card: auto-unparked a card from a parked stage', [
                    'catalog_id' => 'move_card.auto_unparked',
                    'handler' => BoardMoverScope::handler(),
                    'webhook_event_id' => BoardMoverScope::webhookEventId(),
                    'op' => 'move',
                    'card_id' => $cardId, 'repo' => $repo, 'from_stage' => $fromStage, 'hold_signal' => $signal,
                ]);
                $this->alerts->notifyUnpark($repo, $cardId, is_int($fromStage) ? $fromStage : null);
            }
        }
        // Won't-Do-revival alert (DL-195): after a CONFIRMED revival move from the abandon
        // stage, emit the compensating "we revived a parked card on reopen" signal — same
        // shouldAlertUnpark override-gate (a genuinely-held card alerts; a bare-parked card
        // alerts via the fail-safe unless hold_marker_tags quiets it), same placement between
        // move and stamp, same no-dedup redelivery bound (a redelivered reopen short-circuits
        // at the already-in-stage guard above before reaching here, so no double-alert).
        if ($outcome === PrOutcome::REOPENED && $isRevive) {
            $signal = $this->shouldAlertUnpark($card, $mapping);
            if ($signal !== null) {
                $fromStage = $card['workflow_stage_id'] ?? null;
                Log::warning('kanban_move_card: revived a card from the abandon stage on PR reopen', [
                    'catalog_id' => 'move_card.revived_on_reopen',
                    'handler' => BoardMoverScope::handler(),
                    'webhook_event_id' => BoardMoverScope::webhookEventId(),
                    'op' => 'move',
                    'card_id' => $cardId, 'repo' => $repo, 'from_stage' => $fromStage, 'hold_signal' => $signal,
                ]);
                $this->alerts->notifyRevive($repo, $cardId, is_int($fromStage) ? $fromStage : null);
            }
        }

        // The card is now legitimately at its target stage (it passed every reject-guard
        // above) — stamp its correlation refs add-if-missing (#3866). Done AFTER the move
        // so a stale/redelivered/regressive event, which the guards no-op, never stamps.
        $this->stamper->stamp($move);
    }

    /**
     * The hold-signal discriminator for an auto-unpark (DL-194), or null when the
     * unpark should stay quiet. The alert FLOOR is "we are actually overriding a
     * deliberate hold": a `no-automove` tag, a human `block_reason` (≠ the benign
     * draft sentinel), or an install's configured hold tag ALWAYS alert regardless of
     * `hold_marker_tags`; a benign automated draft-park (block_reason == the sentinel,
     * no other signal) never alerts. With NO `hold_marker_tags` declared the fail-safe
     * alerts on every non-benign unpark (a spurious dismissable alert beats a missed
     * one on a real gate); declaring `hold_marker_tags` only quiets bare-park noise,
     * never the pinned/held cases. Field reads go through PinGuard's boundary-safe
     * accessors (the card is a system boundary; block_reason may be non-string, tags
     * non-array). The returned string BOTH gates the alert AND labels the durable log
     * — one computation, no second derivation.
     *
     * @param  array<string, mixed>  $card
     */
    private function shouldAlertUnpark(array $card, WritebackMapping $mapping): ?string
    {
        $draftMarker = $mapping->draftBlockReason ?? KanbanBlockReasonHandler::MARKER;
        $blockReason = trim(PinGuard::blockReason($card) ?? '');
        $tags = PinGuard::tags($card);

        $hasNoAutomove = in_array('no-automove', $tags, true);
        $hasHumanBR = $blockReason !== '' && $blockReason !== $draftMarker;
        $hasHoldTag = false;
        foreach ($mapping->holdMarkerTags as $tag) {
            if (in_array($tag, $tags, true)) {
                $hasHoldTag = true;
                break;
            }
        }
        $isBenignDraft = $blockReason === $draftMarker && ! $hasNoAutomove && ! $hasHoldTag;

        if ($hasNoAutomove) {
            return 'no_automove';
        }
        if ($hasHumanBR) {
            return 'block_reason';
        }
        if ($hasHoldTag) {
            return 'hold_tag';
        }
        if ($mapping->holdMarkerTags === [] && ! $isBenignDraft) {
            return 'failsafe';
        }

        return null;
    }

    /**
     * Whether applying $outcome would regress the card to an earlier workflow stage
     * in a way the no-regression guard (#2935) refuses. Fail-open (false) whenever
     * the board order can't be determined — the guard never blocks a move on missing
     * order data, only on a definite backward step. ONE exception: a RATE-LIMITED order read
     * rethrows (card#10849 / DL-440), so the owed-write queue retries the move rather than
     * applying a possibly-stale one blind.
     *
     * ⭐ THERE ARE TWO FAIL-OPEN ROUTES AND BOTH ARE LOUD (card#8761). Failing open is the
     * ruled behaviour and card#8761 did not change it: refusing the move when the order
     * cannot be read would strand cards exactly when kanban is degraded. What it changed is
     * that the second route now SAYS it fired. Read the two lines apart by `reason`: absent
     * (the catch arm carries `error` instead) ⇒ the preload read threw; `stage_order_empty`
     * ⇒ it answered, with nothing usable — `KanbanClient::preloadStages()` emits a second,
     * more specific line when the cause was a 200 carrying no workflows collection, and its
     * ABSENCE beside this one means the board genuinely has no stages; `stage_not_on_board`
     * ⇒ the order read fine and one of these two stage ids is not in it, i.e. `writeback.json`
     * names a stage this board does not have (the same drift `bridge:check` warns about at
     * preflight, seen here at runtime).
     */
    private function isRegressiveMove(string $outcome, int $currentStage, int $targetStage, WritebackMapping $mapping, KanbanClient $client): bool
    {
        try {
            // ??= caches only a successful read: a throw leaves the key unset so a
            // later card retries (preserving the per-card fail-open below).
            $order = $this->stageOrderMemo[$mapping->boardId] ??= $client->boardStageOrder($mapping->boardId);
        } catch (Throwable $e) {
            // ⛔ NOT ON A RATE LIMIT (card#10849 / DL-440). This read is the one thing standing
            // between a QUEUED write and a card that moved on while it waited — a retried
            // `opened` landing after `merged` — so failing open here is exactly backwards.
            // Rethrown, the owed-write queue keeps the move queued and retries it; every other
            // failure keeps the ruled fail-open below.
            if ($e instanceof RequestException && RefusalContext::isRateLimited($e)) {
                throw $e;
            }
            Log::warning('kanban_move_card: could not read board stage order for the no-regression guard — allowing the move', [
                'catalog_id' => 'move_card.stage_order_unreadable',
                'handler' => BoardMoverScope::handler(),
                'webhook_event_id' => BoardMoverScope::webhookEventId(),
                'op' => 'move',
                'board' => $mapping->boardId, 'error' => RedactedErrorText::of($e),
            ]);

            return false;   // fail-open: a diagnostic guard must not break the writeback
        }

        $currentPos = $order[$currentStage] ?? null;
        $targetPos = $order[$targetStage] ?? null;
        if ($currentPos === null || $targetPos === null) {
            // The catch above needs kanban to THROW; this route needs only a 200 the client
            // could not read, or one stale stage id — so it is the one that actually happens,
            // and it was the silent one. Same tail as the catch arm so one grep finds both.
            Log::warning('kanban_move_card: could not place this move in the board stage order for the no-regression guard — allowing the move', [
                'catalog_id' => 'move_card.stage_order_unplaceable',
                'handler' => BoardMoverScope::handler(),
                'webhook_event_id' => BoardMoverScope::webhookEventId(),
                'op' => 'move',
                'board' => $mapping->boardId,
                // Two keys, two jobs: `catalog_id` names this ARM for docs/board-mover-catalog.json
                // readers; `reason` is the per-branch sub-cause within it. Do not merge them.
                'reason' => $order === [] ? 'stage_order_empty' : 'stage_not_on_board',
                'outcome' => $outcome,
                'current_stage' => $currentStage,
                'target_stage' => $targetStage,
            ]);

            return false;   // a stage isn't on the board (config drift) → can't order → allow
        }

        if ($outcome === PrOutcome::CLOSED_UNMERGED) {
            // Legitimately backward (In-Review → In-Progress). Refuse ONLY once the
            // card has reached a terminal (Shipped/Released) stage, so a stale close
            // can't resurrect a shipped/released card. No terminal stage configured
            // ⇒ no terminal concept on this board ⇒ allow the backward move.
            $terminalFloor = $mapping->terminalFloor($order);

            return $terminalFloor !== null && $currentPos >= $terminalFloor;
        }

        if ($outcome === PrOutcome::REOPENED) {
            // Won't-Do-revival (DL-195): ALLOW the otherwise-refused backward move ONLY
            // from the mapped `closed_unmerged` (abandon) stage — the revival. Anywhere
            // else a `reopened` is forward-only, identical to `opened` (so a reopen of a
            // still-in-progress card, or a stale reopen on a terminal card, can't drag it
            // back). `closed_unmerged` unmapped ⇒ no abandon stage ⇒ falls through to
            // forward-only (revival can't apply without a parked-from stage).
            $abandon = $mapping->stageFor(PrOutcome::CLOSED_UNMERGED);
            if ($abandon !== null && $currentStage === $abandon) {
                return false;   // revival: the backward Won't-Do → In-Review move is allowed
            }

            return $targetPos < $currentPos;
        }

        // Forward outcomes (opened / merged / merged_to_main): refuse any move to a
        // stage earlier than the card's current one.
        return $targetPos < $currentPos;
    }
}
