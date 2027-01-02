<?php

namespace App\Bridge\Handlers;

use App\Bridge\Contracts\DeclaresWriteOp;
use App\Bridge\Contracts\DurableReaction;
use App\Bridge\Contracts\Handler;
use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\RefusalContext;
use App\Bridge\Writeback\BoardMoverScope;
use App\Bridge\Writeback\CardTokenCorroboration;
use App\Bridge\Writeback\MappedBoardGuard;
use App\Bridge\Writeback\RevertSourceGuard;
use App\Bridge\Writeback\StoredPrRef;
use App\Bridge\Writeback\WritebackAlertNotifier;
use App\Bridge\Writeback\WritebackClientFactory;
use App\Bridge\Writeback\WritebackConfig;
use App\Bridge\Writeback\WriteOp;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

/**
 * Mirror a PR's DRAFT state onto its correlated card's `block_reason` field
 * (DL-193) — the writeback's OVERLAY reaction. Overlay ONLY: this never moves a
 * card between stages/columns (unlike KanbanMoveCardHandler); it writes a single
 * field. GitHubPrCardMoveClassifier emits this target (keyed by the card id as
 * target_id) for a mapping that opts in with `draft_overlay: true`, on
 * converted_to_draft / opened-as-draft (`action: set`) and ready_for_review
 * (`action: clear`).
 *
 * DATA-PRESERVATION (load-bearing — must not stomp a human's block_reason):
 *  - SET  = add-if-missing: GET the card; write the marker only when block_reason
 *           is currently empty (null / blank, matching PinGuard's trim semantics).
 *           A human reason — or our marker already there — is left untouched (idempotent).
 *  - CLEAR = clear-if-ours: GET the card; null block_reason only when its current
 *           value is EXACTLY the marker. A human-set reason is left intact.
 *
 * DL-178 interaction (intended): setting block_reason PINS the card (PinGuard), so
 * the writeback won't auto-move it while drafted; clearing on ready_for_review
 * releases the pin. No change to PinGuard.
 *
 * DURABLE, with the same transient(→ retry) / permanent(→ alert + log + no-op) split
 * ({@see RefusalContext::isPermanent}) as the move handler (DL-020/DL-274), the same board-scoped
 * tenant check BEFORE the card is read (card#8375 → card#8415) and the same
 * belongs-to-mapped-board compare on the row it gets back. Its non-4xx refusals (a non-card
 * target_id, a malformed payload, no writeback.json, the board guard) signal too since DL-285 —
 * the board guard's twin in the move handler always did, and the asymmetry was inside one
 * guard.
 * Idempotent: a no-op SET/CLEAR (already-marker / not-ours) writes nothing.
 *
 * A SET additionally honors the optional `card_token_uncorroborated` flag + `pr_number`
 * the classifier attaches to a title-only `card#` residual, through the same
 * {@see CardTokenCorroboration} primitive the move handler gates on (card#5287 /
 * DL-270, extended here by card#5953). That refusal is a security refusal like the move
 * path's twin, so it signals rather than joining the log-only set.
 */
final class KanbanBlockReasonHandler implements DeclaresWriteOp, DurableReaction, Handler
{
    /** The marker written by an add-if-missing SET; a CLEAR only nulls a block_reason equal to it. */
    public const MARKER = 'PR is in draft';

    /**
     * The synthetic `outcome` this handler's alerts carry. It has no PR outcome of its
     * own (it is an overlay, not a move), but the alert dedup tuple is
     * `(repo, outcome, reason)` — so a constant naming the reaction keeps this handler's
     * signals from colliding with the move handler's on a shared repo.
     */
    private const ALERT_OUTCOME = 'draft_overlay';

    private WritebackAlertNotifier $alerts;

    private RevertSourceGuard $revertSource;

    public function __construct(?WritebackAlertNotifier $alerts = null)
    {
        $this->alerts = $alerts ?? new WritebackAlertNotifier;
        $this->revertSource = new RevertSourceGuard($this->alerts);
    }

