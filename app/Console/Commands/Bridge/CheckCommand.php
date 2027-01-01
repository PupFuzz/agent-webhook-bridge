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
use App\Bridge\Check\EventConsumers\EventConsumerReconciliation;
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
use App\Bridge\Support\SubscriptionRegistry;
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

    // The state of one run, which the phases below share. handle() sets every one of them, because the
    // container can hand this instance to a second `Artisan::call`.

    private CheckRunner $runner;

    private CheckContext $ctx;

    private CheckTextRenderer $text;

    /** The verdict. Only {@see self::record()} changes it. */
    private bool $ok = true;

    /**
     * Findings that belong to no registered check. The JSON document needs them: some decide the exit
     * code, and without them it would say `ok: false` over checks that are all clean.
     *
     * @var list<Finding>
     */
    private array $unattributed = [];

    public function handle(): int
    {
        $format = $this->strOption('format') ?? self::FORMAT_TEXT;
        if (! in_array($format, [self::FORMAT_TEXT, self::FORMAT_JSON], true)) {
            // No fallback to text: a machine consumer would get the operator report with exit 0.
            $this->error("bridge:check: unknown --format '{$format}' (expected: ".self::FORMAT_TEXT.', '.self::FORMAT_JSON.')');

            return self::FAILURE;
        }
        $json = $format === self::FORMAT_JSON;

        $this->runner = $this->registry(
            $this->laravel->make(SshProbeEnvironment::class),
            $this->strOption('probe-tools'),
            $this->strOption('probe-tools-ssh'),
        );
        $this->ctx = new CheckContext;
        // A JSON run walks the same path and renders the same findings, to nowhere: the verdict cannot
        // depend on the format, and the document is the only thing on stdout.
        $this->text = new CheckTextRenderer($json ? new OutputStyle($this->input, new NullOutput) : $this->output);
        $this->ok = true;
        $this->unattributed = [];

        $this->emit(CheckSlot::Install);
        $this->emit(CheckSlot::Database);
        $this->emit(CheckSlot::Inbox);
        $this->emit(CheckSlot::Retention);
        $this->emit(CheckSlot::Jobs);
        $this->emit(CheckSlot::Standup);
        $this->emit(CheckSlot::IdleNudge);
        $this->emit(CheckSlot::Providers);

        $this->checkAgents();
        $this->checkRoster();
        $this->checkWriteback();
        // After the writeback phase, whose outcome it reads. It runs without a writeback.json too: the
        // `protocol:invalid` label needs the token and no mapping.
        $this->emit(CheckSlot::GithubTokenFile);
        $eventConsumers = $this->checkEventConsumers();
        $this->emit(CheckSlot::GithubWebhook);
        $this->checkBoardTools();
        $this->emit(CheckSlot::ProbeTools);
        $this->emit(CheckSlot::ProbeToolsSsh);

        $this->close($json, $eventConsumers);

        return $this->ok ? self::SUCCESS : self::FAILURE;
    }

    /** Run one slot, for one agent where the slot is per agent, and print it. Returns false on a `fail`. */
    private function emit(CheckSlot $slot, ?AgentConfig $agent = null): bool
    {
        return $this->record($this->text->emitReport($agent === null
            ? $this->runner->run($slot, $this->ctx)
            : $this->runner->runForAgent($slot, $agent, $this->ctx)));
    }

    /** Print a finding of this command itself, which belongs to no registered check. */
    private function emitUnattributed(Finding $finding): void
    {
        $this->unattributed[] = $finding;
        $this->record($this->text->emitFinding($finding));
    }

    private function record(bool $passed): bool
    {
        $this->ok = $this->ok && $passed;

        return $passed;
    }

    /** Load every agent config and run the per-agent checks, each agent's lines together. */
    private function checkAgents(): void
    {
        $configDir = config('bridge.config_dir');
        $secretDir = config('bridge.secret_dir');
        // Narrowed, for the checks that build a path from them. The install checks read the settings
        // raw: an empty or non-string one can only be reported from there.
        $this->ctx->configDir = is_string($configDir) ? $configDir : null;
        $this->ctx->secretDir = is_string($secretDir) && str_starts_with($secretDir, '/') ? $secretDir : null;

        // Published after the loop: a check inside it must not take a partial roster for the whole one.
        $agentNames = [];
        $configs = [];
        if (is_string($configDir) && is_dir($configDir)) {
            // Listing needs the execute bit. A directory with mode 0400 is readable and still globs
            // empty, which would read as "this install has no agents".
            $this->ctx->configDirScanned = is_readable($configDir) && is_executable($configDir);
            foreach ((new SubscriptionRegistry($configDir))->eachConfig() as $name => $loaded) {
                $agentNames[] = $name;
                if ($loaded instanceof Throwable) {
                    $this->emitUnattributed(Finding::fail("agent config {$name}: ".RedactedErrorText::of($loaded))
                        ->withRemedy("correct {$name}.yml in the config dir as this error says, then re-run bridge:check; docs/config-schema.md lists the keys"));
                    // Null, not an empty list: which scopes this agent covers is unknown.
                    $this->ctx->agentScopeCoverage->recordUnread($name, null);

                    continue;
                }
                $configs[] = $loaded;
                $this->checkAgent($loaded);
            }
        }
        $this->ctx->agentNames = $agentNames;
        $this->ctx->configs = $configs;

        // Noting a slot that did run changes nothing: a reason shows only for a check with no result.
        $notRun = $this->perAgentNotRunReason();
        $this->runner
            ->noteNotRun(CheckSlot::AgentClassifier, $notRun)
            ->noteNotRun(CheckSlot::AgentPolicy, $notRun)
            ->noteNotRun(CheckSlot::AgentConfig, $notRun);
    }

    private function checkAgent(AgentConfig $cfg): void
    {
        $githubScopes = self::githubScopesAsWritten($cfg);

        // Every other check of an agent needs its classifier, so the agent ends here without one. Its
        // config did parse, so the scopes it leaves uncovered are known.
        if (! $this->emit(CheckSlot::AgentClassifier, $cfg)) {
            $this->ctx->agentScopeCoverage->recordUnread($cfg->agentName, $githubScopes);

            return;
        }

        $this->recordWhatTheAgentDrives($cfg, $githubScopes);
        [$consumed, $declared] = self::declaredEvents($cfg);

        $this->emit(CheckSlot::AgentPolicy, $cfg);

        foreach ($githubScopes as $scope) {
            $this->ctx->githubScopeConsumers[$scope][] = [
                'agent' => $cfg->agentName,
                'class' => $cfg->classifierClass,
                'consumed' => $consumed,
                'declared' => $declared,
            ];
        }

        $this->emit(CheckSlot::AgentConfig, $cfg);
    }

    /**
     * The agent's github scopes in the spelling of its YAML, where {@see CheckContext::githubScopes()}
     * gives the canonical one. The dispatcher matches the exact spelling, so a check of it needs these.
     *
     * @return list<string>
     */
    private static function githubScopesAsWritten(AgentConfig $cfg): array
    {
        $scopes = [];
        foreach ($cfg->subscriptions as $sub) {
            if ($sub->provider === 'github') {
                $scopes[] = $sub->scopeId;
            }
        }

        return $scopes;
    }

    /** @param  list<string>  $githubScopes  as the agent's YAML spells them */
    private function recordWhatTheAgentDrives(AgentConfig $cfg, array $githubScopes): void
    {
        // For every classifier, unlike the maps below: the dispatcher's match does not depend on one.
        foreach ($githubScopes as $scope) {
            $this->ctx->githubScopeSpellings[CheckContext::canonicalScope($scope)][] = $scope;
        }

        // Out of process, because loading an operator's class can end this one.
        if (ClassifierResolver::probeImplements($cfg->classifierClass, EmitsWritebackReactions::class)) {
            foreach (CheckContext::githubScopes($cfg) as $scope) {
                $this->ctx->writebackEmittingScopes[$scope] = true;
            }
            $this->ctx->recordWritebackLegs($cfg, WritebackLeg::drivenBy($cfg->classifierClass));
        }

        $this->ctx->recordCoordCardFamilies($cfg);
    }

    /**
     * The github event types the agent's classifier says it consumes, and whether it says so at all:
     * false when it does not declare them, null when it does and could not be asked.
     *
     * @return array{0: list<string>, 1: ?bool}
     */
    private static function declaredEvents(AgentConfig $cfg): array
    {
        if (! ClassifierResolver::probeImplements($cfg->classifierClass, DeclaresConsumedEvents::class)) {
            return [[], false];
        }

        try {
            // The classifier check has resolved this instance already, so nothing is loaded here.
            $instance = ClassifierResolver::for($cfg);

            return $instance instanceof DeclaresConsumedEvents
                ? [$instance->consumedEventTypes($cfg->classifierConfig), true]
                : [[], false];
        } catch (Throwable) {
            return [[], null];
        }
    }

    private function perAgentNotRunReason(): string
    {
        return match (true) {
            $this->ctx->configDir === null || ! is_dir($this->ctx->configDir) => 'the config dir is unset or is not a directory, so no agent config was loaded',
            // Before the "no agent config files" arm, which would be false here. "Listed", not "read":
            // a directory that lacks only the execute bit can be read.
            $this->ctx->configDirScanned !== true => 'the config dir could not be listed (it needs read + execute for this account), so no agent config was loaded',
            $this->ctx->agentNames === [] => 'this install has no agent config files (no *.yml in the config dir)',
            $this->ctx->configs === [] => 'no agent config parsed (see the errors above)',
            default => 'every parsed agent aborted before this leg (see the errors above)',
        };
    }

    /** The checks that need every agent at once. */
    private function checkRoster(): void
    {
        // Built here, once, and not by the checks that read them: reading the shared identities logs
        // each bad entry, and building the registry logs each collision.
        if ($this->ctx->configDir !== null) {
            $shared = AgentRegistry::readSharedIdentities($this->ctx->configDir);
            $this->ctx->sharedIdentities = $shared;
            if ($this->ctx->configs !== []) {
                // An unreadable roster has its own finding, so the registry is built without one
                // instead of throwing on it.
                $kanban = AgentKanbanUsers::of($this->ctx->configs);
                $this->ctx->registry = AgentRegistry::fromAgentConfigs($this->ctx->configs, $shared->identities, $kanban->readable() ? $kanban->ids() : []);
            }
        }

        $this->emit(CheckSlot::AgentRoster);
    }

    private function checkWriteback(): void
    {
        $configDir = $this->ctx->configDir;
        if ($configDir === null || ! is_file(rtrim($configDir, '/').'/writeback.json')) {
            $noWriteback = 'this install has no readable writeback.json, so the PR-to-card writeback is off';
            $this->runner
                ->noteNotRun(CheckSlot::Writeback, $noWriteback)
                ->noteNotRun(CheckSlot::WritebackProbe, $noWriteback);

            return;
        }

        // The runner does not catch, so without this a check that throws would end bridge:check. The
        // `try` holds more than the load, so the reason must not name the load as the cause.
        try {
            $this->ctx->writeback = WritebackConfig::load($configDir);
            $this->emit(CheckSlot::Writeback);
            $this->probeWritebackBoards($this->ctx->writeback);
        } catch (Throwable $e) {
            $aborted = 'the writeback checks could not be completed (see the error above)';
            $this->ctx->writebackUnread = $this->ctx->writeback === null;
            $this->runner
                ->noteNotRun(CheckSlot::Writeback, $aborted)
                ->noteNotRun(CheckSlot::WritebackProbe, $aborted);
            $this->emitUnattributed(Finding::fail('writeback.json: '.RedactedErrorText::of($e))
                ->withRemedy('correct what this error names, then re-run bridge:check; docs/writeback.md describes writeback.json'));
        }
    }

    /**
     * Ask kanban whether the writeback token sees each mapped board. Without this a token that lost a
     * board looks healthy: kanban answers 200 with no cards, and every card move does nothing.
     */
    private function probeWritebackBoards(?WritebackConfig $writeback): void
    {
        if ($writeback === null || $writeback->mappings === []) {
            $this->runner->noteNotRun(CheckSlot::WritebackProbe, 'writeback.json declares no repo mappings, so there is no board to probe');

            return;
        }

        // A check that throws after the client was built lands here too. So neither text names a cause,
        // the finding is `unvalidated`, and the error is escaped: it can carry a kanban response body.
        try {
            $this->ctx->client = WritebackClientFactory::make();
            $this->emit(CheckSlot::WritebackProbe);
        } catch (Throwable $e) {
            $this->runner->noteNotRun(CheckSlot::WritebackProbe, 'the writeback board-visibility probe could not be set up (see the warning above)');
            $this->emitUnattributed(Finding::unvalidated('writeback: skipped board-visibility probe, so whether the writeback token sees the mapped boards is NOT known')
                ->withRemedy('correct what the detail names (a person, never an agent, places a token); after a change to .env, '.EnvRemedy::RELOAD.' as '.EnvRemedy::RECEIVER_USER)
                ->withDetail(UntrustedText::forOperator(RedactedErrorText::of($e))));
        }
    }

    private function checkEventConsumers(): EventConsumerReconciliation
    {
        // An agent with board tools can call `ci_await`, which consumes its events for the whole
        // install, so the reconciliation needs these agents and not only the board-tools phase.
        $this->ctx->boardToolsEnabled = array_values(array_filter(
            $this->ctx->configs,
            static fn (AgentConfig $c): bool => $c->boardTools !== null && $c->boardTools->enabled,
        ));
        // Not built by the check: the JSON document prints it too, and a second one could disagree.
        $reconciliation = (new EventConsumerReconciler)->reconcile(
            $this->ctx->githubScopeConsumers,
            EventConsumerReconciler::installWideConsumed($this->ctx->boardToolsEnabled),
        );
        $this->ctx->eventConsumers = $reconciliation;
        $this->emit(CheckSlot::EventConsumer);

        return $reconciliation;
    }

    private function checkBoardTools(): void
    {
        // A write, on purpose: once a block is gone, only this record says that the agent had one. It
        // comes before the check that reads it, and the ledger logs its own failures.
        ConfigSeenLedger::recordSightings($this->ctx->configs);

        // For every agent: a suppressed block does not count as enabled, and a lost one is not there.
        $this->emit(CheckSlot::BoardToolsSuppression);
        $this->emit(CheckSlot::BoardToolsLost);

        if ($this->ctx->boardToolsEnabled === []) {
            $noBoardTools = 'no agent has an enabled board_tools block';
            $this->runner
                ->noteNotRun(CheckSlot::BoardToolsBearer, $noBoardTools)
                ->noteNotRun(CheckSlot::BoardToolsState, $noBoardTools)
                ->noteNotRun(CheckSlot::BoardToolsClientHalf, $noBoardTools)
                ->noteNotRun(CheckSlot::BoardToolsSsh, $noBoardTools)
                ->noteNotRun(CheckSlot::BoardToolsSshAdvisory, $noBoardTools)
                ->noteNotRun(CheckSlot::ClientFleet, $noBoardTools);

            return;
        }

        // Built here, once: it reads each agent's token file and logs each collision when it is built.
        $this->ctx->boardToolsResolver = new BoardToolAgentResolver($this->ctx->configs);
        $this->emit(CheckSlot::BoardToolsBearer);

        // Only the board state needs the kanban client. The checks after it run without one, so a
        // missing writeback token cannot hide a bad ssh key line.
        $this->checkBoardToolsBoards();
        foreach ($this->ctx->boardToolsEnabled as $cfg) {
            $this->emit(CheckSlot::BoardToolsClientHalf, $cfg);
        }
        $this->checkBoardToolsSsh();
        $this->emit(CheckSlot::ClientFleet);
    }

    private function checkBoardToolsBoards(): void
    {
        // An agent without a board scope gets the CI tools only, and those never use this client.
        $scopedAgents = array_filter($this->ctx->boardToolsEnabled, static fn (AgentConfig $c): bool => $c->boardTools?->isScopeless() === false);
        if ($scopedAgents === []) {
            $this->runner->noteNotRun(CheckSlot::BoardToolsState, 'every enabled board_tools agent is scope-less (CI tools only), so there is no board to read');

            return;
        }

        // Only the factory is in the `try`: the finding below is true for no other error.
        try {
            $this->ctx->boardToolsClient = WritebackClientFactory::make();
        } catch (Throwable $e) {
            $this->runner->noteNotRun(CheckSlot::BoardToolsState, 'the board-tools kanban client is unavailable (see the warning above)');
            $this->emitUnattributed(Finding::warn('board_tools: enabled for '.count($scopedAgents).' agent(s) with a board scope but the kanban writeback client is unavailable, so every board tool will fail at call time')
                ->withRemedy('correct what the detail names: BRIDGE_KANBAN_API_BASE_URL in .env, or the token file, which a person, never an agent, places with mode 600, owned by '.EnvRemedy::RECEIVER_USER.'; after a change to .env, '.EnvRemedy::RELOAD)
                ->withDetail(RedactedErrorText::of($e).'. The board tools read and write with the least-privilege writeback token'));

            return;
        }

        foreach ($this->ctx->boardToolsEnabled as $cfg) {
            $this->emit(CheckSlot::BoardToolsState, $cfg);
        }
    }

    private function checkBoardToolsSsh(): void
    {
        $sshAgents = array_filter($this->ctx->boardToolsEnabled, static fn (AgentConfig $c): bool => $c->boardTools?->transport === 'ssh');
        if ($sshAgents === []) {
            $noSsh = 'no enabled board_tools agent uses the ssh transport';
            $this->runner
                ->noteNotRun(CheckSlot::BoardToolsSsh, $noSsh)
                ->noteNotRun(CheckSlot::BoardToolsSshAdvisory, $noSsh);
        }

        // Two passes: the advice follows the key lines of all agents.
        foreach ($sshAgents as $cfg) {
            $this->emit(CheckSlot::BoardToolsSsh, $cfg);
        }
        foreach ($sshAgents as $cfg) {
            $this->emit(CheckSlot::BoardToolsSshAdvisory, $cfg);
        }
    }

    /** Print what follows the findings: the JSON document, or the closing lines of the report. */
    private function close(bool $json, EventConsumerReconciliation $eventConsumers): void
    {
        $nextSteps = NextSteps::derive($this->ctx, $this->runner->results());

        if (! $json) {
            $this->text->emitClosing($this->runner->inventory(), $nextSteps);

            return;
        }

        $this->line((new CheckJsonRenderer)->encode(
            $this->ok,
            $this->runner->results(),
            $this->runner->inventory(),
            $this->unattributed,
            $eventConsumers,
            $this->ctx->agentScopeCoverage,
            $nextSteps,
        ));
    }

    /**
     * The complete list of what `bridge:check` inspects; `CheckCommandRegistrationTest` pins it.
     *
     * Every check is registered on every run. An opt-in probe gets its flag as a constructor argument,
     * never through an `if` around register(), so that the run can say it was not requested. Both
     * flags are parameters, so the list can be built without a console input.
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
}
