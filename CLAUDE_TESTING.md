# Testing

How tests are organized, what they cover, what the bridge's testing philosophy is.

## Quick reference

```bash
vendor/bin/phpunit                              # full suite (SQLite in-memory)
vendor/bin/phpunit --filter ProvisionTest       # one test class
vendor/bin/phpunit --filter test_happy_path     # one test method by name
vendor/bin/phpunit tests/Feature/Webhook/       # one directory
php artisan test                                # same as phpunit, with pretty output
bin/paratest.sh --processes=2                   # full suite as CI runs it, here in 2 processes
```

Static analysis and style:

```bash
bin/phpstan.sh                                       # level 7 — app/Bridge + the files phpstan-laravel.neon names
vendor/bin/pint --test                               # style check (Laravel preset; --test = dry-run)
vendor/bin/pint                                      # fix in place
```

## Test taxonomy

| Directory | What it covers | Style |
|---|---|---|
| `tests/Unit/Adapters/` | `KanbanAdapter`, `GitHubAdapter` — envelope parsing + HMAC shape | Unit; pure PHP, no DB, no HTTP, extends `PHPUnit\Framework\TestCase` |
| `tests/Unit/Classifiers/` | `InboxOnlyClassifier`, `EventDrivenClassifier` — classify output + intent shapes | Unit; pure PHP |
| `tests/Unit/Dispatch/` | Plain value objects — `Intent`, `ReactionTarget`, `Actor`, `ClassifyResult` | Unit; pure PHP |
| `tests/Unit/Validation/` | Format validators (`ProviderName`, `ScopeId`, `SocketPath`) | Unit; pure PHP |
| `tests/Unit/Bridge/Check/` | The DL-242 check registry: `CheckRunner`'s own contract, plus **per-check tests under `Checks/`** | **Extends `Tests\TestCase`, not `PHPUnit\Framework\TestCase`** — a `Check` reads Laravel `config()`/env and some fake `Http`/`Cache`. Named Unit because the subject is one class in isolation, driven by a hand-built `CheckContext` |
| `tests/Feature/Webhook/` | End-to-end HTTP status contract through the real middleware + adapter stack | Feature; `RefreshDatabase`; uses `$this->call()` |
| `tests/Feature/Dispatch/` | `DispatchService` + `AgentRegistry` + echo/signal logic | Feature; `RefreshDatabase`; tmp config dir |
| `tests/Feature/Config/` | `SubscriptionRegistry`, `AgentConfig`, `InstallGuard`, `ClassifierResolver` | Feature; tmp filesystem or env override |
| `tests/Feature/Models/` | `WebhookEvent` (incl. the `UNIQUE(delivery_id)` that `DispatchService::dedupCreate()` relies on), `AgentDispatch` ledger | Feature; `RefreshDatabase` |
| `tests/Feature/Provision/` | `bridge:provision` Artisan command end-to-end | Feature; `Http::fake`; tmp config + secret dir |
| `tests/Feature/Handlers/` | `ChannelPushHandler`, `SpawnDetachedHandler`, `LogIntentHandler`, `RegistryAppendHandler` | Feature; `Http::fake` for HTTP-backed handlers |
| `tests/Feature/Console/` | `bridge:check`, `bridge:inbox`, `bridge:inspect`, `bridge:replay`, `bridge:stats` | Feature; `RefreshDatabase` + tmp dirs |
| `tests/Feature/ClientUpdate/` + `tests/Unit/ClientUpdate/` | The client-update door and the published-pack store (DL-430): `bridge:client-pack:install` against a faked GitHub release, the store's publication rules, and every op on BOTH doors held to the same bytes; the fleet ledger and approval (DL-432/433): `client_report`'s chain, the offer gate, `client_fleet`, every fleet state (`ClientFleetStateTest`) and the two static guards (`ExemptCallerSendersTest`, `SeatClientEventsNoWriterTest`); the `board_tools.client_pack_source` leg (DL-442, `ClientPackSourceCheckTest`) and the workflow name it tells an operator to re-run (`ClientPackReleaseWorkflowTest`). The release-time attach step's decisions are `bin/test_release_client_pack.py`'s, against a fake `gh` | Feature; `Http::fake`; tmp state dir; `Tests\Support\ClientPackFixture` builds a manifest/pack pair in the DL-428 shape |

Run `vendor/bin/phpunit --list-tests 2>/dev/null | wc -l` for a live count. The number isn't quoted in any markdown file in this repo because it drifts every PR.

## Two test categories by purpose

### 1. Unit tests (extends `PHPUnit\Framework\TestCase`)

No database, no HTTP, no Laravel service container. Assert on pure logic:
- Public function return values and side effects
- Edge cases (null input, missing keys, boundary conditions)
- Format validation (valid vs. rejected shapes)

Pattern from `tests/Unit/Adapters/KanbanAdapterTest.php`:

```php
public function test_parses_required_fields(): void
{
    $event = (new KanbanAdapter)->parse($this->request($this->body()), $this->body());

    $this->assertSame('5', $event->scopeId);       // board_id stringified
    $this->assertSame('137', $event->actorId);     // user_id stringified
}

public function test_missing_required_field_throws(): void
{
    $body = (string) json_encode(['event' => 'x', 'delivery_id' => 'd1']);  // no board_id

    $this->expectException(InvalidEnvelopeException::class);
    (new KanbanAdapter)->parse($this->request($body), $body);
}
```

### 2. Feature tests (extends `Tests\TestCase`)

Full Laravel application context. Routes are real, middleware runs, the database is real (SQLite `:memory:` by default). Use `RefreshDatabase` when the test touches the DB.

#### Isolation — "touches the DB" includes what a primitive does behind your back

⛔ **The SQLite suite cannot see a missing isolation trait, and CI's MariaDB legs can.** On SQLite `:memory:` a class with no `RefreshDatabase` gets a database with **no tables**, so a write it did not mean to make throws, and any caller that swallows the error leaves the run green. On the MariaDB matrix the same class writes into a database that outlives it, and every later test in the same process sees the rows. That is not hypothetical: `DL-300` made `MappedBoardGuard::boardContext()` persist an audit row, six writeback test classes that had never needed a database began writing one, and the branch was green on SQLite and red on both MariaDB legs — in a test class two directories away from the cause.

So the rule is not *"does my test call the DB?"* but *"can anything my test calls write?"*. A handler, a console command, or a shared writeback primitive can, and its write is not visible in the test body. **`Tests\TestCase` fails any test that leaves rows behind with no isolation trait**, naming the class that did it — but only on a driver where the table exists, so a green SQLite run is not evidence. When you add a test class that exercises a writeback path, add `use RefreshDatabase;`.

#### Isolation — CI runs several test processes at once

ParaTest gives each test file to one of several PHPUnit processes (DL-524, DL-525). Every process has its own PHP state and its own database: SQLite `:memory:`, or on the MariaDB jobs `<DB_DATABASE>_test_<n>`, which `tests/bootstrap.php` creates and puts in `DB_DATABASE` for the process and every program that inherits its environment. A helper that passes an environment of its own must add `DB_*` for that. The disk, the ports, the checkout and the database **server** are shared. So a test must not write to a path another process reads:

