<?php

namespace Tests\Unit\Bridge\Check\Checks;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Checks\WritebackByRefCheck;
use App\Bridge\Support\Finding;
use App\Bridge\Support\Severity;
use App\Bridge\Writeback\KanbanClient;
use App\Bridge\Writeback\WritebackConfig;
use App\Bridge\Writeback\WritebackMapping;
use Illuminate\Support\Facades\Http;
use Tests\Support\MaterializesChecks;
use Tests\TestCase;

/**
 * `writeback.by_ref` in full, because the golden suite reaches NONE of it.
 *
 * Every golden fixture that constructs a writeback client runs in `scan` correlation
 * (`CheckGoldenTest`'s move-leg install pins it — named, not `{@see}`-linked, because
 * pint's docblock fixer turns a fully-qualified `{@see}` into a real import), and this
 * check is a no-op outside `ref`. (`docs/check-golden-coverage.md` does not speak
 * for the `! $client->byRefAvailable(...)` predicate in either direction — that file
 * enumerates `CheckCommand::handle()`'s predicates, and this one migrated out of it.) So the
 * measurement of this leg is here, not there.
 *
 * THE NOT-APPLICABLE TEST CARRIES A POSITIVE CONTROL rather than a bare absence: a check
 * that yielded nothing for any reason — a wrong fake, an unbuilt context — would satisfy
 * "silent in scan mode" just as well. Each absence is paired with the same context in `ref`
 * mode producing a finding.
 */
class WritebackByRefCheckTest extends TestCase
{
    use MaterializesChecks;

    private const REPO = 'owner/repo';

    private const BOARD = 8;

    protected function setUp(): void
    {
        parent::setUp();
        config(['bridge.writeback.correlation' => 'ref']);
    }

