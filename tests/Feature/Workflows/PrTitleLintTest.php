<?php

namespace Tests\Feature\Workflows;

use App\Bridge\Support\CardTokenGrammar;
use App\Bridge\Support\ClosureGrammar;
use App\Bridge\Support\DlTokenGrammar;
use App\Bridge\Support\NoCloseGrammar;
use App\Bridge\Support\RevertGrammar;
use App\Bridge\Writeback\PrOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\PrTitleLintSteps;
use Tests\TestCase;

/**
 * Runs the real bash of `.github/workflows/pr-title-lint.yml`: each step's `run:` block is
 * read from the YAML and driven under `bash`, so nothing here can drift from what CI runs.
 *
 * The workflow holds second implementations of the token grammars, because the job has no
 * checkout and cannot call PHP. So most tests are ties: both sides answer over the same
 * vectors at run time, and neither holds a copy of the other's verdicts. Where the gate
 * differs from the grammar on purpose, the difference is pinned by name.
 *
 * Here: the trigger list, the closure step, and what the steps have in common. The warn step
 * is in {@see PrTitleLintWarnStepTest}, the require step in {@see PrTitleLintRequireStepTest}.
 */
class PrTitleLintTest extends TestCase
{
    use PrTitleLintSteps;

    /**
     * Every `good='…'` / `token='…'` in every step, in file order. Found by the assigned NAME,
     * so a copy in a new step joins without an edit here.
     *
     * @return list<array{step:string,name:string,regex:string}>
     */
    private function cardTokenRegexAssignments(): array
    {
        $wf = Yaml::parseFile(base_path('.github/workflows/pr-title-lint.yml'));
        $found = [];
        foreach ($wf['jobs']['lint-title']['steps'] as $step) {
            $found = array_merge($found,
                $this->cardTokenRegexesIn((string) ($step['name'] ?? ''), (string) ($step['run'] ?? '')));
        }
        $this->assertNotEmpty($found, 'no card-token regex found anywhere in the workflow — the scan is broken, not the workflow');

        return $found;
    }

    /**
     * The scan over one script's text, so that a synthetic script can show it discriminates.
     *
     * @return list<array{step:string,name:string,regex:string}>
     */
    private function cardTokenRegexesIn(string $step, string $script): array
    {
        preg_match_all("/^\s*(good|token)='([^']*)'\s*$/m", $script, $m, PREG_SET_ORDER);

        return array_map(fn (array $hit) => ['step' => $step, 'name' => $hit[1], 'regex' => $hit[2]], $m);
    }

    /**
     * The steps that MATCH a card token: the population the scan above has to cover.
     *
     * @return list<string>
     */
    private function cardMatchingSteps(): array
    {
        $wf = Yaml::parseFile(base_path('.github/workflows/pr-title-lint.yml'));

        return array_values(array_map(
            fn (array $step) => (string) ($step['name'] ?? ''),
            array_filter($wf['jobs']['lint-title']['steps'],
                fn (array $step) => $this->scriptMatchesCardTokens((string) ($step['run'] ?? ''))),
        ));
    }

    /**
     * The card stem against a BRACKETED separator, which is a matcher and not the prose that
     * prints a token; comment lines do not count.
     */
    private function scriptMatchesCardTokens(string $script): bool
    {
        return preg_match('/card[(\[]\[?[-#]/', (string) preg_replace('/^\s*#.*$/m', '', $script)) === 1;
    }

    /**
     * Every `DL-<alnum>` spelling in a text. A delimited placeholder (`DL-<number>`) is not
     * collected, because it says nothing about the number of digits.
     *
     * @return list<string>
     */
    private static function dlSpellings(string $text): array
    {
        preg_match_all('/\bDL-[a-z0-9]+/i', $text, $m);

        return $m[0];
    }

    /**
     * Whether the gate RUNS at all. `synchronize` is not an input event, since a push changes
     * neither the title nor the branch name. It stays because GitHub creates no run for a PR
     * whose merge ref it cannot compute, and the push that clears the conflict is then the only
     * event that is not a human act. Removing it as redundant reopens that hole.
     *
     * This reads the committed trigger list. It does not measure GitHub's dispatch.
     */
    public function test_the_trigger_list_keeps_both_the_input_events_and_the_recovery_event(): void
    {
        $wf = Yaml::parseFile(base_path('.github/workflows/pr-title-lint.yml'));
        $types = $wf['on']['pull_request']['types'] ?? null;
        $this->assertIsArray($types, 'pr-title-lint.yml has no on.pull_request.types list to read');

        $required = [
            'opened' => 'the gate must run when the PR is first created',
            'reopened' => 'a reopened PR is a fresh merge decision and must be re-gated',
            'edited' => 'the title is an INPUT, and a title fix fires only `edited`',
            'synchronize' => 'RECOVERY: a PR opened while conflicting gets no runs at all, and the push that '
                .'clears the conflict is the only NON-HUMAN event left that can give this gate its first one '
                .'(card#7597)',
        ];

        foreach ($required as $type => $why) {
            $this->assertContains($type, $types, "on.pull_request.types has no '{$type}': {$why}");
        }
    }

    /**
     * Every step of the job, those a later change adds included. This reads the workflow
     * only, so it holds on a box without the locales the rows below need.
     */
    public function test_every_step_runs_under_the_collation_pin(): void
    {
        $steps = Yaml::parseFile(base_path('.github/workflows/pr-title-lint.yml'))['jobs']['lint-title']['steps'];
        $this->assertNotEmpty($steps);
        foreach ($steps as $step) {
            $this->assertSame('C.UTF-8', $this->declaredEnvOf($step)['LC_ALL'] ?? null,
                "'".($step['name'] ?? '')."' does not run under the C.UTF-8 pin — its bracket ranges are the runner's to resolve");
        }

        // No step of the workflow sets its own LC_ALL, so only a synthetic one can show that
        // the composition reads the step's block, and that the loop above would see it.
        $this->assertSame('en_US.UTF-8',
            $this->declaredEnvOf(['name' => 'synthetic', 'env' => ['LC_ALL' => 'en_US.UTF-8']])['LC_ALL'] ?? null,
            "a step's own LC_ALL must WIN over the job's — that is the order Actions composes them in");
        $this->assertSame('C.UTF-8', $this->declaredEnvOf(['name' => 'synthetic'])['LC_ALL'] ?? null,
            'a step declaring no env: must inherit the job pin');
    }

