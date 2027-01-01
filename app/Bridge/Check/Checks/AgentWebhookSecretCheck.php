<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\PerAgentCheck;
use App\Bridge\Check\Silence;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\Finding;
use App\Bridge\Support\PathVisibility;
use App\Bridge\Support\SecretFile;
use App\Bridge\Support\SecretFileState;
use App\Bridge\Support\SecretPath;
use App\Bridge\Support\SubscriptionConfig;

/**
 * Per-subscription webhook-secret presence and perms, migrated out of
 * `CheckCommand::handle()`'s per-agent loop (DL-242 stage 5b).
 *
 * Silent-until-wrong on purpose: a provisioned install prints nothing here, and the
 * failures are the ones that go unnoticed live. A MISSING or UNREADABLE secret makes the
 * receiver 401 the delivery (`unknown_scope`) — invisible until an operator notices
 * activity went missing — and INSECURE perms make it 500 (`secret_perms_insecure`) at the
 * first delivery, so all are reported at preflight where they are cheap.
 *
 * UNREADABLE is `unvalidated`, not `warn`: it is measured as the user running the check,
 * who may not be the receiver's user, so whether the receiver can read the file is not
 * answered. Its message says which user has to be able to.
 *
 * SEPARATE FROM THE API-TOKEN CHECK despite sharing the secret-dir gate. They iterate
 * different things (every subscription vs each distinct provider) and fail with
 * different consequences, so folding them into one check would give the run inventory a
 * single row that means two things (it keys on the check id).
 *
 * NO GOLDEN FIXTURE WRITES A GROUP/WORLD-READABLE SECRET, so the harness cannot tell the
 * insecure arm's two branches apart. Mutating that arm reds `AgentWebhookSecretCheckTest`
 * and nothing else in the suite — measured by mutation, which is the only instrument that
 * answers a whole-suite question (see CLAUDE_TESTING.md's golden-harness rules). (Named,
 * never `{@see}`-linked: pint would turn the FQCN into a real `use`.)
 */
final class AgentWebhookSecretCheck implements PerAgentCheck
{
    public function id(): string
    {
        return 'agent.webhook_secrets';
    }

    /**
     * @return iterable<Finding|Silence>
     */
    public function runFor(AgentConfig $config, CheckContext $ctx): iterable
    {
        $secretDir = $ctx->secretDir;
        if ($secretDir === null) {
            yield Silence::because('no absolute secret dir resolved, so there is no secret path to check — the dir itself is reported by the install plane');

            return;
        }

        $name = $config->agentName;
        foreach ($config->subscriptions as $sub) {
            $secretPath = SecretPath::for($secretDir, $sub->provider, $sub->scopeId);
            $finding = match (SecretFile::state($secretPath)) {
                SecretFileState::Missing => self::missing($name, $sub, $secretPath),
                SecretFileState::NotVisible => PathVisibility::notVisibleFinding("agent {$name}: {$sub->provider}:{$sub->scopeId} secret at {$secretPath}"),
                SecretFileState::Insecure => Finding::warn("agent {$name}: ".SecretFile::permsFault($secretPath).' — the receiver will 500 (secret_perms_insecure) until fixed')
                    ->withRemedy(SecretFile::permsRemedy($secretPath)),
                SecretFileState::Unreadable => Finding::unvalidated("agent {$name}: ".SecretFile::unreadableFault($secretPath)." — a receiver that cannot read it answers every {$sub->provider}:{$sub->scopeId} delivery 401 (unknown_scope)")
                    ->withRemedy(SecretFile::unreadableRemedy('the user the receiver runs as')),
                SecretFileState::Usable => null,
            };
            if ($finding !== null) {
                yield $finding;
            }
        }

        yield Silence::because('every subscription this agent declares has a present, readable, securely-permissioned webhook secret — and an agent with no subscriptions has no secret to check');
    }

    private static function missing(string $agent, SubscriptionConfig $sub, string $secretPath): Finding
    {
        $fault = "agent {$agent}: {$sub->provider}:{$sub->scopeId} has no secret at {$secretPath}";
        if ($sub->provider !== 'github') {
            return Finding::warn("{$fault} — run bridge:provision");
        }

        // A new secret file alone leaves the repo's webhook signing with another value.
        return Finding::warn($fault)
            ->withRemedy("run `php artisan bridge:init --agent={$agent}` to create it, then have a person enter its content as the secret of the repo's webhook that delivers to this install; or, if that webhook's present secret is known, put that in the file (mode 600). See docs/writeback.md § 4. The repo webhook");
    }
}
