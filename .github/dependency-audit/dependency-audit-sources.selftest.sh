#!/usr/bin/env bash
# dependency-audit-sources.selftest.sh — proves source 3 of the dependency audit, Packagist's
# advisory API, sees what source 2 cannot: an advisory published on the project a split Composer
# package is copied from, while the split repository the lockfile names carries none
# (web-auth/webauthn-lib, symfony/mailer). Each leg runs the SHIPPED callee's blocks, extracted by
# `dependency-selftest-lib.sh`, with the network seams replaced by fixture readers: zero network.
# Every guard a leg holds has a mutant that removes it and must change the leg's verdict.
#
# Usage: bash dependency-audit-sources.selftest.sh [--workflows <dir>]
set -uo pipefail

SUITE=dependency-audit-sources
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
. "$HERE/dependency-selftest-lib.sh" || { echo "FAIL: dependency-selftest-lib.sh is not beside this selftest, so no leg ran"; exit 1; }
check_workflows_input dependency-audit.yml

pop_has() { jq -e --arg k "$1" --arg v "$2" '(.[$k] // []) | index($v) != null' \
              <<< "$(sed -n 's/^population=//p' "$TMP/gh_output")" >/dev/null 2>&1; }
aff() { sed -n 's/^affected=//p' "$TMP/gh_output"; }
calls() { cat "$TMP/pks_calls" 2>/dev/null; }
s3() { : > "$TMP/pks_calls"; seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_NONE" "" "${1:-$PKS_FIXTURE}"; }
# lock_repo <dir> <name>@<version>... -> a repo whose composer.lock pins each package, with no
# source repository, so source 2 counts it unresolved and only source 3 judges it.
lock_repo() {
  local d="$TMP/$1"; shift; mkdir -p "$d"
  printf '%s\n' "$@" | jq -Rn '{packages: [inputs | capture("^(?<name>.+)@(?<version>[^@]*)$")
                                  | . + {dist: {type: "zip", url: "https://example.invalid/p.zip"}}],
                                "packages-dev": []}' > "$d/composer.lock"
  printf '%s' "$d"
}
mutant_run() {  # $1=label $2=sed program $3=sites $4=repo $5=prelude -> 0 when the mutant ran; output in MOUT
  block_mutant "$1" "$2" "$3" || return 1
  MOUT="$(run_audit "$4" "$5" "" "$MUT")"; MRC=$?
}
FIDO_LIB_IDS="GHSA-rxc4-cg58-jrpw GHSA-8gvp-8vj9-p3q7 GHSA-p8cj-mmjr-5c2m GHSA-c9p6-r72h-rp3x GHSA-2jv3-c2vg-rhc4 GHSA-p653-gg6c-rrjw"
MAILER_IDS="PKSA-vqxj-j8fm-1q3k PKSA-9r8k-3vgs-8f3v"

AFFECTED="$(mkrepo packagist-affected composer.lock.packagist-affected:composer.lock)"
CLEAN="$(mkrepo packagist-clean composer.lock.packagist-clean:composer.lock)"

# ══ §1 THE SPLIT PACKAGES — their own repositories list nothing, Packagist lists the advisories ══
out="$(run_audit "$AFFECTED" "$(s3)")"; rc=$?
missing=""
for id in $FIDO_LIB_IDS; do has "$out" "SOURCE3 web-auth/webauthn-lib@5.3.8 $id " || missing="$missing $id"; done
for id in $MAILER_IDS; do has "$out" "SOURCE3 symfony/mailer@v7.4.20 $id " || missing="$missing $id"; done
if [ "$rc" -ne 0 ] && [ -z "$missing" ] && [ "$(pop findings)" = "8" ] && [ "$(pop errors)" = "0" ] \
   && ! has "$out" 'SOURCE2 '; then
  ok "webauthn-lib 5.3.8 and symfony/mailer v7.4.20 → RED on the six webauthn and two mailer advisories by name, from source 3 alone (findings=8, errors=0)"
else
  fail "the split packages should red on source 3's eight advisories, none from source 2 (rc=$rc, findings='$(pop findings)', errors='$(pop errors)', missing:$missing): $out"
