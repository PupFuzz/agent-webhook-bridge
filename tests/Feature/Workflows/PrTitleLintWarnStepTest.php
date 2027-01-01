<?php

namespace Tests\Feature\Workflows;

use App\Bridge\Support\CardTokenGrammar;
use App\Bridge\Support\DlTokenGrammar;
use Tests\Support\PrTitleLintSteps;
use Tests\TestCase;

/**
 * The warn step of `pr-title-lint.yml`, tied to the token grammars and the runtime near-miss
 * probes. {@see PrTitleLintTest} holds the ties of its `good=` regex to the other steps'.
 */
class PrTitleLintWarnStepTest extends TestCase
{
    use PrTitleLintSteps;

    /**
     * The step warns iff `looks && ! good`, so a shape `looks` misses can never warn. The
     * accepted half shows that `! good` is the only thing that keeps the step quiet there.
     */
    public function test_the_looks_probe_recognises_every_shape_the_grammar_classifies(): void
    {
        $looks = $this->stepRegex(self::WARN_STEP, 'looks');

        foreach (CardTokenGrammar::VECTORS as $vector) {
            $this->assertTrue($this->grepMatches($looks, $vector),
                "'{$vector}' is invisible to the near-miss probe — it can never warn");
        }
    }

    /**
     * `looks` answers "does this text appear to name a card" in a second language. It is
     * compared over the UNION of both sides' separators: with the runtime's `probeVectors()`
     * alone, a separator removed from the runtime would leave the corpus too and go unseen.
     *
     * Bound: a multi-character separator added to the YAML alone is not seen. A two-character
     * cross product cannot close that, because `looks` needs no digit after the separator and is
     * looser than the runtime probe on purpose (`card-layout-rework` warns in CI only).
     */
    public function test_the_looks_predicate_and_the_runtime_probe_return_the_same_answer_set(): void
    {
        $looks = $this->stepRegex(self::WARN_STEP, 'looks');
        $corpus = array_values(array_unique(array_merge(
            CardTokenGrammar::probeVectors(),
            self::singleCharacterSeparatorVectors('card', '123'),
            ['supports card 2 in prose', 'card 123', 'cards 123', 'discards 5 items',
                'wildcards 3 more', 'scorecard_2', 'no token at all'],
        )));

        $probeRecognises = array_values(array_filter($corpus,
            fn (string $text) => CardTokenGrammar::looksLikeCardToken($text)));
        $lintRecognises = $this->grepMatchesAll($looks, $corpus);

        $this->assertNotEmpty($probeRecognises, 'the tie needs recognised shapes to compare');
        $this->assertNotSame(count($corpus), count($probeRecognises),
            'the tie needs unrecognised shapes, or it is [all-true] === [all-true]');
        $this->assertSame($probeRecognises, $lintRecognises,
            "the lint's `looks` predicate and the runtime near-miss probe disagree about which shapes appear to name a card");
    }

    /** The whole step on every vector, so a shape added to the grammar is covered at once. */
    public function test_the_step_warns_on_exactly_the_shapes_the_grammar_rejects(): void
    {
        foreach (CardTokenGrammar::VECTORS as $vector) {
            $this->assertSame(
                CardTokenGrammar::parse($vector) === null,
                $this->warned("Fix a thing {$vector}"),
                "'{$vector}' must warn iff the grammar does not parse it"
            );
        }
    }

    /**
     * The list is prose in YAML, which PHP cannot render, so each rejected ASCII shape must be named
     * there. The non-ASCII digits are described as a class instead.
     */
    public function test_the_warning_text_names_every_ascii_near_miss_the_grammar_rejects(): void
    {
        $message = $this->runWarnStep('Fix a thing card_123');
        $this->assertStringContainsString('::warning::', $message, 'positive control: the fixture must actually warn');
        $this->assertNotEmpty(CardTokenGrammar::rejected(), 'with nothing rejected this leg would assert nothing');

        foreach (CardTokenGrammar::rejected() as $vector) {
            if (preg_match('/^[\x20-\x7e]+$/', $vector) !== 1) {
                continue;   // covered by class, not by spelling — see the docblock
            }
            $this->assertStringContainsString($vector, $message,
                "the operator-facing warning must name the near-miss '{$vector}'");
        }
    }