    /**
     * The scripts are still collation-sensitive, and the job's `LC_ALL` is what keeps the
     * runner's locale out of the verdict. So each row is measured on the script, on the step as
     * CI runs it, and on the step with the pin taken out of its declared `env:`.
     */
    #[DataProvider('collationLocales')]
    public function test_the_collation_pin_is_what_stops_the_runners_locale_deciding_a_verdict(string $ambient): void
    {
        $this->requireLocale($ambient);

        foreach (self::collationRows() as [$step, $title, $branch, $authority, $verdicts]) {
            $this->assertSame($authority, CardTokenGrammar::parse($title), "'{$title}': the card the writeback selects");

            $this->assertSame($verdicts[$ambient], $this->runStep($step, $title, $branch, $ambient)[0],
                "'{$title}': the SCRIPT's own answer under {$ambient} moved — its ranges are pinned, not narrowed");
            $this->assertSame($verdicts['C.UTF-8'], $this->runStepAsCi($step, $title, $branch, $ambient)[0],
                "'{$title}': under ambient {$ambient} the STEP must answer what C.UTF-8 answers");

            $env = $this->stepDeclaredEnv($step);
            unset($env['LC_ALL']);
            $this->assertSame($verdicts[$ambient],
                $this->runScriptText($this->stepScript($step), $title, $branch, $ambient, 'dev', $env)[0],
                "'{$title}': with the pin gone the runner's locale must decide again, or the pin is not what holds it");
        }
    }

    /**
     * [step, title, branch, the card the grammar selects, the SCRIPT's exit code per locale].
     *
     * @return list<array{string,string,string,int,array<string,int>}>
     */
    private static function collationRows(): array
    {
        return [
            // Trailing `([^0-9]|$)`: under a collation locale a Unicode digit after the id is
            // no boundary.
            [self::REQUIRE_STEP, 'card-4'."\u{0663}", 'fix/4-slug', 4, ['C.UTF-8' => 0, 'en_US.UTF-8' => 1]],
            // Leading `(^|[^0-9a-z_])`: here the range that widens is `a-z`, not the digits.
            [self::REQUIRE_STEP, "\u{e9}".'card-44', 'fix/44-slug', 44, ['C.UTF-8' => 0, 'en_US.UTF-8' => 1]],
            // A FALSE GREEN: the swallowed letter hides a foreign leftmost token, so the gate
            // certifies a merge that moves card 1234. The rows above cannot show it, because
            // each carries the branch's own card only.
            [self::REQUIRE_STEP, 'docs: port '."\u{e9}".'card-1234 guidance (card#9996)', 'fix/9996-slug', 1234,
                ['C.UTF-8' => 1, 'en_US.UTF-8' => 0]],
            // The same in the closure step: it answers about card 9996 while the writeback
            // would close 1234.
            [self::CLOSURE_STEP, 'docs: port '."\u{e9}".'card-1234 guidance (closes card#9996)', 'fix/9996-slug', 1234,
                ['C.UTF-8' => 1, 'en_US.UTF-8' => 0]],
        ];
    }

    /**
     * PHP cannot render into the YAML, so what is tied is that the step's text never restates
     * the digit grammar. `DL-NNNN` says "four digits"; `DL-<number>` says nothing about width,
     * and a real `DL-1234` can be checked.
     */
    public function test_the_require_steps_operator_text_never_restates_the_dl_digit_grammar(): void
    {
        // The collector must catch a bad spelling, or finding none would mean nothing.
        $historical = self::dlSpellings("Fix: add the relevant 'DL-NNNN' to the PR title.");
        $this->assertSame(['DL-NNNN'], $historical, 'the collector must see the spelling this leg exists to forbid');
        $this->assertNull(DlTokenGrammar::parse($historical[0]), 'and the grammar must reject it');

        foreach (self::dlSpellings($this->stepScript(self::REQUIRE_STEP)) as $spelling) {
            $this->assertNotNull(DlTokenGrammar::parse($spelling),
                "the step spells '{$spelling}' at operators: a letter-run standing in for the digits asserts a "
                .'digit count the grammar does not enforce — use a delimited placeholder or a real token');
        }
    }

    /**
     * Both exemption blocks must match the FOLDED branch, like everything after them. Matched
     * raw, `RELEASE/6822-slug` is a red that no title edit can clear. The control points the
     * `case` back at `$BRANCH`; the lower-case spelling is exempt under both.
     */
    public function test_the_exemption_arms_match_the_folded_branch_and_the_prior_code_did_not(): void
    {
        // A title without a token, so an enforced branch reds and names its id.
        $require = $this->stepScript(self::REQUIRE_STEP);
        $requireBefore = $this->withRawExemption($require);
        foreach (['release', 'sync', 'dependabot'] as $segment) {
            $lower = "{$segment}/6822-slug";
            foreach ([strtoupper($segment), ucfirst($segment)] as $shouted) {
                $upper = "{$shouted}/6822-slug";
                $this->assertSame('skip:exempt', $this->requireStepVerdict($upper), "'{$upper}' must be exempt");
                $this->assertSame('6822', $this->requireStepVerdict($upper, $requireBefore),
                    "'{$upper}' must be ENFORCED by the pre-change step, or this is no control for the fix");
            }
            $this->assertSame('skip:exempt', $this->requireStepVerdict($lower), "'{$lower}' must stay exempt");
            $this->assertSame('skip:exempt', $this->requireStepVerdict($lower, $requireBefore),
                "'{$lower}' was exempt before the change too — its verdict must not move");
        }

        // A title that correlates a card and closes nothing, so only the exemption can pass it.
        $closure = $this->stepScript(self::CLOSURE_STEP);
        $closureBefore = $this->withRawExemption($closure);
        $title = 'chore(release): v0.79.0 (card#8286)';
        foreach ([
            'release/v0.79.0' => 'RELEASE/v0.79.0',
            'sync/main-to-dev-post-v0.79.0' => 'SYNC/Main-To-Dev-Post-v0.79.0',
            'dependabot/composer/x-2.0' => 'Dependabot/composer/x-2.0',
            'revert-608-ci/8286-release-tag-check' => 'Revert-608-ci/8286-release-tag-check',
        ] as $lower => $upper) {
            $this->assertSame(0, $this->runScriptText($closure, $title, $upper)[0], "'{$upper}' must be exempt");
            $this->assertSame(1, $this->runScriptText($closureBefore, $title, $upper)[0],
                "'{$upper}' must RED on the pre-change step, or this is no control for the fix");
            $this->assertSame(0, $this->runScriptText($closure, $title, $lower)[0], "'{$lower}' must stay exempt");
            $this->assertSame(0, $this->runScriptText($closureBefore, $title, $lower)[0],
                "'{$lower}' was exempt before the change too — its verdict must not move");
        }
    }