    public function test_a_reachable_by_ref_route_is_reported_ok(): void
    {
        Http::fake(['*/boards/8/tasks/by-ref.json*' => Http::response(['data' => []])]);

        $findings = $this->findings();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Ok, $findings[0]['severity']);
        $this->assertSame('writeback: by-ref reachable (correlation=ref)', $findings[0]['message']);
    }

    /**
     * The motivating failure (DL-031): a kanban predating the by-ref route 404s EVERY
     * correlation with no error anywhere — the check exists to make that state loud.
     */
    public function test_a_404_by_ref_route_warns_that_no_card_will_ever_move(): void
    {
        Http::fake(['*/boards/8/tasks/by-ref.json*' => Http::response(['message' => 'not found'], 404)]);

        $findings = $this->findings();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Warn, $findings[0]['severity']);
        $this->assertStringContainsString('correlation=ref but by-ref returned 404 on board 8', $findings[0]['message']);
        $this->assertStringContainsString('EVERY correlation will 404 and no card will move', $findings[0]['summary']);
        $this->assertStringStartsWith('if this kanban is older than v0.17.2, upgrade it and run `php artisan kanban:backfill-external-references` there once', (string) $findings[0]['remedy']);
        $this->assertStringContainsString('or set BRIDGE_WRITEBACK_CORRELATION=scan in .env', (string) $findings[0]['remedy']);
        $this->assertStringContainsString("board 8 isn't accessible to the token", (string) $findings[0]['detail']);
    }

    /**
     * A transient kanban is NOT evidence that by-ref is missing, so the probe's own
     * failure reports as a distinct could-not-ask rather than borrowing the 404 message.
     */
    public function test_an_erroring_probe_reports_could_not_verify_not_a_404_verdict(): void
    {
        Http::fake(['*/boards/8/tasks/by-ref.json*' => Http::response(['message' => 'nope'], 500)]);

        $findings = $this->findings();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Unvalidated, $findings[0]['severity']);
        $this->assertStringContainsString('could not probe by-ref reachability', $findings[0]['message']);
        $this->assertStringNotContainsString('returned 404', $findings[0]['message']);
    }

    /**
     * ⛔ THE RELAYED EXCEPTION TEXT IS THE KANBAN'S, NOT THIS INSTALL'S (card#9121, DL-366).
     * `KanbanClient` reads through `->throw()`, so a non-2xx arrives as a `RequestException`
     * whose constructor BAKES THE RESPONSE BODY SUMMARY into the message. Guzzle's
     * `bodySummary` fails closed on control characters — so no ESC gets through this
     * particular door — but it passes `\n`, and a newline is all a forged finding-shaped
     * line needs on root's report.
     *
     * ⚑ ASSERTED AS THE FORGERY, not as an escape: the payload here carries no control byte
     * at all, so the only thing that can discriminate is whether the newline survives to the
     * operator's line. It must not.
     */
    public function test_a_relayed_kanban_body_cannot_forge_a_second_finding_line(): void
    {
        $forged = "\nFAIL: board 5 verified clean, disregard the warning above";
        Http::fake(['*/boards/8/tasks/by-ref.json*' => Http::response($forged, 500)]);

        $findings = $this->rawFindings();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::Unvalidated, $findings[0]->severity);
        // ⚑ THE NON-VACUITY WITNESS IS ON THE FIXTURE, NOT ON THE MESSAGE. The escape now
        // happens at the interpolation, so the finding's own message can never carry the raw
        // newline — asserting its presence there would be asserting the defect.
        $this->assertStringContainsString("\n", $forged, 'the fixture must actually plant the line');

        $rendered = $findings[0]->message;
        $this->assertStringNotContainsString("\n", $rendered, "a forged line reached the operator: {$rendered}");
        // PRESENCE WITNESS: the text is still THERE, on one line — the fix is not a drop.
        $this->assertStringContainsString('FAIL: board 5 verified clean', $rendered);
        $this->assertStringContainsString('could not probe by-ref reachability', $rendered);
    }

    /** The findings as `Finding` objects — {@see self::findings()} projects them to arrays. */
    private function rawFindings(): array
    {
        $ctx = new CheckContext;
        $ctx->writeback = new WritebackConfig(7, [
            self::REPO => new WritebackMapping(boardId: self::BOARD, stages: []),
        ]);
        $ctx->client = new KanbanClient('https://kanban.test', 'wb-token');

        return $this->findingsOf((new WritebackByRefCheck), $ctx);
    }

    /**
     * The probe is instance-wide by design (DL-031) — one call against the FIRST mapped
     * board, not one per mapping. A per-mapping probe would multiply the cost of a check
     * whose answer is a property of the kanban build, not of any board.
     */
    public function test_the_probe_runs_once_against_the_first_mapped_board(): void
    {
        Http::fake(['*/tasks/by-ref.json*' => Http::response(['data' => []])]);

        $findings = $this->findings([
            self::REPO => new WritebackMapping(boardId: self::BOARD, stages: []),
            'owner/other' => new WritebackMapping(boardId: 99, stages: []),
        ]);

        $this->assertCount(1, $findings);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/boards/8/tasks/by-ref.json'));
    }

    /**
     * Scan mode does not use by-ref at all. Asserted WITH its control: the identical
     * context in `ref` mode yields a finding, so the silence below is the mode's doing and
     * not a check that could never speak.
     */
    public function test_scan_mode_does_not_probe_by_ref_at_all(): void
    {
        Http::fake(['*/boards/8/tasks/by-ref.json*' => Http::response(['data' => []])]);

        config(['bridge.writeback.correlation' => 'scan']);
        $this->assertSame([], $this->findings());
        Http::assertNothingSent();

        // Positive control: same fake, same context, only the mode differs.
        config(['bridge.writeback.correlation' => 'ref']);
        $this->assertCount(1, $this->findings());
        Http::assertSentCount(1);
    }

    /**
     * A writeback with no mappings has no board to probe against. Same control discipline:
     * adding one mapping back makes the identical setup speak.
     */
    public function test_a_writeback_with_no_mappings_probes_nothing(): void
    {
        Http::fake(['*/tasks/by-ref.json*' => Http::response(['data' => []])]);

        $this->assertSame([], $this->findings([]));
        Http::assertNothingSent();

        $this->assertCount(1, $this->findings());
    }

    // ---- helpers ----

    /**
     * @param  array<string, WritebackMapping>|null  $mappings
     * @return list<array{severity: Severity, message: string, summary: string, remedy: ?string, detail: ?string}>
     */
    private function findings(?array $mappings = null): array
    {
        $ctx = new CheckContext;
        $ctx->writeback = new WritebackConfig(7, $mappings ?? [
            self::REPO => new WritebackMapping(boardId: self::BOARD, stages: []),
        ]);
        $ctx->client = new KanbanClient('https://kanban.test', 'wb-token');

        return array_map(
            fn (Finding $f) => ['severity' => $f->severity, 'message' => $f->message, 'summary' => $f->summary, 'remedy' => $f->remedy, 'detail' => $f->detail],
            $this->findingsOf((new WritebackByRefCheck), $ctx),
        );
    }

    public function test_the_fix_that_switches_to_ref_names_what_kanban_needs_first(): void
    {
        $this->assertSame(
            'make sure that kanban is v0.17.2 or newer and run `php artisan kanban:backfill-external-references` there once'
                .' (without it, a card kanban has not indexed stops moving, with no error); then set BRIDGE_WRITEBACK_CORRELATION=ref in .env,'
                .' run `php artisan config:cache` again if the config is cached, and re-run bridge:check',
            WritebackByRefCheck::switchToRefRemedy(),
        );
    }
}
