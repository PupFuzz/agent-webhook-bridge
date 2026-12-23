<?php

namespace Tests\Feature\AgentTools;

use App\Bridge\Support\CardTextRules;
use App\Bridge\Tools\BoardCardProjection;
use App\Bridge\Tools\BoardCreateCardTool;
use App\Bridge\Tools\BoardGetCardCommentsTool;
use App\Bridge\Tools\BoardGetCardsTool;
use App\Bridge\Tools\BoardSearchTool;
use App\Bridge\Tools\BoardToolDispatcher;
use App\Bridge\Tools\BoardToolsRegistry;
use App\Bridge\Tools\CallerTagPolicy;
use App\Bridge\Writeback\KanbanFieldLimits;
use App\Bridge\Writeback\OwnerTag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BundledChannelServer;
use Tests\TestCase;

/**
 * The reference channel server's `board_create_card` and `board_correct_card` tool
 * definitions RESTATE this repo's tag vocabulary and value caps to the model that calls
 * the tool, and this is the drift check canon #16 requires in exchange for keeping the
 * copies (card#8378 R1; widened to the create entry at R4).
 *
 * ⛔ DELETING THE COPY IS NOT AVAILABLE HERE, which is why this test exists instead. An
 * MCP `tools/list` schema is INLINE: the description string IS the surface the model
 * reads, there is no pointer it can follow to a doc, and a description that said "see the
 * bridge docs" would leave the model to guess which tags it may send. So the copies stay
 * and are GUARDED — a copy must move when the constant moves.
 *
 * WHAT IS PINNED IS THE VOCABULARY, NOT THE PROSE. Each entry of the reserved and
 * preserved sets, and each cap, must appear SOMEWHERE in that tool's definition; how the
 * sentence around it is worded is free. Adding a fifth reserved prefix and shipping a
 * server that still advertises four reds here — which is the failure that matters, since
 * the seat then sends a tag the bridge refuses and reads the 422 as a bridge bug.
 *
 * ⚠ THE EXTRACTION IS PER ENTRY, deliberately: `id:` is a substring of `card_id:` in
 * the correct-card schema, so a whole-file search would pass on an entry that named the
 * vocabulary nowhere. Each tool is cut out between its `name:` line and its own
 * `required:` line and searched alone.
 *
 * WHICH TERMS EACH ENTRY OWES follows what the bridge ENFORCES on that tool, read from
 * the tool classes rather than assumed: both tools run `CallerTagPolicy::sanitize`, so
 * both owe the reserved set and TAG_MAX; ⚠ since card#8486 BOTH also refuse on NAME_MAX —
 * `board_correct_card` on `name` and `board_create_card` on `title`, through the one
 * `BoardCallRefusal::overLongName()` — so the cap is pinned on both entries, each against
 * the property the tool actually bounds. (Until then it was the correction tool's alone,
 * and this docblock said pinning it on the create entry would demand the schema advertise
 * a cap the tool does not enforce. That reasoning was right and its premise moved.) Only a
 * correction has a PRESERVE set, so that stays pinned on the correct-card entry alone.
 *
 * ⛔ A BARE NUMBER IS NOT A DISCRIMINATING NEEDLE OVER A WHOLE ENTRY — watched, not
 * reasoned: the first widening searched the create entry for `64` and stayed green with
 * the tag cap deleted, because `idempotency_key`'s `[A-Za-z0-9.-]{1,64}` carries the same
 * digits. So a CAP is checked against the PROPERTY block it bounds (cut out between
 * `<property>: {` and the line that closes it) — the surface a seat reads to learn what
 * that field may be — while the reserved-set check stays on the whole entry, where the
 * words are distinctive. NAME_MAX is scoped the same way rather than left on the whole
 * entry: `255` happens to occur once in the correct-card definition today, which is a
 * property of this month's prose and not a guarantee, and the create entry has an
 * `idempotency_key` block already proving how cheaply a bare number collides.
 *
 * ⛔ STATED BOUND, measured rather than assumed: the reserved-set predicate is *somewhere
 * in that tool's definition*, and the correct-card definition restates the vocabulary
 * TWICE (the tool description and the `tags` property description). Deleting a term from
 * ONE of the two therefore stays green — checked, both directions. That is deliberate
 * (which sentence carries a term is prose, and pinning both would freeze the wording),
 * and it costs nothing on the failure that matters: a constant that GROWS is named in
 * neither copy, which is the direction watched red. The create entry states the
 * vocabulary once, so there the bound does not apply.
 */
