<?php

namespace Tests\Feature\Workflows;

use App\Bridge\Support\CardTokenGrammar;
use App\Bridge\Support\DlTokenGrammar;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PrTitleLintSteps;
use Tests\TestCase;

/**
 * The require step of `pr-title-lint.yml`: which branches it inspects, which card it selects,
 * and what it tells the author. {@see PrTitleLintTest} holds what it shares with the other steps.
 */
class PrTitleLintRequireStepTest extends TestCase
{
    use PrTitleLintSteps;

    /** Held once: a needle that drifts would turn an absence assertion into an empty pass. */
    private const DL_DIAGNOSTIC = "The title's 'DL-<number>' token is NOT a substitute";

    /**
     * [branch, the card id the step must EXTRACT or the arm that skips it, why]. The id is part of
     * the row because a predicate widened without its extraction names an id that exists nowhere.
     * The rows of the first three groups are head branches of merged PRs of this repo.
     *
     * Only `fix/2fa-enrollment`, `feat/oauth2-login` and `fix/cards-123-thing` are negative
     * controls for the width of the predicate; a wider one cannot reach the other `skip:no-id` rows.
     * The `skip:exempt` rows are synthetic: real exempt branches fail the predicate anyway.
     *
     * @var list<array{0:string,1:string,2:string}>
     */
    private const BRANCH_VERDICTS = [
        // A type segment and a bare id.
        ['fix/6100-changelog-gate-scope', '6100', 'the type-segment shape the gate always reached'],
        ['fix/6101-changelog-gate-quotepath', '6101', 'ditto'],
        ['fix/6056-changelog-gate-workflows-scope', '6056', 'ditto'],
        ['ci/5910-release-artifacts-gate', '5910', 'a two-letter type segment'],
        ['docsync/5952-audit-rewords', '5952', 'a type segment carrying no hyphen'],

        // No type segment.
        ['card-5538-drop-redundant-is-link', '5538', 'separated `card-` prefix, no type segment'],
        ['card6027-nearmiss-card-token-guard', '6027', 'glued `card` prefix, no type segment'],
        ['card5698-channel-token-fault', '5698', 'glued, and the slug repeats no id'],
        ['card-5721-bodyless-actor-attribution', '5721', 'separated'],

        // A type segment and a `card` prefix.
        ['fix/card6371-stage-aware-coord-card-create', '6371', 'type segment + glued prefix'],
        ['chore/card-5913-hard-gate-de-enumeration', '5913', 'type segment + separated prefix'],
        ['docs/card5584-http-fake-stacking-gotcha', '5584', 'type segment + glued prefix'],
        ['fix/card-6034-commonmark-bump', '6034', 'type segment + separated prefix'],

        // The step folds its inputs and its pattern is lowercase.
        ['FIX/CARD6371-Stage-Aware-Coord-Card-Create', '6371', 'the fold is what makes an upper-case branch reachable'],
        ['Card-5538-Drop-Redundant-Is-Link', '5538', 'and on the segment-less shape too'],

        // No card id.
        ['chore/docs', 'skip:no-id', 'a type segment and no digits anywhere'],
        ['wip/no-id', 'skip:no-id', 'ditto'],
        ['fix/decouple-check-name-from-runtime', 'skip:no-id', 'a real card-less merged branch'],
        ['docs-changelog-card-token-relocation-upgrading', 'skip:no-id', 'real, carries `card`, carries no id'],
        ['fix/card-token-grammar', 'skip:no-id', 'the `card-` prefix with a WORD after it, not an id'],
        ['fix/cards-123-thing', 'skip:no-id', 'the plural names no card in any spelling'],
        ['feat/oauth2-login', 'skip:no-id', 'digits glued into a word, no hyphen after'],
        ['fix/2fa-enrollment', 'skip:no-id', 'a segment OPENING with digits, no hyphen after'],
        ['docs/orientation-v0.35.0', 'skip:no-id', 'a version, and the digits do not open the segment'],

        // A FALSE RED, accepted: without both prefixes the shape is a bare leading `<digits>-`,
        // which a date-named branch has too. Loud rather than silent.
        ['2026-08-18-release-notes', '2026', 'DISCLOSED: a date-named branch reads as card 2026'],
        ['5538-bare-id-slug', '5538', 'the other side of the same cell — a bare id IS enforced'],

        // Exempt.
        ['release/6822-hotfix-slug', 'skip:exempt', 'release PRs consume the log, they do not name a card'],
        ['sync/6822-backport-slug', 'skip:exempt', 'ditto'],
        ['dependabot/6822-bump-slug', 'skip:exempt', 'automation carries no card'],
        // The exemption reads the folded branch, as the classifier does.
        ['RELEASE/6822-hotfix-slug', 'skip:exempt', 'an upper-case exempt segment is exempt too'],
        ['Sync/6822-backport-slug', 'skip:exempt', 'ditto, mixed case'],
        ['DEPENDABOT/6822-bump-slug', 'skip:exempt', 'ditto'],
    ];

