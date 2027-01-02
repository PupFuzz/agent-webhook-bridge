<?php

namespace App\Bridge\Handlers;

use App\Bridge\Contracts\DeclaresWriteOp;
use App\Bridge\Contracts\DurableReaction;
use App\Bridge\Contracts\Handler;
use App\Bridge\Dispatch\ReactionTarget;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\ExternalReferenceNormalizer;
use App\Bridge\Support\ForeignText;
use App\Bridge\Support\RefusalContext;
use App\Bridge\Support\RevertGrammar;
use App\Bridge\Writeback\BoardMoverScope;
use App\Bridge\Writeback\GitHubReadClient;
use App\Bridge\Writeback\GitHubReadLeg;
use App\Bridge\Writeback\GitHubTokenFileConsumer;
use App\Bridge\Writeback\GitHubTokenResolver;
use App\Bridge\Writeback\KanbanClient;
use App\Bridge\Writeback\MappedBoardGuard;
use App\Bridge\Writeback\PinGuard;
use App\Bridge\Writeback\ProgramCardGuard;
use App\Bridge\Writeback\PrOutcome;
use App\Bridge\Writeback\PullRequestOrigin;
use App\Bridge\Writeback\ReleaseGateHold;
use App\Bridge\Writeback\RevertSourceGuard;
use App\Bridge\Writeback\TrackedCardRef;
use App\Bridge\Writeback\TrackedRefKind;
use App\Bridge\Writeback\WritebackAlertNotifier;
use App\Bridge\Writeback\WritebackClientFactory;
use App\Bridge\Writeback\WritebackConfig;
use App\Bridge\Writeback\WritebackMapping;
use App\Bridge\Writeback\WriteOp;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

/**
 * Promote-on-release (DL-207 / card-4483) — the steady-state Shipped→Released transition
 * a card-first board otherwise never gets. Base=dev feature PRs move a card to Shipped
 * (`stages.merged`) but never fire a `merged_to_main` event of their own; their commits
 * reach `main` only when a later release PR (`release/vX → main`) merges. On THAT merge
 * (the `merged_to_main` outcome the classifier detects), this handler scans the mapped
 * board and promotes every Shipped card whose merged PR's commit is now reachable from
 * `main` to Released (`stages.merged_to_main`). It IS "the promote workflow" bridge:reconcile
 * defers this transition to (ReconcileCommand excludes merged_to_main from move-in).
 *
 * DURABLE (survives the DL-203 echo/signal strip, so an agent-merged release still promotes)
 * and IDEMPOTENT (a promoted card leaves the Shipped filter, so a retry — the owed-write queue's,
 * after a mid-scan transient throw; GitHub never redelivers, DL-183 — re-scans and moves
 * nothing already done; no double-move).
 *
 * Reachability, not a dev-only proxy: promote iff
 * `compareStatus(merge_commit_sha, RELEASE_BASE)` ∈ {ahead, identical} — a POSITIVE "is the
 * sha on main" test, gated on `merged === true` (an OPEN PR carries a non-null test-merge sha
 * on no branch). Correct for this fleet's merge-commit releases (a squash-to-dev sha becomes
 * reachable from main via the release merge-commit); a squash/rebase RELEASE merge rewrites
 * shas so no sha ever joins main and nothing promotes — a documented, unguardable precondition.
 * A repo whose release gate owns Released ({@see ReleaseGateHold}, DL-507) is not scanned at all.
 *
 * Failure posture mirrors KanbanMoveCardHandler's transient/permanent split: a permanent gap
 * (no writeback config, no GitHub token, a permanent refusal per card) is a durable-alert +
 * loud-log + no-op (never a 5xx-storm of an unfixable event); a transient failure THROWS at
 * once — UNLESS it is a RATE LIMIT (card#10849 / DL-440, operator ruling 2026-09-29): a
 * rate-limited source is called no further THIS RUN (`$rateLimited`, keyed by source), the
 * OTHER source keeps running for every remaining candidate, the paused source is named in the
 * `scan complete` log line, and the first such refusal is rethrown once AFTER the whole loop —
 * so the owed-write queue holds this whole target as ONE owed row and retries the scan, which
 * by then re-reads whatever the paused source could not answer live. Recovery from a permanent gap: fix it → the NEXT release event re-scans
 * (a stranded card is still at Shipped). There is no reconcile backstop for this transition, so the gaps
 * are made LOUD (durable alert + bridge:check warn), not a log grep.
 *
 * SECURITY (unchanged from KanbanMoveCardHandler): board + stages come exclusively from
 * operator `writeback.json`; the webhook only triggers a scan for a configured repo; moves are
 * forward-only Shipped→Released. Released is the operator's configured terminal stage.
 */
