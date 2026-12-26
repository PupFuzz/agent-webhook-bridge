#!/usr/bin/env bash
#
# already-green.sh <commit>: exit 0 only when `laravel-tests.yml` already passed on exactly the tree
# of <commit>, a commit just pushed to `dev`. Any other answer, a failed read included, is not 0: run
# the tests. Reads GitHub through `gh`, which takes its token from GH_TOKEN.
#
# GitHub does not record which merge commit a pull request run tested, so this proves it: when the
# head H already contains the `dev` commit it was merged onto, merging any earlier `dev` into H
# changes nothing, so every run tested the tree of H. This needs a `dev` that only moves forward
# (force-pushes blocked). The commit's subject only finds the pull request; git and GitHub's record
# decide. It trusts what the pull request's own laravel-tests.yml calls a pass: an edit that turns
# tests off on pull requests alone is for the review to catch.
set -euo pipefail

SHA="$1"
WORKFLOW=laravel-tests.yml

doubt() { printf 'already-green: running the tests: %s\n' "$1" >&2; exit 1; }
read_api() { timeout 20 gh api "repos/$GITHUB_REPOSITORY/$1" || doubt "could not read $1"; }

subject="$(git log -1 --format=%s "$SHA")"
[[ "$subject" =~ \(#([0-9]+)\)$ || "$subject" =~ ^Merge\ pull\ request\ \#([0-9]+)\  ]] \
    || doubt "the commit names no pull request"
pr="${BASH_REMATCH[1]}"

git fetch -q origin "refs/pull/$pr/head" || doubt "could not fetch the head of #$pr"
head="$(git rev-parse FETCH_HEAD)"
[[ "$(git rev-parse "$head^{tree}")" == "$(git rev-parse "$SHA^{tree}")" ]] \
    || doubt "the merged files differ from those of #$pr"
git merge-base --is-ancestor "$SHA^1" "$head" || doubt "#$pr was not up to date with dev when it merged"

# Every pull request run of the workflow on H must have passed, and all must come from one branch here.
runs="$(read_api "actions/workflows/$WORKFLOW/runs?event=pull_request&head_sha=$head&per_page=100")"
branch="$(jq -er --arg h "$head" --arg r "$GITHUB_REPOSITORY" --arg w ".github/workflows/$WORKFLOW" '
    .total_count as $n | .workflow_runs
    | select(length > 0 and length == $n)
    | select(all(.[]; .head_sha == $h and .event == "pull_request" and .path == $w
                      and .conclusion == "success" and .head_repository.full_name == $r))
    | map(.head_branch) | unique | select(length == 1) | .[0]' <<<"$runs")" \
    || doubt "$WORKFLOW did not pass in every run on the head of #$pr"

# No second pull request may share H: its runs could have tested another base.
pulls="$(read_api "pulls?state=all&per_page=100&head=${GITHUB_REPOSITORY%%/*}:$(jq -rn --arg b "$branch" '$b | @uri')")"
jq -e --arg h "$head" --arg s "$SHA" --argjson n "$pr" '
    length < 100 and (map(select(.head.sha == $h))
    | length == 1 and .[0].number == $n and .[0].base.ref == "dev" and .[0].merge_commit_sha == $s)' \
    <<<"$pulls" >/dev/null || doubt "#$pr is not the only pull request with this head, or did not merge as this commit"

# A changed base starts no new run. Only events known not to change the base are let through.
timeline="$(read_api "issues/$pr/timeline?per_page=100")"
jq -e 'length > 0 and length < 100 and all(.[]; .event | IN(
        "assigned", "closed", "commented", "commit-commented", "committed", "cross-referenced",
        "head_ref_deleted", "head_ref_force_pushed", "labeled", "line-commented", "mentioned", "merged",
        "milestoned", "demilestoned", "ready_for_review", "convert_to_draft", "referenced", "renamed",
        "reopened", "review_requested", "review_request_removed", "reviewed", "subscribed",
        "unassigned", "unlabeled", "unsubscribed"))' \
    <<<"$timeline" >/dev/null || doubt "#$pr has an event that may have changed its base"

printf 'already-green: #%s passed %s on this tree; its tests are not repeated\n' "$pr" "$WORKFLOW"