    /** The require step reds the PR, so it must pass exactly the titles that move the card. */
    public function test_the_require_step_and_the_authority_agree_on_every_vector(): void
    {
        foreach (CardTokenGrammar::VECTORS as $vector) {
            $id = self::branchIdFor($vector);
            $title = "fix a thing {$vector}";
            $correlates = CardTokenGrammar::parse($title) === $id;

            $this->assertSame(
                $correlates,
                $this->runRequireStep($title, "fix/{$id}-slug") === 0,
                "the gate must pass '{$title}' iff the grammar correlates it to card {$id}"
            );
        }
    }

    /** The id only has to get the branch past the step's card-id test, so any will do for a vector without one. */
    private static function branchIdFor(string $vector): int
    {
        return preg_match('/\d+/', $vector, $m) === 1 ? (int) $m[0] : 123;
    }

    /**
     * A divergence from the grammar that is pinned on purpose: repairing it changes what the
     * gate accepts, which needs its own approval. Nothing writes ids with a leading zero. If
     * this reds, the divergence has moved; revisit the pin first, not the gate.
     */
    public function test_the_require_step_diverges_from_the_authority_on_a_leading_zero_id_pending_a_gate(): void
    {
        // A FALSE RED: the presence conjunct compares the literal `${card_id}`.
        $this->assertSame(123, CardTokenGrammar::parse('card#0123 fix'));
        $this->assertSame(1, $this->runRequireStep('card#0123 fix', 'fix/123-slug'));

        // Selection folds the zero as the grammar does, so PRESENCE alone is what reds.
        $this->assertStringContainsString('The writeback selects card 123 from',
            $this->runStep(self::REQUIRE_STEP, 'card#0123 fix', 'fix/123-slug')[1],
            'selection folds the leading zero as the grammar does — the divergence is presence-only');

        $this->assertSame(0, $this->runRequireStep('card#123 fix', 'fix/123-slug'),
            'control: no leading zero passes, so the literal compare is the cause');
    }

    /**
     * The step re-implements the writeback's selection rule in bash, so its answer is compared
     * with the REAL `GitHubPrCardMoveClassifier`'s on an `opened` event.
     */
    public function test_the_require_steps_selection_is_the_classifiers(): void
    {
        $this->bootClassifierMapping();

        // [title, head ref, which surface the rule must select from]
        $rows = [
            // The head ref outranks the title, also one that names another card.
            ['docs: port card#1234 guidance (card#8286)', 'card-8286-slug', 'head'],
            ['docs: port card#1234 guidance (card#8286)', 'card8286-slug', 'head'],
            ['a title naming nothing', 'fix/card8286-slug', 'head'],
            // Without a token in the ref the title's LEFTMOST one selects.
            ['docs: port card#1234 guidance (card#8286)', 'fix/8286-slug', 'title'],
            ['ci: gate a thing (card#8286)', 'fix/8286-slug', 'title'],
            ['ci: gate (closes card#1234) (card#8286)', 'fix/8286-slug', 'title'],
            ['ci: gate a thing card8286 rework', 'fix/8286-slug', 'title'],
            ['ci: gate a thing (card-8286)', 'fix/8286-slug', 'title'],
        ];

        $surfaces = [];
        $orderIsObservable = false;
        foreach ($rows as [$title, $head, $surface]) {
            $surfaces[$surface] = true;
            $expected = $this->classifierSelects($title, $head);
            // Rows for both surfaces do not measure their ORDER. That takes a title with a token
            // of its own that the classifier did not select.
            $titleToken = CardTokenGrammar::parse($title);
            $orderIsObservable = $orderIsObservable || ($titleToken !== null && $titleToken !== $expected);
            $this->assertNotNull($expected,
                "'{$title}' on '{$head}' must correlate at runtime, or this row measures nothing");

            $this->assertSame("The writeback selects card {$expected} from",
                $this->selectionLine($this->runStep(self::REQUIRE_STEP, $title, $head)[1]),
                "'{$title}' on '{$head}': the step must select the card the REAL classifier moves");
        }

        $this->assertSame(['head' => true, 'title' => true], $surfaces,
            'the corpus must exercise BOTH limbs of cardTokenResolution() — a title-only corpus leaves head-ref precedence untested');
        $this->assertTrue($orderIsObservable,
            'no row carries a title token of its own that the classifier did NOT select — the corpus covers both limbs but measures nothing about their ORDER');

        $this->assertNull($this->classifierSelects('a title naming nothing', 'fix/8286-slug'));
        $this->assertSame('The writeback selects no card',
            $this->selectionLine($this->runStep(self::REQUIRE_STEP, 'a title naming nothing', 'fix/8286-slug')[1]));
    }

