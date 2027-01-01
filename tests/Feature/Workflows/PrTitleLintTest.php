<?php

namespace Tests\Feature\Workflows;

use App\Bridge\Classifiers\GitHubPrCardMoveClassifier;
use App\Bridge\Dispatch\Actor;
use App\Bridge\Dispatch\ClassifyContext;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\CardTokenGrammar;
use App\Bridge\Support\ClosureGrammar;
use App\Bridge\Support\DlTokenGrammar;
use App\Bridge\Support\NoCloseGrammar;
use App\Bridge\Support\RevertGrammar;
use App\Bridge\Writeback\PrOutcome;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Runs the real bash of `.github/workflows/pr-title-lint.yml`: each step's `run:` block is
 * read from the YAML and driven under `bash`, so nothing here can drift from what CI runs.
 *
 * The workflow holds second implementations of the token grammars, because the job has no
 * checkout and cannot call PHP. So most tests are ties: both sides answer over the same
 * vectors at run time, and neither holds a copy of the other's verdicts. Where the gate
 * differs from the grammar on purpose, the difference is pinned by name.
 */
class PrTitleLintTest extends TestCase
{
    private const REQUIRE_STEP = 'Require the card# token the writeback SELECTS';

    /**
     * Held once: a hand-copied needle that drifts would turn an absence assertion into a pass
     * that measured nothing.
     */
    private const DL_DIAGNOSTIC = "The title's 'DL-<number>' token is NOT a substitute";

    /**
     * [branch, the card id the step must EXTRACT or the arm that skips it, why].
     *
     * The id is part of each row because a predicate widened without its extraction reds the PR
     * and then names an id that exists nowhere. The rows of the first three groups are head
     * branches of merged PRs of this repo.
     *
     * Only `fix/2fa-enrollment`, `feat/oauth2-login` and `fix/cards-123-thing` are negative
     * controls for the width of the predicate: a wider one reaches them. The other `skip:no-id`
     * rows hold no digits followed by a hyphen, so they only cover the population.
     *
     * The `skip:exempt` rows are synthetic: real exempt branches fail the card-id predicate
     * anyway and would pass without the exemption.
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

    /** One whole step of the workflow, by name prefix. */
    private function step(string $namePrefix): array
    {
        $wf = Yaml::parseFile(base_path('.github/workflows/pr-title-lint.yml'));
        foreach ($wf['jobs']['lint-title']['steps'] as $step) {
            if (str_starts_with((string) ($step['name'] ?? ''), $namePrefix)) {
                $this->assertSame('bash', $step['shell'] ?? null, 'the step must pin bash');

                return $step;
            }
        }
        $this->fail("no step named like '{$namePrefix}' in pr-title-lint.yml");
    }

    /** Extract one step's `run:` script from the workflow by name prefix. */
    private function stepScript(string $namePrefix): string
    {
        return (string) $this->step($namePrefix)['run'];
    }

    /**
     * The declared `env:` literals a step runs under: the job's block, then the step's own on
     * top, as GitHub Actions composes them. The `${{ … }}` entries are the gate's inputs, which
     * {@see runScriptText()} supplies; kept here, an unexpanded one would become the title.
     *
     * @return array<string,string>
     */
    private function stepDeclaredEnv(string $namePrefix): array
    {
        return $this->declaredEnvOf($this->step($namePrefix));
    }

    /**
     * The composition over one parsed step, so that a synthetic step can show it discriminates.
     *
     * @param  array<string,mixed>  $step
     * @return array<string,string>
     */
    private function declaredEnvOf(array $step): array
    {
        $job = Yaml::parseFile(base_path('.github/workflows/pr-title-lint.yml'))['jobs']['lint-title'];

        return array_filter(
            array_map('strval', array_merge($job['env'] ?? [], $step['env'] ?? [])),
            fn (string $v) => ! str_contains($v, '${{'),
        );
    }

