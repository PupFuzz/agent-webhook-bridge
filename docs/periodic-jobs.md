# Periodic jobs

> **⛔ Read this section before you add a job. It is the point of the document.**
>
> **A periodic job is the LAST RESORT in this design.** The bridge's first answer to *"this
> needs to happen regularly"* is the **after-response event gate**, and that is not a style
> preference — it is DL-199's symmetry argument: the thing that CREATES the work is usually
> the thing that can EVALUATE the gate. `webhook_events` grows only when a webhook arrives,
> and the retention gate is evaluated when a webhook arrives, so a silent install accrues
> nothing and needs no prune. No clock required, no crontab line, nothing to die quietly.
>
> Before reaching for a job, answer these in order and stop at the first **yes**:
>
> 1. **Is the work created by an event this bridge already receives?** Then gate it on that
>    arrival, after the response, bounded — the shape `App\Bridge\Retention\RetentionGate`
>    and `App\Bridge\Standup\StandupGate` already use. No job.
> 2. **Can the consumer ask for it when it needs it?** A seat's session-start hook, a
>    `bridge:*` command in a runbook, a check leg at preflight. A pull at the moment of use
>    beats a push on a timer nobody is watching. No job.
> 3. **Can the work be done at the moment it becomes necessary,** by whatever made it
>    necessary? Cleaning up after yourself is not periodic work. No job.
> 4. **Only if none of those hold:** the work has no creating event on this install and no
>    consumer that can ask — a watch on something the bridge does not receive, or work that
>    must happen on an install receiving no traffic at all. That is a job, and the sentence
>    you just wrote answering *"why not 1, 2 or 3?"* is the `justification` the registry
>    requires at insert.
>
> The registry **refuses an instance with no justification**. ⛔ **That is a required
> DOCUMENTATION SLOT, not a gate, and the difference matters when you read a stored row
> back.** Nobody is consulted, insertion stays programmatic and happens at runtime, and
> **nothing judges the answer**: the refusal is a 20-character length floor, so it stops an
> empty string, a dash and an `n/a` — and stops nothing else. A fluent sentence that is wrong,
> or a constant supplied by a generic caller, passes it. So a justification on a row means
> *somebody wrote a reason*, **never** *something checked the reason*. It costs one sentence,
> and it exists because the alternative is a periodic population nobody can audit for *why*,
> only for *what*.

---

## What this is

One **external tick** drives a registry of jobs that are **data**, not frozen config. Any
code path may insert or remove a job instance **at runtime**; the crontab line never
changes. `bridge:jobs` enumerates the entire periodic population of the install on demand —
which no sweep across N crontabs on N accounts could give you.

| | |
|---|---|
| **Registry** | `scheduled_jobs` — one row per job INSTANCE |
| **Runtime API** | `App\Bridge\Scheduling\JobRegistry` (`insert`, `remove`, `setEnabled`, `all`) |
| **Instance shape** | `{name, handler, interval, owner, docs-ref, justification, enabled, payload}` |
| **Handler contract** | `App\Bridge\Scheduling\JobHandler` — `name()`, `capability()`, `run()` |
| **Scheduler** | `App\Bridge\Scheduling\JobScheduler` — one bounded, non-blocking pass |
| **Ingress A (default)** | `App\Bridge\Scheduling\JobSchedulerGate` — after-response, off the inbound webhook |
| **Ingress B (opt-in)** | `php artisan bridge:tick` — one crontab line, **per install** (never per agent) |
| **Enumeration / edit** | `php artisan bridge:jobs [--json] [--assert-tick]` |
| **Preflight leg** | `bridge:check` → `jobs.posture` |

## Two ingresses, and why both exist

The registry runs from **either** ingress, and they are additive:

- **The event gate** is DL-199's shape, and it is the default on every install. It needs no
  crontab line, no daemon and no operator action. **An install that adopts nothing from this
  document keeps behaving exactly as it does today.**
- **The tick** is one crontab line, and it is **opt-in per install**. It buys exactly one
  thing the event gate cannot: periodic work on an install receiving **no webhooks**. DL-306
  wrote that dead end down against itself — *"the pass fires on the first inbound webhook
  AFTER the interval lapses, so an install receiving nothing pushes nothing"* — and no
  arrival-gated mechanism can close it, because the gate's clock **is** the traffic.

So they cover different blind spots: **the gate covers the busy install, the tick covers the
silent one.** Neither replaces the other, and shipping only the tick would have made a
crontab line a hard dependency of running the bridge.

