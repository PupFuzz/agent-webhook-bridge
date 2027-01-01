<?php

namespace Tests\Feature\AgentTools;

use App\Bridge\Exceptions\ToolRefusalException;
use App\Bridge\Tools\BoardToolDispatcher;
use App\Bridge\Tools\SeatKanbanUser;
use App\Bridge\Tools\Tool;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Assert;
use Tests\Support\CallingSeatSeal;
use Tests\Support\CoordRosterFixture;
use Tests\Support\SourceScan;
use Tests\Support\TempPath;
use Tests\TestCase;

/**
 * The structural guard around one property: a seat may set the assignee to ITS OWN kanban user
 * and no other.
 *
 * ⛔ THIS CLASS IS NOT THE BOUNDARY. {@see SeatKanbanUser::forCallingSeat} takes `$tool` and
 * nothing else; the seat comes from {@see CallingSeat}, a WRITE-ONCE process-local state the
 * front door seals at {@see BoardToolDispatcher::dispatch}'s first statement. A second write is a
 * THROW, so both orderings fail closed: a rogue that arrives second loses, and one that arrives
 * first makes the DOOR's own establish throw, which fails the request and writes nothing. DL-372
 * Decision 7b owns why the seat is a state and not an argument: no census can prove that an
 * argument still holds the door's value.
 *
 * So no leg below is load-bearing for the self-only property. Each is kept for a second reason:
 *  1. **The `CallingSeat` census** ({@see CALLING_SEAT_SITES}) — set equality, both directions,
 *     over every `CallingSeat::<method>(` call site. A process that establishes twice dies with a
 *     500 on a live door, so a new `establish` site is worth seeing before it ships. A new
 *     `name()` reader resolves the SAME seat, but a second consumer of an identity is a design
 *     question.
 *  2. **The `SeatKanbanUser` census** ({@see DISPOSITIONED}) — set equality, because a new
 *     CONSUMER of a seat's kanban id deserves to be read by somebody.
 *  3. **No aliased import** of the resolver — the one spelling legs 1 and 2 cannot see by
 *     DESIGN, refused rather than resolved.
 *  4. **Which files may name the resolver at all** ({@see NAMING_FILES}) — the only leg that sees
 *     an INDIRECT invocation (a `::class` callable array, a class name spelled as a string).
 *
 * ⛔ ONE POPULATION FOR EVERY LEG, AND IT IS NOT `app/`: an `Artisan::command` in `routes/` is an
 * ordinary place to resolve a seat id. {@see populationFiles} is every `*.php` file this
 * repository TRACKS, except `tests/` and `vendor/`, read from `git ls-files` on every run, so a new
 * PHP root is in it the day it is added. The legs MUST share it: a file dispositioned for leg 4
 * alone would be exempt from legs 1–3.
 *
 * The predicate for legs 1 and 2 is ONE primitive ({@see staticCallSiteAt}) applied to two
 * class names: every `<class>::<method>(` call, on PHP's own tokenizer ({@see SourceScan::sites}),
 * where the final `\`-segment of `<class>` EQUALS the subject class in any spelling PHP tokenises
 * ({@see namesClass}). Prose is excluded by construction. Sites are keyed
 * `<repo-relative path>::<enclosing function>#<ordinal>` and carry the METHOD called.
 *
 * ⛔ STATED BOUNDS — what a green run says, and it is narrower than the class name.
 *  - **It says nothing about whether the DISPATCHER derives the name from a door.**
 *    `AgentToolsCallTest` and `ToolsCallCommandTest` drive the two real doors. Neither they nor
 *    this class prove that {@see BoardToolDispatcher::dispatch} has no other caller; a second
 *    caller inside one process cannot establish a second seat — it throws.
 *  - **Reflection can still write {@see CallingSeat}'s private static.** That class's docblock
 *    discloses it; the suite itself does so, through `Tests\Support\CallingSeatSeal`.
 *  - **Some spellings stay invisible to these legs.** What an invisible call can ACHIEVE is
 *    bounded by the state: an unseen `establish` cannot install a name the door did not derive,
 *    and an unseen `forCallingSeat` can only ask about the sealed seat. The gap is therefore one
 *    of REVIEW, not of the boundary. Known shapes — not a complete list:
 *     1. a name NO SINGLE STRING TOKEN SPELLS CONTIGUOUSLY: `'App\Bridge\Tools\Seat'
 *        .'KanbanUser'`, a name built from variables or read from `config()`, an escape such as
 *        `"App\Bridge\Tools\SeatKanban\x55ser"`;
 *     2. a runtime alias (`class_alias()`) registered by a file that may already name the class;
 *        from any other file the argument is a string and leg 4 reds;
 *     3. a file this repository does not track. A filesystem walk would see it, and would need a
 *        hand-maintained exclusion list instead.
 *  - **`tests/` and `vendor/` are not in the population.** A test double is not a door, and
 *    this very file's fixtures spell the class in strings.
 *  - **A site the walk cannot attribute to a method lands as `(file scope)`** rather than
 *    being skipped — loud, in the safe direction.
 */
class SeatIdentityCallSiteGuardTest extends TestCase
{
    /** The resolver whose call sites legs 2–4 are about. */
    private const IDENTITY_CLASS = 'SeatKanbanUser';

    /** The write-once seat the front door seals — leg 1's subject. */
    private const CALLING_SEAT_CLASS = 'CallingSeat';

