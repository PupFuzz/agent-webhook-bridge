<?php

namespace Tests\Feature\Writeback;

use App\Bridge\Writeback\PinGuard;
use Tests\Feature\AgentTools\AgentToolsCallTest;
use Tests\Feature\AgentTools\BoardSeatCardsTest;
use Tests\Feature\AgentTools\BoardTakeCardStartTest;
use Tests\Feature\Handlers\KanbanBlockReasonHandlerTest;
use Tests\Feature\Handlers\KanbanCoordCardHandlerTest;
use Tests\Feature\Handlers\KanbanDependabotCardHandlerTest;
use Tests\Feature\Handlers\KanbanMoveCardHandlerTest;
use Tests\Support\SourceScan;
use Tests\TestCase;

/**
 * The structural enforcer for the pin's FIELD-WRITE half. A pin holds a card's stage, its
 * lifecycle and the fields {@see PinGuard::PINNED_FIELDS} names. The stage-and-lifecycle half is a
 * census a reader runs by hand (`PinGuard`'s docblock owns the `moveCard(` / `archiveCard(`
 * recipe); this class is the field half, and it runs itself.
 *
 * POPULATION: every `->patchCard(` call in every `*.php` under `app/`, derived on every run, never
 * a list of producers: a list cannot show the producer nobody added to it. It is read with PHP's
 * own tokenizer, so a docblock mention, a `{@see}` and the declaration are not sites.
 * {@see KanbanClient::patchCard} is the single primitive a field write is expressed in
 * ({@see KanbanClient::archiveCard} deliberately is not — it sends a top-level `_action` CONTROL
 * key), and that premise is checked too
 * ({@see test_the_only_raw_patch_calls_in_app_are_the_listed_client_primitives}). Sites are keyed
 * `<path under app/>::<enclosing function>#<ordinal>` — never by line number, whose only
 * remediation ("re-derive the offsets") would absorb a new producer without a second thought.
 *
 * THE RULE: a site is clean when EITHER its field set is made of array literals that name no
 * governed field, OR a `PinGuard::` consult precedes it in the same function body. A field set the
 * scanner cannot read in full — a variable, a caller-built array, a literal with a spread or a key
 * that is not a plain quoted string, a union with either — is treated as POSSIBLY GOVERNED and
 * needs the consult, which is the safe direction. There is no exemption list, so a new producer
 * cannot be exempted quietly.
 *
 * ⛔ STATED BOUNDS — WHAT A GREEN RUN SAYS, AND IT IS LESS THAN THE CLASS NAME SUGGESTS.
 * It says exactly two things: no `patchCard` site writes a governed field without a
 * `PinGuard::` CALL somewhere textually before it in the same body, and every derived
 * producer CITES at least one test method that EXISTS. It does NOT say "no pinned card can
 * be written", and it does NOT say the cited tests assert what their names claim.
 *  - **The consult is verified to be PRESENT, not to be HONOURED.** A defeated consult reads
 *    identically to a live one here: `false && PinGuard::isPinnedAgainst(...)`, or a call whose
 *    result is assigned and never read, satisfies this leg.
 *  - **The two legs do not add up to the guarantee.** The scanner cannot see a defeated consult,
 *    and the witness leg only asks `method_exists()`, so a defeated consult cited against a real
 *    but unrelated test passes both.
 *  - **What the witness leg IS worth:** it stops a producer from having NO evidence at all. The
 *    evidence is read by a REVIEWER, and the behavioural tests {@see PIN_WITNESSES} cites — not
 *    this class — are what say a refusal fires.
 *  - **Control flow between the consult and the write is not modelled** — same body, textually
 *    earlier. A write reachable AROUND the consult is not caught here. Closing this bound or the
 *    first one means parsing the honoured `if (…) { return; }` shape.
 *  - **`tests/` is not in the population.** A test double is not a writeback.
 *  - **The PREMISE leg matches ONE SPELLING of the raw verb**, which is narrower than its method
 *    name reads: an ARROW call on the token `patch` (`->patch(`, `?->patch(`). `Http::patch(`
 *    (static), a variable method name (`->{$verb}(`) and `->send('PATCH', …)` are outside it, and
 *    `ChannelPushTransport` already uses the last. So a green run says *no new ARROW `patch` call
 *    has appeared outside the listed client primitives* — never *a card field write cannot be
 *    spelled any other way*. Widening the predicate needs a fixture arm per spelling.
 *  - **This says nothing about the STAGE half of the pin.** `moveCard(` / `archiveCard(` are a
 *    different population with a different rule; `PinGuard`'s docblock owns that recipe.
 */
