<?php

namespace Tests\Feature\AgentTools;

use App\Bridge\Tools\BoardNextCardTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CallingSeatSeal;
use Tests\Support\CoordRosterFixture;
use Tests\Support\PlainCardText;
use Tests\TestCase;

/**
 * `board_next_card` answers ONE card from the calling seat's own cards — In Progress, then
 * Prioritized, then Backlog, then position, then id — or none, with a reason and the In Review and
 * held counts. {@see BoardNextCardTool}.
 *
 * The board is drawn Backlog FIRST, the coordination framework's suggested column order, so a pull
 * order read off the drawing would hand Backlog out before Prioritized.
 */
class BoardNextCardTest extends TestCase
{
    use RefreshDatabase;

    private const ME = 7001;

    private const OTHER = 7002;

    private const HOME = 4;

    private const TOPIC = 9;

    private const BLOCKED = 60;

    private const BACKLOG = 48;

    private const PRIORITIZED = 54;

    private const IN_PROGRESS = 49;

    private const IN_REVIEW = 52;

    private const DONE = 53;

    private string $dir;

    private string $token = 'tools-bearer-nextcard';   // gitleaks:allow — test fixture

    /** @var list<array<string, mixed>> the board's live rows, edited between calls to stand for a move */
    private array $rows = [];

    /** The status the card search answers with instead of the rows, when set. */
    private ?int $searchStatus = null;

    protected function setUp(): void
    {
        parent::setUp();
        PlainCardText::legacyBoardFields();
        $this->dir = sys_get_temp_dir().'/tools-nextcard-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/kanban');
        File::put($this->dir.'/kanban/writeback-token', 'wb-token');   // gitleaks:allow — test fixture
        chmod($this->dir.'/kanban/writeback-token', 0o600);
        File::put($this->dir.'/me-tools-token', $this->token);
        chmod($this->dir.'/me-tools-token', 0o600);
        File::put($this->dir.'/me.yml', "subscriptions: []\nboard_tools:\n  enabled: true\n  transport: http\n"
            ."  auth:\n    token_path: {$this->dir}/me-tools-token\n"
            ."  board_id: 10\n  swimlane_id: ".self::HOME."\n  create_stage_id: 50\n");
        $this->pullFrom([self::BACKLOG, self::PRIORITIZED]);

        config([
            'bridge.config_dir' => $this->dir,
            'bridge.secret_dir' => $this->dir,
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
        ]);
        CoordRosterFixture::configure($this->dir.'/coord', ['me' => self::ME, 'other' => self::OTHER]);
        $this->fakeBoard();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** @param  list<int>  $stages  the mapping's `started_from_stages` */
    private function pullFrom(array $stages): void
    {
        File::put($this->dir.'/writeback.json', (string) json_encode(['mappings' => ['o/mine' => [
            'board_id' => 10,
            'stages' => ['started' => self::IN_PROGRESS, 'merged' => self::DONE],
            'started_from_stages' => $stages,
        ]]]));
    }