    /**
     * The tie above only shows that the step PRINTS the classifier's card. This shows that the
     * selection conjunct carries the verdict: a title with two card tokens, the leftmost of
     * which is not the branch's, must red and name the card that would move.
     */
    public function test_the_selection_conjunct_and_its_order_are_what_carry_the_verdict(): void
    {
        $this->bootClassifierMapping();

        $title = 'docs: port card#1234 guidance into the gate header (card#8286)';
        $branch = 'fix/8286-slug';

        $this->assertSame(1234, $this->classifierSelects($title, $branch),
            'the premise: the writeback correlates the LEFTMOST token, which is not this branch\'s card');

        [$rc, $out] = $this->runStep(self::REQUIRE_STEP, $title, $branch);
        $this->assertSame(1, $rc, 'a title whose leftmost card token is not this branch\'s card must RED');
        $this->assertStringContainsString('card 1234', $out,
            'the error must NAME the card that would have been correlated instead — an unactionable red is worse than the green it replaced');
        $this->assertStringContainsString('card#8286', $out, 'and the card the author meant');

        // The same title with PRESENCE alone greens, so the red is the selection conjunct's.
        $this->assertSame(0, $this->runScriptText($this->presenceOnlyRequireStep(), $title, $branch)[0],
            'presence alone GREENS this title — that is the defect, and it is what the selection conjunct closes');

        // The conjunct is about order, not about citing a second card.
        $this->assertSame(0, $this->runRequireStep('docs: gate header (card#8286) porting card#1234 guidance', $branch),
            'with the branch\'s own token leftmost the same two cards must PASS — the conjunct is about ORDER, not about citing a second card');
    }

    /** The require step without its SELECTION conjunct: PRESENCE alone. */
    private function presenceOnlyRequireStep(): string
    {
        $script = str_replace(
            'if [ "$present" = 1 ] && [ -n "$card_id_n" ] && [ "$selected" = "$card_id_n" ]; then',
            'if [ "$present" = 1 ]; then',
            $this->stepScript(self::REQUIRE_STEP), $applied);
        $this->assertSame(1, $applied,
            'the selection conjunct is gone or reshaped — this control measures nothing');

        return $script;
    }

    /** The step's selection line, cut before the clause that names the surface it read. */
    private function selectionLine(string $out): string
    {
        if (preg_match('/^(The writeback selects (?:card \d+ from|no card))/m', $out, $m) !== 1) {
            $this->fail("the step printed no selection line:\n{$out}");
        }

        return $m[1];
    }

    /**
     * A DL alone selects no card in the writeback, so a title whose only token is a DL must red
     * and say why the DL did not count.
     */
    public function test_a_dl_token_is_not_a_correlation_token_for_this_branchs_card(): void
    {
        [$rc, $out] = $this->runStep(self::REQUIRE_STEP, 'refactor: one declaration for the stage attribute set (DL-273)', 'feat/9996-stage-attrs');
        $this->assertSame(1, $rc, 'a title whose ONLY token is a DL greened the gate: '.$out);
        $this->assertStringContainsString("neither 'card-9996' nor 'card#9996'", $out,
            'the refusal must name the token to add');
        $this->assertStringContainsString(self::DL_DIAGNOSTIC, $out,
            'a title that carries a DL and reds anyway must be told WHY the DL did not count');

        $this->assertSame(0, $this->runRequireStep('refactor: one declaration for the stage attribute set (card#9996)', 'feat/9996-stage-attrs'),
            'the same branch with card#9996 in the title must GREEN');

        // A DL beside the right card token takes nothing away.
        $this->assertSame(0, $this->runRequireStep('fix: one origin per v3 GET query parameter (card#6469) (DL-258)', 'fix/6469-body-origin'),
            'a foreign DL beside the correct card token must still GREEN');

        // The sentence must be silent without a DL, or it is not attributable to one.
        [$rc, $out] = $this->runStep(self::REQUIRE_STEP, 'fix a thing', 'fix/6469-body-origin');
        $this->assertSame(1, $rc);
        $this->assertStringNotContainsString(self::DL_DIAGNOSTIC, $out,
            'control: the DL diagnostic must be silent on a title that carries no DL, or it is not attributable');

        // The price, a false red: on a `card` branch the head ref alone would have moved the card.
        $this->assertSame(1, $this->runRequireStep('refactor: a thing (DL-273)', 'card-9996-stage-attrs'),
            'the disclosed price: a DL-only title on a card-stem branch reds too');
    }

