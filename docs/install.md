# Install the bridge on a new host

This page is the install, in order. Each step says what to run; the linked page holds the detail. For an install that already runs, use [`CLAUDE_DEPLOYMENT.md`](../CLAUDE_DEPLOYMENT.md) § *Update an existing install*.

## 1. Before you start

- Check the host: [`CLAUDE_DEPLOYMENT.md`](../CLAUDE_DEPLOYMENT.md) § *Pre-flight (per host)*.
- Run every command below as the user the receiver runs as (the user of the PHP-FPM pool that will serve this install), never as root. Files that another user creates are files the receiver cannot read. Only the reload in step 12 needs `sudo`.

## 2. Get the code

```bash
git clone <repo> ~/agent-webhook-bridge-<agent>
cd ~/agent-webhook-bridge-<agent> && git checkout main
composer install --no-dev --optimize-autoloader
```

## 3. .env, app key, database and migrations

```bash
cp .env.example .env && chmod 600 .env
php artisan key:generate
$EDITOR .env
```

The next steps use three of its values: `BRIDGE_DIR`, the absolute path that will hold the agent files; `BRIDGE_RECEIVER_BASE_URL`, the public URL of this bridge, which ends in `/webhooks`; and `BRIDGE_COORD_CONFIG_PATH`, the coord roster that gives each agent its kanban user id. Every value to set: [`CLAUDE_DEPLOYMENT.md`](../CLAUDE_DEPLOYMENT.md) § *Required `.env`*. Then create the database that `DB_DATABASE` names, and its tables:

```bash
mysql -u kanban -p -e "CREATE DATABASE agent_webhook_bridge_<agent> CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
php artisan migrate --force
```

## 4. Agent files: bridge:init

```bash
php artisan bridge:init --agent=<name> --kanban-board=<id> --github-repo=<owner/name> --github-user-id=<n>
```

Repeat `--kanban-board` and `--github-repo` for more than one. `--github-user-id` is the agent's own numeric GitHub user id: without it the agent is woken by its own GitHub events. Add `--dry-run` to see the plan first.

It creates `<name>.yml`, the directories (mode 700) and one webhook secret per GitHub repo (mode 600), prints what GitHub needs in step 10, and runs `php artisan bridge:check`. It changes no file that exists and prints no secret, so you can run it again at any time. Every other key of the YAML: `examples/sample-config/agent.yml.example`.

It must exit 0: correct every `FAIL` and run it again. A warning does not change the exit code. Those about the tokens of step 5, the kanban secret of step 7 and the webhook of step 10 are expected here.

## 5. Tokens

Put each token in its file under `BRIDGE_DIR`, mode 600. `bridge:init` made a directory for each provider the agent subscribes to; create a missing one with `mkdir -m 700`.

- Which file each token goes in, and what reads it: [`config-schema.md`](config-schema.md) § *The files*.
- How to write one without showing it or leaving it in your shell history: [`config-schema.md`](config-schema.md) § *Handling a secret VALUE (not just its file)*.
- The token that moves cards belongs to a kanban user of its own: [`writeback.md`](writeback.md) § *1. A least-privilege writeback token*.

## 6. Cache the config

```bash
chmod 700 bootstrap/cache
php artisan optimize
```

The cache holds the values of `.env`, the database password and the app key included, so no other account may open that directory.

From here on, an edit to `.env` does nothing until you run `php artisan optimize` again.

## 7. Kanban subscriptions: bridge:provision

```bash
php artisan bridge:provision
```

It registers this bridge with each kanban board the agents subscribe to, and writes those webhook secrets itself.

- It refuses a `BRIDGE_RECEIVER_BASE_URL` that is not a valid URL or does not lead to this app: [`config-schema.md`](config-schema.md) § *1. Per-install*, the row of that key.
- If `writeback.json` exists without an `identity_id`, it offers the value: [`writeback.md`](writeback.md) § *2. `writeback.json`*.

## 8. Board tools: bridge:provision-tools

```bash
php artisan bridge:provision-tools --agent=<name>
```

Run it for every pm and solo seat. It prints the `board_tools:` block to paste into the agent's YAML and what to do next: [`board-tools.md`](board-tools.md) § *Same-box enablement (Apache/FPM)*, or [`board-tools-enablement.md`](board-tools-enablement.md) for a seat that connects over ssh. For any other seat: [`CLAUDE_DEPLOYMENT.md`](../CLAUDE_DEPLOYMENT.md) § *Fresh install*.

## 9. Client pack: bridge:client-pack:install

```bash
php artisan bridge:client-pack:install
```

It publishes the channel server that seats with board tools install from this bridge. It downloads it from the bridge's own GitHub repo (`BRIDGE_CLIENT_PACK_REPO`), so it needs a GitHub token that can read that repo: [`writeback.md`](writeback.md) § *Which GitHub token a repo uses (card#11208 / DL-456)*.

## 10. GitHub repo webhooks

In each repo, **Settings → Webhooks → Add webhook**, use the three facts `bridge:init` printed: the payload URL, the content type `application/json`, and the secret. Which events to tick: [`writeback.md`](writeback.md) § *4. The repo webhook (one-time, in GitHub)*.

For the secret, open its file yourself, at your own terminal, and paste the content into the **Secret** field. ⚠ This shows the value on your screen and leaves it in the terminal's scrollback. A person does it, at a terminal that nobody records, and never in an agent's session.

## 11. Check before the reload

```bash
php artisan bridge:check
```

Stop if it exits non-zero. Read every warning. These are expected here, because the receiver is not served yet:

- a seat that `client_fleet` lists for bootstrap, with its command;
- `github.delivery_history`: no delivery recorded yet;
- a webhook whose most recent delivery, the ping GitHub sent when you created it, was not a 2xx.

What the lines on the client pack, the webhooks and CI reads mean, and how to fix each: [`board-tools-enablement.md`](board-tools-enablement.md) § *Done means `bridge:check` says so*.

## 12. Web server

Point the vhost at the install's `public/` directory, then:

```bash
sudo systemctl reload apache2 php8.5-fpm
```

Now redeliver the creation ping of each GitHub webhook (the webhook's **Recent Deliveries**). The receiver answers a signed ping with 200.

## 13. Check again

```bash
php artisan bridge:check
```

Every GitHub repo should now read `github.webhook_subscription` OK, with no warning beside it. A warning there does not change the exit code; clear it with the remedy its line names.

## 14. Agent hooks, and see a wake

Set up the hooks on the agent's seat (`examples/claude-code/settings.json.example`), then follow [`CLAUDE_DEPLOYMENT.md`](../CLAUDE_DEPLOYMENT.md) § *Live-event path — configure it, then SEE a wake*. The install is done when an event has been seen arriving in the agent's session. A 200 to GitHub and a green `bridge:check` do not show that.
