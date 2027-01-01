<?php

namespace Tests\Support;

use App\Bridge\ClientUpdate\CallerReport;
use App\Bridge\Scheduling\Handlers\CiAwaitSweepJob;
use App\Bridge\Scheduling\JobContext;
use App\Bridge\Scheduling\JobOutcome;
use App\Bridge\Scheduling\JobPassSource;
use App\Bridge\Support\BoardToolsConfig;
use App\Bridge\Tools\BoardToolDispatcher;
use App\Bridge\Tools\BoardToolsRegistry;
use App\Bridge\Tools\CallProvenance;
use App\Bridge\Tools\DispatchOutcome;
use App\Models\CiAwait;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * An install of its own for a CI wait test: a directory with the GitHub token and webhook secret, and
 * the ways in (the board tools, the signed webhook, the sweep) and out (the inbox, the channel).
 *
 * The using class calls {@see useCiAwaitInstall()} from `setUp()`, writes its seats with
 * {@see writeAgentFile()} and fakes GitHub and the seats' channels itself.
 */
trait CiAwaitFixture
{
    protected const REPO = 'octo/widgets';

    protected const SHA = '0123456789abcdef0123456789abcdef01234567';

    protected const HOOK_SECRET = 'ci-await-hook-secret'; // gitleaks:allow — test fixture

    protected string $dir;

    /** @param  array<string, mixed>  $config  settings beside, or instead of, the ones set here */
    protected function useCiAwaitInstall(string $now, array $config = []): void
    {
        $this->dir = TempPath::unique('ci-await');
        File::ensureDirectoryExists($this->dir.'/state');
        $this->writeSecretFile('github/token', 'gh-read-token');
        $this->writeSecretFile('github/webhook-secret-scope-octo%2Fwidgets', self::HOOK_SECRET);
        config($config + [
            'bridge.config_dir' => $this->dir,
            'bridge.secret_dir' => $this->dir,
            'bridge.state_dir' => $this->dir.'/state',
            // The registry's own after-response pass is not the subject here; the sweep is driven directly.
            'bridge.jobs.enabled' => false,
            'bridge.ci_await.ttl' => 21600,
        ]);
        Carbon::setTestNow($now);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    protected function writeSecretFile(string $path, string $value): void
    {
        File::ensureDirectoryExists(dirname($this->dir.'/'.$path));
        File::put($this->dir.'/'.$path, $value);
        chmod($this->dir.'/'.$path, 0o600);
    }

    /** `$channel` and `$classifier` are YAML: more keys of the `channel` block, and a whole `classifier` block. */
    protected function writeAgentFile(string $agent, int $port, string $channel = '', string $classifier = ''): void
    {
        File::put($this->dir."/{$agent}.yml", "subscriptions:\n  - provider: github\n    scopes: [".self::REPO."]\n"
            .$classifier."channel:\n  url: http://127.0.0.1:{$port}/\n".$channel);
    }

    /** @param  array<string, mixed>  $args */
    protected function callTool(string $agent, string $tool, array $args): DispatchOutcome
    {
        CallingSeatSeal::forANewServingProcess();
        $cfg = new BoardToolsConfig(
            enabled: true, tokenPath: null, boardId: 10, swimlaneId: 4, createStageId: 55,
            sharedSwimlaneId: null, coordBoardId: null, addressTags: [], transport: 'ssh',
        );

        return (new BoardToolDispatcher(new BoardToolsRegistry))->dispatch($tool, $args, $cfg, $agent, CallProvenance::NotSshd, null, CallerReport::unreported());
    }

    protected function seedAwait(string $agent = 'seat-a', ?int $pr = null, string $sha = self::SHA, int $expiresIn = 21600): CiAwait
    {
        return CiAwait::query()->create(['agent' => $agent, 'repo' => self::REPO, 'repo_name' => self::REPO, 'head_sha' => $sha, 'pr' => $pr, 'expires_at' => Carbon::now()->addSeconds($expiresIn)])->refresh();
    }

    /**
     * One run as the `workflow_run` deliveries leave it: by default completed, on {@see SHA}.
     *
     * @param  array<string, mixed>  $columns
     */
    protected function insertHeadRun(int $runId, array $columns = []): void
    {
        DB::table('ci_head_runs')->insert($columns + [
            'run_id' => $runId, 'repo' => self::REPO, 'repo_name' => self::REPO, 'head_sha' => self::SHA,
            'workflow_id' => 70 + $runId, 'workflow' => 'CI', 'run_number' => 1, 'run_attempt' => 1, 'event' => 'push',
            'status' => 'completed', 'conclusion' => ($columns['status'] ?? 'completed') === 'completed' ? 'success' : null,
            'html_url' => "https://github.com/octo/widgets/actions/runs/{$runId}", 'pr' => null,
            'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);
    }

    /** @param  array<string, mixed>  $payload  the delivery's body, without the repository and the sender */
    protected function postGitHubWebhook(string $event, array $payload): TestResponse
    {
        $body = (string) json_encode($payload + ['repository' => ['full_name' => self::REPO], 'sender' => ['id' => 4242]]);

        return $this->call('POST', '/webhooks/github?b='.self::REPO, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, self::HOOK_SECRET),
            'HTTP_X_GITHUB_DELIVERY' => uniqid('d', true),
            'HTTP_X_GITHUB_EVENT' => $event,
        ], content: $body);
    }

    protected function sweepAt(string $at): JobOutcome
    {
        Carbon::setTestNow($at);

        return $this->runSweep();
    }

    protected function runSweep(): JobOutcome
    {
        return $this->app->make(CiAwaitSweepJob::class)->run(new JobContext(CiAwaitSweepJob::INSTANCE, [], null, 300, JobPassSource::Tick));
    }

    /** @return list<array<string, mixed>> the shared inbox's lines, or those of `$agent`'s own file */
    protected function inbox(?string $agent = null): array
    {
        $path = $this->dir.'/state/inbox'.($agent === null ? '' : "-{$agent}").'.jsonl';

        return is_file($path)
            ? array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($path, FILE_IGNORE_NEW_LINES) ?: [])
            : [];
    }

    /** @return list<string> the kind of each intent pushed to a seat's channel, in order */
    protected function pushedKinds(): array
    {
        return array_values(array_map(
            static fn (array $pair): string => json_decode($pair[0]->body(), true)['intent']['kind'],
            Http::recorded(static fn (Request $r): bool => str_starts_with($r->url(), 'http://127.0.0.1:'))->all(),
        ));
    }
}
