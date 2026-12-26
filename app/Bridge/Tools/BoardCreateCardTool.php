<?php

namespace App\Bridge\Tools;

use App\Bridge\Exceptions\ToolRefusalException;
use App\Bridge\Support\BoardCardTextRefusal;
use App\Bridge\Support\BoardToolsConfig;
use App\Bridge\Support\CardTextCheck;
use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Writeback\BoardCustomFields;
use App\Bridge\Writeback\BoardReadRefused;
use App\Bridge\Writeback\CardCollapse;
use App\Bridge\Writeback\KanbanClient;
use App\Bridge\Writeback\KanbanFieldLimits;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

/**
 * board_create_card (DL-217) — create a card in the CALLING AGENT's OWN swimlane.
 * The write scope is forced from {@see BoardToolsConfig}: swimlane_id and
 * create_stage_id come from config, args cannot name a lane or stage. The card is
 * born UNTRIAGED deliberately (the fleet triage contract is "new cards surface to
 * the PM's triage pass" — an agent-captured card is exactly what triage is for),
 * so a caller-supplied `triaged` tag is REFUSED.
 *
 * Provenance + correlation are bridge-stamped, never caller-forgeable:
 *  - the audit stamp — the payload key {@see CREATED_BY_KEY} holding the agent name, or,
 *    on a board that does not register that key, the legacy tag `created-by:<agent>`;
 *  - when an idempotency_key is passed, the correlation key for the FULL DL-198 pattern
 *    (correlate-before-create + post-create re-read + CardCollapse) — the payload key
 *    {@see IDEMPOTENCY_KEY} holding `<agent>:<key>`, or the legacy tag `idem:<agent>:<key>`.
 *    Both prefixes stay reserved ({@see CallerTagPolicy}) because the legacy tags are still
 *    READ: a caller must not forge an audit stamp or poison an idempotency probe.
 *
 * ⭐ WHICH STAMP IS WRITTEN IS DECIDED PER BOARD, FROM THE BOARD'S OWN REGISTRATION (card#11987,
 * {@see stamps}): kanban 422s an unregistered payload key, so a key is written only where this
 * create's `custom_fields.json` read says the board registers it, and the legacy tag is written
 * otherwise — never a version compare. The idempotency READS look under BOTH stamps, so a key
 * minted before a board registered the field still correlates; that legacy read stays until
 * `bridge:legacy-stamps` reports no legacy stamp left.
 *
 * ⭐ THE TITLE AND DESCRIPTION ARE HELD TO THE PLAIN-LANGUAGE CARD RULES ({@see CardTextCheck}, the
 * toolkit's shared rule file): T1-T6 on the title, the filing bar and D1 on the description — which
 * is therefore REQUIRED, as on `kbcard create-card`. A refusal is kbcard's own text plus the lines
 * {@see BoardCardTextRefusal} adds for a bridge seat, before any request. A description the rule
 * file says earns a tag (`description.derived_tags`, e.g. `operator-directed`) gives the new card that
 * tag beside the caller's, once ({@see DerivedCardTags}), and the result's `derived_tags` says which
 * and why. An idempotent hit writes nothing, so it adds and reports none.
 *
 * The idempotency probe reads BOTH sides of kanban's archive axis (DL-297),
 * because that axis is a SWITCH and not a widening: a live tag search cannot see
 * an archived row, so re-using a key whose card was retired used to read as
 * un-carded and mint a SECOND card reporting `"created": true`. A live twin is
 * still the idempotent hit; an ARCHIVED-only twin is a deliberate retire and
 * REFUSES the create (422) naming the card to unarchive — a retire is not this
 * tool's to undo, and handing the archived card back as a hit would answer with a
 * card the caller's own `board_my_cards` window (live-only, correctly) does not
 * show. Class item card#7222.
 *
 * The placement the response carries is READ BACK from the card, never restated
 * from this agent's config (card#7225, DL-299) — `board_id`/`swimlane_id` are the
 * card's own, `placement_observed` says whether the bridge actually saw them, and
 * a false there means the response claims no placement at all. The config values
 * still ride along, on their OWN keys (`configured_board_id` /
 * `configured_swimlane_id`, both arms), because a caller whose read-back failed
 * has no other channel to the scope this agent was aiming at. {@see placement}
 * owns the reasoning.
 *
 * Caller tags matching a reserved prefix (`created-by:` / `idem:` / `id:` /
 * `type:`) or the bare `triaged` are refused (422-class): no forging an audit
 * stamp, no poisoning idempotency, no hijacking the coord adoption/type keys, no
 * defeating born-untriaged. ⭐ The GUARD itself moved to {@see CallerTagPolicy} when
 * card#8378 gave it a second caller (`board_correct_card` must refuse exactly what
 * this tool refuses, or the correction becomes the route around it); this docblock
 * stays the owner of WHY each entry is on the list, and the paragraph below of why
 * the match is casefolded and charset-constrained. The reserved match is CASEFOLDED (`strtolower(trim)`
 * vs the lowercase reserved set) as defense-in-depth across driver collations:
 * whether the backing tag search folds case is a per-driver fact (MariaDB's JSON
 * column collates utf8mb4_bin ⇒ case-SENSITIVE, measured; a kanban running on
 * SQLite folds ASCII in LIKE), so the guard refuses every case variant rather
 * than betting on the deployed collation — a case-exact guard would let
 * `IDEM:agentB:daily` through to a folding backend, where it collides with
 * another agent's lowercase idempotency probe and poisons it. To keep the
 * bridge-side `strtolower` fold deterministic for the surviving charset, each
 * caller tag is first charset-constrained to printable ASCII with the
 * tag-search metacharacters (`"`/`*`/`_`/`%`) excluded — non-ASCII bytes fold
 * differently under an ASCII casefold than under a Unicode-aware collation, and
 * the metacharacters mis-split or wildcard-over-match the kanban tokenizer. The
 * idempotency_key is charset-constrained to `[A-Za-z0-9.-]{1,64}` for the same
 * tokenizer reason, LENGTH-capped at what {@see idemTag}'s prefix leaves of kanban's tag
 * cap (card#9588 — the key is stored inside that tag, so `{1,64}` is not its real bound),
 * AND lowercased after it validates, so the bridge always
 * stores/searches one deterministic `idem:<agent>:<key>` tag (a
 * `Report`/`report` pair cannot mint two probe tags whose correlation would
 * then depend on the backend's collation).
 *
 * ⭐ A PERMANENT 4xx FROM THE BOARD IS A NAMED REFUSAL, NOT THE RETRYABLE 502 (card#8486).
 * DL-326 decided that for `board_correct_card` and the mapping now lives in
 * {@see BoardCallRefusal} for the whole door: a rotated writeback token (401) or a
 * writeback user without `task.create` (403) used to reach a seat as `502 upstream board
 * error`, which is an instruction to RETRY a call that fails identically every time. Both
 * idempotency reads and the create itself are mapped; the post-create re-read deliberately
 * is not (see the comment on that branch). `title` is bounded before the request for the
 * same reason the correction tool bounds `name` — the 422 the board would answer is the
 * message the seat could not read.
 */
