<?php

namespace Tests\Support;

use App\Bridge\Classifiers\GitHubPrCardMoveClassifier;
use App\Bridge\Dispatch\Actor;
use App\Bridge\Dispatch\ClassifyContext;
use App\Bridge\Support\AgentConfig;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Yaml\Yaml;

/**
 * Runs the steps of `.github/workflows/pr-title-lint.yml`, their regexes alone, and the
 * classifier they are compared with.
 */
trait PrTitleLintSteps
{
    private const WARN_STEP = 'Warn on a card or DL token';

    private const REQUIRE_STEP = 'Require the card# token the writeback SELECTS';

    private const CLOSURE_STEP = 'Require a closure claim';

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

    private function stepScript(string $namePrefix): string
    {
        return (string) $this->step($namePrefix)['run'];
    }

    /** @return array<string,string> */
    private function stepDeclaredEnv(string $namePrefix): array
    {
        return $this->declaredEnvOf($this->step($namePrefix));
    }

    /**
     * The declared `env:` literals a step runs under: the job's block, then the step's own on
     * top, as GitHub Actions composes them. The `${{ … }}` entries are the gate's inputs, which
     * {@see runScriptText()} supplies; kept here, an unexpanded one would become the title.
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
     * The step under its declared `env:` on top of `$ambientLocale`. {@see runStep()} measures
     * whether a bracket range is still collation-sensitive; this measures whether the runner's
     * locale can decide a verdict.
     *
     * @return array{0:int,1:string}
     */
    private function runStepAsCi(string $namePrefix, string $title, string $branch, string $ambientLocale): array
    {
        return $this->runScriptText($this->stepScript($namePrefix), $title, $branch,
            $ambientLocale, 'dev', $this->stepDeclaredEnv($namePrefix));
    }

    /**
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

    private function runWarnStep(string $title, string $branch = 'f'): string
    {
        return $this->runStep(self::WARN_STEP, $title, $branch)[1];
    }

    private function warned(string $title, string $branch = 'f'): bool
    {
        return str_contains($this->runWarnStep($title, $branch), '::warning::');
    }

    private function runRequireStep(string $title, string $branch, ?string $locale = null): int
    {
        return $this->runStep(self::REQUIRE_STEP, $title, $branch, $locale)[0];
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
}