    /**
     * bash arithmetic wraps on a token too long for an integer, so the step must print the digits it
     * read. Asserted on the message, because the verdict does not depend on it.
     */
    public function test_the_selection_line_names_the_token_it_read_at_any_length(): void
    {
        $long = str_repeat('9', 20);
        $wrapped = trim((string) shell_exec('bash -c '.escapeshellarg("echo \$((10#{$long}))")));
        $this->assertNotSame($long, $wrapped, 'the control: bash arithmetic really does wrap these digits');

        $out = $this->runStep(self::REQUIRE_STEP, "fix a thing card#{$long}", "fix/{$long}-slug")[1];
        $this->assertStringContainsString("The writeback selects card {$long} from", $out);
        $this->assertStringNotContainsString($wrapped, $out,
            'the step must not name a card that exists in neither engine');
    }

    /**
     * Each failure arm says only what is true of its own fault and gives advice that can be
     * followed. So each later arm also asserts that a sentence of another arm is absent.
     */
    public function test_each_failure_arm_states_only_what_is_true_of_its_own_fault(): void
    {
        $this->bootClassifierMapping();

        // Nothing selects this card.
        [$rc, $out] = $this->runStep(self::REQUIRE_STEP, 'refactor: a thing (DL-273)', 'feat/9996-stage-attrs');
        $this->assertSame(1, $rc);
        $this->assertStringContainsString('silently never moves', $out);
        $this->assertStringContainsString(self::DL_DIAGNOSTIC, $out);

        // The head ref already moves the card, so both sentences above would be false.
        $title = 'fix(check): escape foreign text at its producer, and make a value the bridge still matches on unprintable by type (closes card#9200, DL-366)';
        $branch = 'fix/card-9121-marker-trust';
        $this->assertSame(9121, $this->classifierSelects($title, $branch),
            'the premise: the writeback really does move this branch\'s card off the head ref');
        [$rc, $out] = $this->runStep(self::REQUIRE_STEP, $title, $branch);
        $this->assertSame(1, $rc, 'the gate still requires the title to carry the token — this leg is about the MESSAGE');
        $this->assertStringContainsString('the merge does move it', $out);
        $this->assertStringNotContainsString('silently never moves', $out,
            'refuted by the selection line the step printed three lines earlier');
        $this->assertStringNotContainsString(self::DL_DIAGNOSTIC, $out,
            'the DL sentence says the writeback may move a DIFFERENT card — it will not, it moves this one');

        // The token is present and first; its spelling is the fault.
        $this->assertNull(CardTokenGrammar::parse('fix a thing card4'),
            'the premise: a single-digit glued token parses to nothing');
        [$rc, $out] = $this->runStep(self::REQUIRE_STEP, 'fix a thing card4', 'fix/4-slug');
        $this->assertSame(1, $rc);
        $this->assertStringContainsString("Fix: write it as 'card#4'", $out);
        $this->assertStringNotContainsString('FIRST card token', $out,
            'the token IS first — the spelling is the fault, and this is the arm the reconciliation dropped');

        // The head ref selects another card, which no retitling can clear.
        $title = 'fix a thing (card#9996)';
        $branch = 'fix/9996-slug-card-1234';
        $this->assertSame(1234, $this->classifierSelects($title, $branch),
            'the premise: a second token in the ref outranks the title');
        [$rc, $out] = $this->runStep(self::REQUIRE_STEP, $title, $branch);
        $this->assertSame(1, $rc);
        $this->assertStringContainsString('rename the branch', $out);
        $this->assertStringNotContainsString('FIRST card token', $out,
            'retitling cannot clear a head-ref selection — an author following this loops on a red gate');

        // The same fault from the title, so the advice above depends on the surface.
        [$rc, $out] = $this->runStep(self::REQUIRE_STEP, 'docs: port card#1234 guidance (card#9996)', 'fix/9996-slug');
        $this->assertSame(1, $rc);
        $this->assertStringContainsString('FIRST card token', $out);
        $this->assertStringNotContainsString('rename the branch', $out);
    }

