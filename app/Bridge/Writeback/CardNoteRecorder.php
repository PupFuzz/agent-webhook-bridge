<?php

namespace App\Bridge\Writeback;

use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Support\RefusalContext;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes a {@see CardNote} on the card, for somebody reading the CARD to find out why a pull request
 * never correlated: the log and the alert reach the operator only.
 */
final class CardNoteRecorder
{
    public function __construct(private readonly WritebackAlertNotifier $alerts) {}

    /**
     * At most one note per fact: the marker comes from the card and the ref, never from the event, so
     * a later event about the same drop finds it in the comments getCard already returned. A note that
     * did not land is sent, and alerted on, again by the next such event.
     *
     * Never throws: the move has already happened or is refused for good, and a throw would keep the
     * write owed for the sake of a note.
     */
    public function record(CardNote $note, CardMove $move): void
    {
        if ($note->alreadyOn($move->card)) {
            return;
        }

        $request = $move->request;
        try {
            $move->client->addComment($request->cardId, $note->content());
            Log::info('kanban_move_card: recorded a correlation note on the card', ['catalog_id' => 'move_card.note_recorded', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'comment', 'card_id' => $request->cardId, 'marker' => $note->marker] + MappedBoardGuard::boardContext($move->card, $move->mapping));
        } catch (RequestException $e) {
            $this->alerts->warnAndNotify(
                'move_card.note_refused',
                'kanban_move_card: the card note was refused by kanban — the dropped correlation leg stays in this log but is NOT visible on the card (see `body` for the reason kanban gave)',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'comment', 'card_id' => $request->cardId, 'marker' => $note->marker] + RefusalContext::from($e),
                $request->repo, $request->outcome, $request->cardId,
                RefusalContext::isPermanent($e) ? RefusalContext::writeReason('cardnote', $e) : 'cardnote_send_failed',
            );
        } catch (Throwable $e) {
            $this->alerts->warnAndNotify(
                'move_card.note_send_failed',
                'kanban_move_card: the card note could not be sent to kanban — the dropped correlation leg stays in this log but is NOT visible on the card',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'comment', 'card_id' => $request->cardId, 'marker' => $note->marker, 'error' => RedactedErrorText::of($e)],
                $request->repo, $request->outcome, $request->cardId, 'cardnote_send_failed',
            );
        }
    }
}