class PinnedFieldWriteCoverageTest extends TestCase
{
    /** The one field-write primitive; its call sites are the population. */
    private const WRITE_METHOD = 'patchCard';

    /** The HTTP verb that primitive is expressed in; every other use of it is the premise check's subject. */
    private const RAW_WRITE_VERB = 'patch';

    /**
     * The only bodies in `app/` that may reach the raw verb IN ITS ARROW-CALL SPELLING —
     * the premise the population rests on, at the reach its predicate actually has (the STATED
     * BOUNDS entry on the premise leg owns which spellings sit outside it).
     *
     * ⛔ THIS IS NOT THE EXEMPTION LIST THIS CLASS FORBIDS, and the difference is which way it
     * fails. An exemption list lets a new PRODUCER pass by being added to it. This one lets
     * nothing pass: a new `->patch(` site reds until somebody decides, in that change, whether
     * the pin governs the primitive they just wrote. Adding a line here to silence that red is
     * the misuse, and the assertion message says so.
     *
     * `renewWebhookSecret` writes a webhook (`/webhooks/{id}.json`), never a card, so the pin does
     * not govern it.
     *
     * @var list<string>
     */
    private const RAW_PATCH_SITES = [
        'Bridge/Provision/KanbanProvisionClient.php::renewWebhookSecret#1',
        'Bridge/Writeback/KanbanClient.php::archiveCard#1',
        'Bridge/Writeback/KanbanClient.php::patchCard#1',
    ];

    /** The guard a governed write must consult. A call through anything else is not the consult. */
    private const GUARD_CLASS = 'PinGuard';

    /** What {@see fieldSetAt} answers for a field set the tokenizer cannot read off the call. */
    private const UNREADABLE_FIELD_SET = '(not readable in full at the call site)';

    /** What {@see consultBefore} answers when no consult precedes the write. */
    private const NO_CONSULT = '(no PinGuard consult in this body)';

