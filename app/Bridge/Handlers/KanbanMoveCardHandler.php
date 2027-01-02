<?php

namespace App\Bridge\Handlers;

use App\Bridge\Contracts\DeclaresWriteOp;
use App\Bridge\Contracts\DurableReaction;
use App\Bridge\Contracts\Handler;
use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Support\AgentConfig;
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
use App\Bridge\Writeback\RevertSourceGuard;
use App\Bridge\Writeback\StageRegressionGuard;
use App\Bridge\Writeback\WritebackAlertNotifier;
use App\Bridge\Writeback\WritebackClientFactory;
use App\Bridge\Writeback\WritebackConfig;
use App\Bridge\Writeback\WritebackMapping;
use App\Bridge\Writeback\WriteOp;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

/**
 * Moves the card a pull-request or branch event is about to the stage the operator mapped for that
 * outcome, and stamps the card's correlation refs.
 *
 * The classifier says WHICH card, repo and outcome; the board and the stage come from
 * `writeback.json` alone, so the webhook body can choose neither. A mapping may declare several
 * boards: the card supplies which of them it is on, and a card on none of them is refused.
 *
 * DURABLE and idempotent. What a failure does depends on its kind:
 *  - TRANSIENT or for the operator to fix (no usable writeback token, a 5xx, a timeout, a rate limit)
 *    is THROWN out of handle(), and the owed-write queue keeps the write owed. GitHub never
 *    redelivers, so nothing else would bring it back. That holds for every call here, the stamp after
 *    a landed move included.
 *  - PERMANENT (the config does not map it, the card is not ours to move, kanban answers any other
 *    4xx) never throws: retrying cannot help. Every permanent REFUSAL logs and alerts through one
 *    {@see WritebackAlertNotifier} call; "not tracked" and no-regression outcomes log at info only.
 *    One about WHICH CARD the event means is also reported on the pull request itself, which never
 *    throws and never changes the outcome decided here.
 *
 * ⛔ THE ORDER OF THE GUARDS IS BEHAVIOUR: it decides what is read before a refusal, which refusal a
 * card that fails two of them gets, and which ones still stamp. `KanbanMoveCardStepOrderTest` pins it.
 */
final class KanbanMoveCardHandler implements DeclaresWriteOp, DurableReaction, Handler
{
    private WritebackAlertNotifier $alerts;

    private PrCorrelationCommenter $comments;

    private StageRegressionGuard $stageRegression;

    private ReleaseGateHold $releaseGate;

    private RevertSourceGuard $revertSource;

    private CardNoteRecorder $notes;

    private CorrelationRefStamper $stamper;

    public function __construct(?WritebackAlertNotifier $alerts = null, ?PrCorrelationCommenter $comments = null)
    {
        $this->alerts = $alerts ?? new WritebackAlertNotifier;
        $this->comments = $comments ?? new PrCorrelationCommenter;
        $this->stageRegression = new StageRegressionGuard;
        $this->releaseGate = new ReleaseGateHold($this->alerts);
        $this->revertSource = new RevertSourceGuard($this->alerts);
        $this->notes = new CardNoteRecorder($this->alerts);
        $this->stamper = new CorrelationRefStamper($this->alerts, $this->comments, $this->notes);
    }

    public function writeOp(ReactionTarget $target): WriteOp
    {
        return WriteOp::Move;
    }

    public function handle(ReactionTarget $target, AgentConfig $agent): void
    {
        $request = $this->readRequest($target->payload);
        if ($request === null) {
            return;
        }
        $writeback = $this->loadWriteback($request);
        if ($writeback === null) {
            return;
        }
        $repoMapping = $this->mappingFor($request, $writeback);
        if ($repoMapping === null || $this->refusesNearMissToken($request, $repoMapping)) {
            return;
        }
        // Before kanban is asked anything: on a revert of a fork's pull request the card id is the fork's choice.
        if ($this->revertSource->refuses($writeback, $request->payload, 'kanban_move_card', $request->repo, $request->outcome, $request->cardId)) {
            return;
        }

        $client = WritebackClientFactory::make();   // throws on a missing or insecure token, or no base url
        $move = $this->loadMove($request, $repoMapping, $client);
        if ($move !== null) {
            $this->moveOrRefuse($move, $writeback);
        }
    }

