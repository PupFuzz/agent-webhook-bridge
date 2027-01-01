<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\Check;
use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Silence;
use App\Bridge\Support\Finding;
use App\Bridge\Support\PastedSecretShape;
use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Support\UntrustedText;
use App\Bridge\Writeback\GitHubReadClient;
use App\Bridge\Writeback\GitHubTokenResolver;
use App\Bridge\Writeback\TokenNameRecord;
use App\Bridge\Writeback\TokenResolution;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * Which GitHub token files does this install read, what is each token's recorded name, which repos
 * are routed to it, and which account does it authenticate as? The inventory an operator rotating a
 * leaked token needs: the file to replace and the repos that lose GitHub until it is replaced.
 *
 * The repos are those of the runtime legs ({@see GitHubTokenFileCheck::CONSUMERS}), each resolved
 * as the receiver resolves it ({@see GitHubTokenResolver::resolveFor()}, never `GH_TOKEN`, which
 * is no file). Repos that resolve the same file through the same source (the same `write_token_path`
 * file, the same store key, or the single file) share one line and one `GET /user`. A repo whose
 * token does not resolve is `github.token_file`'s to report and is not listed here. Once
 * `writeback.json` has loaded, the single token file is listed even when no repo is routed to it,
 * because it is still a token this install holds.
 *
 * Every line is the field list {@see fields()} builds, so a field is added in one place. The token
 * is never printed; the login is GitHub's text and goes through `UntrustedText`. The name is
 * {@see TokenNameRecord}'s answer and never moves the severity: a token without a record is normal.
 * A `GET /user` that did not answer with a login is `unvalidated` and names what GitHub answered:
 * the file, the name and the repos are still printed, because they are what a rotation needs. This
 * leg judges nothing else: whether the token can serve its legs is `github.token_file`'s and
 * `github.repo_access`'s.
 */
final class GitHubTokenSourcesCheck implements Check
{
    public const ID = 'github.token_sources';

    private const TIMEOUT_SECONDS = 10;

    public function id(): string
    {
        return self::ID;
    }

    /**
     * @return iterable<Finding|Silence>
     */
    public function run(CheckContext $ctx): iterable
    {
        if ($ctx->writebackUnread) {
            yield Silence::because('writeback.json did not load, so which repo resolves which token was not determined — github.token_file reports that');

            return;
        }

        $resolver = GitHubTokenResolver::forWriteback($ctx->writeback);
        /** @var array<string, array{0: TokenResolution, 1: list<string>}> $sources */
        $sources = [];
        foreach (self::repos($ctx) as $repo) {
            $resolution = $resolver->resolveFor($repo);
            if ($resolution->ok()) {
                $key = self::identity($resolution);
                $sources[$key] ??= [$resolution, []];
                $sources[$key][1][] = $repo;
            }
        }
        $single = $resolver->resolveFromFile();
        if ($single->ok()) {
            $sources[self::identity($single)] ??= [$single, []];
        }

        foreach ($sources as [$resolution, $repos]) {
            yield $this->line($resolution, $repos);
        }

        yield Silence::because('no GitHub token file resolves on this install — github.token_file reports a token that does not resolve');
    }

    /**
     * Which source a resolution read, without the repo or the map pattern that routed to it (its
     * `source` label carries both), so every repo served by one file under one source shares a line.
     */
    private static function identity(TokenResolution $resolution): string
    {
        return json_encode([$resolution->sourceKind->name, $resolution->storeKey, $resolution->path], JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private static function repos(CheckContext $ctx): array
    {
        $repos = [];
        foreach (GitHubTokenFileCheck::CONSUMERS as $consumer) {
            foreach ($consumer::fileTokenRepos($ctx->writeback) as $repo) {
                $repos[$repo] = true;
            }
        }

        return array_map(strval(...), array_keys($repos));
    }

    /** @param  list<string>  $repos */
    private function line(TokenResolution $resolution, array $repos): Finding
    {
        try {
            $login = (new GitHubReadClient((string) $resolution->token, self::TIMEOUT_SECONDS))->authenticatedLogin();
        } catch (RequestException $e) {
            return Finding::unvalidated(self::render(self::fields($resolution, $repos, "NOT measured: GitHub answered HTTP {$e->response->status()} to GET /user")));
        } catch (Throwable $e) {
            return Finding::unvalidated(self::render(self::fields($resolution, $repos, 'NOT measured: GET /user failed ('.UntrustedText::forOperator(RedactedErrorText::of($e)).')')));
        }

        return Finding::ok(self::render(self::fields($resolution, $repos, UntrustedText::forOperator($login))));
    }

    /**
     * @param  list<string>  $repos
     * @return list<array{0: string, 1: string}>
     */
    private static function fields(TokenResolution $resolution, array $repos, string $login): array
    {
        return [
            ['source', $resolution->sourceLabel()],
            ['file', PastedSecretShape::displayPathSetting((string) $resolution->path)],
            ['name', TokenNameRecord::describe((string) $resolution->path, (string) $resolution->token)],
            ['repos', $repos === [] ? 'none of the repos this install maps' : implode(', ', $repos)],
            ['authenticates as', $login],
        ];
    }

    /** @param  list<array{0: string, 1: string}>  $fields */
    private static function render(array $fields): string
    {
        return 'github token source: '.implode('; ', array_map(fn (array $field): string => "{$field[0]} {$field[1]}", $fields));
    }
}
