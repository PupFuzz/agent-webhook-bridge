<?php

namespace App\Bridge\Writeback;

use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Exceptions\UnreadableFileException;
use App\Bridge\Support\ExternalReferenceNormalizer;
use App\Bridge\Support\FileContents;
use App\Bridge\Support\PathHelper;

/**
 * The bridge's writeback policy (DL-009/019), loaded from
 * `<config_dir>/writeback.json` — per-install policy, so it lives in the config
 * dir alongside `shared-identities.json`, NOT the repo-tracked `config/bridge.php`
 * (DL-007). Absent file ⇒ writeback is disabled (`load()` returns null). A
 * present-but-malformed file is FAIL-CLOSED (throws) — a half-configured
 * writeback must not silently move cards to the wrong place. The one exception is a
 * repo's `write_token_path`: no card move reads it, so an unusable one loads as a
 * per-repo refusal ({@see WritebackMapping::$writeTokenPathRefusal}) that blocks only
 * that repo's GitHub token.
 *
 * Shape:
 *   {
 *     "identity_id": 4242,                       // the kanban user_id the writeback acts as
 *     "alert_channel": {"socket": "/abs/path"},  // optional (FR-4) — loud per-event signal on a permanent move-failure
 *     "mappings": {
 *       "owner/repo": {
 *         "board_id": 8,
 *         "stages": { "started": 49, "opened": 50, "merged": 52, "merged_to_main": 53, "closed_unmerged": 49 },
 *         "started_from_stages": [46, 47],          // optional (DL-160) — promote-from guard for `started`
 *         "unpark_from_stages": [51],               // optional (DL-194) — auto-unpark a pinned card from these stages on `started`
 *         "hold_marker_tags": ["gate"],             // optional (DL-194) — widen the auto-unpark override alert
 *         "draft_block_reason": "PR is in draft",   // optional (DL-194) — benign draft sentinel (no unpark alert)
 *         "revive_on_reopen": false,               // optional (DL-195) — a reopened abandoned PR revives its parked card (closed_unmerged → opened)
 *         "create_dependabot_cards": false,        // optional (DL-024)
 *         "card_id_tag_template": "id:DEV-pr-{n}",  // optional (#75) — id: tag stamped on created dependabot cards; {n}/{pr_number}, {repo}
 *         "create_coord_cards": false,             // optional (DL-198) — real-time coord-issue → card create
 *         "coord_card_stage_id": 21,               // required-when-create_coord_cards/move_coord_cards — stage a new coord card lands in, and the revive target (both lane-derived where coord_card_lane_stage_ids is set — card#6393)
 *         "coord_card_lane_stage_ids": {"now": 13, "next": 14, "later": 15, "maybe": 16},
 *                                                  // optional (card#6371) — the board's priority-lane stage ids; a lane-model-governed
 *                                                  // coord card is created — and, since card#6393, revived and re-laned — in the stage
 *                                                  // its `stage:*` label declares, `later` when it declares none. Must carry `later`; each
 *                                                  // id distinct and none equal to coord_card_terminal_stage_id. Absent ⇒ every coord card
 *                                                  // lands in coord_card_stage_id
 *         "move_coord_cards": false,               // DL-200; guarded fleet default (DL-204): absent ⇒ on where coord_card_terminal_stage_id present, inert where absent
 *         "coord_card_terminal_stage_id": 99,      // required-when-move_coord_cards — terminal a closed coord card moves to (MUST differ from coord_card_stage_id)
 *         "swimlane_id": 31,                        // optional — lane for CREATED cards (DL-027)
 *         "draft_overlay": false,                   // optional (DL-193) — mirror PR draft state to block_reason
 *         "promote_on_release": false,              // optional (DL-207) — on a release merge to main, promote Shipped cards now on main to Released (needs stages.merged + stages.merged_to_main)
 *         "write_token_path": "/abs/path/token",    // optional (DL-456) — this repo's GitHub token FILE, ahead of the coord credential store and the single file (a path, never the token); absolute or `~/…`, expanded when the token is resolved
 *         "boards": {                               // optional (card#9850 / DL-404) — the OTHER boards this repo's PRs cite cards on,
 *           "13": {"opened": 96, "merged": 97,      //   each with its OWN stage map (stage ids are per-board arbitrary integers). The
 *                  "started": 95,                   //   card-move path resolves the destination board FROM THE CARD, by asking
 *                  "started_from_stages": [94],     //   board_id and then each of these with the board-scoped lookup; a card on none
 *                  "unpark_from_stages": [93]}      //   of them is REFUSED, never written to board_id. Absent ⇒ one declared board.
 *         }                                         //   The two optional lists are THAT board's own DL-160 / DL-194 sets, parsed by
 *                                                   //   the same rules as the top-level keys; the top-level sets never apply here
 *       }
 *     }
 *   }
 *
 * A mapping key is matched CASE-INSENSITIVELY (DL-293): GitHub `owner/repo` is, so
 * `mappingFor()` canonicalizes both sides through the same
 * {@see ExternalReferenceNormalizer} the kanban server uses for a
 * card's `source`. Two keys that name the SAME repo in different spellings are a config
 * error and FAIL CLOSED at load — one would otherwise shadow the other silently.
 *
 * identity_id is unioned into the global echo set so the resulting card_updated
 * webhook doesn't loop back (DL-018).
 */
final class WritebackConfig
{
    public const OUTCOMES = ['started', 'opened', 'merged', 'merged_to_main', 'closed_unmerged'];

    /**
     * The canonical repo => mapping index every lookup reads, built once here so
     * `mappingFor()` cannot answer "is this the same repo?" differently from the
     * kanban server (DL-293).
     *
     * @var array<string, WritebackMapping>
     */
    private readonly array $byCanonicalRepo;

