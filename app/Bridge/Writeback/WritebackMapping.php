<?php

namespace App\Bridge\Writeback;

/**
 * Operator-config mapping for one repo → a kanban board + the stage each
 * GitHub-PR outcome moves a card to (DL-009/019). The stage is keyed on the
 * GitHub-CONTROLLED outcome (opened / merged / merged_to_main / closed_unmerged),
 * never on attacker-settable PR text — which card is decided by the classifier
 * (correlation), but which board+stage is decided HERE, from operator config the
 * webhook body can't influence.
 */
final class WritebackMapping
{
    /** Card only coordination issues with a recognized `[PREFIX]` title (DL-198 default). */
    public const POPULATION_PREFIXED = 'prefixed';

    /** Also card non-prefixed issues, correlated by the `github_issue` by-ref key (#4553). */
    public const POPULATION_ALL = 'all';

    /**
     * @param  array<string, int>  $stages  outcome => workflow_stage_id
     * @param  bool  $createDependabotCards  opt-in: a dependabot PR (head `dependabot/*`)
     *                                       gets a tracking card of its own, keyed by PR
     *                                       number. The per-event lifecycle — create on
     *                                       open, move, ARCHIVE on closed-unmerged (DL-161),
     *                                       restamp the name on an upstream retitle
     *                                       (DL-328) — is owned by
     *                                       `KanbanDependabotCardHandler` and
     *                                       `docs/writeback.md`, and is deliberately not
     *                                       restated here (this line still said "moved on
     *                                       close" long after the close arm stopped moving)
     * @param  ?int  $swimlaneId  optional lane for CREATED cards only (DL-027) — on a
     *                            lane-per-repo board the per-repo mapping IS the lane
     *                            discriminator. Applied at create (incl. create-on-missed);
     *                            never on move, so a human re-laning a card survives.
     * @param  ?list<int>  $startedFromStages  optional promote-from guard for the
     *                                         `started` outcome (DL-160): the workflow_stage_ids a
     *                                         branch-create `started` move may promote a card FROM
     *                                         (the board's Backlog/Prioritized stages). The handler
     *                                         refuses to advance a card whose current stage isn't in
     *                                         this set, so re-creating an old branch never drags an
     *                                         already-progressed card backward. null ⇒ a `started`
     *                                         move is refused (no safe source set configured).
     * @param  bool  $draftOverlay  opt-in (DL-193): mirror the PR's DRAFT state onto the
     *                              correlated card's `block_reason` field (overlay only — NO
     *                              column/stage move). converted_to_draft / opened-as-draft
     *                              SET the marker (add-if-missing); ready_for_review CLEARS it
     *                              (clear-if-ours). Default false ⇒ these actions are ignored.
     * @param  ?list<int>  $unparkFromStages  optional auto-unpark set for the `started` outcome
     *                                        (DL-194): the workflow_stage_ids a branch-create
     *                                        `started` move promotes a card FROM even when the
     *                                        card is PINNED (the DL-178 reversal, scoped to these
     *                                        stages only). Must be DISJOINT from
     *                                        `startedFromStages` (enforced at load). null ⇒ no
     *                                        auto-unpark (DL-178 byte-identical).
     * @param  list<string>  $holdMarkerTags  optional (DL-194): tags identifying a deliberate
     *                                        hold PinGuard doesn't already recognize (e.g.
     *                                        `gate`). WIDENS the unpark alert set; can never
     *                                        narrow/suppress the alert for a PinGuard-pinned
     *                                        card. Default `[]` ⇒ the fail-safe alerts on every
     *                                        non-benign-draft unpark.
     * @param  ?string  $draftBlockReason  optional (DL-194): the benign automated-draft
     *                                     `block_reason` sentinel (DL-193 overlay). A card whose
     *                                     only pin signal is this value is a draft-park, not a
     *                                     deliberate hold, so it does not alert on unpark. null ⇒
     *                                     the handler resolves the KanbanBlockReasonHandler::MARKER
     *                                     default.
     * @param  bool  $reviveOnReopen  opt-in (DL-195): when a PR the writeback parked in the
     *                                `closed_unmerged` (abandon) stage is REOPENED, revive its card
     *                                back to the `opened` (In-Review) stage — the backward move the
     *                                DL-163 no-regression guard otherwise refuses. Scoped to a card
     *                                CURRENTLY in the mapped `closed_unmerged` stage (terminal-safe:
     *                                a Shipped/Released card is never there); a marker-gated alert
     *                                fires on the override. Default false ⇒ a `reopened` action stays
     *                                the `opened` outcome (byte-identical). Reuses `stages.opened` as
     *                                the target — there is NO `stages.reopened` key.
     * @param  bool  $createCoordCards  opt-in (DL-198): a coordination issue opened/reopened with a
     *                                  recognized `[PREFIX]` title gets a tracking card CREATED in
     *                                  real time, keyed (idempotent) on the `id:<sid>` tag. This flag
     *                                  is create-only; its sibling $moveCoordCards (DL-200) carries the
     *                                  column moves, and the periodic reconcile owns column/lifecycle
     *                                  wherever that one is off. Default false ⇒ no coord card is
     *                                  created (byte-identical).
     * @param  ?int  $coordCardStageId  the stage a new coord card lands in (DL-198) — REQUIRED when
     *                                  createCoordCards is true (a create with no stage can't POST →
     *                                  the config fails closed at load, not silently at dispatch). null
     *                                  when createCoordCards is false. Doubles as the REVIVE target
     *                                  under moveCoordCards (DL-200), so it is required there too.
     * @param  bool  $moveCoordCards  opt-in (DL-200): a coordination issue CLOSING moves its tracking
     *                                card to coordCardTerminalStageId, and a REOPEN revives a card whose
     *                                terminal this bridge set back to coordCardStageId. Correlated by the
     *                                same `id:<sid>` tag createCoordCards writes. Separately opt-in — it
     *                                does NOT ride createCoordCards (roundtable #18 "opt-in first").
     *                                Default false ⇒ no coord card is ever moved (byte-identical).
     * @param  ?int  $coordCardTerminalStageId  the terminal stage a coord card moves to when its issue
     *                                          closes (DL-200) — REQUIRED when moveCoordCards is true,
     *                                          and MUST differ from coordCardStageId (equal ⇒ close and
     *                                          revive resolve to one stage ⇒ the leg can express neither).
     * @param  bool  $promoteOnRelease  opt-in (DL-207 / card-4483): on a release-PR merge into
     *                                  main (a `merged_to_main` event), scan this board for cards at
     *                                  the Shipped stage (`stages.merged`) whose merged PR's commit is
     *                                  now reachable from main, and promote each to the Released stage
     *                                  (`stages.merged_to_main`) — the steady-state Shipped→Released
     *                                  transition a card-first board otherwise never gets (base=dev
     *                                  cards get no merged_to_main event of their own). Reuses
     *                                  stages.merged/stages.merged_to_main; both are REQUIRED when this
     *                                  is on (fail-closed at load). Default false ⇒ no scan (byte-identical).
     * @param  ?string  $cardIdTagTemplate  opt-in (#75 / card-4485): free-form template rendered into an
     *                                      `id:` provenance tag stamped on each dependabot card
     *                                      KanbanDependabotCardHandler creates, so a tag-keyed
     *                                      Shipped→Released promoter can find them (the bridge otherwise
     *                                      mints dependabot cards with no `id:` tag, unlike their
     *                                      impl-created siblings). Placeholders: {n}/{pr_number} = the PR
     *                                      number, {repo} = the repo NAME (last path segment). Per-tenant
     *                                      grammar, e.g. `id:DEV-pr-{n}` or `id:dep:{repo}#{n}`. null ⇒
     *                                      no tag is added (back-compat, byte-identical).
     * @param  ?array<string, int>  $coordCardLaneStageIds  opt-in (card#6371 / DL-286): the board's
     *                                                      PRIORITY-LANE stage ids, keyed by the lane
     *                                                      the issue's `stage:*` label declares
     *                                                      ({@see CoordLaneStages::LANES}). Present ⇒ a
     *                                                      lane-model-governed coord card is created in
     *                                                      the stage its label declares instead of the
     *                                                      fixed $coordCardStageId, so the bridge stops
     *                                                      rewriting the priority the issue already
     *                                                      states — and, since card#6393, is REVIVED to
     *                                                      that stage on reopen and RE-LANED to it when
     *                                                      the issue gains a lane label later (all three
     *                                                      through {@see CoordCardLanePlacement}, so they
     *                                                      cannot disagree). MUST carry
     *                                                      {@see CoordLaneStages::DEFAULT_LANE} (the
     *                                                      undeclared/unmappable fallback target) and no
     *                                                      key outside LANES — both enforced at load.
     *                                                      null ⇒ every coord card lands in
     *                                                      $coordCardStageId (byte-identical DL-198).
     * @param  string  $issuePopulation  which coordination issues get a tracking card (#4553):
     *                                   {@see POPULATION_PREFIXED} (default) — only recognized-prefix
     *                                   issues, correlated by the `id:<sid>` tag (byte-identical DL-198);
     *                                   {@see POPULATION_ALL} — also non-prefixed issues, each correlated
     *                                   by the `github_issue` by-ref key (payload `issue_number`). The key
     *                                   is chosen PER ISSUE (prefixed→tag, non-prefixed→by-ref), never per
     *                                   mapping, so a prefixed issue always shares the tag key with the
     *                                   reconcile. Governs only the coord-card create/move families.
     * @param  ?array<int, array{stages: array<string, int>, started_from_stages: ?list<int>, unpark_from_stages: ?list<int>}>  $boards  opt-in (card#9850 / DL-404): the ADDITIONAL
     *                                                                                                                                   boards this repo's pull requests may cite cards
     *                                                                                                                                   on, each with its OWN stage map and its OWN
     *                                                                                                                                   `started` promote-from / unpark sets (the
     *                                                                                                                                   per-board twins of $startedFromStages /
     *                                                                                                                                   $unparkFromStages, null when the entry names
     *                                                                                                                                   none — never inherited). $boardId above
     *                                                                                                                                   still names the repo's mapped board and $stages
     *                                                                                                                                   is still that board's stage map; this key adds
     *                                                                                                                                   the others, so {@see declaredBoardIds} is
     *                                                                                                                                   $boardId followed by these — the operator's
     *                                                                                                                                   CLOSED set, and the only boards the card-move
     *                                                                                                                                   writeback will ever resolve a `card#` token
     *                                                                                                                                   onto. null ⇒ exactly one declared board
     *                                                                                                                                   (byte-identical to every mapping written before
     *                                                                                                                                   this key existed, except the reconcile skip
     *                                                                                                                                   line docs/writeback.md § Optional: a repo whose
     *                                                                                                                                   PRs cite cards on SEVERAL boards names). Stage ids are per-board
     *                                                                                                                                   arbitrary integers — board 3's stage 22 has no
     *                                                                                                                                   relationship to board 13's stage 22 — which is
     *                                                                                                                                   why a per-board stage map is required rather
     *                                                                                                                                   than a bare list of board ids.
     * @param  ?string  $writeTokenPath  optional (card#11208 / DL-456): the path of a token FILE,
     *                                   absolute or `~/…` as written (`GitHubTokenResolver` expands
     *                                   the `~`), that this repo's GitHub requests use ahead of the coord
     *                                   credential store and the single token file — for a repo whose
     *                                   store key is deliberately read-only. A path, never a token;
     *                                   `GitHubTokenResolver` owns the precedence. null ⇒ the store,
     *                                   then the single file — unless $writeTokenPathRefusal is set.
     * @param  ?string  $writeTokenPathRefusal  why the `write_token_path` this repo declares was
     *                                          refused (neither absolute nor `~/…`), or null when it declares
     *                                          none or a valid one. Refused, the repo resolves NO token:
     *                                          the operator configured a per-repo token, so the store
     *                                          and the single file never stand in. Only this repo is
     *                                          refused; the rest of the mapping, and every other
     *                                          repo, load as usual.
     */
    public function __construct(
        public readonly int $boardId,
        public readonly array $stages,
        public readonly bool $createDependabotCards = false,
        public readonly ?int $swimlaneId = null,
        public readonly ?array $startedFromStages = null,
        public readonly bool $draftOverlay = false,
        public readonly ?array $unparkFromStages = null,
        public readonly array $holdMarkerTags = [],
        public readonly ?string $draftBlockReason = null,
        public readonly bool $reviveOnReopen = false,
        public readonly bool $createCoordCards = false,
        public readonly ?int $coordCardStageId = null,
        public readonly bool $moveCoordCards = false,
        public readonly ?int $coordCardTerminalStageId = null,
        public readonly ?string $cardIdTagTemplate = null,
        public readonly bool $promoteOnRelease = false,
        public readonly string $issuePopulation = self::POPULATION_PREFIXED,
        public readonly ?array $coordCardLaneStageIds = null,
        public readonly ?array $boards = null,
        public readonly ?string $writeTokenPath = null,
        public readonly ?string $writeTokenPathRefusal = null,
    ) {
        $this->mappedBoardId = $boardId;
    }