- Put files in a directory of the test's own, with a random or per-process part in its name (`Tests\Support\TempPath::unique()`), and never clean up with a pattern that could match another class's directory.
- Do not create, change or remove anything in the checkout: not `storage/framework/down` (it turns every other process's HTTP tests into 503s), not `bootstrap/cache`, not `.env`, not a directory under `examples/`. A test about the checkout itself builds a copy and points the app at it with `setBasePath()`, as `BridgeCommandsTest::test_check_skips_the_version_leg_for_a_repo_direct_server_path` does.
- Bind port 0 and read the port back; never a fixed port.
- On a database server, read the database name from the connection, never write one down, and change nothing server-wide (`SET GLOBAL`, a user, a named lock).
- Start a `php artisan` child through `Tests\Support\ArtisanSubprocess`. A child loads the checkout's `.env`, and neither `config()` nor `Http::fake()` reaches it, so on a deployed checkout it would use the live directories, database, secrets and board. The helper gives it the test's own directories, an in-memory database and an empty value for every other setting a config file reads. `ArtisanSubprocessTest` checks that against a made-up `.env` in a throwaway checkout; its comment names what it cannot see.
- Do not read the real stdin. In a ParaTest process it is the open pipe that brings the next test file, so a read to the end never returns. A command reads stdin through `App\Bridge\Tools\ToolsCallStdio`, which `Tests\TestCase` binds to an empty stream for every test; a test about the stdin payload binds its own `FakeToolsCallStdio` or starts a subprocess.

**HTTP testing — no separate PHP server.** The old Python suite booted `php -S` in the background and posted HTTP requests from outside the process. Feature tests hit the real route in-process via `$this->postJson()` or `$this->call()`:

```php
use Illuminate\Foundation\Testing\RefreshDatabase;

class WebhookReceiveTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_kanban_delivery_is_accepted(): void
    {
        $body = $this->kanbanBody();

        $response = $this->postWebhook('/webhooks/kanban?b=5', $body, [
            'X-Kanban-Signature' => $this->sign($body, $this->kanbanSecret),
        ]);

        $response->assertStatus(200)->assertSee('ok');
    }
}
```

`$this->call()` is used rather than `$this->postJson()` when the raw body must be an exact byte string (the HMAC middleware signs the raw body, not a re-serialized array).

**Outbound HTTP — `Http::fake()`.** The bridge makes outbound HTTP for provisioning (`KanbanProvisionClient`) and for `ChannelPushHandler` when a URL transport is used. Tests use Laravel's `Http::fake()` facade — a request a stub ANSWERS never leaves the process, and since DL-303 one that no stub answers does not leave it either (see the guard below):

```php
Http::fake(fn (Request $r) => $r->method() === 'GET'
    ? Http::response(['data' => []])
    : Http::response(['data' => ['id' => 7]]));

$this->artisan('bridge:provision')->assertExitCode(0);

Http::assertSent(fn (Request $r) => $r->method() === 'POST'
    && str_contains($r->url(), '/boards/5/webhooks.json')
    && $r['url'] === $this->receiverUrl);
```

**⛔ An unstubbed request is blocked — by `Tests\TestCase`, not by `Http::fake()`.** The distinction is the whole entry. `Http::fake()` does NOT block a request no stub answers: `PendingRequest::buildStubHandler()` invokes every registered callback, and when none of them answers it falls through to the **live** handler (a bare `Http::fake()` or a `'*'` closure answers everything and hides this; the URL-pattern array form, the majority form in this suite, does not). `tests/TestCase.php` closes that by calling `Http::preventStrayRequests()` in `setUp()` (**DL-303**), so an unmatched request raises `StrayRequestException` naming the exact URL instead of going to the network — **and records it, so a caller that swallows the refusal fails the test in `tearDown()` anyway** (next paragraph but one). `tests/Feature/Support/StrayRequestGuardTest.php` is that guard's own witness — delete either call and it reds.

⚑ **What the escape cost, measured on card#7225 and re-measured suite-wide on card#7300.** Adding one outbound read to `board_create_card` left every board-tools test that reaches a success arm issuing a real call to the fixture host, whose connection failure was swallowed by the caller's own fail-soft `catch` — **all 74 tests in the three board-tools suites — `AgentToolsCallTest` + `BoardToolDispatcherTest` + `ToolsCallCommandTest`, counted at `35785c9`, the tip the change branched from; the fourth file in `tests/Feature/AgentTools` is `BoardToolAgentResolverSshTest`, and the directory stands at 96 cases at `ddab33d` — passed while the new read was never once exercised as intended**. The fall-through itself is measured, not inferred: with the guard removed, an unmatched request under the array form raises `ConnectionException: cURL error 6: Could not resolve host: kanban.example.com` from the live handler. Read the number as *the request left the process*, not as a fixed code: it is whatever the live handler returns for the host in hand, and 6 is what a non-resolving fixture host yields. ⛔ **A resolving one is the dangerous case, and this repo had one:** the crosstalk leg of `tests/Feature/Config/InstallGuardTest.php` read `bridge.config_dir` off the `BRIDGE_DIR` a deployed checkout's `.env` sets — `phpunit.xml` overrides neither — so on an operator host it ran `bridge:check` against the REAL install and issued four token-bearing requests to that install's live board and to `api.github.com` on every suite run, while on CI (a fixture `BRIDGE_DIR` that does not exist) the same test exercised nothing of the sort. Same test, two subjects, decided by the host.

⛔ **REFUSING a request is not the same as SURFACING it — which is why there are two mechanisms and not one.** `StrayRequestException` extends `RuntimeException` and `PendingRequest::makePromise()` re-throws it ahead of the `ConnectionException` wrapping — so it reaches the caller, and a caller that degrades softly on `catch (Throwable)` (the correct production posture, e.g. `KanbanMoveCardHandler`'s no-regression guard) swallows it exactly as it swallowed the connection error. **The test then stays GREEN on the degradation arm.** The number is the argument: when the guard was first switched on suite-wide it refused **57 requests across 53 legs, and exactly 2 tests went red.** So `Tests\TestCase` pairs the refusal with a recorder — an `Http::globalMiddleware()` closure that sits OUTSIDE the stub handler, records the refused URL and re-throws it unchanged — and `tearDown()` **fails the test, naming every refused URL it did not declare**. Nothing about the loud path changes: a caller that propagates still propagates. What changes is that a stub is load-bearing again — **drop one and the test reds**, whether or not anything asserts on that request.

The rule below is therefore no longer the *only* thing standing between a stub and silent removal — but it is not replaced, because it answers a question the guard cannot:

- **When a change adds an API call, extend the stub set of every test that reaches it AND assert the new request on the wire (`Http::assertSent`).** The guard says only that *some* stub answered. It cannot say the answer was the right one, that the URL was the one you meant, or that the call happened at all — a wildcard pattern that quietly widens still greens. The wire assertion is what pins the exact request.
- **Do not read a green suite as evidence a call was faked** — and be especially wary where the caller degrades softly. A test registering a catch-all (`Http::fake()` with no arguments, or a `'*'` pattern) has answered every request it will ever make, so **neither the guard nor the recorder can say anything at all about it.** That is a different class and neither mechanism bounds it.

**Deriving the population, if you ever have to.** Never by `grep`: `grep`ping for `Http::fake` cannot bound it, because a class that calls `Http::fake()` and stubs some of its URLs escapes on the others. With the recorder in place, **turn the guard on, run the whole suite, and read the reds** — every refused request fails its OWN test and the failure message names the URL. ⚑ *Its OWN* is what the `finally` in `Tests\TestCase::tearDown()` buys: the report is a THROW, and one that skipped `parent::tearDown()` skipped `RefreshDatabase`'s rollback with it, so the FIRST stray erred every later test in the process before any of them could name a URL — the reds a sample again, sized by run order. `tests/Feature/Support/StrayRequestGuardCascadeTest.php` pins it closed; **DL-303** Decision 1c holds the measurement. ⛔ **That was FALSE before the recorder, and by 96%**: a run reported 2 where the throw site reported 57. If you are ever measuring a tree where the recorder is absent or disabled, use the method **DL-303 Decision 2** records instead — record `<test>\t<uri>` at the point `StrayRequestException` is *constructed*, run the whole suite, and `sort -u` the file — and **run a control first** (drive one request you know is unstubbed and see it appear), because an instrument that records nothing and a clean suite produce the same empty file. Either way the count excludes whatever a test declared with `expectStrayRequest()` and the one allowance below — deliberately stated as a property and not a number, because a number here is the next thing to go stale — and says nothing at all about a catch-all test. ⛔ **A third under-report is narrow and real:** `parent::tearDown()` can itself throw — `Mockery::close()` on an unmet expectation — and the `finally` lets that replace the guard's. Measured: the test is still red, the URL is not in it.

**The one place the guard is stood down, and the bar for a second.** `tests/Feature/Handlers/ChannelPushUdsTest.php` calls `Http::allowStrayRequests(['http://localhost/'])`, because that test's SUBJECT is the live curl/Guzzle Unix-domain-socket transport — a stub would replace the thing under test — and nothing escapes the process on that path: the destination is a socket the test binds and deletes itself, and `http://localhost/` is curl's placeholder authority for a UDS transfer, never a TCP connection. ⛔ **That is the bar: the real transport IS the subject, and the destination is one the test owns.** "This class is noisy" is not the bar — a per-class opt-out re-mints the defect with a note attached, which is why the guard went in suite-wide with the strays fixed rather than exempted. Scope any allowance to the exact URL, never to the class.

**Its weaker sibling, `expectStrayRequest($url)`.** A test whose subject is the refusal ITSELF — currently only the guard's own witness — declares the URL it drives a stray to, so `tearDown()` does not report it. It is not an opt-out: the request is still refused and still never leaves the process, and everything else the test touches is still reported. Same bar, same URL scoping. ⚑ **A declaration expires with the stray it declares** — `tearDown()` fails an otherwise-passing test that declared a URL no refusal matched, because a stale declaration is a live exemption over whatever strays to that URL next. Scoped per-URL, not per-request: it excludes EVERY refusal to that URL, which is why the report counts UNDECLARED refusals and says so.

**Register the whole stub set once.** A second `Http::fake()` does not replace the first — it appends to it, the *first* matching stub wins, and it resets the recorded log that `Http::assertSent()` reads. So calling a setup helper and then "overriding" one URL with a later `Http::fake()` silently leaves the helper's answer in place, and the test stays green. Read [`CLAUDE_GOTCHAS.md`](CLAUDE_GOTCHAS.md) G-020 **before** layering fakes.

**Temporary config dirs.** Tests that exercise config loading or filesystem writes create a `Tests\Support\TempPath::unique('prefix')` directory in `setUp()` and delete it in `tearDown()`. Use it rather than `uniqid()` or `bin2hex()` for a new dir: their hex random part can contain a number a test asserts is ABSENT from output that prints the path — that class's docblock owns why, and what it does not cover. They point the bridge at it via `config(['bridge.config_dir' => $this->dir, 'bridge.secret_dir' => $this->dir])`. This keeps tests hermetic and avoids leaking into the real install's config paths.

⛔ **Forgetting that override used to hand the test the OPERATOR'S install.** `config/bridge.php` resolves both keys from `BRIDGE_DIR`, and `phpunit.xml` cannot override it — `<env>` does not reach the `getenv()` layer `env()` reads — so on a deployed checkout the default was the live install's config + secret dir, while on CI (where `BRIDGE_DIR` names a path that does not exist) the same test read nothing. One test was in that state and issued four token-bearing requests to a live board on every suite run (card#7300, DL-303). `Tests\TestCase::setUp()` now defaults both keys to a path that does not exist, so **the default is the CI shape on every host** and a class that forgets the override reads an empty install rather than a real one. Set your own dir AFTER `parent::setUp()`, exactly as before — the default is a floor, not a substitute.

⛔ **The same floor covers the GitHub request log** (DL-494). `GitHubApi::request()` logs every request, faked or not, to the `github_requests` channel, whose path is `storage_path('logs/github-requests.log')` — so before this every test that stubbed a GitHub call appended to the checkout's real `storage/logs/github-requests-*.log`. `Tests\TestCase::setUp()` points that channel at a per-test temp dir (`pointGitHubRequestLogAwayFromTheRealInstall()`, beside `pointConfigDirAwayFromTheRealInstall()`), forgets any logger already resolved for it, and deletes the dir in `tearDown()`. A test reading the log back reads `dirname(config('logging.channels.github_requests.path'))`; a test that moves the path after a request was logged calls `Log::forgetChannel()` after it, or the resolved logger keeps the old path. `tests/Feature/Support/GitHubRequestLogIsolationTest.php` is the witness and reds if the path is under `storage_path()`.

**Fake secrets in test fixtures.** Any test file that writes a literal HMAC secret, token, or password value in source adds a `// gitleaks:allow — test fixture` annotation on that line to suppress scanner false positives:

```php
File::put($this->dir.'/kanban.token', 'secret-token'); // gitleaks:allow — test fixture
File::put(SecretPath::for($this->dir, 'kanban', '5'), 'existing-secret-value'); // gitleaks:allow — test fixture
```

## Fixtures (test helper classes)

### `tests/Fixtures/LogIntentClassifier.php`

Minimal classifier that emits one `log_intent` target. Used to test the happy dispatch path (event stored → intent staged → handler ran).

### `tests/Fixtures/ThrowingClassifier.php`

Classifier that always throws. Used to verify case-A failure treatment: classify exception records the event + leaves the dispatch row errored but does not propagate (no 5xx).

### `tests/Fixtures/UnknownHandlerClassifier.php`

Classifier that emits a target naming a handler that doesn't exist. Used to verify case-C failure treatment: handler resolution failure marks the dispatch done-with-note (intent was staged first, per B-before-C ordering).

### A pin-SUBJECT test's faked CARD row must carry `block_reason` and `tags` (card#8523)

⚠ **Scoped deliberately, and the narrower scope is the true one.** This is NOT "every faked kanban
row in the suite carries both keys" — that is false of this repo today (by how much, the recipe
below enumerates; no figure is quoted, because it moves), and a rule stated wider than it is
enforced teaches the next author to ignore it. The rule is: **a row
that reaches a pin consult, in a test whose SUBJECT is the pin, must carry both keys.**

`TaskResource` emits both keys on **every** row kanban serves — the by-id read and the
`tasks/search.json` projection alike — so a row carrying NEITHER is, in production, a degraded
read and nothing else. `PinGuard::reportUnreadableRow()` says so with a `Log::warning` under
`pin_row_unreadable`, at the consult, on any path that asks whether a card is pinned.

⛔ **Why the scope matters, and it is not tidiness.** `PinGuard::isPinned` answers *"not pinned"*
for a row carrying neither key — not because the card is unpinned, but because **nobody could
read the pin**. So an UNPINNED CONTROL on such a row passes for the wrong reason: it would pass
just as green with the guard deleted from the caller, and it certifies nothing about the
predicate. That is not hypothetical — four of them shipped that way with the detector
(`test_close_moves_the_tagged_card_to_the_terminal_stage`,
`test_the_same_duplicate_fixture_without_a_pin_is_archived`,
`AgentToolsCallTest::test_idempotency_raced_duplicate_is_collapsed`,
`test_an_unpinned_card_moves_on_this_outcome`), and they were repaired at their fixture HELPERS
(`fakeStageOrderAndCard`, `fakeBoard`, `archiveAxisFake`), which default both keys with `+` so
each pinned leg still states its own pin and wins. **Give the fixture
`'block_reason' => null, 'tags' => []`** — the shape an unpinned card actually has — rather than
relaxing a count or leaving a control that cannot discriminate.

Outside that scope a thin row is log NOISE, not a defect — with one exception that IS the reason
to keep the noise readable: a test asserting `Log::shouldHaveReceived('warning')->once()` over a
pin-consulting path reds with *"called 2 times"* rather than with anything about its own subject.
Fix the fixture, never the count.

⭐ **RE-DERIVE the population; do not trust a figure.** No count is quoted here, because the set
moves with every fixture written. Temporarily make the detector name its caller, run the suite,
and read the result — it is one edit and one run:

```php
// app/Bridge/Writeback/PinGuard.php, first line of reportUnreadableRow() after the early return
$t = null;
foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $f) {
    if (isset($f['class'], $f['function']) && str_starts_with($f['function'], 'test_')) {
        $t = $f['class'].'::'.$f['function'];
    }
}
file_put_contents(getenv('PIN_PROBE') ?: '/dev/null', ($t ?? 'UNKNOWN')."\n", FILE_APPEND);
```

```bash
PIN_PROBE=/tmp/pin-probe.txt php artisan test && sort /tmp/pin-probe.txt | uniq -c | sort -rn
```

Then **revert the edit**. Every line is a test whose row could not be read at a consult; the ones
that matter are the ones whose subject is the pin. ⚠ A run measures the branches that run — a
consult reached only on a path this run did not take is not in the output.

⚠ There is **no CI guard** on any of this, and that is deliberate (card#8555's standing ruling:
delete the figure, point at ONE owner, add nothing that can block a merge). The recipe above is
the owner. ⛔ It is also what to run FIRST if card#8557 ever rules the detector fail-CLOSED — every
test in that output changes behaviour on the same day.

⚠ The production twin of the same trap: a caller that hands the pin consult rows it never read
makes the predicate unable to fire at all. The board-tools collapse leg was the shipped instance
(card#8523, DL-340 Decision 3) — `array_fill_keys($ids, [])` — fixed at the write site, not with
a read-time fallback.


## The channel-server version-agreement control (DL-268)

`tests/Feature/Workflows/ChannelServerVersionAgreementTest.php` extracts the
`version-bump-guard` steps' real `run:` blocks out of
`.github/workflows/channel-server-supply-chain.yml` and executes them under `bash` against a
throwaway tree — the same shape as `PrTitleLintTest`, and for the same reason: a
re-implementation of the predicate in PHP would drift from what CI actually runs.

- **Its positive control is real history, not invented JSON.**
  `tests/Fixtures/channel-server-drift-4abe8e3/` holds `examples/channel-servers/`'s manifest +
  lockfile as they stood at `4abe8e3`, the last commit at which card#5232's drift was live
  (manifest `0.8.3`, lock `0.7.1`). The guard is required to reject a state the repo actually
  shipped.
- **The fixtures carry a `.fixture` suffix on purpose.** Dependabot *security* updates detect
  manifests by filename anywhere in the repo, independently of `.github/dependabot.yml`; a file
  named `package-lock.json` under `tests/` would be eligible for an automated bump, and bumping
  it would repair the very drift the control reproduces. The test writes the bytes into a temp
  tree under the real filenames, so the guard reads what it reads in CI.
- **The test asserts the fixture still carries the drift** before using it, so a resynced or
  regenerated fixture reds instead of going green over a guard nothing is testing.
- **Do not reach for `git show` here.** CI checks out at the default depth of 1 and
  `git show 4abe8e3:` returns 128 in a shallow clone — a control read that way passes locally
  and reds in CI.

## The channel-server version-bump step (DL-038, DL-501)

`tests/Feature/Workflows/ChannelServerVersionBumpTest.php` runs the bump step's real `run:` block
the same way, in a throwaway repository whose HEAD is a `--no-ff` PR merge. That repository holds
copies of the real `bin/build-client-pack.py` and `bin/pr-base-snapshot.sh`; the toolkit tool the
wrapper runs is a stub that prints `HEAD^1`.

- **What ships is the pack builder's answer, not the test's.** The step reads the excluded
  subtrees from `bin/build-client-pack.py --excluded-subtrees`, and one case rewrites the copied
  builder's `EXCLUDED_CHANNEL_SUBTREES` to a different subtree and checks that the verdicts follow.
  A step that carried its own copy of the list fails that case.
- **A mixed diff is its own case.** A test change alongside a shipped-file change must still be
  refused, and the files listed must be the shipped ones only.

## The DL collision gate — wiring here, behaviour in the toolkit (DL-295, card#12338)

`.github/workflows/dl-collision-gate.yml` runs agent-board-toolkit's `dl-collision-gate` composite
action at a pinned SHA. The grammar, the predicate, the base snapshot and the exit mapping
are the toolkit's, and their planted-defect cases are that repository's
`tests/decision-log-selftest.sh`, `tests/pr-base-snapshot-selftest.sh` and
`tests/dl-collision-gate-selftest.sh` at the pinned SHA. This repository's harness does not execute
the gate.

- **`tests/Feature/Workflows/DlCollisionGateTest.php` checks the WIRING**: the action is pinned by
  full SHA with its `# vX.Y.Z` comment, it is handed the PR head sha and the base ref name, the
  checkout is full-depth on the default ref and runs first, the trigger is `opened, reopened,
  synchronize, edited` with no `paths:` filter, and `.github/actions/agent-board-toolkit/action.yml`'s `ref:`
  is the gate's SHA. That last case is why a dependabot bump of the gate's pin reds until the
  checkout action's `ref:` follows it: dependabot bumps a `uses:`, never a `ref:`.
- **`bin/test_decision_log.py` tests `next`** against a fake allocator reached through a PATH
  symlink, with a copy of the toolkit's REAL `_decision-log.py` beside its target. The copy comes
  from `$AGENT_BOARD_TOOLKIT_DIR/bin/` (the `bin/ python unit tests` job runs the toolkit checkout
  action for it), else from where `next-dl` on PATH resolves; with neither, the module errors rather
  than skips.

## The PR base snapshot — a wrapper over the toolkit's tool (card#8527, card#12338)

`bin/pr-base-snapshot.sh` execs agent-board-toolkit's `bin/pr-base-snapshot --head <sha>` from the
checkout `AGENT_BOARD_TOOLKIT_DIR` names, and refuses at exit 2 when that variable is unset or holds
no such tool. `.github/actions/agent-board-toolkit` makes that checkout, at the one SHA written
there, and exports the variable. The workflow files that call the wrapper:
`grep -l 'bin/pr-base-snapshot.sh' .github/workflows/*.yml` lists them. The derivation (the merge
commit's first parent, refused when HEAD is not a two-parent merge whose second parent is the PR
head) and its exit codes are owned by the toolkit tool's header.

`tests/Feature/Workflows/PrBaseSnapshotTest.php` runs the wrapper against a stub tool that records
its argv. It asserts the `--head` call shape, that stdout, stderr and the exit status pass through
unchanged (the callers capture stdout with `$( )` and run under `set -e`), the missing-toolkit refusals, and
that every workflow step calling the wrapper has the toolkit checkout step before it under the same
`if:`.

The mutation figures this section used to carry (the fork-point rewrite of the derivation, and which
cases redden under it) left with the derivation: that mutation is now a toolkit selftest's question,
and this repository's harness cannot see it. `CLAUDE_DECISIONS.md` DL-295's card#8527 amendment
points here for them; read those figures as history.

⚑ **A workflow fixture that builds a PR merge must pass `--no-ff`.** GitHub **never fast-forwards**
`refs/pull/<n>/merge` — measured 2026-09-02 against two PRs on this repo whose branches had already
merged the base (#635, merge `570d1dc`; #630, merge `6286dc9`), both two-parent merges. A plain
`git merge` in a fixture *does* fast-forward there, and the resulting one-parent work tree is a tree
GitHub would never hand a gate.

## The seat updater's suite (card#10568, DL-434)

`examples/channel-servers/tests/client-update.test.mjs` runs the REAL `entry.mjs`, `client-update.mjs` and `channel-lib.mjs` against a local fixture bridge (`tests/client-update-fixture.mjs`), in a real seat root per test.

- **An update takes a session and the launch after it (card#11760, DL-476).** `launch()` runs `entry.mjs`, which asks the bridge nothing; `background()` runs the INSTALLED release's own `runBackgroundUpdate` in a child process (so a crash hook kills that process, not the suite), as the channel server runs it once it is listening; `session()` is one of each under the launch's id (no check after a launch that started no server, as the real server would run none), and `updateTo()` is a session plus the launch that installs its stage. A case that proves the launch asks nothing launches with `seatEnv(t, null)` — a closed port — or counts the fixture's requests across the launch. ⚠ A launch whose previous launch completed no check runs the check itself (DL-476 Decision 7; a failed launch-run check is no completed check, card#11785), and the stub server never runs one: a case that launches twice in a row with a reachable bridge must run `background()` for the first launch if it means a seat whose check completed. A launch-run check that REFUSED the offer is a completed check (DL-479 Decision 5).
- **The periodic re-check (card#11787, DL-479)** is driven two ways, never in real hours: `background(root, env, launchId, {periodic: true})` is one re-check of a running session (it skips the once-per-launch rule), and `startUpdateChecks` is tested with an injected clock (`fakeTimers()`: `check` and `timers` are its seams). `AWB_CLIENT_RECHECK_HOURS` has a 60 s floor, so the one real-server case uses the suite's own seam, `AWB_CLIENT_RECHECK_TEST_MS`, which `recheckIntervalMs` reads before it. ⚠ It is not a seat setting, and from client 0.9.60 a seat ignores it (and says so on stderr): it is read only when `AWB_CLIENT_RECHECK_TEST_ROOT` names the server's own root, which the case sets to the root it made (card#11806, DL-479 Decision 1).

- **Packs are built in the fixture, not by `bin/build-client-pack.py`**: the refusal cases need packs that builder never produces (a symlink, `../x`, a FILES.json that lies). The fixture copies the builder's layout and manifest format, but nothing in this suite holds it to the builder. What joins the two is the `real pack installs` step of `client-pack-build-check.yml`: it tags the checkout locally, builds a real pack with the builder, and installs it with `node client-update.mjs install`, so a format the installer does not accept reds there. The channel server inside a fixture pack is a stub that records which release started — except in the one case that roots the seat under `tests/.client-root-*` and ships the REAL server, whose bare `@modelcontextprotocol/sdk` import then resolves through the package's own `node_modules`.
- **Each REFUSAL case (the `refusals` table) asserts four things**: the installed release still starts, `versions/` and `current.json` are byte-unchanged (and nothing is staged), the next launch's `state.json` names the refusal, and the install log (and the fixture's received report) carries it. A STAGE damaged on disk is refused at launch, by its own table (`corruptions`). The other failure cases assert what their failure leaves. One failure writes no install-log line and sends no report: an installed updater that cannot even load (it is what would have written them) — that one is loud through `state.json`, the INSTRUCTIONS line and stderr only.
- **No test in `examples/channel-servers/tests/` may read a file outside `examples/channel-servers/`.** A seat deploys that directory alone and runs the suite there, so a path climbing out of it passes in a checkout and fails on every seat (card#10862). A fixture the bridge's own tests also read lives in `tests/fixtures/` there and the PHP / Python side reads it by path, as `ChannelEventContractTest` and the comparator vectors do. `channel-server-supply-chain.yml` runs the suite from a `git archive` extraction of the directory, which is what makes an escaping path red.
- **`launch()` deletes `launch.json` first**: every launch is spawned by the one test process, which the session guard would rightly read as the same live parent. The guard has its own cases with explicit records (`{reconnect: true}`).
- **Crash hooks** (`AWB_CLIENT_CRASH_AT`, `crashAt` in `client-update.mjs`) kill or hang the updater at a named point. A kill is not a power cut; the power-cut cases instead damage an installed release's files directly. A killed launch's lock is expired by rewriting its recorded deadline, not waited out.
- **The `client-update-windows` job** in `channel-server-supply-chain.yml` runs this file on `windows-latest`. It is not a required check, and a green run is not Windows validation of the seat (a real Claude Code session on Windows) — see card#10568. The same job parses `bin/start-claude.ps1` and runs `tests/start-claude-tunnel-args.test.ps1` under `powershell.exe` and `pwsh` (card#12112): the launcher's own `Start-TunnelProcess`, lifted out by the parser, starts a probe built from the launcher's `param()` block under a path with a space, and the probe reports what it received. It also runs `tests/start-claude-port.test.ps1`, which lifts the launcher's `Resolve-LocalPort` the same way and runs on any OS that has `pwsh`. Neither runs the launcher end to end or opens a tunnel.

## The channel-server live-state sandbox (DL-269)

`examples/channel-servers/tests/` spawns the REAL channel server, and the server's
`markerPath()` falls back to the ambient environment
(`${SOCKET_PATH}.FAILED` under `unix`, else `${XDG_RUNTIME_DIR || os.tmpdir()}/…FAILED`).
A seat exports `BRIDGE_CHANNEL_SOCKET` pointing at its LIVE socket, so a child spawned with a
plain `{...process.env}` binds it, gets `EADDRINUSE`, and writes a `.FAILED` deafness marker
beside a HEALTHY socket — the exact false signal the marker mechanism exists to make
trustworthy. That is measured history, not a hypothetical (DL-237(e)).

- **Every test file in that directory imports `./live-state-guard.mjs` first.** The guard
  neutralises all four channel-addressing inputs at import — before any case runs — and
  registers an `after()` hook that snapshots the seat's real `$XDG_RUNTIME_DIR` and FAILS the
  run if it moved. Add the import to any new file in that directory; per-test scrubbing does
  not close the gap, because nothing notices a test that forgets it.
- **The assertion is the point, not the redirect.** The two pre-existing suites already
  scrubbed their child env — one by denylist, one by allowlist — and both were clean when
  measured. Neither could tell you when it stopped being clean.
- **`live-state-guard.test.mjs` is its positive control**, including the overwrite-in-place
  case: a name-set compare reports a run clean when a false marker is written OVER a stale
  one, which is exactly the state a previously-deaf seat is in.
- **Snapshots record `(mode, size, mtimeNs)`, via `lstat`** — not the name set, and not
  following symlinks.
- The equivalent python-side contract lives in `bin/test_check_channel_snapshot.py`'s
  `setUpModule`/`tearDownModule`. The two are separate per-language authorities; they must
  move together when the contract changes.

## Ports handed to a child process (channel-server tests)

A port a test passes to a child, for the child to bind or as one nothing listens on, comes from
`unusedPort()` in `examples/channel-servers/tests/ports.mjs`, never from a `listen(0)` that was then
closed. `node --test` runs the files concurrently, and any file's `listen(0)` can be handed a port
another file has just closed. The child then finds it held (`port … held by PID …` from the
launcher), or a request meant to be refused reaches a stranger. `unusedPort()` draws from below the
kernel's ephemeral range, which `listen(0)` never hands out. The range is read from the kernel on
Linux and macOS and otherwise assumed to start at 49152. A test that binds `listen(0)` and keeps the
listener open for as long as the child uses the port has no race and needs no change. A holder the
test expects to be killed, with its port then free for the child, does not: it takes an
`unusedPort()`, as the launcher's reclaim cases do.

## Database configuration

`phpunit.xml` pins the test environment — but *how strongly* differs per key, and the
difference is deliberate:

```xml
<!-- Overridable from the environment on purpose: the MariaDB matrix. -->
<env name="DB_CONNECTION" value="sqlite"/>
<env name="DB_DATABASE" value=":memory:"/>
<!-- Pinned against an ambient value, which takes BOTH entries. -->
<env name="BRIDGE_INSTALL_SUFFIX" value="" force="true"/>
<server name="BRIDGE_INSTALL_SUFFIX" value=""/>
```

⛔ **`force="true"` alone does not make a pin win against an exported variable** (card#7474).
PHPUnit's `PhpHandler::handleEnvVariables()` honors `force` by writing `putenv()` and `$_ENV`,
and never touches `$_SERVER` — where an exported variable lands under this build's
`variables_order=GPCS`. Laravel resolves `env()` through Dotenv's repository, whose
`DEFAULT_ADAPTERS` are `ServerConstAdapter` **then** `EnvConstAdapter`, so `$_SERVER` is read
first and the forced pin loses. Measured, with `REDIS_DB=9` exported against a forced pin of
`13`: `getenv()='13'`, `$_ENV='13'`, `$_SERVER='9'`, `env()='9'`, `config()='9'`. A `<server>`
entry — written unconditionally by `handleServerVariables()` — is what closes it, and with the
pair in place the same run reads `13` at every layer. This is the mechanism behind G-017's
older finding that forcing a value here did not fix an operator's export.

So the two entry kinds buy different things: `<env … force="true">` is what **child processes**
and `getenv()` readers inherit; `<server>` is what `env()`/`config()` resolve **in this
process**. A `.env` defeats neither — Laravel's Dotenv repository is immutable and phpunit has
already written by the time bootstrap loads the file, so a `.env` value loses to an unforced
pin too (measured; it is *not* the vector G-013 attributes it to).

`Tests\Unit\PhpunitConfigPinTest` guards the pairing: two copies of one value, with `$_SERVER`
read first, means a value edited on the `<env>` line alone would be silently ignored.

`BRIDGE_INSTALL_SUFFIX=""` is not decoration. The install-suffix crosstalk guard fires when the suffix in the environment doesn't match the DB name. A deployed worktree's `.env` may have `BRIDGE_INSTALL_SUFFIX=-dev`, which would cause the guard to throw against the `:memory:` test database. The empty override neutralizes it. `InstallGuardTest` sets the suffix explicitly per-test to exercise the guard logic directly.

## CI

`.github/workflows/laravel-tests.yml` — the `Laravel Tests` workflow — runs these checks in two jobs. After a merge to `dev` a third job, `already-green`, runs first and the two are skipped when it proves that the pull request already passed this workflow on exactly the same files (DL-526; `bin/already-green.sh` owns the proof). In any doubt they run, and so they do on "Re-run all jobs". Nothing is skipped on a pull request or on `main`.

**Job 1 — `PHPUnit + Pint + PHPStan (SQLite)`:**
- Push to `main`/`dev`; pull requests to `main`/`dev`
- Runs on the PHP and Node versions `.github/actions/setup-app` pins (Node because PHPUnit runs `bin/gen-client-capabilities.mjs`), `pdo_sqlite` + `pdo_mysql` extensions installed. The job **label** carries no version on purpose — it's a required-status-check identifier pinned in `dev`/`main` branch protection, so renaming it must be done together with a `gh api` branch-protection contexts update (see DL-040), not in a routine PR.
- Checks out the **whole history** (`fetch-depth: 0`) and first runs `node bin/gen-client-capabilities.mjs --check` — is `resources/client-capabilities.json` what the history of `examples/channel-servers/` derives (DL-425)? It lives in this job, and not in the path-filtered channel-server workflow, so a PR touching only the table or the generator is checked too, and a red blocks the merge.
- Pint style check, PHPStan level 7 through `bin/phpstan.sh` (its scope is `phpstan-laravel.neon`'s own `paths`, which say why each file is there), the doc-sync gate (`bin/check-doc-refs.php` — each run prints the surface every rule actually read, and that is deliberately not copied here: every rule's surface is narrower than its name, so a restatement drifts), then the PHPUnit suite against SQLite `:memory:`, in parallel processes (DL-524) through `bin/paratest.sh`, whose header says how many

**Job 2 — `PHPUnit (MariaDB ${{ matrix.mariadb }})` (matrix: `["10.6", "11"]`):**
- Spins up a `mariadb:<version>` service container matching the production driver versions
- Overrides `phpunit.xml`'s SQLite defaults via real environment variables (`DB_CONNECTION=mysql`, `DB_HOST`, etc.)
- Grants the test user the databases named `agent_webhook_bridge_ci_test_*`, and no other new one, so that each test process can create its own
- Runs the full PHPUnit suite against the live MariaDB through the same `bin/paratest.sh` (DL-525) — no subset, the same suite

`.github/workflows/dependency-audit-selftest.yml` — the `Dependency-audit selftest` workflow, on every push to `main` and on pull requests to `main`/`dev` that change a file it tests (its `paths:` list):
- Runs each suite in `.github/dependency-audit/`, each with `--workflows .github/workflows`: `dependency-audit.selftest.sh` and `dependency-audit-sources.selftest.sh` extract the shell of the scheduled dependency audit (`dependency-audit.yml`, called by `dependency-ref-matrix.yml`), and `dependency-advisory-notices.selftest.sh` and `dependency-advisory-notices-shape.selftest.sh` that of the notices workflow (`dependency-advisory-notices.yml`) and the YAML around it. Each runs the shell verbatim against the vendored fixtures beside it, with no network, and sources `dependency-selftest-lib.sh` beside it. Every step after the first runs even when an earlier one failed. It is **not a required status check** on `dev` or `main`, so a red run here does not block a merge on its own. It is a workflow of its own, not a job in `laravel-tests.yml`, because `GenClientCapabilitiesTest` holds every test job in that file to running PHPUnit with the shared setup.
- The callee, the suites, their library and their fixtures are refreshed from the coord plugin's v0.90.0 `templates/security/`, and the caller and the notices workflow from v0.89.0, so a refresh diffs against those template versions. The plugin's `docs/DEPENDENCY-AUDIT.md` owns the audit's rules: § Accepting one advisory for the acceptance input (`ACCEPT_FILE`, `.github/dependency-audit-accept.json`), which turns one advisory's unreadable range into a printed `NOTICE[ACCEPTED]` at the versions it lists, and § Advisory notices for the issue the notices workflow keeps per advisory, labelled `dependency-advisory` (DL-510). The differences a refresh must keep:
  - **The CUSTOMIZE values:** the pinned osv-scanner install (version and SHA-256), `OSV_SCANNER_BIN` required from that step rather than defaulted, the callee job's `timeout-minutes: 30`, the caller's cron (`41 6 * * *`), its `uses:` slug and the report job's `timeout-minutes: 5`.
  - The callee's comment naming its selftest gives this repo's path, `.github/dependency-audit/dependency-audit.selftest.sh`.
  - The fixtures leave out the template's `shipped-imports/` trees: they belong to `npm-shipped-imports.selftest.sh`, which this repo does not vendor. The fixtures' README is the template's, unedited, so it still describes them.
  - The selftest workflow passes `--workflows .github/workflows`, since the suites here sit in `.github/dependency-audit/` rather than beside a `workflows/` directory.
- `.github/dependency-audit-accept.json` has no code owner, because this repo has no CODEOWNERS file. An entry there reaches `dev` only through PR review.

`.github/workflows/quality-ratchet.yml` and `.github/workflows/storage-cost-guard.yml` are the coord plugin's workflow templates, adopted as shipped (card#12616). Each file's header owns what it reds and how to fix a red; this section does not restate them. The ratchet measures only the code a PR adds. On a PR to `main` its rule findings become warnings; measurement failures still fail. This repo's edits are `RATCHET_EXCLUDE` (the C# globs dropped, since `bin/` here is source) and `RATCHET_REPORT_BASES`, which `/coord:update` renders. The `WHICH RUNNER` paragraph in the headers of these two files and `.github/workflows/continue-on-error-guard.yml` and their jobs' `runs-on: ubuntu-latest` line are this repo's too: the templates' own `runs-on:` reads a runner variable, and these copies read none. Keep all of these on a refresh.

`.github/workflows/dl-traceability.yml` is the coord plugin's DL-traceability gate, from v0.90.0 `templates/traceability/` (card#14170); its exemption lists were reviewed and kept as shipped. The plugin's `docs/DL-TRACEABILITY.md` owns what it reds, its exemptions and how a copy is refreshed (re-copy, never hand-patch an arm). Its selftest sits unedited at `.github/dl-traceability/dl-traceability.selftest.sh` and the workflow's own `selftest` job runs it on a PR that changes the gate or the suite, and on every push to `main`/`dev`. Run it locally the same way, with the gate's path, since the suite's default looks for `workflows/` beside itself: `bash .github/dl-traceability/dl-traceability.selftest.sh .github/workflows/dl-traceability.yml`. On a refresh, re-copy both files and keep this repo's edits to the workflow: the `push:` trigger, the gate job's `if:` that skips it on a push, and the `selftest` job's `SELFTEST` path, `runs-on: ubuntu-latest` and `timeout-minutes: 10`.

`.github/workflows/shared-files.yml` runs agent-board-toolkit's `pin-check` action, SHA-pinned, on every pull request. It fails when a file copied unchanged from the coord plugin no longer matches the checksum in the `PIN` file of its directory, or when a listed file or a `PIN` is missing. The workflow lists each `PIN` by name, so a new one must be added there. `tests/Feature/Workflows/SharedFilesTest.php` checks that wiring: every `PIN` under `.github/` is listed, the action is pinned by full SHA, the checkout keeps the default ref, the check runs on every pull request without a filter or an `if:`, and its token can only read contents. Each `PIN`'s header says where its files come from and how to move it to a new version. `bin/pin-check --help` at the pinned SHA owns the format and what the check does not catch, for example a `PIN` that is itself out of date. The `pr-body-lint` job keeps its own check of its `PIN`, which stops it from running files that do not match.

The wait-for-CI discipline before self-merge is owned by [`CLAUDE.md`](CLAUDE.md) standing rule 5 (card#5575; deliberately not restated here). What this section owns is the driver lesson from the Python-era `test_db_mariadb.py` incident: a local SQLite-only `vendor/bin/phpunit` run passing does not guarantee CI green when a MariaDB job exists. Driver-specific behavior (transaction semantics, `UNIQUE` constraint timing, `JSON_VALID` enforcement, timestamp precision) only surfaces under the real engine.

### Running MariaDB tests locally

```bash
docker run -d --name bridge-test-mariadb \
  -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=agent_webhook_bridge_ci \
  -e MARIADB_USER=ci_user -e MARIADB_PASSWORD=ci_user_password \
  -p 3306:3306 mariadb:10.6
# wait ~10s for the healthcheck
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 \
  DB_DATABASE=agent_webhook_bridge_ci DB_USERNAME=ci_user DB_PASSWORD=ci_user_password \
  vendor/bin/phpunit
# In parallel, as CI does: run the GRANT of laravel-tests.yml as root first, then bin/paratest.sh.
docker rm -f bridge-test-mariadb
```

## Tool runs outside the suite

Run by hand, each at the trigger its comment names; none is part of `vendor/bin/phpunit`.

```bash
python3 bin/coord-mirror-parity.py --corpus docs/coord-lane-parity-corpus.json
                                                    # DO THE TWO COPIES OF ONE RULE STILL AGREE? (DL-421)
                                                    # Runs a PUBLISHED behaviour corpus against the COORD
                                                    # framework's own Python, imported from source — the far-end
                                                    # half of the lockstep contract for the two mirrors in
                                                    # app/Bridge/Writeback/ that the bridge cannot import.
                                                    # ⛔ NOT in CI (CI has no coord plugin): run it on a coord
                                                    # bump. 0 = agreed · 1 = DRIFTED · 2 = could not measure,
                                                    # never read as agreement. --control shows it fail.
                                                    # The bridge-side half IS in CI and reds BOTH ways — read
                                                    # each corpus's own not_checked_by_this_repo for the bound
bin/kb-owner-parity.sh --corpus docs/kb-roster-uid-parity-corpus.json --toolkit <toolkit checkout>
                                                    # the same half for the bridge's two PORTS of the TOOLKIT's
                                                    # owner rules (kb_url_host, the roster kanban_user_id read —
                                                    # card#10869 / DL-439): sources that checkout's lib and runs the
                                                    # corpus through its own functions. NOT in CI; run it on a
                                                    # toolkit bump. Same 0 / 1 / 2 exit meaning; --control.
bin/card-text-parity.sh --corpus docs/card-text-parity-corpus.json --toolkit <toolkit git checkout>
                                                    # the same half for the bridge's PORT of the toolkit's plain-language
                                                    # card-text checks (card#11987): every vector through that checkout's
                                                    # own `kbcard title-check` / `description-check` (the derivedTags
                                                    # vectors through its sourced `_kbc_derived_tags`, card#15472), plus
                                                    # the vendored rule file against its pinned commit (needs git
                                                    # history). NOT in CI;
                                                    # run it on a toolkit bump. Same 0 / 1 / 2 exit meaning; --control.
git fetch origin dev && node bin/gen-client-capabilities.mjs
                                                    # regenerate resources/client-capabilities.json after ANY change to
                                                    # the channel server's TOOL_DEFINITIONS (DL-425). The fetch is not
                                                    # cosmetic: the generator reads versions off refs/remotes/origin/dev,
                                                    # and a STALE local origin/dev is not detected — it silently derives
                                                    # from whatever that ref last pointed at (there is no cheap local
                                                    # signal for "behind the real dev"; CI always has a live fetch, so
                                                    # `--check` there is authoritative regardless). --check is a step of
                                                    # the required SQLite job: 0 = current · 1 = stale · 2 = could not
                                                    # measure (a shallow clone, a missing origin/dev, a landed commit it
                                                    # could not evaluate, or a version LOWER than one dev already
                                                    # introduced — versions only move forward: undo a release with a
                                                    # forward bump, never a revert; DL-425 Decision 1a)
python3 bin/build-client-pack.py --verify-commit HEAD
                                                    # does this tree still build a channel-server client pack?
                                                    # Writes nothing. A publishable pack is built only from a
                                                    # release tag (--ref v<X.Y.Z> --out <dir>); the script's
                                                    # docstring owns the pack format and refusals (DL-428)
```

## What to test where

| Adding... | Test it in... |
|---|---|
| A new `WebhookAdapter` | `tests/Unit/Adapters/<Provider>AdapterTest.php` (parsing + HMAC shape) + `tests/Feature/Webhook/WebhookReceiveTest.php` (end-to-end status codes) |
| A new classifier | `tests/Unit/Classifiers/<Name>ClassifierTest.php` (classify output shapes) |
| A new handler | `tests/Feature/Handlers/<Name>HandlerTest.php`; use `Http::fake` for outbound HTTP |
| A new `bridge:*` Artisan command | `tests/Feature/Console/BridgeCommandsTest.php` (or a dedicated file); use `$this->artisan(...)` |
| A new format validator | `tests/Unit/Validation/ValidatorsTest.php` |
| A new config field | `tests/Feature/Config/AgentConfigTest.php` |
| A bug fix | a regression test that fails before the fix, passes after. Cite the bug in the test docstring. |
| A security-sensitive change | additional regression tests for the attack surface (e.g. `WebhookReceiveTest` covers path-traversal scope, empty secret, relative secret_dir) |
| A change to `bridge:check`'s output, or a refactor of it | see § The `bridge:check` golden harness below — a behavior-preserving refactor is checked by the golden files, an intended change regenerates them |
| A `Check` migrated into the DL-242 registry | `tests/Unit/Bridge/Check/Checks/<Name>CheckTest.php`, scoped to **the legs the golden suite cannot reach** — `catch` arms, `switch` arms, and any leg needing an unreachable backend or a controlled HTTP outcome. Do NOT re-cover golden-measured legs: the golden files pin the operator-visible line, which is the stronger measurement. Every absence assertion needs a witness that the check ran |
| A change to what reaches the console for EVERY command (the output choke, DL-393) | `tests/Feature/Console/OutputChokeTest.php`, which runs a real `php artisan` SUBPROCESS and asserts the raw stdout and stderr bytes. An `Artisan::call()` / `$this->artisan()` test enters through `Kernel::call()` and never reaches `handle()`, where the uncaught-exception render happens. ⚠ Since DL-393 `Artisan::output()` is stripped too, so a test that only asserts a control byte is ABSENT through it can no longer tell whether a producer escaped the byte. Pair it with the presence witness of the escaped form (`AssertsNoLiveControlByte::assertForeignValueEscapedInto()`). ⚠ `$this->artisan()` binds its own mocked `OutputStyle` in the container, which replaces the wrapped output: that path is not choked. A pty-level claim (an interactive renderer's actual bytes on a real terminal) is NOT something PHPUnit measures — DL-393 Decision 8 was verified with a throwaway `pty.fork()` script, not a committed test; take that on the DL's word, not a suite run. |
| A change to `bridge:check`'s per-finding severity marker (DL-393 Decision 8) | `tests/Feature/Console/Check/SeverityMarkerTest.php` pins the `FAIL: `/`WARN: `/`UNVALIDATED: `/`OK: ` prefix against the real renderer and checks that the `--format=json` document carries none of the four tokens, with `message` witnesses beside the absences. ⚠ It does NOT pin that document's bytes, and nothing does: `CheckJsonContractTest` asserts key sets, schema and counts and deliberately not the `message` strings, and the document passes the choke like every other write (`docs/check-json-contract.md` §2). Regenerating `tests/Fixtures/check-golden/*.txt` after a change here needs the WHOLE-corpus diff checked line-for-line against the marker alone — a script, not a skim — because every fixture that prints a finding changes. |
| A structural coverage / census class over the source tree | read the source through `Tests\Support\SourceScan`, never a fresh walk of your own; a file population narrower than `app/` needs a minuted reason — see § *Structural coverage classes derive ONE population* |

## The `bridge:check` golden harness (DL-242)

`tests/Feature/Console/Check/CheckGoldenTest.php` captures `bridge:check`'s exact stdout + exit
code into `tests/Fixtures/check-golden/*.txt`, one file per install shape (the harness owns how
many; a count restated here is a second copy that drifts on the next fixture — the general rule
is `CLAUDE_CONVENTIONS.md` § *Derived figures*, DL-350, and this is one application of it). The
fixtures are in the `*Fixtures` classes of `tests/Support/CheckGolden/`, one class per family, and a
new one goes into the class of its family as one `GoldenFixture`: its name, its setup and its subjects. It exists because
the DL-242 Check-registry migration holds stages 0–7 to a byte-identical output contract; it is
what turns that from an intention into a measurement.

- **A refactor that reds a golden file changed behavior.** Fix the code — do not regenerate.
- **A change that is MEANT to alter output** regenerates with `UPDATE_GOLDEN=1 vendor/bin/phpunit
  --filter test_golden_output tests/Feature/Console/Check/CheckGoldenTest.php`, and the regenerated
  files are then **read in the PR diff**: they are the operator-visible change, and reviewing them
  is the point.
- **A fixture must pin every host input it touches.** `bridge:check` reads the ambient host
  directly, and one of those reads is verdict-bearing (`$COORD_CONFIG` produces two *different
  diagnoses*, so it is pinned, never normalized). `Tests\Support\CheckGolden\PinnedHost` owns the
  env pins and `GoldenInstall` owns the `bridge.*` config — including keys that look declared but
  resolve from the deployed `.env` on an operator box (`default_agent`, `receiver_base_url`).
  Anything unpinned makes the golden file a property of the machine that wrote it.
- **A fixture must PROVE it reaches its subject, and that is mechanical, not a review habit.** A
  golden file is captured once and thereafter only ever compared against ITSELF, so a fixture that
  never reached the install shape it is named for is indistinguishable from one that works — it
  just pins some other, healthier output forever. Three were in exactly that state with three
  unrelated causes (card#5552). Every fixture therefore declares at least one substring its render
  must CONTAIN, in the `subjects` of its `GoldenFixture`, asserted against the capture in the same
  data-provider run and deliberately AFTER the golden compare — so a `UPDATE_GOLDEN=1` regen cannot
  mint a fixture that measures nothing. A fixture whose subject is an ABSENCE declares that in
  `absent` as well, never instead: a notContains alone is satisfied by an empty capture,
  so every fixture carries a positive subject too. `test_every_fixture_declares_a_subject` refuses
  an empty list, and `test_the_golden_files_and_the_fixtures_name_each_other` a golden file without a
  fixture, so neither the declaration nor the fixture can be left out.
- **Two golden files with the same bytes are one measurement, not two.** Byte-identical fixtures
  red unless the pairing is declared in `CheckGoldenTest::CONTROL_PAIRS`, and a declared pair must
  STILL be identical — a pairing that has quietly stopped holding is a defect in the other
  direction, so the allow-list is asserted both ways rather than being an escape hatch. The one
  legitimate pair exists because its value is the DIFF against a third fixture, not its own bytes.
- **A green golden suite is not full protection.** `docs/check-golden-coverage.md` names, by
  mutation, the predicates in `CheckCommand` that flipping changes no golden file. Read it before
  concluding a `bridge:check` refactor is covered.
- **A coverage claim names the scope it was MEASURED at, and the two scopes have two different
  instruments.** *Fixture scope* — "no golden fixture renders X" — comes from a grep of
  `tests/Fixtures/check-golden/`, because that corpus is text; it licenses nothing about the rest
  of the suite. *Whole-suite scope* — "nothing else asserts X" — comes only from a MUTATION:
  change the arm, run the whole suite, and the set that goes red **is** the measurement set. A
  grep cannot answer it in either direction, because a command-level test reaches the same arm
  through a config key that names no symbol — so a symbol-keyed selector reads clean while the
  behavior is covered. Claims measured at fixture scope and stated at whole-suite strength are
  the defect this rule exists to stop (card#5551); the rule is mechanical on purpose, because
  awareness of it was measured to be insufficient.
- **A BATCH mutation measures ATTRIBUTABLY, not exclusively — say which you ran.** Mutating many
  arms in one suite run is the affordable form (one run instead of N), each to its own
  severity-preserving sentinel so exit codes cannot move and mask a result. Attribute each arm's
  red set by the failing test's EXPECTED STRING, never by grepping the sentinel — that token both
  over-counts (a token inside a dumped-output diff is not an assertion) and under-counts
  (truncated diffs). What a batch run cannot distinguish is a test observing TWO mutated arms: it
  reds once and is attributed to one of them. So "nothing else observes this arm" out of a batch
  run means *no other test asserts that arm's message* — confirm no cross-arm message overlap in
  the same pass, or re-run the arm alone before stating it any more strongly.
- **`docs/check-golden-coverage.md` enumerates `CheckCommand`'s predicates and nothing else.** A
  migrated check's predicates are not in it and cannot become so, so a comment claiming
  membership in its disclosed-gap list is false by construction rather than merely stale — state
  the fixture-scope fact instead. Absence from that file was never protection either way.
  **CI enforces this** (`bin/check-doc-refs.php`, third rule): under `app/Bridge/Check/`,
  `tests/Unit/Bridge/Check/`, `tests/Support/CheckGolden/` and `tests/Feature/Console/Check/`, a
  comment block naming that file — or the bare phrase "disclosed gap" — must also say what naming
  it does not buy. Satisfy it by stating the bound in the SAME SENTENCE as the mention (that the
  committed numbers were measured in `CheckCommand::handle()`; the rule looks for `handle()`), or by drawing the consequence anywhere in the
  block: that absence from it is not protection, that it does not speak in either direction, or
  that the leg was never a disclosed gap. The rule is a whitelist on purpose — an unrecognised
  wrong sentence would pass silently, where an unrecognised right one merely fails loudly. It
  gates the copy-a-neighbour path that minted fifteen of these at once, **not** the truth of any
  individual claim: a false claim carrying a sanctioned sentence still passes.

## Structural coverage classes derive ONE population (`Tests\Support\SourceScan`)

Several tests here are not behavioural — they are **census instruments** over the source tree. They
answer "is every X in this repo accounted for?", where a MISS is silent: the suite goes green over
the site nobody listed. Among them — and a named list here is a lead, not the membership (`command grep -rl 'SourceScan::' tests/` is) —
`GetCardTenantCheckCoverageTest` (every `->getCard(` in `app/`),
`WritebackRefusalSignalCoverageTest` (every bare `Log::warning`/`Log::error` in the writeback
handlers, and every read of a card's `board_id` in `app/`), `PinnedFieldWriteCoverageTest` (every
`->patchCard(` in `app/`, against the DL-342 pinned-field rule) and `WritebackSuccessBoardRecordTest`
(a kanban write made under the DL-009 mapped-board regime) derive their
population THROUGH the shared primitive. ⛔
**They are not the whole census population of this repo** — see *The un-migrated remainder* below
before you conclude that a class you are reading is out of scope for the rule.

**Read the source through `Tests\Support\SourceScan`, never through a walk of your own.** That
class owns the shapes:

- **`codeLines($source)`** — the LINE walk, for a regex-per-line census. It skips lines that open
  or continue a comment; its bound (a trailing comment on a code line is not skipped) is in its
  docblock, and it fails LOUD — an extra site the caller must account for.
- **`sitesInApp($siteAt)` / `sites($source, $file, $siteAt)`** — the TOKENIZED walk over the whole
  of `app/`. The caller supplies a PREDICATE over tokens and gets back sites keyed
  `<path under app/>::<enclosing function>#<ordinal>`. Comments, docblocks and string mentions are
  excluded by construction rather than by a regex the next spelling walks past, and the key never
  carries a LINE NUMBER — an offset pin reds on an unrelated docblock edit, and its only
  remediation ("re-derive the offsets") is the same action that absorbs a real new site.
- **`withoutComments($source)`** — the source with each comment replaced by a space, for a census that
  counts a literal spelling with `substr_count` or a regex.
- **`phpFilesUnder($dir)`** — the FILE walk `appFiles()` is spelled through, for a census whose
  population spans trees other than `app/` (`ConfigDefaultsDefinedOnceTest`'s `SCANNED_DIRS` names
  its trees, and it feeds each file to `sites()`).

⛔ **A hand-written glob plus a STATED BOUND for everything outside it is a declaration with no
check, and this repo has paid for it.** Two classes police the two ends of ONE tenant boundary;
while they derived two different populations — one walking all of `app/`, the other a pair of
globs — a board compare in `app/Bridge/Tools/` was outside both, and it was found by the class
whose population was the tree, not by the bound that disclosed it (card#8440 → card#8530). If the
population you need is "everything in `app/`", say so in code — `sitesInApp()` is that spelling.

⚠ **A narrower FILE population is not forbidden; an UNMINUTED one is.** The minuted ones:
`WritebackRefusalSignalCoverageTest`'s LEVEL-keyed leg globs the
`Kanban*Handler.php` files under `app/Bridge/Handlers/` because its subject — a bare `Log::warning`/`Log::error`
that should have been a paired alert — is a property of the writeback handlers (DL-274/DL-285), and
`WritebackSuccessBoardRecordTest` globs the writeback surface for the same kind of reason — its
subject is a kanban write made under the DL-009 mapped-board regime, and the board-tools door sits
outside that REGIME rather than merely outside a directory list. ⛔ **Neither clause here is either
class's SCOPE — each class's own docblock is, and both carry theirs** (`WritebackSuccessBoardRecordTest`'s
*STATED BOUNDS*, narrower and longer than this § should ever restate: it names what a write in
`app/Bridge/Tools/` is outside, and why). Read the scope there; what belongs on this page is only
that each narrowing was MINUTED, never a second copy of what it says. Both still do their SCANNING
through `SourceScan::codeLines`. What is forbidden is the shape card#8530 paid
for: a glob chosen because it was the code in front of the author, carrying a STATED BOUND for
everything outside it. ⛔ **That bound was measured, not hypothetical** — the old KIND leg globbed
handlers by NAME (`Kanban*Handler.php`), so a scratch handler named off-pattern was invisible to it
exactly as the `app/Bridge/Tools/` compare was.

Another minuted narrowing, which reads through PhpParser rather than `SourceScan`:
`BoardMoverCatalogTest` (DL-405). It walks `SourceScan::appFiles()` and keeps a class by what the class
DECLARES (its namespace, or the writeback interface it implements), never by its file name. It reads
the kept files with PhpParser, because what it checks is a key inside a call's ARGUMENT (a
`catalog_id` in a context array, possibly on the far side of a `+`). That is a parse question, and a
token predicate cannot answer it. `tests/Support/BoardMoverCatalogCheck.php`'s docblock owns the scope.

**When the answer for a site is "yes, and that is fine", DISPOSITION it — do not narrow the
population to exclude it.** A disposition list entry names the SUBJECT the site reads and why it
is not the thing being policed; a narrowed population reports clean over a question nobody asked.
Both directions of set equality, always: a new site reds, and so does a disposition whose site has
gone (a stale exemption is its own defect).

**Every census instrument owns a fixture control**, because its expectation is satisfied by a
scanner that has stopped matching. The control asserts BOTH directions on a source string whose
answer is known — real sites found, prose and near-miss spellings skipped.

### The un-migrated remainder

⛔ **The rule above is the STANDARD, not a description of this tree.** For example,
`ExemptCallerSendersTest` and `SeatClientEventsNoWriterTest` (both `tests/Unit/ClientUpdate/`) still
walk `app/` themselves: they extend `PHPUnit\Framework\TestCase`, where `SourceScan`'s
`base_path()` has no application to ask, and the first also reads `.py` and `.sh` files under
`bin/`. ⚠ Do not read their existence as licence: an un-migrated walk is where the next
silently-narrow population comes from.

⚠ **The FILE WALK is not the only un-hoisted half. The call-site PREDICATE is the other**, and
`SourceScan::methodCallAt()` is where it is now spelled — with only card#10063's own copy bound to
it, and no other census migrated onto it yet. Census classes under `tests/` still carry their own
`T_STRING` + `T_OBJECT_OPERATOR`/`T_NULLSAFE_OBJECT_OPERATOR` + `'('` triple; migrating them is
owed and is its own change, not a rider on whichever card touches one next. Re-derive the same way
as below, and read the output as LEADS — the spelling appears in predicates that are not this shape
at all (an EXCLUSION of member access, a static-call arm), so each hit is a file to read:

    command grep -rln 'T_NULLSAFE_OBJECT_OPERATOR' tests/ | xargs -r grep -L 'methodCallAt'

**Re-derive the remainder; do not trust a list written here** — a hand-written member list is how
this § came to tell the next author that the class they were about to copy was out of scope. What
follows is a starting point for that re-derivation, not the population:

    command grep -rln 'RecursiveIteratorIterator\|glob(' tests/ \
      | xargs -r grep -ln "app/\|app_path(" | xargs -r grep -L 'SourceScan'

⛔ **Its output is a LEAD LIST, and a clean run of it discharges nothing.** What it prints is what
three greps say: a file that globs or recurses, names the tree, and does not mention the primitive.
That makes each one a real LEAD — read it and confirm the walk; a `glob()` over a fixture directory
in a file that separately mentions `app/` would print here too. And what it cannot tell you at all
is that there are no OTHERS, because it keys on SPELLINGS — a walk naming the tree some third way, or
a class going through `SourceScan` for one leg and its own walk for another, is outside its reach
by construction. **The stage-2 alternation is in there because that blind spot was LIVE, not
hypothetical:** keyed on `'app/'` alone this recipe missed a classifier census that spells the tree
`app_path(`, while the sentence above it told the reader an empty result meant the remainder was
gone. Reading a recipe's silence as coverage is the same defect as reading a stated bound as a
check — the one this whole § exists to stop, re-minted by the § itself.

## Anti-patterns to avoid

- **Tests that mock `DispatchService` from `WebhookDispatchTest`.** The dispatch loop's interaction with the DB and handlers IS what's being tested. Use `RefreshDatabase` + real tmp config dirs.
- **Tests that don't fail before a fix.** A regression test that passes at commit time doesn't catch the regression at merge time. Verify the fix-then-revert cycle locally.
- **Tests that depend on test ordering.** Each test gets a fresh in-memory SQLite and a fresh tmp dir of its own. Don't write to `~/.config/...` from tests (would leak across runs and into real installs).
- **Handing `sys_get_temp_dir()` itself to code that enumerates a directory.** The temp root is shared and world-writable, so `bridge.config_dir`, a `SubscriptionRegistry`, or any `glob('*.yml')` sink pointed at it parses whatever a co-tenant OS user left in `/tmp` — the suite then reds (or, worse, goes green for the wrong reason) as a function of the box rather than the branch. Always give such code a dir the test owns: `TempPath::unique('<prefix>')`, created in `setUp()` and `File::deleteDirectory`d in `tearDown()`. The same applies to a test asserting a file is ABSENT: assert it over a dir you created, so absence is by construction rather than by luck.
- **Stating a COUNT / ABSENCE / ORDERING / EXCLUSIVITY claim in a test's name and asserting it with `expectsOutputToContain()`.** That matcher answers exactly one question — *does this substring appear at least once?* — so it is satisfied by a doubled line, by a caption printed beside a wrong number, and by a row the command emits unconditionally. A test whose NAME says *collapses* / *deduped* / *once* / *only* / *scoped to* / *counts* while asserting only with it is a **false-clean instrument**: it passes when the behaviour it names is mutated away, and the suite reports the behaviour covered (card#7332 found the first, card#7471 audited the class). Assert the property instead — `substr_count()` for an occurrence count, `doesntExpectOutputToContain()` for an absence, `Tests\Support\ConsoleTable::assertRow()` for a metric/count table CELL (never an unanchored substring, which reads a caption). ⚑ **A different defect of the same matcher, and they are easy to conflate:** chaining several matchers against ONE rendered line is unreliable in both directions. `CLAUDE_DECISIONS.md` DL-263 owns the mechanism and the remedy (capture the output instead); this entry is about what a single matcher can express, not about how several interact.
- **An absence assertion with no presence witness beside it, or one whose predicate cannot fire.** Both make the check a decoration. A lone `Http::assertNotSent(…)` / `doesntExpectOutputToContain(…)` certifies whatever replaces the code, including code that stopped doing anything at all — pair it with the positive leg that proves the run reached the behaviour. And a predicate that can never be true is worse than no assertion: the board scope travels as the query TERM `q=board_id=<b>`, which the client percent-encodes, so `str_contains($r->url(), 'board_id=9')` is false even for a request that DID read board 9 — **`urldecode($r->url())` first** (card#7471).
- **Tests for "trivial" code.** A 3-line getter with type hints doesn't need a test. Test substantive behavior; trust the type system for boilerplate.
- **Using `$this->postJson()` when raw-body integrity matters.** `postJson()` re-encodes the array; the HMAC middleware signs the original byte string. Use `$this->call('POST', $uri, [], [], [], $server, $rawBody)` for the receiver suite.
- **Claiming MariaDB behavior from SQLite-only runs.** Driver-specific paths (UNIQUE constraint violation class, timestamp formats, transaction CM behavior) only surface under MariaDB. Run Job 2 locally before declaring a DB-touching fix done.

## Adding a test file

1. Match the source structure: `app/Bridge/<Area>/<Class>.php` → `tests/Unit/<Area>/<Class>Test.php` (pure) or `tests/Feature/<Area>/<Class>Test.php` (needs DB or HTTP).
2. Use `PHPUnit\Framework\TestCase` for unit tests; `Tests\TestCase` for feature tests.
3. Add `use Illuminate\Foundation\Testing\RefreshDatabase;` only when the test touches the database.
4. Verify locally with the full suite (`vendor/bin/phpunit`) before pushing — catches cross-test interactions that focused runs miss.
