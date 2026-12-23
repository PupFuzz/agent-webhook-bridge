<?php

namespace App\Bridge\Tools;

use App\Bridge\Support\CardTextCheck;

/**
 * The tags a card's description earns ({@see CardTextCheck::derivedTags}, the rule file's
 * `description.derived_tags`), as the two board tools that write a description apply them.
 *
 * A derived tag is only ever ADDED: a description that earns none leaves the card's tags alone, and
 * nothing here removes one. Whether a tag is already on a list is decided after a trim
 * ({@see BoardToolArgs::trimmed}), as kbcard decides it (`_kbc_tag_listed`): the board trims a tag
 * before it compares two, so `" operator-directed"` and `operator-directed` are one tag to it, and
 * sending the derived one beside the padded one would write it twice.
 */
final class DerivedCardTags
{
    /**
     * The earned tags `$held` does not already hold, once each, in the order earned.
     *
     * @param  list<array{tag: string, note: string}>  $earned
     * @param  list<string>  $held
     * @return list<string>
     */
    public static function missingFrom(array $earned, array $held): array
    {
        $have = array_map(BoardToolArgs::trimmed(...), $held);
        $missing = [];
        foreach ($earned as $e) {
            $tag = BoardToolArgs::trimmed($e['tag']);
            if (! in_array($tag, $have, true)) {
                $missing[] = $tag;
                $have[] = $tag;
            }
        }

        return $missing;
    }
}