    /**
     * The repo's CONFIGURED board — `board_id` in `writeback.json` — on this mapping and on
     * every copy {@see perDeclaredBoard()} narrows out of it. Deliberately not a constructor
     * parameter: it is set from $boardId once, and `clone($this, […])` carries it forward
     * untouched, so a narrowed copy still knows which board the repo is mapped to while
     * $boardId names the board the card was established on. Records key `mapped_board` on
     * THIS (r1 minor of card#9850), never on the narrowed $boardId.
     */
    public readonly int $mappedBoardId;

    /** The configured stage id for a GitHub-PR outcome, or null when unmapped. */
    public function stageFor(string $outcome): ?int
    {
        return $this->stages[$outcome] ?? null;
    }

    /**
     * THE BOARDS THIS MAPPING DECLARES, in probe order: the repo's mapped board first, then
     * each board `boards` adds (card#9850 / DL-404). One element on every mapping written
     * before that key existed.
     *
     * ⛔ This is a CLOSED set and it is the whole point. A `card#NNNN` token is parsed out of
     * author-controlled text against a kanban id space that is GLOBAL across the instance, so
     * "ask the card which board it is on" is an UNSCOPED read of an author-supplied id — the
     * exact thing {@see MappedBoardGuard::refusesCardIdOutsideMappedBoard} exists to prevent
     * (card#8375). Resolution is therefore N bounded, operator-declared, BOARD-SCOPED lookups
     * over this list, and a card in none of them is REFUSED rather than resolved some other way.
     *
     * @return list<int>
     */
    public function declaredBoardIds(): array
    {
        return [$this->boardId, ...array_keys($this->boards ?? [])];
    }