class ChannelServerToolSurfaceRestatementTest extends TestCase
{
    /** @var array<string, string> tool name => the `required:` line that closes its schema */
    private const TAG_TOOLS = [
        'board_create_card' => "required: ['title', 'description']",
        'board_correct_card' => "required: ['card_id']",
    ];

    /**
     * Tools whose schema restates a cap but takes no tags, so they are outside {@see tagTools}.
     *
     * @var array<string, string> tool name => the `required:` line that closes its schema
     */
    private const CAPPED_UNTAGGED_TOOLS = [
        'board_comment_card' => "required: ['card_id', 'content']",
        'board_get_cards' => "required: ['ids']",
        'board_get_card_comments' => "required: ['card_id'],\n      additionalProperties: false,\n    },\n  },\n  {\n    name: 'board_search'",
        // No argument is required, so its schema closes on the key after `properties`.
        'board_search' => '      additionalProperties: false,',
    ];

    private function toolDefinition(string $tool): string
    {
        $src = BundledChannelServer::source();
        $start = strpos($src, "name: '{$tool}',");
        $this->assertNotFalse($start, "the channel server no longer defines {$tool} — a tool absent from TOOL_DEFINITIONS is unreachable from a seat");
        $end = strpos($src, self::TAG_TOOLS[$tool] ?? self::CAPPED_UNTAGGED_TOOLS[$tool], $start);
        $this->assertNotFalse($end, "{$tool}'s definition no longer ends where this test expects — re-anchor the extraction");

        return substr($src, $start, $end - $start);
    }

    /**
     * One property block of a tool's inputSchema — the surface a seat reads for that field.
     *
     * ⛔ THE EXTRACTION ASSERTS ITS OWN SCOPE, because the close anchor alone does not carry
     * it: a property written on ONE LINE (`title: { type: 'string', description: '…' },`)
     * has no `\n        },` of its own, so `strpos` runs on to the NEXT property's close and
     * the region silently grows to cover a field this one does not own. Measured, not
     * reasoned — against the pre-card#8486 schema, where `title` was exactly that one-liner,
     * this returned the `tags` block too. A cap check over an over-wide region is the same
     * defect the class docblock already records for a bare number over a whole entry: it can
     * pass on a digit that belongs to a neighbour. Every property in this schema sits at
     * eight spaces and its own keys at ten, so a sibling opener inside the region is the
     * signal — and it is an ANCHOR failure, not a schema verdict, which is what the message
     * says.
     */
    private function property(string $tool, string $property): string
    {
        $definition = $this->toolDefinition($tool);
        $start = strpos($definition, "{$property}: {");
        $this->assertNotFalse($start, "{$tool}'s schema no longer declares a `{$property}` property — re-anchor the extraction");
        $end = strpos($definition, "\n        },", $start);
        $this->assertNotFalse($end, "{$tool}'s `{$property}` property no longer closes where this test expects — re-anchor the extraction");

        $block = substr($definition, $start, $end - $start);
        $this->assertSame(
            0,
            preg_match('/\n {8}[A-Za-z_][A-Za-z0-9_]*:/', $block),
            "{$tool}'s `{$property}` property does not close before the next property begins, so this extraction covers a field it does not own — re-anchor it (a one-line property has no `},` of its own)"
        );

        return $block;
    }