    /** The grammar is `/i` and the step folds its inputs with `tr`: neither may change alone. */
    public function test_case_is_folded_on_both_sides(): void
    {
        foreach (CardTokenGrammar::VECTORS as $vector) {
            $upper = mb_strtoupper($vector);
            $this->assertSame(
                CardTokenGrammar::parse($vector) !== null,
                CardTokenGrammar::parse($upper) !== null,
                "the grammar must classify '{$upper}' as it classifies '{$vector}'"
            );
            $this->assertSame(
                $this->warned("Fix a thing {$vector}"),
                $this->warned("Fix a thing {$upper}"),
                "the lint must classify '{$upper}' as it classifies '{$vector}'"
            );
        }
    }

    /** Silences on purpose: prose, and the words the leading boundary protects. */
    public function test_does_not_warn_on_prose_or_embedded_words(): void
    {
        foreach (['supports card 2 in prose', 'Refactor the discard4524 helper',
            'Use a wildcard-2 match', 'a discard-1 path', 'no token at all'] as $text) {
            $this->assertNull(CardTokenGrammar::parse($text), "'{$text}' must not parse");
            $this->assertFalse($this->warned($text), "'{$text}' must NOT warn");
        }
    }

    public function test_the_branch_is_examined_not_only_the_title(): void
    {
        // The classifier reads the title or the head branch, so the lint must read both.
        $this->assertTrue($this->warned('a clean title', 'feat/card_3054-fix'));
        $this->assertFalse($this->warned('a clean title', 'card-5150-slug'));
    }

    public function test_the_warn_leg_never_fails_the_job(): void
    {
        // A non-zero exit would turn the warning into a merge gate.
        $three = "\u{0663}";
        [$rc] = $this->runStep(self::WARN_STEP, "card#{$three}", 'f');
        $this->assertSame(0, $rc, 'the near-miss leg must warn, never fail');
    }

    public function test_the_leg_is_unconditional_not_behind_the_branch_gate(): void
    {
        // The require step skips both branches, and the warning must still appear.
        $this->assertTrue($this->warned('Fix a thing card_3054', 'chore/docs'));
        $this->assertTrue($this->warned('Fix a thing card_3054', 'wip/no-id'));
    }

    /**
     * The limit: each arm reads the whole subject within its own stem, not token by token. An
     * accepted card token keeps the card arm quiet beside a malformed one, because that stem's
     * channel works; it does not quiet the DL arm, nor the reverse. The price: `card-5150` in
     * the branch hides that `card_3054` in the title moves nothing.
     */
    public function test_suppression_is_whole_subject_within_a_stem_not_across_stems(): void
    {
        $this->assertFalse($this->warned('Fix a thing card_3054', 'card-5150-some-slug'));
        $this->assertFalse($this->warned('card-5150 and also card_3054'));

        // Asserted on each arm's own text, so the warning is attributed to its arm.
        $this->assertStringContainsString('names a DL',
            $this->runWarnStep('Fix card-3410 handling of DL_272', 'f'),
            'an accepted card token must not quiet the DL arm');
        $this->assertStringContainsString('names a card',
            $this->runWarnStep('DL-272 fixes card_3054', 'f'),
            'an accepted DL token must not quiet the card arm');
    }

    /**
     * The lint's leading `(^|[^0-9a-z_])` and the grammar's `\b` must agree at the start of the
     * subject, mid-prose and inside a branch ref. The runtime probe is ASCII only, so for a
     * Unicode-digit DL this arm is the only surface that says anything.
     */
    public function test_the_warn_steps_accepted_dl_grammar_and_the_authority_return_the_same_answer_set(): void
    {
        $goodDl = $this->stepRegex(self::WARN_STEP, 'good_dl');

        $this->assertNotEmpty(DlTokenGrammar::accepted(), 'the tie needs accepted vectors to compare');
        $this->assertNotEmpty(DlTokenGrammar::rejected(), 'the tie needs rejected vectors to compare');

        foreach (['%s', 'fix a thing %s', 'feat/%s-slug'] as $shape) {
            $lintAccepts = $lintRejects = [];
            foreach (DlTokenGrammar::VECTORS as $vector) {
                if ($this->grepMatches($goodDl, sprintf($shape, $vector))) {
                    $lintAccepts[] = $vector;
                } else {
                    $lintRejects[] = $vector;
                }
            }

            $this->assertSame(DlTokenGrammar::accepted(), $lintAccepts,
                "rendered as '{$shape}': the lint's DL arm accepts a different set than the grammar does");
            $this->assertSame(DlTokenGrammar::rejected(), $lintRejects,
                "rendered as '{$shape}': the lint's DL arm rejects a different set than the grammar does");
        }
    }