    /**
     * A FLOOR on {@see populationFiles}, never a count — so a `git ls-files` that answered
     * about the wrong tree reports the derivation broken rather than the repository clean.
     */
    private const MIN_POPULATION_FILES = 100;

    /**
     * ⭐ LEG 1 — EVERY `CallingSeat::` CALL SITE IN THE POPULATION, with the method it calls
     * and the reason that site exists.
     *
     * ⛔ THIS IS NOT AN EXEMPTION LIST AND IT IS NOT THE BOUNDARY. The boundary is the
     * write-once state itself: whichever `establish` runs second THROWS, so a call site this
     * census never saw still cannot install a name the door did not derive. What the census
     * buys is that a second `establish` is READ BY SOMEBODY before it ships — because the way
     * it fails is a 500 on a live door, which is loud but late.
     *
     * @var array<string, array{method: string, why: string}>
     */
    private const CALLING_SEAT_SITES = [
        'app/Bridge/Tools/BoardToolDispatcher.php::dispatch#1' => [
            'method' => 'establish',
            'why' => 'THE SEAL, at the first statement of the one body BOTH front doors funnel into. `$agentName` here is the name the door derived — the bearer\'s on http, the pinned forced command\'s on ssh — and this is the last point at which it is still an argument.',
        ],
        'app/Bridge/Tools/SeatKanbanUser.php::lookup#1' => [
            'method' => 'name',
            'why' => 'THE ONLY READER: the resolver\'s one shared roster lookup (behind both `forCallingSeat` and `declaredForCallingSeat`, DL-376) asks which seat this process is serving instead of taking a name from its caller. That question has exactly one answer per process and no parameter.',
        ],
    ];

    /**
     * Every `SeatKanbanUser::` call site in {@see populationFiles}, each with the reason it is
     * legitimate.
     *
     * ⛔ THIS IS NOT AN EXEMPTION LIST. The list exists so that a site APPEARING or GOING is a
     * red in its own right (set equality, both directions). A new site is a DESIGN question rather
     * than a security one: the resolver answers only about the sealed seat.
     *
     * ⛔ PHP does not reject an extra argument: `SeatKanbanUser::forCallingSeat($args['agent'],
     * 'zz')` raises no `ArgumentCountError`. The payload binds to `$tool` — a refusal-message
     * prefix — and the identity is untouched. What rejects such a call site is phpstan at level 7
     * (`arguments.count`) and this census; nothing at runtime does.
     *
     * @var array<string, string>
     */
    private const DISPOSITIONED = [
        'app/Bridge/Tools/BoardCorrectCardTool.php::callerKanbanUserId#1' => 'THE SECOND CONSUMER (card#9202, DL-376), and it READS rather than writes: the id — `declaredForCallingSeat`, null when the seat declares none — is COMPARED with the row\'s own `assigned_user_id` to decide whether the assignee arm authorizes a correction. It passes only the tool name, the tool accepts no user-naming argument, and it is the one site in that tool — every assignee check and the no-such-card non-disclosure resolve go through it.',
        'app/Bridge/Tools/BoardTakeCardTool.php::call#1' => 'THE call site the feature rests on. It passes only the TOOL NAME (for the refusal message); the identity comes from `CallingSeat` inside the resolver. The id it returns is the ONLY value the tool writes to `assigned_user_id`.',
        'app/Bridge/Tools/SeatCardScope.php::forCallingSeat#1' => 'THE THIRD CONSUMER (card#11267, DL-459): `declaredVerdictForCallingSeat` — `declaredForCallingSeat`\'s id plus the roster\'s reason when it is null (seat absent, or no id for this host). Its id SELECTS the seat\'s own cards in `board_my_cards` (assigned to it, or unassigned in its lane) and is the one value `board_create_card` assigns a new card to — the creating seat, never a value from the arguments. It passes only the tool name; a refusal the resolver raises is caught and reported as the arm being unavailable, never as an id.',
        'app/Bridge/Tools/BoardTakeCardTool.php::otherSeatsOwnerTags#1' => 'card#10869: reads the calling seat\'s roster SEAT NAME (`seatNameForCallingSeat`), never an id, to tell a legacy `owner:<project>/<seat>` tag naming ANOTHER seat from one that may be this seat\'s own. It passes only the tool name, and nothing it returns is written — it decides whether a take is a takeover.',
    ];

    /**
     * LEG 4'S DISPOSITION: the files in the population that may NAME the resolver in CODE at
     * all (prose is dropped by the tokenizer, so a `{@see SeatKanbanUser}` in another file's
     * docblock is not a member — `BoardMyCardsTool` carries one and is deliberately absent).
     *
     * ⛔ IT IS NOT A STYLE RULE. A file that names the class can INVOKE it in a way the
     * call-site predicate cannot read — a `::class` callable array, an alias, a string — so
     * the answer to "which files may name it" is the answer to "where could a second caller
     * hide".
     *
     * @var array<string, string>
     */
    private const NAMING_FILES = [
        'app/Bridge/Tools/BoardCorrectCardTool.php' => 'the assignee arm — its call sites are dispositioned above.',
        'app/Bridge/Tools/BoardTakeCardTool.php' => 'the take tool, which WRITES the resolved id — its call sites are dispositioned above.',
        'app/Bridge/Tools/SeatCardScope.php' => 'the seat\'s card scope — its call sites are dispositioned above.',
        'app/Bridge/Tools/SeatKanbanUser.php' => 'the class\'s own declaration.',
    ];