    /**
     * card#9588: `idempotency_key` is bounded by what `idem:<agent>:` leaves of kanban's tag cap,
     * not by its own `{1,64}`, so the property a seat reads must name the tag the key is stored in
     * and that cap. Both needles are derived — the tag from the tool's own builder, the cap from
     * its constant followed by a word, because a bare `64` is satisfied by `{1,64}` alone.
     */
    public function test_the_create_entry_states_the_tag_the_idempotency_key_is_capped_by(): void
    {
        $block = $this->property('board_create_card', 'idempotency_key');

        $this->assertStringContainsString(BoardCreateCardTool::idemTag('<agent>', '<key>'), $block, 'board_create_card\'s `idempotency_key` no longer names the tag the key is stored in — a seat cannot work out its effective cap and sends a key the bridge refuses');
        $this->assertStringContainsString(KanbanFieldLimits::TAG_MAX.' characters', $block, 'board_create_card\'s `idempotency_key` no longer names the tag cap that bounds the key');
    }

    /** @return array<string, array{string}> */
    public static function tagTools(): array
    {
        return array_map(fn (string $tool) => [$tool], array_combine(array_keys(self::TAG_TOOLS), array_keys(self::TAG_TOOLS)));
    }

    /**
     * ⭐ THE SET GUARD, not a vocabulary guard (card#9170) — and it is the one this class was
     * missing. Everything above asks whether an ADVERTISED tool's description still names the
     * vocabulary the bridge enforces. None of it asks whether a tool the bridge SHIPS is
     * advertised at all, and that is the failure this repo has already measured: a seat
     * running a copy of this directory that predates a tool reports the tool "absent from my
     * surface" and the gap is attributed to the bridge (the `client_version` field exists
     * because of exactly that incident). Registering a fourth tool and shipping a server that
     * still advertises three is the same defect minted at the same seam, and until now nothing
     * would have gone red.
     *
     * ⛔ DELETING THE COPY IS UNAVAILABLE — an MCP `tools/list` entry IS the surface, inline,
     * with no pointer a model can follow — so canon #16's other arm applies and the copy is
     * GUARDED. The population is DERIVED from the registry rather than listed here, so a tool
     * added to the bridge cannot be exempted by forgetting to add it to a list.
     *
     * ⚠ STATED BOUND: this says the tool is NAMED in the file, not that its schema is right.
     * `clear_context` is deliberately outside the population — it is a LOCAL-exec tool that is
     * never proxied to the bridge, so it is in no bridge registry to derive.
     */
    public function test_every_tool_the_bridge_registers_is_advertised_by_the_reference_channel_server(): void
    {
        $src = (string) file_get_contents(base_path('examples/channel-servers/agent-webhook-bridge-channel.mjs'));
        $start = strpos($src, 'const TOOL_DEFINITIONS = [');
        $this->assertNotFalse($start, 'TOOL_DEFINITIONS no longer exists in the reference channel server — re-anchor this test');
        // Cut at the literal's own close, so a tool named only in a COMMENT further down the
        // file — `clear_context`'s block says the words "TOOL_DEFINITIONS" — cannot satisfy
        // this. The region has to be the array a seat's `tools/list` actually returns.
        $end = strpos($src, "\n];\n", $start);
        $this->assertNotFalse($end, 'the TOOL_DEFINITIONS literal no longer closes where this test expects — re-anchor it');
        $definitions = substr($src, $start, $end - $start);

        $registered = (new BoardToolsRegistry)->known();
        $this->assertNotEmpty($registered, 'the registry came back empty — the derivation, not the server, is what changed');

        foreach ($registered as $tool) {
            $this->assertStringContainsString(
                "name: '{$tool}',",
                $definitions,
                "the bridge registers `{$tool}` and the reference channel server does not advertise it — a tool absent from TOOL_DEFINITIONS is UNREACHABLE from every seat that deploys this directory, and the seat will report it missing as though the bridge lacked it"
            );
        }
    }