    /** The step with its exemption `case` reading the raw branch. */
    private function withRawExemption(string $script): string
    {
        $before = str_replace('case "$branch_lc" in', 'case "$BRANCH" in', $script, $applied);
        $this->assertSame(1, $applied, 'the exemption no longer reads `case "$branch_lc" in` — this control is measuring nothing');

        return $before;
    }

    private function runClosureStep(string $title, string $branch): int
    {
        return $this->runStep(self::CLOSURE_STEP, $title, $branch)[0];
    }

    /**
     * (title, branch) pairs: closing forms, their misses, branches that name the card, and
     * titles with no closure question. It holds NO row of a family that
     * {@see disagreementRows()} declares to differ.
     *
     * @return list<array{0:string,1:string}>
     */
    private static function closureCorpus(): array
    {
        $rows = [];
        foreach ([
            'ci/8286-release-tag-check',
            'feat/8290-lane-model-check-warn',
            'chore/8142-regenerate-coverage-artifact',
            'card-8286-release-tag-check',
            'fix/card8286-release-tag-check',
            'card-security-sleep',
            'fix/decouple-check-name-from-runtime',
            // Names another card than the title correlates.
            'card-1234-other-work',
        ] as $branch) {
            foreach ([
                'ci: gate release-promote behind the tag it asserts (card#8286)',
                'ci: gate release-promote behind the tag it asserts (closes card#8286)',
                'ci: gate release-promote (fixes card#8286)',
                'ci: gate release-promote (resolved card#8286)',
                'ci: gate release-promote (closes: card#8286)',
                'ci: closes the bug in card#8286',
                'ci: gate (unfixes card#8286)',
                'ci: gate (closes card#1234) (card#8286)',
                // The only shape that separates "some card is closed" from "THIS card is closed": the
                // correlated card is 8286 and the closing form names 1234.
                'ci: gate (card#8286) (closes card#1234)',
                'ci: gate (closes card#82860)',
                'ci: bump both toolkit action pins to v0.31.0',
                'feat: two (closes card#8286, closes card#8290)',
                'feat: two (closes card#8286 and card#8290)',
            ] as $title) {
                $rows[] = [$title, $branch];
            }
        }

        return $rows;
    }

    /**
     * What the gate is for: the STEP's verdict against `ClosureGrammar::closesCard()` for the
     * card the title correlates. The branches that name a card red this if the gate ever takes
     * the branch as a closure claim.
     *
     * The tie covers the closure predicate, not the writeback, which refuses a merge for
     * reasons no title can show: an unmapped repo, an unreadable card, a pinned card. Nor does
     * it cover every title: the two sides differ on purpose on the families in
     * {@see test_the_enumerated_disagreement_families_point_the_direction_they_declare()}.
     */
    public function test_the_closure_step_and_the_runtime_predicate_return_the_same_verdict(): void
    {
        $agreed = $reds = 0;
        foreach (self::closureCorpus() as [$title, $branch]) {
            $id = CardTokenGrammar::parse($title);
            $runtime = $id !== null && ! ClosureGrammar::closesCard($title, $id);
            $this->assertSame($runtime, $this->runClosureStep($title, $branch) !== 0,
                "the gate and the bridge disagree on '{$title}' / '{$branch}': the bridge "
                .($runtime ? 'REFUSES' : 'moves').' the card');
            $agreed++;
            $reds += $runtime ? 1 : 0;
        }

        $this->assertGreaterThan(0, $reds, 'the corpus contains no PR the bridge would refuse — the tie measured nothing');
        $this->assertLessThan($agreed, $reds, 'the corpus contains no PR the bridge would move — the tie measured nothing');
    }

