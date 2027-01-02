<?php

namespace App\Bridge\Writeback;

/**
 * Whether a pull request comes from the repository it is opened against.
 *
 * Anyone can open a pull request on a public repository from their own fork, and then chooses its
 * branch name, title and draft state. Every reader of a pull request that can lead to a board
 * write asks here first, and a pull request from a fork changes nothing on a board: open, closed
 * or merged.
 */
final class PullRequestOrigin
{
    /** What every surface says when it leaves such a pull request out. */
    public const IGNORED = 'the pull request does not come from this repository (a fork, or a head repository that no longer exists), so it changes nothing on a board';

    /**
     * `$pullRequest` is GitHub's pull request object; a webhook and the REST API send the same
     * shape. The ids are compared and not the names, because an id survives a rename or a
     * transfer. GitHub sends `head.repo: null` once the fork is deleted, and that is a fork too.
     */
    public static function isFork(mixed $pullRequest): bool
    {
        $head = self::repositoryId($pullRequest, 'head');

        return $head === null || $head !== self::repositoryId($pullRequest, 'base');
    }

    private static function repositoryId(mixed $pullRequest, string $side): ?int
    {
        $id = is_array($pullRequest) ? ($pullRequest[$side]['repo']['id'] ?? null) : null;

        return is_int($id) ? $id : null;
    }
}