    /**
     * Null on a payload that names no card, repo or outcome. A classifier bug, so permanent: it would
     * fail the same way on every retry.
     *
     * @param  array<string, mixed>  $payload
     */
    private function readRequest(array $payload): ?CardMoveRequest
    {
        $cardId = $payload['card_id'] ?? null;
        $repo = $payload['repo'] ?? null;
        $outcome = $payload['outcome'] ?? null;
        if (! is_int($cardId) && ! (is_string($cardId) && ctype_digit($cardId))) {
            $this->alerts->warnAndNotify(
                'move_card.card_id_not_int',
                'kanban_move_card: payload.card_id is not an integer; ignoring',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'payload' => $payload],
                is_string($repo) ? $repo : '', is_string($outcome) ? $outcome : '', null, 'card_id_not_int',
            );

            return null;
        }
        $cardId = (int) $cardId;
        if (! is_string($repo) || $repo === '' || ! is_string($outcome) || $outcome === '') {
            $this->alerts->warnAndNotify(
                'move_card.repo_or_outcome_invalid',
                'kanban_move_card: payload.repo and payload.outcome must be non-empty strings; ignoring',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $cardId],
                is_string($repo) ? $repo : '', is_string($outcome) ? $outcome : '', $cardId, 'repo_or_outcome_invalid',
            );

