<?php

namespace App\Bridge\Writeback;

use App\Bridge\Exceptions\ConfigException;

/**
 * Parses one entry of `mappings` in `writeback.json` into a {@see WritebackMapping}.
 * {@see WritebackConfig} documents the keys.
 *
 * A value that would leave a feature silently off, or send a card to the wrong place, throws.
 * Only the first fault is reported, so the order of the checks decides which message an operator
 * reads: keep it.
 */
final class WritebackMappingParser
{
    /**
     * @param  array<array-key, mixed>  $settings  the mapping, or one entry of its `boards`
     * @param  string  $where  the subject of every message, such as `mapping for owner/repo`
     */
    private function __construct(private readonly array $settings, private readonly string $where) {}

    /**
     * @param  array<array-key, mixed>  $settings
     *
     * @throws ConfigException on the first value that cannot be used
     */
    public static function parse(string $repo, array $settings): WritebackMapping
    {
        return (new self($settings, "mapping for {$repo}"))->parseMapping();
    }

    private function parseMapping(): WritebackMapping
    {
        $boardId = $this->settings['board_id'] ?? null;
        if (! is_numeric($boardId)) {
            throw new ConfigException("writeback.json: {$this->where} needs a numeric board_id");
        }
        $rawStages = $this->settings['stages'] ?? [];
        if (! is_array($rawStages)) {
            throw new ConfigException("writeback.json: {$this->where} stages must be an object keyed by outcome");
        }
        $stages = $this->parseStageMap($rawStages);
        [$startedFromStages, $unparkFromStages] = $this->promoteFromSets();
        $holdMarkerTags = $this->parseHoldMarkerTags();
        $draftBlockReason = $this->optionalString('draft_block_reason');
        $cardIdTagTemplate = $this->optionalString('card_id_tag_template');
        $promoteOnRelease = $this->isOn('promote_on_release');
        if ($promoteOnRelease && (! isset($stages['merged']) || ! isset($stages['merged_to_main']))) {
            throw new ConfigException("writeback.json: {$this->where} sets promote_on_release but is missing stages.merged and/or stages.merged_to_main — the promote leg reads cards at the Shipped stage (stages.merged) and moves them to the Released stage (stages.merged_to_main); set both (or remove promote_on_release)");
        }
        $swimlaneId = $this->optionalId('swimlane_id', 'swimlane id');
        $coordCards = $this->parseCoordCards();
        $issuePopulation = $this->parseIssuePopulation();
        $boards = $this->parseBoards($boardId);
        [$writeTokenPath, $writeTokenPathRefusal] = $this->parseWriteTokenPath();

        return new WritebackMapping(
            // Converted late: an oversized number raises an ErrorException here, and would hide the other faults.
            boardId: (int) $boardId,
            stages: $stages,
            createDependabotCards: $this->isOn('create_dependabot_cards'),
            swimlaneId: $swimlaneId,
            startedFromStages: $startedFromStages,
            draftOverlay: $this->isOn('draft_overlay'),
            unparkFromStages: $unparkFromStages,
            holdMarkerTags: $holdMarkerTags,
            draftBlockReason: $draftBlockReason,
            reviveOnReopen: $this->isOn('revive_on_reopen'),
            createCoordCards: $coordCards['create'],
            coordCardStageId: $coordCards['stage'],
            moveCoordCards: $coordCards['move'],
            coordCardTerminalStageId: $coordCards['terminal'],
            cardIdTagTemplate: $cardIdTagTemplate,
            promoteOnRelease: $promoteOnRelease,
            issuePopulation: $issuePopulation,
            coordCardLaneStageIds: $coordCards['lanes'],
            boards: $boards,
            writeTokenPath: $writeTokenPath,
            writeTokenPathRefusal: $writeTokenPathRefusal,
        );
    }

    /** An opt-in switch: anything but a literal `true` is off. */
    private function isOn(string $key): bool
    {
        return ($this->settings[$key] ?? null) === true;
    }

