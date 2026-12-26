<?php

namespace App\Bridge\Handlers;

use App\Bridge\Contracts\DeclaresWriteOp;
use App\Bridge\Contracts\DurableReaction;
use App\Bridge\Contracts\Handler;
use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\RefusalContext;
use App\Bridge\Writeback\BoardMoverScope;
use App\Bridge\Writeback\CardCollapse;
use App\Bridge\Writeback\CoordCardLanePlacement;
use App\Bridge\Writeback\KanbanClient;
use App\Bridge\Writeback\MappedBoardGuard;
use App\Bridge\Writeback\PinGuard;
use App\Bridge\Writeback\WritebackAlertNotifier;
use App\Bridge\Writeback\WritebackClientFactory;
use App\Bridge\Writeback\WritebackConfig;
use App\Bridge\Writeback\WritebackMapping;
use App\Bridge\Writeback\WriteOp;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

/**
 * Create a kanban card for a coordination ISSUE opened/reopened with a recognized
 * `[PREFIX]` title (DL-198) — the writeback's real-time mover for the coord-card
 * flow, so a tracking card appears immediately instead of waiting for the periodic
 * `reconcile_simple_board` pass. The reconcile stays the backstop: it adopts the
 * bridge-created card by its `id:<sid>` tag, so the bridge stays REGISTRY-FREE.
 *
 * MOVE-LESS — this handler creates and, since DL-341, RESTAMPS A NAME; it never moves
 * or archives a card. (It was CREATE-ONLY through DL-198; the restamp is still not a
 * move.) The bridge as a whole moves coord cards elsewhere: the sibling
 * {@see KanbanCoordCardMoveHandler} (DL-200, opt-in `move_coord_cards`) carries the
 * close→terminal / reopen→revive column moves, and under roundtable #18's partition
 * the reconcile DEFERS to it as the backstop. The reconcile still owns column and
 * lifecycle wherever that opt-in is off. Archival remains the reconcile's alone.
 *
 * The two arms this handler carries, selected by the target's `disposition`:
 *  - ABSENT (the DL-198 default) → the create-if-absent path described below.
 *  - {@see RENAMED_DISPOSITION} (DL-341, the upstream retitle) → restamp the correlated
 *    card's NAME and write nothing else, and only on a card whose name is still
 *    byte-identical to the title the bridge stamped ({@see restampNames} owns that test
 *    and why it is the only safe one). No card → nothing to restamp, and never a create.
 *
 * ⚠ BOTH ARMS HONOUR THE PIN, AND THEY REACH IT BY DIFFERENT ROUTES — state both, because
 * "this handler consults the pin" would hide that only one line here asks. The CREATE
 * arm's post-create duplicate collapse is guarded one layer down:
 * {@see CardCollapse::toSurvivor} took the consult INTO the kernel at DL-340 (card#8523),
 * so a pinned raced twin is not archived on this path even though nothing here asks.
 * DL-341's RESTAMP asks directly, since card#8557 ({@see PinGuard::refusesFieldWrite} in
 * {@see restampNames}) — a `{name}` write with no human in the loop rewrites what the card
 * IS under an operator who froze it, which is the reading that put NAME inside the rule
 * beside a card's stage and lifecycle. ⛔ THAT IS THE WHOLE RULE, NOT A LICENCE TO READ IT
 * WIDER: a field PATCH is refused only for the fields {@see PinGuard::PINNED_FIELDS} names,
 * and the correlation stamps a card carries are deliberately outside it.
 *
 * THE CREATE ARM, in full. Correlation + idempotency key on the `id:<sid>` TAG (the
 * locked contract adoption key): if a card already carries it, skip — which covers
 * redelivery, opened+reopened, AND the bridge-vs-reconcile race (both movers key on
 * the same tag). That read is LIVE-only, so a fourth duplicate source needs its own
 * branch: a thread whose only card was ARCHIVED reads as un-carded, and a reopen would
 * mint a second card over the retire (DL-296). One `archivedOnly` tag search answers
 * it, and {@see retiredTwins} decides on the consumer's partition — a human retire
 * suppresses the create and signals; ONE reroute-archived twin exempts the whole
 * THREAD, exactly as the consumer's set difference does.
 * Otherwise create at the stage {@see CoordCardLanePlacement} resolves (the
 * mapping's `coord_card_stage_id` unless a lane model is configured and governs this
 * issue — an anchored `[TASK]` title, card#6371), then re-read + collapse a raced
 * duplicate via the shared {@see CardCollapse}.
 *
 * DURABLE, with the same transient(→ retry) / permanent(→ alert + log + no-op) split
 * ({@see RefusalContext::isPermanent}) as the other writeback create handler
 * (DL-020/DL-285). Tags at create are `["id:<sid>", "type:<itype>"]` ONLY — `repo:` is
 * omitted (non-critical; the reconcile folds it on its next run).
 *
 * Its permanent refusals are keyed by the coordination ISSUE, not by a card — they fire
 * while *creating* the card — so the alert carries `issue_number` with a null `card_id`
 * (DL-285). See docs/writeback.md's *Which failures signal*.
 */
