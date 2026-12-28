<?php

namespace App\Bridge\Writeback;

use SensitiveParameter;
use Throwable;

/**
 * GitHub's answers to `GET /repos/{repo}` ({@see GitHubReadClient::probeRepo()}), each asked for once
 * per token and repo for the life of this object. A failure is an answer too: it is kept and thrown
 * again, so every reader judges the same refusal.
 *
 * Hold one for a single run and drop it with the run: a kept answer is never refreshed, and a kept
 * failure carries the request that was refused, its token included.
 */
final class GitHubRepoReads
{
    /** @var array<string, GitHubRepoView|Throwable> */
    private array $answers = [];

    /**
     * `$timeoutSeconds` bounds the request this call makes, if it makes one.
     *
     * @throws Throwable what {@see GitHubReadClient::probeRepo()} threw for this token and repo
     */
    public function view(#[SensitiveParameter] string $token, string $repo, int $timeoutSeconds = GitHubReadClient::TIMEOUT_SECONDS): GitHubRepoView
    {
        // Hashed, so no key of this array is a token. GitHub ignores case in a repo name.
        $key = hash('sha256', $token).' '.strtolower($repo);
        if (! isset($this->answers[$key])) {
            try {
                $this->answers[$key] = (new GitHubReadClient($token, $timeoutSeconds))->probeRepo($repo);
            } catch (Throwable $e) {
                $this->answers[$key] = $e;
            }
        }
        $answer = $this->answers[$key];

        return $answer instanceof Throwable ? throw $answer : $answer;
    }
}