    /** @param  string  $kind  what the id names, for the message */
    private function optionalId(string $key, string $kind): ?int
    {
        $value = $this->settings[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (! is_numeric($value)) {
            throw new ConfigException("writeback.json: {$this->where} {$key} must be a numeric {$kind}");
        }

        return (int) $value;
    }

    /** An empty string is refused, not read as absent: it looks configured and would do nothing. */
    private function optionalString(string $key): ?string
    {
        $value = $this->settings[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || $value === '') {
            throw new ConfigException("writeback.json: {$this->where} {$key} must be a non-empty string");
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @param  bool  $nameNumericKeys  whether the message for a numeric key prints the key itself or
     *                                 only its type; `stages` and `boards` differ in this
     * @return array<string, int> outcome => workflow_stage_id
     */
    private function parseStageMap(array $raw, bool $nameNumericKeys = true): array
    {
        $stages = [];
        foreach ($raw as $outcome => $stageId) {
            if (! in_array($outcome, WritebackConfig::OUTCOMES, true)) {
                $shown = is_string($outcome) || $nameNumericKeys ? $outcome : gettype($outcome);
                throw new ConfigException("writeback.json: {$this->where} has an unknown stage outcome '{$shown}' (allowed: ".implode(', ', WritebackConfig::OUTCOMES).')');
            }
            if (! is_numeric($stageId)) {
                throw new ConfigException("writeback.json: {$this->where} stage '{$outcome}' must be a numeric workflow_stage_id");
            }
            $stages[$outcome] = (int) $stageId;
        }

        return $stages;
    }

    /**
     * The two source sets of the `started` move, from a repo mapping or from one of its `boards`.
     * `started_from_stages` are the stages a card may be promoted from; `unpark_from_stages` are
     * those it is promoted from even when it is pinned. Absent means null: without the first set
     * the handler refuses `started`, without the second a pinned card stays where it is.
     *
     * @return array{0: ?list<int>, 1: ?list<int>}
     */
    private function promoteFromSets(): array
    {
        $startedFrom = $this->optionalStageList('started_from_stages', 'an empty list silently disables the `started` move');
        $unparkFrom = $this->optionalStageList('unpark_from_stages', 'an empty list silently disables auto-unpark');
        $overlap = array_values(array_intersect($startedFrom ?? [], $unparkFrom ?? []));
        if ($overlap !== []) {
            throw new ConfigException("writeback.json: {$this->where} stage id(s) ".implode(', ', $overlap).' appear in BOTH started_from_stages and unpark_from_stages — a stage cannot be both refuse-if-pinned (started_from_stages) and move-if-pinned (unpark_from_stages)');
        }

        return [$startedFrom, $unparkFrom];
    }

    /**
     * @param  string  $emptyMeans  what an empty list would do, for the message
     * @return ?list<int>
     */
    private function optionalStageList(string $key, string $emptyMeans): ?array
    {
        $value = $this->settings[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (! is_array($value) || ! array_is_list($value)) {
            throw new ConfigException("writeback.json: {$this->where} {$key} must be a list of workflow_stage_ids");
        }
        if ($value === []) {
            throw new ConfigException("writeback.json: {$this->where} {$key} must be non-empty ({$emptyMeans}; omit the key to disable instead)");
        }
        $ids = [];
        foreach ($value as $id) {
            if (! is_numeric($id)) {
                throw new ConfigException("writeback.json: {$this->where} {$key} must contain only numeric workflow_stage_ids");
            }
            $ids[] = (int) $id;
        }

        return $ids;
    }

    /**
     * An empty list is valid here: these tags only add to the cards that raise an unpark alert, so
     * without them the alert still fires.
     *
     * @return list<string>
     */
    private function parseHoldMarkerTags(): array
    {
        $value = $this->settings['hold_marker_tags'] ?? [];
        if (! is_array($value) || ! array_is_list($value)) {
            throw new ConfigException("writeback.json: {$this->where} hold_marker_tags must be a list of tag strings");
        }
        $tags = [];
        foreach ($value as $tag) {
            if (! is_string($tag) || $tag === '') {
                throw new ConfigException("writeback.json: {$this->where} hold_marker_tags must contain only non-empty tag strings");
            }
            $tags[] = $tag;
        }

        return $tags;
    }

    /**
     * The settings of the two coord-card legs. They are separate switches, and moving without
     * creating is a valid choice.
     *
     * `coord_card_stage_id` is where a new card lands and where a reopened one returns, so either
     * leg requires it. `move_coord_cards` is honoured as written; when it is absent the move leg is
     * on exactly when a terminal stage is configured.
     *
     * @return array{create: bool, stage: ?int, move: bool, terminal: ?int, lanes: ?array<string, int>}
     */
    private function parseCoordCards(): array
    {
        $create = $this->isOn('create_coord_cards');
        $stage = $this->optionalId('coord_card_stage_id', 'workflow_stage_id');
        if ($create && $stage === null) {
            throw new ConfigException("writeback.json: {$this->where} sets create_coord_cards but no coord_card_stage_id — a coord-card create has no stage to POST to; set coord_card_stage_id (or remove create_coord_cards)");
        }
        $terminal = $this->optionalId('coord_card_terminal_stage_id', 'workflow_stage_id');
        $move = isset($this->settings['move_coord_cards']) ? $this->isOn('move_coord_cards') : $terminal !== null;
        if ($move && $terminal === null) {
            throw new ConfigException("writeback.json: {$this->where} sets move_coord_cards but no coord_card_terminal_stage_id — a coord-card close has no terminal stage to move to; set coord_card_terminal_stage_id (or remove move_coord_cards)");
        }
        if ($move && $stage === null) {
            throw new ConfigException("writeback.json: {$this->where} has coord_card_terminal_stage_id set (so the move leg is on — explicitly via move_coord_cards or by the DL-204 default) but no coord_card_stage_id — a reopened coord card has no stage to revive to; set coord_card_stage_id, or remove coord_card_terminal_stage_id to disable the move leg");
        }
        if ($terminal !== null && $terminal === $stage) {
            throw new ConfigException("writeback.json: {$this->where} coord_card_terminal_stage_id must differ from coord_card_stage_id — a coord card cannot conclude into the same stage it is created/revived in");
        }
        $lanes = $this->parseLaneMap($terminal);
        if ($lanes !== null && ! $create && ! $move) {
            throw new ConfigException("writeback.json: {$this->where} sets coord_card_lane_stage_ids but neither create_coord_cards nor move_coord_cards — the lane ids are read only by the coord-card writes: the create leg places a NEW card in the lane its `stage:*` label declares, and the move leg's revive (plus the opt-in coord-card-relane family) RE-places an existing one, including a card the consumer's reconcile created. With neither family on, nothing reads this map; set create_coord_cards and/or move_coord_cards (or remove coord_card_lane_stage_ids)");
        }

        return ['create' => $create, 'stage' => $stage, 'move' => $move, 'terminal' => $terminal, 'lanes' => $lanes];
    }

    /**
     * The stage of each priority lane, or null when the board has no lane model.
     *
     * @return ?array<string, int>
     */
    private function parseLaneMap(?int $terminalStageId): ?array
    {
        $raw = $this->settings['coord_card_lane_stage_ids'] ?? null;
        if ($raw === null) {
            return null;
        }
        // An empty object decodes to `[]`, which is a list, so this refuses it too.
        if (! is_array($raw) || array_is_list($raw)) {
            throw new ConfigException("writeback.json: {$this->where} coord_card_lane_stage_ids must be a non-empty object keyed by lane (".implode(', ', CoordLaneStages::LANES).') — omit the key to disable the lane-derived stages');
        }
        $lanes = [];
        foreach ($raw as $lane => $stageId) {
            if (! is_string($lane) || ! in_array($lane, CoordLaneStages::LANES, true)) {
                throw new ConfigException("writeback.json: {$this->where} coord_card_lane_stage_ids has an unknown lane '".(is_string($lane) ? $lane : gettype($lane))."' (allowed: ".implode(', ', CoordLaneStages::LANES).')');
            }
            if (! is_numeric($stageId)) {
                throw new ConfigException("writeback.json: {$this->where} coord_card_lane_stage_ids lane '{$lane}' must be a numeric workflow_stage_id");
            }
            $stageId = (int) $stageId;
            // The move leg would read a card placed there as already closed, and its close would do nothing.
            if ($stageId === $terminalStageId) {
                throw new ConfigException("writeback.json: {$this->where} coord_card_lane_stage_ids lane '{$lane}' must differ from coord_card_terminal_stage_id — a coord card cannot be placed into the stage it concludes in");
            }
            // A shared stage no longer says which lane was meant, and the consumer's board-to-issue
            // writeback would relabel the issue with either one.
            $collision = array_search($stageId, $lanes, true);
            if (is_string($collision)) {
                throw new ConfigException("writeback.json: {$this->where} coord_card_lane_stage_ids maps lanes '{$collision}' and '{$lane}' to the same stage id {$stageId} — each lane needs its own stage, or the placement cannot express the priority the label declares");
            }
            $lanes[$lane] = $stageId;
        }
        if (! isset($lanes[CoordLaneStages::DEFAULT_LANE])) {
            throw new ConfigException("writeback.json: {$this->where} coord_card_lane_stage_ids must carry the '".CoordLaneStages::DEFAULT_LANE."' lane — it is the stage an issue declaring no stage:* label lands in, and the fallback for a declared lane this map does not carry");
        }

        return $lanes;
    }

    private function parseIssuePopulation(): string
    {
        $value = $this->settings['issue_population'] ?? WritebackMapping::POPULATION_PREFIXED;
        $allowed = [WritebackMapping::POPULATION_PREFIXED, WritebackMapping::POPULATION_ALL];
        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            throw new ConfigException("writeback.json: {$this->where} issue_population must be one of: ".implode(', ', $allowed));
        }

        return $value;
    }

    /**
     * The boards this repo's pull requests cite cards on besides its mapped one, or null when it
     * has only that one. Stage ids are unique across boards, so each board names its own stages and
     * inherits nothing from the mapped board.
     *
     * @return ?array<int, array{stages: array<string, int>, started_from_stages: ?list<int>, unpark_from_stages: ?list<int>}>
     */
    private function parseBoards(int|float|string $mappedBoardId): ?array
    {
        $raw = $this->settings['boards'] ?? null;
        if ($raw === null) {
            return null;
        }
        // An empty object decodes to `[]`, which is a list, so this refuses it too.
        if (! is_array($raw) || array_is_list($raw)) {
            throw new ConfigException("writeback.json: {$this->where} boards must be a non-empty object keyed by board id, each value an object of outcome => workflow_stage_id (plus that board's own optional started_from_stages / unpark_from_stages lists) — omit the key to keep this repo on its single mapped board");
        }
        $boards = [];
        foreach ($raw as $board => $entry) {
            if (! is_numeric($board) || (int) $board <= 0) {
                throw new ConfigException("writeback.json: {$this->where} boards has a non-numeric board key '".(is_string($board) ? $board : gettype($board))."' — each key is a kanban board id");
            }
            // It would give the mapped board two stage maps, and nothing says which one holds.
            if ((int) $board === (int) $mappedBoardId) {
                throw new ConfigException("writeback.json: {$this->where} boards re-declares board_id ".(int) $mappedBoardId.' — the mapped board is already the first declared board and `stages` is its stage map; list only the OTHER boards this repo cites cards on');
            }
            // An entry that is not an object is refused like an empty one.
            $entryParser = new self(is_array($entry) ? $entry : [], "{$this->where} boards board {$board}");
            $boards[(int) $board] = $entryParser->parseBoardEntry();
        }

        return $boards;
    }

    /** @return array{stages: array<string, int>, started_from_stages: ?list<int>, unpark_from_stages: ?list<int>} */
    private function parseBoardEntry(): array
    {
        [$startedFrom, $unparkFrom] = $this->promoteFromSets();
        // The two lists stand beside the outcomes, so an entry may hold them and still map no outcome.
        $rawStages = array_diff_key($this->settings, ['started_from_stages' => null, 'unpark_from_stages' => null]);
        if ($rawStages === []) {
            throw new ConfigException("writeback.json: {$this->where} needs a non-empty stages object — stage ids are per-board arbitrary integers, so a declared board with no stage map of its own is a destination no move could ever be written to");
        }

        return [
            'stages' => $this->parseStageMap($rawStages, nameNumericKeys: false),
            'started_from_stages' => $startedFrom,
            'unpark_from_stages' => $unparkFrom,
        ];
    }

    /**
     * The path of this repo's token file as written ({@see GitHubTokenResolver} expands `~/`), and
     * the reason it was refused. A bad path is returned as a refusal, not thrown: no card move reads
     * it, so it blocks only this repo's GitHub token. A relative path is refused because the command
     * line and the web server would resolve it against different directories.
     *
     * @return array{0: ?string, 1: ?string} the path, the refusal
     */
    private function parseWriteTokenPath(): array
    {
        $value = $this->settings['write_token_path'] ?? null;
        if ($value === null) {
            return [null, null];
        }
        if (is_string($value) && (str_starts_with($value, '/') || str_starts_with($value, '~/'))) {
            return [$value, null];
        }

        return [null, "writeback.json: {$this->where} write_token_path must be an absolute path or start with ~/ (not ~user/), naming a token file (chmod 600) — a path, never the token itself"];
    }
}
