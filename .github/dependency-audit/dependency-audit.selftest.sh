#!/usr/bin/env bash
# dependency-audit.selftest.sh — proves the shipped dependency-advisory gate CAN FAIL, fails
# for the right reason, and DISTINGUISHES an affected lockfile from a clean one (a check that
# cannot fail is a decoration; a check that reds on everything is one too).
#
# WHAT IT RUNS. Every leg executes the SHIPPED YAML's own shell, extracted verbatim from
# between the `# --- <name>` markers of workflows/dependency-audit.yml and
# workflows/dependency-ref-matrix.yml. Nothing here re-implements the audit, so an assertion
# cannot keep passing against logic the templates no longer ship. The extraction, the harness and
# the assertions are in `dependency-selftest-lib.sh` beside this file; the notices workflow has its
# own suites, `dependency-advisory-notices.selftest.sh` and its shape one.
#
# ZERO NETWORK IN EVERY LEG. The network seams (`osv_scan`, `advisory_fetch`,
# `registry_repo_lookup`, `reviewed_advisory_fetch`) live in the yml's CUSTOMIZE zone precisely
# so they can be replaced here by fixture readers. What that means for coverage, stated plainly
# rather than implied: of the SHIPPED seam bodies only `registry_repo_lookup` is executed, against a
# stub `curl`, and only while the workflow carries it unchanged: an adapted one is named as not run,
# since the stub knows only the shipped body's request. The others (the scanner, the `gh api` calls,
# the Packagist `curl`) are NOT: only their contract is asserted (they exist, and the block treats a
# non-zero exit and a payload of the wrong JSON type as RED). The first live run is what exercises
# them, and the real `curl`.
#
# WHAT "RED" MEANS, and where the list of reasons lives: the coord plugin's
# `docs/DEPENDENCY-AUDIT.md` § "Failure semantics" owns it, per code — this header does not
# restate it. The one part that belongs HERE is what the legs assert ON: the EXPORTED
# POPULATION (`errors`, `error_codes`), never the stderr log text. `err` prints AND increments
# a counter, nothing makes those agree, and a grep on the log is satisfied by an error the run
# never recorded — which is how a subshell-swallowed error once read as a clean run.
#
# THE CONTROLS. Mutants, each removing one guard from the extracted block, except the naive-fix
# range mutant, which removes both halves of the naive fix, the two belowtag re-narrowing
# mutants, which put back the narrower rule belowtag replaced, the two comma-OR mutants that put
# back a rule a fix removed (OR wherever some two pieces are apart, card#13220; OR wherever every
# piece is bounded, card#13228), and the patched-version mutants
# that put a named wrong reading in place of the shipped one (own line, tie, pre-release, a
# bounded range overruled, an interval that begins at or above the fix overruled, an unread range
# cleared by its patched text, a read range that cannot be compared overruled, the no-shared-lead
# reading widened or removed), and the reviewed-record mutants that use a global record the
# shipped block refuses. The §M mutants each require the leg that guard holds to change verdict:
# a fail-closed leg goes GREEN, or a range-grammar row (§V), patched-version row (§P) or
# reviewed-record row (§G) takes the named wrong reading. The acceptance-input mutants (card#11434)
# each remove or weaken one check (reviewer, date, versions, expiry, the expiry day being inclusive,
# the version an acceptance covers, or the rule that an acceptance touches only a RANGE-UNPARSEABLE
# entry) and require the §A leg it holds to change verdict or lose its finding. The one-line mutants
# each remove `oneline` from one site (the notice records, the statement's acceptance lines, the
# SOURCE2-RANGE-UNPARSEABLE detail) and require the forging leg that site feeds to see its forgery.
# The card#11604 mutants each remove one guard of `agreed` (what every reading of an unread range
# agrees on), or put back the reading of a bare version as exact that card#11604 rules out.
# The card#11368 mutants each remove one guard of names_pkg (which entries name the package) and
# require the §N row it holds to change verdict.
# Without them, a leg could be passing
# because the fixture is odd rather than because the shipped logic is closed. The §X mutant
# re-mints the swallowed-error defect and requires the class guard to catch it.
set -uo pipefail

SUITE=dependency-audit
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
. "$HERE/dependency-selftest-lib.sh" || { echo "FAIL: dependency-selftest-lib.sh is not beside this selftest, so no leg ran"; exit 1; }
need_workflows "$CALLER"
check_workflows_input dependency-audit.yml
check_workflows_input dependency-ref-matrix.yml

# ── §E extraction: the library extracted and parsed every callee block, or this suite ended ──
ok "$(wc -w <<< "$BLOCK_NAMES" | tr -d ' ') blocks extracted from the shipped callee, and they parse ($(printf '%s' "$BLOCKS" | wc -l) lines)"

REPORT_BLOCK="$(extract "$CALLER" "dep-matrix-report-assert")"
[ -n "$REPORT_BLOCK" ] || { fail "extraction of 'dep-matrix-report-assert' returned EMPTY — the caller's markers moved"; finish; }
ok "reporting-job block extracted from the shipped caller ($(printf '%s' "$REPORT_BLOCK" | wc -l) lines)"

# ── §S the SHIPPED seams: every one the blocks call is defined ────
SEAMS="$(sed -n '/CUSTOMIZE-BEGIN audit-seams/,/CUSTOMIZE-END audit-seams/p' "$CALLEE")"
missing=""
for fn in 'osv_scan()' 'advisory_fetch()' 'registry_repo_lookup()' 'reviewed_advisory_fetch()' 'packagist_fetch()'; do
  case "$SEAMS" in *"$fn"*) :;; *) missing="$missing $fn";; esac
done
if [ -n "$missing" ]; then
  fail "the shipped CUSTOMIZE zone no longer defines:$missing — the blocks below call them, so the template would fail at run time while this suite's stubs kept it green"
else
  ok "shipped CUSTOMIZE zone defines every network seam the blocks call"
fi

# ── §W PERMISSIONS ARE GRANTED PER JOB, AND THE AUDIT PAIR GRANTS NO WRITE (card#11434) ────
# No shipped audit workflow carries a top-level `permissions:`, every job under `jobs:` carries its
# own, and each is `{}` or a block mapping whose every entry is `read` or `none`. Anything else is
# refused, `write-all` and a flow mapping included: a grant this check cannot read is not a pass.
perm_violations() {  # stdin = a workflow -> one line per violation, so an empty output is the pass
  awk "$GRANTS_AWK" | awk -F'\t' '
    $1 == "(top level)" { print "a top-level permissions: grant"; next }
    { jobs++ }
    $2 == "NONE" { print "job " $1 " has no permissions: of its own"; next }
    $2 != "{}" { n = split($2, g, ", ")
                 for (i = 1; i <= n; i++) if (g[i] !~ /^[a-z-]+: (read|none)$/) print "job " $1 " grants " g[i] }
    END { if (!jobs) print "no job found under jobs:" }'
}
for wf in "$CALLEE" "$CALLER"; do
  perm="$(perm_violations < "$wf")"
  [ -z "$perm" ] && ok "$(basename "$wf"): no top-level permissions:, every job grants its own, and none grants a write" \
    || fail "$(basename "$wf"): permissions must be granted per job, and read only: $(tr '\n' ';' <<< "$perm")"
done
perm="$(printf 'on:\n  workflow_dispatch:\npermissions:\n  contents: read\njobs:\n  audit:\n    runs-on: x\n  report:\n    permissions: {}\n    runs-on: x\n' | perm_violations)"
has "$perm" 'a top-level permissions: grant' && has "$perm" 'job audit has no permissions:' && ! has "$perm" 'job report' \
  && ok "control: the per-job check reds on a workflow-level grant and on a job with no grant, and passes a job that has one" \
  || fail "control: the per-job check did not discriminate the workflow-level shape: $(tr '\n' ';' <<< "$perm")"
perm_control() {  # $1=shipped file $2=sed program planting a grant $3=the one violation it must report
  local got; got="$(sed "$2" "$1" | perm_violations)"
  [ "$got" = "$3" ] && ok "control: $(basename "$1") with a planted grant is refused ($3)" \
    || fail "control: a planted grant in $(basename "$1") should report '$3' alone, got '$(tr '\n' ';' <<< "$got")'"
}
perm_control "$CALLER" '/^  audit:$/,/^    strategy:$/{/^      contents: read$/d; s/^    permissions:$/    permissions: write-all/}' 'job audit grants write-all'
perm_control "$CALLER" 's/^    permissions: {}$/    permissions: write-all/' 'job report grants write-all'
perm_control "$CALLEE" 's/^      contents: read$/&\n      issues: "write"/' 'job audit grants issues: write'
perm_control "$CALLEE" 's/^      contents: read$/&\n      issues: write  # a trailing comment/' 'job audit grants issues: write'
perm_control "$CALLEE" '/^      contents: read$/d; s/^    permissions:$/    permissions: {issues: write}/' 'job audit grants {issues: write}'

# ── every key the caller passes is one the callee declares ────────────────────────────────
# GitHub refuses to start a called workflow when its caller passes an input or secret the callee
# does not declare, so a key dropped from one file and not the other fails every scheduled run.
# Prints one `input <name>` / `secret <name>` line per key: DECLARED_AWK reads the callee's
# `workflow_call:` inputs/secrets, PASSED_AWK the caller's `with:`/`secrets:` maps.
DECLARED_AWK='
  /^  workflow_call:/ { wc = 1; next }
  /^[^ #]/ || /^  [^ #]/ { wc = 0; sect = "" }
  wc && /^    inputs:/  { sect = "input"; next }
  wc && /^    secrets:/ { sect = "secret"; next }
  wc && /^    [^ #]/    { sect = "" }
  wc && sect != "" && /^      [A-Za-z0-9_-]+:/ { k = $1; sub(/:$/, "", k); print sect " " k }'
PASSED_AWK='
  /^    with:[[:space:]]*$/    { sect = "input"; next }
  /^    secrets:[[:space:]]*$/ { sect = "secret"; next }
  /^ {0,4}[^ #]/ { sect = "" }
  sect != "" && /^      [A-Za-z0-9_-]+:/ { k = $1; sub(/:$/, "", k); print sect " " k }'
undeclared() {  # $1 = callee, $2 = caller; prints each passed key the callee does not declare
  local declared; declared="$(awk "$DECLARED_AWK" "$1")"
  awk "$PASSED_AWK" "$2" | while IFS= read -r key; do
    has_line "$declared" "$key" || printf '%s\n' "$key"
  done
}
passed="$(awk "$PASSED_AWK" "$CALLER")"
missing="$(undeclared "$CALLEE" "$CALLER")"
if [ -z "$passed" ]; then
  fail "read no key the caller passes under with:/secrets: — the caller-callee check measured nothing"
elif [ -n "$missing" ]; then
  fail "the caller passes keys the callee does not declare (GitHub refuses the run): $(tr '\n' ';' <<< "$missing")"
else
  ok "every key the caller passes ($(tr '\n' ';' <<< "$passed")) is declared by the callee"
fi
missing="$(undeclared "$CALLEE" <(sed 's/^      ref: \${{ matrix.ref }}$/&\n      planted_undeclared: x/' "$CALLER"))"
[ "$missing" = "input planted_undeclared" ] \
  && ok "control: a caller passing an undeclared input is reported by name" \
  || fail "control: the planted undeclared input was not reported alone (got '$(tr '\n' ';' <<< "$missing")')"
missing="$(undeclared "$CALLEE" <(sed 's/^  report:$/    secrets:\n      PLANTED_SECRET: x\n&/' "$CALLER"))"
[ "$missing" = "secret PLANTED_SECRET" ] \
  && ok "control: a caller passing an undeclared secret is reported by name" \
  || fail "control: the planted undeclared secret was not reported alone (got '$(tr '\n' ';' <<< "$missing")')"

# ── the seams only this suite uses, and the fixture trees ─────────────────────────────────
OSV_GARBAGE='printf %s "osv-scanner: could not open lockfile"; return 1;'
OSV_ERR='return 127;'
# A results object on stdout and an exit code of a scan that did not complete.
OSV_FAILED_WITH_RESULTS='printf %s "{\"results\":[]}"; return 127;'
OSV_NO_PACKAGES='printf %s "{\"results\":[]}"; return 128;'
OSV_FINDING='printf %s "{\"results\":[{\"source\":{\"path\":\"composer.lock\"},\"packages\":[{\"package\":{\"ecosystem\":\"Packagist\",\"name\":\"some/pkg\",\"version\":\"1.0.0\"},\"vulnerabilities\":[{\"id\":\"GHSA-glob-al00-0001\"}]}]}]}";'
ADV_FAIL_DEP='case "$1" in fixture-org/control-repo) cat "$FIX/advisories/fixture-org@control-repo.json";; *) return 22;; esac'
ADV_RATELIMIT='case "$1" in fixture-org/control-repo) cat "$FIX/advisories/fixture-org@control-repo.json";; *) printf %s "{\"message\":\"API rate limit exceeded\"}";; esac'
ADV_EMPTY_CONTROL='printf %s "[]";'
REG_DOWN='echo "HTTP 503" >&2; return 1;'
REG_ONE_DOWN='case "$1" in resolvable-pkg) printf %s "fixture-org/control-repo";; *) echo "HTTP 503" >&2; return 1;; esac'
REG_ONE='case "$1" in resolvable-pkg) printf %s "fixture-org/control-repo";; *) return 0;; esac'

AFFECTED="$(mkrepo affected composer.lock.affected:composer.lock)"
CLEAN="$(mkrepo clean composer.lock.clean:composer.lock)"
EMPTY="$(mkrepo empty)"
NPM="$(mkrepo npm package-lock.json.npm:package-lock.json)"
NOPKGS="$(mkrepo nopkgs composer.lock.empty:composer.lock)"
CORRUPT="$(mkrepo corrupt composer.lock.corrupt:composer.lock)"

# Membership in an exported ARRAY field. Gated on jq's EXIT STATUS, so a withheld or
# unparseable population is a NO rather than an empty string that compares equal to nothing.
pop_has() { jq -e --arg k "$1" --arg v "$2" '(.[$k] // []) | index($v) != null' \
              <<< "$(sed -n 's/^population=//p' "$TMP/gh_output")" >/dev/null 2>&1; }
# The `affected` output — the AFFECTED rows of every source in machine form, for a reader that
# must not parse the log. Asserted with `jq -e`, so an absent output is a NO.
aff() { sed -n 's/^affected=//p' "$TMP/gh_output"; }

# ══ §1 THE DISCRIMINATING PAIR — the same package at two versions ════════════════════════
out="$(run_audit "$AFFECTED" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE")")"; rc=$?
if [ "$rc" -ne 0 ] \
   && has "$out" 'GHSA-f8fg-pg57-v4j8' \
   && [ "$(grep -c 'SOURCE2 league/commonmark' <<< "$out")" -eq 4 ]; then
  ok "MUST-RED leg: commonmark 2.9.0 reds (rc=$rc) on all FOUR repo-level HIGH advisories, the XSS named"
else
  fail "MUST-RED leg did not red on the four known advisories (rc=$rc): $out"
fi
[ "$(pop findings)" = "4" ] && ok "…and the population output carries findings=4" \
  || fail "population findings should be 4, got '$(pop findings)'"
jq -e 'length == 4 and all(.[]; .source == "2" and .ecosystem == "composer" and .package == "league/commonmark"
         and .version == "2.9.0" and .repo == "thephpleague/commonmark" and (.patched | type == "string"))
       and any(.[]; .ghsa == "GHSA-f8fg-pg57-v4j8")' <<< "$(aff)" >/dev/null 2>&1 \
  && ok "…and affected exports the same four rows in machine form, each marked source 2" \
  || fail "affected should carry the four commonmark rows as source 2, got '$(aff)'"
has "$out" 'POPULATION STATEMENT' \
  && ok "…and the POPULATION STATEMENT is still emitted on a RED run" \
  || fail "the population statement must be emitted even when the run reds: $out"
# ORDER, asserted on the SHIPPED driver rather than on the captured stream: stdout and stderr
# are merged into one pipe here, and their interleaving is a buffering artefact, not evidence.
# This reds if a later edit moves the statement after the verdict in the yml itself.
MAIN_BLOCK="$(extract "$CALLEE" dep-audit-main)"
stmt_line="$(grep -n '^ *population_statement' <<< "$MAIN_BLOCK" | head -1 | cut -d: -f1)"
verd_line="$(grep -n '^ *verdict' <<< "$MAIN_BLOCK" | head -1 | cut -d: -f1)"
if [ -n "$stmt_line" ] && [ -n "$verd_line" ] && [ "$stmt_line" -lt "$verd_line" ]; then
  ok "…and the shipped driver calls population_statement BEFORE verdict (line $stmt_line < $verd_line)"
else
  fail "the shipped driver must emit the population statement before any verdict (statement@${stmt_line:-none}, verdict@${verd_line:-none})"
fi
grep -q 'POPULATION STATEMENT' "$TMP/step_summary" \
  && ok "…and it reaches the step summary, not only stdout" \
  || fail "the statement never reached GITHUB_STEP_SUMMARY (a summary written after an exit is a summary nobody sees)"

out="$(run_audit "$CLEAN" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE")")"; rc=$?
if [ "$rc" -eq 0 ] && has "$out" 'VERDICT: GREEN'; then
  ok "MUST-GREEN leg: the same lockfile at 2.10.0 passes (rc=0) — the check DISTINGUISHES, it does not merely refuse"
else
  fail "MUST-GREEN leg should pass at 2.10.0 (rc=$rc): $out"
fi
[ "$(pop status)" = "audited" ] && [ "$(pop manifests)" = "1" ] && [ "$(pop packages)" = "2" ] \
  && [ "$(pop resolved)" = "1" ] && [ "$(pop unresolved)" = "1" ] \
  && ok "…and the population output names what was read (1 lockfile, 2 production packages, 1 resolved, 1 not)" \
  || fail "clean-leg population wrong: $(sed -n 's/^population=//p' "$TMP/gh_output")"
[ "$(aff)" = "[]" ] \
  && ok "…and affected is [] — exported, and empty" \
  || fail "the clean leg's affected should be [], got '$(aff)'"
has "$out" 'commonmark-devonly' \
  && fail "a packages-dev entry leaked into the production population" \
  || ok "…and the dev-only package is excluded (2 packages, not 3)"
has "$out" 'UNRESOLVED PACKAGES' \
  && ok "…and the unresolved package is NAMED in the statement, not dropped" \
  || fail "an unresolved package must be named in the population statement: $out"
pop_has supported_manifests composer.lock \
  && ok "…and the exported population NAMES the manifest source 2 could read" \
  || fail "supported_manifests should carry composer.lock, got '$(pop supported_manifests)'"

# ══ §2 FAIL-CLOSED LEGS — each seen to fail, with its own named reason ════════════════════
red_because() {  # $1=label $2=repo $3=seam-prelude $4=expected code [$5=control repo, BARE owner/repo]
  local out rc errs
  # $5 is forwarded POSITIONALLY into run_audit's control slot, so it must be a bare
  # `<owner>/<repo>`. A `NAME=value` here is someone writing it as an env assignment: the whole
  # string becomes the repo NAME, no fixture seam matches, the CONTROL read fails, and the leg
  # reds on SOURCE2-CONTROL-FAILED instead of the reason under test — green for the wrong
  # reason, and blind to the defect it exists to catch. That shipped once. Refuse the SHAPE
  # here rather than re-checking each call site.
  case "${5:-}" in
    *=*) fail "$1: control-repo argument '$5' is an env assignment, not a bare <owner>/<repo> — this leg would red on the CONTROL read, not on the reason under test"; return 0 ;;
  esac
  out="$(run_audit "$2" "$3" "${5:-}")"; rc=$?
  errs="$(pop errors)"
  # ⛔ ASSERT ON THE EXPORTED POPULATION, NEVER ON THE LOG TEXT. A `printf` to stderr and the
  # counter that drives the verdict are two different facts, and only the counter is what the
  # caller's reporting job reads. A grep for the log line is satisfied by an error that
  # incremented nothing — which is exactly how a swallowed error once read as a clean run.
  if [ "$rc" -ne 0 ] && [[ $errs =~ ^[0-9]+$ ]] && [ "$errs" -ge 1 ] && pop_has error_codes "$4"; then
    ok "$1 → RED with AUDIT-ERROR[$4] RECORDED in the population (errors=$errs, rc=$rc)"
  else
    fail "$1 should red with AUDIT-ERROR[$4] recorded in the population (rc=$rc, errors='$errs', codes='$(pop error_codes)'): $out"
  fi
}

red_because "advisory FETCH error on a dependency (control still readable)" \
  "$AFFECTED" "$(seam "$OSV_CLEAN" "$ADV_FAIL_DEP" "$REG_NONE")" SOURCE2-FETCH-FAILED \
  fixture-org/control-repo
red_because "advisory response that is NOT a JSON array (a rate-limit body)" \
  "$AFFECTED" "$(seam "$OSV_CLEAN" "$ADV_RATELIMIT" "$REG_NONE")" SOURCE2-UNPARSEABLE \
  fixture-org/control-repo
red_because "the source-2 CONTROL comes back EMPTY (token cannot read another org's advisories)" \
  "$CLEAN" "$(seam "$OSV_CLEAN" "$ADV_EMPTY_CONTROL" "$REG_NONE")" SOURCE2-CONTROL-EMPTY
red_because "scanner output that does not parse" \
  "$CLEAN" "$(seam "$OSV_GARBAGE" "$ADV_FIXTURE" "$REG_NONE")" SOURCE1-UNPARSEABLE
red_because "scanner exits non-zero with NO output at all" \
  "$CLEAN" "$(seam "$OSV_ERR" "$ADV_FIXTURE" "$REG_NONE")" SOURCE1-SCANNER-FAILED
red_because "scanner exits 127 (its general error) although it printed a results object" \
  "$CLEAN" "$(seam "$OSV_FAILED_WITH_RESULTS" "$ADV_FIXTURE" "$REG_NONE")" SOURCE1-SCANNER-FAILED
red_because "scanner exits 128 (it found no packages) although it printed a results object" \
  "$CLEAN" "$(seam "$OSV_NO_PACKAGES" "$ADV_FIXTURE" "$REG_NONE")" SOURCE1-SCANNER-FAILED
red_because "a ref carrying NO lockfiles (a green here would be a green over nothing)" \
  "$EMPTY" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE")" NO-MANIFESTS
red_because "a lockfile that does not parse (never read as 'no dependencies')" \
  "$CORRUPT" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE")" SOURCE2-LOCKFILE-UNPARSEABLE
red_because "a readable lockfile that yields ZERO production packages" \
  "$NOPKGS" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE")" NO-PACKAGES
red_because "npm packages present, every lookup answers and NOT ONE names a repository" \
  "$NPM" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE")" SOURCE2-NPM-RESOLUTION-EMPTY
red_because "every npm registry lookup fails" \
  "$NPM" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_DOWN")" SOURCE2-NPM-LOOKUP-FAILED
[ "$(pop error_codes)" = '["SOURCE2-NPM-LOOKUP-FAILED"]' ] \
  && ok "…and a registry that is down is one error, not also SOURCE2-NPM-RESOLUTION-EMPTY" \
  || fail "a registry that is down should record one code, got '$(pop error_codes)'"
red_because "ONE npm registry lookup fails and the other resolves" \
  "$NPM" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_ONE_DOWN")" SOURCE2-NPM-LOOKUP-FAILED
out="$(cat "$TMP/audit_out")"
[ "$(pop packages)/$(pop resolved)/$(pop unresolved)" = 2/1/1 ] \
  && has "$out" 'failed for 1 of 2 npm package(s)' && has "$out" 'unresolvable-pkg (HTTP 503)' \
  && has "$out" 'without one: 1 package(s)' && has "$out" '1 of them because the registry lookup failed' \
  && ok "…and the counts still add up (2 = 1 + 1), and the error and the statement both name the failed lookup" \
  || fail "a failed lookup must be counted once and named (packages/resolved/unresolved=$(pop packages)/$(pop resolved)/$(pop unresolved)): $out"
# a candidate repo token that is not <owner>/<repo>: NAMED and RED, never quietly demoted to
# "unresolved", which would shrink source 2's population by exactly one package per bad token
BADREPO="$(mkrepo badrepo composer.lock.clean:composer.lock)"
sed -i 's|github.com/thephpleague/commonmark.git|github.com/the;evil league/commonmark.git|' \
  "$BADREPO/composer.lock"
red_because "a lockfile whose repo token is not <owner>/<repo> (never silently unresolved)" \
  "$BADREPO" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE")" SOURCE2-REPO-TOKEN-INVALID

# the no-manifests run must STILL export a population, so the caller's reporting job can red
out="$(run_audit "$EMPTY" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE")")"
[ "$(pop manifests)" = "0" ] && [ "$(pop status)" = "error" ] \
  && ok "…and the empty-tree run still EXPORTS its population (manifests=0, status=error) for the reporting job" \
  || fail "an audit that found nothing must still export a population naming the nothing: $(cat "$TMP/gh_output")"

# an unrecognised range form must never read as "not affected". Its patched version is left in
# place: 2.10.0 is that advisory's own fix, at the version, and patched text never clears a range
# the parser does not read (card#11106). It has no vendored reviewed record, so the lookup fails.
mkdir -p "$TMP/badrange/advisories"
jq '[.[0] | .vulnerabilities[0].vulnerable_version_range = "sometime after 1.0"]' \
  "$FIX/advisories/thephpleague@commonmark.json" > "$TMP/badrange/advisories/thephpleague@commonmark.json"
cp "$FIX/advisories/fixture-org@control-repo.json" "$TMP/badrange/advisories/"
ADV_BADRANGE='cat "'"$TMP"'/badrange/advisories/$(printf %s "$1" | tr / @).json";'
out="$(run_audit "$CLEAN" "$(seam "$OSV_CLEAN" "$ADV_BADRANGE" "$REG_NONE")" fixture-org/control-repo)"; rc=$?
if [ "$rc" -ne 0 ] && has "$out" 'AUDIT-ERROR[SOURCE2-RANGE-UNPARSEABLE]'; then
  ok "an advisory range form the audit cannot parse → RED, never a quiet 'not affected'"
else
  fail "an unparseable range must red (rc=$rc): $out"
fi

