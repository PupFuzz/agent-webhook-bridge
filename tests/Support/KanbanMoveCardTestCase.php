<?php

namespace Tests\Support;

use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Handlers\KanbanMoveCardHandler;
use App\Bridge\Support\AgentConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The handler that moves a card for a pull request, driven directly: kanban is faked, and a usable
 * writeback token is in place. The `writeback.json` each test writes maps `owner/repo` to board 8, and the
 * delivery names card 5.
 */
abstract class KanbanMoveCardTestCase extends TestCase
{
    use RefreshDatabase;

    protected const ALERT_URL = 'http://127.0.0.1:9931/';

    /** Board 8, stage id => position: In Progress 49, In Review 50, Shipped 52, Released 53. */
    protected const STAGE_ORDER = [49 => 3072, 50 => 4096, 52 => 5120, 53 => 6144];

    protected string $dir;

    /**
     * Registered ONCE per test: `Http::fake()` also RESETS the recorded requests, so a second registration
     * would erase those of the first delivery.
     */
    protected bool $scopeLookupStubbed = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/mvcard-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/kanban');
        config([
            'bridge.config_dir' => $this->dir,
            'bridge.secret_dir' => $this->dir,
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
        ]);
        $this->writeToken();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function writeToken(): void
    {
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');
        chmod($this->dir.'/kanban/writeback-token', 0o600);
    }

    protected function writeWriteback(array $stages = ['merged' => 52], array $extra = []): void
    {
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => $stages] + $extra],
        ]));
    }

    protected function writeWritebackWithAlert(array $stages = ['merged' => 52], array $extra = []): void
    {
        File::put($this->dir.'/writeback.json', (string) json_encode([
            'identity_id' => 4242,
            'alert_channel' => ['url' => self::ALERT_URL],
            'mappings' => ['owner/repo' => ['board_id' => 8, 'stages' => $stages] + $extra],
        ]));
    }

    protected function writeAllOutcomes(): void
    {
        $this->writeWriteback(['opened' => 50, 'merged' => 52, 'merged_to_main' => 53, 'closed_unmerged' => 49]);
    }

    protected function writeAllOutcomesWithAlert(): void
    {
        $this->writeWritebackWithAlert(['opened' => 50, 'merged' => 52, 'merged_to_main' => 53, 'closed_unmerged' => 49]);
    }

    /**
     * `closed_unmerged` parks in Won't Do (77), which sits AFTER In Review (50), so a revival is a backward
     * move the no-regression guard refuses unless `revive_on_reopen` is on.
     */
    protected function writeReviveConfig(array $holdMarkerTags = [], bool $withAlert = false): void
    {
        $stages = ['opened' => 50, 'merged' => 52, 'merged_to_main' => 53, 'closed_unmerged' => 77];
        $extra = ['revive_on_reopen' => true, 'hold_marker_tags' => $holdMarkerTags];
        $withAlert
            ? $this->writeWritebackWithAlert($stages, $extra)
            : $this->writeWriteback($stages, $extra);
    }

    /**
     * A `merged_to_main` move asks GitHub whether the repo's release gate owns Released; this answers "no
     * declaration", so the gate holds nothing.
     */
    protected function clearReleaseGateFor(string $outcome): void
    {
        if ($outcome !== 'merged_to_main') {
            return;
        }
        File::ensureDirectoryExists($this->dir.'/github');
        File::put($this->dir.'/github/token', 'ghp_read');
        chmod($this->dir.'/github/token', 0o600);
        Http::fake(ReleaseGateDeclarationStub::absent());
    }

    protected function handle(array $payload): void
    {
        // Registered after the test's own stubs: the first matching one answers.
        if (! $this->scopeLookupStubbed) {
            Http::fake(ScopeLookupStub::onMappedBoard(8));
            $this->scopeLookupStubbed = true;
        }

        (new KanbanMoveCardHandler)->handle(
            ReactionTarget::make('kanban_move_card', '5', payload: $payload),
            AgentConfig::fromArray('prod-agent', ['identity' => ['kanban_user_id' => 1], 'subscriptions' => []]),
        );
    }

    protected function payload(array $over = []): array
    {
        return array_merge(['card_id' => 5, 'repo' => 'owner/repo', 'outcome' => 'merged'], $over);
    }

    protected function isAlertPush(Request $r): bool
    {
        return $r->method() === 'POST' && str_starts_with($r->url(), self::ALERT_URL);
    }

    /**
     * The stage order the no-regression guard reads for a `merged` outcome.
     *
     * @return array<string, mixed>
     */
    protected function fakePreload(): array
    {
        return PreloadStub::stub(8, [49 => 3, 52 => 5]);
    }

    /**
     * The card on a board ordered by {@see STAGE_ORDER}. The pin defaults are load-bearing: a row without
     * `block_reason` and `tags` reads as "not pinned" because nobody could READ the pin, so an unpinned
     * control would pass without exercising the predicate.
     *
     * @param  array<string, mixed>  $cardExtra  extra card fields (block_reason / tags / payload)
     */
    protected function fakeStageOrderAndCard(int $currentStage, array $cardExtra = []): void
    {
        Http::fake([
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => $currentStage]
                + $cardExtra
                + ['block_reason' => null, 'tags' => []]]),
        ] + PreloadStub::stub(8, self::STAGE_ORDER));
    }

    /** Board-8 order with Won't-Do (77) after In-Review; card at $currentStage. */
    protected function fakeReviveStageOrderAndCard(int $currentStage, array $cardData = [], bool $withAlert = false): void
    {
        $fakes = [
            '*/tasks/5.json' => Http::response(['data' => array_merge(
                ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => $currentStage], $cardData
            )]),
        ] + PreloadStub::stub(8, self::STAGE_ORDER + [77 => 7168]);
        if ($withAlert) {
            $fakes = [self::ALERT_URL.'*' => Http::response(['ok' => true])] + $fakes;
        }
        Http::fake($fakes);
    }

    /**
     * Card 5 behind a stateful `/tasks/{id}.json`, with the alert channel stubbed. $preloadStages is a
     * parameter rather than a wider default because the no-regression guard fails OPEN on a stage the order
     * does not name, so more ids here would silently change which arm other tests exercise.
     *
     * @param  array<string, mixed>  $row
     * @param  array<int, int>|null  $preloadStages  stage id => position; null keeps the default order
     */
    protected function stubCard5(array $row, bool $moveOnlyToken = false, ?array $preloadStages = null): KanbanCardStub
    {
        $stub = new KanbanCardStub([5 => array_replace(['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 50, 'block_reason' => null, 'tags' => []], $row)], $moveOnlyToken);
        Http::fake([self::ALERT_URL.'*' => Http::response(['ok' => true])] + $stub->stub()
            + PreloadStub::stub(8, $preloadStages ?? [49 => 3, 50 => 4, 52 => 5, 53 => 6, 77 => 7]));

        return $stub;
    }
}
