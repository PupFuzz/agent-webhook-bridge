<?php

namespace App\Console\Commands\Bridge;

use App\Bridge\Check\Check;
use App\Bridge\Check\CheckContext;
use App\Bridge\Check\CheckJsonRenderer;
use App\Bridge\Check\CheckRunner;
use App\Bridge\Check\Checks\AgentApiTokenCheck;
use App\Bridge\Check\Checks\AgentClassifierResolvableCheck;
use App\Bridge\Check\Checks\AgentCoordinationIdentityCheck;
use App\Bridge\Check\Checks\AgentDefaultAgentCheck;
use App\Bridge\Check\Checks\AgentIdentityCollisionsCheck;
use App\Bridge\Check\Checks\AgentKanbanUserRosterCheck;
use App\Bridge\Check\Checks\AgentTreatAsSignalCheck;
use App\Bridge\Check\Checks\AgentWebhookSecretCheck;
use App\Bridge\Check\Checks\BoardToolsBearerCheck;
use App\Bridge\Check\Checks\BoardToolsBoardStateCheck;
use App\Bridge\Check\Checks\BoardToolsClientHalfCheck;
use App\Bridge\Check\Checks\BoardToolsHttpProbeCheck;
use App\Bridge\Check\Checks\BoardToolsLostCheck;
use App\Bridge\Check\Checks\BoardToolsSshDefaultAdvisoryCheck;
use App\Bridge\Check\Checks\BoardToolsSuppressedCheck;
use App\Bridge\Check\Checks\ChannelSnapshotCheck;
use App\Bridge\Check\Checks\ChannelTokenPathCheck;
use App\Bridge\Check\Checks\ChannelTransportCheck;
use App\Bridge\Check\Checks\CiAwaitsCheck;
use App\Bridge\Check\Checks\CiFailureFilterCheck;
use App\Bridge\Check\Checks\CiToolsStateCheck;
use App\Bridge\Check\Checks\ClientFleetCheck;
use App\Bridge\Check\Checks\ClientPackSourceCheck;
use App\Bridge\Check\Checks\DatabaseConnectivityCheck;
use App\Bridge\Check\Checks\EventFollowsConsumerCheck;
use App\Bridge\Check\Checks\GitHubDeliveryHistoryCheck;
use App\Bridge\Check\Checks\GitHubRepoAccessCheck;
use App\Bridge\Check\Checks\GitHubTokenFileCheck;
use App\Bridge\Check\Checks\GitHubTokenSourcesCheck;
use App\Bridge\Check\Checks\GitHubWebhookSubscriptionCheck;
use App\Bridge\Check\Checks\IdleNudgePostureCheck;
use App\Bridge\Check\Checks\InboxSurfacingConfigCheck;
use App\Bridge\Check\Checks\InstallConfigDirCheck;
use App\Bridge\Check\Checks\InstallEndpointUrlsCheck;
use App\Bridge\Check\Checks\InstallFlagValuesCheck;
use App\Bridge\Check\Checks\InstallProviderAdaptersCheck;
use App\Bridge\Check\Checks\InstallSecretDirCheck;
use App\Bridge\Check\Checks\InstallSuffixDsnCheck;
use App\Bridge\Check\Checks\JobsPostureCheck;
use App\Bridge\Check\Checks\ReceiverPostMaxSizeCheck;
use App\Bridge\Check\Checks\ReconcileRepoTokensCheck;
use App\Bridge\Check\Checks\RetentionPostureCheck;
use App\Bridge\Check\Checks\SharedIdentitiesCheck;
use App\Bridge\Check\Checks\SshLiveProbeCheck;
use App\Bridge\Check\Checks\SshPinnedLineCheck;
use App\Bridge\Check\Checks\StandupPostureCheck;
use App\Bridge\Check\Checks\WakeMembershipCheck;
use App\Bridge\Check\Checks\WritebackAlertChannelCheck;
use App\Bridge\Check\Checks\WritebackBoardStateCheck;
use App\Bridge\Check\Checks\WritebackByRefCheck;
use App\Bridge\Check\Checks\WritebackConfigCheck;
use App\Bridge\Check\Checks\WritebackIdentityCheck;
use App\Bridge\Check\Checks\WritebackMappingConfigCheck;
use App\Bridge\Check\Checks\WritebackOwedWritesTableCheck;
use App\Bridge\Check\Checks\WritebackSourceCoverageCheck;
use App\Bridge\Check\Checks\WritebackTokenCheck;
use App\Bridge\Check\CheckSlot;
use App\Bridge\Check\CheckTextRenderer;
use App\Bridge\Check\EnvRemedy;
use App\Bridge\Check\EventConsumers\EventConsumerReconciler;
use App\Bridge\Check\NextSteps;
use App\Bridge\Contracts\DeclaresConsumedEvents;
use App\Bridge\Contracts\EmitsWritebackReactions;
use App\Bridge\Retention\RetentionStoreProbe;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\AgentKanbanUsers;
use App\Bridge\Support\AgentRegistry;
use App\Bridge\Support\ChannelProbeEnvironment;
use App\Bridge\Support\ClassifierResolver;
use App\Bridge\Support\Finding;
use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Support\Severity;
use App\Bridge\Support\UntrustedText;
use App\Bridge\Tools\BoardToolAgentResolver;
use App\Bridge\Tools\ConfigSeenLedger;
use App\Bridge\Tools\SshProbeEnvironment;
use App\Bridge\Writeback\WritebackClientFactory;
use App\Bridge\Writeback\WritebackConfig;
use App\Bridge\Writeback\WritebackLeg;
use Illuminate\Console\OutputStyle;
use Symfony\Component\Console\Output\NullOutput;
use Throwable;

/**
 * Validate the install: config/secret dirs, DB connectivity, and that every
 * per-agent YAML parses. Run before going live (and in the cutover runbook).
 */
class CheckCommand extends BridgeCommand
{
    protected $signature = 'bridge:check {--probe-tools= : POST a live board_my_cards (ci_await_cancel to a scope-less, CI-only agent) to this /agent-tools/call endpoint per enabled agent (opt-in — verifies the same-box loopback recipe end to end; the endpoint is the value the channel server uses, e.g. https://<bridge-hostname>/agent-tools/call)}
                            {--probe-tools-ssh= : round-trip a live board_my_cards over ssh to this <user@host> — ci_await_cancel when every ssh agent is scope-less, and as the follow-up when the door answers not_served (opt-in — certifies the SSH-forced-command board-tools transport end to end; card 4952)}
                            {--format=text : output format — `text` (the operator report) or `json` (a versioned machine-readable document; see docs/check-json-contract.md). The checks that run, and the exit code, are identical either way.}';

    protected $description = 'Validate the bridge install config (dirs, DB connectivity, agent YAMLs)';

    private const FORMAT_TEXT = 'text';

    private const FORMAT_JSON = 'json';

    /** Built per run in {@see self::handle()}: the container can hand this instance to a second `Artisan::call`. */
    private CheckTextRenderer $text;