fi
jq -e 'length == 8 and all(.[]; .source == "3" and .repo == "" and (.aliases | length == 1)
                         and (.aliases[0] | test("^PKSA-")))
       and any(.[]; .ghsa == "GHSA-rxc4-cg58-jrpw" and .aliases == ["PKSA-mstn-ywch-n48d"])' <<< "$(aff)" >/dev/null 2>&1 \
  && ok "…and affected exports eight source-3 rows, each with no repo and its Packagist id as its one alias" \
  || fail "affected should carry eight source-3 rows with their Packagist aliases, got '$(aff)'"
has "$out" "BLIND TO: the 1 package(s) not in Packagist's answer (not hosted, or omitted by it): vendor/private-package" \
  && ! has "$out" 'omitted by it): psr/log' \
  && has "$out" "(3) Packagist's advisories for the 4 locked Composer package name(s)" \
  && has "$out" 'BLIND TO: an advisory published on another repository than the one resolved for the package' \
  && ok "…and the statement names what each source cannot see: the split blind spot of source 2, and the one package not in Packagist's answer (psr/log, listed with no advisory, is not counted)" \
  || fail "the population statement should name source 2's split blind spot and the one unlisted package: $out"
if mutant_run "standing: source 3 not run" 's/then run_source3; fi$/then :; fi/' 1 "$AFFECTED" "$(s3)" \
   && [ "$MRC" -eq 0 ] && has "$MOUT" 'VERDICT: GREEN'; then
  ok "control: without source 3 the same lockfile is GREEN, which is the audit before this source"
else
  fail "control: removing run_source3 should give GREEN on the split packages (rc=${MRC:-?}): ${MOUT:-}"
fi
out="$(run_audit "$CLEAN" "$(s3)")"; rc=$?
[ "$rc" -eq 0 ] && has "$out" 'VERDICT: GREEN' && [ "$(pop findings)" = "0" ] \
  && ok "the same lockfile at webauthn-lib 5.3.13 and symfony/mailer v7.4.24 → GREEN: the check distinguishes" \
  || fail "the fixed versions should be GREEN (rc=$rc): $out"

# ══ §2 FAIL CLOSED — an unreadable Packagist is RED, by name ═════════════════════════════
red3() {  # $1=label $2=repo $3=prelude $4=code -> 0 when RED with the code recorded
  local out rc
  out="$(run_audit "$2" "$3")"; rc=$?
  if [ "$rc" -ne 0 ] && [ "$(pop status)" = "error" ] && pop_has error_codes "$4"; then
    ok "$1 → RED, AUDIT-ERROR[$4] recorded, status error"; return 0
  fi
  fail "$1 should red with $4 recorded (rc=$rc, codes='$(pop error_codes)'): $out"; return 1
}
answer() { printf '%s' "$2" > "$TMP/pks-$1.json"; pks_from "$TMP/pks-$1.json"; }
PKS_DOWN='echo "curl: (6) Could not resolve host: packagist.org" >&2; return 6;'
red3 "packagist.org cannot be reached" "$CLEAN" "$(s3 "$PKS_DOWN")" SOURCE3-FETCH-FAILED
has "$(cat "$TMP/audit_out")" "(3) Packagist's advisories: NOT READ this run (its read failed, see ERRORS)" \
  && ok "…and the statement says source 3 was not read" \
  || fail "a failed Packagist read must be named in the statement: $(cat "$TMP/audit_out")"
if mutant_run "fetch failure returns quietly" 's/^\( *\)err SOURCE3-FETCH-FAILED .*/\1:/' 1 "$CLEAN" "$(s3 "$PKS_DOWN")" \
   && [ "$MRC" -eq 0 ]; then
  ok "control: a fetch failure that is not recorded reads GREEN, so the leg above holds the err"