    /**
     * The ADVERTISED argument set of each tool, held equal to the set the bridge ENFORCES. The
     * schema's `additionalProperties: false` tells a client that no other key exists, and
     * {@see BoardToolDispatcher} is what makes that true — but only for the
     * keys each tool declares. A property the server advertises and the tool does not declare
     * turns a model's schema-valid call into a refusal; a key the tool declares and the server
     * omits is an argument no model can discover. Set EQUALITY for that reason, and the
     * population is the registry, so a new tool cannot be exempted by omission.
     *
     * ⚠ THE EXTRACTION IS TEXTUAL, like every other check in this class, and asserts its own
     * anchors: an entry is cut from its `name:` line to the next entry (or the array's close),
     * its `properties` block from `inputSchema`'s `properties: {` to the line closing it at six
     * spaces, and a property is a key at eight spaces inside that block. A reshaped file reds
     * as an anchor failure rather than as a false clean.
     */
    public function test_every_tool_advertises_exactly_the_argument_keys_the_bridge_accepts(): void
    {
        $src = BundledChannelServer::source();
        $registry = new BoardToolsRegistry;

        foreach ($registry->known() as $tool) {
            $start = strpos($src, "\n    name: '{$tool}',\n");
            $this->assertNotFalse($start, "the channel server no longer defines {$tool} at the entry indentation this test reads — re-anchor it");
            $next = strpos($src, "\n  {\n    name: '", $start + 1);
            $close = strpos($src, "\n];\n", $start);
            $this->assertNotFalse($close, 'the TOOL_DEFINITIONS literal no longer closes where this test expects — re-anchor it');
            $entry = substr($src, $start, ($next === false || $next > $close ? $close : $next) - $start);

            $this->assertMatchesRegularExpression(
                '/^ {6}additionalProperties: false,$/m',
                $entry,
                "the channel server's {$tool} schema does not declare `additionalProperties: false`, so a client is not told that the bridge refuses every key outside the declared set",
            );

            $propsStart = strpos($entry, "\n      properties: {\n");
            $this->assertNotFalse($propsStart, "{$tool}'s schema no longer opens `properties` where this test expects — re-anchor it");
            $propsEnd = strpos($entry, "\n      },\n", $propsStart);
            $this->assertNotFalse($propsEnd, "{$tool}'s `properties` block no longer closes where this test expects — re-anchor it");
            preg_match_all('/^ {8}([A-Za-z_][A-Za-z0-9_]*): /m', substr($entry, $propsStart, $propsEnd - $propsStart), $m);

            $advertised = $m[1];
            sort($advertised);
            $accepted = $registry->resolve($tool)?->acceptedArguments() ?? [];
            sort($accepted);

            $this->assertSame(
                $accepted,
                $advertised,
                "the channel server advertises {$tool}'s arguments as [".implode(', ', $advertised).'] but the bridge accepts ['.implode(', ', $accepted).'] — an advertised key the bridge does not accept is refused on a schema-valid call, and an accepted key the schema omits is undiscoverable',
            );
        }
    }