# ══ §V THE RANGE GRAMMAR — live advisory range strings through the SHIPPED matcher ═════════
# Every row except those marked SYNTHETIC is a `vulnerable_version_range` copied verbatim from a
# published repository advisory, fetched 2026-09-28 (the card 13220 rows 2026-11-13, the card 13874
# rows 2026-11-25) with
# `gh api repos/<owner>/<repo>/security-advisories`. The verdicts come from that advisory's own
# `patched_versions` and, where GitHub reviewed it, from the global advisory's per-range split
# (`gh api /advisories/<GHSA>`). The grammar and its sources are stated once, above in_range in
# the callee; this table does not restate them. A SYNTHETIC row's verdict was checked on 2026-09-28
# (the card 13220 rows on 2026-11-13, against npm semver 7.6.1 and composer/semver 3.4.4) against
# npm's `semver` and `composer/semver` (with `;` and `&&` spelled as a space, `=>` as `>=`,
# `through` as `-`, and for the card 13220 rows the comma between pieces also as `||`): where
# either reads its version as affected, the row reads AFFECTED or RANGE-UNPARSEABLE, never clean.
# The card 13220 rows added in its r1 fix round read RANGE-UNPARSEABLE, which that rule allows
# whatever either reads, and were not run through either.
# Fields are `#`-separated because the ranges themselves carry `,`, `;`, `|` and `&`.
#   want = AFFECTED | clean | RANGE-UNPARSEABLE     (clean = no verdict row at all)
RANGE_TABLE='>= 1.3.0; <=2.10.1#2.10.1#AFFECTED#commonmark GHSA-97jj-33gv-5xf9 (;)
>= 1.3.0; <=2.10.1#2.10.2#clean#commonmark GHSA-97jj-33gv-5xf9 (;)
<1.1.4 || >=2.0.0, <2.1.1#1.1.3#AFFECTED#flysystem GHSA-9f46-5r25-5wfm (||, left)
<1.1.4 || >=2.0.0, <2.1.1#2.1.0#AFFECTED#flysystem GHSA-9f46-5r25-5wfm (||, right)
<1.1.4 || >=2.0.0, <2.1.1#1.1.4#clean#flysystem GHSA-9f46-5r25-5wfm (||, between)
<1.1.4 || >=2.0.0, <2.1.1#2.1.1#clean#flysystem GHSA-9f46-5r25-5wfm (||, above)
>=3.0.0 && <3.8.4#3.8.3#AFFECTED#carbon GHSA-j3f9-p6hm-5w6q (&&)
>=3.0.0 && <3.8.4#3.8.4#clean#carbon GHSA-j3f9-p6hm-5w6q (&&)
=>2.0.0, <=2.1.0#2.1.0#AFFECTED#psr7 GHSA-q7rv-6hp3-vh96 (=>)
=>2.0.0, <=2.1.0#1.9.9#clean#psr7 GHSA-q7rv-6hp3-vh96 (=>)
>= 8.0.0 < 8.20.1#8.20.0#AFFECTED#ws GHSA-58qx-3vcg-4xpx (space)
>= 8.0.0 < 8.20.1#8.20.1#clean#ws GHSA-58qx-3vcg-4xpx (space)
>= 1.1.0 < 5.2.5, >= 6.0.0 < 6.2.4, >= 7.0.0 < 7.5.11, >= 8.0.0 < 8.21.0#6.1.0#AFFECTED#ws GHSA-96hv-2xvq-fx4p (comma = OR) THE FAIL-OPEN CONTROL
>= 1.1.0 < 5.2.5, >= 6.0.0 < 6.2.4, >= 7.0.0 < 7.5.11, >= 8.0.0 < 8.21.0#8.20.9#AFFECTED#ws GHSA-96hv-2xvq-fx4p (comma = OR, last)
>= 1.1.0 < 5.2.5, >= 6.0.0 < 6.2.4, >= 7.0.0 < 7.5.11, >= 8.0.0 < 8.21.0#5.9.0#clean#ws GHSA-96hv-2xvq-fx4p (comma = OR, gap)
>= 1.1.0 < 5.2.5, >= 6.0.0 < 6.2.4, >= 7.0.0 < 7.5.11, >= 8.0.0 < 8.21.0#8.21.0#clean#ws GHSA-96hv-2xvq-fx4p (comma = OR, patched)
>= 5.0.0 < 5.2.3, >= 6.0.0 < 6.2.2, >= 7.0.0 < 7.4.6 #7.4.5#AFFECTED#ws GHSA-6fc8-4gx4-v693 (comma = OR, trailing space)
< 5.2.8, >= 6.0.0 < 6.2.7, >= 7.0.0 < 7.5.14, >= 8.0.0 < 8.23.0#8.21.3#AFFECTED#ws GHSA-37g9-w4hg-h9qr (card 13220: comma = OR, no two pieces share a version)
< 5.2.8, >= 6.0.0 < 6.2.7, >= 7.0.0 < 7.5.14, >= 8.0.0 < 8.23.0#8.23.0#clean#ws GHSA-37g9-w4hg-h9qr (card 13220: comma = OR, at the fix of the 8 line)
< 5.2.8, >= 6.0.0 < 6.2.7, >= 7.0.0 < 7.5.14, >= 8.0.0 < 8.23.0#5.2.7#AFFECTED#ws GHSA-37g9-w4hg-h9qr (card 13220: comma = OR, the open first piece)
< 5.2.8, >= 6.0.0 < 6.2.7, >= 7.0.0 < 7.5.14, >= 8.0.0 < 8.23.0#7.5.14#clean#ws GHSA-37g9-w4hg-h9qr (card 13220: comma = OR, at the fix of the 7 line)
>= 1.5.0, < 2.10.0#2.9.0#AFFECTED#commonmark GHSA-8rr7-cvq3-gmfh (GitHub documented shape)
>= 1.5.0, < 2.10.0#2.10.0#clean#commonmark GHSA-8rr7-cvq3-gmfh (GitHub documented shape)
2.3.0 - 2.8.1#2.8.1#AFFECTED#commonmark GHSA-hh8v-hgvp-g3f5 (hyphen)
0.15.6 through 0.18.0#0.18.1#clean#commonmark GHSA-rfj4-8hcc-qvwm (through)
> 2.0, < 2.3, > 3.0, < 3.2#3.1#RANGE-UNPARSEABLE#SYNTHETIC: GitHub docs example of the refused multi-range field (AND would read clean)
>= 3.0, < 2.0#2.5#RANGE-UNPARSEABLE#SYNTHETIC: an empty interval is a misread, never "no version"
>= 1.0 < 2.0, >= 3.0#3.5#AFFECTED#SYNTHETIC (card 13220): a bounded and an open piece that share no version read as OR, the one reading that describes a version
>= 1.0 < 2.0, >= 3.0#2.5#clean#SYNTHETIC (card 13220): a version between two pieces that share no version is in neither
< 2.0, >= 1.0 < 3.0#2.5#RANGE-UNPARSEABLE#SYNTHETIC (card 13220): two pieces that share a version have a second reading, AND (AND reads 2.5 clean, OR affected)
>= 1.0.0 < 1.5.3, >= 2.0.0, < 2.0.5#3.0.0#RANGE-UNPARSEABLE#SYNTHETIC (card 13220 r1 review): the lone ">= 2.0.0" and "< 2.0.5" pair into one range by GitHub comma form, a second reading, so not read (§G decides it)
< 6.20.45, >= 7.0.0 < 7.30.7, >= 8.0.0, < 8.83.27#11.0.0#RANGE-UNPARSEABLE#SYNTHETIC (card 13220 r1 review): laravel-like, the lone ">= 8.0.0" and "< 8.83.27" pair into one range, so not read (§G decides it)
< 0.5, >= 1.0 < 3.0, < 2.0#2.5#RANGE-UNPARSEABLE#SYNTHETIC (card 13220): a bounded piece and the lone upper bound beside it share a version (ANDed they read 2.5 clean, OR affected)
< 1.0, >= 2.0 < 3.0, < 0.5#0.7#RANGE-UNPARSEABLE#SYNTHETIC (card 13220): two pieces that are not neighbours share a version (ANDed they read 0.7 clean, OR affected)
>= 1.0 < 3.0, >= 2.0 < 4.0#1.5#RANGE-UNPARSEABLE#SYNTHETIC (card 13228): bounded pieces that share a version have a second reading, AND (AND reads 1.5 clean, OR affected)
>= 1.0 < 3.0, >= 2.0 < 4.0#2.5#RANGE-UNPARSEABLE#SYNTHETIC (card 13228): a version both overlapping bounded pieces hold is not read either (§G decides it)
= 1.0, = 2.0#1.0#RANGE-UNPARSEABLE#SYNTHETIC: two equalities under one AND
>= 1.0,, < 2.0#1.5#RANGE-UNPARSEABLE#SYNTHETIC: an empty piece
>= 1.0 | < 2.0#1.5#RANGE-UNPARSEABLE#SYNTHETIC: a single pipe is not read
^1.2.3#1.5.0#RANGE-UNPARSEABLE#SYNTHETIC: caret is not read
< 2.x#1.5#RANGE-UNPARSEABLE#SYNTHETIC: unparseable bound
>= 1.0.0 && <= 2.3#2.3.5#AFFECTED#SYNTHETIC: partial <= under && reads as the next minor, exclusive (npm)
>= 8.0.0 <= 8.20#8.20.1#AFFECTED#SYNTHETIC: partial <= under space AND
>= 8.0.0 <= 8.20#8.21.0#clean#SYNTHETIC: partial <= stops below the next minor
<= 2.3 || >= 3.0, < 3.1#2.3.5#AFFECTED#SYNTHETIC: partial <= inside ||
= 1.2 || = 1.4#1.2.5#AFFECTED#SYNTHETIC: partial = reads as the whole minor (npm)
= 1.2 || = 1.4#1.3.0#clean#SYNTHETIC: partial = stops below the next minor
1.0 - 2.3 || >= 3.0#2.3.5#AFFECTED#SYNTHETIC: partial hyphen upper end inside ||
1.0 - 2.3#2.3.5#AFFECTED#SYNTHETIC: partial hyphen upper end
1.0 - 2.3#2.4.0#clean#SYNTHETIC: partial hyphen upper end stops below the next minor
>= 1.0; < 2.0.0-beta.3#2.0.0-beta.1#RANGE-UNPARSEABLE#SYNTHETIC: two pre-release tags on one core under ; cannot be ordered
>= 1.0.0 < 2.0.0-beta.3#2.0.0-beta.1#RANGE-UNPARSEABLE#SYNTHETIC: two pre-release tags on one core under space AND cannot be ordered
< 2.0.0-beta.3#2.0.0-beta.1#RANGE-UNPARSEABLE#SYNTHETIC: two pre-release tags on one core cannot be ordered
< 2.0.0-beta.3#2.0.0-beta.3#clean#SYNTHETIC: identical pre-release tags compare equal
> 2.0.0-rc.1, < 2.0.0#2.0.0-rc.2#RANGE-UNPARSEABLE#SYNTHETIC: one undecidable bound beside a true one is undecidable
>= 2.0.0-rc.1 < 2.0.0-rc.5#3.0.0#clean#SYNTHETIC (card 11604): bounds whose pre-release tags cannot be ordered are not read, and an untagged version on a higher core is above both in either order
>= 2.0.0-rc.1 < 2.0.0-rc.5#1.5.0#clean#SYNTHETIC (card 13874): bounds whose pre-release tags cannot be ordered are not read, and an untagged version on a lower core is below both in either order
>= 3.6.0-alpha.1, < 3.6.0-rc.15#3.5.46#clean#@vue/shared GHSA-4vq7-jqv7-j374 (card 13874): an untagged version on a lower core than both bounds, whose tags cannot be ordered
>= 3.6.0-alpha.1, < 3.6.0-rc.15#3.6.0#RANGE-UNPARSEABLE#@vue/shared GHSA-4vq7-jqv7-j374 (card 13874): an untagged version on the core of both bounds, whose tags cannot be ordered, is not decided
>= 1.0.0 < 2.0.0#1.0.0-beta#AFFECTED#SYNTHETIC: >= admits the pre-releases of its own core (Composer reads >= X as >= X-dev)
> 1.0.0, < 2.0.0#1.0.0-p1#RANGE-UNPARSEABLE#SYNTHETIC: a Composer patch tag sits ABOVE its core, an npm tag below
= 1.2.3#1.2.3-stable#RANGE-UNPARSEABLE#SYNTHETIC: Composer reads -stable as EQUAL to its core, npm below
= 1.2.3#v1.2.3-stable#RANGE-UNPARSEABLE#SYNTHETIC: Composer reads -stable as EQUAL to its core (v prefix)
<= 1.2.3-stable#1.2.3#RANGE-UNPARSEABLE#SYNTHETIC: a -stable bound is EQUAL to its core in Composer
> 1.2.3#1.2.3-p1-dev#RANGE-UNPARSEABLE#SYNTHETIC: Composer reads -p1-dev as ABOVE its core, npm below
> 1.2.3#1.2.3-patch1-dev#RANGE-UNPARSEABLE#SYNTHETIC: Composer reads -patch1-dev as ABOVE its core, npm below
0 through 1.2.3-patch1-dev#v1.2.3#RANGE-UNPARSEABLE#SYNTHETIC: a -patch1-dev upper end sits ABOVE its core in Composer
<1.2.3-patch1-dev && =>1#1.2.3#RANGE-UNPARSEABLE#SYNTHETIC: a -patch1-dev upper bound under && sits ABOVE its core in Composer
> 1.2.3#1.2.3-RC1-dev#clean#SYNTHETIC: a tag both ecosystems order below its core still reads below it
= 1.2.3#1.2.3#AFFECTED#SYNTHETIC: exact equality holds on its own version
= 1.2.3#1.2.4#clean#SYNTHETIC: exact equality does not hold on another version
1.17.0#1.19.0#RANGE-UNPARSEABLE#axios GHSA-r4gj-5m52-g5wh: a bare version is not read, since its reviewed global record reads ">= 1.17.0, < 1.20.0" (PM ruling card#11106 c-10035; §G decides it)
1.15.2#1.15.2#AFFECTED#axios GHSA-654m-c8p4-x5fp (card 11604): a bare version holds the version equal to it in every reading (its reviewed global record reads "= 1.15.2")
1.16.0#1.16.0#AFFECTED#follow-redirects GHSA-8r9p-f939-6h3c (card 11604): the version equal to the bare version
1.16.0#1.16.1#RANGE-UNPARSEABLE#follow-redirects GHSA-8r9p-f939-6h3c (card 11604): with no patched version, a version above the bare version is not decided
>=1.0.0-a.1 <1.0.0-b.2 || >=3.0.0#2.0.0#clean#SYNTHETIC (card 11604 r3): an unordered pair as one alternative of a composite whose other alternative excludes the version, above both bounds
>=1.0.0-a.1 <1.0.0-b.2 || >=3.0.0#3.1.0#AFFECTED#SYNTHETIC (card 11664): an unordered pair as one alternative of a composite whose other alternative holds the version, so every reading holds it
< 2.0.0 ==1.2.0#1.2.0#RANGE-UNPARSEABLE#SYNTHETIC (card 11664 r1 review): an = after a version followed by another = has no two readings, so the text is not read (its first reading would be the text itself)
< 1.5.0 == 1.0.0#1.2.0#RANGE-UNPARSEABLE#SYNTHETIC (card 11664 r1 review): a spaced == after a version has no two readings either, so the text is not read
> 0.5.0 =< 2.0.0 =< 2.0.0 =< 2.0.0 =< 2.0.0 =< 2.0.0 =< 2.0.0 =< 2.0.0 =< 2.0.0 =< 2.0.0 =< 2.0.0 =< 2.0.0 =< 2.0.0 =< 2.0.0 =< 2.0.0 =< 2.0.0 =< 2.0.0#1.2.0#RANGE-UNPARSEABLE#SYNTHETIC (card 11664 r2 review): an = after every version, many times over, is not read, and their readings are not multiplied out, so the row returns at once'

LIB_BLOCK="$(extract "$CALLEE" dep-audit-lib)"
vmatch_prog() {  # $1 = dep-audit-lib block text -> the VMATCH_JQ program that text defines
  bash -c "set -euo pipefail
$1
printf '%s' \"\$VMATCH_JQ\""
}
# A row whose matcher does not return reads TIMEOUT, so a range the matcher loops on is a named
# failing row and not a hung suite (the `==` rows of §V). A row returns in well under a second;
# the bound only has to sit far above that on a loaded runner.
VERDICT_TIMEOUT=20
verdict_of() {   # $1=jq program $2=range $3=patched_versions (NULL = a JSON null) $4=version
                 # [$5=ghsa $6=ecosystem:package $7=reviewed-record map file, none = no record
                 #  $8=the advisory's package field, absent = the package itself] -> verdict | clean | TIMEOUT
  local adv ghsa="${5:-GHSA-tabl-e000-0001}" pkg="${6:-npm:p}" map="${7:-}" eco name field out rc
  eco="${pkg%%:*}"; name="${pkg#*:}"; field="${8-$name}"
  adv="$(jq -cn --arg g "$ghsa" --arg e "$eco" --arg n "$field" --arg r "$2" --arg p "$3" '[{ghsa_id: $g, withdrawn_at: null, vulnerabilities: [{package: {ecosystem: $e, name: $n}, vulnerable_version_range: $r, patched_versions: (if $p == "NULL" then null else $p end)}]}]')"
  if [ -n "$map" ]; then
    out="$(timeout "$VERDICT_TIMEOUT" jq -r --arg package "$name" --arg version "$4" --arg ecosystem "$eco" --slurpfile reviewed "$map" "$1" <<< "$adv")"
  else
    out="$(timeout "$VERDICT_TIMEOUT" jq -r --arg package "$name" --arg version "$4" --arg ecosystem "$eco" "$1" <<< "$adv")"
  fi
  rc=$?
  [ "$rc" -eq 124 ] && { echo TIMEOUT; return 0; }
  [ "$rc" -eq 0 ] || return "$rc"
  jq -r 'if length == 0 then "clean" else .[0].verdict end' <<< "$out"
}
range_rows() {   # $1 = jq program -> "got#range#version#want#source", one per table row
  # The range table carries no patched version (a JSON null), so each row's verdict is the
  # range's alone; the patched-version reading has its own table (§P) below.
  local prog="$1" range version want src got
  while IFS='#' read -r range version want src; do
    [ -n "$range" ] || continue
    got="$(verdict_of "$prog" "$range" NULL "$version")" || got="JQ-ERROR"
    printf '%s#%s#%s#%s#%s\n' "$got" "$range" "$version" "$want" "$src"
  done <<< "$RANGE_TABLE"
}
SHIPPED_PROG="$(vmatch_prog "$LIB_BLOCK")"
case "$SHIPPED_PROG" in
  *'def in_range'*) ok "range table: VMATCH_JQ extracted from the shipped callee block" ;;
  *) fail "range table: could not extract VMATCH_JQ from the shipped block — every row below would be testing nothing"; finish ;;
esac
RANGE_OUT="$(range_rows "$SHIPPED_PROG")"
n_table="$(grep -c . <<< "$RANGE_TABLE")"
n_ran="$(grep -c . <<< "$RANGE_OUT")"
[ "$n_ran" -eq "$n_table" ] && [ "$n_table" -gt 0 ] \
  && ok "range table: every row ran ($n_ran of $n_table)" \
  || fail "range table ran $n_ran of $n_table rows — rows are being dropped by the reader"
while IFS='#' read -r got range version want src; do
  [ -n "$got" ] || continue
  [ "$got" = "$want" ] && ok "range '$range' @ $version → $got  [$src]" \
    || fail "range '$range' @ $version should be $want, got $got  [$src]"
done <<< "$RANGE_OUT"

# ══ §N THE PACKAGE FIELD — which advisory entries name the audited package (card#11368) ═════
# The package field is maintainer text, read by names_pkg in the callee. Every row is matched
# against the range "< 2.0.0", which holds 1.0.0, so a row reads AFFECTED where the field names
# the package, clean where it names others, and NAME-UNPARSEABLE where it is not read. At a version
# that does not parse (dev-main), the row reads VERSION-UNPARSEABLE only where the field names the
# package or is not read. Rows not marked SYNTHETIC copy a live field verbatim
# (fixtures/advisories/axios@axios.json, laravel@framework.json).
# Fields are `#`-separated: version#field#ecosystem:package#want#source (the version first, so no
# package name is followed by `#<digit>`); an empty second field is the empty package field.
NAME_TABLE='1.0.0#axios/#npm:axios#AFFECTED#axios GHSA-4hjh-wcwx-xvwj: a trailing slash
1.0.0#laravel/framework, illuminate/database#composer:laravel/framework#AFFECTED#laravel GHSA-4mg9-vhxq-vm7j: two packages in one field, the first
1.0.0#laravel/framework, illuminate/database#composer:illuminate/database#AFFECTED#laravel GHSA-4mg9-vhxq-vm7j: two packages in one field, the second
1.0.0#laravel/framework, illuminate/database#composer:illuminate/support#clean#SYNTHETIC: a package the list does not name is not matched
1.0.0#@hono/node-server/#npm:@hono/node-server#AFFECTED#SYNTHETIC: a scoped name with a trailing slash
1.0.0# axios #npm:axios#AFFECTED#SYNTHETIC: whitespace around the one name
1.0.0#Axios#npm:axios#AFFECTED#SYNTHETIC: the field equal to the package in another case
1.0.0#Some!Pkg#npm:some!pkg#AFFECTED#SYNTHETIC: a field equal to the package names it, even with characters the list reading refuses
1.0.0#follow-redirects#npm:axios#clean#SYNTHETIC: the name of another package
1.0.0#axios (npm)#npm:axios#NAME-UNPARSEABLE#SYNTHETIC: words around a name are not read
1.0.0#axios; follow-redirects#npm:axios#NAME-UNPARSEABLE#SYNTHETIC: a separator other than the comma is not read
1.0.0#axios,#npm:axios#NAME-UNPARSEABLE#SYNTHETIC: an empty piece is not read
1.0.0#axios//#npm:axios#NAME-UNPARSEABLE#SYNTHETIC: only one trailing slash is dropped
1.0.0##npm:axios#NAME-UNPARSEABLE#SYNTHETIC: an empty package field is not read
1.0.0#@babel/#npm:@babel/core#NAME-UNPARSEABLE#SYNTHETIC: an npm scope with no name after it is not an npm name
1.0.0#axios/lib#npm:axios#NAME-UNPARSEABLE#SYNTHETIC: a path below an npm name is not an npm name
1.0.0#laravel/#composer:laravel/framework#NAME-UNPARSEABLE#SYNTHETIC: a Composer vendor with no package after it is not a Composer name
dev-main#axios/#npm:axios#VERSION-UNPARSEABLE#SYNTHETIC: an uncomparable version, against a field naming the package with a trailing slash
dev-main#axios (npm)#npm:axios#VERSION-UNPARSEABLE#SYNTHETIC: an uncomparable version, against a field that is not read
dev-main#follow-redirects#npm:axios#clean#SYNTHETIC: an uncomparable version, against a field naming another package'
name_rows() {   # $1 = jq program -> "got#field#package@version#want#source", one per table row
  local prog="$1" field pkg version want src got
  while IFS='#' read -r version field pkg want src; do
    [ -n "$pkg" ] || continue
    got="$(verdict_of "$prog" "< 2.0.0" NULL "$version" "" "$pkg" "" "$field")" || got="JQ-ERROR"
    printf '%s#%s#%s#%s#%s\n' "$got" "$field" "${pkg#*:}@$version" "$want" "$src"
  done <<< "$NAME_TABLE"
}
NAME_OUT="$(name_rows "$SHIPPED_PROG")"
n_table="$(grep -c '#' <<< "$NAME_TABLE")"
n_ran="$(grep -c . <<< "$NAME_OUT")"
[ "$n_ran" -eq "$n_table" ] && [ "$n_table" -gt 0 ] \
  && ok "package-field table: every row ran ($n_ran of $n_table)" \
  || fail "package-field table ran $n_ran of $n_table rows — rows are being dropped by the reader"
while IFS='#' read -r got field pv want src; do
  [ -n "$got" ] || continue
  [ "$got" = "$want" ] && ok "package field '$field' for $pv → $got  [$src]" \
    || fail "package field '$field' for $pv should be $want, got $got  [$src]"
done <<< "$NAME_OUT"

# ══ §P THE PATCHED VERSIONS — a version at or above its line's fix is not affected ══════════
# card#11106. Each row puts one advisory entry (a range and its `patched_versions`) through the
# SHIPPED matcher. Rows not marked SYNTHETIC copy both fields verbatim from a published repository
# advisory, fetched 2026-10-06 with `gh api repos/<owner>/<repo>/security-advisories`. The rule
# these rows hold is stated once, above `patched_state` in the callee; this table does not restate
# it. `NULL` is a JSON null; an empty field is an empty string.
#   want = AFFECTED | clean | RANGE-UNPARSEABLE     (clean = no verdict row at all)
PATCHED_TABLE='>=1.13.0#>=1.20.0#1.20.0#clean#axios GHSA-542g-h47m-68v8: EQUAL to the patched version
>=1.13.0#>=1.20.0#1.19.0#AFFECTED#axios GHSA-542g-h47m-68v8: BELOW the patched version
>=1.13.0#>=1.20.0#9.9.9#clean#axios GHSA-542g-h47m-68v8: above the patched version
>=1.13.0#>=1.20.0#1.20.0-beta.1#AFFECTED#SYNTHETIC: a pre-release of the patched version is below it
>1.0.0#>= 1.13.2#1.13.2#clean#axios GHSA-qj83-cq47-w5f8: a spaced >= on the patched version
1.17.0#>=1.20.0#1.20.0#clean#axios GHSA-r4gj-5m52-g5wh (card 11604): at its one fix, which every reading of the bare version leaves the version at or above
1.17.0#>=1.20.0#1.18.0#RANGE-UNPARSEABLE#axios GHSA-r4gj-5m52-g5wh (card 11604): a bare version is not read as exact, so 1.18.0, below the fix and not equal to it, is not decided; this table hands in no reviewed record (§G does)
1.17.0#>=1.20.0#1.17.0#AFFECTED#axios GHSA-r4gj-5m52-g5wh (card 11604): the version equal to the bare version
1.16.0#1.16.1#1.16.1#clean#follow-redirects GHSA-8r9p-f939-6h3c (card 11604): at its one fix, above the bare version
1.16.0#1.16.1#1.15.9#RANGE-UNPARSEABLE#follow-redirects GHSA-8r9p-f939-6h3c (card 11604): below the fix and not equal to the bare version, so not decided; this table hands in no reviewed record (§G does)
> = 1.19.10, < 2.1.3#2.1.3#2.1.3#clean#@hono/node-server GHSA-rmxm-3fg6-px4f (card 11604): at its one fix, which the range names only as an exclusive upper bound
> = 1.19.10, < 2.1.3#2.1.3#2.1.2#RANGE-UNPARSEABLE#@hono/node-server GHSA-rmxm-3fg6-px4f (card 11604): below the fix, so not decided; this table hands in no reviewed record (§G does)
>=5.0.0-alpha.1, <5.0.0-beta.3#5.0.0-beta.3#5.2.1#clean#express GHSA-rv95-896h-c2vc (card 11604): an untagged version on a higher core than both bounds, whose tags cannot be ordered
>=5.0.0-alpha.1, <5.0.0-beta.3#5.0.0-beta.3#5.0.0-alpha.5#RANGE-UNPARSEABLE#express GHSA-rv95-896h-c2vc (card 11604): a tagged version on the core of both bounds is not decided
>=5.0.0-alpha.1, <5.0.0-beta.3#5.0.0-beta.3#4.21.0#clean#express GHSA-rv95-896h-c2vc (card 13874): an untagged version on a lower core than both bounds, whose tags cannot be ordered
>=5.0.0-alpha.1, <5.0.0-beta.3#5.0.0-beta.3#5.2.1-beta.1#RANGE-UNPARSEABLE#SYNTHETIC (card 11604): a tagged version on a higher core is not decided (the rule reads only an untagged one), and the text names a version that cannot be compared with the fix
all versions after 1.0#1.5.3#2.0.0#RANGE-UNPARSEABLE#SYNTHETIC (card 11604): a word can name a bound with no version, so text carrying one is not cleared by its fix
> = 1.0.0 || > = 2.1.3#2.1.3#2.2.0#RANGE-UNPARSEABLE#SYNTHETIC (card 11604): the fix named other than as an exclusive upper bound can begin an interval at it, so not cleared
 #1.5.3#2.0.0#RANGE-UNPARSEABLE#SYNTHETIC (card 11604): a range naming no version is not cleared by its fix
