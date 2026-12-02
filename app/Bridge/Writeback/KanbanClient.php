<?php

namespace App\Bridge\Writeback;

use App\Bridge\Provision\KanbanIdentityResolution;
use App\Bridge\Provision\KanbanIdentityResolver;
use App\Bridge\Support\ExternalReferenceNormalizer;
use App\Bridge\Support\KanbanHttpClient;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

/**
 * Kanban-board writeback client (DL-009/019) — sibling to the
 * provisioning-scoped KanbanProvisionClient, but for the board WRITE path.
 * It authenticates with a DEDICATED writeback token (its own 0600 file, NOT the
 * broad provisioning token), so it is NARROWER than the provisioning token.
 * Which board permissions it carries is docs/writeback.md § 1's permission table
 * to state, not this docblock's: the spelling here was "a leak is bounded to card
 * moves", which has been wrong since the first non-stage-only PATCH shipped and
 * understates a leak by the whole board role the token's user holds. Throws on
 * non-2xx.
 *
 * It also owns the board-correlation READ (the search that both finders share),
 * and that is the one place it deviates from "thin verb-only client + caller
 * logs": the read is the single choke-point where a degraded-but-not-erroring
 * board response is observable, so the 0-card / page-cap WARNINGs live HERE
 * (see correlationCards) rather than being duplicated across every caller (DL-026).
 *
 * ⛔ EVERY `/tasks/search.json` FILTER RIDES INSIDE THE `q=` STRING, never as a top-level
 * query parameter: an unrecognised one is dropped SILENTLY and the read comes back
 * unfiltered, 200, indistinguishable from a scoped one. `board_id` is recognised top-level
 * too, which is what makes the hoist look equivalent when it is tested.
 *
 * A FILTER is what narrows the result set by caller-supplied data (board, tags, swimlane,
 * custom fields, free text). The complete top-level set is `q` plus the three MEASURED
 * SWITCHES — `limit`/`page` (DL-146 pagination) and `archived` (DL-296: the archive axis has
 * no both-sides mode, so it is reachable only as a top-level parameter; see
 * {@see cardRowsByTag}). A switch is not an exception to the invariant, it is the other side
 * of it, and adding one is a claim about what the server recognises. The invariant and its
 * measurements are owned by `docs/kanban-integration-contract.md` §3;
 * `BoardScopedReadConstructionTest` pins the construction (card#7211).
 */
final class KanbanClient
{
    /** Endpoint max rows per /tasks/search.json page; a board with more live cards is read across pages (DL-028). */
    public const SEARCH_LIMIT = 200;

    /** Safety ceiling on the page walk: at most MAX_PAGES × SEARCH_LIMIT live cards are read (DL-028). */
    public const MAX_PAGES = 50;

    public function __construct(
        private string $baseUrl,
        private string $token,
        private string $correlation = 'ref',
    ) {}

    private function http(): PendingRequest
    {
        return KanbanHttpClient::configured($this->baseUrl, $this->token);
    }

    /**
     * The card's current state (incl. board_id + workflow_stage_id) — read for
     * the belongs-to-mapped-board guard and the idempotent already-in-stage check.
     *
     * ⛔ UNSCOPED BY CONSTRUCTION: `/tasks/{id}.json` names no board, so on a shared kanban
     * this asks another tenant's card for its state as readily as it asks ours, and the
     * answer is what the belongs-to-mapped-board compare then reads. That is fine only
     * where the id has ALREADY been established as this install's — which is what
     * {@see cardRowsOnBoard} is for, and what both token-resolved arms — `kanban_move_card`
     * (card#8375) and the `kanban_block_reason` draft overlay (card#8415) — and the board tools'
     * comment read (`board_get_card_comments`, card#12010) do before they call this. A new caller reaching this with an author-supplied id and no such check is the
     * defect those cards name, not a shortcut.
     *
     * @return array<string, mixed>
     */
    public function getCard(int $cardId): array
    {
        $data = $this->http()->get("/tasks/{$cardId}.json")->throw()->json('data');

        return is_array($data) ? $data : [];
    }

    /**
     * WHICH KANBAN USER THIS CLIENT'S TOKEN IS — the author of every write it makes, a comment
     * included (card#12010). Delegates to {@see KanbanIdentityResolver}, the one owner of that
     * question (`GET /users/current.json`, DL-369), so the board tools ask it the way setup does
     * without the token leaving this class. Fail-soft like the resolver: a failure is a
     * resolution carrying its cause, never an exception.
     */
    public function currentUser(): KanbanIdentityResolution
    {
        return (new KanbanIdentityResolver)->resolve($this->baseUrl, $this->token);
    }

    /**
     * The BOARD-SCOPED lookup of ONE card id — `q=board_id=<b> id=<n>` (card#8375).
     *
     * ⭐ WHY THIS EXISTS BESIDE {@see getCard}. `getCard` is `GET /tasks/{id}.json`: a GLOBAL
     * read of an id that reaches the writeback as a literal parsed out of AUTHOR-CONTROLLED
     * text, against a kanban id space that is global across every board on the instance. It
     * therefore cannot answer "is this id one of OURS" — it can only be asked and then have
     * its ANSWER checked, which is a read of another tenant's card that already happened.
     * This asks the question the other way round: the server is handed the board AND the id,
     * so a card outside the mapping is not in the result set at all. Both terms ride inside
     * `q=` (the class docblock's invariant); `id=<digits>` is a `QueryParser` structured
     * filter (`where('id', '=', N)`), present since kanban's first commit.
     *
     * ⛔ THE CALLER MUST STILL CHECK THE ROWS IT GETS BACK, and {@see MappedBoardGuard} does:
     * an unrecognised term degrades to FREE TEXT rather than erroring, and this endpoint drops
     * an unrecognised top-level parameter in silence — so "the query was scoped" is never
     * established by the call alone. A row is this card only if its own `id` names it and its
     * own `board_id` is the mapped board (DL-298's rule, applied to the same rows).
     *
     * `$archivedOnly` selects the other side of kanban's archive SWITCH exactly as
     * {@see cardRowsByTag} does (DL-296): there is no both-sides mode, so establishing
     * membership for a card that may be archived takes two calls, and the caller makes the
     * second one only when the live side misses.
     *
     * @return list<array<string, mixed>> the rows the endpoint answered — at most one when the
     *                                    `id=` term was honoured, and never trusted to be this card
     */
    public function cardRowsOnBoard(int $boardId, int $cardId, bool $archivedOnly = false): array
    {
        $query = ['q' => "board_id={$boardId} id={$cardId}", 'limit' => 1];
        if ($archivedOnly) {
            $query['archived'] = 1;
        }
        $data = $this->http()->get('/tasks/search.json', $query)->throw()->json('data');

        // No DL-026 line here, deliberately: an unreadable body yields no rows, and every caller
        // (MappedBoardGuard's board-scope resolution, and BoardScopedRow::lookUp for the tools door)
        // already refuses LOUDLY on a result that does not name this card — the same fact,
        // reported where the operator can act on it.
        return self::rowList($data) ?? [];
    }

    /**
     * WHICH BOARD CARD `$cardId` IS ON — and nothing else about it (card#10832). `GET
     * /tasks/{id}/preload.json`, the lightweight task read (no subtasks, comments or attachments).
     *
     * ⛔ UNSCOPED, like {@see getCard}, and for that reason it returns the `board_id` ALONE: the
     * row may be another tenant's card, so none of its content leaves this method. It exists for
     * the one question a board-scoped read cannot answer — after {@see cardRowsOnBoard} missed on
     * both sides of the archive switch, is the id on ANOTHER board or on none?
     *
     * ⚠ THE CALLER READS THE STATUS, and the two it can act on are kanban's, source-read (kanban
     * `routes/api.php` binds `{task}` `->withTrashed()`; `TasksController::preload` 404s a trashed
     * task before `authorize('view')`): **404** = no task carries the id, or it is in the trash —
     * the binding and the trash check both answer before authorization, so this holds whatever the
     * token may see; **403** = a task carries it, on a board the token's user may not view (or the
     * token lacks `read`, which a caller that has just searched with the same token has excluded).
     * Every other non-2xx throws as it always does.
     *
     * @return int|null the task's `board_id`, or null when a 2xx body carried none
     *
     * @throws RequestException on any non-2xx
     */
    public function cardBoardId(int $cardId): ?int
    {
        $boardId = $this->http()->get("/tasks/{$cardId}/preload.json")->throw()->json('data.board_id');

        return is_numeric($boardId) ? (int) $boardId : null;
    }

    /**
     * WRITE A FLAT FIELD SET ONTO A CARD — the one PATCH primitive the narrow write
     * verbs below are expressed in (card#8378). `PATCH /tasks/{id}.json` with a FLAT
     * body: kanban DL-219 dropped the `{"task":{…}}` wrapper and now strict-rejects a
     * top-level `task` key. Throws on non-2xx.
     *
     * ⛔ THIS AUTHORIZES NOTHING. It is a thin verb like every other write here — WHICH
     * fields a caller may write, and whether that caller may write this card at all, is
     * the CALLER's to establish before calling (`board_correct_card` allow-lists the
     * field set and proves ownership off a board-scoped row first). A guard here would
     * be in the wrong place: it cannot see the authority, only the payload.
     *
     * ⚠ Two kanban field semantics ride on this and neither is negotiable from here:
     * `payload` MERGES per key (kanban #2180 — so a delta patch preserves the custom
     * fields it omits, which is what {@see stampCorrelationRefs} relies on), while
     * `tags` is REPLACED WHOLESALE, so a caller writing tags must re-send every tag the
     * card is to keep. {@see archiveCard} deliberately does NOT route through here: it
     * sends the top-level `_action` CONTROL key rather than a field, and reads its own
     * response to confirm the write applied.
     *
     * @param  array<string, mixed>  $fields
     */
    public function patchCard(int $cardId, array $fields): void
    {
        $this->http()->patch("/tasks/{$cardId}.json", $fields)->throw();
    }