else fail "control: removing the SOURCE3-FETCH-FAILED err should turn the leg GREEN (rc=${MRC:-?})"; fi
PKS_ERRBODY='printf %s "{\"status\":\"error\",\"message\":\"Missing array of package names\"}";'
PKS_NOTJSON='printf %s "<html>Bad gateway</html>";'
PKS_NULLRANGE="$(answer nullrange "$(jq -c '.advisories["web-auth/webauthn-lib"][0].affectedVersions = null' "$FIX/packagist/advisories.json")")"
red3 "Packagist answers an error object" "$CLEAN" "$(s3 "$PKS_ERRBODY")" SOURCE3-UNPARSEABLE
red3 "Packagist answers something that is not JSON" "$CLEAN" "$(s3 "$PKS_NOTJSON")" SOURCE3-UNPARSEABLE
# An answer that holds no JSON value adds nothing to the slurp, so only a check on the requests
# made can see it. Each answer is counted at its request; the adapter's total over all requests is
# a second check, and only the first sees one request's extra value covering another's empty one.
PKS_EMPTY='return 0;'
PKS_BLANK='printf "  \n";'
PKS_EMPTY2='[ "$(grep -c . "'"$TMP"'/pks_calls")" -eq 1 ] && { printf "%s\n" "$*" >> "'"$TMP"'/pks_calls"; return 0; }; '"$PKS_FIXTURE"
PKS_TWO_THEN_BLANK='if [ "$(grep -c . "'"$TMP"'/pks_calls")" -eq 1 ]; then printf "%s\n" "$*" >> "'"$TMP"'/pks_calls"; printf "\n"; return 0; fi; { '"$PKS_FIXTURE"' } | jq -c ". , .";'
BIG2_NAMES=(web-auth/webauthn-lib@5.3.8)
for i in $(seq -w 1 300); do BIG2_NAMES+=("fixture-vendor/pkg-$i@1.0.0"); done
BIG2="$(lock_repo big2 "${BIG2_NAMES[@]}")"
M_EMPTYCHECK='s/if \[ "$(jq -s length "$WORK\/pks\/$chunk.json" 2>\/dev\/null)" != 1 \]; then/if false; then/'
M_COUNT='s/| if length != $n then {fault: "unparseable"/| if false then {fault: "unparseable"/'
PER_REQUEST="exited 0 with an answer that is not exactly one JSON value"
webauthn_missed() { [ "$(pop errors)" = "0" ] && ! has "$MOUT" 'SOURCE3 web-auth/webauthn-lib@5.3.8'; }
# $1=label $2=repo $3=prelude $4=request number $5=checks a mutant removes: "both" | "per-request"
answer_leg() {
  red3 "$1" "$2" "$3" SOURCE3-UNPARSEABLE && has "$(cat "$TMP/audit_out")" "(request $4, " \
    && has "$(cat "$TMP/audit_out")" "$PER_REQUEST" \
    && ok "…and the error names request $4" || fail "$1: the error should name request $4: $(cat "$TMP/audit_out")"
  if [ "$5" = both ]; then block_mutant "$1: both checks removed" "${M_EMPTYCHECK};${M_COUNT}" 2 || return 0
  else block_mutant "$1: per-request count removed" "$M_EMPTYCHECK" 1 || return 0; fi
  : > "$TMP/pks_calls"
  MOUT="$(run_audit "$2" "$3" "" "$MUT")"; MRC=$?
  if [ "$2" = "$BIG2" ]; then
    webauthn_missed && ok "control: with $5 check(s) removed, '$1' reads no error and webauthn-lib's advisories, asked in request 2, go unread" \
      || fail "control: with $5 check(s) removed, '$1' should read no error and miss webauthn-lib (errors='$(pop errors)')"
  else
    [ "$(pop errors)" = "0" ] && ok "control: with $5 check(s) removed, '$1' passes with no error (rc=$MRC)" \
      || fail "control: with $5 check(s) removed, '$1' should pass with no error (errors='$(pop errors)')"
  fi
}
MOUT="$(run_audit "$BIG2" "$(s3)")"
has "$MOUT" 'SOURCE3 web-auth/webauthn-lib@5.3.8 GHSA-rxc4-cg58-jrpw ' && [ "$(calls | grep -c .)" = 2 ] \
  && ! has "$(calls | head -1)" 'web-auth/webauthn-lib' \
  && ok "control: on the same 301-package lock with whole answers, webauthn-lib is asked in request 2 and reds, so the legs below can see it missed" \
  || fail "control: the 301-package lock should ask webauthn-lib in request 2 and red on it (calls: $(calls | cut -c1-80))"
