<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\Check;
use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Silence;
use App\Bridge\Support\ExternalReferenceNormalizer;
use App\Bridge\Support\Finding;
use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Support\UntrustedText;
use App\Bridge\Writeback\BareRefNumber;
use App\Bridge\Writeback\WritebackConfig;
use Throwable;

/**
 * #3399: are this board's DL cards actually eligible to self-move? (DL-242 stage 3b)
 *
 * On a ref-mode writeback the by-ref lookup on a SHARED board filters by the event's repo
 * `source`, which the kanban derives from the card's payload and `external_link` by the
 * rule {@see ExternalReferenceNormalizer::sourceFor} mirrors (it owns the input order). There
 * a dl_number card that yields no source (source=null), or one whose derived owner/repo
 * matches no repo mapped to that board, is EXCLUDED by the lookup, so a pull request that names
 * it only by its DL number silently does not move it (one that names `card#<id>` does, because that
 * read asks for no source) — indistinguishable from a legitimate no-match in the dispatch ledger. That is the one writeback failure that stays
 * invisible even to an operator reading the ledger, which is why it is checked at config
 * time. Warn (never fail) so it is named + actionable (root cause closed by
 * `kbcard --pr-url` + the on-ramp docs). On a NON-shared board the qualifier is omitted
 * (DL-174) so source=null is fine and not warned; a derived source naming a repo NOT mapped
 * to the board still warns everywhere (operator error). Per board (deduped across mappings), and
 * over every board a mapping declares, `boards` included: {@see WritebackConfig::boardIsShared}
 * and the lookup count those too.
 * The three legs that DID NOT ANSWER report `unvalidated` instead, not `warn` (DL-251): a
 * board read that threw, a read that hit the page ceiling so the cards past it were never
 * examined, and a read that came back with NO CARDS AT ALL.
 *
 * WHY A 0-CARD READ WITHHOLDS THE ALL-CLEAR (DL-258, card#5701). The all-clear below is a
 * definite claim about a population, and an empty read is not evidence about a population —
 * kanban answers `200` with no rows identically for a genuinely empty board and for one
 * whose cards the writeback token's user cannot see, so `flagged === 0` was reached by
 * examining nothing. `Severity::Ok`'s own docblock states the invariant that made this a
 * defect rather than untidiness: ok "MUST NEVER carry a not-measured finding". It also
 * contradicted itself within one run, which was the tell — {@see WritebackBoardStateCheck}'s
 * DL-029 probe already prints "token sees 0 cards … EITHER the board is empty … OR the
 * token's user isn't a member" in the same output this leg was certifying green.
 *
 * NOTHING AVAILABLE HERE CAN DISAMBIGUATE IT, which is why the fix withholds rather than
 * re-measures. `visibility()` reports `total === 0` for both worlds and says so itself;
 * `byRefAvailable()` folds "board not accessible" together with "kanban predates by-ref" and
 * probes only the FIRST mapped board. A second read would buy no discrimination.
 *
 * THIS IS NOT IN TENSION WITH DL-256, though the two rulings point opposite ways on the word
 * "empty". There, an empty `data.swimlanes` was a REAL answer (measured present-and-empty on
 * every production board) and only an ABSENT collection was could-not-see — the payload
 * carried the distinction. Here it carries none: both worlds produce the same rows. Empty is
 * an answer when the response can still say which empty it is.
 *
 * THE MODE GATE MOVED IN WITH THE LEG. Inline it sat on the caller as
 * `if (correlation === 'ref') { checkWritebackSourceCoverage(…) }`; a check owns the
 * conditions that decide whether it applies (plan constraint (a) — "not applicable" is the
 * check's answer, never an absent registration).
 *
 * THE BOARD READ IS WRAPPED PER BOARD, as the inline leg already wrapped it: an escaping
 * throw would discard the findings this generator already yielded for earlier boards,
 * where the inline code had already printed them (see {@see WritebackBoardStateCheck} for
 * the full statement of that stage-3b constraint). Nothing else here reaches the network —
 * {@see ExternalReferenceNormalizer} is pure string work and
 * {@see WritebackConfig::boardIsShared} counts an in-memory array.
 */
final class WritebackSourceCoverageCheck implements Check
{
    public function id(): string
    {
        return 'writeback.source_coverage';
    }

