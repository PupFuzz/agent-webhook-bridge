<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\CheckSlot;
use App\Bridge\Check\NextSteps;
use App\Bridge\Check\PerAgentCheck;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\Finding;
use App\Bridge\Support\Severity;
use App\Bridge\Tools\SshProbeEnvironment;
use App\Bridge\Tools\SshTransportProbe;

/**
 * The offline SSH-transport pinned-line probe (card 4952), migrated out of
 * `CheckCommand::checkSshTransport()` (DL-242 stage 1).
 *
 * Per ssh agent, verify the pinned `authorized_keys` line forces
 * `bridge:tools-call --agent=X` and denies pty+forwarding (OUTCOME-based, never a
 * `restrict` keyword match) plus a FIPS key algo on a FIPS seat. Only a `fail` finding
 * flips the exit.
 *
 * IT IS PER-AGENT BECAUSE THE FORCED-COMMAND ACCOUNT IS (`board_tools.ssh_account`,
 * default the invoking run-user), so the keys resolution is per-agent — and because its
 * caller's iteration is a SECOND per-agent loop, distinct from the main config loop.
 * That is the pair of iterations that made {@see CheckSlot} necessary.
 *
 * It also publishes, in {@see CheckContext::$sshSetupIncomplete}, whether it could certify the
 * agent's ssh setup. {@see BoardToolsSshDefaultAdvisoryCheck} reads that. The advice has a slot of
 * its own because it prints after the key lines of ALL agents.
 */
final class SshPinnedLineCheck implements PerAgentCheck
{
    /** Public because {@see NextSteps} selects this check's findings by it. */
    public const ID = 'board_tools.ssh_pinned_line';

    public function __construct(private readonly SshProbeEnvironment $env) {}

    public function id(): string
    {
        return self::ID;
    }

    /**
     * @return iterable<Finding>
     */
    public function runFor(AgentConfig $config, CheckContext $ctx): iterable
    {
        // Constructed per agent: the probe binds the agent's forced-command account.
        $probe = new SshTransportProbe($this->env, $config->boardTools?->sshAccount);

        foreach ($probe->probePinnedLine($config->agentName) as $finding) {
            // Complete means certified in full. A key line found while another file could not be read
            // is not: that file can hold a second line for this agent.
            if ($finding->severity !== Severity::Ok) {
                $ctx->sshSetupIncomplete[$config->agentName] = true;
            }
            yield $finding->scoped('board_tools ssh');
        }
    }
}