    private ?string $seatDir = null;

    protected function tearDown(): void
    {
        if ($this->seatDir !== null) {
            File::deleteDirectory($this->seatDir);
        }
        parent::tearDown();
    }

    /**
     * ⭐ LEG 1 — SET EQUALITY, BOTH DIRECTIONS, OVER EVERY `CallingSeat::` CALL SITE, AND THE
     * METHOD EACH ONE CALLS.
     *
     * The method is part of the assertion and not decoration: a THIRD site that calls
     * `establish` is a different event from a third site that calls `name`, and comparing keys
     * alone would report them identically.
     */
    public function test_every_calling_seat_call_site_is_dispositioned(): void
    {
        /** @var array<string, string> $derived */
        $derived = self::sitesInPopulation(self::callingSeatSiteAt(...));
        ksort($derived);

        $declared = array_map(
            static fn (array $site): string => $site['method'],
            self::CALLING_SEAT_SITES,
        );
        ksort($declared);

        $this->assertSame(
            $declared,
            $derived,
            'the set of `'.self::CALLING_SEAT_CLASS.'::` call sites in this repository is not the set this '
            .'class dispositions. A NEW `establish` site is the one worth stopping for: the seat is WRITE-ONCE '
            .'per process, so a second establish does not quietly win — whichever runs second THROWS and the '
            .'call dies with nothing written — but that is a 500 on a live door, which is loud and LATE. '
            .'Establish why a second front door exists (there are two today, and both reach the one dispatcher) '
            .'and disposition it here, or route it through `BoardToolDispatcher::dispatch` like the others. '
            .'A new `name` site resolves the SAME seat and is safe, but it is a second consumer of a seat '
            .'IDENTITY, which is a design question somebody should answer out loud. A MISSING site is a stale '
            .'disposition: delete the entry.',
        );
    }

    /**
     * LEG 1'S OWN CONTROL — the seat-call predicate, both directions on a fixture whose answer
     * is known. Without it a scanner matching nothing reports a clean repo and one matching
     * prose reports noise as defects.
     */
    public function test_the_calling_seat_scanner_reads_a_real_call_and_ignores_prose_and_other_classes(): void
    {
        $source = <<<'PHP'
        <?php
        class Fixture
        {
            /** A docblock naming CallingSeat::establish( in prose. */
            public function theDoor(): void
            {
                // A comment naming CallingSeat::establish($rogue).
                CallingSeat::establish($agentName);
            }

            public function theReader(): void
            {
                $seat = CallingSeat::name();
            }

            public function fullyQualified(): void
            {
                \App\Bridge\Tools\CallingSeat::establish($args['agent']);
            }

            public function caseVariant(): void
            {
                \App\Bridge\Tools\callingseat::establish($args['agent']);
            }

            public function aLongerNameIsADifferentClass(): void
            {
                MyCallingSeat::establish($args['agent']);
            }

            public function aClassConstantFetchIsNotACall(): void
            {
                $x = CallingSeat::class;
            }
        }
        PHP;

        $this->assertSame(
            [
                // Prose naming the call is NOT a site; the call below it is.
                'Fixture.php::theDoor#1' => 'establish',
                // The reader is a site too, and its METHOD is what tells the two apart.
                'Fixture.php::theReader#1' => 'name',
                // A qualified spelling is ONE token in PHP 8 and is read; the case-folded
                // spelling matches PHP's own class resolution.
                'Fixture.php::fullyQualified#1' => 'establish',
                'Fixture.php::caseVariant#1' => 'establish',
                // ⛔ NO KEY for `MyCallingSeat` (final-segment EQUALITY, not str_ends_with) or
                // for a `::class` fetch, which is a reference and not a call.
            ],
            SourceScan::sites($source, 'Fixture.php', self::callingSeatSiteAt(...)),
            'the seat-call scanner no longer reads a `'.self::CALLING_SEAT_CLASS.'::` call the way this '
            .'fixture states, and leg 1 is only as good as it.',
        );
    }

    /**
     * LEG 2 — SET EQUALITY, both directions, over the resolver's own call sites.
     */
    public function test_every_seat_identity_call_site_is_dispositioned(): void
    {
        $derived = array_keys(self::sites());
        sort($derived);
        $declared = array_keys(self::DISPOSITIONED);
        sort($declared);

        $this->assertSame(
            $declared,
            $derived,
            'the set of `'.self::IDENTITY_CLASS.'::` call sites in this repository is not the set this class '
            .'dispositions. A NEW site cannot write one seat\'s claim under another\'s — the resolver has no '
            .'name parameter and answers only about the seat `CallingSeat` holds — so this is a DESIGN '
            .'review rather than a security one: a second consumer of a seat\'s kanban user id should be '
            .'read by somebody before it ships. Add it here WITH its reason. A MISSING site is a stale '
            .'disposition: delete the entry.',
        );
    }

