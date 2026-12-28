<?php

namespace App\Bridge\Provision;

use App\Bridge\Support\AgentConfig;
use App\Bridge\Support\BridgePaths;
use App\Bridge\Support\SecretFile;
use App\Bridge\Support\SecretFileState;
use App\Bridge\Support\SecretPath;
use Closure;

/**
 * The directories and files one agent needs on this box: which are there, and creating the rest.
 *
 * Nothing that exists is ever changed or removed, a file this class just created included: the
 * receiver finds a secret by provider and scope alone, so another agent may already rely on it.
 */
final class AgentFiles
{
    public const CREATE = 'create';

    public const CREATED = 'created';

    public const EXISTS = 'exists — left alone';

    public const BLANK = 'FAULT: blank';

    /** @var array<string, string> path => one of the constants above, in the order they are created */
    private array $rows = [];

    /** @var array<string, Closure(): string> path => what a missing file is created with; a directory has none */
    private array $contents = [];

    /** @var array<string, string> github scope => the path of its webhook secret */
    private array $githubSecrets = [];

    /** @param  ?string  $newYaml  the agent YAML to create, or null when the agent already has one */
    public function __construct(string $configDir, string $secretDir, AgentConfig $agent, ?string $newYaml)
    {
        $this->plan($configDir);
        $this->plan($secretDir);
        foreach ($agent->subscriptions as $subscription) {
            $this->plan("{$secretDir}/{$subscription->provider}");
            if ($subscription->provider === 'github') {
                $this->githubSecrets[$subscription->scopeId] = SecretPath::for($secretDir, 'github', $subscription->scopeId);
            }
        }
        foreach ($this->githubSecrets as $path) {
            $this->plan($path, static fn (): string => bin2hex(random_bytes(32)));
            if ($this->rows[$path] === self::EXISTS && self::isBlank($path)) {
                $this->rows[$path] = self::BLANK;
            }
        }
        // Last: the receiver acts on an agent YAML as soon as it can read one.
        $yaml = "{$configDir}/{$agent->agentName}.yml";
        if ($newYaml === null) {
            $this->rows[$yaml] = self::EXISTS;
        } else {
            $this->plan($yaml, static fn (): string => $newYaml);
        }
    }

    /** @return array<string, string> */
    public function rows(): array
    {
        return $this->rows;
    }

    /** @return array<string, string> github scope => secret path */
    public function githubSecrets(): array
    {
        return $this->githubSecrets;
    }

    /** @return array<string, string> github scope => the path of a secret that exists and is blank */
    public function blankSecrets(): array
    {
        return array_filter($this->githubSecrets, fn (string $path): bool => $this->rows[$path] === self::BLANK);
    }

    /** @return list<string> */
    public function created(): array
    {
        return array_keys($this->rows, self::CREATED, true);
    }

    /** Throws at the first failure; {@see created()} then names what this run made before it. */
    public function createMissing(): void
    {
        foreach (array_keys($this->rows, self::CREATE, true) as $path) {
            $this->rows[$path] = $this->create($path) ? self::CREATED : self::EXISTS;
        }
    }

    private function create(string $path): bool
    {
        if (isset($this->contents[$path])) {
            return BridgePaths::createFileOwnerOnly($path, $this->contents[$path]);
        }
        BridgePaths::ensureDir($path);

        return true;
    }

    /** @param  (Closure(): string)|null  $contents */
    private function plan(string $path, ?Closure $contents = null): void
    {
        $this->rows[$path] = @lstat($path) === false ? self::CREATE : self::EXISTS;
        if ($contents !== null) {
            $this->contents[$path] = $contents;
        }
    }

    private static function isBlank(string $path): bool
    {
        return SecretFile::state($path) === SecretFileState::Usable && SecretFile::read($path) === null;
    }
}
