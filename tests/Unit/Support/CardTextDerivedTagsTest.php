<?php

namespace Tests\Unit\Support;

use App\Bridge\Exceptions\CardTextRulesException;
use App\Bridge\Support\CardTextCheck;
use App\Bridge\Support\CardTextRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The tags a description earns under the vendored rule file's `description.derived_tags`, over the
 * acceptance rows the toolkit's own selftest holds kbcard to. Whether kbcard answers the same is
 * the parity corpus's `derivedTags` vectors ({@see CardTextParityTest}, `bin/card-text-parity.sh`);
 * this class pins the rows by name and the reader's handling of the key itself.
 */
class CardTextDerivedTagsTest extends TestCase
{
    private const HEAD = "What it is, in plain words.\n\nTechnical notes (for agents)\nIMPACT: REQUESTED\n";

    /** @return array<string, array{string, list<string>}> */
    public static function descriptions(): array
    {
        $op = ['operator-directed'];

        return [
            'operator, chat …' => [self::HEAD.'REQUESTED BY: operator, chat 2026-10-29: "add it"', $op],
            'The operator, …' => [self::HEAD.'REQUESTED BY: The operator, chat 2026-10-29: "add it"', $op],
            'operator (via sola-pm)' => [self::HEAD.'REQUESTED BY: operator (via sola-pm), 2026-10-29', $op],
            'sola-pm quoting the operator' => [self::HEAD.'REQUESTED BY: sola-pm, chat 2026-10-29: "the operator may want this"', []],
            'IMPACT is not REQUESTED' => ["Summary.\n\nTechnical notes (for agents)\nIMPACT: RUNTIME\nREQUESTED BY: operator, 2026-10-29", []],
            "operator's PM" => [self::HEAD."REQUESTED BY: operator's PM, chat", []],
            'operator’s PM (curly)' => [self::HEAD."REQUESTED BY: operator\u{2019}s PM, chat", []],
            'operator.bot' => [self::HEAD.'REQUESTED BY: operator.bot', []],
            'operator/sola-pm' => [self::HEAD.'REQUESTED BY: operator/sola-pm', []],
            'operators-team' => [self::HEAD.'REQUESTED BY: operators-team', []],
            'operator-bot' => [self::HEAD.'REQUESTED BY: operator-bot, 2026-10-29', []],
            'the first non-empty line decides' => [self::HEAD."REQUESTED BY: sola-pm, 2026-10-29\nREQUESTED BY: operator, 2026-10-29", []],
            'an empty line is skipped' => [self::HEAD."REQUESTED BY:\nREQUESTED BY: operator", $op],
        ];
    }

    /** @param list<string> $tags */
    #[DataProvider('descriptions')]
    public function test_the_description_earns_exactly_these_tags(string $description, array $tags): void
    {
        $this->assertSame($tags, array_column(CardTextCheck::derivedTags($description, 'board_create_card'), 'tag'));
    }

    public function test_the_note_names_the_tag_and_why_in_kbcards_words_and_quotes_no_description_text(): void
    {
        $this->assertSame(
            [['tag' => 'operator-directed', 'note' => "board_create_card: the card gets the tag 'operator-directed', because the description says the operator asked for this card (IMPACT is REQUESTED and the REQUESTED BY line starts with \"the operator\")"]],
            CardTextCheck::derivedTags(self::HEAD.'REQUESTED BY: The operator, chat 2026-10-29: "a secret-ish phrase"', 'board_create_card'),
        );
    }

    public function test_a_rule_file_without_the_key_earns_no_tag(): void
    {
        $doc = self::vendored();
        $description = self::HEAD.'REQUESTED BY: operator, chat';
        $this->assertNotSame([], CardTextRules::fromJson((string) json_encode($doc), 'control')->derivedTags($description, 'v'), 'control: the vendored file must tag this description');

        unset($doc['description']['derived_tags']);

        $this->assertSame([], CardTextRules::fromJson((string) json_encode($doc), 'no key')->derivedTags($description, 'v'));
    }

    /** The rule is the file's: an edited copy tags what the copy says. */
    public function test_the_rule_is_read_from_the_file(): void
    {
        $doc = self::vendored();
        $doc['description']['derived_tags'][0]['tag'] = 'planted-tag';
        $doc['description']['derived_tags'][0]['leading_words'] = ['SOLA-PM'];
        $rules = CardTextRules::fromJson((string) json_encode($doc), 'edited');

        $this->assertSame(['planted-tag'], array_column($rules->derivedTags(self::HEAD.'REQUESTED BY: sola-pm, chat', 'v'), 'tag'));
        $this->assertSame([], $rules->derivedTags(self::HEAD.'REQUESTED BY: operator, chat', 'v'));
    }

    /**
     * @return array<string, array{\Closure(array<string, mixed>): array<string, mixed>, string}>
     */
    public static function unreadableDerivedTags(): array
    {
        $edit = static fn (string $key, mixed $value): \Closure => static function (array $d) use ($key, $value): array {
            $d['description']['derived_tags'][0][$key] = $value;

            return $d;
        };

        return [
            'not a list' => [function (array $d): array {
                $d['description']['derived_tags'] = ['tag' => 'x'];

                return $d;
            }, 'derived_tags is not a list'],
            'a kind the filing bar does not list' => [$edit('kind', 'ASKED'), 'derived_tags[0]'],
            'a lower-case line' => [$edit('line', 'requested by'), 'derived_tags[0]'],
            'no leading words' => [$edit('leading_words', []), 'derived_tags[0]'],
            'an empty tag' => [$edit('tag', ''), 'derived_tags[0]'],
            'a backslash inside a bracket in word_end_ere' => [$edit('word_end_ere', '([^\\.]|$)'), 'backslash inside a bracket expression'],
        ];
    }

    /** @param \Closure(array<string, mixed>): array<string, mixed> $edit */
    #[DataProvider('unreadableDerivedTags')]
    public function test_a_derived_tag_rule_this_reader_cannot_apply_is_refused_at_load(\Closure $edit, string $why): void
    {
        $doc = self::vendored();
        CardTextRules::fromJson((string) json_encode($doc), 'control');

        $this->expectException(CardTextRulesException::class);
        $this->expectExceptionMessage($why);
        CardTextRules::fromJson((string) json_encode($edit($doc)), 'edited');
    }

    /** @return array<string, mixed> */
    private static function vendored(): array
    {
        $doc = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/'.CardTextRules::VENDORED_PATH), true);
        self::assertIsArray($doc);

        return $doc;
    }
}