    /**
     * ⭐ THE SAME SET GUARD, TURNED ON THE PROSE — because the channel server was never the
     * only copy. Six tracked surfaces restated the shipped tool set, four of them as a
     * CARDINAL (*"four tools"*, *"the fourth tool"*), and a cardinal is a restatement of
     * whatever it counted (canon #16): it is not a false claim yet, it is a false claim with a
     * maintenance schedule, and it comes due on the day the fifth tool ships — which is
     * exactly the day nobody is reading the docs for the ones that already work. ⭐ THE
     * CARDINALS ARE GONE, and what replaced them is `docs/board-tools.md`'s TOOL TABLE, held
     * here against the registry in BOTH directions. A table is a surface a guard can read.
     *
     * ⚠ This one is set EQUALITY, not containment: a row for a tool the bridge does NOT
     * register is the same defect the other way round — a seat reads the doc, calls the tool
     * and gets an unknown-tool refusal from a bridge that never had it.
     */
    public function test_the_board_tools_doc_table_lists_exactly_the_tools_the_bridge_registers(): void
    {
        $doc = (string) file_get_contents(base_path('docs/board-tools.md'));
        $this->assertGreaterThan(
            0,
            preg_match_all('/^\| `([a-z][a-z_]*)` \| (?:read|write) \|/m', $doc, $matches),
            'docs/board-tools.md no longer carries a tool table this test can read — re-anchor it rather '
            .'than deleting the assertion: an extraction that matches nothing reports every doc complete',
        );

        $listed = array_values(array_unique($matches[1]));
        sort($listed);

        $this->assertSame(
            (new BoardToolsRegistry)->known(),
            $listed,
            'the tool table in docs/board-tools.md is not the set the bridge registers. A tool the bridge '
            .'ships and the doc omits is one no operator knows to enable; a tool the doc lists and the '
            .'bridge does not register is a call a seat will make and get refused for. The table is the '
            .'surface that replaced the prose CARDINALS this doc used to carry, so it is the thing that '
            .'has to stay true.',
        );
    }

    /**
     * The prose surfaces that name the tool SET rather than counting it. Each must NAME every
     * registered tool — weaker than the table's set equality (this asks containment, anywhere
     * in the file), and deliberately so: these are sentences and headings whose wording is
     * free, and what must not happen is a new tool going unmentioned on a page whose whole
     * subject is what the door offers.
     *
     * @return array<string, array{string}>
     */
    public static function toolSetProseSurfaces(): array
    {
        return array_map(
            fn (string $doc): array => [$doc],
            array_combine(
                $docs = ['docs/board-tools.md', 'docs/config-schema.md', 'docs/multi-host.md', 'examples/channel-servers/README.md'],
                $docs,
            ),
        );
    }

    #[DataProvider('toolSetProseSurfaces')]
    public function test_every_tool_the_bridge_registers_is_named_by_every_doc_that_states_the_set(string $doc): void
    {
        $prose = (string) file_get_contents(base_path($doc));

        foreach ((new BoardToolsRegistry)->known() as $tool) {
            $this->assertStringContainsString(
                $tool,
                $prose,
                "{$doc} states the board-tools set and does not name `{$tool}` — this page used to carry a "
                .'CARDINAL instead, which is how a shipped tool stays invisible on a page an operator reads '
                .'to find out what the door offers',
            );
        }
    }

    #[DataProvider('tagTools')]
    public function test_the_channel_server_advertises_every_reserved_tag_the_bridge_refuses(string $tool): void
    {
        $definition = $this->toolDefinition($tool);

        foreach ([...CallerTagPolicy::RESERVED_PREFIXES, ...CallerTagPolicy::RESERVED_BARE, OwnerTag::PREFIX] as $reserved) {
            $this->assertStringContainsString(
                $reserved,
                $definition,
                "the channel server's {$tool} definition does not name the reserved tag `{$reserved}`, so a seat reading it will send a tag the bridge refuses"
            );
        }
    }

    #[DataProvider('tagTools')]
    public function test_the_channel_server_advertises_the_tag_cap_the_bridge_enforces(string $tool): void
    {
        $this->assertStringContainsString(
            (string) KanbanFieldLimits::TAG_MAX,
            $this->property($tool, 'tags'),
            "the channel server's {$tool} `tags` property does not state the ".KanbanFieldLimits::TAG_MAX.'-character tag cap the bridge refuses on'
        );
    }

    public function test_the_channel_server_advertises_every_tag_a_correction_will_not_delete(): void
    {
        // The PRESERVE half is the one a caller cannot infer from the refusals: these are
        // tags a caller MAY supply and may not drop, so a seat told only about the
        // reserved set expects `tags: []` to empty the card.
        $definition = $this->toolDefinition('board_correct_card');

        foreach ([...CallerTagPolicy::PRESERVED_BARE, OwnerTag::PREFIX] as $preserved) {
            $this->assertStringContainsString(
                $preserved,
                $definition,
                "the channel server's board_correct_card definition does not name `{$preserved}`, which a correction preserves — a seat cannot tell from the refusals alone"
            );
        }
    }

