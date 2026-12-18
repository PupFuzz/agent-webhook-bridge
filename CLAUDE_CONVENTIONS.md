# Conventions

Naming, layout, comment policy, and stylistic idioms for the bridge codebase. Patterns that "just work" because the codebase enforces them — diverging from these without a documented reason invites churn.

## File and directory layout

```
agent-webhook-bridge/
├── app/
│   ├── Bridge/                     # All bridge-specific PHP. Namespace root App\Bridge.
│   │   ├── Adapters/               # WebhookAdapter contract + per-provider impls (one class per file)
│   │   ├── Classifiers/            # Built-in classifier impls (InboxOnlyClassifier, EventDrivenClassifier)
│   │   ├── Contracts/              # Interfaces: Classifier, Handler, WebhookAdapter
│   │   ├── Dispatch/               # Core data shapes + DispatchService (the synchronous loop)
│   │   ├── Exceptions/             # App\Bridge\Exceptions\*Exception — all extend RuntimeException
│   │   ├── Handlers/               # Built-in handler impls (LogIntentHandler, ChannelPushHandler, …)
│   │   ├── Provision/              # Provisioning support (KanbanProvisionClient, …)
│   │   ├── Support/                # Config parsing, registries, guards, path helpers, validators
│   │   └── Validation/             # Format validators: ProviderName, ScopeId, SocketPath
│   ├── Console/Commands/Bridge/    # Artisan commands: bridge:* (one class per command)
│   ├── Http/
│   │   ├── Controllers/Webhook/    # WebhookController (the synchronous receiver entry point)
│   │   └── Middleware/             # VerifyHmacSignature, EnvelopeSizeLimit
│   └── Models/                     # Eloquent models: WebhookEvent, AgentDispatch
├── config/
│   └── bridge.php                  # Bridge runtime config (config_dir, secret_dir, state_dir, install_suffix)
├── database/migrations/            # Timestamped migration files (YYYY_MM_DD_NNNNNN_<name>.php)
├── docs/                           # Operator-audience documentation
├── examples/                       # Reference classifiers, handlers, sample config, channel servers
├── routes/
│   └── webhooks.php                # /webhooks/{provider} route + middleware stack
└── CLAUDE*.md                      # Indexed for AI-session retrieval. Root CLAUDE.md is the navigation map.
```

## PHP conventions

### Naming

| Construct | Convention | Example |
|---|---|---|
| Classes / interfaces | `PascalCase` | `DispatchService`, `Classifier`, `KanbanAdapter` |
| Methods / functions | `camelCase` | `actorFromEvent`, `dedupCreate`, `subscribedTo` |
| Properties / variables | `camelCase` | `$scopeId`, `$agentName`, `$selfIdentity` |
| Constants | `UPPER_SNAKE_CASE` | `KNOWN_TOP_LEVEL_KEYS`, `ADDITIONAL_CONTEXT_EVENTS`, `PATTERN` |
| Database columns / YAML keys | `snake_case` | `delivery_id`, `scope_id`, `echo_suppression` |
| Artisan command signatures | `bridge:<verb>` | `bridge:inbox`, `bridge:provision`, `bridge:replay` |
| Artisan command classes | `<Verb>Command` | `InboxCommand`, `ProvisionCommand`, `ReplayCommand` |
| Test classes | `<Subject>Test` | `DispatchServiceTest`, `KanbanAdapterTest` |

One class per file. The filename matches the class name exactly (PSR-4).

### Namespace layout

| Location | Namespace |
|---|---|
| `app/Bridge/<Subsystem>/` | `App\Bridge\<Subsystem>` |
| `app/Bridge/Contracts/` | `App\Bridge\Contracts` |
| `app/Bridge/Exceptions/` | `App\Bridge\Exceptions` |
| `app/Console/Commands/Bridge/` | `App\Console\Commands\Bridge` |
| `app/Http/Controllers/Webhook/` | `App\Http\Controllers\Webhook` |
| `app/Http/Middleware/` | `App\Http\Middleware` |
| `app/Models/` | `App\Models` |
| `tests/` | `Tests` |

