# Gotchas

Surprising behaviors and "looked like X but actually Y" notes. When you hit an unexpected error in the bridge, check here before assuming a regression.

Entries are added when a bug surfaces during development that took >5 minutes to root-cause. Pre-empting future-you from spending the same 5 minutes is worth one paragraph.

> **v0.12 note (DL-001):** v0.12 collapsed the 5-layer async pipeline (PHP receiver + Python consumer + cron drain + freeze/thaw payloads + SQLite queue) into a single synchronous Laravel 13 app. Pre-v0.12 gotchas about the Python consumer drain loop, `lib/db.py` connect dispatch, cursor float precision, `importlib` extension-less loading, and `freeze_payload` shape are historical — the code is gone.

---

## G-002 — MariaDB rejects ISO-8601 `T...Z` timestamps; SQLite-only tests don't catch it

**Symptom:** An operation succeeds against the SQLite in-memory test DB but fails against the live MariaDB install with a datetime value error, or a MariaDB-specific behavior difference surfaces only in CI.

**Cause:** MariaDB's `TIMESTAMP(3)` column accepts `YYYY-MM-DD HH:MM:SS.fff` (space separator, no UTC marker). SQLite stores timestamps as text and accepts ISO-8601. `phpunit.xml` defaults to `DB_CONNECTION=sqlite / DB_DATABASE=:memory:` so the full test suite passes locally even when a MariaDB-only bug exists. The CI `phpunit-mariadb` job (`.github/workflows/laravel-tests.yml`) overrides these via real environment variables and catches the divergence — but only after a push.

**Fix:** Run the MariaDB suite locally when touching any datetime or schema path — use the throwaway-container recipe owned by [`CLAUDE_TESTING.md`](CLAUDE_TESTING.md) § Running MariaDB tests locally. Never point `phpunit` at a live install's database: `RefreshDatabase` drops and re-migrates it, and an install's `.env` names that install's live DB (see [`CLAUDE_DEPLOYMENT.md`](CLAUDE_DEPLOYMENT.md) § Install layout; a drifted earlier revision of this block did exactly that — card#5913).

Laravel's Eloquent datetime serialization handles the format for model attributes, but raw `DB::statement` / `DB::insert` calls that hand-craft datetime strings must use `Y-m-d H:i:s.v` (space, milliseconds), not ISO-8601.