final class KanbanCoordCardHandler implements DeclaresWriteOp, DurableReaction, Handler
{
    /**
     * The synthetic `outcome` this handler's alerts carry. It has no PR outcome of its
     * own, and the alert dedup tuple is `(repo, outcome, reason)` — so a constant naming
     * the reaction keeps its signals from colliding with the other handlers' on a shared
     * repo (DL-274(3)).
     */
    private const ALERT_OUTCOME = 'coord_card_create';

    /**
     * The consumer's `REROUTE_ARCHIVED_TAG` (`kanban_common.REROUTE_ARCHIVED_TAG`),
     * carried here because the two movers must partition the archived population the
     * SAME way or the bridge would honour a retire the reconcile is about to undo
     * (DL-296). It is stamped by the consumer's reclass pass when it archives a coord
     * twin whose source re-routed to another board — FRAMEWORK bookkeeping, not a human
     * decision — which is why an archived card carrying it does NOT suppress a create:
     * a source that routes BACK must get its card again. The literal is a shared
     * CONTRACT with the consumer (like the `id:<sid>` adoption key), so it is pinned
     * here rather than derived; a consumer that renames it renames it on both sides.
     *
     * ⚠ BOUND — this carve-out covers the CONSUMER's bookkeeping archive only, because
     * that is the only bookkeeping archive that carries a marker. The BRIDGE archives
     * cards too and marks none of them: {@see CardCollapse::toSurvivor} retires a raced
     * duplicate carrying this very `id:<sid>` tag, and `KanbanDependabotCardHandler`
     * retires a dependabot card on `closed_unmerged` (DL-161). A collapse artifact is
     * therefore INDISTINGUISHABLE here from a hand retire. That is harmless for the
     * collapse — it only ever archives the losers of a race whose survivor stays LIVE,
     * so the live pre-check answers first and this branch is never reached — and it
     * bites only if that survivor later leaves the live search (a hard delete), which
     * would leave the thread reading as retired on an archive nobody decided. Stated,
     * not fixed: marking the bridge's own archive is a new cross-system tag the consumer
     * would also have to partition on. Class item card#7222.
     */
    private const REROUTE_ARCHIVED_TAG = 'coord:reroute-archived';

    /**
     * The MOVE-LESS `disposition` of a retitled coordination issue (DL-341) — the sibling
     * of DL-328's `KanbanDependabotCardHandler::RENAMED_OUTCOME`, spelled in this family's
     * own vocabulary (`disposition`, as {@see KanbanCoordCardMoveHandler} uses) because a
     * coord-card target carries no `outcome`. It is a CONSTANT rather than a literal in two
     * files because it is the seam between the classifier that emits the target and the
     * handler that reads it, and it FAILS CLOSED on a typo in only one direction worth
     * stating: a misspelling on either side degrades the target to the CREATE arm, whose
     * `id:<sid>` pre-check finds the existing card and SKIPS — a no-op, not a duplicate
     * mint. The constant is what keeps that from being the thing anyone has to reason about.
     */
    public const RENAMED_DISPOSITION = 'renamed';

    private WritebackAlertNotifier $alerts;

    public function __construct(?WritebackAlertNotifier $alerts = null)
    {
        $this->alerts = $alerts ?? new WritebackAlertNotifier;
    }

    public function writeOp(ReactionTarget $target): WriteOp
    {
        return WriteOp::Write;
    }

