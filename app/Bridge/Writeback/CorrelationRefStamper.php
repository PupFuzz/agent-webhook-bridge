<?php

namespace App\Bridge\Writeback;

use App\Bridge\Support\ExternalReferenceNormalizer;
use App\Bridge\Support\RefusalContext;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

/**
 * Stamps the correlation refs a pull-request event offers (`dl_number`, `pr_number`, `pr_url`) onto
 * the card it moved, so the release promotion and kanban's by-ref lookup can find the card later.
 *
 * ADD-IF-MISSING: a value the card already holds is never overwritten, since that would point the card
 * away from the pull request it tracks. An offered ref the card answers DIFFERENTLY is dropped and
 * reported; one that says the same is silent, so a replay of the card's own pull request writes nothing.
 * The one value written over is a `.../pull/0` url ({@see placeholderThisPrMayReplace()}).
 *
 * ⛔ A PULL REQUEST'S TWO REFS ARE STAMPED AS A PAIR OR NOT AT ALL (DL-429). A `pr_number` carries no
 * repo, so without a `pr_url` beside it that names the same pull request it identifies none: every
 * consumer skips such a card, and {@see CardTokenCorroboration} refuses this pull request's own next
 * event. And kanban takes the repo from `pr_url` and the number from `pr_number`, so a url beside a
 * number that is not its own would index the card under the wrong pull request.
 *
 * @phpstan-type DroppedRefs array<string, array{card: mixed, offered: mixed}>
 */
final class CorrelationRefStamper
{
    public function __construct(
        private readonly WritebackAlertNotifier $alerts,
        private readonly PrCorrelationCommenter $comments,
        private readonly CardNoteRecorder $notes,
    ) {}

    /**
     * Call it only for a card this event is known to be about, at its stage, entering it or held where
     * it is — never after a refusal that questions which card the event means.
     *
     * @throws RequestException a transient refusal, so the write stays owed and its retry stamps again;
     *                          swallowed, the card would stay without refs for good
     */
    public function stamp(CardMove $move): void
    {
        $stored = is_array($move->card['payload'] ?? null) ? $move->card['payload'] : [];
        $dl = self::decideDl($stored, $move->request->payload['stamp_dl'] ?? null);
        $pr = self::decidePr($stored, $move);

        $dropped = $dl['dropped'] + $pr['dropped'];
        if ($dropped !== []) {
            $this->reportDropped($move, $dropped, $pr['withheld'], $pr['urlWithdrawn']);
        }
        $refs = $dl['refs'] + $pr['refs'];
        if ($refs !== []) {
            $this->write($move, $refs);
        }
    }

    /**
     * @param  array<string, mixed>  $stored  the card's payload
     * @return array{refs: array<string, string>, dropped: DroppedRefs}
     */
    private static function decideDl(array $stored, mixed $stampDl): array
    {
        if (! is_string($stampDl) || $stampDl === '') {
            return ['refs' => [], 'dropped' => []];
        }
        // The zero-padded spelling kbcard writes too. Readers strip the non-digits, so the width says nothing.
        $offered = sprintf('DL-%04d', (int) preg_replace('/\D/', '', $stampDl));
        $storedDl = $stored['dl_number'] ?? null;
        if (($storedDl ?? '') === '') {
            return ['refs' => ['dl_number' => $offered], 'dropped' => []];
        }
        $same = self::dlNumberOf($storedDl) === self::dlNumberOf($offered);

        return ['refs' => [], 'dropped' => $same ? [] : ['dl_number' => ['card' => $storedDl, 'offered' => $offered]]];
    }