    /**
     * EVERY DERIVED SITE, MAPPED TO THE TESTS THAT DRIVE IT AGAINST A PINNED CARD — the
     * BEHAVIOURAL half of this check: one test that sees the refusal fire LOUDLY, and one that
     * proves an ordinary field write still succeeds on the same pinned row. The keys are asserted
     * SET-EQUAL to the derived population: a NEW producer reds until it has evidence, and evidence
     * for a producer that has gone reds as a stale entry.
     *
     * ⛔ This is not the producer roster. A site is here BECAUSE the scanner found it.
     *
     * ⚠ The cited method is verified to EXIST, not to assert what its name claims; the class
     * docblock's STATED BOUNDS say what follows from that.
     *
     * @var array<string, list<string>>
     */
    private const PIN_WITNESSES = [
        // GOVERNED — writes `name`. Refusal + its other pin spelling; there is no ungoverned
        // write on this leg to prove still lands, because it writes `{name}` and nothing else.
        'Bridge/Handlers/KanbanCoordCardHandler.php::restampNames#1' => [
            KanbanCoordCardHandlerTest::class.'::test_a_pinned_card_is_not_restamped_and_the_refusal_is_loud',
            KanbanCoordCardHandlerTest::class.'::test_a_card_tagged_no_automove_is_not_restamped_either',
        ],
        // GOVERNED — the dependabot twin of the leg above, same shape.
        'Bridge/Handlers/KanbanDependabotCardHandler.php::restampNames#1' => [
            KanbanDependabotCardHandlerTest::class.'::test_a_pinned_card_is_not_restamped_and_the_refusal_is_loud',
            KanbanDependabotCardHandlerTest::class.'::test_a_card_tagged_no_automove_is_not_restamped_either',
        ],
        // GOVERNED, and the only site that carries BOTH halves of the ruling on one row: the
        // `name` correction is refused, and the `description` correction on the SAME pinned
        // card still lands — which is what says the pin was NARROWED rather than turned into
        // a blanket field freeze.
        'Bridge/Tools/BoardCorrectCardTool.php::call#1' => [
            AgentToolsCallTest::class.'::test_a_name_correction_on_a_pinned_card_is_refused_by_name',
            AgentToolsCallTest::class.'::test_a_name_correction_is_refused_on_a_no_automove_tag_too',
            AgentToolsCallTest::class.'::test_a_pinned_card_still_takes_a_description_correction',
            AgentToolsCallTest::class.'::test_a_correction_carrying_a_name_beside_a_description_writes_neither',
        ],
        // UNGOVERNED — the card CLAIM. The hold exists so a card stops changing UNDER the operator
        // through automation with no human in the loop, and a take is a deliberate act by the
        // caller; DL-372 Decision 6 owns that ruling. The witnesses are the pair: the claim LANDS
        // on a pinned card, and the pin still refuses a `name` correction on the same row — so a
        // future widening of the pin cannot make this entry quietly false in either direction.
        'Bridge/Tools/BoardTakeCardTool.php::call#1' => [
            AgentToolsCallTest::class.'::test_a_take_lands_on_a_pinned_card_because_the_pin_governs_the_name_and_not_the_claim',
            AgentToolsCallTest::class.'::test_a_name_correction_on_a_pinned_card_is_refused_by_name',
        ],
        // UNGOVERNED — the assign-at-birth writes the same single field as the
        // take above (`assigned_user_id`) on the card the call just created, so the same ruling
        // holds: a card created already carrying `no-automove` is still assigned, and the pin is
        // still seen to refuse a `name` correction.
        'Bridge/Tools/BoardCreateCardTool.php::assignAtBirth#1' => [
            BoardSeatCardsTest::class.'::test_create_assigns_a_card_born_pinned_because_the_pin_governs_the_name_and_not_the_claim',
            AgentToolsCallTest::class.'::test_a_name_correction_on_a_pinned_card_is_refused_by_name',
        ],
        // UNGOVERNED — the TAKEOVER writes the same single field as the take above
        // (`assigned_user_id`), so the same ruling holds: the claim lands on a pinned card.
        'Bridge/Tools/BoardTakeCardTool.php::takeOver#1' => [
            AgentToolsCallTest::class.'::test_a_takeover_lands_on_a_pinned_card_because_the_pin_governs_the_name_and_not_the_claim',
        ],
        // UNGOVERNED — the start form's assignee write on a card ALREADY In Progress
        // (no move, so the column is not touched): the same single field as the take above, so
        // it lands on a pinned card. Its MOVE is a `moveCard(` site and the pin holds it there —
        // the second witness is that refusal, so a start is seen to honour the pin on the column
        // and not on the claim.
        'Bridge/Tools/BoardTakeCardTool.php::start#1' => [
            BoardTakeCardStartTest::class.'::test_a_start_on_a_pinned_card_already_in_progress_still_assigns_it',
            BoardTakeCardStartTest::class.'::test_start_refuses_to_move_a_pinned_card_and_writes_nothing',
        ],
        // UNGOVERNED BY THE FIELD RULE, and refused anyway — by the STAGE rule, at this
        // primitive's CALL SITES rather than here (`PinGuard`'s docblock owns that census).
        // The witness pins both facts in one delivery: no stage PATCH, and the payload PATCH
        // beside it lands.
        'Bridge/Writeback/KanbanClient.php::moveCard#1' => [
            KanbanMoveCardHandlerTest::class.'::test_pinned_merge_still_stamps_the_correlation_refs_it_refuses_to_move_on',
        ],
        // UNGOVERNED — the correlation stamp, and the reason a blanket freeze was rejected:
        // dropping it would strand a held card OUTSIDE `bridge:reconcile`'s population, so
        // the backstop could never complete the move once the pin was lifted.
        'Bridge/Writeback/KanbanClient.php::stampCorrelationRefs#1' => [
            KanbanMoveCardHandlerTest::class.'::test_pinned_merge_still_stamps_the_correlation_refs_it_refuses_to_move_on',
        ],
        // UNGOVERNED — the draft overlay, by ruling (DL-342): its add-if-missing guard reads
        // `block_reason` only, so a TAG-only pin still takes the write. The witness carries the
        // three reasons that is the designed outcome, and reds if any of them stops holding.
        'Bridge/Writeback/KanbanClient.php::setBlockReason#1' => [
            KanbanBlockReasonHandlerTest::class.'::test_a_tag_pinned_card_still_takes_the_draft_marker_and_that_is_the_ruling',
        ],
    ];

