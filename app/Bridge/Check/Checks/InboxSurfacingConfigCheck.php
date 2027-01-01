<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\Check;
use App\Bridge\Check\CheckContext;
use App\Bridge\Check\CheckSlot;
use App\Bridge\Check\EnvRemedy;
use App\Bridge\Support\BridgePaths;
use App\Bridge\Support\Finding;
use App\Bridge\Support\RedactedErrorText;
use Throwable;

/**
 * The inbox surfacing configuration — the layout and file-mode settings that decide where
 * staged intents are written and who can read them — migrated out of
 * `CheckCommand::handle()` (DL-242 stage 6).
 *
 * WHICH SETTING IS REFUSED, AND WHY, IS `BridgePaths`' TEXT (the detail). `validateInboxConfig()`
 * composes each refusal (an invalid layout; a cross-user `BRIDGE_INBOX_GROUP` under a shared
 * layout, where a group-readable state dir would expose every agent's `inbox.jsonl`), and
 * restating any of it here would be a second copy to keep in step with the authority that
 * decides.
 *
 * THE LAYOUT CALL STAYS INSIDE THE GUARDED REGION. `inboxLayout()` throws on an invalid
 * layout in its own right, and the inline code composed the ok line inside the same `try`
 * that wrapped the validation — so a layout that validation somehow passed and rendering
 * did not still reports as a failure rather than escaping as an unhandled throw.
 *
 * NO GOLDEN FIXTURE REACHES THE FAILING PATH: every fixture prints the ok line. The failure
 * is also a `catch` arm — the coverage instrument walks `if`/`elseif`/`foreach` only — and
 * this check no longer lives in `handle()`, so it is absent from
 * `docs/check-golden-coverage.md` for two independent reasons. Absence there is not
 * protection.
 *
 * THE COMMAND-LEVEL SUITE DOES REACH BOTH REFUSALS. Mutating them reds
 * `BridgeCommandsTest::test_check_fails_on_invalid_inbox_layout` and
 * `::test_check_fails_on_cross_user_group_without_per_agent_layout`, which assert a
 * substring plus the exit flip. ⚠ A GREP FOR `validateInboxConfig` OR `BRIDGE_INBOX_GROUP`
 * READS CLEAN AND IS WRONG HERE: those tests reach the refusals through a CONFIG KEY that
 * names neither symbol — which is why a whole-suite coverage claim is only writable from a
 * mutation (CLAUDE_TESTING.md). What `InboxSurfacingConfigCheckTest` adds is the first
 * line and the fix this check puts before that text, and the ok line's layout interpolation.
 *
 * @see CheckSlot::Inbox
 */
final class InboxSurfacingConfigCheck implements Check
{
    public function id(): string
    {
        return 'install.inbox_config';
    }

    /**
     * @return iterable<Finding>
     */
    public function run(CheckContext $ctx): iterable
    {
        try {
            BridgePaths::validateInboxConfig();
            $message = 'inbox surfacing config: ok (layout='.BridgePaths::inboxLayout().')';
        } catch (Throwable $e) {
            yield Finding::fail('inbox surfacing config: a BRIDGE_INBOX_* setting is refused, so no event is written to an inbox')
                ->withRemedy('correct the setting the detail names in .env (docs/config-schema.md § 1), '.EnvRemedy::RELOAD.'; after a change of BRIDGE_INBOX_LAYOUT, give each reader that opens an inbox file itself the new file name')
                ->withDetail(RedactedErrorText::of($e));

            return;
        }

        yield Finding::ok($message);
    }
}