    /** @var array<string, string> canonical repo => the spelling writeback.json used */
    private readonly array $configuredRepos;

    /**
     * @param  array<string, WritebackMapping>  $mappings  keyed by "owner/repo" AS SPELLED in
     *                                                     writeback.json. The key stays verbatim because the credential store's
     *                                                     `[git-credential-map]` IS case-sensitive ({@see GitHubTokenResolver::resolveFor}),
     *                                                     so a canonicalized key would resolve no per-repo token. Repo IDENTITY lives in
     *                                                     the canonical index instead — never index `$mappings` to answer "which mapping
     *                                                     is this repo's?", call {@see self::mappingFor} (DL-293).
     *
     * @throws ConfigException on a blank key, or on two keys that name the same repo
     */
    public function __construct(
        public readonly ?int $identityId,
        public readonly array $mappings,
        public readonly ?AlertChannel $alertChannel = null,
    ) {
        $refs = new ExternalReferenceNormalizer;
        $byCanonicalRepo = [];
        $configuredRepos = [];
        foreach ($mappings as $repo => $mapping) {
            $canonical = $refs->canonicalizeSource((string) $repo);
            if ($canonical === null) {
                throw new ConfigException('writeback.json: a mapping key is blank — every mapping must be keyed by its "owner/repo"');
            }
            // FAIL CLOSED (DL-293). Two spellings of one repo were two mappings before the
            // canonical index and would now collapse to whichever came last — and the loser
            // is invisible: the board it names simply never gets written. An operator who
            // wrote two must say which one they meant.
            if (isset($configuredRepos[$canonical])) {
                throw new ConfigException(
                    "writeback.json: mappings \"{$configuredRepos[$canonical]}\" and \"{$repo}\" are the same repo ({$canonical}) — "
                    .'GitHub owner/repo is case-insensitive, so one mapping would silently shadow the other; keep exactly one'
                );
            }
            $byCanonicalRepo[$canonical] = $mapping;
            $configuredRepos[$canonical] = (string) $repo;
        }
        $this->byCanonicalRepo = $byCanonicalRepo;
        $this->configuredRepos = $configuredRepos;
    }