final class BoardCreateCardTool implements Tool
{
    /** `assignee_unset_reason`: the board answered the assignee PATCH with an error: a refusal, or a fault that may clear (a 429, a 5xx). */
    private const ASSIGN_FAILED = 'assign_failed';

    /** `assignee_unset_reason`: the assignee PATCH got NO answer, so it may have landed or not. */
    private const ASSIGN_UNCONFIRMED = 'assign_unconfirmed';

    /** `assignee_unset_reason`, idempotent hit only: the hit's holder could not be read, so it was not written. */
    private const ASSIGNEE_UNREADABLE = 'assignee_unreadable';

    /**
     * ⚠ ONE CONSTANT BECAUSE THE TWO THROW SITES MUST STAY BYTE-IDENTICAL, and nothing
     * about two adjacent string literals says so. `title` is refused both for not being a
     * string (which is what a blank value has already become at the HTTP door, where
     * `ConvertEmptyStringsToNull` ran) and for being empty once trimmed (which is what the
     * same value still looks like at the ssh door). Those are ONE refusal reached by two
     * routes, and the cross-door test compares the two doors' envelopes byte for byte — so
     * a reworded copy would red there, several files away from the edit that caused it.
     */
    private const TITLE_REFUSAL = 'board_create_card: `title` is required and must be a non-empty string';

    /** The payload key the audit stamp is written to, where the board registers it. */
    public const CREATED_BY_KEY = 'created_by';

    /** The payload key an `idempotency_key` is written to (as `<agent>:<key>`), where the board registers it. */
    public const IDEMPOTENCY_KEY = 'idempotency_key';

    /** What a plain-language refusal says happened — the tail kbcard's own refusal ends with. */
    private const NOTHING_SENT = 'no card was created and nothing was sent to the board.';