1.0.0-2.5.0#1.5.3#2.0.0#RANGE-UNPARSEABLE#SYNTHETIC (card 11604 r2): a span written without spaces reads as one version whose tag is off the belowtag list, so not cleared
1.0.0-and-later#1.2.0#5.0.0#RANGE-UNPARSEABLE#SYNTHETIC (card 11604 r2): a word joined to a version by hyphens reads as a tag off the belowtag list, so not cleared
1.0.0-2.x#1.2.0#5.0.0#RANGE-UNPARSEABLE#SYNTHETIC (card 11604 r2): a partial upper end joined without spaces reads as a tag off the belowtag list, so not cleared
1.0.0+#1.2.0#5.0.0#RANGE-UNPARSEABLE#SYNTHETIC (card 11604 r2): a trailing plus reads as build metadata, so not cleared
=< 1.5.3#1.5.3#1.5.3#RANGE-UNPARSEABLE#SYNTHETIC (card 11604 r2): =< is inclusive, so the fix it names is not an exclusive bound
< = 1.5.3#1.5.3#1.5.3#RANGE-UNPARSEABLE#SYNTHETIC (card 11604 r2): a spaced <= is inclusive, so the fix it names is not an exclusive bound
>= 1.0.0, <1.5.3 =#1.5.3#1.5.3#RANGE-UNPARSEABLE#SYNTHETIC (card 11604 r2): an = after the fix makes its < inclusive, so not an exclusive bound
> = 1.0.0#1.5.3#9.0.0#clean#SYNTHETIC (card 11604 r2): an open interval beginning below the fix is cleared at or above it, as a read open range is by its patched text
> = 0.9.0, < = 1#1.5.3#1.9.0#RANGE-UNPARSEABLE#SYNTHETIC (card 11642 r1): a partial upper bound reaches past its own numbers (<= 1 is read as < 2.0.0), so it names a version above the fix and is not cleared
< = 1.5#1.5.3#1.5.4#RANGE-UNPARSEABLE#SYNTHETIC (card 11642 r1): a partial <= 1.5 reaches 1.6.0, above the fix, so not cleared
> = 1.0, < 1.5#1.5.0#1.5.0#clean#SYNTHETIC (card 11642 r1): a partial bound written exactly < reaches no further than its own numbers, so the fix it names is an exclusive upper bound
1.0.0-beta.1-3#1.5.3#2.0.0#RANGE-UNPARSEABLE#SYNTHETIC (card 11642 r1): a tag with a hyphen-joined numeric segment is a span hidden in a tag (>=1.0.0-beta.1 <=3), so not cleared
<11.44.1, >=12.0.0, <12.1.1#12.1.1,11.44.1#13.30.1#RANGE-UNPARSEABLE#SYNTHETIC (card 11642 r1): laravel GHSA-78fx-h6xr-vch4 written with full versions, above both fixes; a patched list of several versions is not read here
>= 1.0 =< 1.5.3#1.5.3#1.5.3#RANGE-UNPARSEABLE#SYNTHETIC (card 11642 r3): an = after a version with an operator after it has two readings (the = closes >= 1.0 and < 1.5.3 stays exclusive, or it opens <= 1.5.3), so not cleared
< 1.5 =#1.5.3#1.5.9#RANGE-UNPARSEABLE#SYNTHETIC (card 11642 r2): an = after a partial < makes it inclusive, so it is compared at its reach (1.6.0), above the fix
<> 1.0#1.5.3#2.0.0#RANGE-UNPARSEABLE#SYNTHETIC (card 11642 r2): an operator other than >= <= > < = (here <>, which can mean "not 1.0") is not read, so not cleared
<1.5.3, =#1.5.3#1.5.3#RANGE-UNPARSEABLE#SYNTHETIC (card 11642 r2): an operator attached to no version is not read, so not cleared
>= 1.0, =< 1.5.3#1.5.3#1.5.3#RANGE-UNPARSEABLE#SYNTHETIC (card 11642 r3): an =< that no version precedes is spelled <= before the scan, so the fix it names is not an exclusive bound
=> 1.0.0, < 1.5.3#1.5.3#1.5.3#clean#SYNTHETIC (card 11642 r3): an => that no version precedes has one reading (>=), so the range is read and the fix, its exclusive upper bound, is outside it
>= 1.0.0 < 1.5.3 =< 1.2.0#1.5.3#1.5.3#RANGE-UNPARSEABLE#SYNTHETIC (card 11642 r3): an = between a version and a following < can make the < before it inclusive (<= 1.5.3), so not cleared at the fix
>= 1.0.0 < 1.5.3 = < 1.2.0#1.5.3#1.5.3#RANGE-UNPARSEABLE#SYNTHETIC (card 11642 r3): a spaced = between a version and a following < can make the < before it inclusive (<= 1.5.3), so not cleared at the fix
< 1.5 =< 1.4.0#1.5.0#1.5.2#RANGE-UNPARSEABLE#SYNTHETIC (card 11642 r3): an = between a partial version and a following < can make it <= 1.5, which reaches 1.6.0, so not cleared
> 1.0.0 < 1.5 => 1.0.0#1.5.0#1.5.2#RANGE-UNPARSEABLE#SYNTHETIC (card 11642 r3): an = between a partial version and a following > can make it <= 1.5, which reaches 1.6.0, so not cleared
>= 1.0.0, < 1.5 =< 1.4.9#1.5.0#1.5.2#RANGE-UNPARSEABLE#SYNTHETIC (card 11642 r3): after a comma, an = between a partial version and a following < can make it <= 1.5, which reaches 1.6.0, so not cleared
< 1.5.0 => 1.0.0#1.5.0#0.5.0#clean#SYNTHETIC (card 11664): neither reading of an = after a version (< 1.5.0 >= 1.0.0, <= 1.5.0 > 1.0.0) holds 0.5.0
< 1.5.0 => 1.0.0#1.5.0#1.5.0#RANGE-UNPARSEABLE#SYNTHETIC (card 11642 r3): the range grammar does not read => as >= where an = after a version can make the < before it inclusive (<= 1.5.0), so the range is not read and not cleared at its fix
1.17.0#>=1.20.0#1.19.0#RANGE-UNPARSEABLE#axios GHSA-r4gj-5m52-g5wh: a bare version is not read, below the fix; this table hands in no reviewed record (§G does)
1.17.0#NULL#1.20.0#RANGE-UNPARSEABLE#SYNTHETIC: a bare version with no patched version is not read either
<6.20.45,>=7,<7.30.7,>=8,<8.83.28,>=9,<9.52.17,>=10,<10.48.23,>=11,<11.31.0#6.20.45,7.30.7,8.83.28,9.52.17,10.48.23,11.31.0#8.83.28#RANGE-UNPARSEABLE#laravel GHSA-gv7v-rgg6-548h: multi-line, at its own line fix — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
<6.20.45,>=7,<7.30.7,>=8,<8.83.28,>=9,<9.52.17,>=10,<10.48.23,>=11,<11.31.0#6.20.45,7.30.7,8.83.28,9.52.17,10.48.23,11.31.0#8.83.27#RANGE-UNPARSEABLE#laravel GHSA-gv7v-rgg6-548h: multi-line, below its own line fix, above older lines fixes — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
<6.20.45,>=7,<7.30.7,>=8,<8.83.28,>=9,<9.52.17,>=10,<10.48.23,>=11,<11.31.0#6.20.45,7.30.7,8.83.28,9.52.17,10.48.23,11.31.0#8.84.1#RANGE-UNPARSEABLE#laravel GHSA-gv7v-rgg6-548h: multi-line, a later minor of a line whose fix shipped — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
< 2.5.4, 3.0.0 - 3.0.3, 4.0.0 - 4.0.3#4.0.4, 3.0.4, 2.5.4#3.0.4#RANGE-UNPARSEABLE#form-data GHSA-fjxv-7rqg-78g4: multi-line listed newest first — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
< 2.5.4, 3.0.0 - 3.0.3, 4.0.0 - 4.0.3#4.0.4, 3.0.4, 2.5.4#3.0.3#RANGE-UNPARSEABLE#form-data GHSA-fjxv-7rqg-78g4: multi-line, below its own line fix — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
< 6.23.0; > 7.0.0 < 7.18.2#7.18.2; 6.23.0#6.23.0#RANGE-UNPARSEABLE#undici GHSA-g9mf-h72j-4rw9: semicolon list, out of order — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
< 6.23.0; > 7.0.0 < 7.18.2#7.18.2; 6.23.0#7.18.1#RANGE-UNPARSEABLE#undici GHSA-g9mf-h72j-4rw9: semicolon list, below its own line fix — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
>= 1.0.0#1.5.3, 2.1.0#2.0.5#AFFECTED#SYNTHETIC: above an older line fix, below its own line fix
>= 1.0.0#1.5.3, 2.1.0#1.6.0#clean#SYNTHETIC: a later minor of a line whose fix shipped
>= 1.0.0#1.5.3, 2.1.0#1.5.2#AFFECTED#SYNTHETIC: below its own line fix, on the oldest line
>= 1.0.0#1.5.3, 2.1.0#3.0.0#clean#SYNTHETIC: KNOWN LIMIT (2) ABOVE EVERY LINE, fails open: a later major above every listed fix and every version the range names
>= 1.0.0#2.1.0, 3.0.4#1.9.0#AFFECTED#SYNTHETIC: sharing no leading number with any fix, the highest decides
>= 1.0.0#2.3.5, 3.0.4#2.4.0#clean#SYNTHETIC: KNOWN LIMIT (1) OWN LINE, fails open: a minor line with no listed fix, above a fix on an earlier minor
>=1.0.0 <2.5.0 or >=3.0.0 <3.1.0#2.0.0, 3.1.0#2.1.0#RANGE-UNPARSEABLE#SYNTHETIC (r4 review): an unread range carrying a word is not cleared by its patched text, so its upper bound 2.5.0 is never overruled
>= 1.0.0#2.3.5, 2.4.1#2.4.0#AFFECTED#SYNTHETIC: two fixes on one major, the nearer line decides
>= 1.0.0#2.3.5, 2.4.1#2.3.6#clean#SYNTHETIC: two fixes on one major, at or above the nearer line fix
>= 1.0.0#2.1.0, 2.6.0#2.5.3#AFFECTED#SYNTHETIC: two fixes equally near, the higher decides
>= 1.0.0#NULL#9.9.9#AFFECTED#SYNTHETIC: no patched version, the range alone decides
>= 1.0.0##9.9.9#AFFECTED#SYNTHETIC: an empty patched version, the range alone decides
>= 5.0.0#>=5.4.19, <6.0.0#5.4.19#AFFECTED#SYNTHETIC: vite GHSA-859w-5945-r5v3 patched RANGE under an open range is not read, so it never clears
>= 1.0.0#3.0.0 and all 2.x versions, 3.4.0#3.4.0#AFFECTED#SYNTHETIC: DOMPurify GHSA-v9jr-rg53-9pgp patched prose under an open range is not read
< 6.24.0; 7.0.0 < 7.24.0#6.24.0: 7.24.0#7.24.0#RANGE-UNPARSEABLE#undici GHSA-2mjp-6q6p-2qxm: the range is not read, and neither is its colon-separated patched list
>= 1.0.0#5.0.0-beta.3#5.0.0-beta.2#AFFECTED#SYNTHETIC: two tags on one core cannot be ordered, so the version is not cleared
>= 1.0.0#5.0.0-beta.3#5.0.0#clean#SYNTHETIC: a release is above its own beta
>=1.0.0 <1.2.3 || >=2.0.0 <2.0.5#1.2.3#2.0.1#AFFECTED#SYNTHETIC (r1 review): a readable range that bounds the version stays AFFECTED, whatever the patched text says
<1.5.0#1.3.0#1.4.0#AFFECTED#SYNTHETIC: one bounded interval holds, so a fix on the own line below the version does not clear it
>=1.0.0 <1.5.0#1.3.0#1.4.0#AFFECTED#SYNTHETIC: one bounded interval holds and begins below the fix, so a fix on the own line below the version does not clear it
>=1.0.0 <1.2.0 || >=2.0.0#1.2.0, 2.0.3#2.0.5#clean#SYNTHETIC: only the open alternative holds, so the patched text decides
<1.5.3 || >=2.0.0#1.5.3#2.0.1#AFFECTED#SYNTHETIC (r2 review): the open interval holding the version begins above the only fix, so it is not the fix of that line
<1.5.3 || >=2.0.0#1.5.3#2.9.0#AFFECTED#SYNTHETIC (r2 review): the open interval holding the version begins above the only fix, later on that line
<2.3.5 || >=2.4.0#2.3.5#2.4.1#AFFECTED#SYNTHETIC (r2 review): the open interval holding the version begins above the own-line fix
>=1.0.0 <1.5.3 || >=2.0.0#1.5.3#2.2.0#AFFECTED#SYNTHETIC (r2 review): the open interval holding the version begins above the highest fix
>=1.0.0 <1.5.0#1.4.0#1.5.0-p1#RANGE-UNPARSEABLE#SYNTHETIC (r2 review): a range that is read but cannot be compared at this version is not cleared by the patched text
<1.5.3, >=2.0.0 <2.0.5#1.5.3#2.0.1#AFFECTED#SYNTHETIC (r1 review; card 13220): a single term and a bounded piece that share no version, read as OR; the bounded piece holds the version, so its patched text does not clear it
<1.5.3, >=3.0.0 <3.0.5#1.5.3#2.0.1#clean#SYNTHETIC (card 13220): a single term and a bounded piece that share no version, read as OR; the version is in neither piece
>= 1.0.0 < 1.5.3, >= 2.0.0, < 2.0.5#2.0.5#1.6.0#RANGE-UNPARSEABLE#SYNTHETIC (card 13220 r1 review): the lone ">= 2.0.0" and "< 2.0.5" pair into one range, so not read, and its patched text does not clear 1.6.0 (§G decides it)
> 2.0.0, < 2.3.0, > 3.0.0 < 3.2.0#3.2.0#2.5.0#RANGE-UNPARSEABLE#SYNTHETIC (card 13220 r1 review): the lone "> 2.0.0" and "< 2.3.0" pair into one range, so not read, and its patched text does not clear 2.5.0 (§G decides it)
<1.5.3, >=2.0.0#1.5.3#2.0.0#RANGE-UNPARSEABLE#SYNTHETIC: a comma between a single term and an open piece, at a version it names — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
sometime after 2.x#1.5.3#3.0.0#RANGE-UNPARSEABLE#SYNTHETIC: prose naming a version that does not parse — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
sometime later#1.5.3#3.0.0#RANGE-UNPARSEABLE#SYNTHETIC: prose naming no version — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
<6.20.45,>=7,<7.30.7,>=8,<8.83.28,>=9,<9.52.17,>=10,<10.48.23,>=11,<11.31.0#6.20.45,7.30.7,8.83.28,9.52.17,10.48.23,11.31.0#v13.30.1#RANGE-UNPARSEABLE#laravel GHSA-gv7v-rgg6-548h: a later major above every fix and every version the range names — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
<11.44.1,>=12,<12.1.1#12.1.1,11.44.1#v13.30.1#RANGE-UNPARSEABLE#laravel GHSA-78fx-h6xr-vch4: a later major above every fix and every version the range names — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
< 2.5.4, 3.0.0 - 3.0.3, 4.0.0 - 4.0.3#3.0.4#3.0.4#RANGE-UNPARSEABLE#SYNTHETIC (r3 review): form-data GHSA-fjxv-7rqg-78g4 range with its own-line fix alone, at that fix — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
<1.5.3 | >=2.0.0#1.5.3#2.0.1#RANGE-UNPARSEABLE#SYNTHETIC (r3 review): a single pipe, naming 2.0.0 above the fix — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
<2.3.5 | >=2.4.0#2.3.5#2.4.1#RANGE-UNPARSEABLE#SYNTHETIC (r3 review): a single pipe, naming 2.4.0 above the own-line fix — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
>=1.0.0 <1.5.3 | >=2.0.0#1.5.3#2.2.0#RANGE-UNPARSEABLE#SYNTHETIC (r3 review): a single pipe, naming 2.0.0 above the highest fix — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
<1.5.3 || ^2.0.0#1.5.3#2.0.1#RANGE-UNPARSEABLE#SYNTHETIC (r3 review): a caret alternative — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
<1.5.3 or >=2.0.0#1.5.3#2.2.0#RANGE-UNPARSEABLE#SYNTHETIC (r3 review): an `or` — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
<2.3.5 | >=2.4.1#2.3.5#2.4.1#RANGE-UNPARSEABLE#SYNTHETIC: a single pipe naming the version itself — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
<1.5.3 or 1.x#1.5.3#1.5.4#RANGE-UNPARSEABLE#SYNTHETIC: an `or` naming a version that does not parse — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)
>=1.0.0 <1.5.3 || >=2.0.0#2.0.0#2.0.1#AFFECTED#SYNTHETIC: a read lower bound equal to the fix begins an interval at the fix, so not cleared
>=1.0.0 || >=4.0.0 <4.2.0#1.5.3, 2.1.0#3.0.0#AFFECTED#SYNTHETIC: no shared leading number, and the read range names versions above it, so not cleared
>=1.0.0 || >=0.5.0 <3.0.0#1.5.3, 2.1.0#3.0.0#AFFECTED#SYNTHETIC: no shared leading number, at a version the read range names, so not cleared
<2.3.5 || >=2.4.0#2.3.5#2.4.0#AFFECTED#SYNTHETIC: the open interval holding the version begins at the version, above the own-line fix, so not cleared
< 5.2.8, >= 6.0.0 < 6.2.7, >= 7.0.0 < 7.5.14, >= 8.0.0 < 8.23.0#5.2.8, 6.2.7, 7.5.14, 8.23.0#8.21.3#AFFECTED#ws GHSA-37g9-w4hg-h9qr (card 13220): below the fix of its own line
< 5.2.8, >= 6.0.0 < 6.2.7, >= 7.0.0 < 7.5.14, >= 8.0.0 < 8.23.0#5.2.8, 6.2.7, 7.5.14, 8.23.0#8.23.0#clean#ws GHSA-37g9-w4hg-h9qr (card 13220): at the fix of its own line, which no piece holds
< 5.2.8, >= 6.0.0 < 6.2.7, >= 7.0.0 < 7.5.14, >= 8.0.0 < 8.23.0#5.2.8, 6.2.7, 7.5.14, 8.23.0#5.2.7#AFFECTED#ws GHSA-37g9-w4hg-h9qr (card 13220): below the fix of its own line, in the open first piece
< 5.2.8, >= 6.0.0 < 6.2.7, >= 7.0.0 < 7.5.14, >= 8.0.0 < 8.23.0#5.2.8, 6.2.7, 7.5.14, 8.23.0#7.5.14#clean#ws GHSA-37g9-w4hg-h9qr (card 13220): at the fix of the 7 line, which no piece holds
< 5.2.8, >= 6.0.0 < 6.2.7, >= 7.0.0 < 7.5.14, >= 8.0.0 < 8.23.0#5.2.8, 6.2.7, 7.5.14, 8.22.0#8.22.0#AFFECTED#SYNTHETIC (card 13220): a version the patched text names exactly but a piece of the read range holds stays AFFECTED'
patched_rows() {  # $1 = jq program -> "got#range PATCHED patched#version#want#source", one per row
  local prog="$1" range patched version want src got
  while IFS='#' read -r range patched version want src; do
    [ -n "$range" ] || continue
    got="$(verdict_of "$prog" "$range" "$patched" "$version")" || got="JQ-ERROR"
    printf '%s#%s PATCHED %s#%s#%s#%s\n' "$got" "$range" "$patched" "$version" "$want" "$src"
  done <<< "$PATCHED_TABLE"
}
PATCHED_OUT="$(patched_rows "$SHIPPED_PROG")"
n_table="$(grep -c . <<< "$PATCHED_TABLE")"
n_ran="$(grep -c . <<< "$PATCHED_OUT")"
[ "$n_ran" -eq "$n_table" ] && [ "$n_table" -gt 0 ] \
  && ok "patched table: every row ran ($n_ran of $n_table)" \
  || fail "patched table ran $n_ran of $n_table rows — rows are being dropped by the reader"
while IFS='#' read -r got range version want src; do
  [ -n "$got" ] || continue
  [ "$got" = "$want" ] && ok "'$range' @ $version → $got  [$src]" \
    || fail "'$range' @ $version should be $want, got $got  [$src]"
done <<< "$PATCHED_OUT"

