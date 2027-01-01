<?php

namespace Tests\Feature\Writeback;

use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Writeback\WritebackConfig;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TempPath;
use Tests\TestCase;

class WritebackConfigTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = TempPath::unique('writeback-config');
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

    public function test_malformed_json_is_fail_closed(): void
    {
        $this->write('not json {');
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('is not a valid JSON object');
        WritebackConfig::load($this->dir);
    }

    public function test_top_level_json_list_is_rejected(): void
    {
        $this->write(json_encode([1, 2, 3]));
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('is not a valid JSON object');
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

    public function test_a_refused_write_token_path_refuses_only_that_repos_token(): void
    {
        $this->write(json_encode(['mappings' => [
            'o/r' => ['board_id' => 8, 'stages' => ['opened' => 50], 'write_token_path' => 'relative/x'],
            'o/s' => ['board_id' => 9, 'stages' => ['opened' => 60], 'write_token_path' => '/abs/write-token'],
        ]]));

        $config = WritebackConfig::load($this->dir);

        $bad = $config->mappingFor('o/r');
        $this->assertNull($bad->writeTokenPath);
        $this->assertStringStartsWith('writeback.json: mapping for o/r write_token_path must be an absolute path', (string) $bad->writeTokenPathRefusal);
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

    public function test_load_default_propagates_config_exception_on_malformed_file(): void
    {
        // The fail branch every caller relies on: a malformed writeback.json still
        // throws through loadDefault (fail-closed), it is not swallowed to null.
        $this->write('not json');
        config(['bridge.config_dir' => $this->dir]);
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('is not a valid JSON object');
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

    public function test_a_fault_inside_a_mapping_is_reported_before_two_keys_naming_one_repo(): void
    {
        $this->write('{"mappings":{"owner/repo":{"board_id":8},"Owner/Repo":{"board_id":"x"}}}');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('writeback.json: mapping for Owner/Repo needs a numeric board_id');
        WritebackConfig::load($this->dir);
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