Both ingresses share ONE pass, with DL-199's four properties intact — **after-response**
(job execution is never on a client-visible path), **bounded** (`jobs.max_per_pass`,
oldest-due first), **non-blocking `Cache::lock`** (a blocking lock is forbidden: it would
queue concurrent receives behind a job, the DL-001 latency regression), and **never throws
past the pass**.

## Adopting the tick

⭐ **It is ONE line PER BRIDGE INSTALL, never one per agent.** The registry (`scheduled_jobs`)
has no agent column, the last-tick record and the scheduler's lock and interval markers carry no
agent segment, and `BRIDGE_JOBS_TICK_EXPECTED_EVERY` is one install-level value. So onboarding a
second agent on this install needs **no second line** — and a second line would buy nothing: it
loses the non-blocking pass lock or falls inside the shared `min_pass_interval` and skips, while
costing a second log file to keep alive.

⭐ **You do not have to transcribe the template below.** `php artisan bridge:provision-tools`
prints this line for **THIS install**, with its own absolute interpreter and its own paths
already filled in — and stops printing it the moment the install has adopted a tick, so it never
becomes a step that reappears for every agent (DL-361). This section is the template for a
reader who has no install in front of them, and the owner of the explanation.

The template, under **the seat-owner account, never root**:

```cron
0,10,20,30,40,50 * * * * cd /path/to/bridge && /path/to/php /path/to/bridge/artisan bridge:tick > /path/to/bridge/storage/logs/tick.log 2>&1
```

⛔ **The interpreter is ABSOLUTE, and that is not a style choice.** `cron` runs with a minimal
`PATH` that is nothing like an interactive shell's, so a bare `php` is an **assumption** about
the crontab account's environment written as if it were a fact — and a line that cannot find its
interpreter fails in exactly the silent way this whole subsystem exists to report. The emitted
line names the interpreter the emitting process is itself running under (`PHP_BINARY`), which is
the one answer a program here can *establish* rather than infer; ⚠ that is evidence about this
box, not a guarantee about what the crontab account can execute. A hand-written line must supply
the path itself. (For the same reason the crontab in [`writeback.md`](writeback.md) § *Running
reconcile unattended* names an absolute `php`.)

⚑ **`>`, not `>>` — the file holds the LAST tick only, so nothing has to rotate it.** An
appended `tick.log` grows without bound: six lines an hour, forever, with no logrotate stanza
anywhere in this repo and nothing that tails it. The durable account of what the registry
actually did is the **row** (`bridge:jobs`) — *"a log line is not, because nobody tails it"* is
DL-012's own finding — plus the app log and the exit code. ⚠ Want the history instead? Use `>>`
and rotate it yourself; under `>` a fault that reaches this file is gone at the next tick.

Then **declare the interval you used**, in seconds, so a dead crontab line goes loud:

```dotenv
BRIDGE_JOBS_TICK_EXPECTED_EVERY=600
```

⚠ On an install running `php artisan config:cache`, a `.env` edit is **inert** until the
cache is rebuilt. See `CLAUDE_DEPLOYMENT.md`.

Then **wire something that asserts it** — `php artisan bridge:jobs --assert-tick`, from a
session-start hook or any periodic runbook step. A declared horizon nothing reads is a dead
alarm that looks like coverage; `bridge:check` warns until something has asked (see *A declared
horizon with nobody reading it* below).

That is the whole adoption. You never add a second crontab line: everything else is a row in
the registry.

**What the crontab line's exit code means.** `bridge:tick` exits **0** whenever the pass ran
— including when jobs inside it FAILED or were REFUSED, which are recorded on their own rows
and reported by `bridge:jobs` / `bridge:check` — and also on an ORDINARY skip: another pass
holds the lock, the shared minimum interval has not elapsed, or the registry is switched off.
It exits **non-zero only when the pass could not run because something is broken**: an
unreachable database, an unusable cache backend, or a `BRIDGE_JOBS_*` cadence this install
cannot act on. A line that reddened on ordinary skips would mail its operator on most runs of
a busy install, and the mail that would have carried a real fault gets filtered within a week.
⚑ The tick is **stamped before the pass either way**, so a fault does not also read as a dead
clock — those are two different alarms.

