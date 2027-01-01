<?php

namespace Tests\Feature\CiAwait;

use App\Bridge\CiAwait\CiAwaitService;
use App\Bridge\CiAwait\CiRunsReader;
use App\Models\CiAwait;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CiAwaitTestCase;

/**
 * A repo this install's token cannot read: the registration is refused and a stored await ended, but only
 * once the answer is final.
 */
class CiAwaitUnreadableRepoTest extends CiAwaitTestCase
{
    public function test_a_registration_on_an_unreadable_repo_is_refused_with_exactly_this(): void
    {
        Http::fake([self::RUNS_URL => Http::response(['message' => 'Not Found'], 404)]);

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA, 'pr' => 12]);

        $this->assertSame('repo_unreadable', $out->body()['reason']);
        $this->assertSame(
            'ci_await: this bridge cannot read `octo/widgets`\'s workflow runs on GitHub — GitHub answered HTTP 404 to the workflow-run read (token source: single token file, file '.$this->dir.'/github/token) — so nothing would ever tell you the CI there finished. Nothing was stored.'
                .' Tell your operator, who can map octo/widgets in the coord credential store\'s [git-credential-map] to a key whose token can read its workflow runs, or set octo/widgets\'s write_token_path in writeback.json to a file holding such a token'
                .' — or, if octo/widgets has no CI at all, list it in BRIDGE_CI_AWAIT_NO_CI_REPOS and run `php artisan config:cache`, since no token can read runs a repo does not have.',
            $out->body()['error'],
        );
    }

    public function test_a_registration_whose_read_says_the_repo_cannot_be_read_is_refused_and_stores_nothing(): void
    {
        Http::fake([self::RUNS_URL => Http::response(['message' => 'Not Found'], 404), '127.0.0.1:*' => Http::response('ok', 200)]);

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA, 'pr' => 7]);

        $this->assertFalse($out->ok, json_encode($out->body()) ?: '');
        $this->assertSame('repo_unreadable', $out->body()['reason']);
        $error = (string) $out->body()['error'];
        $this->assertStringContainsString('GitHub answered HTTP 404 to the workflow-run read', $error);
        $this->assertStringContainsString('token source: single token file, file '.$this->dir.'/github/token', $error);
        $this->assertStringContainsString('[git-credential-map]', $error);
        $this->assertStringContainsString('write_token_path', $error);
        $this->assertStringContainsString('Nothing was stored', $error);
        $this->assertStringNotContainsString('gh-read-token', $error, 'the token itself is never printed');
        $this->assertSame(0, CiAwait::query()->count(), 'nothing is stored');
        $this->assertSame([], $this->inbox(), 'the refused seat is answered by the refusal, not an event');
        $this->assertNoChannelPush();
    }

    /**
     * GitHub's secondary rate limit can answer 403 with neither Retry-After nor
     * X-RateLimit-Remaining: 0, and a token rotated outside the bridge can answer 401 briefly. Neither
     * is final on one read.
     *
     * @return array<string, array{0: int, 1: string}>
     */
    public static function unconfirmedStatuses(): array
    {
        return [
            'a header-less 403 whose body names no rate limit' => [403, 'Resource not accessible by integration'],
            'a header-less 403 whose body names a secondary rate limit' => [403, 'You have exceeded a secondary rate limit. Please wait a few minutes before you try again.'],
            'a 401' => [401, 'Bad credentials'],
        ];
    }

    #[DataProvider('unconfirmedStatuses')]
    public function test_a_registration_whose_first_read_answers_401_or_a_header_less_403_is_stored_and_not_refused(int $status, string $message): void
    {
        Http::fake([self::RUNS_URL => Http::response(['message' => $message], $status, ['X-RateLimit-Remaining' => '4999']), '127.0.0.1:*' => Http::response('ok', 200)]);

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertTrue($out->ok, json_encode($out->body()) ?: '');
        $this->assertSame('unmeasured', $out->body()['result']['state']);
        $this->assertStringContainsString("HTTP {$status}", (string) $out->body()['result']['read_error']);
        $this->assertStringNotContainsString($message, (string) $out->body()['result']['read_error'], 'the body is never printed');
        $await = CiAwait::query()->sole();
        $this->assertNotNull($await->last_error);
        $this->assertNotNull($await->retry_not_before);
        $this->assertGreaterThanOrEqual(60, Carbon::now()->diffInSeconds($await->retry_not_before, false));
        $this->assertSame([], $this->inbox());

        $other = $this->callTool('seat-b', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);
        $this->assertSame($status === 403 && str_contains($message, 'rate limit') ? 'rate_limited' : 'unreadable_unconfirmed', $other->body()['result']['read_skipped'] ?? null);
        $this->assertSentRunsReads(1);
    }

    #[DataProvider('unconfirmedStatuses')]
    public function test_a_sweep_read_answering_401_or_a_header_less_403_once_keeps_the_await(int $status, string $message): void
    {
        $this->seedAwait('seat-a');
        Http::fake([self::RUNS_URL => Http::response(['message' => $message], $status), '127.0.0.1:*' => Http::response('ok', 200)]);

        $this->runSweep();

        $this->assertSentRunsReads(1);
        $this->assertStringContainsString("HTTP {$status}", (string) CiAwait::query()->sole()->last_error);
        $this->assertSame([], $this->inbox());
        $this->assertNoChannelPush();
    }

    /** @return array<string, array{0: int}> */
    public static function confirmableStatuses(): array
    {
        return ['403' => [403], '401' => [401]];
    }

    #[DataProvider('confirmableStatuses')]
    public function test_a_401_or_403_confirmed_by_a_read_at_least_60s_later_ends_the_await_with_one_ci_await_unreadable(int $status): void
    {
        $this->seedAwait('seat-a');
        Http::fake([self::RUNS_URL => Http::response(['message' => 'Forbidden'], $status), '127.0.0.1:*' => Http::response('ok', 200)]);

        $this->runSweep();
        Carbon::setTestNow('2026-10-03T10:00:59.000Z');
        $this->postRunCompleted(self::SHA)->assertOk();
        $this->assertSentRunsReads(1, 'no read of the head before the confirming read is due, not even a delivery\'s');
        $this->assertSame(1, CiAwait::query()->count());

        Carbon::setTestNow('2026-10-03T10:05:00.000Z');
        $this->runSweep();

        $this->assertSentRunsReads(2);
        $this->assertSame(0, CiAwait::query()->count());
        $this->assertSame(['ci_await_unreadable'], array_column($this->inbox(), 'kind'));
        $this->assertSame($status, $this->inbox()[0]['payload']['status']);
    }

    public function test_a_read_that_answers_between_two_403s_resets_the_confirmation(): void
    {
        $this->seedAwait('seat-a');
        Http::fake([
            self::RUNS_URL => Http::sequence()
                ->push(['message' => 'Forbidden'], 403)
                ->push($this->runs([['CI', 'in_progress', null]]))
                ->push(['message' => 'Forbidden'], 403),
            '127.0.0.1:*' => Http::response('ok', 200),
        ]);

        $this->runSweep();
        Carbon::setTestNow('2026-10-03T10:05:00.000Z');
        $this->runSweep();
        Carbon::setTestNow('2026-10-03T10:10:00.000Z');
        $this->runSweep();

        $this->assertSentRunsReads(3);
        $this->assertSame(1, CiAwait::query()->count(), 'the second 403 follows an answer, so it confirms nothing');
        $this->assertSame([], $this->inbox());
    }

    public function test_a_401_then_a_403_more_than_a_minute_apart_confirms_nothing_and_the_record_becomes_403(): void
    {
        $this->seedAwait('seat-a');
        Http::fake([
            self::RUNS_URL => Http::sequence()->push(['message' => 'Bad credentials'], 401)->push(['message' => 'Forbidden'], 403),
            '127.0.0.1:*' => Http::response('ok', 200),
        ]);

        $this->runSweep();
        $this->assertSame(401, CiAwait::query()->sole()->unconfirmed_status);
        Carbon::setTestNow('2026-10-03T10:05:00.000Z');
        $this->runSweep();

        $this->assertSentRunsReads(2);
        $await = CiAwait::query()->sole();
        $this->assertSame(403, $await->unconfirmed_status, 'the record is the latest status, awaiting its own confirmation');
        $this->assertSame([], $this->inbox());
        $this->assertNoChannelPush();
    }

    public function test_a_refresh_refused_as_unreadable_says_the_seats_existing_await_was_removed(): void
    {
        Http::fake([
            self::RUNS_URL => Http::sequence()
                ->push($this->runs([['CI', 'in_progress', null]]))
                ->push(['message' => 'Not Found'], 404),
            '127.0.0.1:*' => Http::response('ok', 200),
        ]);
        $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);
        Carbon::setTestNow('2026-10-03T10:05:00.000Z');

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertSame('repo_unreadable', $out->body()['reason']);
        $this->assertStringContainsString('Your existing await on this head was removed', (string) $out->body()['error']);
        $this->assertStringNotContainsString('Nothing was stored', (string) $out->body()['error']);
        $this->assertSame(0, CiAwait::query()->count());
    }

    /** @return array<string, array{0: string}> */
    public static function finalTokenFaults(): array
    {
        return ['an empty token file' => ['empty'], 'a group-readable token file' => ['insecure']];
    }

    #[DataProvider('finalTokenFaults')]
    public function test_a_token_file_no_reader_can_use_is_refused(string $fault): void
    {
        if ($fault === 'empty') {
            File::put($this->dir.'/github/token', '');
        } else {
            chmod($this->dir.'/github/token', 0o644);
        }
        Http::fake();

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertSame('repo_unreadable', $out->body()['reason'] ?? null, json_encode($out->body()) ?: '');
        $this->assertSame(0, CiAwait::query()->count());
        $this->assertSentRunsReads(0);
    }

    public function test_a_token_file_absent_behind_a_directory_this_process_cannot_traverse_is_retried(): void
    {
        File::ensureDirectoryExists($this->dir.'/locked');
        config(['bridge.providers.github.token_path' => $this->dir.'/locked/token']);
        chmod($this->dir.'/locked', 0o000);
        try {
            if (is_readable($this->dir.'/locked')) {
                $this->markTestSkipped('this process traverses a 0000 directory (root), so the arm cannot be reached');
            }
            Http::fake(['127.0.0.1:*' => Http::response('ok', 200)]);

            $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);
        } finally {
            chmod($this->dir.'/locked', 0o700);
        }

        $this->assertTrue($out->ok, json_encode($out->body()) ?: '');
        $this->assertSame('unmeasured', $out->body()['result']['state']);
        $this->assertSame(1, CiAwait::query()->count());
    }

    public function test_a_writeback_json_that_does_not_load_is_retried_not_refused(): void
    {
        File::put($this->dir.'/writeback.json', '{not json');
        Http::fake(['127.0.0.1:*' => Http::response('ok', 200)]);

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertTrue($out->ok, json_encode($out->body()) ?: '');
        $this->assertSame('unmeasured', $out->body()['result']['state']);
        $this->assertStringContainsString('writeback.json did not load', (string) $out->body()['result']['read_error']);
        $this->assertSame(1, CiAwait::query()->count());
    }

    public function test_a_registration_with_no_github_read_token_is_refused_naming_where_it_looked(): void
    {
        File::delete($this->dir.'/github/token');
        Http::fake();

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertFalse($out->ok, json_encode($out->body()) ?: '');
        $this->assertSame('repo_unreadable', $out->body()['reason']);
        $this->assertStringContainsString('no GitHub read token', (string) $out->body()['error']);
        $this->assertStringContainsString('token source: single token file, file '.$this->dir.'/github/token', (string) $out->body()['error']);
        $this->assertSame(0, CiAwait::query()->count());
        $this->assertSentRunsReads(0);
    }

    public function test_a_repo_with_a_refused_write_token_path_is_refused_pointing_only_at_that_entry(): void
    {
        // The single token file (setUp) would serve the repo; it does not stand in for a repo
        // that declares its own token, so the remedy must not offer the store either.
        File::put($this->dir.'/writeback.json', (string) json_encode(['mappings' => [
            self::REPO => ['board_id' => 8, 'stages' => ['merged' => 52], 'write_token_path' => '~other/ci-read-token'],
        ]]));
        Http::fake();

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertFalse($out->ok, json_encode($out->body()) ?: '');
        $this->assertSame('repo_unreadable', $out->body()['reason']);
        $error = (string) $out->body()['error'];
        $this->assertStringContainsString('mapping for '.self::REPO.' write_token_path must be an absolute path', $error);
        $this->assertStringContainsString('Tell your operator, who can set '.self::REPO."'s write_token_path in writeback.json to the absolute path of a token file holding a token that can read its workflow runs (chmod 600, owned by the config dir's owner), or remove it — or, if", $error);
        $this->assertStringNotContainsString('[git-credential-map]', $error);
        $this->assertStringNotContainsString('~other/ci-read-token', $error, 'the configured value is never echoed');
        $this->assertSame(0, CiAwait::query()->count());
        $this->assertSentRunsReads(0);
    }

    public function test_a_token_file_this_process_cannot_read_is_retried_not_refused(): void
    {
        chmod($this->dir.'/github/token', 0o000);
        if (is_readable($this->dir.'/github/token')) {
            $this->markTestSkipped('this process reads a 0000 file (root), so the unreadable arm cannot be reached');
        }
        Http::fake(['127.0.0.1:*' => Http::response('ok', 200)]);

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertTrue($out->ok, json_encode($out->body()) ?: '');
        $this->assertSame('unmeasured', $out->body()['result']['state']);
        $this->assertSame(1, CiAwait::query()->count(), 'another process (the receiver) may read the file: the await is kept');
    }

    public function test_a_sweep_read_that_says_the_repo_cannot_be_read_ends_each_await_with_one_ci_await_unreadable(): void
    {
        $this->seedAwait('seat-a', pr: 5);
        $this->seedAwait('seat-b');
        Http::fake([self::RUNS_URL => Http::response(['message' => 'Not Found'], 404), '127.0.0.1:*' => Http::response('ok', 200)]);

        $this->runSweep();
        $this->runSweep();

        $this->assertSame(0, CiAwait::query()->count(), 'an unreadable repo is not waited on');
        $this->assertSentRunsReads(1);
        $lines = $this->inbox();
        $this->assertSame(['ci_await_unreadable', 'ci_await_unreadable'], array_column($lines, 'kind'));
        $this->assertChannelPushes(['seat-a' => ['ci_await_unreadable'], 'seat-b' => ['ci_await_unreadable']]);
        $mine = array_values(array_filter($lines, fn (array $l): bool => ($l['payload']['pr'] ?? null) === 5))[0];
        $this->assertSame('ci:'.self::REPO.'@'.self::SHA, $mine['subject_id']);
        $this->assertEquals([
            'repo' => self::REPO,
            'head_sha' => self::SHA,
            'pr' => 5,
            'registered_at' => '2026-10-03T10:00:00.000Z',
            'status' => 404,
            'error' => 'GitHub answered HTTP 404 to the workflow-run read (token source: single token file, file '.$this->dir.'/github/token)',
            'remedy' => CiRunsReader::unreadableRemedy(self::REPO),
        ], $mine['payload']);
    }

    public function test_a_registration_refused_as_unreadable_ends_another_seats_await_on_the_head_with_one_event(): void
    {
        $this->seedAwait('seat-b');
        Http::fake([self::RUNS_URL => Http::response(['message' => 'Not Found'], 404), '127.0.0.1:*' => Http::response('ok', 200)]);

        $out = $this->callTool('seat-a', 'ci_await', ['repo' => self::REPO, 'head_sha' => self::SHA]);

        $this->assertSame('repo_unreadable', $out->body()['reason']);
        $this->assertSame(0, CiAwait::query()->count());
        $this->assertChannelPushes(['seat-b' => ['ci_await_unreadable']]);
    }

    public function test_two_concurrent_reads_that_find_the_repo_unreadable_emit_exactly_once(): void
    {
        $this->seedAwait('seat-a');
        $service = $this->app->make(CiAwaitService::class);
        $reentered = false;
        Http::fake([
            self::RUNS_URL => function () use ($service, &$reentered) {
                if (! $reentered) {
                    $reentered = true;
                    $service->onWorkflowRunCompleted(self::REPO, self::SHA);
                }

                return Http::response(['message' => 'Not Found'], 404);
            },
            '127.0.0.1:*' => Http::response('ok', 200),
        ]);

        $service->onWorkflowRunCompleted(self::REPO, self::SHA);

        $this->assertTrue($reentered, 'the interleaving never happened, so this measured nothing');
        $this->assertSentRunsReads(2);
        $this->assertSame(['ci_await_unreadable'], array_column($this->inbox(), 'kind'));
        $this->assertChannelPushes(['seat-a' => ['ci_await_unreadable']]);
    }
}