    /**
     * The url is decided first, because the url the card ends up with decides whether the number may
     * be written at all. A number not written for that reason is `withheld`; a url not written because
     * its number was dropped is `urlWithdrawn`.
     *
     * @param  array<string, mixed>  $stored  the card's payload
     * @return array{refs: array<string, int|string>, dropped: DroppedRefs, withheld: ?int, urlWithdrawn: bool}
     */
    private static function decidePr(array $stored, CardMove $move): array
    {
        $normalizer = new ExternalReferenceNormalizer;
        $storedUrl = $stored['pr_url'] ?? null;
        $offeredUrl = $move->request->payload['stamp_pr_url'] ?? null;
        $offeredUrl = is_string($offeredUrl) && $offeredUrl !== '' ? $offeredUrl : null;
        ['write' => $writeUrl, 'dropped' => $dropped] = self::decidePrUrl($stored, $offeredUrl, $normalizer);

        $refs = [];
        $withheld = null;
        $urlWithdrawn = false;
        $offeredPr = $move->request->payload['stamp_pr'] ?? null;
        if (is_numeric($offeredPr) && self::mustDropPrNumber($move->storedRef, $offeredUrl !== null)) {
            $dropped['pr_number'] = ['card' => $stored['pr_number'] ?? null, 'offered' => (int) $offeredPr];
            if ($writeUrl !== null) {
                $dropped['pr_url'] = ['card' => $storedUrl, 'offered' => $writeUrl];
                $writeUrl = null;
                $urlWithdrawn = true;
            }
        } elseif (is_numeric($offeredPr) && $move->storedRef->number === StoredPrNumberKind::None) {
            $finalRef = TrackedCardRef::fromPayload(['pr_url' => $writeUrl ?? $storedUrl], $normalizer);
            if ($finalRef->namesPr($move->request->repo, $offeredPr, $normalizer)) {
                $refs['pr_number'] = (int) $offeredPr;
            } else {
                $withheld = (int) $offeredPr;
            }
        }
        if ($writeUrl !== null) {
            $refs['pr_url'] = $writeUrl;
        }

        return ['refs' => $refs, 'dropped' => $dropped, 'withheld' => $withheld, 'urlWithdrawn' => $urlWithdrawn];
    }

    /**
     * @param  array<string, mixed>  $stored  the card's payload
     * @return array{write: ?string, dropped: DroppedRefs}
     */
    private static function decidePrUrl(array $stored, ?string $offered, ExternalReferenceNormalizer $normalizer): array
    {
        if ($offered === null) {
            return ['write' => null, 'dropped' => []];
        }
        $storedUrl = $stored['pr_url'] ?? null;
        $storedRef = PrUrlRef::parse($storedUrl, $normalizer);
        $offeredRef = PrUrlRef::parse($offered, $normalizer);
        if (($storedUrl ?? '') === '' || self::placeholderThisPrMayReplace($storedRef, $offeredRef)) {
            return ['write' => $offered, 'dropped' => []];
        }
        $same = self::samePrUrl($storedRef, $storedUrl, $offeredRef, $offered);

        return ['write' => null, 'dropped' => $same ? [] : ['pr_url' => ['card' => $storedUrl, 'offered' => $offered]]];
    }

    /**
     * Does the card hold a `pr_number` that is not provably this pull request's?
     *
     * An EQUAL number is not yet proof: two repos can share one, so it counts only where the card's own
     * `pr_url` names a real pull request — never the url this event offers, which would confirm itself.
     * Where the event offers no url, nothing is written that could re-attribute the card, and an equal
     * number is left alone.
     */
    private static function mustDropPrNumber(StoredPrRef $storedRef, bool $offersUrl): bool
    {
        return match ($storedRef->number) {
            StoredPrNumberKind::NamesNoPr, StoredPrNumberKind::DifferentNumber => true,
            StoredPrNumberKind::SameNumber => $offersUrl && $storedRef->numberUnconfirmed(),
            StoredPrNumberKind::None => false,
        };
    }

    /** A `dl_number` by its digits, as every reader compares one: `DL-9`, `dl-0009` and `9` are one value. */
    private static function dlNumberOf(mixed $value): int
    {
        return is_scalar($value) ? (int) preg_replace('/\D/', '', (string) $value) : 0;
    }