    /**
     * The titles on which the gate and the writeback differ, each row with the direction it is
     * declared to have. They answer different questions: must this author write a closure claim,
     * and does this merge claim the card is done. The verdict is derived from the two answers:
     *
     *  - `no-correlation`: the title names no card.
     *  - `agree-move`, `agree-red`: both sides answer alike.
     *  - `withheld`: the gate passes and the writeback keeps the card. Only a ruling may do
     *    this: the marker ({@see NoCloseGrammar}) or a revert ({@see RevertGrammar}).
     *  - `false-red`: the gate reds a merge that would move the card. Only the separators the
     *    step leaves out do this, and it costs the author a retitle.
     *
     * A new family goes here, with its direction, and each one that differs carries a control
     * row that agrees: without it any title the gate passes would satisfy the family.
     */
    public function test_the_enumerated_disagreement_families_point_the_direction_they_declare(): void
    {
        $seen = $families = [];
        foreach (self::disagreementRows() as [$title, $branch, $family, $declared]) {
            $id = CardTokenGrammar::parse($title);
            $moves = $id !== null && ClosureGrammar::closesCard($title, $id);
            $reds = $this->runClosureStep($title, $branch) !== 0;
            $measured = match (true) {
                $id === null => 'no-correlation',
                ! $reds && $moves => 'agree-move',
                $reds && ! $moves => 'agree-red',
                ! $reds => 'withheld',
                default => 'false-red',
            };

            $row = sprintf('family=%s title=%s branch=%s', $family, json_encode($title), $branch);
            $this->assertSame($declared, $measured,
                "{$row} answers '{$measured}', not the '{$declared}' its family declares — if that is a RULING, "
                .'declare it here and in DL-327; if it is not, it is the defect this leg exists to catch');
            if ($id === null) {
                $this->assertFalse($reds, "{$row} correlates no card, so no merge can withhold a move and the gate must skip it");
            }

            $seen[$measured] = ($seen[$measured] ?? 0) + 1;
            $families[$family][$measured] = ($families[$family][$measured] ?? 0) + 1;
        }

        foreach (['withheld' => ['marker', 'revert'], 'false-red' => ['separator']] as $verdict => $owners) {
            foreach ($families as $family => $counts) {
                if (($counts[$verdict] ?? 0) > 0) {
                    $this->assertContains($family, $owners,
                        "the '{$family}' family produces '{$verdict}' — a direction only ".implode('/', $owners).' is declared to produce');
                }
            }
        }

        foreach (['no-correlation', 'agree-move', 'agree-red', 'withheld', 'false-red'] as $verdict) {
            $this->assertArrayHasKey($verdict, $seen,
                "no row measured '{$verdict}' — the enumeration no longer covers it, so the direction claim is over an incomplete set");
        }

        foreach (['marker', 'revert', 'separator'] as $family) {
            $this->assertGreaterThan(0,
                ($families[$family]['agree-move'] ?? 0) + ($families[$family]['agree-red'] ?? 0),
                "the '{$family}' family carries no agreeing control row — any title the gate passes would satisfy it");
        }

        $declaredFamilies = array_keys($families);
        sort($declaredFamilies);
        $this->assertSame(['agree', 'dl', 'marker', 'revert', 'separator'], $declaredFamilies,
            'a declared family disappeared from the table — the direction claim above no longer covers what it names');
    }

    /**
     * [title, branch, family, declared verdict]. The marker spellings are derived from
     * `NoCloseGrammar::MARKER`, so the corpus follows a change of the literal.
     *
     * @return list<array{0:string,1:string,2:string,3:string}>
     */
    private static function disagreementRows(): array
    {
        $m = NoCloseGrammar::MARKER;
        $upper = strtoupper($m);
        $chars = str_split($m);
        $mixed = implode('', array_map(fn (string $c, int $i) => $i % 2 === 0 ? $c : strtoupper($c), $chars, array_keys($chars)));
        $rows = [];

        // MARKER: positions and spellings, on both branch shapes.
        foreach ([
            "feat: thing {$m} (closes card#8286)",
            "{$m} feat: thing (closes card#8286)",
            "feat: thing (closes card#8286) {$m}",
            "feat: thing {$upper} (closes card#8286)",
            "feat: thing {$mixed} (closes card#8286)",
            "docs: cite the ruling {$m} (card#8286)",
        ] as $title) {
            foreach (['card-8286-context', 'docs/8286-context'] as $branch) {
                $rows[] = [$title, $branch, 'marker', 'withheld'];
            }
        }
        // Its controls: near-spellings the grammar does not read as the marker.
        foreach ([str_replace('-', '', $m), '('.trim($m, '[]').')', substr($m, 0, -1).'!]'] as $near) {
            $rows[] = ["feat: thing {$near} (closes card#8286)", 'docs/8286-context', 'marker', 'agree-move'];
        }
        // The marker outranks the other families: it stops the gate before the separator is read,
        // and vetoes the closing form beside it.
        $rows[] = ["{$m} ci: gate closes\tcard#8286", 'fix/8286-x', 'marker', 'withheld'];
        $rows[] = ["feat: thing {$m} (closes DL-239) (card#8286)", 'docs/8286-context', 'marker', 'withheld'];

        // REVERT: the gate reads the quoted verb as a closing form; the writeback subtracts the
        // quoted span.
        $revert = 'Revert "feat: widget rework (closes card#8286)"';
        foreach (['fix/streaming-timeout', 'revert-611-card-8286-widget'] as $branch) {
            $rows[] = [$revert, $branch, 'revert', 'withheld'];
        }
        $rows[] = [lcfirst($revert), 'revert-611-card-8286-widget', 'revert', 'withheld'];
        $rows[] = ["{$revert} {$m}", 'fix/streaming-timeout', 'revert', 'withheld'];
        $rows[] = ['Revert "'.$revert.'"', 'fix/streaming-timeout', 'revert', 'withheld'];
        // Its controls. A marker INSIDE the quotes is subtracted with them, so the closing form
        // OUTSIDE stands.
        $rows[] = ['un'.lcfirst($revert), 'fix/streaming-timeout', 'revert', 'agree-move'];
        $rows[] = ["Revert \"feat: widget rework {$m}\" (closes card#8286)", 'fix/streaming-timeout', 'revert', 'agree-move'];
        $rows[] = ['feat: widget rework (closes card#8286)', 'fix/streaming-timeout', 'revert', 'agree-move'];

        // DL: alone it correlates no card; beside one it is no closure claim for that card.
        $rows[] = ['docs: record the ruling (DL-239)', 'docs/dl-239', 'dl', 'no-correlation'];
        $rows[] = ["docs: record the ruling {$m} (DL-239)", 'docs/dl-239', 'dl', 'no-correlation'];
        $rows[] = ['feat: thing (closes DL-239) (card#8286)', 'docs/8286-context', 'dl', 'agree-red'];
        $rows[] = ['feat: thing (closes DL-239) (card#8286)', 'card-8286-context', 'dl', 'agree-red'];

        // SEPARATOR: the grammar's `\s` admits these four and the step's enumerated class does not.
        foreach (["\t", "\v", "\f", "\r"] as $sep) {
            foreach (['fix/8286-x', 'fix/streaming-timeout'] as $branch) {
                $rows[] = ["ci: gate closes{$sep}card#8286", $branch, 'separator', 'false-red'];
            }
            $rows[] = ["ci: gate closes{$sep}card#8286", 'card-8286-context', 'separator', 'false-red'];
        }
        $rows[] = ['ci: gate closes card#8286', 'fix/8286-x', 'separator', 'agree-move'];

        // No ruling: the shapes the gate exists for.
        $rows[] = ['feat: thing (card#8286)', 'docs/8286-context', 'agree', 'agree-red'];
        $rows[] = ['feat: thing (card#8286)', 'card-8286-context', 'agree', 'agree-red'];
        $rows[] = ['feat: thing (closes card#8286)', 'docs/8286-context', 'agree', 'agree-move'];
        $rows[] = ['feat: thing (closes card#8286)', 'card-8286-context', 'agree', 'agree-move'];
        $rows[] = ['feat: closes the bug in card#8286', 'docs/8286-context', 'agree', 'agree-red'];
        $rows[] = ['feat: thing (closescard#8286)', 'docs/8286-context', 'agree', 'no-correlation'];
        $rows[] = ['chore: bump the lockfile', 'dependabot/npm/x', 'agree', 'no-correlation'];

        return $rows;
    }