    /**
     * Does this mapping set `boards` at all (card#9850 / DL-404)? True on every copy
     * {@see perDeclaredBoard()} yields for such a mapping — `boards` is carried forward into
     * each — and false on a mapping written without the key, whose records must stay
     * byte-identical. A named accessor so that the reader of the property is found by the
     * same grep as every other declared-board method, never a bare `->boards` read.
     */
    public function declaresAdditionalBoards(): bool
    {
        return $this->boards !== null;
    }

    /**
     * This mapping once per declared board, each narrowed onto that board and carrying THAT
     * board's stage map and `started` source sets — the loop where the card-move path used to
     * hold a scalar.
     *
     * A single-board mapping yields `[$this]`, the same object, so the resolution loop runs
     * exactly one iteration against exactly the values it read before this key existed.
     *
     * ⛔ EVERY STAGE-ID FIELD THE MOVE PATH READS IS REPLACED HERE, and that is the invariant
     * a new field must be checked against. Stage ids are a global auto-increment, so a mapped
     * board's stage id is never a stage of another board: carried forward, it does not write
     * to the wrong board — it silently never matches (r1 of card#9850: the promote-from set
     * was carried forward and `boards.<id>.started` could never land). The fields replaced are
     * `stages`, `startedFromStages` and `unparkFromStages`. The coord-card stage ids
     * (`coordCardStageId`, `coordCardTerminalStageId`, `coordCardLaneStageIds`) are carried
     * forward UNNARROWED because no narrowing caller reads them — the coord-card legs act on
     * the mapped board alone; a caller that starts reading one after narrowing must narrow it
     * here first. Every non-stage field is repo policy and is carried forward on purpose.
     *
     * @return list<self>
     */
    public function perDeclaredBoard(): array
    {
        $narrowed = [$this];
        foreach ($this->boards ?? [] as $boardId => $board) {
            // `clone($this, [...])` carries every other field forward by construction, so a
            // field added to this class later cannot be silently dropped here the way a
            // re-spelled 19-argument constructor call would drop it — which is exactly why a
            // new STAGE-ID field needs the check the docblock names.
            $narrowed[] = clone ($this, [
                'boardId' => $boardId,
                'stages' => $board['stages'],
                'startedFromStages' => $board['started_from_stages'],
                'unparkFromStages' => $board['unpark_from_stages'],
            ]);
        }

        return $narrowed;
    }