    public function writeOp(ReactionTarget $target): WriteOp
    {
        return WriteOp::Write;
    }

    public function handle(ReactionTarget $target, AgentConfig $agent): void
    {
        // The card id is the target_id (opaque to the bridge, meaningful here) — a
        // JSON round-trip through the durable inbox keeps it a numeric string.
        $cardIdRaw = $target->targetId;
        if (! ctype_digit($cardIdRaw)) {
            // The card id is what is malformed, so the alert carries a null one; the repo
            // is read straight off the payload (unvalidated here — it is validated at the
            // next branch) so the signal still names a repo where it can.
            $repoRaw = $target->payload['repo'] ?? null;
            $this->alerts->warnAndNotify(
                'block_reason.target_id_not_card_id',
                'kanban_block_reason: target_id is not a card id; ignoring',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'target_id' => $cardIdRaw],
                is_string($repoRaw) ? $repoRaw : '', self::ALERT_OUTCOME, null, 'target_id_not_card_id',
            );

            return;
        }
        $cardId = (int) $cardIdRaw;

        $payload = $target->payload;
        $repo = $payload['repo'] ?? null;
        $action = $payload['action'] ?? null;
        if (! is_string($repo) || $repo === '' || ($action !== 'set' && $action !== 'clear')) {
            // Malformed payload = a deterministic classifier bug → permanent: alert + log
            // + no-op, never a durable throw (which would 5xx-storm an identically-failing event).
            $this->alerts->warnAndNotify(
                'block_reason.repo_or_action_invalid',
                'kanban_block_reason: payload.repo must be a non-empty string and payload.action must be set|clear; ignoring',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'card_id' => $cardId, 'payload' => $payload],
                is_string($repo) ? $repo : '', self::ALERT_OUTCOME, $cardId, 'repo_or_action_invalid',
            );