    /**
     * LEG 2'S OWN CONTROL — both directions on one fixture whose answer is known. Without it
     * a scanner matching nothing reports a clean repo, and one matching prose reports noise as
     * defects.
     */
    public function test_the_scanner_discriminates_a_real_call_from_prose_and_reads_the_method_called(): void
    {
        $source = <<<'PHP'
        <?php
        class Fixture
        {
            /** A docblock naming SeatKanbanUser::forCallingSeat( and $agentName. */
            public function proseIsNotASite(): void
            {
                // A comment mentioning SeatKanbanUser::forCallingSeat('x').
                $id = SeatKanbanUser::forCallingSeat($this->name());
            }

            public function everyMethodOnTheClassIsASite(): void
            {
                SeatKanbanUser::forCallingSeat('a');
                SeatKanbanUser::somethingElse($nope, 'b');
            }

            public function anotherClassIsNotTheSubject(): void
            {
                $x = SomeOtherClass::forCallingSeat('tool');
            }

            public function fullyQualified(): void
            {
                $id = \App\Bridge\Tools\SeatKanbanUser::forCallingSeat('tool');
            }

            public function namespaceQualified(): void
            {
                $id = Tools\SeatKanbanUser::forCallingSeat('tool');
            }

            public function namespaceRelative(): void
            {
                $id = namespace\SeatKanbanUser::forCallingSeat('tool');
            }

            public function caseVariant(): void
            {
                $id = \App\Bridge\Tools\seatkanbanuser::forCallingSeat('tool');
            }

            public function aLongerNameIsADifferentClass(): void
            {
                $id = \App\Other\MySeatKanbanUser::forCallingSeat('tool');
            }

            public function caseFoldedLongerNameIsStillADifferentClass(): void
            {
                $id = \App\Other\myseatkanbanuser::forCallingSeat('tool');
                $other = \App\Bridge\Tools\seatkanbanuserfactory::forCallingSeat('tool');
            }

            public function anAliasIsNotVisibleToThisLeg(): void
            {
                $id = Roster::forCallingSeat('tool');
            }

            public function aClassConstantFetchIsNotACall(): void
            {
                $x = SeatKanbanUser::class;
            }
        }
        PHP;

        $this->assertSame(
            [
                // A docblock and a line comment name the call and are NOT sites.
                'Fixture.php::proseIsNotASite#1' => 'forCallingSeat',
                // A second site in one body gets its own ordinal rather than inheriting the
                // first's, and EVERY method on the class is a site — a future second resolver
                // must not be able to arrive outside the census. ⛔ `anotherClassIsNotTheSubject`
                // has no key at all: a DIFFERENT class with the same method name is not a site.
                'Fixture.php::everyMethodOnTheClassIsASite#1' => 'forCallingSeat',
                'Fixture.php::everyMethodOnTheClassIsASite#2' => 'somethingElse',
                // PHP 8 emits each of these spellings as ONE token that is not a `T_STRING`, so a
                // predicate reading `T_STRING` alone would see none of them.
                'Fixture.php::fullyQualified#1' => 'forCallingSeat',
                'Fixture.php::namespaceQualified#1' => 'forCallingSeat',
                'Fixture.php::namespaceRelative#1' => 'forCallingSeat',
                // CASE-INSENSITIVE, matching PHP's own class-name resolution ({@see namesClass}).
                'Fixture.php::caseVariant#1' => 'forCallingSeat',
                // ⛔ AND THE FOUR NON-MEMBERS THAT KEEP THE WIDENING HONEST, none with a key:
                // `MySeatKanbanUser` and its casefolded twin are DIFFERENT classes even under
                // `strcasecmp` (final-segment EQUALITY, not `str_ends_with` — casefolding
                // widens which BYTES match, never where the segment boundary falls); an
                // ALIASED call is invisible here BY DESIGN — leg 3 refuses the import outright
                // rather than resolving it, which is the only reason that arm is allowed to be
                // absent; and a `::class` fetch is a reference, not a call.
            ],
            SourceScan::sites($source, 'Fixture.php', self::identitySiteAt(...)),
            'the scanner no longer reads a `'.self::IDENTITY_CLASS.'::` call the way this fixture states, and '
            .'the population above is only as good as it. Every arm is a way it would otherwise mislead.',
        );
    }

    /**
     * ⭐ LEG 3 — THE ALIASED SPELLING, REFUSED RATHER THAN RESOLVED.
     *
     * A `use App\Bridge\Tools\SeatKanbanUser as Roster;` makes the class token at every call
     * site in that file `Roster`, and NO final-segment predicate can see it. Teaching the walk to
     * resolve import tables would need a per-file symbol table that is right about group imports,
     * trait aliases and `class_alias`; refusing the alias costs a spelling nothing in this tree uses.
     */
    public function test_no_file_in_the_population_imports_the_identity_class_under_an_alias(): void
    {
        /** @var array<string, string> $aliases */
        $aliases = self::sitesInPopulation(self::aliasImportAt(...));

        $this->assertSame(
            [],
            $aliases,
            'a file in this repository imports `'.self::IDENTITY_CLASS.'` UNDER AN ALIAS, and that makes every '
            .'call site in it invisible to this class\'s call-site census — the class token there is the '
            .'alias, so a second consumer of a seat\'s kanban user id would arrive without a review. It '
            .'could not ask about another seat: the resolver answers only about the seat `CallingSeat` '
            .'holds. Spell the class instead; if the alias is genuinely needed, the census has to learn '
            .'import tables first and that is a change to this guard, not a refactor of the file.',
        );
    }