final class KanbanPromoteReleasedHandler implements DeclaresWriteOp, DurableReaction, GitHubTokenFileConsumer, Handler
{
    /**
     * Per-request GitHub timeout — TIGHTER than reconcile's human-interactive 15s because
     * this runs inside a synchronous webhook, up to MAX_CANDIDATES × 2 reads deep; a slow
     * GitHub must not stack past the FPM request ceiling.
     */
    public const RUNTIME_GITHUB_TIMEOUT_SECONDS = 8;

    /**
     * Max candidates scanned per event (each costs getPull + compareStatus, and a revert the reads
     * that find whose work it reverts). Steady-state N is tiny (a handful shipped between releases); the cap bounds a first-adoption backlog to
     * a safe synchronous cost. Overflow is not stranded: promoted cards leave the Shipped
     * filter, so successive release events drain a >cap backlog — the cap only defers, and
     * the overflow is alerted.
     */
    public const MAX_CANDIDATES = 40;

    /** The two sources a scan calls — the keys of its per-run rate-limit record. */
    private const SOURCE_GITHUB = 'github';

    private const SOURCE_KANBAN = 'kanban';

    private WritebackAlertNotifier $alerts;

    private ReleaseGateHold $releaseGate;

    private RevertSourceGuard $revertSource;

    public function __construct(?WritebackAlertNotifier $alerts = null)
    {
        $this->alerts = $alerts ?? new WritebackAlertNotifier;
        $this->releaseGate = new ReleaseGateHold($this->alerts);
        $this->revertSource = new RevertSourceGuard($this->alerts);
    }

    public static function fileTokenLeg(): string
    {
        return 'promote-on-release (DL-207)';
    }

    /** Every repo whose mapping switches promote-on-release on. */
    public static function fileTokenRepos(?WritebackConfig $writeback): array
    {
        $repos = [];
        foreach ($writeback === null ? [] : $writeback->mappings as $repo => $mapping) {
            if ($mapping->promoteOnRelease) {
                $repos[] = (string) $repo;
            }
        }

        return $repos;
    }

    public static function fileTokenWrites(): array
    {
        return [];
    }

    /** Each candidate's pull request, then a compare of its merge commit with the release base. */
    public static function fileTokenReads(): array
    {
        return [GitHubReadLeg::Pulls, GitHubReadLeg::Compare];
    }

    public function writeOp(ReactionTarget $target): WriteOp
    {
        return WriteOp::Move;
    }

    public function handle(ReactionTarget $target, AgentConfig $agent): void
    {
        $repo = $target->payload['repo'] ?? null;
        if (! is_string($repo) || $repo === '') {
            // The repo that keys the dedup tuple is what is missing, so this arm degrades
            // to the empty repo rather than suppressing the signal — the same shape the
            // move handler's payload arms use.
            $this->alerts->warnAndNotify(
                'promote_released.repo_invalid',
                'kanban_promote_released: payload.repo is missing or not a string; ignoring',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'payload' => $target->payload],
                '', 'promote_on_release', null, 'promote_repo_invalid',
            );

            return;
        }

        $writeback = WritebackConfig::loadDefault();
        if ($writeback === null) {
            // Degrades to log-only (docs/writeback.md, *Branch-#3 degradation*); the call
            // is kept so this arm cannot drift out of the paired primitive.
            $this->alerts->warnAndNotify(
                'promote_released.writeback_not_configured',
                'kanban_promote_released: writeback is not configured (no writeback.json); ignoring',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'repo' => $repo],
                $repo, 'promote_on_release', null, 'writeback_not_configured',
            );