### Value objects / DTOs

Data shapes in `app/Bridge/Dispatch/` and `app/Bridge/Adapters/` are `final` classes with constructor property promotion and `readonly` on every field. There is no freeze/thaw machinery — plain PHP arrays carry payload; hashability is a non-issue in PHP (DL-001 obsoletes the Python frozen-dataclass pattern entirely).

```php
final class EventDto
{
    public function __construct(
        public readonly string $deliveryId,
        public readonly string $scopeId,
        public readonly string $eventType,
        public readonly ?string $actorId,
    ) {}
}
```

Named constructor `make()` (with sensible defaults) is the pattern for shapes that have optional fields with non-trivial defaults (`ReactionTarget::make`). The `__construct` accepting all fields stays the canonical form.

`toArray()` on a DTO produces the canonical wire shape (inbox JSONL / channel). See `Intent::toArray()`.

### Interfaces (contracts)

Contracts live in `App\Bridge\Contracts`. Each is an `interface`, not an abstract class. Operators implement `Classifier` and `Handler` for custom behaviour; built-in impls live in `App\Bridge\Classifiers/` and `App\Bridge\Handlers/`.

### Exceptions

All bridge-specific exceptions extend `RuntimeException` and live in `App\Bridge\Exceptions\*Exception`. They are `final` classes with no added methods — the message is the contract. The class name identifies the failure category; callers that need to distinguish exception types `catch` the specific class.

### Artisan commands

Command class: `<Verb>Command` in `app/Console/Commands/Bridge/`. Not `final` (Artisan's command resolution doesn't require it, and Mockery-based testing of command internals benefits from non-final).

Signature: `bridge:<verb>` in `$signature`. Options use `{--flag=default : description}` inline documentation.

Return `self::SUCCESS` or `self::FAILURE` (never bare integers) from `handle()`.

### Eloquent models

Models live in `app/Models/`. They follow standard Laravel conventions: explicit `$fillable` (both `WebhookEvent` and `AgentDispatch` use it), typed `$casts` for JSON/timestamp columns, and no business logic — the models are plain Eloquent. The at-least-once write primitive is `DispatchService::dedupCreate()` (a private method on the service, NOT on the models): `$class::create()` → catch `UniqueConstraintViolationException` → refetch — used for both `webhook_events` and `agent_dispatches`. NOT `firstOrCreate` (that is SELECT-then-INSERT and races).

### Migrations

Filename: `YYYY_MM_DD_NNNNNN_<snake_case_description>.php`. Schema changes that add columns get a new migration; never edit a shipped migration. The `down()` method drops what `up()` created.

### Validators

`App\Bridge\Validation\*` classes are `final` with a single `public static function matches(string $value): bool` (or `isValid`). No instantiation — pure static predicates. Used by config loaders and provisioning to reject malformed inputs at the system boundary.

## Code style and static analysis

**Pint** (Laravel preset) enforces formatting. Run `vendor/bin/pint --test` before opening a PR; `vendor/bin/pint` to apply. The `pint.json` excludes legacy directories (`bin`, `lib`, `receiver`, `examples`).

**PHPStan** (via larastan) at level 7, scoped by `phpstan-laravel.neon` to `app/Bridge/**` **plus a handful of individually named files outside it** — that config is the list, and it says on each one why it earned a place; do not restate the scope elsewhere. Run it as `bin/phpstan.sh`, never `vendor/bin/phpstan` directly: PHPStan writes the caller's environment into its cache, so an exported token would land there, and the script runs it with an empty one (its header says what it keeps and why). PHPDoc `@param` / `@return` annotations are required wherever PHPStan can't infer the generic type (array shapes, list vs. array, generics on Eloquent).

No `declare(strict_types=1)` in this codebase — Laravel's own files don't use it uniformly; enforcing it selectively would create a patchwork. PHPStan at level 7 catches the type errors that matter.

## Comments

**Default: no comments.** Identifiers should do the explaining.