    /**
     * Load the policy, or null when `writeback.json` is absent (writeback off).
     *
     * A file that is PRESENT and unreadable raises ConfigException, never null: null means
     * "writeback is off", and answering it for a permissions fault would silently disable
     * every card move on the receiver's dispatch path with nothing said (card#5789). The
     * outcome is what it always was — this path already threw, as an undocumented
     * `ErrorException` — so only the type and the diagnosis change.
     */
    public static function load(string $configDir): ?self
    {
        $path = rtrim($configDir, '/').'/writeback.json';
        try {
            $contents = FileContents::read($path, 'writeback.json');
        } catch (UnreadableFileException $e) {
            throw new ConfigException($e->getMessage(), previous: $e);
        }
        if ($contents === null) {
            return null;
        }

        $raw = json_decode($contents, true);
        if (! is_array($raw) || array_is_list($raw)) {
            throw new ConfigException("writeback.json at {$path} is not a valid JSON object");
        }

        $identityId = isset($raw['identity_id']) && is_numeric($raw['identity_id']) ? (int) $raw['identity_id'] : null;

        $mappings = [];
        $rawMappings = $raw['mappings'] ?? [];
        if (! is_array($rawMappings)) {
            throw new ConfigException('writeback.json: mappings must be an object keyed by "owner/repo"');
        }
        foreach ($rawMappings as $repo => $m) {
            if (! is_string($repo) || ! is_array($m)) {
                throw new ConfigException('writeback.json: each mapping key must be a repo string and its value an object');
            }
            if (! isset($m['board_id']) || ! is_numeric($m['board_id'])) {
                throw new ConfigException("writeback.json: mapping for {$repo} needs a numeric board_id");
            }
            $rawStages = $m['stages'] ?? [];
            if (! is_array($rawStages)) {
                throw new ConfigException("writeback.json: mapping for {$repo} stages must be an object keyed by outcome");
            }
            $stages = [];
            foreach ($rawStages as $outcome => $stageId) {
                if (! in_array($outcome, self::OUTCOMES, true)) {
                    throw new ConfigException("writeback.json: mapping for {$repo} has an unknown stage outcome '{$outcome}' (allowed: ".implode(', ', self::OUTCOMES).')');
                }
                if (! is_numeric($stageId)) {
                    throw new ConfigException("writeback.json: mapping for {$repo} stage '{$outcome}' must be a numeric workflow_stage_id");
                }
                $stages[$outcome] = (int) $stageId;
            }
            // Optional promote-from guard for the `started` outcome (DL-160) and its
            // auto-unpark set (DL-194): the handler refuses to advance a card whose current
            // stage is in neither, so re-creating/force-pushing an old branch can't drag an
            // already-In-Review/Shipped/Released card backward. Parsed — strictly, and
            // disjointness enforced — by ONE primitive shared with each `boards` entry
            // below (card#9850 / DL-404); its docblock owns the rules.
            [$startedFromStages, $unparkFromStages] = self::promoteFromSets($m, "mapping for {$repo}");
            // Optional install-specific hold-marker tags (DL-194) that WIDEN the unpark
            // alert set (catch a hold convention PinGuard doesn't recognize). Absent ⇒
            // [] (the fail-safe alerts on every non-benign unpark). An empty list is a
            // VALID declared state (unlike unpark_from_stages), so it is not rejected.
            $holdMarkerTags = [];
            if (array_key_exists('hold_marker_tags', $m) && $m['hold_marker_tags'] !== null) {
                if (! is_array($m['hold_marker_tags']) || ! array_is_list($m['hold_marker_tags'])) {
                    throw new ConfigException("writeback.json: mapping for {$repo} hold_marker_tags must be a list of tag strings");
                }
                foreach ($m['hold_marker_tags'] as $tag) {
                    if (! is_string($tag) || $tag === '') {
                        throw new ConfigException("writeback.json: mapping for {$repo} hold_marker_tags must contain only non-empty tag strings");
                    }
                    $holdMarkerTags[] = $tag;
                }
            }
            // Optional benign automated-draft `block_reason` sentinel (DL-194). Parsed
            // strictly: a PRESENT value must be a non-empty string — an empty string
            // would collapse the benign-draft/human-hold distinction and silently
            // disable draft-park suppression (a noise regression). Absent ⇒ null ⇒ the
            // handler resolves the KanbanBlockReasonHandler::MARKER default.
            $draftBlockReason = null;
            if (array_key_exists('draft_block_reason', $m) && $m['draft_block_reason'] !== null) {
                if (! is_string($m['draft_block_reason']) || $m['draft_block_reason'] === '') {
                    throw new ConfigException("writeback.json: mapping for {$repo} draft_block_reason must be a non-empty string");
                }
                $draftBlockReason = $m['draft_block_reason'];
            }
            // Opt-in id-tag template (#75 / card-4485): when set, KanbanDependabotCardHandler
            // stamps a rendered `id:` provenance tag on each dependabot card it creates, so a
            // tag-keyed Shipped→Released promoter can find them (the bridge otherwise mints
            // dependabot cards without the id: tag its impl-created siblings carry). Free-form
            // per-tenant grammar (sola: `id:DEV-pr-{n}`; AIMLA: `id:dep:{repo}#{n}`); placeholders
            // {n}=pr_number, {repo}=repo NAME. Absent/null ⇒ no tag (inert, back-compat).
            $cardIdTagTemplate = null;
            if (array_key_exists('card_id_tag_template', $m) && $m['card_id_tag_template'] !== null) {
                if (! is_string($m['card_id_tag_template']) || $m['card_id_tag_template'] === '') {
                    throw new ConfigException("writeback.json: mapping for {$repo} card_id_tag_template must be a non-empty string");
                }
                $cardIdTagTemplate = $m['card_id_tag_template'];
            }
            // Opt-in promote-on-release (DL-207). Plain bool, default false — parsed like
            // draft_overlay/revive_on_reopen, so a promote_on_release-absent config is
            // byte-identical. The leg REUSES stages.merged (Shipped source) + stages.merged_to_main
            // (Released target), so BOTH are required when it is on: without them the scan has no
            // source or target stage and would silently never move a card. Fail LOUD at load (the
            // DL-160/198 fail-closed precedent) rather than no-op quietly at dispatch.
            $promoteOnRelease = ($m['promote_on_release'] ?? false) === true;
            if ($promoteOnRelease && (! isset($stages['merged']) || ! isset($stages['merged_to_main']))) {
                throw new ConfigException("writeback.json: mapping for {$repo} sets promote_on_release but is missing stages.merged and/or stages.merged_to_main — the promote leg reads cards at the Shipped stage (stages.merged) and moves them to the Released stage (stages.merged_to_main); set both (or remove promote_on_release)");
            }
            $createDependabotCards = ($m['create_dependabot_cards'] ?? false) === true;
            // Opt-in draft → block_reason overlay (DL-193). Plain bool, default false —
            // parsed exactly like create_dependabot_cards (a non-`true` value, absent or
            // otherwise, disables it), so a draft_overlay-absent config is byte-identical
            // to today. NOT a stage-mapped outcome, so WritebackConfig::OUTCOMES is unchanged.
            $draftOverlay = ($m['draft_overlay'] ?? false) === true;
            // Opt-in Won't-Do-revival (DL-195). Plain bool, default false — parsed exactly
            // like draft_overlay/create_dependabot_cards, so a revive_on_reopen-absent config
            // is byte-identical to today. NOT a stage-mapped outcome (the `reopened` move
            // outcome reuses `stages.opened`), so WritebackConfig::OUTCOMES is unchanged.
            $reviveOnReopen = ($m['revive_on_reopen'] ?? false) === true;
            // Optional lane for CREATED cards (DL-027). Strict like board_id/stages —
            // a non-numeric swimlane_id THROWS rather than silently dropping to null
            // (which would land cards in the default lane with no error, the fail-quiet
            // trap DL-026 fought). Absent ⇒ null ⇒ POST omits swimlane_id (today's behavior).
            $swimlaneId = null;
            if (array_key_exists('swimlane_id', $m) && $m['swimlane_id'] !== null) {
                if (! is_numeric($m['swimlane_id'])) {
                    throw new ConfigException("writeback.json: mapping for {$repo} swimlane_id must be a numeric swimlane id");
                }
                $swimlaneId = (int) $m['swimlane_id'];
            }
            // Opt-in coordination-issue → card create (DL-198). Plain bool, default
            // false — parsed exactly like create_dependabot_cards, so a
            // create_coord_cards-absent config is byte-identical to today.
            $createCoordCards = ($m['create_coord_cards'] ?? false) === true;
            // The stage a created coord card lands in (DL-198). Strict-numeric like
            // swimlane_id, and REQUIRED-when-create_coord_cards: a create with no
            // stage can't POST, so an absent stage while create_coord_cards is on
            // must fail LOUD at load (fail-closed), not silently no-op at dispatch.
            $coordCardStageId = null;
            if (array_key_exists('coord_card_stage_id', $m) && $m['coord_card_stage_id'] !== null) {
                if (! is_numeric($m['coord_card_stage_id'])) {
                    throw new ConfigException("writeback.json: mapping for {$repo} coord_card_stage_id must be a numeric workflow_stage_id");
                }
                $coordCardStageId = (int) $m['coord_card_stage_id'];
            }
            if ($createCoordCards && $coordCardStageId === null) {
                throw new ConfigException("writeback.json: mapping for {$repo} sets create_coord_cards but no coord_card_stage_id — a coord-card create has no stage to POST to; set coord_card_stage_id (or remove create_coord_cards)");
            }
            // The terminal a coord card moves to when its issue closes (DL-200). Strict-numeric.
            // Its PRESENCE is also the "operator configured the move leg" signal for the fleet
            // default below — the key has no other consumer. Under an EXPLICIT move_coord_cards:true
            // an absent terminal is fail-closed at load (the guard after the resolution): a move
            // with no terminal has nowhere to PATCH to.
            $coordCardTerminalStageId = null;
            if (array_key_exists('coord_card_terminal_stage_id', $m) && $m['coord_card_terminal_stage_id'] !== null) {
                if (! is_numeric($m['coord_card_terminal_stage_id'])) {
                    throw new ConfigException("writeback.json: mapping for {$repo} coord_card_terminal_stage_id must be a numeric workflow_stage_id");
                }
                $coordCardTerminalStageId = (int) $m['coord_card_terminal_stage_id'];
            }
            // Coordination-issue → card MOVE/revive (DL-200), a guarded FLEET DEFAULT (DL-204, #4357).
            // Resolved separately from create_coord_cards (roundtable #18 "opt-in first") — a
            // move-on/create-off mapping is coherent, so this must NOT ride createCoordCards.
            // EXPLICIT move_coord_cards is honored exactly (opt-in still fail-closed on an incomplete
            // config below; opt-out still silent-off). When the key is ABSENT the leg defaults ON
            // where the move config is complete (terminal present) and INERT where it is not — so an
            // install that never configured a terminal upgrades byte-identically, while one whose
            // per-board stage ids are already present activates without also setting the flag. This
            // governs only the handler-side gate; the classifier's coord-card-move family is a
            // separate opt-in, so the leg fires only where BOTH are on — bridge:check nudges an
            // install that enabled the family but left this leg inert (the terminal absent). A
            // PARTIAL default-on config (terminal present, revive stage missing/equal) is made LOUD
            // by the guards below, never a silent no-op.
            if (array_key_exists('move_coord_cards', $m) && $m['move_coord_cards'] !== null) {
                $moveCoordCards = $m['move_coord_cards'] === true;
            } else {
                $moveCoordCards = $coordCardTerminalStageId !== null;
            }
            if ($moveCoordCards && $coordCardTerminalStageId === null) {
                throw new ConfigException("writeback.json: mapping for {$repo} sets move_coord_cards but no coord_card_terminal_stage_id — a coord-card close has no terminal stage to move to; set coord_card_terminal_stage_id (or remove move_coord_cards)");
            }
            // coord_card_stage_id is the REVIVE target under move_coord_cards (the stage a
            // reopened card returns to — the same stage a fresh card lands in, mirroring
            // DL-195's "revive reuses stages.opened"). Absent ⇒ the leg half-works: closes
            // land, reopens silently no-op. Fail closed.
            if ($moveCoordCards && $coordCardStageId === null) {
                throw new ConfigException("writeback.json: mapping for {$repo} has coord_card_terminal_stage_id set (so the move leg is on — explicitly via move_coord_cards or by the DL-204 default) but no coord_card_stage_id — a reopened coord card has no stage to revive to; set coord_card_stage_id, or remove coord_card_terminal_stage_id to disable the move leg");
            }
            // Disjointness, fail-closed (the DL-194 unpark_from_stages precedent): an equal
            // terminal and create/revive stage collapses both transitions onto one stage —
            // close→terminal and reopen→revive become indistinguishable no-ops.
            if ($coordCardTerminalStageId !== null && $coordCardTerminalStageId === $coordCardStageId) {
                throw new ConfigException("writeback.json: mapping for {$repo} coord_card_terminal_stage_id must differ from coord_card_stage_id — a coord card cannot conclude into the same stage it is created/revived in");
            }
            // The board's PRIORITY-LANE stage ids (card#6371 / DL-286), keyed by the lane an
            // issue's `stage:*` label declares. Present ⇒ the create path derives the stage
            // from the label instead of pinning every coord card to coord_card_stage_id (which
            // the reconcile then preserves and the consumer's writeback propagates back onto
            // the label — the rewrite this closes). Absent ⇒ null ⇒ byte-identical DL-198.
            //
            // Fail-closed on every partial shape, the DL-160/198 precedent: an unknown lane key
            // is a typo that would silently never match (the operator would believe a lane is
            // mapped when nothing reads it), and a map without the DEFAULT_LANE has no target
            // for either fallback — the undeclared issue AND the declared-but-unmapped lane.
            // An empty map is the same fail-quiet as an empty started_from_stages: it disables
            // the feature while looking configured, so omit the key instead.
            $coordCardLaneStageIds = null;
            if (array_key_exists('coord_card_lane_stage_ids', $m) && $m['coord_card_lane_stage_ids'] !== null) {
                $rawLanes = $m['coord_card_lane_stage_ids'];
                // `array_is_list` also rejects the EMPTY map `{}` (which decodes to `[]`, a
                // list) — deliberately not a separate guard: an empty map silently disables
                // lane derivation on every coord-card write while looking configured, and it
                // is caught here.
                if (! is_array($rawLanes) || array_is_list($rawLanes)) {
                    throw new ConfigException("writeback.json: mapping for {$repo} coord_card_lane_stage_ids must be a non-empty object keyed by lane (".implode(', ', CoordLaneStages::LANES).') — omit the key to disable the lane-derived stages');
                }
                $coordCardLaneStageIds = [];
                foreach ($rawLanes as $lane => $stageId) {
                    if (! is_string($lane) || ! in_array($lane, CoordLaneStages::LANES, true)) {
                        throw new ConfigException("writeback.json: mapping for {$repo} coord_card_lane_stage_ids has an unknown lane '".(is_string($lane) ? $lane : gettype($lane))."' (allowed: ".implode(', ', CoordLaneStages::LANES).')');
                    }
                    if (! is_numeric($stageId)) {
                        throw new ConfigException("writeback.json: mapping for {$repo} coord_card_lane_stage_ids lane '{$lane}' must be a numeric workflow_stage_id");
                    }
                    // Disjointness, same class as the terminal-vs-create guard above and
                    // fail-closed for the same reason: a lane pointed at the TERMINAL puts
                    // every issue declaring that lane into the concluded stage, where the move
                    // leg then reads it as already-terminal and its close is a no-op. Stated
                    // over PLACEMENT rather than over the create leg (DL-294): on a
                    // move-on/create-off mapping the write that lands there is the revive.
                    if ($coordCardTerminalStageId !== null && (int) $stageId === $coordCardTerminalStageId) {
                        throw new ConfigException("writeback.json: mapping for {$repo} coord_card_lane_stage_ids lane '{$lane}' must differ from coord_card_terminal_stage_id — a coord card cannot be placed into the stage it concludes in");
                    }
                    // Two lanes on one stage is not a partial lane model, it is a WRONG one: the
                    // placement resolves to a stage that no longer says which lane it meant, and
                    // the consumer's board→issue writeback then relabels the issue with whichever
                    // lane that stage maps to — the same silent priority rewrite this key exists
                    // to stop. Reported with both lane names, since either one may be the typo.
                    $collision = array_search((int) $stageId, $coordCardLaneStageIds, true);
                    if (is_string($collision)) {
                        throw new ConfigException("writeback.json: mapping for {$repo} coord_card_lane_stage_ids maps lanes '{$collision}' and '{$lane}' to the same stage id ".(int) $stageId.' — each lane needs its own stage, or the placement cannot express the priority the label declares');
                    }
                    $coordCardLaneStageIds[$lane] = (int) $stageId;
                }
                if (! isset($coordCardLaneStageIds[CoordLaneStages::DEFAULT_LANE])) {
                    throw new ConfigException("writeback.json: mapping for {$repo} coord_card_lane_stage_ids must carry the '".CoordLaneStages::DEFAULT_LANE."' lane — it is the stage an issue declaring no stage:* label lands in, and the fallback for a declared lane this map does not carry");
                }
                // INERTNESS, and nothing narrower (DL-294, card#7126). Three writes read
                // these ids since card#6393 — create, revive, relane — and each belongs to
                // one of the two coord-card families: create to `create_coord_cards`, both
                // re-placing legs to `move_coord_cards`. So EITHER family is sufficient
                // reason to require them, exactly as `coord_card_stage_id` is already
                // required by either (the create leg's landing stage, the move leg's revive
                // target). With neither on, no leg here reads the map and it is configured
                // scenery — the fail-quiet shape every other stage key is strict about.
                //
                // ⛔ This guard read `! $createCoordCards` until DL-294, on the stated
                // ground that the re-placing legs "only re-place an already-placed card".
                // That was FALSE from card#6393 onward: both legs derive their destination
                // through CoordCardLanePlacement, and both reach cards this mapping never
                // created (they correlate by the `id:<sid>` tag the consumer's reconcile
                // writes too). It made the documented move-on/create-off shape unloadable
                // with a lane model, and the operator's only route to a lane-aware revive
                // was enabling a create leg that changes which mover creates cards there.
                if (! $createCoordCards && ! $moveCoordCards) {
                    throw new ConfigException("writeback.json: mapping for {$repo} sets coord_card_lane_stage_ids but neither create_coord_cards nor move_coord_cards — the lane ids are read only by the coord-card writes: the create leg places a NEW card in the lane its `stage:*` label declares, and the move leg's revive (plus the opt-in coord-card-relane family) RE-places an existing one, including a card the consumer's reconcile created. With neither family on, nothing reads this map; set create_coord_cards and/or move_coord_cards (or remove coord_card_lane_stage_ids)");
                }
            }
            // Which coordination issues get carded (#4553). Absent ⇒ 'prefixed' (byte-identical
            // DL-198: only recognized-prefix issues, tag-keyed). 'all' also cards non-prefixed
            // issues by the github_issue by-ref key. Fail-closed on an unrecognized value: a typo'd
            // population must not silently degrade to prefixed (an operator who wrote 'everything'
            // would believe non-prefixed issues are carded when they are not). Governs only the
            // coord-card create/move families; the board-side issue_number registration + the
            // reconcile-backstop coherence are bridge:check preflights (they need a live board read).
            $issuePopulation = WritebackMapping::POPULATION_PREFIXED;
            if (array_key_exists('issue_population', $m) && $m['issue_population'] !== null) {
                $allowed = [WritebackMapping::POPULATION_PREFIXED, WritebackMapping::POPULATION_ALL];
                if (! is_string($m['issue_population']) || ! in_array($m['issue_population'], $allowed, true)) {
                    throw new ConfigException("writeback.json: mapping for {$repo} issue_population must be one of: ".implode(', ', $allowed));
                }
                $issuePopulation = $m['issue_population'];
            }
            // Opt-in MULTI-BOARD resolution (card#9850 / DL-404). A coordination repo's pull
            // requests cite cards on SEVERAL boards, and one repo → one `board_id` cannot
            // express the right destination: the move went to the mapped board (or nowhere)
            // and the sprint card the branch cited never moved. This key names the OTHER
            // boards this repo's PRs may cite, each with its own stage map, and the card-move
            // path resolves the destination from the CARD by asking each declared board in
            // turn with the SAME board-scoped lookup card#8375 already uses.
            //
            // ADDITIVE, never a replacement: `board_id` + `stages` keep their exact meaning
            // and stay the FIRST declared board, so every mapping written before this key
            // existed loads and behaves identically, except the reconcile skip line
            // docs/writeback.md § Optional: a repo whose PRs cite cards on SEVERAL boards names. Fail-closed on every partial shape (the
            // DL-160/198/286 precedent) — a mis-typed board or an empty stage map here would
            // silently never match, and "silently never matches" is the defect being fixed.
            $boards = null;
            if (array_key_exists('boards', $m) && $m['boards'] !== null) {
                $rawBoards = $m['boards'];
                // `array_is_list` also rejects the EMPTY object `{}` (which decodes to `[]`):
                // an empty map disables the multi-board path while looking configured, the
                // same fail-quiet shape `coord_card_lane_stage_ids` is strict about.
                if (! is_array($rawBoards) || $rawBoards === [] || array_is_list($rawBoards)) {
                    throw new ConfigException("writeback.json: mapping for {$repo} boards must be a non-empty object keyed by board id, each value an object of outcome => workflow_stage_id (plus that board's own optional started_from_stages / unpark_from_stages lists) — omit the key to keep this repo on its single mapped board");
                }
                $boards = [];
                foreach ($rawBoards as $otherBoard => $otherStages) {
                    if (! is_numeric($otherBoard) || (int) $otherBoard <= 0) {
                        throw new ConfigException("writeback.json: mapping for {$repo} boards has a non-numeric board key '".(is_string($otherBoard) ? $otherBoard : gettype($otherBoard))."' — each key is a kanban board id");
                    }
                    // The mapped board is ALREADY declared (it is `board_id`, and it is probed
                    // first), so re-declaring it here gives one board two stage maps that
                    // nothing reconciles. Fail closed and make the operator say which they
                    // meant — the DL-293 duplicate-key precedent.
                    if ((int) $otherBoard === (int) $m['board_id']) {
                        throw new ConfigException("writeback.json: mapping for {$repo} boards re-declares board_id ".(int) $m['board_id'].' — the mapped board is already the first declared board and `stages` is its stage map; list only the OTHER boards this repo cites cards on');
                    }
                    $noStageMap = "writeback.json: mapping for {$repo} boards board {$otherBoard} needs a non-empty stages object — stage ids are per-board arbitrary integers, so a declared board with no stage map of its own is a destination no move could ever be written to";
                    if (! is_array($otherStages)) {
                        throw new ConfigException($noStageMap);
                    }
                    // The board's OWN promote-from / unpark sets (r1 of card#9850). They are
                    // stage ids, and stage ids are a GLOBAL auto-increment — so the mapped
                    // board's sets can never contain a stage of this board, and a `started`
                    // move onto it is authorized only by a set naming THIS board's stages.
                    // Absent ⇒ null ⇒ this board refuses `started` (the DL-160 fail-closed
                    // default), never inherits the mapped board's set.
                    [$boardStartedFrom, $boardUnparkFrom] = self::promoteFromSets($otherStages, "mapping for {$repo} boards board {$otherBoard}");
                    unset($otherStages['started_from_stages'], $otherStages['unpark_from_stages']);
                    // Checked AFTER the two lists are lifted out, so an entry carrying a
                    // promote-from set and no outcome is refused like an empty one.
                    if ($otherStages === []) {
                        throw new ConfigException($noStageMap);
                    }
                    $parsed = [];
                    foreach ($otherStages as $outcome => $stageId) {
                        if (! in_array($outcome, self::OUTCOMES, true)) {
                            throw new ConfigException("writeback.json: mapping for {$repo} boards board {$otherBoard} has an unknown stage outcome '".(is_string($outcome) ? $outcome : gettype($outcome))."' (allowed: ".implode(', ', self::OUTCOMES).')');
                        }
                        if (! is_numeric($stageId)) {
                            throw new ConfigException("writeback.json: mapping for {$repo} boards board {$otherBoard} stage '{$outcome}' must be a numeric workflow_stage_id");
                        }
                        $parsed[$outcome] = (int) $stageId;
                    }
                    $boards[(int) $otherBoard] = [
                        'stages' => $parsed,
                        'started_from_stages' => $boardStartedFrom,
                        'unpark_from_stages' => $boardUnparkFrom,
                    ];
                }
            }
            // Optional per-repo token FILE (DL-456), ahead of the coord credential store and the
            // single file. A PATH, never a token. ABSOLUTE only: relative, it would resolve against
            // the checkout under the CLI and `public/` under FPM, and `~` against whichever user's
            // HOME the process has — two files under one setting. An unusable value is recorded on
            // the mapping rather than thrown: it refuses this repo's GitHub token only
            // ({@see GitHubTokenResolver}), and nothing else in the file reads it.
            $writeTokenPath = null;
            $writeTokenPathRefusal = null;
            if (array_key_exists('write_token_path', $m) && $m['write_token_path'] !== null) {
                if (! is_string($m['write_token_path']) || (! str_starts_with($m['write_token_path'], '/') && ! str_starts_with($m['write_token_path'], '~/'))) {
                    $writeTokenPathRefusal = "writeback.json: mapping for {$repo} write_token_path must be an absolute path or start with ~/ (not ~user/), naming a token file (chmod 600) — a path, never the token itself";
                } else {
                    $writeTokenPath = $m['write_token_path'];
                }
            }
            $mappings[$repo] = new WritebackMapping((int) $m['board_id'], $stages, $createDependabotCards, $swimlaneId, $startedFromStages, $draftOverlay, $unparkFromStages, $holdMarkerTags, $draftBlockReason, $reviveOnReopen, $createCoordCards, $coordCardStageId, $moveCoordCards, $coordCardTerminalStageId, $cardIdTagTemplate, $promoteOnRelease, $issuePopulation, $coordCardLaneStageIds, $boards, $writeTokenPath, $writeTokenPathRefusal);
        }

        return new self($identityId, $mappings, self::parseAlertChannel($raw));
    }