# ══ §G THE REVIEWED GLOBAL RECORD — an unread range decided by the reviewed split of it ════
# card#11106 (PM ruling 2026-10-06). Each row puts one repository-advisory entry whose range the
# grammar does not read through the SHIPPED matcher, with the reviewed global records handed in
# the way the shipped caller hands them in (`--slurpfile reviewed`). Rows not marked SYNTHETIC
# copy the entry verbatim from `gh api repos/<owner>/<repo>/security-advisories` (fetched
# 2026-10-06) and key on the real reviewed record of that advisory, vendored in
# fixtures/reviewed/ (provenance in fixtures/README.md). SYNTHETIC rows key on a record in
# REVIEWED_SYNTH below, each built so that one guard is all that keeps it from reading clean,
# except the card 13220 and 13228 records, each one reading of a range left unread, which decide it.
# The rule is stated once, above reviewed_hit in the callee; this table does not restate it.
#   fields: ghsa # ecosystem:package # range # patched_versions # version # want # source
REVIEWED_SYNTH='{
  "GHSA-syn0-0000-0001": {"ghsa_id": "GHSA-syn0-0000-0001", "type": "unreviewed", "withdrawn_at": null,
    "vulnerabilities": [{"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": "< 2.0.0"}]},
  "GHSA-syn0-0000-0002": {"lookup_failed": "the lookup exited non-zero: HTTP 502"},
  "GHSA-syn0-0000-0003": {"ghsa_id": "GHSA-syn0-0000-0003", "type": "reviewed", "withdrawn_at": null,
    "vulnerabilities": [{"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": "< 1.0.0"},
                        {"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": "^2.0.0"}]},
  "GHSA-syn0-0000-0004": {"ghsa_id": "GHSA-syn0-0000-0004", "type": "reviewed", "withdrawn_at": "2026-01-01T00:00:00Z",
    "vulnerabilities": [{"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": "< 2.0.0"}]},
  "GHSA-syn0-0000-0005": {"ghsa_id": "GHSA-syn0-0000-9999", "type": "reviewed", "withdrawn_at": null,
    "vulnerabilities": [{"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": "< 2.0.0"}]},
  "GHSA-syn0-0000-0006": {"ghsa_id": "GHSA-syn0-0000-0006", "type": "reviewed", "withdrawn_at": null,
    "vulnerabilities": [{"package": {"ecosystem": "npm", "name": "other"}, "vulnerable_version_range": "< 2.0.0"}]},
  "GHSA-syn0-0000-0007": {"ghsa_id": "GHSA-syn0-0000-0007", "type": "reviewed", "withdrawn_at": null,
    "vulnerabilities": [{"package": {"ecosystem": "npm", "name": "other"}, "vulnerable_version_range": ">= 1.0.0"},
                        {"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": "< 2.0.0"}]},
  "GHSA-syn0-0000-0009": {"ghsa_id": "GHSA-syn0-0000-0009", "type": "reviewed", "withdrawn_at": null,
    "vulnerabilities": [{"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": "< 2.0.0-beta.3"}]},
  "GHSA-syn0-0000-0010": {"ghsa_id": "GHSA-syn0-0000-0010", "type": "reviewed", "withdrawn_at": null,
    "vulnerabilities": [{"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": ">= 1.0.0"}]},
  "GHSA-syn0-0000-0011": {"lookup_failed": "the lookup exited non-zero: gh: Not Found (HTTP 404)"},
  "GHSA-syn0-0000-0012": {"lookup_failed": "the lookup exited non-zero: gh: Resource not accessible by integration (HTTP 403)"},
  "GHSA-syn0-0000-0013": {"ghsa_id": "GHSA-syn0-0000-0013", "type": "reviewed", "withdrawn_at": null,
    "vulnerabilities": [{"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": ">= 1.0.0, < 1.5.3"},
                        {"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": ">= 2.0.0, < 2.0.5"}]},
  "GHSA-syn0-0000-0014": {"ghsa_id": "GHSA-syn0-0000-0014", "type": "reviewed", "withdrawn_at": null,
    "vulnerabilities": [{"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": "> 2.0.0, < 2.3.0"},
                        {"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": "> 3.0.0, < 3.2.0"}]},
  "GHSA-syn0-0000-0015": {"ghsa_id": "GHSA-syn0-0000-0015", "type": "reviewed", "withdrawn_at": null,
    "vulnerabilities": [{"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": "< 6.20.45"},
                        {"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": ">= 7.0.0, < 7.30.7"},
                        {"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": ">= 8.0.0, < 8.83.27"}]},
  "GHSA-syn0-0000-0016": {"ghsa_id": "GHSA-syn0-0000-0016", "type": "reviewed", "withdrawn_at": null,
    "vulnerabilities": [{"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": ">= 2.0.0, < 3.0.0"}]},
  "GHSA-syn0-0000-0017": {"ghsa_id": "GHSA-syn0-0000-0017", "type": "reviewed", "withdrawn_at": null,
    "vulnerabilities": [{"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": ">= 1.0.0, < 3.0.0"},
                        {"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": ">= 2.0.0, < 4.0.0"}]},
  "GHSA-syn0-0000-0018": {"ghsa_id": "GHSA-syn0-0000-0018", "type": "reviewed", "withdrawn_at": null,
    "vulnerabilities": [{"package": {"ecosystem": "composer", "name": "laravel/framework/"}, "vulnerable_version_range": ">= 9.0.0, < 9.1.0"}]},
  "GHSA-syn0-0000-0019": {"ghsa_id": "GHSA-syn0-0000-0019", "type": "reviewed", "withdrawn_at": null,
    "vulnerabilities": [{"package": {"ecosystem": "npm", "name": "p"}, "vulnerable_version_range": "< 1.0.0"}]}
}'
REVIEWED_TABLE='GHSA-gv7v-rgg6-548h#composer:laravel/framework#<6.20.45,>=7,<7.30.7,>=8,<8.83.28,>=9,<9.52.17,>=10,<10.48.23,>=11,<11.31.0#6.20.45,7.30.7,8.83.28,9.52.17,10.48.23,11.31.0#8.83.28#clean#laravel GHSA-gv7v-rgg6-548h: at the fix of its own line
GHSA-gv7v-rgg6-548h#composer:laravel/framework#<6.20.45,>=7,<7.30.7,>=8,<8.83.28,>=9,<9.52.17,>=10,<10.48.23,>=11,<11.31.0#6.20.45,7.30.7,8.83.28,9.52.17,10.48.23,11.31.0#8.84.1#clean#laravel GHSA-gv7v-rgg6-548h: a later minor of a line whose fix shipped
GHSA-gv7v-rgg6-548h#composer:laravel/framework#<6.20.45,>=7,<7.30.7,>=8,<8.83.28,>=9,<9.52.17,>=10,<10.48.23,>=11,<11.31.0#6.20.45,7.30.7,8.83.28,9.52.17,10.48.23,11.31.0#v13.30.1#clean#laravel GHSA-gv7v-rgg6-548h: a later major than every range of the record (a backend pins v13.30.1)
GHSA-gv7v-rgg6-548h#composer:laravel/framework#<6.20.45,>=7,<7.30.7,>=8,<8.83.28,>=9,<9.52.17,>=10,<10.48.23,>=11,<11.31.0#6.20.45,7.30.7,8.83.28,9.52.17,10.48.23,11.31.0#8.83.27#AFFECTED#laravel GHSA-gv7v-rgg6-548h: below the fix of its own line
GHSA-gv7v-rgg6-548h#composer:laravel/framework#<6.20.45,>=7,<7.30.7,>=8,<8.83.28,>=9,<9.52.17,>=10,<10.48.23,>=11,<11.31.0#6.20.45,7.30.7,8.83.28,9.52.17,10.48.23,11.31.0#v11.30.0#AFFECTED#laravel GHSA-gv7v-rgg6-548h: below the fix of the newest line it lists
GHSA-78fx-h6xr-vch4#composer:laravel/framework#<11.44.1,>=12,<12.1.1#12.1.1,11.44.1#v13.30.1#clean#laravel GHSA-78fx-h6xr-vch4: a later major than every range of the record (a backend pins v13.30.1)
GHSA-78fx-h6xr-vch4#composer:laravel/framework#<11.44.1,>=12,<12.1.1#12.1.1,11.44.1#v12.1.0#AFFECTED#laravel GHSA-78fx-h6xr-vch4: below the fix of the 12 line
GHSA-78fx-h6xr-vch4#composer:laravel/framework#<11.44.1,>=12,<12.1.1#12.1.1,11.44.1#v10.48.28#AFFECTED#laravel GHSA-78fx-h6xr-vch4: the record splits the 10 line out of the free text "<11.44.1"
GHSA-66hf-2p6w-jqfw#composer:laravel/framework#>=8.0.0, <8.75.0, >=7.0.0, <7.30.6, <6.20.42#6.20.42, 7.30.6, 8.75.0#v13.30.1#clean#laravel GHSA-66hf-2p6w-jqfw: the record also lists illuminate/view, whose ranges are not read for this package
GHSA-66hf-2p6w-jqfw#composer:laravel/framework#>=8.0.0, <8.75.0, >=7.0.0, <7.30.6, <6.20.42#6.20.42, 7.30.6, 8.75.0#8.74.0#AFFECTED#laravel GHSA-66hf-2p6w-jqfw: below the fix of its own line
GHSA-g9mf-h72j-4rw9#npm:undici#< 6.23.0; > 7.0.0 < 7.18.2#7.18.2; 6.23.0#6.23.0#clean#undici GHSA-g9mf-h72j-4rw9: at the fix of its own line
GHSA-g9mf-h72j-4rw9#npm:undici#< 6.23.0; > 7.0.0 < 7.18.2#7.18.2; 6.23.0#6.22.0#AFFECTED#undici GHSA-g9mf-h72j-4rw9: below the fix of its own line
GHSA-g9mf-h72j-4rw9#npm:undici#< 6.23.0; > 7.0.0 < 7.18.2#7.18.2; 6.23.0#7.18.1#AFFECTED#undici GHSA-g9mf-h72j-4rw9: below the fix of the 7 line
GHSA-g9mf-h72j-4rw9#npm:undici#< 6.23.0; > 7.0.0 < 7.18.2#7.18.2; 6.23.0#7.18.2#clean#undici GHSA-g9mf-h72j-4rw9: at the fix of the 7 line
GHSA-fjxv-7rqg-78g4#npm:form-data#< 2.5.4, 3.0.0 - 3.0.3, 4.0.0 - 4.0.3#4.0.4, 3.0.4, 2.5.4#3.0.4#clean#form-data GHSA-fjxv-7rqg-78g4: at the fix of its own line
GHSA-fjxv-7rqg-78g4#npm:form-data#< 2.5.4, 3.0.0 - 3.0.3, 4.0.0 - 4.0.3#4.0.4, 3.0.4, 2.5.4#3.0.3#AFFECTED#form-data GHSA-fjxv-7rqg-78g4: below the fix of its own line
GHSA-2mjp-6q6p-2qxm#npm:undici#< 6.24.0; 7.0.0 < 7.24.0#6.24.0: 7.24.0#7.24.0#clean#undici GHSA-2mjp-6q6p-2qxm: at the fix of the 7 line
GHSA-2mjp-6q6p-2qxm#npm:undici#< 6.24.0; 7.0.0 < 7.24.0#6.24.0: 7.24.0#7.23.0#AFFECTED#undici GHSA-2mjp-6q6p-2qxm: below the fix of the 7 line
GHSA-r4gj-5m52-g5wh#npm:axios#1.17.0#>=1.20.0#1.18.0#AFFECTED#axios GHSA-r4gj-5m52-g5wh: a bare version in the repository advisory; its reviewed global record reads ">= 1.17.0, < 1.20.0", which holds 1.18.0
GHSA-r4gj-5m52-g5wh#npm:axios#1.17.0#>=1.20.0#1.19.0#AFFECTED#axios GHSA-r4gj-5m52-g5wh: the reviewed global record holds 1.19.0, below its fix
GHSA-r4gj-5m52-g5wh#npm:axios#1.17.0#>=1.20.0#1.20.0#clean#axios GHSA-r4gj-5m52-g5wh: at the fix the reviewed global record names
GHSA-654m-c8p4-x5fp#npm:axios#1.15.2#>=1.16.0#1.15.2#AFFECTED#axios GHSA-654m-c8p4-x5fp: its reviewed global record reads "= 1.15.2", which holds 1.15.2
GHSA-654m-c8p4-x5fp#npm:axios#1.15.2#>=1.16.0#1.17.0#clean#axios GHSA-654m-c8p4-x5fp: "= 1.15.2" does not hold 1.17.0
GHSA-654m-c8p4-x5fp#npm:axios#1.15.2#>=1.16.0#1.20.0#clean#axios GHSA-654m-c8p4-x5fp: "= 1.15.2" does not hold 1.20.0
GHSA-rm8p-cx58-hcvx#npm:axios#1.10.0#1.11.0#1.20.0#clean#axios GHSA-rm8p-cx58-hcvx (card 11604): at or above its one fix, decided without its reviewed global record, which was withdrawn 2025-07-24
GHSA-rm8p-cx58-hcvx#npm:axios#1.10.0#1.11.0#1.10.0#AFFECTED#axios GHSA-rm8p-cx58-hcvx (card 11604): the version equal to the bare version, decided without its withdrawn record
GHSA-rm8p-cx58-hcvx#npm:axios#1.10.0#1.11.0#1.10.5#WITHDRAWN#axios GHSA-rm8p-cx58-hcvx: between the bare version and the fix no reading agrees, and its reviewed global record was withdrawn 2025-07-24, so it is a notice, not a finding and not an error (card#11434)
GHSA-syn0-0000-0011#npm:axios#1.17.0#>=1.20.0#1.18.0#RANGE-UNPARSEABLE#SYNTHETIC (card 11604): the GHSA-r4gj-5m52-g5wh entry at 1.18.0 with its global lookup answering 404 stays unread
GHSA-syn0-0000-0012#npm:follow-redirects#1.16.0#1.16.1#1.15.9#RANGE-UNPARSEABLE#SYNTHETIC (card 11604): the follow-redirects GHSA-8r9p-f939-6h3c entry below its fix with its global lookup answering 403 stays unread
GHSA-syn0-0000-0011#npm:axios#1.17.0#>=1.20.0#1.20.0#clean#SYNTHETIC (card 11604): at its one fix the entry is decided without the global lookup that answered 404
GHSA-syn0-0000-0001#npm:p#sometime after 1.0#1.0.0#3.0.0#RANGE-UNPARSEABLE#SYNTHETIC: a global record that is not reviewed is not used
GHSA-syn0-0000-0002#npm:p#sometime after 1.0#1.0.0#3.0.0#RANGE-UNPARSEABLE#SYNTHETIC: a lookup that failed stays unread
GHSA-syn0-0000-0003#npm:p#sometime after 1.0#1.0.0#3.0.0#RANGE-UNPARSEABLE#SYNTHETIC: a reviewed record with one range not read and none holding stays unread
GHSA-syn0-0000-0003#npm:p#sometime after 1.0#1.0.0#0.5.0#AFFECTED#SYNTHETIC: a reviewed record with one range not read and another holding is affected
GHSA-syn0-0000-0004#npm:p#sometime after 1.0#1.0.0#3.0.0#WITHDRAWN#SYNTHETIC: a withdrawn reviewed record is not used to decide the range; the entry is a notice
GHSA-syn0-0000-0005#npm:p#sometime after 1.0#1.0.0#3.0.0#RANGE-UNPARSEABLE#SYNTHETIC: a record naming another advisory is not used
GHSA-syn0-0000-0006#npm:p#sometime after 1.0#1.0.0#3.0.0#RANGE-UNPARSEABLE#SYNTHETIC: a reviewed record with no range for this package is not used
GHSA-syn0-0000-0007#npm:p#sometime after 1.0#1.0.0#3.0.0#clean#SYNTHETIC: a range of another package in the record does not hold for this one
GHSA-syn0-0000-0008#npm:p#sometime after 1.0#1.0.0#3.0.0#RANGE-UNPARSEABLE#SYNTHETIC: an advisory whose record was never looked up stays unread
GHSA-syn0-0000-0009#npm:p#sometime after 1.0#1.0.0#2.0.0-beta.1#RANGE-UNPARSEABLE#SYNTHETIC: a reviewed range that cannot be compared at the version stays unread
GHSA-syn0-0000-0010#npm:p#sometime after 1.0#1.0.0#3.0.0#AFFECTED#SYNTHETIC: the reviewed range decides, and the patched text (1.0.0, below the version) is not read
GHSA-syn0-0000-0013#npm:p#>= 1.0.0 < 1.5.3, >= 2.0.0, < 2.0.5#2.0.5#1.6.0#clean#SYNTHETIC (card 13220 r1 review): two pieces sharing a version leave the range unread, and its reviewed record clears 1.6.0
GHSA-syn0-0000-0013#npm:p#>= 1.0.0 < 1.5.3, >= 2.0.0, < 2.0.5#NULL#3.0.0#clean#SYNTHETIC (card 13220 r1 review): with no patched text, its reviewed record clears 3.0.0
GHSA-syn0-0000-0013#npm:p#>= 1.0.0 < 1.5.3, >= 2.0.0, < 2.0.5#2.0.5#2.0.1#AFFECTED#SYNTHETIC (card 13220): its reviewed record holds 2.0.1
GHSA-syn0-0000-0014#npm:p#> 2.0.0, < 2.3.0, > 3.0.0 < 3.2.0#3.2.0#2.5.0#clean#SYNTHETIC (card 13220 r1 review): two pieces sharing a version leave the range unread, and its reviewed record clears 2.5.0
GHSA-syn0-0000-0015#npm:p#< 6.20.45, >= 7.0.0 < 7.30.7, >= 8.0.0, < 8.83.27#NULL#11.0.0#clean#SYNTHETIC (card 13220 r1 review): laravel-like, two pieces sharing a version leave the range unread, and its reviewed record clears 11.0.0
GHSA-syn0-0000-0016#npm:p#>= 1.0.0 < 3.0.0, >= 2.0.0 < 4.0.0#NULL#1.5.0#clean#SYNTHETIC (card 13228): bounded pieces sharing a version leave the range unread, and its reviewed record, the AND reading, clears 1.5.0
GHSA-syn0-0000-0016#npm:p#>= 1.0.0 < 3.0.0, >= 2.0.0 < 4.0.0#NULL#2.5.0#AFFECTED#SYNTHETIC (card 13228): its reviewed record, the AND reading, holds 2.5.0
GHSA-syn0-0000-0017#npm:p#>= 1.0.0 < 3.0.0, >= 2.0.0 < 4.0.0#NULL#1.5.0#AFFECTED#SYNTHETIC (card 13228): its reviewed record, the OR reading, holds 1.5.0, a version inside one piece only
GHSA-syn0-0000-0018#composer:laravel/framework#sometime after 1.0#1.0.0#8.20.0#RANGE-UNPARSEABLE#SYNTHETIC (card 13225): an entry of the reviewed record that names the package with a trailing slash does not decide it
GHSA-syn0-0000-0019#npm:p#< 1.5.0 => 1.0.0#1.5.0#1.2.0#AFFECTED#SYNTHETIC (card 11664): both readings of an = after a version (< 1.5.0 >= 1.0.0, <= 1.5.0 > 1.0.0) hold 1.2.0, so its reviewed record (< 1.0.0) does not decide it
GHSA-syn0-0000-0019#npm:p#< 1.5.0 => 1.0.0#1.5.0#1.0.0#clean#SYNTHETIC (card 11664): the readings disagree at 1.0.0 (>= 1.0.0 holds it, > 1.0.0 does not), so its reviewed record (< 1.0.0) decides it
GHSA-syn0-0000-0019#npm:p#< 1.5.0 => 1.0.0#1.5.0#1.5.0#clean#SYNTHETIC (card 11664): the readings disagree at 1.5.0 (< 1.5.0 excludes it, <= 1.5.0 holds it), so its reviewed record (< 1.0.0) decides it
GHSA-syn0-0000-0019#npm:p#< 2.0.0 => 0.5.0 || < 5.0.0 => 4.0.0#1.5.0#1.2.0#clean#SYNTHETIC (card 11664 r2 review): every reading of text with an = after a version in each alternative holds 1.2.0, but text with more than one such = is not decided by its readings, so its reviewed record (< 1.0.0) decides it'
REVIEWED_MAP="$TMP/reviewed-map.json"
jq -s --argjson syn "$REVIEWED_SYNTH" 'map({(.ghsa_id): .}) | add + $syn' "$FIX"/reviewed/*.json > "$REVIEWED_MAP" \
  || { fail "reviewed table: could not build the map of reviewed records from fixtures/reviewed"; finish; }
reviewed_rows() {  # $1 = jq program -> "got#ghsa range#version#want#source", one per table row
  local prog="$1" ghsa pkg range patched version want src got
  while IFS='#' read -r ghsa pkg range patched version want src; do
    [ -n "$ghsa" ] || continue
    got="$(verdict_of "$prog" "$range" "$patched" "$version" "$ghsa" "$pkg" "$REVIEWED_MAP")" || got="JQ-ERROR"
    printf '%s#%s %s#%s#%s#%s\n' "$got" "$ghsa" "$range" "$version" "$want" "$src"
  done <<< "$REVIEWED_TABLE"
}
REVIEWED_OUT="$(reviewed_rows "$SHIPPED_PROG")"
n_table="$(grep -c . <<< "$REVIEWED_TABLE")"
n_ran="$(grep -c . <<< "$REVIEWED_OUT")"
[ "$n_ran" -eq "$n_table" ] && [ "$n_table" -gt 0 ] \
  && ok "reviewed table: every row ran ($n_ran of $n_table)" \
  || fail "reviewed table ran $n_ran of $n_table rows — rows are being dropped by the reader"
while IFS='#' read -r got range version want src; do
  [ -n "$got" ] || continue
  [ "$got" = "$want" ] && ok "'$range' @ $version → $got  [$src]" \
    || fail "'$range' @ $version should be $want, got $got  [$src]"
done <<< "$REVIEWED_OUT"
# A failed lookup and a record never looked up each have a branch that only names the reason (no
# row can flip on either, §M says why), so the reason each one names is asserted here.
why_of() {  # $1 = GHSA ID in REVIEWED_MAP -> the reason the shipped matcher gives for its unread entry at 3.0.0
  jq -cn --arg g "$1" '[{ghsa_id: $g, withdrawn_at: null, vulnerabilities: [{package: {ecosystem: "npm", name: "p"}, vulnerable_version_range: "sometime after 1.0", patched_versions: null}]}]' \
    | jq -r --arg package p --arg version 3.0.0 --arg ecosystem npm --slurpfile reviewed "$REVIEWED_MAP" "$SHIPPED_PROG" \
    | jq -r '.[0].reviewed // "no reason"'
}
why="$(why_of GHSA-syn0-0000-0008)"
[ "$why" = "its global record was not looked up" ] \
  && ok "reviewed table: a record never looked up is named as such ('$why')" \
  || fail "reviewed table: a record never looked up should be named 'its global record was not looked up', got '$why'"
why="$(why_of GHSA-syn0-0000-0002)"
[ "$why" = "the lookup of its global record failed: the lookup exited non-zero: HTTP 502" ] \
  && ok "reviewed table: a failed lookup is named with its own reason ('$why')" \
  || fail "reviewed table: a failed lookup should carry its own reason, got '$why'"

# The same rule end to end: the repository advisories of laravel/framework
# (fixtures/advisories/laravel@framework.json, the full set) through discovery, source 2, the
# reviewed-record seam and the finding count.
laravel_repo() {  # $1 = repo dir name, $2 = laravel/framework version -> a repo with a composer lockfile pinning it
  local d="$TMP/$1"; mkdir -p "$d"
  jq -n --arg v "$2" '{packages: [{name: "laravel/framework", version: $v, source: {type: "git", url: "https://github.com/laravel/framework.git", reference: "0"}}], "packages-dev": []}' > "$d/composer.lock"
  printf '%s' "$d"
}
REV_LOGGED='printf "%s\n" "$1" >> "'"$TMP"'/rev_calls"; cat "$FIX/reviewed/$1.json";'
rev_check() {  # $1=repo $2=seam prelude $3=want: GREEN | an error code $4=detail the log must carry ("" = none) [$5=blocks] -> 0 when the run matches
  local out rc
  : > "$TMP/rev_calls"
  out="$(run_audit "$1" "$2" "" "${5:-}")"; rc=$?
  REV_OUT="$out"
  if [ "$3" = GREEN ]; then
    [ "$rc" -eq 0 ] && [ "$(pop findings)" = "0" ] && [ "$(pop errors)" = "0" ]
  else
    [ "$rc" -ne 0 ] && pop_has error_codes "$3" && { [ -z "$4" ] || has "$out" "$4"; }
  fi
}
LARAVEL_AT_FIX="$(laravel_repo laravel-v13 v13.30.1)"
# The advisories looked up are DERIVED from the fixtures, never typed: every vendored reviewed
# record that lists laravel/framework. Each is an advisory whose laravel/framework range in the
# repository set the grammar does not read.
LARAVEL_WANT_LOOKUPS="$(jq -r 'select(any(.vulnerabilities[]; .package.name == "laravel/framework")) | .ghsa_id' "$FIX"/reviewed/*.json | sort -u)"
if rev_check "$LARAVEL_AT_FIX" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE" "$REV_LOGGED")" GREEN "" \
   && [ -n "$LARAVEL_WANT_LOOKUPS" ] && [ "$(sort -u "$TMP/rev_calls")" = "$LARAVEL_WANT_LOOKUPS" ]; then
  ok "laravel/framework v13.30.1 against its repository advisories → GREEN, every unread range decided by its reviewed record ($(tr '\n' ' ' <<< "$LARAVEL_WANT_LOOKUPS"))"
else
  fail "laravel/framework v13.30.1 should be GREEN with lookups '$(tr '\n' ' ' <<< "$LARAVEL_WANT_LOOKUPS")', got lookups '$(sort -u "$TMP/rev_calls" | tr '\n' ' ')' (findings='$(pop findings)', errors='$(pop errors)'): $REV_OUT"
fi
out="$(run_audit "$(laravel_repo laravel-v11 v11.30.0)" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE")")"; rc=$?
if [ "$rc" -ne 0 ] && [ "$(pop errors)" = "0" ] \
   && has "$out" 'SOURCE2 laravel/framework@v11.30.0 GHSA-gv7v-rgg6-548h' \
   && has "$out" 'SOURCE2 laravel/framework@v11.30.0 GHSA-78fx-h6xr-vch4'; then
  ok "laravel/framework v11.30.0 → RED with findings=$(pop findings), GHSA-gv7v-rgg6-548h and GHSA-78fx-h6xr-vch4 among them, read off their reviewed records (errors=0)"
else
  fail "laravel/framework v11.30.0 should red on GHSA-gv7v-rgg6-548h and GHSA-78fx-h6xr-vch4 with errors=0 (rc=$rc, findings='$(pop findings)', errors='$(pop errors)'): $out"
fi
# card#11368 end to end: GHSA-3p32-j457-pg5x's package field is "laravel/framework,
# illuminate/database". Its range is not read, so its reviewed global record decides, and that
# record holds v8.20.0 (">= 8.0.0, < 8.22.1" for laravel/framework).
out="$(run_audit "$(laravel_repo laravel-v8 v8.20.0)" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE")")"; rc=$?
if [ "$rc" -ne 0 ] && has "$out" 'SOURCE2 laravel/framework@v8.20.0 GHSA-3p32-j457-pg5x' \
   && jq -e 'any(.[]; .ghsa == "GHSA-3p32-j457-pg5x" and .package == "laravel/framework")' <<< "$(aff)" >/dev/null 2>&1; then
  ok "laravel/framework v8.20.0 → RED on GHSA-3p32-j457-pg5x, whose package field lists two packages, and affected exports it (card#11368)"
else
  fail "laravel/framework v8.20.0 should red on GHSA-3p32-j457-pg5x (package field \"laravel/framework, illuminate/database\") and export it (rc=$rc, findings='$(pop findings)', affected='$(aff)'): $out"
fi
# Each way a lookup can fail leaves the range unread: RED, with the reason named.
REV_FAIL='return 22;'
REV_FAIL_WITH_RECORD='cat "$FIX/reviewed/$1.json"; return 22;'
REV_NOT_OBJECT='printf %s "[]";'
REV_SLURP='cat >/dev/null; cat "$FIX/reviewed/$1.json";'
rev_check "$LARAVEL_AT_FIX" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE" "$REV_FAIL")" SOURCE2-RANGE-UNPARSEABLE 'the lookup of its global record failed: the lookup exited non-zero' \
  && ok "a reviewed-record lookup that exits non-zero → RED (SOURCE2-RANGE-UNPARSEABLE, the failed lookup named)" \
  || fail "a failed reviewed-record lookup must red and be named: $REV_OUT"
# The shipped seam is `gh api`, whose error line ends "(HTTP <code>)". A 404 (no global record)
# and a 403 (refused) are each named in the detail, card#13220.
REV_404='echo "gh: Not Found (HTTP 404)" >&2; return 1;'
REV_403='echo "gh: Resource not accessible by integration (HTTP 403)" >&2; return 1;'
rev_check "$LARAVEL_AT_FIX" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE" "$REV_404")" SOURCE2-RANGE-UNPARSEABLE 'the lookup exited non-zero: HTTP 404, GitHub has no global record of GHSA-' \
  && ok "a reviewed-record lookup answering HTTP 404 → RED, the detail naming a missing or unreviewed record" \
  || fail "a 404 lookup must red and name the missing record: $REV_OUT"
rev_check "$LARAVEL_AT_FIX" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE" "$REV_403")" SOURCE2-RANGE-UNPARSEABLE 'the lookup exited non-zero: HTTP 403, the token was refused' \
  && ! has "$REV_OUT" 'HTTP 404, GitHub has no global record' \
  && ok "a reviewed-record lookup answering HTTP 403 → RED, the detail naming the refusal and not a missing record" \
  || fail "a 403 lookup must red and name the refusal, not a missing record: $REV_OUT"
rev_check "$LARAVEL_AT_FIX" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE" "$REV_FAIL_WITH_RECORD")" SOURCE2-RANGE-UNPARSEABLE 'the lookup exited non-zero' \
  && ok "a lookup that prints a valid reviewed record but exits non-zero → RED: the exit status decides, not the payload" \
  || fail "a lookup that exits non-zero must red even when it printed a record: $REV_OUT"
rev_check "$LARAVEL_AT_FIX" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE" "$REV_NOT_OBJECT")" SOURCE2-RANGE-UNPARSEABLE 'a payload that is not a JSON object' \
  && ok "a lookup payload that is not a JSON object → RED (SOURCE2-RANGE-UNPARSEABLE, named)" \
  || fail "a non-object reviewed-record payload must red and be named: $REV_OUT"
rev_check "$LARAVEL_AT_FIX" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE" "$REV_SLURP")" GREEN "" \
  && ok "a lookup seam that reads stdin does NOT eat the list of advisories still to look up (still GREEN)" \
  || fail "a stdin-consuming reviewed-record seam truncated the lookups: $REV_OUT"
# A GHSA ID is built into an API path, so one that is not GHSA-shaped (here it carries a query
# string) is refused before the seam.
mkdir -p "$TMP/badghsa/advisories"
jq '[.[] | if .ghsa_id == "GHSA-78fx-h6xr-vch4" then .ghsa_id = "GHSA-78fx-h6xr-vch4?per_page=1" else . end]' \
  "$FIX/advisories/laravel@framework.json" > "$TMP/badghsa/advisories/laravel@framework.json"
cp "$FIX/advisories/thephpleague@commonmark.json" "$TMP/badghsa/advisories/"
ADV_BADGHSA='cat "'"$TMP"'/badghsa/advisories/$(printf %s "$1" | tr / @).json";'
if rev_check "$LARAVEL_AT_FIX" "$(seam "$OSV_CLEAN" "$ADV_BADGHSA" "$REG_NONE" "$REV_LOGGED")" SOURCE2-RANGE-UNPARSEABLE 'is not a GHSA ID' \
   && ! grep -q 'GHSA-78fx-h6xr-vch4?' "$TMP/rev_calls"; then
  ok "an advisory ID that is not GHSA-shaped → RED, and the lookup seam is never called with it"
else
  fail "an ID that is not GHSA-shaped must red without reaching the seam (seam calls: '$(tr '\n' ' ' < "$TMP/rev_calls")'): $REV_OUT"
fi

# The same rule end to end, over the LIVE advisory set the defect was measured on: axios's own
# repository advisories (fixtures/advisories/axios@axios.json), through discovery, the registry
# hop, the reviewed-record lookups and the finding count. At 1.20.0 every advisory is fixed at or
# below the version, and the run is GREEN with no lookup made; at 1.19.0 the ranges fixed in 1.20.0
# still red, and one fixed in 1.18.0 does not.
axios_repo() {  # $1 = repo dir name, $2 = axios version -> a repo with an npm lockfile pinning it
  local d="$TMP/$1"; mkdir -p "$d"
  jq -n --arg v "$2" '{name: "fixture-app", lockfileVersion: 3, requires: true, packages: {"": {name: "fixture-app", version: "0.0.0"}, "node_modules/axios": {version: $v}}}' > "$d/package-lock.json"
  printf '%s' "$d"
}
REG_AXIOS='case "$1" in axios) printf %s "axios/axios";; *) return 0;; esac'
# card#11604: the three bare-version advisories (GHSA-r4gj-5m52-g5wh "1.17.0", GHSA-654m-c8p4-x5fp
# "1.15.2", GHSA-rm8p-cx58-hcvx "1.10.0", whose reviewed global record is withdrawn) are each at or
# below their one fix at 1.20.0, so every reading agrees and no global record is looked up.
: > "$TMP/rev_calls"
out="$(run_audit "$(axios_repo axios-at-fix 1.20.0)" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_AXIOS" "$REV_LOGGED")")"; rc=$?
if [ "$rc" -eq 0 ] && [ "$(pop findings)" = "0" ] && [ "$(pop errors)" = "0" ] && [ "$(pop resolved)" = "1" ] \
   && [ ! -s "$TMP/rev_calls" ]; then
  ok "axios 1.20.0 against its live advisory set → GREEN (findings=0, errors=0), no reviewed global record looked up (card#11604)"
else
  fail "axios 1.20.0 should be GREEN with no reviewed-record lookup (rc=$rc, findings='$(pop findings)', errors='$(pop errors)', lookups='$(tr '\n' ' ' < "$TMP/rev_calls")'): $out"
fi
out="$(run_audit "$(axios_repo axios-below-fix 1.19.0)" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_AXIOS")")"; rc=$?
# The expected finding count is DERIVED from the fixture, never typed: every axios entry with a
# lower bound only (an open range the parser reads) whose patched text is ">=1.20.0", plus
# GHSA-r4gj-5m52-g5wh, whose bare range "1.17.0" no reading decides at 1.19.0 and whose reviewed
# global record (">= 1.17.0, < 1.20.0") holds 1.19.0. GHSA-rm8p-cx58-hcvx is at or above its one fix
# (1.11.0), so it is not an error (card#11604).
AXIOS_WANT_FINDINGS="$(jq '[.[] | select(.withdrawn_at == null) | .vulnerabilities[]
  | select(.package.name == "axios" and .patched_versions == ">=1.20.0")
  | select(.vulnerable_version_range | test("^\\s*(?:>=|=>|>)\\s*[0-9][^\\s<>=,;|&]*\\s*$"))] | length + 1' \
  "$FIX/advisories/axios@axios.json")"
if [ "$rc" -ne 0 ] && has "$out" 'SOURCE2 axios@1.19.0 GHSA-542g-h47m-68v8' \
   && has "$out" 'SOURCE2 axios@1.19.0 GHSA-r4gj-5m52-g5wh' \
   && ! has "$out" 'GHSA-42h9-826w-cgv3' && [[ $AXIOS_WANT_FINDINGS =~ ^[1-9][0-9]*$ ]] \
   && [ "$(pop findings)" = "$AXIOS_WANT_FINDINGS" ] && [ "$(pop errors)" = "0" ] \
   && ! has "$out" 'GHSA-rm8p-cx58-hcvx'; then
  ok "axios 1.19.0 against its live advisory set → RED: findings=$(pop findings) (the fixture's open ranges fixed in 1.20.0, and GHSA-r4gj-5m52-g5wh read off its reviewed global record), not on one fixed in 1.18.0, errors=0 (GHSA-rm8p-cx58-hcvx at or above its fix)"
else
  fail "axios 1.19.0 should red with findings=$AXIOS_WANT_FINDINGS (derived from the fixture) including GHSA-r4gj-5m52-g5wh, not on GHSA-42h9-826w-cgv3, and errors=0 with GHSA-rm8p-cx58-hcvx absent (rc=$rc, findings='$(pop findings)', errors='$(pop errors)'): $out"
fi
# card#11434 within card#11604: GHSA-rm8p-cx58-hcvx writes the bare version "1.10.0", patched
# 1.11.0, and its reviewed global record was withdrawn on 2025-07-24. Between the bare version and
# the fix no reading of it agrees, so the withdrawn record is reached, and a withdrawn advisory is
# not a finding and not an error: it is printed as a NOTICE naming it, and exported in the
# population's `withdrawn`. (Other advisories hold 1.10.5, so the run is RED on findings; this leg
# asserts the notice, and that the advisory is not an error.)
out="$(run_audit "$(axios_repo axios-withdrawn-window 1.10.5)" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_AXIOS")")"; rc=$?
if [ "$(pop errors)" = "0" ] && pop_has withdrawn GHSA-rm8p-cx58-hcvx \
   && has "$out" 'NOTICE[WITHDRAWN] axios@1.10.5 GHSA-rm8p-cx58-hcvx' \
   && ! has "$out" 'SOURCE2 axios@1.10.5 GHSA-rm8p-cx58-hcvx'; then
  ok "axios 1.10.5 (between GHSA-rm8p-cx58-hcvx's bare version and its fix) → GHSA-rm8p-cx58-hcvx a printed NOTICE, exported in withdrawn, neither a finding nor an error"
else
  fail "axios 1.10.5 should print GHSA-rm8p-cx58-hcvx as a NOTICE, exported in withdrawn, not a finding or an error (rc=$rc, findings='$(pop findings)', errors='$(pop errors)', withdrawn='$(pop withdrawn)'): $out"
fi
# card#11368: GHSA-4hjh-wcwx-xvwj names the package "axios/" and its range "<1.11.0" holds 1.10.5.
has "$out" 'SOURCE2 axios@1.10.5 GHSA-4hjh-wcwx-xvwj' \
  && ok "axios 1.10.5 → a finding on GHSA-4hjh-wcwx-xvwj, whose package field is \"axios/\" (card#11368)" \
  || fail "axios 1.10.5 should be a finding on GHSA-4hjh-wcwx-xvwj, whose package field is \"axios/\" (rc=$rc, findings='$(pop findings)'): $out"
# A package field the audit does not read is RED by name, never skipped, and an uncomparable
# version against such a field, or against "axios/", is RED too: the advisory set is axios's own,
# with each entry's field rewritten, so no other entry names the package.
name_adv() {  # $1 = dir name, $2 = the package field every entry is given -> an advisory seam over it
  mkdir -p "$TMP/$1/advisories"
  jq --arg f "$2" '[.[] | select(.ghsa_id == "GHSA-4hjh-wcwx-xvwj") | .vulnerabilities[].package.name = $f]' \
    "$FIX/advisories/axios@axios.json" > "$TMP/$1/advisories/axios@axios.json"
  cp "$FIX/advisories/fixture-org@control-repo.json" "$TMP/$1/advisories/"
  printf 'cat "%s/%s/advisories/$(printf %%s "$1" | tr / @).json";' "$TMP" "$1"
}
out="$(run_audit "$(axios_repo axios-name-unread 1.12.0)" "$(seam "$OSV_CLEAN" "$(name_adv name-unread 'axios (npm)')" "$REG_AXIOS")" fixture-org/control-repo)"; rc=$?
if [ "$rc" -ne 0 ] && [ "$(pop errors)" = "1" ] && pop_has error_codes SOURCE2-NAME-UNPARSEABLE \
   && has "$out" 'GHSA-4hjh-wcwx-xvwj: its package field "axios (npm)" is not read as package names'; then
  ok "an advisory whose package field is not read as package names (\"axios (npm)\") → RED with AUDIT-ERROR[SOURCE2-NAME-UNPARSEABLE] recorded, naming the advisory and the field"
else
  fail "an advisory whose package field is \"axios (npm)\" should red with SOURCE2-NAME-UNPARSEABLE alone, naming GHSA-4hjh-wcwx-xvwj and the field (rc=$rc, errors='$(pop errors)', codes='$(pop error_codes)'): $out"
fi
NOVER_AXIOS="$TMP/nover-axios-11368"; mkdir -p "$NOVER_AXIOS"
jq -n '{name: "fixture-app", lockfileVersion: 3, requires: true, packages: {"": {name: "fixture-app", version: "0.0.0"}, "node_modules/axios": {}}}' > "$NOVER_AXIOS/package-lock.json"
red_because "a lockfile entry with no version, whose only advisory names the package \"axios/\"" \
  "$NOVER_AXIOS" "$(seam "$OSV_CLEAN" "$(name_adv nover-slash 'axios/')" "$REG_AXIOS")" SOURCE2-VERSION-UNCOMPARABLE \
  fixture-org/control-repo
out="$(run_audit "$NOVER_AXIOS" "$(seam "$OSV_CLEAN" "$(name_adv nover-unread 'axios (npm)')" "$REG_AXIOS")" fixture-org/control-repo)"; rc=$?
if [ "$rc" -ne 0 ] && [ "$(pop errors)" = "1" ] && pop_has error_codes SOURCE2-VERSION-UNCOMPARABLE \
   && has "$out" 'GHSA-4hjh-wcwx-xvwj (package field "axios (npm)", not read)'; then
  ok "a lockfile entry with no version, whose only advisory has a package field that is not read → RED as SOURCE2-VERSION-UNCOMPARABLE, naming the advisory and the field"
else
  fail "a lockfile entry with no version against an advisory whose package field is \"axios (npm)\" should red as SOURCE2-VERSION-UNCOMPARABLE naming GHSA-4hjh-wcwx-xvwj and the field (rc=$rc, errors='$(pop errors)', codes='$(pop error_codes)'): $out"
fi

# card#11604 end to end, over the live advisory sets the daily red was measured on
# (fixtures/advisories/follow-redirects@follow-redirects.json, expressjs@express.json,
# honojs@node-server.json), with EVERY reviewed-record lookup failing as the global endpoint did
# (404/403). At the installed versions every entry is decided by what every reading agrees on, so
# the run is GREEN and makes no lookup; below a fix, the undecided entry still reds, its failed
# lookup named.
npm_repo() {  # $1 = repo dir name, then "name@version" pairs -> a repo with an npm lockfile pinning them
  local d="$TMP/$1" pkgs='{}' nv; shift; mkdir -p "$d"
  for nv in "$@"; do
    pkgs="$(jq -c --arg n "${nv%@*}" --arg v "${nv##*@}" '. + {("node_modules/" + $n): {version: $v}}' <<< "$pkgs")"
  done
  jq -n --argjson p "$pkgs" '{name: "fixture-app", lockfileVersion: 3, requires: true, packages: ({"": {name: "fixture-app", version: "0.0.0"}} + $p)}' > "$d/package-lock.json"
  printf '%s' "$d"
}
REG_11604='case "$1" in follow-redirects) printf %s "follow-redirects/follow-redirects";; express) printf %s "expressjs/express";; @hono/node-server) printf %s "honojs/node-server";; *) return 0;; esac'
REV_LOGGED_FAIL='printf "%s\n" "$1" >> "'"$TMP"'/rev_calls"; echo "gh: Not Found (HTTP 404)" >&2; return 1;'
: > "$TMP/rev_calls"
out="$(run_audit "$(npm_repo live-11604 follow-redirects@1.16.1 express@5.2.1 @hono/node-server@2.1.3)" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_11604" "$REV_LOGGED_FAIL")")"; rc=$?
if [ "$rc" -eq 0 ] && [ "$(pop findings)" = "0" ] && [ "$(pop errors)" = "0" ] && [ "$(pop resolved)" = "3" ] \
   && [ ! -s "$TMP/rev_calls" ]; then
  ok "follow-redirects 1.16.1, express 5.2.1, @hono/node-server 2.1.3 against their live advisory sets, every global lookup failing → GREEN, no lookup made (card#11604)"
else
  fail "follow-redirects 1.16.1, express 5.2.1, @hono/node-server 2.1.3 should be GREEN with no lookup (rc=$rc, findings='$(pop findings)', errors='$(pop errors)', resolved='$(pop resolved)', lookups='$(tr '\n' ' ' < "$TMP/rev_calls")'): $out"
fi
: > "$TMP/rev_calls"
out="$(run_audit "$(npm_repo below-11604 follow-redirects@1.15.12)" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_11604" "$REV_LOGGED_FAIL")")"; rc=$?
if [ "$rc" -ne 0 ] && pop_has error_codes SOURCE2-RANGE-UNPARSEABLE \
   && has "$out" 'GHSA-8r9p-f939-6h3c "1.16.0" (the lookup of its global record failed' \
   && grep -qx 'GHSA-8r9p-f939-6h3c' "$TMP/rev_calls"; then
  ok "follow-redirects 1.15.12 (below the fix, not the bare version) with the global lookup failing → RED, SOURCE2-RANGE-UNPARSEABLE with the failed lookup named"
else
  fail "follow-redirects 1.15.12 should red on GHSA-8r9p-f939-6h3c with its failed lookup named (rc=$rc, codes='$(pop error_codes)', lookups='$(tr '\n' ' ' < "$TMP/rev_calls")'): $out"
fi
# card#10810 — a lockfile entry with NO `version` (the npm arm admits it: `.value.version // ""`; a
# composer package without one comes through as "") must reach the audit's rule for a version it
# cannot read: SOURCE2-VERSION-UNCOMPARABLE when the package HAS advisories, nothing when it has none.
# Two defects stood in the way. Tab is an IFS whitespace character, so a tab-delimited read of the
# rows collapsed the empty version and read the repo in its slot (npm fetched the advisories of the
# repository '', composer listed a package that names its repo as UNRESOLVED). And once the rows were
# read right, the matcher's version parser crashed on "" (SOURCE2-MATCH-FAILED). The legs with a
# version (follow-redirects 1.15.12 above, the laravel_repo legs) are the controls.
nover_lock() {  # $1 = dir name -> a repo whose npm lockfile pins follow-redirects with no version
  local d="$TMP/$1"; mkdir -p "$d"
  jq -n '{name: "fixture-app", lockfileVersion: 3, requires: true, packages: {"": {name: "fixture-app", version: "0.0.0"}, "node_modules/follow-redirects": {}}}' > "$d/package-lock.json"
  printf '%s' "$d"
}
out="$(run_audit "$(nover_lock nover-10810)" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_11604" "$REV_LOGGED_FAIL")")"; rc=$?
if [ "$rc" -ne 0 ] && [ "$(pop resolved)" = "1" ] && pop_has error_codes SOURCE2-VERSION-UNCOMPARABLE \
   && ! pop_has error_codes SOURCE2-MATCH-FAILED && ! pop_has error_codes SOURCE2-FETCH-FAILED \
   && has "$out" "follow-redirects@ (follow-redirects/follow-redirects): '' cannot be compared against the ranges of the advisories that name follow-redirects or may name it — GHSA-"; then
  ok "an npm entry with no version, on a package WITH advisories → RED as SOURCE2-VERSION-UNCOMPARABLE against follow-redirects/follow-redirects"
else
  fail "an npm entry with no version must red as SOURCE2-VERSION-UNCOMPARABLE against follow-redirects/follow-redirects (rc=$rc, codes='$(pop error_codes)', resolved='$(pop resolved)'): $out"
fi
# …and on a package with NO advisories it is not a source-2 error at all: an uncomparable version
# only matters where there is something to compare it against.
ADV_NONE_FR='case "$1" in follow-redirects/follow-redirects) printf %s "[]";; *) cat "$FIX/advisories/$(printf %s "$1" | tr / @).json";; esac'
out="$(run_audit "$(nover_lock nover-noadv-10810)" "$(seam "$OSV_CLEAN" "$ADV_NONE_FR" "$REG_11604" "$REV_LOGGED_FAIL")")"; rc=$?
if [ "$rc" -eq 0 ] && [ "$(pop errors)" = "0" ] && [ "$(pop findings)" = "0" ] && [ "$(pop resolved)" = "1" ]; then
  ok "an npm entry with no version, on a package with NO advisories → GREEN (resolved, nothing to compare against)"
else
  fail "an npm entry with no version and no advisories must be GREEN (rc=$rc, errors='$(pop errors)', codes='$(pop error_codes)', resolved='$(pop resolved)'): $out"
fi
NOVERC="$TMP/nover-composer-10810"; mkdir -p "$NOVERC"
jq -n '{packages: [{name: "laravel/framework", source: {type: "git", url: "https://github.com/laravel/framework.git", reference: "0"}}], "packages-dev": []}' > "$NOVERC/composer.lock"
out="$(run_audit "$NOVERC" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE")")"; rc=$?
if [ "$rc" -ne 0 ] && [ "$(pop resolved)" = "1" ] && [ "$(pop unresolved)" = "0" ] \
   && pop_has error_codes SOURCE2-VERSION-UNCOMPARABLE && ! pop_has error_codes SOURCE2-MATCH-FAILED \
   && has "$out" "laravel/framework@ (laravel/framework): '' cannot be compared against the ranges of the advisories that name laravel/framework or may name it — GHSA-"; then
  ok "a composer package with no version is RESOLVED to laravel/framework and reds as SOURCE2-VERSION-UNCOMPARABLE"
else
  fail "a composer package with no version must resolve to laravel/framework and red as SOURCE2-VERSION-UNCOMPARABLE (rc=$rc, codes='$(pop error_codes)', resolved='$(pop resolved)', unresolved='$(pop unresolved)'): $out"
fi

# ══ §A THE ACCEPTANCE INPUT — a reviewed way out for one advisory whose range is not read ═══
# card#11434. follow-redirects GHSA-8r9p-f939-6h3c and GHSA-q3jh-wrc6-jgq8 write the bare range
# "1.16.0" (patched 1.16.1), and on 2026-10-07 `gh api /advisories/<GHSA>` returned 404 for both:
# no reviewed record exists, so the range is not read, and every version that no reading of it
# decides (card#11604: neither the bare version, a finding, nor at or above the fix, clean) reds;
# these legs run at 1.15.12, below the fix
# (fixtures/advisories/follow-redirects@follow-redirects.json, the live set; no fixture under
# fixtures/reviewed/, so the lookup seam fails as `gh api` does on that 404). The adopting repo's
# acceptance file (ACCEPT_FILE) accepts one advisory by ID, at the versions it lists, with a
# reason, a reviewer and a date;
# the rule is stated once, above read_acceptances in the callee, and the doc's § Accepting one
# advisory owns the file's format.
fr_repo() {  # $1 = repo dir name, $2 = follow-redirects version -> a repo with an npm lockfile pinning it
  local d="$TMP/$1"; mkdir -p "$d"
  jq -n --arg v "$2" '{name: "fixture-app", lockfileVersion: 3, requires: true, packages: {"": {name: "fixture-app", version: "0.0.0"}, "node_modules/follow-redirects": {version: $v}}}' > "$d/package-lock.json"
  printf '%s' "$d"
}
accept_file() {  # $1 = repo dir, $2 = the file's content -> writes the repo's acceptance file
  mkdir -p "$1/.github"; printf '%s\n' "$2" > "$1/.github/dependency-audit-accept.json"
}
REG_FR='case "$1" in follow-redirects) printf %s "follow-redirects/follow-redirects";; *) return 0;; esac'
FR_SEAM="$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_FR")"; cp "$FR_SEAM" "$TMP/fr-seam.sh"; FR_SEAM="$TMP/fr-seam.sh"
ACC_8R9P='{"advisory": "GHSA-8r9p-f939-6h3c", "versions": ["1.15.12"], "reason": "follow-redirects is the Node HTTP adapter of axios; the shipped browser bundle uses XHR/fetch", "reviewer": "app-team", "date": "2026-10-07", "expires": "2999-12-31"}'
ACC_Q3JH='{"advisory": "GHSA-q3jh-wrc6-jgq8", "versions": ["1.15.12"], "reason": "as GHSA-8r9p-f939-6h3c: not reachable from the browser bundle", "reviewer": "app-team", "date": "2026-10-07", "expires": "2999-12-31"}'
# Without an acceptance file the unread range is RED at 1.15.12, as before: an unread range that no
# reading decides never passes on its own.
FR_FIXED="$(fr_repo fr-none 1.15.12)"
rev_check "$FR_FIXED" "$FR_SEAM" SOURCE2-RANGE-UNPARSEABLE 'GHSA-8r9p-f939-6h3c "1.16.0"' \
  && has "$REV_OUT" 'GHSA-q3jh-wrc6-jgq8 "1.16.0"' \
  && ok "follow-redirects 1.15.12 with no acceptance file → RED (SOURCE2-RANGE-UNPARSEABLE), both bare-range advisories named" \
  || fail "follow-redirects 1.15.12 with no acceptance file must red on both unread ranges: $REV_OUT"
FR_ACC="$(fr_repo fr-accepted 1.15.12)"
accept_file "$FR_ACC" "{\"accepted\": [$ACC_8R9P, $ACC_Q3JH]}"
if rev_check "$FR_ACC" "$FR_SEAM" GREEN "" \
   && pop_has accepted GHSA-8r9p-f939-6h3c && pop_has accepted GHSA-q3jh-wrc6-jgq8 \
   && has "$REV_OUT" 'NOTICE[ACCEPTED] follow-redirects@1.15.12 GHSA-8r9p-f939-6h3c' \
   && has "$REV_OUT" 'accepted by app-team on 2026-10-07, expires 2999-12-31' \
   && has "$REV_OUT" 'accepted GHSA-q3jh-wrc6-jgq8 at 1.15.12: as GHSA-8r9p-f939-6h3c: not reachable'; then
  ok "follow-redirects 1.15.12 with both advisories accepted at 1.15.12 → GREEN, each acceptance printed with its versions, reviewer, date and reason, and exported in accepted"
else
  fail "follow-redirects 1.15.12 with both accepted should be GREEN, each acceptance printed and exported (accepted='$(pop accepted)'): $REV_OUT"
fi
FR_ONE="$(fr_repo fr-one 1.15.12)"
accept_file "$FR_ONE" "{\"accepted\": [$ACC_8R9P]}"
if rev_check "$FR_ONE" "$FR_SEAM" SOURCE2-RANGE-UNPARSEABLE 'GHSA-q3jh-wrc6-jgq8 "1.16.0"' \
   && ! has "$REV_OUT" 'GHSA-8r9p-f939-6h3c "1.16.0"' \
   && pop_has accepted GHSA-8r9p-f939-6h3c && ! pop_has accepted GHSA-q3jh-wrc6-jgq8; then
  ok "one of the two accepted → still RED on the other alone: an acceptance names one advisory, never its neighbour"
else
  fail "with only GHSA-8r9p-f939-6h3c accepted the run should red on GHSA-q3jh-wrc6-jgq8 alone (accepted='$(pop accepted)'): $REV_OUT"
fi
# An entry missing a reviewer, a date or a reason is REFUSED: the run reds naming it, and the
# advisory it names is not accepted.
FR_NOREV="$(fr_repo fr-noreviewer 1.15.12)"
accept_file "$FR_NOREV" "{\"accepted\": [$(jq -c 'del(.reviewer)' <<< "$ACC_8R9P"), $ACC_Q3JH]}"
if rev_check "$FR_NOREV" "$FR_SEAM" ACCEPT-ENTRY-REFUSED 'GHSA-8r9p-f939-6h3c' \
   && pop_has error_codes SOURCE2-RANGE-UNPARSEABLE && ! pop_has accepted GHSA-8r9p-f939-6h3c \
   && has "$REV_OUT" 'no reviewer'; then
  ok "an acceptance entry with no reviewer → REFUSED (ACCEPT-ENTRY-REFUSED, 'no reviewer'), and its advisory stays RED"
else
  fail "an acceptance entry with no reviewer must be refused and its advisory stay RED (codes='$(pop error_codes)', accepted='$(pop accepted)'): $REV_OUT"
fi
FR_NODATE="$(fr_repo fr-nodate 1.15.12)"
accept_file "$FR_NODATE" "{\"accepted\": [$(jq -c 'del(.date)' <<< "$ACC_8R9P"), $ACC_Q3JH]}"
if rev_check "$FR_NODATE" "$FR_SEAM" ACCEPT-ENTRY-REFUSED 'GHSA-8r9p-f939-6h3c' \
   && pop_has error_codes SOURCE2-RANGE-UNPARSEABLE && ! pop_has accepted GHSA-8r9p-f939-6h3c \
   && has "$REV_OUT" 'no date'; then
  ok "an acceptance entry with no date → REFUSED (ACCEPT-ENTRY-REFUSED, 'no date'), and its advisory stays RED"
else
  fail "an acceptance entry with no date must be refused and its advisory stay RED (codes='$(pop error_codes)', accepted='$(pop accepted)'): $REV_OUT"
fi
FR_BADDATE="$(fr_repo fr-baddate 1.15.12)"
accept_file "$FR_BADDATE" "{\"accepted\": [$(jq -c '.date = "2026-02-30"' <<< "$ACC_8R9P"), $ACC_Q3JH]}"
rev_check "$FR_BADDATE" "$FR_SEAM" ACCEPT-ENTRY-REFUSED 'no date' \
  && ! pop_has accepted GHSA-8r9p-f939-6h3c \
  && ok "an acceptance entry whose date is not a calendar day (2026-02-30) → REFUSED" \
  || fail "an acceptance entry dated 2026-02-30 must be refused (accepted='$(pop accepted)'): $REV_OUT"
FR_NOREASON="$(fr_repo fr-noreason 1.15.12)"
accept_file "$FR_NOREASON" "{\"accepted\": [$(jq -c '.reason = "  "' <<< "$ACC_8R9P"), $ACC_Q3JH]}"
rev_check "$FR_NOREASON" "$FR_SEAM" ACCEPT-ENTRY-REFUSED 'no reason' \
  && ! pop_has accepted GHSA-8r9p-f939-6h3c \
  && ok "an acceptance entry with a blank reason → REFUSED" \
  || fail "an acceptance entry with a blank reason must be refused (accepted='$(pop accepted)'): $REV_OUT"
FR_BADID="$(fr_repo fr-badid 1.15.12)"
accept_file "$FR_BADID" "{\"accepted\": [$(jq -c '.advisory = "ghsa-8r9p-f939-6h3c "' <<< "$ACC_8R9P"), $ACC_Q3JH]}"
rev_check "$FR_BADID" "$FR_SEAM" ACCEPT-ENTRY-REFUSED 'not a GHSA ID' \
  && ! pop_has accepted GHSA-8r9p-f939-6h3c \
  && ok "an acceptance entry whose advisory is not a GHSA ID → REFUSED, not a silent no-op" \
  || fail "an acceptance entry naming no GHSA ID must be refused (accepted='$(pop accepted)'): $REV_OUT"
# card#10810: an EMPTY advisory string keeps the refusal's fields in their places. Tab is an IFS
# whitespace character, so a tab-delimited read of `<n>\t<advisory>\t<why>` collapses the empty
# advisory and prints the reason where the advisory belongs. The BADID leg above (advisory
# present) is the control, its line asserted in the same shape.
has "$REV_OUT" "AUDIT-ERROR[ACCEPT-ENTRY-REFUSED] .github/dependency-audit-accept.json entry 1 (ghsa-8r9p-f939-6h3c ): advisory \"ghsa-8r9p-f939-6h3c \" is not a GHSA ID" \
  && ok "control: a refused entry with its advisory present names the advisory, then the reason" \
  || fail "control: the BADID refusal line is not '<n> (<advisory>): <why>': $REV_OUT"
FR_EMPTYID="$(fr_repo fr-emptyid 1.15.12)"
accept_file "$FR_EMPTYID" "{\"accepted\": [$(jq -c '.advisory = ""' <<< "$ACC_8R9P"), $ACC_Q3JH]}"
rev_check "$FR_EMPTYID" "$FR_SEAM" ACCEPT-ENTRY-REFUSED 'AUDIT-ERROR[ACCEPT-ENTRY-REFUSED] .github/dependency-audit-accept.json entry 1 (): advisory "" is not a GHSA ID' \
  && ok "an acceptance entry whose advisory is EMPTY → REFUSED, with the empty advisory in its own slot and the reason after it" \
  || fail "an empty-advisory refusal must read 'entry 1 (): advisory \"\" is not a GHSA ID': $REV_OUT"
FR_BADEXP="$(fr_repo fr-badexpiry 1.15.12)"
accept_file "$FR_BADEXP" "{\"accepted\": [$(jq -c '.expires = "next month"' <<< "$ACC_8R9P"), $ACC_Q3JH]}"
rev_check "$FR_BADEXP" "$FR_SEAM" ACCEPT-ENTRY-REFUSED 'expiry "next month" is not a YYYY-MM-DD calendar day' \
  && ! pop_has accepted GHSA-8r9p-f939-6h3c \
  && ok "an acceptance entry whose expiry is present and is not a calendar day → REFUSED, never read as no expiry" \
  || fail "an acceptance entry with an unreadable expiry must be refused (accepted='$(pop accepted)'): $REV_OUT"
# An EXPIRED entry stops accepting: its advisory reds again, and the entry is printed as expired.
FR_EXP="$(fr_repo fr-expired 1.15.12)"
accept_file "$FR_EXP" "{\"accepted\": [$(jq -c '.expires = "2000-01-01"' <<< "$ACC_8R9P"), $ACC_Q3JH]}"
if rev_check "$FR_EXP" "$FR_SEAM" SOURCE2-RANGE-UNPARSEABLE 'GHSA-8r9p-f939-6h3c "1.16.0"' \
   && ! pop_has accepted GHSA-8r9p-f939-6h3c && ! pop_has error_codes ACCEPT-ENTRY-REFUSED \
   && has "$REV_OUT" 'expired GHSA-8r9p-f939-6h3c'; then
  ok "an acceptance entry that expired (2000-01-01) no longer accepts: its advisory is RED again, and the entry is printed as expired"
else
  fail "an expired acceptance entry must stop accepting and be printed as expired (codes='$(pop error_codes)', accepted='$(pop accepted)'): $REV_OUT"
fi
FR_NOEXP="$(fr_repo fr-noexpiry 1.15.12)"
accept_file "$FR_NOEXP" "{\"accepted\": [$(jq -c 'del(.expires)' <<< "$ACC_8R9P"), $ACC_Q3JH]}"
rev_check "$FR_NOEXP" "$FR_SEAM" GREEN "" && pop_has accepted GHSA-8r9p-f939-6h3c \
  && has "$REV_OUT" 'no expiry' \
  && ok "an acceptance entry with no expiry accepts, and is printed as having none (an expiry is recommended, not required)" \
  || fail "an acceptance entry with no expiry should accept and be printed with 'no expiry' (accepted='$(pop accepted)'): $REV_OUT"
# An acceptance never clears a range that IS read: follow-redirects 1.15.0 is inside GHSA-r4q5-vmmm-2653's
# "<= 1.15.11", and accepting that advisory leaves the finding in place. The two bare-range
# advisories are accepted too, so the run's only red is the finding.
FR_READ="$(fr_repo fr-read 1.15.0)"
accept_file "$FR_READ" "{\"accepted\": [$(jq -c '.advisory = "GHSA-r4q5-vmmm-2653" | .versions = ["1.15.0"]' <<< "$ACC_8R9P"), $(jq -c '.versions = ["1.15.0"]' <<< "$ACC_8R9P"), $(jq -c '.versions = ["1.15.0"]' <<< "$ACC_Q3JH")]}"
out="$(run_audit "$FR_READ" "$FR_SEAM")"; rc=$?
if [ "$rc" -ne 0 ] && has "$out" 'SOURCE2 follow-redirects@1.15.0 GHSA-r4q5-vmmm-2653' \
   && ! pop_has accepted GHSA-r4q5-vmmm-2653 && [ "$(pop errors)" = "0" ]; then
  ok "an acceptance of an advisory whose range IS read and holds the version leaves it a FINDING (findings=$(pop findings)): the input accepts unread ranges only"
else
  fail "an acceptance must not clear a finding on a read range (rc=$rc, findings='$(pop findings)', accepted='$(pop accepted)'): $out"
fi
FR_JUNK="$(fr_repo fr-junk 1.15.12)"
accept_file "$FR_JUNK" 'accepted: GHSA-8r9p-f939-6h3c'
rev_check "$FR_JUNK" "$FR_SEAM" ACCEPT-FILE-UNPARSEABLE '' \
  && pop_has error_codes SOURCE2-RANGE-UNPARSEABLE \
  && ok "an acceptance file that is not JSON → RED (ACCEPT-FILE-UNPARSEABLE), and nothing in it is accepted" \
  || fail "an unparseable acceptance file must red and accept nothing (codes='$(pop error_codes)'): $REV_OUT"
# Nor does an acceptance clear any other error: an entry listing a version this audit cannot compare
# leaves that version's SOURCE2-VERSION-UNCOMPARABLE in place, and accepts nothing. This holds by the
# shape of a VERSION-UNPARSEABLE hit, not by the scope guard: that hit carries `ghsa: ""`, and no
# accepted entry can match an empty ID (an entry whose advisory is not a GHSA ID is refused). So
# removing the scope guard leaves this leg green — it does not pin the guard.
FR_UNCMP="$(fr_repo fr-uncomparable not-a-version)"
accept_file "$FR_UNCMP" "{\"accepted\": [$(jq -c '.versions = ["not-a-version"]' <<< "$ACC_8R9P"), $(jq -c '.versions = ["not-a-version"]' <<< "$ACC_Q3JH")]}"
rev_check "$FR_UNCMP" "$FR_SEAM" SOURCE2-VERSION-UNCOMPARABLE "" \
  && [ "$(pop accepted)" = "[]" ] && ! pop_has error_codes ACCEPT-ENTRY-REFUSED \
  && ok "an acceptance listing a version the audit cannot compare (not-a-version) leaves SOURCE2-VERSION-UNCOMPARABLE RED and accepts nothing: no other error is cleared" \
  || fail "an acceptance must not clear SOURCE2-VERSION-UNCOMPARABLE (codes='$(pop error_codes)', accepted='$(pop accepted)'): $REV_OUT"
FR_NOARR="$(fr_repo fr-noarray 1.15.12)"
accept_file "$FR_NOARR" '{"accepted": {}}'
rev_check "$FR_NOARR" "$FR_SEAM" ACCEPT-FILE-UNPARSEABLE 'is not a JSON object with an "accepted" array' \
  && pop_has error_codes SOURCE2-RANGE-UNPARSEABLE && [ "$(pop accepted)" = "[]" ] \
  && ok "an acceptance file that is valid JSON with no \"accepted\" array → RED (ACCEPT-FILE-UNPARSEABLE), and nothing in it is accepted" \
  || fail "an acceptance file whose \"accepted\" is not an array must red and accept nothing (codes='$(pop error_codes)', accepted='$(pop accepted)'): $REV_OUT"
FR_NOTOBJ="$(fr_repo fr-notobject 1.15.12)"
accept_file "$FR_NOTOBJ" "{\"accepted\": [\"x\", $ACC_8R9P, $ACC_Q3JH]}"
rev_check "$FR_NOTOBJ" "$FR_SEAM" ACCEPT-ENTRY-REFUSED 'entry 1 (?): not a JSON object' \
  && has "$REV_OUT" 'refused entry 1 (?): not a JSON object' \
  && pop_has accepted GHSA-8r9p-f939-6h3c && pop_has accepted GHSA-q3jh-wrc6-jgq8 \
  && ok "an acceptance entry that is not a JSON object (\"x\") → entry 1 REFUSED and printed as refused; the other entries still accept" \
  || fail "an entry that is not a JSON object must be refused as entry 1 while the others accept (codes='$(pop error_codes)', accepted='$(pop accepted)'): $REV_OUT"
# The expiry day itself still accepts: an entry expiring TODAY (UTC, the callee's own clock) is
# accepted, and the `<=` reading of the expiry check (§M) turns this leg RED.
FR_TODAY="$(fr_repo fr-expires-today 1.15.12)"
accept_file "$FR_TODAY" "{\"accepted\": [$(jq -c --arg d "$(date -u +%F)" '.expires = $d' <<< "$ACC_8R9P"), $ACC_Q3JH]}"
rev_check "$FR_TODAY" "$FR_SEAM" GREEN "" && pop_has accepted GHSA-8r9p-f939-6h3c \
  && has "$REV_OUT" "expires $(date -u +%F)" \
  && ok "an acceptance entry whose expiry is today ($(date -u +%F)) still accepts: the expiry day is inclusive" \
  || fail "an entry expiring today must still accept (accepted='$(pop accepted)'): $REV_OUT"
# An acceptance names the VERSIONS it was reviewed for. The entries above accept GHSA-8r9p-f939-6h3c
# and GHSA-q3jh-wrc6-jgq8 at 1.15.12 only, so 1.15.13 — another version no reading decides, which
# nobody reviewed — stays RED on both, with no entry refused.
FR_VULN="$(fr_repo fr-unlisted 1.15.13)"
accept_file "$FR_VULN" "{\"accepted\": [$ACC_8R9P, $ACC_Q3JH]}"
if rev_check "$FR_VULN" "$FR_SEAM" SOURCE2-RANGE-UNPARSEABLE 'GHSA-8r9p-f939-6h3c "1.16.0"' \
   && has "$REV_OUT" 'GHSA-q3jh-wrc6-jgq8 "1.16.0"' && [ "$(pop accepted)" = "[]" ] \
   && ! pop_has error_codes ACCEPT-ENTRY-REFUSED; then
  ok "follow-redirects 1.15.13 with both advisories accepted at 1.15.12 only → RED (SOURCE2-RANGE-UNPARSEABLE) on both: an acceptance covers only the versions it lists"
else
  fail "an acceptance listing 1.15.12 must not accept the advisories at 1.15.13 (codes='$(pop error_codes)', accepted='$(pop accepted)'): $REV_OUT"
fi
# An acceptance never clears a bare version's finding (card#11642 r1): at 1.16.0, the version both
# advisories name, every reading holds it (card#11604 rule 1), so entries listing 1.16.0 accept
# nothing and both advisories stay findings.
FR_BARE="$(fr_repo fr-bare-accepted 1.16.0)"
accept_file "$FR_BARE" "{\"accepted\": [$(jq -c '.versions = ["1.16.0"]' <<< "$ACC_8R9P"), $(jq -c '.versions = ["1.16.0"]' <<< "$ACC_Q3JH")]}"
out="$(run_audit "$FR_BARE" "$FR_SEAM")"; rc=$?
if [ "$rc" -ne 0 ] && has "$out" 'SOURCE2 follow-redirects@1.16.0 GHSA-8r9p-f939-6h3c' \
   && has "$out" 'SOURCE2 follow-redirects@1.16.0 GHSA-q3jh-wrc6-jgq8' \
   && [ "$(pop accepted)" = "[]" ] && [ "$(pop errors)" = "0" ]; then
  ok "follow-redirects 1.16.0 with both advisories accepted at 1.16.0 → still RED on both as FINDINGS (findings=$(pop findings)): an acceptance never clears the bare version's finding"
else
  fail "an acceptance listing 1.16.0 must leave both bare-version findings in place (rc=$rc, findings='$(pop findings)', errors='$(pop errors)', accepted='$(pop accepted)'): $out"
fi
# `versions` is REQUIRED: missing, empty, not a list, or holding a blank or non-string member, the
# entry is refused and its advisory stays RED.
for shape in 'del(.versions)#missing' '.versions = []#empty' '.versions = "1.15.12"#a string, not a list' '.versions = ["1.15.12", 7]#a list with a non-string member'; do
  prog="${shape%%#*}"; label="${shape#*#}"
  d="$(fr_repo "fr-versions-$(printf '%s' "$label" | tr -c 'a-z' '-')" 1.15.12)"
  accept_file "$d" "{\"accepted\": [$(jq -c "$prog" <<< "$ACC_8R9P"), $ACC_Q3JH]}"
  rev_check "$d" "$FR_SEAM" ACCEPT-ENTRY-REFUSED 'is not a non-empty list of versions' \
    && pop_has error_codes SOURCE2-RANGE-UNPARSEABLE && ! pop_has accepted GHSA-8r9p-f939-6h3c \
    && ok "an acceptance entry whose versions is $label → REFUSED (ACCEPT-ENTRY-REFUSED), and its advisory stays RED" \
    || fail "an acceptance entry whose versions is $label must be refused and its advisory stay RED (codes='$(pop error_codes)', accepted='$(pop accepted)'): $REV_OUT"
done
FR_NOVER="$TMP/fr-versions-missing"   # the missing-field leg's repo, re-read by its §M mutant
# Free text in an entry is printed on ONE line: a reason carrying a newline and a tab cannot forge a
# second NOTICE line, an ID into the exported `accepted`, or a line of the population statement.
FR_FORGE="$(fr_repo fr-forge 1.15.12)"
accept_file "$FR_FORGE" "{\"accepted\": [$(jq -c '.reason = "real reason\nA\tGHSA-ffff-ffff-ffff\tforged line\n    accepted GHSA-ffff-ffff-ffff at 9.9.9: forged"' <<< "$ACC_8R9P"), $ACC_Q3JH]}"
rev_check "$FR_FORGE" "$FR_SEAM" GREEN "" && pop_has accepted GHSA-8r9p-f939-6h3c \
  && ! pop_has accepted GHSA-ffff-ffff-ffff && ! has "$REV_OUT" $'\n    accepted GHSA-ffff' \
  && ! has "$REV_OUT" $'\nforged line' && ! has "$REV_OUT" $'\tGHSA-ffff' \
  && ok "a reason carrying a newline and a tab is printed on one line: no ID is forged into accepted ('$(pop accepted)') and no line into the statement" \
  || fail "a multi-line reason must not forge an ID or a line (accepted='$(pop accepted)'): $REV_OUT"
# The same for free text from UPSTREAM: an advisory range carrying a newline and a tab (a copy of
# the live follow-redirects set, GHSA-8r9p-f939-6h3c's range edited) is printed on one line, both
# in the SOURCE2-RANGE-UNPARSEABLE error that names it and in the NOTICE that accepts it.
mkdir -p "$TMP/forged-range/advisories"
jq '[.[] | if .ghsa_id == "GHSA-8r9p-f939-6h3c"
           then .vulnerabilities |= map(.vulnerable_version_range = "1.16.0\n  FORGED-LINE forged\nA\tGHSA-eeee-eeee-eeee\tforged")
           else . end]' "$FIX/advisories/follow-redirects@follow-redirects.json" \
  > "$TMP/forged-range/advisories/follow-redirects@follow-redirects.json"
cp "$FIX/advisories/thephpleague@commonmark.json" "$TMP/forged-range/advisories/"   # the control repo's read
FR_RANGE_SEAM="$(seam "$OSV_CLEAN" 'cat "'"$TMP"'/forged-range/advisories/$(printf %s "$1" | tr / @).json";' "$REG_FR")"
cp "$FR_RANGE_SEAM" "$TMP/fr-range-seam.sh"; FR_RANGE_SEAM="$TMP/fr-range-seam.sh"
FR_RANGE_RED="$(fr_repo fr-forged-range-red 1.15.12)"
rev_check "$FR_RANGE_RED" "$FR_RANGE_SEAM" SOURCE2-RANGE-UNPARSEABLE 'GHSA-8r9p-f939-6h3c "1.16.0   FORGED-LINE forged A GHSA-eeee-eeee-eeee forged"' \
  && ! has "$REV_OUT" $'\n  FORGED-LINE' && ! has "$REV_OUT" $'\nA\tGHSA-eeee' \
  && ok "an upstream range carrying a newline and a tab is named on ONE SOURCE2-RANGE-UNPARSEABLE line: no line is forged into the error output" \
  || fail "a multi-line upstream range must stay on its SOURCE2-RANGE-UNPARSEABLE line (codes='$(pop error_codes)'): $REV_OUT"
FR_RANGE_ACC="$(fr_repo fr-forged-range-accepted 1.15.12)"
accept_file "$FR_RANGE_ACC" "{\"accepted\": [$ACC_8R9P, $ACC_Q3JH]}"
rev_check "$FR_RANGE_ACC" "$FR_RANGE_SEAM" GREEN "" && pop_has accepted GHSA-8r9p-f939-6h3c \
  && ! pop_has accepted GHSA-eeee-eeee-eeee && ! has "$REV_OUT" $'\tGHSA-eeee' \
  && ok "an accepted advisory whose upstream range carries a newline and a tab: its NOTICE is one line and no ID is forged into accepted ('$(pop accepted)')" \
  || fail "a multi-line upstream range must not forge an ID through the NOTICE (accepted='$(pop accepted)'): $REV_OUT"

# a version the audit cannot compare, on a package that HAS advisories
DEVVER="$(mkrepo devver composer.lock.clean:composer.lock)"
sed -i 's/"version": "2.10.0"/"version": "dev-main"/' "$DEVVER/composer.lock"
out="$(run_audit "$DEVVER" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE")")"; rc=$?
if [ "$rc" -ne 0 ] && has "$out" 'AUDIT-ERROR[SOURCE2-VERSION-UNCOMPARABLE]'; then
  ok "a version that cannot be compared against a package's advisories → RED, not 'unaffected'"
else
  fail "an uncomparable version must red (rc=$rc): $out"
fi

# source 1 must be able to CONTRIBUTE a finding — otherwise leg §1's green proves only that
# source 1 is silent, and a scanner wired to nothing would pass every leg above
out="$(run_audit "$CLEAN" "$(seam "$OSV_FINDING" "$ADV_FIXTURE" "$REG_NONE")")"; rc=$?
# The ONE site here that is a REGEX and not a membership test: `.*` has to stay per-LINE, which
# `has` cannot express and bash's `[[ =~ ]]` gets WRONG in the dangerous direction (its `.`
# matches a newline, so the two halves could be matched on different lines of the report). So
# the pattern is unchanged and only its INPUT moves — off the herestring (the card#12619 Windows
# hang) and onto a file, which `grep` reads directly with no pipe and no writer to SIGPIPE.
printf '%s\n' "$out" > "$TMP/source1.out"
if [ "$rc" -ne 0 ] && grep -q 'SOURCE1 .*GHSA-glob-al00-0001' "$TMP/source1.out" \
   && [ "$(pop findings)" = "1" ]; then
  ok "a SOURCE 1 finding reds on its own and is counted (source 1 is wired, not decorative)"
else
  fail "a source-1 finding must red and be counted (rc=$rc): $out"
fi
# A source 1 (global-database) finding reaches the `affected` output, not only the log. Its
# record names no fixed event, so its row says so.
jq -e 'length == 1 and .[0].source == "1" and .[0].ecosystem == "Packagist" and .[0].package == "some/pkg"
         and .[0].ghsa == "GHSA-glob-al00-0001" and .[0].patched == "no fixed version in its OSV record"' \
     <<< "$(aff)" >/dev/null 2>&1 \
  && ok "…and affected carries it as a source 1 row, naming no fix where its record names none" \
  || fail "the source-1 finding should be exported as one source 1 row, got '$(aff)'"
# THE GLOBAL-ONLY CONTROL: zod 4.4.3, GHSA-mrhx-c7xc-m3w5, an advisory only the global database
# carries (no repository advisory). The export must EQUAL fixtures/affected/zod-source1.json.
OSV_ZOD='cat "$FIX/osv/zod-global-only.json";'
out="$(run_audit "$CLEAN" "$(seam "$OSV_ZOD" "$ADV_FIXTURE" "$REG_NONE")")"; rc=$?
if [ "$rc" -ne 0 ] && [ "$(pop findings)" = "1" ] && [ "$(pop errors)" = "0" ] \
   && jq -e --slurpfile want "$FIX/affected/zod-source1.json" '. == $want[0]' <<< "$(aff)" >/dev/null 2>&1; then
  ok "a global-only advisory (zod 4.4.3) → RED (findings=1, errors=0), exported as fixtures/affected/zod-source1.json, fix 4.6.6"
else
  fail "zod 4.4.3 should red on its one finding and export exactly fixtures/affected/zod-source1.json (rc=$rc, findings='$(pop findings)', errors='$(pop errors)', affected='$(aff)'): $out"
fi
OSV_RANGES='cat "$FIX/osv/synthetic-ranges.json";'
out="$(run_audit "$CLEAN" "$(seam "$OSV_RANGES" "$ADV_FIXTURE" "$REG_NONE")")"; rc=$?
if [ "$rc" -ne 0 ] && [ "$(pop findings)" = "2" ] && [ "$(pop errors)" = "0" ] \
   && jq -e 'length == 2
             and .[0].ghsa == "GHSA-synt-h000-0001" and .[0].range == "< 1.2.3 || >= 2.0.0, < 2.0.5"
             and .[0].patched == "patched in \"1.2.3, 2.0.5\"" and .[0].severity == "moderate"
             and .[1].ghsa == "GHSA-synt-h000-0002" and .[1].range == "<= 3.0.0"
             and .[1].patched == "no fixed version in its OSV record"' <<< "$(aff)" >/dev/null 2>&1; then
  ok "a source 1 record's fixes: every fixed event of THIS package's SEMVER/ECOSYSTEM ranges; another package's range, a GIT range and a last_affected bound name no fix"
else
  fail "the synthetic multi-range record should export two rows, fixes 1.2.3 and 2.0.5 only on the first (rc=$rc, affected='$(aff)'): $out"
fi

# a seam that reads stdin must not eat the loop driving it — a truncated population is the
# silent-shrinkage class this whole gate exists to prevent, and it would look like a clean run
ADV_SLURP='cat >/dev/null; cat "$FIX/advisories/$(printf %s "$1" | tr / @).json";'
out="$(run_audit "$AFFECTED" "$(seam "$OSV_CLEAN" "$ADV_SLURP" "$REG_NONE")")"; rc=$?
if [ "$rc" -ne 0 ] && [ "$(grep -c 'SOURCE2 league/commonmark' <<< "$out")" -eq 4 ]; then
  ok "a stdin-consuming advisory seam does NOT truncate the package loop (still 4 findings)"
else
  fail "a seam that reads stdin truncated the population (rc=$rc): $out"
fi

# the npm partial-resolution case is REPORTED, not red — the other half of the same rule
out="$(run_audit "$NPM" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_ONE")")"; rc=$?
if [ "$rc" -eq 0 ] && [ "$(pop unresolved)" = "1" ] && [ "$(pop resolved)" = "1" ] \
   && has "$out" 'unresolvable-pkg'; then
  ok "npm packages that do not resolve are REPORTED in the statement (1 of 2) and do not red on their own"
else
  fail "a partially-resolving npm population should report, not red (rc=$rc): $out"
fi

# An npm workspace is a lockfile row keyed by its directory, not by a package name.
WORKSPACE="$(mkrepo workspace)"
jq '.packages |= (del(."node_modules/unresolvable-pkg") + {"packages/web": {"version": "1.0.0"}})' \
  "$FIX/package-lock.json.npm" > "$WORKSPACE/package-lock.json"
out="$(run_audit "$WORKSPACE" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_ONE_DOWN")" fixture-org/control-repo)"; rc=$?
if [ "$rc" -eq 0 ] && [ "$(pop unresolved)" = 1 ] && has "$out" 'packages/web'; then
  ok "a workspace directory is unresolved without a registry lookup, and does not red"
else
  fail "a workspace directory must not be looked up as a package name (rc=$rc): $out"
fi

# THE SHIPPED registry seam, run against a stub `curl` that answers the package `resolvable-pkg` with
# a repository and `unresolvable-pkg` with $CURL_STATUS, $CURL_BODY and $CURL_EXIT. The stub honours
# the three options the seam's verdict rests on: `-o` (body to a file), `-w` (status on stdout) and
# `-f` (exit 22 at 400 and above). The repository it names is the control repository run_audit is given.
# SHIPPED_REG_SHA256 is the digest of the shipped function's lines, indentation included.
SHIPPED_REG_SHA256=4026e4ad8f61b2c264aea9bc1891851237d50d29edab38688efbc7b093a31dae
SHIPPED_REG="$TMP/shipped-registry-seam.sh"
REG_BODY="$(sed -n '/^ *registry_repo_lookup() {/,/^          }$/p' <<< "$SEAMS")"
REG_SHA256="$({ sha256sum 2>/dev/null || shasum -a 256; } <<< "$REG_BODY")"
cp "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE")" "$SHIPPED_REG"
printf '%s\n' "$REG_BODY" >> "$SHIPPED_REG"
cat >> "$SHIPPED_REG" <<'STUB'
curl() {
  local out="" write="" fail_http=0 url="" body="$CURL_BODY" status="$CURL_STATUS" rc="$CURL_EXIT"
  while [ $# -gt 0 ]; do
    case "$1" in
      -o) out="$2"; shift ;;
      -w) write="$2"; shift ;;
      --max-time|--retry|--retry-max-time) shift ;;
      -*f*) fail_http=1 ;;
      -*) ;;
      *) url="$1" ;;
    esac
    shift
  done
  case "$url" in */resolvable-pkg) status=200; rc=0; body="{\"repository\":{\"url\":\"git+https://github.com/$ADVISORY_CONTROL_REPO.git\"}}" ;; esac
  [ "$rc" -eq 0 ] || return "$rc"
  if [ "$fail_http" = 1 ] && [ "$status" -ge 400 ]; then return 22; fi
  if [ -n "$out" ]; then printf '%s' "$body" > "$out"; else printf '%s' "$body"; fi
  [ -z "$write" ] || printf '%s' "$status"
}
STUB
REG_CONTROL=fixture-org/control-repo
# registry_answer <label> <http status> <body> <curl exit> <resolved|unresolved|red>
registry_answer() {
  local out rc want
  export CURL_STATUS="$2" CURL_BODY="$3" CURL_EXIT="$4"
  out="$(run_audit "$NPM" "$SHIPPED_REG" "$REG_CONTROL")"; rc=$?
  unset CURL_STATUS CURL_BODY CURL_EXIT
  case "$5" in
    resolved) want='0 [] 2 0' ;;
    unresolved) want='0 [] 1 1' ;;
    red) want='1 ["SOURCE2-NPM-LOOKUP-FAILED"] 1 1' ;;
  esac
  [ "$rc $(pop error_codes) $(pop resolved) $(pop unresolved)" = "$want" ] \
    && ok "shipped registry seam: $1 → $5" \
    || fail "shipped registry seam: $1 should be $5 (want '$want', got '$rc $(pop error_codes) $(pop resolved) $(pop unresolved)'): $out"
}
if [ "${REG_SHA256%% *}" = "$SHIPPED_REG_SHA256" ]; then
  registry_answer "a package with no repository field" 200 '{"name":"x"}' 0 unresolved
  registry_answer "a repository that is not on GitHub" 200 '{"repository":{"url":"https://gitlab.com/a/b"}}' 0 unresolved
  registry_answer "a repository that is a string" 200 "{\"repository\":\"https://github.com/$REG_CONTROL\"}" 0 resolved
  registry_answer "a repository that is a list" 200 '{"repository":["https://github.com/a/b"]}' 0 unresolved
  registry_answer "npm's 404" 404 '{"error":"Not found"}' 0 unresolved
  registry_answer "a 500" 500 '{"error":"down"}' 0 red
  registry_answer "a 429" 429 '{"error":"slow down"}' 0 red
  registry_answer "a timeout" 000 '' 28 red
  registry_answer "an answer that is not JSON" 200 '<html>maintenance</html>' 0 red
  registry_answer "an empty answer" 200 '' 0 red