    public function handle(ReactionTarget $target, AgentConfig $agent): void
    {
        $p = $target->payload;
        $repo = $p['repo'] ?? null;
        $issueNumber = $p['issue_number'] ?? null;
        $sid = $p['sid'] ?? null;   // null for a non-prefixed issue (#4553 by-ref path)
        $itype = $p['itype'] ?? null;
        $title = $p['title'] ?? null;
        // sid is NO LONGER always required (#4553): a non-prefixed issue carries an empty
        // sid legitimately and is correlated by github_issue by-ref. The remaining fields
        // are always required.
        if (! is_string($repo) || $repo === ''
            || ! is_numeric($issueNumber)
            || ! is_string($itype) || $itype === ''
            || ! is_string($title) || $title === '') {
            // A malformed payload is a deterministic CLASSIFIER bug — permanent, so it
            // must not throw. The repo/issue that would key the alert are part of what
            // is malformed, so each degrades to the empty/null form rather than
            // suppressing the signal.
            $this->alerts->warnAndNotify(
                'coord_card.payload_invalid',
                'kanban_coord_card: malformed payload (repo/issue_number/itype/title); ignoring',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'payload' => $p],
                is_string($repo) ? $repo : '', self::ALERT_OUTCOME, null, 'coord_card_payload_invalid',
                is_numeric($issueNumber) ? (int) $issueNumber : null,
            );

            return;
        }
        $issueNumber = (int) $issueNumber;
        $isPrefixed = is_string($sid) && $sid !== '';

        $writeback = WritebackConfig::loadDefault();
        if ($writeback === null) {
            // Degrades to log-only: with no writeback.json the notifier has no
            // alert_channel to load (docs/writeback.md, *Branch-#3 degradation*). The
            // call is kept so this arm cannot drift out of the paired primitive.
            $this->alerts->warnAndNotify(
                'coord_card.writeback_not_configured',
                'kanban_coord_card: writeback not configured; ignoring',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'repo' => $repo, 'issue' => $issueNumber],
                $repo, self::ALERT_OUTCOME, null, 'writeback_not_configured', $issueNumber,
            );