    /**
     * The RULE, over the whole derived population: a `patchCard` site whose field set is a
     * literal naming no governed field needs nothing; every other site must consult the pin
     * first.
     */
    public function test_no_patch_card_site_writes_a_governed_field_without_consulting_the_pin(): void
    {
        $unguarded = [];
        foreach (self::sites() as $key => $site) {
            if ($site['consult'] !== self::NO_CONSULT) {
                continue;
            }
            if ($site['fields'] !== self::UNREADABLE_FIELD_SET && ! self::governs($site['fields'])) {
                continue;
            }
            $unguarded[$key] = $site['fields'];
        }

        $this->assertSame(
            [],
            $unguarded,
            'these `->patchCard(` sites in app/ can write a field the DL-178 pin governs and never ask '
            .'PinGuard whether the card is held. Each value is the field set the scanner could read off '
            .'the call — `'.self::UNREADABLE_FIELD_SET.'` means it could not read one, which is treated as '
            .'possibly-governed on purpose. A site that genuinely writes only ungoverned fields fixes this '
            .'by spelling its field set as a literal AT the call; anything else asks '
            .'PinGuard::refusesFieldWrite() (which alerts, for a writeback arm with a repo and an outcome) or PinGuard::isPinnedAgainst() (for a caller that '
            .'reports its own refusal), and then adds a witness to PIN_WITNESSES. ⛔ Do NOT answer this '
            .'red by adding the site to a list: there is no exemption list here, because the population is '
            .'derived from the source on every run.',
        );
    }

    /**
     * The other leg: EVERY derived producer has behavioural evidence about what it does to a
     * PINNED card, and every citation still names a test that exists. Without it the leg
     * above would be satisfied by a consult whose result is dropped on the floor — a call is
     * not a guard.
     */
    public function test_every_derived_producer_has_behavioural_evidence_on_a_pinned_card(): void
    {
        $derived = array_keys(self::sites());
        sort($derived);
        $declared = array_keys(self::PIN_WITNESSES);
        sort($declared);

        $this->assertSame(
            $declared,
            $derived,
            'the set of `->patchCard(` producers in app/ is not the set this class has evidence for. A NEW '
            .'producer needs a test that drives it against a PINNED card and asserts what happens — the '
            .'refusal fired LOUDLY if it writes a field the pin governs, or the write still landing if it '
            .'does not. Both are owed over EVERY producer this derivation returns. A MISSING producer is a '
            .'stale citation — delete the entry.',
        );

        foreach (self::PIN_WITNESSES as $site => $witnesses) {
            $this->assertNotSame([], $witnesses, "no behavioural evidence is cited for {$site}.");
            foreach ($witnesses as $witness) {
                [$class, $method] = explode('::', $witness, 2);
                $this->assertTrue(
                    method_exists($class, $method),
                    "the witness cited for {$site} does not exist: {$witness}. A citation that names no test "
                    .'method proves nothing about the producer it is cited for.',
                );
            }
        }
    }

    /**
     * The RULING itself, pinned verbatim — because this class enforces a rule whose CONTENT
     * lives in one const, and a silent edit to that const would quietly un-govern every
     * producer above while every assertion here stayed green.
     */
    public function test_the_governed_field_set_is_the_one_the_ruling_names(): void
    {
        $this->assertSame(
            ['name'],
            PinGuard::PINNED_FIELDS,
            'PinGuard::PINNED_FIELDS has moved. That is the DL-342 ruling itself — a pinned card is '
            .'immune to a STAGE move and to a NAME write, and other field writes stay in policy — so '
            .'changing it changes what the system REFUSES and is an operator decision, not a refactor. '
            .'Widening it silently would also strand every producer of the new field on the unguarded side '
            .'of the leg above until someone re-ran it. Move the decision log entry and docs/writeback.md '
            .'in the same commit, then this assertion.',
        );
    }

