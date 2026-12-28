<?php

namespace App\Console\Commands\Bridge;

use App\Bridge\Exceptions\ConfigException;
use App\Bridge\Provision\AgentFiles;
use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\PastedSecretShape;
use App\Bridge\Support\ProcessIdentity;
use App\Bridge\Support\RedactedErrorText;
use App\Bridge\Support\StateWriterRefusal;
use App\Bridge\Tools\AgentNameShape;
use App\Bridge\Validation\ScopeId;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Create the files one agent needs on this box, then run `bridge:check`.
 *
 * It takes no secret value, prints none and asks for none. What exists is left alone, so the same
 * command line can be run again.
 */
class InitCommand extends BridgeCommand
{
    /** The headings of `docs/install.md` after this command's own, in order. */
    public const REMAINING_STEPS = [
        '5. Tokens',
        '6. Migrate and cache the config',
        '7. Kanban subscriptions: bridge:provision',
        '8. Board tools: bridge:provision-tools',
        '9. Client pack: bridge:client-pack:install',
        '10. GitHub repo webhooks',
        '11. Check before the reload',
        '12. Web server',
        '13. Check again',
        '14. Agent hooks, and see a wake',
    ];

    private const POSITIVE_INTEGER = '/\A[1-9][0-9]*\z/';