    /**
     * LEG 3'S OWN CONTROL — the alias reader, both directions on a fixture whose answer is
     * known. A `foreach (… as …)` and a trait `… as …` are the two `T_AS` shapes that would
     * make this leg cry wolf; an import of a DIFFERENT class is the one that would make it
     * vacuous if the class check were dropped.
     */
    public function test_the_alias_scanner_reads_an_import_of_this_class_and_ignores_every_other_as(): void
    {
        $source = <<<'PHP'
        <?php

        namespace App\Bridge\Check;

        use App\Bridge\Tools\SeatKanbanUser as Roster;
        use App\Bridge\Tools\BoardScopedRow as Row;
        use App\Bridge\Tools\SeatKanbanUser;

        class Fixture
        {
            use SomeTrait, OtherTrait { OtherTrait::run as runOther; }

            public function f(): void
            {
                foreach ($rows as $row) {
                    $id = SeatKanbanUser::forCallingSeat('tool');
                }
            }
        }
        PHP;

        $this->assertSame(
            ['Fixture.php::'.SourceScan::FILE_SCOPE.'#1' => 'Roster'],
            SourceScan::sites($source, 'Fixture.php', self::aliasImportAt(...)),
            'the alias reader no longer reads an import of this class the way this fixture states — and '
            .'leg 3 is only as good as it: a reader that matched nothing would report every tree clean.',
        );
    }

    /**
     * ⭐ LEG 4 — WHICH FILES MAY NAME THE CLASS AT ALL, for the invocation shapes a call-site
     * predicate cannot express. `call_user_func([SeatKanbanUser::class, 'forCallingSeat'],
     * 'tool')` is a call leg 2 does not see, because the tokens are a `::class` fetch inside an
     * array literal and never a `<class>::<method>(`. Rather than grow the predicate a case per
     * invocation shape, the census asks the question one level up.
     *
     * ⛔ The question is "does this file SPELL the name", not "does it hold a name TOKEN":
     * `call_user_func('App\Bridge\Tools\SeatKanbanUser::forCallingSeat', 'tool')` holds only a
     * string, so the predicate reads string text too ({@see stringSpellsIdentityClass}). What is
     * left after that is in § STATED BOUNDS.
     */
    public function test_only_the_dispositioned_files_name_the_identity_class(): void
    {
        $files = [];
        foreach (array_keys(self::sitesInPopulation(self::classMentionAt(...))) as $key) {
            $files[explode('::', $key)[0]] = true;
        }
        $derived = array_keys($files);
        sort($derived);
        $declared = array_keys(self::NAMING_FILES);
        sort($declared);

        $this->assertSame(
            $declared,
            $derived,
            'a file in this repository NAMES `'.self::IDENTITY_CLASS.'` in code and is not dispositioned. '
            .'Naming it is not the defect; what the naming says is that this file could INVOKE the resolver in '
            .'a shape the call-site census cannot read — a `::class` callable, a string class name, an alias — '
            .'and so consume a seat\'s kanban user id without a review. Establish what this file does '
            .'with the class and disposition it here, or delete the reference. (A `{@see}` in a docblock is '
            .'NOT a member: prose is dropped by the tokenizer before this census sees it.)',
        );
    }

    /**
     * ⭐ THE PROPERTY ITSELF, ASSERTED DIRECTLY: the resolver answers about the ESTABLISHED SEAT
     * and about nothing else.
     *
     * ⚠ BOTH LEGS ARE NEEDED AND NEITHER IS THE OTHER'S CONTROL. The BEHAVIOURAL leg (same
     * roster, two different established seats, two different answers) says the seat is what
     * decides — without it a resolver that always returned the first roster entry would pass.
     * The STRUCTURAL leg (the method's parameter list) says there is no channel through which
     * another name could arrive at all — without it, a resolver that took a name and merely
     * happened not to be handed one in this test would pass.
     */
    public function test_the_identity_resolver_answers_only_about_the_established_seat(): void
    {
        $this->configureSeats(['me' => 111, 'other' => 222, 'pm' => 333]);

        CallingSeatSeal::establishedAs('other');
        $this->assertSame(
            222,
            SeatKanbanUser::forCallingSeat('board_take_card'),
            'the resolver did not answer about the seat the door established.'
        );
        $this->assertSame(
            222,
            SeatKanbanUser::forCallingSeat('board_my_cards'),
            'the answer moved between two calls in one process — the seat is WRITE-ONCE, so it must not.'
        );

        // The discriminator: the SAME roster, a different established seat, a different
        // answer. Without this a resolver that always returned one fixed entry would pass
        // the assertions above.
        CallingSeatSeal::establishedAs('pm');
        $this->assertSame(333, SeatKanbanUser::forCallingSeat('board_take_card'));

        $this->assertSame(
            ['tool'],
            array_map(
                static fn (\ReflectionParameter $p): string => $p->getName(),
                (new \ReflectionMethod(SeatKanbanUser::class, 'forCallingSeat'))->getParameters(),
            ),
            'the resolver has grown a parameter beside `$tool`. The self-only property rests on there '
            .'being NO channel by which a caller supplies a seat, and a name parameter is one, whatever it '
            .'is called and however it is validated (DL-372 Decision 7b). That is an operator decision, '
            .'not a refactor.'
        );
    }

