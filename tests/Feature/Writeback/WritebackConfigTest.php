<?php

namespace Tests\Feature\Writeback;

use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Writeback\WritebackConfig;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WritebackConfigTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/wb-'.uniqid();
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function write(string $json): void
    {
        File::put($this->dir.'/writeback.json', $json);
    }

    public function test_absent_file_is_null_writeback_disabled(): void
    {
        $this->assertNull(WritebackConfig::load($this->dir));
    }

    public function test_loads_identity_and_mappings(): void
    {
        $this->write(json_encode([
            'identity_id' => 4242,
            'mappings' => [
                'owner/repo' => ['board_id' => 8, 'stages' => ['opened' => 50, 'merged' => 52, 'merged_to_main' => 53, 'closed_unmerged' => 49]],
            ],
        ]));

        $cfg = WritebackConfig::load($this->dir);
        $this->assertNotNull($cfg);
        $this->assertSame(4242, $cfg->identityId);
        $mapping = $cfg->mappingFor('owner/repo');
        $this->assertNotNull($mapping);
        $this->assertSame(8, $mapping->boardId);
        $this->assertSame(52, $mapping->stageFor('merged'));
        $this->assertSame(53, $mapping->stageFor('merged_to_main'));
        $this->assertNull($mapping->stageFor('unmapped_outcome'));
        $this->assertNull($cfg->mappingFor('other/repo'));
        $this->assertNull($mapping->swimlaneId);   // DL-027: absent ⇒ null
    }

    public function test_promote_on_release_defaults_false_and_parses_true(): void
    {
        $this->write(json_encode([
            'mappings' => [
                'owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52, 'merged_to_main' => 53]],
                'owner/promo' => ['board_id' => 9, 'stages' => ['merged' => 62, 'merged_to_main' => 63], 'promote_on_release' => true],
            ],
        ]));

        $cfg = WritebackConfig::load($this->dir);
        $this->assertFalse($cfg->mappingFor('owner/repo')->promoteOnRelease);
        $this->assertTrue($cfg->mappingFor('owner/promo')->promoteOnRelease);
    }

    public function test_promote_on_release_fails_closed_without_merged_stage(): void
    {
        $this->write(json_encode([
            'mappings' => [
                'owner/repo' => ['board_id' => 8, 'stages' => ['merged_to_main' => 53], 'promote_on_release' => true],
            ],
        ]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessageMatches('/promote_on_release .* stages\.merged/');
        WritebackConfig::load($this->dir);
    }

    public function test_promote_on_release_fails_closed_without_released_stage(): void
    {
        $this->write(json_encode([
            'mappings' => [
                'owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52], 'promote_on_release' => true],
            ],
        ]));

        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    public function test_loads_optional_swimlane_id(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'swimlane_id' => 31, 'stages' => ['opened' => 50]],
        ]]));

        $this->assertSame(31, WritebackConfig::load($this->dir)->mappingFor('o/r')->swimlaneId);
    }

    public function test_non_numeric_swimlane_id_throws(): void
    {
        // Strict like board_id/stages (not the identity_id silent-null pattern) —
        // a typo must NOT fail-quiet into the default lane (DL-027).
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'swimlane_id' => 'lane-a', 'stages' => ['opened' => 50]],
        ]]));

        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    public function test_loads_started_outcome_and_promote_from_stages(): void
    {
        // DL-160: `started` is a valid outcome and `started_from_stages` is parsed
        // as a numeric list.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['started' => 49], 'started_from_stages' => [46, 47]],
        ]]));

        $mapping = WritebackConfig::load($this->dir)->mappingFor('o/r');
        $this->assertSame(49, $mapping->stageFor('started'));
        $this->assertSame([46, 47], $mapping->startedFromStages);
    }

    public function test_absent_started_from_stages_is_null(): void
    {
        $this->write(json_encode(['mappings' => ['o/r' => ['board_id' => 8, 'stages' => ['started' => 49]]]]));
        $this->assertNull(WritebackConfig::load($this->dir)->mappingFor('o/r')->startedFromStages);
    }

    public function test_non_list_started_from_stages_throws(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['started' => 49], 'started_from_stages' => ['a' => 46]],
        ]]));
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    public function test_empty_started_from_stages_throws(): void
    {
        // An empty list would silently disable the `started` move (fail-closed but
        // invisible); reject it so the operator omits the key to disable instead.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['started' => 49], 'started_from_stages' => []],
        ]]));
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    public function test_non_numeric_started_from_stages_element_throws(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['started' => 49], 'started_from_stages' => [46, 'backlog']],
        ]]));
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    // --- DL-194: unpark_from_stages / hold_marker_tags / draft_block_reason ---

    public function test_loads_unpark_from_stages(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['started' => 49], 'unpark_from_stages' => [51]],
        ]]));
        $this->assertSame([51], WritebackConfig::load($this->dir)->mappingFor('o/r')->unparkFromStages);
    }

    public function test_absent_unpark_from_stages_is_null(): void
    {
        $this->write(json_encode(['mappings' => ['o/r' => ['board_id' => 8, 'stages' => ['started' => 49]]]]));
        $this->assertNull(WritebackConfig::load($this->dir)->mappingFor('o/r')->unparkFromStages);
    }

    public function test_non_list_unpark_from_stages_throws(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['started' => 49], 'unpark_from_stages' => ['a' => 51]],
        ]]));
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    public function test_empty_unpark_from_stages_throws(): void
    {
        // An empty list silently disables auto-unpark (fail-closed but invisible) —
        // reject it so the operator omits the key to disable instead.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['started' => 49], 'unpark_from_stages' => []],
        ]]));
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    public function test_non_numeric_unpark_from_stages_element_throws(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['started' => 49], 'unpark_from_stages' => [51, 'held']],
        ]]));
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    public function test_unpark_overlapping_started_from_stages_throws(): void
    {
        // Fail-closed: a stage cannot be both refuse-if-pinned (started_from_stages)
        // and move-if-pinned (unpark_from_stages).
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['started' => 49], 'started_from_stages' => [46, 51], 'unpark_from_stages' => [51]],
        ]]));
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    public function test_disjoint_started_and_unpark_stages_load_together(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['started' => 49], 'started_from_stages' => [46, 47], 'unpark_from_stages' => [51]],
        ]]));
        $mapping = WritebackConfig::load($this->dir)->mappingFor('o/r');
        $this->assertSame([46, 47], $mapping->startedFromStages);
        $this->assertSame([51], $mapping->unparkFromStages);
    }

    public function test_loads_hold_marker_tags(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['started' => 49], 'hold_marker_tags' => ['gate', 'parked']],
        ]]));
        $this->assertSame(['gate', 'parked'], WritebackConfig::load($this->dir)->mappingFor('o/r')->holdMarkerTags);
    }

    public function test_absent_hold_marker_tags_defaults_to_empty_list(): void
    {
        $this->write(json_encode(['mappings' => ['o/r' => ['board_id' => 8, 'stages' => ['started' => 49]]]]));
        $this->assertSame([], WritebackConfig::load($this->dir)->mappingFor('o/r')->holdMarkerTags);
    }

    public function test_empty_hold_marker_tags_is_allowed(): void
    {
        // Unlike unpark_from_stages, an empty hold_marker_tags is the meaningful
        // "no marker declared" state (fail-safe alerts on a bare park), not disabled.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['started' => 49], 'hold_marker_tags' => []],
        ]]));
        $this->assertSame([], WritebackConfig::load($this->dir)->mappingFor('o/r')->holdMarkerTags);
    }

    public function test_non_list_hold_marker_tags_throws(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['started' => 49], 'hold_marker_tags' => ['x' => 'gate']],
        ]]));
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    public function test_non_string_hold_marker_tag_element_throws(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['started' => 49], 'hold_marker_tags' => ['gate', 7]],
        ]]));
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    public function test_loads_draft_block_reason(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['started' => 49], 'draft_block_reason' => 'draft in progress'],
        ]]));
        $this->assertSame('draft in progress', WritebackConfig::load($this->dir)->mappingFor('o/r')->draftBlockReason);
    }

    public function test_absent_draft_block_reason_is_null(): void
    {
        // Absent ⇒ null; the handler resolves the KanbanBlockReasonHandler::MARKER default.
        $this->write(json_encode(['mappings' => ['o/r' => ['board_id' => 8, 'stages' => ['started' => 49]]]]));
        $this->assertNull(WritebackConfig::load($this->dir)->mappingFor('o/r')->draftBlockReason);
    }

    public function test_empty_draft_block_reason_throws(): void
    {
        // An empty string would collapse the benign-draft/human-hold distinction and
        // silently disable draft-park suppression (a noise regression) — reject it.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['started' => 49], 'draft_block_reason' => ''],
        ]]));
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    public function test_non_string_draft_block_reason_throws(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['started' => 49], 'draft_block_reason' => 42],
        ]]));
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    public function test_loads_revive_on_reopen(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50, 'closed_unmerged' => 77], 'revive_on_reopen' => true],
        ]]));
        $this->assertTrue(WritebackConfig::load($this->dir)->mappingFor('o/r')->reviveOnReopen);
    }

    public function test_absent_revive_on_reopen_defaults_false(): void
    {
        $this->write(json_encode(['mappings' => ['o/r' => ['board_id' => 8, 'stages' => ['opened' => 50]]]]));
        $this->assertFalse(WritebackConfig::load($this->dir)->mappingFor('o/r')->reviveOnReopen);
    }

    public function test_non_true_revive_on_reopen_is_false(): void
    {
        // Parsed like draft_overlay/create_dependabot_cards — a non-`true` value (here a
        // string) disables it; only strict boolean true opts in.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'revive_on_reopen' => 'yes'],
        ]]));
        $this->assertFalse(WritebackConfig::load($this->dir)->mappingFor('o/r')->reviveOnReopen);
    }

    public function test_absent_issue_population_defaults_to_prefixed(): void
    {
        $this->write(json_encode(['mappings' => ['o/r' => ['board_id' => 8, 'stages' => ['opened' => 50]]]]));
        $this->assertSame('prefixed', WritebackConfig::load($this->dir)->mappingFor('o/r')->issuePopulation);
    }

    public function test_issue_population_parses_all(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'issue_population' => 'all'],
        ]]));
        $this->assertSame('all', WritebackConfig::load($this->dir)->mappingFor('o/r')->issuePopulation);
    }

    public function test_issue_population_parses_explicit_prefixed(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'issue_population' => 'prefixed'],
        ]]));
        $this->assertSame('prefixed', WritebackConfig::load($this->dir)->mappingFor('o/r')->issuePopulation);
    }

    public function test_unknown_issue_population_value_throws(): void
    {
        // Fail-closed: an unrecognized population must not silently degrade to prefixed
        // (which would leave an operator who typed 'everything' thinking non-prefixed
        // issues are carded when they are not).
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'issue_population' => 'everything'],
        ]]));
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessageMatches('/issue_population/');
        WritebackConfig::load($this->dir);
    }

    public function test_non_string_issue_population_throws(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'issue_population' => true],
        ]]));
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    public function test_malformed_json_is_fail_closed(): void
    {
        $this->write('not json {');
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    public function test_unknown_stage_outcome_throws(): void
    {
        $this->write(json_encode(['mappings' => ['o/r' => ['board_id' => 8, 'stages' => ['bogus' => 1]]]]));
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    public function test_missing_board_id_throws(): void
    {
        $this->write(json_encode(['mappings' => ['o/r' => ['stages' => ['merged' => 52]]]]));
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    public function test_non_array_stages_throws_configexception_not_type_error(): void
    {
        // Sibling of the other guards — a non-object `stages` must be a clean
        // ConfigException, not a raw TypeError from foreach.
        $this->write(json_encode(['mappings' => ['o/r' => ['board_id' => 8, 'stages' => 'nope']]]));
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    public function test_top_level_json_list_is_rejected(): void
    {
        $this->write(json_encode([1, 2, 3]));
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    // --- FR-4: alert_channel ---

    public function test_alert_channel_absent_is_null(): void
    {
        $this->write(json_encode(['mappings' => ['o/r' => ['board_id' => 8, 'stages' => ['merged' => 52]]]]));
        $this->assertNull(WritebackConfig::load($this->dir)?->alertChannel);
    }

    public function test_alert_channel_socket_parsed(): void
    {
        $this->write(json_encode([
            'alert_channel' => ['socket' => '/run/alert.sock'],
            'mappings' => ['o/r' => ['board_id' => 8, 'stages' => ['merged' => 52]]],
        ]));
        $ac = WritebackConfig::load($this->dir)?->alertChannel;
        $this->assertNotNull($ac);
        $this->assertSame('/run/alert.sock', $ac->socket);
        $this->assertNull($ac->url);
        $this->assertNull($ac->tokenPath);
    }

    public function test_alert_channel_url_with_token_parsed(): void
    {
        $this->write(json_encode([
            'alert_channel' => ['url' => 'http://127.0.0.1:9931/', 'auth' => ['token_path' => '/secret/tok']],
            'mappings' => ['o/r' => ['board_id' => 8, 'stages' => ['merged' => 52]]],
        ]));
        $ac = WritebackConfig::load($this->dir)?->alertChannel;
        $this->assertNotNull($ac);
        $this->assertSame('http://127.0.0.1:9931/', $ac->url);
        $this->assertSame('/secret/tok', $ac->tokenPath);
        $this->assertNull($ac->socket);
    }

    public function test_malformed_alert_channel_does_not_fail_the_config_closed(): void
    {
        // A malformed alert_channel (both socket+url) is an opt-in diagnostic — it
        // must NOT disable the whole writeback; it loads, and bridge:check / the
        // notifier surface/handle the bad channel.
        $this->write(json_encode([
            'alert_channel' => ['socket' => '/run/alert.sock', 'url' => 'http://127.0.0.1:9931/'],
            'mappings' => ['o/r' => ['board_id' => 8, 'stages' => ['merged' => 52]]],
        ]));
        $cfg = WritebackConfig::load($this->dir);   // does not throw
        $this->assertNotNull($cfg);
        $this->assertNotNull($cfg->mappingFor('o/r'));   // mappings still usable
    }

    public function test_alert_channel_socket_expands_runtime_tokens(): void
    {
        // FR-A: alert_channel.socket gets the same DL-039 ${XDG_RUNTIME_DIR}/${uid}
        // expansion channel.socket has — applied at load, so the resolved path flows
        // to both the runtime push and bridge:check.
        $prev = getenv('XDG_RUNTIME_DIR');
        putenv('XDG_RUNTIME_DIR=/tmp/xdg-fr-a');
        try {
            $this->write(json_encode([
                'alert_channel' => ['socket' => '${XDG_RUNTIME_DIR}/agent-webhook-bridge-channel-x.sock'],
                'mappings' => ['o/r' => ['board_id' => 8, 'stages' => ['merged' => 52]]],
            ]));
            $ac = WritebackConfig::load($this->dir)?->alertChannel;
            $this->assertNotNull($ac);
            $this->assertSame('/tmp/xdg-fr-a/agent-webhook-bridge-channel-x.sock', $ac->socket);
        } finally {
            putenv($prev === false ? 'XDG_RUNTIME_DIR' : "XDG_RUNTIME_DIR={$prev}");
        }
    }

    public function test_alert_channel_unresolvable_socket_token_degrades_not_throws(): void
    {
        // DL-171 fail-OPEN: an unresolvable ${...} token in alert_channel.socket must NOT
        // fail the whole writeback closed (unlike the fail-closed channel.socket). The
        // expansion throw is caught; the unexpanded value is kept so SocketPath::isValid
        // rejects it → bridge:check warns + the runtime push is caught (log-only).
        $this->write(json_encode([
            'alert_channel' => ['socket' => '${BOGUS}/a.sock'],
            'mappings' => ['o/r' => ['board_id' => 8, 'stages' => ['merged' => 52]]],
        ]));
        $cfg = WritebackConfig::load($this->dir);   // does not throw
        $this->assertNotNull($cfg);
        $this->assertNotNull($cfg->mappingFor('o/r'));                       // mappings still usable
        $this->assertSame('${BOGUS}/a.sock', $cfg->alertChannel?->socket);   // kept unexpanded
    }

    public function test_board_is_shared_detects_multi_repo_boards(): void
    {
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 1,
            'mappings' => [
                'octo/web' => ['board_id' => 8, 'stages' => ['opened' => 50]],
                'octo/api' => ['board_id' => 8, 'stages' => ['opened' => 50]],
                'octo/cli' => ['board_id' => 12, 'stages' => ['opened' => 87]],
            ],
        ]));
        $cfg = WritebackConfig::load($this->dir);
        $this->assertTrue($cfg->boardIsShared(8));
        $this->assertFalse($cfg->boardIsShared(12));
        $this->assertFalse($cfg->boardIsShared(999));
    }

    /**
     * card#9850 r3: a board a mapping DECLARES in `boards` is a board that mapping writes to —
     * its PRs narrow onto it and stamp their DL/PR refs onto cards there — so it counts toward
     * both board-keyed reads exactly as `board_id` does. Only `octo/web` names board 8 as its
     * `board_id`; `octo/coord` declares it. Board 5 is `octo/coord`'s alone (nobody declares
     * it), and board 12 is untouched by `boards`, which is the single-board control.
     */
    public function test_a_board_declared_in_boards_counts_toward_sharing_and_hold_tags(): void
    {
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 1,
            'mappings' => [
                'octo/web' => ['board_id' => 8, 'stages' => ['opened' => 50], 'hold_marker_tags' => ['web-hold']],
                'octo/coord' => ['board_id' => 5, 'stages' => ['opened' => 60], 'hold_marker_tags' => ['coord-hold', 'web-hold'],
                    'boards' => ['8' => ['opened' => 50]]],
                'octo/cli' => ['board_id' => 12, 'stages' => ['opened' => 87], 'hold_marker_tags' => ['cli-hold']],
            ],
        ]));
        $cfg = WritebackConfig::load($this->dir);

        $this->assertTrue($cfg->boardIsShared(8), 'octo/coord declares board 8, so a colliding DL there is ambiguous');
        $this->assertFalse($cfg->boardIsShared(5));
        $this->assertFalse($cfg->boardIsShared(12));
        $this->assertSame(['web-hold', 'coord-hold'], $cfg->holdMarkerTagsForBoard(8),
            'octo/coord\'s hold convention protects its cards on the board it declares — the union, deduped, first-seen order');
        $this->assertSame(['coord-hold', 'web-hold'], $cfg->holdMarkerTagsForBoard(5));
        $this->assertSame(['cli-hold'], $cfg->holdMarkerTagsForBoard(12));
    }

    // ---- DL-198: create_coord_cards + coord_card_stage_id ----

    public function test_absent_create_coord_cards_defaults_false_byte_identical(): void
    {
        // The load-bearing back-compat property: a mapping with neither key parses
        // exactly as before — createCoordCards false, coordCardStageId null.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50]],
        ]]));

        $mapping = WritebackConfig::load($this->dir)->mappingFor('o/r');
        $this->assertFalse($mapping->createCoordCards);
        $this->assertNull($mapping->coordCardStageId);
    }

    public function test_create_coord_cards_with_stage_parses(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'create_coord_cards' => true, 'coord_card_stage_id' => 21],
        ]]));

        $mapping = WritebackConfig::load($this->dir)->mappingFor('o/r');
        $this->assertTrue($mapping->createCoordCards);
        $this->assertSame(21, $mapping->coordCardStageId);
    }

    public function test_create_coord_cards_without_stage_throws(): void
    {
        // Fail-closed at LOAD: a create with no stage can't POST, so it must fail
        // loud, not silently no-op at dispatch.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'create_coord_cards' => true],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('create_coord_cards but no coord_card_stage_id');
        WritebackConfig::load($this->dir);
    }

    public function test_non_numeric_coord_card_stage_id_throws(): void
    {
        // Strict like swimlane_id — a typo must not fail-quiet.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'create_coord_cards' => true, 'coord_card_stage_id' => 'stage-x'],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('coord_card_stage_id must be a numeric');
        WritebackConfig::load($this->dir);
    }

    public function test_coord_card_stage_id_without_create_flag_is_inert_but_parsed(): void
    {
        // A stage set without the flag is allowed (no throw) — createCoordCards
        // false ⇒ the handler/classifier never act on it.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'coord_card_stage_id' => 21],
        ]]));

        $mapping = WritebackConfig::load($this->dir)->mappingFor('o/r');
        $this->assertFalse($mapping->createCoordCards);
        $this->assertSame(21, $mapping->coordCardStageId);
    }

    // ---- DL-200: move_coord_cards + coord_card_terminal_stage_id ----

    public function test_absent_move_coord_cards_defaults_false_byte_identical(): void
    {
        // The load-bearing back-compat property: a mapping with neither key parses
        // exactly as before — moveCoordCards false, coordCardTerminalStageId null.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50]],
        ]]));

        $mapping = WritebackConfig::load($this->dir)->mappingFor('o/r');
        $this->assertFalse($mapping->moveCoordCards);
        $this->assertNull($mapping->coordCardTerminalStageId);
    }

    public function test_move_coord_cards_with_both_stages_parses(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'move_coord_cards' => true,
                'coord_card_stage_id' => 21, 'coord_card_terminal_stage_id' => 99],
        ]]));

        $mapping = WritebackConfig::load($this->dir)->mappingFor('o/r');
        $this->assertTrue($mapping->moveCoordCards);
        $this->assertSame(99, $mapping->coordCardTerminalStageId);
        // The two legs are separately opt-in: the move leg does NOT ride create_coord_cards,
        // so move-on/create-off is a coherent state.
        $this->assertFalse($mapping->createCoordCards);
    }

    public function test_move_coord_cards_without_terminal_stage_throws(): void
    {
        // Fail-closed at LOAD, exactly like create_coord_cards/coord_card_stage_id:
        // a close→terminal move with no terminal stage has nowhere to PATCH to.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'move_coord_cards' => true,
                'coord_card_stage_id' => 21],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('move_coord_cards but no coord_card_terminal_stage_id');
        WritebackConfig::load($this->dir);
    }

    public function test_move_coord_cards_without_create_stage_throws(): void
    {
        // coord_card_stage_id is the REVIVE target (the stage a reopened card returns
        // to — the same stage a fresh card would be created in, mirroring DL-195's
        // "revive reuses stages.opened"). Without it a revive has nowhere to go, so
        // the move leg would silently half-work: closes land, reopens no-op.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'move_coord_cards' => true,
                'coord_card_terminal_stage_id' => 99],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('but no coord_card_stage_id');
        WritebackConfig::load($this->dir);
    }

    public function test_non_numeric_coord_card_terminal_stage_id_throws(): void
    {
        // Strict like coord_card_stage_id — a typo must not fail-quiet.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'move_coord_cards' => true,
                'coord_card_stage_id' => 21, 'coord_card_terminal_stage_id' => 'done'],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('coord_card_terminal_stage_id must be a numeric');
        WritebackConfig::load($this->dir);
    }

    public function test_terminal_equal_to_create_stage_throws(): void
    {
        // Disjointness, fail-closed (the DL-194 unpark_from_stages precedent): if the
        // terminal IS the create/revive stage, close→terminal and reopen→revive resolve
        // to the same stage — the leg can never express either transition, and a revive
        // would be indistinguishable from a no-op.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'move_coord_cards' => true,
                'coord_card_stage_id' => 21, 'coord_card_terminal_stage_id' => 21],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('coord_card_terminal_stage_id must differ from coord_card_stage_id');
        WritebackConfig::load($this->dir);
    }

    public function test_move_coord_cards_defaults_on_when_configured_without_the_flag(): void
    {
        // DL-204 (#4357) fleet default: an ABSENT move_coord_cards resolves ON where the move
        // config is complete (terminal + revive stage present + differ). The terminal key is the
        // "operator configured move" signal, so an install whose per-board stage ids are already
        // set activates without also setting the flag (aimla board 10 / sola board 2/3 shape).
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50],
                'coord_card_stage_id' => 21, 'coord_card_terminal_stage_id' => 99],
        ]]));

        $mapping = WritebackConfig::load($this->dir)->mappingFor('o/r');
        $this->assertTrue($mapping->moveCoordCards);
        $this->assertSame(99, $mapping->coordCardTerminalStageId);
    }

    public function test_move_coord_cards_absent_and_terminal_absent_is_inert(): void
    {
        // DL-204: the byte-identical upgrade. An install that never configured a terminal stays
        // OFF — no terminal ⇒ the move leg was never configured ⇒ inert, exactly as pre-flip.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'coord_card_stage_id' => 21],
        ]]));

        $this->assertFalse(WritebackConfig::load($this->dir)->mappingFor('o/r')->moveCoordCards);
    }

    public function test_move_coord_cards_default_on_without_a_revive_stage_throws(): void
    {
        // DL-204 point 3: a PARTIAL default-on config (terminal present, revive stage absent) is
        // made LOUD by the existing fail-closed guard — a half-configured move leg is a worse
        // failure than the load-throw, so it is never a silent no-op.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'coord_card_terminal_stage_id' => 99],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('but no coord_card_stage_id');
        WritebackConfig::load($this->dir);
    }

    public function test_explicit_move_coord_cards_false_stays_off_even_when_fully_configured(): void
    {
        // DL-204: an EXPLICIT opt-out wins over the fleet default even with a complete config —
        // the presence-of-terminal heuristic only fires when the key is ABSENT.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'move_coord_cards' => false,
                'coord_card_stage_id' => 21, 'coord_card_terminal_stage_id' => 99],
        ]]));

        $this->assertFalse(WritebackConfig::load($this->dir)->mappingFor('o/r')->moveCoordCards);
    }

    // ---- #75 / card-4485: card_id_tag_template ----

    public function test_loads_card_id_tag_template(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'card_id_tag_template' => 'id:DEV-pr-{n}'],
        ]]));

        $this->assertSame('id:DEV-pr-{n}', WritebackConfig::load($this->dir)->mappingFor('o/r')->cardIdTagTemplate);
    }

    public function test_absent_card_id_tag_template_is_null(): void
    {
        $this->write(json_encode(['mappings' => ['o/r' => ['board_id' => 8, 'stages' => ['opened' => 50]]]]));
        $this->assertNull(WritebackConfig::load($this->dir)->mappingFor('o/r')->cardIdTagTemplate);
    }

    public function test_empty_card_id_tag_template_throws(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'card_id_tag_template' => ''],
        ]]));
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    public function test_non_string_card_id_tag_template_throws(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'card_id_tag_template' => 123],
        ]]));
        $this->expectException(ConfigException::class);
        WritebackConfig::load($this->dir);
    }

    // ---- card#11208 / DL-456: write_token_path ----

    public function test_loads_an_absolute_write_token_path_and_defaults_it_to_null(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'write_token_path' => '/abs/write-token'],
            'o/s' => ['board_id' => 8, 'stages' => ['opened' => 50]],
        ]]));
        $config = WritebackConfig::load($this->dir);

        $this->assertSame('/abs/write-token', $config->mappingFor('O/R')->writeTokenPath);
        $this->assertNull($config->mappingFor('o/s')->writeTokenPath);
    }

    public function test_loads_a_home_write_token_path_as_written_for_the_resolver_to_expand(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'write_token_path' => '~/x'],
        ]]));

        $mapping = WritebackConfig::load($this->dir)->mappingFor('o/r');

        $this->assertSame('~/x', $mapping->writeTokenPath);
        $this->assertNull($mapping->writeTokenPathRefusal);
    }

    /** @return array<string, array{0: mixed}> */
    public static function unusableWriteTokenPaths(): array
    {
        return [
            'relative' => ['relative/x'],
            'another user\'s home' => ['~user/x'],
            'the home directory itself' => ['~'],
            'empty' => [''],
            'not a string' => [123],
        ];
    }

    #[DataProvider('unusableWriteTokenPaths')]
    public function test_a_write_token_path_that_is_neither_absolute_nor_home_refuses_only_that_repos_token(mixed $value): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'write_token_path' => $value],
            'o/s' => ['board_id' => 9, 'stages' => ['opened' => 60], 'write_token_path' => '/abs/write-token'],
        ]]));

        $config = WritebackConfig::load($this->dir);

        $bad = $config->mappingFor('o/r');
        $this->assertNull($bad->writeTokenPath);
        $this->assertSame('writeback.json: mapping for o/r write_token_path must be an absolute path or start with ~/ (not ~user/), naming a token file (chmod 600) — a path, never the token itself', $bad->writeTokenPathRefusal);
        $this->assertSame(50, $bad->stageFor('opened'), 'the rest of the refused repo\'s mapping still loads: no card move reads its token path');
        $this->assertSame('/abs/write-token', $config->mappingFor('o/s')->writeTokenPath);
        $this->assertNull($config->mappingFor('o/s')->writeTokenPathRefusal);
    }

    public function test_a_refused_write_token_path_does_not_shield_another_error_in_the_file(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'write_token_path' => 'relative'],
            'o/s' => ['board_id' => 'eight', 'stages' => ['opened' => 60]],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('mapping for o/s needs a numeric board_id');
        WritebackConfig::load($this->dir);
    }

    // loadDefault() — the shared config('bridge.config_dir') → load() resolve every
    // event-time caller repeats (handlers + writeback classifiers). Each caller keeps
    // its own fail branch; loadDefault only folds the resolve.

    public function test_load_default_returns_null_when_config_dir_unset(): void
    {
        config(['bridge.config_dir' => '']);
        $this->assertNull(WritebackConfig::loadDefault());
    }

    public function test_load_default_returns_null_when_writeback_json_absent(): void
    {
        // config_dir set, but no writeback.json in it ⇒ writeback disabled.
        config(['bridge.config_dir' => $this->dir]);
        $this->assertNull(WritebackConfig::loadDefault());
    }

    public function test_load_default_loads_from_configured_dir(): void
    {
        $this->write(json_encode([
            'identity_id' => 4242,
            'mappings' => [
                'owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52, 'merged_to_main' => 53]],
            ],
        ]));
        config(['bridge.config_dir' => $this->dir]);

        $cfg = WritebackConfig::loadDefault();
        $this->assertNotNull($cfg);
        $this->assertSame(4242, $cfg->identityId);
        $this->assertSame(8, $cfg->mappingFor('owner/repo')->boardId);
    }

    // ---- card#6371 / DL-286: coord_card_lane_stage_ids ----

    public function test_absent_coord_card_lane_stage_ids_is_null_byte_identical(): void
    {
        // The back-compat property: an install that configured no lane model keeps the
        // fixed create stage, so DL-198 behaviour is untouched.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'create_coord_cards' => true, 'coord_card_stage_id' => 21],
        ]]));

        $this->assertNull(WritebackConfig::load($this->dir)->mappingFor('o/r')->coordCardLaneStageIds);
    }

    public function test_coord_card_lane_stage_ids_parse_to_ints_per_lane(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'create_coord_cards' => true, 'coord_card_stage_id' => 21,
                'coord_card_lane_stage_ids' => ['now' => 40, 'next' => '41', 'later' => 42, 'maybe' => 43]],
        ]]));

        $mapping = WritebackConfig::load($this->dir)->mappingFor('o/r');
        $this->assertSame(['now' => 40, 'next' => 41, 'later' => 42, 'maybe' => 43], $mapping->coordCardLaneStageIds);
    }

    public function test_a_partial_lane_map_is_allowed_when_it_carries_later(): void
    {
        // An install whose lane model has three columns is legitimate — the unmapped
        // lane is the handler's warn-and-fall-back arm, not a config error.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'create_coord_cards' => true, 'coord_card_stage_id' => 21,
                'coord_card_lane_stage_ids' => ['now' => 40, 'later' => 42]],
        ]]));

        $this->assertSame(['now' => 40, 'later' => 42], WritebackConfig::load($this->dir)->mappingFor('o/r')->coordCardLaneStageIds);
    }

    public function test_lane_map_without_later_throws(): void
    {
        // `later` is the target of BOTH fallbacks (undeclared, and declared-but-unmapped) —
        // without it neither has a stage, so the create would have nowhere to land.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'create_coord_cards' => true, 'coord_card_stage_id' => 21,
                'coord_card_lane_stage_ids' => ['now' => 40, 'next' => 41]],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("must carry the 'later' lane");
        WritebackConfig::load($this->dir);
    }

    public function test_unknown_lane_key_throws(): void
    {
        // A typo'd lane would silently never match any `stage:*` label while looking
        // configured — the fail-quiet class every other stage key is strict about.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'create_coord_cards' => true, 'coord_card_stage_id' => 21,
                'coord_card_lane_stage_ids' => ['later' => 42, 'sonn' => 40]],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("unknown lane 'sonn'");
        WritebackConfig::load($this->dir);
    }

    public function test_non_numeric_lane_stage_id_throws(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'create_coord_cards' => true, 'coord_card_stage_id' => 21,
                'coord_card_lane_stage_ids' => ['later' => 'Later']],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("lane 'later' must be a numeric workflow_stage_id");
        WritebackConfig::load($this->dir);
    }

    public function test_list_shaped_lane_map_throws(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'create_coord_cards' => true, 'coord_card_stage_id' => 21,
                'coord_card_lane_stage_ids' => [40, 41, 42]],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('must be a non-empty object keyed by lane');
        WritebackConfig::load($this->dir);
    }

    public function test_empty_lane_map_throws(): void
    {
        // Same fail-quiet as an empty started_from_stages: it disables the feature while
        // looking configured. Omit the key instead. `{}` decodes to `[]` — a LIST — so the
        // shape guard is what catches it; there is deliberately no second empty-map guard
        // (it would be unreachable).
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'create_coord_cards' => true, 'coord_card_stage_id' => 21,
                'coord_card_lane_stage_ids' => new \stdClass],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('must be a non-empty object keyed by lane');
        WritebackConfig::load($this->dir);
    }

    public function test_a_lane_equal_to_the_terminal_stage_throws(): void
    {
        // Same disjointness class as coord_card_stage_id-vs-terminal: an issue declaring
        // this lane would be PLACED into the concluded stage, and the move leg's close
        // would then read it as already-terminal and no-op. PLACED, not created: the
        // create leg is the write that lands it here, but it is not the only one (DL-294)
        // — the sibling below reaches this same guard with no create leg at all.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'create_coord_cards' => true, 'coord_card_stage_id' => 21,
                'move_coord_cards' => true, 'coord_card_terminal_stage_id' => 99,
                'coord_card_lane_stage_ids' => ['now' => 40, 'later' => 42, 'maybe' => 99]],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("lane 'maybe' must differ from coord_card_terminal_stage_id");
        WritebackConfig::load($this->dir);
    }

    public function test_a_lane_equal_to_the_terminal_stage_throws_on_a_create_off_mapping(): void
    {
        // The same guard over the population DL-294 ADDED. Until the widening no create-off
        // mapping could carry a lane map at all, so this guard's verdict only ever decided
        // a create-on config, where the create is the write that lands the card in the
        // terminal. On a move-on/create-off mapping the REVIVE is that write, resolving
        // through the same CoordCardLanePlacement the create leg uses — so the
        // disjointness has to hold over a config whose lane ids no create leg reads.
        // Not a contrived pairing: coord_card_terminal_stage_id is required-when-
        // move_coord_cards, so a create-off lane model ALWAYS has a terminal to collide
        // with — this guard is live on every install the widening admits.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50],
                'move_coord_cards' => true, 'coord_card_stage_id' => 21, 'coord_card_terminal_stage_id' => 99,
                'coord_card_lane_stage_ids' => ['later' => 42, 'maybe' => 99]],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("lane 'maybe' must differ from coord_card_terminal_stage_id");
        WritebackConfig::load($this->dir);
    }

    public function test_two_lanes_sharing_one_stage_id_throws(): void
    {
        // A lane map whose lanes collide cannot express the priority the label declares:
        // the placement resolves to a stage that no longer says which lane it meant, and
        // the consumer's board→issue writeback relabels the issue with whichever lane owns
        // it. Every coord-card write resolves through that one placement (create, revive,
        // relane), so the collision breaks all three — not just the create this pins on.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'create_coord_cards' => true, 'coord_card_stage_id' => 21,
                'coord_card_lane_stage_ids' => ['now' => 40, 'next' => 40, 'later' => 42]],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("maps lanes 'now' and 'next' to the same stage id 40");
        WritebackConfig::load($this->dir);
    }

    public function test_a_lane_may_equal_the_fixed_create_stage(): void
    {
        // The negative control for both guards above: overlapping the FIXED create stage
        // is legitimate (an operator whose Now column IS coord_card_stage_id), and distinct
        // lane ids with a terminal that matches none of them load clean.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'create_coord_cards' => true, 'coord_card_stage_id' => 21,
                'move_coord_cards' => true, 'coord_card_terminal_stage_id' => 99,
                'coord_card_lane_stage_ids' => ['now' => 21, 'next' => 41, 'later' => 42]],
        ]]));

        $this->assertSame(['now' => 21, 'next' => 41, 'later' => 42], WritebackConfig::load($this->dir)->mappingFor('o/r')->coordCardLaneStageIds);
    }

    public function test_lane_map_loads_with_the_move_family_alone_and_no_create_leg(): void
    {
        // DL-294 / card#7126 — THE WIDENING. A move-on/create-off mapping is a documented
        // shape (docs/writeback.md: coord_card_stage_id "is required here too, even with
        // create_coord_cards off"), its cards are created by the consumer's reconcile, and
        // since card#6393 the revive and relane legs READ these lane ids. So the lane model
        // is expressible on it, and the load must accept it. Before DL-294 this config threw.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50],
                'move_coord_cards' => true, 'coord_card_stage_id' => 21, 'coord_card_terminal_stage_id' => 99,
                'coord_card_lane_stage_ids' => ['now' => 40, 'later' => 42]],
        ]]));

        $mapping = WritebackConfig::load($this->dir)->mappingFor('o/r');
        $this->assertSame(['now' => 40, 'later' => 42], $mapping->coordCardLaneStageIds);
        $this->assertFalse($mapping->createCoordCards);
        $this->assertTrue($mapping->moveCoordCards);
    }

    public function test_lane_map_loads_under_the_dl_204_move_default_with_no_explicit_flag(): void
    {
        // The same widening reached the way DL-204 says an install reaches the move leg —
        // the terminal present, no `move_coord_cards` key. The guard reads the RESOLVED
        // flag, not the raw key, so the default-on path is inside the widening rather than
        // beside it.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50],
                'coord_card_stage_id' => 21, 'coord_card_terminal_stage_id' => 99,
                'coord_card_lane_stage_ids' => ['later' => 42]],
        ]]));

        $this->assertSame(['later' => 42], WritebackConfig::load($this->dir)->mappingFor('o/r')->coordCardLaneStageIds);
    }

    public function test_lane_map_with_neither_coord_card_family_throws(): void
    {
        // ⛔ THE NEGATIVE PIN for DL-294's widening: a loosening whose only test is the
        // newly-allowed case cannot tell "accepts the right thing" from "accepts
        // everything". A mapping that neither creates NOR moves coord cards runs no leg
        // that reads these ids, so the lane model has nothing to place — still fail-closed.
        // `move_coord_cards` is absent AND `coord_card_terminal_stage_id` is absent, so the
        // DL-204 default resolves the move leg OFF too.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'coord_card_stage_id' => 21,
                'coord_card_lane_stage_ids' => ['later' => 42]],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('sets coord_card_lane_stage_ids but neither create_coord_cards nor move_coord_cards');
        WritebackConfig::load($this->dir);
    }

    public function test_lane_map_with_an_explicit_move_opt_out_throws(): void
    {
        // The other spelling of "neither family": the terminal is present (so the DL-204
        // default would turn the move leg on) but the operator explicitly opted OUT. The
        // guard must read the resolved flag, not the terminal's presence — reading the
        // terminal would accept a mapping whose every lane-reading leg is off.
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'coord_card_stage_id' => 21,
                'move_coord_cards' => false, 'coord_card_terminal_stage_id' => 99,
                'coord_card_lane_stage_ids' => ['later' => 42]],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('sets coord_card_lane_stage_ids but neither create_coord_cards nor move_coord_cards');
        WritebackConfig::load($this->dir);
    }

    public function test_load_default_propagates_config_exception_on_malformed_file(): void
    {
        // The fail branch every caller relies on: a malformed writeback.json still
        // throws through loadDefault (fail-closed), it is not swallowed to null.
        $this->write('not json');
        config(['bridge.config_dir' => $this->dir]);
        $this->expectException(ConfigException::class);
        WritebackConfig::loadDefault();
    }

    // ---- DL-293: a mapping key names a repo, and GitHub repo names are case-insensitive.

    public function test_mapping_key_matches_a_differently_cased_payload_repo(): void
    {
        // The armed shape: the operator wrote the key the way every GitHub URL accepts and
        // every `gh` command echoes, and the payload arrives in the owner's registered
        // display casing. A raw key lookup made that a permanent silent no-match.
        $this->write(json_encode(['mappings' => [
            'owner/Repo' => ['board_id' => 8, 'stages' => ['opened' => 50]],
        ]]));

        $cfg = WritebackConfig::load($this->dir);
        $this->assertSame(8, $cfg->mappingFor('Owner/repo')?->boardId);
        $this->assertSame(8, $cfg->mappingFor('OWNER/REPO')?->boardId);
        $this->assertSame(8, $cfg->mappingFor('owner/Repo')?->boardId);
    }

    public function test_a_mapping_key_spelled_exactly_as_the_payload_still_resolves(): void
    {
        // THE REGRESSION LEG, and the one that would have caught the outage: every live
        // mapping key on the reference fleet is non-canonical (`PupFuzz/...`) and so is the
        // `repository.full_name` it is matched against. Canonicalizing only ONE side would
        // have redded every production mapping at once, silently, through each call site's
        // "repo not tracked" return.
        $this->write(json_encode(['mappings' => [
            'PupFuzz/agent-webhook-bridge' => ['board_id' => 8, 'stages' => ['opened' => 50]],
            'PupFuzz/kanban-board' => ['board_id' => 5, 'stages' => ['opened' => 30]],
        ]]));

        $cfg = WritebackConfig::load($this->dir);
        $this->assertSame(8, $cfg->mappingFor('PupFuzz/agent-webhook-bridge')?->boardId);
        $this->assertSame(5, $cfg->mappingFor('PupFuzz/kanban-board')?->boardId);
    }

    public function test_an_unmapped_repo_still_resolves_to_null(): void
    {
        // The negative the widening must not swallow: matching case-insensitively is not
        // matching everything.
        $this->write(json_encode(['mappings' => [
            'owner/Repo' => ['board_id' => 8, 'stages' => ['opened' => 50]],
        ]]));

        $cfg = WritebackConfig::load($this->dir);
        $this->assertNull($cfg->mappingFor('owner/other-repo'));
        $this->assertNull($cfg->mappingFor('other-owner/repo'));
        $this->assertNull($cfg->mappingFor('owner/repo2'));
        $this->assertNull($cfg->mappingFor(''));
    }

    public function test_two_keys_naming_the_same_repo_fail_closed_naming_both_spellings(): void
    {
        $this->write(json_encode(['mappings' => [
            'Owner/Repo' => ['board_id' => 8, 'stages' => ['opened' => 50]],
            'owner/repo' => ['board_id' => 9, 'stages' => ['opened' => 60]],
        ]]));

        try {
            WritebackConfig::load($this->dir);
            $this->fail('expected a ConfigException for two mapping keys naming one repo');
        } catch (ConfigException $e) {
            // Both ORIGINAL spellings, so the operator can find the two lines in their file.
            $this->assertStringContainsString('"Owner/Repo"', $e->getMessage());
            $this->assertStringContainsString('"owner/repo"', $e->getMessage());
            $this->assertStringContainsString('same repo (owner/repo)', $e->getMessage());
        }
    }

    public function test_a_blank_mapping_key_fails_closed(): void
    {
        // A key that canonicalizes to nothing can match no payload repo: it is a dead
        // mapping, and a dead mapping is exactly the silent misconfiguration this fails
        // closed on.
        $this->write(json_encode(['mappings' => [
            '   ' => ['board_id' => 8, 'stages' => ['opened' => 50]],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('mapping key is blank');
        WritebackConfig::load($this->dir);
    }

    public function test_configured_repo_for_returns_the_spelling_the_operator_wrote(): void
    {
        // The raw key is NOT interchangeable with the canonical one: it is what resolves a
        // per-repo token from the store's case-sensitive [git-credential-map], so anything
        // that matched a repo case-insensitively has to come back for it.
        $this->write(json_encode(['mappings' => [
            'PupFuzz/agent-webhook-bridge' => ['board_id' => 8, 'stages' => ['opened' => 50]],
        ]]));

        $cfg = WritebackConfig::load($this->dir);
        $this->assertSame('PupFuzz/agent-webhook-bridge', $cfg->configuredRepoFor('pupfuzz/agent-webhook-bridge'));
        $this->assertSame('PupFuzz/agent-webhook-bridge', $cfg->configuredRepoFor('PupFuzz/agent-webhook-bridge'));
        $this->assertNull($cfg->configuredRepoFor('pupfuzz/not-mapped'));
        $this->assertSame(['PupFuzz/agent-webhook-bridge'], array_keys($cfg->mappings));
    }

    // --- card#9850 / DL-404: the optional `boards` key. ---------------------------------
    //
    // ⭐ THE COMPATIBILITY CELL IS THE FIRST ONE AND IT IS NOT DECORATION. The ruling's
    // non-negotiable is that a mapping written before this key existed loads and behaves
    // byte-identically (except the reconcile skip line docs/writeback.md § Optional: a repo
    // whose PRs cite cards on SEVERAL boards names), so the guarantee is asserted as a
    // PROPERTY of the loaded mapping —
    // one declared board, `perDeclaredBoard()` yielding the same object — rather than left
    // to be inferred from the absence of a red elsewhere.

    public function test_a_mapping_with_no_boards_key_declares_exactly_its_mapped_board(): void
    {
        $this->write(json_encode(['mappings' => [
            'owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52]],
        ]]));

        $mapping = WritebackConfig::load($this->dir)->mappingFor('owner/repo');
        $this->assertNull($mapping->boards);
        $this->assertFalse($mapping->declaresAdditionalBoards());
        $this->assertSame([8], $mapping->declaredBoardIds());
        $this->assertSame([$mapping], $mapping->perDeclaredBoard(),
            'a single-board mapping must yield ITSELF — the resolution loop then runs against exactly '
            .'the values it read before this key existed, rather than against a copy that could drift');
        $this->assertTrue($mapping->anyDeclaredBoardMaps('merged'));
        $this->assertFalse($mapping->anyDeclaredBoardMaps('opened'));
    }

    public function test_boards_is_additive_and_each_declared_board_carries_its_own_stage_map(): void
    {
        $this->write(json_encode(['mappings' => [
            'owner/coord' => [
                'board_id' => 2,
                'stages' => ['merged' => 22],
                'boards' => ['13' => ['opened' => 96, 'merged' => 97], '3' => ['merged' => 22]],
            ],
        ]]));

        $mapping = WritebackConfig::load($this->dir)->mappingFor('owner/coord');
        $this->assertSame([2, 13, 3], $mapping->declaredBoardIds(),
            'the mapped board stays FIRST — that is what keeps the happy path of a repo whose cards '
            .'are on its own board at one request, and it is why `boards` is additive rather than a replacement');
        $narrowed = $mapping->perDeclaredBoard();
        $this->assertSame([2, 13, 3], array_map(fn ($m) => $m->boardId, $narrowed));
        $this->assertSame([true, true, true], array_map(fn ($m) => $m->declaresAdditionalBoards(), $narrowed),
            'every narrowed copy still declares `boards`, which is what makes `declared_board` present on each of its records');
        $this->assertSame([22, 97, 22], array_map(fn ($m) => $m->stageFor('merged'), $narrowed),
            'stage ids are per-board arbitrary integers, so each declared board answers from ITS OWN map — '
            .'board 3 and board 2 both using 22 is a coincidence a shared map would have made look like a rule');
        $this->assertNull($narrowed[2]->stageFor('opened'));
        $this->assertTrue($mapping->anyDeclaredBoardMaps('opened'), 'one declared board mapping it is enough for the cheap pre-check');
        // Every other field survives the narrowing — the guarantee `clone($this, …)` buys over
        // a re-spelled constructor call, which would silently drop a field added later.
        $this->assertSame($mapping->createCoordCards, $narrowed[1]->createCoordCards);
        $this->assertSame($mapping->issuePopulation, $narrowed[1]->issuePopulation);
    }

    public function test_boards_re_declaring_the_mapped_board_fails_closed(): void
    {
        // One board with two stage maps and nothing reconciling them: the operator must say
        // which they meant (the DL-293 duplicate-key precedent).
        $this->write(json_encode(['mappings' => [
            'owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52], 'boards' => ['8' => ['merged' => 99]]],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('re-declares board_id 8');
        WritebackConfig::load($this->dir);
    }

    public function test_an_empty_boards_object_fails_closed(): void
    {
        // Configured scenery: it disables the multi-board path while looking configured — the
        // same fail-quiet shape `started_from_stages` and `coord_card_lane_stage_ids` reject.
        $this->write(json_encode(['mappings' => [
            'owner/repo' => ['board_id' => 8, 'stages' => ['merged' => 52], 'boards' => new \stdClass],
        ]]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('boards must be a non-empty object');
        WritebackConfig::load($this->dir);
    }

    public function test_a_declared_board_with_an_empty_stage_map_fails_closed(): void
    {
        $this->write('{"mappings":{"owner/repo":{"board_id":8,"stages":{"merged":52},"boards":{"13":{}}}}}');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('needs a non-empty stages object');
        WritebackConfig::load($this->dir);
    }

    public function test_an_unknown_outcome_on_a_declared_board_fails_closed(): void
    {
        $this->write('{"mappings":{"owner/repo":{"board_id":8,"stages":{"merged":52},"boards":{"13":{"shipped":97}}}}}');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("unknown stage outcome 'shipped'");
        WritebackConfig::load($this->dir);
    }

    public function test_a_non_numeric_stage_id_on_a_declared_board_fails_closed(): void
    {
        $this->write('{"mappings":{"owner/repo":{"board_id":8,"stages":{"merged":52},"boards":{"13":{"merged":"ninety-seven"}}}}}');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("board 13 stage 'merged' must be a numeric workflow_stage_id");
        WritebackConfig::load($this->dir);
    }

    public function test_a_non_numeric_board_key_fails_closed(): void
    {
        $this->write('{"mappings":{"owner/repo":{"board_id":8,"stages":{"merged":52},"boards":{"sprint":{"merged":97}}}}}');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("non-numeric board key 'sprint'");
        WritebackConfig::load($this->dir);
    }

    public function test_a_list_shaped_boards_value_fails_closed(): void
    {
        // `[{"merged":97}]` reads as board 0 — a board id no kanban instance has — so it is
        // caught at the shape rather than loading a mapping that could never resolve.
        $this->write('{"mappings":{"owner/repo":{"board_id":8,"stages":{"merged":52},"boards":[{"merged":97}]}}}');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('boards must be a non-empty object');
        WritebackConfig::load($this->dir);
    }

    /**
     * r1 of card#9850: each declared board's `started` source sets are its OWN, narrowed by
     * `perDeclaredBoard()` exactly like its stage map. A board that names none gets null —
     * the DL-160 fail-closed default — never the mapped board's sets, whose ids are stages of
     * the mapped board and of no other (stage ids are a global auto-increment). And every
     * narrowed copy still knows the repo's configured board, which is what records key
     * `mapped_board` on.
     */
    public function test_each_declared_board_carries_its_own_started_sets_and_never_inherits_the_mapped_boards(): void
    {
        $this->write(json_encode(['mappings' => [
            'owner/coord' => [
                'board_id' => 2,
                'stages' => ['started' => 31],
                'started_from_stages' => [30],
                'unpark_from_stages' => [29],
                'boards' => [
                    '13' => ['started' => 95, 'started_from_stages' => [94], 'unpark_from_stages' => [93]],
                    '3' => ['merged' => 22],
                ],
            ],
        ]]));

        $narrowed = WritebackConfig::load($this->dir)->mappingFor('owner/coord')->perDeclaredBoard();

        $this->assertSame([[30], [94], null], array_map(fn ($m) => $m->startedFromStages, $narrowed));
        $this->assertSame([[29], [93], null], array_map(fn ($m) => $m->unparkFromStages, $narrowed));
        $this->assertSame([2, 2, 2], array_map(fn ($m) => $m->mappedBoardId, $narrowed));
        $this->assertSame([2, 13, 3], array_map(fn ($m) => $m->boardId, $narrowed));
    }

    /**
     * A declared board's sets fail closed on exactly the rules the top-level keys do — one
     * primitive parses both — and an entry carrying sets but no outcome is still an entry
     * with no stage map.
     */
    #[DataProvider('badDeclaredBoardSets')]
    public function test_a_declared_boards_started_sets_fail_closed_on_the_top_level_rules(string $entry, string $message): void
    {
        $this->write('{"mappings":{"owner/repo":{"board_id":8,"stages":{"merged":52},"boards":{"13":'.$entry.'}}}}');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);
        WritebackConfig::load($this->dir);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function badDeclaredBoardSets(): array
    {
        return [
            'not a list' => ['{"started":95,"started_from_stages":{"a":94}}', 'mapping for owner/repo boards board 13 started_from_stages must be a list of workflow_stage_ids'],
            'empty' => ['{"started":95,"unpark_from_stages":[]}', 'mapping for owner/repo boards board 13 unpark_from_stages must be non-empty (an empty list silently disables auto-unpark; omit the key to disable instead)'],
            'non-numeric' => ['{"started":95,"started_from_stages":["backlog"]}', 'mapping for owner/repo boards board 13 started_from_stages must contain only numeric workflow_stage_ids'],
            'overlap' => ['{"started":95,"started_from_stages":[94],"unpark_from_stages":[94]}', 'mapping for owner/repo boards board 13 stage id(s) 94 appear in BOTH started_from_stages and unpark_from_stages'],
            'sets but no outcome' => ['{"started_from_stages":[94]}', 'mapping for owner/repo boards board 13 needs a non-empty stages object'],
        ];
    }

    #[DataProvider('numericOutcomeKeys')]
    public function test_a_numeric_outcome_key_is_refused(string $mapping, string $message): void
    {
        $this->write('{"mappings":{"owner/repo":'.$mapping.'}}');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);
        WritebackConfig::load($this->dir);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function numericOutcomeKeys(): array
    {
        $allowed = '(allowed: started, opened, merged, merged_to_main, closed_unmerged)';

        return [
            'in stages, where the message names the key' => ['{"board_id":8,"stages":{"7":50}}', "writeback.json: mapping for owner/repo has an unknown stage outcome '7' {$allowed}"],
            'in boards, where the message names its type' => ['{"board_id":8,"boards":{"13":{"7":50}}}', "writeback.json: mapping for owner/repo boards board 13 has an unknown stage outcome 'integer' {$allowed}"],
        ];
    }

    /**
     * Only the first fault of a mapping is reported, so the order of the checks decides what the
     * operator reads. Each step repairs the fault the step before it reported, and nothing else.
     */
    public function test_the_faults_of_one_mapping_are_reported_in_a_fixed_order(): void
    {
        $mapping = [
            'board_id' => 'x',
            'stages' => 'x',
            'started_from_stages' => 'x',
            'unpark_from_stages' => 'x',
            'hold_marker_tags' => 'x',
            'draft_block_reason' => '',
            'card_id_tag_template' => '',
            'promote_on_release' => true,
            'swimlane_id' => 'x',
            'create_coord_cards' => true,
            'coord_card_stage_id' => 'x',
            'coord_card_terminal_stage_id' => 'x',
            'move_coord_cards' => true,
            'coord_card_lane_stage_ids' => 'x',
            'issue_population' => 'x',
            'boards' => 'x',
        ];
        $steps = [
            [[], 'needs a numeric board_id'],
            [['board_id' => 8], 'stages must be an object keyed by outcome'],
            [['stages' => ['bogus' => 'x']], "has an unknown stage outcome 'bogus'"],
            [['stages' => ['merged' => 'x']], "stage 'merged' must be a numeric workflow_stage_id"],
            [['stages' => ['merged' => 52]], 'started_from_stages must be a list'],
            [['started_from_stages' => [46]], 'unpark_from_stages must be a list'],
            [['unpark_from_stages' => [46]], 'stage id(s) 46 appear in BOTH'],
            [['unpark_from_stages' => [51]], 'hold_marker_tags must be a list'],
            [['hold_marker_tags' => ['gate']], 'draft_block_reason must be a non-empty string'],
            [['draft_block_reason' => 'draft'], 'card_id_tag_template must be a non-empty string'],
            [['card_id_tag_template' => 'id:{n}'], 'sets promote_on_release but is missing'],
            [['promote_on_release' => false], 'swimlane_id must be a numeric swimlane id'],
            [['swimlane_id' => 31], 'coord_card_stage_id must be a numeric workflow_stage_id'],
            [['coord_card_stage_id' => null], 'sets create_coord_cards but no coord_card_stage_id'],
            [['create_coord_cards' => false], 'coord_card_terminal_stage_id must be a numeric workflow_stage_id'],
            [['coord_card_terminal_stage_id' => null], 'sets move_coord_cards but no coord_card_terminal_stage_id'],
            [['coord_card_terminal_stage_id' => 21], 'but no coord_card_stage_id — a reopened coord card'],
            [['coord_card_stage_id' => 21], 'coord_card_terminal_stage_id must differ from coord_card_stage_id'],
            [['coord_card_terminal_stage_id' => 99, 'move_coord_cards' => false], 'coord_card_lane_stage_ids must be a non-empty object'],
            [['coord_card_lane_stage_ids' => ['urgent' => 'x']], "has an unknown lane 'urgent'"],
            [['coord_card_lane_stage_ids' => ['now' => 'x']], "lane 'now' must be a numeric workflow_stage_id"],
            [['coord_card_lane_stage_ids' => ['now' => 99, 'next' => 99]], "lane 'now' must differ from coord_card_terminal_stage_id"],
            [['coord_card_lane_stage_ids' => ['now' => 13, 'next' => 13]], "maps lanes 'now' and 'next' to the same stage id 13"],
            [['coord_card_lane_stage_ids' => ['now' => 13]], "must carry the 'later' lane"],
            [['coord_card_lane_stage_ids' => ['later' => 15]], 'neither create_coord_cards nor move_coord_cards'],
            [['move_coord_cards' => true], 'issue_population must be one of'],
            [['issue_population' => 'all'], 'boards must be a non-empty object'],
            [['boards' => ['x' => 'x']], "boards has a non-numeric board key 'x'"],
            [['boards' => ['8' => 'x']], 'boards re-declares board_id 8'],
            [['boards' => ['13' => 'x']], 'boards board 13 needs a non-empty stages object'],
            [['boards' => ['13' => ['bogus' => 'x', 'started_from_stages' => 'x']]], 'boards board 13 started_from_stages must be a list'],
            [['boards' => ['13' => ['bogus' => 'x']]], "boards board 13 has an unknown stage outcome 'bogus'"],
            [['boards' => ['13' => ['merged' => 'x']]], "boards board 13 stage 'merged' must be a numeric workflow_stage_id"],
        ];

        foreach ($steps as [$repair, $message]) {
            $mapping = array_replace($mapping, $repair);
            $this->write((string) json_encode(['mappings' => ['owner/repo' => $mapping]]));
            try {
                WritebackConfig::load($this->dir);
                $this->fail("the mapping loaded; expected: {$message}");
            } catch (ConfigException $e) {
                $this->assertStringStartsWith('writeback.json: mapping for owner/repo ', $e->getMessage());
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }

        $mapping['boards'] = ['13' => ['merged' => 97]];
        $this->write((string) json_encode(['mappings' => ['owner/repo' => $mapping]]));
        $this->assertSame([8, 13], WritebackConfig::load($this->dir)?->mappingFor('owner/repo')?->declaredBoardIds());
    }

    /** Converting such a board_id to an integer raises an ErrorException, which callers do not expect. */
    #[DataProvider('faultsBesideAnOversizedBoardId')]
    public function test_another_fault_is_reported_before_an_oversized_board_id_is_converted(string $fault, string $message): void
    {
        $this->write('{"mappings":{"owner/repo":{"board_id":1e20,'.$fault.'}}}');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);
        WritebackConfig::load($this->dir);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function faultsBesideAnOversizedBoardId(): array
    {
        return [
            'in stages' => ['"stages":{"bogus":1}', "writeback.json: mapping for owner/repo has an unknown stage outcome 'bogus'"],
            'in the key of a board' => ['"boards":{"x":{"opened":96}}', "writeback.json: mapping for owner/repo boards has a non-numeric board key 'x'"],
        ];
    }

    public function test_a_fault_inside_a_mapping_is_reported_before_two_keys_naming_one_repo(): void
    {
        $this->write('{"mappings":{"owner/repo":{"board_id":8},"Owner/Repo":{"board_id":"x"}}}');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('writeback.json: mapping for Owner/Repo needs a numeric board_id');
        WritebackConfig::load($this->dir);
    }

    #[DataProvider('optionalMappingKeys')]
    public function test_null_for_an_optional_key_means_the_key_is_absent(string $key): void
    {
        $this->write((string) json_encode(['mappings' => [
            'owner/absent' => ['board_id' => 8],
            'owner/null' => ['board_id' => 8, $key => null],
        ]]));

        $config = WritebackConfig::load($this->dir);
        $this->assertEquals($config?->mappingFor('owner/absent'), $config?->mappingFor('owner/null'));
    }

    /** @return array<string, array{0: string}> */
    public static function optionalMappingKeys(): array
    {
        $keys = [
            'stages', 'started_from_stages', 'unpark_from_stages', 'hold_marker_tags', 'draft_block_reason',
            'revive_on_reopen', 'create_dependabot_cards', 'card_id_tag_template', 'create_coord_cards',
            'coord_card_stage_id', 'coord_card_lane_stage_ids', 'move_coord_cards', 'coord_card_terminal_stage_id',
            'issue_population', 'swimlane_id', 'draft_overlay', 'promote_on_release', 'write_token_path', 'boards',
        ];

        return array_combine($keys, array_map(fn (string $key) => [$key], $keys));
    }

    public function test_null_for_move_coord_cards_keeps_the_default_of_a_configured_terminal(): void
    {
        $this->write('{"mappings":{"owner/repo":{"board_id":8,"coord_card_stage_id":21,"coord_card_terminal_stage_id":99,"move_coord_cards":null}}}');

        $this->assertTrue(WritebackConfig::load($this->dir)?->mappingFor('owner/repo')?->moveCoordCards);
    }

    public function test_a_non_numeric_identity_id_loads_as_null_and_keeps_the_mappings(): void
    {
        $this->write('{"identity_id":"someone","mappings":{"owner/repo":{"board_id":8}}}');

        $config = WritebackConfig::load($this->dir);
        $this->assertNotNull($config);
        $this->assertNull($config->identityId);
        $this->assertSame(8, $config->mappingFor('owner/repo')?->boardId);
    }

    #[DataProvider('badMappingsContainers')]
    public function test_a_mappings_value_that_is_not_keyed_by_repo_throws(string $mappings, string $message): void
    {
        $this->write('{"mappings":'.$mappings.'}');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);
        WritebackConfig::load($this->dir);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function badMappingsContainers(): array
    {
        $eachMapping = 'writeback.json: each mapping key must be a repo string and its value an object';

        return [
            'not an object' => ['"owner/repo"', 'writeback.json: mappings must be an object keyed by "owner/repo"'],
            'a list' => ['[{"board_id":8}]', $eachMapping],
            'a mapping that is not an object' => ['{"owner/repo":8}', $eachMapping],
        ];
    }
}
