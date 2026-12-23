<?php

namespace Tests\Unit\Console;

use App\Bridge\Check\CheckDisposition;
use Tests\Support\Check\BuildsCheckCommandRegistry;
use Tests\TestCase;

/**
 * Pins WHICH checks `bridge:check` registers — the DL-242 plan's disproved-claims item 7,
 * closed in stage 8.
 *
 * THE CLAIM THIS CLOSES, quoted because it was believed for seven stages: *"`CheckRunnerTest`
 * pins the registered set."* It does not — it pins the runner's PROPERTIES using synthetic
 * checks. Nothing asserted what `CheckCommand` registers, so a check deleted from the
 * registration list was caught only if its absence changed golden output. At the stage-8
 * measurement, 26 of the 37 checks then registered yielded nothing on at least one install
 * shape and most were silent on the baseline, so for most of them the answer was: it would
 * not have been caught. (The counts are that measurement, not a running total — the
 * registered set has grown since, and re-stating a number nobody re-measured is how a
 * historical fact turns into a false present-tense claim.)
 *
 * IT READS THE COMMAND'S OWN REGISTRATION rather than rebuilding the list, via reflection
 * on the private builder. A test that constructed its own registry would be asserting a
 * copy against a copy — agreeing with itself while the command drifted. Reaching into a
 * private is the honest cost of pinning an internal, and the alternative (making the
 * builder public purely for this test) would put a test-shaped seam on the command's
 * public surface.
 *
 * WHEN THIS TEST REDS, IT IS USUALLY RIGHT. Adding or removing a check is a deliberate act
 * — update the literal below IN THE SAME COMMIT as the registration change, so the diff
 * shows both halves. A red here on a change you did not intend to make to the registered
 * set means you changed it.
 */
class CheckCommandRegistrationTest extends TestCase
{
    use BuildsCheckCommandRegistry;