    /**
     * ⛔ AN ID THAT NAMES TWO SEATS DOES NOT IDENTIFY THE CALLER, so it is an INSTALL-fault
     * REFUSAL rather than an answer. `assigned_user_id` is a kanban USER and not a seat, and
     * nothing downstream can tell two seats sharing one apart: without this, seat `a` calling
     * `board_take_card` on a card seat `b` holds is answered `taken: true, already_held: true` —
     * it believes it holds work another seat is on. The install state is REACHABLE: the registry
     * WARNS on a shared id and `bridge:check` reports it at exit 0.
     *
     * ⚠ THE FIRST ASSERTION IS THE CONTROL. A roster of three whose third seat still resolves
     * is what says the refusal is about the COLLISION and not about the roster having grown —
     * without it a resolver that refused every multi-agent install would pass this test.
     */
    public function test_the_identity_resolver_refuses_a_kanban_user_id_two_seats_share(): void
    {
        $this->configureSeats(['a' => 500, 'b' => 500, 'solo' => 777]);

        CallingSeatSeal::establishedAs('solo');
        $this->assertSame(777, SeatKanbanUser::forCallingSeat('board_take_card'));

        CallingSeatSeal::establishedAs('a');
        $this->expectException(ToolRefusalException::class);
        $this->expectExceptionMessageMatches("/gives kanban user 500 to seat 'a' \\(yours\\) AND to seat 'b'.*NOTHING WAS WRITTEN.*INSTALL fault/s");
        SeatKanbanUser::forCallingSeat('board_take_card');
    }

    /**
     * ⭐ LEG 4'S OWN CONTROL FOR A NAME SPELLED AS A STRING — both directions on one fixture
     * whose answer is known. Every NON-MEMBER is a way the string read would cry wolf or would
     * answer about a different class.
     *
     * ⛔ Two absent keys are the BOUND, and they are absent on purpose: `fragments`
     * assembles the name from two literals neither of which contains it, and `escaped` spells
     * one character of it as `\x55`. Neither is a plain call; both are in § STATED BOUNDS.
     */
    public function test_the_file_census_reads_a_class_name_spelled_as_a_string(): void
    {
        $source = <<<'PHP'
        <?php
        class Fixture
        {
            /** A docblock naming 'SeatKanbanUser' inside quotes. */
            public function plainCallable(): void
            {
                call_user_func('App\Bridge\Tools\SeatKanbanUser::forCallingSeat', 'tool');
            }

            public function doubleQuoted(): void
            {
                $cls = "App\\Bridge\\Tools\\SeatKanbanUser";
            }

            public function interpolated(): void
            {
                $cls = "App\\Bridge\\Tools\\SeatKanbanUser::{$method}";
            }

            public function heredoc(): void
            {
                $cls = <<<TXT
                App\Bridge\Tools\SeatKanbanUser
                TXT;
            }

            public function aliasedAtRuntime(): void
            {
                class_alias('App\Bridge\Tools\SeatKanbanUser', 'Roster');
            }

            public function reflected(): void
            {
                new \ReflectionMethod('App\Bridge\Tools\SeatKanbanUser', 'forCallingSeat');
            }

            public function longerNameIsADifferentClass(): void
            {
                $cls = 'App\Other\MySeatKanbanUser';
                $other = 'SeatKanbanUserFactory';
            }

            public function fragments(): void
            {
                $cls = 'App\Bridge\Tools\Seat'.'KanbanUser';
            }

            public function escaped(): void
            {
                $cls = "App\\Bridge\\Tools\\SeatKanban\x55ser";
            }

            public function caseVariant(): void
            {
                $cls = 'app\bridge\tools\seatkanbanuser';
            }

            public function caseFoldedLongerNameIsStillADifferentClass(): void
            {
                $cls = 'app\other\myseatkanbanuser';
                $other = 'seatkanbanuserfactory';
            }
        }
        PHP;

        $this->assertSame(
            [
                // The plainest indirect call there is.
                'Fixture.php::plainCallable#1' => "'App\\Bridge\\Tools\\SeatKanbanUser::forCallingSeat'",
                'Fixture.php::doubleQuoted#1' => '"App\\\\Bridge\\\\Tools\\\\SeatKanbanUser"',
                // An interpolated string is T_ENCAPSED_AND_WHITESPACE, a different token type.
                'Fixture.php::interpolated#1' => 'App\\\\Bridge\\\\Tools\\\\SeatKanbanUser::',
                // ⚠ The leading whitespace is REAL: this fixture is itself a nowdoc, so the
                // inner heredoc's body carries the outer indentation. Pinned as measured.
                'Fixture.php::heredoc#1' => "        App\\Bridge\\Tools\\SeatKanbanUser\n",
                'Fixture.php::aliasedAtRuntime#1' => "'App\\Bridge\\Tools\\SeatKanbanUser'",
                'Fixture.php::reflected#1' => "'App\\Bridge\\Tools\\SeatKanbanUser'",
                // CASE-INSENSITIVE, matching PHP's own class-name resolution.
                'Fixture.php::caseVariant#1' => "'app\\bridge\\tools\\seatkanbanuser'",
                // ⛔ NO KEY for longerNameIsADifferentClass, caseFoldedLongerNameIsStillADifferentClass,
                // fragments or escaped. The first two are different classes (the match is on a
                // whole identifier, not str_contains); the last two are in § STATED BOUNDS.
            ],
            SourceScan::sites($source, 'Fixture.php', self::classMentionAt(...)),
            'leg 4 no longer reads a class name spelled as a STRING the way this fixture states. '
            .'A file can invoke this resolver through a string class name with no name token in it '
            .'at all, and only this leg sees that. The arms with no key are the stated bound.',
        );
    }

