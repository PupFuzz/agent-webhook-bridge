# `bridge:check --format=json` — the machine-readable contract

`php artisan bridge:check --format=json` renders the same run the operator report renders, as **one JSON document on stdout**. It exists so a consumer can answer *"is this install healthy, and what exactly was and was not measured"* **without parsing operator prose** — the coupling that breaks the moment a sentence is reworded, and breaks toward a **false clean** (a parser that matches nothing reports nothing).

> **This document is a write contract.** Once a machine consumer parses it, it cannot be un-shipped. That is why the flag was gated (DL-249, `docs/CHECK-REGISTRY-PLAN.md` stage 9), why the document carries a **`schema`** version, and why `tests/Feature/Console/Check/CheckJsonContractTest.php` asserts the exact key set at every level rather than a *contains* subset. **This file is the contract's owning doc** — the shape is written down here and nowhere else, so there is no second copy to drift.

**Read this before writing a consumer, and before changing the renderer.**

---

## 1. Invocation and the exit contract

```bash
php artisan bridge:check --format=json      # the document on stdout
php artisan bridge:check --format=text      # the operator report (the default)
php artisan bridge:check                    # identical to --format=text
```

| Aspect | Contract |
| --- | --- |
| **What differs between the formats** | **Only which bytes reach stdout.** The same checks run, in the same order, producing the same findings and the same verdict. `--format` gates the *render* arm alone; the tally and the return value run identically either way. |
| **Exit code** | `0` healthy, `1` unhealthy — **unchanged from the text run**, and `document.ok === (exit === 0)` by construction: the document's verdict and the exit code are literally the same variable. Asserted per install shape in `CheckGoldenTest` (the JSON run's exit is compared against the committed text capture's), so a renderer that reached the verdict reds. |
| **An unknown `--format`** | **Fails closed**: exit `1`, a one-line diagnostic, **no report of either kind**. It does not fall back to text — a typo'd flag silently emitting unparseable prose with a zero exit is the same false-clean shape one layer up. **⚠ That diagnostic goes to *stdout*, not stderr** (it is written before any format is in effect, by the same emitter the operator report uses), so **a consumer must treat unparseable stdout as a failure** rather than assuming stdout is either a document or empty. Stated rather than fixed: moving it to stderr changes how this command reports an error, which is a gated change. |
| **stdout purity** | On a run that *accepted* `--format=json`, the document is the **only** thing written to stdout. Every other emitter is format-gated — including the four fail-soft envelopes that print findings from outside the registry — so `json_decode` over the whole stream is safe. Asserted on the shape most likely to break it (a malformed agent YAML, whose diagnosis comes from outside the registry) and, across every install shape in the golden corpus, by requiring the stream to parse. |
| **⚠ `set -e` and `$?`** | A consumer piping this under `set -e` still gets a **non-zero exit on an unhealthy install** and will abort before reading the document. **The document carries `ok`, so `$?` is never needed** — read the verdict out of the document (`jq .ok`) and neutralize the exit (`bridge:check --format=json \|\| true`) if a non-zero status would kill your pipeline. This is a stated bound of one exit code serving two audiences, not an oversight. |

## 2. Versioning — what a consumer may rely on

| Change | `schema` bump? | What a consumer should do |
| --- | --- | --- |
| A key is **added** | **No** | **Ignore unknown keys.** This is required of consumers, and it is why additive growth is deliberately not versioned — a number that churns on every addition stops meaning anything. |
| A key is **removed or renamed** | **Yes** | Key on `schema`; refuse or degrade explicitly on a version you do not know. |
| A key's **type or meaning** changes | **Yes** | As above. |
| A `message`, `summary`, `remedy` or `detail` string is reworded | **No — and it is not a contract change at all** | See below. |
| The contract has **never been carried by a tagged release** | **No — the change IS the contract** | Nothing to key on: there is no consumer, because there was no version to write one against. The condition is checkable, not a matter of opinion — `git ls-tree <latest tag> app/Bridge/Check/CheckJsonRenderer.php` returns nothing, so no tag ships the renderer. Stated as that command rather than as "it's the same release", which is a judgement about intent. Once one tag carries it, this row is spent forever. |
| A **corrected verdict** — a leg reported the WRONG finding for an install state and now reports the right one | **No** | Not a shape change and not a meaning change: no key moves, no severity is invented, and what `fail`/`warn` MEAN is untouched — the leg's classification of one state was simply wrong and is now right. Like the two rows above it the direction is strictly *fewer false all-clears*, so a consumer keying on `severity` needs no new branch; it stops being told an install is fine when it is not. Distinct from re-assigning what a severity means (which bumps) and from the pre-disclosed row below (which is specifically the `unvalidated` precision landing). **First applied: DL-265**, where a `secret_dir` naming a non-directory moved `warn` → `fail`. |
| A **pre-disclosed precision correction** to *which findings carry which severity* | **No** | Not a shape change and not a meaning change: §4's `severity` row **pre-disclosed** that the vocabulary was imprecise and named the landing that would fix it, so a consumer written against `schema: 1` was told in the contract not to read the absence of `unvalidated` as "measured". Delivering exactly the disclosed correction is the contract doing its job. This row does **not** cover an undisclosed re-assignment, which changes a key's meaning and bumps. |
| **Advice is WITHHELD** — a derived `next_steps` entry the document would otherwise carry is suppressed because another finding in the SAME document contradicts the advice it gives | **No** | **Read `next_steps` as advice that is CURRENT, never as a census of states.** The array is DERIVED from findings the document already carries, so an entry's absence never meant the underlying STATE was absent — the finding it derives from is still in `checks[]`, which is where a consumer keying on state must read. What narrows is which advice the document offers: no entry gains or loses a field, no `state` value is added or removed, no severity is invented, and the direction is strictly *fewer instructions that would MUTE a failure reported two lines above*. ⚠ **This row covers withholding an ENTRY and nothing else.** Narrowing what a `state` value MEANS where a consumer reads state, rather than narrowing when advice is offered, changes a key's meaning and bumps. **First applied: DL-360**, where the `no_block` entry is withheld for an agent whose recorded block is reported LOST (§7a). |
| A **new `state` value** joins a `next_steps` entry | **No** | **Treat an unknown `state` as advice you do not understand, and read `checks[]`.** The vocabulary is open by the same reasoning that makes an added key additive: no shipped value changes meaning, no key moves, and the array is DERIVED from findings the document already carries — so a consumer that ignores an entry it cannot classify is never blinded to the underlying condition, which is in `checks[]` and, when it is a fault that gates, in `ok` and the exit code too. ⛔ **This row does NOT cover redefining an existing value**, which changes a key's meaning and bumps. **First applied: DL-368** (card#9150), which adds `github_webhook_missing` — an entry whose fault is a `fail` in `checks[]`, so a consumer ignoring the entry still sees `ok: false`. **Applied again: DL-399** (card#9717), which adds `github_webhook_other_hooks_only` beside it; the paragraph below states why that also NARROWS `github_webhook_missing`'s population without redefining its meaning. |