answer_leg "Packagist answers 200 with an empty body" "$CLEAN" "$(s3 "$PKS_EMPTY")" 1 both
answer_leg "the second of two requests is answered with an empty body" "$BIG2" "$(s3 "$PKS_EMPTY2")" 2 both
answer_leg "request 1 answers two JSON values and request 2 only whitespace" "$BIG2" "$(s3 "$PKS_TWO_THEN_BLANK")" 1 per-request
red3 "Packagist answers a body of whitespace only" "$CLEAN" "$(s3 "$PKS_BLANK")" SOURCE3-UNPARSEABLE
if mutant_run "whitespace not refused at its request" "$M_EMPTYCHECK" 1 "$CLEAN" "$(s3 "$PKS_BLANK")" \
   && pop_has error_codes SOURCE3-UNPARSEABLE && has "$MOUT" '0 JSON value(s) came back for 1 request(s)'; then
  ok "control: without the per-request count the whitespace answer is still red, by the total count, which names the counts"
else fail "control: removing the per-request count should leave the total-count error: ${MOUT:-}"; fi
PKS_SOURCESOBJ="$(answer sourcesobj "$(jq -c '.advisories["web-auth/webauthn-lib"][0].sources = {}' "$FIX/packagist/advisories.json")")"
red3 "a row whose affectedVersions is null" "$CLEAN" "$(s3 "$PKS_NULLRANGE")" SOURCE3-UNPARSEABLE
red3 "a row whose sources is an object, not a list" "$CLEAN" "$(s3 "$PKS_SOURCESOBJ")" SOURCE3-UNPARSEABLE
# The null range would also fail jq itself, which reads as unparseable too; a sources object would not.
M_SHAPE='s/select(.value | shaped | not)/select(false)/'
if mutant_run "shape check removed" "$M_SHAPE" 1 \
     "$CLEAN" "$(s3 "$PKS_SOURCESOBJ")" && ! pop_has error_codes SOURCE3-UNPARSEABLE; then
  ok "control: without the shape check a row of the wrong shape is read as if it were one"
