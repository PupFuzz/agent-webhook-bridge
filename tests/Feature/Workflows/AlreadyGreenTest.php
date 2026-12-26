<?php

namespace Tests\Feature\Workflows;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\TempPath;
use Tests\TestCase;

/**
 * `bin/already-green.sh` says yes for a merge whose tree the pull request passed on, and no for
 * each thing that breaks the proof; and `laravel-tests.yml` skips a job on that yes alone. Real git
 * repositories, with a stand-in for `gh`; no network.
 */
class AlreadyGreenTest extends TestCase
{
    private const HEAD_REF = 'refs/pull/7/head';

    private const DOUBT = 'already-green: running the tests: ';

    private string $root;

    private string $repo;

    /** The `dev` commit the pull request merged onto, its head, and the squash that landed. */
    private string $base;

    private string $head;

    private string $merged;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = TempPath::unique('green');
        $this->repo = $this->root.'/repo';
        mkdir($this->repo, 0o777, true);
        mkdir($this->root.'/bin');
        file_put_contents($this->root.'/bin/gh', <<<'SH'
            #!/usr/bin/env bash
            case "$2" in
                repos/acme/widget/actions/workflows/laravel-tests.yml/runs\?*) cat "$STUB/runs" ;;
                repos/acme/widget/pulls\?*)                                    cat "$STUB/pulls" ;;
                repos/acme/widget/issues/7/timeline\?*)                        cat "$STUB/timeline" ;;
                *) exit 1 ;;
            esac
            SH);
        chmod($this->root.'/bin/gh', 0o755);

        $this->git('init', '-q', '-b', 'dev');
        $this->base = $this->commit('one');
        $this->head = $this->commit('two');
        $this->git('update-ref', self::HEAD_REF, $this->head);
        $this->git('remote', 'add', 'origin', $this->repo);
        $this->merged = $this->land($this->head, [$this->base]);
        $this->answer($this->facts());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_a_squash_merge_of_an_up_to_date_green_pull_request_is_proven(): void
    {
        [$rc, $out] = $this->ask($this->merged);

        $this->assertSame(0, $rc, $out);
        $this->assertStringContainsString('#7 passed laravel-tests.yml on this tree', $out);
    }

    public function test_a_merge_commit_of_one_is_proven(): void
    {
        $merge = $this->land($this->head, [$this->base, $this->head], 'Merge pull request #7 from acme/work');
        $facts = $this->facts();
        $facts['pulls'][0]['merge_commit_sha'] = $merge;
        $this->answer($facts);

        [$rc, $out] = $this->ask($merge);

        $this->assertSame(0, $rc, $out);
    }

    public function test_what_git_does_not_show_runs_the_tests(): void
    {
        $movedDev = $this->land($this->base, [$this->base], 'dev moved');

        $this->assertDoubt('the commit names no pull request', $this->land($this->head, [$this->base], 'pushed directly'));
        $this->assertDoubt('could not fetch the head of #8', $this->land($this->head, [$this->base], 'work (#8)'));
        $this->assertDoubt('the merged files differ from those of #7', $this->land($this->base, [$this->base]));
        $this->assertDoubt('#7 was not up to date with dev when it merged', $this->land($this->head, [$movedDev]));
    }

    /** @return array<string, array{string, callable(array<mixed>): array<mixed>, string}> */
    public static function brokenAnswers(): array
    {
        $run = fn (string $key, mixed $value): callable => function (array $f) use ($key, $value): array {
            data_set($f, "workflow_runs.0.{$key}", $value);

            return $f;
        };
        $secondRun = fn (string $key, string $value): callable => function (array $f) use ($key, $value): array {
            $f['workflow_runs'][] = [$key => $value] + $f['workflow_runs'][0];
            $f['total_count'] = 2;

            return $f;
        };
        $pull = fn (string $key, mixed $value): callable => function (array $f) use ($key, $value): array {
            data_set($f, $key, $value);

            return $f;
        };
        $event = fn (string $name): callable => fn (array $f): array => [...$f, ['event' => $name]];

        $runs = 'laravel-tests.yml did not pass in every run on the head of #7';
        $pulls = '#7 is not the only pull request with this head, or did not merge as this commit';
        $timeline = '#7 has an event that may have changed its base';

        return [
            'the run failed' => ['runs', $run('conclusion', 'failure'), $runs],
            'the run was skipped' => ['runs', $run('conclusion', 'skipped'), $runs],
            'the run is not finished' => ['runs', $run('conclusion', null), $runs],
            'the run was not for a pull request' => ['runs', $run('event', 'push'), $runs],
            'the run is of another workflow' => ['runs', $run('path', '.github/workflows/other.yml'), $runs],
            'the run is of another commit' => ['runs', $run('head_sha', 'other'), $runs],
            'the run is of a fork' => ['runs', $run('head_repository.full_name', 'fork/widget'), $runs],
            'a second run failed' => ['runs', $secondRun('conclusion', 'failure'), $runs],
            'a second run is of another branch' => ['runs', $secondRun('head_branch', 'twin'), $runs],
            'more runs than one page' => ['runs', fn (array $f): array => ['total_count' => 101] + $f, $runs],
            'no run' => ['runs', fn (): array => ['total_count' => 0, 'workflow_runs' => []], $runs],
            'an error body for the runs' => ['runs', fn (): array => ['message' => 'unexpected'], $runs],
            'merged into another branch' => ['pulls', $pull('0.base.ref', 'main'), $pulls],
            'merged as another commit' => ['pulls', $pull('0.merge_commit_sha', 'other'), $pulls],
            'the head is of another pull request' => ['pulls', $pull('0.number', 9), $pulls],
            'two pull requests share the head' => ['pulls', fn (array $f): array => [$f[0], ['number' => 6] + $f[0]], $pulls],
            'no pull request' => ['pulls', fn (): array => [], $pulls],
            'a full page of pull requests' => ['pulls', fn (array $f): array => [...$f, ...array_fill(0, 98, $f[1])], $pulls],
            'the base was changed' => ['timeline', $event('base_ref_changed'), $timeline],
            'the base was changed by GitHub' => ['timeline', $event('automatic_base_change_succeeded'), $timeline],
            'an event this list does not know' => ['timeline', $event('an_event_added_later'), $timeline],
            'no event' => ['timeline', fn (): array => [], $timeline],
            'a full page of events' => ['timeline', fn (array $f): array => array_fill(0, 100, $f[0]), $timeline],
        ];
    }

    #[DataProvider('brokenAnswers')]
    public function test_what_github_does_not_show_runs_the_tests(string $answer, callable $break, string $why): void
    {
        $facts = $this->facts();
        $facts[$answer] = $break($facts[$answer]);
        $this->answer($facts);

        $this->assertDoubt($why, $this->merged);
    }

    public function test_an_answer_that_cannot_be_read_runs_the_tests(): void
    {
        foreach (['runs', 'pulls', 'timeline'] as $answer) {
            $this->answer($this->facts());
            file_put_contents("{$this->root}/{$answer}", '<html>');
            [$rc, $out] = $this->ask($this->merged);
            $this->assertNotSame(0, $rc, "a page that is not JSON for {$answer}: {$out}");

            unlink("{$this->root}/{$answer}");
            $this->assertDoubt('could not read', $this->merged);
        }
    }

    /**
     * The conditions are compared whole, so that no job can come to be skipped on a pull request, on
     * `main` or without a proof while this passes.
     */
    public function test_the_workflow_skips_a_job_only_on_the_proof_and_only_after_a_merge_to_dev(): void
    {
        $jobs = Yaml::parseFile(base_path('.github/workflows/laravel-tests.yml'))['jobs'];

        $this->assertSame(
            "github.event_name == 'push' && github.ref == 'refs/heads/dev' && github.run_attempt == 1",
            $jobs['already-green']['if'],
        );
        $this->assertSame(['proven' => '${{ steps.proof.outputs.proven }}'], $jobs['already-green']['outputs']);
        $this->assertSame(
            "if bin/already-green.sh \"\$GITHUB_SHA\"; then\n  echo \"proven=true\" >> \"\$GITHUB_OUTPUT\"\nfi\n",
            collect($jobs['already-green']['steps'])->firstWhere('id', 'proof')['run'],
        );
        unset($jobs['already-green']);

        $this->assertNotSame([], $jobs);
        foreach ($jobs as $id => $job) {
            $this->assertSame('already-green', $job['needs'], $id);
            $this->assertSame("\${{ !cancelled() && needs.already-green.outputs.proven != 'true' }}", $job['if'], $id);
        }
    }

    /**
     * What GitHub answers about a merge that holds the proof.
     *
     * @return array{runs: array<string, mixed>, pulls: list<array<string, mixed>>, timeline: list<array<string, string>>}
     */
    private function facts(): array
    {
        return [
            'runs' => ['total_count' => 1, 'workflow_runs' => [[
                'head_sha' => $this->head,
                'event' => 'pull_request',
                'path' => '.github/workflows/laravel-tests.yml',
                'conclusion' => 'success',
                'head_branch' => 'work',
                'head_repository' => ['full_name' => 'acme/widget'],
            ]]],
            'pulls' => [
                ['number' => 7, 'head' => ['sha' => $this->head], 'base' => ['ref' => 'dev'], 'merge_commit_sha' => $this->merged],
                ['number' => 6, 'head' => ['sha' => '0ld'], 'base' => ['ref' => 'main'], 'merge_commit_sha' => null],
            ],
            'timeline' => [['event' => 'committed'], ['event' => 'merged'], ['event' => 'closed']],
        ];
    }

    /** @param array<string, array<mixed>> $facts */
    private function answer(array $facts): void
    {
        foreach ($facts as $name => $body) {
            file_put_contents("{$this->root}/{$name}", json_encode($body));
        }
    }

    private function assertDoubt(string $why, string $commit): void
    {
        [$rc, $out] = $this->ask($commit);

        $this->assertSame(1, $rc, $out);
        $this->assertStringContainsString(self::DOUBT.$why, $out);
    }

    /** @return array{int, string} */
    private function ask(string $commit): array
    {
        $p = new Process([base_path('bin/already-green.sh'), $commit], $this->repo, [
            'PATH' => $this->root.'/bin:'.getenv('PATH'),
            'STUB' => $this->root,
            'GITHUB_REPOSITORY' => 'acme/widget',
        ]);
        $rc = $p->run();

        return [$rc, $p->getOutput().$p->getErrorOutput()];
    }

    private function commit(string $content): string
    {
        file_put_contents($this->repo.'/a', $content);
        $this->git('add', 'a');
        $this->git('commit', '-q', '-m', $content);

        return $this->git('rev-parse', 'HEAD');
    }

    /**
     * A commit with the tree of `$source`, as a merge leaves one on `dev`.
     *
     * @param  list<string>  $parents
     */
    private function land(string $source, array $parents, string $subject = 'work (#7)'): string
    {
        $args = ['commit-tree', "{$source}^{tree}", '-m', $subject];
        foreach ($parents as $parent) {
            array_push($args, '-p', $parent);
        }

        return $this->git(...$args);
    }

    private function git(string ...$args): string
    {
        $p = new Process(['git', '-c', 'user.name=t', '-c', 'user.email=t@example.invalid', '-c', 'commit.gpgsign=false', ...$args], $this->repo);

        return trim($p->mustRun()->getOutput());
    }
}
