<?php

namespace App\Bridge\Writeback;

use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Exceptions\UnreadableFileException;
use App\Bridge\Support\ExternalReferenceNormalizer;
use App\Bridge\Support\FileContents;
use App\Bridge\Support\PathHelper;

/**
 * The bridge's writeback policy, read from `<config_dir>/writeback.json`. It is policy of one
 * install, so it lives in the config dir and not in the repo-tracked `config/bridge.php`. Without the
 * file, writeback is off (`load()` returns null).
 *
 * A malformed file throws: a half-configured writeback must not move cards to the wrong place. Three
 * keys never refuse the file, because none of them decides where a card goes:
 *  - `write_token_path`: a bad one blocks only that repo's GitHub token
 *    ({@see WritebackMapping::$writeTokenPathRefusal});
 *  - `alert_channel`: one that is not an object is null, and one that cannot be used is kept as
 *    written for `bridge:check` to report;
 *  - `identity_id`: one that is not numeric is null, as if it were absent.
 *
 * Shape:
 *   {
 *     "identity_id": 4242,                       // the kanban user_id the writeback acts as
 *     "alert_channel": {"socket": "/abs/path"},  // optional — loud per-event signal on a permanent move-failure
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
 *         "card_id_tag_template": "id:DEV-pr-{n}",  // optional — id: tag stamped on created dependabot cards; {n}/{pr_number}, {repo}
 *         "create_coord_cards": false,             // optional (DL-198) — real-time coord-issue → card create
 *         "coord_card_stage_id": 21,               // required-when-create_coord_cards/move_coord_cards — stage a new coord card lands in, and the revive target (both lane-derived where coord_card_lane_stage_ids is set)
 *         "coord_card_lane_stage_ids": {"now": 13, "next": 14, "later": 15, "maybe": 16},
 *                                                  // optional — the board's priority-lane stage ids; a lane-model-governed
 *                                                  // coord card is created, revived and re-laned in the stage
 *                                                  // its `stage:*` label declares, `later` when it declares none. Must carry `later`; each
 *                                                  // id distinct and none equal to coord_card_terminal_stage_id. Absent ⇒ every coord card
 *                                                  // lands in coord_card_stage_id
 *         "issue_population": "prefixed",          // optional — which coordination issues get a card: "prefixed" (the default: only those whose title has a known [PREFIX]) or "all"
 *         "move_coord_cards": false,               // DL-200; guarded fleet default (DL-204): absent ⇒ on where coord_card_terminal_stage_id present, inert where absent
 *         "coord_card_terminal_stage_id": 99,      // required-when-move_coord_cards — terminal a closed coord card moves to (MUST differ from coord_card_stage_id)
 *         "swimlane_id": 31,                        // optional — lane for CREATED cards (DL-027)
 *         "draft_overlay": false,                   // optional (DL-193) — mirror PR draft state to block_reason
 *         "promote_on_release": false,              // optional (DL-207) — on a release merge to main, promote Shipped cards now on main to Released (needs stages.merged + stages.merged_to_main)
 *         "write_token_path": "/abs/path/token",    // optional (DL-456) — this repo's GitHub token FILE, ahead of the coord credential store and the single file (a path, never the token); absolute or `~/…`, expanded when the token is resolved
 *         "boards": {                               // optional (DL-404) — the OTHER boards this repo's PRs cite cards on,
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
            // Otherwise the last of the two would win, and the board the other one names would
            // never be written, with nothing said.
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
     * A file that is present and cannot be read throws: null would switch every card move off and
     * tell nobody.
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
            $mappings[$repo] = WritebackMappingParser::parse($repo, $m);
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
     * Parse the optional top-level `alert_channel`. Deliberately NOT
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
                // The same expansion as channel.socket (AgentConfig), done at load so that the push
                // and bridge:check's parent-dir probe both use the resolved path.
                $socket = PathHelper::expandRuntimeTokens($socket);
            } catch (ConfigException) {
                // Unlike channel.socket, which lets this throw. The unexpanded value is kept:
                // SocketPath::isValid rejects it, so bridge:check warns and the push only logs.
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
     * GitHub `owner/repo` is case-insensitive, and the two sides of this compare can be spelled
     * differently: the writeback.json key by the operator, the payload's `repository.full_name`
     * by the repo's owner. Callers read null as "this repo is not tracked" and return with at
     * most a `Log::info`, so a miss on case alone would look like a repo nobody mapped.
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
     * `boards`. Repo-qualified correlation (DL-167) exists to disambiguate
     * DL/PR-number collisions across repos SHARING a board; on a 1:1 board the qualifier
     * protects nothing and a strict kanban `source` filter would exclude cards whose
     * derived refs carry no source (every operator-stamped `dl_number`/`pr_number` card —
     * DL-174).
     *
     * ⛔ A mapping counts against every board it DECLARES, not only its `board_id`: a repo whose
     * `boards` names this board stamps its DL/PR refs onto cards here, so a colliding DL number is
     * as ambiguous as between two repos mapped to it. Counting `board_id` alone would let another
     * repo's unqualified lookup resolve that repo's card.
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
     * since it knows `board_tools.board_id` and no repo.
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
     * A mapping contributes its tags to every board it DECLARES, exactly as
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