else fail "control: removing the shape check should drop SOURCE3-UNPARSEABLE from the sources-object leg (codes='$(pop error_codes)')"; fi
PKS_NOCONTROL="$(answer nocontrol "$(jq -c 'del(.advisories["league/commonmark"])' "$FIX/packagist/advisories.json")")"
PKS_EMPTYCONTROL="$(answer emptycontrol "$(jq -c '.advisories["league/commonmark"] = []' "$FIX/packagist/advisories.json")")"
red3 "the control package is absent from the answer" "$CLEAN" "$(s3 "$PKS_NOCONTROL")" SOURCE3-CONTROL-EMPTY
red3 "the control package is listed with no advisory" "$CLEAN" "$(s3 "$PKS_EMPTYCONTROL")" SOURCE3-CONTROL-EMPTY
red3 "Packagist knows none of the names asked (it answers \"advisories\": [])" "$CLEAN" \
  "$(s3 'printf %s "{\"advisories\":[]}";')" SOURCE3-CONTROL-EMPTY
M_CONTROL='s/select((.value.advisories\[$control\] \/\/ \[\]) | length == 0)/select(false)/'
if mutant_run "control check removed" "$M_CONTROL" 1 \
     "$CLEAN" "$(s3 "$PKS_EMPTYCONTROL")" && [ "$MRC" -eq 0 ]; then
  ok "control: without the control check an answer that lists nothing exports GREEN"
else fail "control: removing the control check should turn the empty-control leg GREEN (rc=${MRC:-?})"; fi

# ══ §3 WHO IS ASKED — lower case, every name, nothing for a repo with no Composer package ═══
MIXED="$(mkrepo mixed composer.lock.packagist-affected:composer.lock)"
sed -i 's|"web-auth/webauthn-lib"|"Web-Auth/WebAuthn-Lib"|' "$MIXED/composer.lock"
# Packagist answers a known name asked in another case with an EMPTY list (measured): a false clean.
PKS_CASE="$(answer case "$(jq -c '.advisories["Web-Auth/WebAuthn-Lib"] = []' "$FIX/packagist/advisories.json")")"
out="$(run_audit "$MIXED" "$(s3 "$PKS_CASE")")"; rc=$?
[ "$rc" -ne 0 ] && has "$out" 'SOURCE3 Web-Auth/WebAuthn-Lib@5.3.8 GHSA-rxc4-cg58-jrpw ' && has "$(calls)" 'web-auth/webauthn-lib' \
  && ok "a lockfile name in mixed case is asked in lower case and reds on its advisories" \
  || fail "a mixed-case lockfile name should be asked in lower case and red (rc=$rc, calls='$(calls)'): $out"
if mutant_run "lower-casing removed" 's/print tolower($2)/print $2/' 1 "$MIXED" "$(s3 "$PKS_CASE")" \
   && ! has "$MOUT" 'SOURCE3 Web-Auth/WebAuthn-Lib'; then
  ok "control: asked in its own case, the name gets Packagist's empty list and its advisories are missed"
else fail "control: without lower-casing the mixed-case name should miss its advisories: ${MOUT:-}"; fi
NPMONLY="$(mkrepo npmonly package-lock.json.npm:package-lock.json)"
REG_ALL='printf %s "fixture-org/control-repo";'
: > "$TMP/pks_calls"
out="$(run_audit "$NPMONLY" "$(seam "$OSV_CLEAN" "$ADV_FIXTURE" "$REG_ALL")" fixture-org/control-repo)"; rc=$?
[ "$rc" -eq 0 ] && [ ! -s "$TMP/pks_calls" ] && has "$out" "(3) Packagist's advisories: not asked, no locked Composer package" \
  && ok "a repository with no Composer package makes no Packagist request, and says so" \
  || fail "an npm-only repository must not call Packagist (rc=$rc, calls='$(calls)'): $out"

# Every name in a lockfile larger than one request, the control in every request, and the control's
# own advisories counted once although every request lists them.
BIG_NAMES=(league/commonmark@0.18.0)
for i in $(seq -w 1 300); do BIG_NAMES+=("fixture-vendor/pkg-$i@1.0.0"); done
BIG="$(lock_repo big "${BIG_NAMES[@]}")"
out="$(run_audit "$BIG" "$(s3)")"; rc=$?
asked_names="$(calls | tr ' ' '\n' | grep -v '^league/commonmark$' | sort -u | grep -c . || true)"
n_calls="$(calls | grep -c . || true)"
every_call_has_control="$(calls | awk '$1 != "league/commonmark" { bad = 1 } END { print bad ? "no" : "yes" }')"
if [ "$rc" -ne 0 ] && [ "$n_calls" -ge 2 ] && [ "$asked_names" = "300" ] && [ "$every_call_has_control" = yes ] \
   && [ "$(grep -c 'SOURCE3 league/commonmark@0.18.0' <<< "$out")" = "2" ] && [ "$(pop findings)" = "2" ]; then
  ok "a lockfile of 301 Composer packages: $n_calls requests, every name asked, the control first in each, and the control's two advisories counted once"
else
  fail "the chunked read should ask every name once with the control in each request and count the control's two advisories once (rc=$rc, calls=$n_calls, names=$asked_names, control-in-each=$every_call_has_control, findings='$(pop findings)'): $(head -c 2000 <<< "$out")"
fi
M_DEDUP='s/.value |= (unique_by(.advisoryId) | map(adapt($k)))/.value |= map(adapt($k))/'
if mutant_run "no de-duplication across requests" "$M_DEDUP" 1 "$BIG" "$(s3)" \
   && [ "$(pop findings)" != "2" ]; then
  ok "control: without the de-duplication the control's advisories count once per request (findings=$(pop findings))"
else fail "control: removing unique_by should multiply the control's findings (findings='$(pop findings)')"; fi
if mutant_run "last partial request dropped" 's/for ((i = 0; i < PKS_ASKED; i += per)); do/for ((i = 0; i + per <= PKS_ASKED; i += per)); do/' 1 "$BIG" "$(s3)" \
   && [ "$(calls | tr ' ' '\n' | grep -v '^league/commonmark$' | sort -u | grep -c . || true)" != "300" ]; then
  ok "control: a loop that drops the last partial request leaves names unasked"
else fail "control: dropping the last partial request should leave names unasked"; fi

# ══ §4 THE BLIND-TO COUNT — derived from the names Packagist omitted, never assumed ═══════
TWO="$(lock_repo two-unlisted web-auth/webauthn-lib@5.3.13 vendor/private-a@1.0.0 vendor/private-b@2.0.0 psr/log@3.0.2)"
out="$(run_audit "$TWO" "$(s3)")"; rc=$?
[ "$rc" -eq 0 ] && has "$out" "BLIND TO: the 2 package(s) not in Packagist's answer (not hosted, or omitted by it): vendor/private-a, vendor/private-b" \
  && ok "two packages Packagist omits are counted and named (2), psr/log is not, and neither reds the run" \
  || fail "the statement should count and name the two unlisted packages (rc=$rc): $out"
M_UNLISTED='s/unlisted: ($asked - \[.\[\].advisories | keys\[\]\])}/unlisted: []}/'
if mutant_run "unlisted never computed" "$M_UNLISTED" 1 "$TWO" "$(s3)" \
   && has "$MOUT" "BLIND TO: the 0 package(s) not in Packagist's answer"; then
  ok "control: an unlisted list that is never computed prints 0, which the leg above refuses"
else fail "control: with unlisted fixed at [] the statement should read 0: ${MOUT:-}"; fi

# ══ §5 THE RANGE — Composer's single `|` is OR ═══════════════════════════════════════════
JWT_IDS="GHSA-3prj-6hqw-cm82 GHSA-5739-39v2-5754 GHSA-6vvh-pxr4-25r7 GHSA-jc38-x7x8-2xc8"
jwt_leg() {  # $1=version $2=want: RED | GREEN [$3=blocks]
  local out rc missing="" id
  out="$(run_audit "$(lock_repo "jwt-$1" "web-token/jwt-library@$1")" "$(s3)" "" "${3:-}")"; rc=$?
  for id in $JWT_IDS; do has "$out" "SOURCE3 web-token/jwt-library@$1 $id " || missing="$missing $id"; done
  if [ "$2" = RED ]; then [ "$rc" -ne 0 ] && [ -z "$missing" ] && [ "$(pop findings)" = "4" ] && [ "$(pop errors)" = "0" ]
  else [ "$rc" -eq 0 ] && [ "$(pop findings)" = "0" ] && [ "$(pop errors)" = "0" ]; fi
}
jwt_leg 3.4.9 RED && ok "jwt-library 3.4.9 → RED on four advisories with identical ranges, four ids by name: $JWT_IDS" \
  || fail "jwt-library 3.4.9 should red on $JWT_IDS"
jwt_leg 4.0.5 RED && ok "jwt-library 4.0.5, inside the second '|' alternative → RED" || fail "jwt-library 4.0.5 should red"
jwt_leg 4.0.7 GREEN && ok "jwt-library 4.0.7, between the alternatives → GREEN, errors=0" || fail "jwt-library 4.0.7 should be GREEN"
if block_mutant "the | rewrite removed" 's/vulnerable_version_range: (.affectedVersions | gsub("\\\\s\*\\\\|+\\\\s\*"; " || ")),/vulnerable_version_range: .affectedVersions,/' 1 \
   && ! jwt_leg 4.0.7 GREEN "$MUT"; then
  ok "control: without the rewrite the '|' range is not read, and 4.0.7 is no longer GREEN"
else fail "control: removing the '|' rewrite should change the 4.0.7 verdict"; fi

# ══ §6 IDENTITY — one id per row, by the rule; asserted by name, so a permutation fails ═════
ADAPT="$(printf '%s\n' "$BLOCKS" | sed -n "/^PKSA_ADAPT_JQ='/,/end'\$/p" | sed "1s/^PKSA_ADAPT_JQ='//; \$s/'\$//")"
IDENTITY_WANT="PKSA-qw7k-npv6-3pbk=GHSA-3prj-6hqw-cm82 PKSA-237v-kv6c-dpkr=GHSA-5739-39v2-5754
PKSA-66dc-42nb-26yy=GHSA-6vvh-pxr4-25r7 PKSA-58h1-qnck-61bt=GHSA-jc38-x7x8-2xc8
PKSA-3r5d-mb8f-1qw9=GHSA-5vg9-5847-vvmq PKSA-mdq4-51ck-6kdq=GHSA-5vg9-5847-vvmq
PKSA-z5wt-cmw5-2sq5=GHSA-qjfw-cvjf-f4fm PKSA-58fs-7xtr-x4q5=PKSA-58fs-7xtr-x4q5
PKSA-ckwp-rt7t-c46m=GHSA-4mg9-vhxq-vm7j PKSA-xmwy-rmx5-m7h4=GHSA-r925-mgvr-h9cc
PKSA-p3rx-dfwp-73ny=PKSA-p3rx-dfwp-73ny PKSA-t5xz-td8w-f35v=GHSA-2528-jw5q-ww88"
jq -s '.[0].advisories += .[1].advisories | [.[0]]' "$FIX/packagist/advisories.json" "$FIX/packagist/identity.json" > "$TMP/identity-answer.json"
identity_misses() {  # $1=adapter program -> each "advisoryId=want" pair the program does not give, or the jq error
  local got pair
  got="$(jq -r --arg control league/commonmark --argjson asked '[]' --argjson n 1 "$1"' | .advisories[][] | "\(.aliases[0])=\(.ghsa_id)"' \
           "$TMP/identity-answer.json" 2>&1)" || { printf 'adapter failed: %s' "$got"; return 0; }
  for pair in $IDENTITY_WANT; do has_line "$got" "$pair" || printf '%s ' "$pair"; done
}
miss="$(identity_misses "$ADAPT")"
[ -z "$miss" ] && ok "identity: every frozen row gets its id by name (no-CVE rows by link, CVE rows by GitHub source, else the Packagist id)" \
  || fail "identity: rows not given their id: $miss"
identity_mutant() {  # $1=label $2=sed program
  local m; m="$(printf '%s\n' "$ADAPT" | sed "$2")"
  [ "$m" != "$ADAPT" ] || { fail "identity mutant '$1' changed nothing — it no longer isolates its rule"; return; }
  [ -n "$(identity_misses "$m")" ] && ok "control: identity mutant '$1' gives a wrong id by name ($(identity_misses "$m" | cut -c1-120))" \
    || fail "control: identity mutant '$1' still gives every id — the table does not hold the rule it names"
}
identity_mutant "link before the GitHub source on a CVE row" 's/(if .cve != null then $sg\[0\] else null end) \/\/ $lg\[0\]/$lg[0] \/\/ (if .cve != null then $sg[0] else null end)/'
identity_mutant "the CVE condition dropped" 's/(if .cve != null then $sg\[0\] else null end)/$sg[0]/'
identity_mutant "the advisoryId tier dropped" 's/ \/\/ .advisoryId;/;/'

# ══ §7 ALIASES and the judging helper ═══════════════════════════════════════════════════
SPLIT2="$(mkrepo split2 composer.lock.packagist-affected:composer.lock)"
# SYNTHETIC: one repository advisory on the split repository itself, so source 2 has a row too.
jq -n '[{ghsa_id: "GHSA-synt-h000-0099", severity: "high", withdrawn_at: null,
         vulnerabilities: [{package: {ecosystem: "composer", name: "web-auth/webauthn-lib"},
                            vulnerable_version_range: "< 5.3.13", patched_versions: "5.3.13"}]}]' > "$TMP/webauthn-own.json"