    /**
     * No DL satisfies this gate, but the step still matches one to explain the red, so that
     * pattern is tied to the authority too.
     */
    public function test_the_require_steps_dl_diagnostic_agrees_with_the_authority(): void
    {
        $this->assertNotEmpty(DlTokenGrammar::accepted(), 'the comparison needs accepted vectors');
        $this->assertNotEmpty(DlTokenGrammar::rejected(), 'the comparison needs rejected vectors');

        foreach (DlTokenGrammar::VECTORS as $vector) {
            $title = "fix a thing {$vector}";
            [$rc, $out] = $this->runStep(self::REQUIRE_STEP, $title, 'fix/999-slug');

            $this->assertSame(1, $rc,
                "'{$vector}': a DL is not a correlation token for this branch's card and must not green the gate");
            $this->assertSame(DlTokenGrammar::parse($title) !== null, str_contains($out, self::DL_DIAGNOSTIC),
                "the step must name the DL in its failure text for '{$title}' iff the DL grammar parses it");
        }

        // Named shapes on both sides of four digits, so the width does not hang on the vectors.
        $this->assertStringContainsString(self::DL_DIAGNOSTIC,
            $this->runStep(self::REQUIRE_STEP, 'fix a thing DL-12345', 'fix/999-slug')[1],
            'the widened bound is what closed the pinned divergence — 5 digits get the diagnostic');
        $this->assertStringContainsString(self::DL_DIAGNOSTIC,
            $this->runStep(self::REQUIRE_STEP, 'fix a thing DL-1234', 'fix/999-slug')[1],
            'control: and 4 digits still do, so the widening added a case rather than moving one');
    }

    /**
     * bash resolves a bracket RANGE inside `[[ =~ ]]` by collation: under a UTF-8 collation
     * locale U+0663 falls inside `[0-9]`, and the step would claim a DL the classifier does not
     * read. The exit code cannot show this, because no DL greens the gate.
     */
    #[DataProvider('collationLocales')]
    public function test_the_require_steps_dl_diagnostic_matches_ascii_digits_only_in_every_locale(string $locale): void
    {
        $this->requireLocale($locale);
        $title = "fix a thing DL-\u{0663}";
        $this->assertNull(DlTokenGrammar::parse($title), 'the classifier correlates a Unicode-digit DL to nothing');

        $this->assertStringNotContainsString(self::DL_DIAGNOSTIC,
            $this->runStep(self::REQUIRE_STEP, $title, 'fix/999-slug', $locale)[1],
            "under {$locale} the step must not claim it saw a DL the grammar correlates to nothing");

        // The same step with a RANGE for its digits: it matches under en_US.UTF-8 only, so
        // the enumeration is what keeps the sentence away and the locale is the variable.
        $ranged = $this->mutatedRequireStep('dl-[0123456789]+', 'dl-[0-9]+');
        $this->assertSame($locale === 'en_US.UTF-8',
            str_contains($this->runScriptText($ranged, $title, 'fix/999-slug', $locale)[1], self::DL_DIAGNOSTIC),
            "under {$locale} a digit RANGE no longer answers by collation — the enumeration is not what is measured here");

        // GNU grep reads the same range as ASCII, so bash's engine is the cause.
        $this->assertSame([], $this->grepMatchesAll('(^|[^0-9a-z_])dl-[0-9]+', [$title], $locale),
            'control: the same bracket range under grep -E must not match');
    }

    /**
     * The DL sentence has no trailing boundary, so a Unicode digit after the number cannot
     * take it away. Measured on the script, where the pin is not what does the work.
     */
    #[DataProvider('collationLocales')]
    public function test_the_require_step_names_a_dl_that_a_unicode_digit_follows(string $locale): void
    {
        $this->requireLocale($locale);
        $title = 'fix dl-1234'."\u{0663}";

        $this->assertSame('DL-1234', DlTokenGrammar::parse($title), 'the premise: the authority parses it');
        $this->assertStringContainsString(self::DL_DIAGNOSTIC,
            $this->runStep(self::REQUIRE_STEP, $title, 'fix/999-slug', $locale)[1],
            "'{$title}' must be named to the author under {$locale}");
    }

