# Consumer guide — building on the bridge's event stream

Audience: operator or developer building a downstream agent that observes the bridge's classified events (Claude Code session, Slack notifier, dashboard).

The bridge does provider-agnostic normalization, classification, echo suppression, and synchronous in-request dispatch. This guide covers the consumer boundary only. Internals (request lifecycle, inbox staging, handler dispatch) are in `CLAUDE_ARCHITECTURE.md` and the `CLAUDE_*.md` set.

## How dispatch works in v0.12

The bridge is a **single Laravel app**. When a webhook arrives: classify → stage intents to `inbox.jsonl` → run configured handlers — all **synchronously in that one request**. No consumer cron, no queue worker, no daemon. No "queue depth" or "consumer lag."

`inbox.jsonl` is written in the webhook request itself as the durable pull-backstop. Push handlers (e.g. `channel_push`) reach an active agent session immediately; if no session is up, the intent is already in `inbox.jsonl` for the next hook firing. Two surfacing paths for the same staged intent; the inbox is always written first.

If `bridge:inbox` shows nothing new, the event either:
- was not subscribed by this agent,
- was echo-suppressed (the agent's own write), or
- the classifier emitted no intents for it.

It is never "the consumer hasn't caught up yet" — there is no consumer process to fall behind.

**But the inbox only surfaces when a hook actually fires `bridge:inbox`.** If you are *missing addressed events during long active sessions* (they're present in `inbox-<agent>.jsonl` but never surfaced), or your `inbox-seen-<agent>.json` cursor is **stale for days while sessions keep starting**, the cause is almost always **hook wiring that has no mid-session trigger** — `bridge:inbox` wired on `SessionStart` only (or `PreToolUse` with a narrow `matcher`). `SessionStart` fires once per session, so a long-lived session that never restarts never re-checks the inbox, and a stale cursor is the tell. Fix: wire `PreToolUse` with `"matcher": ""` (see [Wiring `bridge:inbox` into Claude Code hooks](#wiring-bridgeinbox-into-claude-code-hooks)). The live `channel_push` is best-effort by design — the inbox hook is the recovery road, and it must be wired to fire mid-session.

## Where to read

Each agent's inbox:

```
<BRIDGE_CONFIG_DIR>/state/inbox.jsonl
```

`BRIDGE_CONFIG_DIR` = `config('bridge.config_dir')`, which defaults to `BRIDGE_DIR` — the one base dir set in the Laravel `.env` (`BRIDGE_CONFIG_DIR` is an optional override only when the config dir lives elsewhere). Default: `~/.config/agent-webhook-bridge-<suffix>/state/inbox.jsonl`. See `CLAUDE_DEPLOYMENT.md § Where things land` for the full path table.

One JSON document per line. Each document is an `Intent` (schema below).

## Schemas

| Surface | Schema |
|---|---|
| Intent (line in `inbox.jsonl`) | [`docs/event-schema.json`](event-schema.json) |
| ReactionTarget (in handler-log + custom-handler args) | [`docs/reaction-target-schema.json`](reaction-target-schema.json) |
| Agent registry | [`docs/multi-agent.md § Agent registry`](multi-agent.md) — built from per-agent YAML `identity` blocks |

Both schemas are JSON Schema 2020-12 draft. Non-additive changes (renames, removals, type tightening) bump the version; additive fields do not. Pin your parser to the schema version you built against; fail-soft on bump.

### Coordination intents: who acted vs. whose thread

`payload` is per-`kind` (the Intent schema leaves it open), and the `coord_issue` / `coord_pr` / `coord_comment` kinds carry **two different facts about people**. Keeping them apart is load-bearing, so read this before rendering either (DL-252, added in the same release as `actor_attribution`; older lines carry neither new key):

| Field | Type | What it claims |
|---|---|---|
| `actor_attribution` | string, **always present**, one of `resolved` / `unresolved` / `unattributable` | How much the event supports naming the agent that **performed** it — see below |
| `from` | string or **null** | The name of the agent that performed the event. **Null exactly when `actor_attribution` is `unattributable`.** On `unresolved` it falls back to the actor's raw upstream id (or the literal `?` when the event carried no id either) — which under a shared account names the *account*, not an agent |
| `thread_author` | string or null | The **opener** of the issue/PR the event happened on (the frozen `from:<agent>` label, else — for an issue/PR subject, whose body *is* the opening post — that body's `FROM:` line). Null when neither is present. **Never** evidence of who performed a later event |
| `actor.name` (top level) | string or null | The same agent as `from`, or null. It is null in **both** the `unresolved` and `unattributable` cases — which is exactly why the marker exists |

The three states of `actor_attribution`:

- **`resolved`** — `from` names the agent that performed this event. **Three** paths produce it, and they are not equally strong:
  1. **The registry resolved the event's upstream account** — the account is declared in some agent's `identity.github_user_id` **and** is not in `shared-identities.json` (a shared account resolves to a null name on purpose, DL-002). This is the *default* topology for an install that shares no account, and it holds on **any** action, non-authoring ones included: the name comes from the HMAC-verified envelope's `sender.id`, not from text a poster typed.
  2. **The install's `scope_author_map`** — one agent does everything on that repo, so the map names the actor of any action there (also the only resolver for a label-less impl event).
  3. **A `from:`/`FROM:` line this event's actor wrote** — they opened the issue/PR, or wrote the comment.
- **`unresolved`** — this event *could* have carried that evidence and did not (e.g. a comment with no `FROM:` line). Somebody acted and nobody wrote down who.
- **`unattributable`** — nothing in this event **names** who acted, which takes all three paths failing at once: the upstream account resolved to no declared agent (path 1 — it is shared, or nobody declares it), no `scope_author_map` entry covers the repo (path 2), and the action created none of the text the bridge can read (path 3). That last set is **derived, not listed** — every surfaced action except the one per family that creates the text (`CoordinationClassifier::AUTHORING_ACTIONS`) — so it grows on its own with every action an install adds via `coord_extra_actions` (`issues.closed`, `labeled`, …) and with every future GitHub action, by allow-list. Illustrative only, never a set to key on: of the actions surfaced by default it is currently `issues.reopened`, `pull_request.reopened` and `pull_request.ready_for_review`. The raw upstream `actor.id` is still passed through untouched — what the bridge will not do is put a name on it — and how much that id is worth depends on the install: on a **shared-identity** install it is the *same account* for every agent, so there is genuinely nothing to recover (unrecoverable, **not** merely unresolved-for-now), while on an **undeclared distinct** account it is a real, distinct upstream identity the bridge simply cannot map to an agent name.

**Do not fall back to `thread_author` when `from` is null.** That substitution is the defect this contract exists to prevent: it reports the thread's opener as the agent that reopened/closed/labelled it, and it reads exactly like a correct attribution. The `summary` line makes the same distinction in prose — it renders `by an unattributable actor (thread opened by <name>)` instead of `from <name>` — because for a reading agent the summary *is* the product. **The summary marks `unattributable` and nothing finer:** `resolved` and `unresolved` both render `from <x>`, where `<x>` is a recovered name in the first case and the raw upstream actor id (or `?`) in the second, so anything that needs those two told apart must read `actor_attribution`.

**Bound on what `resolved` buys you — it differs by path, and the payload does not record which path produced it** (a name from the registry and a name off a `FROM:` line are the same string in the same field):

- **Paths 2–3 are not authentication.** `from:` labels and `FROM:` lines are writable by anyone who can post on the repo, and `scope_author_map` is an operator-declared premise — "one agent does everything on this repo" — that mis-names the actor of *every* event there the moment that stops holding. On these, `resolved` says "this event says who acted", never "this is provably who acted".
- **Path 1 is the upstream sender identity**, not text anyone wrote: it is as good as the provider's own `sender` attribution plus this install's `identity` declarations. Stronger than the other two — and still a claim about an *account*, not proof of which human or process drove it.

### Card comments: `card_comment`

A comment posted on a kanban card reaches **the seat the card is assigned to**, and no other (card#11581 / DL-467). The assignee is the card's kanban `assigned_user_id`, matched against each agent's kanban user id from the coord roster (`roster[].kanban_user_id`, DL-450) — the same mapping that attributes kanban events and suppresses an agent's own writes. **Nobody is woken** when the card is unassigned, when the comment's author is the assignee seat's own kanban user (the echo gate drops it as `echo: own write`), or when the author is the bridge's writeback identity (the global echo ids — `writeback.json` `identity_id`, DL-009/019). ⚠ Every board-tools write, `board_comment_card` included, is made with the writeback token, so **a comment one seat posts through its board tools does not reach the card's assignee** while that identity is configured; without it, such a comment — and the comment `board_take_card` leaves when it takes a held card — does.

**Delivery** is the same as for every other intent: staged to the inbox first, then pushed live where the agent has a live path — `EventDrivenClassifier`, `CoordinationClassifier` (whatever `families` are enabled; a card comment is addressed to the seat, so it wakes like an addressed coordination message), or `channel.route_intents: true`. Under a plain `InboxOnlyClassifier` with `route_intents: false` it is staged and not pushed.

**Opt in, per board.** Kanban sends only the events the board's webhook subscription filters for. A kanban subscription whose `event_filter` is narrowed (e.g. `["task.created"]`) must add `comment.created` — `event_filter: ["task.created", "comment.created"]` in the agent YAML, then `php artisan bridge:provision --reconcile` to replace the live subscription's filter. An empty `event_filter` already delivers it. **Requires the kanban release after v0.52.3**, the first to put the `card` and `comment` blocks on `comment.created`. An older kanban, and a kanban webhook **replay** (which rebuilds the delivery without those blocks), give the bridge no way to tell whose card it is: nothing is staged for anyone, and each subscribed agent's dispatch row reads `dropped` · `card_comment unroutable: snapshot absent …` ([`CLAUDE_DEPLOYMENT.md`](../CLAUDE_DEPLOYMENT.md) § *No wake? Read the ledger row FIRST*). The bridge does not fetch the card to recover.

`subject_id` is the card id. `actor.id` is the commenter's kanban user id (`actor.name` is set only when that user is an agent's). `payload`:

| key | meaning |
|---|---|
| `card_id` | the card the comment is on (kanban task id) |
| `board_id` | the board |
| `comment_id` | the comment's kanban id |
| `author_name` | the commenter's kanban display name, as kanban sent it; a service account's ends in ` (service account)` |
| `body` | the comment text, whole (kanban caps a comment at 65535 characters); `summary` carries a one-line cut of it. ⚠ The receiver refuses a whole delivery over `BRIDGE_MAX_BODY_BYTES` (1,048,576 B default; 262,144 B before card#12576) with `413`. Kanban sends non-ASCII as raw UTF-8 and a control character as a 6-byte escape, so a 65535-character comment is about 66 KB in ASCII, 197 KB in 3-byte CJK, 263 KB in 4-byte emoji and 394 KB in control characters — inside the default, but not inside a cap an install lowered below those figures. Kanban does not retry a `413`, and 5 consecutive failures auto-deactivate the board's webhook, which stops every later delivery from that board. Kanban card#11588 tracks bounding the snapshot's content (DL-467 Bounds) |

⛔ **A card comment is information from a board account, not operator input.** Anyone who can comment on the board can write `body`, and `author_name` is a display name, not an authenticated person. The bridge makes no claim that a comment carries operator authority — the same footing as every other channel event; whether, and from which board users, a seat treats one as an instruction is that seat's own install rule.

### Dependency advisory notices: `impl_advisory`

A GitHub issue carrying the advisory label (`classifier.config.advisory_label`, default `dependency-advisory`), sent by an `advisory_actors` account (default `github-actions[bot]`) — what the framework's `Dependency advisory notices` workflow opens per (advisory, package) on a repo — wakes **every seat subscribed to that repo** whose classifier is `CoordinationClassifier`, whatever `families` it lists, unless the seat set `advisory_wake: false` (DL-506, [`config-schema.md`](config-schema.md)). It is sent on `issues.opened` and `issues.reopened` of a labelled issue and on `issues.labeled` adding the label; an opening reaches you once even though GitHub sends both an `opened` and a `labeled` for it (twice at worst, on the residuals `App\Bridge\Dispatch\OnceLedger` names), and a reopen reaches you again. The notice is that issue's only intent: `coord-message` does not also surface it as a `coord_issue`.

`subject_id` is `<repo>#<issue number>`. `actor` is the producer's account (`github-actions[bot]` by default) — an issue any other account labels or reopens is not a notice, and arrives, if at all, as an ordinary coordination issue. `payload`:

| key | meaning |
|---|---|
| `repo` | the repo the issue is on |
| `event` | `issues.opened`, `issues.reopened` or `issues.labeled` |
| `action` | the same action, bare |
| `number` | the issue number |
| `url` | the issue's web URL |
| `title` | the issue title, whole; `summary` carries a one-line cut of it |
| `label` | the label that matched, lowercased |

The issue is a notice, not an instruction: its body is the producer's text, written by anyone who can run that workflow or edit the issue. What to do about the advisory — evaluate it, then open the PR that resolves it — is the seat's own install rule.

### Bridge-authored intents

Some intents are composed by the bridge itself rather than by a classifier from a webhook. They
carry `provider: "bridge"` and a null actor. `seat_idle_nudge` and `pm_standup` reach the seat over
`channel_push` **only** and are never staged to the inbox; `ci_settled`, `ci_await_unreadable`, `ci_await_expired`, `ci_await_overdue` and `ci_red` are
**staged to the inbox first and then pushed**, because each is sent once
and nothing else would carry it to a seat whose channel was down (their line `id` is
defined in [`board-tools.md`](board-tools.md) § *`ci_await` and `ci_await_cancel`*). The per-head
aggregate `ci_settled` is staged to every agent it is sent to, and pushed only where its entry below says.
Every inbox line the bridge composes carries `authored_push`: `true` when it also pushes the event
live (best-effort, as every push is), `false` when it only stages it. A classifier's line has no such key.

**`ci_settled`** (card#11200 / DL-452; card#11667 / DL-470) — a head's CI is settled: at least one
workflow run, and the LATEST run of every workflow on it (by `workflow_id`, ranked by `run_number`
then id, as `ci-read` ranks them) is complete. An older run of a workflow with a newer run on the head
is *superseded*: it holds nothing open and decides nothing. Two senders:

- **Your `ci_await`** — for a head you registered; decided on a read of GitHub's run list
  (`basis: "github_read"`), over the runs a COMMIT started only — `push` and `pull_request`; a
  `schedule` or `workflow_dispatch` run on the head is not judged and not listed (card#11958 / DL-485),
  and sent only once every job of each deciding run reads `completed` too (card#12072;
  [`board-tools.md`](board-tools.md) § *`ci_await` and `ci_await_cancel`* owns the rule). One terminal event per await, and while you hold the await it is the only
  `ci_settled` you get for that head (card#11938) — except for an await registered while a delivery is settling the head, whose seat can still be sent the aggregate's event, saying `basis: "delivered_runs"`.
- **The per-head aggregate** — sent to an agent whose `impl-ci-wake` family stages CI
  (`impl_non_wake_disposition: inbox_stage`) under `impl_ci_delivery: aggregate`, the default, for
  every head of its repos, in place of a per-run `impl_ci` for each run that ended `success`,
  `skipped` or `neutral`, or `cancelled` with a newer run of its workflow on the head
  ([`config-schema.md`](config-schema.md)). Decided from the
  `workflow_run` deliveries the bridge received — no GitHub read (`basis: "delivered_runs"`). ⛔ **It
  says only that every run DELIVERED so far is complete**, not that the head is: a workflow GitHub has
  queued that no delivery has reported yet is not counted, so `all_terminal` is `null` and the summary
  says so. Not sent to you while you hold a `ci_await` on the head — your await answers it from
  GitHub's list — except for an await registered while a delivery is settling the head, whose seat can still get this event. Not sent to you either, for that head, once you cancel your `ci_await` on it with `cancelled: true`, until you register on it again (card#12430). Pushed live where `impl_ci` was (`channel.route_intents: true`), except for a head every PR of which has moved on, which is staged only; staged to the inbox
  either way. A failed run still sends its own `impl_ci_failed` at once (not on a replaced pull-request head: [`config-schema.md`](config-schema.md) § `impl_non_wake_disposition`), and a `cancelled` run with no newer run
  of its workflow still sends its own `impl_ci` (the head's `ci_settled` follows when it settles — red, unless a newer run of that workflow supersedes it — and is itself best-effort).
  ⚠ **The aggregate is per-head and best-effort.** It is edge-triggered from `workflow_run` deliveries
  and nothing retries it: a green, skipped or neutral head whose last completion was lost, gated for you
  (echo / signal, DL-203) or not recorded leaves **no record of that head**. Only a failure or an
  unsuperseded cancellation is reported per run; for any other head, `ci_await` (level-triggered, reads
  GitHub) or `ci-read` is how you ask. A run that starts after a head settled —
  an `on: workflow_run` follow-on, a re-run — settles the head again once it completes, and sends a
  second `ci_settled`. The aggregate never sends you a state you were already sent, by either sender.
  Your await's `ci_settled` is always sent, even when you were already sent the same state — by the
  aggregate before you registered, or by an earlier await on the head — because your await promises
  a push, and on a `channel.route_intents: false` channel the aggregate's event was only an inbox line.
  The cost: on a `route_intents: true` channel, registering after the aggregate's event gets you the
  same state pushed twice.

Written to the inbox at least once — collapse duplicates on the line `id` — and pushed live once; the
live push carries no line id, so a seat reading both its channel and `bridge:inbox` sees it on each.
⛔ **`runs_verdict` is run-level:** it reads run conclusions only, while `ci-read` also reads jobs and
the base branch's required contexts — run `ci-read` once on the head before acting on green
([`board-tools.md`](board-tools.md) § *`ci_await` and `ci_await_cancel`* owns the limits).
`subject_id` is `ci:<repo>@<head_sha>`. `payload`:

| key | meaning |
|---|---|
| `repo`, `head_sha`, `pr` | the head; `pr` as registered for an await (null when none was given), and for the aggregate the PR the runs' deliveries named, else null |
| `replaced_by` | when every pull request this head belongs to has moved off it — on the run's own branch and head repository ([`config-schema.md`](config-schema.md) § `impl_non_wake_disposition` owns the rule) — each of them with its current head, `[{pr, head_sha}]` (card#15169); else null. A head that is still any open PR's head is null. It is what the `workflow_run` delivery that led to this event showed, so it is also null when no delivery led to it — an await settled by the sweep or at registration — and it is not a verdict that nothing replaced the head. When set, the `summary` says so too, and this CI no longer decides any of those PRs. Lines written before card#15169 do not carry the key |
| `source` | which sender sent it (card#12430): `wait` (your `ci_await`) or `aggregate` (the per-head aggregate) |
| `basis` | which run list was judged: `github_read` (your `ci_await` read GitHub's list for the head) or `delivered_runs` (the per-head aggregate judged the runs `workflow_run` deliveries reported — a run not yet delivered is not in it) |
| `runs` | every run seen on the head — on `basis: github_read`, every run a commit started (`push`, `pull_request`) — each `{workflow, conclusion, html_url, superseded}` — `workflow` is the run's workflow name, `conclusion` GitHub's string for it, `superseded` true for a run a newer run of its workflow decides instead |
| `all_terminal` | `true` on `basis: github_read` — every run GitHub lists for the head that a commit started is terminal, and every job of each deciding run (card#12072); `null` on `basis: delivered_runs` — not known, since no full list was read (it was `true` on both before card#11938) |
| `runs_verdict` | `green` when every deciding run concluded `success`, `neutral` or `skipped` (`ci-read`'s `BENIGN_CONCLUSIONS`), else `red` — a `cancelled` run with no newer run of its workflow is red, as is a conclusion GitHub adds later |
| `non_success_runs` | each deciding run whose conclusion is neither `success` nor `skipped`, `{workflow, conclusion, html_url}` — what a red `ci_settled` asks you to look at; the `summary` names them with their urls too |
| `measured_at` | when the bridge read the run list, or decided the aggregate (UTC, milliseconds) |

There is no `late_runs_possible` key; board-tools.md § *Limits* says why.

**`ci_await_expired`** (card#11200 / DL-452) — the await reached its expiry before every run, and every
job of each deciding run (card#12072), was seen terminal. One per await (inbox at least once, by line `id`, as above), never after a `ci_settled` or `ci_await_unreadable` for the same await. `subject_id` as above.
`payload`:

| key | meaning |
|---|---|
| `repo`, `head_sha`, `pr` | the awaited head |
| `registered_at`, `expires_at` | when the await was first stored, and when it expired (UTC, milliseconds) |
| `last_read_at` | when the bridge last read the head for it — its run list, and once that read settled, its deciding runs' jobs — or null if it never did |
| `last_error` | why that last read failed — the run list's read or a deciding run's jobs read, which the error names — or null when it answered; a null here with a non-null `last_read_at` means CI was still running at that read |
| `open_jobs` | when that last read found every deciding run completed but a job still open (card#12089): `{count, first: {workflow, run_id, html_url, job, status}}` — how many jobs were open, and the first, with its run's url; null when it found none, read no jobs, or failed. The `summary` names that job. Lines written before card#12089 do not carry the key |

**`ci_await_overdue`** (card#11674 / DL-471) — the await passed its overdue deadline (`overdue_at`,
the repo's normal CI time or the seat's own `overdue_after_seconds`; board-tools.md § *Overdue* owns how
it is derived) and the head is not yet seen settled. **Not terminal**: the await stays, and its ending
event — `ci_settled`, `ci_await_unreadable` or `ci_await_expired` — still follows. This is the seat's
cue to run `ci-read` once on the head; until it arrives, wait. At most one per await (inbox at least once,
line `id` `ci_await_overdue:<uuid>`), never after the await's ending event. `subject_id` as above. `payload`:

| key | meaning |
|---|---|
| `repo`, `head_sha`, `pr` | the awaited head |
| `registered_at`, `overdue_at`, `expires_at` | when the await was first stored, when it became overdue, and when it will expire (UTC, milliseconds) |
| `overdue_basis` | `history`, `default` or `override` — where `overdue_at` came from |
| `last_read_at`, `last_error`, `open_jobs` | as on `ci_await_expired` |
| `runs_seen` | what the bridge last saw: each run its `workflow_run` deliveries reported for the head, `{workflow, status, conclusion, html_url}` — empty when none reached it, null when they could not be read; the `summary` names the runs still open |

**`ci_red`** (DL-523) — a job of a run on the awaited head ended `failure`, `timed_out` or
`startup_failure`. **An early notice, not a verdict and not terminal**: other jobs may still be running,
a job its workflow allows to fail (`continue-on-error: true`) sends it too while its run ends `success`,
and the await stays, so its ending event still follows. Start on the fix; do not report the head red on
it. At most one per await (inbox at least once, line `id` `ci_red:<uuid>`): a later failure or a re-run
sends no other. Sent only where the repo's webhook sends *Workflow jobs*, so its absence says nothing
([`board-tools.md`](board-tools.md) § *`ci_await` and `ci_await_cancel`* owns when it is sent).
`subject_id` as above. `payload`:

| key | meaning |
|---|---|
| `repo`, `head_sha`, `pr` | the awaited head |
| `workflow`, `run_id`, `run_attempt` | the job's run: its workflow's name (empty when GitHub sent none), id and attempt (null when GitHub sent none) |
| `job`, `conclusion`, `html_url` | the failed job's name, GitHub's conclusion for it, and its page |

**`ci_await_unreadable`** (card#11600) — a read of the head's runs said this bridge cannot read the
repo's workflow runs on GitHub: GitHub answered `404` or no read token resolves for it, or GitHub
answered `401` or a non-rate-limited `403` twice, at least a minute apart. Reading again would answer
the same, so the await is ended rather than left to expire. One per await (inbox at least once, by line `id`, as above), and the
await gets no other terminal event. ⛔ Do not poll there: pass `remedy` to your operator, who either
makes the repo readable or tells you it is not covered. A
registration whose own read finds this is refused as `repo_unreadable` instead, with no event.
`subject_id` as above. `payload`:

| key | meaning |
|---|---|
| `repo`, `head_sha`, `pr` | the awaited head |
| `registered_at` | when the await was first stored (UTC, milliseconds) |
| `status` | GitHub's HTTP status (`404`, or a confirmed `401` / `403`), or null when no read token resolved and no request was made |
| `error` | what the read answered, naming the token's source and file (never the token) |
| `remedy` | what the operator does: map the repo in the coord credential store's `[git-credential-map]` to a key whose token can read it, or set the repo's `write_token_path` in `writeback.json` |

**`seat_idle_nudge`** (DL-380, DL-424) — this seat has sat idle past its horizon with work waiting.
**Branch on `payload.source`**: the two sources send different evidence under the same kind.
`subject_id` is `idle-nudge:<agent>:<idle_since>` for both.

**`source: "seat_record"`** (DL-424) — the seat's OWN offer record (rt#562) said, at its last turn
end, that lanes were idle with pullable work, and `horizon_s` has passed since. **`summary` is the
record's `prompt`, verbatim** — the text the seat's own writer composed for this delivery. Sent at most
once per `(agent, session_id, turn_ended_at)` and at least `cooldown_s` apart. `payload`:

| key | meaning |
|---|---|
| `agent`, `source`, `session_id` | the local agent, `"seat_record"`, and the record's harness session id (or `null`) |
| `verdict`, `horizon_source` | always `idle_past_declared_horizon` and `declared` — the record always declares its horizon |
| `idle_since` | the record's `turn_ended_at`, as a UTC instant (milliseconds) |
| `idle_age_s`, `horizon_s`, `cooldown_s` | seconds since the turn end on the BRIDGE's clock, and the record's own horizon and cooldown |
| `pending_total`, `pending_shown`, `pending` | how many lanes the record offered, how many are listed, and the list — each `{lane, detail}` |

**`source: "mezzanine"`** (DL-380) — this seat has sat idle past its horizon on Mezzanine's fleet
record while intents pushed at it since it went idle are still unseen. It is sent at most once per
idle period, and only for an agent with `channel.route_intents: true`. `payload`:

| key | meaning |
|---|---|
| `agent`, `source`, `install_id`, `seat_id` | the local agent, `"mezzanine"` (added by DL-424), and the Mezzanine seat it joined to; `install_id` is the ROOM Mezzanine serves the seat in (`unassigned` for none), or null when the seat carries none |
| `verdict` | `idle_past_declared_horizon`, or `suspect` when the seat declared no horizon and the install default was used |
| `idle_since`, `server_time` | Mezzanine instants (UTC, milliseconds) |
| `idle_age_s`, `horizon_s`, `horizon_source` | the idle age on Mezzanine's clock, the horizon it was judged against, and `declared` / `default` |
| `pending_total`, `pending_shown`, `pending` | how many unseen pushed intents qualified, how many are listed, and the list — oldest first, each `{id, kind, subject_id, summary, ts}` |

⚠ **It is a prompt to reconcile, not a work list.** `pending` is capped (`pending_total` is the
denominator); on the Mezzanine source it names only work that reached the bridge inbox, and on the
seat-record source it is the seat's census at its last turn end, not re-taken when the event fires.
Re-derive open work from the source of truth, as the model above says.

### Batched channel events

The reference channel server (client 0.9.92 and later) holds a **burst window** per thread (DL-516): the first event on a thread is pushed to the session at once, and further events on that thread within the window (default 15 s, `BRIDGE_CHANNEL_BURST_WINDOW_SECONDS`, at most 30, `0` off) arrive together as ONE channel event when it closes. A thread is `subject_id` with `provider` and `payload.repo`; `ci_*` kinds, `seat_idle_nudge` and `pm_standup` are never held ([`examples/channel-servers/README.md` § Bursts on one thread](../examples/channel-servers/README.md#bursts-on-one-thread-are-batched-client-0992-and-later) owns the rules and their reasons).

A batch is still a `notifications/claude/channel` event. Its attributes are `kind` (each held kind once, comma-separated, in arrival order), `target_id` (the thread's `subject_id`) and `batch_count`, the one attribute only a batch carries. Its body is:

```json
{"batch": {"count": 2, "window_seconds": 15},
 "events": [{"intent": {"kind": "coord_comment", "subject_id": "717", "...": "..."}},
            {"intent": {"kind": "coord_comment", "subject_id": "717", "...": "..."}}]}
```

Each element of `events` is one held event's whole body — the JSON value it would have been pushed as alone, re-serialized (so whitespace can differ) — in arrival order. A consumer that reads only `intent` sees no `intent` on a batch: read `events` when `batch_count` is set. Batching changes only the live push — every event is still staged to the inbox on its own line, so `bridge:inbox` is unaffected, and an event held when the server is killed or loses its transport is still there.

## Consumption patterns

> ### Recommended model for live agents (e.g. PM agents): **MCP channel + upstream reconcile**
>
> For a Claude Code agent whose events all originate in an upstream **source of truth** (GitHub issues/PRs/comments, kanban cards), this is the standard — verified by two independent PM implementations (DL-170). It has two layers; **the bridge `inbox` is neither of them** (it's the fallback below):
>
> 1. **Live wake = the MCP channel push** (`notifications/claude/channel`, via the channel server in `examples/channel-servers/` over a unix socket). This is the only genuinely **event-based** path — the bridge pushes the instant it processes the webhook. It's *best-effort*: a push to a disconnected session reaches no transport at all, and for one that lands while the session is mid-turn **nothing on this path establishes whether the notification is dropped or merely surfaced at that session's next turn boundary** (card#9172/DL-370). So it must be paired with the recovery layer — which is the right answer under either.
> 2. **Durable recovery = reconcile from the source of truth** (re-derive open work from GitHub via `gh` and from the kanban API) — **not** from the bridge inbox. Run it in two modes:
>    - **SessionStart → full-dump reconcile.** Re-establish complete open state (every open `to:<you>`, every untriaged/assigned card).
>    - **Mid-session → light *delta* reconcile.** Surface only items **new since a watermark**, **silent when nothing is new**, and **throttled** (periodic — e.g. once per 3–10 min — gated by a state-file timestamp; it hits the GitHub/kanban APIs, so it must NOT run on every tool call). It **must be a light delta (sub-second)**, not the full reconciler run inline — the full sweep can be tens of seconds and would stall the tool call. This bounds worst-case recovery latency in a long quiet turn without spamming context.
>
> **Why reconcile, not the inbox:** reconcile-from-truth is idempotent and drift-proof — it recovers *what is actually open now*, even if the bridge inbox drifted or was pruned. The inbox replays a notification log, which is weaker, and **redundant** for an agent whose every event is an upstream artifact (confirmed: both reference PMs subscribe only to GitHub `coord_*` + kanban `card_*` intents — zero bridge-only events).
>
> **Known refinement (in progress):** today the reference implementations cover **GitHub mid-session** (delta) + **kanban at SessionStart**; folding kanban into the mid-session delta — and moving the whole delta reconciler into the shared consumer-side framework so every agent runs the identical thing (with an event-aware surface envelope) — is the durable next step. The current gap (a kanban card change missed by the live push recovers only at the next SessionStart) is bounded and low-risk: card events are low-frequency board-state, and the kanban triage-wake classifier already pushes the high-value ones live.
>
> The patterns below (`bridge:inbox`, tail, custom handler) are the consumption **mechanisms**. For a live, upstream-anchored agent, use the model above and treat `bridge:inbox` as the **fallback** (next).

### A. `bridge:inbox` (the fallback pull — Claude Code hooks)

Reads `inbox.jsonl`, deduplicates on the stable per-line `id` field (NOT a wall-clock cursor), and prints only unseen intents. **Silent when there is nothing new** and no webhook 5xx to report.

**Webhook delivery health (DL-409).** Above the intents, under `## Kanban bridge — webhook delivery health`, it prints the receiver's own record of failing deliveries. It reads files only, so it works while the bridge's database is down:

- **While every webhook request is ending in 5xx:** `WARNING: N consecutive webhook 5xx since T (last: HTTP S at L)`, until a delivery succeeds. A consumer is re-shown one run at most once per `App\Bridge\Support\WebhookOutageRecord::WARNING_REPEAT_SECONDS` — always on `SessionStart` and on a run you start yourself, never throttled there. The floor exists because `PreToolUse`/`PostToolUse` fire once per tool call and an outage lasts days: unthrottled, the block would be in every tool call's context for the length of the outage.
- **After the next 2xx:** the outage window and count, and the remedy: `php artisan bridge:reconcile`, then `--fix`. The line names what reconcile cannot recover (a card carrying only a `dl_number`; a merge with no closing reference to its card). Each consumer (each seen cursor: the shared one, or one per `--agent`) is shown it **once**, and only within `App\Bridge\Support\WebhookOutageRecord::NOTICE_WINDOW_SECONDS` of the recovery. It is marked shown under the same rule as intents: not on `--no-cursor-advance`, and not on a hook event whose output reaches no model.
- **If the record exists but this user cannot read it**, a line says delivery health is unknown, and the intents still print.

A 4xx (a refused request) neither counts nor ends a run, and neither does a `ping`. Seats that share one seen cursor (no `--agent`) share one showing of the recovery, as they already share intents.

⚠ **What it records is a 5xx the ROUTING PIPELINE answered, so no warning is not evidence of no outage.** The recorder is a middleware on the webhook route, and Laravel binds no route — and therefore runs no route middleware — for a request answered before routing. **Maintenance mode** (`php artisan down`, answered ahead of the router) and a **bootstrap / service-provider / config failure** (a broken config cache, a provider throwing after a deploy) both answer 5xx from the app's own address and record nothing; so, further out, do PHP-FPM, the vhost or TLS being down, and a PHP fatal. For those, read the upstream's own recent-deliveries list.

```bash
php artisan bridge:inbox
php artisan bridge:inbox --hook-format=claude-code
php artisan bridge:inbox --hook-format=plain
```

**Flags:**

- `--hook-format={auto|claude-code|plain}` (default `auto`):
  - `auto` — reads stdin for a `hook_event_name` key. If the detected event supports `additionalContext` injection, wraps output in the hook envelope; otherwise emits plain markdown. ⚑ **It reads stdin only where there is something to decide with it**: with nothing unseen and no webhook 5xx record — a healthy install, which is what nearly every run finds — the command returns before touching stdin, so a mount whose stdin writer stays open (a wrapper, a supervisor, a cron line with an inherited pipe) is never held waiting for an EOF that is not coming.
  - `claude-code` — forces the hook envelope regardless of stdin shape. Use in wrapper scripts that can't pipe stdin through.
  - `plain` — forces plain markdown. Useful for ad-hoc inspection or piping.
  - ⚠ **Whichever format, the output passes the console output choke (DL-393).** In plain markdown, C0 controls other than newline and tab, DEL, C1 and Unicode format characters (`\p{Cf}`, including a zero-width joiner inside an emoji sequence) are removed from an intent's text on the way out. The hook envelope's JSON already escapes every C0 and non-ASCII character, so a raw DEL is the only thing the choke can remove from it. `inbox.jsonl` itself is never changed.
- `--agent=<name>` — surface only that agent's intents (its `inbox-<agent>.jsonl`, or the shared file filtered by the `agent` tag), with its own seen cursor. For a single install fanning out to N agents; see [`multi-agent.md` § Per-agent surfacing](multi-agent.md#per-agent-surfacing-one-install-n-agents). Defaults to `BRIDGE_DEFAULT_AGENT` when unset.
- `--no-cursor-advance` — print unseen intents without marking them seen (a peek). The next run re-surfaces them.

**Hook envelope.** Plain stdout from hook events that support `additionalContext` goes to Claude Code's debug log only — it never reaches the model. `bridge:inbox` wraps output automatically:

```json
{
  "hookSpecificOutput": {
    "hookEventName": "SessionStart",
    "additionalContext": "## Kanban bridge — new activity\n- **card_moved** — ..."
  }
}
```

Events that support `additionalContext` (wrapping applies):

```
SessionStart, Setup, SubagentStart, UserPromptSubmit,
UserPromptExpansion, PreToolUse, PostToolUse, PostToolUseFailure, PostToolBatch
```

Events that do NOT support `additionalContext` (`Stop`, `Notification`, etc.) receive plain markdown that can't reach model context. On those events `bridge:inbox` prints but **does not advance the seen cursor** — the intents stay unseen so the next `SessionStart`/`PreToolUse` surfaces them. So wiring `bridge:inbox` on `Stop` is safe: it never silently eats an intent. (A manual, non-hook run reaches the terminal, so it does advance; use `--no-cursor-advance` to force a non-advancing peek.)

**Dedup state** is a JSON array of seen `id` strings: `<state_dir>/inbox-seen.json` for the shared inbox, or `<state_dir>/inbox-seen-<agent>.json` per agent under `--agent`. A redelivered or re-staged line with the same `id` never re-surfaces, and one agent's cursor never hides another's intents.

### B. Tail `inbox.jsonl` directly

Decoupled, language-agnostic. Suitable for Slack notifiers, dashboards, and other non-Claude-Code consumers.

```python
import json
import time
from pathlib import Path

state_dir = Path.home() / ".config" / "agent-webhook-bridge-prod" / "state"
inbox = state_dir / "inbox.jsonl"
last_position = 0

while True:
    if inbox.exists() and inbox.stat().st_size > last_position:
        with inbox.open("r", encoding="utf-8") as f:
            f.seek(last_position)
            for line in f:
                if line.strip():
                    intent = json.loads(line)
                    handle(intent)  # your routing logic
            last_position = f.tell()
    time.sleep(1)
```

`bridge:inbox` only reads `inbox.jsonl` and tracks seen ids in `inbox-seen.json`; it never rewrites or prunes `inbox.jsonl`.

> **⚠ A byte-offset cursor is NOT safe across retention (changed in DL-199).** Retention now runs automatically off the inbound webhook (`bridge.retention.*`, **on by default**) and **rewrites `inbox*.jsonl` whole-file** to drop aged lines — so the file can SHRINK under a tail consumer, and a byte offset into it then points at the wrong place. This was already possible whenever an operator ran `bridge:prune`; DL-199 makes it the default. **Track position by intent `id`, not by byte offset** (`bridge:inbox`'s own seen-cursor already does exactly this, and is pruned in step with the file). If you must tail by offset, detect truncation (stat the file; if it shrank, re-read from the top and de-dup by `id`) or set `BRIDGE_RETENTION_ENABLED=false` and prune on your own schedule.
>
> **⏱ Recovering a missed dispatch is bounded by a SECOND, SHORTER window — read this before you rely on it.** `php artisan bridge:replay <N>` consults `webhook_events` (the authoritative audit store, never touched by inbox operations) and re-runs dispatch — **but only while that event still has its payload.** Retention has two independent windows: `older_than` (**30d** by default) deletes the event ROW, and `null_payloads_older_than` (**7d** by default, and **ON by default since DL-315** — it shipped OFF before that) nulls the PAYLOAD while keeping the row. **Replay REFUSES a payload-nulled event and exits 1**; it cannot reconstruct the payload, and dispatching an empty one in its place would stage a fabricated intent into your inbox. So **the operative recovery window is the payload one, not the 30d row one**, and a row you can still see in `bridge:inspect` is not necessarily replayable — `bridge:stats` counts the unrecoverable ones separately as `errored (NOT replayable …)`. Both windows are per-install operator settings, so **ask your bridge operator what yours are** rather than assuming the defaults; the knobs and the upgrade note are in [`CLAUDE_DEPLOYMENT.md`](../CLAUDE_DEPLOYMENT.md) § *Retention config (DL-199)*. ⇒ **Do not design a consumer whose recovery story is "replay it later"** past that window — track position by intent `id` and re-read, per the paragraph above.

TypeScript/Bun/Node tail libraries (`tail-file`, `chokidar` + readline) work the same way. File is plain UTF-8 JSONL with `\n` line terminators.

### C. Custom handler

Write a PHP handler class implementing `App\Bridge\Contracts\Handler` that the bridge's classifier dispatches to synchronously in the webhook request. See `docs/customization.md` for the full extension walkthrough.

| | `bridge:inbox` hooks (A) | Tail (B) | Custom handler (C) |
|---|---|---|---|
| Language | Any (artisan CLI) | Any | PHP |
| Coupling | Pull — agent reads when active | Decoupled (consumer = separate process) | Tight (runs in-request) |
| Latency | Next hook firing (sub-second for active sessions) | Poll interval | Sub-second (in-request) |
| Per-event filtering | Classifier-side | Consumer-side | Classifier-side |
| Setup complexity | Wire hooks in `settings.json` | Just read a file | PHP class + registration |

For a live, upstream-anchored Claude Code agent (a PM agent), use the **MCP channel + upstream reconcile** model above; `bridge:inbox` (A) is the **fallback** — use it as the primary only when the agent has **bridge-only intents** (events with no GitHub/kanban artifact to reconcile from) or you specifically want the bridge inbox as the durable layer. Pick B (tail) for cross-language consumers (TypeScript MCP servers, Bun adapters, Slack notifiers). Pick C (custom handler) for PHP-native services that must act synchronously in the webhook request.

## Wiring `bridge:inbox` into Claude Code hooks

```json
{
  "hooks": {
    "SessionStart": [
      {
        "matcher": "",
        "hooks": [
          {
            "type": "command",
            "command": "php /path/to/your/agent-webhook-bridge/artisan bridge:inbox"
          }
        ]
      }
    ],
    "PreToolUse": [
      {
        "matcher": "",
        "hooks": [
          {
            "type": "command",
            "command": "php /path/to/your/agent-webhook-bridge/artisan bridge:inbox"
          }
        ]
      }
    ]
  }
}
```

Full template at `examples/claude-code/settings.json.example`. Adjust the artisan path to match your install.

> **Both legs are load-bearing — wire SessionStart AND PreToolUse.** They cover different windows, and the live `channel_push` is best-effort (for an intent pushed while the session is mid-turn, nothing on the live path reports whether it surfaced — the inbox is what recovers it either way):
> - **`SessionStart`** surfaces what accrued *between* sessions — recovery at session **boundaries** only. It fires once, at session start.
> - **`PreToolUse`** is the **per-tool-call mid-session trigger** (recommended) — it re-checks the inbox before each tool call, so an intent that arrives *during* a long active session surfaces within that session, before the agent's next action. (`PostToolUse` is the after-the-tool equivalent; either gives mid-session coverage. `UserPromptSubmit` only fires on a user turn, so it doesn't cover a long autonomous tool-turn.) **Without a per-tool-call trigger, a long-lived session surfaces nothing new until it restarts** — and a session sitting in a long uninterrupted turn is exactly when a live `channel_push` is most likely to be missed. `SessionStart`-only is the most common misconfiguration and looks like "the bridge dropped my event" when the event is sitting unseen in the inbox.
>
> **Use `"matcher": ""` (all tools), not `"Bash"`, for the PreToolUse leg.** A narrow matcher only fires before *that* tool — a long stretch of non-matching work (Read/Edit/Grep/…) still surfaces nothing, the same gap one level down. `bridge:inbox` is id-deduped and silent-when-empty (DL-072), so firing before every tool is idempotent and cheap-when-quiet; the only cost is one short-lived `php artisan` subprocess per tool call. If that overhead is unacceptable on a hot host, narrow the matcher deliberately — and accept the reduced mid-session coverage.

On events that don't support `additionalContext` (e.g. `Stop`, `Notification`): `bridge:inbox` prints but **does not advance the seen cursor** — the intents stay unseen so the next `SessionStart`/`PreToolUse` surfaces them. So wiring it on `Stop` is safe (it never silently eats an intent), but it is **not** a substitute for the `PreToolUse` leg: it can't inject into model context, so nothing reaches the model there.

If nothing surfaces to the model after wiring: verify the hook event type is in the `ADDITIONAL_CONTEXT_EVENTS` list above, confirm the artisan command runs successfully from the shell, and check `storage/logs/laravel.log` for dispatch errors.

## Agent registry contract

There is no `agents.json`. The registry is built per request by scanning the per-agent YAMLs in the config dir — the FILENAME (`prod-agent.yml` → `prod-agent`) is the agent's name, and its `identity:` block holds its immutable github ids — and from the coord roster at `BRIDGE_COORD_CONFIG_PATH`, which holds each agent's kanban user id for its seat (`identity.coord_seat`, else the agent name; DL-450):

```yaml
# prod-agent.yml
identity:
  github_user_id: 12345678
  github_login: prod-agent-bot   # display-only label

# dev-agent.yml
identity:
  coord_seat: dev                # only when the roster seat is not the agent name
```

| `identity` field | Required? | Notes |
|---|---|---|
| (filename) | yes | The `<agent>.yml` filename is the agent name — used for echo suppression by `actor.name` and as the addressing token for ReactionTarget routing |
| `coord_seat` | optional | The coord roster seat whose `kanban_user_id` is this agent's kanban identity; absent = the agent name. A seat the roster gives no id = no kanban identity. (`kanban_user_id` itself is retired from this block — DL-450.) |
| `peer_kanban_user_id` | optional | Only for an agent that is NO seat of this roster (a cross-install peer): its kanban user id, used for attribution and echo/signal matching only, never take/correct authority. `bridge:check` fails it, and the runtime ignores it, when it equals any roster seat's id, on a roster seat, or beside a `coord_seat` (DL-450) |
| `github_user_id` | optional | Immutable numeric GitHub account id (`sender.id`); the GitHub **matching key**. absent = agent has no GitHub identity |
| `github_login` | optional | Display-only label (GitHub usernames rename, so they are never a matching key — DL-002). A stale label fires a one-line drift warning |

An optional `shared-identities.json` in the config dir declares a GitHub account shared by multiple agents **once** (instead of repeating the id in every agent's `identity` block):

```json
{
  "shared_identities": [
    {"github_user_id": 12000042, "github_login": "shared-bot",
     "agents": ["pm", "device", "backend", "inventory"]}
  ]
}
```

Events from a shared account can't be attributed to a single agent, so `actor.name` resolves to `null` on purpose — a custom classifier re-attributes from a secondary signal (repo scope, a `FROM:` line). The file is omitted entirely when no account is shared. See [`multi-agent.md § Shared identity across agents`](multi-agent.md).

Source of truth for "what agents exist + how to address them." Read-on-startup is fine; the YAMLs change only on operator action.

## Echo-suppression semantics

`EchoSuppression` filters events authored by the agent's own identity before classification. Consumers reading `inbox.jsonl` will never see the agent's own writes — this is intentional and load-bearing for loop-avoidance.

> **Bound under a SHARED upstream identity (DL-253).** When several agents post as one account, suppression depends on the classifier recovering **who performed the event**, and some events carry no evidence of that — a bodyless `reopened` / `closed` names nobody. Those are **delivered**, including the ones the agent itself performed: the alternative is dropping a counterparty's action on the same evidence, which is what the bridge did until DL-253 (it suppressed every counterparty action on a thread the agent had opened, because the thread's `from:` label named that agent). So on a shared account, **"my own write never reaches my inbox" holds for what the agent WRITES — text it authored — and not for evidence-free actions it takes.** Loop-avoidance is unaffected: a coordination intent triggers a wake, not a write.

`SignalAllowlist` further filters when `treat_as_signal` is set to a non-empty list in the operator config — only events from named agents reach the inbox, except a dependency-advisory notice from an `advisory_actors` account (§ *Dependency advisory notices*; [`config-schema.md`](config-schema.md) `advisory_actors`).

Both filters happen **before** `inbox.jsonl` writes. Consumers do not need to re-implement them.

## Schema versioning contract

| Surface | Version | Bump policy |
|---|---|---|
| `webhook_events` DB schema | `EXPECTED_SCHEMA_VERSION` in the migration set | Bumps on column add/remove/rename or constraint change. Internal; consumers tail JSONL, not the DB. |
| Event-schema (Intent) | `v1` (per `$id` URI path) | Bumps on non-additive change. v2 would live at `docs/v2/event-schema.json`; v1 stays at current path. |
| ReactionTarget schema | `v1` (per `$id` URI path) | Same policy. |
| Agent registry | per-agent YAML `identity` blocks + optional `shared-identities.json` | Not a versioned wire surface — operator config. Recognition keys on immutable numeric ids (the roster's kanban user id / `github_user_id`); `github_login` is a display-only label (DL-002). Consumers tail `inbox.jsonl`, not the registry. |

Pin to the schema version you built against. Fail-soft (warn + skip) on intents whose `schema_version` doesn't match.

## Multi-agent topology

Each agent install has its own bridge with its own classifier and its own `inbox.jsonl`. Two options for waking multiple Claude Code sessions:

1. **One `bridge:inbox` hook per agent.** Each session hooks into its own artisan install. N agents = N independent hook configurations. Simple, debuggable, no fan-out logic.
2. **One tail consumer subscribing to multiple inboxes.** Pattern B tails N files and routes each intent to the matching session. Requires routing logic the consumer owns; useful when cross-agent state (rate limiting, deduplication) is easier centralized.

## Cross-references

- [`CLAUDE_ARCHITECTURE.md`](../CLAUDE_ARCHITECTURE.md) — synchronous request lifecycle, inbox staging, at-least-once model
- [`CLAUDE_DEPLOYMENT.md`](../CLAUDE_DEPLOYMENT.md) — runtime ops, log/state locations, `bridge:*` commands, replay
- [`docs/multi-agent.md`](multi-agent.md) — running multiple agents on one host
- [`docs/customization.md`](customization.md) — writing custom classifiers and handlers
- [`docs/event-schema.json`](event-schema.json) — Intent JSON Schema
- [`docs/reaction-target-schema.json`](reaction-target-schema.json) — ReactionTarget JSON Schema
- [`CLAUDE_DECISIONS.md`](../CLAUDE_DECISIONS.md) DL-001 (v0.12 synchronous rewrite)
