<?php

namespace App\Bridge\Tools;

use App\Bridge\Writeback\BoardStructure;

/**
 * A column's ROLE, read from its kanban `external_id` and normalised the way the coordination
 * framework's `stage_key()` normalises it (coord plugin `_vendor/stage-key.py.txt`): lowercased, a
 * leading `stage-` dropped, apostrophes dropped, every other run of non-alphanumerics folded to `_`.
 * So `stage-in-review` keys `in_review` here and there, and one board's column has one role on both
 * ends.
 *
 * ⚠ THE EXTERNAL ID ONLY. The framework falls back to a column's display name when the column has
 * no `external_id`; the bridge does not decide a column's role from its name ({@see BoardCardRank}),
 * so such a column has no key here and no ruled place in the pick order — it keeps the board's
 * column order, as before. `docs/board-tools.md` § `board_next_card` states this divergence.
 */
final class StageKey
{
    public const PRIORITIZED = 'prioritized';

    public const BACKLOG = 'backlog';

    public const IN_REVIEW = 'in_review';

    public const BLOCKED_GATED = 'blocked_gated';

    /** The canonical key of `$stageId`'s column, or null when the board read carried no `external_id` for it. */
    public static function of(BoardStructure $structure, int $stageId): ?string
    {
        $externalId = $structure->stageExternalIds[$stageId] ?? null;
        if ($externalId === null) {
            return null;
        }

        $key = strtolower(trim($externalId));
        if (str_starts_with($key, 'stage-')) {
            $key = substr($key, strlen('stage-'));
        }
        $key = str_replace(["'", "\u{2019}"], '', $key);
        $key = trim((string) preg_replace('/[^a-z0-9]+/', '_', $key), '_');

        return $key === '' ? null : $key;
    }
}