            return;
        }

        $writeback = WritebackConfig::loadDefault();
        if ($writeback === null) {
            // Degrades to log-only (docs/writeback.md, *Branch-#3 degradation*); the call
            // is kept so this arm cannot drift out of the paired primitive.
            $this->alerts->warnAndNotify(
                'block_reason.writeback_not_configured',
                'kanban_block_reason: writeback is not configured (no writeback.json); ignoring',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'card_id' => $cardId, 'repo' => $repo],
                $repo, self::ALERT_OUTCOME, $cardId, 'writeback_not_configured',
            );

            return;
        }
        $mapping = $writeback->mappingFor($repo);
        if ($mapping === null || ! $mapping->draftOverlay) {
            // Unmapped or opt-out: permanent refusal — log + no-op (never 5xx-retry a config gap).
            Log::info('kanban_block_reason: repo not mapped or draft_overlay off; ignoring', ['catalog_id' => 'block_reason.repo_not_mapped', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'card_id' => $cardId, 'repo' => $repo]);

            return;
        }

        if ($this->revertSource->refuses($writeback, $payload, 'kanban_block_reason', $repo, self::ALERT_OUTCOME, $cardId)) {
            return;
        }

        $client = WritebackClientFactory::make();   // throws (→ 5xx) on a missing/insecure token or base url

        // SECURITY (tenant scope, card#8375 → card#8415): establish that this card id is on
        // the operator-mapped board BEFORE reading the card at all. The overlay's id reaches
        // it from the SAME author-controlled `card#`/DL token grammar as the move handler's,
        // against a kanban id space that is GLOBAL across every board on the instance, and
        // `getCard` below names no board — so without this the belongs-to-mapped-board
        // compare's precondition was a SUCCESSFUL CROSS-TENANT READ, and on a 403 the compare
        // was not reached at all. That this overlay writes one field rather than moving a card
        // is a smaller blast radius, not a different class. The rule, the board-scoped lookup
        // and the refusal report live in MappedBoardGuard with the post-read compare below,
        // which stays: this one decides whether we may READ the card, that one decides whether
        // we may WRITE the row we got, and only that one can record the (card board, mapped
        // board) divergence pair.
        //
        // ⚑ $mapping IS NARROWED IN PLACE by this call (card#9850 / DL-404): where the mapping
        // declares more than one board, the guard establishes which of them the card is on and
        // rewrites $mapping onto it, so the post-read compare below asks about that board. This
        // arm writes a FIELD and reads no stage, so the narrowing costs it nothing and is what
        // keeps it from refusing a card the guard just established — one rule, both arms, and
        // no second copy of the resolution here.
        if (MappedBoardGuard::refusesCardIdOutsideMappedBoard($this->alerts, $client, $mapping, 'kanban_block_reason', $cardId, $repo, self::ALERT_OUTCOME)) {
            return;
        }

        // A permanent refusal (a deleted card) → log + no-op. Anything else — a 5xx, a
        // rate limit, a timeout — is transient and throws: the owed-write queue holds and
        // retries a rate limit itself, anything else 5xxs (RefusalContext::isPermanent).
        try {
            $card = $client->getCard($cardId);
        } catch (RequestException $e) {
            if (RefusalContext::isPermanent($e)) {
                // ⛔ THE CHANNEL COPY STILL CARRIES NO CARD ID (DL-314, card#7846) — the move
                // handler's twin arm, and the same reasoning: the withholding is keyed on THE
                // READ FAILED, not on the foreign-id hypothesis the check above now excludes.
                // This arm holds an id whose card it could not read, and the `Log::warning`
                // context is the local operator's surface for it while the channel is the one
                // that can reach a party the id is not about.
                //
                // ⭐ THE FOREIGN-CARD-ID HYPOTHESIS IS RULED OUT ON THIS ARM (card#8415), by a
                // measurement rather than by an assumption: the board-scoped check above has
                // already read this id back off the mapped board, so a 403 here can no longer
                // mean "somebody else's card" — the precondition RefusalContext::readReason() states.
                // The message stays ONE line rather than splitting by status the way the move
                // handler's twin does: the shared thing is the reason vocabulary, which
                // `readReason()` owns for both, and a second copy of that arm's prose here is
                // what would let the two drift.
                $this->alerts->warnAndNotifyCardIdWithheld(
                    'block_reason.getcard_4xx',
                    'kanban_block_reason: getCard refused by kanban (4xx) — ignoring (see `body` for the reason kanban gave); the board-scoped check above read this card id back off the mapped board moments earlier, so a foreign install\'s card id is EXCLUDED here and what `body`\'s status leaves is this token\'s own access to this card (403) or a card that went away between the two reads (404); the card id is in this log line only, never in the alert channel',
                    ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'card_id' => $cardId] + RefusalContext::from($e),
                    $repo, self::ALERT_OUTCOME, RefusalContext::readReason('getcard', $e),
                );

                return;
            }
            throw $e;   // transient → stays owed and is retried
        }

        // SECURITY (belongs-to-mapped-board, DL-009): refuse to touch a card that isn't
        // on the operator-mapped board for this repo. Permanent — alert + log + no-op.
        // Same reason string as the move handler's twin, kept distinct in the dedup
        // tuple by the synthetic outcome (DL-274(3)); one shared primitive owns the
        // compare and the report for every arm (DL-292, card#7138). How many arms that
        // is has changed twice since — `MappedBoardGuard` owns the list; this line
        // deliberately does not carry a second copy of it.
        if (MappedBoardGuard::refuses($this->alerts, $card, $mapping, 'kanban_block_reason', $cardId, $repo, self::ALERT_OUTCOME)) {
            return;
        }

        // An UNCORROBORATED title-only `card#` (card#5287 / DL-270, extended to this
        // overlay by card#5953). The classifier found the token in the PR TITLE with
        // nothing agreeing in the head branch, so the PR's prose is the sole claim that
        // this PR is work on this card — and on the SAME mapped board every guard above
        // passes, so a descriptive citation of another card lands a marker that PINS it
        // against the `started` auto-promote (DL-178). Same evidence, same primitive and
        // same refusal as the move handler.
        //
        // Scoped to SET, and that is a ruling rather than an omission: CLEAR is
        // clear-if-ours, so it can only null a block_reason that EXACTLY equals our
        // marker — a human's differing text is untouchable (bounded by the constant-
        // sentinel ambiguity noted in docs/writeback.md). Gating it would instead
        // STRAND any marker on a card that now tracks a different PR — including those
        // set before this shipped — leaving the guard permanently pinning the card it
        // exists to protect. Accepted residual: a foreign PR's ready_for_review can
        // clear the marker (and release the DL-178 pin) that another PR's draft set.
        if ($action === 'set' && CardTokenCorroboration::refuses($payload['card_token_uncorroborated'] ?? null, $card, $repo, $payload['pr_number'] ?? null)) {
            $this->alerts->warnAndNotify(
                'block_reason.card_token_uncorroborated',
                'kanban_block_reason: REFUSED — the card# token appears only in the PR title, with no corroborating token in the head branch, and '.CardTokenCorroboration::refusalCause(StoredPrRef::of($card, $repo, $payload['pr_number'] ?? null)),
                [
                    'handler' => BoardMoverScope::handler(),
                    'webhook_event_id' => BoardMoverScope::webhookEventId(),
                    'op' => 'write',
                    'card_id' => $cardId, 'repo' => $repo,
                    'card_pr_number' => CardTokenCorroboration::cardPr($card),
                    'card_pr_url' => CardTokenCorroboration::cardPrUrl($card),
                    'event_pr_number' => $payload['pr_number'] ?? null,
                ],
                $repo, self::ALERT_OUTCOME, $cardId, 'card_token_uncorroborated',
            );

            return;
        }

        $current = $card['block_reason'] ?? null;
        $current = is_string($current) ? $current : null;

        if ($action === 'set') {
            // add-if-missing: write the marker only into an empty/blank block_reason
            // (PinGuard's trim semantics — a whitespace-only value is not a human pin).
            // A human reason, or our marker already present, is left (idempotent no-op).
            if ($current !== null && trim($current) !== '') {
                Log::info('kanban_block_reason: set skipped — card already has a block_reason (add-if-missing)', ['catalog_id' => 'block_reason.set_skipped_already_set', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'card_id' => $cardId, 'repo' => $repo]);

                return;
            }
            $reason = self::MARKER;
        } else {
            // clear-if-ours: null block_reason only when it is EXACTLY our marker; a
            // human-set reason is preserved.
            if ($current !== self::MARKER) {
                Log::info('kanban_block_reason: clear skipped — block_reason is not the draft marker (clear-if-ours)', ['catalog_id' => 'block_reason.clear_skipped_not_ours', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'card_id' => $cardId, 'repo' => $repo]);

                return;
            }
            $reason = null;
        }

        try {
            $client->setBlockReason($cardId, $reason);
        } catch (RequestException $e) {
            if (RefusalContext::isPermanent($e)) {
                $this->alerts->warnAndNotify(
                    'block_reason.write_4xx',
                    'kanban_block_reason: setBlockReason refused by kanban (4xx) — ignoring (see `body` for the reason kanban gave)',
                    ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'card_id' => $cardId] + RefusalContext::from($e),
                    $repo, self::ALERT_OUTCOME, $cardId, RefusalContext::writeReason('blockreason', $e),
                );

                return;
            }
            throw $e;   // transient → stays owed and is retried (add-if-missing / clear-if-ours is idempotent)
        }
        // Both boards, from the guard's own rendering (card#7212): the old single `board`
        // key was the config's INTENDED board, which is emitted whether or not the card
        // written to was on it.
        Log::info('kanban_block_reason: '.$action, ['catalog_id' => 'block_reason.written', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'card_id' => $cardId, 'repo' => $repo] + MappedBoardGuard::boardContext($card, $mapping));
    }
}