    /**
     * THE POPULATION'S OWN CONTROL. A derivation narrowed to `app/` would leave every leg green
     * while `routes/` was open.
     */
    public function test_the_population_is_every_tracked_php_file_outside_tests_and_vendor(): void
    {
        $files = self::populationFiles();

        $this->assertGreaterThanOrEqual(
            self::MIN_POPULATION_FILES,
            count($files),
            'the PHP file population came back short — the derivation, not the repo, is what changed. '
            .'(It is a FLOOR, not a count: files are expected to be added.)',
        );

        $outsideApp = array_values(array_filter($files, fn (string $p) => ! str_starts_with($p, 'app/')));
        $this->assertNotEmpty(
            $outsideApp,
            'the population holds nothing outside `app/`. Every leg of this class would then report a clean '
            .'call graph while a second caller sat in `routes/`.',
        );

        $this->assertSame(
            [],
            array_values(array_filter($files, fn (string $p) => str_starts_with($p, 'tests/') || str_starts_with($p, 'vendor/'))),
            'this file\'s own fixtures spell the class in strings; a population that included `tests/` '
            .'would red on its own controls.',
        );
    }

    /**
     * An install whose agents and coord roster hold exactly $seats (seat name => kanban user id).
     *
     * @param  array<string, int>  $seats
     */
    private function configureSeats(array $seats): void
    {
        $this->seatDir = TempPath::unique('seat-identity');
        mkdir($this->seatDir, 0o700);
        foreach (array_keys($seats) as $name) {
            file_put_contents($this->seatDir."/{$name}.yml", "identity: {}\nsubscriptions: []\n");
        }
        config(['bridge.config_dir' => $this->seatDir]);
        CoordRosterFixture::configure($this->seatDir, $seats);
    }

    /**
     * Every resolver call site in the population, keyed as {@see SourceScan::sites} keys them,
     * valued with the METHOD called.
     *
     * @return array<string, string>
     */
    private static function sites(): array
    {
        /** @var array<string, string> $sites */
        $sites = self::sitesInPopulation(self::identitySiteAt(...));

        return $sites;
    }

    /**
     * THE POPULATION EVERY LEG WALKS: every `*.php` file this repository TRACKS, except
     * `tests/` and `vendor/`, repo-relative and sorted.
     *
     * ⛔ DERIVED FROM `git ls-files`, NOT FROM A LIST OF ROOTS: the next member of a hand-listed
     * set is always the one nobody wrote down. `git ls-files` also excludes every generated tree
     * (`bootstrap/cache`, compiled views), so the population does not move with the state of the
     * working directory.
     *
     * @return list<string>
     */
    private static function populationFiles(): array
    {
        $output = [];
        $status = 1;
        exec('cd '.escapeshellarg(base_path()).' && git ls-files -- \'*.php\'', $output, $status);
        Assert::assertSame(0, $status, 'git ls-files failed — the population could not be derived, which is not the same as an empty one.');

        $files = [];
        foreach ($output as $path) {
            if (str_starts_with($path, 'tests/') || str_starts_with($path, 'vendor/')) {
                continue;
            }
            $files[] = $path;
        }
        sort($files);

        return $files;
    }

    /**
     * Every site $siteAt recognises across {@see populationFiles}, keyed
     * `<repo-relative path>::<enclosing function>#<ordinal>`.
     *
     * The WALK is {@see SourceScan::sites} — this method chooses the file list and nothing
     * else, which is why it is here and not a second copy of the tokenizer loop.
     *
     * @param  callable(list<array{0: int|string, 1: string}>, int, int): mixed  $siteAt
     * @return array<string, mixed>
     */
    private static function sitesInPopulation(callable $siteAt): array
    {
        $sites = [];
        foreach (self::populationFiles() as $path) {
            $sites += SourceScan::sites((string) file_get_contents(base_path($path)), $path, $siteAt);
        }

        return $sites;
    }

    /**
     * LEG 2'S PREDICATE: a static call on {@see IDENTITY_CLASS}.
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     */
    private static function identitySiteAt(array $tokens, int $index, int $scopeStart): ?string
    {
        return self::staticCallSiteAt($tokens, $index, self::IDENTITY_CLASS);
    }

    /**
     * LEG 1'S PREDICATE: a static call on {@see CALLING_SEAT_CLASS}.
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     */
    private static function callingSeatSiteAt(array $tokens, int $index, int $scopeStart): ?string
    {
        return self::staticCallSiteAt($tokens, $index, self::CALLING_SEAT_CLASS);
    }