Write a comment when the *why* is non-obvious — hidden constraints, subtle invariants, workarounds for specific bugs, behavior that would surprise a reader. Cite the source: a `CLAUDE_DECISIONS.md` DL-NNN entry, a `CLAUDE_GOTCHAS.md` section, or a specific requirement number.

**Anti-patterns:**
- `// Increment the counter` next to `$count++` (restates code)
- `// Used by bridge:replay to re-run dispatch` (rots when callers change)
- `// Fixed bug from PR #42` (belongs in the PR body, not the code)

Worked example of a good comment, from `DispatchService`:
```php
// Refuse to write to a crosstalk-mismatched DB. A misconfig here is a
// 5xx (fail-closed) — kanban-board holds the event and redelivers once
// the operator fixes the install, rather than letting a -dev install
// write into the prod DB (or vice versa).
```
The why (fail-closed, redelivery contract, crosstalk risk) is impossible to derive from the code; the DL citation is load-bearing.

**A `Class::member` citation is a claim, and CI reads it — in the `{@see …}` spelling as well as the backticked one.** `bin/check-doc-refs.php` resolves the MEMBER, not just the class, across every source it scans — `app/`, `tests/`, `docs/`, `bin/` and the root `*.md`, the append-only decision log and CHANGELOG included, where a frozen entry discharges a citation the tree no longer answers for by carrying a removed-marker in an annotation appended beside the original sentence (an alternative the entry says it *rejected* needs nothing). **An annotation discharges only the citations written in the same SENTENCE as its marker**, so an appended one has to repeat the citation it is discharging — as a citation, in either spelling — because "removed in v0.60" at the foot of a long entry names none of them, and a marker that reached the whole line would switch the gate off for every live construct that entry goes on to cite (card#7127). **The harvest was backtick-only until card#7330**, which is why the docblock form is called out here: a phantom cited as `{@see …}` was not reported, not counted, and not distinguishable at the exit code from a tree that had none. What the form does NOT change is the token set — a payload is read exactly when its backticked twin would be, so a pseudo-class (`self::`) or a class-less member name inside the tag is **unexamined**, which is not protection. **Since card#7473 both are also COUNTED** — until then they were absent from the examined half AND from the remainder, so the run's own accounting read as complete over a population defined by what it could answer, and qualifying one such citation MOVED the total instead of moving it between buckets. **card#7496 counted the third such payload, a `{@see SomeClass}` naming a class and NO member** — invisible to the member leg for want of a `::` and out of the FQCN leg's six-doc scope for being written in an `app/` docblock, so it was unread by both legs and in neither's accounting. It is still unexamined; resolving it was measured before it was declined, and on this tree it would have convicted nothing but false positives. Cite the construct you mean; the script's own docblock owns the token shapes and the bounds — including the one those three buckets do not reach, a class-less member whose name is ALL-CAPS — and `--census` prints what a run examined against what it declined to answer.

Class-level docblocks are used for shapes where the field semantics aren't obvious from names alone (`Actor`, `ReactionTarget`, `EventDto`). Method-level docblocks are used when the behaviour has a non-obvious invariant not captured by the PHPDoc type annotations. Trivially-named one-liners don't get docblocks.

## Derived figures

**A number a program can compute is never written down as a number.** Where a tool, a test or a command derives a figure — findings, files, tags, bounds, payloads, fixtures, registered checks, corpus size — that program owns it, and prose names the program instead of quoting its output. This holds on every prose surface an author writes: `docs/`, the root `CLAUDE_*.md`, PHP docblocks, workflow headers, and a tool's own module docstring. **No general check enforces it** (operator ruling, card#8555: no new gate, nothing new may block a merge). CI guards a few specific figures, where one earned it, and the shape of that guard is the point: the fence suite ties the bounds its docstring DISCLOSES to the bounds its `PINS` registry pins **by NAME and not by count** (`assertEqual(disclosed, set(PINS))`), and each pinned bound carries its payloads and their expected directions, so widening a marker reds the named arm rather than moving a total nobody re-reads. Nothing generic reads prose for figures, and DL-350 owns why the broad check was declined — this is a rule an author follows and a reviewer reads for.

**What goes wrong is DRIFT, not invention.** The worked case in this repo was TRUE at the commit that wrote it and false a few commits later: the program recomputes, the sentence does not, and a reader who cannot see the program acts on the stale figure with no way to tell. ⛔ **So writing a FRESHER number is not the fix** — it is the same defect with a longer fuse, and it is the move that has re-minted this class in this repo more than once.

**Two treatments. The first is preferred wherever a reader can follow a pointer:**

- **DELETE it and name the owner.** Say what the figure MEANS and where it is derived — *"the harness owns how many"*, *"how many bounds and payloads there are is `PINS` in `bin/test_check_doc_secret_fences.py`"*. Where a figure must be re-derivable inline, give the **recipe** (`python3 bin/doc-fence-census.py`), never one run's output.
- **GUARD it** — a test that reds when the two copies diverge — only where the consumer genuinely cannot follow a pointer, such as a literal a workflow's shell has to carry inline. A guard is machinery that then needs maintaining itself; do not reach for one where a deletion would do.

**Four things are NOT members, and reading them as members is how a fix round re-mints the class in fresh prose:**

- **A figure checked by its own sentence.** *"Seen to fail four ways"* followed by the four arms is falsifiable without leaving the page. The discriminator is *can the reader falsify this here?* — never the presence of a numeral.
- **A dated observation of a RUN.** A seen-to-fail sentence's count of reddened assertions, a suite baseline, a review round's finding tally: evidence that an experiment happened, not a property of the program. It does not drift, because it was never a claim about today.
- **A record under a heading that dates it.** A released `docs/CHANGELOG.md` section and a merged `CLAUDE_DECISIONS.md` entry are the record of a moment — editing one falsifies history, and a released section is also the published GitHub Release body. Correct those **forward, at the site**: leave the wording exactly as it merged and append an annotation that names the owner and writes no new number. An entry that a merge carried under a released `docs/CHANGELOG.md` heading was never part of that release: move it back under `[Unreleased]` as the changelog gate says, rather than annotating it.
- **A figure inside a QUOTATION of a superseded claim.** A docblock that quotes what an earlier revision of itself wrongly said — *"an earlier revision stated the residual as `exercised on the line channel by all 33 golden fixtures`"* — is carrying the quote precisely because it was wrong. The number is part of the evidence, not a claim about today, and re-syncing it destroys the record of the defect. ⛔ This shape is easy to mistake for a member, because the quoted sentence reads in the present tense; the discriminator is whether the surrounding prose DISOWNS it.

## Logging

Bridge code uses Laravel's `Log::warning(...)` / `Log::error(...)` facade for diagnostics. Library code (services, registries) never configures the log channel — that's Laravel's job via `.env LOG_CHANNEL`. Log messages follow the `bridge <subsystem>: <what happened>` prefix pattern (`bridge dispatch: classifier failed`, `bridge dispatch: handler failed`) so operators can grep by subsystem.

## Git / PR conventions

### Branch naming

`<type>/<card-id>-<short-slug>` for card-backed work — `feat` for new work, `fix` for bugfix-only PRs, `chore` for process/tooling, `refactor` for behavior-preserving restructures, plus `ci`, `docs`, `test`. A code PR with no card still needs a token: CI's `DL traceability` check reds a PR that changes code and carries no card or DL token in its title or head branch (see **The traceability check.** under PR titles below). Leave the id out only on a PR that check exempts. The older `card-<id>-<short-slug>` spelling is still accepted everywhere. ⛔ **No branch spelling closes a card** since card#10850 / DL-436 — a ref carrying a `card` token SELECTS the card, and only the PR title can say the work is done. Read **PR titles** below.

**Base branch:** owned by [`CLAUDE.md`](CLAUDE.md) standing rule 4 (the two-branch model — deliberately not restated here).

### PR titles

`<type>(<scope>): <subject> (closes card#<id>)` for card-backed work. The type/scope half matches the commit-subject convention below; the trailing token is the writeback's correlation key.

⛔ **The `closes` is load-bearing, and leaving it out moves NOTHING.** A merge promotes a card only on **closure evidence**, never on correlation — [`docs/writeback.md`](docs/writeback.md) § *Mention vs closure* owns that rule, and this section deliberately does not restate it. What matters here: a bare `(card#<id>)` is a correlation and never a closure, and since card#10850 / DL-436 **no branch name closes a card either** — not even `card-<id>-slug`, which DL-308 used to accept. So write `closes card#<id>` in the title of the PR that **finishes** the card, and nothing closing on the legs before it — **and every earlier leg needs `[no-close]` in its title, or CI reds it**: `pr-title-lint`'s closure step (below) fails any card-correlating title that carries neither a closing form nor `[no-close]`. Merged with neither anyway, the bridge logs `mention-vs-closure` and the card stays where it is (for a merge from the card's own branch the PR also gets a `no_closing_form` comment saying why). That silent shape ran for **8 consecutive PRs** before anyone noticed (card#8294), which is why it is now checked.

⛔ **PUT YOUR OWN CARD'S TOKEN FIRST, and a `DL-<number>` is not a substitute for it** (card#10031). The writeback SELECTS one card — the head ref's token when the ref carries one, otherwise the title's **LEFTMOST** token — so a title that cites another card *before* its own correlates to the cited one: the merge moves that card and yours never moves. Citing a second card is fine and common; it just goes **after** yours. Closing it there moves nothing: without a DL the writeback moves only the one card it selects, so `closes card#<id>` twice in a title finishes one card and leaves the other where it is (the PR's correlation comment names it — [`docs/writeback.md`](docs/writeback.md) § *A correlation failure is reported on the pull request* says when one is posted). Two cards finish in two PRs, or through a DL that resolves to both — [`docs/writeback.md`](docs/writeback.md) § *Mention vs closure* owns that rule. `pr-title-lint` reds the wrong order now and names the card that would have moved instead. A bare `DL-<number>` stopped satisfying the gate in the same change: a DL alone selects no card (DL-511), so a title carrying only a DL moves nothing. Keep the DL when it is relevant — it simply cannot stand in for the card token.