    /**
     * @return iterable<Finding|Silence>
     */
    public function run(CheckContext $ctx): iterable
    {
        $writeback = $ctx->writeback;
        $client = $ctx->client;
        if ($writeback === null || $client === null || $writeback->mappings === []) {
            yield Silence::because('there is no writeback config, no constructed client, or no repo mapping — so there is no board whose dl cards could have an uncovered source');

            return;
        }
        if (config('bridge.writeback.correlation') !== 'ref') {
            yield Silence::because('correlation is scan, which does not repo-qualify the lookup, so there is no coverage gap of this shape to find');

            return;
        }
        // NO TRAILING DECLARATION: past the guards, `mappings` is non-empty so the board
        // loop runs at least once, and every board iteration yields on all four arms
        // (read-failed / truncated / empty-read / clean).

        // repos mapped to each board, canonicalized to match the kanban's derived source.
        $refs = new ExternalReferenceNormalizer;
        $reposByBoard = [];
        foreach ($writeback->mappings as $repo => $mapping) {
            foreach ($mapping->declaredBoardIds() as $declaredId) {
                $reposByBoard[$declaredId][] = $refs->canonicalizeSource((string) $repo);
            }
        }
        $mappedBoardIds = array_column($writeback->mappings, 'boardId');
        foreach ($reposByBoard as $boardId => $repos) {
            try {
                $read = $client->readBoardCards($boardId);
            } catch (Throwable $e) {
                // The kanban RESPONSE BODY rides in on a `RequestException` — see
                // `WritebackBoardStateCheck`.
                yield Finding::unvalidated("writeback: could not read board {$boardId} to check dl source coverage — ".UntrustedText::forOperator(RedactedErrorText::of($e)));

                continue;
            }
            $flagged = 0;
            $shared = $writeback->boardIsShared((int) $boardId);
            // ⛔ ESCAPED (card#9200, DL-366 Decision 12): `readBoardCards()` returns RAW API
            // ROWS, so a card's `id`, its `payload.dl_number` and the `source` derived from
            // its `payload.repo` are bytes a card's AUTHOR chose — on a mapped board that is
            // anyone who can create a card. The `catch` above already rules this same
            // response FOREIGN; its success path is the same principal.
            //
            // ⚠ `ExternalReferenceNormalizer::canonicalizeSource()` DOES NOT bring `$source`
            // under Decision 7's "already reduced at ingest to a fixed shape" exemption, and
            // the near-miss is why it is written down: it trims, lower-cases and cuts to 255
            // characters, and reduces NO byte class — every codepoint the terminal escape
            // exists to stop survives all three. `$boardId` and `$repos` are NOT escaped:
            // both come from this install's own `writeback.json`.
            foreach ($read->cards as $card) {
                $payload = is_array($card['payload'] ?? null) ? $card['payload'] : [];
                $dl = $payload['dl_number'] ?? null;
                if (! is_scalar($dl) || (string) $dl === '') {
                    continue;   // not a DL card
                }
                $id = is_scalar($card['id'] ?? null) ? (string) $card['id'] : '?';
                $externalLink = is_string($card['external_link'] ?? null) ? $card['external_link'] : null;
                $source = $refs->sourceFor($payload, $externalLink);
                if ($source === null) {
                    if ($shared) {
                        yield Finding::warn('writeback: card '.UntrustedText::forOperator($id).' (DL '.UntrustedText::forOperator((string) $dl).") on SHARED board {$boardId} has dl_number but source=null, so a pull request that names only its DL number will not move it")
                            ->withRemedy(self::remedy($id, $payload['pr_number'] ?? null, $refs))
                            ->withDetail('the repo-qualified by-ref lookup EXCLUDES a card with no repo / pr_url / issue_url / html_url / external_link to derive a source from; a pull request that names the card itself (card#<id>) still moves it');
                        $flagged++;
                    }
                    // non-shared board: the qualifier is omitted (DL-174) — null source correlates fine.
                } elseif (! in_array($source, $repos, true)) {
                    yield Finding::warn('writeback: card '.UntrustedText::forOperator($id).' (DL '.UntrustedText::forOperator((string) $dl).") on board {$boardId} has source=".UntrustedText::forOperator($source).', which matches no repo mapped to that board ('.implode(', ', $repos).')'.($shared
                        ? ', so a pull request that names only its DL number will not move it; one that names the card itself (card#<id>) still does'
                        : ' — check the repo its refs name, because a pull request of a mapped repo that names the same DL number can move this card'));
                    $flagged++;
                }
            }
            if ($read->truncated) {
                yield Finding::unvalidated("writeback: dl source-coverage check on board {$boardId} is INCOMPLETE — the board read hit the page ceiling; cards beyond it were not checked.");
            } elseif ($read->cards === []) {
                yield Finding::unvalidated("writeback: dl source-coverage on board {$boardId} is UNVERIFIED — the board read returned 0 cards, so no card was examined")
                    ->withRemedy('if you expect cards on that board, '.WritebackBoardStateCheck::verifyBoardAccess(in_array($boardId, $mappedBoardIds, true) ? null : "boards.{$boardId}"))
                    ->withDetail("kanban answers identically for an empty board and for one whose cards this token's user cannot see, so there is no all-clear to give");
            } elseif ($flagged === 0) {
                yield Finding::ok("writeback: dl_number cards on board {$boardId} all have a mapped source (self-move-eligible)");
            }
        }
    }

    /**
     * What to stamp on a source-less card, which depends on the `pr_number` it holds
     * (card#10734). kbcard refuses any write that leaves a `pr_number` no `pr_url` names
     * (agent-webhook-bridge DL-429, toolkit v0.38.0), so the `.../pull/0` placeholder is the
     * remedy only for a card holding none. A number naming a pull request is advised as the
     * pair; a value naming none gets no number of its own (printing one would assert a pull
     * request the bridge reads this card as not naming) and no placeholder, which kbcard
     * refuses over a decorated `#148` it reads as 148 — so both refs, by hand, as `CardNote`
     * advises for the same shape.
     */
    private static function remedy(string $id, mixed $storedPr, ExternalReferenceNormalizer $refs): string
    {
        $task = UntrustedText::forOperator($id);
        if (($storedPr ?? '') === '') {
            return "stamp a repo-qualified pr_url (kbcard patch --task {$task} --pr-url https://github.com/<owner>/<repo>/pull/0)";
        }
        $n = BareRefNumber::canonical(ExternalReferenceNormalizer::SYSTEM_GITHUB_PR, $storedPr, $refs);
        if ($n === null) {
            return "correct both refs, because its pr_number is not a pull-request number (kbcard patch --task {$task} --pr <number> --pr-url https://github.com/<owner>/<repo>/pull/<number>)";
        }

        return "stamp the pr_url naming the pull request whose pr_number it holds, {$n} (kbcard patch --task {$task} --pr {$n} --pr-url https://github.com/<owner>/<repo>/pull/{$n})";
    }
}