    /** Titles and head branches of merged PRs whose cards did not move. */
    public function test_the_closure_step_reds_the_measured_defect(): void
    {
        foreach ([
            'ci: gate release-promote behind the tag it asserts (card#8286)' => 'ci/8286-release-tag-check',
            'feat(check): report the race a half-adopted lane model leaves open (card#8290)' => 'feat/8290-lane-model-check-warn',
            'docs(check): regenerate the golden coverage artifact against current dev (card#8142)' => 'chore/8142-regenerate-coverage-artifact',
            'test(security): the shell-injection assertion waits for the child (card#7233)' => 'card-security-sleep',
        ] as $title => $branch) {
            [$rc, $out] = $this->runStep(self::CLOSURE_STEP, $title, $branch);
            $this->assertSame(1, $rc, "'{$title}' must red — its merge moves nothing");
            $this->assertStringContainsString('::error::', $out);
            $this->assertStringContainsString((string) CardTokenGrammar::parse($title), $out,
                'the error must name the card the author has to act on');
        }
    }

    /** One per verb, taken from the grammar, so a new verb is covered at once. */
    public function test_the_closure_step_passes_every_closing_form_the_grammar_accepts(): void
    {
        $forms = array_values(array_filter(ClosureGrammar::accepted(),
            fn (string $v) => ClosureGrammar::closesCard($v, 123)));
        $this->assertNotEmpty($forms, 'no card-closing vectors to drive — this leg would measure nothing');

        foreach ($forms as $form) {
            $title = 'ci: gate release-promote ('.str_replace('123', '8286', $form).')';
            $this->assertSame(0, $this->runClosureStep($title, 'ci/8286-release-tag-check'),
                "'{$title}' carries a closing form the grammar accepts and must pass");
        }
    }

    /**
     * The branch selects the card and only the title closes it. The same branch with a closing
     * form in the title passes, so the red is about the missing claim.
     */
    public function test_a_branch_naming_the_card_no_longer_passes_the_gate(): void
    {
        foreach (['card-8286-slug', 'fix/card8286-slug', 'fix/card#8286-slug'] as $branch) {
            [$rc, $out] = $this->runStep(self::CLOSURE_STEP, 'ci: gate release-promote (card#8286)', $branch);
            $this->assertSame(1, $rc, "'{$branch}' names the card, and that no longer closes it");
            $this->assertStringContainsString('A head branch naming the card does not close it either', $out);
            $this->assertSame(0, $this->runClosureStep('ci: gate release-promote (closes card#8286)', $branch),
                "control: '{$branch}' with a closing form in the title passes");
        }
        $this->assertStringNotContainsString('release_base=', $this->stepScript(self::CLOSURE_STEP),
            'the step still reads the base — only the retired structural route needed it');
    }

    /**
     * A PR that cites a card it does not finish needs a way to say so, or this gate would push
     * authors into closing a card that is not done.
     */
    public function test_the_no_close_marker_is_what_passes_a_deliberate_non_closure(): void
    {
        $marker = '[no-close]';
        foreach ([$marker, strtoupper($marker)] as $spelling) {
            $this->assertSame(0, $this->runClosureStep("docs: cite the prior ruling {$spelling} (card#8286)", 'docs/8286-context'),
                "'{$spelling}' must declare a deliberate non-closure");
        }
        $this->assertSame(1, $this->runClosureStep('docs: cite the prior ruling (card#8286)', 'docs/8286-context'),
            'without the marker the same title must red, or the marker is not what passes it');
        $this->assertSame(1, $this->runClosureStep('docs: cite the prior ruling, no close intended (card#8286)', 'docs/8286-context'),
            'prose resembling the marker must not pass — the opt-out is a literal, not a grammar');
    }

    /**
     * The author who has to act reads THIS text, so it must say what the marker does at runtime.
     * Presence is asserted beside absence: silence would pass an absence check.
     */
    public function test_the_remediation_message_states_what_the_marker_now_does(): void
    {
        [$rc, $out] = $this->runStep(self::CLOSURE_STEP, 'docs: cite the prior ruling (card#8286)', 'docs/8286-context');
        $this->assertSame(1, $rc, 'the row that prints the remediation must red, or this leg reads no message at all');
        $this->assertStringContainsString(NoCloseGrammar::MARKER, $out,
            'the failure message must name the literal the author has to type');

        foreach (['nothing else', 'no part of the bridge', 'nothing at runtime', 'CI-only'] as $superseded) {
            $this->assertStringNotContainsStringIgnoringCase($superseded, $out,
                "the failure message still tells the author the marker is inert at runtime ('{$superseded}') — superseded by card#8344 / DL-327");
        }
        foreach (['withhold', 'writeback', 'merge'] as $present) {
            $this->assertStringContainsStringIgnoringCase($present, $out,
                "the failure message no longer states what the marker DOES at runtime ('{$present}') — an absence assertion alone would pass on silence");
        }
    }