    /**
     * The instrument's own control, both directions on one fixture whose answer is known.
     * Without it a scanner that matched nothing would report a clean repo, and one that matched
     * comment prose would report noise as defects.
     */
    public function test_the_scanner_discriminates_a_real_write_from_a_comment(): void
    {
        $source = <<<'PHP'
        <?php
        class Fixture
        {
            /** A docblock naming ->patchCard( and PinGuard::refusesFieldWrite(. */
            public function ungovernedLiteral(): void
            {
                // A comment mentioning $client->patchCard($id, ['name' => $x]).
                $client->patchCard($id, ['workflow_stage_id' => $stage]);
            }

            public function governedLiteralUnguarded(): void
            {
                $client->patchCard($id, ['name' => $title, 'description' => $body]);
            }

            public function governedLiteralGuarded(): void
            {
                if (PinGuard::refusesFieldWrite($alerts, $card, $fields, 'arm', 'w', $id, $r, $o)) {
                    return;
                }
                $client->patchCard($id, ['name' => $title]);
            }

            public function dynamicUnguarded(): void
            {
                $client->patchCard($id, $fields);
            }

            public function dynamicGuardedByPredicate(): void
            {
                if (PinGuard::isPinnedAgainst($row, $fields)) {
                    throw new ToolRefusalException(PinGuard::REASON);
                }
                $client->patchCard($id, $fields);
            }

            public function patchCard(int $id, array $fields): void
            {
                $this->http()->patch("/tasks/{$id}.json", $fields);
            }

            public function constantReadIsNotAConsult(): void
            {
                $reason = PinGuard::REASON;
                $client->patchCard($id, ['name' => $title]);
            }
        }
        PHP;

        $this->assertSame(
            [
                'Fixture.php::ungovernedLiteral#1' => ['fields' => 'workflow_stage_id', 'consult' => self::NO_CONSULT],
                'Fixture.php::governedLiteralUnguarded#1' => ['fields' => 'description, name', 'consult' => self::NO_CONSULT],
                'Fixture.php::governedLiteralGuarded#1' => ['fields' => 'name', 'consult' => 'PinGuard::refusesFieldWrite'],
                'Fixture.php::dynamicUnguarded#1' => ['fields' => self::UNREADABLE_FIELD_SET, 'consult' => self::NO_CONSULT],
                'Fixture.php::dynamicGuardedByPredicate#1' => ['fields' => self::UNREADABLE_FIELD_SET, 'consult' => 'PinGuard::isPinnedAgainst'],
                'Fixture.php::constantReadIsNotAConsult#1' => ['fields' => 'name', 'consult' => self::NO_CONSULT],
            ],
            SourceScan::sites($source, 'Fixture.php', self::writeSiteAt(...)),
            'the scanner no longer reads a call the way this fixture states. Every arm here is a way the '
            .'population would otherwise fill with noise or lose a real producer: the primitive\'s own '
            .'DECLARATION names `patchCard` and is not reached through `->`, so it contributes no site (the '
            .'absence of a `patchCard#…` key is that assertion); a docblock and a line comment name both the '
            .'write and the guard and are neither; a `PinGuard::REASON` read is not a consult; and a field '
            .'set that is not a literal is UNREADABLE rather than empty.',
        );
    }

    /**
     * The control for {@see fieldSetAt}: a field set is read only when EVERY part of it is an array
     * literal with quoted keys. A part the scanner skipped would leave the set looking complete,
     * and an unguarded write of a governed field would pass the rule.
     */
    public function test_a_field_set_with_an_unreadable_part_is_unreadable(): void
    {
        $source = <<<'PHP'
        <?php
        class Fixture
        {
            public function spread(): void
            {
                $client->patchCard($id, ['description' => $d, ...$fields]);
            }

            public function unionWithAVariable(): void
            {
                $client->patchCard($id, ['description' => $d] + $extra);
            }

            public function unionWithALiteral(): void
            {
                $client->patchCard($id, ['description' => $d] + ['name' => $n]);
            }

            public function unionWithATernaryOfLiterals(): void
            {
                $client->patchCard($id, ['description' => $d] + ($n === null ? [] : ['name' => $n]));
            }

            public function unionWithATernaryHoldingAVariable(): void
            {
                $client->patchCard($id, ['description' => $d] + ($n === null ? [] : $extra));
            }

            public function unionWithASpreadInABranch(): void
            {
                $client->patchCard($id, ['description' => $d] + ($n === null ? [...$extra] : []));
            }

            public function literalAsACondition(): void
            {
                $client->patchCard($id, ['description' => $d] ? $fields : []);
            }

            public function onlyTheTopLevelIsTheFieldSet(): void
            {
                $client->patchCard($this->id($a, $b), [
                    'payload' => ['name' => $n, ...$refs],
                    'description' => "{$a},{$b}]",
                ]);
            }
        }
        PHP;

        $this->assertSame(
            [
                'Fixture.php::spread#1' => self::UNREADABLE_FIELD_SET,
                'Fixture.php::unionWithAVariable#1' => self::UNREADABLE_FIELD_SET,
                'Fixture.php::unionWithALiteral#1' => 'description, name',
                'Fixture.php::unionWithATernaryOfLiterals#1' => 'description, name',
                'Fixture.php::unionWithATernaryHoldingAVariable#1' => self::UNREADABLE_FIELD_SET,
                'Fixture.php::unionWithASpreadInABranch#1' => self::UNREADABLE_FIELD_SET,
                'Fixture.php::literalAsACondition#1' => self::UNREADABLE_FIELD_SET,
                'Fixture.php::onlyTheTopLevelIsTheFieldSet#1' => 'description, payload',
            ],
            array_map(
                static fn (array $site): string => $site['fields'],
                SourceScan::sites($source, 'Fixture.php', self::writeSiteAt(...)),
            ),
            'the scanner reads a field set as complete although a part of it is unreadable, or no longer '
            .'reads one that is made of array literals only.',
        );
    }

