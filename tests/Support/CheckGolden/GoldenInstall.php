<?php

namespace Tests\Support\CheckGolden;

use App\Bridge\Support\ProcessIdentity;
use Illuminate\Support\Facades\File;

/**
 * A throwaway `bridge:check` install: a temp config+secret dir, plus the full set of
 * `bridge.*` config keys the command reads, all set EXPLICITLY (DL-242 stage 0).
 *
 * The explicit config is not ceremony. `config/bridge.php` resolves those keys through
 * `env()`, and this repo's checkout carries a real deployed `.env` — so on an operator
 * box `config('bridge.default_agent')` and `config('bridge.receiver_base_url')` are that
 * install's values, and both reach `bridge:check`'s output (the `BRIDGE_DEFAULT_AGENT`
 * leg warns about a default agent with no matching config; the per-install endpoint-URL
 * loop validates the receiver URL through `UrlValidator`). CI, with no `.env`, reads
 * null for both. That is a third class of host input beyond the falsifier's env-var
 * enumeration and the one most likely to be mistaken for a fixture property: it is
 * config, so it looks declared, but its value came from the host.
 *
 * A fixture therefore DECLARES its install rather than inheriting one.
 */
final class GoldenInstall
{
    public const KANBAN_AGENT_YAML = "subscriptions:\n  - provider: kanban\n    scopes: [5]\n";

    public const GITHUB_AGENT_YAML = "identity:\n  github_user_id: 555\n"
        ."subscriptions:\n  - provider: github\n    scopes: [\"owner/repo\"]\n";

    public const CARD_MOVE_AGENT_YAML = self::GITHUB_AGENT_YAML
        ."classifier:\n  class: App\\Bridge\\Classifiers\\GitHubPrCardMoveClassifier\n";

    /** config_dir and secret_dir are the same path, the single-dir layout most installs use. */
    public readonly string $root;

    public function __construct(string $name)
    {
        $this->root = sys_get_temp_dir().'/check-golden-'.$name.'-'.getmypid();
        File::deleteDirectory($this->root);
        File::ensureDirectoryExists($this->root);
    }

    /**
     * Every `bridge.*` key `bridge:check` reads, pinned to a clean baseline. Fixtures
     * override individual keys after calling this.
     */
    public function boot(): self
    {
        config([
            'bridge.config_dir' => $this->root,
            'bridge.secret_dir' => $this->root,
            'bridge.install_suffix' => '',
            // ⛔ THE `/webhooks` SEGMENT IS PART OF THE VALUE, not part of the route: this key
            // is the receiver's PUBLIC BASE and `ReceiverUrl::for()` appends `/<provider>` to
            // it. Declared as the bare host (as it was until card#9150 r6) this pinned install
            // composes a receiver URL that reaches NO route in the app under test, so the
            // github-webhook leg reports *could not look* instead of the arm a fixture is
            // capturing — a baseline that is not a WORKING install cannot pin one.
            'bridge.receiver_base_url' => 'https://bridge.example.com/webhooks',
            'bridge.providers' => [
                'kanban' => ['api_base_url' => 'https://kanban.example.com/api/v3'],
                'github' => [
                    'token_path' => null,
                ],
            ],
            // A store that cannot exist: the real one IS on an operator box, and the GitHub
            // token legs would resolve a live store credential mid-capture (DL-456).
            'bridge.coord_credentials_path' => $this->root.'/no-credentials.ini',
            'bridge.default_agent' => null,
            'bridge.writeback.correlation' => 'ref',
            'bridge.coord_config_path' => null,
            'bridge.retention.enabled' => true,
            'bridge.retention.interval' => 86400,
            'bridge.retention.older_than' => '30d',
            'bridge.retention.null_payloads_older_than' => '7d',
            'bridge.retention.batch' => 500,
            'bridge.inbox_layout' => 'shared',
            // Taken from the HOST's env at config load (`BRIDGE_PROTOCOL_INVALID_LABEL_REPOS`):
            // a box that lists a repo would switch on a GitHub token-file consumer and add a
            // `github.token_file` line to every capture (card#11201).
            'bridge.protocol_invalid_label.repos' => [],
            'bridge.state_dir' => null,
            // Taken from the HOST's env at config load: a box exporting an unreadable
            // `BRIDGE_SPAWN_ENABLED` would otherwise add a FAIL line to every capture.
            'bridge.unreadable_flags' => [],
        ]);

        // The run's OS identity is a host input too: pinned non-root, owning every fixture file.
        app()->instance(ProcessIdentity::class, new GoldenProcessIdentity);

        // A CONFIGURED install: the coord roster every kanban user id is read from (DL-450),
        // giving the fixtures' one agent, `prod-agent`, a kanban user on the pinned host. A
        // fixture about an unset or unreadable roster overrides `bridge.coord_config_path`.
        return $this->roster(['prod-agent' => 137]);
    }

    /** The smallest install that exits 0: the baseline and one agent that reads one kanban board. */
    public function bootWithKanbanAgent(): self
    {
        return $this->boot()->agent('prod-agent', self::KANBAN_AGENT_YAML);
    }

    /**
     * Replace the coord roster with these seats, each given its id on the pinned kanban host,
     * and point the bridge at it.
     *
     * @param  array<string, int>  $seats
     */
    public function roster(array $seats): self
    {
        $entries = [];
        foreach ($seats as $seat => $id) {
            $entries[] = ['name' => $seat, 'kanban_user_id' => ['kanban.example.com' => $id]];
        }
        $this->json('coordination.config.json', ['roster' => $entries]);
        config(['bridge.coord_config_path' => $this->path('coordination.config.json')]);

        return $this;
    }

    /** Write `<name>.yml`. The filename IS the agent name (there is no `identity.self`). */
    public function agent(string $name, string $yaml): self
    {
        File::put($this->root."/{$name}.yml", $yaml);

        return $this;
    }

    /** @param array<string, mixed> $data */
    public function json(string $relativePath, array $data): self
    {
        $path = $this->root.'/'.ltrim($relativePath, '/');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, (string) json_encode($data, JSON_PRETTY_PRINT));

        return $this;
    }

    /** A secret file with the 0600 perms the command's permission checks demand. */
    public function secret(string $relativePath, string $contents): self
    {
        $path = $this->root.'/'.ltrim($relativePath, '/');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, $contents);
        chmod($path, 0o600);

        return $this;
    }

    public function path(string $relativePath = ''): string
    {
        return $relativePath === '' ? $this->root : $this->root.'/'.ltrim($relativePath, '/');
    }

    public function destroy(): void
    {
        File::deleteDirectory($this->root);
    }
}