    private function fakeBoard(): void
    {
        Http::fake(function (Request $request) {
            $url = urldecode($request->url());
            if (str_contains($url, '/preload.json')) {
                return Http::response(['data' => [
                    'swimlanes' => [['id' => self::HOME], ['id' => self::TOPIC]],
                    'workflows' => [['stages' => [
                        ['id' => self::BLOCKED, 'name' => 'Blocked/Gated', 'external_id' => 'stage-blocked-gated', 'position' => 1, 'lane_type' => 'in_progress'],
                        ['id' => self::BACKLOG, 'name' => 'Backlog', 'external_id' => 'stage-backlog', 'position' => 2, 'lane_type' => 'in_progress'],
                        ['id' => self::PRIORITIZED, 'name' => 'Prioritized', 'external_id' => 'stage-prioritized', 'position' => 3, 'lane_type' => 'in_progress'],
                        ['id' => self::IN_PROGRESS, 'name' => 'In Progress', 'external_id' => 'stage-in-progress', 'position' => 4, 'lane_type' => 'in_progress'],
                        ['id' => self::IN_REVIEW, 'name' => 'In Review', 'external_id' => 'stage-in-review', 'position' => 5, 'lane_type' => 'in_progress'],
                        ['id' => self::DONE, 'name' => 'Done', 'external_id' => 'stage-done', 'position' => 6, 'lane_type' => 'done'],
                    ]]],
                ]]);
            }
            if (str_contains($url, '/tasks/search.json') && $this->searchStatus !== null) {
                return Http::response(['message' => 'refused'], $this->searchStatus);
            }
            if (str_contains($url, '/tasks/search.json')) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $lane = preg_match('/swimlane_id=(\d+)/', (string) ($query['q'] ?? ''), $m) === 1 ? (int) $m[1] : null;
                $data = array_values(array_filter($this->rows, fn (array $r): bool => $lane === null || $r['swimlane_id'] === $lane));

                return Http::response(['data' => $data, 'meta' => ['total' => count($data)]]);
            }

            return Http::response(['message' => 'unexpected request'], 500);
        });
    }

    /** @return array<string, mixed> */
    private static function row(int $id, int $stage, ?int $lane, ?int $assignee, float $position, int $priority = 0): array
    {
        return [
            'id' => $id, 'board_id' => 10, 'swimlane_id' => $lane, 'workflow_stage_id' => $stage,
            'name' => "card {$id}", 'tags' => [], 'assigned_user_id' => $assignee, 'position' => $position, 'priority' => $priority,
        ];
    }

    /** Stands for a move on the board: the card's row now sits in `$stage`. */
    private function move(int $id, int $stage): void
    {
        foreach ($this->rows as $i => $row) {
            if ($row['id'] === $id) {
                $this->rows[$i]['workflow_stage_id'] = $stage;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{status: int, body: array<string, mixed>}
     */
    private function next(array $args = []): array
    {
        return $this->tool('board_next_card', $args);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{status: int, body: array<string, mixed>}
     */
    private function tool(string $tool, array $args = []): array
    {
        CallingSeatSeal::forANewServingProcess();
        $response = $this->call('POST', '/agent-tools/call', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
        ], (string) json_encode(['tool' => $tool] + ($args === [] ? [] : ['args' => $args])));

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $response->getContent(), true);

        return ['status' => $response->status(), 'body' => $body];
    }

    public function test_it_answers_in_progress_then_prioritized_then_backlog_on_a_board_drawn_backlog_first(): void
    {
        $this->rows = [
            self::row(301, self::BACKLOG, self::HOME, null, 1),
            self::row(302, self::PRIORITIZED, self::HOME, null, 5),
            self::row(303, self::IN_PROGRESS, self::TOPIC, self::ME, 9),
        ];

        $first = $this->next();
        $this->assertSame(200, $first['status'], json_encode($first['body']));
        $this->assertSame(303, $first['body']['result']['card']['id']);
        $this->assertSame('In Progress', $first['body']['result']['card']['stage']);
        $this->assertSame('in progress, yours', $first['body']['result']['card']['why']);
        $this->assertSame(['In Progress' => 0, 'Prioritized' => 1, 'Backlog' => 1], $first['body']['result']['remaining']);

        $this->move(303, self::IN_REVIEW);
        $second = $this->next();
        $this->assertSame(302, $second['body']['result']['card']['id'], json_encode($second['body']));
        $this->assertSame('top of Prioritized, nobody holds it', $second['body']['result']['card']['why']);
        $this->assertSame(['In Progress' => 0, 'Prioritized' => 0, 'Backlog' => 1], $second['body']['result']['remaining']);

        $this->move(302, self::IN_REVIEW);
        $third = $this->next();
        $this->assertSame(301, $third['body']['result']['card']['id'], json_encode($third['body']));
        $this->assertSame('top of Backlog, nobody holds it', $third['body']['result']['card']['why']);
        $this->assertSame(['In Progress' => 0, 'Prioritized' => 0, 'Backlog' => 0], $third['body']['result']['remaining']);
    }

    /**
     * A High-priority card leads, as it leads `board_my_cards`' `triage.order` (DL-464): both tools
     * answer the same first card.
     */
    public function test_a_high_priority_backlog_card_outranks_a_normal_prioritized_card_and_is_triage_order_first(): void
    {
        $this->rows = [
            self::row(401, self::BACKLOG, self::HOME, null, 9, priority: 1),
            self::row(402, self::PRIORITIZED, self::HOME, null, 1),
        ];

        $next = $this->next();
        $this->assertSame(401, $next['body']['result']['card']['id'], json_encode($next['body']));
        $this->assertSame('high priority, in Backlog, nobody holds it', $next['body']['result']['card']['why']);
        $this->assertSame(['In Progress' => 0, 'Prioritized' => 1, 'Backlog' => 0], $next['body']['result']['remaining']);

        $mine = $this->tool('board_my_cards');
        $this->assertSame(401, $mine['body']['result']['triage']['order'][0], json_encode($mine['body']));
    }

    public function test_among_high_priority_cards_in_progress_leads_then_prioritized_then_backlog(): void
    {
        $this->rows = [
            self::row(411, self::BACKLOG, self::HOME, null, 1, priority: 1),
            self::row(412, self::PRIORITIZED, self::HOME, null, 9, priority: 1),
            self::row(413, self::IN_PROGRESS, self::HOME, self::ME, 5, priority: 1),
        ];

        $this->assertSame('high priority, in progress, yours', $this->next()['body']['result']['card']['why']);
        $this->move(413, self::IN_REVIEW);
        $this->assertSame(412, $this->next()['body']['result']['card']['id']);
    }

    public function test_within_a_column_it_answers_the_lowest_position_then_the_lowest_id(): void
    {
        $this->rows = [
            self::row(311, self::PRIORITIZED, self::HOME, null, 7),
            self::row(313, self::PRIORITIZED, self::HOME, null, 3),
            self::row(312, self::PRIORITIZED, self::HOME, null, 3),
        ];

        $res = $this->next();

        $this->assertSame(312, $res['body']['result']['card']['id'], json_encode($res['body']));
        $this->assertSame(['In Progress' => 0, 'Prioritized' => 2, 'Backlog' => 0], $res['body']['result']['remaining']);
    }

    /**
     * Both arms run with the column NOT a pull column and with a mapping that LISTS it as one: the
     * second is the case only the column's key keeps out.
     *
     * @return array<string, array{list<int>}>
     */
    public static function pullMappings(): array
    {
        return [
            'not a pull column' => [[self::BACKLOG, self::PRIORITIZED]],
            'listed as a pull column' => [[self::BLOCKED, self::BACKLOG, self::PRIORITIZED, self::IN_REVIEW]],
        ];
    }

    /** @param  list<int>  $pull */
    #[DataProvider('pullMappings')]
    public function test_a_held_card_alone_answers_no_card_with_a_reason(array $pull): void
    {
        $this->pullFrom($pull);
        $this->rows = [self::row(321, self::BLOCKED, self::HOME, self::ME, 1)];

        $res = $this->next();

        $this->assertSame(200, $res['status'], json_encode($res['body']));
        $this->assertNull($res['body']['result']['card']);
        $this->assertSame(BoardNextCardTool::REASON_NOTHING_TO_PULL, $res['body']['result']['reason']);
        $this->assertSame(1, $res['body']['result']['held']);
        $this->assertSame(0, $res['body']['result']['in_review']);
    }

    /** @param  list<int>  $pull */
    #[DataProvider('pullMappings')]
    public function test_an_in_review_card_is_never_answered(array $pull): void
    {
        $this->pullFrom($pull);
        $this->rows = [
            self::row(331, self::IN_REVIEW, self::HOME, self::ME, 0),
            self::row(332, self::BACKLOG, self::HOME, null, 9),
        ];

        $this->assertSame(332, $this->next()['body']['result']['card']['id']);

        $this->move(332, self::DONE);
        $res = $this->next();
        $this->assertNull($res['body']['result']['card'], json_encode($res['body']));
        $this->assertSame(BoardNextCardTool::REASON_NOTHING_TO_PULL, $res['body']['result']['reason']);
        $this->assertSame(1, $res['body']['result']['in_review']);
        $this->assertSame(0, $res['body']['result']['held']);
    }

    public function test_a_card_another_user_holds_in_my_lane_is_not_mine_and_is_not_answered(): void
    {
        $this->rows = [
            self::row(341, self::IN_PROGRESS, self::HOME, self::OTHER, 1),
            self::row(342, self::BACKLOG, self::HOME, null, 2),
        ];

        $this->assertSame(342, $this->next()['body']['result']['card']['id']);
    }

    public function test_no_cards_and_no_mapping_each_answer_their_own_reason(): void
    {
        $this->rows = [];
        $this->assertSame(BoardNextCardTool::REASON_NO_CARDS, $this->next()['body']['result']['reason']);

        File::delete($this->dir.'/writeback.json');
        $this->rows = [self::row(351, self::BACKLOG, self::HOME, null, 1)];
        $res = $this->next()['body']['result'];
        $this->assertNull($res['card']);
        $this->assertSame(BoardNextCardTool::REASON_COLUMNS_UNMAPPED, $res['reason']);
        $this->assertSame('no_mapping_on_board', $res['unmapped_reason']);
    }

    public function test_it_takes_no_argument(): void
    {
        $this->rows = [];

        $this->assertSame(422, $this->next(['limit' => 1])['status']);
    }

    public function test_a_board_that_refuses_the_lane_read_is_a_named_refusal_not_an_empty_queue(): void
    {
        $this->searchStatus = 401;

        $res = $this->next();

        $this->assertSame(422, $res['status'], json_encode($res['body']));
        $this->assertSame('board_read_failed', $res['body']['reason']);
        $this->assertStringContainsString('NO card was chosen', (string) $res['body']['error']);
    }
}