    /**
     * `.../pull/0` names a repo and no pull request: an operator stamps it so that a repo-qualified
     * lookup finds the card before one exists. Its repo is a deliberate choice, so only a pull request
     * of that repo may replace it.
     */
    private static function placeholderThisPrMayReplace(?PrUrlRef $stored, ?PrUrlRef $offered): bool
    {
        return $stored !== null
            && $stored->isSourceOnlyPlaceholder()
            && $offered !== null
            && $stored->canonRepo === $offered->canonRepo;
    }

    /**
     * Do the two urls name one pull request, however each is spelled (repo case, a `/files` suffix)?
     * A stored value that is no pull-request url is never the same, and an equal `pr_number` beside it
     * does not make it so: a number says nothing about the repo.
     */
    private static function samePrUrl(?PrUrlRef $storedRef, mixed $stored, ?PrUrlRef $offeredRef, string $offered): bool
    {
        if ($offeredRef === null || ! $offeredRef->namesPr()) {
            return $stored === $offered;
        }

        return $offeredRef->sameAs($storedRef);
    }

    /** @param  DroppedRefs  $dropped */
    private function reportDropped(CardMove $move, array $dropped, ?int $withheldPr, bool $urlWithdrawn): void
    {
        $request = $move->request;
        $this->alerts->warnAndNotify(
            'move_card.correlation_ref_not_stamped',
            'kanban_move_card: a correlation ref this event carries was NOT stamped — the card already answers with a different value, with a pr_number no pr_url confirms, or with a pr_number that names no pull request; a pr_url is withdrawn with its dropped pr_number (a card correlates ONE pull request; first write wins)',
            [
                'handler' => BoardMoverScope::handler(),
                'webhook_event_id' => BoardMoverScope::webhookEventId(),
                'op' => 'stamp',
                'card_id' => $request->cardId, 'repo' => $request->repo, 'dropped' => $dropped, 'withheld_pr_number' => $withheldPr,
                'pr_number_unconfirmed' => isset($dropped['pr_number']) && $move->storedRef->number === StoredPrNumberKind::SameNumber,
                'pr_url_withdrawn' => $urlWithdrawn,
                'pr_number_names_no_pr' => isset($dropped['pr_number']) && $move->storedRef->number === StoredPrNumberKind::NamesNoPr,
            ],
            $request->repo, $request->outcome, $request->cardId, 'correlation_ref_not_stamped',
        );
        $this->notes->record(CardNote::droppedCorrelationRef($request->cardId, $request->repo, $dropped, $move->storedRef, $withheldPr), $move);
        $this->comments->report($request->payload, 'correlation_ref_not_stamped', $move->mapping, ['dropped' => array_keys($dropped), 'stored' => $move->storedRef]);
    }

    /** @param  array<string, int|string>  $refs */
    private function write(CardMove $move, array $refs): void
    {
        $request = $move->request;
        try {
            $move->client->stampCorrelationRefs($request->cardId, $refs);
            // With the card's own board: on a card already at its stage this is the delivery's only record of a write.
            Log::info('kanban_move_card: stamped correlation refs', ['catalog_id' => 'move_card.stamped', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'stamp', 'card_id' => $request->cardId, 'refs' => array_keys($refs)] + MappedBoardGuard::boardContext($move->card, $move->mapping));
        } catch (RequestException $e) {
            if (! RefusalContext::isPermanent($e)) {
                // No alert: the write stays owed, and the owed-write queue alerts if it gives up.
                Log::warning('kanban_move_card: stamp failed transiently — the stamp stays owed and the retry re-stamps', ['catalog_id' => 'move_card.stamp_transient_failure', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'stamp', 'card_id' => $request->cardId] + RefusalContext::from($e));
                throw $e;
            }
            $this->alerts->warnAndNotify(
                'move_card.stamp_4xx',
                'kanban_move_card: stamp refused by kanban (4xx) — skipping (see `body` for the reason kanban gave)',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'stamp', 'card_id' => $request->cardId] + RefusalContext::from($e),
                $request->repo, $request->outcome, $request->cardId, RefusalContext::writeReason('stamp', $e),
            );
        }
    }
}
