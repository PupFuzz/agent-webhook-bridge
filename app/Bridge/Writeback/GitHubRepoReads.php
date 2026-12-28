<?php

namespace App\Bridge\Writeback;

use SensitiveParameter;
use Throwable;

/**
 * GitHub's answers to `GET /repos/{repo}`, failures included, each asked for once per token and repo.
 * Drop it with the run: answers are never refreshed, and a kept failure holds the token it was sent.
 */
final class GitHubRepoReads
{
    /** @var array<string, GitHubRepoView|Throwable> */
    private array $answers = [];

    /** @throws Throwable what {@see GitHubReadClient::probeRepo()} threw for this token and repo */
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
