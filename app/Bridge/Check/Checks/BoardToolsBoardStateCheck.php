<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\CheckRunner;
use App\Bridge\Check\PerAgentCheck;
use App\Bridge\Check\Silence;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\BoardToolsConfig;
use App\Bridge\Support\Finding;
use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Support\UntrustedText;
use App\Bridge\Writeback\KanbanClient;
use Throwable;

/**
 * Every per-agent board-tools assertion that needs a live BOARD READ (DL-217/DL-220),
 * migrated out of `CheckCommand::checkBoardTools()` (DL-242 stage 7b).
 *
 * NEVER FAIL — the DL-220 split, and the structural twin of the writeback
 * board-state check: a temporarily-unreachable kanban or a genuinely-empty board must not
 * FAIL the install check (DL-026), while the enablement-breaking conditions above it (a
 * suppressed default block, a dead or ambiguous bearer) do. It reports `warn` where a leg
 * ANSWERED badly and `unvalidated` where it could not answer — the board read threw, or
 * the stage list came back empty so `create_stage_id` had nothing to compare against
 * (DL-251). "WARN, NEVER FAIL" was the whole story here until then.
 *
 * PER-AGENT, WHERE ITS WRITEBACK TWIN IS PER-MAPPING, and the difference is the whole
 * reason both exist: board tools are scoped by the AGENT's own `board_tools` block
 * (`swimlane_id` there IS the write scope), so two agents on one board are two windows to
 * certify, not one.
 *
 * THE CATCH IS INSIDE THIS GENERATOR, AND THAT IS THE STAGE-3b CONSTRAINT, NOT A STYLE
 * CHOICE. {@see CheckRunner} materializes a check's findings before the caller renders any
 * of them, whereas the inline code had already PRINTED the lines above the throw. A catch
 * left in the caller would therefore discard the findings this check had already yielded —
 * the visibility line before a swimlane read failed. The inline code already carried this
 * catch per agent; keeping it here is what preserves both the degradation AND the lines
 * that preceded it.
 */
final class BoardToolsBoardStateCheck implements PerAgentCheck
{
    public function id(): string
    {
        return 'board_tools.board_state';
    }

