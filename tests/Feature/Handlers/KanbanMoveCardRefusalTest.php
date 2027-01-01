<?php

namespace Tests\Feature\Handlers;

use App\Bridge\Exceptions\ConfigException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\KanbanCardStub;
use Tests\Support\KanbanMoveCardTestCase;

/**
 * A delivery that cannot move its card: what is ignored, what is refused, logged and alerted, and what is
 * thrown so that the write is retried.
 */
class KanbanMoveCardRefusalTest extends KanbanMoveCardTestCase
{
    public function test_card_on_wrong_board_is_refused_no_move(): void
    {
        $this->writeWriteback();
        Http::fake(['*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 999, 'workflow_stage_id' => 49]])]);

        $this->handle($this->payload());   // refused (belongs-to-board guard) — no throw, no move

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_a_numeric_string_board_id_naming_the_mapped_board_moves(): void
    {
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => '8', 'workflow_stage_id' => 49]])   // GET
                ->push(['data' => ['id' => 5]]),   // PATCH
        ] + $this->fakePreload());

        $this->handle($this->payload());

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && $r->data() === ['workflow_stage_id' => 52]);
    }

    public function test_a_float_board_id_naming_the_mapped_board_moves(): void
    {
        // A RAW JSON body: `json_encode(8.0)` emits `8`, so an array fixture would reach the handler as an
        // int.
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push('{"data":{"id":5,"board_id":8.0,"workflow_stage_id":49}}')   // GET
                ->push(['data' => ['id' => 5]]),   // PATCH
        ] + $this->fakePreload());

        $this->handle($this->payload());

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && $r->data() === ['workflow_stage_id' => 52]);
    }

    public function test_a_board_id_that_casts_onto_the_mapped_board_but_is_not_numeric_is_refused(): void
    {
        // `'8abc'` is not numeric, but `(int) '8abc' === 8`: without the `is_numeric` check the cast
        // compare would accept a card that is not on the mapped board.
        $this->writeWriteback();
        Http::fake(['*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => '8abc', 'workflow_stage_id' => 49]])]);

        $this->handle($this->payload());

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_payload_board_id_is_ignored_config_is_authoritative(): void
    {
        // The card's real board (8) matches the CONFIG mapping (8), so the move proceeds whatever the
        // payload says.
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'block_reason' => null, 'tags' => []]])
                ->push(['data' => ['id' => 5]]),
        ] + $this->fakePreload());

        $this->handle($this->payload(['board_id' => 999]));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 52]);
    }

    public function test_no_mapping_for_repo_is_noop(): void
    {
        $this->writeWriteback();
        Http::fake();

        $this->handle($this->payload(['repo' => 'other/repo']));

        Http::assertNothingSent();   // never even called the API
    }

    public function test_no_stage_for_outcome_is_noop(): void
    {
        $this->writeWriteback(['merged' => 52]);   // only 'merged' mapped
        Http::fake();

        $this->handle($this->payload(['outcome' => 'closed_unmerged']));

        Http::assertNothingSent();
    }

    public function test_writeback_disabled_is_noop(): void
    {
        // No writeback.json, and no token: a client built before the config is read would throw.
        File::delete($this->dir.'/kanban/writeback-token');
        Http::fake();
        $this->handle($this->payload());
        Http::assertNothingSent();
    }

    public function test_missing_token_throws_for_redelivery(): void
    {
        // For the operator to fix, so it throws: a redelivery succeeds once the token is placed.
        $this->writeWriteback();
        File::delete($this->dir.'/kanban/writeback-token');
        Http::fake();
        $this->expectException(ConfigException::class);
        $this->handle($this->payload());
    }

    public function test_bad_payload_card_id_is_permanent_noop_not_a_throw(): void
    {
        // A classifier bug fails identically on every redelivery, so a throw would only make a 5xx storm.
        $this->writeWriteback();
        Http::fake();

        $this->handle($this->payload(['card_id' => 'not-a-number']));   // no exception

        Http::assertNothingSent();
    }

    public function test_kanban_4xx_on_get_is_permanent_noop(): void
    {
        $this->writeWriteback();
        Http::fake(['*/tasks/5.json' => Http::response(['error' => 'not found'], 404)]);

        $this->handle($this->payload());   // no exception

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_kanban_4xx_on_move_is_permanent_noop(): void
    {
        // For example, the mapped stage is not on the card's board (a config typo).
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'block_reason' => null, 'tags' => []]])   // GET ok
                ->push(['error' => 'invalid stage'], 422),                                      // PATCH 4xx
        ] + $this->fakePreload());

        $this->handle($this->payload());   // no exception

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH');   // move attempted; 4xx swallowed
    }

    public function test_move_4xx_logs_the_server_body_and_drops_the_guessed_cause(): void
    {
        // The log hands over what kanban said instead of asserting a config cause the handler never
        // checked: the status alone cannot tell an authorization refusal from a stage-map typo.
        $this->writeWriteback();
        Log::spy();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'block_reason' => null, 'tags' => []]])   // GET ok
                ->push(['message' => 'you are not authorized to move this card'], 403),         // PATCH 403 authz
        ] + $this->fakePreload());

        $this->handle($this->payload());

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $msg, array $ctx) => str_contains($msg, 'kanban refused the move')
            && ! str_contains($msg, 'check the writeback.json stage')
            && $ctx['status'] === 403
            && $ctx['board'] === 8
            && str_contains($ctx['body'], 'not authorized to move this card'));
    }

    public function test_stamp_4xx_logs_the_server_body_and_drops_the_custom_field_guess(): void
    {
        // The same rule on the stamp. The card is already at the target stage, so only the stamp PATCH
        // fires.
        $this->writeWriteback();
        Log::spy();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52]])   // GET: already at target
                ->push(['message' => 'forbidden: token cannot write custom fields'], 403),      // PATCH stamp 403
        ]);

        $this->handle($this->payload(['stamp_dl' => 'DL-42', 'stamp_pr' => 77]));

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $msg, array $ctx) => str_contains($msg, 'stamp refused by kanban')
            && ! str_contains($msg, 'board likely lacks')
            && $ctx['status'] === 403
            && str_contains($ctx['body'], 'cannot write custom fields'));
    }

    public function test_move_4xx_scrubs_a_credential_echoed_in_the_body(): void
    {
        // A kanban error body that echoes the request could carry the writeback token.
        $this->writeWriteback();
        Log::spy();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'block_reason' => null, 'tags' => []]])
                ->push(['message' => 'denied', 'echo' => ['token' => 'wb-SECRET-TOKEN-abc123']], 403),
        ] + $this->fakePreload());

        $this->handle($this->payload());

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $msg, array $ctx) => str_contains($msg, 'kanban refused the move')
            && ! str_contains($ctx['body'], 'wb-SECRET-TOKEN-abc123')
            && str_contains($ctx['body'], '[REDACTED]'));
    }

    public function test_kanban_5xx_is_transient_and_throws(): void
    {
        $this->writeWriteback();
        Http::fake(['*/tasks/5.json' => Http::response('upstream error', 503)]);

        $this->expectException(RequestException::class);
        $this->handle($this->payload());
    }

    public function test_alert_channel_pushes_one_signal_on_a_warning_branch(): void
    {
        $this->writeWritebackWithAlert();
        Log::spy();
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 999, 'workflow_stage_id' => 49]]),
        ]);

        $this->handle($this->payload());   // card on wrong board → refused

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r)
            && $r['type'] === 'writeback_move_failed'
            && $r['reason'] === 'card_not_on_mapped_board'
            && $r['repo'] === 'owner/repo'
            && $r['outcome'] === 'merged'
            && $r['card_id'] === 5);
        // The push is added to the durable log, never instead of it.
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $msg) => str_contains($msg, 'not on the mapped board'));
    }

    public function test_alert_channel_signals_card_id_branch_with_non_scalar_repo_without_throwing(): void
    {
        // This branch passes on payload values that are not validated yet: an array repo must not throw an
        // "Array to string conversion" out of the handler.
        $this->writeWritebackWithAlert();
        Http::fake([self::ALERT_URL.'*' => Http::response(['ok' => true])]);

        $this->handle(['card_id' => 'nope', 'repo' => ['not' => 'a string'], 'outcome' => 'merged']);

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r)
            && $r['reason'] === 'card_id_not_int'
            && $r['repo'] === ''           // non-string coerced to empty, not a crash
            && $r['card_id'] === null);
    }

    public function test_alert_channel_unset_pushes_nothing(): void
    {
        $this->writeWriteback();   // no alert_channel key
        Http::fake([
            '*://127.0.0.1:*/*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 999, 'workflow_stage_id' => 49]]),
        ]);

        $this->handle($this->payload());

        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '127.0.0.1'));
    }

    public function test_alert_channel_silent_on_an_info_branch(): void
    {
        // The "not tracked" branches (no mapping, no stage) log at info and stay quiet.
        $this->writeWritebackWithAlert(['merged' => 52]);   // only 'merged' mapped
        Http::fake([self::ALERT_URL.'*' => Http::response(['ok' => true])]);

        $this->handle($this->payload(['outcome' => 'closed_unmerged']));   // no stage for outcome (info branch)

        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r));
    }

    public function test_alert_channel_dedups_repeated_identical_signatures(): void
    {
        $this->writeWritebackWithAlert();
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 999, 'workflow_stage_id' => 49]]),
        ]);

        $this->handle($this->payload());
        $this->handle($this->payload());
        $this->handle($this->payload());

        $alertPushes = collect(Http::recorded())->filter(fn ($pair) => $this->isAlertPush($pair[0]))->count();
        $this->assertSame(1, $alertPushes, 'an identical (repo, outcome, reason) must alert exactly once');
    }

    public function test_alert_channel_failure_does_not_throw_out_of_the_handler(): void
    {
        // Best-effort: a card that cannot be moved must not 5xx-storm because the alert failed too.
        $this->writeWritebackWithAlert();
        Http::fake([
            self::ALERT_URL.'*' => Http::response('channel down', 500),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 999, 'workflow_stage_id' => 49]]),
        ]);

        $this->handle($this->payload());   // no exception escapes

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r));   // push WAS attempted
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');   // move still a no-op
    }

    public function test_alert_channel_failed_push_releases_the_dedup_marker_for_a_retry(): void
    {
        // The marker is claimed before the push, so a failed push must release it, or one dropped packet
        // silences the signature forever.
        $this->writeWritebackWithAlert();
        Http::fake([
            self::ALERT_URL.'*' => Http::sequence()
                ->push('channel down', 500)        // first attempt fails
                ->push(['ok' => true], 200),       // second attempt succeeds
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 999, 'workflow_stage_id' => 49]]),
        ]);

        $this->handle($this->payload());
        $this->handle($this->payload());

        $alertPushes = collect(Http::recorded())->filter(fn ($pair) => $this->isAlertPush($pair[0]))->count();
        $this->assertSame(2, $alertPushes, 'a failed first push must re-arm the signature for the next delivery');
    }

    public function test_getcard_404_and_403_produce_distinct_reasons_and_do_not_collapse_the_dedup(): void
    {
        // One shared reason would also DEDUP the two statuses against each other within one (repo,
        // outcome): whichever arrived second would alert zero times. What each status establishes is owned
        // by RefusalContext::readReason().
        $this->writeWritebackWithAlert();
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::sequence()
                ->push(['error' => 'not found'], 404)
                ->push(['message' => 'forbidden'], 403),
        ]);

        $this->handle($this->payload());   // 404
        $this->handle($this->payload());   // 403 — same (repo, outcome), different reason

        $reasons = collect(Http::recorded())
            ->filter(fn ($pair) => $this->isAlertPush($pair[0]))
            ->map(fn ($pair) => $pair[0]['reason'])
            ->values()->all();
        $this->assertSame(['getcard_404_no_such_card', 'getcard_403_token_scope'], $reasons);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');   // both still swallow — no move, no 5xx retry
    }

    public function test_getcard_other_4xx_keeps_the_generic_catchall_reason(): void
    {
        $this->writeWritebackWithAlert();
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::response(['message' => 'unprocessable'], 422),
        ]);

        $this->handle($this->payload());

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r) && $r['reason'] === 'getcard_4xx');
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_getcard_403_withholds_the_card_id_from_the_channel_and_keeps_it_in_the_log(): void
    {
        // Both halves of ONE rule in one test: the channel event must NOT carry the id and the log line
        // MUST. Split, a "fix" that drops the id from both places would pass the half it kept. The id is a
        // literal out of author-controlled text and kanban's id space is GLOBAL across boards, so after a
        // failed READ the channel copy stays empty, whatever the board-scoped check said. The operator
        // needs the id to diagnose, so the log keeps it.
        $this->writeWritebackWithAlert();
        Log::spy();
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/7756.json' => Http::response(['message' => 'forbidden'], 403),
        ]);

        $this->handle($this->payload(['card_id' => 7756]));

        $pushes = collect(Http::recorded())
            ->filter(fn ($pair) => $this->isAlertPush($pair[0]))
            ->map(fn ($pair) => $pair[0]->body())
            ->values()->all();

        $this->assertCount(1, $pushes, 'the 403 arm must still alert — withholding the id is not a reason to go quiet');
        // The RAW body, not one decoded field: the id must not be recoverable from ANY key.
        $this->assertStringNotContainsString('7756', $pushes[0], 'the alert channel carries a card id this bridge could not read');
        $body = json_decode($pushes[0], true);
        // The expected VALUE is null, and `??` could not tell that from a dropped key.
        $this->assertArrayHasKey('card_id', $body, 'the alert body must still CARRY a card_id key, valued null');
        $this->assertNull($body['card_id']);
        $this->assertTrue($body['card_id_withheld'] ?? false, 'a bare null reads as "the arm had no id"; the omission must say it is deliberate');
        $this->assertSame('getcard_403_token_scope', $body['reason']);

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $msg, array $ctx) => ($ctx['card_id'] ?? null) === 7756);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');   // still swallowed — no move, no 5xx retry
    }

    public function test_getcard_403_log_says_the_foreign_card_id_hypothesis_is_excluded_here(): void
    {
        // The board-scoped check runs BEFORE this read and has found the id on the mapped board, so a
        // foreign install's card id is ruled out. A text still offering it would send the operator after a
        // cause this arm cannot have.
        $this->writeWriteback();
        Log::spy();
        Http::fake(['*/tasks/5.json' => Http::response(['message' => 'forbidden'], 403)]);

        $this->handle($this->payload());

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $msg, array $ctx) => str_contains($msg, 'getCard 403')
            && str_contains($msg, 'board-scoped check')
            && str_contains($msg, 'EXCLUDED')
            && ! str_contains($msg, 'cannot tell the two apart')
            && $ctx['status'] === 403
            && $ctx['card_id'] === 5);
    }

    public function test_getcard_404_log_says_no_such_card(): void
    {
        $this->writeWriteback();
        Log::spy();
        Http::fake(['*/tasks/5.json' => Http::response(['error' => 'not found'], 404)]);

        $this->handle($this->payload());

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $msg, array $ctx) => str_contains($msg, 'getCard 404')
            && str_contains($msg, 'no such card')
            && $ctx['status'] === 404
            && $ctx['card_id'] === 5);
    }

    public function test_move_403_alerts_with_the_read_but_not_write_reason(): void
    {
        // A scope-narrowed token READS the card fine and is refused on the PATCH, so the getCard arm stays
        // quiet.
        $this->writeWritebackWithAlert();
        Log::spy();
        Http::fake($this->fakePreload() + [
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'block_reason' => null, 'tags' => []]])   // GET ok — read works
                ->push(['message' => 'this token cannot write board 8'], 403),                  // PATCH refused
        ]);

        $this->handle($this->payload());

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r)
            && $r['type'] === 'writeback_move_failed'
            && $r['reason'] === 'movecard_403_not_writable_by_this_token'
            && $r['repo'] === 'owner/repo'
            && $r['outcome'] === 'merged'
            && $r['card_id'] === 5);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $msg, array $ctx) => str_contains($msg, 'kanban refused the move')
            && $ctx['status'] === 403);
    }

    public function test_move_other_4xx_keeps_the_generic_catchall_reason(): void
    {
        $this->writeWritebackWithAlert();
        Http::fake($this->fakePreload() + [
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'block_reason' => null, 'tags' => []]])
                ->push(['error' => 'invalid stage'], 422),
        ]);

        $this->handle($this->payload());

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r) && $r['reason'] === 'movecard_4xx');
    }

    public function test_move_404_alerts_that_the_card_is_gone(): void
    {
        $this->writeWritebackWithAlert();
        Http::fake($this->fakePreload() + [
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'block_reason' => null, 'tags' => []]])
                ->push(['error' => 'gone'], 404),
        ]);

        $this->handle($this->payload());

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r) && $r['reason'] === 'movecard_404_no_such_card');
    }

    public function test_stamp_4xx_alerts_on_the_self_heal_path(): void
    {
        // The card is already at the target stage, so only the stamp PATCH fires. Refused, it leaves the
        // card without the refs release-promote looks for.
        $this->writeWritebackWithAlert();
        Log::spy();
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52]])   // already at target
                ->push(['message' => 'unknown field dl_number'], 422),                          // stamp refused
        ]);

        $this->handle($this->payload(['stamp_dl' => 'DL-42', 'stamp_pr' => 77]));

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r)
            && $r['reason'] === 'stamp_4xx'
            && $r['outcome'] === 'merged'
            && $r['card_id'] === 5);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $msg) => str_contains($msg, 'stamp refused by kanban'));
    }

    public function test_the_move_and_stamp_arms_do_not_dedup_each_other(): void
    {
        // Both arms refuse with the SAME status inside one (repo, outcome). Without the verb in the reason
        // they would share one dedup marker, and whichever arrived second would alert zero times.
        $this->writeWritebackWithAlert();
        Http::fake($this->fakePreload() + [
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'block_reason' => null, 'tags' => []]])   // event 1 GET
                ->push(['message' => 'denied'], 403)                                            // event 1 move PATCH
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52]])   // event 2 GET (already there)
                ->push(['message' => 'denied'], 403),                                           // event 2 stamp PATCH
        ]);

        $this->handle($this->payload());
        $this->handle($this->payload(['stamp_dl' => 'DL-42']));

        $reasons = collect(Http::recorded())
            ->filter(fn ($pair) => $this->isAlertPush($pair[0]))
            ->map(fn ($pair) => $pair[0]['reason'])
            ->values()->all();
        $this->assertSame(
            ['movecard_403_not_writable_by_this_token', 'stamp_403_not_writable_by_this_token'],
            $reasons,
        );
    }

    public function test_move_4xx_durable_log_still_fires_with_no_alert_channel(): void
    {
        $this->writeWriteback();   // no alert_channel key
        Log::spy();
        Http::fake($this->fakePreload() + [
            '*://127.0.0.1:*/*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'block_reason' => null, 'tags' => []]])
                ->push(['message' => 'denied'], 403),
        ]);

        $this->handle($this->payload());

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $msg) => str_contains($msg, 'kanban refused the move'));
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '127.0.0.1'));
    }

    public function test_move_5xx_still_throws_and_never_alerts(): void
    {
        $this->writeWritebackWithAlert();
        Http::fake($this->fakePreload() + [
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'block_reason' => null, 'tags' => []]])
                ->push('upstream error', 503),
        ]);

        try {
            $this->handle($this->payload());
            $this->fail('a 5xx on the move PATCH must propagate for redelivery');
        } catch (RequestException) {
            // expected
        }
        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r));
    }

    public function test_a_rate_limited_move_throws_to_the_owed_write_queue_leaves_the_card_and_never_alerts(): void
    {
        // A kanban 429 is a rate limit, not a refusal: the handler THROWS it. What happens to the throw is
        // the owed-write queue's, pinned in OwedWriteDispatchTest and OwedWriteQueueTest.
        $this->writeAllOutcomesWithAlert();
        $stub = $this->stubCard5([]);
        $stub->rateLimitedPatches = 1;

        try {
            $this->handle($this->payload(['outcome' => 'merged']));
            $this->fail('a 429 on the move PATCH must reach the owed-write queue');
        } catch (RequestException $e) {
            $this->assertSame(429, $e->response->status());
        }

        $this->assertSame(50, $stub->cards[5]['workflow_stage_id']);
        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r));
    }

    public function test_a_retry_after_a_rate_limited_move_lands_the_move_exactly_once(): void
    {
        $this->writeAllOutcomesWithAlert();
        $stub = $this->stubCard5([]);
        $stub->rateLimitedPatches = 1;

        try {
            $this->handle($this->payload(['outcome' => 'merged']));
            $this->fail('the rate-limited first attempt must throw');
        } catch (RequestException) {
            // expected — the owed-write queue holds the write and retries it
        }
        $this->handle($this->payload(['outcome' => 'merged']));   // the retry
        $this->handle($this->payload(['outcome' => 'merged']));   // and a second, late one

        $this->assertSame(52, $stub->cards[5]['workflow_stage_id']);
        $this->assertSame([['workflow_stage_id' => 52]], $stub->appliedPatchesTo(5), 'one applied move, whatever was retried');
        $this->assertSame([['workflow_stage_id' => 52], ['workflow_stage_id' => 52]], $stub->patchesTo(5), 'the refused attempt and the one that landed');
        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r));
    }

    public function test_a_move_rate_limited_on_every_attempt_is_never_swallowed_as_a_refusal(): void
    {
        // The bound on the attempts, and the give-up alert when it is spent, are the owed-write queue's.
        $this->writeAllOutcomesWithAlert();
        $stub = $this->stubCard5([]);
        $stub->rateLimitedPatches = PHP_INT_MAX;

        $deliveries = 0;
        $thrown = 0;
        while ($deliveries++ < 5) {
            try {
                $this->handle($this->payload(['outcome' => 'merged']));
            } catch (RequestException $e) {
                $this->assertSame(429, $e->response->status());
                $thrown++;
            }
        }

        $this->assertSame($deliveries - 1, $thrown);
        $this->assertSame([], $stub->appliedPatchesTo(5));
        $this->assertSame(50, $stub->cards[5]['workflow_stage_id']);
        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r));
    }

    public function test_a_stamp_rate_limited_after_the_move_landed_is_restamped_by_the_retry_without_a_second_move(): void
    {
        $this->writeAllOutcomesWithAlert();
        $stub = $this->stubCard5(['payload' => ['origin' => 'preemptive']]);
        $stub->afterWrite = static function (KanbanCardStub $s, int $id, array $data): void {
            if (isset($data['workflow_stage_id'])) {
                $s->rateLimitedPatches = 1;   // the next write — the stamp — is throttled
            }
        };

        try {
            $this->handle($this->payload(['outcome' => 'merged', 'stamp_dl' => 'DL-42']));
            $this->fail('a 429 on the stamp must reach the owed-write queue');
        } catch (RequestException $e) {
            $this->assertSame(429, $e->response->status());
        }
        $stub->afterWrite = null;
        $this->handle($this->payload(['outcome' => 'merged', 'stamp_dl' => 'DL-42']));

        $applied = $stub->appliedPatchesTo(5);
        $this->assertCount(1, array_filter($applied, static fn (array $p): bool => isset($p['workflow_stage_id'])), 'the move is applied once');
        $this->assertNotSame([], array_filter($applied, static fn (array $p): bool => isset($p['payload'])), 'the retry landed the stamp');
    }
}