    public function call(array $args, BoardToolsConfig $cfg, KanbanClient $client, string $agentName): array
    {
        $title = $this->requireTitle($args);
        $description = $this->requireDescription($args);
        $callerTags = CallerTagPolicy::sanitize($args, $this->name());
        $idemKey = $this->validateIdempotencyKey($args, $agentName);
        $scope = SeatCardScope::forCallingSeat($this->name());

        $boardId = (int) $cfg->boardId;
        $stamps = $this->stamps($client, $boardId, $agentName, $idemKey);
        $derived = CardTextCheck::derivedTags($description, $this->name());
        $tags = array_merge($callerTags, DerivedCardTags::missingFrom($derived, $callerTags), $stamps['tags']);
        $idemTag = null;
        if ($idemKey !== null) {
            $idemTag = self::idemTag($agentName, $idemKey);
            $idemValue = self::idemValue($agentName, $idemKey);
            $payloadLeg = $stamps['search_idempotency_key'];

            // Correlate-before-create (DL-198 leg 1): a prior call with the same
            // key already minted the card → return it, no second create. Under BOTH
            // stamps, so a card minted before the board registered the key is found.
            try {
                $existing = $client->cardsByTag($boardId, $idemTag);
                if ($payloadLeg) {
                    $existing = array_values(array_unique(array_merge($existing, array_keys(self::rowsById($client->cardRowsByCustomField($boardId, self::IDEMPOTENCY_KEY, $idemValue))))));
                }
            } catch (RequestException $e) {
                throw $this->lookupRefusal($e, $boardId, $agentName, 'idempotency correlation');
            }
            if ($existing !== []) {
                sort($existing);
                $hitId = $existing[0];
                Log::info('board_create_card: idempotency hit — returning the existing card, no create', ['agent' => $agentName, 'idem_tag' => $idemTag, 'card_id' => $hitId]);

                $hit = $this->readBack($client, $hitId, $agentName, 'idempotency hit');

                return ['created' => false, 'idempotent_hit' => true, 'card_id' => $hitId]
                    + $this->placement($hit, $cfg, $hitId, $agentName, 'idempotency hit')
                    + $this->assignOnHit($client, $scope, $hitId, $hit, $agentName);
            }

            // The ARCHIVE side of the same key (DL-297): the read above is
            // live-only, because kanban's search applies `whereNull('archived_at')`
            // unless `?archived` is passed — so without this second read a key whose
            // card was RETIRED reads as un-carded and mints a replacement over the
            // retire. Placed here, on the last branch before the create, so it costs
            // one search per card actually minted and nothing at all on the hit path.
            try {
                $archived = $client->cardRowsByTag($boardId, $idemTag, true);
                if ($payloadLeg) {
                    $archived = self::unionRows($archived, $client->cardRowsByCustomField($boardId, self::IDEMPOTENCY_KEY, $idemValue, true));
                }
                $retired = self::archivedIds($archived);
            } catch (RequestException $e) {
                throw $this->lookupRefusal($e, $boardId, $agentName, 'archive-side idempotency probe');
            }
            if ($retired !== []) {
                Log::warning('board_create_card: the only card for this idempotency key is ARCHIVED — refusing, no replacement created', ['agent' => $agentName, 'idem_tag' => $idemTag, 'archived_card_ids' => $retired]);

                throw new ToolRefusalException(
                    'board_create_card: this `idempotency_key` correlates only to ARCHIVED card(s) — '
                    .implode(', ', $retired).' — and an archived card is a deliberate retire, which un-retiring is not this '
                    .'tool\'s to do, so NO replacement was created. Unarchive that card if the work is live again, or pass a '
                    .'NEW `idempotency_key` if this is genuinely new work.'
                );
            }
        }

        try {
            $newId = $client->createCard(
                $boardId,
                (int) $cfg->createStageId,
                $title,
                $stamps['payload'],       // the bridge's own stamps, where the board registers them — nothing else
                $tags,
                (int) $cfg->swimlaneId,   // FORCED from config — a caller can never name a lane
                $description,
            );
        } catch (RequestException $e) {
            throw $this->createRefusal($e, $boardId, $agentName);
        }
        Log::info('board_create_card: created', ['agent' => $agentName, 'card_id' => $newId, 'board_id' => $boardId, 'stage' => (int) $cfg->createStageId, 'swimlane_id' => (int) $cfg->swimlaneId, 'idem_tag' => $idemTag]);

        // Post-create re-read + collapse (DL-198 leg 2): two concurrent same-key
        // calls can both correlate-empty and both create; the deterministic
        // lowest-id survivor is what closes that race.
        //
        // ⛔ DELIBERATELY NOT ROUTED THROUGH {@see BoardCallRefusal} (card#8486): this leg
        // runs only when an idempotency_key was passed, i.e. exactly when a RETRY is
        // idempotent by construction — and the card has ALREADY been created here, so a
        // "permanent, do not retry" answer would be the wrong instruction. The retryable 502
        // sends the seat back through the correlate-before-create read above, which returns
        // the card on a fault that cleared and names the install fault on one that did not.
        if ($idemTag !== null) {
            // ROWS, not ids (card#8523): the collapse reads the DL-178 pin off the card it is
            // about to archive, and the ids-only `cardsByTag` this used to call let it archive
            // a card nobody had read — the predicate answering "not pinned" for every row by
            // construction. `cardRowsByTag` is the row-returning twin of the same one search,
            // so this costs no extra request; the archived-axis probe above already uses it.
            // ⛔ The DL-026 degraded-read warning `cardsByTag` carried is NOT lost in that swap:
            // it was, in the first cut of this change, and card#8523's review caught it — the
            // warning now lives in `cardRowsByTag` too, so this read still says so when kanban
            // answers 200 with no card collection instead of silently reading "no duplicates".
            $live = self::rowsById(self::unionRows(
                $client->cardRowsByTag($boardId, $idemTag),
                $stamps['search_idempotency_key'] ? $client->cardRowsByCustomField($boardId, self::IDEMPOTENCY_KEY, self::idemValue($agentName, (string) $idemKey)) : [],
            ));
            if (count($live) > 1) {
                CardCollapse::toSurvivor($client, $live, 'board_create_card', '', ['agent' => $agentName, 'idem_tag' => $idemTag]);
                // The collapse keeps the deterministic lowest id (so racing workers
                // converge); report that survivor, not the id kanban happened to
                // return to THIS worker.
                $newId = min(array_keys($live));
            }
        }

        return ['created' => true, 'idempotent_hit' => false, 'card_id' => $newId]
            + $this->placement($this->readBack($client, $newId, $agentName, 'created'), $cfg, $newId, $agentName, 'created')
            + $this->assignAtBirth($client, $scope, $newId, $agentName)
            + ($derived === [] ? [] : ['derived_tags' => $derived]);
    }

    /**
     * The assignee half of an IDEMPOTENT HIT (card#11267): a retried create whose first attempt
     * landed but never got its assignee PATCH (it timed out, or the call died between the two
     * writes) returns a card nobody holds. So a hit reports `assigned_user_id` and
     * `assignee_unset_reason` exactly as a create does, and an UNASSIGNED hit is sent the same
     * assignee PATCH a create sends ({@see assignAtBirth}).
     *
     * ⛔ ONLY A HIT READ AS UNASSIGNED IS WRITTEN. A hit somebody holds is reported as held — by
     * this seat or by whoever took it over since — and never re-assigned: replacing a holder is
     * `board_take_card`'s, with its warning and its comment. A hit whose holder this call could
     * not read (the read-back failed, or carried no integer-or-null `assigned_user_id`) is not
     * written either, because it may be held; it reports `assignee_unreadable`.
     *
     * @param  array<string, mixed>|null  $card  the hit's read-back ({@see readBack}), null when it failed
     * @return array{assigned_user_id: ?int, assignee_unset_reason: ?string}
     */
    private function assignOnHit(KanbanClient $client, SeatCardScope $scope, int $cardId, ?array $card, string $agentName): array
    {
        $holder = $card['assigned_user_id'] ?? null;
        $readable = $card !== null && array_key_exists('assigned_user_id', $card)
            && ($holder === null || is_int($holder));
        if ($readable && $holder !== null) {
            return ['assigned_user_id' => $holder, 'assignee_unset_reason' => null];
        }
        if (! $readable) {
            Log::warning('board_create_card: the idempotency hit\'s holder could not be read, so it is not assigned — it may already be held', [
                'agent' => $agentName, 'card_id' => $cardId, 'read_back' => $card !== null,
            ]);

            return ['assigned_user_id' => null, 'assignee_unset_reason' => self::ASSIGNEE_UNREADABLE];
        }

        return $this->assignAtBirth($client, $scope, $cardId, $agentName);
    }