    /**
     * @return iterable<Finding|Silence>
     */
    public function runFor(AgentConfig $config, CheckContext $ctx): iterable
    {
        $client = $ctx->boardToolsClient;
        $bt = $config->boardTools;
        // The client is the slot's own guard, so `CheckCommand` never runs this without
        // one; the `boardId` arm was the inline code's defensive `continue`, and since card#11283 it is
        // LIVE: an enabled scope-less block (CI tools only) carries a null boardId.
        if ($client === null || $bt === null || $bt->boardId === null) {
            yield Silence::because('this agent has no board-tools board to read — the slot guard means no client was constructed, the block is scope-less (CI tools only, card#11283), or it is disabled/suppressed (each of which nulls boardId), and a suppressed block is reported by its own check');

            return;
        }
        // NO TRAILING DECLARATION BELOW, and that is deliberate: every path past this guard
        // yields — the visibility leg answers on both arms and the `catch` covers the rest —
        // so a trailing one would declare a silence this method cannot reach.

        $name = $config->agentName;
        try {
            yield from $this->visibility($client, $bt->boardId, $name);
            yield from $this->lanes($client, $bt, $bt->boardId, $name);
            yield from $this->createStage($client, $bt, $bt->boardId, $name);
            yield from $this->assigneeWrites($client, $bt->boardId, $name);
            yield from $this->coordBoard($client, $bt, $name);
        } catch (Throwable $e) {
            // `->throw()` makes this a `RequestException`, which carries the kanban RESPONSE
            // BODY — see `WritebackBoardStateCheck` for the measurement.
            yield Finding::unvalidated("board_tools: agent {$name}: could not read board {$bt->boardId} with the writeback token — ".UntrustedText::forOperator(RedactedErrorText::of($e)));
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function visibility(KanbanClient $client, int $boardId, string $name): iterable
    {
        $vis = $client->visibility($boardId);
        if ($vis['total'] === 0) {
            // 0 cards on a 200 is AMBIGUOUS — an empty board, or a token whose user
            // is not a member of it (then the create leg's correlation reads blind).
            // Present both; assert neither.
            yield Finding::warn("board_tools: agent {$name}: the writeback token sees 0 cards on board {$boardId} — EITHER the board has no live cards OR the service user is not a member / board_id is wrong")
                ->withRemedy('if you expect cards there, '.self::verifyBoard($name))
                ->withDetail("board_my_cards tells the two apart on its own: its board-structure read (`preload.json`) refuses a non-member (403) before any search, so it answers the first with empty windows and REFUSES the second, naming membership; in the second, board_create_card's correlation also reads blind");
        } else {
            yield Finding::ok("board_tools: agent {$name}: writeback token can see board {$boardId}");
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function lanes(KanbanClient $client, BoardToolsConfig $bt, int $boardId, string $name): iterable
    {
        $swimlaneIds = $client->boardSwimlaneIds($boardId);
        // Never empty for any config that reaches here, so this leg always has a question
        // to answer: an enabled block REQUIRES swimlane_id, and the two constructions that
        // leave it null (disabled / suppressed) also null boardId, which the guard above
        // already returned on. `sharedSwimlaneId` is the only genuinely optional one.
        $configuredLanes = array_values(array_filter([$bt->swimlaneId, $bt->sharedSwimlaneId], fn ($id) => $id !== null));
        if ($swimlaneIds === null) {
            // card#5698, the twin of `WritebackBoardStateCheck`'s swimlane leg. ONE
            // finding, not one per configured lane: a single read failed, so there is a
            // single thing this run could not do — per-lane lines would report one fault
            // N times.
            yield Finding::unvalidated("board_tools: agent {$name}: could NOT check swimlane_id(s) ".implode(', ', $configuredLanes)." — board {$boardId}'s preload read carried no swimlane collection at all, so there was nothing to look them up in")
                ->withRemedy(self::verifyBoard($name))
                ->withDetail('an empty collection would have been an answer; a deleted lane would look exactly like this');
        } else {
            foreach ($configuredLanes as $swimlaneId) {
                if (! in_array($swimlaneId, $swimlaneIds, true)) {
                    $key = $swimlaneId === $bt->swimlaneId ? 'swimlane_id' : 'shared_swimlane_id';
                    yield Finding::warn("board_tools: agent {$name}: swimlane_id {$swimlaneId} is not on board {$boardId} — board_create_card will 422 (create) or board_my_cards will read empty until fixed")
                        ->withRemedy("set board_tools.{$key} in {$name}.yml to the id of ".($key === 'swimlane_id' ? 'this agent\'s own lane' : 'the shared lane')." on board {$boardId}, or correct board_id if that is the wrong one; then re-run bridge:check");
                }
            }
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function createStage(KanbanClient $client, BoardToolsConfig $bt, int $boardId, string $name): iterable
    {
        $stageIds = array_keys($client->boardStageOrder($boardId));
        if ($bt->createStageId !== null) {
            if ($stageIds === []) {
                // DL-251 §2b, the twin of `WritebackBoardStateCheck`'s. The empty read
                // was folded into the same conjunction as the mismatch, so it produced
                // the identical output as a create_stage_id that IS on the board —
                // silence. This leg only speaks on a problem, which is fine for an
                // ANSWERED question; it is not fine for one that was never asked.
                // UNVALIDATED rather than warn: the comparand is missing, so nothing
                // here says the configured id is wrong.
                yield Finding::unvalidated("board_tools: agent {$name}: could NOT check create_stage_id {$bt->createStageId} — board {$boardId} returned no workflow stages, so there was nothing to compare it against")
                    ->withRemedy(self::verifyBoard($name))
                    ->withDetail("a typo'd id would look exactly like this");
            } elseif (! in_array($bt->createStageId, $stageIds, true)) {
                yield Finding::warn("board_tools: agent {$name}: create_stage_id {$bt->createStageId} is not a stage on board {$boardId} — every board_create_card will 422 until fixed")
                    ->withRemedy("set board_tools.create_stage_id in {$name}.yml to the id of the column on board {$boardId} where new cards go, or correct board_id if that is the wrong one; then re-run bridge:check");
            }
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function assigneeWrites(KanbanClient $client, int $boardId, string $name): iterable
    {
        // card#11150 / DL-449: `board_take_card` writes `assigned_user_id`, and its start form
        // moves AND assigns in one PATCH — both authorized as `task.update`, never `task.move`
        // (kanban DL-204). kanban's board resource reports the caller's effective permissions,
        // so the ROLE half of the 403 is readable without a write; the token's own `write`
        // ability and the board's write gate are not, and the warn says only what it read.
        // Silent when the role grants it, like the stage and swimlane legs above.
        $permissions = $client->boardPermissions($boardId);
        if ($permissions === null) {
            yield Finding::unvalidated("board_tools: agent {$name}: UNMEASURED whether the writeback user may write an assignee on board {$boardId} — the board's preload read carried no list of the caller's permissions")
                ->withDetail('so whether its role grants `task.update` cannot be read without making a write. board_take_card (an assignee write) and its start form (the In Progress move and the assignee in one PATCH) both need it; a role without it refuses every take that writes an assignee with a 403');
        } elseif (! in_array('task.update', $permissions, true)) {
            yield Finding::warn("board_tools: agent {$name}: the writeback user's role on board {$boardId} does not grant `task.update` — a board_take_card that writes an assignee, and every board_correct_card, will be refused with a 403 INSTALL fault")
                ->withRemedy("someone who administers board {$boardId} in kanban adds `task.update` to the role the writeback user has there, and keeps the permissions it already grants; then re-run bridge:check")
                ->withDetail("the takes it stops are a plain take of a card you do not hold, and a start's In Progress move with the assignee in one PATCH");
        }
    }

    /**
     * @return iterable<Finding>
     */
    private function coordBoard(KanbanClient $client, BoardToolsConfig $bt, string $name): iterable
    {
        if ($bt->coordBoardId !== null) {
            $coordVis = $client->visibility($bt->coordBoardId);
            if ($coordVis['total'] === 0) {
                yield Finding::warn("board_tools: agent {$name}: coord_board_id {$bt->coordBoardId} reads 0 cards — the coordination leg returns empty if the service user is not a member or the id is wrong")
                    ->withRemedy('if you expect cards there, '.self::verifyBoard($name, 'board_tools.coord_board_id'));
            }
        }
    }

    private static function verifyBoard(string $name, string $key = 'board_tools.board_id'): string
    {
        return "check {$key} in {$name}.yml, and that the writeback token's user is a member of that board, then re-run bridge:check";
    }
}
