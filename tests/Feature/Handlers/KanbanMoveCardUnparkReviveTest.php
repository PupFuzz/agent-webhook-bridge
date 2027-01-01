<?php

namespace Tests\Feature\Handlers;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\KanbanMoveCardTestCase;

/**
 * The two moves that override a hold: `started` out of an unpark stage, and `reopened` out of the abandon
 * stage. Each alerts when it may have overridden a human's hold.
 */
class KanbanMoveCardUnparkReviveTest extends KanbanMoveCardTestCase
{
    /**
     * The card at the unpark stage (51). Not a sequence, so it serves repeated deliveries: every GET
     * answers stage 51.
     *
     * @param  array<string, mixed>  $cardData  extra card fields (block_reason / tags)
     */
    private function fakeUnparkCard(array $cardData = [], bool $withAlert = true): void
    {
        $fakes = [
            '*/tasks/5.json' => Http::response(['data' => array_merge(
                ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 51], $cardData
            )]),
        ];
        if ($withAlert) {
            $fakes = [self::ALERT_URL.'*' => Http::response(['ok' => true])] + $fakes;
        }
        Http::fake($fakes);
    }

    private function unparkExtra(array $holdMarkerTags = [], array $over = []): array
    {
        return array_merge([
            'started_from_stages' => [46, 47],
            'unpark_from_stages' => [51],
            'hold_marker_tags' => $holdMarkerTags,
        ], $over);
    }

    /**
     * The OVERRIDE alerts only. An unpark or revival of a card with no owner also raises the ownerless
     * alert, and counting it would measure the fixture's missing owner.
     */
    private function alertPushCount(): int
    {
        return collect(Http::recorded())->filter(fn ($pair) => $this->isAlertPush($pair[0])
            && $pair[0]['type'] !== 'writeback_moved_without_owner')->count();
    }

    public function test_unpark_moves_a_no_automove_pinned_card_and_alerts(): void
    {
        // Out of an unpark stage a pin is overridden, and the override alerts.
        $this->writeWritebackWithAlert(['started' => 49], $this->unparkExtra());
        Log::spy();
        $this->fakeUnparkCard(['tags' => ['triaged', 'no-automove']]);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 49]);
        Http::assertSent(fn (Request $r) => $this->isAlertPush($r)
            && $r['type'] === 'writeback_auto_unparked'
            && $r['reason'] === 'auto_unparked'
            && $r['repo'] === 'owner/repo'
            && $r['card_id'] === 5
            && $r['from_stage'] === 51);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $msg, array $ctx) => str_contains($msg, 'auto-unparked') && $ctx['hold_signal'] === 'no_automove');
    }

    public function test_unpark_moves_a_human_block_reason_card_and_alerts(): void
    {
        // A block_reason other than the draft sentinel ALWAYS alerts, even with hold_marker_tags
        // configured.
        $this->writeWritebackWithAlert(['started' => 49], $this->unparkExtra(['gate']));
        Log::spy();
        $this->fakeUnparkCard(['block_reason' => 'waiting on upstream']);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 49]);
        $this->assertSame(1, $this->alertPushCount());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $msg, array $ctx) => str_contains($msg, 'auto-unparked') && $ctx['hold_signal'] === 'block_reason');
    }

    public function test_unpark_moves_a_configured_hold_tag_card_and_alerts(): void
    {
        $this->writeWritebackWithAlert(['started' => 49], $this->unparkExtra(['gate']));
        Log::spy();
        $this->fakeUnparkCard(['tags' => ['gate']]);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH');
        $this->assertSame(1, $this->alertPushCount());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $msg, array $ctx) => str_contains($msg, 'auto-unparked') && $ctx['hold_signal'] === 'hold_tag');
    }

    public function test_unpark_draft_only_card_moves_without_alerting_hold_tags_configured(): void
    {
        // The draft sentinel alone is an automated park, not a human hold.
        $this->writeWritebackWithAlert(['started' => 49], $this->unparkExtra(['gate']));
        $this->fakeUnparkCard(['block_reason' => 'PR is in draft']);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH');
        $this->assertSame(0, $this->alertPushCount());
    }

    public function test_unpark_draft_only_card_moves_without_alerting_no_hold_tags(): void
    {
        $this->writeWritebackWithAlert(['started' => 49], $this->unparkExtra());
        $this->fakeUnparkCard(['block_reason' => 'PR is in draft']);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH');
        $this->assertSame(0, $this->alertPushCount());
    }

    public function test_unpark_bare_park_alerts_failsafe_when_no_hold_tags_configured(): void
    {
        // No recognized signal and no configured marker: a hold cannot be told from a park, and an extra
        // alert beats a miss.
        $this->writeWritebackWithAlert(['started' => 49], $this->unparkExtra());
        Log::spy();
        $this->fakeUnparkCard(['tags' => ['triaged']]);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH');
        $this->assertSame(1, $this->alertPushCount());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $msg, array $ctx) => str_contains($msg, 'auto-unparked') && $ctx['hold_signal'] === 'failsafe');
    }

    public function test_unpark_bare_park_stays_quiet_when_hold_tags_configured(): void
    {
        // The operator declared their marker, so a card without it is trusted.
        $this->writeWritebackWithAlert(['started' => 49], $this->unparkExtra(['gate']));
        $this->fakeUnparkCard(['tags' => ['triaged']]);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH');
        $this->assertSame(0, $this->alertPushCount());
    }

    public function test_started_pinned_card_in_a_started_from_stage_still_refused_dl178(): void
    {
        // The override is scoped to the unpark stages.
        $this->writeWritebackWithAlert(['started' => 49], [
            'started_from_stages' => [46, 47, 51],
            'unpark_from_stages' => [52],   // disjoint; the card at 51 is NOT an unpark stage
        ]);
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 51, 'block_reason' => 'parked']]),
        ]);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        Http::assertSent(fn (Request $r) => $this->isAlertPush($r) && $r['reason'] === 'pinned_no_automove');
        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r) && $r['type'] === 'writeback_auto_unparked');
    }

    public function test_unpark_alert_not_sent_when_the_move_4xx_noops(): void
    {
        // The alert is emitted only AFTER a confirmed move.
        $this->writeWritebackWithAlert(['started' => 49], $this->unparkExtra());
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 51, 'tags' => ['no-automove']]])   // GET
                ->push(['error' => 'invalid stage'], 422),                                                                // PATCH 4xx
        ]);

        $this->handle($this->payload(['outcome' => 'started']));   // no throw

        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r) && $r['type'] === 'writeback_auto_unparked');
    }

    public function test_unpark_durable_log_fires_even_with_no_alert_channel(): void
    {
        $this->writeWriteback(['started' => 49], $this->unparkExtra());   // NO alert_channel
        Log::spy();
        $this->fakeUnparkCard(['tags' => ['no-automove']], withAlert: false);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH');
        Log::shouldHaveReceived('warning')->withArgs(fn (string $msg, array $ctx) => str_contains($msg, 'auto-unparked') && $ctx['hold_signal'] === 'no_automove');
    }

    public function test_unpark_durable_log_fires_even_when_the_alert_push_is_down(): void
    {
        $this->writeWritebackWithAlert(['started' => 49], $this->unparkExtra());
        Log::spy();
        Http::fake([
            self::ALERT_URL.'*' => Http::response('channel down', 500),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 51, 'tags' => ['no-automove']]]),
        ]);

        $this->handle($this->payload(['outcome' => 'started']));   // no throw

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r));   // push attempted
        Log::shouldHaveReceived('warning')->withArgs(fn (string $msg, array $ctx) => str_contains($msg, 'auto-unparked'));
    }

    public function test_reparked_card_re_alerts_on_a_second_unpark_no_dedup(): void
    {
        // A human re-parks the card and a fresh branch fires `started` again.
        $this->writeWritebackWithAlert(['started' => 49], $this->unparkExtra());
        $this->fakeUnparkCard(['tags' => ['no-automove']]);   // non-sequence: every GET returns stage 51

        $this->handle($this->payload(['outcome' => 'started']));
        $this->handle($this->payload(['outcome' => 'started']));

        $this->assertSame(2, $this->alertPushCount());   // one per successful unpark, no dedup
    }

    public function test_redelivery_while_already_in_progress_does_not_re_alert(): void
    {
        $this->writeWritebackWithAlert(['started' => 49], $this->unparkExtra());
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'tags' => ['no-automove']]]),   // already at target 49
        ]);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && isset($r['workflow_stage_id']));   // no move
        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r));   // no alert
    }

    public function test_notify_unpark_pushes_once_per_distinct_card_no_dedup(): void
    {
        $this->writeWritebackWithAlert(['started' => 49], $this->unparkExtra());
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 51, 'tags' => ['no-automove']]]),
            '*/tasks/6.json' => Http::response(['data' => ['id' => 6, 'board_id' => 8, 'workflow_stage_id' => 51, 'tags' => ['no-automove']]]),
        ]);

        $this->handle($this->payload(['card_id' => 5, 'outcome' => 'started']));
        $this->handle($this->payload(['card_id' => 6, 'outcome' => 'started']));

        $pushes = collect(Http::recorded())
            ->filter(fn ($pair) => $this->isAlertPush($pair[0]) && $pair[0]['type'] === 'writeback_auto_unparked')
            ->map(fn ($pair) => $pair[0]['card_id'])
            ->sort()->values()->all();
        $this->assertSame([5, 6], $pushes);
    }

    public function test_reopened_revives_a_card_from_the_abandon_stage(): void
    {
        // A backward move, which the no-regression guard refuses for every other `reopened`.
        $this->writeReviveConfig();
        $this->fakeReviveStageOrderAndCard(77);

        $this->handle($this->payload(['outcome' => 'reopened']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 50]);
    }

    public function test_reopened_on_a_non_abandoned_card_is_forward_only_like_opened(): void
    {
        $this->writeReviveConfig();
        $this->fakeReviveStageOrderAndCard(49);

        $this->handle($this->payload(['outcome' => 'reopened']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 50]);
    }

    public function test_reopened_does_not_revive_a_terminal_card(): void
    {
        // Released (53) is not the abandon stage, so a stale reopen is a backward move.
        $this->writeReviveConfig();
        $this->fakeReviveStageOrderAndCard(53);

        $this->handle($this->payload(['outcome' => 'reopened']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_reopened_redelivery_after_revival_no_double_move(): void
    {
        $this->writeReviveConfig();
        $this->fakeReviveStageOrderAndCard(50);   // already revived

        $this->handle($this->payload(['outcome' => 'reopened']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_reopened_pinned_card_is_revived_and_alerts(): void
    {
        // A revival overrides a pin, as an unpark does, and alerts.
        $this->writeReviveConfig(withAlert: true);
        Log::spy();
        $this->fakeReviveStageOrderAndCard(77, ['tags' => ['no-automove']], withAlert: true);

        $this->handle($this->payload(['outcome' => 'reopened']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 50]);
        Http::assertSent(fn (Request $r) => $this->isAlertPush($r)
            && $r['type'] === 'writeback_revived_on_reopen'
            && $r['reason'] === 'revived_on_reopen'
            && $r['repo'] === 'owner/repo'
            && $r['card_id'] === 5
            && $r['from_stage'] === 77);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $msg, array $ctx) => str_contains($msg, 'revived a card') && $ctx['hold_signal'] === 'no_automove');
    }

    public function test_reopened_bare_park_alerts_failsafe_when_no_hold_tags(): void
    {
        // The same fail-safe as the unpark's.
        $this->writeReviveConfig(withAlert: true);
        Log::spy();
        $this->fakeReviveStageOrderAndCard(77, ['tags' => ['triaged']], withAlert: true);

        $this->handle($this->payload(['outcome' => 'reopened']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH');
        $this->assertSame(1, $this->alertPushCount());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $msg, array $ctx) => str_contains($msg, 'revived a card') && $ctx['hold_signal'] === 'failsafe');
    }

    public function test_reopened_bare_park_stays_quiet_when_hold_tags_configured(): void
    {
        $this->writeReviveConfig(['gate'], withAlert: true);
        $this->fakeReviveStageOrderAndCard(77, ['tags' => ['triaged']], withAlert: true);

        $this->handle($this->payload(['outcome' => 'reopened']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH');
        $this->assertSame(0, $this->alertPushCount());
    }

    public function test_reopened_forward_move_does_not_alert(): void
    {
        $this->writeReviveConfig(withAlert: true);
        $this->fakeReviveStageOrderAndCard(49, [], withAlert: true);

        $this->handle($this->payload(['outcome' => 'reopened']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH');
        $this->assertSame(0, $this->alertPushCount());
    }
}