    /** The same control for the KEY: one the scanner would have to evaluate makes the set unreadable. */
    public function test_a_field_set_with_a_key_that_must_be_evaluated_is_unreadable(): void
    {
        $source = <<<'PHP'
        <?php
        class Fixture
        {
            public function assembledKey(): void
            {
                $client->patchCard($id, ['description' => $d, 'na'.'me' => $n]);
            }

            public function escapedKey(): void
            {
                $client->patchCard($id, ['description' => $d, "\x6eame" => $n]);
            }
        }
        PHP;

        $this->assertSame(
            [
                'Fixture.php::assembledKey#1' => self::UNREADABLE_FIELD_SET,
                'Fixture.php::escapedKey#1' => self::UNREADABLE_FIELD_SET,
            ],
            array_map(
                static fn (array $site): string => $site['fields'],
                SourceScan::sites($source, 'Fixture.php', self::writeSiteAt(...)),
            ),
            'the scanner reads a key it cannot resolve as a field name, so a write of a governed field '
            .'under that key would pass the rule.',
        );
    }

    /**
     * THE POPULATION'S OWN PREMISE, DERIVED RATHER THAN ASSERTED. Everything above polices
     * `->patchCard(` sites, on the claim that `patchCard` is the single primitive a card field
     * write is expressed in. A `renameCard()` spelled
     * `$this->http()->patch("/tasks/{$id}.json", ['name' => $n])` would break it — a governed
     * field write the census cannot see — and {@see \App\Bridge\Writeback\KanbanClient::archiveCard}
     * shows that a second raw `->patch(` in that class is an ordinary thing to write.
     *
     * So the raw verb is derived too and pinned to the bodies that may reach it. That does not
     * forbid a new primitive; it forbids one arriving without anyone deciding whether the pin
     * reaches it.
     */
    public function test_the_only_raw_patch_calls_in_app_are_the_listed_client_primitives(): void
    {
        $control = <<<'PHP'
        <?php
        class Fixture
        {
            /** A docblock naming ->patch( and $this->http()->patch(. */
            public function rawPatch(): void
            {
                // A comment mentioning $this->http()->patch("/tasks/1.json", []).
                $this->http()->patch("/tasks/{$id}.json", $fields);
            }

            public function namedPrimitiveIsNotTheRawVerb(): void
            {
                $client->patchCard($id, ['name' => $t]);
                $client->patchCardIfHeld($id, $fields);
            }

            public function otherVerbsAreNotTheSubject(): void
            {
                $this->http()->post('/tasks.json', $task);
                $this->http()->delete('/webhooks/1.json');
            }

            public function twoInOneBody(): void
            {
                $this->http()->patch('/a', $x);
                $client?->patch('/b', $y);
            }
        }
        PHP;

        $this->assertSame(
            [
                'Fixture.php::rawPatch#1' => true,
                'Fixture.php::twoInOneBody#1' => true,
                'Fixture.php::twoInOneBody#2' => true,
            ],
            SourceScan::sites($control, 'Fixture.php', self::rawPatchSiteAt(...)),
            'the raw-verb predicate no longer reads a call the way this fixture states, and the '
            .'population below is only as good as it. Every arm is a way it would otherwise mislead: '
            .'a docblock and a line comment name the verb and are not sites; `patchCard`/'
            .'`patchCardIfHeld` are DIFFERENT tokens and must not match a prefix; `post`/`delete` are '
            .'not the subject; and a second site in one body gets its own ordinal rather than '
            .'inheriting the first one\'s.',
        );

        $derived = array_keys(SourceScan::sitesInApp(self::rawPatchSiteAt(...)));
        sort($derived);

        $this->assertSame(
            self::RAW_PATCH_SITES,
            $derived,
            'a `->patch(` call in app/ has appeared outside the listed client primitives that own the '
            .'verb. That matters because the pin census above polices `->patchCard(` sites ONLY, on '
            .'the premise that a card field write can be expressed no other way — so a field write '
            .'spelled straight onto the raw verb is invisible to it and reaches a pinned card '
            .'unasked. Express the write through KanbanClient::patchCard (which the census reads), '
            .'or, if a genuinely new primitive is right, decide in that change whether the pin '
            .'governs it and move this list with the decision — never to make a red go away.',
        );
    }