    /**
     * The card this call created is assigned to the seat that created it (card#11267, DL-459), so it
     * is born with an owner — the id is the roster's for the sealed seat ({@see SeatCardScope}), never
     * a value from the arguments, exactly as `board_take_card` writes it.
     *
     * ⚠ A SEPARATE WRITE AFTER THE CREATE, AND IT NEVER UNDOES IT. Sent inside the create, a seat whose
     * kanban user is not a board member would have the whole create refused (kanban refuses an
     * assignee who is not a member) — a card this tool used to create, no longer created. So the
     * card is created exactly as before and the assignee is written after it; a refused write
     * leaves the card unassigned, as every card was before this ({@see ASSIGN_FAILED}), an
     * unanswered one leaves it UNKNOWN ({@see ASSIGN_UNCONFIRMED} — it may have landed), and the
     * response says which. After the idempotency collapse, so it is the SURVIVING card that is
     * assigned. An idempotent hit reaches this too, when the hit is unassigned ({@see assignOnHit}).
     *
     * @return array{assigned_user_id: ?int, assignee_unset_reason: ?string}
     */
    private function assignAtBirth(KanbanClient $client, SeatCardScope $scope, int $cardId, string $agentName): array
    {
        if ($scope->kanbanUserId === null) {
            return ['assigned_user_id' => null, 'assignee_unset_reason' => $scope->assigneeArm === SeatCardScope::ARM_NO_KANBAN_USER ? SeatCardScope::ARM_NO_KANBAN_USER : $scope->unavailableReason];
        }

        try {
            $client->patchCard($cardId, ['assigned_user_id' => $scope->kanbanUserId]);
        } catch (RequestException $e) {
            $outcome = BoardCallRefusal::permanentOnWrite($e) === null
                ? 'the board answered its assignment to the creating seat with an error — it may be left unassigned'
                : 'the board refused assigning it to the creating seat — it is left unassigned';
            Log::warning("board_create_card: the card exists, but {$outcome}", [
                'agent' => $agentName, 'card_id' => $cardId, 'assigned_user_id' => $scope->kanbanUserId, 'status' => $e->response->status(), 'error' => RedactedErrorText::of($e),
            ]);

            return ['assigned_user_id' => null, 'assignee_unset_reason' => self::ASSIGN_FAILED];
        } catch (ConnectionException $e) {
            // No answer: the PATCH may have landed before the connection was lost, so "left
            // unassigned" would be a claim this call cannot make. A retry with the same
            // idempotency_key re-reads the card and reports (or completes) the assignment.
            Log::warning('board_create_card: the card exists, but assigning it to the creating seat got no answer — the assignment may have landed or not', [
                'agent' => $agentName, 'card_id' => $cardId, 'assigned_user_id' => $scope->kanbanUserId, 'error' => RedactedErrorText::of($e),
            ]);

            return ['assigned_user_id' => null, 'assignee_unset_reason' => self::ASSIGN_UNCONFIRMED];
        }

        return ['assigned_user_id' => $scope->kanbanUserId, 'assignee_unset_reason' => null];
    }

    public function name(): string
    {
        return 'board_create_card';
    }

    public function acceptedArguments(): array
    {
        return ['title', 'description', 'tags', 'idempotency_key'];
    }

    public function refusedArgumentReason(string $key): ?string
    {
        return null;
    }

    /**
     * The ONE read-back of the card this call answers with — its placement and, on an idempotent
     * hit, its holder are both read off it, so the two cannot describe different reads. FAIL-SOFT
     * for the reasons {@see placement} gives: null when the read failed, logged here.
     *
     * @return array<string, mixed>|null
     */
    private function readBack(KanbanClient $client, int $cardId, string $agentName, string $arm): ?array
    {
        try {
            return $client->getCard($cardId);
        } catch (\Throwable $e) {
            Log::warning('board_create_card: the card could not be read back, so the response reports NO placement rather than the configured board/lane', [
                'agent' => $agentName, 'arm' => $arm, 'card_id' => $cardId, 'error' => RedactedErrorText::of($e),
            ]);

            return null;
        }
    }

