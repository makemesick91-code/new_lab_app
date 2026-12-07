#!/usr/bin/env bash
# Deterministic auto-merge guard. Prints one verdict line.
#   auto-merge-guard.sh --pr N --head-sha SHA [--execute]
# GO only when: base branch is the canonical base, head == SHA, mergeStateStatus
# CLEAN, every REQUIRED check present and green, every other check terminal and
# green (or a documented by-design skip), and release-reservation check-merge
# passes.
#
# This is a VOLUNTARY tool, not an enforcement boundary: anyone with write access
# can still merge in the web UI or with a bare `gh pr merge`. Native enforcement
# (branch protection / ruleset) is proposed in
# docs/runbooks/release-reservation-and-merge-guard.md and is an owner decision.
#
# With --execute the whole validate->merge sequence runs under an exclusive
# flock on the reservation state dir (serialises concurrent guarded merges and
# reserve/release), head and base are re-read immediately before the merge, the
# merge is pinned with --match-head-commit, and afterwards the merge commit's
# first parent is compared with the validated base (GitHub cannot pin the base).
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
GH_BIN="${GH_BIN:-gh}"
STATE_DIR="${DMS_RESERVATION_DIR:-$HOME/.local/state/daengtisiams/release-reservations}"
EXPECTED_BASE="${DMS_MERGE_GUARD_BASE:-feature/sprint-26-phase-26-8-stabilization-closure-go-watch-no-go-report}"
verdict_printed=0
# Every exit path prints a verdict line; an unexpected set -e exit (e.g. a failing
# command substitution) is turned into a REFUSE line by this trap.
trap 'rc=$?; if [ "$rc" -ne 0 ] && [ "$verdict_printed" -eq 0 ]; then echo "REFUSE: unexpected failure (rc=$rc)"; fi' EXIT
say() { verdict_printed=1; echo "$@"; }
refuse() { say "REFUSE: $*"; exit 1; }
need_value() { [ "$#" -ge 2 ] || { say "REFUSE: option $1 needs a value"; exit 2; }; }
pr=""; sha=""; execute=0
while [ $# -gt 0 ]; do
  case "$1" in
    --pr) need_value "$@"; pr="$2"; shift 2 ;;
    --head-sha) need_value "$@"; sha="$2"; shift 2 ;;
    --execute) execute=1; shift ;;
    *) say "REFUSE: unknown argument $1"; exit 2 ;;
  esac
done
[[ "$pr" =~ ^[0-9]+$ && "$sha" =~ ^[0-9a-f]{40}$ ]] || { say "REFUSE: --pr N and a full --head-sha are required"; exit 2; }

command -v python3 >/dev/null 2>&1 || { say "REFUSE: python3 is required (fail closed; jq is deliberately not used)"; exit 2; }