    /**
     * The branch test decides whether the step enforces at all. Its `[0-9]` stays a RANGE:
     * enumerating it would skip a Unicode-digit branch in every locale, which makes the gate
     * more permissive.
     */
    #[DataProvider('collationLocales')]
    public function test_the_collation_pin_decides_whether_a_unicode_digit_branch_is_enforced(string $ambient): void
    {
        $this->requireLocale($ambient);
        $title = 'a title with no token at all';
        $branch = 'fix/'."\u{0663}".'-slug';

        $this->assertSame($ambient === 'en_US.UTF-8' ? 1 : 0, $this->runRequireStep($title, $branch, $ambient),
            "the SCRIPT's own scope under {$ambient} moved");
        $this->assertSame(0, $this->runStepAsCi(self::REQUIRE_STEP, $title, $branch, $ambient)[0],
            "under ambient {$ambient} the STEP must skip the branch — the pin decides its scope");
    }

    /**
     * Under `en_US.UTF-8` a Unicode-digit branch reads as a card branch, and the selection scan,
     * which enumerates its digits, parses nothing. Both ids are then empty, and `[ "" = "" ]` is
     * true: without the `-n` clause the step would certify a merge that moves no card. The other
     * mutations of this line span the whole conjunct, so this is the only test that sees it.
     */
    public function test_the_empty_id_conjunct_is_what_reds_a_unicode_digit_branch_at_the_verdict(): void
    {
        $title = 'fix: a thing (card#'."\u{0663}".')';
        $branch = 'fix/'."\u{0663}".'-slug';

        // The premise: the writeback selects nothing.
        $this->assertNull(CardTokenGrammar::parse($title), 'the grammar must parse no token, or this is not the shape');
        $this->assertNull($this->classifierSelects($title, $branch), 'and the real classifier must emit no move target');

        // The branch test skips under C.UTF-8, so the collation is the cause below.
        $this->assertSame(0, $this->runRequireStep($title, $branch, 'C.UTF-8'),
            'under C.UTF-8 the branch carries no card id and the step skips before any of this');

        $this->requireLocale('en_US.UTF-8');
        [$rc, $out] = $this->runStep(self::REQUIRE_STEP, $title, $branch, 'en_US.UTF-8');
        $this->assertSame(1, $rc, "under en_US.UTF-8 the step must REFUSE — it is being asked to certify a merge that moves nothing:\n".$out);
        $this->assertStringContainsString('selects no card from either surface', $out);
        $this->assertStringNotContainsString('AND that is the card the writeback selects', $out,
            'the step claimed the writeback selects the branch\'s card while its own selection line said otherwise');

        // Only the `-n` clause is removed, and the compare must survive, or the script would green
        // for another reason.
        $script = preg_replace('/ && \[ -n "\$card_id_n" \]/', '', $this->stepScript(self::REQUIRE_STEP), 1, $applied);
        $this->assertSame(1, $applied,
            'the `-n "$card_id_n"` conjunct is gone or reshaped — this control measures nothing, and its absence is the defect');
        $this->assertStringContainsString('[ "$selected" = "$card_id_n" ]', (string) $script,
            'the mutation removed more than the `-n` clause — a control that also drops the selection compare greens for the wrong reason');

        [$mutRc, $mutOut] = $this->runScriptText((string) $script, $title, $branch, 'en_US.UTF-8');
        $this->assertSame(0, $mutRc, 'the conjunct-stripped script must GREEN this fixture — otherwise the shipped red is not attributable to it');
        $this->assertStringContainsString('AND that is the card the writeback selects', $mutOut,
            'and it must green with the false claim, which is the sentence the conjunct exists to prevent');
    }

    public function test_the_require_step_skips_branches_with_no_card_id(): void
    {
        foreach (['dependabot/composer/x-2.0', 'release/v0.71.0', 'chore/docs'] as $branch) {
            $this->assertSame(0, $this->runRequireStep('a title with no token at all', $branch),
                "branch '{$branch}' must be skipped, not failed");
        }

        $this->assertSame(1, $this->runRequireStep('a title with no token at all', 'card-5150-slug'),
            'the segment-less `card-<id>-slug` spelling is ENFORCED now, not skipped');
    }