    /**
     * Move the card to a workflow stage — column-only, never touching payload or any other field,
     * unless $assignTo is given: then the SAME PATCH also sets `assigned_user_id` (card#11150 /
     * DL-449), which kanban applies with the move in one transaction, so the card is never moved
     * but unowned. ⚠ That mixed write is authorized as `task.update`, not `task.move` (kanban
     * DL-204: anything beside `workflow_stage_id` is an update), so a role that may move cards
     * but not edit them is refused it. Every column change of an existing card is a call to this
     * method, which is what keeps the pin and `program`-parent censuses (keyed on `moveCard(`)
     * complete.
     */
    public function moveCard(int $cardId, int $stageId, ?int $assignTo = null): void
    {
        $this->patchCard($cardId, ['workflow_stage_id' => $stageId] + ($assignTo === null ? [] : ['assigned_user_id' => $assignTo]));
    }

    /**
     * Stamp correlation refs (dl_number / pr_number / pr_url) onto a card's payload — a DELTA
     * patch that relies on the per-key payload merge {@see patchCard} owns: only the
     * keys in $refs are written; every other custom field is left as-is (and a
     * concurrent edit to one survives). Distinct from {@see moveCard}, which stays
     * column-only — the add-if-missing decision is the caller's (from the card it
     * already read); this is the thin write verb. Throws on non-2xx.
     *
     * @param  array<string, string|int>  $refs
     */
    public function stampCorrelationRefs(int $cardId, array $refs): void
    {
        $this->patchCard($cardId, ['payload' => $refs]);
    }

    /**
     * Set (or clear) a card's `block_reason` field (DL-193) — a plain fillable
     * field write through {@see patchCard} (which owns the flat-body contract),
     * mirroring {@see moveCard} (which is column-only and never touches this
     * field). Passing null
     * clears the reason. The add-if-missing / clear-if-ours decision is the caller's
     * (from the card it already read); this is the thin write verb. Throws on non-2xx.
     */
    public function setBlockReason(int $cardId, ?string $reason): void
    {
        $this->patchCard($cardId, ['block_reason' => $reason]);
    }

    /**
     * Post a comment on a card — the card-VISIBLE record channel (kanban
     * `POST /tasks/{id}/comments.json`, strict-keyed on `content`, capped at
     * {@see KanbanFieldLimits::COMMENT_MAX}).
     * The one write verb here that adds a ROW instead of setting a field: it records
     * something about a card without touching a value any correlation reader keys on,
     * which is what makes it usable to report a write the writeback deliberately did
     * NOT make. APPEND-ONLY — the caller owns idempotency (the card's own `comments`
     * come back on {@see getCard}, so a re-record check costs no extra read). Throws
     * on non-2xx; a 403 here is the narrower comment-create permission, not the card
     * write scope, so it must not be read as "the token cannot write this card".
     */
    public function addComment(int $cardId, string $content): void
    {
        $this->http()->post("/tasks/{$cardId}/comments.json", ['content' => $content])->throw();
    }

    /**
     * Archive (retire) a card via the kanban lifecycle verb (DL-161). Archiving
     * is a TOP-LEVEL `_action`, NOT a field write: a flat `{"archived_at":…}` PATCH
     * returns 200 but silently no-ops, so we send `{"_action":"archive"}`. (`_action`
     * was always top-level; kanban DL-219's flattening only affects field writes, and
     * the strict-key reject targets the `task` wrapper — not this control key.)
     * Returns whether the response CONFIRMS the archive (`data.archived_at` set):
     * `false` is a 200-that-didn't-archive — a wrong-verb / contract break the
     * caller must surface, NOT swallow. It's returned (not thrown) because that
     * failure is deterministic, so 5xx-ing it would retry-storm an unfixable
     * event for ~11 days (the DL-020 / DispatchService anti-pattern) — the caller
     * treats it as permanent (log + no-op). A real HTTP error still throws via
     * `->throw()` (RefusalContext::isPermanent() splits permanent from transient), as the
     * move path does.
     * Caller idempotency: an already-archived card is excluded from the by-ref and
     * live-search correlations THIS method's callers use, so it is never re-presented
     * here on a redelivered close. (Since DL-296 the archive side is readable — by an
     * explicit `archivedOnly` search — but only the coord create leg asks, and it
     * refuses rather than writing.)
     */
    public function archiveCard(int $cardId): bool
    {
        $data = $this->http()->patch("/tasks/{$cardId}.json", ['_action' => 'archive'])->throw()->json('data');

        return is_array($data) && ($data['archived_at'] ?? null) !== null;
    }

    /**
     * The card ids on a board correlated to a DL token (DL-029). Returns ALL
     * matches — a bundled PR/DL legitimately tracks multiple cards (DL-148) — so
     * the writeback moves every one; an empty list is a graceful no-op.
     *
     * `correlation = 'ref'` (DL-147/148): one indexed `by-ref` query, server-side
     * canonicalized. `'scan'` (fallback): download the board and digit-match
     * `payload.dl_number` client-side ("DL-9"/"9"/"dl-9" compare equal).
     *
     * @return list<int>
     */
    public function correlateDl(int $boardId, string $dl, ?string $repo = null): array
    {
        if ($this->correlation === 'ref') {
            return $this->findCardsByRef($boardId, 'dl', $dl, self::canonSource($repo));
        }

        // scan (legacy): no server-side `source` filter — `ref` is the default and
        // the only mode the multi-repo adopters (AIMLA/Sola) run. Canonicalize the
        // `dl_number` exactly as the kanban server canonicalizes the stored ref so
        // scan and ref mode agree on the same key ("DL-028"/"DL-28"/"28" → "28").
        $refs = new ExternalReferenceNormalizer;
        $want = $refs->canonicalize(ExternalReferenceNormalizer::SYSTEM_DL, $dl);
        if ($want === null) {
            return [];
        }
        $ids = [];
        foreach ($this->correlationCards($boardId) as $card) {
            $cardDl = $card['payload']['dl_number'] ?? null;
            if (is_scalar($cardDl)
                && $refs->canonicalize(ExternalReferenceNormalizer::SYSTEM_DL, (string) $cardDl) === $want
                && isset($card['id']) && is_numeric($card['id'])) {
                $ids[] = (int) $card['id'];
            }
        }

        return $ids;
    }

    /**
     * The card ids on a board whose `pr_number` matches (DL-029) — the dependabot
     * idempotency key. Collection for the same N:1 reason as {@see correlateDl}.
     *
     * @return list<int>
     */
    public function correlatePr(int $boardId, int $prNumber, ?string $repo = null): array
    {
        if ($this->correlation === 'ref') {
            return $this->findCardsByRef($boardId, 'github_pr', (string) $prNumber, self::canonSource($repo));
        }

        // scan (legacy): no server-side `source`; the bare PR-number match is
        // repo-disambiguated downstream (KanbanDependabotCardHandler's cardsForRepo
        // guard). `ref` is the default and the only mode AIMLA/Sola run.
        //
        // WHICH pull request the card's stored value names is {@see BareRefNumber}'s
        // answer, never a local cast (DL-311): a bare `(int)` matched `'1.5'` to PR 1,
        // while `ref` mode — which asks the server, and the server derives the ref from
        // this same payload key — has refused that value since kanban DL-251. Two modes
        // of one correlation must not answer one card differently.
        $refs = new ExternalReferenceNormalizer;
        $ids = [];
        foreach ($this->correlationCards($boardId) as $card) {
            $pr = $card['payload']['pr_number'] ?? null;
            if (BareRefNumber::namesSame(ExternalReferenceNormalizer::SYSTEM_GITHUB_PR, $pr, $prNumber, $refs)
                && isset($card['id']) && is_numeric($card['id'])) {
                $ids[] = (int) $card['id'];
            }
        }

        return $ids;
    }

    /**
     * The card ids on a board whose `issue_number` matches (#4553) — the coord-card
     * by-ref idempotency/correlation key for the non-prefixed population. A thin
     * mirror of {@see correlatePr} over the `github_issue` system: the kanban by-ref
     * index derives the ref from the card's `issue_number` payload key (verified live
     * — the ref comes from the payload key, NOT `external_link`, which only qualifies
     * `source`). Collection for the same N:1 reason as {@see correlateDl}.
     *
     * @return list<int>
     */
    public function correlateIssue(int $boardId, int $issueNumber, ?string $repo = null): array
    {
        if ($this->correlation === 'ref') {
            return $this->findCardsByRef($boardId, ExternalReferenceNormalizer::SYSTEM_GITHUB_ISSUE, (string) $issueNumber, self::canonSource($repo));
        }

        // scan (legacy): a BARE issue-number match with NO repo/source disambiguation —
        // and, unlike correlatePr's scan branch, the coord-card handlers apply NO
        // downstream repo guard on the result. So on a multi-repo board scan mode can
        // correlate the wrong repo's issue #N. `ref` (the default, and the only mode the
        // coord-card adopters run) passes canonSource($repo) and is correct; bridge:check
        // warns if population=all is paired with scan.
        //
        // The same one authority as {@see correlatePr} over the `github_issue` system
        // (DL-311) — the issue key carried the identical `(int)` truncation.
        $refs = new ExternalReferenceNormalizer;
        $ids = [];
        foreach ($this->correlationCards($boardId) as $card) {
            $issue = $card['payload']['issue_number'] ?? null;
            if (BareRefNumber::namesSame(ExternalReferenceNormalizer::SYSTEM_GITHUB_ISSUE, $issue, $issueNumber, $refs)
                && isset($card['id']) && is_numeric($card['id'])) {
                $ids[] = (int) $card['id'];
            }
        }

        return $ids;
    }