⛔ **A DEAD CACHE BACKEND IS A REPORTED FAULT, NOT A STACK TRACE**, and it only became one
when the pass's fault-recording moved behind `App\Bridge\Support\FaultMarker`. The catch arm
recorded the fault by WRITING TO THE CACHE, so when the cache was the fault the arm re-raised
its own exception: `bridge:tick` died at the tick stamp with a trace and exit 1 *by accident*
— no summary line, no log line, no marker — and the event ingress ended every delivery with
an unhandled fatal in the FPM worker. The fault is now **logged first** and the marker written
second and guarded, so what an operator sees on a dead cache store is the ordinary contract
above: one summary line, **a log line per failed leg**, exit 1. That is TWO log lines from one
`bridge:tick`, not one: the tick stamp and the pass fail separately and each records its own
(`the tick stamp could not be written…`, then `scheduled job pass failed`). ⚠ The
last-pass-failure marker (the one `bridge:check`'s `jobs.posture` leg reports) is the one
thing a dead cache CANNOT leave behind — the marker lives in the store that failed. Read the
log, not the marker, when the store is the suspect; and a tick whose stamp could not be
written reads as `unmeasured`, never as fresh.

⚠ **If BOTH recording legs are down at once — one unwritable `storage/` takes the log and the
`file` cache together — what still carries the fault is NOT the same for every caller.** The
TICK path is the one described above: the fault rides the pass RESULT, so the exit code says
so with neither log nor marker written. The two `void` after-response gates and the EVENT
ingress have no result to carry and are UNREPORTED in that case, deliberately. The per-caller
split is owned by `App\Bridge\Support\FaultMarker`'s class docblock — read it there rather
than inferring it from this section, which is about the tick.

## Death is the alarm

The tick becomes the single point of failure for every periodic job on an install that
adopted it, and the failure mode is **silence**. `bridge:prune` shipped at DL-012 and was
scheduled nowhere — three installs, ~45 days, zero prunes, and nothing anywhere said so. A
registry with better ergonomics and the same blind spot would be that defect with a nicer
listing.

So the bridge records the last tick it received, and the freshness verdict is measured
against **the operator's own declaration**, never a fleet-wide constant — only this install
knows what its crontab line says.

| state | means |
|---|---|
| `unmeasured` | **No tick has ever been recorded.** The ordinary reading on an install that has not adopted the tick — and the honest reading when one that HAS adopted it has never been seen. It means *nothing measured*, **never** *dead*. |
| `undeclared` | A tick was recorded, but this install declared no expected interval. An age is known; **no verdict is claimed**, because inventing a default constant to produce one is exactly what this design refuses. |
| `fresh` | A horizon was declared and the last tick is inside it, plus a jitter grace of one extra interval and a fixed allowance on top. **The `stale` message prints the grace and the resulting threshold in seconds** — `App\Bridge\Scheduling\TickPosture::graceS()` owns both, and the verdict is computed from that same derivation. |
| `stale` | A horizon was declared and the last tick **blew it**. Evidence on any install, with no tuning, because the install set the number itself. |

Assert it from a session-start hook:

```bash
php artisan bridge:jobs --assert-tick     # exit 1 only when a DECLARED tick is not fresh
php artisan bridge:jobs --json            # the same facts, with the inputs beside the verdict
```

⛔ **Only a declared horizon can fail an assertion.** An install that never adopted the tick
is not failing by not ticking, so this can never be adopted by accident.

### A declared horizon with nobody reading it

⛔ **Declaring the horizon is half the alarm. The other half is that something ASKS.** An
install can set `BRIDGE_JOBS_TICK_EXPECTED_EVERY`, wire no consumer of `--assert-tick`
anywhere, and every state above still resolves perfectly — for nobody. That is
indistinguishable from having declared no horizon at all, and **worse than it**, because the
declaration reads as coverage to whoever audits the config: the operator believes the clock is
watched.

So `--assert-tick` **records that it was run**, and `bridge:check`'s `jobs.posture` leg reports
whether it ever was:

| what the leg says | when |
|---|---|
| `warn` — *this install DECLARES a tick every Ns and NOTHING HAS EVER ASSERTED IT* | A horizon is declared and the bridge holds no record of `--assert-tick` running here. |
| `ok` — *the tick horizon has a reader … last ran Ns ago* | A horizon is declared and the assert has run. **The age is reported and no verdict is claimed on it** — nothing declares how often your hook should fire, and inventing a cadence at this end would be the fleet-wide constant the horizon itself refuses. |
| *(nothing)* | No horizon is declared. Declaring nothing is not a defect, and an install that never adopted the tick is never told to wire a hook for it. |

⚑ **Never invoked and invoked-long-ago are different states and are reported differently**, so
the record does not expire: a TTL would silently turn *asserted last month* into *nothing has
ever asked*. ⚠ A cleared or unreadable cache store reads as **no record** and therefore warns —
loud in the direction that matters, and it never reads as watched when it is not. ⛔
`bridge:check` reads this and deliberately never writes it: a preflight that stamped the record
would extinguish its own warn on the first run with nothing wired.

## Governance: handlers are the surface, instances are free

- **A job entry may only reference a handler that EXISTS in bridge code.** What a job *can
  do* is therefore fixed at **code-review time**. A row naming a handler this build does not
  have is a **LOUD refusal** — at insert, and again at run — never a silent skip: the
  instance records `refused` with the reason, the scheduler logs at error, and
  `bridge:check` fails on it.
- **Board/state-mutating handlers ship ARMED, and each has a kill switch.** A handler
  declares `JobCapability::MutatesState` or `JobCapability::ReadAndAlert`; the declaration is
  structural, not a comment. Since card#10918 / DL-441 a `mutates_state` handler is **armed by
  default** — DL-325 shipped it inert until an operator named it in `BRIDGE_JOBS_ARMED_MUTATORS`,
  and the operator reversed that (2026-09-29): new functionality ships on, and missing setup is
  loud. Naming a handler in `BRIDGE_JOBS_DISARMED_MUTATORS` switches it off: it is then refused at
  insert and at run, loudly (`bridge:check` fails on the refused instance), never skipped in
  silence. `owed_write_retry` also keeps its own `BRIDGE_OWED_WRITE_RETRY_DISABLED` (DL-440).
  `JobHandlerRegistry` is the one place either switch is read. Read-and-alert handlers
  (staleness checks, wakes, watches, cleanups) are never disarmed that way — disable their
  instance. `bridge:check` warns on a `BRIDGE_JOBS_DISARMED_MUTATORS` entry that names no
  state-mutating handler (it switches nothing off), and on a still-set `BRIDGE_JOBS_ARMED_MUTATORS`
  (it arms nothing now).
- **Instances are free.** Inserting or removing an instance of an already-reviewed handler
  is ungated, programmatic and runtime. The only thing an inserter owes is the
  `justification` sentence — **a required documentation slot, not an approval and not a
  filter**: its length floor refuses an empty answer and judges nothing about the answer it
  accepts.

⚠ What the capability declaration does NOT establish: it records what the author *claims*.
A handler that writes to a board while declaring `ReadAndAlert` is mis-declared, and nothing
detects that. Its job is to make the claim reviewable and to give the operator a per-handler
kill switch — not to sandbox the handler.

## Inserting a job from code

```php
use App\Bridge\Scheduling\JobRegistry;
use App\Bridge\Scheduling\JobSpec;

app(JobRegistry::class)->insert(new JobSpec(
    name: 'coord-thread-watch',
    handler: 'my_watch_handler',
    intervalS: 900,
    owner: 'pm-agent',
    docsRef: 'docs/periodic-jobs.md#coord-thread-watch',
    justification: 'the watched threads live in a repo this install receives no webhooks from, so there is no arrival to gate on',
));
```

`insert` is an **upsert by name** — a caller that re-declares its job on every boot
converges on one row. It **throws** `JobSpecException` rather than returning false: a
program that ignores a boolean ends up believing it scheduled something it did not.
⚠ **Re-declaring with a NEW `interval_s` does not re-date the pending run**: `next_due_at`
was written by the last pass from the OLD interval and is left alone, so the new cadence
starts from the next time the job actually runs — shortening an interval does not pull the
pending run forward, and lengthening one does not push it back.

Or by hand:

```bash
php artisan bridge:jobs add coord-thread-watch \
  --handler=my_watch_handler --interval=900 --owner=pm-agent \
  --docs-ref='docs/periodic-jobs.md#coord-thread-watch' \
  --justification='no arrival to gate on: the watched repo does not deliver here'

php artisan bridge:jobs                 # the whole periodic population, justifications included
php artisan bridge:jobs disable coord-thread-watch
php artisan bridge:jobs remove coord-thread-watch
php artisan bridge:jobs run             # one pass now
```

## Writing a handler

```php
final class MyWatchJob implements JobHandler
{
    public function name(): string { return 'my_watch_handler'; }

    public function capability(): JobCapability { return JobCapability::ReadAndAlert; }

    public function run(JobContext $ctx): JobOutcome
    {
        // BOUNDED. On the event ingress this runs inside an FPM worker after the
        // response; an unbounded pass holds a worker. Do a chunk, return, continue
        // next pass — the same rule DL-199's retention batch follows.
        return JobOutcome::ok('checked 12 threads, 0 stale');
    }
}
```

`$ctx->lastRunAt` is the time of the run before this one, and `null` on the first run. A run
that failed or was refused counts.

Register it against the container singleton, from a service provider **both** the FPM worker
and the CLI process load (see `docs/customization.md`) — a handler wired anywhere else
exists on one ingress and is a loud refusal on the other:

```php
$this->app->afterResolving(
    App\Bridge\Scheduling\JobHandlerRegistry::class,
    fn ($registry) => $registry->register(new MyWatchJob),
);
```

Failure is a **throw**; the scheduler catches per job, records the exception on the
instance's own row (`last_status`, `last_error`, `consecutive_failures`), and neither the
webhook response nor the tick's exit code is affected. `bridge:jobs` prints it and
`bridge:check` warns at three consecutive failures.

⚑ **Your text is credential-scrubbed before it is stored (DL-344).** Both the exception
message and the `JobOutcome::ok()` summary go through `App\Bridge\Support\SecretScrubber`,
because this interface is a **system boundary**: a handler is operator or third-party code,
and what it says lands in a **durable** column and on two operator-facing commands. What is
removed is credential-shaped — a sensitive key's value, a `Bearer`/`Basic`/`token` scheme, a
vendor token prefix — plus the **userinfo, query and fragment of any URL** in the text, which
are credential-bearing by position whatever they are named. Scheme, host, port and path
survive, so `push to https://ops.example/hook?k=…` reads back as
`push to https://ops.example/hook?[REDACTED]`.

If your handler lets a Laravel HTTP client `RequestException` escape (a `->throw()` on a
non-2xx), what is stored is **not** its message: it is `HTTP request returned status code
<N>: <body>`, rebuilt from the FULL response body, redacted, and then cut to 500 characters
(card#9486). Laravel's own message is already cut at `RequestException::$truncateAt`, and a
credential split by that cut is a fragment no redactor can recognise. A body with control
characters is omitted and only the status is kept, as Laravel's message did.

⚠ **Two ways it removes MORE than you might expect, so your message stays diagnostic.** An
at-sign anywhere in a URL is read as the end of a userinfo, so `https://ops.example/@you/x`
reads back as `https://***@you/x` — the host and path go with it. And a redaction runs to the
next **whitespace**, so anything you append to a URL without a space goes with the query: a
comma-joined second URL disappears, and `(https://ops.example/x?k=…)` loses its closing
bracket. Put a space before anything you need to survive.

⛔ **Do not read this as a guarantee**: it is a filter over shapes, and a bare unkeyed secret
in your message is not reachable by it. Keep credentials out of your message text; this is a
backstop, not permission.

## Shipped handlers

| handler | capability | what it does |
|---|---|---|
| `standup_digest` | `read_and_alert` | Asks `App\Bridge\Standup\StandupGate::runPass()` — the PM digest (DL-306), on a wall clock instead of a delivery cadence. Both ingresses share the digest's own interval marker, so the digest is still pushed at most once per `BRIDGE_STANDUP_INTERVAL` however many things asked. The instance's `interval_s` is how often the scheduler **asks**; `BRIDGE_STANDUP_INTERVAL` is how often it **pushes**. |
| `idle_nudge` | `read_and_alert` | Pushes ONE live event at a seat that has sat idle past its horizon with work waiting — judged from the seat's own offer record where its YAML declares one (DL-424), otherwise from Mezzanine's fleet snapshot and the intents pushed at it since it went idle (DL-380). **On by default (DL-441); it runs once an instance is inserted**, and `bridge:check` names each piece of setup still missing — see [*The idle nudge*](#the-idle-nudge-idle_nudge) below. |
| `owed_write_watchdog` | `read_and_alert` | Gives up, with a named `writeback_owed_write_gave_up` alert, any durable writeback the bridge has owed longer than `OwedWriteQueue::MAX_AGE_S` (card#10849 / DL-440). **Its instance, `writeback-owed-writes-watchdog`, is declared by the bridge itself at every durable write, before the write's row is inserted** — nobody has to insert it, as with its neighbour below and `ci_await_sweep`. It reads and deletes rows of the bridge's own `writeback_owed_writes` table and alerts; it never calls kanban or GitHub. |
| `owed_write_retry` | `mutates_state` | **The first shipped state-mutating handler — armed by default like every mutator (card#10849 / DL-440, generalised by DL-441), and, unlike a custom one, its instance is declared by the bridge itself at every durable write, same as the watchdog above.** Drains every subject whose oldest owed write is due, through the same `OwedWriteQueue::drain()` a live delivery uses. Owed writes are already retried inline by the subject's next live event; this adds a retry for a subject that sees none. `BRIDGE_OWED_WRITE_RETRY_DISABLED=true` — or naming it in `BRIDGE_JOBS_DISARMED_MUTATORS` — is the kill switch (§ *Governance* above), and its instance is then never (re-)declared either. [`writeback.md`](writeback.md) § *Failure behaviour* has the rest. |
| `ci_await_sweep` | `read_and_alert` | The pass every `ci_await` relies on (card#11200 / DL-452): it reads up to `BRIDGE_CI_AWAIT_SWEEP_READS` unexpired, awaited heads whose oldest read is at least one interval old, oldest first, settling every await on a head it finds all terminal, jobs included (card#12072: each read that finds the run list settled — the one that settles the head, and each that finds a job still open — costs at least one more request per deciding run for its jobs: one per 100 jobs, plus a page-1 re-read for a run of more than 100, card#12088) — level-triggered, so no await depends on a delivery having arrived — then sends `ci_await_overdue` once per `ci_await` past its overdue deadline, and emits `ci_await_expired` once per `ci_await` past its expiry. One read per head however many seats await it, so at most `BRIDGE_CI_AWAIT_SWEEP_READS` × 3600 / its interval head reads per hour. **Its instance, `ci-await-sweep`, is declared by the bridge at every `ci_await` registration**, so an install whose seats never register an await never grows it. It reads and deletes rows of the bridge's own `ci_awaits` table, reads GitHub and pushes to the awaiting seat; it never writes to kanban or GitHub. [`board-tools.md`](board-tools.md) § *`ci_await` and `ci_await_cancel`* has the rest. |

### The idle nudge (`idle_nudge`)

The watchdog DL-325 Decision 9 recorded as a binding contract and could not build for want of a
seat-state record — § *Staleness of things that are NOT the tick* below, applied to Mezzanine's
per-seat state (card#9422 / DL-380). **Why it is a job:** an idle seat makes no webhook traffic,
and neither record it is judged from — Mezzanine's snapshot, or the seat's own offer file — sends
this bridge any, so step 4 of the decision order is the only one that holds.

**Two sources, one verdict per agent (DL-424).** An agent whose YAML declares
`idle_nudge.seat_record` is **seat-record-sourced**: it is judged from the offer record its own coord
`Stop` hook writes at every turn end (rt#562), and nothing about Mezzanine or `route_intents` applies
to it. Every other agent is **Mezzanine-sourced** and judged as below. Mezzanine is read only when a
Mezzanine-sourced agent sets `channel.route_intents: true` — no other one can be judged from it.

**Setting it up** — it is ENABLED by default (card#10918 / DL-441), and until each of these is
done `bridge:check`'s `idle_nudge.posture` leg `warn`s, naming what is missing;
`BRIDGE_IDLE_NUDGE_ENABLED=false` declines the nudge instead:

1. The `BRIDGE_IDLE_NUDGE_*` Mezzanine keys bind only while some agent needs Mezzanine
   ([`config-schema.md`](config-schema.md) § 1 owns them, including when
   `BRIDGE_IDLE_NUDGE_INSTALL` is not needed). Unset, on the default install that never wrote
   `BRIDGE_IDLE_NUDGE_ENABLED` at all, they are a `warn` naming every one; unset under an EXPLICIT
   `BRIDGE_IDLE_NUDGE_ENABLED` in any enabling spelling (`true`, `1`, `yes`, `on`) — an operator who
   already opted in — or SET but invalid, either way, a `fail` (review rounds 1–2, card#10918).
2. Per seat-record agent: `idle_nudge.seat_record` in its YAML, plus `idle_nudge.seat_agent` where the
   seat's `$COORD_AGENT` is not the bridge agent name ([`config-schema.md`](config-schema.md)
   § 2 owns both keys and the `~` caveat). Per Mezzanine-sourced agent: `idle_nudge.seat_id`, its seat's
   id in Mezzanine (same section). Per Mezzanine install: place the `fleet_read` token in a
   `0600` file and point `BRIDGE_IDLE_NUDGE_TOKEN_PATH` at it — [`config-schema.md`](config-schema.md)
   § *Handling a secret VALUE* owns how.
3. Insert ONE instance; `bridge:check` prints the whole command while there is none, and fails on two:

   ```bash
   php artisan bridge:jobs add idle-nudge --handler=idle_nudge --interval=600 --owner='operator' \
     --docs-ref='docs/periodic-jobs.md' --justification='only a clock can notice an idle seat'
   ```

**A seat-record agent (DL-424, contract on rt#562).** It gets one `seat_idle_nudge` when its record
is a schema-v1 offer with work on it (`lanes` non-empty, a `prompt`) and the bridge's clock has
passed `turn_ended_at + horizon_s`. At most one notice per `(agent, session_id, turn_ended_at)` — a
later turn end re-arms it — and at least the record's own `cooldown_s` between two notices to the
agent. `lanes: []` sends nothing; `lanes: null` (the seat's census could not measure), and every way
of not reading a v1 offer written for THIS agent (each its own verdict in `AgentVerdict::UNMEASURED`),
are **unmeasured** and send nothing. The
event's `summary` is the record's `prompt`, verbatim. ⚠ **`turn_ended_at` is on the seat's clock
and "now" on the bridge host's**: across two hosts the horizon moves by their skew. ⚠ The record is
overwritten only at the next turn END, so a turn that starts after an offer and runs past `horizon_s`
can get one notice while it works — rt#562's *Known limits* owns that and the others.

**A Mezzanine-sourced agent (DL-380)** — the rest of this section, up to *Where the rules live*.

**Which seat is the agent's (DL-513).** The one with the `idle_nudge.seat_id` its YAML declares, in
whatever room Mezzanine serves it, `unassigned` included; with no `seat_id`, the one declaring the
agent's name in any room. The room is reported (`payload.install_id`), never a filter. Of several
seats declaring the name, the one in the `BRIDGE_IDLE_NUDGE_INSTALL` room is taken. An agent whose seat
is missing, whose name several seats declare without exactly one of them in that room, or whose seat is
shared with another agent here is not nudged, and `bridge:check` names it. So is an agent with neither a
`seat_id` nor a configured room, and only that agent (DL-514). Seats no agent here declares are
counted and never acted on.

**What it acts on.** Only an agent whose YAML sets `channel.route_intents: true` is measurable:
that is the operator's declared intent that the agent be woken for its intents, and a nudge is a
second attempt at a wake already asked for. On any other agent most intents were deliberately
inbox-only, and nudging on them would turn that choice into a delayed wake. Pending work is an
unseen inbox line staged after the seat's current `idle_since` and last PUSHED longer ago than the
wake grace plus the seat's own fold lag. The push time is `agent_dispatches.push_attempted_at`,
stamped by the receiver on the database's clock, because a redelivered or replayed line keeps its
original `ts` while being pushed again now; a line whose dispatch never completed was never pushed and
keeps its `ts`. A line the bridge wrote itself (the `ci_*` events) has no dispatch: its `authored_push`
key says whether it was pushed, and its `ts` is that push's time. One staged without a push is not
pending work. Any other line whose push time cannot be read makes the agent unmeasured. ⚠ **This needs `php artisan migrate`**, and the stamp is written only while the nudge is
enabled: a completed delivery with no stamp (from before either) makes that agent unmeasured until
the seat's idle period ends. The nudge is `channel_push` only (kind
`seat_idle_nudge`, [`consumer-guide.md`](consumer-guide.md) § *Bridge-authored intents*) and is sent
at most once per `(agent, idle_since)`. DL-380 lists what that definition of pending work misses —
among them a per-agent → shared inbox layout flip, and an old event replayed at an already-idle seat.

**Where the rules live, deliberately not restated here:** the verdict set and the join in
`App\Bridge\IdleNudge\IdleNudgeEvaluator` and `AgentVerdict`; which agent reads which source in
`IdleNudgeSources`; the offer record's field contract in `SeatRecordReader`; every unmeasured fleet
reason in `FleetSnapshotReader`; the dedupe record in `IdleNudgeState`. `bridge:check`'s
`idle_nudge.posture` leg reads the last pass's structured record and says why no nudge fired —
including an agent whose seat the snapshot did not hold, and, per seat-record agent, a record that was absent, unreadable or malformed, or that has not
changed for a whole horizon since its notice (`offer_stale`).

⚠ **A Mezzanine-sourced agent reads `unmeasured` until Mezzanine ships `protocol_agent_name`
(card#9375) and `idle_since` / `idle_nudge_after_s` (card#9418)** — `no_declaring_seat`, by design;
one that declares `idle_nudge.seat_id` needs only the second.
A seat-record agent does not wait on either. ⚠ A needed fleet read that does not measure — or
anything on the Mezzanine-sourced half that throws — makes only the Mezzanine-sourced agents
`fleet_unmeasured`: seat-record agents are judged before that half runs, and the pass still fails the
job row afterwards.
⚠ **One bridge per seat.** Two bridges declaring the same seat each nudge; nothing here can see the
other.

## Staleness of things that are NOT the tick

A watchdog job that judges some other record's freshness — a seat's state, a queue, a
mirror — inherits a rule this repository has already ruled on, and it is binding on any such
handler added here:

- **The threshold lives on the RECORD, not on the watchdog.** Age alone cannot separate
  *wedged* from *legitimately busy*: a seat mid-way through a long build is `working` and
  healthy at 40 minutes; a wedged seat is `working` and dead at 40 seconds. A single
  fleet-wide constant makes one of those two wrong on every install, and the tuning pressure
  lands on whoever gets paged. **A record's writer declares its own expected-next-boundary,
  and staleness is measured against that declaration.** A seat that blows its OWN declared
  horizon is evidence on any install, with no tuning.
- **No declared horizon ⇒ a conservative default AND a weaker verdict.** The output is
  `suspect`, never `wedged`, and the action must be a **NUDGE** — never anything
  destructive. A watchdog that acts destructively on an inferred state is worse than no
  watchdog.
- **An ABSENT record is UNMEASURED, not stale.** It is the third state and must be reported
  as such. Reading absence as death is how a watchdog fires on a seat that simply has not
  adopted the schema yet.
- **A fixed `interval_s` is meaningful only on records the scheduler itself emits** — it
  follows from the above: a cadence claim is meaningful exactly where a fixed cadence exists.

The tick's own freshness (above) is that rule applied to the one record this card ships: the
horizon is the operator's declaration, absence is `unmeasured`, and an undeclared install
gets an age and no verdict.

**Implemented for a seat's state by `idle_nudge` (DL-380).** The horizon is the seat record's own
`idle_nudge_after_s`; an ABSENT one takes the install default and the weaker `suspect` verdict,
and a present-but-malformed one is `unmeasured`, never `suspect`; an absent record, name or
`idle_since` is `unmeasured`; the only action is a nudge; and age is `server_time − idle_since`,
both on the record writer's clock. **For a seat's own offer record (DL-424)** the horizon is the
record's `horizon_s`, always declared by its writer, so there is no `suspect` arm; an absent or
malformed record is `unmeasured`; the only action is a nudge; and age is the bridge's clock minus
`turn_ended_at` — two clocks, stated where the handler is described above.

## Config

| key | default | what it does |
|---|---|---|
| `BRIDGE_JOBS_ENABLED` | `true` | The registry as a whole. With no rows it costs one indexed query per `min_pass_interval` on delivery. `false` registers no callback at all. |
| `BRIDGE_JOBS_MIN_PASS_INTERVAL` | `60` | Floor between passes, **shared by both ingresses** (the event gate is evaluated on every delivery). A 5/10/15-minute tick is never affected by it. ⚠ A value that is not a positive integer is **REFUSED, never clamped**: no pass runs on either ingress, `bridge:check`'s `jobs.posture` leg **fails**, and `bridge:tick` exits non-zero. (`sixty` reads as `0`; clamping it to 1 would have turned an intended 60-second floor into a pass per second, silently.) |
| `BRIDGE_JOBS_MAX_PER_PASS` | `3` | The bound. A backlog drains across passes; a pass is never unbounded. ⚠ Refused the same way outside `1…1000`. |
| `BRIDGE_JOBS_DISARMED_MUTATORS` | *(empty)* | Comma-separated `mutates_state` handler names this install has switched OFF — the per-handler kill switch (card#10918 / DL-441). Every state-mutating handler is armed unless named here. A disarmed handler's instance is refused at insert and at run. An entry naming no state-mutating handler in this build switches nothing off, and `bridge:check` warns on it. |
| `BRIDGE_OWED_WRITE_RETRY_DISABLED` | `false` | `owed_write_retry`'s own kill switch (card#10849 / DL-440): `true` disarms it exactly as naming it in `BRIDGE_JOBS_DISARMED_MUTATORS` does, and its instance is then never (re-)declared either. `bridge:jobs disable writeback-owed-writes-retry` stops an already-declared instance instead, independent of arming. |
| `BRIDGE_JOBS_ARMED_MUTATORS` | *(retired)* | DL-325's opt-in arming list. **It arms nothing since DL-441** — every state-mutating handler is armed by default — and `bridge:check` warns while it is set. Remove it. |
| `BRIDGE_JOBS_TICK_EXPECTED_EVERY` | *(unset)* | The tick adoption knob **and** the death-is-the-alarm horizon, in seconds. Unset ⇒ the tick was not adopted and its absence is never reported as a fault. ⚠ A value that is not a positive integer arms **nothing** and reads as unadopted — `bridge:check` warns on one, because that is the only place an operator who set it wrongly finds out. ⛔ Setting it is not the same as being watched: `bridge:check` also **warns while nothing has ever run `bridge:jobs --assert-tick` here**, because a horizon with no reader is a dead alarm that reads as coverage. |