    /**
     * One `<name>='<regex>'` assignment of a step's script. A missing one fails: a tie that
     * quietly stopped comparing would look like health.
     */
    private function stepRegex(string $stepNamePrefix, string $name): string
    {
        $script = $this->stepScript($stepNamePrefix);
        if (preg_match('/^\s*'.preg_quote($name, '/')."='([^']*)'\s*$/m", $script, $m) !== 1) {
            $this->fail("no `{$name}=` assignment in the '{$stepNamePrefix}' step — the answer-set tie to CardTokenGrammar cannot be evaluated");
        }

        return $m[1];
    }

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
     * The subjects a pattern matches, in corpus order, folded as the steps fold, under real bash
     * and `grep` (`$matcher`: `E` for a regex, `F` for a fixed string). One process for all of
     * them: a process per subject takes seconds. `$locale` pins `LC_ALL`, null inherits it.
     *
     * @param  list<string>  $subjects
     * @return list<string>
     */
    private function grepMatchesAll(string $pattern, array $subjects, ?string $locale = null, string $matcher = 'E'): array
    {
        $this->assertNotEmpty($subjects, 'a batched grep over nothing would report every pattern as matching nothing');
        $this->assertSame([], array_values(array_filter($subjects, fn (string $s) => str_contains($s, "\n"))),
            'a batched subject must be one line — a newline in one shifts every later line number');

        $pipeline = 'printf '.escapeshellarg('%s\n').' '
            .implode(' ', array_map('escapeshellarg', $subjects))
            ." | tr '[:upper:]' '[:lower:]' | grep -n{$matcher} ".escapeshellarg($pattern);
        $rc = 0;
        $out = [];
        exec(($locale === null ? '' : 'LC_ALL='.escapeshellarg($locale).' ')
            .'bash -c '.escapeshellarg($pipeline).' 2>/dev/null', $out, $rc);

        $matched = [];
        foreach ($out as $line) {
            $matched[] = $subjects[((int) explode(':', $line, 2)[0]) - 1];
        }

        return $matched;
    }

    private function grepMatches(string $regex, string $subject): bool
    {
        return $this->grepMatchesAll($regex, [$subject]) !== [];
    }

    /**
     * `<stem><c><digits>` and its plural for every printable-ASCII `c`: a superset of any
     * single-character separator class the YAML can spell, so a tie covers the domain of both
     * sides without parsing the YAML's bracket class.
     *
     * @return list<string>
     */
    private static function singleCharacterSeparatorVectors(string $stem, string $digits): array
    {
        $vectors = [];
        for ($code = 0x20; $code <= 0x7E; $code++) {
            $vectors[] = $stem.chr($code).$digits;
            $vectors[] = $stem.'s'.chr($code).$digits;
        }

        return $vectors;
    }

    /**
     * A step's SCRIPT for one title and branch. `$locale` pins `LC_ALL`, because bash resolves a
     * bracket range by collation; null inherits it.
     *
     * ⚠ The declared `env:` is NOT applied, so the job's `LC_ALL` pin does not bind here.
     * {@see runStepAsCi()} answers what CI does.
     *
     * @return array{0:int,1:string}
     */
    private function runStep(string $namePrefix, string $title, string $branch, ?string $locale = null, string $base = 'dev'): array
    {
        return $this->runScriptText($this->stepScript($namePrefix), $title, $branch, $locale, $base);
    }

    /**
     * Also runs a MUTATED copy of a real script, for a test that has to show what carries an answer.
     *
     * @param  array<string,string>  $declaredEnv
     * @return array{0:int,1:string} [exit code, combined output]
     */
    private function runScriptText(string $script, string $title, string $branch, ?string $locale = null, string $base = 'dev', array $declaredEnv = []): array
    {
        // No `.sh` suffix: it would name a different path than tempnam() created and leave that
        // file behind on every run.
        $tmp = tempnam(sys_get_temp_dir(), 'lint');
        file_put_contents($tmp, $script);
        $rc = 0;
        $out = [];
        exec(($locale === null ? '' : 'LC_ALL='.escapeshellarg($locale).' ')
            .'TITLE='.escapeshellarg($title).' BRANCH='.escapeshellarg($branch)
            // No step reads a BASE. It is set so that one that starts to answers under `set -u`.
            .' BASE='.escapeshellarg($base)
            // Last wins in bash's `VAR=v cmd` prefix, as a step's `env:` wins over the runner's
            // own environment.
            .array_reduce(array_keys($declaredEnv),
                fn (string $c, string $k) => $c.' '.$k.'='.escapeshellarg($declaredEnv[$k]), '')
            .' bash '.escapeshellarg($tmp).' 2>&1', $out, $rc);
        @unlink($tmp);

        return [$rc, implode("\n", $out)];
    }