elif [ "$CALLEE" -ef "$HERE/../../templates/security/workflows/dependency-audit.yml" ]; then
  # The file under test is the plugin's own template, so the difference is a change to the shipped seam.
  fail "the shipped registry_repo_lookup changed, so its legs did not run: set SHIPPED_REG_SHA256 to ${REG_SHA256%% *}"
else
  echo "  not run: registry_repo_lookup in $CALLEE is not the shipped one, so this suite did not test it"
fi

# an ecosystem source 2 has NO resolver for is NAMED and EXPORTED, never dropped and never
# red on its own: whether that coverage gap fails the build is the ADOPTER's policy, and it
# can only be their policy if the fact leaves the run as data rather than as a log line.
UNSUP="$(mkrepo unsup composer.lock.clean:composer.lock composer.lock.clean:sub/Gemfile.lock)"
AUDIT_LOCKFILE_NAMES="composer.lock Gemfile.lock"
out="$(run_audit "$UNSUP" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE")")"; rc=$?
AUDIT_LOCKFILE_NAMES=""
if [ "$rc" -eq 0 ] && pop_has unsupported_manifests sub/Gemfile.lock \
   && pop_has supported_manifests composer.lock \
   && has "$out" 'has no resolver for: sub/Gemfile.lock'; then
  ok "a manifest source 2 cannot resolve is EXPORTED (unsupported_manifests) and named in the statement, without reding on its own"