    /**
     * Every `->patchCard(` site under `app/`, keyed as the class docblock states, each carrying
     * the field set the scanner could read off the call and the `PinGuard::` consult that
     * precedes it in the same body.
     *
     * @return array<string, array{fields: string, consult: string}>
     */
    private static function sites(): array
    {
        /** @var array<string, array{fields: string, consult: string}> $sites */
        $sites = SourceScan::sitesInApp(self::writeSiteAt(...));

        return $sites;
    }

    /**
     * The PREDICATE this class owns: is the token at $index a call to the field-write
     * primitive, and if so what does it write and what did it ask first?
     *
     * ⛔ `null` is the ONLY absence ({@see SourceScan::sites}); a site that writes nothing
     * governed and asks nothing still lands in the population, keyed with both answers, because
     * a census that dropped the clean sites could not tell "no producers" from "no scanner".
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     * @param  int  $scopeStart  the index at which the enclosing body began
     * @return array{fields: string, consult: string}|null
     */
    private static function writeSiteAt(array $tokens, int $index, int $scopeStart): ?array
    {
        if ($tokens[$index][0] !== T_STRING || $tokens[$index][1] !== self::WRITE_METHOD) {
            return null;
        }

        $arrow = $tokens[$index - 1][0] ?? null;
        $isCall = ($arrow === T_OBJECT_OPERATOR || $arrow === T_NULLSAFE_OBJECT_OPERATOR)
            && ($tokens[$index + 1][1] ?? null) === '(';

        if (! $isCall) {
            return null;
        }

        return [
            'fields' => self::fieldSetAt($tokens, $index + 1),
            'consult' => self::consultBefore($tokens, $scopeStart, $index),
        ];
    }

    /**
     * The field set the call at $open writes, as a sorted comma-joined key list — or
     * {@see UNREADABLE_FIELD_SET} when any part of the second argument could hold a key the
     * scanner cannot read.
     *
     * ⚠ UNREADABLE IS NOT EMPTY, and conflating them is how this leg would fail OPEN: an
     * unreadable field set may contain any field, so it is treated as possibly-governed.
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     * @param  int  $open  the index of the call's opening paren
     */
    private static function fieldSetAt(array $tokens, int $open): string
    {
        $comma = self::endOfExpression($tokens, $open + 1, ',');
        $set = self::unionAt($tokens, $comma + 1);

        // Anything but the end of the argument (a `?`, a `??`, an index) makes the arrays read so
        // far only a part of the expression.
        if ($set === null || $set['keys'] === [] || ! in_array($tokens[$set['end']][0] ?? null, [',', ')'], true)) {
            return self::UNREADABLE_FIELD_SET;
        }
        $keys = array_unique($set['keys']);
        sort($keys);

        return implode(', ', $keys);
    }

    /**
     * The keys of the array expression at $at, and the index after it: array literals joined by
     * `+`, where an operand after the first may be `(<condition> ? <union> : <union>)` and then
     * contributes the keys of both branches. Null when any operand is something else.
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     * @return array{keys: list<string>, end: int}|null
     */
    private static function unionAt(array $tokens, int $at): ?array
    {
        $set = self::literalAt($tokens, $at);
        while ($set !== null && ($tokens[$set['end']][0] ?? null) === '+') {
            $next = $set['end'] + 1;
            $operand = ($tokens[$next][0] ?? null) === '('
                ? self::ternaryAt($tokens, $next)
                : self::literalAt($tokens, $next);
            $set = $operand === null ? null : ['keys' => [...$set['keys'], ...$operand['keys']], 'end' => $operand['end']];
        }

        return $set;
    }

    /**
     * {@see unionAt}'s answer for the parenthesised ternary opening at $open.
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     * @return array{keys: list<string>, end: int}|null
     */
    private static function ternaryAt(array $tokens, int $open): ?array
    {
        $then = self::unionAt($tokens, self::endOfExpression($tokens, $open + 1, '?') + 1);
        if ($then === null || ($tokens[$then['end']][0] ?? null) !== ':') {
            return null;
        }
        $else = self::unionAt($tokens, $then['end'] + 1);
        if ($else === null || ($tokens[$else['end']][0] ?? null) !== ')') {
            return null;
        }

        return ['keys' => [...$then['keys'], ...$else['keys']], 'end' => $else['end'] + 1];
    }