    /**
     * WHERE THE CARD ACTUALLY IS — the placement half of this tool's answer, read
     * back from the card itself (card#7225, DL-299). Both arms used to restate
     * `$cfg->boardId` / `$cfg->swimlaneId`, which is where this agent is
     * CONFIGURED to write, never a reading of the card being handed back; the two
     * are equal until something has gone wrong, so the response was silently
     * correct exactly until the moment a caller needed it. The idempotency-hit arm
     * was the sharp one: that card id came from a tag SEARCH, so the tool asserted
     * the configured board for a card it had not created and had not re-checked.
     *
     * `placement_observed` is the discrimination this needs to be honest, and is
     * NOT redundant: a card legitimately in NO lane reports `swimlane_id: null`,
     * so a null alone cannot say whether the bridge read "no lane" or read
     * nothing. False ⇒ both ids are null and the response claims NO placement —
     * never a config value dressed as an observation.
     *
     * `configured_board_id` / `configured_swimlane_id` ride along on BOTH arms,
     * and they are NOT the fallback this change rejected: a fallback puts the
     * config value on the OBSERVATION key, where a caller cannot tell the two
     * apart. Named separately they answer a question the observation cannot —
     * *"what scope was this agent aiming at?"* — which is exactly what the caller
     * has no other channel to when `placement_observed` is false and both ids are
     * null. `MappedBoardGuard::boardContext` ruled the same shape for the
     * writeback record (card#7212: both keys on both arms, because a record
     * carrying one can answer "did we stop it?" and never "did this happen?").
     *
     * ⛔ ONE flag for the PAIR here, one PER AXIS on the matching `board_my_cards`
     * correction (card#7295 / DL-302 — a SEPARATE change, not depended on here).
     * A deliberate divergence, not drift, recorded because an unrecorded one is
     * indistinguishable from drift to the next reader: that tool reads two
     * INDEPENDENT row sets (own+shared, coord), so either can be readable while
     * the other is not and each needs its own flag. Here both axes come off ONE
     * read-back of ONE card — they are observed or unobserved together, and a
     * per-axis flag would advertise an independence this tool cannot produce. The
     * shared rule is one flag per unit that can independently fail to be read.
     *
     * FAIL-SOFT, deliberately — and the reason is NOT the same on both arms this
     * primitive serves. On the CREATE arm the read-back runs after the create has
     * already landed, so throwing would answer a failure for a card that exists
     * and whose id the caller would then never see (and, with no
     * idempotency_key, its retry double-creates). That argument does NOT hold on
     * the IDEMPOTENCY-HIT arm: no create happened there and a retry is idempotent
     * by construction. What holds there instead is the contract of a SHARED
     * primitive — a caller cannot tell which arm answered it, so the response
     * shape must not vary by arm; a hit that threw where a create degrades would
     * make the tool's failure mode a function of board state the caller cannot
     * see. Either way, losing the placement is strictly cheaper than losing the
     * id.
     *
     * A read-back that answers nothing usable about EITHER axis is reported as
     * unobserved on BOTH, never as a null lane. Kanban returns `board_id` on
     * every task row and `swimlane_id` top-level beside it, so a missing or
     * non-numeric `board_id`, an ABSENT `swimlane_id` key, or a present
     * non-numeric one, all mean the body answered nothing about placement. The
     * one real null is a PRESENT `swimlane_id: null` — that card is genuinely in
     * no lane, and `array_key_exists` is what tells the two apart (`?? null`
     * cannot, and would report "no lane" for a card sitting in one).
     * `placement_observed` answers for the PLACEMENT, not per axis, which is why
     * one unreadable axis unobserves the pair.
     *
     * A divergence from config is WARNED, not refused: what a card's placement
     * makes the tool do is a separate question from what it reports, and this
     * change is scoped to the report.
     *
     * @param  array<string, mixed>|null  $card  the read-back ({@see readBack}), null when it failed
     * @return array{board_id: ?int, swimlane_id: ?int, placement_observed: bool, configured_board_id: int, configured_swimlane_id: int}
     */
    private function placement(?array $card, BoardToolsConfig $cfg, int $cardId, string $agentName, string $arm): array
    {
        $configured = ['configured_board_id' => (int) $cfg->boardId, 'configured_swimlane_id' => (int) $cfg->swimlaneId];
        $unobserved = ['board_id' => null, 'swimlane_id' => null, 'placement_observed' => false] + $configured;

        if ($card === null) {
            return $unobserved;
        }

        $board = is_numeric($card['board_id'] ?? null) ? (int) $card['board_id'] : null;
        // A PRESENT `swimlane_id: null` is a reading (no lane); an ABSENT key is
        // the body answering nothing about the lane. See the docblock — the whole
        // placement is unobserved when either axis is.
        $lane = $card['swimlane_id'] ?? null;
        $laneObserved = array_key_exists('swimlane_id', $card)
            && ($lane === null || is_numeric($lane));

        $unusable = [];
        if ($board === null) {
            $unusable[] = 'board_id';
        }
        if (! $laneObserved) {
            $unusable[] = 'swimlane_id';
        }
        if ($unusable !== []) {
            Log::warning('board_create_card: the card read-back carried no usable board_id/swimlane_id, so the response reports NO placement', [
                'agent' => $agentName, 'arm' => $arm, 'card_id' => $cardId, 'unusable' => implode(', ', $unusable),
            ]);

            return $unobserved;
        }

        $swimlane = $lane === null ? null : (int) $lane;
        if ($board !== (int) $cfg->boardId || $swimlane !== (int) $cfg->swimlaneId) {
            Log::warning('board_create_card: the card this call answers with is NOT where this agent is configured to write — the response reports where it actually is', [
                'agent' => $agentName, 'arm' => $arm, 'card_id' => $cardId,
                'observed_board_id' => $board, 'configured_board_id' => (int) $cfg->boardId,
                'observed_swimlane_id' => $swimlane, 'configured_swimlane_id' => (int) $cfg->swimlaneId,
            ]);
        }

        return ['board_id' => $board, 'swimlane_id' => $swimlane, 'placement_observed' => true] + $configured;
    }