    /**
     * Resolve the policy from the default config dir (`bridge.config_dir`), or
     * null when the config dir is unset OR `writeback.json` is absent (writeback
     * off). Folds the `config('bridge.config_dir')` → `load()` resolve that every
     * event-time caller (handlers + writeback classifiers) repeats; each caller
     * keeps its own fail branch — a `ConfigException` from a malformed file still
     * propagates for the caller to log/no-op/alert as it already does.
     */
    public static function loadDefault(): ?self
    {
        $configDir = (string) config('bridge.config_dir');

        return $configDir !== '' ? self::load($configDir) : null;
    }

    /**
     * The `started` move's two source sets — `started_from_stages` (DL-160) and
     * `unpark_from_stages` (DL-194) — parsed out of $m, which is a repo mapping or one of its
     * `boards` entries (card#9850 / DL-404): the ONE primitive for both, so a declared board's
     * sets fail closed on exactly the rules the mapped board's do. $where is the message
     * subject (`mapping for owner/repo` / `mapping for owner/repo boards board 13`).
     *
     * `started_from_stages`: the workflow_stage_ids a branch-create `started` move may promote
     * a card FROM (the board's Backlog/Prioritized stages). `unpark_from_stages`: the ids it
     * promotes a card from even when the card is PINNED (the DL-178 reversal, scoped to these
     * stages). Each is strict — a present non-list, an empty list, or a non-numeric element
     * THROWS rather than silently disabling the guard — and absent ⇒ null (no promote-from set
     * ⇒ the handler refuses `started`; no unpark set ⇒ DL-178 byte-identical). A stage cannot
     * be both refuse-if-pinned and move-if-pinned, so any overlap throws too.
     *
     * @param  array<array-key, mixed>  $m
     * @return array{0: ?list<int>, 1: ?list<int>}
     */
    private static function promoteFromSets(array $m, string $where): array
    {
        $sets = [];
        foreach ([
            'started_from_stages' => 'an empty list silently disables the `started` move',
            'unpark_from_stages' => 'an empty list silently disables auto-unpark',
        ] as $key => $emptyMeans) {
            $sets[$key] = null;
            if (! array_key_exists($key, $m) || $m[$key] === null) {
                continue;
            }
            if (! is_array($m[$key]) || ! array_is_list($m[$key])) {
                throw new ConfigException("writeback.json: {$where} {$key} must be a list of workflow_stage_ids");
            }
            if ($m[$key] === []) {
                throw new ConfigException("writeback.json: {$where} {$key} must be non-empty ({$emptyMeans}; omit the key to disable instead)");
            }
            $ids = [];
            foreach ($m[$key] as $sid) {
                if (! is_numeric($sid)) {
                    throw new ConfigException("writeback.json: {$where} {$key} must contain only numeric workflow_stage_ids");
                }
                $ids[] = (int) $sid;
            }
            $sets[$key] = $ids;
        }
        if ($sets['started_from_stages'] !== null && $sets['unpark_from_stages'] !== null) {
            $overlap = array_values(array_intersect($sets['started_from_stages'], $sets['unpark_from_stages']));
            if ($overlap !== []) {
                throw new ConfigException("writeback.json: {$where} stage id(s) ".implode(', ', $overlap).' appear in BOTH started_from_stages and unpark_from_stages — a stage cannot be both refuse-if-pinned (started_from_stages) and move-if-pinned (unpark_from_stages)');
            }
        }

        return [$sets['started_from_stages'], $sets['unpark_from_stages']];
    }