    /**
     * ⚠ THE POPULATION HERE GREW AT card#8486, and it grew because the BRIDGE changed, not
     * because the guard was widened for its own sake: `board_create_card` bounds `title` at
     * NAME_MAX now, through the same primitive the correction tool's `name` uses. A schema
     * still advertising an unbounded title would send a seat a 256-character title the
     * bridge refuses — which is exactly the failure this class exists to red on.
     *
     * @return array<string, array{string, string}> tool => the property it bounds at NAME_MAX
     */
    public static function nameCapProperties(): array
    {
        return [
            'board_correct_card' => ['board_correct_card', 'name'],
            'board_create_card' => ['board_create_card', 'title'],
        ];
    }

    /**
     * `board_comment_card` refuses on {@see KanbanFieldLimits::COMMENT_MAX} over the body it sends,
     * so its `content` property must state that cap — the same failure as a stale NAME_MAX: a seat
     * sends a comment the bridge refuses and reads the 422 as a bridge bug.
     */
    public function test_the_channel_server_advertises_the_comment_cap_the_bridge_refuses_on(): void
    {
        $this->assertStringContainsString(
            (string) KanbanFieldLimits::COMMENT_MAX,
            $this->property('board_comment_card', 'content'),
            "the channel server's board_comment_card `content` property does not state the ".KanbanFieldLimits::COMMENT_MAX.'-character cap the bridge refuses on'
        );
    }

    #[DataProvider('nameCapProperties')]
    public function test_the_channel_server_advertises_the_name_cap_the_bridge_refuses_on(string $tool, string $property): void
    {
        $this->assertStringContainsString(
            (string) KanbanFieldLimits::NAME_MAX,
            $this->property($tool, $property),
            "the channel server's {$tool} `{$property}` property does not state the ".KanbanFieldLimits::NAME_MAX.'-character cap the bridge refuses on'
        );
    }

    /**
     * `board_get_cards` refuses more than {@see BoardGetCardsTool::MAX_IDS} ids, and its schema states
     * that cap twice — `maxItems`, which a client may enforce before sending, and the property's prose,
     * which is what a model reads. Both are pinned: a stale `maxItems` makes a client refuse a call the
     * bridge would take (or send one it refuses); stale prose sends a seat a call it reads as a bug.
     */
    public function test_the_channel_server_advertises_the_id_cap_the_bridge_refuses_on(): void
    {
        $block = $this->property('board_get_cards', 'ids');

        $this->assertStringContainsString('maxItems: '.BoardGetCardsTool::MAX_IDS.',', $block, "board_get_cards' `ids` maxItems is not the bridge's cap");
        $this->assertStringContainsString('at most '.BoardGetCardsTool::MAX_IDS, $block, "board_get_cards' `ids` description does not state the bridge's cap");
    }

    /**
     * The `fields` enum IS the projection vocabulary restated inline (an MCP schema has no pointer to
     * follow), so it is held EQUAL to {@see BoardCardProjection::FIELDS}: a field the bridge accepts and
     * the enum omits is undiscoverable, and one the enum offers and the bridge refuses turns a
     * schema-valid call into a 422.
     */
    /** @return array<string, array{string}> */
    public static function projectingTools(): array
    {
        return ['board_get_cards' => ['board_get_cards'], 'board_search' => ['board_search']];
    }

    #[DataProvider('projectingTools')]
    public function test_the_channel_server_advertises_exactly_the_fields_the_projection_offers(string $tool): void
    {
        $block = $this->property($tool, 'fields');
        $this->assertSame(1, preg_match('/enum: \[([^\]]*)\]/', $block, $m), "{$tool}' `fields` no longer carries an enum this test can read — re-anchor it");
        preg_match_all("/'([a-z_]+)'/", $m[1], $values);

        $advertised = $values[1];
        $offered = BoardCardProjection::FIELDS;
        sort($advertised);
        sort($offered);
        $this->assertSame($offered, $advertised);
    }