ADV_OWN='case "$1" in web-auth/webauthn-lib) cat "'"$TMP"'/webauthn-own.json";; *) cat "$FIX/advisories/$(printf %s "$1" | tr / @).json";; esac'
out="$(run_audit "$SPLIT2" "$(seam "$OSV_CLEAN" "$ADV_OWN" "$REG_NONE")")"
s2_id="$(jq -r '.[0].ghsa_id' "$TMP/webauthn-own.json")"
jq -e --arg id "$s2_id" 'any(.[]; .source == "2" and .ghsa == $id and .aliases == [])
         and any(.[]; .source == "3" and .aliases == ["PKSA-mstn-ywch-n48d"])' <<< "$(aff)" >/dev/null 2>&1 \
  && ok "a source-2 row exports aliases [] and a source-3 row its Packagist id" \
  || fail "source 2 should export aliases [] and source 3 its PKSA alias: $(aff)"
if block_mutant "aliases dropped from the read-range verdict" 's/^\( *\)ghsa: (\$adv.ghsa_id \/\/ ""), aliases: (\$adv.aliases \/\/ \[\]), /\1ghsa: ($adv.ghsa_id \/\/ ""), /' 1; then
  run_audit "$AFFECTED" "$(s3)" "" "$MUT" > /dev/null
  jq -e 'all(.[]; .aliases | type == "array")' <<< "$(aff)" >/dev/null 2>&1 \
    && fail "control: with aliases dropped from VMATCH_JQ the export still carries them" \
    || ok "control: with aliases dropped from VMATCH_JQ the source-3 rows lose their alias"