            return null;
        }

        return new CardMoveRequest($cardId, $repo, $outcome, $payload);
    }

    private function loadWriteback(CardMoveRequest $request): ?WritebackConfig
    {
        $writeback = WritebackConfig::loadDefault();
        if ($writeback === null) {
            // Logs only: the alert channel is itself configured in writeback.json.
            $this->alerts->warnAndNotify(
                'move_card.writeback_not_configured',
                'kanban_move_card: writeback is not configured (no writeback.json); ignoring move',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $request->cardId, 'repo' => $request->repo],
                $request->repo, $request->outcome, $request->cardId, 'writeback_not_configured',
            );
        }

        return $writeback;
    }

    /**
     * The repo's mapping, or null when it tracks no such move. Asked before a client exists, so such a
     * repo costs no request and no token. That SOME declared board maps the outcome is all that can be
     * known yet; {@see loadMove()} asks it again of the board the card is on.
     */
    private function mappingFor(CardMoveRequest $request, WritebackConfig $writeback): ?WritebackMapping
    {
        $mapping = $writeback->mappingFor($request->repo);
        if ($mapping === null) {
            Log::info('kanban_move_card: no writeback mapping for repo; ignoring', ['catalog_id' => 'move_card.repo_not_mapped', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'repo' => $request->repo, 'card_id' => $request->cardId]);

            return null;
        }
        if (! $mapping->anyDeclaredBoardMaps($request->stageOutcome())) {
            Log::info('kanban_move_card: no stage mapped for outcome; ignoring', ['catalog_id' => 'move_card.no_stage_mapped', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'repo' => $request->repo, 'outcome' => $request->outcome, 'card_id' => $request->cardId]);

            return null;
        }

        return $mapping;
    }

    /**
     * The classifier resolved this card from a DL while the subject also carried a card-shaped token it
     * could not read, so the event may be about another card. Refused before the client is built: it
     * needs no read, and a missing token must not keep a write owed that is refused anyway.
     */
    private function refusesNearMissToken(CardMoveRequest $request, WritebackMapping $mapping): bool
    {
        if (($request->payload['card_token_near_miss'] ?? null) !== true) {
            return false;
        }
        $this->alerts->warnAndNotify(
            'move_card.card_token_near_miss',
            'kanban_move_card: REFUSED — the subject carries a card-shaped token that does not parse and names a card the DL did not resolve to, so which card this event is about is unknown (near-miss card token)',
            ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $request->cardId, 'repo' => $request->repo, 'outcome' => $request->outcome],
            $request->repo, $request->outcome, $request->cardId, 'card_token_near_miss',
        );
        $this->comments->report($request->payload, 'card_token_near_miss', $mapping);

        return true;
    }

    /**
     * Reads the card, or refuses to: null when the card is not on a board this mapping declares, its
     * board does not map the outcome, or kanban refuses the read.
     *
     * SECURITY: the card id is a literal out of author-controlled text and kanban's id space is GLOBAL
     * across boards, so {@see MappedBoardGuard} is asked twice. The first check is board-scoped and
     * comes BEFORE getCard(), which names no board: it decides whether the card may be read. The second
     * decides whether the row that came back may be written to, and is the only one that can record a
     * card found on another board than the mapped one.
     *
     * @param  WritebackMapping  $mapping  the repo's; the first check NARROWS it in place onto the declared
     *                                     board the card is on, and everything after speaks about that board
     */
    private function loadMove(CardMoveRequest $request, WritebackMapping $mapping, KanbanClient $client): ?CardMove
    {
        $refusal = '';
        if (MappedBoardGuard::refusesCardIdOutsideMappedBoard($this->alerts, $client, $mapping, 'kanban_move_card', $request->cardId, $request->repo, $request->outcome, $refusal)) {
            // The commenter drops the reasons that are this install's fault and not the pull request's.
            $this->comments->report($request->payload, $refusal, $mapping);

            return null;
        }

        // Stage ids belong to one board, so the stage comes from the map of the board the card is on.
        $stageId = $mapping->stageFor($request->stageOutcome());
        if ($stageId === null) {
            Log::info('kanban_move_card: no stage mapped for this outcome on the declared board the card is on; ignoring', [
                'catalog_id' => 'move_card.no_stage_mapped_on_card_board',
                'handler' => BoardMoverScope::handler(),
                'webhook_event_id' => BoardMoverScope::webhookEventId(),
                'op' => 'move',
                'repo' => $request->repo, 'outcome' => $request->outcome, 'card_id' => $request->cardId, 'board' => $mapping->boardId,
            ]);

            return null;
        }

        try {
            $card = $client->getCard($request->cardId);
        } catch (RequestException $e) {
            if (! RefusalContext::isPermanent($e)) {
                throw $e;
            }
            $this->reportUnreadableCard($request, $e);

            return null;
        }

        if (MappedBoardGuard::refuses($this->alerts, $card, $mapping, 'kanban_move_card', $request->cardId, $request->repo, $request->outcome)) {
            $this->comments->report($request->payload, MappedBoardGuard::REASON, $mapping);

            return null;
        }

        return new CardMove($request, $mapping, $client, $card, $stageId);
    }

    /**
     * 404 and 403 are different things for an operator to check, so each has its own text and reason.
     * ⛔ The alert carries NO card id: this card could not be read, and the channel can reach somebody
     * the id is not about. The log line has it.
     */
    private function reportUnreadableCard(CardMoveRequest $request, RequestException $e): void
    {
        $refusal = RefusalContext::from($e);
        $message = match ($refusal['status']) {
            404 => 'kanban_move_card: getCard 404 — no such card (deleted, or an id that never existed); ignoring (see `body` for the reason kanban gave)',
            403 => 'kanban_move_card: getCard 403 — this writeback token could not read a card the board-scoped check above just read back off the mapped board, so a foreign install\'s card id is EXCLUDED here: what is left is this token\'s own access to this card (a per-card authorization the board-scoped search does not apply, or a card that changed board between the two reads). Ignoring (see `body` for the reason kanban gave); the card id is in this log line only, never in the alert channel',
            default => 'kanban_move_card: getCard refused by kanban (4xx) — ignoring (see `body` for the reason kanban gave)',
        };
        $this->alerts->warnAndNotifyCardIdWithheld(
            'move_card.getcard_4xx',
            $message,
            ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $request->cardId] + $refusal,
            $request->repo, $request->outcome, RefusalContext::readReason('getcard', $e),
        );
    }

    /**
     * A card held at its stage — already there, pinned, or kept out of Released by the release gate —
     * still gets its refs: this event IS about that card, and without them `bridge:reconcile` could
     * never find it to finish the move once the hold is lifted.
     */
    private function moveOrRefuse(CardMove $move, WritebackConfig $writeback): void
    {
        $request = $move->request;

        // Before every stamp, not beside the pin: a `program` card names several legs, so one pull
        // request may neither move it nor leave its refs on it. And before the token check, which writes
        // a note: what to tell its author is "cite a leg card".
        if (ProgramCardGuard::refuses($this->alerts, $move->card, 'kanban_move_card', "{$request->outcome} move and correlation stamp", $request->cardId, $request->repo, $request->outcome, ['current_stage' => $move->currentStage()])) {
            return;
        }
        if ($this->refusesUncorroboratedToken($move)) {
            return;
        }
        if ($move->currentStage() === $move->stageId || $this->refusesPinned($move)) {
            $this->stamper->stamp($move);

            return;
        }
        if ($this->refusesRegression($move)) {
            return;
        }
        // Last, so that it speaks only about a move every other guard let through.
        if ($request->outcome === PrOutcome::RELEASE_MERGE && $this->releaseGate->holds($writeback, 'kanban_move_card', $request->repo, $request->outcome, $request->cardId)) {
            $this->stamper->stamp($move);

            return;
        }

        try {
            $move->client->moveCard($request->cardId, $move->stageId);
        } catch (RequestException $e) {
            if (! RefusalContext::isPermanent($e)) {
                throw $e;
            }
            $this->reportRefusedMove($move, $e);

            return;
        }
        // Before the stamp, which can throw: its retry finds the card already at the stage, and would
        // neither record that the move landed nor alert on it.
        $this->reportLandedMove($move);
        $this->stamper->stamp($move);
    }

    /**
     * A `card#` token found in the pull request's TITLE only. A title that merely cites another card
     * reads the same as one that names its own, so the card itself must corroborate it: it is refused
     * where the card already tracks a pull request that is not provably this one. Nothing is stamped,
     * since which card the event means is what is in doubt; the card note is the one thing written.
     */
    private function refusesUncorroboratedToken(CardMove $move): bool
    {
        $request = $move->request;
        $eventPr = $request->payload['stamp_pr'] ?? null;
        if (! CardTokenCorroboration::refuses($request->payload['card_token_uncorroborated'] ?? null, $move->card, $request->repo, $eventPr)) {
            return false;
        }
        $this->alerts->warnAndNotify(
            'move_card.card_token_uncorroborated',
            'kanban_move_card: REFUSED — the card# token appears only in the PR title, with no corroborating token in the head branch, and '.CardTokenCorroboration::refusalCause($move->storedRef),
            [
                'handler' => BoardMoverScope::handler(),
                'webhook_event_id' => BoardMoverScope::webhookEventId(),
                'op' => 'move',
                'card_id' => $request->cardId, 'repo' => $request->repo, 'outcome' => $request->outcome,
                'card_pr_number' => CardTokenCorroboration::cardPr($move->card),
                'card_pr_url' => CardTokenCorroboration::cardPrUrl($move->card),
                'event_pr_number' => $eventPr,
            ],
            $request->repo, $request->outcome, $request->cardId, 'card_token_uncorroborated',
        );
        $this->notes->record(CardNote::refusedUncorroboratedMove($request->cardId, $request->repo, $move->card, $eventPr, $move->storedRef), $move);
        $this->comments->report($request->payload, 'card_token_uncorroborated', $move->mapping, ['stored' => $move->storedRef]);

        return true;
    }

    /**
     * A pin holds the card on every outcome, in both directions. The two exceptions are signals that
     * work has begun again, and they alert after the move ({@see alertOnOverriddenHold()}). They are
     * asked first because the pin's own refusal reports: asked about a move that is made anyway, it
     * would alert on it.
     */
    private function refusesPinned(CardMove $move): bool
    {
        $request = $move->request;

        return ! $move->isUnpark() && ! $move->isRevive()
            && PinGuard::refuses($this->alerts, $move->card, 'kanban_move_card', "{$request->outcome} move", $request->cardId, $request->repo, $request->outcome, ['current_stage' => $move->currentStage()]);
    }

    /**
     * Would this move take back progress the card has made? A `started` move needs no stage order: it
     * may only leave a stage the operator listed, and with none listed it is refused.
     */
    private function refusesRegression(CardMove $move): bool
    {
        $request = $move->request;
        $mapping = $move->mapping;
        if ($request->outcome === 'started') {
            if (in_array($move->currentStage(), array_merge($mapping->startedFromStages ?? [], $mapping->unparkFromStages ?? []), true)) {
                return false;
            }
            Log::info('kanban_move_card: started move skipped — card is not in an allowed promote-from stage (no regression)', [
                'catalog_id' => 'move_card.started_not_promotable',
                'handler' => BoardMoverScope::handler(),
                'webhook_event_id' => BoardMoverScope::webhookEventId(),
                'op' => 'move',
                'card_id' => $request->cardId, 'repo' => $request->repo, 'current_stage' => $move->currentStage(),
                'started_from_stages' => $mapping->startedFromStages, 'unpark_from_stages' => $mapping->unparkFromStages,
            ]);

            return true;
        }
        if (! $this->stageRegression->refuses($move)) {
            return false;
        }
        Log::info('kanban_move_card: move skipped — would regress the card to an earlier stage (no regression)', [
            'catalog_id' => 'move_card.would_regress',
            'handler' => BoardMoverScope::handler(),
            'webhook_event_id' => BoardMoverScope::webhookEventId(),
            'op' => 'move',
            'card_id' => $request->cardId, 'repo' => $request->repo, 'outcome' => $request->outcome, 'current_stage' => $move->currentStage(), 'target_stage' => $move->stageId,
        ]);

        return true;
    }

    /** The only signal of a token that can read cards and not write them: every read before this succeeded. */
    private function reportRefusedMove(CardMove $move, RequestException $e): void
    {
        $request = $move->request;
        $this->alerts->warnAndNotify(
            'move_card.move_4xx',
            'kanban_move_card: kanban refused the move (4xx) — see `body` for the reason kanban gave',
            ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $request->cardId, 'board' => $move->mapping->boardId, 'stage' => $move->stageId] + RefusalContext::from($e),
            $request->repo, $request->outcome, $request->cardId, RefusalContext::writeReason('movecard', $e),
        );
    }

    private function reportLandedMove(CardMove $move): void
    {
        $request = $move->request;
        // With the card's own board beside the mapped one, so a move that landed elsewhere shows in the log.
        Log::info('kanban_move_card: moved', ['catalog_id' => 'move_card.moved', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $request->cardId, 'stage' => $move->stageId, 'outcome' => $request->outcome] + MappedBoardGuard::boardContext($move->card, $move->mapping));
        OwnerlessStart::noteAfterMove($this->alerts, $move->card, $move->mapping, $move->isRevive(), $request->cardId, $request->repo, $request->outcome, $move->stageId);
        $this->alertOnOverriddenHold($move);
    }

    /** Tells the operator that the move took the card out of a hold somebody put on it. */
    private function alertOnOverriddenHold(CardMove $move): void
    {
        if (! $move->isUnpark() && ! $move->isRevive()) {
            return;
        }
        $signal = $this->overriddenHold($move->card, $move->mapping);
        if ($signal === null) {
            return;
        }
        $request = $move->request;
        $fromStage = is_int($move->currentStage()) ? $move->currentStage() : null;
        if ($move->isUnpark()) {
            Log::warning('kanban_move_card: auto-unparked a card from a parked stage', [
                'catalog_id' => 'move_card.auto_unparked',
                'handler' => BoardMoverScope::handler(),
                'webhook_event_id' => BoardMoverScope::webhookEventId(),
                'op' => 'move',
                'card_id' => $request->cardId, 'repo' => $request->repo, 'from_stage' => $fromStage, 'hold_signal' => $signal,
            ]);
            $this->alerts->notifyUnpark($request->repo, $request->cardId, $fromStage);

            return;
        }
        Log::warning('kanban_move_card: revived a card from the abandon stage on PR reopen', [
            'catalog_id' => 'move_card.revived_on_reopen',
            'handler' => BoardMoverScope::handler(),
            'webhook_event_id' => BoardMoverScope::webhookEventId(),
            'op' => 'move',
            'card_id' => $request->cardId, 'repo' => $request->repo, 'from_stage' => $fromStage, 'hold_signal' => $signal,
        ]);
        $this->alerts->notifyRevive($request->repo, $request->cardId, $fromStage);
    }

    /**
     * Which hold on the card the move overrode, or null for none worth an alert. Without a
     * `hold_marker_tags` list the bridge cannot tell a deliberate park from a casual one, so it alerts
     * on both (`failsafe`). The bridge's own draft marker in `block_reason` is never a hold.
     *
     * @param  array<string, mixed>  $card
     */
    private function overriddenHold(array $card, WritebackMapping $mapping): ?string
    {
        $blockReason = trim(PinGuard::blockReason($card) ?? '');
        $isDraftMarker = $blockReason === ($mapping->draftBlockReason ?? KanbanBlockReasonHandler::MARKER);
        $tags = PinGuard::tags($card);

        return match (true) {
            in_array('no-automove', $tags, true) => 'no_automove',
            $blockReason !== '' && ! $isDraftMarker => 'block_reason',
            array_any($mapping->holdMarkerTags, fn (string $tag): bool => in_array($tag, $tags, true)) => 'hold_tag',
            $mapping->holdMarkerTags === [] && ! $isDraftMarker => 'failsafe',
            default => null,
        };
    }
}