    /**
     * `board_search` refuses a `limit` over {@see BoardSearchTool::MAX_LIMIT} and defaults it to
     * {@see BoardSearchTool::DEFAULT_LIMIT}; the schema states the cap as `maximum` (which a client may
     * enforce) and both numbers in prose (which a model reads). A bare number is checked against its
     * own property block, with a word after it, so a neighbour's digits cannot satisfy it.
     */
    public function test_the_channel_server_advertises_the_search_limit_the_bridge_enforces(): void
    {
        $block = $this->property('board_search', 'limit');

        $this->assertStringContainsString('maximum: '.BoardSearchTool::MAX_LIMIT.',', $block);
        $this->assertStringContainsString('at most '.BoardSearchTool::MAX_LIMIT.')', $block);
        $this->assertStringContainsString('default '.BoardSearchTool::DEFAULT_LIMIT.',', $block);
    }

    /**
     * `board_get_card_comments` refuses a `limit` over {@see BoardGetCardCommentsTool::MAX_LIMIT} and
     * defaults it to {@see BoardGetCardCommentsTool::DEFAULT_LIMIT}; the schema states the cap as
     * `maximum` and both numbers in prose, so all three are held to the constants.
     */
    public function test_the_channel_server_advertises_the_comment_page_size_the_bridge_enforces(): void
    {
        $block = $this->property('board_get_card_comments', 'limit');

        $this->assertStringContainsString('maximum: '.BoardGetCardCommentsTool::MAX_LIMIT.',', $block);
        $this->assertStringContainsString('at most '.BoardGetCardCommentsTool::MAX_LIMIT.';', $block);
        $this->assertStringContainsString('default '.BoardGetCardCommentsTool::DEFAULT_LIMIT.')', $block);
    }

    /** The `lane` enum IS {@see BoardSearchTool::LANES} restated inline, so it is held equal to it. */
    public function test_the_channel_server_advertises_exactly_the_lanes_the_bridge_accepts(): void
    {
        $block = $this->property('board_search', 'lane');
        $this->assertSame(1, preg_match('/enum: \[([^\]]*)\]/', $block, $m), "board_search's `lane` no longer carries an enum this test can read — re-anchor it");
        preg_match_all("/'([a-z_]+)'/", $m[1], $values);

        $advertised = $values[1];
        $accepted = BoardSearchTool::LANES;
        sort($advertised);
        sort($accepted);
        $this->assertSame($accepted, $advertised);
    }

    /**
     * card#11987: the create entry's `description` property restates the filing bar's IMPACT kinds
     * and the extra line each needs, because a seat reads the schema and cannot follow a pointer to
     * the toolkit's rule file. The needles come from the VENDORED rule file the bridge enforces, so
     * a kind the toolkit adds reds here until the schema names it, and a kind or extra line the
     * schema names that the file no longer has reds too.
     */
    public function test_the_create_entry_states_every_impact_kind_the_bridge_enforces(): void
    {
        $rules = self::vendoredCardTextRules();
        $block = self::joinedText($this->property('board_create_card', 'description'));

        $label = $rules['description']['filing_bar']['label'];
        $kinds = $rules['description']['filing_bar']['kinds'] ?? [];
        $this->assertNotSame([], $kinds);
        foreach ($kinds as $kind) {
            $this->assertStringContainsString((string) $kind['kind'], $block);
            if (($kind['requires_line'] ?? '') !== '') {
                $this->assertStringContainsString($kind['requires_line'].':', $block);
            }
        }
        $this->assertStringContainsString($label.':', $block);
        foreach ($rules['description']['rules'] as $rule) {
            if (($rule['id'] ?? null) === 'D1') {
                $this->assertStringContainsString((string) $rule['divider'], $block);
            }
        }

        $this->assertSame(1, preg_match('/'.preg_quote($label, '/').': ([A-Z][A-Z-]*(?: \| [A-Z][A-Z-]*)*)/', $block, $m), "the create entry's `description` no longer states the {$label}: kinds as one `A | B` list — re-anchor the reverse check");
        $this->assertEqualsCanonicalizing(array_column($kinds, 'kind'), explode(' | ', $m[1]), "the create entry's `description` names a different set of {$label} kinds from the rule file the bridge enforces");
        preg_match_all('/"([A-Z][A-Z -]*):" line/', $block, $lines);
        $this->assertEqualsCanonicalizing(
            array_values(array_filter(array_column($kinds, 'requires_line'), fn ($l) => $l !== '')),
            $lines[1],
            "the create entry's `description` names a different set of extra lines from the rule file the bridge enforces"
        );
    }

