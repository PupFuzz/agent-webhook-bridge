<?php

namespace Tests\Unit\Bridge\Check\Checks;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Checks\WritebackByRefCheck;
use App\Bridge\Check\Checks\WritebackMappingConfigCheck;
use App\Bridge\Support\CardTokenGrammar;
use App\Bridge\Support\ClosureGrammar;
use App\Bridge\Support\Finding;
use App\Bridge\Support\Severity;
use App\Bridge\Writeback\PrOutcome;
use App\Bridge\Writeback\WritebackConfig;
use App\Bridge\Writeback\WritebackLeg;
use App\Bridge\Writeback\WritebackMapping;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MaterializesChecks;
use Tests\TestCase;

/**
 * The legs of `writeback.mapping_config` the golden suite CANNOT see, and only those.
 *
 * The orphan / DL-160 / DL-195 / DL-198 / DL-204 legs are measured byte-for-byte by the
 * golden suite (`CheckGoldenTest` — named, not `{@see}`-linked, because pint's docblock
 * fixer turns a fully-qualified `{@see}` into a real import). Duplicating them here would
 * not strengthen the measurement, so they are absent on purpose. What is covered here is
 * the residue no fixture reaches:
 *
 *  - the #4553 `issue_population=all` warn itself, and the `correlation !== 'ref'` warn
 *    nested under it (no golden fixture renders either);
 *  - every branch of `issuePopulationAgreement()`, which no fixture enters at all —
 *    reaching it needs both an `all` mapping AND an ambient coordination config, and a
 *    golden fixture pins the ambient host precisely so it does NOT depend on one;
 *  - the `promote_on_release` same-stage no-op (its token-FILE requirement moved to
 *    `GitHubTokenFileCheck` with card#11201, and its tests with it);
 *  - every coord-card FAMILY leg except the DL-204 pair — the create legs (card#8292 and
 *    card#8305) and the relane legs (card#6393 and card#8290). No golden fixture enables
 *    `coord-card-create` or `coord-card-relane` in an agent's `classifier.config.families`,
 *    so the corpus cannot reach either family's gate-1 half in either direction. Stated as
 *    a PROPERTY of the corpus rather than as four named legs: a fifth family leg lands in
 *    the same position, and a list of legs here would go stale the way a list of fixtures
 *    would.
 *
 * EVERY ABSENCE ASSERTION HERE CARRIES A WITNESS that the check ran and reached the
 * mapping loop — either another expected finding from the same run, or a deliberately
 * ORPHANED mapping whose warn is the witness. Without one, a check that yielded nothing
 * at all would satisfy the absence just as well.
 */
class WritebackMappingConfigCheckTest extends TestCase
{
    use MaterializesChecks;

    private const REPO = 'owner/repo';

    private const BOARD = 8;

    private string $dir;

    private string|false $origCoordConfig;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/wb-mapping-check-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        config([
            'bridge.writeback.correlation' => 'ref',
            'bridge.coord_config_path' => null,
        ]);