    /**
     * An exempt branch whose title correlates a card and closes nothing must pass, and must red
     * without the `case` block. The quoted title is a bare mention on purpose: the gate would
     * read a quoted closing form and pass without the exemption.
     */
    public function test_the_exemption_block_is_what_passes_an_exempt_branch(): void
    {
        $script = $this->stepScript(self::CLOSURE_STEP);
        $stripped = preg_replace('/^case "\$branch_lc" in\n.*?^esac\n/ms', '', $script, 1, $count);
        $this->assertSame(1, $count, 'the exemption `case` block is gone or reshaped — this control measures nothing');
        $this->assertIsString($stripped);

        foreach ([
            'Revert "ci: gate release-promote (card#8286)"' => 'revert-608-ci/8286-release-tag-check',
            'chore(release): v0.79.0 (card#8286)' => 'release/v0.79.0',
            'chore: sync main to dev (card#8286)' => 'sync/main-to-dev-post-v0.79.0',
        ] as $title => $branch) {
            $this->assertSame(0, $this->runClosureStep($title, $branch), "'{$branch}' is exempt and must pass");
            $this->assertSame(1, $this->runScriptText($stripped, $title, $branch)[0],
                "'{$branch}' must red without the exemption, or the exemption is not what passes it");
        }
    }

    /**
     * The authority is `closedCardIds()` and not `hasClosure()`, because the step leaves out the
     * DL half on purpose. Three renderings, because the leading boundary is `(^|[^0-9a-z_])`
     * here and `\b` there.
     */
    public function test_the_closure_steps_grammar_and_the_authority_return_the_same_answer_set(): void
    {
        $closure = $this->stepRegex(self::CLOSURE_STEP, 'closure');

        $cardClosers = array_values(array_filter(ClosureGrammar::VECTORS,
            fn (string $v) => ClosureGrammar::closedCardIds($v) !== []));
        $others = array_values(array_filter(ClosureGrammar::VECTORS,
            fn (string $v) => ClosureGrammar::closedCardIds($v) === []));
        $this->assertNotEmpty($cardClosers, 'the tie needs card-closing vectors to compare');
        $this->assertNotEmpty($others, 'the tie needs non-closing vectors to compare');

        foreach (['%s', 'ci: gate a thing %s', 'ci: gate a thing (%s)'] as $shape) {
            $accepts = $rejects = [];
            foreach (ClosureGrammar::VECTORS as $vector) {
                if ($this->grepMatches($closure, sprintf($shape, $vector))) {
                    $accepts[] = $vector;
                } else {
                    $rejects[] = $vector;
                }
            }
            $this->assertSame($cardClosers, $accepts, "rendered as '{$shape}': the lint closes a different set than the grammar does");
            $this->assertSame($others, $rejects, "rendered as '{$shape}': the lint withholds a different set than the grammar does");
        }
    }

    /**
     * The curated vectors cannot show a character class that admits one separator the grammar
     * does not, or the reverse. So this spans every printable ASCII one, and the glued spelling.
     */
    public function test_the_closure_steps_verb_bridge_and_the_authority_agree_over_every_separator(): void
    {
        $closure = $this->stepRegex(self::CLOSURE_STEP, 'closure');

        $vectors = ['closescard#123'];
        for ($code = 0x20; $code <= 0x7E; $code++) {
            $vectors[] = 'closes'.chr($code).'card#123';
        }

        $authority = array_values(array_filter($vectors, fn (string $v) => ClosureGrammar::closesCard($v, 123)));
        $this->assertNotEmpty($authority, 'no separator closes — the tie measured nothing');
        $this->assertNotSame($vectors, $authority, 'every separator closes — the tie measured nothing');
        $this->assertSame($authority, $this->grepMatchesAll($closure, $vectors),
            'the lint and the grammar admit different separators between the verb and the token');
    }

    /** This step captures the id, so it needs a regex of its own beside `good=`. */
    public function test_the_closure_steps_token_and_the_authority_return_the_same_answer_set(): void
    {
        $token = $this->stepRegex(self::CLOSURE_STEP, 'token');

        foreach (['%s', 'fix a thing %s', 'ci: gate a thing (%s)'] as $shape) {
            $accepts = $rejects = [];
            foreach (CardTokenGrammar::VECTORS as $vector) {
                if ($this->grepMatches($token, sprintf($shape, $vector))) {
                    $accepts[] = $vector;
                } else {
                    $rejects[] = $vector;
                }
            }
            $this->assertSame(CardTokenGrammar::accepted(), $accepts, "rendered as '{$shape}': the closure step accepts a different set than the grammar does");
            $this->assertSame(CardTokenGrammar::rejected(), $rejects, "rendered as '{$shape}': the closure step rejects a different set than the grammar does");
        }
    }