    /**
     * Findings this method's fail-soft envelopes produced, which belong to NO registered
     * check — the JSON document's `findings_outside_registry` (DL-249 stage 9).
     *
     * THEY ARE CAPTURED RATHER THAN JUST PRINTED because two of the four flip the exit
     * code. A document that omitted them would report every check clean and `ok: false`,
     * with nothing in it naming the cause. Reset per run.
     *
     * @var list<Finding>
     */
    private array $unattributed = [];

    public function handle(): int
    {
        $format = $this->strOption('format') ?? self::FORMAT_TEXT;
        if (! in_array($format, [self::FORMAT_TEXT, self::FORMAT_JSON], true)) {
            // FAIL CLOSED. Falling back to text would hand a machine consumer the
            // operator report on stdout with a zero exit — a typo'd --format silently
            // producing unparseable output is the false-clean shape one layer up.
            $this->error("bridge:check: unknown --format '{$format}' (expected: ".self::FORMAT_TEXT.', '.self::FORMAT_JSON.')');

            return self::FAILURE;
        }

        $ok = true;
        $json = $format === self::FORMAT_JSON;
        // A JSON run walks the same path and renders the same findings, to nowhere: the verdict cannot
        // depend on the format, and the document is the only thing on stdout.
        $this->text = new CheckTextRenderer($json ? new OutputStyle($this->input, new NullOutput) : $this->output);
        $this->unattributed = [];

        // The registry, and WHAT IS IN IT is {@see self::registry()}'s docblock — one
        // copy, beside the list it describes.
        $sshEnv = $this->laravel->make(SshProbeEnvironment::class);
        $runner = $this->registry($sshEnv, $this->strOption('probe-tools'), $this->strOption('probe-tools-ssh'));
        // Plan constraint (c): the surviving inline derivation in this method populates
        // the context; migrated checks read it, unmigrated code keeps its locals.
        $ctx = new CheckContext;

        // The two install directories — migrated to InstallConfigDirCheck and
        // InstallSecretDirCheck (DL-242 stage 6). Both checks read their config keys
        // RAW, and so does the derivation below: what they report on is the SETTING, and
        // the narrowed value published on the context cannot express an empty string or a
        // value env() coerced away from a string. Reading a config key a second time is
        // free of side effects, which is why this differs from the shared-identities read,
        // which LOGS: stage 5c preserved that one doubled under the byte-identical output
        // contract and card#5546 later collapsed it to a single read published on the
        // context. A second config() lookup has nothing to duplicate.
        if (! $this->text->emitReport($runner->run(CheckSlot::Install, $ctx))) {
            $ok = false;
        }

        if (! $this->text->emitReport($runner->run(CheckSlot::Database, $ctx))) {
            $ok = false;
        }

        // The inbox surfacing layout/mode config — migrated to InboxSurfacingConfigCheck
        // (DL-242 stage 6).
        if (! $this->text->emitReport($runner->run(CheckSlot::Inbox, $ctx))) {
            $ok = false;
        }

        if (! $this->text->emitReport($runner->run(CheckSlot::Retention, $ctx))) {
            $ok = false;
        }

        // The periodic-job registry (DL-325). Silent unless this install adopted the tick or
        // holds instances, so it costs a line only where there is one to give.
        if (! $this->text->emitReport($runner->run(CheckSlot::Jobs, $ctx))) {
            $ok = false;
        }

        // The standup digest (DL-306). Silent unless this install turned the digest on, so
        // like the registry above it costs a line only where there is one to give — and it
        // is the only surface that reads the gate's fault marker (card#8683 / DL-345).
        if (! $this->text->emitReport($runner->run(CheckSlot::Standup, $ctx))) {
            $ok = false;
        }

        // The idle nudge (DL-380). Silent unless this install turned the nudge on.
        if (! $this->text->emitReport($runner->run(CheckSlot::IdleNudge, $ctx))) {
            $ok = false;
        }

        // The per-install endpoint URLs and the provider/adapter coverage leg — migrated
        // to InstallEndpointUrlsCheck and InstallProviderAdaptersCheck (DL-242 stage 6).
        if (! $this->text->emitReport($runner->run(CheckSlot::Providers, $ctx))) {
            $ok = false;
        }

        $configDir = config('bridge.config_dir');
        $secretDir = config('bridge.secret_dir');
        // These two stay local and are published once the loop has finished; the three
        // SCOPE maps it accumulates are written straight to the context instead, because
        // their consumers migrated in stages 3a and 7a and a local kept alongside would
        // be a second copy to keep in step. See CheckContext for what each means — and
        // for why the two groups have different traps when read too early.
        $agentNames = [];
        $configs = [];
        $ctx->secretDir = is_string($secretDir) && str_starts_with($secretDir, '/') ? $secretDir : null;
        // Only whether a path under it can be FORMED — the legs reading it ask nothing
        // else. A dir that does not exist, or is insecure, is still a string here and is
        // reported by its own leg above.
        $ctx->configDir = is_string($configDir) ? $configDir : null;
        if (is_string($configDir) && is_dir($configDir)) {
            // PUBLISHED BY THE SCAN, because only the scan is entitled to say whether it
            // happened (card#8973 / DL-360). ⛔ THE EXECUTE BIT IS IN THE PREDICATE AND
            // `is_readable` ALONE IS NOT ENOUGH: a directory at mode 0400 passes both
            // `is_dir()` and `is_readable()` and then globs EMPTY, because LISTING a
            // directory needs the search (execute) bit. A reader re-deriving this from
            // `is_readable` therefore concludes the scan succeeded on exactly the shape
            // where it did not, and then reads the empty result as "this install has no
            // agent configs" — a confidently false claim about an install that may hold a
            // dozen. The 0400 case asserts both halves as preconditions before it runs, so
            // the trap is measured on whatever host runs the suite rather than recalled.
            $ctx->configDirScanned = is_readable($configDir) && is_executable($configDir);
            foreach (glob(rtrim($configDir, '/').'/*.yml') ?: [] as $file) {
                $name = basename($file, '.yml');
                $agentNames[] = $name;
                try {
                    $cfg = AgentConfig::load($name, $configDir);
                } catch (Throwable $e) {
                    $this->emitUnattributed(Finding::fail("agent config {$name}: ".RedactedErrorText::of($e))
                        ->withRemedy("correct {$name}.yml in the config dir as this error says, then re-run bridge:check; docs/config-schema.md lists the keys"));
                    $ok = false;
                    // NULL, NOT AN EMPTY LIST (card#5698): the load is what would have told
                    // us which scopes this agent subscribes to, so nothing about its
                    // coverage is known and every scope's absence from the maps below is in
                    // doubt. The empty list would claim it covers none.
                    $ctx->agentScopeCoverage->recordUnread($name, null);

                    continue;
                }
                $configs[] = $cfg;

                // The classifier-resolution gate — migrated to
                // AgentClassifierResolvableCheck (DL-242 stage 5a), run HERE so its line
                // stays at this agent's position (plan constraint (b)). THE `continue`
                // IS THE MIGRATION'S ONE COUPLING: an unresolvable classifier means every
                // remaining leg for this agent is skipped, exactly as the inline code did,
                // and CheckSlot::AgentClassifier is the abort slot that says so.
                if (! $this->text->emitReport($runner->runForAgent(CheckSlot::AgentClassifier, $cfg, $ctx))) {
                    $ok = false;
                    // The config PARSED, so this abort knows exactly which github scopes it
                    // is withholding (card#5698) — an agent subscribed to none of them
                    // cannot be the missing driver of any, and its abort must not cast doubt
                    // on an unrelated mapping's finding.
                    $abortedScopes = [];
                    foreach ($cfg->subscriptions as $sub) {
                        if ($sub->provider === 'github') {
                            $abortedScopes[] = $sub->scopeId;
                        }
                    }
                    $ctx->agentScopeCoverage->recordUnread($name, $abortedScopes);

                    continue;
                }

                // Every SPELLING this agent subscribed a github scope with (card#7124
                // review). UNCONDITIONAL — unlike the four maps below, which are gated on
                // a classifier or a family: the dispatcher's exact-spelling match is
                // classifier-independent, so the leg that reports a spelling split must not
                // inherit a gate that would silence it on the very install it is for.
                foreach ($cfg->subscriptions as $sub) {
                    if ($sub->provider === 'github') {
                        $ctx->githubScopeSpellings[CheckContext::canonicalScope($sub->scopeId)][] = $sub->scopeId;
                    }
                }

                // Record which github scopes this agent DRIVES the writeback for:
                // its classifier must emit writeback reactions (#2162). Detected
                // out-of-process (DL-025) — AgentClassifierResolvableCheck's
                // probeLoadable already passed above, so this child loads cleanly. Used
                // after the loop to flag orphaned writeback.json mappings (a mapping no
                // classifier drives) — and, per LEG, a mapping whose subscribed emitters
                // drive only its other leg (card#12050). The leg probes are out of process
                // too, and run only for an emitter.
                if (ClassifierResolver::probeImplements($cfg->classifierClass, EmitsWritebackReactions::class)) {
                    foreach (CheckContext::githubScopes($cfg) as $scope) {
                        $ctx->writebackEmittingScopes[$scope] = true;
                    }
                    $ctx->recordWritebackLegs($cfg, WritebackLeg::drivenBy($cfg->classifierClass));
                }

                // Gate 1 of all three coord-card families — the DL-198 create (card#8292),
                // the DL-204 move (#4357) and the card#6393 relane legs. ONE derivation
                // since card#8305: this stood here as three byte-near-identical blocks
                // differing only in a family string and a target map, and the third copy is
                // what let the create family ship with only one of its two `bridge:check`
                // legs. CheckContext owns it, beside the maps it fills — the shape, the
                // raw-config membership rule and the DL-293 key form are all documented
                // there, at one site rather than three.
                $ctx->recordCoordCardFamilies($cfg);

                // card#4183 (DL-196): record the top-level github event types this
                // agent's classifier CONSUMES per subscribed github scope, for the
                // event-follows-consumer check after the loop. DL-025-safe, mirroring
                // the orphan check above: probeImplements is OUT OF PROCESS; the
                // consumedEventTypes() call is on the instance for() already resolved
                // in-process (in AgentClassifierResolvableCheck, after its probeLoadable
                // passed — a cache hit here, never a fresh load), wrapped in
                // catch(Throwable) → a classifier whose declaration could not be read
                // contributes nothing to `consumed` (conservative — at worst a false WARN,
                // never a false clean). A classifier NOT implementing the interface is
                // recorded as `declared:false` so the check can disambiguate a possible
                // false positive (sola's #22 note).
                //
                // `declared` IS TRI-STATE, and `null` is the throw path (card#5698,
                // DL-257): the catch used to write `false`, turning *"it implements the
                // interface but we could not ask it"* into *"it does not declare"* — a
                // definite claim on evidence that cannot tell the two apart. `consumed`
                // is still empty either way; what changes is that nothing downstream may
                // now assert the classifier declares nothing. Third state over a bool for
                // the same reason as AgentScopeCoverage's null scopes (DL-255) and
                // KanbanClient::idList()'s null (DL-256).
                $declares = ClassifierResolver::probeImplements($cfg->classifierClass, DeclaresConsumedEvents::class);
                $consumed = [];
                if ($declares) {
                    try {
                        $instance = ClassifierResolver::for($cfg);
                        $consumed = $instance instanceof DeclaresConsumedEvents
                            ? $instance->consumedEventTypes($cfg->classifierConfig)
                            : [];
                        // Not the throw path: an instance that is not the probed interface
                        // is a measured in-process fact, and stays `false`.
                        $declares = $instance instanceof DeclaresConsumedEvents;
                    } catch (Throwable) {
                        $declares = null;
                        $consumed = [];
                    }
                }

                // The lazy-classifier-config advisories (DL-197's CI-failure name filter,
                // DL-213's wake_membership/comment_to population) — migrated to
                // CiFailureFilterCheck + WakeMembershipCheck (DL-242 stage 5a), run HERE
                // so their lines stay at this agent's position (plan constraint (b)) and
                // AFTER the derivation above, which prints nothing.
                if (! $this->text->emitReport($runner->runForAgent(CheckSlot::AgentPolicy, $cfg, $ctx))) {
                    $ok = false;
                }

                foreach ($cfg->subscriptions as $sub) {
                    if ($sub->provider === 'github') {
                        $ctx->githubScopeConsumers[$sub->scopeId][] = [
                            'agent' => $name,
                            'class' => $cfg->classifierClass,
                            'consumed' => $consumed,
                            'declared' => $declares,
                        ];
                    }
                }

                // The per-agent SECRET/TOKEN and CHANNEL legs, plus the DEPLOYED
                // channel-server snapshot (DL-229) — migrated to AgentWebhookSecretCheck,
                // AgentApiTokenCheck, ChannelTokenPathCheck, ChannelTransportCheck and
                // ChannelSnapshotCheck (DL-242 stages 1 and 5b), run HERE so their lines
                // stay interleaved at this agent's position (plan constraint (b)).
                // Nothing unmigrated prints inside this slot any more, which is why one
                // call site serves it. The migration's stage-by-stage accounting is the
                // plan doc's, deliberately not restated here.
                if (! $this->text->emitReport($runner->runForAgent(CheckSlot::AgentConfig, $cfg, $ctx))) {
                    $ok = false;
                }
            }
        }

        // Stage 8: why the three per-agent slots may never have been reached. Recorded
        // UNCONDITIONALLY and after the fact, which is safe by construction: a reason
        // surfaces only for a check the run recorded no disposition for, so noting one
        // that did run is inert. That is also why this cannot go stale against the loop
        // above — it describes causes, not control flow it has to stay in step with.
        $perAgentSkip = match (true) {
            // NOT "unreadable" any more: the arm below owns that case, so naming it here
            // would name a cause this arm no longer covers.
            ! is_string($configDir) || ! is_dir($configDir) => 'the config dir is unset or is not a directory, so no agent config was loaded',
            // A dir that EXISTS but this run cannot LIST passes the arm above, and its
            // glob() comes back empty — so without this arm the next one would tell the
            // operator the install has no agent config files, which is a confidently false
            // claim about an install that may hold a dozen. ⚑ IT READS THE SCAN'S OWN
            // VERDICT rather than re-deriving one (card#8973 / DL-360): this arm used
            // `is_readable($configDir)`, which answers YES for a 0400 directory that globs
            // empty because LISTING needs the search bit — so the arm written to prevent
            // the false claim did not fire on the one mode that produces it.
            // ⛔ "LISTED", NOT "READ", AND THE COMMENT ABOVE IS WHY. Once this arm reads the
            // scan's own verdict it fires on a `0400` directory — which IS readable and is
            // merely not traversable — so "could not be read" became a claim the operator can
            // disprove with `cat`, on the very mode this arm was widened to cover. The
            // remedy is in the sentence because the two modes take the same one: the account
            // needs read AND execute, and a 0000 dir lacking both is covered by it too.
            $ctx->configDirScanned !== true => 'the config dir could not be listed (it needs read + execute for this account), so no agent config was loaded',
            $agentNames === [] => 'this install has no agent config files (no *.yml in the config dir)',
            $configs === [] => 'no agent config parsed (see the errors above)',
            default => 'every parsed agent aborted before this leg (see the errors above)',
        };
        $runner
            ->noteNotRun(CheckSlot::AgentClassifier, $perAgentSkip)
            ->noteNotRun(CheckSlot::AgentPolicy, $perAgentSkip)
            ->noteNotRun(CheckSlot::AgentConfig, $perAgentSkip);

        // Constraint (c): the accumulation above is this method's; publishing it to the
        // context is what lets a check migrated in a LATER stage read it without also
        // migrating its producer.
        $ctx->configs = $configs;
        $ctx->agentNames = $agentNames;

        // DERIVATION, NOT ASSERTION (plan constraint (c)): building the registry is what
        // FINDS the id collisions — AgentRegistry accumulates and logs them at
        // construction, and collisions() only returns what the build already found. So
        // the build cannot move into either check that reads it: two checks each
        // constructing their own would re-log every collision on a colliding install, a
        // behavior change this migration's byte-identical output contract cannot see.
        //
        // THE FILE READ IS THE SAME SHAPE AND SITS OUTSIDE THE `$configs` HALF ON PURPOSE
        // (card#5546): reading it LOGS — a permissions fault, a non-object, one line per
        // wrongly-shaped entry — so the run reads it exactly once and publishes the state,
        // and SharedIdentitiesCheck reports on that rather than reading it again. It is
        // gated only on the config dir because that check must answer for an install whose
        // agent YAMLs all failed to parse; the registry keeps its own `$configs` gate,
        // because a roster of no agents is not a roster.
        if ($ctx->configDir !== null) {
            $shared = AgentRegistry::readSharedIdentities($ctx->configDir);
            $ctx->sharedIdentities = $shared;
            if ($configs !== []) {
                // The kanban ids this run COULD read: the roster leg reports a roster it
                // could not, so the registry here must not throw on one (DL-450).
                $kanban = AgentKanbanUsers::of($configs);
                $ctx->registry = AgentRegistry::fromAgentConfigs($configs, $shared->identities, $kanban->readable() ? $kanban->ids() : []);
            }
        }

        // The post-loop ROSTER/IDENTITY legs — migrated to AgentIdentityCollisionsCheck,
        // AgentTreatAsSignalCheck, AgentDefaultAgentCheck and SharedIdentitiesCheck
        // (DL-242 stage 5c), run HERE so their lines stay between the per-agent loop and
        // the writeback envelope (plan constraint (b)). They run after the loop rather
        // than inside it because the roster they assert against does not exist until
        // every YAML has been read.
        if (! $this->text->emitReport($runner->run(CheckSlot::AgentRoster, $ctx))) {
            $ok = false;
        }

        // writeback.json is optional (absent ⇒ writeback off). A malformed file
        // is fail-closed (load throws) — catch it as a preflight failure. The config
        // -plane assertions on a file that DID parse are registered checks
        // (CheckSlot::Writeback); what stays here is the load and its envelope.
        if (is_string($configDir) && is_file(rtrim($configDir, '/').'/writeback.json')) {
            try {
                // DERIVATION, NOT ASSERTION (plan constraint (c)): the load is what
                // populates the context; every assertion on the result is a registered
                // check.
                $ctx->writeback = WritebackConfig::load($configDir);
                if (! $this->text->emitReport($runner->run(CheckSlot::Writeback, $ctx))) {
                    $ok = false;
                }

                // Probe that the writeback token can actually SEE each mapped
                // board. A token whose user lost board membership (or a drifted
                // board_id) gets a 200 with 0 cards — NOT an HTTP error — so the
                // writeback silently no-ops every move (or duplicates a dependabot
                // card). Catch that degraded-but-not-erroring state HERE, at config
                // time. The assertions are registered checks (CheckSlot::WritebackProbe);
                // what stays here is the client construction — DERIVATION, not assertion
                // (plan constraint (c)) — and its fail-soft envelope.
                if ($ctx->writeback !== null && $ctx->writeback->mappings !== []) {
                    try {
                        $ctx->client = WritebackClientFactory::make();
                        if (! $this->text->emitReport($runner->run(CheckSlot::WritebackProbe, $ctx))) {
                            $ok = false;
                        }
                    } catch (Throwable $e) {
                        // THE SECOND FAIL-SOFT ENVELOPE, INLINE for the same reason the
                        // outer one is (DL-242 stage 3a): CheckRunner deliberately does not
                        // catch, so wrapping emitReport() keeps "a probe failure degrades to
                        // ONE FINDING" a property of this method rather than an assumption
                        // about this slot's checks' callees. Its realistic thrower is
                        // WritebackClientFactory::make() above — derivation, inline anyway.
                        //
                        // THE REASON IS PITCHED AT THE ENVELOPE, NOT AT THAT ONE THROWER.
                        // Naming the client construction would be a confident diagnosis the
                        // arm cannot support: a check throwing after the client built lands
                        // here too, and the line below would then print a different cause on
                        // the same screen. That width is also WHY the finding is
                        // `unvalidated` and not `warn` (DL-251): an envelope that cannot
                        // name its cause did not answer anything.
                        $runner->noteNotRun(CheckSlot::WritebackProbe, 'the writeback board-visibility probe could not be set up (see the warning above)');
                        // ESCAPED PRECAUTIONARILY (card#9200, DL-366), and for the
                        // envelope's OWN stated reason: the paragraph above says a check
                        // throwing AFTER the client built lands here too, and those checks
                        // read kanban through `->throw()` — so this arm can relay a
                        // `RequestException` carrying a response-body summary. An envelope
                        // that cannot name its cause cannot rule that cause out either.
                        $this->emitUnattributed(Finding::unvalidated('writeback: skipped board-visibility probe, so whether the writeback token sees the mapped boards is NOT known')
                            ->withRemedy('correct what the detail names (a person, never an agent, places a token); after a change to .env, '.EnvRemedy::RELOAD.' as '.EnvRemedy::RECEIVER_USER)
                            ->withDetail(UntrustedText::forOperator(RedactedErrorText::of($e))));
                    }
                } else {
                    $runner->noteNotRun(CheckSlot::WritebackProbe, 'writeback.json declares no repo mappings, so there is no board to probe');
                }
            } catch (Throwable $e) {
                // THE FAIL-SOFT ENVELOPE STAYS INLINE, WRAPPING the emitReport() calls
                // rather than moving into a check (DL-242 stage 3a). CheckRunner
                // deliberately does not catch, so a check that threw would ABORT
                // bridge:check where today this arm turns the throw into one error line
                // plus a non-zero exit. Keeping it here preserves that by construction.
                // The realistic thrower is WritebackConfig::load above — every leg the
                // registered checks own is total (see ReconcileRepoTokensCheck) or carries
                // its own catch (see WritebackBoardStateCheck) — but the envelope is what
                // makes that a property of this method rather than an assumption about
                // every registered writeback check's callees.
                //
                // WHICH IS EXACTLY WHY THE REASON DOES NOT NAME THE LOAD. The envelope is
                // wider than its likeliest thrower, so a reason saying "writeback.json
                // could not be loaded" would be a confident diagnosis for any check that
                // threw after it parsed — contradicting the error line printed below it.
                $wbAborted = 'the writeback checks could not be completed (see the error above)';
                $ctx->writebackUnread = $ctx->writeback === null;
                $runner
                    ->noteNotRun(CheckSlot::Writeback, $wbAborted)
                    ->noteNotRun(CheckSlot::WritebackProbe, $wbAborted);
                $this->emitUnattributed(Finding::fail('writeback.json: '.RedactedErrorText::of($e))
                    ->withRemedy('correct what this error names, then re-run bridge:check; docs/writeback.md describes writeback.json'));
                $ok = false;
            }
        } else {
            $noWriteback = 'this install has no readable writeback.json, so the PR-to-card writeback is off';
            $runner
                ->noteNotRun(CheckSlot::Writeback, $noWriteback)
                ->noteNotRun(CheckSlot::WritebackProbe, $noWriteback);
        }

        // card#11201: the legs that reach GitHub with the placed token file and nothing else.
        // OUTSIDE the writeback envelope because the `protocol:invalid` label needs no
        // writeback.json; it reads the envelope's outcome (`writeback`, `writebackUnread`), so
        // it runs after it.
        if (! $this->text->emitReport($runner->run(CheckSlot::GithubTokenFile, $ctx))) {
            $ok = false;
        }

        // card#4183 (DL-196): event-follows-consumer — WARN (never fail) when a github
        // event type has ARRIVED for a scope but no enabled classifier consumes it.
        // Independent of writeback (a coord agent has no writeback), which is why it is
        // outside the envelope above. Migrated to EventFollowsConsumerCheck (DL-242
        // stage 7a). THE RETURN IS HONOURED EVEN THOUGH THE CHECK CANNOT FAIL TODAY —
        // it yields only ok/warn/unvalidated, so this arm is unreachable now, and it is
        // still not defensive code: DL-251 re-assigned severities across this command
        // (cards#5291/#5292) and left this check's set unchanged, but a call site that
        // ignored the return because "this one only warns" would swallow the first `fail`
        // the next re-assignment gives it, silently.
        //
        // DERIVATION, NOT ASSERTION (plan constraint (c)) — and hoisted here in DL-249
        // stage 9 for the reason the AgentRegistry build above is: TWO renderers read it.
        // The check turns it into prose; the JSON document emits it as data. A check
        // deriving its own would re-run the per-scope query behind the other renderer's
        // back and could disagree with it (card#5229).
        //
        // DL-460: `CiAwaitGate` is an install-wide consumer (`CONSUMED_EVENT_TYPES`) once any
        // agent can call `ci_await` — an ENABLED board_tools block — so that set is derived
        // here, before the reconciliation that reads it, rather than in the board-tools plane
        // below that also reads it.
        $ctx->boardToolsEnabled = array_values(array_filter(
            $configs,
            fn (AgentConfig $c) => $c->boardTools !== null && $c->boardTools->enabled,
        ));
        $eventConsumers = (new EventConsumerReconciler)->reconcile(
            $ctx->githubScopeConsumers,
            EventConsumerReconciler::installWideConsumed($ctx->boardToolsEnabled),
        );
        $ctx->eventConsumers = $eventConsumers;
        if (! $this->text->emitReport($runner->run(CheckSlot::EventConsumer, $ctx))) {
            $ok = false;
        }

        // card#9150: the only leg that asks GITHUB about a github subscription. Every other
        // surface for one is bridge-side and stays green while the repo's webhook is gone,
        // because `bridge:provision` cannot see github at all — so the declared config and
        // the live remote state had no comparison anywhere in the product.
        //
        // ⛔ IT CAN FAIL THE RUN, which is new for this plane and was chosen with the
        // consequence in view: a hook list READ TO THE END with no matching hook is a deaf
        // agent. A read that could not happen is `unvalidated` and moves nothing — the check
        // owns that split, and it is the half that keeps this from redding every install
        // whose token may not enumerate hooks.
        //
        // NO DERIVATION HERE. Unlike the event-consumer plane above, nothing in this leg is
        // read by a second renderer: the JSON document and the operator report both render
        // its findings, and the NEXT STEPS block reads the scopes it publishes on the context.
        //
        // DL-382: THE SAME SLOT CARRIES THE PASSIVE HALF — each declared scope judged against its
        // own delivery record. It needs no token and no network, which is the point: the hook-list
        // read above is `COULD NOT LOOK` on every repo this install does not administer. It never
        // fails the run (a silent record is an inference from absence), so this slot's exit-code
        // behaviour is still the hook-list leg's alone.
        if (! $this->text->emitReport($runner->run(CheckSlot::GithubWebhook, $ctx))) {
            $ok = false;
        }

        // DL-217 (default-ON per v7): board-tools health, migrated to the registry in
        // DL-242 stage 7b. A default-on block that could not be satisfied
        // (suppressedReason) and a dead/ambiguous bearer FAIL (a broken enablement, not
        // opt-in); the board-STATE legs (swimlane/stage on board, service-user
        // membership) NEVER FAIL (DL-220 split — a transient/empty kanban read must not
        // FAIL the install check). They said "stay WARN" until DL-251 split them: `warn`
        // where the leg answered badly, `unvalidated` where the read never resolved.
        // What stays here is derivation: the bearer index, the SECOND kanban client, and the
        // ssh subset. Which agents have the block enabled is derived above the event-consumer
        // reconciliation, which reads it (DL-460).

        // ⚑ A WRITE, INSIDE A CHECK COMMAND, ON PURPOSE (card#8973 / DL-360). `bridge:check`
        // is the one path that already parses every agent's block AND touches this bridge's
        // database, and the fact being recorded — "this install saw an enabled block for
        // this agent" — is exactly the one the CURRENT config can no longer supply once the
        // block is gone. Recording it from every config load instead would be a database
        // write on the request-parsing path. It runs BEFORE the legs that read it so the run
        // sees its own sightings, and it is best-effort by construction: the ledger swallows
        // and logs its own failures rather than letting an audit row abort a diagnostic.
        ConfigSeenLedger::recordSightings($configs);

        // FIRST, and OUTSIDE the enabled-subset guard below: a suppressed block is
        // enabled=false, so a fleet whose only board_tools agent is suppressed has an
        // EMPTY subset and this is the only place its failure surfaces.
        if (! $this->text->emitReport($runner->run(CheckSlot::BoardToolsSuppression, $ctx))) {
            $ok = false;
        }

        // OUTSIDE THE GUARD FOR A STRONGER REASON THAN THE SUPPRESSION SCAN'S: this leg's
        // subject is an agent that is NOT in the enabled subset at all, and the install it
        // was written for had lost EVERY block — so an empty subset is precisely the state
        // it must speak in. It also populates `$ctx->boardToolsLost`, which the NEXT STEPS
        // derivation below reads to withhold the `no_block` line for a seat just
        // reported LOST.
        if (! $this->text->emitReport($runner->run(CheckSlot::BoardToolsLost, $ctx))) {
            $ok = false;
        }

        if ($ctx->boardToolsEnabled !== []) {
            // DERIVATION, NOT ASSERTION (plan constraint (c)), for the same reason the
            // AgentRegistry build above is: the resolver READS each enabled HTTP agent's
            // token file and LOGS every collision at CONSTRUCTION, and problems() only
            // returns what the build already found. A check building its own would re-read
            // those secrets and re-log every collision — invisible to this migration's
            // output contract, which is exactly why it cannot move.
            $ctx->boardToolsResolver = new BoardToolAgentResolver($configs);
            if (! $this->text->emitReport($runner->run(CheckSlot::BoardToolsBearer, $ctx))) {
                $ok = false;
            }

            // THE THIRD FAIL-SOFT ENVELOPE, INLINE, AND NARROW ON PURPOSE. Its realistic
            // thrower is the factory call it wraps; widening it around the loops below
            // would make any inner throw print the client-unavailable diagnosis — a
            // CHANGED DIAGNOSIS, not a refactor.
            //
            // IT SKIPS THE BOARD-STATE LEGS ONLY (DL-275). The inline code's `return` took
            // the ssh legs with it and stage 7b preserved that; card#5474 is that the ssh
            // legs READ NOTHING FROM THIS CLIENT — the pinned-line probe is offline
            // (authorized_keys + the agent's own config) and the advisory reads a map the
            // ssh loop itself fills. Skipping them here made an absent writeback secret
            // silently disarm the ssh security certification: a `pty`-granting
            // forced-command line exits 1 with the token present, and USED TO exit 0,
            // saying nothing, without it. The skip set is now exactly this client's
            // dependents.
            //
            // card#11283: ONLY A SCOPED AGENT NEEDS THIS CLIENT. A scope-less block is served the
            // CI tools, which never build it, so an install whose enabled agents are all
            // scope-less is not told its tools "will fail at call time" for want of a token they
            // never use, and the count names the agents that would.
            $scopedAgents = array_values(array_filter($ctx->boardToolsEnabled, static fn (AgentConfig $c): bool => $c->boardTools?->isScopeless() === false));
            if ($scopedAgents === []) {
                $runner->noteNotRun(CheckSlot::BoardToolsState, 'every enabled board_tools agent is scope-less (CI tools only), so there is no board to read');
            } else {
                try {
                    $ctx->boardToolsClient = WritebackClientFactory::make();
                } catch (Throwable $e) {
                    $runner->noteNotRun(CheckSlot::BoardToolsState, 'the board-tools kanban client is unavailable (see the warning above)');
                    $this->emitUnattributed(Finding::warn('board_tools: enabled for '.count($scopedAgents).' agent(s) with a board scope but the kanban writeback client is unavailable, so every board tool will fail at call time')
                        ->withRemedy('correct what the detail names: BRIDGE_KANBAN_API_BASE_URL in .env, or the token file, which a person, never an agent, places with mode 600, owned by '.EnvRemedy::RECEIVER_USER.'; after a change to .env, '.EnvRemedy::RELOAD)
                        ->withDetail(RedactedErrorText::of($e).'. The board tools read and write with the least-privilege writeback token'));
                }
            }

            if ($ctx->boardToolsClient !== null) {
                foreach ($ctx->boardToolsEnabled as $cfg) {
                    if (! $this->text->emitReport($runner->runForAgent(CheckSlot::BoardToolsState, $cfg, $ctx))) {
                        $ok = false;
                    }
                }
            }

            // The CLIENT-half report (card#7756 / DL-313). Every plane above and below
            // observes the BRIDGE side of the door; this is the only leg that says
            // anything about the CALLING SEAT — and it can, only because the seat already
            // reports by calling. (What the row proves is bounded: the leg's own ok line
            // names the other things that stamp it.)
            //
            // ITS OWN LOOP, OUTSIDE THE CLIENT GUARD ABOVE, for the DL-275 reason: it reads
            // one row of this bridge's own database and nothing the board-tools kanban
            // client produces, so a missing writeback token must not decide whether the
            // client half gets reported. INSIDE the enabled-subset guard, because an agent
            // with no enabled block has no client half to ask about.
            foreach ($ctx->boardToolsEnabled as $cfg) {
                if (! $this->text->emitReport($runner->runForAgent(CheckSlot::BoardToolsClientHalf, $cfg, $ctx))) {
                    $ok = false;
                }
            }

            // The SSH-transport pinned-line probe (card 4952) — offline, runs in the
            // default bridge:check. A present-but-bad forced-command line (grants
            // pty/forwarding), an ambiguous/absent-authoritative line, or a
            // FIPS-rejected key FAILs; an UNVERIFIABLE (non-root / relocated keyfile)
            // leg reports `unvalidated` (it WARNed until DL-251 — it may have read the
            // wrong file, so it answered nothing) and names the `sudo bridge:check`
            // cert step — never a false OK, never a hard red. The board-tools
            // security boundary is this pinned
            // line plus the live round-trip, never the account's sshd posture: card
            // 5091 retired the account-level hardening because the ssh-account
            // routinely doubles as the operator's interactive login.
            //
            // OUTSIDE THE CLIENT GUARD ABOVE (DL-275, card#5474): this plane is offline and
            // reads nothing the failed construction would have produced, so a missing
            // writeback token must not decide whether the ssh boundary gets certified. It
            // stays INSIDE the enabled-subset guard because that dependency is real — with
            // no enabled block there is no ssh agent to certify. `SshLiveProbeCheck`, the
            // heavier opt-in LIVE round-trip, has always run outside this guard; the
            // offline probe needing strictly less was the one gated on the client.
            $sshAgents = array_values(array_filter(
                $ctx->boardToolsEnabled,
                fn (AgentConfig $c) => $c->boardTools?->transport === 'ssh',
            ));
            if ($sshAgents === []) {
                $noSsh = 'no enabled board_tools agent uses the ssh transport';
                $runner
                    ->noteNotRun(CheckSlot::BoardToolsSsh, $noSsh)
                    ->noteNotRun(CheckSlot::BoardToolsSshAdvisory, $noSsh);
            }

            foreach ($sshAgents as $cfg) {
                $report = $runner->runForAgent(CheckSlot::BoardToolsSsh, $cfg, $ctx);
                // DERIVATION FROM A CHECK'S RESULTS — the one place this command
                // derives context from the registry rather than from the install (see
                // CheckContext::$sshSetupIncomplete). Selected BY ID, not by walking
                // the whole report: a second check migrated into this slot later must
                // not silently start feeding the DL-225 advisory.
                foreach ($report->results as $result) {
                    if ($result->id !== SshPinnedLineCheck::ID) {
                        continue;
                    }
                    foreach ($result->findings as $finding) {
                        if (self::severityMeansSetupIncomplete($finding->severity)) {
                            $ctx->sshSetupIncomplete[$cfg->agentName] = true;
                        }
                    }
                }
                if (! $this->text->emitReport($report)) {
                    $ok = false;
                }
            }

            // The DL-225 advisory emits AFTER the whole loop above, so it is a SECOND
            // pass over the same agents rather than a check in that slot — folding it
            // in would print each agent's advisory before the next agent's
            // pinned-line result.
            foreach ($sshAgents as $cfg) {
                if (! $this->text->emitReport($runner->runForAgent(CheckSlot::BoardToolsSshAdvisory, $cfg, $ctx))) {
                    $ok = false;
                }
            }

            // card#10567: whether this release's client pack is published (B2), then the fleet's
            // client states over the same enabled subset (B4).
            if (! $this->text->emitReport($runner->run(CheckSlot::ClientFleet, $ctx))) {
                $ok = false;
            }
        } else {
            // The board-tools planes are the second-largest not-run population on a
            // healthy install (4 of the 13 on `minimal`). An ELSE rather than a
            // complementary `if`: an inverted copy of this condition would be a second
            // place to keep in step, and one more predicate in the coverage table.
            $noBoardTools = 'no agent has an enabled board_tools block';
            $runner
                ->noteNotRun(CheckSlot::BoardToolsBearer, $noBoardTools)
                ->noteNotRun(CheckSlot::BoardToolsState, $noBoardTools)
                ->noteNotRun(CheckSlot::BoardToolsClientHalf, $noBoardTools)
                ->noteNotRun(CheckSlot::BoardToolsSsh, $noBoardTools)
                ->noteNotRun(CheckSlot::BoardToolsSshAdvisory, $noBoardTools)
                ->noteNotRun(CheckSlot::ClientFleet, $noBoardTools);
        }

        // DL-217: opt-in live board-tools probe. Offline by default (like the rest of
        // this command's local checks); when --probe-tools names the endpoint the
        // channel server will use, exercise the real loopback path end to end. A
        // non-2xx or an isolation mismatch is a HARD failure (it certifies a broken
        // enablement), unlike the offline legs above, which never fail. Migrated to
        // BoardToolsHttpProbeCheck; run unconditionally — the check holds the flag and is
        // silent when it was not passed (plan constraint (a)).
        if (! $this->text->emitReport($runner->run(CheckSlot::ProbeTools, $ctx))) {
            $ok = false;
        }

        // card 4952: opt-in live ssh round-trip. Certifies the SSH-forced-command
        // transport end to end (reachable, JSON-clean stdout, ok:true, scope header
        // matches a configured ssh agent's lane). A failure is a HARD failure.
        // Migrated to SshLiveProbeCheck; run unconditionally — the check holds the flag
        // and is silent when it was not passed (plan constraint (a)).
        if (! $this->text->emitReport($runner->run(CheckSlot::ProbeToolsSsh, $ctx))) {
            $ok = false;
        }

        // card#8959 (DL-352): what an agent should RUN NEXT to finish enabling board tools,
        // per agent. DERIVED, NOT MEASURED — {@see NextSteps} reads the configs this run
        // parsed, the bearer index it built once, the ssh readback above and the
        // client-half results, and walks nothing. Hoisted ABOVE the json branch for the
        // same reason the event-consumer reconciliation is: TWO renderers read it, and a
        // second derivation could disagree with the first.
        //
        // NOTHING HERE TOUCHES `$ok`. The block yields values, not findings, so it cannot
        // reach the one arm ({@see CheckTextRenderer::emitFinding()}'s `fail`) that moves the exit code
        // — the enablement gaps it points at are already reported, at their own severities,
        // by the legs above.
        $nextSteps = NextSteps::derive($ctx, $runner->results());

        // DL-249 STAGE 9: the machine document, and the ONLY thing this run writes to
        // stdout when it was asked for.
        //
        // IT READS THE SAME `$ok` THE RETURN BELOW DOES, which is what makes "the exit
        // contract is untouched" true by construction rather than by agreement: the
        // document's verdict and the exit code are one variable, so no renderer can
        // compute one of them differently.
        if ($json) {
            $this->line((new CheckJsonRenderer)->encode(
                $ok,
                $runner->results(),
                $runner->inventory(),
                $this->unattributed,
                $eventConsumers,
                $ctx->agentScopeCoverage,
                $nextSteps,
            ));

            return $ok ? self::SUCCESS : self::FAILURE;
        }

        $this->text->emitClosing($runner->inventory(), $nextSteps);

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Build the check registry — the DEFINITIVE list of what `bridge:check` inspects.
     *
     * EXTRACTED IN STAGE 8 SO THE REGISTERED SET CAN BE PINNED. Before that, nothing
     * asserted which checks this command registers (the plan's disproved-claims item 7):
     * a check dropped from the list below was caught only if its absence changed golden
     * output, so a check silent on the fixture set could be unregistered silently — the
     * same green-because-never-looked shape the registry exists to remove, one level up.
     * `CheckCommandRegistrationTest` now asserts this exact id set, and it reaches this
     * method rather than re-deriving the list, so the test cannot agree with a copy of
     * itself.
     *
     * Deliberately a private method on the command and NOT a new class: the plan's target
     * design shrinks `handle()` to build-context/run/render/exit and collapses the slot
     * enum, and that structural commitment belongs to the final stage making it
     * deliberately — not to stage 8 as a side effect.
     *
     * REGISTRATION IS UNCONDITIONAL (plan constraint (a)) — an opt-in probe's flag is a
     * CONSTRUCTOR ARGUMENT, never an `if` around register(). Built per run: the container
     * can hand this command back for a second Artisan::call, and a retained runner would
     * re-register into the same id namespace.
     *
     * THE TWO FLAG VALUES ARE PARAMETERS, not `strOption()` reads from inside. What is
     * registered must not depend on console input state this method reaches for itself:
     * that made the registered set unobservable without booting an input, which is a
     * property of the thing being pinned, not of the test.
     */
    private function registry(SshProbeEnvironment $sshEnv, ?string $probeTools, ?string $probeToolsSsh): CheckRunner
    {
        return (new CheckRunner)
            ->register(CheckSlot::Install, new InstallConfigDirCheck, new InstallSecretDirCheck, new InstallFlagValuesCheck, new ReceiverPostMaxSizeCheck)
            ->register(CheckSlot::Database, new DatabaseConnectivityCheck, new InstallSuffixDsnCheck, new WritebackOwedWritesTableCheck, new CiAwaitsCheck)
            ->register(CheckSlot::Inbox, new InboxSurfacingConfigCheck)
            ->register(CheckSlot::Retention, new RetentionPostureCheck($this->laravel->make(RetentionStoreProbe::class)))
            ->register(CheckSlot::Jobs, new JobsPostureCheck)
            ->register(CheckSlot::Standup, new StandupPostureCheck)
            ->register(CheckSlot::IdleNudge, new IdleNudgePostureCheck)
            ->register(CheckSlot::Providers, new InstallEndpointUrlsCheck, new InstallProviderAdaptersCheck)
            ->registerPerAgent(CheckSlot::AgentClassifier, new AgentClassifierResolvableCheck)
            ->registerPerAgent(CheckSlot::AgentPolicy, new CiFailureFilterCheck, new WakeMembershipCheck)
            ->registerPerAgent(
                CheckSlot::AgentConfig,
                new AgentWebhookSecretCheck,
                new AgentApiTokenCheck,
                new ChannelTokenPathCheck,
                new ChannelTransportCheck($this->laravel->make(ChannelProbeEnvironment::class)),
                new ChannelSnapshotCheck(base_path('examples/channel-servers')),
            )
            ->register(
                CheckSlot::AgentRoster,
                new AgentIdentityCollisionsCheck,
                new AgentKanbanUserRosterCheck,
                new AgentTreatAsSignalCheck,
                new AgentDefaultAgentCheck,
                new SharedIdentitiesCheck,
                new AgentCoordinationIdentityCheck,
            )
            ->register(
                CheckSlot::Writeback,
                new WritebackConfigCheck,
                new WritebackIdentityCheck,
                new WritebackAlertChannelCheck,
                new WritebackTokenCheck,
                new ReconcileRepoTokensCheck,
                new WritebackMappingConfigCheck,
            )
            ->register(
                CheckSlot::WritebackProbe,
                new WritebackByRefCheck,
                new WritebackBoardStateCheck,
                new WritebackSourceCoverageCheck,
            )
            ->register(CheckSlot::GithubTokenFile, new GitHubTokenFileCheck, new GitHubRepoAccessCheck, new GitHubTokenSourcesCheck)
            ->register(CheckSlot::EventConsumer, new EventFollowsConsumerCheck)
            ->register(CheckSlot::GithubWebhook, new GitHubWebhookSubscriptionCheck, new GitHubDeliveryHistoryCheck)
            ->register(CheckSlot::BoardToolsSuppression, new BoardToolsSuppressedCheck)
            ->register(CheckSlot::BoardToolsLost, new BoardToolsLostCheck)
            ->register(CheckSlot::BoardToolsBearer, new BoardToolsBearerCheck)
            ->registerPerAgent(CheckSlot::BoardToolsState, new BoardToolsBoardStateCheck)
            ->registerPerAgent(CheckSlot::BoardToolsClientHalf, new BoardToolsClientHalfCheck(base_path('examples/channel-servers')), new CiToolsStateCheck)
            ->registerPerAgent(CheckSlot::BoardToolsSsh, new SshPinnedLineCheck($sshEnv))
            ->registerPerAgent(CheckSlot::BoardToolsSshAdvisory, new BoardToolsSshDefaultAdvisoryCheck)
            ->register(CheckSlot::ClientFleet, new ClientPackSourceCheck(base_path('VERSION')), new ClientFleetCheck)
            ->register(CheckSlot::ProbeTools, new BoardToolsHttpProbeCheck($probeTools))
            ->register(CheckSlot::ProbeToolsSsh, new SshLiveProbeCheck($sshEnv, $probeToolsSsh));
    }

    /**
     * Whether a pinned-line finding's severity means the agent's ssh setup is
     * INCOMPLETE (feeds the DL-225 advisory only).
     *
     * ⚠ AFTER DL-251 THIS IS EXTENSIONALLY `$severity !== Severity::Ok` — the very proxy
     * DL-236 (f) replaced — AND THAT IS SAID OUT LOUD RATHER THAN LEFT TO BE DISCOVERED.
     * Exactly one thing still separates them, and it is the thing the proxy was rejected
     * for: this is an exhaustive `match`, so a FIFTH {@see Severity} case is a phpstan
     * error here and has to be assigned deliberately, where `!== Ok` would sweep it in
     * silently. The form is doing its job precisely when it looks redundant.
     *
     * `Unvalidated` MOVED TO `true` IN DL-251, IN THE SAME CHANGE AS THE SWEEP AND
     * NECESSARILY SO. The two findings this method's only caller can see are
     * `SshTransportProbe::probePinnedLine()`'s, and its two `warn`s — an unreadable
     * `authorized_keys` and no matching line at a non-authoritative path — are exactly
     * the sites the sweep re-assigns. Left at `false` this would have gone from
     * flagging both to flagging neither, silently dropping the DL-225 advisory on the
     * install shape it was written for (the `board-tools-ssh-default-transport-advisory`
     * golden carries both lines, so omitting the widening reds it).
     *
     * ⚠ THIS NARROWS THE card-5170 HAZARD, IT DOES NOT DISCHARGE IT — the guard below
     * is a TRIPWIRE, NOT A PROOF. The rejected `!== 'ok'` proxy was rejected because a
     * later severity would be swept in without anyone deciding; post-sweep,
     * `unvalidated` on this path means "could not read authorized_keys" (setup IS
     * incomplete) and would equally mean the opposite for any future structurally-
     * unmeasurable finding — the SAME enum value, which no severity assertion can
     * separate. `CheckCommandSeverityContractTest` therefore pins the severities
     * `SshPinnedLineCheck` actually emits and reds when that set MOVES; it cannot
     * classify what moved into it. Recorded as DL-238(g), narrowed, not closed.
     *
     * ROOT CAUSE, NAMED AND OUT OF SCOPE (canon #2): the advisory infers an install
     * FACT from a SEVERITY. Having `probePinnedLine()` report setup-incompleteness
     * directly removes the coupling instead of re-tuning this map — DL-251.
     */
    private static function severityMeansSetupIncomplete(Severity $severity): bool
    {
        return match ($severity) {
            Severity::Warn, Severity::Fail, Severity::Unvalidated => true,
            Severity::Ok => false,
        };
    }

    /**
     * Render a finding this method's fail-soft envelopes produced — one belonging to no
     * registered check — and RECORD it for the JSON document (DL-249 stage 9).
     *
     * IT DELIBERATELY DOES NOT TOUCH `$ok`. The two `fail` sites set it themselves, one
     * line below their call, exactly as they did when they called `error()` directly:
     * routing the exit decision through this would have moved a control-flow fact into a
     * helper for no gain, and the property that matters is asserted instead —
     * `CheckJsonContractTest` requires `ok === false` on any document carrying a `fail`
     * anywhere, so a future envelope that forgets its `$ok = false` reds rather than
     * shipping a document that contradicts itself.
     */
    private function emitUnattributed(Finding $finding): void
    {
        $this->unattributed[] = $finding;
        $this->text->emitFinding($finding);
    }
}
