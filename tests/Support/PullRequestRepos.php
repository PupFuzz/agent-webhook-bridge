<?php

namespace Tests\Support;

/** The `head.repo` and `base.repo` GitHub puts on a pull request object, added to a fixture. */
final class PullRequestRepos
{
    private const BASE_REPO = ['id' => 1001, 'full_name' => 'owner/repo'];

    /** @return array<mixed> */
    public static function same(array $pullRequest = []): array
    {
        return self::withHeadRepo($pullRequest, self::BASE_REPO);
    }

    /** @return array<mixed> */
    public static function fork(array $pullRequest = []): array
    {
        return self::withHeadRepo($pullRequest, ['id' => 2002, 'full_name' => 'stranger/repo']);
    }

    /** @return array<mixed> What GitHub sends once the fork is deleted. */
    public static function deletedFork(array $pullRequest = []): array
    {
        return self::withHeadRepo($pullRequest, null);
    }

    /** @return array<mixed> */
    private static function withHeadRepo(array $pullRequest, ?array $headRepo): array
    {
        $pullRequest['head'] = ['repo' => $headRepo] + ($pullRequest['head'] ?? []);
        $pullRequest['base'] = ['repo' => self::BASE_REPO] + ($pullRequest['base'] ?? []);

        return $pullRequest;
    }
}
