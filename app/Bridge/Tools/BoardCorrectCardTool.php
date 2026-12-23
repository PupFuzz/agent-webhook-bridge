<?php

namespace App\Bridge\Tools;

use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Exceptions\ToolRefusalException;
use App\Bridge\Support\BoardCardTextRefusal;
use App\Bridge\Support\BoardToolsConfig;
use App\Bridge\Support\CardTextCheck;
use App\Bridge\Writeback\CardTags;
use App\Bridge\Writeback\KanbanClient;
use App\Bridge\Writeback\KanbanFieldLimits;
use App\Bridge\Writeback\PinGuard;
use App\Bridge\Writeback\WritebackConfig;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

/**
 * board_correct_card (DL-326, card#8378; widened by DL-376, card#9201 / card#9202) — CORRECT a
 * card the calling agent MINTED or is ASSIGNED. The CORRECTION verb on the board-tools door — {@see BoardToolsRegistry} is
 * the shipped set, and is deliberately not restated as an ordinal here — and the one that
 * stops duplicate-minting
 * from being a seat's only available response to its own wrong card: before this,
 * an impl seat's whole board surface was create + read, so a card minted with a
 * wrong title could only be answered with a SECOND card — which then defeats every
 * downstream instrument that keys on one card per subject.
 *
 * ⭐ WHOSE CARD — the scoping question that decides this tool. Since DL-376 it has TWO
 * sufficient answers, each caller-unforgeable, and neither needed a new relation minted:
 *  1. MINTED — the card carries the mint stamp {@see BoardCreateCardTool} writes at birth: the
 *     payload key `created_by` holding the agent name, or on a board that does not register that
 *     key the legacy tag `created-by:<agent>` (card#11987 — both are read). Bridge-written and
 *     caller-unforgeable on this door: no tool takes a payload argument, the `created-by:` prefix
 *     is reserved on create and the guard casefolds, so no caller can plant any case variant of
 *     another agent's stamp. (A kanban user writing the card directly could set either; that
 *     was as true of the tag as it is of the key.)
 *  2. ASSIGNED — the card's own `assigned_user_id` is, compared as a strict integer, the
 *     kanban user {@see SeatKanbanUser::declaredForCallingSeat} resolves for the seat the DOOR
 *     sealed ({@see CallingSeat}) — its seat's id in the coord roster (DL-450). A seat the roster
 *     gives no id has no such user, so for it this arm is simply OFF. The resolver takes no name and this tool accepts no user-naming
 *     argument, so nothing a caller sends can choose which user is compared — the same
 *     construction `board_take_card` writes that field through.
 * Provenance answers who FILED a card and assignment answers who OWNS it now; the fleet hands
 * out work by the second, so a seat that could correct only what it minted was refused its own
 * work (card#9202) and could correct nothing that did not come through `board_create_card`
 * (card#9201).
 *
 * ⭐ THE RELATION THAT AUTHORIZED A WRITE IS RECORDED — `authorized_by` in the result and in the
 * success log — because an audit that flattened the two could not tell a former minter's edit
 * from the current owner's. ⚠ MINTED WINS WHEN BOTH HOLD, AND THE ASSIGNEE ARM IS NEVER EVALUATED
 * ON A MINTED CARD: evaluating it would put the roster read in front of every correction that
 * was authorized before DL-376, and a roster FAULT (an id two seats share, an unreadable
 * roster) would start refusing corrections the seat has always been allowed. So `minted` says the stamp
 * held; it says nothing about the assignee.
 *
 * ⛔ A ROW WITH NO READABLE `assigned_user_id` NEVER AUTHORIZES BY ASSIGNMENT. Present-null is
 * UNASSIGNED; an absent key or a non-integer value is a DEGRADED READ (the rule
 * {@see BoardTakeCardTool} states for the same field). Both fall through to the not-yours
 * refusal rather than to a message of their own, because a message only an EXISTING row can
 * produce would tell the caller the card exists.
 *
 * ⛔ NOT `actor_type`, and NOT `actor_id`. `actor_type: service` covers the bridge
 * AND every CLI writer, so it discriminates nothing; and `actor_id` identifies the
 * kanban USER, which every agent shares (they all write through the one writeback
 * user). Neither can answer "which SEAT filed this", which is the question. The
 * tag is the only per-seat provenance a card carries. (`assigned_user_id` is a different
 * kind of user id: the seat's OWN kanban user in the coord roster, which the resolver refuses
 * to answer with when the roster gives it to two seats.)
 *
 * ⛔ The stamp compare is CASE-SENSITIVE, deliberately the narrow direction. Agent
 * names are filesystem-cased config names, so `me` and `ME` can be two seats and a
 * casefolded compare would let one correct the other's cards. Nothing is lost by
 * being narrower than the writer: the bridge is the only writer of the mint stamp
 * (payload key or legacy tag) and it writes the exact agent name.
 *
 * ⭐ THE ID IS CALLER-SUPPLIED, SO IT IS ESTABLISHED BOARD-SCOPED BEFORE ANYTHING
 * READS IT. kanban's card id space is GLOBAL across every board on the instance,
 * so this tool resolves the card through
 * {@see KanbanClient::cardRowsOnBoard} — `q=board_id=<b> id=<n>` — and never
 * through `getCard()`, whose own docblock records that a caller reaching it with an
 * author-supplied id and no such check is the card#8375 / DL-323 defect. The
 * verdict is read off the ROWS, never off the call: the endpoint drops a term it
 * does not recognise and still answers 200, so a row establishes the card only if
 * its own `id` names it and its own `board_id` is this agent's configured board.
 * Board scope and the relation (minted or assigned) are two INDEPENDENT narrowings and both
 * are required.
 *
 * The LANE is deliberately not part of the authorization. A human may re-lane a
 * card legitimately, and the relation is what says the card is the seat's; a lane
 * test would make a re-laned card permanently uncorrectable by the seat that filed or
 * holds it. The response therefore reports no lane — it reports only what was checked.
 *
 * WHAT IS CORRECTABLE: `name`, `description`, `tags` — the caller-owned content,
 * and nothing else. ⚠ THE ACCEPT SET IS WHERE THAT HOLDS, NOT THE REFUSAL LIST:
 * `card_id` plus those three keys is the whole of it ({@see acceptedArguments}), and
 * {@see BoardToolDispatcher} refuses every other key before this tool runs. What
 * {@see FIELD_OWNERS} changes is the MESSAGE, never the outcome — the keys it
 * enumerates are refused in a sentence naming the owning authority
 * ({@see refusedArgumentReason}), and every other key is refused just as hard by the
 * dispatcher's generic `unknown argument` wording. Never silently ignored
 * either way: a silently dropped argument leaves the seat believing it corrected
 * something it did not, which is the "refuse loudly, never silently no-op" this
 * card was filed on. ⛔ The
 * offered set is deliberately NARROWER than `kbcard patch`'s corrective setters —
 * `type`, `external_id` and `origin` are refused — because THIS TOOL MUST NEVER
 * WRITE A FIELD `board_create_card` WOULD REFUSE AT BIRTH. A wider correction
 * authority than create authority is a laundering route: mint a clean card, then
 * "correct" in the reserved `type:` key, `triaged`, or a payload key the create
 * tool rejects outright.
 *
 * TAGS ARE REPLACED WHOLESALE BY KANBAN, so the write re-sends every tag on the card
 * that is somebody else's control ({@see CallerTagPolicy::isPreserved}) and lets the
 * caller's list replace only the rest. ⭐ THAT SET IS A SUPERSET OF THE TAGS A CALLER
 * MAY NOT SUPPLY, and the difference is the whole point: the bridge-stamped ones
 * (`created-by:` — on a card stamped with the legacy tag rather than the payload key,
 * losing it locks the seat out of its own card; `idem:` —
 * re-opening duplicate minting under that key; `triaged`/`type:` — undoing the triage
 * pass) a caller could not restore because it may not supply them, but `no-automove`
 * and this install's `hold_marker_tags` are a HUMAN's pin on the card, forgeable and
 * therefore absent from the refuse list, and deleting one hands the next `merged`
 * event the terminal move card#8289 exists to prevent. This tool already refuses
 * `block_reason` by name; preserving only half the same pin would protect one half and
 * destroy the other.
 *
 * ⭐ A NEW DESCRIPTION CAN ADD A TAG. When the `description` written earns a tag under the rule
 * file's `description.derived_tags` ({@see CardTextCheck::derivedTags}, e.g. `operator-directed`),
 * the tag is added — to the caller's `tags` list when the call sends one, otherwise to every tag the
 * row already carries — unless it is already there, and the result's `derived_tags` says which and
 * why. It is only ever added: a description that earns nothing, or a clear, touches no tag. This tool
 * has no tag-removal argument, so `kbcard patch --remove-tags` winning over the description has no
 * counterpart here; a later `tags` list without the tag and without such a description drops it,
 * as `kbcard patch --tags` does.
 *
 * ⚠ `kbcard` records the sharp edge of a read-merge-write on this field — an unreadable
 * tag list treated as "no tags" destroys every tag. The mint stamp is the payload key or the
 * legacy tag, so a MINTED row need not carry a readable tag list either, and the ASSIGNED arm
 * authorizes without reading the tags at all. ⛔ Both are therefore GUARDED
 * ({@see requireReadableTagList}): a `tags` correction on a row whose `tags` key is absent, is
 * not a list, or holds any entry that is not a string refuses, while present-null — kanban stores `tags` as a nullable json column, so
 * an untagged card can carry it — is an empty list and deletes nothing. The OPERATOR-declared half of the
 * set is a different matter, because it comes from `writeback.json` rather than from
 * the row: a config the bridge cannot parse means the hold vocabulary is UNKNOWN, and a
 * wholesale replace under an unknown hold vocabulary is exactly the deletion this
 * paragraph exists to stop — so a `tags` correction refuses there, naming the config.
 *
 * ⭐ A PINNED CARD REFUSES A `name` CORRECTION (card#8557). The DL-178 hold — a non-empty
 * `block_reason` or a `no-automove` tag — governs a card's STAGE, its LIFECYCLE and, since
 * that card, the fields {@see PinGuard::PINNED_FIELDS} names, and this door is one of the
 * producers that writes one. The seat is told BY NAME and nothing is written; a silent
 * no-op would leave it believing it renamed a card it did not, which is the same defect
 * the foreign-argument refusal above exists to prevent, and the pin's whole point is that
 * an operator returns to the card they froze. ⛔ IT IS SCOPED TO THE GOVERNED FIELDS, not to
 * the call: `description` and `tags` corrections still land on a held card, because the
 * ruling deliberately did not freeze every field (freezing them all would stop the
 * correlation stamps automation legitimately writes). ⚠ A call that sends `name` ALONGSIDE
 * them writes NOTHING — the PATCH is one request and there is no half-applied form of it —
 * so the refusal says so rather than leaving the seat to infer which half landed. ⚠ Its
 * REPORT is this tool's, not `PinGuard`'s: the writeback arms mint an `alert_channel` push
 * keyed `(repo, outcome, reason)` and this door has neither a repo nor an outcome, so the
 * refusal travels back down the call that asked, carrying {@see PinGuard::REASON} in the log.
 *
 * REFUSALS ARE DETERMINISTIC, WHICH IS WHY THE BOARD'S OWN 4xx ARE REPORTED AS ONE.
 * Every refusal here is a {@see ToolRefusalException} (422-class): a request that fails
 * identically however many times it is sent. That deliberately includes a 401, 403, 404
 * or 422 the BOARD answers — a rotated token, a permission fault, a card that no longer
 * exists and a value kanban's validator rejects are all permanent — and reporting them
 * as the dispatcher's retryable 502 would send a seat into the retry loop DL-020 exists
 * to warn about. Each names its own cause, and the ones that are an INSTALL fault
 * rather than a caller fault say so. ⛔ The 422 arm relays the board's own reason only
 * through {@see BoardCallRefusal::boardReason} (DL-384): the body is an upstream response,
 * so what reaches the seat is its field errors, redacted and bounded, never the body itself.
 */
