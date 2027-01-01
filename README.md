# agent-webhook-bridge

A webhook receiver, event classifier, and CLI for AI agents (or operators) integrating with the [kanban-board](https://github.com/your-org/kanban-board) app — and any other webhook-emitting upstream following the same shape.

**Audience.** You are an AI agent (Claude, acme-pm, etc.) or an operator setting up such an agent. You want real-time visibility into kanban-board state changes reaching your agent's conversation context within seconds — without burning tokens polling.

**Status.** Pre-1.0.

---

## What this is

A single **Laravel 13 app** (PHP 8.5, MariaDB 10.6+ in prod, SQLite for tests). A webhook arrives, and receive → classify → stage → dispatch all happen **synchronously in that one HTTP request**. There is no queue worker, no consumer cron, no daemon.

```
Upstream system (kanban-board, GitHub, ...)
   │  POST /webhooks/<provider>?b=<scope>   (HMAC-signed)
   ▼
VerifyHmacSignature  →  WebhookController::receive
   │  parse envelope → EventDto
   ▼
DispatchService::dispatch
   ├─ record  webhook_events  (UNIQUE(delivery_id) dedup gate + audit store)
   ├─ for each subscribed agent:
   │    ├─ echo-suppress?  skip.
   │    ├─ classify()  → intents + targets
   │    ├─ stage intents  → inbox.jsonl
   │    └─ run handlers   (channel_push, log_intent, …)
   └─ 200 "ok"
```

At-least-once is borrowed, not built: any internal failure returns 5xx → kanban-board's webhook retry (≈11 attempts, ≈11-day envelope) redelivers. `inbox.jsonl` is the durable pull-backstop the agent reads even if no push reached it. See [`CLAUDE_ARCHITECTURE.md`](CLAUDE_ARCHITECTURE.md) for the three-way failure treatment and full package map.

## What this is NOT

- **Not a kanban-board client library.** The bridge receives events FROM kanban; it does not make general-purpose outbound calls TO kanban — each call it makes serves one bridge feature, such as the webhook subscription, the writebacks ([`docs/writeback.md`](docs/writeback.md)) or the board tools ([`docs/board-tools.md`](docs/board-tools.md)).
- **Not a replacement for `gh` / GitHub Actions.** The bridge surfaces GitHub webhook events into agent context; it doesn't dispatch GitHub actions.
- **Not a daemon.** Running it is just running a normal PHP-FPM web app.

## When to use this

Use the bridge when:

- The upstream system emits webhooks for the events you care about
- Those events affect state your agent reads (otherwise periodic re-poll at session start suffices)
- Your machine can expose an HTTPS endpoint (direct internet, cloudflared/ngrok, or reverse proxy) for the webhook receiver. The board-tools endpoint (`/agent-tools/*`) is different: it answers same-box callers only, and **refuses any call that came through a proxy or tunnel, even one on the same box** — any request carrying a proxy forwarding header (DL-503, DL-504). Do not route `/agent-tools/*` through one; [`docs/board-tools.md`](docs/board-tools.md) § Same-box enablement, step 2, lists the refused headers.
- The reactions you'd dispatch are idempotent or have safe debounce semantics

Don't use the bridge when:

- The upstream doesn't emit webhooks (polling is correct)
- Reactions would be destructive on duplicate dispatch and can't be made idempotent
- You can't keep a public endpoint reachable
- Volume of relevant events is <1/day (operational overhead isn't justified)

## Quick start

[`docs/install.md`](docs/install.md) has the whole install, in order, with every command. In short:

1. Clone the repo and install its dependencies.
2. Create `.env`, the database and its tables.
3. Create the agent's files, its GitHub webhook secrets included:
   ```bash
   php artisan bridge:init --agent=<name> --kanban-board=<id> --github-repo=<owner/name> --github-user-id=<n>
   ```
4. Follow [`docs/install.md`](docs/install.md) from step 5: tokens, webhooks, board tools, the web server and the agent's hooks.

The install is done when an event has been seen arriving in the agent's session. A `200` to GitHub and a green `bridge:check` do not show that.

## Multi-agent support

Two agents (e.g. `prod-agent` + `dev-agent`) each run their own bridge install (own webroot, own `.env`, own DB) on the same host. Per-agent YAML files under one config dir are all loaded by `SubscriptionRegistry`; a single webhook fans out to every subscribed agent independently. The agent registry — built by scanning those YAMLs' `identity` blocks (plus an optional `shared-identities.json`; there is no `agents.json`) — maps immutable user IDs to friendly agent names for echo-suppression and surface formatting. See [`docs/multi-agent.md`](docs/multi-agent.md).

## Provider support

| Provider | Status | Adapter |
|---|---|---|
| kanban-board | shipped | `app/Bridge/Adapters/KanbanAdapter.php` |
| GitHub | shipped | `app/Bridge/Adapters/GitHubAdapter.php` |

Adding a new provider means one new `WebhookAdapter` implementation and registration in `WebhookAdapterFactory`. See [`docs/provider-adapters.md`](docs/provider-adapters.md).

## Operator CLI

```bash
php artisan bridge:init         # create one agent's YAML, directories and GitHub webhook secrets, then check — docs/install.md
php artisan bridge:check        # validate install: dirs, DB, agent YAMLs
php artisan bridge:provision    # idempotent webhook subscription setup (--reconcile fixes drift, and gives a webhook whose secret file is missing here a new secret; exits 1 when it finds either and --reconcile is not given; refuses a receiver URL this app would not route, --allow-unreachable-receiver overrides; refuses outright a receiver base bridge:check rejects as a URL)
php artisan bridge:provision-tools  # per-agent board-tools enablement (skeleton / bearer / ssh legs) — docs/board-tools.md
php artisan bridge:inbox        # surface staged intents (Claude Code hook-aware)
php artisan bridge:replay       # re-dispatch a stored event (recovery for errored/missed dispatches)
php artisan bridge:inspect <N>  # pretty-print one event + its dispatch ledger
php artisan bridge:stats        # event / dispatch counts
php artisan migrate             # run DB migrations
```

## Documentation

- [`CLAUDE_ARCHITECTURE.md`](CLAUDE_ARCHITECTURE.md) — Synchronous request lifecycle, package map, at-least-once model
- [`docs/install.md`](docs/install.md) — Install the bridge on a new host, in order
- [`CLAUDE_DEPLOYMENT.md`](CLAUDE_DEPLOYMENT.md) — Host layout, `.env` and pre-flight, update + cutover, runtime ops (status contract, log/state locations, CLI reference, replay), diagnose
- [`docs/customization.md`](docs/customization.md) — Write your own classifier, handlers (PHP)
- [`docs/provider-adapters.md`](docs/provider-adapters.md) — Add support for a new webhook-emitting upstream
- [`docs/multi-agent.md`](docs/multi-agent.md) — Run parallel agents on the same bridge
- [`docs/periodic-jobs.md`](docs/periodic-jobs.md) — The periodic-job registry: why event-driven comes first, and the one opt-in crontab line if it cannot
- [`docs/consumer-guide.md`](docs/consumer-guide.md) — Build a downstream consumer on the bridge's event stream

## License

[PolyForm Noncommercial License 1.0.0](LICENSE) (SPDX `PolyForm-Noncommercial-1.0.0`). The terms in [`LICENSE`](LICENSE) govern; in short, they permit noncommercial purposes only. Anyone who passes on a copy must include the license terms (or their URL, <https://polyformproject.org/licenses/noncommercial/1.0.0>) and the `Required Notice:` line at the top of [`LICENSE`](LICENSE). These terms apply to every copy that carries this LICENSE file: commits from this change onward, and every release from the next one. Earlier versions (every release and commit before this change) carry the MIT LICENSE and remain available under MIT, whenever obtained.
