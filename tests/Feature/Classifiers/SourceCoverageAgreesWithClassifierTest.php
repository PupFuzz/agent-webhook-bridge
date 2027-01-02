<?php

namespace Tests\Feature\Classifiers;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Checks\WritebackSourceCoverageCheck;
use App\Bridge\Classifiers\GitHubPrCardMoveClassifier;
use App\Bridge\Dispatch\Actor;
use App\Bridge\Dispatch\ClassifyContext;
use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\Finding;
use App\Bridge\Support\Severity;
use App\Bridge\Writeback\WritebackClientFactory;
use App\Bridge\Writeback\WritebackConfig;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MaterializesChecks;
use Tests\Support\PullRequestRepos;
use Tests\TestCase;

/** What `writeback.source_coverage` says about a card, held against what the classifier does with it. */
class SourceCoverageAgreesWithClassifierTest extends TestCase
{
    use MaterializesChecks;

    private const STAGES = ['opened' => 50, 'merged' => 52, 'merged_to_main' => 53];

    private const ON_BOARD = ['board_id' => 8, 'stages' => self::STAGES];

    private const THROUGH_BOARDS = ['board_id' => 2, 'stages' => self::STAGES, 'boards' => ['8' => self::STAGES]];

    private const WILL_NOT = 'a merge titled `Closes DL-<n>` will not move it; one titled `closes card#<id>` can';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/source-coverage-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/writeback-token', 'wb');
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        config([
            'bridge.config_dir' => $this->dir,
            'bridge.secret_dir' => $this->dir,
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
            'bridge.writeback.correlation' => 'ref',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** @return array<string, array{array<string, array<string, mixed>>, ?string, string, bool}> */
    public static function cards(): array
    {
        $two = ['owner/repo' => self::ON_BOARD, 'owner/other' => self::ON_BOARD];
        $hub = ['owner/repo' => self::ON_BOARD, 'owner/hub' => self::THROUGH_BOARDS];

        return [
            'shared board, no source' => [$two, null, 'owner/repo', false],
            'shared board, source of the merging repo' => [$two, 'owner/repo', 'owner/repo', true],
            'shared board, source not mapped' => [$two, 'owner/gone', 'owner/repo', false],
            'board named only in boards, its own source' => [$hub, 'owner/hub', 'owner/hub', false],
            'board named only in boards by the only repo, no source' => [['owner/hub' => self::THROUGH_BOARDS], null, 'owner/hub', false],
            'board of one repo, no source' => [['owner/repo' => self::ON_BOARD], null, 'owner/repo', true],
        ];
    }

    /** @param  array<string, array<string, mixed>>  $mappings */
    #[DataProvider('cards')]
    public function test_the_check_says_what_a_merge_does(array $mappings, ?string $source, string $mergingRepo, bool $dlMoves): void
    {
        File::put($this->dir.'/writeback.json', (string) json_encode(['identity_id' => 4242, 'mappings' => $mappings]));
        $this->fakeCardFiveOnBoardEight($source);

        $this->assertSame($dlMoves ? ['5'] : [], $this->cardsMovedByAMerge($mergingRepo, 'fix it, Closes DL-42'));
        $this->assertSame(['5'], $this->cardsMovedByAMerge($mergingRepo, 'fix it, closes card#5'));

        $finding = $this->findingOnBoardEight();
        $this->assertSame($dlMoves ? Severity::Ok : Severity::Warn, $finding->severity, $finding->message);
        $this->assertSame(! $dlMoves, str_contains($finding->message, self::WILL_NOT), $finding->message);
    }

    /** Answers the by-ref lookup by board and `source`, as kanban does. */
    private function fakeCardFiveOnBoardEight(?string $source): void
    {
        $card = ['id' => 5, 'board_id' => 8, 'external_link' => null, 'payload' => ['dl_number' => 'DL-42']
            + ($source !== null ? ['pr_url' => "https://github.com/{$source}/pull/7"] : [])];

        Http::fake(function (Request $request) use ($card, $source) {
            $url = urldecode($request->url());
            $found = str_contains($url, '/by-ref.json')
                ? str_contains($url, '/boards/8/') && (! preg_match('/[?&]source=([^&]+)/', $url, $m) || $m[1] === $source)
                : str_contains($url, 'board_id=8');

            return Http::response(['data' => $found ? [$card] : [], 'links' => ['next' => null]]);
        });
    }

    /** @return list<string> */
    private function cardsMovedByAMerge(string $repo, string $title): array
    {
        $result = (new GitHubPrCardMoveClassifier)->classify(new ClassifyContext(
            'pull_request.closed',
            [
                'pull_request' => PullRequestRepos::same([
                    'number' => 9, 'merged' => true, 'title' => $title,
                    'base' => ['ref' => 'main'], 'head' => ['ref' => 'card-5-fix'],
                ]),
                'repository' => ['full_name' => $repo],
            ],
            new Actor('999'),
            'github',
            $repo,
            AgentConfig::fromArray('test-agent', ['identity' => ['kanban_user_id' => 1], 'subscriptions' => []]),
        ));

        return array_map(
            fn (ReactionTarget $t): string => $t->targetId,
            array_values(array_filter($result->targets, fn (ReactionTarget $t): bool => $t->handler === 'kanban_move_card')),
        );
    }

    private function findingOnBoardEight(): Finding
    {
        $ctx = new CheckContext;
        $ctx->writeback = WritebackConfig::loadDefault();
        $ctx->client = WritebackClientFactory::make();
        $findings = array_values(array_filter(
            $this->findingsOf(new WritebackSourceCoverageCheck, $ctx),
            fn (Finding $f): bool => str_contains($f->message, 'board 8'),
        ));
        $this->assertCount(1, $findings);

        return $findings[0];
    }
}
