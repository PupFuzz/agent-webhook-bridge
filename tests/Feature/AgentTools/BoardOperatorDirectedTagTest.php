<?php

namespace Tests\Feature\AgentTools;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\Support\BoardToolsHttpSeat;
use Tests\TestCase;

/**
 * On the wire: a description the rule file says earns a tag (`description.derived_tags`,
 * the `operator-directed` rule) gives the card that tag through `board_create_card` and through
 * `board_correct_card` when it writes that description; the tag is only ever added, sent once
 * however the caller spells it, and the result says which tag and why. Which descriptions earn it is
 * `Tests\Unit\Support\CardTextDerivedTagsTest`'s and the parity corpus's; this class holds the tools.
 */
class BoardOperatorDirectedTagTest extends TestCase
{
    use BoardToolsHttpSeat;
    use RefreshDatabase;

    private const BOARD = 10;

    private const OPERATOR = "What it is, in plain words.\n\nTechnical notes (for agents)\nIMPACT: REQUESTED\nREQUESTED BY: operator, chat 2026-10-29: \"add it\"";

    private const SOLA = "What it is, in plain words.\n\nTechnical notes (for agents)\nIMPACT: REQUESTED\nREQUESTED BY: sola-pm, chat 2026-10-29: \"the operator may want this\"";

    private const RUNTIME = "What it is, in plain words.\n\nTechnical notes (for agents)\nIMPACT: RUNTIME";

    private const NOTE = "the card gets the tag 'operator-directed', because the description says the operator asked for this card (IMPACT is REQUESTED and the REQUESTED BY line starts with \"operator\")";