    public function test_the_require_step_classifies_and_extracts_over_the_branch_corpus(): void
    {
        // An emptied bucket would reduce this test to the other half without a word.
        foreach (['skip:no-id', 'skip:exempt'] as $verdict) {
            $this->assertNotEmpty($this->branchRowsExpecting($verdict),
                "the corpus has no {$verdict} rows left — the leg would assert only the enforced half");
        }
        $this->assertNotEmpty(array_filter(self::BRANCH_VERDICTS, fn (array $r) => ctype_digit($r[1])),
            'the corpus has no enforced rows left');

        foreach (self::BRANCH_VERDICTS as [$branch, $expected, $why]) {
            $this->assertSame($expected, $this->requireStepVerdict($branch),
                "branch '{$branch}' — {$why}");
        }
    }

    private function branchRowsExpecting(string $verdict): array
    {
        return array_values(array_filter(self::BRANCH_VERDICTS, fn (array $r) => $r[1] === $verdict));
    }

    /**
     * A predicate without the `card` prefix must skip every shape that has one, or the corpus
     * above is no evidence for the prefix. The rows without it are the same under both.
     */
    public function test_the_pre_fix_predicate_skips_the_two_measured_evasion_shapes(): void
    {
        // Predicate and extraction change as a PAIR: the narrow predicate captures nothing, so the
        // shipped `${BASH_REMATCH[3]}` beside it would die on `set -u` instead of skipping.
        $reverted = str_replace(
            ['^([a-z-]+/)?(card-?)?([0-9]+)-', 'card_id="${BASH_REMATCH[3]}"'],
            ['^[a-z-]+/[0-9]+-', 'card_id="${branch_lc#*/}"'."\n".'card_id="${card_id%%-*}"'],
            $this->stepScript(self::REQUIRE_STEP), $applied);
        $this->assertSame(2, $applied, 'the pre-fix predicate/extraction pair is gone or renamed — this control measures nothing');

        $evaders = ['card-5538-drop-redundant-is-link', 'card6027-nearmiss-card-token-guard',
            'card5698-channel-token-fault', 'card-5721-bodyless-actor-attribution',
            'fix/card6371-stage-aware-coord-card-create', 'chore/card-5913-hard-gate-de-enumeration',
            'docs/card5584-http-fake-stacking-gotcha', 'fix/card-6034-commonmark-bump'];

        foreach ($evaders as $branch) {
            $this->assertSame('skip:no-id', $this->requireStepVerdict($branch, $reverted),
                "'{$branch}' must be SKIPPED by the old predicate — that silence is what card#6822 measured");
            $this->assertNotSame('skip:no-id', $this->requireStepVerdict($branch),
                "'{$branch}' must be ENFORCED by the shipped predicate");
        }

        foreach (['fix/6100-changelog-gate-scope', 'ci/5910-release-artifacts-gate'] as $branch) {
            $this->assertSame($this->requireStepVerdict($branch, $reverted), $this->requireStepVerdict($branch),
                "control: '{$branch}' was already enforced and must extract the same id under both predicates");
        }
    }

    /**
     * An extraction that chops the string beside the wide predicate reds the PR and tells the
     * author to add a token for an id that does not exist.
     */
    public function test_extraction_is_tied_to_the_predicate_not_re_derived(): void
    {
        $desynced = $this->mutatedRequireStep(
            'card_id="${BASH_REMATCH[3]}"',
            'card_id="${branch_lc#*/}"'."\n".'          card_id="${card_id%%-*}"',
        );

        // Named exactly: "it differs" would pass on any garbage.
        $this->assertSame('card6371', $this->requireStepVerdict('fix/card6371-stage-aware-coord-card-create', $desynced));
        $this->assertSame('card', $this->requireStepVerdict('chore/card-5913-hard-gate-de-enumeration', $desynced));
        $this->assertSame('card6027', $this->requireStepVerdict('card6027-nearmiss-card-token-guard', $desynced));
        $this->assertSame('card', $this->requireStepVerdict('card-5538-drop-redundant-is-link', $desynced));

        $this->assertSame('6371', $this->requireStepVerdict('fix/card6371-stage-aware-coord-card-create'));
        $this->assertSame('5913', $this->requireStepVerdict('chore/card-5913-hard-gate-de-enumeration'));
        $this->assertSame('6027', $this->requireStepVerdict('card6027-nearmiss-card-token-guard'));
        $this->assertSame('5538', $this->requireStepVerdict('card-5538-drop-redundant-is-link'));
    }