    /**
     * Card ids correlated to a `(system, ref)` via the kanban by-ref lookup
     * (DL-147/148): `GET /boards/{b}/tasks/by-ref.json` — server canonicalizes
     * the ref and returns the live cards as a collection (N:1). Indexed, O(1),
     * no board scan/paging. Pure: a genuine no-match is an empty list, not an error.
     *
     * @return list<int>
     */
    public function findCardsByRef(int $boardId, string $system, string $ref, ?string $source = null): array
    {
        return self::correlationIds(self::idList($this->byRefData($boardId, $system, $ref, $source)), "by-ref {$system}", $boardId);
    }

    /**
     * {@see findCardsByRef}'s read, returning the ROWS — kanban answers by-ref with full task rows
     * (`TaskResource::collection`, source-read at kanban `TasksController::byRef`), board-scoped by
     * the route (`authorize('view', $board)` — a user who may not VIEW the board 403s here; for an
     * API token VIEW is owner-or-member, the set the search floors to, because kanban's super-admin
     * mode is session-only — see `docs/kanban-integration-contract.md` § 2, `status.json`) and LIVE
     * only: archived rows are hard-excluded with no parameter to include them. Unpaginated: the
     * collection is every live card on the board carrying the ref.
     *
     * @return list<array<string, mixed>>|null null when the 200 body carried no card collection —
     *                                         never folded into "no match" here; the caller decides
     */
    public function cardRowsByRef(int $boardId, string $system, string $ref): ?array
    {
        return self::rowList($this->byRefData($boardId, $system, $ref, null));
    }

    private function byRefData(int $boardId, string $system, string $ref, ?string $source): mixed
    {
        $query = ['system' => $system, 'ref' => $ref];
        // Repo qualifier (kanban DL-163): on a board aggregating multiple repos a
        // bare ref collides; pass the source so the server returns only this repo's
        // cards. Omitted ⇒ the prior any-source behavior (back-compat with a kanban
        // that predates the `source` param — it ignores the unknown query key).
        if ($source !== null && $source !== '') {
            $query['source'] = $source;
        }

        return $this->http()->get("/boards/{$boardId}/tasks/by-ref.json", $query)->throw()->json('data');
    }

    /**
     * The card ids on a board carrying a given tag (DL-198) — the coord-card
     * adoption key is the `id:<sid>` TAG, so the create handler correlates by it
     * (idempotency + post-create collapse). One `q=board_id=<b> tags:"<tag>"`
     * search (exact tag match, TasksController); returns ALL matches so the
     * post-create collapse can retire a raced duplicate. Board-scoped by the
     * `board_id=` clause, so no `source` qualifier is needed (the tag is unique per
     * `id:<sid>`). Degraded-read caveat (DL-026): a blind/wrong-board token returns
     * `{data:[]}` → reads "no card" like the by-ref path; `bridge:check`'s visibility
     * probe catches that at preflight, and the shared `id:` tag lets the reconcile
     * orphan-adoption collapse any duplicate a blind read minted.
     *
     * ⚠ THE PROJECTION TO IDS IS WHAT DISCARDS THE BOARD (DL-298, card#7211). The search
     * answers with full task rows carrying their own `board_id`; this method keeps only the
     * ids, so a caller that WRITES to what comes back has nothing left to re-check the
     * scope against and is trusting the `q=board_id=` term alone. That term IS honoured
     * (measured, rt#327) — but `board_id` is also recognised as a bare top-level parameter
     * and filters correctly there, so the hoist that would break the scope reviews as
     * equivalent, and an unrecognised top-level parameter is dropped in silence. A caller
     * whose result feeds a WRITE therefore takes {@see cardRowsByTag} — the same one GET,
     * rows instead of ids — and re-checks each row through `MappedBoardGuard`. A caller
     * whose result only feeds a READ decision (an existence pre-check) does not need to.
     *
     * LIVE cards only, and that is the contract, not an oversight (DL-296): kanban
     * excludes archived rows unless `?archived` is passed. A caller that needs the
     * archived side asks for it explicitly via {@see cardRowsByTag}'s `$archivedOnly`.
     *
     * ⚠ Live-only is RIGHT for a post-create collapse (it reduces the LIVE set to one
     * survivor; seeing archived rows would re-archive an already-retired card) and for
     * a move correlation (it would RESURRECT a retired card into a stage). It is NOT
     * right for a CREATE decision. `BoardCreateCardTool`'s `idem:` pre-check WAS such a
     * caller — re-using a key whose card was archived read as un-carded and minted a
     * second card — and DL-297 (card#7222 M2) closed it by reading the archive axis
     * separately and REFUSING the create. Its siblings stay open on card#7222; do not
     * read this docblock as certifying every caller.
     *
     * @return list<int>
     */
    public function cardsByTag(int $boardId, string $tag): array
    {
        $data = $this->http()->get('/tasks/search.json', ['q' => "board_id={$boardId} tags:\"{$tag}\"", 'limit' => self::SEARCH_LIMIT])->throw()->json('data');

        return self::correlationIds(self::idList($data), "tag-search {$tag}", $boardId);
    }

    /**
     * The full card rows in a board's swimlane (DL-217, board_my_cards) — a
     * scoped `q=board_id=<b> swimlane_id=<s>` search, NEVER the ~215KB full-board
     * read. The `swimlane_id=` q-term is a kanban QueryParser sibling of
     * `workflow_stage_id=` (functional prerequisite; an un-upgraded kanban routes
     * the unknown token to free-text and returns EMPTY — broken-but-safe, never
     * the whole board). Returns the RAW rows: the caller (`SeatCardsRead`) applies the
     * defense-in-depth row filter that drops+logs any row whose own `swimlane_id`
     * field does not match — the bridge-enforced read-isolation boundary, since
     * kanban scopes reads by the token user's BOARD membership, never by swimlane.
     * Paged to completion like {@see readBoard} (a busy swimlane can exceed one
     * page). Distinct from {@see cardsByTag}/{@see idList}, which project to ids
     * only — board_my_cards needs each row's name/stage/tags/payload.
     *
     * ⛔ It carries the DL-026 degraded-read warning, and did NOT until card#8586: this read
     * hand-rolled the row extraction, so a 200 whose body carried no card collection became an
     * EMPTY LANE with no log and no signal. Its callers are the seat's own-card reads
     * (`board_my_cards`, `board_next_card`), so the seat was told *"no cards"* — indistinguishable
     * from a lane that genuinely holds none, when what happened is that kanban's response shape
     * changed or something other than kanban answered the URL, and the operator's next action
     * differs completely between those two facts. It
     * still returns `[]` rather than throwing (DL-020); it just stops being silent.
     *
     * ⚠ THE SIGNAL IS PER PAGE, deliberately: each page is its own read, and *which* page went
     * unreadable is the difference between a lane nobody can read and one cut short mid-walk. An
     * unreadable page ends the walk; on a later page {@see pagedSearch}'s total cross-check then
     * refuses the read rather than returning the rows before it as the whole lane (card#10653).
     *
     * @return list<array<string, mixed>>
     */
    public function swimlaneCards(int $boardId, int $swimlaneId): array
    {
        return $this->pagedSearch($boardId, " swimlane_id={$swimlaneId}", false, "swimlane-search {$swimlaneId}")->cards;
    }

    /**
     * Every live card on a board, and whether the walk stopped at the page ceiling — the read
     * `board_my_cards` and `board_next_card` take a seat's ASSIGNED cards from (card#11267). kanban's
     * search has no term that selects by assignee id (`@<initials>` matches a user's initials, which
     * do not identify one), so the board is walked whole and the assignee is matched bridge-side, by
     * the board tools' `SeatCardScope`. The read is named, so a page answered 200 with no card
     * collection is logged per page, as the lane read's is ({@see pagedSearch}).
     */
    public function boardRowsRead(int $boardId): BoardRead
    {
        return $this->pagedSearch($boardId, '', false, 'assignee-search');
    }

