<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\Check;
use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Silence;
use App\Bridge\Support\Finding;
use App\Bridge\Support\SecretScrubber;
use App\Bridge\Support\SignalAllowlist;

/**
 * Validate every agent's `echo_suppression.treat_as_signal` against the agent roster,
 * migrated out of `CheckCommand::handle()` (DL-242 stage 5c).
 *
 * A name with no matching agent config is fail-closed at dispatch — the classify path
 * throws and the receiver 5xxs — so an operator who fixes it at runtime discovers it as
 * an outage. Preflight is where it can still be a typo. The names reported are
 * {@see SignalAllowlist::unknownNames()}'s, the same ones the dispatch path refuses.
 *
 * A NAME WHOSE CONFIG FILE EXISTS BUT DID NOT LOAD is left out of that call. The config
 * scan has already failed the run for that file, and "add the <name>.yml" is the wrong fix
 * for it. {@see CheckContext::$agentNames} against the roster is what tells the two apart.
 *
 * A GLOBAL CHECK THAT ITERATES AGENTS, NOT A `PerAgentCheck`. The inline code ran this
 * AFTER the per-agent loop finished, in one post-loop block, because the roster it
 * validates against does not exist until every YAML has been read. Registering it
 * per-agent would move its lines up into the loop and break the byte-identical output
 * contract (plan constraint (b)).
 *
 * IT IS SEPARATE FROM {@see AgentIdentityCollisionsCheck} even though the two share a
 * registry and a guard: a collision is a warn the operator may knowingly accept, an
 * unresolvable signal name is a `fail` that flips the exit code, and the fixes differ
 * (rename an identity vs correct a name here). One check would hand stage 8's inventory
 * a row that means two things.
 *
 * NO GOLDEN FIXTURE REACHES THE FAIL — every fixture's `treat_as_signal` resolves, so
 * the golden harness cannot tell this walk's two branches apart and a green run is not
 * evidence for it. THE SUITE AT LARGE IS NOT SILENT ON IT: dropping the fail also reds
 * `BridgeCommandsTest::test_check_fails_on_unknown_treat_as_signal_name`, which drives an
 * unresolvable name through the command and asserts the substring plus the exit flip. What
 * `AgentTreatAsSignalCheckTest` adds is the severity and the composed message. (Named,
 * never `{@see}`-linked: pint would turn the FQCN into a real `use`.)
 */
final class AgentTreatAsSignalCheck implements Check
{
    public function id(): string
    {
        return 'agent.treat_as_signal';
    }

    /**
     * @return iterable<Finding|Silence>
     */
    public function run(CheckContext $ctx): iterable
    {
        if ($ctx->registry === null) {
            yield Silence::because('no agent registry was built, so there is no roster to resolve treat_as_signal names against — the build failure is reported where it happens');

            return;
        }

        $presentButNotLoaded = array_diff($ctx->agentNames, $ctx->registry->names());

        foreach ($ctx->configs as $config) {
            $unknown = SignalAllowlist::unknownNames(
                array_diff($config->echoSuppression->treatAsSignal, $presentButNotLoaded),
                $ctx->registry,
            );
            if ($unknown !== []) {
                $names = SecretScrubber::text(implode(', ', $unknown));

                yield Finding::fail("agent {$config->agentName}: treat_as_signal references name(s) with no matching agent config: {$names}, so a delivery for this agent ends in a 5xx answer")
                    ->withRemedy("correct the name in echo_suppression.treat_as_signal of {$config->agentName}.yml, or add the <name>.yml it means: for an agent of another install an author-only one, with no subscriptions (docs/multi-agent.md)")
                    ->withDetail('do not empty the list to clear this: an empty treat_as_signal lets the events of every other actor through');
            }
        }

        yield Silence::because('every agent\'s treat_as_signal entries resolve against the roster, or name a config file that did not load and is reported where it was read — including the common case of no agent declaring any');
    }
}