    /**
     * Parse the optional top-level `alert_channel` (FR-4). Deliberately NOT
     * fail-closed like the mappings above: a malformed alert_channel must not
     * disable the whole writeback (every card move would go dark for an opt-in
     * diagnostic). A non-object / absent value ⇒ null ⇒ log-only. A mutually-
     * exclusive socket/url violation (both or neither) is carried through as-is
     * and surfaced by `bridge:check` (warn) / a caught runtime push failure —
     * the notifier rejects an invalid channel before sending.
     *
     * @param  array<string, mixed>  $raw
     */
    private static function parseAlertChannel(array $raw): ?AlertChannel
    {
        $ac = $raw['alert_channel'] ?? null;
        if (! is_array($ac)) {
            return null;
        }
        $socket = is_string($ac['socket'] ?? null) && $ac['socket'] !== '' ? $ac['socket'] : null;
        if ($socket !== null) {
            try {
                // Mirror DL-039 channel.socket expansion (AgentConfig), applied at LOAD so the
                // resolved path flows to BOTH the runtime push and bridge:check's parent-dir probe.
                $socket = PathHelper::expandRuntimeTokens($socket);
            } catch (ConfigException) {
                // DL-171 fail-OPEN invariant: a malformed alert_channel must only WARN, never fail
                // the whole writeback closed (every card move would go dark over an opt-in
                // diagnostic). channel.socket lets this throw (fail-closed); alert_channel must not.
                // Keep the unexpanded value → SocketPath::isValid rejects it → bridge:check warns +
                // the runtime push is caught (log-only), exactly like any other invalid alert_channel.
            }
        }
        $url = is_string($ac['url'] ?? null) && $ac['url'] !== '' ? $ac['url'] : null;
        $auth = $ac['auth'] ?? null;
        $tokenPath = is_array($auth) && is_string($auth['token_path'] ?? null) && $auth['token_path'] !== ''
            ? $auth['token_path']
            : null;

        return new AlertChannel($socket, $url, $tokenPath);
    }