    /**
     * Every row a board-scoped search answers, and whether the walk stopped at the MAX_PAGES ceiling
     * instead — the ONE page walk behind {@see readBoard}, {@see swimlaneCards} and {@see tagRowsRead}
     * (DL-028). `$terms` are the `q` terms after the board scope, which this method writes itself, each
     * led by a space as {@see stageTerm} spells one; `''` sends the bare scope.
     *
     * ⛔ THE WALK IS KEYED ON ID, NOT ON PAGE NUMBER (card#10653). Page 1 is the request this walk has
     * always sent. Every later request is page 1 of the same search narrowed by `id<C`, C the lowest id
     * read so far. It used to ask for `page=N` — "rows 201-400 of the set as it stands NOW" — so a card
     * leaving the set between two requests (an archive, a delete, a move to another board) moved every
     * unread card back one place and the first card of the next page was on no page; a card created or
     * restored above the boundary moved them forward and delivered one twice. The read then called
     * itself complete. Keyed on id, a write during the walk cannot move an unread card past the cursor,
     * so every card on the board for the WHOLE walk is delivered exactly once. A card created during the
     * walk takes an id above the cursor and is not read — the answer a walk begun a moment earlier gives.
     *
     * The server properties that carry it were read in kanban's `TasksController::search`
     * (`orderByDesc('id')` before `paginate()`), `QueryParser::applyStructuredFilter` (the
     * `^id(<=|>=|<|>|=)(\d+)$` arm → `where('id', …)`) and its task resource (an integer `id` on every
     * row). Each is CHECKED here where it is load-bearing, never assumed — see THE REFUSALS below.
     * `docs/kanban-integration-contract.md` § 3 declares them as invariants the far end owns.
     *
     * ⛔ IT STOPS ONLY ON A SHORT OR EMPTY PAGE — never on `links.next`, `meta.last_page` or a count.
     * kanban's `paginate()` runs a COUNT and then a separate SELECT, with no transaction around them, so
     * a window holding exactly SEARCH_LIMIT rows at COUNT time can gain one (a restore or a move-in
     * below the cursor) before the SELECT: the page is still full, `links.next` says it is the last,
     * and the row the LIMIT cut is the lowest — a card on the board all along. A full page therefore
     * always costs one more request, keyed below it, which either comes back short or delivers that row.
     * The short-page test is on the RAW batch length (rows kanban returned), not the filtered row count
     * (DL-028: a non-array row would otherwise desync it); it MUST stay `< SEARCH_LIMIT`.
     *
     * ⚠ THE CEILING KEEPS ITS MEANING. After MAX_PAGES full pages the walk makes ONE confirming request.
     * Empty ⇒ the board ended exactly at the ceiling and the read is complete. Any row ⇒ the population
     * is past the ceiling: `truncated`, and that page's rows are not returned (the cards are the first
     * MAX_PAGES × SEARCH_LIMIT, as they always were).
     *
     * ⚠ THE TOTAL IS THE CROSS-CHECK. Page 1's `meta.total` is the match count as the walk began. A walk
     * that is not truncated and delivered fewer distinct cards than that is not reported complete. It has
     * a benign cause the count cannot tell from a lost card — a card leaving the part not yet read — so
     * the walk runs ONCE more, from page 1, and only a second shortfall throws {@see BoardReadRefused}.
     * What it catches that the page checks cannot: a server that treated `id<C` as free text (a
     * keyed request then matches nothing and ends the walk on an empty page), and a later page whose body
     * carried no card collection. Where page 1 carries no readable `meta.total` there is no cross-check.
     *
     * ⛔ THE REFUSALS — THIS LIST IS THE ONE OWNER of what throws {@see BoardReadRefused} (each is a
     * {@see refuseRead} call in {@see keyedWalk} or here; every other surface points at this list and
     * must not restate or count it). A read is refused when:
     *  - a FULL page's last row is not an array carrying an integer `id` — it is the next cursor, and a
     *    cursor taken from an earlier row would make the next request deliver the rows after it again;
     *  - a FULL page's keyable rows are not in strictly descending id order — its last row would not be
     *    its lowest, and `id<` it would skip rows;
     *  - a page after the first carries a keyable row at or above the cursor it asked for (`id<C`) —
     *    the server did not apply the walk's key;
     *  - two walks in a row fall short of their page 1 `meta.total` (THE TOTAL IS THE CROSS-CHECK, above).
     *
     * ⚠ A NULL `$read` IS A PURE WALK: a page whose body carries no card collection adds no rows and logs
     * nothing, and the signal is the caller's ({@see correlationCards}). A named `$read` reports each
     * such page through {@see correlationRows}, labelled `<read> page <n>` — which page went unreadable
     * is the difference between a read nobody can make and one cut short mid-walk. A refusal is logged
     * whatever `$read` is: it is not a degraded answer, it is no answer.
     */
    private function pagedSearch(int $boardId, string $terms, bool $archivedOnly, ?string $read): BoardRead
    {
        $label = $read ?? 'board-read';
        [$walk, $shortfall] = $this->keyedWalk($boardId, $terms, $archivedOnly, $read);
        if ($shortfall === null) {
            return $walk;
        }
        Log::info("writeback board read: the {$label} walk of board {$boardId} {$shortfall}; walking it once more, since a card leaving the part not yet read does this too", ['catalog_id' => 'kanban_client.board_read_rewalked', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => BoardMoverScope::op(), 'board_id' => $boardId, 'read' => $label]);

        [$walk, $shortfall] = $this->keyedWalk($boardId, $terms, $archivedOnly, $read);
        if ($shortfall === null) {
            return $walk;
        }
        self::refuseRead($boardId, $label, "{$shortfall}, on two walks in a row — the read is incomplete, and the count cannot say which card it is missing");
    }

    /**
     * One pass of {@see pagedSearch}'s walk: the read, and — when it is not truncated and fell short of
     * page 1's `meta.total` — the shortfall in words; null when the cross-check passed or could not run.
     *
     * @return array{0: BoardRead, 1: ?string}
     */
    private function keyedWalk(int $boardId, string $terms, bool $archivedOnly, ?string $read): array
    {
        $label = $read ?? 'board-read';
        $cards = [];
        $delivered = [];
        $unkeyed = 0;
        $total = null;
        $cursor = null;
        for ($page = 1; ; $page++) {
            $query = ['q' => "board_id={$boardId}".($cursor === null ? '' : " id<{$cursor}").$terms, 'limit' => self::SEARCH_LIMIT, 'page' => 1];
            if ($archivedOnly) {
                $query['archived'] = 1;
            }
            $json = $this->http()->get('/tasks/search.json', $query)->throw()->json();
            $batch = is_array($json) ? ($json['data'] ?? null) : null;
            $batchSize = is_array($batch) ? count($batch) : 0;
            $ids = self::keyableIds($batch);
            if ($page === 1 && is_array($json) && is_array($json['meta'] ?? null) && is_int($json['meta']['total'] ?? null)) {
                $total = $json['meta']['total'];
            }
            if ($cursor !== null && $ids !== [] && max($ids) >= $cursor) {
                self::refuseRead($boardId, $label, "page {$page} answered a row at or above the id window it asked for (id<{$cursor}) — the server did not apply the walk's key");
            }
            if ($page > self::MAX_PAGES) {
                if ($batchSize > 0) {
                    return [new BoardRead($cards, true), null];
                }
                break;
            }

            $rows = self::rowList($batch);
            foreach ($read === null ? $rows ?? [] : self::correlationRows($rows, "{$read} page {$page}", $boardId) as $row) {
                $cards[] = $row;
            }
            foreach ($ids as $id) {
                $delivered[$id] = true;
            }
            $unkeyed += $batchSize - count($ids);

            if ($batchSize < self::SEARCH_LIMIT) {
                break;
            }
            $last = $batch[array_key_last($batch)];
            if (! is_array($last) || ! is_int($last['id'] ?? null)) {
                self::refuseRead($boardId, $label, "page {$page} is full but its last row carries no integer id, so it cannot key the next request — a cursor from an earlier row would deliver the rows after it again");
            }
            if (! self::strictlyDescending($ids)) {
                self::refuseRead($boardId, $label, "page {$page} is full but not in strictly descending id order, so its last row cannot key the next request");
            }
            $cursor = $ids[count($ids) - 1];
        }

        $got = count($delivered) + $unkeyed;
        $shortfall = $total !== null && $got < $total
            ? "delivered {$got} distinct cards where its first page declared {$total}"
            : null;

        return [new BoardRead($cards, false), $shortfall];
    }

    /**
     * The integer ids of a page's rows, in the order kanban sent them. A row that is not an array, or
     * carries no integer `id`, cannot key the walk and is left out — it is counted, not positioned.
     * It is counted once because it is delivered once: {@see keyedWalk} refuses a full page whose
     * LAST row is such a row, since the cursor would then come from an earlier row and the next
     * request would deliver it again. Anywhere else on the page it sits above the cursor.
     *
     * @return list<int>
     */
    private static function keyableIds(mixed $batch): array
    {
        $ids = [];
        foreach (is_array($batch) ? $batch : [] as $row) {
            if (is_array($row) && is_int($row['id'] ?? null)) {
                $ids[] = $row['id'];
            }
        }

        return $ids;
    }

    /** @param list<int> $ids */
    private static function strictlyDescending(array $ids): bool
    {
        for ($i = 1, $n = count($ids); $i < $n; $i++) {
            if ($ids[$i - 1] <= $ids[$i]) {
                return false;
            }
        }

        return true;
    }

    private static function refuseRead(int $boardId, string $read, string $why): never
    {
        $message = "writeback board read: the {$read} walk of board {$boardId} is refused — {$why}";
        Log::warning($message, ['catalog_id' => 'kanban_client.board_read_refused', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => BoardMoverScope::op(), 'board_id' => $boardId, 'read' => $read]);

        throw new BoardReadRefused($message);
    }

    /**
     * The full card rows on a board carrying a given tag (DL-217, coord read leg)
     * — the row-returning twin of {@see cardsByTag} (which projects to ids). One
     * exact `q=board_id=<b> tags:"<tag>"` search; board-scoped so no `source`
     * qualifier is needed. Used to fetch coordination cards addressed to an agent
     * via its configured address_tags, and — since DL-298 — by every caller whose
     * result feeds a WRITE, because the rows carry the `board_id` the ids-only
     * {@see cardsByTag} projects away and the writer re-checks (card#7211).
     *
     * `$archivedOnly` selects the OTHER side of kanban's archive axis (DL-296):
     * `TasksController::search` applies `whereNull('archived_at')` unless
     * `?archived` is passed and `whereNotNull('archived_at')` when it is — the
     * parameter is a SWITCH, not a widening, and the endpoint offers no both-sides
     * mode. So an archived twin is only ever visible to a SECOND call, and the
     * default (`false`) sends no `archived` key at all, which is what keeps a
     * pre-DL-296 kanban answering the live search identically.
     *
     * ⛔ It carries {@see cardsByTag}'s DL-026 degraded-read warning, and did NOT until
     * card#8523's review: this read is silent-degrading in exactly the way that one is
     * (a 200 whose body has no card collection reads as "no rows"), and card#8523 moved
     * `BoardCreateCardTool`'s post-create collapse onto it — dropping the warning from the
     * one read the DL-340 pin consult depends on. Both projections now report through
     * {@see warnUnreadableCollection}, so neither can lose it again by being switched for
     * the other.
     *
     * ⛔ IT PAGES (card#9260). It read ONE page of SEARCH_LIMIT rows until then, so a tag on more
     * cards than that answered a silently short list — to `board_my_cards`' coord leg as much as to
     * the writers. The walk is {@see pagedSearch}: a population past SEARCH_LIMIT costs one request
     * per page, plus one when the last page is full. ⚠ This projection drops the walk's ceiling flag;
     * a caller that reports a size over these rows reads {@see tagRowsRead} instead.
     *
     * @return list<array<string, mixed>>
     */
    public function cardRowsByTag(int $boardId, string $tag, bool $archivedOnly = false): array
    {
        return $this->tagRowsRead($boardId, $tag, $archivedOnly)->cards;
    }

