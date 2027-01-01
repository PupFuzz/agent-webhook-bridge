<?php

namespace Tests\Feature\Writeback;

use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Writeback\WritebackMapping;
use App\Bridge\Writeback\WritebackMappingParser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * One entry of `mappings`, given as `json_decode` returns it: a numeric key is an integer, and an
 * empty object is `[]`. {@see WritebackConfigTest} covers the file around it.
 */
class WritebackMappingParserTest extends TestCase
{
    private const MINIMAL = ['board_id' => 8, 'stages' => ['opened' => 50]];

    /** @param  array<string, mixed>  $settings  added to a minimal mapping, or replacing a key of it */
    private function parse(array $settings): WritebackMapping
    {
        return WritebackMappingParser::parse('owner/repo', array_replace(self::MINIMAL, $settings));
    }

    /** @param  array<string, mixed>  $expected  property => value */
    private function assertProperties(array $expected, WritebackMapping $mapping): void
    {
        $actual = [];
        foreach (array_keys($expected) as $property) {
            $actual[$property] = $mapping->{$property};
        }
        $this->assertSame($expected, $actual);
    }

    // What a valid mapping loads as

    public function test_a_mapping_with_only_a_board_and_stages_leaves_every_option_off(): void
    {
        $this->assertProperties([
            'boardId' => 8,
            'stages' => ['opened' => 50],
            'createDependabotCards' => false,
            'swimlaneId' => null,
            'startedFromStages' => null,
            'draftOverlay' => false,
            'unparkFromStages' => null,
            'holdMarkerTags' => [],
            'draftBlockReason' => null,
            'reviveOnReopen' => false,
            'createCoordCards' => false,
            'coordCardStageId' => null,
            'moveCoordCards' => false,
            'coordCardTerminalStageId' => null,
            'cardIdTagTemplate' => null,
            'promoteOnRelease' => false,
            'issuePopulation' => 'prefixed',
            'coordCardLaneStageIds' => null,
            'boards' => null,
            'writeTokenPath' => null,
            'writeTokenPathRefusal' => null,
        ], $this->parse([]));
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $expected
     */
    #[DataProvider('validSettings')]
    #[DataProvider('validCoordCardSettings')]
    public function test_a_valid_setting_is_read(array $settings, array $expected): void
    {
        $this->assertProperties($expected, $this->parse($settings));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}> */
    public static function validSettings(): array
    {
        return [
            'stage ids, as integers' => [['stages' => ['merged' => '52']], ['stages' => ['merged' => 52]]],
            'promote_on_release' => [['stages' => ['merged' => 62, 'merged_to_main' => 63], 'promote_on_release' => true], ['promoteOnRelease' => true]],
            'both promote stages switch nothing on' => [['stages' => ['merged' => 62, 'merged_to_main' => 63]], ['promoteOnRelease' => false]],
            'create_dependabot_cards' => [['create_dependabot_cards' => true], ['createDependabotCards' => true]],
            'draft_overlay' => [['draft_overlay' => true], ['draftOverlay' => true]],
            'swimlane_id' => [['swimlane_id' => 31], ['swimlaneId' => 31]],
            'started, with the stages it may promote from' => [
                ['stages' => ['started' => 49], 'started_from_stages' => [46, 47]],
                ['stages' => ['started' => 49], 'startedFromStages' => [46, 47], 'unparkFromStages' => null],
            ],
            'started, without them' => [['stages' => ['started' => 49]], ['startedFromStages' => null, 'unparkFromStages' => null]],
            'source stages, as integers' => [
                ['started_from_stages' => ['46'], 'unpark_from_stages' => ['51']],
                ['startedFromStages' => [46], 'unparkFromStages' => [51]],
            ],
            'unpark_from_stages' => [['unpark_from_stages' => [51]], ['startedFromStages' => null, 'unparkFromStages' => [51]]],
            'both source sets, with no stage in common' => [
                ['started_from_stages' => [46, 47], 'unpark_from_stages' => [51]],
                ['startedFromStages' => [46, 47], 'unparkFromStages' => [51]],
            ],
            'hold_marker_tags' => [['hold_marker_tags' => ['gate', 'parked']], ['holdMarkerTags' => ['gate', 'parked']]],
            'hold_marker_tags, empty' => [['hold_marker_tags' => []], ['holdMarkerTags' => []]],
            'draft_block_reason' => [['draft_block_reason' => 'draft in progress'], ['draftBlockReason' => 'draft in progress']],
            'revive_on_reopen' => [['revive_on_reopen' => true], ['reviveOnReopen' => true]],
            'revive_on_reopen, anything but a literal true' => [['revive_on_reopen' => 'yes'], ['reviveOnReopen' => false]],
            'issue_population all' => [['issue_population' => 'all'], ['issuePopulation' => 'all']],
            'issue_population prefixed' => [['issue_population' => 'prefixed'], ['issuePopulation' => 'prefixed']],
            'card_id_tag_template' => [['card_id_tag_template' => 'id:DEV-pr-{n}'], ['cardIdTagTemplate' => 'id:DEV-pr-{n}']],
            'write_token_path, absolute' => [['write_token_path' => '/abs/write-token'], ['writeTokenPath' => '/abs/write-token', 'writeTokenPathRefusal' => null]],
            'write_token_path in the home directory, not expanded here' => [['write_token_path' => '~/x'], ['writeTokenPath' => '~/x', 'writeTokenPathRefusal' => null]],
        ];
    }

    /** @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}> */
    public static function validCoordCardSettings(): array
    {
        $create = ['create_coord_cards' => true, 'coord_card_stage_id' => 21];
        $bothStages = ['coord_card_stage_id' => 21, 'coord_card_terminal_stage_id' => 99];
        $move = ['move_coord_cards' => true] + $bothStages;

        return [
            'create' => [$create, ['createCoordCards' => true, 'coordCardStageId' => 21, 'moveCoordCards' => false, 'coordCardLaneStageIds' => null]],
            'a create stage alone switches nothing on' => [
                ['coord_card_stage_id' => 21],
                ['createCoordCards' => false, 'coordCardStageId' => 21, 'moveCoordCards' => false],
            ],
            'move, which does not need create' => [$move, ['createCoordCards' => false, 'moveCoordCards' => true, 'coordCardTerminalStageId' => 99]],
            'a terminal stage switches move on' => [$bothStages, ['moveCoordCards' => true, 'coordCardTerminalStageId' => 99]],
            'null for move keeps that default' => [['move_coord_cards' => null] + $bothStages, ['moveCoordCards' => true]],
            'an explicit false for move wins over it' => [['move_coord_cards' => false] + $bothStages, ['moveCoordCards' => false]],
            'a stage for every lane, as integers' => [
                $create + ['coord_card_lane_stage_ids' => ['now' => 40, 'next' => '41', 'later' => 42, 'maybe' => 43]],
                ['coordCardLaneStageIds' => ['now' => 40, 'next' => 41, 'later' => 42, 'maybe' => 43]],
            ],
            'a board without all four lanes' => [
                $create + ['coord_card_lane_stage_ids' => ['now' => 40, 'later' => 42]],
                ['coordCardLaneStageIds' => ['now' => 40, 'later' => 42]],
            ],
            // Only the terminal stage is out of bounds for a lane.
            'a lane on the create stage' => [
                $create + $move + ['coord_card_lane_stage_ids' => ['now' => 21, 'next' => 41, 'later' => 42]],
                ['coordCardLaneStageIds' => ['now' => 21, 'next' => 41, 'later' => 42]],
            ],
            'lanes with move and no create' => [
                $move + ['coord_card_lane_stage_ids' => ['now' => 40, 'later' => 42]],
                ['coordCardLaneStageIds' => ['now' => 40, 'later' => 42], 'createCoordCards' => false, 'moveCoordCards' => true],
            ],
            'lanes with move on by default' => [
                $bothStages + ['coord_card_lane_stage_ids' => ['later' => 42]],
                ['coordCardLaneStageIds' => ['later' => 42]],
            ],
        ];
    }

    #[DataProvider('optionalKeys')]
    public function test_null_for_an_optional_key_means_the_key_is_absent(string $key): void
    {
        $this->assertEquals(
            WritebackMappingParser::parse('owner/repo', ['board_id' => 8]),
            WritebackMappingParser::parse('owner/repo', ['board_id' => 8, $key => null]),
        );
    }

    /** @return array<string, array{0: string}> */
    public static function optionalKeys(): array
    {
        $keys = [
            'stages', 'started_from_stages', 'unpark_from_stages', 'hold_marker_tags', 'draft_block_reason',
            'revive_on_reopen', 'create_dependabot_cards', 'card_id_tag_template', 'create_coord_cards',
            'coord_card_stage_id', 'coord_card_lane_stage_ids', 'move_coord_cards', 'coord_card_terminal_stage_id',
            'issue_population', 'swimlane_id', 'draft_overlay', 'promote_on_release', 'write_token_path', 'boards',
        ];

        return array_combine($keys, array_map(fn (string $key) => [$key], $keys));
    }

    // The boards of one repo

    public function test_a_mapping_with_no_boards_key_declares_exactly_its_mapped_board(): void
    {
        $mapping = $this->parse(['stages' => ['merged' => 52]]);

        $this->assertNull($mapping->boards);
        $this->assertFalse($mapping->declaresAdditionalBoards());
        $this->assertSame([8], $mapping->declaredBoardIds());
        $this->assertSame([$mapping], $mapping->perDeclaredBoard(), 'a single-board mapping yields itself, not a copy');
        $this->assertTrue($mapping->anyDeclaredBoardMaps('merged'));
        $this->assertFalse($mapping->anyDeclaredBoardMaps('opened'));
    }

    public function test_boards_is_additive_and_each_declared_board_carries_its_own_stage_map(): void
    {
        $mapping = $this->parse([
            'board_id' => 2,
            'stages' => ['merged' => 22],
            'boards' => ['13' => ['opened' => 96, 'merged' => 97], '3' => ['merged' => 22]],
        ]);

        $this->assertSame([2, 13, 3], $mapping->declaredBoardIds(),
            'the mapped board stays first, so a card on it is found with one request');
        $narrowed = $mapping->perDeclaredBoard();
        $this->assertSame([2, 13, 3], array_map(fn ($m) => $m->boardId, $narrowed));
        $this->assertSame([true, true, true], array_map(fn ($m) => $m->declaresAdditionalBoards(), $narrowed),
            'every narrowed copy still declares `boards`, which is what puts `declared_board` on each of its records');
        $this->assertSame([22, 97, 22], array_map(fn ($m) => $m->stageFor('merged'), $narrowed),
            'each declared board answers from its own map');
        $this->assertNull($narrowed[2]->stageFor('opened'));
        $this->assertTrue($mapping->anyDeclaredBoardMaps('opened'), 'one declared board that maps it is enough');
        foreach (['createCoordCards', 'issuePopulation'] as $setting) {
            $this->assertSame($mapping->{$setting}, $narrowed[1]->{$setting}, "a declared board keeps the mapping's {$setting}");
        }
    }

    /** A board without source sets gets null: the mapped board's sets name stages of that board only. */
    public function test_each_declared_board_carries_its_own_started_sets_and_never_inherits_the_mapped_boards(): void
    {
        $narrowed = $this->parse([
            'board_id' => 2,
            'stages' => ['started' => 31],
            'started_from_stages' => [30],
            'unpark_from_stages' => [29],
            'boards' => [
                '13' => ['started' => 95, 'started_from_stages' => [94], 'unpark_from_stages' => [93]],
                '3' => ['merged' => 22],
            ],
        ])->perDeclaredBoard();

        $this->assertSame([[30], [94], null], array_map(fn ($m) => $m->startedFromStages, $narrowed));
        $this->assertSame([[29], [93], null], array_map(fn ($m) => $m->unparkFromStages, $narrowed));
        $this->assertSame([2, 2, 2], array_map(fn ($m) => $m->mappedBoardId, $narrowed));
        $this->assertSame([2, 13, 3], array_map(fn ($m) => $m->boardId, $narrowed));
    }

    // What is refused

    public function test_a_mapping_without_a_board_id_is_refused(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('writeback.json: mapping for owner/repo needs a numeric board_id');
        WritebackMappingParser::parse('owner/repo', ['stages' => ['merged' => 52]]);
    }

    /** A pinned card at such a stage would be both refused and moved. */
    public function test_unpark_overlapping_started_from_stages_throws(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('writeback.json: mapping for owner/repo stage id(s) 51 appear in BOTH started_from_stages and unpark_from_stages');
        $this->parse(['started_from_stages' => [46, 51], 'unpark_from_stages' => [51]]);
    }

    /**
     * Each row breaks one rule and names text that only the guard of that rule prints.
     *
     * @param  array<string, mixed>  $settings
     */
    #[DataProvider('unusableSettings')]
    #[DataProvider('unusableSourceSets')]
    #[DataProvider('unusableCoordCardSettings')]
    #[DataProvider('unusableLanes')]
    #[DataProvider('unusableBoards')]
    public function test_an_unusable_setting_is_refused(array $settings, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("writeback.json: mapping for owner/repo {$message}");
        $this->parse($settings);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function unusableSettings(): array
    {
        $allowed = '(allowed: started, opened, merged, merged_to_main, closed_unmerged)';
        $promote = 'sets promote_on_release but is missing stages.merged and/or stages.merged_to_main';

        return [
            'board_id not numeric' => [['board_id' => 'eight'], 'needs a numeric board_id'],
            'stages not an object' => [['stages' => 'nope'], 'stages must be an object keyed by outcome'],
            'an unknown outcome' => [['stages' => ['bogus' => 1]], "has an unknown stage outcome 'bogus' {$allowed}"],
            'a numeric outcome' => [['stages' => ['7' => 50]], "has an unknown stage outcome '7' {$allowed}"],
            'a stage id not numeric' => [['stages' => ['merged' => 'Shipped']], "stage 'merged' must be a numeric workflow_stage_id"],
            'promote_on_release without stages.merged' => [['stages' => ['merged_to_main' => 53], 'promote_on_release' => true], $promote],
            'promote_on_release without stages.merged_to_main' => [['stages' => ['merged' => 52], 'promote_on_release' => true], $promote],
            'swimlane_id not numeric' => [['swimlane_id' => 'lane-a'], 'swimlane_id must be a numeric swimlane id'],
            'hold_marker_tags not a list' => [['hold_marker_tags' => ['x' => 'gate']], 'hold_marker_tags must be a list of tag strings'],
            'a hold marker tag not a string' => [['hold_marker_tags' => ['gate', 7]], 'hold_marker_tags must contain only non-empty tag strings'],
            'a hold marker tag empty' => [['hold_marker_tags' => ['gate', '']], 'hold_marker_tags must contain only non-empty tag strings'],
            'draft_block_reason empty' => [['draft_block_reason' => ''], 'draft_block_reason must be a non-empty string'],
            'draft_block_reason not a string' => [['draft_block_reason' => 42], 'draft_block_reason must be a non-empty string'],
            'card_id_tag_template empty' => [['card_id_tag_template' => ''], 'card_id_tag_template must be a non-empty string'],
            'card_id_tag_template not a string' => [['card_id_tag_template' => 123], 'card_id_tag_template must be a non-empty string'],
            'issue_population unknown' => [['issue_population' => 'everything'], 'issue_population must be one of: prefixed, all'],
            'issue_population not a string' => [['issue_population' => true], 'issue_population must be one of: prefixed, all'],
        ];
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function unusableSourceSets(): array
    {
        return [
            'started_from_stages not a list' => [['started_from_stages' => ['a' => 46]], 'started_from_stages must be a list of workflow_stage_ids'],
            'started_from_stages empty' => [['started_from_stages' => []], 'started_from_stages must be non-empty (an empty list silently disables the `started` move;'],
            'started_from_stages not numeric' => [['started_from_stages' => [46, 'backlog']], 'started_from_stages must contain only numeric workflow_stage_ids'],
            'unpark_from_stages not a list' => [['unpark_from_stages' => ['a' => 51]], 'unpark_from_stages must be a list of workflow_stage_ids'],
            'unpark_from_stages empty' => [['unpark_from_stages' => []], 'unpark_from_stages must be non-empty (an empty list silently disables auto-unpark;'],
            'unpark_from_stages not numeric' => [['unpark_from_stages' => [51, 'held']], 'unpark_from_stages must contain only numeric workflow_stage_ids'],
        ];
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function unusableCoordCardSettings(): array
    {
        return [
            'create without its stage' => [['create_coord_cards' => true], 'sets create_coord_cards but no coord_card_stage_id'],
            'coord_card_stage_id not numeric' => [
                ['create_coord_cards' => true, 'coord_card_stage_id' => 'stage-x'],
                'coord_card_stage_id must be a numeric workflow_stage_id',
            ],
            'move without a terminal stage' => [
                ['move_coord_cards' => true, 'coord_card_stage_id' => 21],
                'sets move_coord_cards but no coord_card_terminal_stage_id',
            ],
            'move without a stage to revive to' => [
                ['move_coord_cards' => true, 'coord_card_terminal_stage_id' => 99],
                'has coord_card_terminal_stage_id set (so the move leg is on',
            ],
            'move on by default, without a stage to revive to' => [
                ['coord_card_terminal_stage_id' => 99],
                'has coord_card_terminal_stage_id set (so the move leg is on',
            ],
            'coord_card_terminal_stage_id not numeric' => [
                ['move_coord_cards' => true, 'coord_card_stage_id' => 21, 'coord_card_terminal_stage_id' => 'done'],
                'coord_card_terminal_stage_id must be a numeric workflow_stage_id',
            ],
            'one stage for terminal and create' => [
                ['move_coord_cards' => true, 'coord_card_stage_id' => 21, 'coord_card_terminal_stage_id' => 21],
                'coord_card_terminal_stage_id must differ from coord_card_stage_id',
            ],
        ];
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function unusableLanes(): array
    {
        $create = ['create_coord_cards' => true, 'coord_card_stage_id' => 21];
        $move = ['move_coord_cards' => true, 'coord_card_stage_id' => 21, 'coord_card_terminal_stage_id' => 99];
        $notAnObject = 'coord_card_lane_stage_ids must be a non-empty object keyed by lane (now, next, later, maybe)';
        $onTerminal = "coord_card_lane_stage_ids lane 'maybe' must differ from coord_card_terminal_stage_id";
        $nothingReadsIt = 'sets coord_card_lane_stage_ids but neither create_coord_cards nor move_coord_cards';

        return [
            'lanes: a list' => [$create + ['coord_card_lane_stage_ids' => [40, 41, 42]], $notAnObject],
            'lanes: an empty object' => [$create + ['coord_card_lane_stage_ids' => []], $notAnObject],
            'lanes: without later' => [$create + ['coord_card_lane_stage_ids' => ['now' => 40, 'next' => 41]], "coord_card_lane_stage_ids must carry the 'later' lane"],
            'lanes: an unknown lane' => [$create + ['coord_card_lane_stage_ids' => ['later' => 42, 'sonn' => 40]], "coord_card_lane_stage_ids has an unknown lane 'sonn'"],
            'lanes: a stage id not numeric' => [
                $create + ['coord_card_lane_stage_ids' => ['later' => 'Later']],
                "coord_card_lane_stage_ids lane 'later' must be a numeric workflow_stage_id",
            ],
            'lanes: two lanes on one stage' => [
                $create + ['coord_card_lane_stage_ids' => ['now' => 40, 'next' => 40, 'later' => 42]],
                "coord_card_lane_stage_ids maps lanes 'now' and 'next' to the same stage id 40",
            ],
            'lanes: a lane on the terminal stage' => [$create + $move + ['coord_card_lane_stage_ids' => ['now' => 40, 'later' => 42, 'maybe' => 99]], $onTerminal],
            // The revive of the move leg places a card in its lane too.
            'lanes: a lane on the terminal stage, with move and no create' => [$move + ['coord_card_lane_stage_ids' => ['later' => 42, 'maybe' => 99]], $onTerminal],
            'lanes: neither create nor move' => [['coord_card_stage_id' => 21, 'coord_card_lane_stage_ids' => ['later' => 42]], $nothingReadsIt],
            // The terminal stage alone would switch move on, so its presence does not answer the question.
            'lanes: no create, and move switched off' => [['move_coord_cards' => false] + $move + ['coord_card_lane_stage_ids' => ['later' => 42]], $nothingReadsIt],
        ];
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function unusableBoards(): array
    {
        $notAnObject = 'boards must be a non-empty object keyed by board id';
        $board13 = fn (array $entry): array => ['boards' => ['13' => $entry]];

        return [
            'boards: an empty object' => [['boards' => []], $notAnObject],
            'boards: a list' => [['boards' => [['merged' => 97]]], $notAnObject],
            'boards: a key not numeric' => [['boards' => ['sprint' => ['merged' => 97]]], "boards has a non-numeric board key 'sprint'"],
            'boards: a key that is no board id' => [['boards' => ['13' => ['merged' => 97], '0' => ['merged' => 98]]], "boards has a non-numeric board key 'integer'"],
            'boards: the mapped board again' => [['boards' => ['8' => ['merged' => 99]]], 'boards re-declares board_id 8'],
            'boards: a board without stages' => [$board13([]), 'boards board 13 needs a non-empty stages object'],
            'boards: a board with a source set and no stages' => [$board13(['started_from_stages' => [94]]), 'boards board 13 needs a non-empty stages object'],
            'boards: an unknown outcome' => [$board13(['shipped' => 97]), "boards board 13 has an unknown stage outcome 'shipped'"],
            'boards: a numeric outcome, of which the message names the type' => [
                $board13(['7' => 50]),
                "boards board 13 has an unknown stage outcome 'integer' (allowed: started, opened, merged, merged_to_main, closed_unmerged)",
            ],
            'boards: a stage id not numeric' => [$board13(['merged' => 'ninety-seven']), "boards board 13 stage 'merged' must be a numeric workflow_stage_id"],
            'boards: a source set not a list' => [
                $board13(['started' => 95, 'started_from_stages' => ['a' => 94]]),
                'boards board 13 started_from_stages must be a list of workflow_stage_ids',
            ],
            'boards: a source set empty' => [
                $board13(['started' => 95, 'unpark_from_stages' => []]),
                'boards board 13 unpark_from_stages must be non-empty (an empty list silently disables auto-unpark; omit the key to disable instead)',
            ],
            'boards: a source set not numeric' => [
                $board13(['started' => 95, 'started_from_stages' => ['backlog']]),
                'boards board 13 started_from_stages must contain only numeric workflow_stage_ids',
            ],
            'boards: a stage in both source sets' => [
                $board13(['started' => 95, 'started_from_stages' => [94], 'unpark_from_stages' => [94]]),
                'boards board 13 stage id(s) 94 appear in BOTH started_from_stages and unpark_from_stages',
            ],
        ];
    }

    #[DataProvider('unusableWriteTokenPaths')]
    public function test_an_unusable_write_token_path_is_reported_and_the_mapping_still_loads(mixed $path): void
    {
        $this->assertProperties([
            'stages' => ['opened' => 50],
            'writeTokenPath' => null,
            'writeTokenPathRefusal' => 'writeback.json: mapping for owner/repo write_token_path must be an absolute path or start with ~/ (not ~user/), naming a token file (chmod 600) — a path, never the token itself',
        ], $this->parse(['write_token_path' => $path]));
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

    // The order of the checks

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
            try {
                WritebackMappingParser::parse('owner/repo', $mapping);
                $this->fail("the mapping loaded; expected: {$message}");
            } catch (ConfigException $e) {
                $this->assertStringStartsWith('writeback.json: mapping for owner/repo ', $e->getMessage());
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }

        $mapping['boards'] = ['13' => ['merged' => 97]];
        $this->assertSame([8, 13], WritebackMappingParser::parse('owner/repo', $mapping)->declaredBoardIds());
    }

    /**
     * Converting such a board_id to an integer raises an ErrorException, which callers do not expect.
     *
     * @param  array<string, mixed>  $fault
     */
    #[DataProvider('faultsBesideAnOversizedBoardId')]
    public function test_another_fault_is_reported_before_an_oversized_board_id_is_converted(array $fault, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("writeback.json: mapping for owner/repo {$message}");
        $this->parse(['board_id' => 1e20] + $fault);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function faultsBesideAnOversizedBoardId(): array
    {
        return [
            'in stages' => [['stages' => ['bogus' => 1]], "has an unknown stage outcome 'bogus'"],
            'in the key of a board' => [['boards' => ['x' => ['opened' => 96]]], "boards has a non-numeric board key 'x'"],
        ];
    }
}