    /**
     * The mapping for a repo, matched CASE-INSENSITIVELY through the same
     * canonicalization the kanban server applies to a card's `source` (DL-293).
     *
     * GitHub `owner/repo` is case-insensitive, and both sides of this compare are
     * operator-written: the writeback.json key, and — via the payload's
     * `repository.full_name` → `scope_id` — the owner's registered display casing.
     * A raw key lookup made those two spellings a silent no-match: every caller reads
     * null as "this repo is not tracked" and returns — the handlers on a `Log::info`, the
     * classifiers with no log at all — so a misconfigured install and a deliberately
     * untracked repo were the same output.
     */
    public function mappingFor(string $repo): ?WritebackMapping
    {
        $canonical = (new ExternalReferenceNormalizer)->canonicalizeSource($repo);

        return $canonical === null ? null : ($this->byCanonicalRepo[$canonical] ?? null);
    }

    /**
     * The spelling writeback.json used for a repo, whatever spelling you ask with, or
     * null when the repo is not mapped.
     *
     * The raw key is not interchangeable with the canonical one: it is what resolves a
     * per-repo credential from the store's case-sensitive `[git-credential-map]`, and it
     * is what an operator can find in their own config file. So a consumer that matched
     * a repo case-insensitively must come back through here before probing or printing.
     */
    public function configuredRepoFor(string $repo): ?string
    {
        $canonical = (new ExternalReferenceNormalizer)->canonicalizeSource($repo);

        return $canonical === null ? null : ($this->configuredRepos[$canonical] ?? null);
    }