⛔ **A REVERT is the one PR this convention does NOT apply to, and it is exempt at both layers** (card#8306). GitHub composes a revert by quoting the original's title, so a revert of a PR written to this convention carries `(closes card#<id>)` **for work it undoes** — a claim its author never made. `pr-title-lint` exempts `revert-*` branches from demanding a closure, and the writeback refuses to read one out of the quoted span; [`docs/writeback.md`](docs/writeback.md) § *Mention vs closure* owns the ruling, the nesting case and the way to close a card ON a revert deliberately. Do **not** hand-edit a revert's title to satisfy the convention.

**The check.** [`.github/workflows/pr-title-lint.yml`](.github/workflows/pr-title-lint.yml) § *Require a closure claim on a card-correlating PR* reds any PR that correlates a card and carries no closing form naming it (since DL-436 a card-naming branch no longer passes it), and renders the accepted spellings into its own failure output rather than asking you back here.

**The traceability check.** [`.github/workflows/dl-traceability.yml`](.github/workflows/dl-traceability.yml) reds any PR that changes code and carries no card or DL token in its title or head branch. It exempts a diff in which every changed path is documentation, PRs authored by `dependabot[bot]`, and `sync/`, `release/` and `dependabot/` branches. A CVE or GHSA id also passes it, as an advisory trace that moves no card. The token grammar, the documentation predicate and the failure semantics are owned by that workflow's header and the coord plugin's `docs/DL-TRACEABILITY.md`; they are not restated here. ⚠ **That check is looser than this convention:** it accepts a bare `DL-<number>` as correlating, while the rule above (card#10031) says a DL cannot stand in for the card token. A DL-only title passes `DL traceability` and still breaks the house rule, so put `card#<id>` in the title anyway.

⭐ **A PR that cites a card it deliberately does not finish declares that with the literal `[no-close]` in the title, and BOTH layers honour it** (card#8294 for CI; card#8344 / DL-327 for the runtime). The context-PR case must stay possible or the gate becomes an over-promotion machine. Since card#8344 the marker is no longer CI-only: `pr-title-lint` skips its closure demand **and** the writeback vetoes any closing form in the title on merge, so the card is correlated and stamped exactly as usual and simply not moved. Since DL-436 a leg with no closing form already moves nothing at runtime whether or not the marker is present — but the marker is not optional on this repo: `pr-title-lint`'s closure step reds a card-correlating title carrying neither a closing form nor `[no-close]`, so every earlier leg of a multi-PR card needs it to pass CI. It also suppresses the `no_closing_form` PR comment. ⭐ **A card that must not move on ANY merge — its owner closes it by hand — carries the card-side pin, `no-automove` (or a `block_reason`)**; that is THE hold, and it needs no PR author to remember anything. ⛔ It can only ever **withhold** a move — never cause one — which is why it is not the accept-surface DL-318 declined for the inverse `[close-anyway]` marker; it is also **independent of the card-side pin** (`block_reason` / `no-automove`): both hold, either alone withholds, neither overrides the other. It is a **literal**, not a grammar — `no close intended` is prose and closes the card. [`docs/writeback.md`](docs/writeback.md) § *Mention vs closure* owns the rule.

### Commit messages

Subject line: `<type>(<scope>): <short description>` (matches Conventional Commits).
- `feat(layer-N)`: new feature in a specific layer
- `fix(layer-N)`: bug fix
- `chore(release)`: version bump
- `docs`: documentation-only
- `test`: test-only
- `refactor`: code restructure without behavior change

Body: paragraphs describing what + why (NOT how — that's in the diff). Include test count delta. No AI attribution: no `Co-Authored-By:` trailer, model name or session link.

### PR descriptions

- One-line summary at top.
- "What's in this PR" list of concrete additions.
- "Senior-dev review loop" section listing pass-1 findings + fixes + pass-2 verdict. **Required.** See [`feedback-review-agent-loop-before-pr`](../.claude/projects/-home-kanban/memory/feedback-review-agent-loop-before-pr.md).
- Test count delta.
- Subsequent-PRs note if part of a multi-PR feature.

### Workflow

The dev-PR gate model — branching model, who opens and merges what, and what CI must show before a self-merge — is owned by [`CLAUDE.md`](CLAUDE.md) standing rules 4–5; the release steps are owned by [`VERSIONING.md`](VERSIONING.md) § Release flow. The merge mechanic itself is in the local-only `CLAUDE_AGENTBOARD.md` (untracked; see `CLAUDE.md`) § Your work loop → **Merge authority**. This file deliberately does not restate any of it: a restated copy here drifted into contradicting the owners on the ask-before-open checkpoint (retired), the named-workflow list (card#5575), and hand-tagging (card#5913).

**Security-critical surfaces still pause.** The surfaces are `VerifyHmacSignature.php` / adapters / HMAC paths / secret-path resolution / DB schema; the trigger is **changes to what these surfaces accept, reject, or persist** — not the fact that a change touches one of them (a formatting-only edit carries no gate). Such a change gets explicit human approval before being implemented — see the local-only `CLAUDE_AGENTBOARD.md` (untracked; see `CLAUDE.md`) § Ask-first gates and the user-level always-ask gate. The gate is on the change, not the dev merge (`CLAUDE.md` rule 5: no per-merge dev ask).

## Test conventions

See [`CLAUDE_TESTING.md`](CLAUDE_TESTING.md) for the full testing guide. Naming-only here:

- Test files mirror source: `app/Bridge/Dispatch/DispatchService.php` → `tests/Feature/Dispatch/DispatchServiceTest.php`; unit-level shapes in `tests/Unit/`.
- Test method names: `test_<scenario>_<expected_outcome>`. Example: `test_classify_exception_records_error_and_acks_200`, `test_scope_mismatch_returns_401`.
- One assertion per test where practical; multiple when verifying related properties of the same behaviour.
- Fixture names: short, descriptive (`$event`, `$dispatch`, `$agent`).

## Security / secrets conventions

- **Never commit secrets.** Webhook signing keys, DB passwords, API tokens stay in `~/.config/agent-webhook-bridge/<agent>.yml` (chmod 600) or the Laravel `.env` (`DB_PASSWORD`). Both are gitignored.
- **A runbook never resolves a secret VALUE onto a readable surface.** stdout, an argv, a log, or the shell history a command-line literal lands in — the surface is the rule, because the next instrument that resolves a secret is never on anyone's list of instruments (DL-321). Any doc or script telling an operator to place, pass, test for or compare a secret uses the forms in [`docs/config-schema.md § Handling a secret VALUE`](docs/config-schema.md#handling-a-secret-value-not-just-its-file), which owns them; do not restate them at the call site, link to them. ⚠ The reader may be an AI agent EXECUTING the block, so "the operator needs to see it" does not license an `echo` — write the value to a `0600` file and tell them to open it themselves. ⚠ **CI backstops this over markdown shell fences only** (`bin/check-doc-secret-fences.py`, DL-324) — a net under the rule, not the rule: it never reads prose, so quote a bad form in inline backticks when you need to explain one, and never read its green as evidence you followed this line.
- **Templates ship; populated files don't.** `.env.example` and `examples/sample-config/agent.yml.example` go in the repo with placeholders.
- **HMAC compares use `hash_equals`** — never `==`. Constant-time compare on signatures. See `VerifyHmacSignature.php`.
- **HTTPS on the secret-bearing endpoints.** A provider API base URL carries the writeback bearer and, at provision time, the freshly-minted webhook HMAC secret, so it is validated with `UrlValidator::secureHttpUrl` — cleartext `http` is refused unless the host is loopback. The receiver base URL goes through `UrlValidator::httpUrl`, which enforces the URL shape and an http(s) scheme but **no** https floor. The idle-nudge base URL (`BRIDGE_IDLE_NUDGE_BASE_URL`) goes through `secureHttpUrl` too, for the same reason — it carries the fleet-read bearer. ⛔ **No count of the callers is kept in prose anywhere** (card#9528: the sentence here and `UrlValidator`'s own docblock both said *two* while three keys were being read); `command grep -rn 'UrlValidator::' app/` is the list. A URL-shaped value elsewhere is validated by whoever owns it: `channel.url` is shape-checked at its parse site in `AgentConfig` (non-empty, no whitespace; the loopback/SSRF gate is the `channel_push` handler's), and `alert_channel.url` defers to the sender's own `LocalhostUrl::assertValid`.
- **A config-value refusal that would break a working install goes at the DOOR, not in the shared validator.** `UrlValidator::httpUrl`/`secureHttpUrl` are asked at runtime as well as at setup, so a rule added to them stops installs that are working (card#9528: a userinfo character the HTTP client itself percent-encodes). Such a rule belongs on the `configDoor…` pair, which `bridge:check` and `bridge:provision` opt into by name — canon #3, a new need gets a dedicated path rather than a widened guard other callers rely on.
- **SHA-pin every third-party GitHub Action.** Format: `uses: <owner>/<repo>@<full-40-char-SHA>  # vX.Y.Z`. The `# vX.Y.Z` comment is load-bearing — dependabot parses it. Reject mutable tag references (`@v4`) at PR review.

## Scope discipline

- Don't add features, refactor, or introduce abstractions beyond what the task requires. A bug fix doesn't need surrounding cleanup.
- Don't design for hypothetical future requirements. Three similar lines is better than a premature abstraction.
- Don't add error handling, fallbacks, or validation for scenarios that can't happen. Trust internal code and framework guarantees; only validate at system boundaries (the receiver IS a system boundary; everything inside is internal).
- No half-finished implementations.

## When in doubt

Match the existing code's style. If you're adding a new class parallel to an existing one (e.g. a third provider adapter), copy the closest existing one and modify. Don't invent new conventions when an existing one fits.

If you find yourself diverging from these conventions because the existing approach is genuinely worse, document the divergence in `CLAUDE_DECISIONS.md` with a DL-NNN entry. Conventions are mutable when the reasoning is sound — but the change goes in writing first.