    /** One mutation for each axis that could widen the predicate, each with the rows it flips. */
    public function test_each_predicate_axis_is_what_keeps_a_card_less_branch_out(): void
    {
        // The trailing `-` separates an id before a slug from digits that run into a word.
        $noHyphen = $this->mutatedRequireStep('^([a-z-]+/)?(card-?)?([0-9]+)-', '^([a-z-]+/)?(card-?)?([0-9]+)');
        $this->assertSame('skip:no-id', $this->requireStepVerdict('fix/2fa-enrollment'));
        $this->assertSame('2', $this->requireStepVerdict('fix/2fa-enrollment', $noHyphen),
            'without the trailing hyphen `2fa` reads as card 2 — that is what the hyphen excludes');

        // Without the `^`, digits and a hyphen anywhere in the name qualify.
        $noAnchor = $this->mutatedRequireStep('^([a-z-]+/)?(card-?)?([0-9]+)-', '([a-z-]+/)?(card-?)?([0-9]+)-');
        foreach (['feat/oauth2-login' => '2', 'fix/cards-123-thing' => '123'] as $branch => $wrongId) {
            $this->assertSame('skip:no-id', $this->requireStepVerdict($branch));
            $this->assertSame($wrongId, $this->requireStepVerdict($branch, $noAnchor),
                "unanchored, '{$branch}' reads as card {$wrongId} — the anchor is what excludes it");
        }

        // The enforced rows must not depend on either axis.
        foreach (['fix/6100-changelog-gate-scope', 'card-5538-drop-redundant-is-link',
            'fix/card6371-stage-aware-coord-card-create'] as $branch) {
            $expected = $this->requireStepVerdict($branch);
            $this->assertSame($expected, $this->requireStepVerdict($branch, $noHyphen), "'{$branch}' under axis 1");
            $this->assertSame($expected, $this->requireStepVerdict($branch, $noAnchor), "'{$branch}' under axis 2");
        }
    }

    /**
     * The exemption matters only for a branch the predicate would accept, so without its `case`
     * block the synthetic rows must be enforced.
     */
    public function test_the_automation_exemption_is_what_skips_a_card_id_shaped_exempt_branch(): void
    {
        $script = $this->stepScript(self::REQUIRE_STEP);
        // Column 0: the YAML parser has removed the block's indentation.
        $noExemption = preg_replace('/^case "\$branch_lc" in\n.*?\nesac\n/ms', '', $script, 1, $count);
        $this->assertSame(1, $count, 'the exemption `case` block is gone or reshaped — this control measures nothing');

        foreach ($this->branchRowsExpecting('skip:exempt') as [$branch, , $why]) {
            $this->assertSame('skip:exempt', $this->requireStepVerdict($branch), "'{$branch}' — {$why}");
            $this->assertSame('6822', $this->requireStepVerdict($branch, $noExemption),
                "'{$branch}' must satisfy the card-id predicate once the exemption is removed, or it is not a control for it");
        }
    }

    /**
     * The pattern is lowercase, so without the `tr` fold an upper-case branch goes unreachable,
     * with a type segment and without one.
     */
    public function test_the_branch_fold_is_what_reaches_an_upper_case_card_branch(): void
    {
        $unfolded = $this->mutatedRequireStep(
            'branch_lc=$(printf \'%s\' "$BRANCH" | tr \'[:upper:]\' \'[:lower:]\')',
            'branch_lc="$BRANCH"');

        foreach (['FIX/CARD6371-Stage-Aware-Coord-Card-Create' => '6371',
            'Card-5538-Drop-Redundant-Is-Link' => '5538'] as $branch => $id) {
            $this->assertSame($id, $this->requireStepVerdict($branch),
                "'{$branch}' must extract {$id} — the step folds its inputs");
            $this->assertSame('skip:no-id', $this->requireStepVerdict($branch, $unfolded),
                "'{$branch}' must go unreachable without the fold, or the fold is not what carries the answer");
        }
    }

    /** One mutation of the real require step. It must land, or the control measures nothing. */
    private function mutatedRequireStep(string $from, string $to): string
    {
        $script = str_replace($from, $to, $this->stepScript(self::REQUIRE_STEP), $applied);
        $this->assertSame(1, $applied,
            "the require step no longer contains '{$from}' — this control is measuring nothing");

        return $script;
    }
}