            return;
        }
        $mapping = $writeback->mappingFor($repo);
        if ($mapping === null || ! $mapping->promoteOnRelease) {
            Log::info('kanban_promote_released: repo not configured for promote_on_release; ignoring', ['catalog_id' => 'promote_released.repo_not_mapped', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'repo' => $repo]);

            return;
        }

        $shipped = $mapping->stageFor('merged');
        $released = $mapping->stageFor('merged_to_main');
        if ($shipped === null || $released === null) {
            // DELIBERATELY LOG-ONLY, and the only arm of the DL-274 class that is (card#5968).
            // This is TYPE-NARROWING, not a refusal an operator can hit: WritebackConfig::load
            // rejects a promote_on_release mapping missing either stage, and validates every
            // stage value as numeric — so no config that reaches here can leave either null.
            // An alert on a branch that cannot fire is a decoration, and it could never be
            // seen to fail (canon #9). Recorded in docs/writeback.md's *Still log-only*.
            Log::warning('kanban_promote_released: mapping is missing the Shipped and/or Released stage; ignoring', ['catalog_id' => 'promote_released.stages_missing', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'repo' => $repo]);

            return;
        }
        if ($shipped === $released) {
            Log::info('kanban_promote_released: Shipped and Released map to the same stage — nothing to promote', ['catalog_id' => 'promote_released.stages_identical', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'repo' => $repo]);

            return;
        }

        // The first RUNTIME GitHub-read dependency, resolved as every receiver leg resolves
        // it (DL-456): the repo's write_token_path, the coord credential store, the single
        // file — never GH_TOKEN, which FPM does not have. The resolver asks the store with
        // the CONFIGURED spelling (`[git-credential-map]` is case-sensitive, card#7124), so
        // the payload's spelling is safe to pass. Unresolved ⇒ permanent config gap: durable
        // alert + loud log + no-op (never 5xx-storm an unfixable event).
        $resolution = GitHubTokenResolver::forWriteback($writeback)->resolveFor($repo);
        if (! $resolution->ok()) {
            $this->alerts->warnAndNotify(
                'promote_released.no_github_token',
                'kanban_promote_released: no GitHub read token for repo — cannot verify commit reachability; skipping (map the repo in the coord credential store, set its write_token_path, or place <secret_dir>/github/token — `bridge:check` names which source failed)',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'repo' => $repo, 'reason' => $resolution->problem, 'token_source' => $resolution->sourceLabel()],
                $repo, 'promote_on_release', null, 'promote_no_github_token',
            );

            return;
        }
        $github = new GitHubReadClient((string) $resolution->token, self::RUNTIME_GITHUB_TIMEOUT_SECONDS);
        // Asked once per scan and before the board read: a repo whose release gate owns Released
        // gets no promote from this leg at all (DL-507).
        if ($this->releaseGate->holdsWith($github, $resolution->sourceLabel(), 'kanban_promote_released', $repo, 'promote_on_release', null)) {
            return;
        }
        $kanban = WritebackClientFactory::make();   // throws (→ 5xx) on a missing/insecure writeback token

        $read = $kanban->readBoardCards($mapping->boardId);
        if ($read->truncated) {
            // The board read hit the page ceiling (MAX_PAGES × SEARCH_LIMIT): cards beyond it
            // are invisible to this scan. Unlike the cap/token gaps, a truncation-stranded card
            // is NOT re-reached next release (its id-desc position only recedes). Proceed on the
            // partial view (recent Shipped candidates are on the early pages), but make the
            // incompleteness LOUD — this leg has no reconcile backstop.
            $this->alerts->warnAndNotify(
                'promote_released.board_truncated',
                'kanban_promote_released: board read hit the page ceiling — cards beyond it are invisible to this scan and will not be promoted (they do not self-heal on the next release)',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'repo' => $repo, 'board' => $mapping->boardId],
                $repo, 'promote_on_release', null, 'promote_board_truncated',
            );
        }
        $refs = new ExternalReferenceNormalizer;

        // Candidates: at the Shipped stage EXACTLY, tooling-managed (a PR reference), not
        // pinned (mirror the reconcile's human-hold skip), and attributable to THIS repo — a
        // `pr_url` naming it. A bare pr_number names no repo on any board (DL-429) and is
        // skipped exactly as bridge:reconcile skips it. DL-only cards have no PR to read a
        // merge_sha from (the same PR-driven boundary the reconcile draws).
        $candidates = [];
        foreach ($read->cards as $card) {
            if (($card['workflow_stage_id'] ?? null) !== $shipped || PinGuard::isPinned($card)) {
                continue;
            }
            $cardId = is_numeric($card['id'] ?? null) ? (int) $card['id'] : null;
            if ($cardId === null) {
                continue;
            }
            // DL-298 / card#7211: the row came out of a `q=board_id=<b>` search, and the
            // scoping is honoured by the SERVER — so this re-check refuses nothing today.
            // That is the point: it makes the scope a property of the RESULT rather than of
            // the call, so a `q=`→top-level hoist (which filters in a manual test, because
            // `board_id` happens to be recognised there too, and takes the next filter
            // hoisted beside it silently out of the query) cannot promote a card off
            // another tenant's board. Run BEFORE anything below reads or alerts on the row
            // (including the DL-429 bare-number alert next) — a row this guard has not yet
            // cleared must never be spoken about or acted on, on the same boundary
            // discipline as everywhere else this guard is called.
            if (MappedBoardGuard::refuses($this->alerts, $card, $mapping, 'kanban_promote_released', $cardId, $repo, 'promote_on_release')) {
                continue;
            }
            $payload = is_array($card['payload'] ?? null) ? $card['payload'] : [];
            $ref = TrackedCardRef::fromPayload($payload, $refs);
            $prNumber = $this->prForRepo($ref, $repo, $refs);
            if ($ref->kind === TrackedRefKind::BarePrNumber) {
                // DL-429: this card was promotable by its bare number until the number stopped
                // being attributed to the board's sole repo. Skipped, never read against this
                // repo — and said, because this leg has no reconcile backstop: a card that
                // stays at Shipped in silence is the failure this handler's other skips name.
                $this->alerts->warnAndNotify(
                    'promote_released.bare_pr_number',
                    'kanban_promote_released: a Shipped card carries a bare pr_number and no pr_url naming its pull request, so which repo that number belongs to is unknown — skipping card (stamp the pr_url, e.g. `kbcard patch --task <id> --pr-url <url>`)',
                    ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $cardId, 'repo' => $repo, 'pr_number' => $ref->prNumber],
                    $repo, 'promote_on_release', $cardId, 'promote_bare_pr_number',
                );
            }
            if ($prNumber === null) {
                continue;
            }
            // PARENT-CARD refusal (card#10068): the row carries the `program` tag, so it names
            // SEVERAL LEGS and no one release may speak for it. ⭐ THE WRITER THAT ACTUALLY
            // FIRES — `ProgramCardGuard` shipped consulted by the PR-event path alone, and this
            // scan is what moved every card of the release that made card#10068 measurable.
            //
            // ⛔ IN THE CANDIDATE SCAN, NOT AT THE MOVE, for the reason the board guard above is:
            // this is where a row BECOMES a candidate, the whole row (and so its `tags`) is in
            // hand here and NOWHERE below — `promoteIfReleased` holds only an id — and refusing
            // here costs ZERO extra requests while also never dereferencing a parent's pull
            // request with this repo's token. The refused set is exactly the set this handler
            // would otherwise have written to.
            if (ProgramCardGuard::refuses($this->alerts, $card, 'kanban_promote_released', 'Shipped→Released promote', $cardId, $repo, 'promote_on_release', ['pr' => $prNumber])) {
                continue;
            }
            // The ROW's own board travels with the candidate (card#7212), because the promote
            // happens two calls later with the row out of scope. Carried, not re-read — and
            // ONE capture serves both jobs: the gate above decides WHETHER this row may be
            // written to, this pair records WHAT board the write landed on. The gate makes the
            // two values agree on every path that reaches the promote, which is what turns the
            // record from a divergence detector into the positive evidence card#7212 is about:
            // a success line that names a board at all is what makes "did a cross-board write
            // ever land?" answerable, and an absence of record is not a record of absence.
            $candidates[$cardId] = ['pr' => $prNumber, 'board' => MappedBoardGuard::boardContext($card, $mapping)];   // keyed by card id (dedup; N:1 can't collide here)
        }

        if (count($candidates) > self::MAX_CANDIDATES) {
            $this->alerts->warnAndNotify(
                'promote_released.candidate_cap',
                'kanban_promote_released: Shipped candidate count exceeds the per-event cap — processing the cap; the remainder promote on the next release event',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'repo' => $repo, 'count' => count($candidates), 'cap' => self::MAX_CANDIDATES],
                $repo, 'promote_on_release', null, 'promote_candidate_cap',
            );
            $candidates = array_slice($candidates, 0, self::MAX_CANDIDATES, true);
        }

        $promoted = 0;
        // Rate-limit record, keyed by source (card#10849 / DL-440 § operator ruling): once a
        // source refuses as rate-limited, this run makes it NO further call — hammering a
        // limiter that just refused only lengthens the refusal — but the OTHER source keeps
        // running for every remaining candidate, so a kanban 429 does not stop GitHub reads
        // (which still decide who is eligible) and a GitHub 429 does not stop kanban moves
        // for candidates GitHub already cleared before it refused.
        $rateLimited = [];
        foreach ($candidates as $cardId => $candidate) {
            if ($this->promoteIfReleased($github, $resolution->sourceLabel(), $kanban, $repo, $cardId, $candidate['pr'], $released, $candidate['board'], $mapping, $rateLimited)) {
                $promoted++;
            }
        }
        Log::info('kanban_promote_released: scan complete', [
            'catalog_id' => 'promote_released.scan_complete',
            'handler' => BoardMoverScope::handler(),
            'webhook_event_id' => BoardMoverScope::webhookEventId(),
            'op' => 'move',
            'repo' => $repo, 'board' => $mapping->boardId, 'candidates' => count($candidates), 'promoted' => $promoted,
            // Named here, never silently dropped: which source(s) paused this run, if any —
            // the source's OWN refusal is also logged at the call site, this is the summary.
            'rate_limited_sources' => array_keys($rateLimited),
        ]);

        // Rethrown AFTER the whole loop ran (never mid-loop): every candidate that could
        // still be decided with the OTHER source was. kanban's refusal takes precedence when
        // both occurred — a paused write matters more than a paused read once both happened.
        $first = $rateLimited[self::SOURCE_KANBAN] ?? $rateLimited[self::SOURCE_GITHUB] ?? null;
        if ($first !== null) {
            throw $first;
        }
    }

    /**
     * Read one candidate's PR, test its merge sha for reachability from main, and move the
     * card to Released when it is on main. Returns whether the card was promoted. A permanent
     * ({@see RefusalContext::isPermanent}) GitHub/kanban refusal on this card is logged + skipped
     * (return false). A RATE-LIMITED refusal is recorded in $rateLimited under its source and
     * this card is skipped; a source already recorded there is not called again this run — see
     * {@see self::handle}'s own docblock note on the rethrow. Any other transient error
     * PROPAGATES AT ONCE (never recorded, never waited on) so the retry re-scans (idempotent —
     * a promoted card leaves the Shipped filter).
     *
     * ⭐ THE NON-PROMOTING EXITS ARE NOT ALL THE SAME EXIT (card#8787). Three loud `catch`
     * arms sat beside two silent `return false`s, and the silent pair could not tell
     * *"GitHub answered a body this projection could not read"* from *"not merged yet"* /
     * *"not on main yet"* — so a degraded read left the card at Shipped with no signal, on
     * the one leg `docs/writeback.md` records as having NO reconcile backstop, and the
     * `scan complete` counts cannot separate it from the dominant normal negative. WHICH
     * CARDS MOVE IS UNCHANGED: an unreadable answer skips exactly as it always did. What
     * changed is that it now says so, through {@see skipUnverifiable}, in the `catch` arms'
     * own words so one grep (`— skipping card`) finds every non-promoting route, and the
     * two genuinely normal negatives stay QUIET — that contrast is the whole signal, and a
     * line on the normal negatives would destroy it.
     *
     * $boardContext is the candidate ROW's own board paired with the mapped one, rendered by
     * {@see MappedBoardGuard::boardContext} at scan time and carried here so the success
     * record names the board the promote LANDED on, not only the one config aimed at
     * (card#7212).
     *
     * @param  array{card_board: mixed, mapped_board: int}  $boardContext
     * @param  array<string, RequestException>  $rateLimited  source => its first rate-limit refusal this run
     */
    private function promoteIfReleased(GitHubReadClient $github, string $tokenSource, KanbanClient $kanban, string $repo, int $cardId, int $prNumber, int $released, array $boardContext, WritebackMapping $mapping, array &$rateLimited): bool
    {
        if (isset($rateLimited[self::SOURCE_GITHUB])) {
            return false;   // GitHub already refused this run — no further call to it
        }

        try {
            $pr = $github->getPull($repo, $prNumber);
        } catch (RequestException $e) {
            if (RefusalContext::isRateLimited($e)) {
                $rateLimited[self::SOURCE_GITHUB] = $e;

                return false;
            }
            if (RefusalContext::isPermanent($e)) {
                // FLAT reason, unlike the kanban arms: GitHub answers 404 for a private
                // repo this token cannot see, so a named 403/404 split here would be
                // wrong-but-specific. The status + body are in the log context.
                $this->alerts->warnAndNotify(
                    'promote_released.getpull_4xx',
                    'kanban_promote_released: getPull refused (4xx) — skipping card (see `body`)',
                    ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $cardId, 'repo' => $repo, 'pr' => $prNumber, 'token_source' => $tokenSource] + RefusalContext::from($e),
                    $repo, 'promote_on_release', $cardId, 'promote_getpull_4xx',
                );

                return false;
            }
            throw $e;   // transient → the retry re-scans
        }

        // An OPEN PR carries a non-null TEST-merge sha on no branch — gate on merged, not on
        // emptiness. A merged PR with no sha (rare) is likewise not verifiable → skip.
        if ($pr['merged'] === null) {
            // NOT `merged: false`: the answer carried no merge state at all. Same skip, and
            // deliberately so — this leg never promotes on a fact it could not read — but a
            // different operator action, so it gets a different reason.
            $this->skipUnverifiable($repo, $cardId, $prNumber, 'promote_pr_merge_state_unreadable');

            return false;
        }
        if ($pr['merged'] !== true) {
            return false;   // genuinely still open / closed-unmerged — QUIET, the normal negative
        }
        if ($pr['merge_commit_sha'] === '') {
            $this->skipUnverifiable($repo, $cardId, $prNumber, 'promote_merged_without_merge_sha');

            return false;
        }

        try {
            $status = $github->compareStatus($repo, $pr['merge_commit_sha'], PrOutcome::RELEASE_BASE);
        } catch (RequestException $e) {
            if (RefusalContext::isRateLimited($e)) {
                $rateLimited[self::SOURCE_GITHUB] = $e;

                return false;
            }
            if (RefusalContext::isPermanent($e)) {
                $this->alerts->warnAndNotify(
                    'promote_released.compare_4xx',
                    'kanban_promote_released: compareStatus refused (4xx) — skipping card (see `body`)',
                    ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $cardId, 'repo' => $repo, 'pr' => $prNumber, 'token_source' => $tokenSource] + RefusalContext::from($e),
                    $repo, 'promote_on_release', $cardId, 'promote_compare_4xx',
                );

                return false;
            }
            throw $e;
        }

        if ($status === '') {
            // NOT `behind`/`diverged`: a real compare always names one of the four statuses,
            // so the empty string is only ever a body the projection could not read.
            $this->skipUnverifiable($repo, $cardId, $prNumber, 'promote_compare_status_unreadable');

            return false;
        }
        // ahead/identical ⇒ main is ahead-of/equal-to the merge sha ⇒ the sha is an ancestor
        // of main ⇒ the card's work is on main ⇒ released. behind/diverged ⇒ not yet released.
        if ($status !== 'ahead' && $status !== 'identical') {
            return false;   // genuinely not on main yet — QUIET, the dominant normal negative
        }

        if (isset($rateLimited[self::SOURCE_KANBAN])) {
            return false;   // kanban already refused this run — no further call to it
        }

        if ($this->refusesForeignWork($pr, $github, $tokenSource, $repo, $cardId, $prNumber, $rateLimited)) {
            return false;
        }

        try {
            $kanban->moveCard($cardId, $released);
        } catch (RequestException $e) {
            if (RefusalContext::isRateLimited($e)) {
                $rateLimited[self::SOURCE_KANBAN] = $e;

                return false;
            }
            if (RefusalContext::isPermanent($e)) {
                // The ONLY arm of this class ever observed firing in production (a 422 on
                // 2026-07-21 that silently no-op'd a promote for 15 days). This leg has no
                // reconcile backstop, so its failure paths must be loud (card#5312/DL-274).
                $this->alerts->warnAndNotify(
                    'promote_released.move_4xx',
                    'kanban_promote_released: kanban refused the move (4xx) — skipping card (see `body`)',
                    ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $cardId, 'stage' => $released] + RefusalContext::from($e),
                    $repo, 'promote_on_release', $cardId, RefusalContext::writeReason('promote_movecard', $e),
                );

                return false;
            }
            throw $e;
        }
        Log::info('kanban_promote_released: promoted Shipped→Released', ['catalog_id' => 'promote_released.promoted', 'handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $cardId, 'repo' => $repo, 'pr' => $prNumber, 'stage' => $released] + $boardContext);

        return true;
    }

    /**
     * Whether the candidate's released pull request is a fork's, or a revert of one. Said, because no
     * later release promotes the card either: a person has to move it.
     *
     * @param  array{from_fork: bool, head_ref: ForeignText, ...}  $pr
     * @param  array<string, RequestException>  $rateLimited  as {@see promoteIfReleased()}
     */
    private function refusesForeignWork(array $pr, GitHubReadClient $github, string $tokenSource, string $repo, int $cardId, int $prNumber, array &$rateLimited): bool
    {
        if ($pr['from_fork']) {
            $this->alerts->warnAndNotify(
                'promote_released.pr_from_fork',
                'kanban_promote_released: '.PullRequestOrigin::IGNORED.' — skipping card (move it to Released by hand)',
                ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $cardId, 'repo' => $repo, 'pr' => $prNumber],
                $repo, 'promote_on_release', $cardId, 'promote_pr_from_fork',
            );

            return true;
        }

        try {
            return $this->revertSource->refusesRevertOf(
                RevertGrammar::revertedPullNumber($pr['head_ref']->rawForMatching()),
                $github,
                'kanban_promote_released',
                ['card_id' => $cardId, 'repo' => $repo, 'outcome' => 'promote_on_release', 'token_source' => $tokenSource],
            );
        } catch (RequestException $e) {
            if (! RefusalContext::isRateLimited($e)) {
                throw $e;
            }
            $rateLimited[self::SOURCE_GITHUB] = $e;

            return true;
        }
    }

    /**
     * The report for a candidate this leg could NOT decide about — GitHub answered, and the
     * answer does not carry the fact the promote turns on (card#8787). One message, three
     * `reason` values, because an operator's next action differs by cause and the three sit
     * at different depths of the same read:
     *
     * - `promote_pr_merge_state_unreadable` — the pull body carried no `merged` at all
     *   (`GitHubReadClient::getPull` names the read itself in the same log).
     * - `promote_merged_without_merge_sha` — a MERGED PR with no `merge_commit_sha`; there is
     *   nothing to test reachability of, so the card can never promote until GitHub answers one.
     * - `promote_compare_status_unreadable` — the compare body carried no `status`.
     *
     * ⭐ IT ROUTES THROUGH THE PAIRED ALERT PRIMITIVE, like the three `catch` arms and unlike
     * card#8761's fail-OPEN twin, because the outcomes differ in the direction that matters:
     * that guard's silence meant a move HAPPENED, this one means a released card is stranded at
     * Shipped, permanently and with no backstop — the same standing as the 4xx arms beside it,
     * and giving it a quieter channel would be exactly the asymmetry-inside-one-handler DL-285
     * and DL-292 closed twice. Dedup is per (repo, outcome, reason), so a whole scan degrading
     * one way is ONE push carrying the first card, and the `Log::warning` enumerates the rest.
     */
    private function skipUnverifiable(string $repo, int $cardId, int $prNumber, string $reason): void
    {
        $this->alerts->warnAndNotify(
            'promote_released.release_state_unreadable',
            'kanban_promote_released: GitHub answered, but the answer does not say whether this card is released — skipping card (see `reason`)',
            ['handler' => BoardMoverScope::handler(), 'webhook_event_id' => BoardMoverScope::webhookEventId(), 'op' => 'move', 'card_id' => $cardId, 'repo' => $repo, 'pr' => $prNumber, 'reason' => $reason],
            $repo, 'promote_on_release', $cardId, $reason,
        );
    }

    /**
     * The PR number to read for a candidate, or null when the card can't be attributed to
     * $repo. Only a pr_url that canonicalizes to $repo attributes it — reading
     * getPull($repo, itsNumber) for any other card would fetch the WRONG PR. That includes
     * a bare pr_number on a 1:1 board (DL-429): the board's sole repo is not evidence of the
     * number's repo once a repo moves org and its PR numbers restart. Bare-number / dl-only /
     * no-ref cards are not promotable here.
     */
    private function prForRepo(TrackedCardRef $ref, string $repo, ExternalReferenceNormalizer $refs): ?int
    {
        return $ref->kind === TrackedRefKind::PrUrl && $ref->canonRepo === $refs->canonicalizeSource($repo)
            ? $ref->prNumber
            : null;
    }
}