# State dir hygiene (L8): never use a symlinked, foreign-owned or group/other-writable dir or lock.
check_state_dir() {
  [ -e "$STATE_DIR" ] || [ -L "$STATE_DIR" ] || return 0
  { [ ! -L "$STATE_DIR" ] && [ -d "$STATE_DIR" ] && [ -O "$STATE_DIR" ]; } || refuse "state dir $STATE_DIR is a symlink or not owned by this user"
  [ $(( 8#$(stat -c %a "$STATE_DIR") & 8#022 )) -eq 0 ] || refuse "state dir $STATE_DIR is group/other-writable"
  if [ -e "$STATE_DIR/.lock" ] || [ -L "$STATE_DIR/.lock" ]; then
    { [ ! -L "$STATE_DIR/.lock" ] && [ -O "$STATE_DIR/.lock" ] && [ $(( 8#$(stat -c %a "$STATE_DIR/.lock") & 8#022 )) -eq 0 ]; } \
      || refuse "lock file $STATE_DIR/.lock is a symlink, foreign-owned or group/other-writable"
  fi
}

if [ "$execute" -eq 1 ]; then
  command -v flock >/dev/null 2>&1 || { say "REFUSE: flock is required for --execute"; exit 2; }
  (umask 077; mkdir -p "$STATE_DIR")
  check_state_dir
  (umask 077; : >>"$STATE_DIR/.lock")
  check_state_dir
  exec 9>>"$STATE_DIR/.lock"
  flock -w "${DMS_MERGE_LOCK_WAIT:-60}" 9 || refuse "another guarded merge or reservation change holds $STATE_DIR/.lock"
fi

# The canonical required checks. Names verified against
# .github/workflows/foundation-evidence-gates.yml; the Pest contract test fails
# if a name drifts. NSF-R011 Critical Test Gate has two mutually exclusive
# runner variants sharing the name: at least one must pass.
REQUIRED="CICD-CTRL Gate Classifier;NSF-R012 Quality Gate;NSF-R011 Critical Test Gate;Phase 3 Android Clinic App Gate;NSF-9 Release Safety & Automated Smoke Gate;NSF-10 Release Evidence Gate"

# GD-1: gh JSON can exceed the kernel's per-string/argv limits (a 36-file merge
# commit did), so JSON is NEVER passed through an environment variable or argv: it
# is piped on stdin (printf is a builtin, no exec limit). py <program> reads stdin.
py() { python3 -I -c "$1"; }
base_sha() { # current tip of the base branch
  local raw
  raw="$("$GH_BIN" api "repos/{owner}/{repo}/git/ref/heads/$1")" || return 1
  printf '%s' "$raw" | py 'import json,sys,re;s=json.load(sys.stdin)["object"]["sha"];assert re.fullmatch(r"[0-9a-f]{40}",s);print(s)'
}

# Required checks must come from this workflow (L3): a same-named job from a
# different workflow does not count; a check without a workflow field is not trusted.
WORKFLOW="${DMS_MERGE_GUARD_WORKFLOW:-Foundation Evidence Gates}"

evaluate() { # reads view+checks, sets $verdict or refuses
  local view checks
  view="$("$GH_BIN" pr view "$pr" --json headRefOid,mergeStateStatus,baseRefName)" || refuse "gh pr view failed"
  checks="$("$GH_BIN" pr checks "$pr" --json name,bucket,state,workflow)" || refuse "gh pr checks failed or checks pending"
  verdict="$(printf '%s\0%s' "$view" "$checks" | SHA="$sha" BASE="$EXPECTED_BASE" REQ="$REQUIRED" WF="$WORKFLOW" python3 -I -c "$EVAL_PY")"
  [ "$verdict" = "OK" ] || refuse "$verdict"
}
EVAL_PY=$(cat <<'PY'
import json, os, sys
try:
    # L2 (68of): exactly two NUL-separated documents, each parsed whole and type-checked,
    # so a view carrying extra documents can never stand in for the checks list.
    _parts = sys.stdin.read().split("\0")
    if len(_parts) != 2: raise ValueError("expected exactly two documents")
    v = json.loads(_parts[0]); c = json.loads(_parts[1])
    if not isinstance(v, dict) or not isinstance(c, list): raise ValueError("unexpected document types")
except Exception:
    print("unparseable gh output"); raise SystemExit
sha = os.environ["SHA"]
if v.get("baseRefName") != os.environ["BASE"]: print("base branch %s is not %s" % (v.get("baseRefName"), os.environ["BASE"])); raise SystemExit
if v.get("headRefOid") != sha: print("head moved: %s != %s" % (v.get("headRefOid"), sha)); raise SystemExit
if v.get("mergeStateStatus") != "CLEAN": print("mergeStateStatus=%s (need CLEAN)" % v.get("mergeStateStatus")); raise SystemExit
if not isinstance(c, list) or not c: print("no checks reported"); raise SystemExit
BYDESIGN = ("NSF-R011 Full Suite Gate", "CICD-CTRL Selective Module Gate")
CRITICAL = "NSF-R011 Critical Test Gate"
wf = os.environ["WF"]
names_pass = {x.get("name") for x in c if x.get("bucket") == "pass" and x.get("workflow") == wf}
for r in os.environ["REQ"].split(";"):
    same = [x for x in c if x.get("name") == r]
    if not same: print("required check missing: %s" % r); raise SystemExit
    if r not in names_pass:
        if any(x.get("name") == r and x.get("bucket") == "pass" for x in c): print("required check %s passed but not from workflow %s" % (r, wf))
        else: print("required check not passed: %s" % r)
        raise SystemExit
for x in c:
    n, b = x.get("name", "?"), x.get("bucket")
    if b == "pass": continue
    if b == "pending" or x.get("state") in ("PENDING", "QUEUED", "IN_PROGRESS", "WAITING"):
        print("check not terminal: %s" % n); raise SystemExit
    if b == "skipping":
        if n in BYDESIGN: continue
        if n == CRITICAL and n in names_pass: continue  # inactive runner variant
        print("undocumented skip: %s" % n); raise SystemExit
    print("check %s: %s" % (b or x.get("state"), n)); raise SystemExit
print("OK")
PY
)
evaluate

if ! out="$(bash "$HERE/release-reservation.sh" check-merge --pr "$pr" 2>&1)"; then refuse "release reservation: ${out//$'\n'/ }"; fi

validated_base="$(base_sha "$EXPECTED_BASE")" || refuse "could not read the tip of $EXPECTED_BASE"

cmd="gh pr merge $pr --squash --match-head-commit $sha"
if [ "$execute" -eq 0 ]; then
  say "GO: PR $pr head $sha clean, required checks green, reservation clear, base $validated_base. Run: $cmd (or rerun with --execute for the locked, base-verified merge)"
  exit 0
fi

# Immediately before merging (still under the lock): head and base must not have moved.
now_head="$("$GH_BIN" pr view "$pr" --json headRefOid)" || refuse "gh pr view failed before merge"
now_head="$(printf '%s' "$now_head" | py 'import json,sys;print(json.load(sys.stdin).get("headRefOid",""))')"
[ "$now_head" = "$sha" ] || refuse "head moved before merge: $now_head != $sha"
now_base="$(base_sha "$EXPECTED_BASE")" || refuse "could not re-read the base before merge"
[ "$now_base" = "$validated_base" ] || refuse "base moved before merge: $now_base != $validated_base (re-run the guard)"
# Checks carry no SHA: re-read them (and the merge state) under the lock, right before the merge.
evaluate

if ! "$GH_BIN" pr merge "$pr" --squash --match-head-commit "$sha"; then
  st="$("$GH_BIN" pr view "$pr" --json state 2>/dev/null)" || st=""
  stv="$(printf '%s' "$st" | py 'import json,sys;print(json.load(sys.stdin).get("state",""))' 2>/dev/null)" || stv=""
  if [ "$stv" = "MERGED" ]; then
    say "POST-MERGE ALERT: gh pr merge failed but PR $pr is MERGED; verify the merge commit parent against base $validated_base manually"; exit 3
  fi
  refuse "gh pr merge failed (PR state: ${stv:-unknown}; verify before retrying)"
fi

merged="$("$GH_BIN" pr view "$pr" --json mergeCommit)" || { say "POST-MERGE ALERT: merged but could not read the merge commit; verify its parent manually"; exit 3; }
moid="$(printf '%s' "$merged" | py 'import json,sys;m=json.load(sys.stdin).get("mergeCommit") or {};print(m.get("oid",""))')" \
  || { say "POST-MERGE ALERT: merged but the merge commit JSON was unreadable; verify its parent manually"; exit 3; }
[[ "$moid" =~ ^[0-9a-f]{40}$ ]] || { say "POST-MERGE ALERT: no merge commit oid reported; verify manually"; exit 3; }
parent="$("$GH_BIN" api "repos/{owner}/{repo}/commits/$moid" | py 'import json,sys;print(json.load(sys.stdin)["parents"][0]["sha"])')" \
  || { say "POST-MERGE ALERT: could not read the parent of $moid; verify manually"; exit 3; }
if [ "$parent" != "$validated_base" ]; then
  say "POST-MERGE ALERT: merge commit $moid has first parent $parent, not the validated base $validated_base — the base moved during the merge; re-verify the release guard state now"
  exit 3
fi
say "GO: merged PR $pr as $moid on validated base $validated_base"