    /**
     * The `looks` tie on the DL stem, over the union of both sides' separators for the same
     * reason, and with the same bound: `looks_dl` needs no digit after the separator, so
     * `feat/dl-only` warns in CI only.
     */
    public function test_the_looks_dl_predicate_and_the_runtime_probe_return_the_same_answer_set(): void
    {
        $looksDl = $this->stepRegex(self::WARN_STEP, 'looks_dl');
        $corpus = array_values(array_unique(array_merge(
            DlTokenGrammar::probeVectors(),
            self::singleCharacterSeparatorVectors('DL', '239'),
            ['mentions DL 239 in prose', 'DL 239', 'DLs 239', 'handles idl_239',
                'the middleware_2 rewrite', 'no token at all'],
        )));

        $probeRecognises = array_values(array_filter($corpus,
            fn (string $text) => DlTokenGrammar::looksLikeDlToken($text)));
        $lintRecognises = $this->grepMatchesAll($looksDl, $corpus);

        $this->assertNotEmpty($probeRecognises, 'the tie needs recognised shapes to compare');
        $this->assertNotSame(count($corpus), count($probeRecognises),
            'the tie needs unrecognised shapes, or it is [all-true] === [all-true]');
        $this->assertSame($probeRecognises, $lintRecognises,
            "the lint's `looks_dl` predicate and the runtime DL near-miss probe disagree about which shapes appear to name a DL");
    }

    /**
     * The ties above read regexes and stay green if the `if`/`echo` that uses them is gone;
     * this runs the step. Not "iff the grammar rejects it": `looks_dl` rightly cannot see
     * `IDL-239`, which the vectors hold.
     */
    public function test_the_step_warns_on_exactly_the_dl_shapes_it_sees_and_the_grammar_rejects(): void
    {
        $this->assertDlVectorsCannotTripTheCardArm();
        $looksDl = $this->stepRegex(self::WARN_STEP, 'looks_dl');

        $warned = 0;
        foreach (DlTokenGrammar::VECTORS as $vector) {
            $subject = "fix a thing {$vector}";
            $expected = $this->grepMatches($looksDl, $subject) && DlTokenGrammar::parse($subject) === null;
            $warned += $expected ? 1 : 0;

            $this->assertSame($expected, $this->warned($subject),
                "'{$vector}' must warn iff the step's own probe sees it and the grammar does not parse it");
        }
        $this->assertGreaterThan(0, $warned, 'a vector set expecting no warning at all would assert nothing');
    }

    /**
     * `warned()` only asks whether SOME warning was printed, so a DL vector with card-ish text
     * could be answered by the card arm.
     */
    private function assertDlVectorsCannotTripTheCardArm(): void
    {
        $this->assertSame([], array_values(array_filter(
            DlTokenGrammar::VECTORS,
            fn (string $v) => str_contains(mb_strtolower($v), 'card'),
        )), 'a DL vector carrying card-ish text would make the DL legs unattributable to the DL arm');
    }

    /**
     * This text is the only place that tells an author about a Unicode-digit DL, and it names
     * the class instead of printing a codepoint.
     */
    public function test_the_dl_warning_text_names_the_non_ascii_digit_class(): void
    {
        $three = "\u{0663}";
        $message = $this->runWarnStep("fix a thing DL-{$three}239");

        $this->assertStringContainsString('::warning::', $message, 'positive control: the fixture must actually warn');
        $this->assertNull(DlTokenGrammar::parse("DL-{$three}239"),
            'the grammar correlates a Unicode-digit DL to NOTHING — that silence is what this text covers');
        $this->assertStringContainsString('non-ASCII digits', $message,
            'the DL arm must name the class the runtime probe cannot see');
        $this->assertStringContainsString('DL-231', $message,
            'and cite the ratification that makes it ASCII-only');
        $this->assertStringContainsString('names a DL', $message,
            'the warning must be attributable to the DL arm, not read as the card arm\'s');
    }

    /**
     * The card arm's severity test fires the card arm only. This subject fires the DL arm only,
     * and the warning is asserted in the same run: an exit code of 0 from a step that printed
     * nothing would measure nothing.
     */
    public function test_the_dl_arm_never_fails_the_job(): void
    {
        $three = "\u{0663}";
        [$rc, $out] = $this->runStep(self::WARN_STEP, "fix a thing DL-{$three}239", 'f');

        $this->assertStringContainsString('names a DL', $out,
            'positive control: the DL arm must actually have fired, or the exit code is unattributed');
        $this->assertSame(0, $rc, 'the DL near-miss arm must warn, never fail — DL-234(c)');
    }
}