    /**
     * ⚠ `_scanned_` in the name is the bound: the scan collects single-quoted `good=` / `token=`
     * assignments, so the require step's INLINE presence matcher is outside it and is pinned by
     * its own tests. {@see cardTokenRegexAssignments()} owns the predicate.
     */
    public function test_every_scanned_card_token_regex_in_this_workflow_answers_identically(): void
    {
        $found = $this->cardTokenRegexAssignments();
        $this->assertNotEmpty(CardTokenGrammar::accepted(), 'the tie needs accepted vectors to compare');
        $this->assertNotEmpty(CardTokenGrammar::rejected(), 'the tie needs rejected vectors to compare');

        // One step alone would compare a regex with itself.
        $this->assertGreaterThan(1, count(array_unique(array_column($found, 'step'))),
            'the card-token regexes all live in ONE step — this tie is comparing a regex against itself');
        $this->assertSame(
            [['step' => 'synthetic', 'name' => 'good', 'regex' => 'A'], ['step' => 'synthetic', 'name' => 'token', 'regex' => 'B']],
            $this->cardTokenRegexesIn('synthetic', "  good='A'\n  good_dl='X'\n  # token='commented'\n  token='B'\n  looks='Y'\n"),
            'control: the scan must collect both names, and neither the DL stem nor a commented-out line');

        // A regex renamed or quoted another way would leave the scan unseen, so every step that
        // matches card tokens must contribute an assignment. The require step's selection regex is
        // tied through this scan alone.
        $contributing = array_unique(array_column($found, 'step'));
        $this->assertTrue($this->scriptMatchesCardTokens("  sel='(^|[^0-9a-z_])card([-#][0123456789]+)'\n"),
            'control: a card-token matcher RENAMED out of the scan is still a step that matches card tokens');
        $this->assertFalse($this->scriptMatchesCardTokens("  # token='(^|[^0-9a-z_])card([-#]0)'\n  echo \"add card-123 or card#123 to the title\"\n"),
            'control: printing a card token, or discussing one in a comment, is not matching one');
        foreach ($this->cardMatchingSteps() as $step) {
            $this->assertContains($step, $contributing,
                "the '{$step}' step matches card tokens but contributes no `good=`/`token=` assignment the scan collects — a card-token regex renamed or re-quoted out of the tie answers to nothing");
        }

        $vectors = array_merge(CardTokenGrammar::VECTORS, self::singleCharacterSeparatorVectors('card', '123'));
        $answers = [];
        foreach ($found as $assignment) {
            $where = "{$assignment['step']} `{$assignment['name']}=`";
            $answers[$where] = $this->grepMatchesAll($assignment['regex'], $vectors);

            // Copies that agree with each other can still all be wrong, so each one is compared with
            // the grammar too. Three renderings, because the leading boundary is `(^|[^0-9a-z_])`
            // here and `\b` there.
            foreach (['%s', 'fix a thing %s', 'feat/%s-slug'] as $shape) {
                $accepts = [];
                foreach (CardTokenGrammar::VECTORS as $vector) {
                    if ($this->grepMatches($assignment['regex'], sprintf($shape, $vector))) {
                        $accepts[] = $vector;
                    }
                }
                $this->assertSame(CardTokenGrammar::accepted(), $accepts,
                    "{$where} rendered as '{$shape}': accepts a different set than the grammar does");
            }
        }

        $this->assertCount(1, array_unique(array_map('serialize', $answers)),
            'this workflow holds card-token regexes that answer differently: '.implode(', ', array_keys($answers)));
    }

    /**
     * A step that names another id than the grammar selects sends the author to close the wrong
     * card.
     */
    public function test_the_closure_step_names_the_card_the_grammar_would_select(): void
    {
        foreach ([
            'ci: gate a thing (card#8286)',
            'ci: gate a thing (card-8286)',
            'ci: gate a thing card8286 rework',
            'ci: gate (closes card#1234) (card#8286)',
            'ci: gate a thing (card#08286)',
        ] as $title) {
            $id = CardTokenGrammar::parse($title);
            $this->assertNotNull($id, "'{$title}' must correlate, or this row measures nothing");
            [, $out] = $this->runStep(self::CLOSURE_STEP, $title, 'ci/nothing-slug');
            $this->assertMatchesRegularExpression('/\bcard '.$id.'\b/', $out,
                "'{$title}': the step must name the id CardTokenGrammar selects");
        }
    }

    /**
     * A FALSE RED that is pinned on purpose. The closure step reads the TITLE's leftmost card,
     * and the writeback takes the head ref first, so on a `card` branch whose title cites another
     * card before its own the gate reds a merge that would move the right card. Repairing it
     * changes what the step accepts. The whole-step tie cannot see this, because it asks both
     * sides about the same leftmost id.
     */
    public function test_the_closure_step_reads_the_title_where_the_classifier_reads_the_head(): void
    {
        $this->bootClassifierMapping();
        $title = 'docs: port card#1234 guidance (closes card#9996)';
        $branch = 'card-9996-stage-attrs';

        $this->assertSame(9996, $this->classifierSelects($title, $branch),
            'the classifier selects the head ref\'s card');
        $this->assertTrue(ClosureGrammar::closesCard($title, 9996), 'and the title closes it');

        [$rc, $out] = $this->runStep(self::CLOSURE_STEP, $title, $branch);
        $this->assertSame(1, $rc, 'the pinned FALSE RED moved — the closure step now agrees with the classifier, so this pin is stale');
        $this->assertStringContainsString('correlates card 1234', $out,
            'the step names the title\'s leftmost card, which is the whole divergence');

        [$rc] = $this->runStep(self::CLOSURE_STEP, 'docs: port the guidance (closes card#9996) from card#1234', $branch);
        $this->assertSame(0, $rc, 'control: with the branch\'s card leftmost the two sides agree again');
    }

    /**
     * The step cannot render {@see ClosureGrammar::describe()}, so its quoted list is tied in
     * both directions: every form it quotes is accepted by the grammar and by its own regex, and
     * every verb the grammar accepts is in the list.
     */
    public function test_the_closure_steps_quoted_forms_agree_with_the_grammar(): void
    {
        $forms = $this->stepRegex(self::CLOSURE_STEP, 'forms');
        $closure = $this->stepRegex(self::CLOSURE_STEP, 'closure');

        $quoted = array_map('trim', explode(',', str_replace('ID', '123', $forms)));
        $this->assertNotEmpty($quoted);
        foreach ($quoted as $form) {
            $this->assertTrue(ClosureGrammar::closesCard($form, 123),
                "the message quotes '{$form}', which the grammar does not accept as a closure");
            $this->assertTrue($this->grepMatches($closure, $form),
                "the message quotes '{$form}', which the step's own regex does not match");
        }

        $stems = [];
        foreach (ClosureGrammar::accepted() as $vector) {
            $stems[strtolower(rtrim(explode(' ', $vector)[0], ':'))] = true;
        }
        $this->assertNotEmpty($stems, 'no verb stems derived — this leg would measure nothing');
        foreach (array_keys($stems) as $stem) {
            $this->assertStringContainsString($stem.' card#', $forms,
                "the grammar accepts '{$stem}' and the operator-facing list does not name it");
        }
    }

    /** No verdict turns on the base ref: the title alone closes a card. */
    public function test_the_closure_steps_verdict_does_not_turn_on_the_base(): void
    {
        foreach (['ci: gate release-promote (card#8286)' => 1, 'ci: gate (closes card#8286)' => 0] as $title => $rc) {
            foreach (['dev', PrOutcome::RELEASE_BASE] as $base) {
                $this->assertSame($rc, $this->runStep(self::CLOSURE_STEP, $title, 'card-8286-release-tag-check', null, $base)[0],
                    "'{$title}' against '{$base}'");
            }
        }
    }