    /**
     * card#12001: the create entry's `title` property states each title rule by its id and the rule
     * file's own summary, both ways — every rule in the vendored file is named with its summary, and
     * every rule id the schema names is one the file has — plus each length limit the file checks.
     * `board_correct_card`'s `name` points at this property rather than restating it.
     */
    public function test_the_create_entry_states_every_title_rule_the_bridge_enforces(): void
    {
        $rules = self::vendoredCardTextRules()['title']['rules'] ?? [];
        $this->assertNotSame([], $rules);
        $block = self::joinedText($this->property('board_create_card', 'title'));

        foreach ($rules as $rule) {
            $this->assertStringContainsString("{$rule['id']} ({$rule['summary']})", $block, "the create entry's `title` does not state rule {$rule['id']} as the rule file the bridge enforces does");
            foreach ($rule['checks'] as $check) {
                if ($check['kind'] === 'max_length') {
                    $this->assertStringContainsString("at most {$check['limit']} characters", $block, "the create entry's `title` does not state rule {$rule['id']}'s limit");
                }
            }
        }
        preg_match_all('/\b(T[0-9]+) \(/', $block, $named);
        $this->assertEqualsCanonicalizing(array_column($rules, 'id'), $named[1], "the create entry's `title` names a different set of title rules from the rule file the bridge enforces");
        $this->assertStringContainsString('held to the same plain-language title rules as board_create_card', self::joinedText($this->property('board_correct_card', 'name')));
    }

    /**
     * Both `description` properties name each tag the vendored rule file says a
     * description earns, because a seat reads the schema and not the rule file; a tag the toolkit
     * adds reds here until the schema names it.
     */
    public function test_both_description_properties_name_every_tag_a_description_earns(): void
    {
        $tags = array_column(self::vendoredCardTextRules()['description']['derived_tags'] ?? [], 'tag');
        $this->assertNotSame([], $tags, 'control: the vendored rule file names no derived tag');
        foreach (['board_create_card', 'board_correct_card'] as $tool) {
            $block = self::joinedText($this->property($tool, 'description'));
            foreach ($tags as $tag) {
                $this->assertStringContainsString((string) $tag, $block, "{$tool}'s `description` does not name the tag {$tag} a description earns");
            }
            $this->assertStringContainsString('derived_tags', $block, "{$tool}'s `description` does not name the result key that reports the tag");
        }
    }

    /** @return array<string, mixed> */
    private static function vendoredCardTextRules(): array
    {
        $rules = json_decode((string) file_get_contents(base_path(CardTextRules::VENDORED_PATH)), true);
        self::assertIsArray($rules);

        return $rules;
    }

    /**
     * A property block with its JS string concatenations (`'…' +\n '…'`) joined, so a phrase the
     * source wraps across two literals reads as the one sentence a seat sees.
     */
    private static function joinedText(string $block): string
    {
        return (string) preg_replace('/([\'"])\s*\+\s*([\'"])/', '', $block);
    }
}