    /**
     * {@see cardRowsByTag}'s rows WITH the walk's ceiling flag: `truncated` is true when the walk
     * stopped at MAX_PAGES × SEARCH_LIMIT rows, so their count is a lower bound on the population.
     */
    public function tagRowsRead(int $boardId, string $tag, bool $archivedOnly = false): BoardRead
    {
        return $this->pagedSearch($boardId, " tags:\"{$tag}\"", $archivedOnly, 'tag-row-search '.$tag.($archivedOnly ? ' (archived)' : ''));
    }

    /**
     * How many cards on a board carry `$tag` — kanban's own count (`meta.total`) off a one-row page, on
     * the live side or, with `$archivedOnly`, the archived one. `$tag` may be a `*` glob. A null total
     * is a kanban that predates pagination answering: no count was taken.
     */
    public function tagTotal(int $boardId, string $tag, bool $archivedOnly = false): SearchTotal
    {
        $page = $this->searchPage($boardId, "tags:\"{$tag}\"", 1, $archivedOnly);

        return new SearchTotal($page->total, $page->freeTextRan);
    }

    /**
     * The card rows on a board whose payload custom field `$key` holds exactly `$value` — kanban's
     * `custom_field_<key>:<value>` search term, an equality compare on the field's indexed
     * `value_string` (kanban `QueryParser`, DL-029/DL-115). Paged like {@see cardRowsByTag}, with its
     * degraded-read warning, and the same archive SWITCH.
     *
     * ⚠ kanban 422s the term when the field is registered but not `is_filterable`, and answers an
     * empty list when the key is not registered at all, so a caller asks only after the board's
     * custom-field read ({@see boardCustomFields}) says the key is registered and filterable.
     *
     * @return list<array<string, mixed>>
     */
    public function cardRowsByCustomField(int $boardId, string $key, string $value, bool $archivedOnly = false): array
    {
        return $this->pagedSearch($boardId, " custom_field_{$key}:\"{$value}\"", $archivedOnly, 'custom-field-row-search '.$key.($archivedOnly ? ' (archived)' : ''))->cards;
    }

    /**
     * How many LIVE cards on a board carry `$tag` and sit in one of `$swimlaneIds` — kanban's own
     * `swimlane_id=` predicate, counted server-side from `meta.total` with a one-row page.
     * `$stageIds`, when given, narrows the count to those columns.
     *
     * @param  non-empty-list<int>  $swimlaneIds
     * @param  non-empty-list<int>|null  $stageIds
     */
    public function tagTotalInSwimlanes(int $boardId, string $tag, array $swimlaneIds, ?array $stageIds = null): SearchTotal
    {
        return $this->searchTotal($boardId, 'swimlane_id='.implode(',', $swimlaneIds)." tags:\"{$tag}\"".self::stageTerm($stageIds));
    }

    /**
     * How many LIVE cards on a board carry `$tag` and sit in NO swimlane — kanban's
     * `swimlane_id=none` term (kanban DL-268, first released in kanban v0.45.0).
     *
     * ⛔ A KANBAN THAT PREDATES THE TERM DOES NOT REFUSE IT. `none` is not a digit list, so an
     * older parser routes the token to free text and answers a count of cards whose TEXT matches
     * it — zero, or some other number. The returned {@see SearchTotal::$freeTextRan} is that
     * server's own disclosure of the fall-through, and it is silent on a server too old to
     * disclose anything, which {@see searchDisclosesFreeText} asks. The caller owns what to do
     * with both.
     *
     * @param  non-empty-list<int>|null  $stageIds
     */
    public function tagTotalWithoutSwimlane(int $boardId, string $tag, ?array $stageIds = null): SearchTotal
    {
        return $this->searchTotal($boardId, "swimlane_id=none tags:\"{$tag}\"".self::stageTerm($stageIds));
    }

    /**
     * The bare word {@see searchDisclosesFreeText} searches for. Every kanban parser searches a
     * bare word as text; only whether the response says so is read, never what it matched.
     */
    public const FREE_TEXT_PROBE_TERM = 'freetextdisclosureprobe';

    /**
     * Whether this kanban's search says when a `q` term fell through to free text (kanban DL-246,
     * first released in kanban v0.43.0), asked with a one-row board-scoped search for a bare word.
     *
     * ⛔ A SILENT COUNT RESPONSE PROVES NOTHING ON ITS OWN. {@see SearchTotal::$freeTextRan} is
     * false both when every term was a filter and when the server predates the disclosure, so a
     * term an older parser does not know ({@see tagTotalWithoutSwimlane}) reads the same either
     * way. A server that answers true here is one whose silence on another search means its
     * terms were read as filters.
     */
    public function searchDisclosesFreeText(int $boardId): bool
    {
        return $this->searchTotal($boardId, self::FREE_TEXT_PROBE_TERM)->freeTextRan;
    }

    /**
     * A one-row board-scoped search read for its `meta`: the total kanban counted, null when the body carried
     * none (a kanban predating DL-146 pagination, or something other than kanban answering), and
     * whether any `q` token fell through to free text.
     */
    private function searchTotal(int $boardId, string $terms): SearchTotal
    {
        $page = $this->searchPage($boardId, $terms, 1);

        return new SearchTotal($page->total, $page->freeTextRan);
    }

    /**
     * ONE page of a board-scoped search: the newest `$limit` rows matching `board_id=<b> <terms>`
     * (kanban orders the search `orderByDesc('id')` before paginating, and ids are allocated
     * monotonically, so page 1 IS the newest cards), plus everything the response's `meta` says —
     * {@see SearchPage}. `$terms` are the `q` terms after the board scope, space-separated; `''`
     * sends the bare scope. `$archivedOnly` is the archive SWITCH (DL-296, {@see cardRowsByTag}).
     *
     * ⛔ NO PAGE WALK, deliberately: a caller that needs every row takes {@see pagedSearch}. This is
     * for a caller that needs a bounded window and the exact size of what it cut — `meta.total`
     * gives the second without reading the rows behind the cut. `$limit` above kanban's own page cap
     * (`min(200, …)` in `TasksController::search`, = {@see SEARCH_LIMIT}) would be silently lowered
     * by the server, so it is the caller's to keep it within.
     */
    public function searchPage(int $boardId, string $terms, int $limit, bool $archivedOnly = false): SearchPage
    {
        $query = ['q' => "board_id={$boardId}".($terms === '' ? '' : " {$terms}"), 'limit' => $limit];
        if ($archivedOnly) {
            $query['archived'] = 1;
        }
        $body = $this->http()->get('/tasks/search.json', $query)->throw()->json();
        $meta = is_array($body) && is_array($body['meta'] ?? null) ? $body['meta'] : null;

        return new SearchPage(
            self::rowList(is_array($body) ? ($body['data'] ?? null) : null),
            $meta !== null && is_numeric($meta['total'] ?? null) ? (int) $meta['total'] : null,
            self::stringList($meta['free_text_terms'] ?? null),
            $meta !== null && array_key_exists('match_mode', $meta),
        );
    }

    /**
     * @return list<string>|null null unless `$value` is a list of strings
     */
    private static function stringList(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }
        foreach ($value as $item) {
            if (! is_string($item)) {
                return null;
            }
        }

