<?php

namespace Tests\Feature\Handlers;

use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\KanbanMoveCardTestCase;

/**
 * Which card an event is about, and what it leaves on that card: whether the token that named it is
 * corroborated, the move itself, the correlation refs it stamps, the note for a ref it had to drop, and the
 * alert for a started card with no owner. Pins, the no-regression guard, refusals, unpark and revival,
 * terminal moves and program parents each have their own `KanbanMoveCard*Test` beside this one.
 */
class KanbanMoveCardHandlerTest extends KanbanMoveCardTestCase
{
    public function test_happy_path_moves_card_to_mapped_stage(): void
    {
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'block_reason' => null, 'tags' => []]])   // GET
                ->push(['data' => ['id' => 5]]),   // PATCH
        ] + $this->fakePreload());

        // No `card_token_near_miss` flag, which makes this the near-miss gate's negative
        // control: a refusal that ignored the flag would leave no PATCH here.
        $this->handle($this->payload());

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && str_contains($r->url(), '/tasks/5.json')
            && $r->data() === ['workflow_stage_id' => 52]
            && $r->hasHeader('Authorization', 'Bearer wb-token'));
        // The no-regression guard fails open when this read fails, so without this assertion the
        // move above could be one the guard never weighed.
        Http::assertSent(fn (Request $r) => $r->method() === 'GET'
            && str_contains($r->url(), '/boards/8/preload.json'));
    }

    public function test_already_in_target_stage_is_idempotent_noop(): void
    {
        $this->writeWriteback();
        Http::fake(['*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52]])]);

        $this->handle($this->payload());

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');   // no move
    }

    public function test_uncorroborated_title_only_token_is_refused_when_the_card_tracks_another_pr(): void
    {
        // The case the gate exists for: a PR title cites card 5 while its branch names no card. Card 5
        // passes every board guard and already answers to PR 900, so the title was citing somebody else's
        // work.
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5/comments.json' => Http::response(['data' => ['id' => 9]], 201),   // card note
            '*/tasks/5.json' => Http::response(['data' => [
                'id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => ['pr_number' => 900],
            ]]),
        ]);
        Log::spy();

        $this->handle($this->payload(['card_token_uncorroborated' => true, 'stamp_pr' => 148]));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg) => str_contains((string) $msg, 'REFUSED')
            && str_contains((string) $msg, 'only in the PR title'))->once();
    }

    public function test_uncorroborated_title_only_token_moves_when_the_card_tracks_no_pr(): void
    {
        // A legitimate title-only PR: the card carries no pr_number, so nothing contradicts the title's
        // claim.
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => []]])
                ->push(['data' => ['id' => 5]])
                ->push(['data' => ['id' => 5]]),
        ] + $this->fakePreload());

        $this->handle($this->payload(['card_token_uncorroborated' => true, 'stamp_pr' => 148]));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && $r->data() === ['workflow_stage_id' => 52]);
    }

    public function test_uncorroborated_title_only_token_moves_when_the_card_already_tracks_this_pr(): void
    {
        // A later action on the same PR, or a redelivery: the card's own pr_url is this PR, which
        // corroborates the title. The numeric-string pr_number is what a JSON round-trip through the
        // durable inbox produces.
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => ['pr_number' => '148', 'pr_url' => 'https://github.com/owner/repo/pull/148']]])
                ->push(['data' => ['id' => 5]]),
        ] + $this->fakePreload());

        $this->handle($this->payload(['card_token_uncorroborated' => true, 'stamp_pr' => 148]));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && $r->data() === ['workflow_stage_id' => 52]);
    }

    public function test_uncorroborated_refusal_also_suppresses_the_already_in_stage_self_heal_stamp(): void
    {
        // The gate sits BEFORE the already-in-stage branch: that branch still STAMPS correlation refs, so a
        // refused move that reached it would write this PR's refs onto a card it has no authority over. The
        // card has no dl_number and the payload offers one, so the self-heal has something to write if it
        // is reached; without that this test could not fail.
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5/comments.json' => Http::response(['data' => ['id' => 9]], 201),   // card note
            '*/tasks/5.json' => Http::response(['data' => [
                'id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['pr_number' => 900],
            ]]),
        ]);

        $this->handle($this->payload(['card_token_uncorroborated' => true, 'stamp_pr' => 148, 'stamp_dl' => 'DL-77']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_a_corroborated_token_moves_a_card_that_tracks_another_pr(): void
    {
        // The gate is scoped to the flag: a branch-corroborated token on a card that tracks another PR is a
        // normal second PR against one card and must keep moving.
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5/comments.json' => Http::response(['data' => ['id' => 9]], 201),   // card note
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => ['pr_number' => 900]]])
                ->push(['data' => ['id' => 5]]),
        ] + $this->fakePreload());

        $this->handle($this->payload(['stamp_pr' => 148]));   // no uncorroborated flag

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && $r->data() === ['workflow_stage_id' => 52]);
    }

    public function test_uncorroborated_title_only_token_is_refused_when_the_event_carries_no_pr_number(): void
    {
        // Fail-closed: an event with no PR number corroborates nothing, so a card that tracks a PR is not
        // moved on the title's word alone.
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5/comments.json' => Http::response(['data' => ['id' => 9]], 201),   // card note
            '*/tasks/5.json' => Http::response(['data' => [
                'id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => ['pr_number' => 900],
            ]]),
        ]);

        $this->handle($this->payload(['card_token_uncorroborated' => true]));   // no stamp_pr

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        // The event carrying none IS the reason, so the note must not report `null` as a value.
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && str_contains($r->url(), '/tasks/5/comments.json')
            && str_contains((string) $r['content'], 'pr_number=none')
            && str_contains((string) $r['content'], 'carrying no pull-request number'));
    }

    public function test_uncorroborated_title_only_token_is_refused_when_the_cards_pr_number_names_no_pull_request(): void
    {
        // `'1.5'` names no pull request, but `(int) '1.5' === 1` and this event is PR 1. A gate that
        // truncates, or that treats a pr_number naming no pull request as an untracked card, sends the
        // PATCH here.
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5/comments.json' => Http::response(['data' => ['id' => 9]], 201),   // card note
            '*/tasks/5.json' => Http::response(['data' => [
                'id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => ['pr_number' => '1.5'],
            ]]),
        ]);
        Log::spy();

        $this->handle($this->payload(['card_token_uncorroborated' => true, 'stamp_pr' => 1]));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg) => str_contains((string) $msg, 'REFUSED')
            && str_contains((string) $msg, 'only in the PR title'))->once();
    }

    public function test_uncorroborated_title_only_token_still_moves_on_a_leading_zero_pr_number(): void
    {
        // CONTROL for the test above: only values naming no single pull request are refused, not every
        // spelling of one. `'0148'` and 148 are one PR number, and the card's pr_url supplies the repo that
        // makes it one pull request.
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => ['pr_number' => '0148', 'pr_url' => 'https://github.com/owner/repo/pull/0148']]])
                ->push(['data' => ['id' => 5]]),
        ] + $this->fakePreload());

        $this->handle($this->payload(['card_token_uncorroborated' => true, 'stamp_pr' => 148]));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && $r->data() === ['workflow_stage_id' => 52]);
    }

    public function test_a_title_only_token_is_refused_when_the_card_tracks_the_same_number_in_another_repo(): void
    {
        // A pull request is (repo, number). A repo moved to a new org restarts its PR numbers, so
        // `oldorg/repo#148` and `owner/repo#148` are two pull requests, and the card tracks the old repo's.
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5/comments.json' => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => [
                'id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49,
                'payload' => ['pr_number' => 148, 'pr_url' => 'https://github.com/oldorg/repo/pull/148'],
            ]]),
        ] + $this->fakePreload());
        Log::spy();

        $this->handle($this->payload([
            'card_token_uncorroborated' => true, 'stamp_pr' => 148, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/148',
        ]));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg) => str_contains((string) $msg, 'REFUSED')
            && str_contains((string) $msg, 'only in the PR title'))->once();
        // The card note must name the two pull requests apart — "148 is not 148" is no reason.
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && str_contains($r->url(), '/tasks/5/comments.json')
            && str_contains((string) $r['content'], '(`pr_url` `https://github.com/oldorg/repo/pull/148`)'));
    }

    public function test_a_title_only_token_still_moves_a_card_tracking_the_same_repo_and_number(): void
    {
        // CONTROL for the refusal above: identical but for the repo in the card's pr_url. Its case differs
        // too, because GitHub's owner/repo is case-insensitive.
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49,
                    'payload' => ['pr_number' => 148, 'pr_url' => 'https://github.com/Owner/Repo/pull/148']]])
                ->push(['data' => ['id' => 5]])
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'block_reason' => null, 'tags' => []]]),
        ] + $this->fakePreload());

        $this->handle($this->payload([
            'card_token_uncorroborated' => true, 'stamp_pr' => 148, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/148',
        ]));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && $r->data() === ['workflow_stage_id' => 52]);
    }

    public function test_a_title_only_token_is_refused_when_the_card_carries_only_a_bare_pr_number(): void
    {
        // A bare pr_number names no repo, so it cannot show that the card's PR is this event's.
        // Fail-closed: unknown never reads as "same".
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5/comments.json' => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => [
                'id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => ['pr_number' => 148],
            ]]),
        ] + $this->fakePreload());

        $this->handle($this->payload([
            'card_token_uncorroborated' => true, 'stamp_pr' => 148, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/148',
        ]));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_a_near_miss_flagged_target_is_refused_before_any_read(): void
    {
        // The classifier found a card-SHAPED token that does not parse beside a resolving DL, and cannot
        // tell whether it named this card. Refused BEFORE the client is built: nothing is read or written,
        // and a missing token cannot 5xx-retry an event that is permanently refused.
        $this->writeWriteback();
        Http::fake();
        Log::spy();

        $this->handle($this->payload(['card_token_near_miss' => true]));

        Http::assertNothingSent();
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg) => str_contains((string) $msg, 'REFUSED')
            && str_contains((string) $msg, 'card-shaped'))->once();
    }

    public function test_the_near_miss_refusal_alerts(): void
    {
        // The reason this refusal lives in the handler and not in the classifier: a permanent refusal must
        // emit a live signal, not only a log line.
        $this->writeWritebackWithAlert();
        Http::fake([self::ALERT_URL.'*' => Http::response(['ok' => true])]);

        $this->handle($this->payload(['card_token_near_miss' => true]));

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r)
            && $r['type'] === 'writeback_move_failed'
            && $r['reason'] === 'card_token_near_miss'
            && $r['repo'] === 'owner/repo'
            && $r['outcome'] === 'merged'
            && $r['card_id'] === 5);
    }

    /**
     * A card leaving a start column with no owner recorded (no assignee, no `owner:` tag) is MOVED and then
     * named. The two rows that alert nothing make the alert mean "no owner" rather than "any start move".
     *
     * @return array<string, array{0: array<string, mixed>, 1: bool}>
     */
    public static function startedCardOwners(): array
    {
        return [
            'no assignee, no owner tag' => [['assigned_user_id' => null, 'tags' => ['triaged']], true],
            'no assignee key, null tags' => [['tags' => null], true],
            'an assignee' => [['assigned_user_id' => 7, 'tags' => []], false],
            'a legacy owner tag' => [['assigned_user_id' => null, 'tags' => ['owner:kanban/kanban']], false],
        ];
    }

    private function isOwnerlessAlert(Request $r, int $toStage): bool
    {
        return $this->isAlertPush($r) && $r['type'] === 'writeback_moved_without_owner'
            && $r['card_id'] === 5 && $r['to_stage'] === $toStage && $r['summary'] === 'moved card 5 with no owner recorded';
    }

    /**
     * @param  array<string, mixed>  $owner
     */
    #[DataProvider('startedCardOwners')]
    public function test_a_start_move_alerts_on_a_card_that_records_no_owner(array $owner, bool $named): void
    {
        $this->writeWritebackWithAlert(['started' => 49], ['started_from_stages' => [46, 47]]);
        Log::spy();
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 46] + $owner])   // GET (Backlog)
                ->push(['data' => ['id' => 5]]),                                                         // PATCH
        ]);

        $this->handle($this->payload(['outcome' => 'started']));

        // The move is made either way.
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 49]);
        if ($named) {
            Http::assertSent(fn (Request $r) => $this->isOwnerlessAlert($r, 49));
            Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $ctx = []): bool => ($ctx['catalog_id'] ?? null) === 'owner.moved_without_owner'
                && $ctx['card_id'] === 5 && $ctx['from_stage'] === 46 && $ctx['to_stage'] === 49)->once();
        } else {
            Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r));
        }
    }

    /**
     * A seat that started its card with `board_take_card` has already moved and assigned it, so the
     * `started` move of its later branch push finds the card in the target column and must be a no-op. The
     * control is the data provider above: the same event on a card still in a start column moves it.
     */
    public function test_a_started_push_on_a_card_already_started_and_assigned_writes_nothing_and_raises_nothing(): void
    {
        $this->writeWritebackWithAlert(['started' => 49], ['started_from_stages' => [46, 47]]);
        Log::spy();
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'assigned_user_id' => 7, 'tags' => []]]),
        ]);

        $this->handle($this->payload(['outcome' => 'started']));

        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), '/tasks/5.json'));
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r));
        Log::shouldNotHaveReceived('warning', [\Mockery::any(), \Mockery::on(fn ($ctx): bool => is_array($ctx) && ($ctx['catalog_id'] ?? null) === 'owner.moved_without_owner')]);
    }

    public function test_an_opened_move_out_of_a_start_column_alerts_on_a_card_with_no_owner(): void
    {
        // Not only `started` leaves Backlog: a PR opened on a card still in a start column promotes it too.
        $this->writeWritebackWithAlert(['opened' => 50, 'started' => 49], ['started_from_stages' => [46, 47]]);
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 46, 'assigned_user_id' => null, 'tags' => []]])
                ->push(['data' => ['id' => 5]]),
        ] + $this->fakePreload());

        $this->handle($this->payload(['outcome' => 'opened']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 50]);
        Http::assertSent(fn (Request $r) => $this->isOwnerlessAlert($r, 50));
    }

    public function test_a_reopened_revival_alerts_on_a_card_with_no_owner(): void
    {
        // The abandon stage a revival pulls a card back out of is a start column for this rule.
        $this->writeReviveConfig(withAlert: true);
        $this->fakeReviveStageOrderAndCard(77, ['assigned_user_id' => null, 'tags' => []], withAlert: true);

        $this->handle($this->payload(['outcome' => 'reopened']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 50]);
        Http::assertSent(fn (Request $r) => $this->isOwnerlessAlert($r, 50));
    }

    /**
     * The same card started into the same column again (a re-created branch after a human dragged it back)
     * is alerted once. The log line, the durable record, is written both times.
     */
    public function test_the_ownerless_alert_is_deduped_per_card_and_destination(): void
    {
        $this->writeWritebackWithAlert(['started' => 49], ['started_from_stages' => [46, 47]]);
        Log::spy();
        $unowned = ['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 46, 'assigned_user_id' => null, 'tags' => []]];
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::sequence()->push($unowned)->push(['data' => ['id' => 5]])->push($unowned)->push(['data' => ['id' => 5]]),
        ]);

        $this->handle($this->payload(['outcome' => 'started']));
        $this->handle($this->payload(['outcome' => 'started']));

        $this->assertCount(2, Http::recorded(fn (Request $r) => $r->method() === 'PATCH'));
        $this->assertCount(1, Http::recorded(fn (Request $r) => $this->isOwnerlessAlert($r, 49)));
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $ctx = []): bool => ($ctx['catalog_id'] ?? null) === 'owner.moved_without_owner')->twice();
    }

    public function test_a_move_that_does_not_leave_a_start_column_never_alerts_ownerless(): void
    {
        // In Review (50) → Shipped (52) on an unowned card: not a card START, so nothing.
        $this->writeWritebackWithAlert(['merged' => 52, 'started' => 49], ['started_from_stages' => [46, 47]]);
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 50, 'block_reason' => null, 'tags' => []]])
                ->push(['data' => ['id' => 5]]),
        ] + $this->fakePreload());

        $this->handle($this->payload());

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 52]);
        Http::assertNotSent(fn (Request $r) => $this->isAlertPush($r));
    }

    public function test_card_fallback_move_stamps_missing_dl_and_pr(): void
    {
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => ['origin' => 'preemptive']]])  // GET
                ->push(['data' => ['id' => 5]])   // PATCH move
                ->push(['data' => ['id' => 5]]),  // PATCH stamp
        ] + $this->fakePreload());

        $this->handle($this->payload(['stamp_dl' => 'DL-42', 'stamp_pr' => 77, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/77']));

        // dl_number is stored zero-padded, and pr_number never without the pr_url naming its repo.
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && $r->data() === ['payload' => ['dl_number' => 'DL-0042', 'pr_number' => 77, 'pr_url' => 'https://github.com/owner/repo/pull/77']]);
    }

    public function test_stamp_is_add_if_missing_never_overwrites_an_existing_dl(): void
    {
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5/comments.json' => Http::response(['data' => ['id' => 9]], 201),   // card note
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => ['dl_number' => 'DL-0099']]])  // GET: dl already set
                ->push(['data' => ['id' => 5]])   // move
                ->push(['data' => ['id' => 5]]),  // stamp (pr only)
        ] + $this->fakePreload());

        $this->handle($this->payload(['stamp_dl' => 'DL-42', 'stamp_pr' => 77, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/77']));

        // only the PR refs stamped — the existing dl_number is NOT overwritten.
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && $r->data() === ['payload' => ['pr_number' => 77, 'pr_url' => 'https://github.com/owner/repo/pull/77']]);
    }

    public function test_stamp_is_add_if_missing_stamps_dl_when_only_pr_present(): void
    {
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => ['pr_number' => 77]]])  // GET: pr set, dl absent
                ->push(['data' => ['id' => 5]])   // move
                ->push(['data' => ['id' => 5]]),  // stamp (dl only)
        ] + $this->fakePreload());

        $this->handle($this->payload(['stamp_dl' => 'DL-42', 'stamp_pr' => 77]));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && $r->data() === ['payload' => ['dl_number' => 'DL-0042']]);
    }

    public function test_no_stamp_patch_when_card_already_carries_both_refs(): void
    {
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => ['dl_number' => 'DL-0042', 'pr_number' => 77]]])
                ->push(['data' => ['id' => 5]]),   // move only
        ] + $this->fakePreload());

        $this->handle($this->payload(['stamp_dl' => 'DL-42', 'stamp_pr' => 77]));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && isset($r['payload']));
    }

    public function test_stamp_pr_url_add_if_missing_when_card_has_no_pr_url(): void
    {
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => []]])  // GET: no pr_url
                ->push(['data' => ['id' => 5]])   // move
                ->push(['data' => ['id' => 5]]),  // stamp
        ] + $this->fakePreload());

        $this->handle($this->payload(['stamp_pr' => 77, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/77']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && $r->data() === ['payload' => ['pr_number' => 77, 'pr_url' => 'https://github.com/owner/repo/pull/77']]);
    }

    public function test_stamp_pr_url_is_never_overwritten_when_card_already_has_one(): void
    {
        // An existing pr_url is authoritative: a stamp hint for a different url must not overwrite it.
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5/comments.json' => Http::response(['data' => ['id' => 9]], 201),   // card note
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => ['pr_url' => 'https://github.com/owner/repo/pull/1']]])  // GET: pr_url already set
                ->push(['data' => ['id' => 5]]),   // move only — nothing to stamp
        ] + $this->fakePreload());

        $this->handle($this->payload(['stamp_pr_url' => 'https://github.com/owner/repo/pull/77']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && isset($r['payload']));
    }

    public function test_already_in_stage_self_heals_the_stamp_without_moving(): void
    {
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['origin' => 'x']]])  // GET: already in target stage 52
                ->push(['data' => ['id' => 5]]),  // stamp PATCH
        ]);

        $this->handle($this->payload(['stamp_dl' => 'DL-42', 'stamp_pr' => 77, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/77']));

        Http::assertNotSent(fn (Request $r) => isset($r['workflow_stage_id']));  // no move
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && $r->data() === ['payload' => ['dl_number' => 'DL-0042', 'pr_number' => 77, 'pr_url' => 'https://github.com/owner/repo/pull/77']]);
    }

    public function test_stamp_permanent_4xx_is_swallowed_move_still_succeeds(): void
    {
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => []]])  // GET
                ->push(['data' => ['id' => 5]])                    // move OK
                ->push(['message' => 'unknown field'], 422),      // stamp 4xx — permanent
        ] + $this->fakePreload());

        // Must NOT throw: a permanent stamp failure is log + no-op (the move succeeded).
        $this->handle($this->payload(['stamp_dl' => 'DL-42']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && isset($r['payload']));  // stamp was attempted
    }

    public function test_stamp_transient_5xx_propagates_for_redelivery(): void
    {
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => []]])  // GET
                ->push(['data' => ['id' => 5]])       // move OK
                ->push(['error' => 'boom'], 500),     // stamp 5xx — transient
        ] + $this->fakePreload());

        // A transient stamp failure propagates → 5xx → redelivery re-stamps (idempotent).
        $this->expectException(RequestException::class);
        $this->handle($this->payload(['stamp_dl' => 'DL-42']));
    }

    public function test_move_without_stamp_hints_sends_no_payload_patch(): void
    {
        // A DL-resolved move carries no stamp_dl/stamp_pr — stays column-only.
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => []]])
                ->push(['data' => ['id' => 5]]),
        ] + $this->fakePreload());

        $this->handle($this->payload());

        Http::assertNotSent(fn (Request $r) => isset($r['payload']));
    }

    /** The kanban comment-create endpoint for card 5 (`POST /tasks/5/comments.json`). */
    private const NOTE_URL = '*/tasks/5/comments.json';

    /** The card-note POSTs this event produced, newest last. */
    private function noteContents(): array
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => $pair[0]->method() === 'POST' && str_contains($pair[0]->url(), '/tasks/5/comments.json'))
            ->map(fn ($pair) => (string) $pair[0]['content'])
            ->values()->all();
    }

    public function test_a_second_pr_correlating_to_this_card_is_recorded_on_the_card(): void
    {
        // The token is corroborated, so the title gate never fires, and the card already answers for a
        // FIRST pull request, so the add-if-missing stamp has nothing to write. Not overwriting is right;
        // the drop must still be recorded on the card.
        $this->writeWriteback();
        Log::spy();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                'pr_number' => 261, 'pr_url' => 'https://github.com/owner/repo/pull/261',
            ]]]),
        ]);

        $this->handle($this->payload(['stamp_pr' => 262, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/262']));

        // The guard is UNTOUCHED: not one byte of the card's payload was written.
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('[bridge:correlation-note correlation-ref-not-stamped · card=5', $notes[0]);
        $this->assertStringContainsString('pr_number=262', $notes[0]);
        $this->assertStringContainsString('the card keeps `261`; this pull request offered `262`', $notes[0]);
        $this->assertStringContainsString('the card keeps `https://github.com/owner/repo/pull/261`', $notes[0]);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $msg, array $ctx) => str_contains($msg, 'was NOT stamped')
            && $ctx['dropped']['pr_number'] === ['card' => 261, 'offered' => 262]);
    }

    public function test_an_idempotent_replay_of_the_cards_own_pr_records_nothing(): void
    {
        // "Nothing left to write" is also what a redelivery of the card's OWN pull request looks like, and
        // that must stay silent, or every webhook retry mints a comment. The card's pr_number is a string
        // here and the event's an int, so the comparison must be numeric.
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                'dl_number' => 'DL-0042', 'pr_number' => '261', 'pr_url' => 'https://github.com/owner/repo/pull/261',
            ]]]),
        ]);

        $this->handle($this->payload([
            'stamp_dl' => 'DL-42', 'stamp_pr' => 261, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/261',
        ]));

        $this->assertSame([], $this->noteContents());
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_a_differing_dl_is_recorded_too(): void
    {
        // The same predicate on the dl_number leg.
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['dl_number' => 'DL-0099']]]),
        ]);

        $this->handle($this->payload(['stamp_dl' => 'DL-42']));

        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('dl_number=DL-0042', $notes[0]);
        $this->assertStringContainsString('the card keeps `DL-0099`', $notes[0]);
    }

    public function test_a_dl_the_card_stores_unpadded_is_not_a_dropped_leg(): void
    {
        // The zero-padding is cosmetic: a card can carry `DL-42`, `dl-0042` or a bare `42`. Comparing the
        // digit STRINGS would record one DL as disagreeing with itself.
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['dl_number' => 42]]]),
        ]);

        $this->handle($this->payload(['stamp_dl' => 'DL-42']));

        $this->assertSame([], $this->noteContents());
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_a_note_already_on_the_card_is_not_written_again(): void
    {
        // The note's marker is derived from the FACTS (this card, this dropped ref) and never from the
        // event, so the same drop seen on `opened`, then `merged`, then a redelivery of either has one
        // marker.
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52,
                'payload' => ['pr_number' => 261],
                'comments' => [
                    ['id' => 1, 'content' => 'unrelated human comment'],
                    ['id' => 2, 'content' => "[bridge:correlation-note correlation-ref-not-stamped · card=5 · pr_number=262]\n\n…recorded on the `opened` event…"],
                ],
            ]]),
        ]);

        $this->handle($this->payload(['stamp_pr' => 262]));

        $this->assertSame([], $this->noteContents());
    }

    public function test_a_note_for_a_different_dropped_pr_is_still_written(): void
    {
        // CONTROL for the dedup above: it suppresses the SAME note, not every note.
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52,
                'payload' => ['pr_number' => 261],
                'comments' => [['id' => 2, 'content' => '[bridge:correlation-note correlation-ref-not-stamped · card=5 · pr_number=262]']],
            ]]),
        ]);

        $this->handle($this->payload(['stamp_pr' => 263]));

        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('pr_number=263', $notes[0]);
    }

    public function test_a_comment_quoting_the_marker_below_its_first_line_does_not_suppress_the_note(): void
    {
        // A note is identified by its FIRST line. Seats comment through the same writeback user, so a
        // seat's comment can QUOTE a note's marker, and a quote must not read as the note being on the
        // card.
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52,
                'payload' => ['pr_number' => 261],
                'comments' => [['id' => 2, 'content' => "FROM: some-seat\n\nthe bridge will post `[bridge:correlation-note correlation-ref-not-stamped · card=5 · pr_number=262]` here"]],
            ]]),
        ]);

        $this->handle($this->payload(['stamp_pr' => 262]));

        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringStartsWith('[bridge:correlation-note correlation-ref-not-stamped · card=5 · pr_number=262]', $notes[0]);
    }

    public function test_a_pr_url_that_prefixes_an_existing_notes_url_is_still_recorded(): void
    {
        // The marker is CLOSED with a `]` for this case: open-ended, the note for PR 262 would have the
        // note for PR 26 as a literal prefix and suppress it.
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52,
                'payload' => ['pr_url' => 'https://github.com/owner/repo/pull/1'],
                'comments' => [['id' => 2, 'content' => '[bridge:correlation-note correlation-ref-not-stamped · card=5 · pr_url=https://github.com/owner/repo/pull/262]']],
            ]]),
        ]);

        $this->handle($this->payload(['stamp_pr_url' => 'https://github.com/owner/repo/pull/26']));

        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('pr_url=https://github.com/owner/repo/pull/26]', $notes[0]);
    }

    /**
     * A card whose bare `pr_number` EQUALS this event's is refused, because a number names no repo, but
     * "already tracks a different pull request" is false there: only the repo is unconfirmed. The
     * different-PR test below is the control.
     */
    public function test_an_uncorroborated_refusal_of_an_equal_but_unconfirmed_number_says_so(): void
    {
        $this->writeWritebackWithAlert();
        Log::spy();
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => [
                'id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => ['pr_number' => 148],
            ]]),
        ]);

        $this->handle($this->payload(['card_token_uncorroborated' => true, 'stamp_pr' => 148, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/148']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('[bridge:correlation-note move-refused-uncorroborated-card-token · card=5 · pr_number=148]', $notes[0]);
        $this->assertStringContainsString('this card already tracks `pr_number` `148` — the same number — but the card carries no `pr_url` confirming WHICH repo that number belongs to', $notes[0]);
        $this->assertStringNotContainsString('different pull request', $notes[0]);
        $this->assertStringContainsString('kbcard patch --task 5 --pr-url <url>', $notes[0]);
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg) => str_contains((string) $msg, 'the card\'s pr_number matches this PR\'s, but no pr_url confirms which repo it belongs to'))->once();
    }

    /**
     * CONTROL for the tests around it: a card whose `pr_url` names a real pull request that is not this one
     * DOES track a different PR, and both the log line and the note say so.
     */
    public function test_an_uncorroborated_refusal_of_a_card_whose_pr_url_names_another_pr_logs_a_different_pr(): void
    {
        $this->writeWritebackWithAlert();
        Log::spy();
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => [
                'id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49,
                'payload' => ['pr_number' => 900, 'pr_url' => 'https://github.com/owner/repo/pull/900'],
            ]]),
        ]);

        $this->handle($this->payload(['card_token_uncorroborated' => true, 'stamp_pr' => 148]));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString("this card already tracks a\ndifferent pull request (`pr_url` `https://github.com/owner/repo/pull/900`).", $notes[0]);
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg) => str_contains((string) $msg, 'head branch, and the card already tracks a DIFFERENT PR'))->once();
    }

    /**
     * A `pr_number` that is not a pull-request number names no pull request, so the log line must not call
     * it a DIFFERENT one.
     */
    public function test_an_uncorroborated_refusal_of_a_pr_number_naming_no_pull_request_logs_that(): void
    {
        $this->writeWritebackWithAlert();
        Log::spy();
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => [
                'id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => ['pr_number' => 'PR 12 of 34'],
            ]]),
        ]);

        $this->handle($this->payload(['card_token_uncorroborated' => true, 'stamp_pr' => 148]));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg) => str_contains((string) $msg, "head branch, and the card's pr_number is not a pull-request number, so it names no pull request"))->once();
        Log::shouldNotHaveReceived('warning', [\Mockery::on(fn ($msg) => str_contains((string) $msg, 'DIFFERENT PR')), \Mockery::any()]);
    }

    public function test_the_uncorroborated_refusal_is_recorded_on_the_card(): void
    {
        // The log and the alert are the operator's surfaces; the card is where somebody looking for the
        // missing correlation looks. The note is added to both, never instead of them.
        $this->writeWritebackWithAlert();
        Log::spy();
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => [
                'id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => ['pr_number' => 900],
            ]]),
        ]);

        $this->handle($this->payload(['card_token_uncorroborated' => true, 'stamp_pr' => 148]));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');   // still refused, still writes no field
        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('[bridge:correlation-note move-refused-uncorroborated-card-token · card=5 · pr_number=148]', $notes[0]);
        // The card's `pr_number` is BARE, so it names no pull request, and neither the note nor the
        // log line may say that the card tracks a different one.
        $this->assertStringContainsString('and this card already carries `pr_number` `900` — a bare number no `pr_url` attributes to a repo, so it names no pull request — and the card cannot be shown to track THIS pull request.', $notes[0]);
        $this->assertStringContainsString('or correct both refs by hand', $notes[0]);
        $this->assertStringContainsString('(`kbcard patch --task 5 --pr <number> --pr-url <url>`) so this card names it.', $notes[0]);
        $this->assertStringNotContainsString('different pull request', $notes[0]);
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg) => str_contains((string) $msg, 'head branch, and the card carries a different pr_number — a bare number no `pr_url` attributes to a repo, so it names no pull request'))->once();
        Log::shouldNotHaveReceived('warning', [\Mockery::on(fn ($msg) => str_contains((string) $msg, 'DIFFERENT PR')), \Mockery::any()]);
        Http::assertSent(fn (Request $r) => $this->isAlertPush($r) && $r['reason'] === 'card_token_uncorroborated');
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg) => str_contains((string) $msg, 'only in the PR title'))->once();
    }

    /**
     * The note's half of the rule above: it says what the card holds rather than calling it a different
     * pull request.
     * `test_a_title_only_token_is_refused_when_the_card_tracks_the_same_number_in_another_repo` is the
     * real-`pr_url` control.
     */
    public function test_an_uncorroborated_refusal_of_a_pr_number_naming_no_pull_request_says_so(): void
    {
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => [
                'id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => ['pr_number' => 'PR 12 of 34'],
            ]]),
        ]);

        $this->handle($this->payload(['card_token_uncorroborated' => true, 'stamp_pr' => 148]));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString("and this card's `pr_number` (`PR 12 of 34`) holds a value that is not a pull-request number, so the card cannot be shown to track THIS pull request.", $notes[0]);
        $this->assertStringContainsString('(`kbcard patch --task 5 --pr <number> --pr-url <url>`) so this card names it.', $notes[0]);
        $this->assertStringNotContainsString('different pull request', $notes[0]);
    }

    public function test_a_refused_card_note_alerts_with_its_own_reason_and_never_throws(): void
    {
        // The token's comment-create permission is narrower than the card writes it already makes, so a 403
        // here must not read as `the token cannot write this card`. And it must not throw: that would
        // redeliver a move that already happened, over an observability write.
        $this->writeWritebackWithAlert();
        Log::spy();
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            self::NOTE_URL => Http::response(['message' => 'this token cannot comment'], 403),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['pr_number' => 261]]]),
        ]);

        $this->handle($this->payload(['stamp_pr' => 262]));

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r) && $r['reason'] === 'cardnote_403_not_writable_by_this_token');
        Log::shouldHaveReceived('warning')->withArgs(fn (string $msg, array $ctx) => str_contains($msg, 'card note was refused')
            && $ctx['status'] === 403)->once();
    }

    public function test_a_transient_card_note_failure_neither_throws_nor_claims_a_refusal(): void
    {
        // A 5xx is not a refusal, and the 4xx vocabulary would name a permission problem the server never
        // reported. Still swallowed: the move is done, and the note is additive.
        $this->writeWritebackWithAlert();
        Http::fake([
            self::ALERT_URL.'*' => Http::response(['ok' => true]),
            self::NOTE_URL => Http::response(['message' => 'upstream down'], 503),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['pr_number' => 261]]]),
        ]);

        $this->handle($this->payload(['stamp_pr' => 262]));

        Http::assertSent(fn (Request $r) => $this->isAlertPush($r) && $r['reason'] === 'cardnote_send_failed');
    }

    public function test_the_ordinary_first_stamp_of_a_bare_card_records_nothing(): void
    {
        // The other half of the silence control: the replay test pins that offering what the card ALREADY
        // stores is quiet, this one that writing every offered ref onto a bare card is.
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => []]])   // GET: a bare card
                ->push(['data' => ['id' => 5]])    // move
                ->push(['data' => ['id' => 5]]),   // stamp
        ] + $this->fakePreload());

        $this->handle($this->payload([
            'stamp_dl' => 'DL-42', 'stamp_pr' => 261, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/261',
        ]));

        // The stamp really ran (so the silence is the predicate's, not a path that never executed).
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['payload' => [
            'dl_number' => 'DL-0042', 'pr_number' => 261, 'pr_url' => 'https://github.com/owner/repo/pull/261',
        ]]);
        $this->assertSame([], $this->noteContents());
    }

    public function test_a_dropped_leg_is_recorded_on_the_path_that_moves_the_card_first(): void
    {
        // The other call site: the drop tests above enter through the already-in-stage self-heal; here the
        // card is EARLIER in the board, so it is moved first and stamped after.
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'payload' => ['pr_number' => 261]]])   // GET: earlier stage
                ->push(['data' => ['id' => 5]]),   // move
        ] + $this->fakePreload());

        $this->handle($this->payload(['stamp_pr' => 262]));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['workflow_stage_id' => 52]);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && array_key_exists('payload', $r->data()));
        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('pr_number=262', $notes[0]);
    }

    public function test_the_pull_zero_source_qualifier_is_stamped_over_not_reported_as_a_second_pr(): void
    {
        // `.../pull/0` is the source-only qualifier WritebackSourceCoverageCheck tells operators to stamp,
        // so that a card on a shared board has a derivable `source`. It names NO pull request, so the real
        // URL is an add.
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                    'pr_url' => 'https://github.com/owner/repo/pull/0',
                ]]])
                ->push(['data' => ['id' => 5]]),   // stamp
        ]);

        $this->handle($this->payload(['stamp_pr' => 261, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/261']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['payload' => [
            'pr_number' => 261, 'pr_url' => 'https://github.com/owner/repo/pull/261',
        ]]);
        $this->assertSame([], $this->noteContents());
    }

    public function test_a_pull_zero_qualifier_for_this_prs_own_repo_is_stamped_over(): void
    {
        // The SAME-repo half of the pair below. No pr_number is offered, so the stamp is the pr_url leg
        // alone.
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                    'pr_url' => 'https://github.com/owner/repo/pull/0',
                ]]])
                ->push(['data' => ['id' => 5]]),   // stamp
        ]);

        $this->handle($this->payload(['stamp_pr_url' => 'https://github.com/owner/repo/pull/261']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH'
            && $r->data() === ['payload' => ['pr_url' => 'https://github.com/owner/repo/pull/261']]);
        $this->assertSame([], $this->noteContents());
    }

    public function test_a_pull_zero_qualifier_naming_another_repo_is_kept_and_the_drop_recorded(): void
    {
        // The DIFFERENT-repo half: in `.../pull/0` the repo is the load-bearing part, stamped on purpose so
        // that a repo-qualified lookup resolves the card. A pull request from another repo must not
        // re-point it. The card names a repo and no pull request, so the shared heading would be false and
        // the note must use the repo-only one.
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                'pr_url' => 'https://github.com/owner/other-repo/pull/0',
            ]]]),
        ]);

        $this->handle($this->payload(['stamp_pr_url' => 'https://github.com/owner/repo/pull/261']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('the card keeps `https://github.com/owner/other-repo/pull/0`', $notes[0]);
        $this->assertStringContainsString('this pull request offered `https://github.com/owner/repo/pull/261`', $notes[0]);
        $this->assertStringContainsString('this card stays correlated to the REPO', $notes[0]);
        $this->assertStringNotContainsString('this card stays correlated to the
pull request it already names', $notes[0]);
    }

    /**
     * The card's `pr_url` names #9 and its bare `pr_number` equals this event's #7. The card names #9, so
     * #7's `pr_url` is a dropped leg. This shape has its OWN heading: the generic one's "not reachable by a
     * by-ref lookup" is false here, because kanban derives `github_pr` from `pr_number` and the repo of
     * `pr_url`, so a lookup for `owner/repo#7` finds this card.
     */
    public function test_a_matching_bare_number_beside_a_pr_url_naming_another_pull_request_records_the_drop(): void
    {
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                'pr_number' => 7, 'pr_url' => 'https://github.com/owner/repo/pull/9',
            ]]]),
        ]);

        $this->handle($this->payload(['stamp_pr' => 7, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/7']));

        // The guard is untouched: the card's stored pr_url is NOT re-pointed.
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && isset($r['payload']));
        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('pr_url=https://github.com/owner/repo/pull/7]', $notes[0]);
        $this->assertStringContainsString('- `pr_url` — the card keeps `https://github.com/owner/repo/pull/9`; this pull request offered `https://github.com/owner/repo/pull/7`', $notes[0]);
        $this->assertStringContainsString("A pull request in `owner/repo` names this card, and its `pr_number` matches this\npull request's number — but the card's `pr_url` already names a DIFFERENT pull\nrequest", $notes[0]);
        $this->assertStringContainsString("this card stays correlated to the pull request its\n`pr_url` already names", $notes[0]);
        $this->assertStringContainsString("This card's `pr_number` and `pr_url` disagree about which pull request it\ntracks; correct both refs by hand (`kbcard patch --task 5 --pr <number> --pr-url <url>`).", $notes[0]);
        // What the generic heading would say, falsely, of this shape.
        $this->assertStringNotContainsString('not reachable', $notes[0]);
        $this->assertStringNotContainsString('second pull request', $notes[0]);
    }

    /**
     * The repo gate on the heading above (`otherPrSameRepoWithMatchingNumber`): here the card's two refs
     * AGREE, both naming `oldorg/repo#7`. "Disagree … correct both refs by hand" would tell an operator to
     * re-point a card that tracks the right pull request, and the generic heading's "not reachable" is
     * true.
     */
    public function test_a_matching_number_in_a_different_repo_is_not_a_disagreement(): void
    {
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                'pr_number' => 7, 'pr_url' => 'https://github.com/oldorg/repo/pull/7',
            ]]]),
        ]);

        $this->handle($this->payload(['stamp_pr' => 7, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/7']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && isset($r['payload']));
        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString("this card stays correlated to the\npull request it already names", $notes[0]);
        $this->assertStringContainsString('This second pull request is not reachable by a by-ref lookup on this card', $notes[0]);
        $this->assertStringNotContainsString('disagree', $notes[0]);
    }

    public function test_a_repo_case_difference_is_not_a_second_pull_request(): void
    {
        // GitHub's `owner/repo` is case-insensitive. The card carries NO pr_number, so the identity compare
        // is the only thing that can keep this silent.
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                'pr_url' => 'https://github.com/Owner/Repo/pull/261',
            ]]]),
        ]);

        $this->handle($this->payload(['stamp_pr_url' => 'https://github.com/owner/repo/pull/261']));

        $this->assertSame([], $this->noteContents());
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_a_genuinely_different_second_pr_url_is_still_recorded(): void
    {
        // CONTROL for the silent cases above: a comparator that suppresses everything would pass them.
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                'pr_url' => 'https://github.com/owner/repo/pull/261',
            ]]]),
        ]);

        $this->handle($this->payload(['stamp_pr_url' => 'https://github.com/owner/repo/pull/262']));

        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('pr_url=https://github.com/owner/repo/pull/262]', $notes[0]);
        $this->assertStringContainsString('the card keeps `https://github.com/owner/repo/pull/261`', $notes[0]);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    public function test_the_same_pr_number_in_a_different_repo_is_still_recorded(): void
    {
        // Identity is (repo, number). The card carries the matching bare `pr_number` too, because that is
        // the leg that could collapse two pull requests into one and hide a cross-repo collision on a
        // shared board.
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                'pr_number' => 261, 'pr_url' => 'https://github.com/owner/other-repo/pull/261',
            ]]]),
        ]);

        $this->handle($this->payload(['stamp_pr_url' => 'https://github.com/owner/repo/pull/261']));

        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('pr_url=https://github.com/owner/repo/pull/261]', $notes[0]);
        $this->assertStringContainsString('the card keeps `https://github.com/owner/other-repo/pull/261`', $notes[0]);
    }

    /**
     * The card carries no `pr_url`, so nothing distinguishes its stored 148 from PR 148 of `oldorg/repo`
     * before a move to a new org. Adding the offered `pr_url` would attribute an unverifiable number to
     * this repo with no trace.
     */
    public function test_a_bare_pr_number_that_merely_matches_is_not_a_confirmed_replay(): void
    {
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                'pr_number' => 148,
            ]]]),
        ]);

        $this->handle($this->payload(['stamp_pr' => 148, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/148']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && isset($r['payload']));
        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('carries no `pr_url` confirming WHICH repo', $notes[0]);
        $this->assertStringContainsString('the card keeps `148`; this pull request offered `148`', $notes[0]);
        $this->assertStringContainsString('the card keeps none; this pull request offered `https://github.com/owner/repo/pull/148`', $notes[0]);
    }

    /**
     * A card whose stored `pr_number` DIFFERS keeps it (first write wins), so the `pr_url` this event would
     * add must be withdrawn with it: written, it would sit beside a number naming a different pull request,
     * and kanban's by-ref index would read (repo, 148) off a card whose url names #7.
     *
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('mismatchedNumberCards')]
    public function test_a_mismatched_pr_number_withdraws_the_pr_url_this_event_would_add(array $payload, string $keptUrl): void
    {
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => $payload]]),
        ]);

        $this->handle($this->payload(['stamp_pr' => 7, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/7']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && isset($r['payload']));
        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('the card keeps `148`; this pull request offered `7`', $notes[0]);
        $this->assertStringContainsString('the card keeps '.$keptUrl.'; this pull request offered `https://github.com/owner/repo/pull/7`', $notes[0]);
        // Neither card names a pull request (a placeholder does not qualify a bare number), so the
        // default heading's "the pull request it already names" would be false.
        $this->assertStringContainsString("already carries a\ndifferent `pr_number` — a bare number no `pr_url` attributes to a repo, so it names no pull request.", $notes[0]);
        $this->assertStringContainsString('this card keeps the number it holds:', $notes[0]);
        $this->assertStringNotContainsString('pull request it already names', $notes[0]);
        $this->assertStringNotContainsString('`null`', $notes[0]);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function mismatchedNumberCards(): array
    {
        return [
            'no stored pr_url' => [['pr_number' => 148], 'none'],
            'this repo\'s placeholder' => [['pr_number' => 148, 'pr_url' => 'https://github.com/owner/repo/pull/0'], '`https://github.com/owner/repo/pull/0`'],
        ];
    }

    /**
     * CONTROL for the test above: beside a `pr_url` naming a real pull request the card DOES name one, and
     * the default heading is true.
     */
    public function test_a_mismatched_pr_number_beside_a_real_pr_url_keeps_the_default_heading(): void
    {
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                'pr_number' => 148, 'pr_url' => 'https://github.com/owner/repo/pull/148',
            ]]]),
        ]);

        $this->handle($this->payload(['stamp_pr' => 7, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/7']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && isset($r['payload']));
        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString("this card stays correlated to the\npull request it already names", $notes[0]);
        $this->assertStringNotContainsString('names no pull request', $notes[0]);
    }

    /**
     * A value that is not a pull-request number is not a number that DIFFERS, so it gets its own heading.
     * It still keeps this event's `pr_url` off the card: kanban derives `github_pr` from `pr_number` and
     * its repo from `pr_url`, so `#148` would be indexed as THIS repo's #148.
     */
    #[DataProvider('storedNumbersNamingNoPullRequest')]
    public function test_a_stored_pr_number_naming_no_pull_request_keeps_the_pr_url_off_and_says_so(mixed $stored): void
    {
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['pr_number' => $stored]]]),
        ]);

        $this->handle($this->payload(['stamp_pr' => 7, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/7']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && isset($r['payload']));
        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString("the card's `pr_number`\nholds a value that is not a pull-request number", $notes[0]);
        // The heading vouches only for the ref it keeps — the same event may move the card.
        $this->assertStringContainsString('card keeps the `pr_number` it holds:', $notes[0]);
        $this->assertStringNotContainsString('left as it was', $notes[0]);
        $this->assertStringContainsString('- `pr_url` — the card keeps none; this pull request offered `https://github.com/owner/repo/pull/7`', $notes[0]);
        $this->assertStringNotContainsString('different', $notes[0]);
        $this->assertStringNotContainsString('pull request it already names', $notes[0]);
    }

    /** @return array<string, array{mixed}> */
    public static function storedNumbersNamingNoPullRequest(): array
    {
        return [
            'zero' => ['0'],
            'free text' => ['PR 12 of 34'],
            'a #-decorated number' => ['#148'],
        ];
    }

    /**
     * CONTROL for the tests above: a `pr_number` confirmed by a `pr_url` naming this repo makes a later
     * action on the same PR a legitimate replay.
     */
    public function test_a_confirmed_pr_number_still_replays_silently(): void
    {
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                'pr_number' => 148, 'pr_url' => 'https://github.com/owner/repo/pull/148',
            ]]]),
        ]);

        $this->handle($this->payload(['stamp_pr' => 148, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/148']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        $this->assertSame([], $this->noteContents());
    }

    /**
     * The stamp never writes a fresh `pr_number` beside a `pr_url` that names no pull request of this repo:
     * an `opened` event would mint a bare number that the corroboration gate then refuses on this SAME pull
     * request's `merged` event.
     */
    public function test_a_kept_foreign_placeholder_withholds_the_pr_number_too_and_the_note_says_so(): void
    {
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                'pr_url' => 'https://github.com/owner/other-repo/pull/0',
            ]]]),
        ]);

        $this->handle($this->payload(['stamp_pr' => 261, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/261']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('- `pr_number` — not written either', $notes[0]);
        $this->assertStringContainsString('this pull request offered `261`', $notes[0]);
        $this->assertStringContainsString('this card stays correlated to the REPO', $notes[0]);
    }

    /** The same rule where the kept `pr_url` names ANOTHER pull request. */
    public function test_a_kept_pr_url_naming_another_pull_request_withholds_the_pr_number(): void
    {
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                'pr_url' => 'https://github.com/owner/repo/pull/261',
            ]]]),
        ]);

        $this->handle($this->payload(['stamp_pr' => 262, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/262']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('this pull request offered `262`', $notes[0]);
        $this->assertStringContainsString("this card stays correlated to the\npull request it already names", $notes[0]);
    }

    /** CONTROL for the two above: beside a CONFIRMING url the missing number is written, silently. */
    public function test_a_pr_url_naming_this_pull_request_gets_its_missing_pr_number(): void
    {
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                    'pr_url' => 'https://github.com/Owner/Repo/pull/261',
                ]]])
                ->push(['data' => ['id' => 5]]),   // stamp
        ]);

        $this->handle($this->payload(['stamp_pr' => 261, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/261']));

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->data() === ['payload' => ['pr_number' => 261]]);
        $this->assertSame([], $this->noteContents());
    }

    public function test_a_pr_url_the_card_answers_with_free_text_still_records_the_drop(): void
    {
        // Free text names no pull request the offered one could BE, so the drop is recorded and the text
        // preserved. Only the `.../pull/0` placeholder is treated as absent.
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                'pr_url' => 'see the linked PR',
            ]]]),
        ]);

        $this->handle($this->payload(['stamp_pr_url' => 'https://github.com/owner/repo/pull/261']));

        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('the card keeps `see the linked PR`', $notes[0]);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
    }

    /**
     * The matching bare number must not confirm the offered `pr_url`, or free text would silently count as
     * the SAME pull request and `pr_url` would drop out of the note.
     */
    public function test_a_free_text_pr_url_beside_a_matching_bare_number_still_records_the_url_drop(): void
    {
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                'pr_number' => 7, 'pr_url' => 'see the linked PR',
            ]]]),
        ]);

        $this->handle($this->payload(['stamp_pr' => 7, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/7']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('- `pr_url` — the card keeps `see the linked PR`; this pull request offered `https://github.com/owner/repo/pull/7`', $notes[0]);
        $this->assertStringContainsString('- `pr_number` — the card keeps `7`; this pull request offered `7`', $notes[0]);
        $this->assertStringContainsString("this card's\nexisting `pr_number` is left exactly as it was:", $notes[0]);
    }

    /**
     * The pull request the card's `pr_url` names IS this one, so the default heading, which calls this one
     * a "second pull request", would be false.
     */
    public function test_a_differing_pr_number_beside_a_pr_url_naming_this_pull_request_says_so(): void
    {
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                'pr_number' => 148, 'pr_url' => 'https://github.com/owner/repo/pull/7',
            ]]]),
        ]);

        $this->handle($this->payload(['stamp_pr' => 7, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/7']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' && isset($r['payload']));
        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString("A pull request in `owner/repo` names this card, and the card's `pr_url`\nalready names this pull request — but its `pr_number` holds a different\nnumber, and a stamp never overwrites a value a card holds.", $notes[0]);
        $this->assertStringContainsString('- `pr_number` — the card keeps `148`; this pull request offered `7`', $notes[0]);
        $this->assertStringContainsString('(`kbcard patch --task 5 --pr <number>`)', $notes[0]);
        $this->assertStringNotContainsString('it already names', $notes[0]);
        $this->assertStringNotContainsString('second pull request', $notes[0]);
    }

    /**
     * Free text names no pull request, so "the pull request it already names" would be false.
     * `test_a_kept_pr_url_naming_another_pull_request_withholds_the_pr_number` is the control.
     */
    public function test_a_free_text_pr_url_is_not_called_the_pull_request_the_card_names(): void
    {
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => [
                'pr_url' => 'see the linked PR',
            ]]]),
        ]);

        $this->handle($this->payload(['stamp_pr' => 261, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/261']));

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');
        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString("A pull request in `owner/repo` names this card, but the card's `pr_url` holds a\nvalue that is not a pull-request URL, so it names no pull request, and a stamp\nnever overwrites a value a card holds.", $notes[0]);
        $this->assertStringContainsString('this card keeps the `pr_url` it holds:', $notes[0]);
        $this->assertStringContainsString('- `pr_number` — not written either', $notes[0]);
        $this->assertStringNotContainsString('it already names', $notes[0]);
        $this->assertStringNotContainsString('second pull request', $notes[0]);
    }

    /** Only the `dl_number` was dropped, which says nothing about the card's pull-request refs. */
    public function test_a_dropped_dl_number_alone_says_nothing_about_a_pull_request(): void
    {
        $this->writeWriteback();
        Http::fake([
            self::NOTE_URL => Http::response(['data' => ['id' => 9]], 201),
            '*/tasks/5.json' => Http::response(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => ['dl_number' => 'DL-0099']]]),
        ]);

        $this->handle($this->payload(['stamp_dl' => 'DL-42']));

        $notes = $this->noteContents();
        $this->assertCount(1, $notes);
        $this->assertStringContainsString("A pull request in `owner/repo` names this card, but the card already carries a\ndifferent `dl_number` — and a card carries one of each, first write wins. So\nits `dl_number` was **not** written, and this card keeps the one it holds:", $notes[0]);
        $this->assertStringContainsString('(`kbcard patch --task 5 --dl <DL>`)', $notes[0]);
        $this->assertStringNotContainsString('pull request it already names', $notes[0]);
        $this->assertStringNotContainsString('second pull request', $notes[0]);
    }

    public function test_a_successful_move_records_the_cards_own_board_beside_the_mapped_one(): void
    {
        // `mapped_board` is read from CONFIG, the board the write was meant to reach; `card_board` is read
        // from the card. They are equal on the happy path, but they are two independent readings.
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 49, 'block_reason' => null, 'tags' => []]])   // GET
                ->push(['data' => ['id' => 5]]),   // PATCH
        ] + $this->fakePreload());
        Log::spy();

        $this->handle($this->payload());

        Log::shouldHaveReceived('info')->withArgs(fn (string $m, array $ctx) => $m === 'kanban_move_card: moved'
            && array_key_exists('card_board', $ctx) && array_key_exists('mapped_board', $ctx)
            && $ctx['card_board'] === 8 && $ctx['mapped_board'] === 8);
    }

    public function test_the_move_record_reads_the_cards_own_board_and_is_not_a_second_copy_of_the_mapped_one(): void
    {
        // The CONTROL: a record that renders `mapped_board` into both slots passes the test above, so force
        // the two values APART. A card on a different board never gets this far (MappedBoardGuard refuses
        // it), but the guard accepts the numeric STRING "8" for a mapped board of 8, so a reading of the
        // card gives `'8'` where an echo of the mapping gives int 8.
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => '8', 'workflow_stage_id' => 49]])
                ->push(['data' => ['id' => 5]]),
        ] + $this->fakePreload());
        Log::spy();

        $this->handle($this->payload());

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH');
        Log::shouldHaveReceived('info')->withArgs(fn (string $m, array $ctx) => $m === 'kanban_move_card: moved'
            && $ctx['card_board'] === '8'       // the CARD's spelling, verbatim
            && $ctx['mapped_board'] === 8);     // the CONFIG's, unchanged
    }

    public function test_the_self_heal_stamp_records_both_boards_when_no_move_line_is_emitted(): void
    {
        // The already-in-stage self-heal WRITES and returns before the `moved` line, so this is the
        // delivery's ONLY success record.
        $this->writeWriteback();
        Http::fake([
            '*/tasks/5.json' => Http::sequence()
                ->push(['data' => ['id' => 5, 'board_id' => 8, 'workflow_stage_id' => 52, 'payload' => []]])
                ->push(['data' => ['id' => 5]]),
        ]);
        Log::spy();

        $this->handle($this->payload(['stamp_pr' => 148, 'stamp_pr_url' => 'https://github.com/owner/repo/pull/148']));

        Log::shouldHaveReceived('info')->withArgs(fn (string $m, array $ctx) => $m === 'kanban_move_card: stamped correlation refs'
            && $ctx['card_board'] === 8 && $ctx['mapped_board'] === 8);
    }
}
