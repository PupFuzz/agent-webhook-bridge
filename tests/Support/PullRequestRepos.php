<?php

namespace Tests\Support;

/** The `head.repo` and `base.repo` GitHub puts on a pull request object, added to a fixture. */
final class PullRequestRepos
{
    private const BASE_REPO = ['id' => 1001, 'full_name' => 'owner/repo'];

    /**
     * @param  array<mixed>  $pullRequest
     * @return array<mixed>
     */
    public static function same(array $pullRequest = []): array
    {
        return self::withHeadRepo($pullRequest, self::BASE_REPO);
    }

    /**
     * @param  array<mixed>  $pullRequest
     * @return array<mixed>
     */
    public static function fork(array $pullRequest = []): array
    {
        return self::withHeadRepo($pullRequest, ['id' => 2002, 'full_name' => 'stranger/repo']);
    }

    /**
     * What GitHub sends once the fork is deleted.
     *
     * @param  array<mixed>  $pullRequest
     * @return array<mixed>
     */
    public static function deletedFork(array $pullRequest = []): array
    {
        return self::withHeadRepo($pullRequest, null);
    }

    /**
     * @param  array<mixed>  $pullRequest
     * @param  array<string, mixed>|null  $headRepo
     * @return array<mixed>
     */
    private static function withHeadRepo(array $pullRequest, ?array $headRepo): array
    {
        $pullRequest['head'] = ['repo' => $headRepo] + ($pullRequest['head'] ?? []);
        $pullRequest['base'] = ['repo' => self::BASE_REPO] + ($pullRequest['base'] ?? []);

        return $pullRequest;
    }
}