            return;
        }
        $mapping = $writeback->mappingFor($repo);
        if ($mapping === null || ! $mapping->createCoordCards || $mapping->coordCardStageId === null) {
            // Opt-out / unmapped: permanent refusal — log + no-op (never 5xx-retry a config gap).
            Log::info('kanban_coord_card: repo not mapped or opt-out; ignoring', ['catalog_id' => 'coord_card.repo_not_mapped', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'repo' => $repo, 'issue' => $issueNumber]);

            return;
        }

        // Per-issue correlation keys (#4553). Prefixed → the `id:<sid>` tag (DL-198, shared
        // with the tag-keyed reconcile). Non-prefixed → the github_issue by-ref key, live
        // ONLY under population=all. A card created under `all` stamps EVERY eligible key
        // (tag when prefixed AND issue_number in payload always under `all`), so a prefixed
        // card is dual-keyed and the prefix-change-between-events edge is covered by the
        // unified pre-check below.
        $byRef = $mapping->issuePopulation === WritebackMapping::POPULATION_ALL;
        if (! $isPrefixed && ! $byRef) {
            // No derivable correlation key: a null-sid target under population=prefixed. The
            // classifier never emits this; refuse defensively rather than mint an
            // uncorrelatable card that would re-create on every redelivery.
            $this->alerts->warnAndNotify(
                'coord_card.no_correlation_key',
                'kanban_coord_card: malformed payload (empty sid with population=prefixed — no correlation key); ignoring',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'payload' => $p],
                $repo, self::ALERT_OUTCOME, null, 'coord_card_no_correlation_key', $issueNumber,
            );

            return;
        }

        $tag = $isPrefixed ? "id:{$sid}" : null;
        $client = WritebackClientFactory::make();   // throws (→ 5xx) on a missing/insecure token
        try {
            // Upstream RETITLE (DL-341) → restamp the name and return. Placed FIRST inside
            // the try: everything below it decides whether to MINT a card, and this arm
            // never mints one — it only ever corrects a name that already exists, so the
            // create's archived-twin read and post-create collapse are not its questions.
            if (($p['disposition'] ?? null) === self::RENAMED_DISPOSITION) {
                $this->restampNames($client, $mapping, $tag, $p['name_from'] ?? null, $title, $repo, $issueNumber);

                return;
            }

            // Unified pre-check: skip if EITHER derivable key already resolves a card. The
            // tag covers redelivery / opened+reopened / the bridge-vs-reconcile race (both
            // movers key on the same tag). The by-ref key (under `all`) additionally covers
            // the non-prefixed population AND the prefix-change edge (a card first created
            // non-prefixed is dual-discoverable once a later prefixed event stamps the tag).
            if ($tag !== null && $client->cardsByTag($mapping->boardId, $tag) !== []) {
                Log::info('kanban_coord_card: card already exists for tag; skipping', ['catalog_id' => 'coord_card.exists_for_tag', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'repo' => $repo, 'issue' => $issueNumber, 'tag' => $tag]);

                return;
            }
            if ($byRef && $client->correlateIssue($mapping->boardId, $issueNumber, $repo) !== []) {
                Log::info('kanban_coord_card: card already exists for issue by-ref; skipping', ['catalog_id' => 'coord_card.exists_for_issue_ref', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'repo' => $repo, 'issue' => $issueNumber]);

                return;
            }
            // Both reads above are LIVE-only (kanban excludes archived rows), so a thread
            // whose ONLY card was RETIRED reads as un-carded and a reopen would mint a
            // second card over the retire (DL-296). Ask the archive side explicitly, and
            // only here — this is the last branch before the create, so the extra search
            // is paid once per card the handler was about to mint, never on a skip.
            if ($tag !== null) {
                $retired = self::retiredTwins($client->cardRowsByTag($mapping->boardId, $tag, true));
                if ($retired !== []) {
                    $this->alerts->warnAndNotify(
                        'coord_card.archived_twin',
                        'kanban_coord_card: the only card for this thread is ARCHIVED (a deliberate retire, and archival is not the bridge\'s to undo) — NOT creating a replacement; unarchive that card if the thread is live again',
                        ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'repo' => $repo, 'issue' => $issueNumber, 'tag' => $tag, 'archived_card_ids' => $retired],
                        $repo, self::ALERT_OUTCOME, null, 'coord_card_archived_twin', $issueNumber,
                    );

                    return;
                }
            }

            // Churn-avoidance fields mirror the reconcile's build_create so its next pass
            // doesn't update-churn them: description, priority (brief⇒1), and the issue
            // URL. external_id is intentionally NOT set — build_create omits it and
            // kanban's (board_id, external_id) uniqueness would 422 a colliding issue
            // number on a multi-repo coord board; external_link carries the correlation.
            // Stamp every eligible key: the id: tag when prefixed; issue_number in payload
            // under `all` (so the by-ref index finds it — the ref derives from that payload
            // key, verified live). Under the prefixed default this is byte-identical DL-198
            // (empty payload, [id:,type:] tags).
            $tags = ["type:{$itype}"];
            if ($isPrefixed) {
                array_unshift($tags, "id:{$sid}");
            }
            $payload = $byRef ? ['issue_number' => $issueNumber] : [];
            $stageId = $this->createStage($mapping, $title, $p, $repo, $issueNumber);

            $newId = $client->createCard(
                $mapping->boardId,
                $stageId,
                $title,
                $payload,
                $tags,
                $mapping->swimlaneId,
                "Coordination thread {$repo}#{$issueNumber}",
                $itype === 'brief' ? 1 : 0,
                "https://github.com/{$repo}/issues/{$issueNumber}",
            );
            Log::info('kanban_coord_card: created', ['catalog_id' => 'coord_card.created', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'card_id' => $newId, 'board' => $mapping->boardId, 'stage' => $stageId, 'swimlane' => $mapping->swimlaneId, 'sid' => $sid, 'issue' => $issueNumber, 'population' => $mapping->issuePopulation]);

            // Close the check-then-create race (like the dependabot path): re-read by each
            // eligible key and collapse a duplicate a concurrent delivery (or the reconcile)
            // minted. Deterministic survivor ⇒ racing workers converge.
            if ($tag !== null) {
                // The ROW-returning twin of the ids-only `cardsByTag` the pre-check uses.
                // Same one GET, so carrying the board through the collapse costs nothing —
                // it is the ids-only PROJECTION, not the request, that was discarding it.
                // The twin does NOT carry `correlationList`'s no-card-collection diagnostic
                // (DL-026), and nothing is lost: reaching this line means the pre-check's
                // `cardsByTag` ran on the same board+tag in this same delivery and already
                // warned if kanban answered a body with no `data` collection.
                $live = $this->onMappedBoard($client->cardRowsByTag($mapping->boardId, $tag), $mapping, $repo, $issueNumber);
                if (count($live) > 1) {
                    CardCollapse::toSurvivor($client, $live, 'kanban_coord_card', $repo, ['repo' => $repo, 'issue' => $issueNumber, 'tag' => $tag], $mapping);
                }
            }
            if ($byRef) {
                $liveRef = $client->correlateIssue($mapping->boardId, $issueNumber, $repo);
                if (count($liveRef) > 1) {
                    // Only this arm pays a read per card, and only on a create RACE: by-ref
                    // projects to ids and its board rides in the URL PATH, so there is no row
                    // to re-check without one. Paid where >1 card already means something went
                    // wrong, never on the ordinary single-card path.
                    $rows = $this->onMappedBoard(array_map(fn (int $id) => $client->getCard($id), $liveRef), $mapping, $repo, $issueNumber);
                    if (count($rows) > 1) {
                        CardCollapse::toSurvivor($client, $rows, 'kanban_coord_card', $repo, ['repo' => $repo, 'issue' => $issueNumber, 'ref' => "github_issue:{$issueNumber}"], $mapping);
                    }
                }
            }
        } catch (RequestException $e) {
            // A permanent refusal → alert + log + no-op; anything else is transient and throws (a rate limit is retried by the owed-write queue — RefusalContext::isPermanent).
            if (RefusalContext::isPermanent($e)) {
                // FLAT reason, unlike the card-keyed handlers': this one catch spans the
                // correlation READS and the create WRITE, so a status-split
                // `403_not_writable_by_this_token` would be wrong-but-specific on a
                // refused read. The status and kanban's own words are in `body`.
                $this->alerts->warnAndNotify(
                    'coord_card.create_4xx',
                    'kanban_coord_card: kanban refused (4xx) — ignoring (see `body` for the reason kanban gave)',
                    ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'repo' => $repo, 'issue' => $issueNumber] + RefusalContext::from($e),
                    $repo, self::ALERT_OUTCOME, null, 'coord_card_create_4xx', $issueNumber,
                );

                return;
            }
            throw $e;
        }
    }

    /**
     * Restamp the card name of a retitled coordination issue (DL-341) — the sibling of
     * DL-328's dependabot arm, and the second name write the bridge makes after create
     * (DL-328's is the first). Without it a coord card keeps the title its issue carried at open forever,
     * so every reader that keys on the card title sees a string the thread has moved on
     * from.
     *
     * ⭐ THE OWNERSHIP TEST IS BYTE-EQUALITY WITH WHAT THE BRIDGE ITSELF STAMPED, and it is
     * the reason this is not the naive "always write the upstream title onto the card" fix,
     * which must not be built: the classifier delivers the issue title on every subsequent
     * event, so an unconditional write would silently destroy a deliberate human rename on
     * the next webhook — trading a stale machine name for a destroyed human one. `$nameFrom`
     * is GitHub's `changes.title.from`: the title as it stood before this edit, which is
     * exactly the string the bridge stamped when it minted the card. A card whose name still
     * equals it byte for byte has been touched by nobody since; a card whose name differs by
     * so much as a space has an author other than this bridge and is LEFT ALONE. No
     * heuristic reads the name's shape.
     *
     * ⚑ IT WRITES `name` AND MOVES NOTHING, AND THAT IS A RULING, not an omission — the one
     * the card asked to be decided and tested. `CoordLaneStages::governs()`
     * gates the lane model on the ANCHORED TITLE (`[TASK]`), so a retitle across that prefix
     * changes which model would govern the issue: `[QUERY] x` → `[TASK] x` makes it
     * lane-governed, and the reverse un-governs it. Re-deriving a stage here is REFUSED for
     * three reasons that agree: (1) a coord-card MOVE is a separate opt-in
     * (`move_coord_cards` / `coord-card-move`, DL-200) and this arm runs under
     * `create_coord_cards` — moving on it would make the create-family handler a mover on an
     * opt-in that never granted one; (2) a title edit DECLARES NO LANE, so the derivation
     * would land on `CoordLaneStages::DEFAULT_LANE` for any
     * issue carrying no `stage:*` label and DEMOTE the card to `later` on a rename — exactly
     * the invented sequencing decision the `coord-card-relane` family excludes the
     * `unlabeled` action to avoid (card#6393); (3) in the un-governing direction the only
     * available target is the mapping's FIXED `coord_card_stage_id`, which is a REWRITE of
     * wherever the card currently sits — the very harm the lane model exists to stop.
     * A `stage:*` label edit is what states a lane, and `coord-card-relane` already carries
     * it. Pinned by `KanbanCoordCardHandlerTest::test_a_retitle_across_the_lane_model_gate_writes_the_name_and_never_a_stage`.
     *
     * ⚠ ITS BOUND, disclosed rather than papered over: the evidence lives on the RENAME
     * EVENT. A retitle the bridge never received (it was down, or the repo opted in
     * afterwards) leaves a card whose name matches no `from` string anyone can produce
     * later, so this leg CANNOT repair it and deliberately does not try; the periodic
     * reconcile is the backstop that owns already-wrong cards.
     *
     * A rename target with no ownership evidence — no `name_from`, no change, or no
     * `id:<sid>` correlation key — is a deterministic CLASSIFIER bug: permanent, so it
     * alerts + no-ops rather than throwing. It is checked HERE and not only at the emit site
     * because a handler is a published extension point (docs/customization.md): another
     * classifier can emit this target, and the failure this refuses is a card renamed to the
     * WRONG string, which no later event corrects.
     *
     * ⚠ THE CARD SET IS BOARD- AND TAG-SCOPED, EXACTLY AS THE CREATE ARM'S PRE-CHECK IS, and
     * is deliberately not additionally repo-attributed the way the dependabot arm's is (it
     * has a `pr_url` to attribute by; an `id:<sid>` is not repo-qualified). So on a coord
     * board shared by two repos, a colliding `id:QUERY-4` is separated by the byte-equality
     * test alone. ⚠ THE SCOPE IS INHERITED FROM THE CREATE ARM; THE COST OF A COLLISION IS
     * NOT THE SAME, and flattening the two into "inherited, not widened" would understate it:
     * on the create arm a colliding foreign card makes the pre-check SKIP — nothing is
     * written — while here it is a WRITE onto that other repo's card. Same correlation scope,
     * a different failure mode, with the ownership test the only thing between them: two
     * repos' issues would have to carry the same previous title for the wrong card to be
     * written.
     *
     * ⚑ ON >1 CORRELATED CARD THIS RESTAMPS EVERY MATCHING ONE, and does NOT collapse — the
     * same ruling as DL-328 Decision 5, for the same reason: a create-race duplicate carries
     * the same bridge-stamped name as its twin, so restamping only a survivor would leave
     * the other asserting the stale title, while retiring it belongs to the create path's
     * own collapse. The ownership test is applied per card, so a race pair one of whose
     * cards a human renamed still writes to the other alone.
     *
     * ⛔ "EVERY MATCHING ONE" IS BOUNDED BY THE SHARED 4xx CATCH: a per-card refusal (a 404
     * on a card deleted between the search and the patch) unwinds out of this loop to
     * {@see handle}'s `catch`, which alerts and returns — so a permanent refusal on the
     * FIRST card of a pair leaves the second unwritten. Left as it is rather than caught per
     * card: the refusal is loud, the arm is idempotent under redelivery, and a shared cause
     * (a 403 on the token) would refuse both anyway.
     */
    private function restampNames(KanbanClient $client, WritebackMapping $mapping, ?string $tag, mixed $nameFrom, string $title, string $repo, int $issueNumber): void
    {
        if ($tag === null || ! is_string($nameFrom) || $nameFrom === '' || $title === $nameFrom) {
            $this->alerts->warnAndNotify(
                'coord_card.rename_payload_invalid',
                'kanban_coord_card: malformed rename payload (name_from/title/sid); no name written',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'repo' => $repo, 'issue' => $issueNumber],
                $repo, self::ALERT_OUTCOME, null, 'coord_card_rename_payload_invalid', $issueNumber,
            );

            return;
        }
        // ONE board-scoped tag search, and its ROWS are the read: they carry both the `name`
        // this arm compares and the `board_id` the DL-298 gate re-checks, so nothing here
        // needs the unscoped per-id `getCard` the create path's by-ref collapse pays for.
        foreach ($this->onMappedBoard($client->cardRowsByTag($mapping->boardId, $tag), $mapping, $repo, $issueNumber) as $cardId => $card) {
            $name = $card['name'] ?? null;
            if (! is_string($name) || $name !== $nameFrom) {
                // ⛔ THE RECORD STATES THE FACT AND NAMES NO AUTHOR, because this branch has
                // more than one innocent history and cannot tell them apart. A human (or the
                // reconcile) renaming the card is the case the gate exists for — but a GitHub
                // REDELIVERY of this same edit reaches here too, and there the name it found
                // is the one THIS bridge wrote a moment ago. Accusing a writer would be
                // wrong-but-specific on the redelivery path (DL-314's shape), so the text
                // reports only what was compared. Info, not warn: on every one of those
                // histories the no-op is the designed outcome, not a failure.
                Log::info('kanban_coord_card: card name is not `changes.title.from`; not restamped', ['catalog_id' => 'coord_card.rename_not_ours', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'card_id' => $cardId, 'repo' => $repo, 'issue' => $issueNumber, 'tag' => $tag] + MappedBoardGuard::boardContext($card, $mapping));

                continue;
            }
            $fields = ['name' => $title];
            // The DL-178 human hold, widened to a NAME write on card#8557. Taken here, per
            // card, AFTER the ownership test above: a card whose name is not the one this
            // bridge stamped has no write to refuse, and an alert there would report a
            // permanent failure that did not happen. The hold reaches a `{name}` write
            // because a restamp with no human in the loop rewrites what the card IS under
            // an operator who froze it; the correlation stamps a card carries are outside
            // the rule by the same reading — {@see PinGuard::PINNED_FIELDS} owns it.
            if (PinGuard::refusesFieldWrite(
                $this->alerts, $card, $fields, 'kanban_coord_card', 'name restamp', $cardId, $repo,
                self::ALERT_OUTCOME,
                ['issue' => $issueNumber, 'tag' => $tag] + MappedBoardGuard::boardContext($card, $mapping),
                $issueNumber,
            )) {
                continue;
            }
            $client->patchCard($cardId, $fields);
            // Group-B (card#7211/card#7212): the card came out of a board-scoped SEARCH, so
            // its own board is recorded beside the write that landed on it.
            Log::info('kanban_coord_card: restamped name from the upstream retitle', ['catalog_id' => 'coord_card.renamed', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'card_id' => $cardId, 'repo' => $repo, 'issue' => $issueNumber, 'tag' => $tag] + MappedBoardGuard::boardContext($card, $mapping));
        }
    }

    /**
     * The rows that are on the repo's mapped board, as the `id => card` map
     * {@see CardCollapse::toSurvivor} consumes — every other row is REFUSED and reported
     * through `MappedBoardGuard` (DL-298, card#7211), never silently dropped.
     *
     * ⛔ WHY A COLLAPSE NEEDS THIS AT ALL, and why it is not the same worry as a stray
     * archive: the tie-break keeps the LOWEST id, and card ids are allocated GLOBALLY
     * across every board on the instance. So one foreign row in the set does not merely
     * add an archive — if its id is lower it WINS, and the card this handler just created
     * is the one retired. The refusal set is empty while the search is scoped (measured),
     * which is exactly why the guard has to be structural rather than observational.
     *
     * A row kanban answered without a readable `id` cannot be written to or reported on,
     * so it is dropped here; it is not a member of any write set either way.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function onMappedBoard(array $rows, WritebackMapping $mapping, string $repo, int $issueNumber): array
    {
        $kept = [];
        foreach ($rows as $row) {
            if (! is_numeric($row['id'] ?? null)) {
                continue;
            }
            $id = (int) $row['id'];
            if (MappedBoardGuard::refuses($this->alerts, $row, $mapping, 'kanban_coord_card', $id, $repo, self::ALERT_OUTCOME, $issueNumber)) {
                continue;
            }
            $kept[$id] = $row;
        }

        return $kept;
    }

    /**
     * The archived cards that represent a DELIBERATE RETIRE, out of the rows an
     * `archived=1` tag search returned (DL-296) — the bridge's copy of the consumer's
     * `archived_stable_ids(...) - reroute_archived_stable_ids(...)` partition, so one
     * hazard keeps one rule across both movers.
     *
     * A retire is the DEFAULT reading of an archived card, and only the consumer's own
     * reroute tag exempts — but the exemption is per THREAD, not per card, because the
     * consumer's is: both of its helpers project the card set down to STABLE-IDS before
     * the subtraction, so a sid holding one reroute-tagged archived card and one
     * untagged one is in BOTH sets, the difference removes it, and the reconcile
     * CREATES. All rows here carry one `id:<sid>` tag by construction (they came from a
     * search on it), so "any reroute-tagged row" IS that sid's membership in the
     * subtrahend. One tagged row therefore empties the result and the create fires.
     *
     * ⚠ This is the ONE cell where the naive per-card spelling would disagree, and the
     * disagreement is not a stricter reading — it is a refusal the reconcile's very next
     * pass UNDOES: the bridge would decline, alert *"unarchive that card if the thread is
     * live again"*, and the reconcile would mint a fresh card anyway, leaving the alert's
     * remedy wrong and the suppression pointless. Matching the consumer is also the
     * cheaper claim to keep true (card#7169, review R-M1).
     *
     * Returns the retired ids rather than a bool because the caller names them in the
     * signal, so an operator can see which card to unarchive.
     *
     * Every row here is archived by construction (the caller passes `archivedOnly`), so
     * this re-tests only the tag. A row kanban answered without an `id` is still a
     * retire — dropping it would silently un-suppress the create — and reports as `0`.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<int>
     */
    private static function retiredTwins(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $tags = $row['tags'] ?? null;
            if (is_array($tags) && in_array(self::REROUTE_ARCHIVED_TAG, $tags, true)) {
                // The whole THREAD is exempt — discard anything already collected, so the
                // answer cannot depend on the order kanban happened to return the rows in.
                return [];
            }
            $id = $row['id'] ?? null;
            $ids[] = is_numeric($id) ? (int) $id : 0;
        }

        return $ids;
    }

    /**
     * The stage a new coord card is created in (card#6371): the lane the issue's
     * `stage:*` label DECLARES, when this mapping configures the board's lane model
     * and the lane model governs this issue — else the mapping's fixed
     * `coord_card_stage_id`, which is byte-identical DL-198.
     *
     * Why derive it at all: the fixed stage is not a placement on a lane-model board,
     * it is a REWRITE. The consumer's `kanban-writeback` pass runs before its
     * issues-sync and maps the card's lane back onto the issue's `stage:*` label, so
     * pinning every card here silently overwrites the priority the issue already
     * states (measured on the reference install: 9 issues flipped to `stage:now` —
     * card#6348 (reporter's install, sola), not a card on this repo's board).
     *
     * The resolution itself is {@see CoordCardLanePlacement}, shared with the move
     * handler's revive and relane legs so the three writes cannot disagree about where
     * a `[TASK]` belongs (card#6393). What stays here is the WARN, which the primitive
     * deliberately does not carry.
     *
     * The unresolvable arm is a DECISION, not a fail-quiet: a `stage:*` label naming a
     * lane the operator's map does not carry is SKIPPED (the scan continues to the
     * issue's next declared lane, then to the default) and WARNs naming it, so the
     * config gap is visible in the log of the very create it affected. Refusing the
     * create would leave the thread untracked over a priority hint; creating at the
     * fixed stage would put the card back in exactly the lane this path exists to stop
     * imposing.
     *
     * @param  array<mixed>  $p  the reaction-target payload (its `labels` key is the
     *                           issue's labels; a target that carries none resolves like
     *                           an unlabelled issue — see
     *                           {@see CoordCardLanePlacement::labelsFrom()} for why that
     *                           is a boundary read and not back-compat)
     */
    private function createStage(WritebackMapping $mapping, string $title, array $p, string $repo, int $issueNumber): int
    {
        // coordCardStageId is non-null here — handle() refuses the target otherwise.
        $placement = CoordCardLanePlacement::resolve($mapping, (int) $mapping->coordCardStageId, $title, CoordCardLanePlacement::labelsFrom($p));
        if ($placement['unmapped'] !== []) {
            // The skipped lanes and the mapped set are CONTEXT, not interpolation: the
            // DL-285 refusal-signal guard keys its accounted-for list on the message
            // literal, and an interpolated message degrades that key to a line number.
            Log::warning('kanban_coord_card: the issue declares a lane that is not mapped in coord_card_lane_stage_ids — creating in the next mapped lane it declares, else the default lane; add the lane to the mapping if this board has that column', ['catalog_id' => 'coord_card.lane_unmapped', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'write', 'repo' => $repo, 'issue' => $issueNumber, 'unmapped_lanes' => $placement['unmapped'], 'created_in_lane' => $placement['lane'], 'mapped_lanes' => array_keys($mapping->coordCardLaneStageIds ?? [])]);
        }

        return $placement['stage'];
    }
}