fi
# Every kind judge_package hands judge_err has an arm for source 2 and for source 3, or that
# error would be dropped without a word. The one pair exempt cannot be raised: source 3's rows
# carry the name the package was asked under, so VMATCH_JQ never answers NAME-UNPARSEABLE there.
JUDGE="$(extract "$CALLEE" dep-audit-source2)"
JUDGE_UNRAISABLE=" 3:NAME-UNPARSEABLE "
judge_unarmed() {  # $1=block text -> each "source:kind" with no arm
  local kinds k s
  kinds="$(grep -o 'judge_err "$src" [A-Z-]*' <<< "$1" | awk '{print $3}' | sort -u)"
  for k in $kinds; do for s in 2 3; do
    case "$JUDGE_UNRAISABLE" in *" $s:$k "*) continue ;; esac
    has "$1" "    $s:$k) err SOURCE$s-$k " || printf '%s ' "$s:$k"
  done; done
}
[ -n "$(grep -o 'judge_err "$src" [A-Z-]*' <<< "$JUDGE")" ] && [ -z "$(judge_unarmed "$JUDGE")" ] \
  && ok "every kind judge_package raises has an err arm for sources 2 and 3, but for the one pair source 3 cannot raise" \
  || fail "judge_err has no arm for: $(judge_unarmed "$JUDGE")"
[ -n "$(judge_unarmed "$(sed '/    3:UNCOUNTABLE) /d' <<< "$JUDGE")")" ] \
  && ok "control: a missing arm is reported" || fail "control: deleting the 3:UNCOUNTABLE arm was not reported"
# The exemption holds only while adapt builds each source-3 row with the answer's key, the name
# asked, as its package field.
src3_named() { has "$1" 'vulnerabilities: [{package: {ecosystem: "composer", name: $pkg},' && has "$1" 'map(adapt($k))'; }
LIB="$(extract "$CALLEE" dep-audit-lib)"
src3_named "$LIB" \
  && ok "adapt builds each source-3 row with the answer's key as its package field (the name the caller asked and looks up)" \
  || fail "source 3's rows no longer carry the asked name: 3:NAME-UNPARSEABLE can be raised and needs its judge_err arm"
src3_named "$(sed 's/name: \$pkg},/name: .title},/' <<< "$LIB")" \
  && fail "control: a source-3 row built with another name still passes the check" \
  || ok "control: a source-3 row built with another name is reported"

[ -s "$TMP/swallowed" ] && fail "a leg printed AUDIT-ERROR without recording it: $(cat "$TMP/swallowed")"
finish
