<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\PerAgentCheck;
use App\Bridge\Check\Silence;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\Finding;

/**
 * The v0.68.0 pre-upgrade advisory (DL-225): an agent that landed on the ssh transport via
 * the FLIPPED DEFAULT — no explicit `transport:` key — whose ssh setup is not yet complete
 * will lose its loopback HTTP path on upgrade, because the implicit-http block now reads as
 * ssh, the bearer stops resolving and the call fails closed (401). Migrated out of
 * `CheckCommand::checkSshTransport()` (DL-242 stage 7b).
 *
 * ADVISORY ONLY — it warns and never fails. The runtime break is already loud; this is the
 * pre-deploy heads-up. An EXPLICIT `transport:` choice is intentional and never advised,
 * which is what `transportExplicit` records.
 *
 * Its input is not the install but what {@see SshPinnedLineCheck} published about it in
 * {@see CheckContext::$sshSetupIncomplete}, so it runs after that check has run for every agent. An
 * agent that is absent there is not advised: its setup was certified, or nobody looked.
 */
final class BoardToolsSshDefaultAdvisoryCheck implements PerAgentCheck
{
    public function id(): string
    {
        return 'board_tools.ssh_flipped_default';
    }

    /**
     * @return iterable<Finding|Silence>
     */
    public function runFor(AgentConfig $config, CheckContext $ctx): iterable
    {
        $bt = $config->boardTools;
        if ($bt === null || $bt->transportExplicit) {
            yield Silence::because('this agent has no board_tools block, or it names transport: explicitly — the advisory exists only for a block that got ssh from the v0.68.0 flipped default');

            return;
        }
        if (($ctx->sshSetupIncomplete[$config->agentName] ?? false) !== true) {
            yield Silence::because('this agent is on ssh by the flipped default, and the ssh slot reported its setup complete — the advisory has nothing to warn about');

            return;
        }

        yield Finding::warn("board_tools ssh: agent {$config->agentName} is on ssh by the v0.68.0 default (no explicit transport:); its ssh setup is incomplete or could not be verified from here")
            ->withRemedy("say in {$config->agentName}.yml, under board_tools, which one the seat uses: `transport: http` if it calls the loopback endpoint with a bearer, or `transport: ssh` if it calls over ssh, and then follow the fix of the pinned-line finding");
    }
}
