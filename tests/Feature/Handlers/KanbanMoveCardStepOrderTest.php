<?php

namespace Tests\Feature\Handlers;

use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Handlers\KanbanMoveCardHandler;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Writeback\PrCorrelationComment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GitHubIssueCommentsStub;
use Tests\Support\PreloadStub;
use Tests\Support\ReleaseGateDeclarationStub;
use Tests\TestCase;

/**
 * The ORDER of the move handler's steps, one row per way out of it: every request it sends and
 * every catalogued log row it writes, interleaved as they happen. The order of the guards is
 * behaviour — it decides which refusal a card that fails two of them gets, what is read before a
 * refusal, and which refusals still stamp the card's correlation refs.
 *
 * Every row offers all three refs to a card that has none, so a path that stamps shows a
 * `PATCH card payload` and a path that does not shows none. What each request and row CARRIES is
 * {@see KanbanMoveCardHandlerTest}'s and the classes' beside it to pin.
 */
class KanbanMoveCardStepOrderTest extends TestCase
{
    use RefreshDatabase;

    private const ALERT_URL = 'http://127.0.0.1:9931/';

    private const STAGES = ['started' => 49, 'opened' => 50, 'merged' => 52, 'merged_to_main' => 53, 'closed_unmerged' => 54];

    /** The board-scoped membership check, which every path that reaches kanban makes first. */
    private const LOOKUP = 'GET search board 8 card 5';

    private const ALERT = 'POST alert';

    /** The report on the pull request: read its comments, then post one. */
    private const PR_COMMENT = ['GET pr comments', 'POST pr comment', 'log pr_correlation_comment.posted'];

    private const STAMP = ['PATCH card payload', 'log move_card.stamped'];

    private string $dir;

    private string|false $origGhToken;