    /**
     * The step under its declared `env:` on top of `$ambientLocale`. {@see runStep()} measures
     * whether a bracket range is still collation-sensitive; this measures whether the runner's
     * locale can decide a verdict.
     *
     * @return array{0:int,1:string}
     */
    private function runStepAsCi(string $namePrefix, string $title, string $branch, string $ambientLocale, ?string $script = null): array
    {
        return $this->runScriptText($script ?? $this->stepScript($namePrefix), $title, $branch,
            $ambientLocale, 'dev', $this->stepDeclaredEnv($namePrefix));
    }

    private function runWarnStep(string $title, string $branch = 'f'): string
    {
        return $this->runStep('Warn on a card or DL token', $title, $branch)[1];
    }

    private function warned(string $title, string $branch = 'f'): bool
    {
        return str_contains($this->runWarnStep($title, $branch), '::warning::');
    }

    private function runRequireStep(string $title, string $branch, ?string $locale = null): int
    {
        return $this->runStep(self::REQUIRE_STEP, $title, $branch, $locale)[0];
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

    /** A writeback mapping for `owner/repo`, enough for the classifier to emit a move target. */
    private function bootClassifierMapping(): void
    {
        $dir = sys_get_temp_dir().'/prtitle-'.uniqid();
        File::ensureDirectoryExists($dir.'/kanban');
        File::put($dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => [
                'opened' => 50, 'merged' => 52, 'merged_to_main' => 53, 'closed_unmerged' => 49,
            ]]],
        ]));
        File::put($dir.'/kanban/writeback-token', 'wb');
        chmod($dir.'/kanban/writeback-token', 0o600);
        config([
            'bridge.config_dir' => $dir,
            'bridge.secret_dir' => $dir,
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
        ]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($dir));
        Http::fake();
    }

    /**
     * The card the REAL classifier emits a move target for on an `opened` event, or null. Its
     * output and not `CardTokenGrammar::parse()`, because what is tied is the RESOLUTION ORDER
     * (head ref, then title). Give it titles without a DL: one with a DL can yield several moves.
     */
    private function classifierSelects(string $title, string $head): ?int
    {
        $result = (new GitHubPrCardMoveClassifier)->classify(new ClassifyContext(
            'pull_request.opened',
            ['pull_request' => ['number' => 1, 'title' => $title, 'head' => ['ref' => $head]],
                'repository' => ['full_name' => 'owner/repo']],
            new Actor('999'),
            'github',
            'owner/repo',
            AgentConfig::fromArray('test-agent', ['identity' => ['kanban_user_id' => 1], 'subscriptions' => []]),
        ));
        $moves = array_values(array_filter($result->targets, fn ($t) => $t->handler === 'kanban_move_card'));
        $this->assertLessThanOrEqual(1, count($moves), 'a DL-free title must yield at most one card move');

        return $moves === [] ? null : (int) $moves[0]->payload['card_id'];
    }

    /**
     * The locales the collation tests measure, one per data set, so that a box without one
     * leaves only its own rows unmeasured.
     *
     * @return array<string,array{string}>
     */
    public static function collationLocales(): array
    {
        return ['C.UTF-8' => ['C.UTF-8'], 'en_US.UTF-8' => ['en_US.UTF-8']];
    }

    /** Without this a missing locale falls back to `C`, and its row would measure `C` again and pass. */
    private function requireLocale(string $locale): void
    {
        if (! $this->localeIsInstalled($locale)) {
            $this->markTestIncomplete("no {$locale} on this box — this row was NOT measured");
        }
    }

    /** `locale -a` spells the codeset `utf8` on one system and `UTF-8` on another. */
    private function localeIsInstalled(string $locale): bool
    {
        $normalize = fn (string $name) => strtolower(str_replace('-', '', trim($name)));
        $installed = [];
        exec('locale -a 2>/dev/null', $installed);

        return in_array($normalize($locale), array_map($normalize, $installed), true);
    }

    /**
     * The vector's own ASCII digits, or an arbitrary id when it has none: the branch only has to
     * reach the step's card-id test.
     */
    private static function branchIdFor(string $vector): int
    {
        return preg_match('/\d+/', $vector, $m) === 1 ? (int) $m[0] : 123;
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
     * What the require step did with a branch, read from its own output: the id it extracted, or
     * which skip arm it took. The title holds no token, so an enforced branch reds and prints
     * the id; on a passing title a wrong id could match a token that happens to be there.
     */
    private function requireStepVerdict(string $branch, ?string $script = null): string
    {
        $script ??= $this->stepScript(self::REQUIRE_STEP);
        [$rc, $out] = $this->runScriptText($script, 'a title with no token at all', $branch);

        if ($rc === 0) {
            if (str_contains($out, 'is exempt (automation/release/revert)')) {
                return 'skip:exempt';
            }
            if (str_contains($out, 'names no card id')) {
                return 'skip:no-id';
            }
            $this->fail("the step passed '{$branch}' on a token-free title without saying which arm skipped it:\n{$out}");
        }
        if (preg_match('/\btargets card (\S+),/', $out, $m) !== 1) {
            $this->fail("the step failed on '{$branch}' without naming the id it targeted — the id is unobservable:\n{$out}");
        }

        return $m[1];
    }

    /** One mutation of the real require step. It must land, or the control measures nothing. */
    private function mutatedRequireStep(string $from, string $to): string
    {
        $script = str_replace($from, $to, $this->stepScript(self::REQUIRE_STEP), $applied);
        $this->assertSame(1, $applied,
            "the require step no longer contains '{$from}' — this control is measuring nothing");

        return $script;
    }

    private function branchRowsExpecting(string $verdict): array
    {
        return array_values(array_filter(self::BRANCH_VERDICTS, fn (array $r) => $r[1] === $verdict));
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
     * The step warns iff `looks && ! good`, so a shape `looks` misses can never warn. The
     * accepted half shows that `! good` is the only thing that keeps the step quiet there.
     */
    public function test_the_looks_probe_recognises_every_shape_the_grammar_classifies(): void
    {
        $looks = $this->stepRegex('Warn on a card or DL token', 'looks');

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
        $looks = $this->stepRegex('Warn on a card or DL token', 'looks');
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
     * The warning lists the near-misses in YAML, where PHP cannot render it, so every ASCII
     * shape the grammar rejects must be named there. The text describes the non-ASCII digits as
     * a class instead of printing one.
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

    /**
     * Silences on purpose: prose stays silent, and the leading boundary protects `discard` and
     * `wildcard`.
     */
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
        [$rc] = $this->runStep('Warn on a card or DL token', "card#{$three}", 'f');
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
     * The lint's leading `(^|[^0-9a-z_])` and the grammar's `\b` must agree at the start of the
     * subject, mid-prose and inside a branch ref. The runtime probe is ASCII only, so for a
     * Unicode-digit DL this arm is the only surface that says anything.
     */
    public function test_the_warn_steps_accepted_dl_grammar_and_the_authority_return_the_same_answer_set(): void
    {
        $goodDl = $this->stepRegex('Warn on a card or DL token', 'good_dl');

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
        $looksDl = $this->stepRegex('Warn on a card or DL token', 'looks_dl');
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
        $looksDl = $this->stepRegex('Warn on a card or DL token', 'looks_dl');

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
        [$rc, $out] = $this->runStep('Warn on a card or DL token', "fix a thing DL-{$three}239", 'f');

        $this->assertStringContainsString('names a DL', $out,
            'positive control: the DL arm must actually have fired, or the exit code is unattributed');
        $this->assertSame(0, $rc, 'the DL near-miss arm must warn, never fail — DL-234(c)');
    }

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
     * with the REAL {@see GitHubPrCardMoveClassifier}'s on an `opened` event.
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

        // The branch's own token leftmost must green: the conjunct is about order, not about
        // citing a second card.
        $this->assertSame(0, $this->runRequireStep('docs: gate header (card#8286) porting card#1234 guidance', $branch),
            'with the branch\'s own token leftmost the same two cards must PASS — the conjunct is about ORDER, not about citing a second card');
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

        // The price: on a `card` branch the head ref alone would have moved the card, so this red
        // is a false one.
        $this->assertSame(1, $this->runRequireStep('refactor: a thing (DL-273)', 'card-9996-stage-attrs'),
            'the disclosed price: a DL-only title on a card-stem branch reds too');
    }

    /**
     * The grammar saturates on a token too long for an integer and bash arithmetic wraps, so the
     * step must print the digits it read and not compute them. Asserted on the message, because
     * the verdict does not depend on it.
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
        $this->assertFalse($this->grepMatches('(^|[^0-9a-z_])dl-[0-9]+', $title),
            'control: the same bracket range under grep -E must not match');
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

    private const CLOSURE_STEP = 'Require a closure claim';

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