    /**
     * The card's title, bounded at {@see KanbanFieldLimits::NAME_MAX} — kanban's own cap on
     * the field this becomes. Until card#8486 it was unbounded, so an over-long title
     * reached the board, came back 422, and the dispatcher reported it as `502 upstream
     * board error`: a retryable answer to a request that can never succeed, i.e. the seat
     * retries forever with no diagnosis. Refused here instead, by name, before anything is
     * read or written.
     *
     * @param  array<string, mixed>  $args
     */
    private function requireTitle(array $args): string
    {
        $title = $args['title'] ?? null;
        if (! is_string($title)) {
            throw new ToolRefusalException(self::TITLE_REFUSAL);
        }
        // EMPTY is the middleware's definition, not PHP's ({@see BoardToolArgs}), and it
        // is answered BEFORE the cap so that a blank-and-over-long title refuses with the
        // same sentence on both doors.
        $trimmed = BoardToolArgs::trimmed($title);
        if ($trimmed === '') {
            throw new ToolRefusalException(self::TITLE_REFUSAL);
        }
        // ⚠ THE CAP IS TAKEN ON THE VALUE AS SENT, and the TRIMMED value is what is
        // written. That is conservative rather than sloppy — raw within the cap implies
        // the trimmed value is — and refusing a title the HTTP door's middleware would
        // have shortened is this door's PRE-EXISTING strictness, not something this change
        // introduced. Moving the cap onto the trimmed value would make this door accept
        // input it refuses today, which is its own operator gate.
        $tooLong = BoardCallRefusal::overLongName($this->name(), 'title', $title, 'No card was created');
        if ($tooLong !== null) {
            throw $tooLong;
        }
        $refusal = BoardCardTextRefusal::title($trimmed, $this->name(), self::NOTHING_SENT);
        if ($refusal !== null) {
            throw new ToolRefusalException($refusal, reason: 'card_text_title');
        }

        return $trimmed;
    }

    /**
     * A 4xx the BOARD answered on one of the two idempotency READS, mapped to a named
     * refusal (card#8486).
     * Which statuses refuse and which are re-thrown is {@see BoardCallRefusal}'s; what a call
     * that gets no answer returns is `docs/board-tools.md` § A PERMANENT board 4xx.
     *
     * ⭐ THE READS ARE WHERE A ROTATED TOKEN SURFACES ON THIS TOOL, and until this they
     * surfaced as a 502 the seat retried: kanban's v3 API is `auth:sanctum`, so a 401 is
     * answered identically on every subsequent attempt. Both reads run BEFORE the create,
     * so nothing was written when either refuses — and that is what the message says.
     * ⛔ Failing closed here rather than creating anyway is DL-297's rule, unchanged: a
     * create the bridge could not correlate is the duplicate (or the re-mint over a retire)
     * the probes exist to prevent.
     *
     * ⚠ BOTH READS ARE CARD SEARCHES, and the route class is named rather than defaulted:
     * what a 403/404 means is a property of the route ({@see BoardReadRoute}), and this tool
     * touches no board-scoped read at all.
     */
    private function lookupRefusal(RequestException $e, int $boardId, string $agentName, string $leg, BoardReadRoute $route = BoardReadRoute::Search): \Throwable
    {
        $status = BoardCallRefusal::permanentOnRead($e);
        if ($status === null) {
            return $e;
        }

        Log::warning('board_create_card: the board refused an idempotency read', [
            'agent' => $agentName, 'board_id' => $boardId, 'leg' => $leg, 'status' => $status,
        ]);

        return BoardCallRefusal::readRefusal(
            $this->name(),
            $route,
            $status,
            "your board {$boardId} to run the `idempotency_key` {$leg}",
            'so NO card was created — the bridge does not create a card it could not correlate first',
        );
    }

    /**
     * A 4xx the BOARD answered on the CREATE itself. Every arm is deterministic, so every
     * one is a refusal rather than the retryable 502: a 401 means the token is no longer
     * accepted, a 403 that the writeback user may not create here, a 404 that the create
     * ROUTE is not there, and a 422 that the board refused a VALUE the create carried — which no
     * number of retries will change either.
     *
     * ⛔ THE 422 ARM IS WHAT MAKES THE BRIDGE-SIDE BOUNDS SAFE TO GO STALE — the title cap
     * above and {@see CallerTagPolicy}'s tag cap mirror rules that live in kanban's repo. A
     * create that reached the board passed both, so the arm says so and relays the board's own
     * reason ({@see BoardCallRefusal::boardReason}, DL-384) rather than sending the seat to
     * shorten a field that was never the cause (rt#484). The reason goes LAST, so the board's
     * text cannot run into a sentence the bridge vouches for.
     *
     * ⭐ THE 403 ARM DOES NOT ENUMERATE ITS OWN GATES — {@see BoardCallRefusal::writeGatesClause}
     * does, for every write on this door. This arm enumerated them longhand when it was first
     * written and inherited `board_correct_card`'s omission of kanban's board write gate; a
     * gate the clause does not name is a gate the operator does not audit.
     */
    private function createRefusal(RequestException $e, int $boardId, string $agentName): \Throwable
    {
        $status = BoardCallRefusal::permanentOnWrite($e);
        if ($status === null) {
            return $e;
        }

        Log::warning('board_create_card: the board refused the create', [
            'agent' => $agentName, 'board_id' => $boardId, 'status' => $status,
        ]);

        return new ToolRefusalException(match ($status) {
            404 => "board_create_card: the board answered 404 for the create itself, which is an API-surface fault rather than anything about board {$boardId} — NO card was created. This is an INSTALL fault, not something your arguments can fix; report it to your operator.",
            403 => "board_create_card: the board refused the create (403) — the bridge's writeback user may not create cards on board {$boardId}. ".BoardCallRefusal::writeGatesClause('POST', 'task.create').' NO card was created. This is an INSTALL fault, not something your arguments can fix; report it to your operator.',
            401 => 'board_create_card: the board did not accept the bridge\'s writeback token at all on the create (401) — it has been revoked, rotated or replaced with a value the board does not know. NO card was created. This is an INSTALL fault; retrying will not change it.',
            422 => 'board_create_card: the board REJECTED the create (422), so NO card was created, and re-sending the same call unchanged will be refused the same way. '.BoardCallRefusal::bridgeBoundsClause('title').' Kanban calls your `title` `name`. Change what the reason at the end of this message names, and report it to your operator if it names nothing you sent. '.BoardCallRefusal::boardReason($e),
        });
    }