    /**
     * Is this mapping narrowed onto one of the ADDITIONAL declared boards — a board `boards`
     * lists — rather than on the repo's mapped board (card#9850 / DL-404)?
     *
     * Decidable from the mapping alone because {@see perDeclaredBoard()} carries `boards` forward
     * into every narrowed copy, and the config loader refuses a `boards` entry that re-declares
     * `board_id`: so `boardId` is a key of `boards` exactly when this is such a copy. False on
     * every un-narrowed mapping, and on the mapped board's own entry of the narrowed list.
     */
    public function isOnAdditionalDeclaredBoard(): bool
    {
        return isset($this->boards[$this->boardId]);
    }

    /**
     * Does ANY declared board map this outcome to a stage?
     *
     * Asked BEFORE the card-move path builds a client or issues a request, so a repo whose
     * mapping has no stage for an outcome still no-ops with no I/O — which is what keeps an
     * existing single-board mapping byte-identical (there the question is exactly
     * `stageFor($outcome) !== null`). It is the cheap necessary condition, never the
     * sufficient one: WHICH stage a move writes is only knowable once the board the card is
     * actually on has been established.
     */
    public function anyDeclaredBoardMaps(string $outcome): bool
    {
        foreach ($this->perDeclaredBoard() as $candidate) {
            if ($candidate->stageFor($outcome) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The earliest board position among the `merged` (Shipped) and `merged_to_main` (Released)
     * stages — where "done" begins on this board. Null when neither is mapped or placeable in
     * $order (no terminal concept on this board).
     *
     * @param  array<int, float>  $order  stage id => board position
     */
    public function terminalFloor(array $order): ?float
    {
        $positions = [];
        foreach (['merged', 'merged_to_main'] as $terminalOutcome) {
            $stage = $this->stageFor($terminalOutcome);
            if ($stage !== null && isset($order[$stage])) {
                $positions[] = $order[$stage];
            }
        }

        return $positions === [] ? null : min($positions);
    }

    /**
     * Whether a stage is terminal on this board: the `merged` or `merged_to_main` stage itself,
     * or any stage $order places at or past {@see terminalFloor} — which is how a far-right
     * Won't Do mapped to `closed_unmerged` is terminal while the default In Progress mapping of
     * the same outcome is not. A stage $order cannot place (including an empty $order) answers
     * from the two named stages alone.
     *
     * @param  array<int, float>  $order  stage id => board position
     */
    public function isTerminalStage(int $stageId, array $order): bool
    {
        if ($stageId === $this->stageFor('merged') || $stageId === $this->stageFor('merged_to_main')) {
            return true;
        }
        $floor = $this->terminalFloor($order);

        return $floor !== null && isset($order[$stageId]) && $order[$stageId] >= $floor;
    }
}
