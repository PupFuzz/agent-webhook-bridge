<?php

namespace Tests\Unit\Tools;

use App\Bridge\Tools\StageKey;
use App\Bridge\Writeback\BoardStructure;
use App\Bridge\Writeback\TerminalBasis;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {@see StageKey} normalises an `external_id` the way the coordination framework's `stage_key()`
 * does: a `stage-` prefix, apostrophes, case and separators all fold away. Each vector's key is
 * what `stage_key()` answers for it (coord 0.79.0, run by hand — nothing in this repo runs it),
 * except that its empty answer is null here.
 */
class StageKeyTest extends TestCase
{
    /** @return array<string, array{string, ?string}> */
    public static function externalIds(): array
    {
        return [
            'the reference spelling' => ['stage-in-review', StageKey::IN_REVIEW],
            'a slash folds to one separator' => ['stage-blocked/gated', StageKey::BLOCKED_GATED],
            'case and padding' => ['  STAGE-Prioritized ', StageKey::PRIORITIZED],
            'no prefix' => ['backlog', StageKey::BACKLOG],
            'an apostrophe is dropped, not a separator' => ["stage-won't-do", 'wont_do'],
            'a typographic apostrophe too' => ["stage-won\u{2019}t-do", 'wont_do'],
            'nothing left after the prefix' => ['stage-', null],
        ];
    }

    #[DataProvider('externalIds')]
    public function test_an_external_id_keys_its_column(string $externalId, ?string $key): void
    {
        $this->assertSame($key, StageKey::of(self::structure([7 => $externalId]), 7));
    }

    public function test_a_column_with_no_external_id_has_no_key(): void
    {
        $this->assertNull(StageKey::of(self::structure([]), 7));
    }

    /** @param  array<int, string>  $externalIds */
    private static function structure(array $externalIds): BoardStructure
    {
        return new BoardStructure([7 => 'A column'], [7], [], [], TerminalBasis::LaneType, [], $externalIds);
    }
}