    /**
     * Every check `bridge:check` registers, in registration order.
     *
     * ORDER IS PART OF THE PIN, not incidental: slot ordinal fixes operator-visible output
     * order, and stages 0-7 held a byte-identical output contract on exactly that.
     *
     * @return list<string>
     */
    private const REGISTERED = [
        // pre-loop install plane (stage 6)
        'install.config_dir',
        'install.secret_dir',
        'install.flag_values',
        'install.receiver_post_max_size',
        'database.connectivity',
        'database.install_suffix',
        'writeback.owed_writes_table',
        'ci_await.awaits',
        'install.inbox_config',
        'retention.posture',
        'jobs.posture',
        'standup.posture',
        'idle_nudge.posture',
        'install.endpoint_urls',
        'install.provider_adapters',
        // per-agent planes (stages 1, 5a, 5b)
        'agent.classifier_resolvable',
        'agent.ci_failure_filter',
        'agent.wake_membership',
        'agent.webhook_secrets',
        'agent.api_tokens',
        'channel.token_path',
        'channel.transport',
        'channel.server_snapshot',
        // post-loop roster plane (stage 5c)
        'agent.identity_collisions',
        'agent.kanban_user_roster',
        'agent.treat_as_signal',
        'agent.default_agent',
        'agent.shared_identities',
        'agent.coordination_identity',
        // writeback config plane (stage 3a)
        'writeback.config',
        'writeback.identity',
        'writeback.alert_channel',
        'writeback.token',
        'reconcile.repo_tokens',
        'writeback.mapping_config',
        // writeback probe plane (stage 3b)
        'writeback.by_ref',
        'writeback.board_state',
        'writeback.source_coverage',
        // card#11201 — the legs that reach GitHub with the placed token file only. Its own slot,
        // right after the writeback envelope and OUTSIDE it: the protocol:invalid label needs no
        // writeback.json, and every slot inside the envelope is skipped without one.
        'github.token_file',
        // card#12968 — per repo, what that repo's legs ask of the token it resolves. After
        // github.token_file in the same slot: a source that leg reports unresolved is skipped here.
        'github.repo_access',
        // Which token file each repo reads and which account it is. Last in the
        // slot: it lists only sources that resolve, and the two legs above judge them.
        'github.token_sources',
        // event-follows-consumer (stage 7a)
        'event.follows_consumer',
        // card#9150 — the only leg that asks GITHUB about a github subscription. Registered
        // between the event-consumer plane (which reads this bridge's own inbound history and
        // needs no network) and the board-tools one, because that is where its output lands.
        'github.webhook_subscription',
        // DL-382 — the PASSIVE half of the same question, in the same slot: each declared scope
        // judged against its own delivery record. Registered after the hook-list leg so that a
        // scope whose hook that leg found gone reads its cause before its silence.
        'github.delivery_history',
        // board-tools plane (stage 7b)
        'board_tools.suppressed',
        // card#8973 / DL-360 — registered beside the suppression scan and OUTSIDE the
        // enabled-subset guard, because its subject is an agent that is NOT in that subset:
        // the install it was written for had lost every block, so the subset was empty.
        'board_tools.lost',
        'board_tools.bearer',
        'board_tools.board_state',
        // card#7756 / DL-313 — the one leg on this plane whose subject is the CALLING SEAT
        // rather than the bridge. Registered after the board-STATE plane and before the ssh
        // one, which is where its output lands.
        'board_tools.client_half',
        // card#11283 / DL-461 — what the bridge serves each enabled agent, registered in the client-half slot
        // because it runs over the same enabled subset outside the writeback-client guard.
        'ci_tools.agent',
        'board_tools.ssh_pinned_line',
        'board_tools.ssh_flipped_default',
        // card#10567 B2 — compares the published client pack's release with VERSION, registered
        // in the ClientFleet slot before the fleet leg itself so a stale/missing pack reads its
        // cause before the fleet's own silence.
        'board_tools.client_pack_source',
        // card#10567 B4 — the fleet's client states, over the same enabled subset, after the whole offline
        // board-tools plane and before the opt-in probes.
        'board_tools.client_fleet',
        // the two opt-in probes (stage 1)
        'board_tools.http_live_probe',
        'board_tools.ssh_live_probe',
    ];

    // The command's OWN registration is reached via `BuildsCheckCommandRegistry::checkCommandRegistry()`, with
    // both opt-in flags absent. The flag values do not change WHICH checks register — that is plan constraint (a),
    // and this test would red if an `if` ever appeared around a `register()` call.

    public function test_it_registers_exactly_the_pinned_check_set_in_order(): void
    {
        $this->assertSame(self::REGISTERED, $this->checkCommandRegistry()->registeredIds());
    }

    public function test_the_pinned_set_has_no_duplicates(): void
    {
        // The literal above is hand-maintained by copy-paste, which is how a duplicated
        // line gets in. It cannot HIDE anything — `assertSame` compares element-wise
        // including count and order, and `CheckRunner::claimId()` throws on a duplicate id
        // so `registeredIds()` can never contain one — so what this buys is a named cause:
        // without it a duplicated line reds the assertion above with a whole-array diff
        // that reads as "the registered set changed", pointing at the command rather than
        // at the list.
        $this->assertSame(
            self::REGISTERED,
            array_values(array_unique(self::REGISTERED)),
            'the pinned list itself contains a duplicate id',
        );
    }

    public function test_every_registered_check_starts_unaccounted_until_it_runs(): void
    {
        // The accounting's baseline: a registry nothing has run yet accounts for every
        // check as NotRun. This is what makes a forgotten slot invocation visible instead
        // of absent, and it is asserted against the REAL registered set rather than
        // synthetic doubles.
        $inventory = $this->checkCommandRegistry()->inventory();

        $this->assertSame(count(self::REGISTERED), $inventory->registered());
        $this->assertSame(count(self::REGISTERED), $inventory->count(CheckDisposition::NotRun));
        $this->assertSame(0, $inventory->ran());
    }
}