final class BoardCorrectCardTool implements Tool
{
    /** `authorized_by`: the row carries the calling agent's own mint stamp (payload key or legacy tag). */
    private const AUTHORIZED_BY_MINT = 'minted';

    /** `authorized_by`: the row's `assigned_user_id` is the calling seat's own kanban user. */
    private const AUTHORIZED_BY_ASSIGNMENT = 'assigned';

    /**
     * ⚠ ONE CONSTANT BECAUSE THE TWO THROW SITES MUST STAY BYTE-IDENTICAL — see
     * {@see BoardCreateCardTool}'s `TITLE_REFUSAL` for the reasoning; `name` is the same
     * shape one tool over (not-a-string at the HTTP door, empty-once-trimmed at the ssh
     * door, one refusal either way).
     */
    private const NAME_REFUSAL = 'board_correct_card: `name` must be a non-empty string — a card cannot be left without one, so there is no "clear" for this field (omit `name` to leave it alone)';

    /**
     * Fields a caller may plausibly try to correct that are NOT this tool's to
     * write, each with the authority that owns it. Keyed LOWERCASE; the arg name is
     * casefolded before the lookup so a `Column` gets the named reason rather than
     * the dispatcher's generic unknown-argument one.
     *
     * @var array<string, string>
     */
    private const FIELD_OWNERS = [
        'workflow_stage_id' => 'a column move is a DIFFERENT authority and is deliberately not exposed here',
        'stage' => 'a column move is a DIFFERENT authority and is deliberately not exposed here',
        'column' => 'a column move is a DIFFERENT authority and is deliberately not exposed here',
        'move' => 'a column move is a DIFFERENT authority and is deliberately not exposed here',
        'swimlane_id' => 'your write scope is forced from your bridge identity — an argument never names a lane or a board',
        'board_id' => 'your write scope is forced from your bridge identity — an argument never names a lane or a board',
        'payload' => 'the bridge stamps card payload (correlation refs); a seat never writes it',
        'dl_number' => 'a correlation ref the bridge writeback stamps from a merged PR, never a caller',
        'pr_number' => 'a correlation ref the bridge writeback stamps from a merged PR, never a caller',
        'pr_url' => 'a correlation ref the bridge writeback stamps from a merged PR, never a caller',
        'issue_number' => 'a correlation ref the bridge writeback stamps, never a caller',
        'issue_url' => 'a correlation ref the bridge writeback stamps, never a caller',
        'version' => 'a correlation ref the bridge writeback stamps at release, never a caller',
        'origin' => 'a payload custom field — the bridge owns card payload',
        'external_id' => 'the board-unique sync id; the bridge does not set it even at create (a colliding id 422s the whole board)',
        'external_link' => 'the correlation link the by-ref lookup derives its source from; bridge-owned',
        'type' => '`type:` is a RESERVED tag prefix (the triage/coord typing key) and is refused at create too',
        'card_type_id' => '`type:` is a RESERVED tag prefix (the triage/coord typing key) and is refused at create too',
        'triaged' => 'tool-filed cards are born untriaged by design; the triage pass owns that tag',
        'block_reason' => "the writeback's pinned-card opt-out (DL-193) — bridge-owned",
        'archived' => 'a retire is a lifecycle act, not a field write, and is not this tool\'s to make or undo',
        'archived_at' => 'a retire is a lifecycle act, not a field write, and is not this tool\'s to make or undo',
        '_action' => 'a lifecycle control key, not a field — not this tool\'s to send',
        'priority' => 'not part of this tool\'s contract',
        'due_date' => 'not part of this tool\'s contract',
        // card#9170: this one has an OWNER now rather than merely being outside the
        // contract — and the sentence is load-bearing in a way the others are not. A seat
        // reaching for `assigned_user_id` here is reaching for the one value the take door
        // will never accept from a payload, so the refusal names the tool that does it AND
        // says why no argument anywhere carries a user id.
        'assigned_user_id' => '`board_take_card` claims a card for you, and it resolves WHICH user you are from your bridge identity — no tool on this door takes a user id as an argument',
        'assignee' => '`board_take_card` claims a card for you, and it resolves WHICH user you are from your bridge identity — no tool on this door takes a user id as an argument',
    ];