    protected function setUp(): void
    {
        parent::setUp();
        $this->seatWithBoardTools('optag', 4, ['me' => 7001], self::BOARD);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /**
     * A board that registers no payload key (so the create stamps `created-by:me`) and holds card 42,
     * minted by this seat, carrying `$rowTags`.
     *
     * @param  list<string>|string|null  $rowTags  a string is an unreadable tag list
     */
    private function board(array|string|null $rowTags = ['created-by:me', 'a']): void
    {
        Http::fake(function (Request $request) use ($rowTags) {
            $url = urldecode($request->url());
            if (str_contains($url, '/custom_fields.json')) {
                return Http::response(['data' => []]);
            }
            if (str_contains($url, '/tasks/search.json')) {
                $row = ['id' => 42, 'board_id' => self::BOARD, 'swimlane_id' => 4, 'tags' => $rowTags, 'payload' => ['created_by' => 'me'], 'assigned_user_id' => null];

                return Http::response(['data' => str_contains($url, 'archived=1') ? [] : [$row]]);
            }
            if ($request->method() === 'POST') {
                return Http::response(['data' => ['id' => 77]], 201);
            }
            if ($request->method() === 'GET') {
                return Http::response(['data' => ['id' => 77, 'board_id' => self::BOARD, 'swimlane_id' => 4, 'assigned_user_id' => null]]);
            }

            return Http::response(['data' => ['id' => 42]]);
        });
    }

    /** @return list<array<string, mixed>> */
    private static function bodies(string $method, string $path): array
    {
        $out = [];
        Http::recorded(function (Request $r) use (&$out, $method, $path) {
            if ($r->method() === $method && str_ends_with(parse_url($r->url(), PHP_URL_PATH) ?: '', $path)) {
                $out[] = $r->data();
            }

            return false;
        });

        return $out;
    }

    /** @param list<string> $tags @return array{status: int, body: array<string, mixed>} */
    private function create(string $description, array $tags = []): array
    {
        return $this->tool('board_create_card', ['title' => 'Fix the login page', 'description' => $description] + ($tags === [] ? [] : ['tags' => $tags]));
    }

    // ─── board_create_card ───────────────────────────────────────────────────

    public function test_create_adds_the_tag_and_says_so_and_why(): void
    {
        $this->board();

        $r = $this->create(self::OPERATOR, ['x']);

        $this->assertSame(200, $r['status'], json_encode($r['body']));
        $this->assertSame(['x', 'operator-directed', 'created-by:me'], self::bodies('POST', '/tasks.json')[0]['tags'] ?? null);
        $this->assertSame([['tag' => 'operator-directed', 'note' => 'board_create_card: '.self::NOTE]], $r['body']['result']['derived_tags'] ?? null);
        $this->assertStringNotContainsString('add it', (string) json_encode($r['body']['result']['derived_tags']), 'the note quotes the description');
    }

    public function test_create_with_a_description_that_earns_nothing_adds_and_reports_nothing(): void
    {
        $this->board();

        foreach (['sola-pm quoting the operator' => self::SOLA, 'IMPACT is RUNTIME' => self::RUNTIME] as $label => $description) {
            $r = $this->create($description);
            $this->assertSame(200, $r['status'], $label);
            $this->assertArrayNotHasKey('derived_tags', $r['body']['result'], $label);
        }
        foreach (self::bodies('POST', '/tasks.json') as $sent) {
            $this->assertSame(['created-by:me'], $sent['tags'] ?? null);
        }
    }

    public function test_create_sends_the_tag_once_when_the_caller_already_passes_it_in_any_padding(): void
    {
        $this->board();

        $this->assertSame(200, $this->create(self::OPERATOR, ['x', 'operator-directed'])['status']);
        $this->assertSame(200, $this->create(self::OPERATOR, ['x', ' operator-directed '])['status']);

        $sent = self::bodies('POST', '/tasks.json');
        $this->assertSame(['x', 'operator-directed', 'created-by:me'], $sent[0]['tags'] ?? null);
        $this->assertSame(['x', 'operator-directed', 'created-by:me'], $sent[1]['tags'] ?? null, 'the caller\'s padded spelling is the same tag once trimmed');
    }

    // ─── board_correct_card ──────────────────────────────────────────────────

    public function test_a_description_correction_adds_the_tag_to_the_cards_own_tags(): void
    {
        $this->board(['created-by:me', 'a', 'no-automove']);

        $r = $this->tool('board_correct_card', ['card_id' => 42, 'description' => self::OPERATOR]);

        $this->assertSame(200, $r['status'], json_encode($r['body']));
        $this->assertSame(['description' => self::OPERATOR, 'tags' => ['created-by:me', 'a', 'no-automove', 'operator-directed']], self::bodies('PATCH', '/tasks/42.json')[0] ?? null);
        $this->assertSame(['description', 'tags'], $r['body']['result']['fields']);
        $this->assertSame([['tag' => 'operator-directed', 'note' => 'board_correct_card: '.self::NOTE]], $r['body']['result']['derived_tags'] ?? null);
    }

    public function test_a_card_already_holding_the_tag_in_any_padding_gets_no_tag_write(): void
    {
        $this->board(['created-by:me', ' operator-directed']);

        $r = $this->tool('board_correct_card', ['card_id' => 42, 'description' => self::OPERATOR]);

        $this->assertSame(200, $r['status'], json_encode($r['body']));
        $this->assertSame(['description' => self::OPERATOR], self::bodies('PATCH', '/tasks/42.json')[0] ?? null);
        $this->assertArrayNotHasKey('tags_written', $r['body']['result']);
        $this->assertSame('operator-directed', $r['body']['result']['derived_tags'][0]['tag'] ?? null);
    }

    public function test_a_tags_correction_beside_the_description_carries_the_tag_once(): void
    {
        $this->board(['created-by:me', 'a']);

        $plain = $this->tool('board_correct_card', ['card_id' => 42, 'description' => self::OPERATOR, 'tags' => ['c']]);
        $padded = $this->tool('board_correct_card', ['card_id' => 42, 'description' => self::OPERATOR, 'tags' => ['c', ' operator-directed']]);

        $this->assertSame(['c', 'operator-directed', 'created-by:me'], $plain['body']['result']['tags_written'] ?? null, json_encode($plain['body']));
        $this->assertSame(['c', 'operator-directed', 'created-by:me'], $padded['body']['result']['tags_written'] ?? null, json_encode($padded['body']));
    }

    public function test_a_description_without_the_line_removes_nothing_and_writes_no_tags(): void
    {
        $this->board(['created-by:me', 'operator-directed']);

        foreach (['a RUNTIME description' => self::RUNTIME, 'a clear' => ''] as $label => $description) {
            $r = $this->tool('board_correct_card', ['card_id' => 42, 'description' => $description]);
            $this->assertSame(200, $r['status'], $label);
            $this->assertArrayNotHasKey('derived_tags', $r['body']['result'], $label);
        }
        foreach (self::bodies('PATCH', '/tasks/42.json') as $sent) {
            $this->assertArrayNotHasKey('tags', $sent);
        }
    }

    public function test_a_name_only_correction_reads_no_tag_rule(): void
    {
        $this->board(['created-by:me']);

        $r = $this->tool('board_correct_card', ['card_id' => 42, 'name' => 'Fix the login page']);

        $this->assertSame(200, $r['status']);
        $this->assertSame([['name' => 'Fix the login page']], self::bodies('PATCH', '/tasks/42.json'));
    }

    /** The tag is added by replacing the whole list, so a list the bridge cannot read in full refuses rather than deletes. */
    public function test_an_unreadable_tag_list_refuses_a_description_that_earns_the_tag_and_writes_nothing(): void
    {
        $this->board('not-a-list');

        $earns = $this->tool('board_correct_card', ['card_id' => 42, 'description' => self::OPERATOR]);
        $this->assertSame(422, $earns['status']);
        $this->assertStringContainsString("this `description` earns the tag 'operator-directed'", (string) $earns['body']['error']);
        $this->assertSame([], self::bodies('PATCH', '/tasks/42.json'));

        // CONTROL: the same card takes a description that earns nothing.
        $this->assertSame(200, $this->tool('board_correct_card', ['card_id' => 42, 'description' => self::RUNTIME])['status']);
    }
}