    /** @var list<string> */
    private array $trace = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/mvorder-'.uniqid();
        foreach (['kanban/writeback-token', 'github/token'] as $token) {
            File::ensureDirectoryExists(dirname($this->dir.'/'.$token));
            File::put($this->dir.'/'.$token, 'fixture-token');
            chmod($this->dir.'/'.$token, 0o600);
        }
        config([
            'bridge.config_dir' => $this->dir,
            'bridge.secret_dir' => $this->dir,
            'bridge.state_dir' => $this->dir.'/state',
            'bridge.providers.kanban.api_base_url' => 'https://kanban.example.com/api/v3',
        ]);
        $this->origGhToken = getenv('GH_TOKEN');
        putenv('GH_TOKEN');
        Event::listen(RequestSending::class, function (RequestSending $event): void {
            $this->trace[] = self::describe($event->request);
        });
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            if (isset($event->context['catalog_id'])) {
                $this->trace[] = 'log '.$event->context['catalog_id'];
            }
        });
    }

    protected function tearDown(): void
    {
        putenv($this->origGhToken === false ? 'GH_TOKEN' : 'GH_TOKEN='.$this->origGhToken);
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /**
     * @param  list<string>  $expected
     * @param  array<string, mixed>  $payload  laid over a merge that offers every ref
     * @param  array<string, mixed>  $card  laid over an unpinned card in progress with no refs
     * @param  array<string, mixed>|null  $mapping  laid over a mapping of every outcome; null writes no writeback.json
     * @param  array<string, int>  $failing  the status a request answers, by its `describe()` line
     * @param  bool  $gated  the repo declares a release gate that owns the Released stage
     * @param  int|null  $lookupBoard  the board the board-scoped lookup finds the card on
     */
    #[DataProvider('waysOut')]
    public function test_each_way_out_makes_these_requests_and_log_rows_in_this_order(
        array $expected,
        array $payload = [],
        array $card = [],
        ?array $mapping = [],
        array $failing = [],
        bool $gated = false,
        ?int $lookupBoard = 8,
    ): void {
        if ($mapping !== null) {
            File::put($this->dir.'/writeback.json', (string) json_encode([
                'identity_id' => 4242,
                'alert_channel' => ['url' => self::ALERT_URL],
                'mappings' => ['owner/repo' => $mapping + ['board_id' => 8, 'stages' => self::STAGES]],
            ]));
        }
        $this->fakePeers($card, $failing, $gated, $lookupBoard);

        $thrown = null;
        try {
            (new KanbanMoveCardHandler)->handle(
                ReactionTarget::make('kanban_move_card', '5', payload: $payload + self::payload('merged')),
                AgentConfig::fromArray('prod-agent', ['identity' => ['kanban_user_id' => 1], 'subscriptions' => []]),
            );
        } catch (RequestException $e) {
            $thrown = 'throws '.$e->response->status();
        }

        $this->assertSame($expected, $thrown === null ? $this->trace : [...$this->trace, $thrown]);
    }

    /** @return array<string, array<string, mixed>> */
    public static function waysOut(): array
    {
        return self::refusedBeforeKanbanIsAsked() + self::refusedByWhatKanbanAnswers() + self::refusedByTheCard()
            + self::heldAtItsStage() + self::moved();
    }

    /** @return array<string, array<string, mixed>> */
    private static function refusedBeforeKanbanIsAsked(): array
    {
        return [
            'the card id is not an integer' => ['payload' => ['card_id' => 'x'], 'expected' => ['log move_card.card_id_not_int', self::ALERT]],
            'the repo is empty' => ['payload' => ['repo' => ''], 'expected' => ['log move_card.repo_or_outcome_invalid', self::ALERT]],
            'there is no writeback.json' => ['mapping' => null, 'expected' => ['log move_card.writeback_not_configured']],
            'the repo is not mapped' => ['payload' => ['repo' => 'owner/other'], 'expected' => ['log move_card.repo_not_mapped']],
            'no declared board maps the outcome' => [
                'mapping' => ['stages' => ['opened' => 50]],
                'payload' => ['card_token_near_miss' => true],
                'expected' => ['log move_card.no_stage_mapped'],
            ],
            'the card token is a near miss' => [
                'payload' => ['card_token_near_miss' => true],
                'expected' => ['log move_card.card_token_near_miss', self::ALERT, ...self::PR_COMMENT],
            ],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private static function refusedByWhatKanbanAnswers(): array
    {
        return [
            'the card is on no declared board' => ['lookupBoard' => null, 'expected' => [
                self::LOOKUP, self::LOOKUP.' archived', 'GET search board 8 any card',
                'log mapped_board_guard.card_id_not_established', self::ALERT, ...self::PR_COMMENT,
            ]],
            'the board the card is on does not map the outcome' => [
                'mapping' => ['boards' => ['13' => ['opened' => 96]]],
                'lookupBoard' => 13,
                'expected' => [self::LOOKUP, 'GET search board 13 card 5', 'log move_card.no_stage_mapped_on_card_board'],
            ],
            'kanban refuses the card read' => [
                'failing' => ['GET card' => 403],
                'expected' => [self::LOOKUP, 'GET card', 'log move_card.getcard_4xx', self::ALERT],
            ],
            'the card read fails for now' => ['failing' => ['GET card' => 503], 'expected' => [self::LOOKUP, 'GET card', 'throws 503']],
            'the card read is rate limited' => ['failing' => ['GET card' => 429], 'expected' => [self::LOOKUP, 'GET card', 'throws 429']],
            'the card that came back is on another board' => [
                'card' => ['board_id' => 999, 'tags' => ['program']],
                'expected' => [self::LOOKUP, 'GET card', 'log mapped_board_guard.card_not_on_mapped_board', self::ALERT, ...self::PR_COMMENT],
            ],
        ];
    }

    /**
     * Each card here also meets the condition of a LATER guard, so a row reds when two guards swap.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function refusedByTheCard(): array
    {
        return [
            'the card is a program parent, on a token nothing corroborates' => [
                'payload' => ['card_token_uncorroborated' => true],
                'card' => ['tags' => ['program', 'no-automove'], 'payload' => ['pr_number' => 900]],
                'expected' => [self::LOOKUP, 'GET card', 'log program_card_guard.parent_card', self::ALERT],
            ],
            'the token is not corroborated, on a card already at the stage' => [
                'payload' => ['card_token_uncorroborated' => true],
                'card' => ['workflow_stage_id' => 52, 'payload' => ['pr_number' => 900]],
                'expected' => [
                    self::LOOKUP, 'GET card', 'log move_card.card_token_uncorroborated', self::ALERT,
                    'POST card comment', 'log move_card.note_recorded', ...self::PR_COMMENT,
                ],
            ],
            'a start from a stage it may not promote from' => [
                'payload' => self::payload('started'),
                'card' => ['workflow_stage_id' => 50],
                'mapping' => ['started_from_stages' => [46]],
                'expected' => [self::LOOKUP, 'GET card', 'log move_card.started_not_promotable'],
            ],
            'a merge that would move the card backward' => [
                'card' => ['workflow_stage_id' => 53],
                'expected' => [self::LOOKUP, 'GET card', 'GET board stage order', 'log move_card.would_regress'],
            ],
            'a release merge that would move the card backward, on a gated repo' => [
                'payload' => self::payload('merged_to_main'),
                'card' => ['workflow_stage_id' => 54],
                'gated' => true,
                'expected' => [self::LOOKUP, 'GET card', 'GET board stage order', 'log move_card.would_regress'],
            ],
            'the stage order read is rate limited' => [
                'failing' => ['GET board stage order' => 429],
                'expected' => [self::LOOKUP, 'GET card', 'GET board stage order', 'throws 429'],
            ],
            'kanban refuses the move' => [
                'failing' => ['PATCH card stage' => 403],
                'expected' => [self::LOOKUP, 'GET card', 'GET board stage order', 'PATCH card stage', 'log move_card.move_4xx', self::ALERT],
            ],
            'the move fails for now' => [
                'failing' => ['PATCH card stage' => 503],
                'expected' => [self::LOOKUP, 'GET card', 'GET board stage order', 'PATCH card stage', 'throws 503'],
            ],
        ];
    }

    /**
     * The three paths that do not move the card and still stamp it.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function heldAtItsStage(): array
    {
        return [
            'the card is already at the stage, and pinned' => [
                'card' => ['workflow_stage_id' => 52, 'tags' => ['no-automove']],
                'expected' => [self::LOOKUP, 'GET card', ...self::STAMP],
            ],
            'the card is pinned, on a merge that would move it backward' => [
                'card' => ['workflow_stage_id' => 53, 'tags' => ['no-automove']],
                'expected' => [self::LOOKUP, 'GET card', 'log pin_guard.pinned', self::ALERT, ...self::STAMP],
            ],
            'the card is pinned, on a start from a stage it may not promote from' => [
                'payload' => self::payload('started'),
                'card' => ['workflow_stage_id' => 50, 'tags' => ['no-automove']],
                'expected' => [self::LOOKUP, 'GET card', 'log pin_guard.pinned', self::ALERT, ...self::STAMP],
            ],
            'the release gate owns the Released stage' => [
                'payload' => self::payload('merged_to_main'),
                'gated' => true,
                'expected' => [
                    self::LOOKUP, 'GET card', 'GET board stage order', 'GET release gate declaration',
                    'log release_gate_hold.declared', ...self::STAMP,
                ],
            ],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private static function moved(): array
    {
        $landed = ['PATCH card stage', 'log move_card.moved'];

        return [
            'a merge' => ['expected' => [self::LOOKUP, 'GET card', 'GET board stage order', ...$landed, ...self::STAMP]],
            'a merge whose refs the card answers differently' => [
                'card' => ['payload' => ['dl_number' => 'DL-9']],
                'expected' => [
                    self::LOOKUP, 'GET card', 'GET board stage order', ...$landed,
                    'log move_card.correlation_ref_not_stamped', self::ALERT, 'POST card comment', 'log move_card.note_recorded',
                    ...self::PR_COMMENT, ...self::STAMP,
                ],
            ],
            'a merge whose stamp kanban refuses' => [
                'failing' => ['PATCH card payload' => 422],
                'expected' => [
                    self::LOOKUP, 'GET card', 'GET board stage order', ...$landed,
                    'PATCH card payload', 'log move_card.stamp_4xx', self::ALERT,
                ],
            ],
            'a merge whose stamp is rate limited' => [
                'failing' => ['PATCH card payload' => 429],
                'expected' => [
                    self::LOOKUP, 'GET card', 'GET board stage order', ...$landed,
                    'PATCH card payload', 'log move_card.stamp_transient_failure', 'throws 429',
                ],
            ],
            'a merge on a board whose stage order does not read' => [
                'failing' => ['GET board stage order' => 503],
                'expected' => [
                    self::LOOKUP, 'GET card', 'GET board stage order', 'log move_card.stage_order_unreadable', ...$landed, ...self::STAMP,
                ],
            ],
            'a release merge in a repo with no release gate' => [
                'payload' => self::payload('merged_to_main'),
                'expected' => [
                    self::LOOKUP, 'GET card', 'GET board stage order', 'GET release gate declaration', 'GET repo', ...$landed, ...self::STAMP,
                ],
            ],
            'a start from a stage it may promote from' => [
                'payload' => self::payload('started'),
                'card' => ['workflow_stage_id' => 46],
                'mapping' => ['started_from_stages' => [46]],
                'expected' => [self::LOOKUP, 'GET card', ...$landed, ...self::STAMP],
            ],
            'a start that takes a pinned card out of a parked stage, with no owner' => [
                'payload' => self::payload('started'),
                'card' => ['workflow_stage_id' => 46, 'tags' => ['no-automove'], 'assigned_user_id' => null],
                'mapping' => ['unpark_from_stages' => [46]],
                'expected' => [
                    self::LOOKUP, 'GET card', ...$landed, 'log owner.moved_without_owner', self::ALERT,
                    'log move_card.auto_unparked', self::ALERT, ...self::STAMP,
                ],
            ],
            'a reopen that takes a pinned card out of the abandon stage, with no owner' => [
                'payload' => self::payload('reopened'),
                'card' => ['workflow_stage_id' => 54, 'tags' => ['no-automove'], 'assigned_user_id' => null],
                'expected' => [
                    self::LOOKUP, 'GET card', 'GET board stage order', ...$landed, 'log owner.moved_without_owner', self::ALERT,
                    'log move_card.revived_on_reopen', self::ALERT, ...self::STAMP,
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function payload(string $outcome): array
    {
        return [
            'card_id' => 5, 'repo' => 'owner/repo', 'outcome' => $outcome,
            'stamp_dl' => 'DL-77', 'stamp_pr' => 148, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/148',
        ] + PrCorrelationComment::evidence($outcome, 148, 'card-5-thing', 'feat: a thing (closes card#5)');
    }

    /**
     * @param  array<string, mixed>  $card
     * @param  array<string, int>  $failing
     */
    private function fakePeers(array $card, array $failing, bool $gated, ?int $lookupBoard): void
    {
        $card += [
            'id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49,
            'payload' => [], 'tags' => [], 'block_reason' => null, 'assigned_user_id' => 7,
        ];
        $github = new GitHubIssueCommentsStub;
        Http::fake(function (Request $request) use ($failing) {
            $status = $failing[self::describe($request)] ?? null;

            return $status === null ? null : Http::response(['message' => 'fixture'], $status);
        });
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/search.json*' => fn (Request $request) => match (true) {
                str_contains(self::describe($request), 'any card') => Http::response(['data' => [['id' => 1, 'board_id' => 8]], 'meta' => ['total' => 1]]),
                self::describe($request) === "GET search board {$lookupBoard} card 5" => Http::response(['data' => [['id' => 5, 'board_id' => $lookupBoard]]]),
                default => Http::response(['data' => []]),
            },
            '*/tasks/5/comments.json' => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => $card]),
            'https://api.github.com/repos/owner/repo/issues/*' => fn (Request $request) => $github->answer($request),
        ]
            + PreloadStub::stub(8, [46 => 1, 54 => 7, 49 => 2, 50 => 3, 52 => 4, 53 => 5])
            + ($gated ? ReleaseGateDeclarationStub::declared() : ReleaseGateDeclarationStub::absent()));
    }

    /** A request as the table names it; an endpoint the table does not know keeps its url. */
    private static function describe(Request $request): string
    {
        $url = urldecode($request->url());

        return $request->method().' '.match (true) {
            str_starts_with($url, self::ALERT_URL) => 'alert',
            preg_match('/board_id=(\d+)( id=5)?/', $url, $m) === 1 => "search board {$m[1]} ".(isset($m[2]) ? 'card 5' : 'any card').(str_contains($url, 'archived') ? ' archived' : ''),
            str_ends_with($url, '/tasks/5/comments.json') => 'card comment',
            str_ends_with($url, '/tasks/5.json') && $request->method() === 'PATCH' => array_keys($request->data()) === ['payload'] ? 'card payload' : 'card stage',
            str_ends_with($url, '/tasks/5.json') => 'card',
            str_ends_with($url, '/boards/8/preload.json') => 'board stage order',
            str_contains($url, '/contents/.release-pr.json') => 'release gate declaration',
            str_ends_with($url, '/repos/owner/repo') => 'repo',
            str_contains($url, '/issues/148/comments') => $request->method() === 'GET' ? 'pr comments' : 'pr comment',
            default => $url,
        };
    }
}