    public function name(): string
    {
        return 'board_correct_card';
    }

    public function acceptedArguments(): array
    {
        return ['card_id', 'name', 'description', 'tags'];
    }

    public function refusedArgumentReason(string $key): ?string
    {
        $owner = self::FIELD_OWNERS[strtolower($key)] ?? null;

        return $owner === null ? null : "`{$key}` is not correctable here — {$owner}.";
    }

    public function call(array $args, BoardToolsConfig $cfg, KanbanClient $client, string $agentName): array
    {
        // EVERY argument is validated before any request is made, so a refused
        // call reads nothing and writes nothing.
        $cardId = $this->requireCardId($args);
        $fields = $this->textCorrections($args);
        $callerTags = $this->callerTags($args);
        if ($fields === [] && $callerTags === null) {
            throw new ToolRefusalException('board_correct_card: nothing to correct — pass at least one of `name`, `description`, `tags`. Nothing was written.');
        }

        $derived = ($fields['description'] ?? '') === '' ? [] : CardTextCheck::derivedTags($fields['description'], $this->name());

        $boardId = (int) $cfg->boardId;
        // Resolved BEFORE the lookup, so a call that cannot establish the hold
        // vocabulary reads nothing and writes nothing — and so a config fault is
        // reported as itself rather than as a tag correction that half-applied.
        $holdTags = $callerTags === null ? [] : $this->installHoldTags($boardId);
        [$row, $authorizedBy] = $this->ownedRow($client, $boardId, $cardId, $agentName);

        $tagsWritten = null;
        if ($callerTags !== null) {
            $this->requireReadableTagList($row, $cardId, $boardId, $agentName, 'correcting `tags` REPLACES the card\'s whole list');
            $tagsWritten = $this->tagsToWrite($row, [...$callerTags, ...DerivedCardTags::missingFrom($derived, $callerTags)], $holdTags);
        } elseif ($derived !== []) {
            $tagsWritten = $this->tagsWithDerived($row, $derived, $cardId, $boardId, $agentName);
        }
        if ($tagsWritten !== null) {
            $fields['tags'] = $tagsWritten;
        }
        if (PinGuard::isPinnedAgainst($row, $fields)) {
            Log::warning('board_correct_card: refused — the card is PINNED and this correction writes a field the pin governs', [
                'agent' => $agentName, 'card_id' => $cardId, 'board_id' => $boardId,
                'fields' => array_keys($fields), 'reason' => PinGuard::REASON,
            ]);

            throw new ToolRefusalException("board_correct_card: card {$cardId} is PINNED — it carries a `block_reason` or a `no-automove` tag, which is how a human says this card is frozen, and a `name` correction is one of the writes that hold covers (the bridge's own automation is refused the same write on the same card). NOTHING WAS WRITTEN — not the name, and not the `description` or `tags` you may have sent with it. Ask whoever pinned it to lift the pin, or correct `description`/`tags` on their own without `name`.");
        }

        try {
            $client->patchCard($cardId, $fields);
        } catch (RequestException $e) {
            throw $this->writeRefusal($e, $cardId, $agentName);
        }

        $corrected = array_keys($fields);
        Log::info('board_correct_card: corrected', [
            'agent' => $agentName, 'card_id' => $cardId, 'board_id' => $boardId, 'fields' => $corrected,
            'authorized_by' => $authorizedBy,
        ]);

        $result = [
            'corrected' => true,
            'card_id' => $cardId,
            // OBSERVED, not restated (the DL-299 rule): the row that authorized this
            // write was accepted only because its OWN `board_id` equalled this value,
            // so on any call that reaches here the two are the same reading — a
            // divergence is a refusal, not a response. That is why there is no
            // `*_observed` flag: there is no state in which this tool answers with a
            // board it did not read.
            'board_id' => $boardId,
            'fields' => $corrected,
            // WHICH relation made this card the caller's (DL-376): `minted` or `assigned`.
            'authorized_by' => $authorizedBy,
        ];
        if ($tagsWritten !== null) {
            $result['tags_written'] = $tagsWritten;
        }
        if ($derived !== []) {
            $result['derived_tags'] = $derived;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function requireCardId(array $args): int
    {
        $cardId = $args['card_id'] ?? null;
        // is_int, not is_numeric: a float or a decorated string is a caller bug
        // whose coercion would name a DIFFERENT card, and this id selects the row
        // a write lands on.
        if (! is_int($cardId) || $cardId < 1) {
            throw new ToolRefusalException('board_correct_card: `card_id` is required and must be a positive integer (the id `board_my_cards` reports for the card)');
        }

        return $cardId;
    }

    /**
     * The TEXT fields this call writes.
     *
     * ⭐ ONE RULE FOR EVERY ARGUMENT: a key that is PRESENT is a correction; a key
     * that is ABSENT leaves its field alone. So `description` present with an empty
     * value CLEARS the description, and omitting it is how you keep it.
     *
     * ⛔ `null` and `""` are ONE VALUE here, and that is a measured property of the
     * HTTP door rather than a choice: Laravel's global `ConvertEmptyStringsToNull`
     * (with `TrimStrings` ahead of it) rewrites `"description": ""` to null before
     * the controller reads `args`, while the ssh door
     * (`bridge:tools-call`) json_decodes the body itself and preserves it. Treating
     * them as one value is what keeps this tool's contract identical on both
     * transports; discriminating them would give the same call two meanings
     * depending on how the seat is wired. ⚠ This is why `board_create_card`'s rule
     * (present-null == absent) is deliberately NOT copied — there, null cannot mean
     * "clear", because a card being born has nothing to clear.
     *
     * `name` has no empty form: a card must have one, so a present-but-empty name is
     * refused rather than written — and it is bounded at
     * {@see KanbanFieldLimits::NAME_MAX}, kanban's own cap, so an over-long title is a
     * named caller-fixable refusal instead of a board 422 the seat reads as a retryable
     * `502 upstream board error`.
     *
     * ⭐ BOTH TEXT FIELDS ARE TRIMMED THROUGH {@see BoardToolArgs}, AND THAT IS WHAT MAKES
     * ONE CALL MEAN ONE THING ON BOTH DOORS. `TrimStrings` runs ahead of
     * `ConvertEmptyStringsToNull` on the HTTP door only, so a blank `description` arrives
     * as null there (⇒ clear) and as its literal self over ssh (⇒ a card whose body is
     * whitespace). Trimming here converges them — for `"   "` and, since card#9155, for
     * the invisible-character class too.
     *
     * ⛔ WHICH TRIM IS LOAD-BEARING, AND AN EARLIER REVISION OF THIS DOCBLOCK CLAIMED A
     * CONVERGENCE PHP'S `trim()` DOES NOT DELIVER (card#8985 r2). The middleware trims with
     * `Str::trim`, whose `Str::INVISIBLE_CHARACTERS` set includes `\x{00A0}` and much else;
     * PHP's ASCII `trim()` strips none of them. **Measured:** a description of one
     * non-breaking space arrived NULL at the HTTP door (⇒ clear) and survived `trim()` here,
     * so over ssh it was WRITTEN as the card's body; `name` (and `board_create_card`'s
     * `title`) had the same gap one step earlier — `trim($name) === ''` is FALSE for that
     * value, so ssh accepted a visually blank title the HTTP door refuses. {@see BoardToolArgs}
     * closes it by delegating to the middleware's own `Str::trim` BY IDENTITY, for every tool
     * at once, and owns the reasoning; this docblock deliberately does not restate the set.
     *
     * ⚠ WHAT IS STORED IS THE TRIMMED VALUE, which is what the HTTP door stores — there the
     * middleware has already run when the controller reads `args`. `name`'s length bound
     * deliberately stays on the value AS SENT: it is conservative that way (raw within the
     * cap implies the trimmed value is), and moving it would make this door ACCEPT a padded
     * over-long name it refuses today, which is a permissive change and its own gate.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, string>
     */
    private function textCorrections(array $args): array
    {
        $fields = [];

        if (array_key_exists('name', $args)) {
            $name = $args['name'];
            // EMPTY is the middleware's definition, not PHP's ({@see BoardToolArgs}), and
            // it is answered before the cap so a blank-and-over-long name refuses with the
            // same sentence on both doors. ⚠ The cap itself stays on the value AS SENT and
            // the TRIMMED value is what is written — see `requireTitle()` in
            // {@see BoardCreateCardTool} for why that asymmetry is deliberate.
            if (! is_string($name)) {
                throw new ToolRefusalException(self::NAME_REFUSAL);
            }
            $trimmed = BoardToolArgs::trimmed($name);
            if ($trimmed === '') {
                throw new ToolRefusalException(self::NAME_REFUSAL);
            }
            $tooLong = BoardCallRefusal::overLongName($this->name(), 'name', $name, 'Nothing was written');
            if ($tooLong !== null) {
                throw $tooLong;
            }
            $refusal = BoardCardTextRefusal::title($trimmed, $this->name(), 'nothing was written.');
            if ($refusal !== null) {
                throw new ToolRefusalException($refusal, reason: 'card_text_title');
            }
            $fields['name'] = $trimmed;
        }

        if (array_key_exists('description', $args)) {
            $description = $args['description'];
            if ($description !== null && ! is_string($description)) {
                throw new ToolRefusalException('board_correct_card: `description` must be a string, or null/"" to CLEAR it (omit `description` to leave it alone)');
            }
            $fields['description'] = BoardToolArgs::trimmed($description ?? '');
            // A CLEAR is not held to the rules, as `kbcard patch` checks only a description it writes:
            // the rules read the value being written, and an empty one writes no text.
            if ($fields['description'] !== '') {
                $refusal = BoardCardTextRefusal::description($fields['description'], $this->name(), 'Nothing was written.');
                if ($refusal !== null) {
                    throw new ToolRefusalException($refusal, reason: 'card_text_description');
                }
            }
        }

        return $fields;
    }

    /**
     * The caller's sanitized tag list, or NULL when the call names no tags at all —
     * the same present/absent rule {@see textCorrections} states. An empty list (or
     * a null, which the HTTP door cannot tell from one) is a real instruction:
     * *drop my tags*. It is not the same as omitting the key, and the two must not
     * collapse when the write replaces the list wholesale.
     *
     * @param  array<string, mixed>  $args
     * @return list<string>|null
     */
    private function callerTags(array $args): ?array
    {
        if (! array_key_exists('tags', $args)) {
            return null;
        }

        return CallerTagPolicy::sanitize($args, $this->name());
    }

    /**
     * The card's row, established on THIS agent's board AND related to the calling seat
     * (minted by it, or assigned to it) — with the relation that authorized it — or a
     * refusal. Both narrowings are required and neither is sufficient (see the class
     * docblock).
     *
     * ⚠ A not-yours refusal and a no-such-card refusal are DELIBERATELY one
     * message: the seat is not told whether a card it does not own exists, which is
     * the same non-disclosure posture the door already takes on an unknown bearer.
     * The one exception is the card the seat DOES own on the archived side — naming
     * the retire there is not a disclosure (the relation proves the card is the
     * caller's), and the alternative is telling a seat that a card it demonstrably
     * filed or holds is "not one of yours", which is a false statement made by a guard.
     *
     * ⛔ THE CALLER'S KANBAN USER IS RESOLVED ON EVERY PATH THAT ENDS IN "NOT YOURS", and the
     * no-such-card path is the one that would otherwise skip it. The resolver refuses with an
     * INSTALL-FAULT message when the roster cannot say who the caller is (an id two agents
     * declare, an unreadable roster, a seat no longer in it); if only an existing, unminted row
     * reached it, that message would be a tell that the card exists. Resolved everywhere, it is a
     * statement about the install and nothing else. An UNDECLARED id is not one of those faults —
     * the arm is off and the ordinary not-yours refusal stands, which is install-wide state too. A MINTED row
     * never reaches it (class docblock), live or archived.
     *
     * @return array{0: array<string, mixed>, 1: string} the row, and the relation that authorized it
     */
    private function ownedRow(KanbanClient $client, int $boardId, int $cardId, string $agentName): array
    {
        try {
            $found = BoardScopedRow::lookUp($client, $boardId, $cardId, $this->name(), $agentName);
        } catch (RequestException $e) {
            throw $this->lookupRefusal($e, $cardId, $agentName);
        }

        if ($found->live !== null) {
            $authorizedBy = $this->authorizingRelation($found->live, $cardId, $boardId, $agentName);
            if ($authorizedBy === null) {
                Log::warning('board_correct_card: refused — the card is on the agent\'s board but carries neither its mint stamp nor its kanban user as the assignee', [
                    'agent' => $agentName, 'card_id' => $cardId, 'board_id' => $boardId,
                ]);

                throw new ToolRefusalException($this->notYoursMessage($cardId, $boardId));
            }

            return [$found->live, $authorizedBy];
        }

        // Without the archived side, a retired card of the seat's own is refused as "not yours",
        // which is untrue and unactionable.
        $retired = $found->archived;
        if ($retired !== null && $this->authorizingRelation($retired, $cardId, $boardId, $agentName) !== null) {
            throw new ToolRefusalException("board_correct_card: card {$cardId} is ARCHIVED — an archived card is a deliberate retire, and un-retiring one is not this tool's to do, so nothing was written. Unarchive it if the work is live again.");
        }
        if ($retired === null) {
            // No row on either side, so no relation was evaluated — resolve the caller anyway,
            // so an unresolvable identity refuses here exactly as it does for an existing card.
            $this->callerKanbanUserId();
        }

        Log::warning('board_correct_card: refused — no card with this id is on the agent\'s board', [
            'agent' => $agentName, 'card_id' => $cardId, 'board_id' => $boardId,
        ]);

        throw new ToolRefusalException($this->notYoursMessage($cardId, $boardId));
    }

    /**
     * WHICH RELATION makes this row the calling seat's — {@see AUTHORIZED_BY_MINT},
     * {@see AUTHORIZED_BY_ASSIGNMENT}, or null for neither. The mint stamp is checked FIRST
     * and, when it holds, the assignee arm is not evaluated at all (class docblock: every
     * correction authorized before DL-376 stays independent of the roster read).
     *
     * @param  array<string, mixed>  $row
     */
    private function authorizingRelation(array $row, int $cardId, int $boardId, string $agentName): ?string
    {
        if ($this->stampedBy($row, $agentName)) {
            return self::AUTHORIZED_BY_MINT;
        }

        return $this->assignedToCaller($row, $cardId, $boardId, $agentName) ? self::AUTHORIZED_BY_ASSIGNMENT : null;
    }

    /**
     * Whether the row's own `assigned_user_id` is the calling seat's kanban user.
     *
     * ⛔ STRICT, AND FAIL-CLOSED ON A DEGRADED READ. The match is {@see SeatCardScope::isAssignedTo},
     * the one strict test every assignee arm on this door uses: only an `int` on the row can match,
     * and it must be IDENTICAL to the resolved id — no `==`, no numeric-string coercion — so `null`,
     * `""`, `"0"` or a decorated string never equal anybody. Present-null is the ordinary
     * UNASSIGNED answer and is quiet; an ABSENT key or any other non-integer is a read that
     * cannot say whose card this is, so it is logged and does not authorize.
     *
     * The caller is resolved BEFORE the row is read, so an install whose identity cannot be
     * established refuses identically whatever shape the row's assignee has. A caller with no
     * declared id holds nothing by assignment and is answered `false` without reading the row.
     *
     * @param  array<string, mixed>  $row
     */
    private function assignedToCaller(array $row, int $cardId, int $boardId, string $agentName): bool
    {
        $callerUserId = $this->callerKanbanUserId();
        if ($callerUserId === null) {
            return false;
        }

        if (SeatCardScope::isAssignedTo($row, $callerUserId)) {
            return true;
        }

        $holder = $row['assigned_user_id'] ?? null;
        if (! is_int($holder) && (! array_key_exists('assigned_user_id', $row) || $holder !== null)) {
            Log::warning('board_correct_card: the row carries no readable assigned_user_id, so the assignee arm cannot authorize this correction', [
                'agent' => $agentName, 'card_id' => $cardId, 'board_id' => $boardId, 'reason' => 'assigned_user_id_unreadable',
            ]);
        }

        return false;
    }

    /**
     * The calling seat's own kanban user, or null when the roster gives it none — through the same
     * roster lookup `board_take_card` writes the field with, and this tool's ONLY call site into
     * it. It takes no name: the seat is the one the front door sealed, so no argument this tool
     * receives can reach the value compared. A roster that cannot say who the caller is refuses
     * with the resolver's named INSTALL fault.
     */
    private function callerKanbanUserId(): ?int
    {
        return SeatKanbanUser::declaredForCallingSeat($this->name());
    }

    /**
     * ⚠ THE THIRD DISJUNCT IS NOT PADDING — IT IS THE ONLY CHANNEL AN UNREADABLE BOARD
     * HAS. kanban's search floors a caller to the boards it is a MEMBER of and answers
     * 200 with zero rows for every other one, so a board the writeback token cannot see
     * and a board with no such card are ONE answer here (DL-323's
     * `mapped_board_unreadable_to_this_token`); without this sentence the seat is told
     * "not one of yours" about a card that may well be its own. It is on the SHARED
     * message deliberately: a sentence added to the no-rows arm alone would make the
     * three arms distinguishable and undo the non-disclosure Decision 9 is built on.
     */
    private function notYoursMessage(int $cardId, int $boardId): string
    {
        return "board_correct_card: card {$cardId} is not one of yours — this tool corrects only cards on your own board that YOU filed (the bridge's mint stamp: the `created_by` payload key, or the legacy `created-by:` tag) or that are ASSIGNED to you (the card's `assigned_user_id` is the kanban user your bridge identity resolves to). Nothing was written. ⚠ A board the bridge's writeback token is not a MEMBER of answers exactly the same way: kanban's search returns zero rows rather than an error, so an unreadable board and an empty one are one answer here — if you believe you filed this card or hold it, have your operator check that token's membership of board {$boardId}. Use `board_my_cards` to see the cards you can correct, or `board_create_card` if this is new work.";
    }

    /**
     * Whether the row carries THIS agent's mint stamp — the payload key `created_by` holding the agent
     * name, or the legacy `created-by:<agent>` tag that boards which do not register the key still get
     * (card#11987). Case-SENSITIVE (class docblock), and a row whose `tags` / `payload` are unreadable
     * is not stamped by that half — fail-closed, and the same read that makes the wholesale tag
     * rewrite safe.
     *
     * @param  array<string, mixed>  $row
     */
    private function stampedBy(array $row, string $agentName): bool
    {
        $payload = $row['payload'] ?? null;
        if (is_array($payload) && ($payload[BoardCreateCardTool::CREATED_BY_KEY] ?? null) === $agentName) {
            return true;
        }

        return in_array("created-by:{$agentName}", $this->rowTags($row), true);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function rowTags(array $row): array
    {
        $tags = [];
        foreach (is_array($row['tags'] ?? null) ? $row['tags'] : [] as $tag) {
            if (is_string($tag)) {
                $tags[] = $tag;
            }
        }

        return $tags;
    }

    /**
     * The row's tag list, or a refusal of any tag write — a `tags` correction, or the tag a new
     * description earns — on a row whose tag list cannot be read IN FULL. `$why` names that write. kanban replaces
     * `tags` wholesale, so the preserved half ({@see tagsToWrite}) is only as complete as the
     * row's list, and {@see rowTags} keeps string entries only: composed from a list that is
     * absent, not a list, or holds ANY non-string entry, the write would silently omit — and so
     * DELETE — every tag it could not read, holds and other agents' stamps included. It passes
     * only for present-null (a real, empty answer) or a list whose entries are ALL strings.
     *
     * ⚠ Reached through either arm: the ASSIGNED arm's authorization never reads the tags, and a
     * MINTED row's stamp is the payload key or the legacy tag, so its list may hold no stamp at all,
     * be a keyed object, or carry an unreadable entry beside one. It is refused by its own name
     * because the call is already authorized: the card is the caller's, so naming the cause
     * discloses nothing.
     *
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function requireReadableTagList(array $row, int $cardId, int $boardId, string $agentName, string $why): array
    {
        $tags = CardTags::readable($row);
        if ($tags !== null) {
            return $tags;
        }

        Log::warning('board_correct_card: refused a tag write — the row carries no readable tag list, so a wholesale replace could delete tags this call cannot see', [
            'agent' => $agentName, 'card_id' => $cardId, 'board_id' => $boardId,
        ]);

        throw new ToolRefusalException("board_correct_card: the board's row for card {$cardId} carries no readable tag list, and {$why} — so this call cannot tell which tags that would delete, and it refuses rather than delete them. Nothing was written. Correcting `name`, or a `description` that earns no tag, is unaffected. This is an INSTALL fault (the board is answering a shape the bridge does not recognise); report it to your operator.");
    }

    /**
     * The tag list that adds what a new description earns to the card's own, or null when the card
     * already holds all of it. Without a caller `tags` list the PATCH re-sends EVERY tag the row
     * carries, so no hold vocabulary is needed — but the row's list must be readable in full, for the
     * reason {@see requireReadableTagList} gives.
     *
     * @param  array<string, mixed>  $row
     * @param  list<array{tag: string, note: string}>  $derived
     * @return list<string>|null
     */
    private function tagsWithDerived(array $row, array $derived, int $cardId, int $boardId, string $agentName): ?array
    {
        $held = $this->requireReadableTagList($row, $cardId, $boardId, $agentName, "this `description` earns the tag '{$derived[0]['tag']}', and adding it REPLACES the card's whole tag list");
        $missing = DerivedCardTags::missingFrom($derived, $held);

        return $missing === [] ? null : [...$held, ...$missing];
    }

    /**
     * The tag list the PATCH sends: the caller's list, plus every tag the card
     * already carries that is somebody ELSE'S control. kanban replaces `tags`
     * wholesale, so a tag not re-sent is a tag deleted.
     *
     * De-duplicated preserving first-seen order (the caller's own order survives),
     * so a caller re-sending a tag the card already carries writes it once.
     *
     * @param  array<string, mixed>  $row
     * @param  list<string>  $callerTags  the sanitized caller list
     * @param  list<string>  $holdTags  this board's declared `hold_marker_tags`
     * @return list<string>
     */
    private function tagsToWrite(array $row, array $callerTags, array $holdTags): array
    {
        $tags = $callerTags;
        foreach ($this->rowTags($row) as $existing) {
            if (CallerTagPolicy::isPreserved($existing, $holdTags)) {
                $tags[] = $existing;
            }
        }

        return array_values(array_unique($tags));
    }

    /**
     * This board's OPERATOR-DECLARED hold-marker tags (DL-194), or a refusal when the
     * config that declares them cannot be read.
     *
     * ⭐ THE SEAT KNOWS A BOARD AND `writeback.json` IS KEYED BY REPO, which is the only
     * reason this needs a primitive at all: {@see WritebackConfig::holdMarkerTagsForBoard}
     * is the board-keyed read, deduped across every repo mapping that targets the board
     * (several can).
     *
     * THE THREE STATES ARE DIFFERENT ANSWERS AND ARE NOT COLLAPSED:
     *  - no `writeback.json` (or no config dir) ⇒ `loadDefault()` is null ⇒ this install
     *    declares no hold tags. `[]` is the TRUE answer, not a fallback.
     *  - a parsed config ⇒ the declared set, possibly empty for this board.
     *  - a config that will not parse ⇒ the hold vocabulary is UNKNOWN, and a wholesale
     *    tag replace under an unknown hold vocabulary can silently delete a human's
     *    hold. Refuse the correction and name the file: an install fault the seat cannot
     *    fix and must not retry. ⚠ This is reachable, not defensive — the board-tools
     *    path builds its client through `WritebackClientFactory`, which never touches
     *    `writeback.json`, so a malformed file breaks nothing else on this door.
     *
     * @return list<string>
     */
    private function installHoldTags(int $boardId): array
    {
        try {
            $writeback = WritebackConfig::loadDefault();
        } catch (ConfigException $e) {
            Log::warning('board_correct_card: refused a tag correction — writeback.json will not parse, so this board\'s hold-marker vocabulary is unknown', [
                'board_id' => $boardId, 'error' => $e->getMessage(),
            ]);

            throw new ToolRefusalException("board_correct_card: the bridge cannot read its own `writeback.json`, so it cannot tell which tags this install treats as a HOLD on board {$boardId} — and correcting `tags` replaces the card's whole list, which would silently delete one. Nothing was written. This is an INSTALL fault, not something your arguments can fix; report it to your operator. Correcting `name`/`description` alone is unaffected.");
        }

        return $writeback?->holdMarkerTagsForBoard($boardId) ?? [];
    }

    /**
     * A 4xx the BOARD answered on the ownership lookup, mapped to a named refusal.
     * Which statuses refuse and which are re-thrown is {@see BoardCallRefusal}'s; what a call
     * that gets no answer returns is `docs/board-tools.md` § A PERMANENT board 4xx.
     *
     * ⭐ WHICH STATUSES THOSE ARE, AND WHY EACH IS AN INSTALL FAULT, IS NOT THIS TOOL'S
     * TO DECIDE ANY MORE — {@see BoardCallRefusal} owns both for the whole door
     * (card#8486). It was decided here first (DL-326), which is exactly what made
     * `board_my_cards` and `board_create_card` answer the same faults with the
     * dispatcher's retryable 502. This tool keeps only what is ITS OWN: the log line,
     * and the two clauses saying what was being read and what the call did not do.
     * ⛔ In particular the 403 cause names the token's ABILITIES and not its board
     * membership — a membership gap arrives as a not-found refusal here
     * ({@see notYoursMessage} carries that disjunct), never as a 403. ⚠ That is a property
     * of the ROUTE, not of the door: this lookup is a card SEARCH, which kanban floors to
     * the caller's own boards, so the route class is named explicitly rather than defaulted
     * ({@see BoardReadRoute} — a board-scoped read 403s on exactly the membership this
     * message rules out).
     */
    private function lookupRefusal(RequestException $e, int $cardId, string $agentName): \Throwable
    {
        $status = BoardCallRefusal::permanentOnRead($e);
        if ($status === null) {
            return $e;
        }

        Log::warning('board_correct_card: the board-scoped ownership lookup was refused by the board', [
            'agent' => $agentName, 'card_id' => $cardId, 'status' => $status,
        ]);

        return BoardCallRefusal::readRefusal(
            $this->name(),
            BoardReadRoute::Search,
            $status,
            "your board to establish that card {$cardId} is yours",
            'so nothing was written and nothing was read about the card',
        );
    }

    /**
     * A 4xx the BOARD answered on the WRITE. Every arm is deterministic, so every one
     * is a refusal rather than the retryable 502: a 404 means the card stopped existing
     * between the ownership check and the write (deleted or archived under us), a 403
     * means the token may read the card and not write it, a 401 means the token is no
     * longer accepted at all, and a 422 means the board refused a VALUE the PATCH carried —
     * which no number of retries will change either.
     *
     * ⛔ THE 422 ARM IS THE ONE THAT MAKES THE BRIDGE-SIDE VALUE BOUNDS SAFE TO GET
     * WRONG. Those bounds ({@see KanbanFieldLimits}) mirror rules that live in kanban's
     * repo, so they can go stale; with 422 on the retryable path, a stale bound became a
     * seat retrying forever against `502 upstream board error` with no diagnosis. It is
     * mapped here instead. Since DL-384 the message says what the bridge's own checks
     * established ({@see BoardCallRefusal::bridgeBoundsClause}) and relays the board's own
     * reason, redacted and bounded ({@see BoardCallRefusal::boardReason}), last.
     *
     * ⭐ WHICH statuses are permanent is {@see BoardCallRefusal}'s (card#8486); WHAT each one
     * means for a CORRECTION stays here, because that is a property of this write and not of
     * the door: only this tool has an ownership check for a 404 to have raced, and only its
     * PATCH takes `task.update`. ⛔ The GATES a 403 sends the operator to audit are NOT that
     * kind of property — they are kanban's, identical for every write on this door — so they
     * are {@see BoardCallRefusal::writeGatesClause}'s. Written out longhand here they were
     * copied onto `board_create_card` missing kanban's board write gate, with nothing red.
     */
    private function writeRefusal(RequestException $e, int $cardId, string $agentName): \Throwable
    {
        Log::warning('board_correct_card: the board refused the correction write', [
            'agent' => $agentName, 'card_id' => $cardId, 'status' => $e->response->status(),
        ]);

        $status = BoardCallRefusal::permanentOnWrite($e);
        if ($status === null) {
            return $e;
        }

        return new ToolRefusalException(match ($status) {
            404 => "board_correct_card: card {$cardId} no longer exists — it was removed between the ownership check and the write, so NOTHING was written. Re-read your cards with `board_my_cards`.",
            403 => "board_correct_card: the board refused the write to card {$cardId} (403) — the card is yours, but the bridge's writeback user may not write it. ".BoardCallRefusal::writeGatesClause('PATCH', 'task.update', ' — a PATCH carrying anything other than `workflow_stage_id` alone authorizes update, not move (kanban DL-204), and `task.update` is new for this door (`board_my_cards` and `board_create_card` never needed it)').' Nothing was written. This is an INSTALL fault, not something your arguments can fix; report it to your operator.',
            401 => "board_correct_card: the board did not accept the bridge's writeback token at all on the write to card {$cardId} (401) — it has been revoked, rotated or replaced with a value the board does not know. Nothing was written. This is an INSTALL fault; retrying will not change it.",
            422 => "board_correct_card: the board REJECTED the write to card {$cardId} (422), so nothing was written, and re-sending the same call unchanged will be refused the same way. ".BoardCallRefusal::bridgeBoundsClause('name').' Change what the reason at the end of this message names, and report it to your operator if it names nothing you sent. '.BoardCallRefusal::boardReason($e),
        });
    }
}