        $this->origCoordConfig = getenv('COORD_CONFIG');
        putenv('COORD_CONFIG');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        $this->restoreEnv('COORD_CONFIG', $this->origCoordConfig);
        parent::tearDown();
    }

    // ---- #4553: the issue_population=all warn, and the correlation warn under it ----

    public function test_issue_population_all_warns_that_the_bridge_is_the_sole_real_time_mover(): void
    {
        config(['bridge.coord_config_path' => $this->coordConfig(['all'])]);

        $findings = $this->populationFindings(WritebackMapping::POPULATION_ALL);

        $this->assertCount(2, $findings, 'expected the #4553 warn plus the agreement line, nothing else');
        $this->assertSame(Severity::Warn, $findings[0]['severity']);
        $this->assertStringContainsString(
            'writeback: issue_population=all for '.self::REPO.' — the bridge is the SOLE real-time mover',
            $findings[0]['message'],
        );
        $this->assertSame(
            "make sure the consumer's reconcile is extended to correlate non-prefixed issues by github_issue by-ref",
            $findings[0]['remedy'],
        );
        // The control for the correlation leg below: on the default `ref` it stays silent.
        $this->assertStringNotContainsString('BRIDGE_WRITEBACK_CORRELATION', $this->joined($findings));
    }

    public function test_the_prefixed_population_reports_nothing_about_a_missing_backstop(): void
    {
        config(['bridge.coord_config_path' => $this->coordConfig(['all'])]);

        // Orphaned on purpose: its warn witnesses that the check reached the mapping loop,
        // so the absence below is evidence rather than a check that never ran.
        $findings = $this->populationFindings(WritebackMapping::POPULATION_PREFIXED, emitting: false);

        $this->assertCount(1, $this->warnings($findings));
        $this->assertStringContainsString('is ORPHANED', $findings[0]['message']);
        $this->assertStringNotContainsString('issue_population', $this->joined($findings));
    }

    public function test_a_non_ref_correlation_warns_that_by_ref_degrades_to_a_bare_number_scan(): void
    {
        config([
            'bridge.writeback.correlation' => 'scan',
            'bridge.coord_config_path' => $this->coordConfig(['all']),
        ]);

        $findings = $this->populationFindings(WritebackMapping::POPULATION_ALL);

        $this->assertCount(3, $findings);
        $this->assertSame(Severity::Warn, $findings[1]['severity']);
        $this->assertStringContainsString(
            'but BRIDGE_WRITEBACK_CORRELATION is not `ref`',
            $findings[1]['message'],
        );
        $this->assertStringContainsString("correlate the wrong repo's issue #N", $findings[1]['message']);
        $this->assertSame(WritebackByRefCheck::switchToRefRemedy(), $findings[1]['remedy']);
    }

    // ---- issuePopulationAgreement(): the cross-config three-state compare ----

    public function test_an_agreeing_coord_config_reports_the_non_prefixed_set_as_backstopped(): void
    {
        config(['bridge.coord_config_path' => $this->coordConfig(['all'])]);

        $findings = $this->populationFindings(WritebackMapping::POPULATION_ALL);

        $this->assertSame(Severity::Ok, $findings[1]['severity']);
        $this->assertStringContainsString(
            'coord config agrees — reconcile issue_population is \'all\'',
            $findings[1]['message'],
        );
    }

    public function test_a_reconcile_on_prefixed_is_reported_as_a_disagreement_not_as_silence(): void
    {
        config(['bridge.coord_config_path' => $this->coordConfig(['prefixed'])]);

        $findings = $this->populationFindings(WritebackMapping::POPULATION_ALL);

        $this->assertSame(Severity::Warn, $findings[1]['severity']);
        $this->assertStringContainsString('the two movers DISAGREE on issue_population', $findings[1]['message']);
        $this->assertStringContainsString("is 'prefixed'", $findings[1]['summary']);
        $this->assertStringContainsString('set kanban.boards[].issue_population=all for that board', (string) $findings[1]['remedy']);
    }

    public function test_an_unset_coord_config_is_cannot_verify_not_agreement(): void
    {
        // Both channels dark: no configured path, no ambient $COORD_CONFIG.
        $findings = $this->populationFindings(WritebackMapping::POPULATION_ALL);

        $this->assertSame(Severity::Unvalidated, $findings[1]['severity']);
        $this->assertStringContainsString('CANNOT VERIFY', $findings[1]['message']);
        $this->assertStringContainsString('$COORD_CONFIG is not set', $findings[1]['summary']);
        $this->assertStringStartsWith('set BRIDGE_COORD_CONFIG_PATH in .env', (string) $findings[1]['remedy']);
        $this->assertStringContainsString('no-backstop gap', (string) $findings[1]['detail']);
    }

    public function test_an_absent_coord_config_file_is_cannot_verify_and_names_the_path(): void
    {
        $missing = $this->dir.'/no-such-coordination.config.json';
        config(['bridge.coord_config_path' => $missing]);

        $findings = $this->populationFindings(WritebackMapping::POPULATION_ALL);

        $this->assertStringContainsString(
            "the coordination config at {$missing} is absent, unreadable, or malformed",
            $findings[1]['message'],
        );
    }

    public function test_a_malformed_coord_config_is_cannot_verify_rather_than_a_crash(): void
    {
        $path = $this->dir.'/malformed.json';
        File::put($path, 'not json at all');
        config(['bridge.coord_config_path' => $path]);

        $findings = $this->populationFindings(WritebackMapping::POPULATION_ALL);

        $this->assertStringContainsString('is absent, unreadable, or malformed', $findings[1]['message']);
    }

    /**
     * The `getenv('COORD_CONFIG')` fallback is the leg that actually fires on a real
     * install (almost nobody sets `bridge.coord_config_path`), and it is read
     * live so `php artisan optimize` cannot freeze a deploy-time value.
     */
    public function test_the_ambient_coord_config_env_var_is_used_when_no_path_is_configured(): void
    {
        putenv('COORD_CONFIG='.$this->coordConfig(['all']));

        $findings = $this->populationFindings(WritebackMapping::POPULATION_ALL);

        $this->assertSame(Severity::Ok, $findings[1]['severity']);
        $this->assertStringContainsString('coord config agrees', $findings[1]['message']);
    }

    public function test_a_coord_config_with_no_entry_for_this_board_is_cannot_verify(): void
    {
        $path = $this->dir.'/other-board.json';
        File::put($path, (string) json_encode(['kanban' => ['boards' => [['board_id' => 999, 'issue_population' => 'all']]]]));
        config(['bridge.coord_config_path' => $path]);

        $findings = $this->populationFindings(WritebackMapping::POPULATION_ALL);

        $this->assertSame(Severity::Unvalidated, $findings[1]['severity']);
        $this->assertStringContainsString(
            'the coordination config has no kanban.boards[] entry for board '.self::BOARD,
            $findings[1]['message'],
        );
    }

    public function test_two_disagreeing_entries_for_one_board_is_cannot_verify_not_a_coin_flip(): void
    {
        config(['bridge.coord_config_path' => $this->coordConfig(['all', 'prefixed'])]);

        $findings = $this->populationFindings(WritebackMapping::POPULATION_ALL);

        $this->assertSame(Severity::Unvalidated, $findings[1]['severity']);
        $this->assertStringContainsString(
            'resolves multiple issue_population values for board '.self::BOARD,
            $findings[1]['message'],
        );
        $this->assertStringContainsString('(all, prefixed)', $findings[1]['message']);
    }

    // ---- DL-207: the promote_on_release no-op leg ----

    public function test_promote_on_release_with_both_stages_on_one_column_reports_the_no_op(): void
    {
        $findings = $this->findings($this->promoteMapping(merged: 52, mergedToMain: 52));

        $this->assertCount(1, $this->warnings($findings));
        $this->assertSame(Severity::Warn, $findings[0]['severity']);
        $this->assertStringContainsString(
            'stages.merged and stages.merged_to_main are the same stage, so the Shipped→Released promote is a no-op',
            $findings[0]['message'],
        );
        $this->assertSame('map them to distinct columns, or remove promote_on_release; then re-run bridge:check', $findings[0]['remedy']);
    }

    public function test_promote_on_release_with_distinct_stages_reports_no_no_op(): void
    {
        // Orphaned on purpose — the witness for the two absences below.
        $findings = $this->findings($this->promoteMapping(merged: 52, mergedToMain: 53), emitting: false);

        $this->assertCount(1, $this->warnings($findings));
        $this->assertStringContainsString('is ORPHANED', $findings[0]['message']);
        $this->assertStringNotContainsString('the same stage', $this->joined($findings));
    }

    // ---- card#7348 / DL-305: the mention-vs-closure setup line ----

    public function test_a_mapping_with_merge_stages_states_the_mention_vs_closure_semantics(): void
    {
        // THE ASK THIS LEG EXISTS FOR (roundtable #343): a peer wired a brand-new board
        // into this classifier and nothing in the setup path told them a bare mention would
        // move a card into a terminal stage. This is the sentence, on the surface that runs.
        $findings = $this->findings(new WritebackMapping(self::BOARD, ['merged' => 52, 'merged_to_main' => 53]));

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Ok, $findings[0]['severity']);
        $message = $findings[0]['message'];
        // BOTH gated outcomes are NAMED with their stage ids — an install that maps one of
        // the two must be able to see which.
        $this->assertStringContainsString('stages.merged (52) and stages.merged_to_main (53) are gated', $message);
        // The load-bearing half: a bare mention is a no-op, NOT a demotion.
        $this->assertStringContainsString('NO-OP for the stage', $message);
        $this->assertStringContainsString('never moved back', $message);
        // The accept-set is RENDERED from the authority, never spelled out here (DL-239) —
        // asserted through the authority so this cannot pin a stale copy of it. That is
        // `PrOutcome::describeClosure()`, and since card#10850 / DL-436 it names one route
        // and says the head branch is not one: this surface tells an operator what they
        // inherited, so a line still offering the retired branch route would be the DL-239
        // defect on the worst possible surface.
        $this->assertStringContainsString(PrOutcome::describeClosureAccepted(), $message);
        $this->assertStringContainsString(implode(', ', ClosureGrammar::accepted()), $message);
        $this->assertStringContainsString('the head branch ref is not closure evidence', $message);
        $this->assertStringNotContainsString(implode(', ', CardTokenGrammar::accepted()), $message);
        // …and the SETUP flavour, not the diagnostic one: DL-305 kept the rejected shapes
        // off this surface deliberately (noise at setup, diagnosis at runtime). The trailing sentence here
        // PROMISES the rejected side is deferred to the runtime warning, so printing it
        // would make this line contradict itself.
        $this->assertStringNotContainsString('does NOT close', $message);
        $this->assertStringNotContainsString('not accepted:', $message);
    }

    public function test_a_mapping_with_only_one_merge_stage_names_only_that_one(): void
    {
        // The discriminator: the line reports what the mapping ACTUALLY maps. Map both and
        // it names both (above); map one and it must not claim the other is gated.
        $findings = $this->findings(new WritebackMapping(self::BOARD, ['merged' => 52]));

        $this->assertCount(1, $findings);
        $this->assertStringContainsString('stages.merged (52) is gated', $findings[0]['message']);
        $this->assertStringNotContainsString('merged_to_main', $findings[0]['message']);
    }

    public function test_a_mapping_with_no_merge_stage_says_nothing_about_closure(): void
    {
        // SEEN TO FAIL, the other way round: a started/opened-only mapping has no merge leg,
        // so the gate has nothing to describe and the emptiness is the operator's own config
        // (the Severity corollary-(B) ruling). Orphaned on purpose so the run has a witness —
        // without one, a check that never reached the loop would satisfy this absence too.
        $findings = $this->findings(new WritebackMapping(self::BOARD, ['opened' => 50]), emitting: false);

        $this->assertCount(1, $findings);
        $this->assertStringContainsString('is ORPHANED', $findings[0]['message']);
        $this->assertStringNotContainsString('closing form', $this->joined($findings));
    }

    // ---- card#8290: the lane model whose post-birth race no family closes ----

    public function test_a_lane_model_with_no_relane_family_names_the_race_nothing_closes(): void
    {
        $findings = $this->findings($this->laneMapping(), families: ['coord-card-create', 'coord-card-move']);

        // ⛔ NOT A WARNING, and that is the whole ruling this leg carries: the install is
        // correctly configured and every leg it configured fires. What it cannot know from
        // its own `writeback.json` is that a SECOND family exists which closes a race the
        // lane model leaves open — the card#7348 / DL-305 shape, hence that shape's severity.
        $this->assertSame([], $this->warnings($findings), 'a lane model without the relane family is a VALID config — no leg may accuse it');
        $this->assertCount(2, $findings, 'the advisory, plus the DL-305 line that witnesses the loop ran to the end');
        $this->assertSame(Severity::Ok, $findings[0]['severity']);
        $message = $findings[0]['message'];
        // Both halves the operator has to reconcile, spelled the way their own files spell them.
        $this->assertStringContainsString('coord_card_lane_stage_ids', $message);
        $this->assertStringContainsString('coord-card-relane', $message);
        $this->assertStringContainsString('classifier.config.families', $message);
        // The MECHANISM, which is what makes this a diagnosis rather than a feature advert.
        $this->assertStringContainsString('never when a `stage:*` label arrives afterwards', $message);
        // The remediation string is a doc surface, so the section it sends the operator to is
        // asserted by CONTENT — a leg that names no section sends them to a 700-line file.
        $this->assertStringContainsString('docs/writeback.md § Following a label added after the card exists', $message);
        // `move_coord_cards` is already on here, so the line must NOT ask for it.
        $this->assertStringNotContainsString('move_coord_cards', $message);
    }

    public function test_a_fully_adopted_lane_model_is_told_nothing_about_the_relane_family(): void
    {
        // THE CONTROL, and the measurement the card#6393 decline turned on: the SAME mapping
        // with the family enabled must draw no line at all. A leg that fired here would be
        // the "warns on every lane-model install" that decline refused.
        $findings = $this->findings($this->laneMapping(), families: ['coord-card-create', 'coord-card-move', 'coord-card-relane']);

        $this->assertCount(1, $findings, 'only the DL-305 witness — the advisory must be silent on a fully adopted install');
        $this->assertStringContainsString('moves a card on MERGE only when', $findings[0]['message']);
        $this->assertStringNotContainsString('coord-card-relane', $this->joined($findings));
    }

    public function test_a_create_only_lane_model_is_told_the_relane_family_needs_move_coord_cards_too(): void
    {
        // DL-294 makes `coord_card_lane_stage_ids` valid with the CREATE family alone, and
        // the relane family additionally requires `move_coord_cards` — so on this shape the
        // advisory is not one families-list entry away, and saying otherwise would send the
        // operator to a config that still classifies nothing.
        $findings = $this->findings($this->laneMapping(move: false), families: ['coord-card-create']);

        $this->assertSame([], $this->warnings($findings));
        $this->assertSame(Severity::Ok, $findings[0]['severity']);
        $this->assertStringContainsString('and set move_coord_cards', $findings[0]['message']);
    }

    public function test_an_unread_agent_makes_the_relane_advisory_a_disclosure_not_a_claim(): void
    {
        // card#5698: the leg asserts that NO agent enables the family, and an agent this run
        // never finished reading is indistinguishable from an absent one — so the advisory
        // would tell an operator to adopt a family they may already run.
        $findings = $this->findings($this->laneMapping(), families: ['coord-card-create', 'coord-card-move'], unreadAgent: 'prod-agent');

        $this->assertSame(Severity::Unvalidated, $findings[0]['severity']);
        $this->assertStringContainsString('could NOT determine whether any agent enables the coord-card-relane family', $findings[0]['message']);
        $this->assertStringContainsString('the classifier of agent prod-agent did not resolve (see the "agent prod-agent:" FAIL line)', $findings[0]['summary']);
        $this->assertNull($findings[0]['remedy'], 'the FAIL line it names owns the one fix');
        // A disclosure, not a remediation: it must not send anyone to edit a families list
        // whose real content this run could not read.
        $this->assertStringNotContainsString('classifier.config.families', $findings[0]['message']);
    }

    // ---- card#8292: create_coord_cards with no agent enabling coord-card-create ----

    public function test_create_coord_cards_with_no_create_family_is_warned_as_an_inert_leg(): void
    {
        $findings = $this->findings($this->createMapping());

        // ⚠ A WARNING, where its lane-model neighbour above is an `ok` — the contrast IS the
        // ruling. There the install is correct and every leg it configured fires; here a leg
        // the operator explicitly turned on is dead, which is the condition this check's
        // WARNING family is defined by.
        $this->assertCount(1, $this->warnings($findings));
        $this->assertSame(Severity::Warn, $findings[0]['severity']);
        $message = $findings[0]['message'];
        // Both gates, spelled the way the operator's own two files spell them.
        $this->assertStringContainsString('create_coord_cards', $message);
        $this->assertStringContainsString('coord-card-create', $message);
        $this->assertStringContainsString('classifier.config.families', $message);
        // The MECHANISM — what is actually dead, not merely that something is.
        $this->assertStringContainsString('is INERT and no card is ever created', $findings[0]['summary']);
        $this->assertStringContainsString('nothing is classified', (string) $findings[0]['detail']);
        // The remediation string is a doc surface, so the section it sends the operator to is
        // asserted by CONTENT — a leg naming no section sends them to a 950-line file.
        $this->assertStringContainsString('docs/writeback.md § Optional: real-time coordination issue → card (DL-198)', $message);
    }

    public function test_a_mapping_whose_agent_enables_the_create_family_is_told_nothing(): void
    {
        // THE CONTROL, and since card#8305 it discriminates in BOTH directions. The SAME
        // mapping with the family enabled must draw no line at all — a leg that fired here
        // would accuse every correctly configured coord-card install. Until card#8305 only
        // ONE leg could have broken it, so it also passed for every install shape that had
        // no second leg; now it is the fully-configured cell of a two-by-two, and a
        // family-enabled leg that forgot its `create_coord_cards` term reds here.
        $findings = $this->findings($this->createMapping(), families: ['coord-card-create']);

        $this->assertCount(1, $findings, 'only the DL-305 witness — neither create leg may speak on a fully configured install');
        $this->assertStringContainsString('moves a card on MERGE only when', $findings[0]['message']);
        $this->assertStringNotContainsString('coord-card-create', $this->joined($findings));
    }

    public function test_an_unread_agent_makes_the_create_family_warn_a_disclosure_not_a_claim(): void
    {
        // card#5698: the warn's accusation IS that no agent enables the family, and an agent
        // this run never finished reading is indistinguishable from an absent one — so the
        // line would send an operator to edit a families list that may already be correct in
        // the config that failed to load.
        $findings = $this->findings($this->createMapping(), unreadAgent: 'prod-agent');

        $this->assertSame(Severity::Unvalidated, $findings[0]['severity']);
        $this->assertStringContainsString('could NOT determine whether any agent enables the coord-card-create family', $findings[0]['message']);
        $this->assertStringContainsString('the classifier of agent prod-agent did not resolve (see the "agent prod-agent:" FAIL line)', $findings[0]['summary']);
        $this->assertNull($findings[0]['remedy'], 'the FAIL line it names owns the one fix');
        // A disclosure, not a remediation.
        $this->assertStringNotContainsString('classifier.config.families', $findings[0]['message']);
        $this->assertStringNotContainsString('docs/writeback.md', $findings[0]['message']);
    }

    // ---- card#8305: the create family enabled on a mapping that never opted in ----

    public function test_the_create_family_on_a_mapping_that_never_opted_in_is_warned_as_an_inert_leg(): void
    {
        // The cell the gate1/gate2 matrix was missing. `CoordCardFamilies::create()` returns
        // null at its own mapping gate, so the family runs and cards nothing — the same
        // deadness the mirror above reports from the other side, and the same deadness the
        // DL-204 pair reports for the move family.
        $findings = $this->findings($this->mapping(), families: ['coord-card-create']);

        $this->assertCount(1, $this->warnings($findings));
        $this->assertSame(Severity::Warn, $findings[0]['severity'], 'a leg the operator turned on is dead — the condition this check\'s WARNING family is defined by');
        $message = $findings[0]['message'];
        // Both gates, spelled the way the operator's own two files spell them.
        $this->assertStringContainsString('coord-card-create', $message);
        $this->assertStringContainsString('create_coord_cards', $message);
        $this->assertStringContainsString('classifier.config.families', $message);
        // The MECHANISM — WHERE it dies, not merely that something is dead. A line saying
        // only "the create leg is off" would describe a mapping with no family enabled too.
        $this->assertStringContainsString('the create family returns at its own mapping gate', $message);
        // The remediation names the SECOND key the opt-in direction needs: `WritebackConfig`
        // refuses to load a mapping with create_coord_cards and no coord_card_stage_id, so a
        // line asking only for the first sends the operator to a config that fails closed.
        $this->assertStringContainsString('coord_card_stage_id', $message);
        // The remediation string is a doc surface, so the section it sends the operator to is
        // asserted by CONTENT — a leg naming no section sends them to a 950-line file.
        $this->assertStringContainsString('docs/writeback.md § Optional: real-time coordination issue → card (DL-198)', $message);
        // ⛔ THE TWO CREATE LEGS MUST BE DISTINGUISHABLE. They accuse opposite configs and
        // carry opposite remediations, so an operator reading one must not be able to act on
        // the other's instruction.
        $this->assertStringNotContainsString('sets create_coord_cards but no agent enables', $message);
    }

    public function test_an_unread_agent_leaves_the_family_enabled_create_leg_silent_rather_than_disclosing(): void
    {
        // ⛔ NOT A DISCLOSURE, AND THAT IS A RULING THIS PINS RATHER THAN A GAP. card#5698
        // applies to a leg whose accusation IS an absence; this leg's map term is a
        // POSITIVE (`isset`), so an unread agent cannot make it speak falsely — it can only
        // leave it silent, which is the same silence it keeps for every install that does
        // not enable the family. A disclosure here would print on every mapping that cards
        // no coord issues — the majority — on any run with one unreadable agent config,
        // which is exactly what the DL-204 arm's own no-disclosure ruling refused.
        $findings = $this->findings($this->mapping(), unreadAgent: 'prod-agent');

        $this->assertSame([], $this->warnings($findings), 'an unread agent must not turn a positive-map leg into a line of any severity');
        $this->assertCount(1, $findings, 'only the DL-305 witness, which is what proves the loop ran to the end rather than yielding nothing');
        $this->assertStringNotContainsString('coord-card-create', $this->joined($findings));
    }

    // ---- the fix for a coord-card leg nothing drives ----

    /** @return array<string, array{WritebackMapping, list<string>, string}> */
    public static function coordCardFixes(): array
    {
        $lanes = ['later' => 42];
        $mapping = fn (mixed ...$with): WritebackMapping => new WritebackMapping(...['boardId' => 8, 'stages' => [], 'coordCardStageId' => 21, ...$with]);

        return [
            'the move family without its key' => [$mapping(), ['coord-card-move'], 'set coord_card_terminal_stage_id in that mapping (with coord_card_stage_id'],
            'the move key without its family' => [$mapping(moveCoordCards: true, coordCardTerminalStageId: 53), [], "add coord-card-move to the serving agent's classifier.config.families (if that key is not set yet, list coord-message too: a list replaces the default), or set move_coord_cards to false in the mapping to disable the move leg"],
            'the move key without its family, lanes read by it alone' => [
                $mapping(moveCoordCards: true, coordCardTerminalStageId: 53, coordCardLaneStageIds: $lanes),
                ['coord-card-relane'],
                'or set move_coord_cards to false in the mapping (and remove coord_card_lane_stage_ids, which does not load on its own)',
            ],
            'the create key without its family' => [$mapping(createCoordCards: true), [], "add coord-card-create to the serving agent's classifier.config.families (if that key is not set yet, list coord-message too: a list replaces the default), or remove create_coord_cards from the mapping if the create leg is not wanted"],
            'the create key without its family, lanes read by it alone' => [
                $mapping(createCoordCards: true, coordCardLaneStageIds: $lanes),
                [],
                'or remove create_coord_cards from the mapping (and remove coord_card_lane_stage_ids, which does not load on its own)',
            ],
            'the create key without its family, lanes the move leg reads too' => [
                $mapping(createCoordCards: true, moveCoordCards: true, coordCardTerminalStageId: 53, coordCardLaneStageIds: $lanes),
                ['coord-card-move'],
                'or remove create_coord_cards from the mapping if the create leg is not wanted',
            ],
            'the create family without its key' => [$mapping(), ['coord-card-create'], "or remove coord-card-create from the serving agent's classifier.config.families if no repo it serves wants that leg (if it is the only entry, the empty list turns on the default, coord-message)"],
            'the relane family without either key' => [$mapping(), ['coord-card-relane'], 'set move_coord_cards and coord_card_lane_stage_ids in that mapping (move_coord_cards does not load without coord_card_terminal_stage_id and coord_card_stage_id)'],
            'the relane family without a lane model' => [$mapping(moveCoordCards: true, coordCardTerminalStageId: 53), ['coord-card-move', 'coord-card-relane'], 'set coord_card_lane_stage_ids in that mapping, or'],
        ];
    }

    /** @param  list<string>  $families */
    #[DataProvider('coordCardFixes')]
    public function test_the_fix_for_an_inert_coord_card_leg_names_every_key_it_takes(WritebackMapping $mapping, array $families, string $fix): void
    {
        $warnings = $this->warnings($this->findings($mapping, families: $families));

        $this->assertSame(Severity::Warn, $warnings[0]['severity']);
        $this->assertStringContainsString($fix, (string) $warnings[0]['remedy']);
    }

    // ---- helpers ----

    /**
     * A create-leg coord-card mapping (card#8292), with `move_coord_cards` and the lane model
     * both off so the DL-204 and card#8290 legs add no noise. The merge stage is the same
     * DL-305 witness the lane helper below carries.
     */
    private function createMapping(): WritebackMapping
    {
        return new WritebackMapping(
            boardId: self::BOARD,
            stages: ['merged' => 52],
            createCoordCards: true,
            coordCardStageId: 21,
        );
    }

    /**
     * A lane-model coord-card mapping (card#8290). The merge stage is deliberate: the DL-305
     * `ok` line it produces is the WITNESS that the mapping loop ran to the end, which is
     * what the silence assertions above are measured against.
     *
     * It sets `create_coord_cards`, so every caller enables `coord-card-create` (card#8292)
     * — otherwise the create-family-inert warn would fire on a shape whose subject is the
     * relane family, and each of those assertions would be a count of two things with one
     * subject.
     */
    private function laneMapping(bool $move = true): WritebackMapping
    {
        return new WritebackMapping(
            boardId: self::BOARD,
            stages: ['merged' => 52],
            createCoordCards: true,
            coordCardStageId: 21,
            moveCoordCards: $move,
            coordCardTerminalStageId: $move ? 53 : null,
            coordCardLaneStageIds: ['now' => 40, 'next' => 41, 'later' => 42, 'maybe' => 43],
        );
    }

    /**
     * The findings for a coord-card mapping in the requested population, on an install whose
     * serving agent DOES enable `coord-card-create`.
     *
     * THE FAMILY IS ENABLED DELIBERATELY (card#8292). These mappings set
     * `create_coord_cards`, so without it every run here would also carry the
     * create-family-inert warn and each population assertion would be a count of two things
     * with one subject — the same reason `warnings()` drops the DL-305 `ok` below.
     *
     * @return list<array{severity: Severity, message: string, summary: string, remedy: ?string, detail: ?string}>
     */
    private function populationFindings(string $population, bool $emitting = true): array
    {
        return $this->findings($this->coordMapping($population), emitting: $emitting, families: ['coord-card-create']);
    }

    /**
     * A coord-card mapping in the requested population. `move_coord_cards` stays off so
     * the DL-204 mirror leg (which the golden suite already measures) adds no noise.
     */
    private function coordMapping(string $population): WritebackMapping
    {
        return new WritebackMapping(
            boardId: self::BOARD,
            stages: [],
            createCoordCards: true,
            coordCardStageId: 21,
            issuePopulation: $population,
        );
    }

    private function promoteMapping(int $merged, int $mergedToMain): WritebackMapping
    {
        return new WritebackMapping(
            boardId: self::BOARD,
            stages: ['merged' => $merged, 'merged_to_main' => $mergedToMain],
            promoteOnRelease: true,
        );
    }

    /** @param  list<string>  $populations  one kanban.boards[] entry per value, all on self::BOARD */
    private function coordConfig(array $populations): string
    {
        $path = $this->dir.'/coordination.config.json';
        File::put($path, (string) json_encode(['kanban' => ['boards' => array_map(
            fn (string $p) => ['board_id' => self::BOARD, 'issue_population' => $p],
            $populations,
        )]]));

        return $path;
    }

    // ---- card#7124 review: the github scope SPELLING SPLIT (the dispatcher does not
    // ---- share the writeback's DL-293 canonicalization).

    public function test_a_scope_spelled_differently_from_the_mapping_key_is_reported_not_silently_matched(): void
    {
        // ⛔ THE REGRESSION THIS LEG EXISTS FOR. DL-293 made the writeback match this pair
        // as one repo, which correctly stopped the ORPHANED accusation — and would have
        // left NOTHING in its place, on an install where `SubscriptionRegistry` still
        // matches a subscription by exact spelling, so every delivery is dispatched to
        // nobody. Silence there is strictly worse than the wrong warn it replaced.
        $ctx = new CheckContext;
        $ctx->writeback = new WritebackConfig(7, ['PupFuzz/kanban-board' => $this->mapping()]);
        $ctx->writebackEmittingScopes = ['pupfuzz/kanban-board' => true];
        $this->coverEveryLeg($ctx, 'pupfuzz/kanban-board');
        $ctx->githubScopeSpellings = ['pupfuzz/kanban-board' => ['pupfuzz/kanban-board']];

        $findings = $this->warnings(array_map(
            fn (Finding $f) => ['severity' => $f->severity, 'message' => $f->message, 'summary' => $f->summary, 'remedy' => $f->remedy, 'detail' => $f->detail],
            $this->findingsOf((new WritebackMappingConfigCheck), $ctx),
        ));

        $this->assertCount(1, $findings, 'the split must be REPORTED, never silently matched');
        $this->assertSame(Severity::Warn, $findings[0]['severity']);
        // Both spellings, so the operator can find both lines in both files.
        $this->assertStringContainsString('"PupFuzz/kanban-board"', $findings[0]['message']);
        $this->assertStringContainsString('"pupfuzz/kanban-board"', $findings[0]['message']);
        // And the mechanism, which is the half the ORPHANED warn never carried.
        $this->assertStringContainsString('EXACT spelling', (string) $findings[0]['detail']);
        $this->assertStringStartsWith('spell the agent YAML `scopes:` entry', (string) $findings[0]['remedy']);
        $this->assertStringNotContainsString('ORPHANED', $findings[0]['message']);
    }

    public function test_a_scope_spelled_exactly_as_the_mapping_key_reports_no_split(): void
    {
        // The negative: this leg speaks only for a genuine divergence, which is every
        // install that has not hit it.
        $ctx = new CheckContext;
        $ctx->writeback = new WritebackConfig(7, [self::REPO => $this->mapping()]);
        $ctx->writebackEmittingScopes = [self::REPO => true];
        $this->coverEveryLeg($ctx, self::REPO);
        $ctx->githubScopeSpellings = [self::REPO => [self::REPO, self::REPO]];

        $findings = $this->findingsOf((new WritebackMappingConfigCheck), $ctx);

        // ⚑ This absence finally has the WITNESS the class docblock demands of every
        // absence here, and it is the mention-vs-closure `ok` (card#7348 / DL-305): before
        // it existed this test asserted a totally empty result, which a check that returned
        // at the first line would have satisfied just as well. Now the green line proves the
        // mapping loop ran to the end, and the absence of any warning beside it is evidence.
        $this->assertSame([], $this->warnings(array_map(
            fn (Finding $f) => ['severity' => $f->severity, 'message' => $f->message, 'summary' => $f->summary, 'remedy' => $f->remedy, 'detail' => $f->detail],
            $findings,
        )));
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('moves a card on MERGE only when', $findings[0]->message);
    }

    public function test_an_unsubscribed_mapping_is_orphaned_not_a_spelling_split(): void
    {
        // The two legs answer different questions and must not be confused: no agent at
        // all is ORPHANED, and there is no spelling to name.
        $ctx = new CheckContext;
        $ctx->writeback = new WritebackConfig(7, [self::REPO => $this->mapping()]);

        $messages = array_map(
            fn (Finding $f) => $f->message,
            // The mention-vs-closure `ok` (card#7348 / DL-305) is not this leg's subject.
            array_filter($this->findingsOf((new WritebackMappingConfigCheck), $ctx), fn (Finding $f) => $f->severity !== Severity::Ok),
        );
        $messages = array_values($messages);

        $this->assertCount(1, $messages);
        $this->assertStringContainsString('is ORPHANED', $messages[0]);
        $this->assertStringNotContainsString('SPELLING SPLIT', $messages[0]);
    }

    // ---- card#12050: the ORPHANED question per writeback LEG. The warn and the bare-marker
    // ---- disclosure are measured end to end, through the real probe, in BridgeCommandsTest;
    // ---- the unread-agent limb needs an aborted agent on the scope, which is set up here.

    public function test_an_undriven_leg_is_a_disclosure_not_an_accusation_when_an_agent_on_its_scope_went_unread(): void
    {
        $ctx = new CheckContext;
        $ctx->writeback = new WritebackConfig(7, [self::REPO => $this->mapping()]);
        $ctx->writebackEmittingScopes = [self::REPO => true];
        $ctx->writebackLegScopes = [WritebackLeg::CoordCard->value => [self::REPO => true]];
        $ctx->agentScopeCoverage->recordUnread('pr-mover', [self::REPO]);

        $findings = $this->warnings(array_map(
            fn (Finding $f) => ['severity' => $f->severity, 'message' => $f->message, 'summary' => $f->summary, 'remedy' => $f->remedy, 'detail' => $f->detail],
            $this->findingsOf((new WritebackMappingConfigCheck), $ctx),
        ));

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Unvalidated, $findings[0]['severity']);
        $this->assertStringContainsString('could NOT determine whether the PR → card-move leg of the mapping for '.self::REPO.' is ORPHANED — the classifier of agent pr-mover did not resolve', $findings[0]['summary']);
        $this->assertNull($findings[0]['remedy'], 'the FAIL line it names owns the one fix');
    }

    public function test_the_same_undriven_leg_is_accused_once_every_agent_on_its_scope_was_read(): void
    {
        // The control for the disclosure above: the identical context minus the unread agent.
        $ctx = new CheckContext;
        $ctx->writeback = new WritebackConfig(7, [self::REPO => $this->mapping()]);
        $ctx->writebackEmittingScopes = [self::REPO => true];
        $ctx->writebackLegScopes = [WritebackLeg::CoordCard->value => [self::REPO => true]];

        $findings = $this->warnings(array_map(
            fn (Finding $f) => ['severity' => $f->severity, 'message' => $f->message, 'summary' => $f->summary, 'remedy' => $f->remedy, 'detail' => $f->detail],
            $this->findingsOf((new WritebackMappingConfigCheck), $ctx),
        ));

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Warn, $findings[0]['severity']);
        $this->assertStringContainsString('the PR → card-move leg of the mapping for '.self::REPO.' is ORPHANED — no classifier subscribed to github:'.self::REPO.' drives it', $findings[0]['summary']);
        $this->assertStringStartsWith('subscribe an agent running '.WritebackLeg::PrCardMove->shippedDriver(), (string) $findings[0]['remedy']);
        // The keys have other readers, so the caveat that keeps them has to survive the split.
        $this->assertStringContainsString('the mapping sets stages,', (string) $findings[0]['detail']);
        $this->assertStringContainsString('Keep `stages` / `boards`', (string) $findings[0]['detail']);
    }

    /**
     * card#9850 / DL-404 (r1): the DL-160 both-halves rule holds PER DECLARED BOARD. An added
     * board's `started` move promotes only from that board's OWN set, so an added board with
     * exactly one half is inert exactly as the mapped board would be — and is named by its own
     * `boards.<id>` keys. The mapped board carries both halves, so its own line stays silent:
     * the finding is about board 13, and only board 13.
     *
     * @param  array<string, mixed>  $added
     */
    #[DataProvider('addedBoardHalves')]
    public function test_the_dl160_both_halves_rule_holds_on_each_added_declared_board(array $added, string $summary, string $remedy): void
    {
        File::put($this->dir.'/writeback.json', (string) json_encode(['mappings' => [self::REPO => [
            'board_id' => self::BOARD,
            'stages' => ['started' => 51, 'merged' => 52],
            'started_from_stages' => [50],
            'boards' => ['13' => $added],
        ]]]));

        $warnings = $this->warnings($this->findings(WritebackConfig::load($this->dir)->mappingFor(self::REPO)));

        $this->assertSame([[$summary, $remedy]], array_map(fn (array $f): array => [$f['summary'], $f['remedy']], $warnings));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: string}> */
    public static function addedBoardHalves(): array
    {
        return [
            'started without a promote-from set' => [
                ['started' => 95, 'merged' => 97],
                'writeback: mapping for owner/repo sets boards.13.started but not boards.13.started_from_stages, so the branch-create `started` trigger (DL-160) is silently INERT (never fires)',
                'set boards.13.started_from_stages in that mapping (the trigger needs BOTH), then re-run bridge:check',
            ],
            'a promote-from set without started' => [
                ['merged' => 97, 'started_from_stages' => [94]],
                'writeback: mapping for owner/repo sets boards.13.started_from_stages but not boards.13.started, so the branch-create `started` trigger (DL-160) is silently INERT (never fires)',
                'set boards.13.started in that mapping (the trigger needs BOTH), then re-run bridge:check',
            ],
        ];
    }

    /**
     * card#9850 r3: the DL-195 revive leg is asked of every declared board. A narrowed
     * `reopened` move revives from THAT board's own `closed_unmerged` to THAT board's own
     * `opened`, so an added board mapping one half is inert on exactly the mapped board's
     * terms, and is named by its `boards.<id>` keys. The mapped board carries both halves, so
     * the finding is about board 13 alone.
     *
     * @param  array<string, mixed>  $added
     */
    #[DataProvider('addedBoardReviveHalves')]
    public function test_the_dl195_revive_rule_holds_on_each_added_declared_board(array $added, string $missing): void
    {
        File::put($this->dir.'/writeback.json', (string) json_encode(['mappings' => [self::REPO => [
            'board_id' => self::BOARD,
            'stages' => ['opened' => 50, 'closed_unmerged' => 49, 'merged' => 52],
            'revive_on_reopen' => true,
            'boards' => ['13' => $added],
        ]]]));

        $warnings = $this->warnings($this->findings(WritebackConfig::load($this->dir)->mappingFor(self::REPO)));

        $this->assertSame(
            [[
                "writeback: mapping for owner/repo sets revive_on_reopen but not {$missing}, so Won't-Do-revival (DL-195) is silently INERT",
                "set {$missing} in that mapping, then re-run bridge:check",
                'the revival needs BOTH boards.13.opened (revive-to) and boards.13.closed_unmerged (abandon stage)',
            ]],
            array_map(fn (array $f): array => [$f['summary'], $f['remedy'], $f['detail']], $warnings),
        );
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function addedBoardReviveHalves(): array
    {
        return [
            'an abandon stage with no revive-to stage' => [['closed_unmerged' => 92, 'merged' => 97], 'boards.13.opened'],
            'a revive-to stage with no abandon stage' => [['opened' => 96, 'merged' => 97], 'boards.13.closed_unmerged'],
        ];
    }

    /**
     * An added board that maps NEITHER half takes no part in the close/reopen cycle — a close
     * never moved one of its cards into an abandon stage, so there is nothing a reopen could
     * fail to revive. It stays silent, where the mapped board (whose keys `revive_on_reopen`
     * was written against) keeps its unconditional rule. The DL-305 `ok` is the witness.
     */
    public function test_an_added_board_mapping_neither_revive_half_is_not_accused(): void
    {
        File::put($this->dir.'/writeback.json', (string) json_encode(['mappings' => [self::REPO => [
            'board_id' => self::BOARD,
            'stages' => ['opened' => 50, 'closed_unmerged' => 49, 'merged' => 52],
            'revive_on_reopen' => true,
            'boards' => ['13' => ['merged' => 97]],
        ]]]));

        $findings = $this->findings(WritebackConfig::load($this->dir)->mappingFor(self::REPO));

        $this->assertSame([], $this->warnings($findings));
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('moves a card on MERGE only when', $findings[0]['message']);
    }

    /**
     * card#9850 r3: the DL-305 mention-vs-closure line reads every declared board. A mapping
     * whose OWN stage map carries no merge outcome but whose `boards.13` maps `merged` DOES move
     * cards on merge — onto board 13 — so the line must speak, naming the board-13 key. Before
     * this it read `stages` alone and the check fell through to its "no mapping maps a merge
     * outcome" silence on exactly the coordination shape `boards` exists for.
     */
    public function test_the_dl305_line_names_a_merge_outcome_mapped_only_on_an_added_board(): void
    {
        File::put($this->dir.'/writeback.json', (string) json_encode(['mappings' => [self::REPO => [
            'board_id' => self::BOARD,
            'create_coord_cards' => true,
            'coord_card_stage_id' => 21,
            'boards' => ['13' => ['opened' => 96, 'merged' => 97]],
        ]]]));

        $findings = $this->findings(WritebackConfig::load($this->dir)->mappingFor(self::REPO), families: ['coord-card-create']);

        $this->assertSame([], $this->warnings($findings));
        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Ok, $findings[0]['severity']);
        $this->assertStringContainsString('boards.13.merged (97) is gated', $findings[0]['message']);
        $this->assertStringNotContainsString('stages.merged', $findings[0]['message']);
    }

    public function test_the_dl305_line_names_the_mapped_and_the_added_boards_merge_outcomes_together(): void
    {
        File::put($this->dir.'/writeback.json', (string) json_encode(['mappings' => [self::REPO => [
            'board_id' => self::BOARD,
            'stages' => ['merged' => 52],
            'boards' => ['13' => ['merged' => 97, 'merged_to_main' => 98]],
        ]]]));

        $findings = $this->findings(WritebackConfig::load($this->dir)->mappingFor(self::REPO));

        $this->assertCount(1, $findings);
        $this->assertStringContainsString(
            'stages.merged (52) and boards.13.merged (97) and boards.13.merged_to_main (98) are gated',
            $findings[0]['message'],
        );
    }

    /**
     * An emitter on $scope that drives every writeback leg (card#12050) — what `emitting`
     * meant in this file before the orphan question was asked per leg.
     */
    private function coverEveryLeg(CheckContext $ctx, string $scope): void
    {
        foreach (WritebackLeg::cases() as $leg) {
            $ctx->writebackLegScopes[$leg->value][$scope] = true;
        }
    }

    private function mapping(): WritebackMapping
    {
        return new WritebackMapping(8, ['merged' => 52]);
    }

    /**
     * @param  list<string>  $families  the coord-card families some agent enables on this
     *                                  scope — the three `CheckContext` maps
     *                                  `CheckContext::recordCoordCardFamilies()` fills from
     *                                  `classifier.config.families` (card#8305; the
     *                                  per-agent loop in `CheckCommand::handle()` calls it)
     * @param  ?string  $unreadAgent  an agent whose config never reached those maps, so a
     *                                negative taken from them is not evidence (card#5698)
     * @return list<array{severity: Severity, message: string, summary: string, remedy: ?string, detail: ?string}>
     */
    private function findings(WritebackMapping $mapping, bool $emitting = true, array $families = [], ?string $unreadAgent = null): array
    {
        $ctx = new CheckContext;
        $ctx->writeback = new WritebackConfig(7, [self::REPO => $mapping]);
        if ($emitting) {
            $ctx->writebackEmittingScopes = [self::REPO => true];
            $this->coverEveryLeg($ctx, self::REPO);
        }
        if (in_array('coord-card-create', $families, true)) {
            $ctx->coordCardCreateScopes = [self::REPO => true];
        }
        if (in_array('coord-card-move', $families, true)) {
            $ctx->coordCardMoveScopes = [self::REPO => true];
        }
        if (in_array('coord-card-relane', $families, true)) {
            $ctx->coordCardRelaneScopes = [self::REPO => true];
        }
        if ($unreadAgent !== null) {
            $ctx->agentScopeCoverage->recordUnread($unreadAgent, [self::REPO]);
        }

        return array_map(
            fn (Finding $f) => ['severity' => $f->severity, 'message' => $f->message, 'summary' => $f->summary, 'remedy' => $f->remedy, 'detail' => $f->detail],
            $this->findingsOf((new WritebackMappingConfigCheck), $ctx),
        );
    }

    /**
     * The findings this file is about — every WARNING leg, with the one non-warning leg
     * dropped (card#7348 / DL-305).
     *
     * The mention-vs-closure line is an `ok` that fires for every mapping carrying a merge
     * stage, which is every mapping in this file. It is measured by its own test below;
     * here it would turn each count assertion into a count of two things with one subject.
     * Dropping it by SEVERITY rather than by message text is deliberate: a text match would
     * silently start passing through the day the wording moves, and the property these
     * tests want is *nothing else spoke*, which is exactly "no further warning".
     *
     * @param  list<array{severity: Severity, message: string, summary: string, remedy: ?string, detail: ?string}>  $findings
     * @return list<array{severity: Severity, message: string, summary: string, remedy: ?string, detail: ?string}>
     */
    private function warnings(array $findings): array
    {
        return array_values(array_filter($findings, fn (array $f) => $f['severity'] !== Severity::Ok));
    }

    /** @param  list<array{severity: Severity, message: string, summary: string, remedy: ?string, detail: ?string}>  $findings */
    private function joined(array $findings): string
    {
        return implode("\n", array_column($findings, 'message'));
    }

    private function restoreEnv(string $name, string|false $original): void
    {
        $original === false ? putenv($name) : putenv($name.'='.$original);
    }
}
