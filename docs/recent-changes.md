# Recent releases (last 10)

An ergonomic snapshot of the **last 10 releases**, trimmed each release (doc-retention discipline, roundtable #29). The **full, never-truncated** per-version history is the canonical record in [`docs/CHANGELOG.md`](CHANGELOG.md).

**Row shape.** A row summarises its release and points at the CHANGELOG section; it never copies the section. Its Highlights cell is exactly one of these two forms:

```
**<Bump>** &mdash; <Summary>. See [`docs/CHANGELOG.md`](CHANGELOG.md) `## [X.Y.Z]`.
**<Bump>** &mdash; <Summary>. &#9888; **Has upgrade steps:** see [`docs/CHANGELOG.md`](CHANGELOG.md) `## [X.Y.Z]` &sect; Upgrade warnings.
```

- `<Bump>` is `Patch` or `Minor`, the size [`VERSIONING.md`](../VERSIONING.md) § Bump sizing gave the release.
- `<Summary>` is one sentence saying what an installer gets, in plain words. It carries no advisory IDs, package version lists, card numbers or upgrade instructions; those stay in the CHANGELOG section.
- Use the second form when the version's CHANGELOG section has a `### Upgrade warnings` heading, and the first form when it has none. The &#9888; marker is the only upgrade content a row carries.

Rows for v0.111.0 and earlier predate this shape and are left as written; they leave the table through the last-10 trim.

| Version | Date | Highlights |
| --- | --- | --- |
| v0.118.0 | 2027-01-01 | **Minor** &mdash; library updates fix two high, one medium and one low-severity advisory, `bridge:provision` now fails on a board whose webhook secret file is missing or unusable instead of reporting success, a new `bridge:init` command creates an agent's files, and `bridge:check` findings show their fix on a line of its own. &#9888; **Has upgrade steps:** see [`docs/CHANGELOG.md`](CHANGELOG.md) `## [0.118.0]` &sect; Upgrade warnings. |
| v0.117.0 | 2026-12-26 | **Minor** &mdash; a seat waiting for CI with `ci_await` is told as soon as the first job on its commit fails, once the repo's webhook sends *Workflow jobs*, and the unused Laravel start files are gone, so `GET /` answers 404. &#9888; **Has upgrade steps:** see [`docs/CHANGELOG.md`](CHANGELOG.md) `## [0.117.0]` &sect; Upgrade warnings. |
| v0.116.3 | 2026-12-26 | **Patch** &mdash; a date library update (Carbon) fixes two moderate and one low-severity advisory, none reachable from the bridge's code, and the board tools' log no longer calls a passing board error a refusal. &#9888; **Has upgrade steps:** see [`docs/CHANGELOG.md`](CHANGELOG.md) `## [0.116.3]` &sect; Upgrade warnings. |
| v0.116.2 | 2026-12-25 | **Patch** &mdash; `bridge:reconcile` no longer reads the pull request of a card that is already finished, so it makes far fewer GitHub requests on a board with many finished cards. &#9888; **Has upgrade steps:** see [`docs/CHANGELOG.md`](CHANGELOG.md) `## [0.116.2]` &sect; Upgrade warnings. |
| v0.116.1 | 2026-12-23 | **Patch** &mdash; a `~/` path setting now resolves to the same file in the webhook receiver as in a shell, and `writeback.json`'s `write_token_path` accepts `~/`. &#9888; **Has upgrade steps:** see [`docs/CHANGELOG.md`](CHANGELOG.md) `## [0.116.1]` &sect; Upgrade warnings. |
| v0.116.0 | 2026-12-23 | **Minor** &mdash; `bridge:check` now lists each GitHub token source with its file, repos and login so a leaked token can be traced, board tools tag a card `operator-directed` when its description says the operator asked for it, and a bad `write_token_path` blocks only its own repo instead of every repo; Laravel and other dependencies are updated. &#9888; **Has upgrade steps:** see [`docs/CHANGELOG.md`](CHANGELOG.md) `## [0.116.0]` &sect; Upgrade warnings. |
| v0.115.1 | 2026-12-22 | **Patch** &mdash; a Markdown library update (CommonMark) fixes one medium-severity advisory, and a new client snapshot updates the channel servers' Hono web framework, fixing one high and two medium-severity advisories; none is reachable from how the bridge or its channel server runs. &#9888; **Has upgrade steps:** see [`docs/CHANGELOG.md`](CHANGELOG.md) `## [0.115.1]` &sect; Upgrade warnings. |
| v0.115.0 | 2026-12-19 | **Minor** &mdash; a merged pull request whose title closes several cards now moves every one of them, not only one, and the pull-request comment that named the cards left behind is retired. &#9888; **Has upgrade steps:** see [`docs/CHANGELOG.md`](CHANGELOG.md) `## [0.115.0]` &sect; Upgrade warnings. |
| v0.114.0 | 2026-12-18 | **Minor** &mdash; a burst of events on one thread now reaches a seat as at most two channel notifications instead of one per event, a seat is no longer woken with CI results for a commit its pull request has already replaced, a merge that closes a second card now says that card did not move, and `bridge:check` warns when a seat looks live but its channel socket is missing. &#9888; **Has upgrade steps:** see [`docs/CHANGELOG.md`](CHANGELOG.md) `## [0.114.0]` &sect; Upgrade warnings. |
| v0.113.5 | 2026-12-17 | **Patch** &mdash; an HTTP client library update (Guzzle) fixes one high-severity advisory that does not apply to how the bridge runs. See [`docs/CHANGELOG.md`](CHANGELOG.md) `## [0.113.5]`. |