else
  fail "the unsupported-ecosystem manifest must be exported and named (rc=$rc, unsupported='$(pop unsupported_manifests)'): $out"
fi

# osv-scanner exits 1 when it found something: a completed scan, so its findings count and it is no error.
out="$(run_audit "$CLEAN" "$(seam "$OSV_FINDING return 1;" "$ADV_FIXTURE" "$REG_NONE")")"; rc=$?
[ "$rc" -ne 0 ] && [ "$(pop findings)" = 1 ] && [ "$(pop errors)" = 0 ] \
  && ok "a scanner that exits 1 with findings is read: findings=1, errors=0" \
  || fail "a scanner exit of 1 is a completed scan (rc=$rc, findings='$(pop findings)', errors='$(pop errors)'): $out"

# ══ §M MUTANTS — prove the two load-bearing fail-closed legs bind the SHIPPED logic ═══════
MUT_RANGE="$(printf '%s\n' "$BLOCKS" | sed 's/then "RANGE-UNPARSEABLE"/then false/g; s/else "RANGE-UNPARSEABLE"/else false/g')"
if [ "$MUT_RANGE" = "$BLOCKS" ]; then
  fail "range mutation changed nothing — the fail-closed range leg above is uncontrolled"
elif ! bash -n <(printf 'set -euo pipefail\n%s\n' "$MUT_RANGE") 2>/dev/null; then
  fail "mutated block does not parse — its verdict would prove nothing"