    /**
     * Why the step does not write `[[:space:]]`: grep resolves it from locale data, and under
     * `C.UTF-8` and `en_US.UTF-8` it admits U+1680, U+2000, U+205F and U+3000, which
     * {@see ClosureGrammar} does not accept. Such a title would pass the gate and move no card.
     */
    public function test_the_enumerated_separator_answers_the_same_in_every_locale(): void
    {
        $closure = $this->stepRegex(self::CLOSURE_STEP, 'closure');
        $separators = ["\t", "\v", "\f", "\r", ' ', "\u{0085}", "\u{00a0}", "\u{1680}",
            "\u{2000}", "\u{2007}", "\u{202f}", "\u{205f}", "\u{3000}"];
        $vectors = array_map(fn (string $c) => 'closes'.$c.'card#123', $separators);
        $authority = array_values(array_filter($vectors, fn (string $v) => ClosureGrammar::closesCard($v, 123)));

        $this->assertNotEmpty($authority, 'no separator closes — this leg would measure nothing');
        $this->assertNotSame($vectors, $authority, 'every separator closes — this leg would measure nothing');

        // The control: if the class stops over-matching, the enumeration protects nothing.
        $overMatched = array_values(array_diff(
            $this->grepMatchesAll('(^|[^0-9a-z_])closes[[:space:]]card#123', $vectors, 'C.UTF-8'),
            $authority));
        $this->assertCount(4, $overMatched,
            'the locale-resolved [[:space:]] no longer admits separators the grammar rejects — re-measure before trusting the step comment');

        // Compared across locales and not with the grammar, which it is narrower than on purpose.
        $answers = [];
        foreach (array_filter(['C', 'C.UTF-8', 'en_US.UTF-8'], $this->localeIsInstalled(...)) as $locale) {
            $answers[$locale] = $this->grepMatchesAll($closure, $vectors, $locale);
        }
        $this->assertSame(array_fill_keys(array_keys($answers), $answers['C']), $answers,
            'the step closes a different set of separators depending on the runner locale');

        // The direction that matters: a subset reds a PR that would move; a superset greens one
        // that will not.
        $this->assertSame([], array_diff($answers['C'], $authority),
            'the step closes a separator the grammar rejects — a title that passes CI and moves no card');

        // The price, by name. Only TAB can reach a one-line PR title.
        $this->assertSame(['closes card#123'], $answers['C'],
            'the accepted separator set moved — re-derive the price the step comment states');
        $this->assertSame(["closes\tcard#123", "closes\vcard#123", "closes\fcard#123", "closes\rcard#123"],
            array_values(array_diff($authority, $answers['C'])),
            'the pinned false-RED set moved — the step comment now misstates the price');
        $this->assertSame(1, $this->runClosureStep("ci: gate closes\tcard#123", 'ci/123-x'),
            'end to end, a tab-separated closing form reds — the accepted false-RED direction');

        $this->requireLocale('en_US.UTF-8');
    }

    /**
     * The marker selects no card and warns about none. At runtime it does one thing, which
     * `NoCloseGrammarTest` owns: it vetoes a closing form. The last row is a near-spelling the
     * veto does not catch; the marker itself could not show that `close]` reaches no token.
     */
    public function test_the_opt_out_marker_is_inert_in_the_correlation_grammars(): void
    {
        $this->assertFalse($this->warned('docs: a thing [no-close]', 'docs/context'),
            'the opt-out marker trips the near-miss warning');
        $this->assertSame(0, $this->runRequireStep('docs: a thing [no-close] (card#8286)', 'docs/8286-context'),
            'the opt-out marker breaks the correlation-token step');
        $this->assertFalse(ClosureGrammar::hasClosure('docs: a thing [no-close]'),
            'the opt-out marker reads as a closing form to the runtime grammar');
        $this->assertFalse(ClosureGrammar::hasClosure('docs: a thing [no-close!] card#123'),
            'the bracketed `close` bridges to a token — measured on a near-spelling the veto does not catch');
    }

    /**
     * bash cannot read a PHP constant, so the workflow's copy is tied to it. The answer sets are
     * compared too: the step folds with `tr` and runs `grep -qF`, the runtime uses `stripos()`.
     */
    public function test_the_opt_out_literal_is_the_runtimes_and_both_engines_agree(): void
    {
        $this->assertSame(NoCloseGrammar::MARKER, $this->stepRegex(self::CLOSURE_STEP, 'optout'),
            'the workflow and the writeback would read different markers — a PR could opt out of CI and still be closed');

        $corpus = [
            'docs: cite the ruling [no-close] (card#8286)',
            'docs: cite the ruling [NO-CLOSE] (card#8286)',
            'docs: cite the ruling [No-Close] (card#8286)',
            '[no-close] docs: cite the ruling (card#8286)',
            'docs: cite the ruling (card#8286)[no-close]',
            'docs: cite the ruling (card#8286)',
            'docs: cite the ruling, no close intended (card#8286)',
            'docs: cite the ruling [noclose] (card#8286)',
            'docs: cite the ruling [no_close] (card#8286)',
            'docs: cite the ruling (no-close) (card#8286)',
            'docs: cite the ruling [no-close!] (card#8286)',
        ];
        $bash = $this->grepMatchesAll(NoCloseGrammar::MARKER, $corpus, matcher: 'F');
        $php = array_values(array_filter($corpus, fn (string $t) => NoCloseGrammar::marks($t)));

        $this->assertSame($bash, $php, 'the CI step and the writeback disagree about which titles carry the marker');
        // The corpus must split, or the two engines agree on nothing.
        $this->assertNotEmpty($php);
        $this->assertNotSame(count($corpus), count($php));

        // One difference, pinned: the runtime subtracts a quoted revert wrapper before it looks for
        // the marker and this step does not. CI then demands nothing, which cannot move a card.
        $quoted = 'Revert "docs: cite the ruling [no-close] (card#8286)" (closes card#456)';
        $this->assertSame([$quoted], $this->grepMatchesAll(NoCloseGrammar::MARKER, [$quoted], matcher: 'F'));
        $this->assertFalse(NoCloseGrammar::marks($quoted));
    }
}