    /**
     * {@see unionAt}'s answer for one array literal at $open. Every element must be a plain quoted
     * string, then `=>`: a spread, a constant, an interpolated, an escaped or an assembled key is a
     * field name this scanner cannot resolve, and the set must not come back short by it.
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     * @return array{keys: list<string>, end: int}|null
     */
    private static function literalAt(array $tokens, int $open): ?array
    {
        if (($tokens[$open][0] ?? null) !== '[') {
            return null;
        }

        $keys = [];
        $at = $open + 1;
        while (($tokens[$at][0] ?? null) !== ']') {
            if (($tokens[$at][0] ?? null) !== T_CONSTANT_ENCAPSED_STRING
                || str_contains($tokens[$at][1], '\\')
                || ($tokens[$at + 1][0] ?? null) !== T_DOUBLE_ARROW) {
                return null;
            }
            $keys[] = trim($tokens[$at][1], '\'"');
            $at = self::endOfExpression($tokens, $at + 2, ',');
            if (($tokens[$at][0] ?? null) === ',') {
                $at++;
            }
        }

        return ['keys' => $keys, 'end' => $at + 1];
    }

    /**
     * The index of the first $stop at or after $from that is not inside a nested bracket, or of the
     * closing bracket that ends the enclosing one when no $stop comes before it.
     *
     * Token TYPES are compared, not texts: the text of a piece of an interpolated string can be a
     * bare `,` or `]`.
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     */
    private static function endOfExpression(array $tokens, int $from, string $stop): int
    {
        for ($i = $from, $depth = 0; $i < count($tokens); $i++) {
            $type = $tokens[$i][0];
            $closes = in_array($type, [')', ']', '}'], true);
            if ($depth === 0 && ($closes || $type === $stop)) {
                return $i;
            }
            $depth += match (true) {
                $closes => -1,
                in_array($type, ['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true) => 1,
                default => 0,
            };
        }

        return count($tokens);
    }

    /**
     * The first `PinGuard::<method>(` CALL between $from (where the enclosing body began) and
     * $before (the write), as `PinGuard::<method>` — or {@see NO_CONSULT}.
     *
     * ⚠ A CALL, not a `::` read: `PinGuard::REASON` is the reason code a caller stamps into its
     * own log line, and a site that only names the constant has asked the guard nothing.
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     */
    private static function consultBefore(array $tokens, int $from, int $before): string
    {
        for ($i = $from; $i < $before; $i++) {
            if (($tokens[$i][1] ?? null) !== self::GUARD_CLASS
                || ($tokens[$i + 1][0] ?? null) !== T_DOUBLE_COLON
                || ($tokens[$i + 2][0] ?? null) !== T_STRING
                || ($tokens[$i + 3][1] ?? null) !== '(') {
                continue;
            }

            return self::GUARD_CLASS.'::'.$tokens[$i + 2][1];
        }

        return self::NO_CONSULT;
    }

    /**
     * The premise check's predicate: is the token at $index a call to the RAW HTTP verb the
     * field-write primitive is expressed in? `true` for a site, `null` for anything else —
     * {@see SourceScan::sites} treats `null` as the only absence, so a site carries a value
     * rather than a shape.
     *
     * ⚠ It matches the TOKEN, not a prefix: `patchCard` and `patchCardIfHeld` are different
     * T_STRINGs, so the named primitive's own callers are not raw-verb sites.
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     * @param  int  $scopeStart  the index at which the enclosing body began; unused — this
     *                           predicate's subject is the call alone, not what precedes it
     */
    private static function rawPatchSiteAt(array $tokens, int $index, int $scopeStart): ?bool
    {
        if ($tokens[$index][0] !== T_STRING || $tokens[$index][1] !== self::RAW_WRITE_VERB) {
            return null;
        }

        $arrow = $tokens[$index - 1][0] ?? null;
        $isCall = ($arrow === T_OBJECT_OPERATOR || $arrow === T_NULLSAFE_OBJECT_OPERATOR)
            && ($tokens[$index + 1][1] ?? null) === '(';

        return $isCall ? true : null;
    }

    /** Whether a readable field-set string names a field {@see PinGuard::PINNED_FIELDS} governs. */
    private static function governs(string $fields): bool
    {
        return array_intersect(explode(', ', $fields), PinGuard::PINNED_FIELDS) !== [];
    }
}