**`schema` is currently `1`.** It stayed `1` through DL-251 (stage 10), which re-assigned 21 findings from `warn` to `unvalidated` and added three: both rows above apply independently, and either alone is sufficient. It stayed `1` again through DL-255 (card#5698), which ADDED the top-level `agent_scope_coverage` key (§3a) and re-assigned three more findings to `unvalidated` — the added-key row and the pre-disclosed-precision row, again independently sufficient. It stays `1` through DL-259 (card#5698), the fail/ok severity audit, on the pre-disclosed-precision row alone: three findings move to `unvalidated` and one `ok` splits into `ok`/`warn`, adding no key and inventing no severity. Note for consumers keying on `severity`: like DL-258 before it, this moves findings OUT of `ok`, so a consumer treating `ok` as "everything this leg covers is fine" gets *fewer* false all-clears and no new shape. It stays `1` through DL-265 (card#5796) on the corrected-verdict row: one install state — a `secret_dir` that exists and is not a directory — moves `warn` → `fail`, adding no key and inventing no severity, and moving in that same direction. It stays `1` through DL-266 (card#5596) on the **added-key** row alone: `inventory.undeclared_silent` (§6) joins the document and nothing else moves — the four `disposition` values are untouched, no severity is invented, and no existing key changes type or meaning. The declaredness the new key exposes rides **alongside** the disposition exactly as `not_run_reasons` does, which is what keeps that true by construction rather than by inspection. It stays `1` through DL-352 (card#8959) on the **added-key** row alone: the top-level `next_steps` array (§7a) joins the document and nothing else moves — no severity is invented, no `disposition` value is added, no existing key changes type or meaning, and the array is DERIVED from findings the document already carried rather than from a new measurement. The `state` vocabulary shipped in that entry has **four** values (`no_block`, `bridge_side_unverified`, `bridge_side_incomplete`, `seat_side_unreported`); the split of the middle two happened in review, before any tag carried the key, so no consumer ever saw a three-value vocabulary. **DL-359 (card#8976) does not move it either, and is recorded here because §7a's `state` DEFINITIONS are contract even though the prose around them is not:** no key is added, no severity and no `state` value is invented, no existing key changes type or meaning, and the emitted document is **byte-identical for every install shape** — nothing in the renderer was touched. What changed is this document's account of WHEN an already-shipped `state` fires: `bridge_side_unverified`'s ssh cause list did not cover the arm where the configured `ssh_account` was never LOOKED UP, and it read as exhaustive when the probe's arm set lives in code. Judged a **clarification of a documented meaning, not a change to one** — so no row of the table above is spent, and a consumer keying on `state` has nothing to re-write. It stays `1` through DL-360 (card#8973) on **TWO rows, one per half of the change, because neither half is covered by the other's**. The **added-key** row carries the first half: `board_tools.lost` joins `checks[]` as one more registered check, and an ADDED LEG is not a corrected verdict — no existing leg's classification of any install state moves, no severity is invented, no `disposition` value is added, and no existing key changes type or meaning. ⚠ **That row does NOT reach the second half.** The `no_block` `next_steps` entry is now WITHHELD for an agent that leg reports LOST (§7a) — a change to an entry the document already emitted, which the added-key row says nothing about — so it rides on the **withheld-advice** row, on the terms that row states: the state itself is unchanged and still readable in `checks[]`, and `NextStepState` gains no member. It stays `1` through **DL-364 (card#8974)** on the **pre-disclosed-precision** row alone, exactly as DL-259 did: `board_tools.client_half` gains a third severity it could not emit before — its `ok` REPORTED line splits into `ok`/`warn` on whether the seat's reported channel-server version is older than the one this bridge bundles. No key is added, **no severity is invented** (`warn` has been in the vocabulary since the beginning), no `disposition` value is added, no existing key changes type or meaning, and the exit code is untouched (only `fail` moves it). ⚠ **Note for consumers keying on `severity`:** this moves findings OUT of `ok` in the same direction the earlier splits did — a consumer treating `ok` as *"everything this leg covers is fine"* gets one fewer false all-clear, and no new shape. ⚠ **`next_steps` MOVES WITH IT AND IS NOT A SECOND ROW:** the `warn` is the SAME finding as the report, so `seat_side_unreported` continues to key on whether a call was OBSERVED — a stale seat has reported and still owes nothing here. That is the definition below unchanged, not a new one. It stays `1` through **DL-399 (card#9717)** on the **new-`state`-value** row alone: `github_webhook_other_hooks_only` joins the `next_steps` vocabulary, no key is added or moved, no severity is invented and none moves (both causes are the `fail` `github_webhook_missing`'s was), and no existing key changes type. ⚠ **The question that row's ⛔ raises is answered rather than assumed: `github_webhook_missing`'s POPULATION narrows, and its MEANING does not.** Every entry still carrying it satisfies that value's shipped definition word for word — *no webhook on the repo delivering to this install's receiver, established by reading the whole list* — and the entries that moved out of it now carry a value a `schema: 1` consumer is already instructed to treat as advice it does not understand, with the condition itself unchanged in `checks[]` and still `ok: false`. A consumer keying on `github_webhook_missing` to mean *go add a webhook* therefore stops being handed the one population on which that advice was WRONG: the direction is the same *fewer false instructions* the corrected-verdict and pre-disclosed-precision rows above travel in, and no consumer branch written against `schema: 1` becomes incorrect. ⛔ **What WOULD have bumped** is keeping one value and redefining it — teaching `github_webhook_missing` to mean something a consumer's existing branch would act on wrongly — which is precisely why this change spends a new value instead. It stays `1` through **DL-432 (card#10567)** on the **added-key** row alone, as DL-360's first half did: `board_tools.client_fleet` joins `checks[]` as one more registered check — no existing leg's classification of any install state moves, no severity is invented, no `disposition` value is added, and no existing key changes type or meaning. Like `board_tools.lost` it is a RUN-ONCE check whose findings are about seats, so each finding carries `agent: null` and names its seat in `message` prose only (§4). It stays `1` through **DL-442 (card#10567)** on the same row: `board_tools.client_pack_source` joins `checks[]` in the same slot, a RUN-ONCE check about the install's own publication (`agent: null`), and nothing else moves. It stays `1` through **DL-466 (card#11579)** on the **corrected-verdict** row, as DL-265 did: one install state — a published pack that is an older release's, whose client is older than this checkout's, where `bridge:client-pack:install` has not recorded that this release carries no pack — moves `board_tools.client_pack_source` from `warn` to `fail`. No key is added, no severity is invented, and no existing key changes type or meaning; the exit code moves for that state, as only a `fail` does. The same change adds `warn` findings to `github.webhook_subscription` (a hook that is not JSON, or whose most recent delivery got a non-2xx code) and to `github.delivery_history` (a repo delivering here that no agent subscribes to): new findings on registered legs, with no key, severity or `disposition` value added. It stays `1` through **card#15138** on the same footing: the `channel.socket` leg of the channel-transport check adds a `warn` finding when the configured socket is absent while the agent's seat made a board-tools call of its own (one declaring no exempt `caller`, so not the bridge's probe or self-cert) within `ChannelTransportCheck::LIVE_ACTIVITY_WINDOW_SECONDS` — a new finding on a registered leg, with no key, severity or `disposition` value added, and the exit code untouched. It stays `1` through **DL-536 (card#15974)** on the **added-key** row alone: every finding gains `summary`, `remedy` and `detail` (§4), and `message` keeps its type and meaning.

**The text of `message`, `summary`, `remedy` and `detail` is NOT part of the contract**; that the four keys are present is. They are operator prose, carried so a document is diagnosable by a human reading it. They have been reworded before (DL-236) and will be again. **A consumer keying on message text has re-created the coupling this surface exists to break** — key on `severity`, `disposition`, check `id`, and the structured `event_consumers` fields instead. `CheckJsonContractTest` deliberately does not pin them.

**The document passes the console output choke (DL-393)** like every other `bridge:*` write. JSON already escapes every C0 control inside a string, so what the choke can remove from this document is a raw DEL and the C1 and Unicode format characters (`\p{Cf}`: bidi overrides, zero-width characters) that `JSON_UNESCAPED_UNICODE` otherwise carries as real bytes. It removes them only from inside strings, because no other part of the document can hold them, so the document stays valid JSON. In practice that means a `message`, `summary`, `remedy` or `detail`, a rewording under the row above.

## 3. Top-level shape

```jsonc
{
  "schema": 1,
  "ok": true,
  "agent_scope_coverage": { … },        // did the run finish reading every agent? (see §3a)
  "checks": [ … ],                      // every REGISTERED check, in registration order
  "findings_outside_registry": [ … ],   // findings belonging to no check (see §5)
  "inventory": { … },                   // the run's account (see §6)
  "event_consumers": { … },             // the observed-vs-consumed reconciliation (see §7)
  "next_steps": [ … ]                   // what to RUN NEXT to finish wiring this install (see §7a)
}
```

| Key | Type | Meaning |
| --- | --- | --- |
| `schema` | int | The document's shape version (§2). |
| `ok` | bool | The run's verdict — **the same variable as the exit code**. `false` iff at least one finding carried `severity: "fail"`. |
| `agent_scope_coverage` | object | Whether this run read every agent config, and which it did not — §3a. |
| `checks` | array | One entry per **registered** check, in registration order — §4. |
| `findings_outside_registry` | array of findings | Findings the command's own fail-soft envelopes produced, which belong to no registered check — §5. |
| `inventory` | object | The per-disposition account of the run — §6. |
| `event_consumers` | object | The observed-vs-consumed reconciliation as data — §7. |
| `next_steps` | array | What to run next to finish wiring this install — **[§7a](#7a-next_steps--what-to-run-next) owns the population, the entry shape and the `state` vocabulary, and this row deliberately carries no second copy of them** (card#9150: the copy that stood here said *one entry per agent whose board-tools enablement is incomplete* and was false one release later, while three other docs had been redirected to this file). **Empty means nothing is OUTSTANDING, never that every agent is healthy.** Read `ok` for the verdict; this array is a pointer to work. |

### 3a. `agent_scope_coverage` — read this before any scope-keyed negative

```jsonc
{
  "complete": false,
  "unread_agents": [
    { "agent": "prod-agent", "github_scopes": null },
    { "agent": "beta",       "github_scopes": ["owner/repo"] }
  ]
}
```

| Key | Type | Meaning |
| --- | --- | --- |
| `complete` | bool | `true` iff every `*.yml` in the config dir was read far enough for its subscriptions to reach the run's scope maps. |
| `unread_agents` | array | One entry per agent that was not, in abort order. Empty iff `complete`. |
| `unread_agents[].agent` | string | The agent name (its `<name>.yml`). |
| `unread_agents[].github_scopes` | array of string, **or `null`** | The github scopes that agent subscribes to, or `null` when its config did not parse — in which case *which* scopes it covers is itself unknown. **`null` is not `[]`**: an empty array is the real answer for an agent with no github subscription, and it rules that agent out of every scope. |

**Why it is top-level and not nested under `event_consumers`.** The run derives per-scope maps from the agent loop — among them which scopes have a writeback-emitting classifier and which writeback legs those classifiers drive, which enable each coord-card family, and which classifiers consume which event types (`App\Bridge\Check\CheckContext` owns the full set). All of them are accumulated only by agents that got past both of the loop's aborts, so on a run with `complete: false` an absence in any of them means *"no agent enables this, OR the agent that does was never read"*. The document exposes the event-consumer map directly (§7), and the rest reach you as `checks[]` findings.

**What a consumer must do.** Treat `complete: false` as poisoning every **negative** derived per scope — most sharply `event_consumers.scopes[].unconsumed`, which can only grow when a consumer is missing. Positives are unaffected: an unread agent can add a consumer, never remove one, so an empty `unconsumed` is sound either way. The corresponding prose findings already carry `severity: "unvalidated"` for exactly the scopes an unread agent could cover; this key is what lets a consumer reach the same conclusion without reading messages.

**It never moves `ok`.** Both abort sites fail the run before recording here, so `complete: false` implies `ok: false` — but not the reverse, and the implication is a property of the command, not a key you may invert.

## 4. `checks[]` — the per-check account

```jsonc
{
  "id": "channel.server_snapshot",
  "disposition": "reported",
  "not_run_reason": null,
  "findings": [
    {
      "severity": "unvalidated",
      "agent": "prod-agent",
      "message": "agent prod-agent: channel.server_path not declared — snapshot not validated",
      "summary": "agent prod-agent: channel.server_path not declared — snapshot not validated",
      "remedy": null,
      "detail": null
    }
  ]
}
```

| Key | Type | Meaning |
| --- | --- | --- |
| `id` | string | The check's stable id. **This, not the message, is what a consumer keys on.** |
| `disposition` | string | One of the four below. |
| `not_run_reason` | string \| null | Human-readable cause. **Non-null only when `disposition` is `not-run`** — and it may be `null` even then (§6, `unexplained_not_run`). **The disposition is the authority; this field only ever explains it.** The gate is not cosmetic: internally a reason is attached to a whole *slot* before the run knows whether that slot will execute, so a per-agent check noted for the agents that aborted and then run for one that did not holds a reason **and** reports. Emitting it there would put *"every parsed agent aborted before this leg"* beside `"disposition": "reported"` and a finding — a document contradicting itself, and a consumer reading a non-null reason as *did not run* would be precisely wrong on it. |
| `findings` | array | Possibly empty. Each: `{severity, agent, message, summary, remedy, detail}`. |

**The list is driven by the registration list, not by the results** — so a check that never got to look is a **visible row with a disposition**, not an absence. That is the whole point: on a baseline install a large minority of registered checks are never invoked, and a results-driven document would silently omit exactly the ones an operator most needs to know were not measured.

### Dispositions

| `disposition` | Meaning | What it is **not** |
| --- | --- | --- |
| `reported` | Ran, and yielded at least one finding. | — |
| `silent` | **Ran and had nothing to say** — a positive statement about the install (no collisions, no unconsumed types). | Not the same as never running. **⚠ It is also not distinguishable from a bug**: a check that falls off the end of its generator through an unintended path records `silent` too (tracked as card#5596). What this surface buys is that the silence is visible and counted, not that it is certified. |
| `not-requested` | An **opt-in** check whose flag the operator did not pass (`--probe-tools`, `--probe-tools-ssh`). | Carries **no statement about the install** — the check was never asked to look. Deliberately not the `unvalidated` severity: the not-running is a fact about the *invocation*, which the operator knows because they chose not to type the flag. |
| `not-run` | Registered, but its conditional envelope never opened this run (no `writeback.json`, no enabled `board_tools`, no agent configs, or a fail-soft catch fired). | Not a failure. `not_run_reason` names the cause where one was recorded. |

### `findings[]`

| Key | Type | Meaning |
| --- | --- | --- |
| `severity` | `"fail"` \| `"warn"` \| `"unvalidated"` \| `"ok"` | **`fail` is the only one that flips `ok` and the exit code.** `unvalidated` keeps **exactly one meaning** — *"I should have measured this and the install stopped me"* — so a green run is not evidence about it. The rule that decides it (per LEG, not per check) is owned by `App\Bridge\Support\Severity`'s docblock; this row must stay in lockstep with that one sentence and does not restate the rest of it. |
| `agent` | string \| null | The agent a per-agent check ran for; `null` for a global check. **This attribution exists only in this document** — the text report has no per-check framing to put it in. ⚠ **A RUN-ONCE check has no agent even when its finding is ABOUT one**, and `board_tools.lost` (DL-360) is the case that makes that bite: its population is the agents this install has RECORDED, which is not a subset of the agents the per-agent loop iterates — the seats it exists to report are exactly the ones with no config to iterate — so every one of its findings carries `agent: null` and names the seat in prose only. A consumer that needs the seat name for a lost block must parse that prose, which §2 says is not a contract; there is deliberately no structured carrier for it. |
| `message` | string | The whole finding as the text report prints it, without the severity marker: the summary, then a `  fix: …` line and a `  detail: …` line for the parts that exist, so it can hold line breaks. Operator prose. **Its text is not part of the contract** (§2). |
| `summary` | string | What was found and what it breaks. Prose, as `message`. |
| `remedy` | string \| null | What to do. `null` on an `ok` finding: there is nothing to do. **`null` on any other finding does not mean that**: either the finding that reports the cause has the fix, or this check knows no fix, or a short `summary` already names the command. Prose, as `message`. |
| `detail` | string \| null | How the check reached the verdict, what it did not measure, and the caveats; `null` when the finding states none as a part of its own. Prose, as `message`. |

**⚠ What `unvalidated` does and does not let you infer — NARROWED by stage 10, not closed.** Until DL-251 this row disclosed that a check reporting `warn` *because it could not run* read here as a finding rather than as a not-run; that sweep has landed, and every leg that reports being unable to measure now carries `unvalidated`. The residual is smaller and different in kind: the rule the vocabulary follows is keyed on **what a leg concluded**, so a leg that fails to *notice* it measured nothing falls outside it — and such a leg is not reliably silent. It may emit nothing, or it may emit the conclusion it would have drawn had the measurement happened, at that conclusion's severity. **`severity: "unvalidated"` is therefore sound evidence that a leg could not measure; its ABSENCE is still not evidence that everything was measured, and no other severity is evidence that anything was.** The `fail` and `ok` populations were not audited against the rule. **Two members of that residual have since been made explicit and the rest have not:** the legs reading the run's per-scope maps now disclose an incomplete agent roster (§3a) instead of asserting through it, so `agent_scope_coverage.complete` is a *structured* form of the same warning for that cause; and the swallowed throw inside the consumed-events derivation — which used to report a classifier that DOES declare as one that does not, then warn that its events were silently dropped — now lands in `event_consumers.scopes[].unreadable` and withholds the verdict (card#5698, DL-257). **Neither is a general guarantee:** do not read `complete: true` with an empty `unreadable` as "everything was measured" — those two are the causes that have been made structural, not the whole residual.

## 5. `findings_outside_registry[]`

Findings from the four fail-soft envelopes in the command itself — a malformed agent YAML, an unloadable `writeback.json`, and two client-construction failures. Same shape as a [`findings[]`](#findings) entry in §4; `agent` is always `null`.

**They are in the document because two of them set the exit code.** Omitting them would produce a document whose `checks` are all clean and whose `ok` is `false`, with nothing in it explaining why — a machine-readable false clean, the exact defect this program exists to remove. Usually an empty array.

## 6. `inventory`

```jsonc
"inventory": {
  // ⛔ THE COUNTS ARE DERIVED FIGURES AND ARE DELIBERATELY NOT WRITTEN HERE. This block
  // states the SHAPE; `CheckRunner::inventory()` owns the numbers and the registered set
  // grows, so every numeral printed here was true at one commit and false a few later —
  // and a reader who cannot see the program acts on the stale one. Re-derive with
  // `php artisan bridge:check --format=json | jq .inventory`; the committed
  // `tests/Fixtures/check-golden/minimal.txt` states a baseline install's line, and
  // `CheckCommandRegistrationTest` pins the registered set itself.
  "registered": <int>,
  "ran": <int>,                 // reported + silent
  "reported": <int>,
  "silent": <int>,
  "not_requested": <int>,
  "not_run": <int>,
  "not_run_reasons": [<string>, ...],   // DISTINCT reasons; one envelope can account for several checks
  "unexplained_not_run": [],
  "undeclared_silent": []
}
```

| Key | Type | Meaning |
| --- | --- | --- |
| `registered` | int | Every check in the registry. `reported + silent + not_requested + not_run === registered` on every run that completes — the arithmetic is the line's own control. |
| `ran` | int | `reported + silent`. |
| `reported` / `silent` / `not_requested` / `not_run` | int | Counts per disposition (§4). |
| `not_run_reasons` | array of string | The **distinct** reasons, deduplicated, in the registration order of the first not-run check carrying each. Deduplicated because one envelope closing accounts for several checks and the operator needs the cause once, not once per check. |
| `unexplained_not_run` | array of check id | Not-run checks whose reason was never recorded. **A degraded message, not a hole** — the accounting is derived from the registration list, so a forgotten reason lands a check here rather than losing it. Normally empty; a non-empty array is a bridge bug worth reporting, not an install problem. |
| `undeclared_silent` | array of check id | Checks that ran, reported nothing, and never **declared** that silence (DL-266). **A real defect, not a degraded message** — the asymmetry with the row above is the point: a missing not-run reason costs a sentence about a check the run already accounted for, while an undeclared silence is the state stage 8 could not tell apart from a bug (the check falling off the end of its generator through a path its author did not intend). Every path in the registry was audited and declared when the mechanism landed, so a non-empty array means a silent path was **added** without that judgement being made. Normally empty; a non-empty array is a bridge bug worth reporting, not an install problem. **It does not claim the silence is wrong** — a declaration records that the author *intended* it, never that it is correct, so this is a floor on the unjudged paths and not a ceiling on the wrong ones. |

**What the inventory does not establish** — stated because an unstated bound reads as a guarantee:

- **It cannot see a check nobody wrote.** It accounts for the *registered* set. A `bridge:check` leg that never became a `Check` is outside it.
- **Every count is keyed by check id — with `undeclared_silent` the one stated exception.** A per-agent check is **one** row however many agents it ran for — one that ran for two of three agents counts once, as having run, and nothing here scopes that to the agents it reached. Use `checks[].findings[].agent` for per-agent detail, and note that a check can be `silent` for one agent and `reported` for another while the row says `reported`. `undeclared_silent` is recorded per **execution** rather than folded out of the disposition, precisely because that per-agent case is the one a per-id fold hides: a check that reports for agent A and is undeclared-silent for agent B ends the run `reported`, so deriving the list by filtering `disposition === "silent"` would drop it. It is still a list of check **ids** — an id appears at most once however many of its executions were undeclared, because it names the unjudged path, not the size of the roster.
- **`not_run_reason` is the envelope's claim about itself.** If an envelope's condition is wrong, the reason is confidently wrong with it.
- **A run that does not complete produces no document at all.** A check that throws aborts the command before anything renders — the operator gets no accounting rather than a partial one. (One state is not such an abort: a check that needs the state directory on an install that configures none keeps what it already found and ends in an `unvalidated` finding.) **An absent document is not an empty one**; a consumer must distinguish "no stdout / non-JSON" from a parsed document.

## 7. `event_consumers`

The observed-vs-consumed reconciliation: for each subscribed github scope, which event types **arrived** and which the enabled classifiers actually **consume**. Before this surface existed, its only machine-readable form was the WARN sentence.

```jsonc
"event_consumers": {
  "error": null,
  "scopes": [
    {
      "scope": "owner/repo",
      "agents": ["writeback-agent"],
      "observed":         { "pull_request": { "count": 436, "last": "2026-07-26 20:01:33" } },
      // trimmed for the example — a real scope lists every action seen
      "observed_actions": { "pull_request": { "closed": { "count": 202, "last": "2026-07-26 20:01:33" } } },
      "consumed":   ["push", "workflow_run", "pull_request"],
      "bare":       ["push", "workflow_run", "pull_request"],
      "qualified":  {},
      "undeclared": [],
      "unreadable": [],
      "unconsumed": [],
      "unlisted_actions": {}
    }
  ]
}
```

| Key | Type | Meaning |
| --- | --- | --- |
| `error` | string \| null | **Read this FIRST.** The reconciler is fail-soft, so a DB fault never breaks `bridge:check`. An empty `scopes` with a **null** error is a clean install; an empty `scopes` with a **non-null** error is **a measurement that did not happen**. A consumer that reads the list without reading this has turned a failed measurement into a clean bill of health. Scopes that completed before the fault are retained. |
| `scopes[]` | array | One entry per subscribed github scope, in the order the run first encountered each scope while reading agent configs; **truncated at the failing scope** when `error` is set (scopes that completed are still owed to you, so they are kept). |

Per scope:

| Key | Type | Meaning |
| --- | --- | --- |
| `scope` | string | The github scope id (a repo `full_name`). |
| `agents` | array of string | The agents subscribed to this scope, deduplicated. |
| `observed` | **object** (map) | Top-level event type ⇒ `{count, last}` of arrivals. |
| `observed_actions` | **object** (map) | Top-level ⇒ action ⇒ `{count, last}`. Actionless types (`push`) never appear. |
| `consumed` | array of string | Every declaration projected to its top level, unioned across the scope's consumers. **Not every consumer is a classifier** (DL-460): while any agent has an enabled `board_tools` block, `CiAwaitGate`'s `workflow_run.completed` and `workflow_job.completed` are declared on every scope, qualified, and it is not named in `agents` — no agent subscribed for it. |
| `bare` | array of string | The subset of `consumed` some consumer declared **without** an action (`issues` — the type is owned, every action covered). |
| `qualified` | **object** (map) | Top-level ⇒ the actions declared for it (`issues.opened`), unioned. |
| `undeclared` | array of `{agent, class}` | Enabled classifiers that do not implement `DeclaresConsumedEvents` — the reconciliation cannot speak for what they consume. |
| `unreadable` | array of `{agent, class}` | Enabled classifiers that **do** implement `DeclaresConsumedEvents` and **threw** when asked what they consume — the run holds none of their declarations. **Disjoint from `undeclared`, and never fold the two together:** these classifiers declare, and what is missing is this run's ability to read the declaration, not the declaration itself. Non-empty ⇒ `unconsumed` is bounded exactly as an incomplete `agent_scope_coverage` bounds it. |
| `unconsumed` | array of string | **Derived, and emitted rather than left to you:** types that arrived and no consumer covers — the WARN population. **⚠ Read `agent_scope_coverage.complete` (§3a) AND this scope's `unreadable` first:** the consumer list behind this is short by an agent the run never read *and* by a classifier whose declaration threw, so on either it can list types that ARE consumed. It can only over-list — an empty `unconsumed` is sound under both. |
| `unlisted_actions` | **object** (map) | **Derived:** actions that arrived on a type consumed *only* via qualified declarations, most-frequent first. A **bare** type is absent here (owned ⇒ every action covered), and so is a type nothing consumes (that is `unconsumed`'s alarm — reporting it at both tiers is the flattening this design avoids). |

**Why `unconsumed` / `unlisted_actions` are in the document rather than left to the consumer:** they *are* what the WARN and INFO lines say, and the point of the surface is that nobody re-implements the projection rule to get them. Both are computed from the operands beside them in the same pass, so they cannot drift from them.

**The type/action tier is load-bearing, not decoration.** A consumer that flattens `bare` and `qualified` opens with hundreds of findings on a healthy install — one fleet seat measured `labeled (468×), edited (14×)` on a type whose bare declaration already covered them. That cry-wolf outcome is what the tier exists to prevent.

**Bounds:**

- **`observed` can only show events that were both SUBSCRIBED and DELIVERED.** It structurally cannot answer *"what could arrive"*, and a type absent from it is not evidence the upstream never sends it.
- **The declaration half is computed even when nothing arrived** — `consumed` / `bare` / `qualified` are meaningful on a scope with zero arrivals, which is the half a config-auditing consumer reads. (The text renderer stays silent for such a scope; the data does not inherit that bound.)
- **Every possibly-empty map is encoded as a JSON object, never `[]`** (`observed`, `observed_actions`, `qualified`, `unlisted_actions`). This is asserted on the encoded bytes, so a consumer indexing them never has to handle two types for one field. The nested maps inside them cannot be empty by construction.

### 7a. `next_steps` — what to run next

Added in **DL-352** (card#8959) on the **added-key** row of §2, so `schema` stays `1`: nothing else moves, no severity is invented, and no existing key changes type or meaning.

```jsonc
"next_steps": [
  {
    "agent": "dev-agent",
    "scope": null,
    "state": "no_block",
    "command": "php artisan bridge:provision-tools --agent=dev-agent",
    "doc": "docs/board-tools.md § Same-box enablement (Apache/FPM)"
  }
]
```

One entry per outstanding item, in config order, each naming the ONE command to run next. ⚠ **The unit is NOT uniformly the agent:** a board-tools entry is per AGENT, and a `github_webhook_missing` or `github_delivery_silent` entry is per **(agent, scope)** — one repo's missing hook or silent record concerns every agent subscribed to it, and each is told separately (`NextSteps::webhookSteps()`). It is the machine half of the operator report's **NEXT STEPS** block; both are rendered from the same value, so the command a consumer runs is the command the report printed.

**Two subjects since DL-368 (card#9150):** the board-tools `state` values are about **board-tools** enablement (DL-217); `github_webhook_missing` (DL-368) and `github_delivery_silent` (DL-382) are about a declared **github subscription** — one whose repo carries no webhook delivering here, and one whose own delivery record has gone quiet. The block is *this install is not wired end to end*, which both answer to.

**`scope`** (added in DL-368, on §2's added-key row) is the subscription scope an entry is about. It is **always present** and is `null` on every board-tools state — a consumer telling an absent key from a null would be handling two shapes for one field. It is non-null only on the github states, whose remedy is not an instruction until you know which repo it names.

**The definitions below are carried here for the consumer; their OWNER is `app/Bridge/Check/NextStepState.php`'s docblock**, and every other surface (the runbook callout, the changelog) points at this section rather than restating them. First match wins, in this order.

| `state` | Meaning | `command` |
| --- | --- | --- |
| `no_block` | The agent's YAML carries no `board_tools:` block at all **AND this install has no record of one for that agent**. Since DL-360 the absent block is necessary and no longer sufficient: an agent whose recorded block is gone is a `board_tools.lost` **fail** instead, and gets no entry here — this state's premise is that a correctly-configured install may sit in it forever, and its own remedy for an agent that needs no block at all (*set `enabled: false`*) would MUTE that failure. The text render's line for this state gives the default by seat role — a pm or solo seat always gets board tools, and an impl seat needs no kanban token and may run a scope-less or a scoped block (card#11282, wording corrected by DL-465); that sentence is not carried in this document, and a seat's role is not an input to the state. | `bridge:provision-tools --agent=<name>` (prints a paste-ready skeleton; it never edits YAML) |
| `bridge_side_unverified` | A block is present and **this run could not measure** this bridge's half: **(ssh)** the pinned-line probe returned `unvalidated` — a severity SEVERAL causes reach, not one: an `authorized_keys` file it needed was not readable by this run (typically because it was not root); or `AuthorizedKeysFile` named an entry this run could not resolve (`%U` with no uid lookup), so the pinned line may be in exactly that file; or the configured `board_tools.ssh_account` was never LOOKED UP at all, because this PHP process has no `posix_getpwnam` — nothing was named, nothing was attempted, and whether that account exists is UNKNOWN (DL-259). ⚠ **Those are EXAMPLES, not a closed set** (card#8976): the probe's arms live in code and it may grow one, so key on `state` and read the `checks[]` finding for what THIS run could not consult — never on a cause list. **(http)** the bearer token file could not be seen or read by **this process** (cards #5698 / #5778), which says nothing about the web user whose resolver serves the door. ⛔ **Not a fault, and the remedy is the opposite of one** — do not re-provision on this alone. The `checks[]` finding names what could not be consulted — a file, an `AuthorizedKeysFile` entry, or the account itself. ⚠ **The command is the remedy for the COMMON cause, not for every cause** (DL-359): the ssh arms that need a root-resolved `AuthorizedKeysFile` are reachable only from a run that was ALREADY root, and a privileged re-run supplies neither a missing `posix` extension (the `%U` and never-looked-up causes) nor a read that root itself was refused — for those, act on the cause the `checks[]` finding names, not on this command. | `sudo bridge:check` (re-run as the account that can read it; for an ssh agent, set `board_tools.ssh_account` first, or a run as root looks at the files of root) |
| `bridge_side_incomplete` | A block is present and this bridge's half was **measured and found not usable** — a default-on block that could not satisfy itself, an http bearer that resolved absent / blank / insecure / shared with a sibling, or an ssh pinned line that is absent, ambiguous, or grants what the forced command must deny. The specific fault is a `checks[]` finding with its own cause and cure. | `bridge:provision-tools --agent=<name>` (transport-aware) |
| `seat_side_unreported` | The bridge half is complete and no successful board-tools call has ever been observed for this agent. | `bridge:check` (after the seat has called) |
| `github_webhook_missing` | A github subscription this agent declares has **no webhook on the repo delivering to this install's receiver**, and this run established that by READING the repo's whole hook list — **and since DL-399 (card#9717), the repo carries NO webhooks at all.** A repo carrying webhooks of which none delivers here is `github_webhook_other_hooks_only` instead: the population narrows, every word of the meaning holds. `scope` names the repo. ⛔ **A MEASURED absence and never a blind read** — a run that could not enumerate the repo's hooks (no token, a 401/403/404, a network failure, a 200 that is not a hook list) reports `unvalidated` in `checks[]` and gets **no entry here**, because instructing an operator to add a webhook off an unmeasured read sends them to re-create one that is already there. ⚠ **The only state whose fault is a `fail`**, so a document carrying this entry also carries `ok: false`. ⚠ **The `command` is a RE-ASK, not the remedy** — a github webhook lives in the repo's own settings and `bridge:provision` manages the kanban provider only, so no command on the bridge box can create it. | `bridge:check` (after someone with `admin:repo_hook` has added the hook) |
| `github_webhook_other_hooks_only` | The same MEASURED absence one step more precise (DL-399, card#9717): none of the repo's webhooks delivers to this install's receiver, **and the repo carries other webhooks**. `scope` names the repo. ⛔ **The next action starts with a QUESTION, which is why it is a state and not a rewording** — do this install's `writeback.json` and another install's both map this repo to the same board? **If they do**, take the mapping out of one of the two first: with a hook here, both would move the repo's cards and race on every PR event. **Then, and also if they do not**, someone with `admin:repo_hook` adds this install's hook. Another install's hook on the repo is not a reason to drop this install's subscription: several installs can receive one coordination repo, and without the subscription the agents here get no message from it. A consumer must not read this state as *add a webhook* without the question. ⛔ **It is not a claim that another install serves the repo**, and cannot be: the leg counts the repo's hooks and never reads their delivery URLs out of the box (that list is the whole fleet's), so what it reports is *hooks are there and none is ours*. ⚠ **Its fault is a `fail`, exactly like `github_webhook_missing`** — the cause and the remedy differ, the verdict does not — so a document carrying this entry also carries `ok: false`. ⚠ **The `command` is a RE-ASK**: no command on the bridge box can create a repo webhook, and none can answer the question either. | `bridge:check` (after someone has answered the question, and acted) |
| `github_delivery_silent` | A github subscription this agent declares has gone quiet **by its own delivery record**: this install's receiver has recorded no delivery for that scope at all, or none within the silence threshold derived from the scope's own gaps between deliveries (DL-382). `scope` names the repo. ⛔ **An inference from SILENCE, not a measured fault** — a genuinely quiet repo produces it too, so its `checks[]` finding is a `warn` and the entry moves neither `ok` nor the exit code. ⛔ **It witnesses the DELIVERY side only**: deliveries that arrive and are dropped before any agent wakes read as healthy, so the ABSENCE of this entry is not evidence an agent is being woken. ⚠ **Never beside `github_webhook_missing` for the same scope** — where this run read the hook list and found the hook gone, that entry carries the cause. A record this run could not read, or could not derive a threshold from while the silence is inside the floor, is `unvalidated` in `checks[]` and gets **no entry here**. | `bridge:check` (after someone who can see the repo's webhook settings has looked) |

**Why `unverified` and `incomplete` are two states and not one with a hedge:** `state` is a machine contract, and the two take **opposite** remedies. A consumer (or an operator reading the text) that treated *could not read* as *broken* would re-provision a correctly wired install — a privileged remediation window spent on nothing, which is card#7756's exact cost one surface over. Both inputs carry unmeasurable members (`CheckCommand::severityMeansSetupIncomplete()` folds the pinned-line probe's `unvalidated` into *incomplete* for the DL-225 advisory; `BoardToolAgentResolver` excludes a token it could not see from its index), so the derivation reads the SEVERITY of each leg's finding rather than its presence in a set.

**Bounds:**

- **It is a POINTER TO WORK, never an inventory of the install.** Its population is the agents whose YAML **parsed and was read to the end** — an agent that failed to load, or aborted at the classifier gate, is absent here while being present in `findings_outside_registry` / `checks[]` — and an agent that deliberately opted out (`board_tools.enabled: false`) is absent because it owes nothing. **An empty list means nothing is outstanding.** ⚠ **A FOURTH ABSENCE since DL-360:** an agent whose RECORDED block is gone is absent here too — it is a `board_tools.lost` fail in `checks[]`, and the remedy is on that line rather than in this block.
- **The http `bridge_side_unverified` arm has no fixture in the suite.** The ssh arm is exercised (a non-root probe environment); the http one needs a bearer file this process cannot read, which the suite cannot stage portably. Both reach the same `match` arm in `NextSteps::stateOf()`, so the code path is shared — the untested part is the resolver's per-agent recording on that path, stated here rather than rounded up.
- **`seat_side_unreported` is keyed on OBSERVATION, not on the finding's severity being `ok` (DL-364).** The client-half report reads `warn` when the seat's reported channel-server version is older than the one it is compared with (`docs/board-tools.md` owns which, DL-445) — the SAME finding, saying the seat called AND that its client is behind — so such an agent has been observed and owes nothing in this block; its remedy is on the `checks[]` line, not here. ⛔ A consumer must not re-derive this list by filtering `checks[]` for `board_tools.client_half` findings that are `ok`: that reproduces the pre-DL-364 defect and tells an operator to go ask a seat to call when it already has.
- **`seat_side_unreported` is an ABSENCE OF EVIDENCE, not a claim the seat is broken.** The bridge may not read the seat's own `.mcp.json` or keypair (DL-229), so *never wired* and *wired and idle* are the same absence from here — the bound `board_tools.client_half` states for the finding it derives from. ⛔ **It must not be cleared with `--probe-tools`**: that probe stamps the same ledger row *from the bridge box*, so it would empty this list without the seat ever having called.
- **It cannot move `ok` or the exit code** — the derivation yields values, not findings, and only a `fail` finding moves the verdict. ⚠ **That is a statement about the DERIVATION, not about every fault it points at (DL-368).** A `github_webhook_missing` entry points at a leg that DOES fail, so a document carrying one also carries `ok: false` — because of the finding in `checks[]`, never because of the entry.
- **The `state` values ARE part of the contract; the report's sentences are not.** Key on `state` and `command`, never on the operator prose that wraps them.

## 8. Where the guard lives

| Surface | File |
| --- | --- |
| The renderer | `app/Bridge/Check/CheckJsonRenderer.php` |
| The shape guard (exact key sets, every level) | `tests/Feature/Console/Check/CheckJsonContractTest.php` |
| Cross-renderer agreement over all install shapes (verdict, exit, inventory counts vs. the committed text capture) | `tests/Feature/Console/Check/CheckGoldenTest.php` |
| The reconciliation derivation | `app/Bridge/Check/EventConsumers/EventConsumerReconciler.php` |
| The `next_steps` derivation (§7a) | `app/Bridge/Check/NextSteps.php` |
| The `next_steps` guard (both renderers, every board-tools state, plus the opt-out and the no-entry case) | `tests/Feature/Console/Check/CheckNextStepsTest.php` |
| The `github_webhook_missing` state, the three-way severity split behind it, and the fleet-leak control (DL-368); the `github_webhook_other_hooks_only` split, its count and the ask (DL-399) | `tests/Feature/Console/Check/GitHubWebhookSubscriptionCheckTest.php` |
| The `github_delivery_silent` state and every severity behind it (DL-382); the threshold derivation, replayed over the incident fixture | `tests/Feature/Console/Check/GitHubDeliveryHistoryCheckTest.php`; `tests/Unit/Bridge/Check/DeliveryHistory/` |
| Why the surface is shaped this way | [`CHECK-REGISTRY-PLAN.md`](CHECK-REGISTRY-PLAN.md) § Stage 9 result; **DL-249** |

**Changing the shape:** update the literal key sets in `CheckJsonContractTest` in the **same commit** as the renderer, and decide deliberately whether the change is additive (no bump) or consumer-visible (bump `SCHEMA_VERSION` — and say so in `docs/CHANGELOG.md`). When that test reds, it is usually right.
