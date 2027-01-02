<?php

namespace Tests\Unit\Writeback;

use App\Bridge\Writeback\PullRequestOrigin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\PullRequestRepos;

class PullRequestOriginTest extends TestCase
{
    public function test_a_pull_request_from_the_same_repository_is_not_a_fork(): void
    {
        $this->assertFalse(PullRequestOrigin::isFork(PullRequestRepos::same()));
    }

    /** @return array<string, array{0: mixed}> */
    public static function forks(): array
    {
        return [
            'another repository' => [PullRequestRepos::fork()],
            'another repository of the same name' => [['head' => ['repo' => ['id' => 2, 'full_name' => 'o/r']], 'base' => ['repo' => ['id' => 1, 'full_name' => 'o/r']]]],
            'a deleted head repository' => [PullRequestRepos::deletedFork()],
            'no head repository' => [['head' => ['ref' => 'card-5-x'], 'base' => ['repo' => ['id' => 1]]]],
            'neither repository' => [['head' => ['ref' => 'card-5-x'], 'base' => ['ref' => 'dev']]],
            'no readable pull request' => [null],
        ];
    }

    #[DataProvider('forks')]
    public function test_everything_else_counts_as_a_fork(mixed $pullRequest): void
    {
        $this->assertTrue(PullRequestOrigin::isFork($pullRequest));
    }
}