    /**
     * The card's description, held to the filing bar and D1 ({@see CardTextCheck}) — so it is
     * REQUIRED: an absent or blank one states no `IMPACT:` line and is refused with kbcard's own
     * sentence for that, exactly as `kbcard create-card` refuses it.
     *
     * A description that is blank once the middleware's trim has run is the same thing as an ABSENT
     * one — which is exactly what the HTTP door hands over, because `ConvertEmptyStringsToNull` nulls
     * it there — so both doors give the one refusal. The TRIMMED value is what is checked, because
     * it is what is written.
     *
     * @param  array<string, mixed>  $args
     */
    private function requireDescription(array $args): string
    {
        $description = $args['description'] ?? null;
        if ($description !== null && ! is_string($description)) {
            throw new ToolRefusalException('board_create_card: `description` must be a string');
        }
        $description = BoardToolArgs::trimmed($description ?? '');
        $refusal = BoardCardTextRefusal::description($description, $this->name(), ucfirst(self::NOTHING_SENT));
        if ($refusal !== null) {
            throw new ToolRefusalException($refusal, reason: 'card_text_description');
        }

        return $description;
    }

    /**
     * The card ids out of an `archived=1` tag search — every row, because on THIS
     * surface every archived twin is a retire (DL-297).
     *
     * ⚠ This is deliberately NOT the coord create leg's `retiredTwins()`
     * (`KanbanCoordCardHandler`), which exempts a whole thread when any row carries the
     * consumer's `coord:reroute-archived` marker. That carve-out exists because the
     * consumer's reconcile is a SECOND MOVER that re-creates the exempted thread on
     * its next pass, so refusing there would be a refusal the other mover undoes
     * (DL-296 Decision 3b). No second mover creates a tool card: an `idem:` card is
     * minted only by this tool, by this agent's own call, and nothing reconciles it —
     * so the refusal is durable and its remedy ("unarchive that card") is accurate.
     * The two partitions are the same rule (a retire suppresses) applied to
     * populations with different movers, not a divergence to reconcile; the shared
     * READ (`cardRowsByTag(..., archivedOnly: true)`) is already single-sourced on
     * the client. Hoisting the surrounding read-then-decide sequence into one
     * primitive both call is the open consolidation on card#7222.
     *
     * A row kanban answered without a usable `id` still counts as a retire —
     * dropping it would silently un-suppress the create — and reports as `0`.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<int>
     */
    private static function archivedIds(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            $ids[] = is_numeric($id) ? (int) $id : 0;
        }