else
  out="$(run_audit "$CLEAN" "$(seam "$OSV_CLEAN" "$ADV_BADRANGE" "$REG_NONE")" fixture-org/control-repo "$MUT_RANGE")"; rc=$?
  if [ "$rc" -eq 0 ]; then
    ok "mutant control: with the fail-closed range branch removed, the unparseable range goes GREEN — so that leg reds on the SHIPPED logic, not on the fixture"
  else
    fail "the range mutant should have gone green (rc=$rc); the fail-closed leg may be reding for an unrelated reason: $out"
  fi
fi

# The range-grammar guards, each removed on its own (the first mutant removes two, on purpose,
# and the two re-narrowing mutants replace belowtag's list rather than remove it).
# Each mutant must turn ONE named §V row into a named wrong verdict. That proves the row is held
# by that guard and not by the fixture. The first mutant IS the naive fix card#10762 warned about:
# the comma always means AND, and a conjunction is not required to be one interval. Under it the
# ws comma-OR row reads CLEAN on a vulnerable version, which is a fail-OPEN.
range_mutant() {  # $1=label $2=sed program $3=sites expected $4=row source (exact) $5=wrong verdict [$6=row runner, default range_rows]
  local n mut got rows="${6:-range_rows}"
  mut="$(printf '%s\n' "$LIB_BLOCK" | sed "$2")"
  n="$(diff <(printf '%s\n' "$LIB_BLOCK") <(printf '%s\n' "$mut") | grep -c '^>' || true)"
  if [ "$n" -ne "$3" ]; then
    fail "range mutant '$1' matched $n site(s), not $3 — it no longer isolates the guard it names"
  elif [ "$mut" = "$LIB_BLOCK" ]; then
    fail "range mutant '$1' changed nothing — that guard is uncontrolled"
  else
    # The tables are cut to the one row the verdict is read from: running a whole table takes seconds.
    got="$(for t in RANGE_TABLE NAME_TABLE PATCHED_TABLE REVIEWED_TABLE; do
             printf -v "$t" %s "$(awk -F'#' -v s="$4" '$NF == s' <<< "${!t}")"
           done
           "$rows" "$(vmatch_prog "$mut")" | awk -F'#' -v s="$4" '$5 == s {print $1}')"
    if [ "$got" = "$5" ]; then
      ok "mutant control: $1 → '$4' reads $got — the guard binds the shipped grammar"
    else
      fail "range mutant '$1' should make '$4' read $5, got '${got:-no such row}'"
    fi
  fi
}
range_mutant "naive fix (comma always AND, no one-interval rule)" \
  's/| gsub("=>"; ">=")$/| gsub("=>"; ">=") | gsub(","; " ")/; s/if (\$l | length) > 1 or (\$u | length) > 1 then null/if false then null/' \
  2 "ws GHSA-96hv-2xvq-fx4p (comma = OR) THE FAIL-OPEN CONTROL" clean
range_mutant "one-interval rule removed" \
  's/if (\$l | length) > 1 or (\$u | length) > 1 then null/if false then null/' \
  1 "SYNTHETIC: GitHub docs example of the refused multi-range field (AND would read clean)" clean
range_mutant "empty-interval rule removed" \
  's/\$c > 0 or (\$c == 0 and (\$l\.op == ">" or \$u\.op == "<"))/false/' \
  1 "SYNTHETIC: an empty interval is a misread, never \"no version\"" clean
for src in "ws GHSA-96hv-2xvq-fx4p (comma = OR) THE FAIL-OPEN CONTROL" \
           "ws GHSA-37g9-w4hg-h9qr (card 13220: comma = OR, no two pieces share a version)"; do
  range_mutant "comma-OR rule removed" \
    's/| apart(\$iv\[\$i\]; \$iv\[\$j\]) \] | all$/| false ] | all/' \
    1 "$src" RANGE-UNPARSEABLE
done
# The rule card#13228 removed: OR wherever every piece is a bounded interval, apart or not. Under
# it bounded pieces that overlap are read, skip their reviewed record, and read AFFECTED where
# the AND reading is clean.
BOUNDED_OR_BACK='s/^\( *\)elif (\$pieces | map(interval)) as \$iv$/\1elif ($pieces | all(interval | . != null and .lo != null and .hi != null)) then [ $pieces[] | interval_of($keep) ]\n&/'
range_mutant "comma-OR for every-piece-bounded fields put back" \
  "$BOUNDED_OR_BACK" \
  1 "SYNTHETIC (card 13228): bounded pieces that share a version have a second reading, AND (AND reads 1.5 clean, OR affected)" AFFECTED
range_mutant "comma-OR for every-piece-bounded fields put back" \
  "$BOUNDED_OR_BACK" \
  1 "SYNTHETIC (card 13228): bounded pieces sharing a version leave the range unread, and its reviewed record, the AND reading, clears 1.5.0" AFFECTED reviewed_rows
range_mutant "comma-OR read for any mix (the apart test removed)" \
  's/| apart(\$iv\[\$i\]; \$iv\[\$j\]) \] | all$/| true ] | all/' \
  1 "SYNTHETIC (card 13220): two pieces that share a version have a second reading, AND (AND reads 2.5 clean, OR affected)" AFFECTED
range_mutant "comma-OR tests neighbours only" \
  's/range(\$i + 1; \$iv | length) as \$j$/(\$i + 1 | select(. < (\$iv | length))) as \$j/' \
  1 "SYNTHETIC (card 13220): two pieces that are not neighbours share a version (ANDed they read 0.7 clean, OR affected)" AFFECTED
# The rule as first written (card#13220 r1): OR wherever SOME two pieces are apart, so the pieces
# ANDed describe no version. Under it each field below is read, skips its reviewed record, and
# reads AFFECTED where the record clears it.
for src in \
  "SYNTHETIC (card 13220 r1 review): two pieces sharing a version leave the range unread, and its reviewed record clears 1.6.0" \
  "SYNTHETIC (card 13220 r1 review): with no patched text, its reviewed record clears 3.0.0" \
  "SYNTHETIC (card 13220 r1 review): two pieces sharing a version leave the range unread, and its reviewed record clears 2.5.0" \
  "SYNTHETIC (card 13220 r1 review): laravel-like, two pieces sharing a version leave the range unread, and its reviewed record clears 11.0.0"; do
  range_mutant "comma-OR wherever some two pieces are apart" \
    's/| apart(\$iv\[\$i\]; \$iv\[\$j\]) \] | all$/| apart($iv[$i]; $iv[$j]) ] | any/' \
    1 "$src" AFFECTED reviewed_rows
done
range_mutant "unparseable-bound guard in terms removed" \
  's/^\( *\)| if any(\.b == null) then null else \. end$/\1/' \
  1 "SYNTHETIC: unparseable bound" clean
range_mutant "partial <= rewrite removed" \
  's/if (\.b\.c | length) < 3 and \.op == "<=" then/if false then/' \
  1 "SYNTHETIC: partial <= under space AND" clean
range_mutant "partial = rewrite removed" \
  's/elif (\.b\.c | length) < 3 and \.op == "=" then/elif false then/' \
  1 "SYNTHETIC: partial = reads as the whole minor (npm)" clean
range_mutant "pre-release tags ordered as equal (UNDECIDABLE removed from vcmp)" \
  's/(if \$a\.tag == \$b\.tag then 0 else null end)/0/' \
  1 "SYNTHETIC: two pre-release tags on one core cannot be ordered" clean
range_mutant "UNDECIDABLE for a tag off the belowtag list removed" \
  's/elif (if \$a\.pre then \$a else \$b end | belowtag | not) then null/elif false then null/' \
  1 "SYNTHETIC: a Composer patch tag sits ABOVE its core, an npm tag below" clean
# The next two re-narrow belowtag to the rule it replaced (every tag is below its core except a
# bare Composer patch tag). That rule read Composer's -stable and -pN-dev as below: a fail-OPEN.
range_mutant "belowtag re-narrowed to the old patch-tag rule (-stable)" \
  's/^\( *def belowtag: \.tag | test("\)[^"]*"/\1^(?!(?:p|pl|patch)(?:[.-]?[0-9]+)*$)"/' \
  1 "SYNTHETIC: Composer reads -stable as EQUAL to its core, npm below" clean
range_mutant "belowtag re-narrowed to the old patch-tag rule (-p1-dev)" \
  's/^\( *def belowtag: \.tag | test("\)[^"]*"/\1^(?!(?:p|pl|patch)(?:[.-]?[0-9]+)*$)"/' \
  1 "SYNTHETIC: Composer reads -p1-dev as ABOVE its core, npm below" clean
range_mutant "belowtag list emptied (every tag refused against its core)" \
  's/^\( *def belowtag:\).*/\1 false;/' \
  1 "SYNTHETIC: a tag both ecosystems order below its core still reads below it" RANGE-UNPARSEABLE
range_mutant "exact-equality branch of holds replaced by false" \
  's/if \.eq != null then satisfies(\$ver; "="; \.eq\.b)/if .eq != null then false/' \
  1 "SYNTHETIC: exact equality holds on its own version" clean
range_mutant "satisfies stops passing UNDECIDABLE through" \
  's/| if \$c == null then null$/| if false then null/' \
  1 "SYNTHETIC: one undecidable bound beside a true one is undecidable" clean
range_mutant "three-valued AND in holds replaced by plain all" \
  's/^\( *def all3:\).*/\1 all(. == true);/' \
  1 "SYNTHETIC: two pre-release tags on one core under space AND cannot be ordered" clean
range_mutant "three-valued OR in in_range replaced by plain any" \
  's/^\( *def any3:\).*/\1 any(. == true);/' \
  1 "SYNTHETIC: two pre-release tags on one core cannot be ordered" clean
range_mutant "undecidable-order interval rule removed" \
  's/and empty_pair(\$l\[0\]; \$u\[0\]) == null$/and false/' \
  1 "@vue/shared GHSA-4vq7-jqv7-j374 (card 13874): an untagged version on the core of both bounds, whose tags cannot be ordered, is not decided" clean
range_mutant ">= admitting the pre-releases of its own core removed" \
  's/^ *or (\$ver\.pre and (\$bound\.pre | not) and vcmp(\$ver | \.pre = false; \$bound) == 0)$//' \
  1 "SYNTHETIC: >= admits the pre-releases of its own core (Composer reads >= X as >= X-dev)" clean
# The package-field guards (card#11368), each removed on its own against a §N row. The first puts
# back the exact match the card replaced.
range_mutant "package field matched exactly, the code before card#11368" \
  's/then any(\$n\[\]; \. == \$p) else null end/then false else false end/' \
  1 "axios GHSA-4hjh-wcwx-xvwj: a trailing slash" clean name_rows
range_mutant "a field equal to the package no longer matched before the list reading" \
  's/| if same_name then true$/| if false then true/' \
  1 "SYNTHETIC: a field equal to the package names it, even with characters the list reading refuses" NAME-UNPARSEABLE name_rows
range_mutant "a package field that is not read is skipped" \
  's/then any(\$n\[\]; \. == \$p) else null end/then any($n[]; . == $p) else false end/' \
  1 "SYNTHETIC: words around a name are not read" clean name_rows
range_mutant "an empty package field read as naming nothing" \
  's/if (\$n | length) > 0 and all(/if all(/' \
  1 "SYNTHETIC: an empty package field is not read" clean name_rows
range_mutant "the trailing slash kept" \
  's/ | sub("\/\$"; "") ] as \$n/ ] as $n/' \
  1 "axios GHSA-4hjh-wcwx-xvwj: a trailing slash" NAME-UNPARSEABLE name_rows
range_mutant "the pieces of a list not trimmed" \
  's/split(",")\[\] | gsub("^\\\\s+|\\\\s+\$"; "")/split(",")[]/' \
  1 "laravel GHSA-4mg9-vhxq-vm7j: two packages in one field, the second" NAME-UNPARSEABLE name_rows
range_mutant "an uncomparable version against an unread package field not red" \
  's/| names_pkg as \$np | select(\$np != false)$/| names_pkg as $np | select($np == true)/' \
  1 "SYNTHETIC: an uncomparable version, against a field that is not read" clean name_rows
range_mutant "one package-name pattern for every ecosystem" \
  's|all(\$n\[\]; test(name_re))|all($n[]; test("^@?[a-z0-9._~-]+(/[a-z0-9._~-]+)?$"))|' \
  1 "SYNTHETIC: an npm scope with no name after it is not an npm name" clean name_rows

# The patched-version guards (card#11106), each removed on its own against a §P row. The first
# re-mints the defect itself: patched_versions computed and then ignored.
range_mutant "patched clearing removed (the card#11106 defect)" \
  's/^\( *\)| select(\$ps != "clean")$/\1| select(true)/' \
  1 "axios GHSA-542g-h47m-68v8: EQUAL to the patched version" AFFECTED patched_rows
range_mutant "own line read as the highest fix at or below the version" \
  's/| \[ \.\[\] | select(lead(\$ver; \.) == \$m) \] as \$c/| [ .[] | select(vcmp(.; $ver) <= 0) ] as $c/' \
  1 "SYNTHETIC: above an older line fix, below its own line fix" clean patched_rows
range_mutant "a tie between equally near fixes resolved to the lower" \
  's/elif \$k < 0 then \$p else \. end end);/elif $k > 0 then $p else . end end);/' \
  1 "SYNTHETIC: two fixes equally near, the higher decides" clean patched_rows
range_mutant "the fix compared with the range reading of >= (admits its pre-releases)" \
  's/else vcmp(\$ver; \$own) as \$k$/else (satisfies($ver; ">="; $own) | if . == null then null elif . then 0 else -1 end) as $k/' \
  1 "SYNTHETIC: a pre-release of the patched version is below it" clean patched_rows
# The wrong reading names the version itself as the fix, so starts_below has a fix to test; with
# no fix at all it would refuse every row and the mutant would prove nothing.
range_mutant "no patched version read as patched" \
  's/| if \$t == "" then {state: "none"}$/| if $t == "" then {state: "clean", fix: $ver}/' \
  1 "SYNTHETIC: no patched version, the range alone decides" clean patched_rows
range_mutant "an unread item dropped from the patched list instead of refusing it" \
  's/| if length == 0 or any(\. == null) then null else \. end;$/| map(select(. != null)) | if length == 0 then null else . end;/' \
  1 "SYNTHETIC: DOMPurify GHSA-v9jr-rg53-9pgp patched prose under an open range is not read" clean patched_rows
range_mutant "an undecidable comparison against the fix read as patched" \
  's/state: (if \$k == null then "undecidable" elif \$k >= 0 then "clean"/state: (if $k == null then "clean" elif $k >= 0 then "clean"/' \
  1 "SYNTHETIC: two tags on one core cannot be ordered, so the version is not cleared" clean patched_rows
# r1/r2 review (card#11106): the patched text is consulted only where the range leaves room for it, and
# the no-shared-lead reading clears only above every version the range names. Each mutant removes
# one guard, except the r1 example's: that row is held by THREE guards (upper bound, range names,
# where the holding interval begins), so its mutant removes all three.
range_mutant "a range that bounds the version cleared by the patched text" \
  's/elif (open_hit(\$ver; \$vr\.r) | not) then "bounded"$/elif false then "bounded"/' \
  1 "SYNTHETIC: one bounded interval holds and begins below the fix, so a fix on the own line below the version does not clear it" clean patched_rows
range_mutant "the interval tests taken over every interval, not those that may hold" \
  's/^\( *\)ranges(\$range) | map(select(holds(\$ver) != false));$/\1ranges($range);/' \
  1 "SYNTHETIC: only the open alternative holds, so the patched text decides" AFFECTED patched_rows
range_mutant "a fix at or below where the holding interval begins read as the fix of that line (starts_below emptied)" \
  's/^\( *\)\[ may_hold(\$ver; \$range)\[\] | \.lo\.b \] | all(room_below(\$ver; \$fix));$/\1[] | all(room_below($ver; $fix));/' \
  1 "SYNTHETIC (r2 review): the open interval holding the version begins above the only fix, so it is not the fix of that line" clean patched_rows
# That row is held by two guards in the entry match: "undecided" and, since the dead `$hit == true`
# test was dropped, "bounded" (a bounded interval refuses whatever `$hit` is). The mutant removes both.
range_mutant "a read range that cannot be compared at the version cleared by the patched text" \
  's/elif \$hit != true then "undecided"$/elif false then "undecided"/; s/elif (open_hit(\$ver; \$vr\.r) | not) then "bounded"$/elif false then "bounded"/' \
  2 "SYNTHETIC (r2 review): a range that is read but cannot be compared at this version is not cleared by the patched text" clean patched_rows
range_mutant "all three guards on the r1 example removed (upper bound, range names, where the interval begins)" \
  's/elif (open_hit(\$ver; \$vr\.r) | not) then "bounded"$/elif false then "bounded"/; s/^\( *\)elif (\$ps | map(lead(\$ver; \.)) | max) == 0 and (named_above(\$ver; \$range) | not)$/\1elif false/; s/elif (starts_below(\(.*\)) | not) then "startsabove"$/elif false then "startsabove"/' \
  3 "SYNTHETIC (r1 review): a readable range that bounds the version stays AFFECTED, whatever the patched text says" clean patched_rows
# Each boundary of room_below, the test of one lower bound, moved on its own.
range_mutant "a lower bound at the version read as below it" \
  's/and (\$f < 0 or \$v > 0);$/and ($f < 0 or $v >= 0);/' \
  1 "SYNTHETIC: the open interval holding the version begins at the version, above the own-line fix, so not cleared" clean patched_rows
range_mutant "a read lower bound equal to the fix read as ending below it" \
  's/and (\$f < 0 or \$v > 0);$/and ($f <= 0 or $v > 0);/' \
  1 "SYNTHETIC: a read lower bound equal to the fix begins an interval at the fix, so not cleared" clean patched_rows
# Keyed on a row whose holding interval begins below every fix: starts_below passes it, so only
# named_above refuses it.
range_mutant "no shared leading number read against the highest fix whatever the range names" \
  's/^\( *\)elif (\$ps | map(lead(\$ver; \.)) | max) == 0 and (named_above(\$ver; \$range) | not)$/\1elif false/' \
  1 "SYNTHETIC: no shared leading number, and the read range names versions above it, so not cleared" clean patched_rows
range_mutant "no shared leading number never cleared" \
  's/ == 0 and (named_above(\$ver; \$range) | not)$/ == 0/' \
  1 "SYNTHETIC: KNOWN LIMIT (2) ABOVE EVERY LINE, fails open: a later major above every listed fix and every version the range names" AFFECTED patched_rows
range_mutant "a version equal to one the range names read as above it" \
  's/named(\$range) | all(vcmp(\$ver; \.) == 1);$/named($range) | all(vcmp($ver; .) >= 0);/' \
  1 "SYNTHETIC: no shared leading number, at a version the read range names, so not cleared" clean patched_rows
# r4 review / PM ruling (card#11106): a range the parser does not read is never cleared by its
# patched text. The mutant re-mints the r3/r4 defect on the unread branch: the patched reading
# consulted there, with no range to hold it to.
range_mutant "an unread range cleared by its patched text (the r4 defect)" \
  's/^\( *\)| select(\$rv\.hit != false)$/\1| select($rv.hit != false and (patched_state($ver; $vr.p; $vr.r).state != "clean"))/' \
  1 "SYNTHETIC (r4 review): an unread range carrying a word is not cleared by its patched text, so its upper bound 2.5.0 is never overruled" clean patched_rows
# WHAT EVERY READING OF AN UNREAD RANGE AGREES ON (card#11604), each guard of `agreed` removed on
# its own against a row, and the reading card#11604 rules out (a bare version as exact) put back.
range_mutant "a bare version equal to the version no longer read as affected" \
  's/^\( *\)if bare(\$ver; \$range) then "AFFECTED"$/\1if false then "AFFECTED"/' \
  1 "follow-redirects GHSA-8r9p-f939-6h3c (card 11604): the version equal to the bare version" RANGE-UNPARSEABLE
range_mutant "a bare version read as exact (clean at any other version)" \
  's/^\( *\)if bare(\$ver; \$range) then "AFFECTED"$/\1if bare($ver; $range) then "AFFECTED" elif bare($range | vparse; $range) then "clean"/' \
  1 "axios GHSA-r4gj-5m52-g5wh (card 11604): a bare version is not read as exact, so 1.18.0, below the fix and not equal to it, is not decided; this table hands in no reviewed record (§G does)" clean patched_rows
range_mutant "the version cleared by the fix without being at or above it" \
  's/and (vcmp(\$ver; \$ps\[0\]) as \$k | \$k != null and \$k >= 0)$/and true/' \
  1 "@hono/node-server GHSA-rmxm-3fg6-px4f (card 11604): below the fix, so not decided; this table hands in no reviewed record (§G does)" clean patched_rows
range_mutant "a patched list of several versions read through its first" \
  's/| \$ps != null and (\$ps | length) == 1$/| $ps != null/' \
  1 "SYNTHETIC (card 11642 r1): laravel GHSA-78fx-h6xr-vch4 written with full versions, above both fixes; a patched list of several versions is not read here" clean patched_rows
range_mutant "text carrying a word cleared by its fix" \
  's/^\( *\)and (\$range | gsub(.*test(.*))$/\1and true/' \
  1 "SYNTHETIC (card 11604): a word can name a bound with no version, so text carrying one is not cleared by its fix" clean patched_rows
range_mutant "a range naming no version cleared by its fix" \
  's/^\( *\)and (\$ns | length) > 0$/\1and true/' \
  1 "SYNTHETIC (card 11604): a range naming no version is not cleared by its fix" clean patched_rows
range_mutant "a named version equal to the fix accepted whatever its operator" \
  's/^\( *\)and \$op == "<"$/\1and true/; s/^\( *\)and \$m\[2\] == null))))));$/\1and true))))));/' \
  2 "SYNTHETIC (card 11604): the fix named other than as an exclusive upper bound can begin an interval at it, so not cleared" clean patched_rows
range_mutant "a named version above the fix accepted" \
  's/and (\$c < 0$/and (true/' \
  1 "SYNTHETIC (r3 review): a single pipe, naming 2.0.0 above the fix — not read, so its patched text never clears it; this table hands in no reviewed record (§G does)" clean patched_rows
range_mutant "a named version that cannot be compared with the fix accepted" \
  's/^\( *\)| \$c != null$/\1| true/' \
  1 "SYNTHETIC (card 11604): a tagged version on a higher core is not decided (the rule reads only an untagged one), and the text names a version that cannot be compared with the fix" clean patched_rows
range_mutant "a named version with a tag off the belowtag list accepted (card 11604 r2)" \
  's/^\( *\)and ((\$n\.pre | not) or (\$n | belowtag))$/\1and true/' \
  1 "SYNTHETIC (card 11604 r2): a span written without spaces reads as one version whose tag is off the belowtag list, so not cleared" clean patched_rows
range_mutant "a named version carrying build metadata accepted (card 11604 r2)" \
  's/^\( *\)and (\$m\[1\] | test(.*) | not)$/\1and true/' \
  1 "SYNTHETIC (card 11604 r2): a trailing plus reads as build metadata, so not cleared" clean patched_rows
range_mutant "any operator carrying < accepted on the fix (card 11604 r2)" \
  's/^\( *\)and \$op == "<"$/\1and ($op | test("<"))/' \
  1 "SYNTHETIC (card 11604 r2): =< is inclusive, so the fix it names is not an exclusive bound" clean patched_rows
range_mutant "an = after the fix ignored (card 11604 r2)" \
  's/^\( *\)and \$m\[2\] == null))))));$/\1and true))))));/' \
  1 "SYNTHETIC (card 11604 r2): an = after the fix makes its < inclusive, so not an exclusive bound" clean patched_rows
range_mutant "a partial version compared at its own numbers, not its reach (card 11642 r1)" \
  's/((if (\$n\.c | length) < 3 and (\$op != "<" or \$m\[2\] != null) then (\$n | upto) else \$n end)$/(($n)/' \
  1 "SYNTHETIC (card 11642 r1): a partial upper bound reaches past its own numbers (<= 1 is read as < 2.0.0), so it names a version above the fix and is not cleared" clean patched_rows
range_mutant "a partial version written exactly < compared at its reach (card 11642 r1)" \
  's/ and (\$op != "<" or \$m\[2\] != null) then (\$n | upto)/ then ($n | upto)/' \
  1 "SYNTHETIC (card 11642 r1): a partial bound written exactly < reaches no further than its own numbers, so the fix it names is an exclusive upper bound" RANGE-UNPARSEABLE patched_rows
range_mutant "a span hidden in a tag accepted (card 11642 r1)" \
  's/^\( *\)and (\$n\.tag | split("-")\[1:\] | any(test("^\[0-9\]")) | not)$/\1and true/' \
  1 "SYNTHETIC (card 11642 r1): a tag with a hyphen-joined numeric segment is a span hidden in a tag (>=1.0.0-beta.1 <=3), so not cleared" clean patched_rows
range_mutant "=< canonicalised to an exclusive < (card 11642 r2)" \
  's/gsub("=<"; "<=")/gsub("=<"; "<")/' \
  1 "SYNTHETIC (card 11642 r3): an =< that no version precedes is spelled <= before the scan, so the fix it names is not an exclusive bound" clean patched_rows
range_mutant "whitespace inside an operator kept (card 11642 r2)" \
  's/gsub("(?<=\[<>=\])\\\\s+(?=\[<>=\])"; "") | //' \
  1 "@hono/node-server GHSA-rmxm-3fg6-px4f (card 11604): at its one fix, which the range names only as an exclusive upper bound" RANGE-UNPARSEABLE patched_rows
range_mutant "a trailing = ignored by the partial reach (card 11642 r2)" \
  's/ and (\$op != "<" or \$m\[2\] != null) then/ and $op != "<" then/' \
  1 "SYNTHETIC (card 11642 r2): an = after a partial < makes it inclusive, so it is compared at its reach (1.6.0), above the fix" clean patched_rows
range_mutant "an operator off the five spellings accepted (card 11642 r2)" \
  's/| (\$ops | all(IN(">=", "<=", ">", "<", "=")))$/| true/' \
  1 "SYNTHETIC (card 11642 r2): an operator other than >= <= > < = (here <>, which can mean \"not 1.0\") is not read, so not cleared" clean patched_rows
range_mutant "an operator attached to no version ignored (card 11642 r2)" \
  's/^\( *\)and (\$ops | length) == (.*$/\1and true/' \
  1 "SYNTHETIC (card 11642 r2): an operator attached to no version is not read, so not cleared" clean patched_rows
# card#11642 r3: an = after a version with an operator after it (eq_after_version), removed
# where it is defined (every reader then picks a reading), at each of its two callers on its own,
# and widened to refuse an =< / => that no version precedes.
range_mutant "an = after a version read as part of the next operator (eq_after_version removed, card 11642 r3)" \
  's/^\( *\)test("\[^\\\\s<>=,;|&\]\\\\s\*=\\\\s\*\[<>=\]");$/\1false;/' \
  1 "SYNTHETIC (card 11642 r3): an = between a version and a following < can make the < before it inclusive (<= 1.5.3), so not cleared at the fix" clean patched_rows
range_mutant "the fix check reads an = after a version as part of the next operator (card 11642 r3)" \
  's/^\( *\)and (\$range | eq_after_version | not)$/\1and true/' \
  1 "SYNTHETIC (card 11642 r3): an = between a partial version and a following < can make it <= 1.5, which reaches 1.6.0, so not cleared" clean patched_rows
range_mutant "the range grammar reads an => after a version as >= (card 11642 r3)" \
  's/^\( *\)if (\$range | eq_after_version) then null$/\1if false then null/' \
  1 "SYNTHETIC (card 11642 r3): the range grammar does not read => as >= where an = after a version can make the < before it inclusive (<= 1.5.0), so the range is not read and not cleared at its fix" clean patched_rows