**Discovery:** Original Python-era bug (v0.11.x PR #5); the SQLite-vs-MariaDB test-vs-CI split persists in v0.12. CI job comment in `laravel-tests.yml` calls the divergence explicitly.

**Related:** `database/migrations/*` (`TIMESTAMP(3)` columns: `received_at`, `processed_at`), `.github/workflows/laravel-tests.yml` (`phpunit-mariadb` job), `phpunit.xml` (`DB_CONNECTION=sqlite` default).

---

## G-004 — `scope_id` segment-shape regex is load-bearing in two places; they must stay in sync

**Symptom:** A `scope_id` accepted at the receiver is rejected at provisioning (or vice versa), producing confusing 400s on valid-looking scope values.

**Cause:** The `scope_id` format validator (`app/Bridge/Validation/ScopeId.php`) enforces the segment-shape regex (`^[a-zA-Z0-9_-]+(\.[a-zA-Z0-9_-]+)*(/[a-zA-Z0-9_-]+(\.[a-zA-Z0-9_-]+)*)*$`) that rejects `..`, `//`, leading/trailing `/`. This is also the path-traversal defense: the scope becomes a filename component when loading the per-scope secret from disk (`SecretPath::for()`). If the provisioner's copy of the pattern ever drifts from the receiver's copy, provisioning can write a secret file the receiver will never load (because the receiver rejects the scope before even looking up the file).

**Fix:** `ScopeId::PATTERN` is the single source of truth for the PHP side. `ScopeId.php` docstring notes the pattern must stay character-for-character identical to the Python provisioner's `SCOPE_ID_PATTERN` (if that side is still active). Any regex change must update both halves.

**Discovery:** PR #8 senior-dev review (path-traversal variant; original G-001 regex-delimiter bug was a pre-cursor).

**Related:** `app/Bridge/Validation/ScopeId.php`, `app/Bridge/Support/SecretPath.php`, `app/Http/Middleware/VerifyHmacSignature.php`.

---

## G-007 — GitHub `events: ["*"]` wildcard is undocumented

**Symptom:** Bridge subscribes via the GitHub API with `events: ["*"]` and it works — for now.

**Cause:** GitHub's REST API documentation for "Create a repository webhook" doesn't list `"*"` as a valid value in `events`. The default (when omitted) is `["push"]`. The wildcard works in practice but isn't in the spec; GitHub could break it without notice.

**Fix:** The provisioner (`app/Bridge/Provision/KanbanProvisionClient.php` sends `event_filter` to the kanban-board API; GitHub webhooks are configured in repo settings rather than via the bridge's `bridge:provision` command, so operators must enumerate events explicitly in repo settings when GitHub subscriptions go live. `SubscriptionConfig` parses `event_filter` from the per-agent YAML and treats an empty list as "no filter" — do not leave it empty for GitHub scopes.

**Discovery:** PR #8 senior-dev review.

**Related:** `app/Bridge/Support/SubscriptionConfig.php` (`event_filter`), `app/Bridge/Provision/WebhookProvisioner.php`.

---

## G-008 — Filesystem collision when one scope is a prefix of another

**Latent flaw:** The on-disk secret-file path is derived from `scope_id` via `SecretPath::for()`. For scope `foo`, the path is `<secret_dir>/<provider>/webhook-secret-scope-foo`. For scope `foo/bar`, without encoding, the path would be `<secret_dir>/<provider>/webhook-secret-scope-foo/bar` — requiring `webhook-secret-scope-foo` to be both a file and a parent directory simultaneously. The second `mkdir` would fail, and the first file would block the nested scope.

**Fix:** `SecretPath::for()` URL-encodes `/` to `%2F` in the scope component:
```php
str_replace('/', '%2F', $scopeId)
```
Scope `foo` → `...-foo`; scope `foo/bar` → `...-foo%2Fbar`. Independent files, no collision.

**Related:** `app/Bridge/Support/SecretPath.php`, `app/Bridge/Validation/ScopeId.php`.

---

## ~~G-010~~ — Receiver test rig leaves a stale `receiver/config.php` if interrupted mid-test

**Resolved in the pre-v0.12 era (Tier 3c); the Python receiver is gone in v0.12.** Historical only.

---

## G-011 — HMAC must be computed over `getContent()`, not re-encoded request data

**Symptom:** HMAC verification passes in isolation but fails (or vice versa) when the body passes through `$request->json()` or `$request->all()` before the signature check. Manifests as a constant-time-compare mismatch producing `sig_mismatch` 401s on valid webhooks.

**Cause:** The HMAC is computed by the upstream (kanban-board / GitHub) over the **raw bytes** of the HTTP body. In Laravel, `$request->getContent()` returns those raw bytes. `$request->json()` decodes then re-encodes: key ordering, whitespace, and Unicode escaping can all differ from the original. `$request->all()` merges query string and parsed body — definitely not the raw body. Any re-encoding breaks the HMAC.

**Fix:** `VerifyHmacSignature.php` captures the body as `$body = $request->getContent()` and passes it both to `verifySignature()` and stashes it as `bridge.body` on the request for downstream use. The controller and adapters receive the raw body from `$request->attributes->get('bridge.body')`, not by re-reading the request. Never call `$request->getContent()` a second time downstream (it should still work because Laravel buffers it, but `bridge.body` is the canonical post-verification source).

**Related:** `app/Http/Middleware/VerifyHmacSignature.php` (`$body = $request->getContent()` in `handle()`; stashed there as `bridge.body`), `app/Bridge/Adapters/AbstractWebhookAdapter.php` `verifySignature()`.

---

## G-012 — `dedupCreate`: catch `UniqueConstraintViolationException`, then refetch — not re-insert

**Symptom:** Under concurrent redelivery of the same `delivery_id` (kanban-board retries fire while the first request is still in-flight), a naïve `firstOrCreate` or `updateOrCreate` can race: both requests check "exists?" → both see "no" → both attempt INSERT → one succeeds, one gets a unique-violation exception → the loser throws unhandled.

**Cause:** Laravel's `firstOrCreate()` is not atomic. It issues a SELECT then an INSERT. Between the two, a concurrent request can INSERT the same unique row — causing the second INSERT to raise `UniqueConstraintViolationException`. This is the standard INSERT-then-catch pattern for at-least-once dedup gates.

**Fix:** `DispatchService::dedupCreate()` does:
```php
try {
    return $class::create($create);
} catch (UniqueConstraintViolationException) {
    return $class::query()->where($find)->firstOrFail();
}
```
The unique key on `webhook_events.delivery_id` (and composite key on `agent_dispatches.(webhook_event_id, agent_name)`) makes this safe. The loser in the race refetches the winner's row and continues processing — idempotent.

**Do not** wrap this in a DB transaction: dispatch involves network I/O (channel_push, etc.) and a transaction rollback can't un-send a POST (DL-001).

**Related:** `app/Bridge/Dispatch/DispatchService.php` `dedupCreate()`, `database/migrations/..._create_webhook_events_table.php` (UNIQUE on `delivery_id`), `database/migrations/..._create_agent_dispatches_table.php`.

---

## G-013 — `phpunit.xml` sets `BRIDGE_INSTALL_SUFFIX=""` to neutralize the install-suffix crosstalk guard in tests

**Symptom:** Running the test suite from a deployed worktree (one with `BRIDGE_INSTALL_SUFFIX=-dev` or `-prod` in `.env`) fires the InstallGuard against the SQLite `:memory:` test DB, because the DB name `:memory:` doesn't contain `_dev` or `_prod`. Every test that triggers `DispatchService::dispatch()` or `bridge:check` fails with a DSN-safety error unrelated to the test's intent.

**Cause:** an ambient `BRIDGE_INSTALL_SUFFIX=-dev` reaches `config('bridge.install_suffix')`, and `InstallGuard::dsnCrosstalk()` fires on `_dev`/`_prod` suffixes.

⚠ **The vector named here until card#7474 — a project-root `.env` — was wrong, and measuring it is what corrected the fix.** A `.env` cannot beat a `phpunit.xml` pin at all, forced or not: phpunit writes before bootstrap and Laravel's Dotenv repository is immutable, so `.env` loading is a no-op for any key the pin already set. Measured with `BRIDGE_INSTALL_SUFFIX=-dev` in a `.env`: `config()` reads `''`, the pinned value. The real vector is a shell **export** — which an unforced pin loses to, and which `force="true"` *also* loses to (see the Fix).

**Fix:** `phpunit.xml` pins the suffix with **both** entry kinds — the pair is what actually holds, and `force="true"` on its own does not:
```xml
<env name="BRIDGE_INSTALL_SUFFIX" value="" force="true"/>
<server name="BRIDGE_INSTALL_SUFFIX" value=""/>
```
`force` reaches `putenv()`/`$_ENV` (what child processes inherit); an exported value lives in `$_SERVER`, which Laravel's Dotenv repository reads FIRST and which only a `<server>` entry overwrites. `CLAUDE_TESTING.md` § Database configuration owns the measured mechanism; `Tests\Unit\PhpunitConfigPinTest` guards the pairing.
`InstallGuardTest` sets the suffix explicitly per test case via `Config::set('bridge.install_suffix', ...)` and cleans up after itself — this is the only test that exercises the guard, not every test that writes to the DB.

If the guard fires unexpectedly in a test: verify `phpunit.xml` still has **both** entries and that they agree (the guard test reds if either is missing or they diverge).

**Related:** `phpunit.xml` (the `BRIDGE_INSTALL_SUFFIX` pin pair), `app/Bridge/Support/InstallGuard.php`, `tests/Feature/Config/InstallGuardTest.php`, `tests/Unit/PhpunitConfigPinTest.php`, `CLAUDE_TESTING.md` § Database configuration, G-017 (the sibling this correction reconciles with).

---

## G-014 — `delivery_id` over 64 chars silently truncates in MariaDB, creating a false dedup collision

**Symptom:** Two distinct webhook deliveries with `delivery_id` values that share the same first 64 characters are deduplicated as if they were the same event. The second delivery is treated as a retry and re-uses the first event's record.

**Cause:** `webhook_events.delivery_id` is `VARCHAR(64)`. MariaDB in strict mode rejects values that exceed the column width, but in non-strict mode it silently truncates. Two `delivery_id` values that differ only past position 64 — a real possibility for UUID-like ids with a shared prefix format — would hash to the same 64-char prefix and collide on the UNIQUE constraint, causing the dedup gate to fire when it shouldn't.

**Fix:** `AbstractWebhookAdapter::assertFieldLengths()` rejects any `delivery_id` longer than 64 chars with `InvalidEnvelopeException('delivery_id_too_long')`, which the controller maps to a deterministic `invalid_envelope` 400. It applies the same rule to the siblings that flow through the same INSERT (`scope_id`, `event_type`, `actor_id`), each at its own column width. This fires before the DB write, making the over-length case an explicit parse error rather than a silent data-corruption.

**Related:** `app/Bridge/Adapters/AbstractWebhookAdapter.php` `assertFieldLengths()`, `database/migrations/..._create_webhook_events_table.php` (the column comment explains the rationale).

---

## G-015 — GitHub actor is `sender.id` (numeric), not `sender.login` — and `github_login` is display-only

**Symptom:** A GitHub agent configured with only `github_login` (no `github_user_id`) in its `<agent>.yml` `identity` block isn't recognized (`Actor.name` is null, echoes leak) — most visibly after the account's username is renamed.

**Cause:** GitHub usernames are renameable; the numeric account id (`sender.id`) is immutable. v0.12.0 (DL-002) keyed GitHub recognition on `sender.login`, so a rename staled every config that named the login. The fix keys recognition on the immutable id: `GitHubAdapter` puts `sender.id` in `actor_id`, the registry matches on `github_user_id`, and `github_login` is a **display-only label** — never a matching key. Matching is provider-aware, so a kanban `user_id` and a github `sender.id` that are the same integer never cross-match. (Since DL-007 there is no `agents.json` / `schema_version`: identity lives in each agent's YAML `identity` block, and a shared account is declared once in `shared-identities.json`.)

**Fix:** Put `github_user_id` (the numeric account id) in the agent's `<agent>.yml` `identity` block, not just `github_login`. For an account shared by several agents, declare it once in `shared-identities.json`. Self ids are auto-seeded into echo suppression (DL-007), so a rename never breaks self-echo. A stale `github_login` label logs a one-line drift warning naming the current login — update the label, recognition is unaffected.

**Discovery:** FR (immutable-identity hardening), 2026-05-30 — same problem class as the earlier shared-login collision-bypass work, but the identifier-durability dimension.

**Related:** `app/Bridge/Adapters/GitHubAdapter.php` (`sender.id`), `app/Bridge/Support/AgentRegistry.php` (`actorFromEvent(string $provider, …)`, `shared_identities`, drift warning) + `RegisteredAgent.php` + `SharedIdentity.php`, `CLAUDE_DECISIONS.md` DL-002.

---

## G-016 — A group/world-readable secret fails closed: receiver 500 `secret_perms_insecure`, `bridge:provision` FAIL

**Symptom:** The receiver returns **500 `secret_perms_insecure`** for a scope whose HMAC secret exists and is otherwise correct; or `bridge:provision` prints `FAIL — … group/world-readable` and exits non-zero for a provider whose token file is present. Looks like a broken secret/token; the file content is fine — the **perms** are the problem.

**Cause:** DL-010 enforces the SSH-style `mode & 0o077 == 0` gate at point-of-use on all three secret readers (HMAC secret, API token, channel token) via `SecretFile::isInsecure`. A secret left `0644`/`0640` (a `cp`/`umask` accident — the provisioner writes `0600`, but a hand-placed file may not be) is treated as no boundary at all and refused fail-closed: the receiver 500s (kanban-board holds + redelivers), provisioning fails the command rather than using a co-tenant-readable token.

**Fix:** `chmod 600` the secret/token file. `php artisan bridge:check` warns on insecure perms for all three secret kinds at preflight, naming the runtime consequence — run it after placing any secret by hand. The check reads live perms (`clearstatcache`), so it reflects the current mode.

**Discovery:** 2026-05-31 architecture review item B-2 (DL-010) — extends DL-008's channel-token perms posture to the two higher-value secrets.

**Related:** `app/Bridge/Support/SecretFile.php` (`isInsecure`/`read`), `app/Bridge/Support/WebhookSecretResolver.php` (`resolve`), `app/Http/Middleware/VerifyHmacSignature.php` (`failSecret`), `app/Bridge/Support/ChannelToken.php`, `app/Console/Commands/Bridge/{Provision,Check}Command.php`, `CLAUDE_DECISIONS.md` DL-010 / DL-008.

---

## G-017 — An operator's `BRIDGE_INBOX_LAYOUT=per-agent` shell export turns the suite red on their host while CI stays green

**Symptom:** A clean `v0.24.0` checkout reports ~26 failures (22 fail + 4 error), all in `tests/Feature/Dispatch/*` + the inbox console tests, sharing one symptom — `IntentLog::stage()` persists 0 readable lines (`Failed asserting that actual size 0 matches expected size 1`, `Undefined array key 0`). CI is green; the running bridge is fine. **Not reproducible** on a maintainer host with the same code/deps/OS/locale — until you export `BRIDGE_INBOX_LAYOUT=per-agent`.

**Cause:** A real per-agent deployment exports `BRIDGE_INBOX_LAYOUT=per-agent` (and may export `BRIDGE_STATE_DIR`) in its shell. Laravel's Dotenv does **not** override an already-set shell var, so the export reaches `config('bridge.inbox_layout')`. Under `per-agent`, `IntentLog::stage()` writes to the per-agent file (`inbox-<agent>.jsonl`), but the tests read the **shared** `inbox.jsonl` — so they see 0 lines. The tests isolate `bridge.config_dir` in `setUp` but not the layout, so the operator's env bleeds in. Same class as G-013 (ambient env wins over the suite).

**Fix:** A `phpunit.xml` `<env … force="true">` does **NOT** fix it (verified: forcing `BRIDGE_INBOX_LAYOUT=shared` in `phpunit.xml` still failed). ⚠ The *reason* recorded here until card#7474 — that `<env>` doesn't reach the `getenv()` layer — is wrong: `force` does reach `getenv()`, measured. The export wins because it lands in `$_SERVER`, which Laravel's Dotenv repository reads BEFORE `$_ENV`/putenv and which no `<env>` entry writes. So there are now two working fixes: a paired `<server>` entry in `phpunit.xml` (see `CLAUDE_TESTING.md` § Database configuration), or the one this repo took here — a **runtime `config()` pin in the base `Tests\TestCase::setUp()`**, which stays preferable when the value is per-test-overridable:
```php
config(['bridge.inbox_layout' => 'shared', 'bridge.state_dir' => null]);
```
Runtime `config()` overrides the env-derived value, and tests that exercise a non-shared layout set `bridge.inbox_layout` *after* `parent::setUp()`, so they still win. Validated: 340/340 with `BRIDGE_INBOX_LAYOUT=per-agent BRIDGE_STATE_DIR=… BRIDGE_DIR=…` all exported.

**Discovery:** Integrator bug report on a clean `v0.24.0` install; root-caused via a probe (`probe-intentlog.php`) that printed `inbox_layout = per-agent` on their host vs `shared` on the maintainer's, then reproduced by exporting the var (card #2145).

**Related:** `tests/TestCase.php`, `app/Bridge/Dispatch/IntentLog.php`, `app/Bridge/Support/BridgePaths.php` (`stateDir`/`inboxLayout`/`targetPaths`), G-013 (sibling: `phpunit.xml` `BRIDGE_INSTALL_SUFFIX`).

---

## G-018 — `401 scope_mismatch` means the event body's scope source ≠ the `?b=<scope>` query param (per-adapter)

**Symptom:** A hand-crafted / smoke-test signed delivery returns `401 scope_mismatch`. The HMAC verified fine; the body is rejected afterwards on the payload-scope vs URL-scope double-check. The log has a `bridge receiver: 401 scope_mismatch` warning with the URL's scope.

**Cause:** The receiver re-derives the scope **from the body** via the provider adapter and requires it to equal `?b=<scope>` (`WebhookController::receive()` — the payload-scope vs URL-scope check returns 401). The body-scope source is **per-adapter**: GitHub = `repository.full_name` (`GitHubAdapter::parse()` — `nestedScalar(..., 'repository', 'full_name') ?? ''`), kanban = `board_id`. A test payload that omits that source yields scope `''` → mismatch → 401. This is intentional — it stops a delivery signed for scope A from being processed as scope B.

**Fix:** make the body's scope source equal `?b=`. For a GitHub smoke test, include `"repository":{"full_name":"<org/repo>"}` and POST to `?b=<org/repo>`. Full signed recipe in [`CLAUDE_DEPLOYMENT.md`](CLAUDE_DEPLOYMENT.md) § Smoke-test the receiver with a signed delivery.

**Discovery:** operator doc feedback (v0.21→v0.24 update) — a reverse-engineered smoke test that omitted `repository` hit `scope_mismatch` with no troubleshooting entry mapping the code to a cause.

**Related:** `app/Http/Controllers/Webhook/WebhookController.php` (`receive()`), `app/Bridge/Adapters/GitHubAdapter.php` (`parse()`), `app/Http/Middleware/VerifyHmacSignature.php` (`handle()`, `?b=`), G-004 (scope_id *format* — distinct from this scope *match*).

---

## G-019 — `bridge:prune` PARTIALLY APPLIES on an invalid second window: it deletes, then fails

**Symptom:** `bridge:prune --older-than=30d --null-payloads-older-than=bogus` prints the range error and exits `FAILURE` — but 30 days of `webhook_events` (and their cascading `agent_dispatches`) are **already gone**. The non-zero exit reads like "nothing happened". It isn't.

**Cause:** the two legs are parsed and executed **interleaved**, not validated up front: parse leg 1 → **DELETE** → parse leg 2 → fail (`PruneCommand::handleGuarded()`). So an invalid *second* window cannot prevent the *first* leg's destructive work — it has already committed.

**Fix:** validate both windows yourself before invoking, or run `--dry-run` first. Each leg is independently valid, so the safe habit is one leg per invocation.

**Deliberately not "fixed":** this is pre-existing behavior, **preserved on purpose** by the DL-199 service extraction (which rewrote it once to parse-both-first and thereby *silently changed the destructive side effect* — same exit code, different data outcome, and no test caught it; the interleaving is now pinned by `test_prune_runs_the_first_leg_before_parsing_the_second`). Changing it is a behavior change to a destructive command and needs its own decision (canon #6 / the always-ask gate), not a refactor's side effect. It is a **wart, still open**.

**Note:** the DL-199 retention *gate* is not affected — it validates the whole config through `RetentionConfig` **before** touching anything, and an invalid window there prunes nothing at all.

**Discovery:** caught during the DL-199 extraction (2026-07-15) by re-reading the original before trusting the rewrite; the combination had no test, so both versions went green.

**Related:** `app/Console/Commands/Bridge/PruneCommand.php` (the interleaved legs), `app/Bridge/Retention/RetentionConfig.php` (the gate's validate-first posture), `CLAUDE_DECISIONS.md` DL-012 + DL-199.

---

## G-020 — a second `Http::fake()` APPENDS stubs; the first matching one wins, so a later override silently never runs

**Symptom:** a test calls a helper that sets up the HTTP plane, then calls `Http::fake([...])` itself to override one URL for this case — and the override has no effect. The test is **green**, because it is asserting against whatever the helper stubbed. Nothing errors, nothing warns, and the assertion that was supposed to prove the failure path proves the healthy one instead.

**Cause:** `Http::fake()` does not replace the stub set — it **merges onto it**, and it **resets the recorded-request log** on the way past. `Factory::fake()` opens with `$this->record(); $this->recorded = [];` and ends in `$this->stubCallbacks = $this->stubCallbacks->merge(...)`, so a second call stacks new stubs *behind* the existing ones **and** makes every request issued before it invisible to `Http::assertSent()` (measured). The array form goes through `stubUrl()`, which is itself a `fake()` of a closure that returns `null` when the pattern doesn't match. At request time `PendingRequest::buildStubHandler()` invokes every registered callback and takes `->filter()->first()` — the **first truthy result in REGISTRATION order** (`filter()` with no callback drops every *falsy* value, so an empty-array stub value is silently skipped too, not just a non-match's `null`). So the winner is the *earliest* callback whose pattern matches, not the most specific one and not the most recent one.

A helper whose stub set ends in a `'*'` catch-all (or a bare `Http::fake()`, which registers a match-everything callback) therefore answers *every* request, and a stub registered after it **never answers** — and if it is a `Http::fakeSequence()`, it is still **invoked and silently consumed**, because `buildStubHandler()` maps over every callback *before* `filter()->first()` picks a winner. So a shadowed sequence is not inert: it drains. (Measured: a two-item sequence behind a catch-all reports empty after two requests it never answered — and the *next* request then throws `OutOfBoundsException: A request was made, but the response sequence is empty.`, surfacing at a later request the sequence was never meant to answer.)

**Fix:** the later caller's stubs must be registered **ahead** of the defaults, which means passing them *through* the helper rather than calling `Http::fake()` after it:
```php
private static function moveLegInstall(GoldenInstall $i, array $stubs = []): void
{
    // ...
    Http::fake($stubs + [
        '*/tasks/search.json*' => Http::response(...),
        '*' => Http::response(['data' => []]),   // catch-all — anything behind it is dead
    ]);
}
```
PHP's array `+` is the operator that works here, and **the operand order is the whole point**: `+` keeps the **left** operand's entries *and their positions*, taking from the right only keys the left does not already have. Concretely, the result is **every caller key first, in the caller's own order**, then whichever default keys the caller did not name (measured, not inferred):

- a key the defaults **do not** have (say `https://api.github.com/*`) lands ahead of **every** default, including the `'*'` catch-all — which is exactly what makes it reachable at all;
- a key the defaults **already have** takes the caller's value, and its position is set by the **caller's** key order like every other caller key. In `moveLegInstall`'s own cure the caller's keys are the leading defaults in the same relative order, so nothing visibly moves and `+` happens to produce the same key order as `array_merge($defaults, $stubs)` (measured: both yield `search.json | preload.json | *`); the forms diverge only when the caller's order differs from the defaults' — there, `array_merge`/spread keep an overlapping key in the *defaults'* slot while `+` uses the caller's.

Caller-first placement is the same knife's other edge, and it is why an override must stay **narrowly scoped**: a caller overriding a *broad* pattern places it ahead of narrower defaults it previously sat behind, and they silently stop answering. Measured — a caller passing `'*'` lands it above the `'*/tasks/search.json*'` default, and that default then never answers. Override the specific URLs under test, never `'*'`; a blanket stub also answers unrelated legs, so the fixture ends up carrying a second, unrelated diagnosis.

`array_merge($defaults, $stubs)` and `[...$defaults, ...$stubs]` are not substitutes: for a *new* key both append it **last**, i.e. behind the catch-all, where it never answers — while for an *overlapping* key they give the right value (string keys only, the kind a URL-pattern stub set has; an integer or numeric-string key is renumbered and appended instead, overriding nothing), so a stub set that only ever overrides existing keys masks the difference until someone adds a new pattern. Writing the operands the other way round (`$defaults + $stubs`) is wrong both ways: a new key goes last, and an overlapping key silently keeps the **default** value.

**Discovery:** DL-247 / card#5552. The `writeback-board-unreadable` golden fixture registered a single blanket 500 — `Http::fake(fn () => Http::response(['message' => 'nope'], 500))` — *after* `moveLegInstall()`, whose default set ends in `'*'`. The 500 never ran, and the fixture captured **fully healthy** output for its entire life — committed, reviewed, and green the whole time. The cure splits it into two board-scoped 500s passed through the helper: scoped, not blanket, for the reason above. A sibling audit (card#5584) over all 426 `Http::fake` / `Http::fakeSequence` call sites in `tests/` found no second live instance; the one adjacent shape worth knowing is `CheckGoldenTest::test_the_capture_does_not_depend_on_terminal_width()`, which calls `captureFixture()` twice in one test method with no HTTP reset between them (`bootGoldenInstall()` resets the host and the install, **not** the stub set). It is benign only because both calls name the same fixture, so the stacked second registration is byte-identical to the first — pass two *different* fixture names there and the second one's HTTP plane is silently the first one's (its builder registers a bare catch-all `Http::fake()`, which answers everything).

**Related:** `Illuminate\Http\Client\Factory::fake()` + `::stubUrl()` and `Illuminate\Http\Client\PendingRequest::buildStubHandler()` in `vendor/` (cited by method, not line — `laravel/framework` is `^13.8`, so vendor line numbers drift on any patch bump), `tests/Support/CheckGolden/WritebackFixtures.php` `moveLegInstall()` (the `$stubs + [...]` cure and its docblock), `tests/Support/CheckGolden/BootsGoldenInstall.php` (resets the host and install, not the stubs), `CLAUDE_DECISIONS.md` DL-247, `CLAUDE_TESTING.md` (the "Register the whole stub set once" paragraph under § Feature tests).

---

## G-021 — an all-green local pre-PR run is not the gate set: the gate set is the workflows, and a hand-assembled run silently omits whichever one you remembered wrong

**Symptom:** every gate you ran before pushing was green, and CI reds anyway — or the gate that would have redded never ran locally at all, so the branch looks certified when nothing exercised the failing leg. Nothing about the local run announces that it was short; a run that omits a gate looks exactly like a run that passes it.

**Cause:** this repo ships no runner for its own gate set (`composer test` runs the suite and nothing else), so any pre-PR run is hand-assembled — and a hand-assembled run is a **cache** of `.github/workflows/`, with a cache's failure mode: correct when it was written, wrong the first time a workflow moves. A list of the gate commands written out in a doc is the same cache one level up, which is why this entry does not carry one. **The gate set for a PR is whatever the `pull_request`-triggered workflows under `.github/workflows/` actually run on the paths that PR touches — derive it from that directory at PR time, every time, and never from a remembered list.** [`CLAUDE.md`](CLAUDE.md) standing rule 5 owns the post-push half of the same rule (what must be green before a self-merge, read live from the Actions API, deliberately not enumerated — card#5575); this entry is the pre-push half.

Four traps make that derivation harder than reading the filenames:

**Trap 1 — a workflow's `paths:` filter is not a reliable guide to whether it fires.** The `bin/` python-tools workflow's filter includes `app/**`, and that is load-bearing rather than untidy: one of its tests asserts about `app/` PHP *source shape*, so a filter naming only `bin/` would make the job structurally unable to run on the change that invalidates it (its own header records the incident where exactly that happened). A change that "obviously doesn't touch `bin/`" therefore still runs those tests, and they can red on it. Read each workflow's filter — including the ones whose *name* sounds unrelated to your diff.

**Trap 2 — one workflow can run one gate command more than once, under different environments, and "the set of commands" loses the second run.** `laravel-tests.yml` runs the PHPUnit suite in an SQLite job **and** in a MariaDB matrix job; a local `vendor/bin/phpunit` covers the SQLite leg only, because `phpunit.xml` pins `DB_CONNECTION=sqlite`. **A locally-green suite is therefore not a certification of the matrix leg** — say so when reporting a local run, rather than reporting "suite green" unqualified. What the divergence costs and how to run the MariaDB leg locally are owned by [`CLAUDE_TESTING.md`](CLAUDE_TESTING.md) § CI and § Running MariaDB tests locally (G-002 is what that divergence costs, from the inside).

**Trap 3 — capture each gate's rc directly; a piped `rc=$?` reads the wrong process.** After a pipeline, `$?` is the **last element's** status, so `vendor/bin/phpunit | tee run.log; rc=$?` reports `tee`'s success and a red suite disappears. This is not hypothetical — it hid a real red here. Run each gate as its own command and read `$?` on the next line (or gate on the command itself: `if ! cmd; then …`); if a pipeline is unavoidable, read `${PIPESTATUS[0]}` or set `pipefail` deliberately.

**Trap 4 — a fresh `git worktree` has no `.env`, and PHPUnit's first failure reads like a code defect.** `.env` is gitignored (the whole `.env*` family is), so a worktree created for a branch starts without one and the suite dies with `No application encryption key has been specified`. Nothing in that message points at the worktree. Fix it the way the CI setup step does, before concluding anything about the branch:

```bash
cp .env.example .env && php artisan key:generate --force
```

**Fix:** derive the gate list from the `pull_request` triggers + `paths:` filters in `.github/workflows/` for the paths your PR touches, run each derived gate as a separate command with its own rc read, and report the rcs — plus the SQLite-only bound from trap 2 — rather than a bare "green".

**Deliberately not "fixed":** the derivation is still done by hand here. Replacing hand-authored gate runners with one derived from the workflow files is tracked as agent-board-toolkit **card#7122** — read the disposition there; this entry deliberately does not restate it.

**Discovery:** a hand-authored local gate runner was written against a reading of the workflows and shipped missing one of the gates a PR here can trigger — the `bin/` python `unittest discover` leg, because a casual read of the workflows does not surface that its `paths:` filter reaches `app/**` (trap 1). The omission is invisible from the runner's own output: it exits 0 over the gates it knows about.

**Related:** `.github/workflows/` (the authority — derive, don't cache), [`CLAUDE.md`](CLAUDE.md) standing rule 5 (the post-push half), [`CLAUDE_TESTING.md`](CLAUDE_TESTING.md) § CI + § Running MariaDB tests locally (the SQLite-vs-MariaDB divergence and its local recipe), G-002 (a MariaDB-only defect a SQLite-only run cannot see), G-013 (a sibling override in the same `phpunit.xml` env block), G-017 (a sibling shape: an environment difference reddening locally while CI stays green).

---

## G-022 — the column that looks wrong is the right one: a `SYSTEM` connection zone skews the PHP-written timestamps, not the DB-written one

**Symptom:** `webhook_events.received_at` reads hours behind the wall clock while `created_at` reads correct, so `received_at` looks like the broken column. Retention prunes more than its configured window. A `bridge:inspect` row shows two timestamps for one event that do not agree.

**Cause:** `app.timezone` is UTC and PHP serialises an Eloquent timestamp as a bare `Y-m-d H:i:s` literal **with no offset marker**. If the connection has no `timezone` key the session keeps the server's `time_zone` (`SYSTEM` — the host's zone), so MySQL reads that UTC literal as LOCAL time and stores `instant + host_offset`. ⭐ **The inversion is the whole trap:** `received_at` is filled by the DB (`->useCurrent()`), so it holds the true instant and merely *renders* in the session zone — it is CORRECT. `created_at` / `updated_at` and every other PHP-written column hold `instant + offset` — they are WRONG, and they read back looking right because the same offset is subtracted again on the way out. Reading one column and trusting its appearance gets the diagnosis exactly backwards.

**Fix:** shipped — `config/database.php` pins `'timezone' => env('DB_TIMEZONE', '+00:00')` on the `mysql` and `mariadb` connections, and `2026_09_05_000001_correct_php_written_timestamps_to_utc.php` repairs rows written before it (DL-346). ⛔ **Do not fix this on the MySQL SERVER.** `my.cnf`'s `time_zone` is global and this host serves other tenants' databases; the connection key is app-scoped and needs no server privilege. To diagnose a suspected recurrence, read ONE row under two session zones — `SET SESSION time_zone='+00:00'` vs `'SYSTEM'` — and compare the pair; the column whose UTC reading matches the true instant is the DB-written one.

**Discovery:** measured on the prod install, 2026-09-05 (card#8825): the same row read 16:21:10 / 20:21:10 for `received_at` and 20:21:10 / 2026-09-06 00:21:10 for `created_at` against a true instant of ~20:21 UTC.

**Related:** `config/database.php` (the pin), `tests/Feature/Database/ConnectionTimezoneTest.php` (the agreement assertion + its positive control), `App\Bridge\Retention\RetentionService` (the PHP-computed cutoff that was being compared against the wrong clock), DL-346, G-002 (the other MariaDB-vs-SQLite datetime divergence).

---

## How to add an entry

1. New `G-NNN` (next available number).
2. Title format: `G-NNN — short symptom or condition`
3. Five sections: **Symptom**, **Cause**, **Fix**, **Discovery** (PR or live-verification context), **Related** (files + DL entries).
4. Cite line numbers when the relevant code is one specific spot.
5. Note whether the issue is fixed or still pending. If pending, link to the follow-up tracking PR / issue.