    /**
     * THE ONE CALL-SITE PREDICATE BOTH CENSUSES USE: is the token at $index a static call on
     * $class, and if so, which METHOD does it call? One primitive and not two, so that neither
     * census can learn a spelling the other does not.
     *
     * ⛔ The class is matched on its FINAL `\`-SEGMENT ({@see namesClass}), so
     * `SomeOtherClass::forCallingSeat(` is not a site — the subject is the class, not a method
     * name — and neither is `MySeatKanbanUser::`, because the comparison is EQUALITY of that
     * segment and not `str_ends_with` (both pinned in the scanner controls).
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     */
    private static function staticCallSiteAt(array $tokens, int $index, string $class): ?string
    {
        if (! self::namesClass($tokens[$index] ?? null, $class)) {
            return null;
        }
        if (($tokens[$index + 1][0] ?? null) !== T_DOUBLE_COLON) {
            return null;
        }
        // A constant fetch or a `::class` reference on this class is not a call; only a
        // method name followed by an opening paren is.
        if (($tokens[$index + 2][0] ?? null) !== T_STRING || ($tokens[$index + 3][1] ?? null) !== '(') {
            return null;
        }

        return $tokens[$index + 2][1];
    }

    /**
     * Does $token NAME $class, under any of the FOUR spellings PHP 8 tokenises a class
     * reference as — bare (`T_STRING`), namespace-qualified (`T_NAME_QUALIFIED`),
     * fully-qualified (`T_NAME_FULLY_QUALIFIED`), or namespace-relative (`T_NAME_RELATIVE`,
     * `namespace\Foo`) — each ONE token since PHP 8? There is no fifth, so the list is complete.
     *
     * ⛔ The FINAL `\`-segment must EQUAL the class name. `str_ends_with` on the token text
     * would make `MySeatKanbanUser` this class, which is a guard reporting a defect in code
     * that has nothing to do with it — and a guard that cries wolf is one somebody widens.
     *
     * ⭐ THE COMPARISON IS CASE-INSENSITIVE, matching PHP's own class-name resolution:
     * `seatkanbanuser::forCallingSeat(…)` executes when something else in the same process already
     * loaded the real class, although PSR-4 autoloading is case-sensitive on a case-sensitive
     * filesystem. `strcasecmp` compares the WHOLE final segment, so `myseatkanbanuser` and
     * `seatkanbanuserfactory` still do not match (pinned in the fixtures).
     *
     * @param  array{0: int|string, 1: string}|null  $token
     */
    private static function namesClass(?array $token, string $class): bool
    {
        if ($token === null || ! in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true)) {
            return false;
        }

        $segments = explode('\\', $token[1]);

        return strcasecmp((string) end($segments), $class) === 0;
    }

    /**
     * LEG 3'S PREDICATE: the alias, when the token at $index is the `as` of an import of THIS
     * class. `use App\Bridge\Tools\SeatKanbanUser as Roster;` tokenises as the qualified name
     * and then `T_AS`, so the class is read from the token BEFORE the `as` — which also covers
     * the group form `use App\Bridge\Tools\{SeatKanbanUser as Roster};`. A `foreach (… as …)`
     * and a trait `OtherTrait::run as runOther;` are not imports of this class and answer null
     * (both pinned in this leg's own control).
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     */
    private static function aliasImportAt(array $tokens, int $index, int $scopeStart): ?string
    {
        if (($tokens[$index][0] ?? null) !== T_AS || ! self::namesClass($tokens[$index - 1] ?? null, self::IDENTITY_CLASS)) {
            return null;
        }

        return $tokens[$index + 1][1] ?? '(no alias token)';
    }

    /**
     * LEG 4'S PREDICATE: this class's name, wherever it is NAMED in code — a call, a `::class`
     * fetch, an import, the declaration itself, OR the text of a string. Deliberately the
     * widest of the three.
     *
     * @param  list<array{0: int|string, 1: string}>  $tokens
     */
    private static function classMentionAt(array $tokens, int $index, int $scopeStart): ?string
    {
        $token = $tokens[$index] ?? null;

        return self::namesClass($token, self::IDENTITY_CLASS) || self::stringSpellsIdentityClass($token)
            ? $tokens[$index][1]
            : null;
    }

    /**
     * Does $token's SOURCE TEXT spell this class's name as a WHOLE IDENTIFIER?
     *
     * ⛔ THIS IS LEG 4'S ONLY, AND IT IS DELIBERATELY NOT IN {@see namesClass}. A
     * string is never a class token at a `<class>::<method>(` call site and never the name
     * before a `use … as`, so widening the shared name predicate would buy legs 1–3
     * nothing and would make their fixture controls answer about a shape they cannot reach.
     *
     * ⛔ IT MATCHES THE RAW TOKEN TEXT, ESCAPES UNRESOLVED, and that is a bound rather than an
     * oversight: `"SeatKanban\x55ser"` spells the class to PHP and not to this predicate
     * (§ STATED BOUNDS).
     *
     * ⭐ WHOLE IDENTIFIER, not `str_contains`: `'App\Other\MySeatKanbanUser'` and
     * `'SeatKanbanUserFactory'` are DIFFERENT classes. CASE-INSENSITIVE for the same reason
     * {@see namesClass} is; the `i` modifier does not touch the identifier-boundary lookaround, so
     * `seatkanbanuserfactory` still fails the match (pinned in the fixture).
     *
     * @param  array{0: int|string, 1: string}|null  $token
     */
    private static function stringSpellsIdentityClass(?array $token): bool
    {
        if ($token === null || ! in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
            return false;
        }

        $identifier = '[A-Za-z0-9_\x80-\xff]';

        return preg_match(
            '/(?<!'.$identifier.')'.preg_quote(self::IDENTITY_CLASS, '/').'(?!'.$identifier.')/i',
            $token[1],
        ) === 1;
    }
}