range_mutant "an => that no version precedes refused (card 11642 r3)" \
  's/^\( *\)test("\[^\\\\s<>=,;|&\]\\\\s\*=\\\\s\*\[<>=\]");$/\1test("=\\\\s*[<>]");/' \
  1 "SYNTHETIC (card 11642 r3): an => that no version precedes has one reading (>=), so the range is read and the fix, its exclusive upper bound, is outside it" RANGE-UNPARSEABLE patched_rows
range_mutant "an unordered pair never cleared (the other-core reading removed)" \
  's/ elif \. == \[false\] then "clean"/ elif false then "clean"/' \
  1 "express GHSA-rv95-896h-c2vc (card 11604): an untagged version on a higher core than both bounds, whose tags cannot be ordered" RANGE-UNPARSEABLE patched_rows
range_mutant "a version every reading holds left to the reviewed record (card 11664)" \
  's/ if \. == \[true\] then "AFFECTED"/ if false then "AFFECTED"/' \
  1 "SYNTHETIC (card 11664): both readings of an = after a version (< 1.5.0 >= 1.0.0, <= 1.5.0 > 1.0.0) hold 1.2.0, so its reviewed record (< 1.0.0) does not decide it" clean reviewed_rows
range_mutant "an = after a version given only its first reading (card 11664)" \
  's/^\( *\)+ \[ "\\(\$m\.p)\\(\$o | sub(.*$/\1+ []/' \
  1 "SYNTHETIC (card 11664): the readings disagree at 1.0.0 (>= 1.0.0 holds it, > 1.0.0 does not), so its reviewed record (< 1.0.0) decides it" AFFECTED reviewed_rows
range_mutant "an = after a version given only its second reading (card 11664)" \
  's/^\( *\)| \[ "\\(\$m\.p)\\(\$o)\\(\$m\.s).*$/\1| []/' \
  1 "SYNTHETIC (card 11664): the readings disagree at 1.5.0 (< 1.5.0 excludes it, <= 1.5.0 holds it), so its reviewed record (< 1.0.0) decides it" AFFECTED reviewed_rows
range_mutant "each reading of an = after a version split again (card 11664 r2 review)" \
  's/)" \]$/)" | readings[] ]/' \
  2 "SYNTHETIC (card 11664 r2 review): an = after every version, many times over, is not read, and their readings are not multiplied out, so the row returns at once" TIMEOUT
range_mutant "each reading of an = after a version split again, decided by its readings (card 11664 r2 review)" \
  's/)" \]$/)" | readings[] ]/' \
  2 "SYNTHETIC (card 11664 r2 review): every reading of text with an = after a version in each alternative holds 1.2.0, but text with more than one such = is not decided by its readings, so its reviewed record (< 1.0.0) decides it" AFFECTED reviewed_rows
range_mutant "an unordered pair read as not holding a tagged version on a higher core" \
  's/(if (\$ver\.pre | not) and vcmp(/(if vcmp(/' \
  1 "SYNTHETIC (card 11604): a tagged version on a higher core is not decided (the rule reads only an untagged one), and the text names a version that cannot be compared with the fix" clean patched_rows
range_mutant "an unordered pair read as not holding any untagged version" \
  's/ and vcmp(\$ver; \.hi\.b | core) != 0 then false/ then false/' \
  1 "@vue/shared GHSA-4vq7-jqv7-j374 (card 13874): an untagged version on the core of both bounds, whose tags cannot be ordered, is not decided" clean
range_mutant "an unordered pair not cleared for an untagged version on a lower core (card 13874)" \
  's/ and vcmp(\$ver; \.hi\.b | core) != 0 then false/ and vcmp($ver; .hi.b | core) == 1 then false/' \
  1 "@vue/shared GHSA-4vq7-jqv7-j374 (card 13874): an untagged version on a lower core than both bounds, whose tags cannot be ordered" RANGE-UNPARSEABLE
# THE REVIEWED GLOBAL RECORD (card#11106, PM ruling 2026-10-06), each guard removed on its own
# against a §G row. A failed lookup and a record that was never looked up have their own branch
# only for the reason they print: with either branch removed, the record-identity guard below
# still refuses the entry (it carries no matching ghsa_id), so no row can flip on them, and the
# reason legs after the §G table assert the printed reason instead.
range_mutant "an entry the reviewed record leaves unread read as clean (the fail-closed select)" \
  's/^\( *\)| select(\$rv\.hit != false)$/\1| select($rv.hit == true)/' \
  1 "SYNTHETIC: a lookup that failed stays unread" clean reviewed_rows
range_mutant "a global record that is not reviewed used" \
  's/elif \$rec\.type != "reviewed" then/elif false then/' \
  1 "SYNTHETIC: a global record that is not reviewed is not used" clean reviewed_rows
range_mutant "a withdrawn reviewed record used" \
  's/elif \$rec\.withdrawn_at != null then/elif false then/' \
  1 "SYNTHETIC: a withdrawn reviewed record is not used to decide the range; the entry is a notice" clean reviewed_rows
range_mutant "a record naming another advisory used" \
  's/elif \$rec\.ghsa_id != \$id then/elif false then/' \
  1 "SYNTHETIC: a record naming another advisory is not used" clean reviewed_rows
range_mutant "a reviewed record with no range for the package read as clean" \
  's/| if (\$h | length) == 0 then {hit: null/| if false then {hit: null/' \
  1 "SYNTHETIC: a reviewed record with no range for this package is not used" clean reviewed_rows
range_mutant "a reviewed range that is not read counted as not holding" \
  's/(\$h | map(if \. == "RANGE-UNPARSEABLE" then null else \. end) | any3)/($h | map(. == true) | any3)/' \
  1 "SYNTHETIC: a reviewed record with one range not read and none holding stays unread" clean reviewed_rows
range_mutant "the ranges of every package in the reviewed record read for this one" \
  's/(\$rec\.vulnerabilities \/\/ \[\])\[\] | is_eco | select(same_name) | in_range/($rec.vulnerabilities \/\/ [])[] | in_range/' \
  1 "SYNTHETIC: a range of another package in the record does not hold for this one" AFFECTED reviewed_rows
range_mutant "the entries of a reviewed record read with the list reading of the package field" \
  's/(\$rec\.vulnerabilities \/\/ \[\])\[\] | is_eco | select(same_name) | in_range/($rec.vulnerabilities \/\/ [])[] | is_pkg | in_range/' \
  1 "SYNTHETIC (card 13225): an entry of the reviewed record that names the package with a trailing slash does not decide it" clean reviewed_rows

# keyed on the EXECUTABLE comparison, and required to hit exactly ONE site — a mutation that
# rewrote several conditions would red for a reason that is not the one under test.
n_sites="$(grep -c -- '-lt 1 \]; then' <<< "$BLOCKS")"
MUT_CTRL="$(printf '%s\n' "$BLOCKS" | sed "s/-lt 1 \]; then/-lt 0 ]; then/")"
if [ "$n_sites" -ne 1 ]; then
  fail "the control-probe mutation matched $n_sites sites, not 1 — it no longer isolates the empty-control check"
elif [ "$MUT_CTRL" = "$BLOCKS" ]; then
  fail "control-probe mutation changed nothing — the SOURCE2-CONTROL-EMPTY leg is uncontrolled"
elif ! bash -n <(printf 'set -euo pipefail\n%s\n' "$MUT_CTRL") 2>/dev/null; then
  fail "control-probe mutant does not parse — its verdict would prove nothing"
else
  out="$(run_audit "$CLEAN" "$(seam "$OSV_CLEAN" "$ADV_EMPTY_CONTROL" "$REG_NONE")" "" "$MUT_CTRL")"; rc=$?
  if [ "$rc" -eq 0 ]; then
    ok "mutant control: with the non-empty control requirement removed, an EMPTY advisory source goes GREEN — which is exactly the silent-empty state the probe exists to catch"
  else
    fail "the control-probe mutant should have gone green (rc=$rc): $out"
  fi
fi

# The two exit statuses this audit judges, each check removed on its own: the leg it holds goes GREEN.
exit_mutant() {  # $1=label $2=sed program $3=repo $4=seam prelude
  local out rc
  block_mutant "$1" "$2" 1 || return 0
  out="$(run_audit "$3" "$4" fixture-org/control-repo "$MUT")"; rc=$?
  [ "$rc" -eq 0 ] && ok "mutant control: $1, the run goes GREEN" \
    || fail "mutant '$1' should have gone GREEN (rc=$rc): $out"
}
exit_mutant "the scanner's exit code ignored" 's/^\( *\)0 | 1) ;;$/\1*) ;;/' \
  "$CLEAN" "$(seam "$OSV_FAILED_WITH_RESULTS" "$ADV_FIXTURE" "$REG_NONE")"
exit_mutant "the registry lookup's exit code ignored" \
  's/elif ! repo="\$(registry_repo_lookup \(.*\))"; then/elif ! repo="$(registry_repo_lookup \1 || true)"; then/' \
  "$NPM" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_ONE_DOWN")"
if block_mutant "a workspace directory looked up as a package name" \
     's/if ! \[\[ \$name =~ .* \]\]; then repo=""$/if false; then repo=""/' 1; then
  run_audit "$WORKSPACE" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_ONE_DOWN")" fixture-org/control-repo "$MUT" > /dev/null
  pop_has error_codes SOURCE2-NPM-LOOKUP-FAILED \
    && ok "mutant control: with workspace directories looked up, a repository with workspaces goes RED" \
    || fail "with workspace directories looked up the workspace leg should red, got '$(pop error_codes)'"
fi

# The reviewed-record lookup in the caller (card#11106), each guard removed on its own: the
# end-to-end leg it holds must change verdict. block_mutant is called bare, never inside $( ),
# so its `fail` counts.
if block_mutant "the second match, with the reviewed records handed in, dropped" \
     's/ --slurpfile reviewed "\$WORK\/reviewed\.json"//' 1; then
  rev_check "$LARAVEL_AT_FIX" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE")" GREEN "" "$MUT" \
    && fail "with the reviewed records never handed to the matcher, laravel v13.30.1 still went GREEN — that leg is not held by the lookup: $REV_OUT" \
    || ok "mutant control: with the reviewed records never handed to the matcher, laravel v13.30.1 goes RED — its GREEN is the lookup's"
fi
if block_mutant "an unread range never flagged for a lookup" \
     's/lookup: (\$id != "" and (\$reviewed | has(\$id) | not))}/lookup: false}/' 1; then
  rev_check "$LARAVEL_AT_FIX" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE")" GREEN "" "$MUT" \
    && fail "with no unread range flagged for a lookup, laravel v13.30.1 still went GREEN: $REV_OUT" \
    || ok "mutant control: with no unread range flagged for a lookup, laravel v13.30.1 goes RED (unread, as before the reviewed record)"
fi
if block_mutant "an ID that is not GHSA-shaped sent to the seam" \
     's/if ! \[\[ \$id =~ ^GHSA-\[a-z0-9\]{4}-\[a-z0-9\]{4}-\[a-z0-9\]{4}\$ \]\]; then/if false; then/' 1; then
  rev_check "$LARAVEL_AT_FIX" "$(seam "$OSV_CLEAN" "$ADV_BADGHSA" "$REG_NONE" "$REV_LOGGED")" SOURCE2-RANGE-UNPARSEABLE "" "$MUT"
  grep -q 'GHSA-78fx-h6xr-vch4?' "$TMP/rev_calls" \
    && ok "mutant control: with the GHSA-shape check removed, the seam IS called with 'GHSA-78fx-h6xr-vch4?per_page=1' — the leg above sees the call it forbids" \
    || fail "with the GHSA-shape check removed the seam should have been called with the bad ID (calls: '$(tr '\n' ' ' < "$TMP/rev_calls")')"
fi
if block_mutant "the exit status of the lookup ignored" \
     's/if ! reviewed_advisory_fetch "\$id" > "\$rec\.part" 2> "\$WORK\/rev\.err" < \/dev\/null; then/if ! { reviewed_advisory_fetch "$id" > "$rec.part" 2> "$WORK\/rev.err" < \/dev\/null || true; }; then/' 1; then
  rev_check "$LARAVEL_AT_FIX" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE" "$REV_FAIL_WITH_RECORD")" GREEN "" "$MUT" \
    && ok "mutant control: with the exit status ignored, a lookup that printed a record and exited non-zero goes GREEN — the leg above is held by the status check" \
    || fail "with the exit status ignored the record-then-fail lookup should have gone GREEN: $REV_OUT"
fi
if block_mutant "a lookup payload that is not a JSON object passed to the matcher" \
     's/elif ! jq -e .type == "object". "\$rec\.part" >\/dev\/null 2>&1; then/elif false; then/' 1; then
  rev_check "$LARAVEL_AT_FIX" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE" "$REV_NOT_OBJECT")" SOURCE2-RANGE-UNPARSEABLE 'a payload that is not a JSON object' "$MUT" \
    && fail "with the object check removed, the non-object payload leg still passed: $REV_OUT" \
    || ok "mutant control: with the object check removed, a non-object payload is no longer named as one (codes: $(pop error_codes))"
fi
if block_mutant "the lookup seam handed the list of IDs still to look up on stdin" \
     's/reviewed_advisory_fetch "\$id" > "\$rec\.part" 2> "\$WORK\/rev\.err" < \/dev\/null;/reviewed_advisory_fetch "$id" > "$rec.part" 2> "$WORK\/rev.err";/' 1; then
  rev_check "$LARAVEL_AT_FIX" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE" "$REV_SLURP")" GREEN "" "$MUT" \
    && fail "with the seam's stdin not redirected, a stdin-reading seam still left every lookup in place: $REV_OUT" \
    || ok "mutant control: with the seam's stdin not redirected, a stdin-reading seam eats the IDs still to look up and the run reds"
fi

# THE ACCEPTANCE INPUT (card#11434), each guard removed or weakened on its own: the §A leg it holds
# must change verdict. The reviewer, date and expiry guards each turn their leg GREEN; the version
# guard turns the 1.15.13 leg GREEN; the versions refusal and the inclusive expiry day each turn their
# leg's verdict away from the one it asserts; the scope guard, which lets an acceptance touch only a
# RANGE-UNPARSEABLE entry, turns a FINDING into an acceptance.
if block_mutant "an acceptance entry with no reviewer accepted" \
     's/then "no reviewer" else empty end/then empty else empty end/' 1; then
  rev_check "$FR_NOREV" "$FR_SEAM" GREEN "" "$MUT" \
    && ok "mutant control: with the reviewer check removed, the entry with no reviewer accepts and the run goes GREEN — the refusal leg is held by that check" \
    || fail "with the reviewer check removed the no-reviewer leg should have gone GREEN: $REV_OUT"
fi
if block_mutant "an acceptance entry with no date accepted" \
     's/(if (\$e\.date | day) then empty/(if true then empty/' 1; then
  rev_check "$FR_NODATE" "$FR_SEAM" GREEN "" "$MUT" \
    && ok "mutant control: with the date check removed, the entry with no date accepts and the run goes GREEN — the refusal leg is held by that check" \
    || fail "with the date check removed the no-date leg should have gone GREEN: $REV_OUT"
fi
if block_mutant "an expired acceptance entry still accepting" \
     's/elif \$e\.expires != null and \$e\.expires < \$today then "expired"/elif false then "expired"/' 1; then
  rev_check "$FR_EXP" "$FR_SEAM" GREEN "" "$MUT" \
    && ok "mutant control: with the expiry check removed, the expired entry accepts and the run goes GREEN — the expiry leg is held by that check" \
    || fail "with the expiry check removed the expired leg should have gone GREEN: $REV_OUT"
fi
if block_mutant "an acceptance applied to a finding" \
     's/| if \.verdict == "RANGE-UNPARSEABLE" and (\$m | length) > 0/| if (.verdict == "RANGE-UNPARSEABLE" or .verdict == "AFFECTED") and ($m | length) > 0/' 1; then
  out="$(run_audit "$FR_READ" "$FR_SEAM" "" "$MUT")"
  if ! has "$out" 'SOURCE2 follow-redirects@1.15.0 GHSA-r4q5-vmmm-2653' && pop_has accepted GHSA-r4q5-vmmm-2653; then
    ok "mutant control: with the acceptance scope widened to findings, GHSA-r4q5-vmmm-2653 at 1.15.0 is accepted instead of found — the read-range leg is held by the scope guard"
  else
    fail "with the acceptance scope widened, the finding on GHSA-r4q5-vmmm-2653 should have become an acceptance (accepted='$(pop accepted)'): $out"
  fi
fi
if block_mutant "an acceptance applied to a finding (the bare-version leg)" \
     's/| if \.verdict == "RANGE-UNPARSEABLE" and (\$m | length) > 0/| if (.verdict == "RANGE-UNPARSEABLE" or .verdict == "AFFECTED") and ($m | length) > 0/' 1; then
  out="$(run_audit "$FR_BARE" "$FR_SEAM" "" "$MUT")"
  if ! has "$out" 'SOURCE2 follow-redirects@1.16.0 GHSA-8r9p-f939-6h3c' && pop_has accepted GHSA-8r9p-f939-6h3c; then
    ok "mutant control: with the acceptance scope widened to findings, the bare-version finding at 1.16.0 is accepted instead of found — the bare-version leg is held by the scope guard"
  else
    fail "with the acceptance scope widened, the bare-version finding at 1.16.0 should have become an acceptance (accepted='$(pop accepted)'): $out"
  fi
fi
if block_mutant "an acceptance applied at a version it does not list" \
     's/ | select(any(\.versions\[\]; \. == \$version))\]/]/' 1; then
  rev_check "$FR_VULN" "$FR_SEAM" GREEN "" "$MUT" \
    && pop_has accepted GHSA-8r9p-f939-6h3c \
    && ok "mutant control: with the version check removed, entries listing 1.15.12 accept the advisories at the unlisted 1.15.13 and the run goes GREEN — the out-of-list leg is held by that check" \
    || fail "with the version check removed the 1.15.13 leg should have gone GREEN (accepted='$(pop accepted)'): $REV_OUT"
fi
if block_mutant "an acceptance entry with no versions not refused" \
     's/then empty else "versions \\(\$e\.versions | tojson) is not a non-empty list of versions" end),/then empty else empty end),/' 1; then
  rev_check "$FR_NOVER" "$FR_SEAM" ACCEPT-ENTRY-REFUSED 'is not a non-empty list of versions' "$MUT" \
    && fail "with the versions refusal removed, the entry with no versions was still refused: $REV_OUT" \
    || ok "mutant control: with the versions refusal removed, the entry with no versions is no longer refused (codes: $(pop error_codes)) — the missing-field leg is held by that check"
fi
if block_mutant "an acceptance entry refused on its expiry day" \
     's/elif \$e\.expires != null and \$e\.expires < \$today then "expired"/elif $e.expires != null and $e.expires <= $today then "expired"/' 1; then
  rev_check "$FR_TODAY" "$FR_SEAM" GREEN "" "$MUT" \
    && fail "with the expiry read as exclusive (<=), the entry expiring today still accepted — the expiry-day leg is not held by the < comparison: $REV_OUT" \
    || ok "mutant control: with the expiry read as exclusive (<=), the entry expiring today stops accepting and the run reds — the expiry-day leg is held by the < comparison"
fi
# ONE LINE PER RECORD (card#11434 r1): `oneline` removed from each site on its own, the forging leg
# that site's output feeds must red.
if block_mutant "the notice records not made one line" \
     's/| map(oneline) | join("\\t")/| join("\\t")/' 1; then
  rev_check "$FR_FORGE" "$FR_SEAM" GREEN "" "$MUT"
  pop_has accepted GHSA-ffff-ffff-ffff \
    && ok "mutant control: with the notice records not made one line, the multi-line reason forges GHSA-ffff-ffff-ffff into accepted ('$(pop accepted)')" \
    || fail "with the notice records not made one line the reason should have forged an ID into accepted (accepted='$(pop accepted)'): $REV_OUT"
fi
if block_mutant "the acceptance lines of the population statement not made one line" \
     's/ else "    refused entry \\(\.n) (\\(\.advisory)): \\(\.why | join("; "))" end) | oneline/ else "    refused entry \\(.n) (\\(.advisory)): \\(.why | join("; "))" end)/' 1; then
  rev_check "$FR_FORGE" "$FR_SEAM" GREEN "" "$MUT"
  has "$REV_OUT" $'\n    accepted GHSA-ffff' \
    && ok "mutant control: with the statement's acceptance lines not made one line, the multi-line reason forges an 'accepted GHSA-ffff-ffff-ffff' line into the statement" \
    || fail "with the statement's acceptance lines not made one line the reason should have forged a statement line: $REV_OUT"
fi
if block_mutant "the SOURCE2-RANGE-UNPARSEABLE detail not made one line" \
     's/ else "" end)"\] | join("; ") | oneline/ else "" end)"] | join("; ")/' 1; then
  rev_check "$FR_RANGE_RED" "$FR_RANGE_SEAM" SOURCE2-RANGE-UNPARSEABLE "" "$MUT"
  has "$REV_OUT" $'\n  FORGED-LINE' \
    && ok "mutant control: with the SOURCE2-RANGE-UNPARSEABLE detail not made one line, the multi-line upstream range forges a '  FORGED-LINE' line into the error output" \
    || fail "with the SOURCE2-RANGE-UNPARSEABLE detail not made one line the range should have forged a line: $REV_OUT"
fi

# ══ §R THE REPORTING JOB — a green over nothing must be unreachable from the caller ══════
run_report() {  # $1=needs.audit.result  $2=population
  AUDIT_RESULT="$1" AUDIT_POPULATION="$2" bash -c "set -euo pipefail
$REPORT_BLOCK" 2>&1
}
GOOD='{"ref":"main","status":"audited","manifests":2,"packages":106,"resolved":106,"unresolved":0,"advisory_repos":98,"findings":0,"errors":0}'
out="$(run_report success "$GOOD")"; rc=$?
[ "$rc" -eq 0 ] && ok "reporting job: a real population over a successful matrix passes" \
  || fail "reporting job rejected a valid population (rc=$rc): $out"
# `|` separates the fields, NOT a tab: tab is an IFS *whitespace* character, so `read` folds
# two adjacent tabs into one delimiter and the empty-population row silently became a
# differently-shaped row that the loop skipped. The row count below is what would catch it now.
# The last field is the text that names the rule that fired; empty means any refusal.
report_cases=0
while IFS='|' read -r result population label rule; do
  [ -n "$result" ] || continue
  [ -n "$label" ] || { fail "malformed reporting-job case row: '$result|$population'"; continue; }
  report_cases=$((report_cases + 1))
  out="$(run_report "$result" "$population")"; rc=$?
  if [ "$rc" -ne 0 ] && has "$out" 'REPORT: RED' && has "$out" "$rule"; then
    ok "reporting job: $label → RED"
  else
    fail "reporting job did not refuse $label${rule:+, naming '$rule'} (rc=$rc): $out"
  fi
done <<CASES
success||a WITHHELD population
success|not json|an UNPARSEABLE population
success|{"status":"audited","manifests":0,"packages":0,"errors":0}|a population over ZERO lockfiles
success|{"status":"audited","manifests":2,"packages":0,"errors":0}|a population that does not say which lockfiles source 2 supports, with ZERO packages|source-2-supported lockfiles: unstated
success|{"status":"audited","manifests":2,"packages":0,"errors":0,"supported_manifests":["composer.lock"],"unsupported_manifests":["packages.lock.json"]}|a population with a supported lockfile but ZERO packages|source-2-supported lockfiles: 1
success|{"status":"audited","manifests":2,"packages":0,"errors":0,"supported_manifests":[],"unsupported_manifests":[]}|a population naming NO lockfile of either kind|names no lockfile
success|{"status":"error","manifests":2,"packages":9,"errors":1}|a population whose sources errored
success|{"status":"audited","manifests":2,"packages":9,"errors":2}|a population reporting source errors
failure|$GOOD|a matrix leg that did not succeed
cancelled|$GOOD|a CANCELLED matrix
CASES
[ "$report_cases" -eq 10 ] \
  && ok "reporting-job table: all 10 rejection cases ran (a row the reader folds away is a leg nobody runs)" \
  || fail "reporting-job table ran $report_cases of 10 cases — rows are being dropped by the reader"
# A repo with no lockfile source 2 supports is not red for its zero packages: the population is the
# one the shipped callee exports over such a repo.
UNSUP_ONLY="$(mkrepo unsuponly composer.lock.clean:packages.lock.json)"
out="$(AUDIT_LOCKFILE_NAMES=packages.lock.json run_audit "$UNSUP_ONLY" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE")")"; rc=$?
population="$(sed -n 's/^population=//p' "$TMP/gh_output")"
if [ "$rc" -eq 0 ] && jq -e '.packages == 0 and .supported_manifests == [] and .unsupported_manifests == ["packages.lock.json"]' <<< "$population" >/dev/null; then
  out="$(run_report success "$population")"; rc=$?
  [ "$rc" -eq 0 ] && ok "reporting job: a repo whose only lockfile source 2 does not support passes, over the callee's own population" \
    || fail "reporting job refused a repo whose only lockfile source 2 does not support (rc=$rc): $out"
else
  fail "the callee over a repo whose only lockfile is unsupported should pass and export it (rc=$rc, population '$population'): $out"
fi

# ══ §X THE CLASS GUARD — no leg above printed an error it failed to RECORD ═══════════════
# This is the property blocker-1 violated, asserted over EVERY leg this suite ran rather than
# over the two legs that happened to name it. It is shape-independent: it does not care which
# function raised the error or whether a subshell ate it, only that the log and the exported
# counter agree.
if [ -s "$TMP/swallowed" ]; then
  fail "a run PRINTED an AUDIT-ERROR that its exported population did NOT record — an error raised in a subshell, or a counter that never moved: $(tr '\n' '; ' < "$TMP/swallowed")"
else
  ok "class guard: every leg that printed an AUDIT-ERROR also EXPORTED it (no error was recorded into a subshell and discarded)"
fi

# …and the guard must be able to SEE that state, or the green above means only that nothing
# tried. The mutant RE-MINTS blocker 1 in its purest form: err() still prints, and no longer
# counts. A detector that cannot fail here would be a decoration.
n_inc="$(grep -c -- 'AUDIT_ERRORS=\$((AUDIT_ERRORS + 1))' <<< "$BLOCKS")"
MUT_SWALLOW="$(printf '%s\n' "$BLOCKS" | sed 's/^  AUDIT_ERRORS=\$((AUDIT_ERRORS + 1))$/  :/')"
if [ "$n_inc" -ne 1 ]; then
  fail "the swallow mutation matched $n_inc counter increments, not 1 — it no longer isolates err()'s recording step"
elif [ "$MUT_SWALLOW" = "$BLOCKS" ]; then
  fail "swallow mutation changed nothing — the class guard above is uncontrolled"
elif ! bash -n <(printf 'set -euo pipefail\n%s\n' "$MUT_SWALLOW") 2>/dev/null; then
  fail "swallow mutant does not parse — its verdict would prove nothing"
else
  : > "$TMP/swallowed"
  out="$(run_audit "$AFFECTED" "$(seam "$OSV_CLEAN" "$ADV_FAIL_DEP" "$REG_NONE")" \
          fixture-org/control-repo "$MUT_SWALLOW")"; rc=$?
  if [ -s "$TMP/swallowed" ] && [ "$rc" -eq 0 ]; then
    ok "mutant control: with err()'s counter increment removed, a failed advisory read exits 0 with VERDICT GREEN and the class guard CATCHES it — the guard binds the shipped err(), not the fixture"
  else
    fail "the swallow mutant should have produced a swallowed error the guard catches (rc=$rc, swallowed='$(cat "$TMP/swallowed")'): $out"
  fi
  : > "$TMP/swallowed"
fi

finish
