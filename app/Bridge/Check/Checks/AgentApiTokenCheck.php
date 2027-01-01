<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\CheckContext;
use App\Bridge\Check\PerAgentCheck;
use App\Bridge\Check\Silence;
use App\Bridge\Provision\WebhookProvisioner;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\Finding;
use App\Bridge\Support\PastedSecretShape;
use App\Bridge\Support\PathVisibility;
use App\Bridge\Support\SecretFile;
use App\Bridge\Support\SecretFileState;

/**
 * Per-provider API-token presence and perms — the token `bridge:provision` authenticates
 * with — migrated out of `CheckCommand::handle()`'s per-agent loop (DL-242 stage 5b).
 *
 * ONE TOKEN PER DISTINCT PROVIDER, not per subscription: the token is the provider's,
 * and an agent subscribing twenty github scopes would otherwise warn twenty times about
 * one file. The path is the `<secret_dir>/<provider>/token` convention unless the agent
 * overrides it (`api.<provider>.token_path`), which is why it resolves through the config
 * rather than being composed here.
 *
 * NEVER FAIL — a provider may legitimately not be provisioned yet, and the consequences
 * are `bridge:provision`'s to hit.
 *
 * SEPARATE FROM THE WEBHOOK-SECRET CHECK — see that check for why the shared secret-dir
 * gate does not merge them.
 */
final class AgentApiTokenCheck implements PerAgentCheck
{
    public function id(): string
    {
        return 'agent.api_tokens';
    }

    /**
     * @return iterable<Finding|Silence>
     */
    public function runFor(AgentConfig $config, CheckContext $ctx): iterable
    {
        $secretDir = $ctx->secretDir;
        if ($secretDir === null) {
            yield Silence::because('no absolute secret dir resolved, so there is no token path to check — the dir itself is reported by the install plane');

            return;
        }

        $name = $config->agentName;
        foreach (array_unique(array_map(fn ($s) => $s->provider, $config->subscriptions)) as $provider) {
            $tokenPath = $config->tokenPath($secretDir, $provider);
            $shown = PastedSecretShape::displayPathSetting($tokenPath);
            $finding = match (SecretFile::state($tokenPath)) {
                SecretFileState::Missing => Finding::warn("agent {$name}: {$provider} API token not readable at {$shown} — bridge:provision will SKIP {$provider} scopes"),
                // `warn`, because bridge:provision runs as the operator, who is normally the user
                // running this check. "that uses it": provisioning reads no token for a
                // provider it cannot provision.
                SecretFileState::Unreadable => self::unreadable("agent {$name}: {$provider} API token at {$shown} exists but the user running bridge:check cannot read it — any bridge:provision run that uses it will FAIL if its user cannot read the file either", $provider),
                SecretFileState::NotVisible => PathVisibility::notVisibleFinding("agent {$name}: {$provider} API token at {$shown}"),
                SecretFileState::Insecure => Finding::warn("agent {$name}: ".SecretFile::permsFault($tokenPath).' — bridge:provision will FAIL until fixed')
                    ->withRemedy(SecretFile::permsRemedy($tokenPath)),
                SecretFileState::Usable => null,
            };
            if ($finding !== null) {
                yield $finding;
            }
        }

        yield Silence::because('every provider this agent subscribes to has a readable, securely-permissioned API token — and an agent with no subscriptions has no provider to check');
    }

    /**
     * The receiver reads a github token file at the same conventional path, so only a token
     * `bridge:provision` presents may be handed to the user who runs that command.
     */
    private static function unreadable(string $summary, string $provider): Finding
    {
        return WebhookProvisioner::provisions($provider)
            ? Finding::warn($summary)->withRemedy(SecretFile::unreadableRemedy('the user who runs bridge:provision'))
            : Finding::warn($summary)
                ->withRemedy('re-run bridge:check as the user the receiver runs as')
                ->withDetail("bridge:provision skips {$provider} scopes and never reads this token");
    }
}