        return $value;
    }

    /** @param  non-empty-list<int>|null  $stageIds */
    private static function stageTerm(?array $stageIds): string
    {
        return $stageIds === null ? '' : ' workflow_stage_id='.implode(',', $stageIds);
    }

    /**
     * Stage id → NAME for a board, IN THE BOARD'S OWN COLUMN ORDER, off the same
     * `preload.json` read as {@see boardStageIdsByName()} (the inverse direction).
     * board_my_cards groups the agent's cards by stage NAME (DL-217), and the search rows
     * carry only the numeric `workflow_stage_id`, so this resolves the display label. A
     * stage lacking an id or name is skipped; empty when the read carries no stages (the
     * caller then falls back to the raw id).
     *
     * ⭐ THE ORDER IS `position`, NOT THE PAYLOAD'S ARRAY ORDER, and it is ordered in this client
     * ({@see boardStructure}) because this is the only place that can see the field (card#8985 r2). `position` is
     * kanban's fractional ordering double — the same field {@see boardStageOrder()} exists
     * to read — and it is DISCARDED by this projection, so a caller handed the map has no
     * way to recover it and no way to sort by it without paying a second `preload.json`
     * GET. `board_my_cards` publishes this map to seats as the board's column list, and a
     * two-workflow board is enough to make array order disagree with column order:
     * `preloadStages()` concatenates workflows, so a board whose second workflow holds its
     * earlier columns reads out backwards.
     *
     * ⚠ A STAGE WITH NO READABLE `position` IS ORDERED LAST, NEVER DROPPED. Dropping it
     * would hide a column from the one list a seat uses to discover its own board, which
     * is a worse failure than an imperfect order; {@see boardStageOrder()} legitimately
     * skips it because a stage with no position has no place in an ORDERING, while this
     * method's subject is the stage SET. Ties keep their read order (PHP's sort is stable
     * since 8.0, and the index tiebreak below does not depend on that).
     *
     * @return array<int, string>
     */
    public function boardStageNames(int $boardId): array
    {
        return $this->boardStructure($boardId)->stageNames;
    }

    /**
     * {@see boardStageNames}' map plus the rest of what the same `preload.json` read carries about
     * a board's columns and lanes, from ONE request: every stage id, the stages the board declares
     * terminal, the swimlane ids with {@see boardSwimlaneIds}' null-versus-empty split, and each
     * stage's `position` — {@see boardStageOrder}'s map off the same read (card#11267: what a
     * finished-column test needs, without a second request) — and each stage's `external_id`, which
     * the board tools read a column's role from (`StageKey`).
     * `board_my_cards` and `board_next_card` each read this once per call.
     *
     * ⭐ TERMINALITY IS READ FROM THE BOARD'S OWN FLAG WHERE THE BOARD SETS ONE, AND FROM
     * `lane_type: done` ONLY WHERE IT SETS NONE — the precedence, its unit and why a blind switch
     * to the flag would be a regression are {@see TerminalBasis}'. This method owns only the
     * mechanics: one pass collects both candidate sets, and the board-level choice is made after
     * it, because "has this board opted in?" cannot be answered until every stage has been seen.
     *
     * ⚠ THIS IS THE BOARD'S DECLARATION, NOT THE BRIDGE'S TERMINAL SET. The writeback's terminal
     * rule is `WritebackMapping::isTerminalStage()`, configured per mapping; nothing here feeds a
     * card move, and a board that declares nothing terminal by either route has no terminal stage
     * here.
     */
    public function boardStructure(int $boardId): BoardStructure
    {
        $data = $this->http()->get("/boards/{$boardId}/preload.json")->throw()->json('data');
        $workflows = is_array($data) ? ($data['workflows'] ?? null) : null;
        $stages = iterator_to_array(self::stagesIn($workflows, $boardId), false);

        $rows = [];
        $stageIds = [];
        $declared = [];
        $laneTyped = [];
        $positions = [];
        $externalIds = [];
        foreach ($stages as $s) {
            if (! isset($s['id']) || ! is_numeric($s['id'])) {
                continue;
            }
            $stageIds[] = (int) $s['id'];
            if (is_numeric($s['position'] ?? null)) {
                $positions[(int) $s['id']] = (float) $s['position'];
            }
            if (is_string($s['external_id'] ?? null) && trim($s['external_id']) !== '') {
                $externalIds[(int) $s['id']] = $s['external_id'];
            }
            // Strict `true`: kanban sends a real boolean, and a stage whose key is ABSENT (any
            // kanban before v0.47.0) must land here as "not flagged" rather than as a read this
            // method cannot interpret — see TerminalBasis on why absent needs no separate state.
            if (($s['is_terminal'] ?? null) === true) {
                $declared[] = (int) $s['id'];
            }
            if (($s['lane_type'] ?? null) === 'done') {
                $laneTyped[] = (int) $s['id'];
            }
            if (isset($s['name']) && is_string($s['name']) && $s['name'] !== '') {
                $rows[] = [
                    'index' => count($rows),
                    'id' => (int) $s['id'],
                    'name' => $s['name'],
                    'position' => is_numeric($s['position'] ?? null) ? (float) $s['position'] : null,
                ];
            }
        }

        usort($rows, static function (array $a, array $b): int {
            if ($a['position'] === $b['position']) {
                return $a['index'] <=> $b['index'];
            }

            return match (true) {
                $a['position'] === null => 1,
                $b['position'] === null => -1,
                default => $a['position'] <=> $b['position'],
            };
        });

        $byId = [];
        foreach ($rows as $row) {
            $byId[$row['id']] = $row['name'];
        }

        // ⛔ THE UNREADABLE ARM IS FIRST AND IS NOT AN EMPTINESS TEST. `$declared === []` is true in
        // BOTH the unread state and the ordinary unflagged one, so ordering it first is what keeps
        // the enum from making a positive claim about a board this read never saw.
        $basis = match (true) {
            ! self::stageCollectionReadable($workflows) => TerminalBasis::Unreadable,
            $declared !== [] => TerminalBasis::Declared,
            default => TerminalBasis::LaneType,
        };

        return new BoardStructure(
            $byId,
            array_values(array_unique($stageIds)),
            array_values(array_unique($basis === TerminalBasis::Declared ? $declared : $laneTyped)),
            self::idList(is_array($data) ? ($data['swimlanes'] ?? null) : null),
            $basis,
            $positions,
            $externalIds,
        );
    }

    /**
     * The writeback user's EFFECTIVE permissions on a board, as kanban reports them for the caller
     * on the board resource (`data.permissions` of `GET /boards/{id}/preload.json` — kanban's
     * `BoardResource`, resolved by `BoardPermissions::effectivePermissionsFor`, custom roles
     * included), or null when the response carries no list of strings to read.
     *
     * ⚠ THE ROLE, AND ONLY THE ROLE. kanban answers a write 403 from three independent gates
     * (the board-tools write refusal enumerates them); the token's own abilities (`read`/`write`)
     * and the board's write gate (archived or trashed) are not in this list, so a caller reading
     * it measures one gate of three and must say so.
     *
     * @return ?list<string>
     */
    public function boardPermissions(int $boardId): ?array
    {
        $permissions = $this->http()->get("/boards/{$boardId}/preload.json")->throw()->json('data.permissions');
        if (! is_array($permissions) || ! array_is_list($permissions)) {
            return null;
        }
        foreach ($permissions as $permission) {
            if (! is_string($permission)) {
                return null;
            }
        }

        /** @var list<string> $permissions */
        return $permissions;
    }

    /**
     * Cheap board-visibility probe for `bridge:check` (DL-029): a single
     * `limit=1` search — answers "can this token see the board, and how big is
     * it?" without the full correlation read, independent of the correlation
     * mode. A blind/non-member token gets a 200 with no rows (the DL-026 signal);
     * an HTTP error throws.
     *
     * Prefers the DL-146 pagination `meta.total` (exact size). Against a
     * pre-DL-146 kanban (no `meta`) it falls back to the returned row count for
     * the 0-vs-nonzero blind-token signal only — `exact:false`, size unknown —
     * so a healthy older board is NOT misreported as a blind token.
     *
     * @return array{total: int, exact: bool}
     */
    public function visibility(int $boardId): array
    {
        $body = $this->http()->get('/tasks/search.json', ['q' => "board_id={$boardId}", 'limit' => 1])->throw()->json();
        $meta = is_array($body) && is_array($body['meta'] ?? null) ? $body['meta'] : null;
        if ($meta !== null && isset($meta['total']) && is_numeric($meta['total'])) {
            return ['total' => (int) $meta['total'], 'exact' => true];
        }

        $data = is_array($body) && is_array($body['data'] ?? null) ? $body['data'] : [];

        return ['total' => count($data), 'exact' => false];
    }

    /**
     * Whether the token's user may read the board: `GET /boards/{id}/status.json`, which kanban
     * authorizes on the board itself (`BoardsController::status` → the `view` policy) — 200 to a
     * member, 403 to a non-member. It answers membership directly, so an EMPTY board reads as
     * readable, which the `limit=1` search ({@see visibility}) cannot show. The route resolves a
     * trashed board too and then authorizes `restore`: a trashed board 403s to all but its owner,
     * and answers the owner `data.status: "trashed"` — not readable either, because the search
     * does not reach a trashed board's cards. A token lacking the `read` ability 403s here as well;
     * the board tools ask this only after a search of the same call succeeded, which that token
     * could not have done.
     *
     * ⛔ FAIL CLOSED ON `data.status`: `active` and `archived` are the only values that read as
     * readable — the two kanban documents in `BoardsController::status`'s `@response` blocks
     * besides `trashed`. Anything else — an absent key, a null, a future third value this repo
     * has not seen — is NOT readable, on the same reasoning DL-238(g) applies to a severity: a
     * status this code does not recognise is a WRONG ANSWER waiting to happen if treated as the
     * default-good case, not a reason to guess "readable" and let a caller act on it.
     *
     * @throws RequestException any other 4xx or 5xx (a 404 is a board id that does not resolve)
     */
    public function boardReadable(int $boardId): bool
    {
        $resp = $this->http()->get("/boards/{$boardId}/status.json");
        if ($resp->status() === 403) {
            return false;
        }
        $resp->throw();

        return in_array($resp->json('data.status'), ['active', 'archived'], true);
    }

    /**
     * Whether the kanban instance exposes the `by-ref` lookup (DL-031). Since
     * `ref` is the default correlation mode, a kanban that predates by-ref
     * (< v0.17.2) would 404 EVERY correlation silently — `bridge:check` calls
     * this to catch that before traffic. by-ref returns 200 `{data:[]}` on a
     * no-match (never 404), so a 404 means the ROUTE isn't registered. Any other
     * non-2xx is a real error and re-throws.
     */
    public function byRefAvailable(int $boardId): bool
    {
        $resp = $this->http()->get("/boards/{$boardId}/tasks/by-ref.json", ['system' => 'dl', 'ref' => '0']);
        if ($resp->status() === 404) {
            return false;   // route not registered → kanban predates by-ref
        }
        $resp->throw();

        return true;
    }

    /**
     * The board's cards for correlation, WITH the degraded-state guards (DL-026/028).
     *
     * `null` from a finder otherwise conflates "N cards, none matched" (a genuine
     * no-op) with "0 cards" — which can mean the token's user lost board membership,
     * or board_id/instance is wrong, or the board is genuinely empty: kanban answers
     * 200 + empty data in every case, so
     * `->throw()` never fires and EVERY correlation silently no-ops (or, on the
     * dependabot create path, duplicates a card). Make those two non-erroring
     * degradations LOUD here, at the single read both finders share — never as a
     * 5xx (that would retry-storm a genuinely-blind board). A genuine no-match
     * (N>0, none matched) logs nothing. Truncation past the MAX_PAGES ceiling is
     * the same class of silent loss and is warned the same way.
     *
     * @return list<array<string, mixed>>
     */
    private function correlationCards(int $boardId): array
    {
        $read = $this->readBoard($boardId);
        if ($read->cards === []) {
            Log::warning('writeback correlation: board read returned 0 cards — every card-move correlation will silently no-op until this is resolved; if the board is not genuinely empty, verify the writeback token user\'s board membership and that board_id/instance are correct', ['catalog_id' => 'kanban_client.correlation_board_empty', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => BoardMoverScope::op(), 'board_id' => $boardId]);
        } elseif ($read->truncated) {
            Log::warning('writeback correlation: board read hit the '.self::MAX_PAGES.'-page safety ceiling ('.(self::MAX_PAGES * self::SEARCH_LIMIT).' cards) — any cards beyond it are invisible to correlation', ['catalog_id' => 'kanban_client.correlation_page_ceiling', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => BoardMoverScope::op(), 'board_id' => $boardId, 'ceiling' => self::MAX_PAGES * self::SEARCH_LIMIT]);
        }

        return $read->cards;
    }

    /**
     * Diagnostic board read for bridge:check (#3399): every card on the board plus
     * whether the page-walk was truncated at the MAX_PAGES ceiling (so the caller
     * doesn't give a false "all clear" on an incomplete read). Public twin of the
     * private correlation read, without the correlation-path logging.
     *
     * @return array{cards: list<array<string, mixed>>, truncated: bool}
     */
    public function readBoardCards(int $boardId): array
    {
        $read = $this->readBoard($boardId);

        return ['cards' => $read->cards, 'truncated' => $read->truncated];
    }

    /**
     * Read a board's cards via the task-search endpoint (server-side board_id filter), paged to
     * completion by {@see pagedSearch}, which owns the stop condition and the ceiling flag (DL-028).
     * (The default correlation path is `ref`, DL-031 — this scan read is the fallback.) No
     * degraded-read logging here — {@see correlationCards} owns that signal on the correlation path,
     * and {@see readBoardCards} passes the flag out for its callers to report. {@see pagedSearch}
     * itself still logs a re-walk and a refusal (card#10653).
     */
    private function readBoard(int $boardId): BoardRead
    {
        return $this->pagedSearch($boardId, '', false, null);
    }

    /**
     * Create a card on a board at a stage; returns the new card id. An optional
     * $swimlaneId places it in a lane (DL-027) — omitted from the POST entirely
     * when null (the board then assigns its default lane, today's behavior).
     *
     * The trailing $description/$priority/$externalLink are additive, top-level Task
     * fields (fillable + documented create-body params) the coord-card path sets for
     * reconcile churn-avoidance (DL-198). Each is nullable → omitted from the POST when
     * null, so the dependabot caller (which passes none) is byte-identical to before.
     * `external_id` is deliberately NOT a param: the reconcile's build_create omits it,
     * and kanban's (board_id, external_id) uniqueness would 422 a colliding issue number
     * on a multi-repo coord board — `external_link` alone carries the correlation.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $tags
     */
    public function createCard(int $boardId, int $stageId, string $name, array $payload, array $tags, ?int $swimlaneId = null, ?string $description = null, ?int $priority = null, ?string $externalLink = null): int
    {
        $task = [
            'board_id' => $boardId,
            'workflow_stage_id' => $stageId,
            'name' => $name,
            'payload' => $payload,
            'tags' => $tags,
        ];
        if ($swimlaneId !== null) {
            $task['swimlane_id'] = $swimlaneId;
        }
        if ($description !== null) {
            $task['description'] = $description;
        }
        if ($priority !== null) {
            $task['priority'] = $priority;
        }
        if ($externalLink !== null) {
            $task['external_link'] = $externalLink;
        }
        $data = $this->http()->post('/tasks.json', $task)->throw()->json('data');
        if (! is_array($data) || ! isset($data['id']) || ! is_numeric($data['id'])) {
            throw new \RuntimeException('kanban createCard: response carried no task id');
        }

        return (int) $data['id'];
    }

    /**
     * The swimlane ids defined on a board — for the bridge:check validation that
     * a mapping's `swimlane_id` (DL-027) exists on its board. Uses the lightweight
     * preload endpoint (carries swimlanes, NOT every task) — never the task-heavy
     * GET /boards/{id}.json.
     *
     * NULL means the read carried no swimlane collection, and it is NOT the same
     * answer as `[]` (card#5698). An empty list is ordinary — every board in the
     * reference fleet answers `data.swimlanes: []` — so a caller that treated empty
     * as failure would report one on every healthy install. What a caller must not
     * do is the converse: conclude "that lane is not on this board" from a read that
     * never carried the lanes. Both `bridge:check` call sites report `unvalidated`
     * on null, per {@see idList}.
     *
     * @return list<int>|null
     */
    public function boardSwimlaneIds(int $boardId): ?array
    {
        $swimlanes = $this->http()->get("/boards/{$boardId}/preload.json")->throw()->json('data.swimlanes');

        return self::idList($swimlanes);
    }

    /**
     * The custom fields registered on a board — their `key`s and, for an `enum`, the values
     * it accepts ({@see BoardCustomFields}). Read by `bridge:check` (#2949, DL-392) and by the
     * dependabot create path, which sends a constant payload value only where the board
     * accepts it. Kanban does NOT carry custom fields on the lightweight preload (it carries
     * swimlanes/stages only), so this reads the dedicated GET /boards/{id}/custom_fields.json.
     * A board's payload keys are its custom-field `key`s (kanban 422s any unregistered key —
     * DL-028 upstream).
     *
     * NULL means the read carried no custom-field collection, on the same rule as
     * {@see idList} and for the same reason — a board with no custom fields
     * registered is an ordinary empty set, so only the absent-collection case is
     * could-not-see. Throws on non-2xx.
     */
    public function boardCustomFields(int $boardId): ?BoardCustomFields
    {
        $fields = $this->http()->get("/boards/{$boardId}/custom_fields.json")->throw()->json('data');

        return is_array($fields) ? BoardCustomFields::fromResponse($fields) : null;
    }

    /**
     * The custom-field keys registered on a board — {@see boardCustomFields}' key projection,
     * with its null-versus-empty split.
     *
     * @return list<string>|null
     */
    public function boardCustomFieldKeys(int $boardId): ?array
    {
        return $this->boardCustomFields($boardId)?->keys();
    }

    /**
     * The board's workflow stages as `[stage_id => position]` (#2935) — the order
     * source for the writeback no-regression guard, read from the lightweight
     * preload endpoint (carries `workflows[].stages[]`, NOT every task). Position
     * is kanban's fractional ordering double; a card and its move-target are always
     * on the same workflow, so comparing their positions orders them correctly even
     * though the map is flattened across a board's workflows. Empty when the read
     * carries no stages — the caller treats "can't order" as fail-open, and since
     * card#8761 BOTH ends say so: {@see preloadStages} names an unreadable body here,
     * and the guard names its own fail-open there.
     *
     * @return array<int, float>
     */
    public function boardStageOrder(int $boardId): array
    {
        $order = [];
        foreach ($this->preloadStages($boardId) as $s) {
            if (isset($s['id'], $s['position']) && is_numeric($s['id']) && is_numeric($s['position'])) {
                $order[(int) $s['id']] = (float) $s['position'];
            }
        }

        return $order;
    }

    /**
     * Stage NAME → id for a board, off the same `preload.json` read as
     * {@see boardStageOrder()} (which gives id → position, the wrong direction here).
     *
     * DL-200 needs the name→id direction because the coordination config expresses its
     * terminals as column NAMES while the bridge's `writeback.json` expresses its own as
     * a stage ID — resolving the two onto one axis is what makes the cross-config compare
     * possible. Diagnostics-only (`bridge:check`); nothing on the request path calls it.
     *
     * A stage lacking an id or name is skipped rather than fatal; empty when the read
     * carries no stages, which the caller must treat as "could not verify", never as
     * agreement.
     *
     * @return array<string, int>
     */
    public function boardStageIdsByName(int $boardId): array
    {
        $byName = [];
        foreach ($this->preloadStages($boardId) as $s) {
            if (isset($s['id'], $s['name']) && is_numeric($s['id']) && is_string($s['name']) && $s['name'] !== '') {
                $byName[$s['name']] = (int) $s['id'];
            }
        }

        return $byName;
    }

    /**
     * Extract a `list<int>` of numeric top-level `id`s from a decoded kanban
     * collection — the shape shared by the by-ref, tag-search, and preload-swimlane
     * reads (each a plain "the rows' ids" projection) — or NULL when the decoded
     * value is not a collection at all. A non-array element, or one without a
     * numeric `id`, is skipped. NOT for the scan-correlation loops
     * ({@see correlateDl}/{@see correlatePr}/{@see correlateIssue}), whose id read
     * is ANDed with a payload match, nor the `[id => …]` map extractors.
     *
     * THE NULL IS THE WHOLE POINT (card#5698), and `[]` deliberately is NOT it.
     * An empty list is a real and ordinary answer — every board in the reference
     * fleet answers `data.swimlanes: []` — so no caller may read emptiness as
     * failure. What a caller must never do is read "the response carried no such
     * key" as that same empty answer: `json('data.swimlanes')` yields null for an
     * absent key exactly as `json()` yields null for a body that is not the shape
     * this endpoint promises, and collapsing either into `[]` hands a `bridge:check`
     * leg a definite verdict ("that lane is not on the board") whose only evidence
     * is this process's own inability to see. That is the class this card names, and
     * the discrimination has to live HERE: three public reads project through this
     * one method, so a guard bolted onto any single caller leaves the next one to
     * re-mint the defect.
     *
     * BOUNDED, DELIBERATELY: a row this SKIPS is not reflected in the return. The
     * question answered is "did the response carry a collection", never "was that
     * collection complete". Signalling partiality would have to either withhold the
     * ids that DID parse — breaking the two correlation callers, whose entire job is
     * to use them — or add a third state no caller has a use for. A kanban row
     * always carries its primary key, so that state is not worth representing;
     * a caller needing completeness must assert it against a known expected set.
     *
     * @return list<int>|null
     */
    private static function idList(mixed $rows): ?array
    {
        if (! is_array($rows)) {
            return null;
        }
        $ids = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['id']) && is_numeric($row['id'])) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids;
    }

    /**
     * The ids from a RUNTIME correlation read, degrading an unreadable collection
     * ({@see idList}'s null) to "no match" — but never silently.
     *
     * The degradation itself is settled policy and is not reopened here: a
     * correlation that cannot read must no-op rather than throw, because a 5xx on a
     * deterministic body would retry-storm an unfixable event for ~11 days (the
     * DL-020 anti-pattern), and both callers' contracts already make an empty list a
     * graceful no-op. What was wrong is that it happened SILENTLY — "the endpoint
     * answered a body carrying no card collection" and "no card matched" are
     * different facts, and only the first is a bug to chase. So this is the
     * {@see correlationCards} treatment (DL-026: make the non-erroring degradation
     * LOUD at the single read that shares it) applied to the two reads that reach
     * kanban through a projection rather than through the board scan.
     *
     * @param  list<int>|null  $ids
     * @param  string  $read  the read to NAME in the log — a caller-side label, since
     *                        this sees only the projection's result, not the endpoint.
     * @return list<int>
     */
    private static function correlationIds(?array $ids, string $read, int $boardId): array
    {
        if ($ids !== null) {
            return $ids;
        }
        self::warnUnreadableCollection($read, $boardId);

        return [];
    }

    /**
     * {@see idList}'s discrimination for the ROW projection — the array rows of a decoded
     * collection, or NULL when the response carried no collection at all. Same rule, same
     * bound (a skipped row is not signalled; the question is *"did the response carry a
     * collection"*, never *"was it complete"*); only the projection differs.
     *
     * ⭐ IT IS SPLIT FROM {@see correlationRows} BECAUSE THE EXTRACTION AND THE POLICY HAVE
     * DIFFERENT POPULATIONS, which is the same reason `idList` is split from
     * {@see correlationIds}. Before card#8586 this loop existed in FOUR copies — hand-rolled
     * inside {@see cardRowsOnBoard}, {@see swimlaneCards} and {@see readBoard}, and a fourth
     * time inside `correlationRows` itself, which was the only copy carrying the DL-026
     * warning and reached only by {@see cardRowsByTag}. So a fix to the shape (the warning
     * being exactly such a fix, at card#8523) landed on that one copy and missed the other
     * three with nothing red. The DIAGNOSTIC postures then differ legitimately and stay where
     * they belong: `swimlaneCards` and `cardRowsByTag` warn through `correlationRows`;
     * `readBoard` stays deliberately pure (its own docblock owns why), so the signal is the
     * caller's — {@see correlationCards} carries it on the correlation path (DL-028), and the
     * public twin {@see readBoardCards} passes the read out unlogged for its callers to
     * report; and every caller of `cardRowsOnBoard` refuses loudly on a result that does not
     * name the card.
     *
     * @return list<array<string, mixed>>|null
     */
    private static function rowList(mixed $data): ?array
    {
        if (! is_array($data)) {
            return null;
        }
        $rows = [];
        foreach ($data as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * {@see correlationIds}'s treatment for the ROW-returning reads, and it exists because
     * card#8523 walked a caller off the ids-only read and lost the warning with it:
     * `BoardCreateCardTool`'s post-create collapse moved from {@see cardsByTag} (loud on an
     * unreadable body) to {@see cardRowsByTag} (silent), and that is the one read the DL-340
     * pin consult now rides on — an unreadable body there reads as "no duplicates" and the
     * collapse no-ops, which is safe, but a body kanban stopped serving is a bug to chase and
     * a genuine no-match is not. card#8586 then added {@see swimlaneCards}, whose empty answer
     * is a whole EMPTY LANE reported to a seat. Same policy, same words, one emitter: the
     * degradation still returns an empty list rather than throwing (DL-020), it just stops
     * being silent.
     *
     * @param  list<array<string, mixed>>|null  $rows  {@see rowList}'s verdict — NULL is
     *                                                 "the body carried no collection"
     * @return list<array<string, mixed>>
     */
    private static function correlationRows(?array $rows, string $read, int $boardId): array
    {
        if ($rows !== null) {
            return $rows;
        }
        self::warnUnreadableCollection($read, $boardId);

        return [];
    }

    /**
     * The CAUSE clause every unreadable-200 line in this client ends with. It is a const and
     * not a repeated literal because it is the only part of those lines that is the SAME fact
     * — what an unreadable body means and what to look at — while each subject's consequence
     * legitimately differs; two hand-written copies of one account of one failure is two places
     * for it to drift.
     */
    private const UNREADABLE_BODY_CAUSE = "kanban's response shape may have changed, or something other than kanban (a proxy, an auth portal) may be answering this URL";

    /** The DL-026 degraded-read line both correlation projections share — one message, one owner. */
    private static function warnUnreadableCollection(string $read, int $boardId): void
    {
        Log::warning("writeback correlation: the {$read} read returned a 200 whose body carried no card collection — it is being treated as a no-match, so this correlation silently no-ops; ".self::UNREADABLE_BODY_CAUSE, ['catalog_id' => 'kanban_client.card_collection_unreadable', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => BoardMoverScope::op(), 'board_id' => $boardId, 'read' => $read]);
    }

    /**
     * The same degraded-read report for the STAGE projection (card#8761). It is a separate
     * line and not a second caller of {@see warnUnreadableCollection} because the two differ in
     * the fact that matters to whoever reads the log: an unreadable card collection silently
     * no-ops ONE correlation, while an unreadable workflows collection empties EVERY stage
     * answer this client gives for the board — and the no-regression guard's fail-open is
     * downstream of that. Only the cause clause is shared, and it is shared as a const.
     *
     * ⭐ IT FIRES ONLY ON A BODY THAT CARRIED NO COLLECTION AT ALL, never on `workflows: []`.
     * That discrimination is what makes it safe for all three of {@see preloadStages}'s callers
     * rather than only the guard: a board that genuinely has no workflows is a fact each caller
     * already handles correctly and quietly, and a warning on it would be the noise that trains
     * an operator to ignore the line that matters.
     */
    private static function warnUnreadableStages(int $boardId): void
    {
        Log::warning("writeback stage read: board {$boardId}'s preload read returned a 200 whose body carried no workflows collection — every stage answer this client gives for the board (order, name, id) is EMPTY, and empty is indistinguishable from a board with no stages, so each caller degrades as though it had one; ".self::UNREADABLE_BODY_CAUSE, ['catalog_id' => 'kanban_client.stage_collection_unreadable', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => BoardMoverScope::op(), 'board_id' => $boardId, 'read' => 'board-preload-stages']);
    }

    /**
     * Yield each stage array across a board's workflows from the lightweight
     * preload read — the shared fetch + `workflows[].stages[]` descent behind
     * {@see boardStageOrder()}, {@see boardStageNames()} and {@see boardStageIdsByName()},
     * which diverge only in the per-stage field guard and how they accumulate (so each
     * keeps its own). A non-array workflow, a missing/non-array `stages`, or a non-array
     * stage is skipped — a caller sees only array stages.
     *
     * ⭐ A BODY THAT CARRIED NO `data.workflows` COLLECTION AT ALL yields nothing and is
     * REPORTED through {@see warnUnreadableStages} (card#8761). Before that it was the
     * fifth copy of the absent-collection collapse card#8586 consolidated: a 200 whose
     * body kanban stopped serving became `[]`, byte-identical to a board with no stages,
     * and the loudest consumer downstream — the DL-163 no-regression guard — then failed
     * open on the empty order with no log at either end.
     *
     * ⛔ IT REPORTS, IT DOES NOT THROW, and that is a decision about the OTHER TWO CALLERS,
     * not timidity about this one. `boardStageNames()` serves `board_my_cards` (a display
     * grouping that falls back to the raw stage id) and `boardStageIdsByName()` serves
     * `bridge:check`'s DL-200 compare (which already treats an empty answer as "could not
     * verify"); both degrade correctly on an empty read, so a throw here would convert a
     * silent degradation into a broken writeback and a broken preflight to fix a guard
     * that is required to fail open anyway (DL-020).
     *
     * @return iterable<array<string, mixed>>
     */
    private function preloadStages(int $boardId): iterable
    {
        yield from self::stagesIn($this->http()->get("/boards/{$boardId}/preload.json")->throw()->json('data.workflows'), $boardId);
    }

    /**
     * Whether a preload body carried a stage collection AT ALL — the one discriminator behind
     * both {@see warnUnreadableStages}' "this was not an answer" warning and
     * {@see TerminalBasis::Unreadable}.
     *
     * ⛔ ONE PREDICATE, TWO READERS, DELIBERATELY. {@see boardStructure} has to answer the same
     * question {@see stagesIn} answers — did this read carry columns, or is the empty result the
     * board's own state? — and a second `is_array()` spelled there would be a copy that can drift
     * from the warning, leaving a seat told `stages_unreadable` on a read that logged nothing, or
     * the reverse. ⚠ It is `is_array` and not `!== []`: `workflows: []` IS a collection, and a
     * board that genuinely has no columns is a fact every caller already handles quietly — warning
     * on it is the noise {@see warnUnreadableStages} is shaped to avoid.
     */
    private static function stageCollectionReadable(mixed $workflows): bool
    {
        return is_array($workflows);
    }

    /**
     * The `workflows[].stages[]` descent over an already-read workflows value — shared by
     * {@see preloadStages} and {@see boardStructure}, which read the preload body differently.
     *
     * @return iterable<array<string, mixed>>
     */
    private static function stagesIn(mixed $workflows, int $boardId): iterable
    {
        if (! self::stageCollectionReadable($workflows)) {
            self::warnUnreadableStages($boardId);

            return;
        }
        foreach ($workflows as $wf) {
            $stages = is_array($wf) && is_array($wf['stages'] ?? null) ? $wf['stages'] : [];
            foreach ($stages as $s) {
                if (is_array($s)) {
                    yield $s;
                }
            }
        }
    }

    /**
     * Canonicalize a repo qualifier to match the kanban server's `source`
     * canonicalization (DL-163), via the vendored normalizer. The bridge passes
     * the canonical form so `ref`-mode (server-side) and `scan`-mode (client-side)
     * correlation agree on the same key. Null param ⇒ no qualifier (any-source).
     */
    private static function canonSource(?string $repo): ?string
    {
        return $repo === null ? null : (new ExternalReferenceNormalizer)->canonicalizeSource($repo);
    }
}