    protected $signature = 'bridge:init
        {--agent= : the agent name; its YAML is <config_dir>/<agent>.yml}
        {--kanban-board=* : a kanban board id the agent subscribes to (repeatable)}
        {--github-repo=* : an owner/name repo the agent subscribes to (repeatable)}
        {--github-user-id= : the agent\'s own numeric GitHub user id}
        {--dry-run : print the plan, write nothing}';

    protected $description = 'Create an agent\'s YAML, directories and GitHub webhook secrets, owner-only and never over an existing file, then run bridge:check';

    public function handle(ProcessIdentity $identity): int
    {
        $agent = (string) $this->option('agent');
        try {
            [$configDir, $secretDir] = $this->directories();
            $this->requireMayWrite($agent, $configDir, $secretDir);
            $files = $this->plannedFiles($agent, $configDir, $secretDir);
        } catch (ConfigException $e) {
            $this->error('bridge:init: '.RedactedErrorText::of($e));

            return self::FAILURE;
        }

        $this->reportInstall($identity, $configDir, $secretDir);
        if ($this->option('dry-run')) {
            $this->reportFiles($files);
            $this->reportBlankSecrets($agent, $files);

            return $files->blankSecrets() === [] ? self::SUCCESS : self::FAILURE;
        }

        try {
            $files->createMissing();
        } catch (Throwable $e) {
            return $this->reportFailedCreation($files, $e);
        }
        $this->reportFiles($files);

        clearstatcache(true);
        $checked = $this->call('bridge:check');
        $this->reportBlankSecrets($agent, $files);
        $this->reportRemainingSteps($agent, $checked);

        return $checked === self::SUCCESS && $files->blankSecrets() !== [] ? self::FAILURE : $checked;
    }

    /** @return array{string, string} the config directory and the secret directory */
    private function directories(): array
    {
        $configDir = config('bridge.config_dir');
        if (! is_string($configDir) || $configDir === '') {
            throw new ConfigException('bridge.config_dir must be configured (set BRIDGE_DIR)');
        }
        $secretDir = config('bridge.secret_dir');
        if (! is_string($secretDir) || ! str_starts_with($secretDir, '/')) {
            throw new ConfigException('bridge.secret_dir must be an absolute path (set BRIDGE_DIR)');
        }

        return [rtrim($configDir, '/'), rtrim($secretDir, '/')];
    }

    private function requireMayWrite(string $agent, string $configDir, string $secretDir): void
    {
        if (! AgentNameShape::isAgentName($agent)) {
            throw new ConfigException("--agent must be a name of a-z, 0-9, _ and - only; got '{$agent}'");
        }
        $refusal = StateWriterRefusal::check(
            "{$configDir}/{$agent}.yml",
            [
                $configDir,
                $secretDir,
                "{$secretDir}/github",
                ...(glob("{$configDir}/*.yml") ?: []),
                ...(glob("{$secretDir}/*/webhook-secret-scope-*") ?: []),
            ],
            'the receiver cannot open what root creates, so it would refuse every delivery for this agent',
            "`sudo chown -R <receiver user> {$configDir} {$secretDir}`, then run bridge:init as that user",
        );
        if ($refusal !== null) {
            throw new ConfigException($refusal);
        }
    }

    private function plannedFiles(string $agent, string $configDir, string $secretDir): AgentFiles
    {
        $settings = $this->requestedSettings();
        $requested = AgentConfig::fromArray($agent, $settings);
        if (@lstat("{$configDir}/{$agent}.yml") !== false) {
            $existing = AgentConfig::load($agent, $configDir);
            if ($settings !== []) {
                $this->requireSameAgent($existing, $requested);
            }

            return new AgentFiles($configDir, $secretDir, $existing, null);
        }
        if ($requested->subscriptions === []) {
            throw new ConfigException("{$agent}.yml does not exist yet: name what the agent subscribes to with --kanban-board=<id> or --github-repo=<owner/name>");
        }

        return new AgentFiles($configDir, $secretDir, $requested,
            "# Created by bridge:init. Every other key: examples/sample-config/agent.yml.example\n".Yaml::dump($settings, 2, 2));
    }

    /** @return array<string, mixed> the agent YAML the options describe; empty when they describe none */
    private function requestedSettings(): array
    {
        $boards = $this->optionValues('kanban-board', 'a numeric board id', self::isPositiveInteger(...));
        $repos = $this->optionValues('github-repo', 'owner/name',
            static fn (string $repo): bool => ScopeId::matches($repo) && substr_count($repo, '/') === 1);
        $userIds = $this->optionValues('github-user-id', 'a numeric GitHub user id', self::isPositiveInteger(...));

        return array_filter([
            'identity' => $userIds === [] ? [] : ['github_user_id' => (int) $userIds[0]],
            'subscriptions' => [
                ...($boards === [] ? [] : [['provider' => 'kanban', 'scopes' => array_map(intval(...), $boards)]]),
                ...($repos === [] ? [] : [['provider' => 'github', 'scopes' => $repos]]),
            ],
        ]);
    }

    /**
     * @param  callable(string): bool  $accepts
     * @return list<string> the option's values, each once
     */
    private function optionValues(string $option, string $expected, callable $accepts): array
    {
        $values = array_values(array_unique((array) $this->option($option)));
        foreach ($values as $value) {
            if (! $accepts($value)) {
                throw new ConfigException("--{$option} must be {$expected}; got '{$value}'");
            }
        }

        return $values;
    }

    private static function isPositiveInteger(string $value): bool
    {
        return preg_match(self::POSITIVE_INTEGER, $value) === 1;
    }

    private function requireSameAgent(AgentConfig $existing, AgentConfig $requested): void
    {
        $declared = self::subscriptionNames($existing);
        $named = self::subscriptionNames($requested);
        $userId = $requested->identity->githubUserId;
        $sameUser = $userId === null || $userId === $existing->identity->githubUserId;
        if ($sameUser && array_diff($declared, $named) === [] && array_diff($named, $declared) === []) {
            return;
        }
        if (! $sameUser) {
            $declared[] = 'identity.github_user_id '.($existing->identity->githubUserId ?? 'unset');
            $named[] = "identity.github_user_id {$userId}";
        }
        $agent = $existing->agentName;

        throw new ConfigException(sprintf(
            "%s.yml declares %s; the options name %s.\nbridge:init never edits an agent YAML. Edit it by hand, or run: php artisan bridge:init --agent=%s",
            $agent,
            implode(', ', $declared) ?: 'no subscription',
            implode(', ', $named) ?: 'no subscription',
            $agent,
        ));
    }

    /** @return list<string> each subscription as `provider:scope` */
    private static function subscriptionNames(AgentConfig $agent): array
    {
        return array_map(static fn ($subscription): string => "{$subscription->provider}:{$subscription->scopeId}", $agent->subscriptions);
    }

    private function reportInstall(ProcessIdentity $identity, string $configDir, string $secretDir): void
    {
        $euid = $identity->euid();
        $account = $euid === null ? 'the account running this command' : ($identity->accountName($euid) ?? "uid {$euid}");
        $this->line('config_dir: '.PastedSecretShape::displayPathSetting($configDir));
        $this->line('secret_dir: '.PastedSecretShape::displayPathSetting($secretDir));
        $this->line('These come from the cached config when one exists: after editing .env, run php artisan optimize before bridge:init.');
        $this->line("Files are owned by {$account}. The receiver (the PHP-FPM pool that serves this install) must run as {$account}.");
    }

    private function reportFiles(AgentFiles $files): void
    {
        foreach ($files->rows() as $path => $row) {
            $this->line("  {$row}: ".PastedSecretShape::displayPathSetting($path));
        }
        foreach ($files->githubSecrets() as $scope => $path) {
            $this->line("github:{$scope} — Payload URL <BRIDGE_RECEIVER_BASE_URL>/github?b={$scope} · Content type application/json · Secret: the content of ".PastedSecretShape::displayPathSetting($path));
        }
        if ($files->githubSecrets() !== []) {
            $this->line("The repo name must match GitHub's spelling exactly, capitals included.");
            $this->line("The value of BRIDGE_RECEIVER_BASE_URL is in this install's .env and already ends in /webhooks.");
        }
    }

    private function reportFailedCreation(AgentFiles $files, Throwable $e): int
    {
        $this->error('bridge:init: '.RedactedErrorText::of($e));
        $created = $files->created();
        $this->line($created === [] ? 'This run created nothing.' : 'This run created, and leaves in place:');
        foreach ($created as $path) {
            $this->line('  '.PastedSecretShape::displayPathSetting($path));
        }

        return self::FAILURE;
    }

    private function reportBlankSecrets(string $agent, AgentFiles $files): void
    {
        foreach ($files->blankSecrets() as $scope => $path) {
            $this->error('bridge:init: FAULT — '.PastedSecretShape::displayPathSetting($path)." exists and is blank: the receiver answers every github:{$scope} delivery 500 (empty_secret_file). bridge:init never replaces a file. Remove it, run `php artisan bridge:init --agent={$agent}` again, then set the new value in the repo's webhook.");
        }
    }

    private function reportRemainingSteps(string $agent, int $checked): void
    {
        $this->line("bridge:init: the agent files are in place; bridge:check exited {$checked}.");
        $this->line("The install is done when an event has been SEEN arriving in the agent's session, not when this command exits 0.");
        $this->line("To repeat this run: php artisan bridge:init --agent={$agent}");
        $this->line('Still to do (docs/install.md):');
        foreach (self::REMAINING_STEPS as $step) {
            $this->line("  {$step}");
        }
    }
}