        return $ids;
    }

    /**
     * Search rows keyed by their own card id — the shape {@see CardCollapse::toSurvivor()}
     * takes, and the reason this tool reads rows rather than ids at all (card#8523: the
     * collapse consults the pin on the row it is handed).
     *
     * A row kanban answered without a usable `id` is DROPPED rather than keyed to `0`,
     * which is the opposite call from {@see archivedIds} and for the opposite reason: there
     * an unusable row must still SUPPRESS a create, so it counts; here it would name a card
     * to ARCHIVE, and `0` is not a card. Dropping it can only shrink the collapse set, and
     * the survivor of a set kanban described badly is the next event's problem, not this
     * request's.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private static function rowsById(array $rows): array
    {
        $byId = [];
        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            if (is_numeric($id)) {
                $byId[(int) $id] = $row;
            }
        }

        return $byId;
    }

    /**
     * `$first`, plus every row of `$second` whose id `$first` does not already carry — the two
     * idempotency reads (legacy tag, payload key) as one population. A row with no usable id is
     * kept, as {@see archivedIds} needs it to be.
     *
     * @param  list<array<string, mixed>>  $first
     * @param  list<array<string, mixed>>  $second
     * @return list<array<string, mixed>>
     */
    private static function unionRows(array $first, array $second): array
    {
        $seen = array_keys(self::rowsById($first));
        foreach ($second as $row) {
            $id = $row['id'] ?? null;
            if (! is_numeric($id) || ! in_array((int) $id, $seen, true)) {
                $first[] = $row;
            }
        }

        return $first;
    }

    /**
     * Which of the bridge's own stamps this create writes as PAYLOAD KEYS and which as the legacy
     * TAGS, decided from the board's own custom-field registration (card#11987): a key is written
     * only where the board registers it and accepts the value ({@see BoardCustomFields::accepts}),
     * because kanban 422s an unregistered payload key. Gated on the registration and never on a
     * version, so each board switches when its own fields land.
     *
     * The idempotency key is also SEARCHED (`search_idempotency_key`), so it moves to the payload only
     * where kanban may filter on the field; a registered-but-unfilterable field would 422 the search.
     *
     * ⛔ AN UNREADABLE REGISTRATION SPLITS ON WHETHER THE CREATE CORRELATES. Without an
     * idempotency_key the stamp is all that rides on it, so the create goes ahead with the legacy tag
     * every board accepts, and says so in the log. WITH one, the read is what says whether an earlier
     * attempt's card sits under the payload key — so the create fails CLOSED exactly as an unreadable
     * idempotency search does ({@see lookupRefusal}, DL-297): a create the bridge could not correlate
     * is the duplicate the probes exist to prevent.
     *
     * @return array{payload: array<string, string>, tags: list<string>, search_idempotency_key: bool}
     */
    private function stamps(KanbanClient $client, int $boardId, string $agentName, ?string $idemKey): array
    {
        $error = null;
        try {
            $fields = $client->boardCustomFields($boardId);
        } catch (RequestException $e) {
            if ($idemKey !== null) {
                // A BOARD-scoped read, not a search: membership IS a live 403 cause here (kanban authorizes the board).
                throw $this->lookupRefusal($e, $boardId, $agentName, 'payload-key registration read', BoardReadRoute::BoardScoped);
            }
            $fields = null;
            $error = RedactedErrorText::note($e);
        } catch (ConnectionException $e) {
            if ($idemKey !== null) {
                throw $e;
            }
            $fields = null;
            $error = RedactedErrorText::note($e);
        }
        if ($fields === null && $idemKey !== null) {
            Log::warning('board_create_card: the custom-field read carried no collection, so this keyed create cannot tell where an earlier attempt\'s card is stamped — refusing, no card created', ['agent' => $agentName, 'board_id' => $boardId]);

            throw new BoardReadRefused("board_create_card: board {$boardId}'s custom-field read carried no collection");
        }

        $payload = [];
        $tags = [];
        $legacy = [];
        if ($fields !== null && $fields->accepts(self::CREATED_BY_KEY, $agentName)) {
            $payload[self::CREATED_BY_KEY] = $agentName;
        } else {
            $tags[] = "created-by:{$agentName}";
            $legacy[] = self::CREATED_BY_KEY;
        }
        $search = false;
        if ($idemKey !== null) {
            $value = self::idemValue($agentName, $idemKey);
            $search = $fields->has(self::IDEMPOTENCY_KEY) && $fields->filterable(self::IDEMPOTENCY_KEY);
            if (self::writesIdempotencyKeyToPayload($fields, $value)) {
                $payload[self::IDEMPOTENCY_KEY] = $value;
            } else {
                $tags[] = self::idemTag($agentName, $idemKey);
                $legacy[] = self::IDEMPOTENCY_KEY;
            }
        }

        if ($fields === null) {
            Log::warning('board_create_card: could NOT read which payload keys the board registers — stamping the legacy tag instead', [
                'agent' => $agentName, 'board_id' => $boardId, 'keys' => $legacy, 'error' => $error ?? 'the custom-field read carried no collection',
            ]);
        } elseif ($legacy !== []) {
            Log::info('board_create_card: the board does not register these payload keys (or will not take the value) — stamping the legacy tags instead', [
                'agent' => $agentName, 'board_id' => $boardId, 'keys' => $legacy,
            ]);
        }

        return ['payload' => $payload, 'tags' => $tags, 'search_idempotency_key' => $search];
    }

    /**
     * Whether a create on a board with these fields stamps `$value` as the `idempotency_key` payload
     * key rather than the legacy tag: the field is registered, kanban may filter on it (the key is
     * searched) and it takes the value. ONE rule, asked by the create and by `bridge:legacy-stamps`.
     */
    public static function writesIdempotencyKeyToPayload(BoardCustomFields $fields, string $value): bool
    {
        return $fields->has(self::IDEMPOTENCY_KEY) && $fields->filterable(self::IDEMPOTENCY_KEY) && $fields->accepts(self::IDEMPOTENCY_KEY, $value);
    }

    /** The `idempotency_key` payload value: the key in this agent's namespace, as the legacy tag held it. */
    public static function idemValue(string $agentName, string $key): string
    {
        return "{$agentName}:{$key}";
    }

    /**
     * The tag an `idempotency_key` is stored and searched under — its ONE spelling, and so
     * also where the key's effective cap comes from ({@see validateIdempotencyKey}): kanban
     * caps the whole tag, so a key may use only what this prefix leaves of it.
     */
    public static function idemTag(string $agentName, string $key): string
    {
        return "idem:{$agentName}:{$key}";
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function validateIdempotencyKey(array $args, string $agentName): ?string
    {
        if (! array_key_exists('idempotency_key', $args) || $args['idempotency_key'] === null) {
            return null;
        }
        $key = $args['idempotency_key'];
        if (! is_string($key) || preg_match('/^[A-Za-z0-9.-]{1,64}$/D', $key) !== 1) {
            throw new ToolRefusalException('board_create_card: `idempotency_key` must match [A-Za-z0-9.-]{1,64} — other characters (notably " * _ %) are kanban tag-search metacharacters that could correlate the wrong card');
        }

        // ⛔ `{1,64}` is the key's charset bound, not its length cap (card#9588): the key is
        // stored INSIDE a tag kanban caps at TAG_MAX, so a longer one is refused by the board
        // on every attempt — a 422 no retry clears. Refused here instead, before any read.
        $cap = KanbanFieldLimits::TAG_MAX - mb_strlen(self::idemTag($agentName, ''));
        if ($cap < 1) {
            throw new ToolRefusalException("board_create_card: this agent name `{$agentName}` is ".mb_strlen($agentName).' characters, so the tag an `idempotency_key` is stored in (`'.self::idemTag($agentName, '<key>').'`) reaches kanban\'s '.KanbanFieldLimits::TAG_MAX.'-character tag cap (`tags.* => string|max:64`) before any key is added, and no key can be accepted for this agent. NO card was created and nothing was sent to the board. This is an INSTALL fault — the agent\'s configured name — not something your arguments can fix; report it to your operator.');
        }
        if (mb_strlen($key) > $cap) {
            throw new ToolRefusalException('board_create_card: `idempotency_key` is '.mb_strlen($key)." characters — at most {$cap} for agent `{$agentName}`, because the bridge stores it in the tag `".self::idemTag($agentName, '<key>').'` and kanban accepts at most '.KanbanFieldLimits::TAG_MAX.' characters per tag (`tags.* => string|max:64`). NO card was created and nothing was sent to the board; pass a shorter key.');
        }

        // Normalize case AFTER the charset check: whether the stored/searched
        // `idem:<agent>:<key>` tag correlates case-sensitively is a per-driver
        // collation fact (see class docblock) — on a case-sensitive backend a
        // re-sent key differing only in case would miss its own prior card and
        // mint a duplicate. Lowercasing makes the correlation deterministic.
        // The key is used nowhere case-sensitively (only to build the idem tag
        // above).
        return strtolower($key);
    }
}
