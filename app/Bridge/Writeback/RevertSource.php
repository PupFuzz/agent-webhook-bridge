<?php

namespace App\Bridge\Writeback;

use App\Bridge\Support\RevertGrammar;
use Illuminate\Http\Client\RequestException;

/**
 * Whose work a revert is about. GitHub's Revert button makes `revert-<n>-<the original's branch name>`
 * in the base repository, so {@see PullRequestOrigin} calls it ours even where a fork chose that name.
 */
enum RevertSource
{
    case Ours;

    case Fork;

    case Unknown;   // the chain of reverts was not followed to its start

    public const MAX_READS = 5;

    /**
     * @param  ?int  $reverted  the number in the branch name; null is no revert and asks nothing
     *
     * @throws RequestException
     */
    public static function trace(GitHubReadClient $github, string $repo, ?int $reverted): self
    {
        for ($reads = 0; $reverted !== null; $reads++) {
            if ($reads === self::MAX_READS) {
                return self::Unknown;
            }
            $pull = $github->getPull($repo, $reverted);
            if ($pull['from_fork']) {
                return self::Fork;
            }
            $reverted = RevertGrammar::revertedPullNumber($pull['head_ref']->rawForMatching());
        }

        return self::Ours;
    }

    /** Null when the revert may change a board. */
    public function refusal(): ?string
    {
        return match ($this) {
            self::Ours => null,
            self::Fork => 'this is a revert of a pull request that does not come from this repository (a fork, or a head repository that no longer exists), so it changes nothing on a board',
            self::Unknown => 'this is the last of more than '.self::MAX_READS.' reverts of reverts, so whose work it is was not read and it changes nothing on a board',
        };
    }
}