    /**
     * Whether more than one repo mapping targets the given board — by `board_id` or by
     * `boards` (see below). Repo-qualified correlation (DL-167) exists to disambiguate
     * DL/PR-number collisions across repos SHARING a board; on a 1:1 board the qualifier
     * protects nothing and a strict kanban `source` filter would exclude cards whose
     * derived refs carry no source (every operator-stamped `dl_number`/`pr_number` card —
     * DL-174).
     *
     * ⛔ A mapping counts against every board it DECLARES, not only its `board_id`
     * (card#9850 r3): a repo whose `boards` names this board narrows its PRs onto it and
     * stamps its DL/PR refs onto cards here, so a colliding DL number is exactly as
     * ambiguous as between two repos mapped to it. Counting `board_id` alone let another
     * repo's unqualified lookup resolve that repo's card. A mapping with no `boards` declares
     * `[board_id]`, so every single-board install counts exactly as before.
     */
    public function boardIsShared(int $boardId): bool
    {
        $n = 0;
        foreach ($this->mappings as $mapping) {
            if (in_array($boardId, $mapping->declaredBoardIds(), true) && ++$n > 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every mapping that declares this board, NARROWED onto it ({@see WritebackMapping::perDeclaredBoard})
     * so each carries that board's own stage map — the board-keyed read a board-tools seat needs,
     * since it knows `board_tools.board_id` and no repo (card#10869: which of its columns the
     * writeback treats as finished).
     *
     * @return list<WritebackMapping>
     */
    public function mappingsOnBoard(int $boardId): array
    {
        $onBoard = [];
        foreach ($this->mappings as $mapping) {
            foreach ($mapping->perDeclaredBoard() as $narrowed) {
                if ($narrowed->boardId === $boardId) {
                    $onBoard[] = $narrowed;
                }
            }
        }

        return $onBoard;
    }

    /**
     * Every install-declared hold-marker tag (DL-194) in force on a BOARD, deduped,
     * first-seen order — the board-keyed read of a repo-keyed key.
     *
     * `hold_marker_tags` is declared per repo MAPPING, but what it names is a property
     * of the CARDS on the board that mapping targets: it is the install's own hold
     * convention, the thing `no-automove` is the built-in of. Several repo mappings can
     * name one board (which is why this dedups, exactly as the standup's Now-lane map
     * does), and a consumer that knows only a board id — a board-tools seat knows
     * `board_tools.board_id` and no repo at all — has no other route to the set.
     *
     * ⛔ THIS IS NOT A PIN PREDICATE. It answers WHICH TAGS THIS INSTALL CALLS A HOLD on
     * this board, not whether a given card is held: {@see PinGuard::isPinned} owns that
     * question, and {@see KanbanMoveCardHandler} owns what an unpark alert does with the
     * answer. The board-tools correction path consumes it for a third purpose again — to
     * know which tags on a card are somebody ELSE'S control and must survive a wholesale
     * tag replace.
     *
     * A mapping contributes its tags to every board it DECLARES (card#9850 r3), exactly as
     * {@see boardIsShared} counts it: a repo whose `boards` names this board writes to cards
     * here, so its hold convention protects them here too. The set is the union.
     *
     * @return list<string>
     */
    public function holdMarkerTagsForBoard(int $boardId): array
    {
        $tags = [];
        foreach ($this->mappings as $mapping) {
            if (! in_array($boardId, $mapping->declaredBoardIds(), true)) {
                continue;
            }
            foreach ($mapping->holdMarkerTags as $tag) {
                if (! in_array($tag, $tags, true)) {
                    $tags[] = $tag;
                }
            }
        }

        return $tags;
    }
}
