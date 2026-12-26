<?php

namespace App\Bridge\Writeback;

use App\Bridge\Support\ExternalReferenceNormalizer;

/**
 * The card-side corroboration gate for an UNCORROBORATED title-only `card#` token
 * (card#5287 / DL-270, extended to the draft overlay by card#5953) — shared by the
 * move handler (KanbanMoveCardHandler) and the draft-overlay handler
 * (KanbanBlockReasonHandler) so both settle the identical residual identically.
 *
 * The classifier found the token in the PR TITLE with nothing agreeing in the head
 * branch — the only surface this install mints itself — so the PR's prose is the sole
 * claim that this PR is work on this card. A descriptive citation of ANOTHER card
 * ("… — supersedes card#5139") is lexically identical to that claim, and when the cited
 * card is on the SAME mapped board every other guard passes: the read succeeds, the
 * board matches, and somebody else's card is written to. So corroborate with evidence
 * the card ALREADY carries — no read either handler does not already make, which is
 * precisely why accept-if-the-card-tracks-no-other-PR was the approved residual answer
 * rather than refuse-every-title-only-token.
 *
 * Extracted rather than copied (canon #5): the emptiness test, the numeric-string
 * comparison and the fail-closed rules are subtle enough that a second implementation
 * would diverge, and the two consumers must never disagree about whether one card
 * corroborates one PR.
 */
final class CardTokenCorroboration
{
    /**
     * Must this write be refused? True only when the classifier flagged the token
     * uncorroborated AND the card already tracks a pull request that is not provably THIS
     * one — a card that already tracks another PR is overwhelmingly the foreign card a title
     * cited descriptively, and that is the single case where taking the title's word for it
     * writes to somebody else's work. False when the card tracks NO PR yet (the normal
     * shape of a card this PR is legitimately the first to touch) or already tracks THIS
     * PR (a redelivery, or a later action on the same PR).
     *
     * ⛔ "THIS PR" IS `(repo, number)` (DL-429), answered by {@see TrackedCardRef::namesPr}:
     * the card's `pr_url` must name `$eventRepo` and `$eventPr`. A repo moved to a new org
     * restarts its PR numbers, so a number-only compare read an old card's `oldorg/repo#148`
     * as the new repo's #148 and let a descriptive title move it. A card carrying only a bare
     * `pr_number` names no repo, so it can never show that its PR is this one — it is
     * refused, fail-closed, exactly like a value that names no pull request at all.
     *
     * "Tracks a PR" is either ref being present: a non-empty `pr_number` (the move handler's
     * add-if-missing stamp tests the same key the same way), or a `pr_url` naming a real pull
     * request. The `.../pull/0` placeholder names a repo and no pull request, so on its own
     * it tracks none. Fail-closed on anything else: an event with no PR number, or a
     * `pr_number` that names no single pull request (`'1.5'`), corroborates nothing.
     *
     * @param  mixed  $uncorroborated  the target payload's `card_token_uncorroborated` flag
     * @param  array<string, mixed>  $card  the card as already read by getCard()
     * @param  string  $eventRepo  the repo the event's pull request lives in
     * @param  mixed  $eventPr  this event's PR number, as the caller's payload spells it
     */
    public static function refuses(mixed $uncorroborated, array $card, string $eventRepo, mixed $eventPr): bool
    {
        if ($uncorroborated !== true) {
            return false;
        }

        $refs = new ExternalReferenceNormalizer;
        $payload = is_array($card['payload'] ?? null) ? $card['payload'] : [];
        $url = PrUrlRef::parse(self::cardPrUrl($card), $refs);
        if ((self::cardPr($card) ?? '') === '' && ($url === null || ! $url->namesPr())) {
            return false;   // tracks no PR → this PR may be its first
        }

        return ! TrackedCardRef::fromPayload($payload, $refs)->namesPr($eventRepo, $eventPr, $refs);
    }

    /**
     * Why {@see refuses} refused this card, for the two refusal log lines — the same four cases,
     * in the same order, as the refusal's card note ({@see CardNote::refusedUncorroboratedMove})
     * and PR comment: only a `pr_url` naming another pull request is "a DIFFERENT PR"; otherwise
     * the card holds only a `pr_number`, which names no pull request (DL-429 Decision 1) — the
     * same number with nothing confirming its repo ({@see StoredPrRef::numberUnconfirmed}), a
     * value that is not a pull-request number (DL-309), or a bare different number. The gate
     * never refuses a card whose `pr_url` names this pull request, nor one tracking nothing, so
     * the last arm is the bare number.
     */
    public static function refusalCause(StoredPrRef $stored): string
    {
        return match (true) {
            $stored->url === StoredPrUrlKind::NamesOtherPr => 'the card already tracks a DIFFERENT PR',
            $stored->numberUnconfirmed() => "the card's pr_number matches this PR's, but no pr_url confirms which repo it belongs to",
            $stored->number === StoredPrNumberKind::NamesNoPr => "the card's pr_number is not a pull-request number, so it names no pull request",
            default => 'the card carries a different pr_number — '.CardNote::BARE_NUMBER,
        };
    }

    /**
     * The card's stored `pr_url` as kanban returned it, or null when absent — {@see cardPr}'s
     * sibling, logged beside it by both refusal sites because the repo is what tells two
     * same-numbered pull requests apart (DL-429).
     *
     * @param  array<string, mixed>  $card
     */
    public static function cardPrUrl(array $card): mixed
    {
        $current = is_array($card['payload'] ?? null) ? $card['payload'] : [];

        return $current['pr_url'] ?? null;
    }

    /**
     * The card's tracked `pr_number` as kanban returned it, or null when absent — the
     * boundary-safe read (a kanban card is a system boundary; `payload` may be
     * non-array). Untyped on purpose: the value is numeric-string OR int depending on
     * whether it came straight from kanban or back through the durable inbox, and
     * {@see refuses} owns which of those compare equal. Both refusal sites log it, so
     * it is public rather than a third copy of the same `is_array` dance.
     *
     * @param  array<string, mixed>  $card
     */
    public static function cardPr(array $card): mixed
    {
        $current = is_array($card['payload'] ?? null) ? $card['payload'] : [];

        return $current['pr_number'] ?? null;
    }
}
