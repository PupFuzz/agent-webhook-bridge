<?php

namespace App\Bridge\Support;

/**
 * The plain-language card-text checks the board tools apply, over the VENDORED rule file
 * ({@see CardTextRules}). This is the surface `docs/card-text-parity-corpus.json` publishes and the
 * toolkit end compares against `kbcard title-check` / `description-check`: each answers the text
 * kbcard would print without its `kbcard: ` prefix — `$verb` and `$tail` are the caller's — or null
 * when the text passes. {@see derivedTags} answers the tags a description earns, each with the note
 * kbcard prints to stderr for it (`_kbc_derived_tags`), again without the prefix.
 *
 * The two constants pin WHICH rule file is vendored: {@see CardTextRules::VENDORED_PATH} is a
 * byte-for-byte copy of the toolkit's `bin/_card-text-rules.json` at SOURCE_COMMIT, whose sha256 is
 * SOURCE_SHA256. Never edit the copy here: re-vendor, update both, re-run `bin/card-text-parity.sh`.
 */
final class CardTextCheck
{
    public const SOURCE_COMMIT = '2624b14c1179a41591d5daa2f8164ece23567601';

    public const SOURCE_SHA256 = 'a8c0557653d5639c2a8579a0ea79c5ed032cccb60a2bb8b2013f50fa72a9aae7';

    public static function title(string $title, string $verb, string $tail): ?string
    {
        return CardTextRules::vendored()->titleRefusal($title, $verb, $tail);
    }

    public static function description(string $description, string $verb, string $tail): ?string
    {
        return CardTextRules::vendored()->descriptionRefusal($description, $verb, $tail);
    }

    /** @return list<array{tag: string, note: string}> */
    public static function derivedTags(string $description, string $verb): array
    {
        return CardTextRules::vendored()->derivedTags($description, $verb);
    }
}
