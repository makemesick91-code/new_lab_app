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
pr=""; sha=""; execute=0
while [ $# -gt 0 ]; do
  case "$1" in
    --pr) pr="${2:-}"; shift 2 ;;
    --head-sha) sha="${2:-}"; shift 2 ;;
    --execute) execute=1; shift ;;
    *) echo "REFUSE: unknown argument $1"; exit 2 ;;
  esac
done
[[ "$pr" =~ ^[0-9]+$ && "$sha" =~ ^[0-9a-f]{40}$ ]] || { echo "REFUSE: --pr N and a full --head-sha are required"; exit 2; }

refuse() { echo "REFUSE: $*"; exit 1; }
command -v python3 >/dev/null 2>&1 || { echo "REFUSE: python3 is required (fail closed; jq is deliberately not used)"; exit 2; }

if [ "$execute" -eq 1 ]; then
  command -v flock >/dev/null 2>&1 || { echo "REFUSE: flock is required for --execute"; exit 2; }
  (umask 077; mkdir -p "$STATE_DIR")
  exec 9>>"$STATE_DIR/.lock"
  flock -w "${DMS_MERGE_LOCK_WAIT:-60}" 9 || refuse "another guarded merge or reservation change holds $STATE_DIR/.lock"
fi

# The canonical required checks. Names verified against
# .github/workflows/foundation-evidence-gates.yml; the Pest contract test fails
# if a name drifts. NSF-R011 Critical Test Gate has two mutually exclusive
# runner variants sharing the name: at least one must pass.
REQUIRED="CICD-CTRL Gate Classifier;NSF-R012 Quality Gate;NSF-R011 Critical Test Gate;Phase 3 Android Clinic App Gate;NSF-9 Release Safety & Automated Smoke Gate;NSF-10 Release Evidence Gate"

py() { python3 -I -c "$1"; }
base_sha() { # current tip of the base branch
  local raw
  raw="$("$GH_BIN" api "repos/{owner}/{repo}/git/ref/heads/$1")" || return 1
  RAW="$raw" py 'import json,os,re;s=json.loads(os.environ["RAW"])["object"]["sha"];assert re.fullmatch(r"[0-9a-f]{40}",s);print(s)'
}

view="$("$GH_BIN" pr view "$pr" --json headRefOid,mergeStateStatus,baseRefName)" || refuse "gh pr view failed"
checks="$("$GH_BIN" pr checks "$pr" --json name,bucket,state)" || refuse "gh pr checks failed or checks pending"

verdict="$(VIEW="$view" CHECKS="$checks" SHA="$sha" BASE="$EXPECTED_BASE" REQ="$REQUIRED" python3 -I - <<'PY'
import json, os
try:
    v = json.loads(os.environ["VIEW"]); c = json.loads(os.environ["CHECKS"])
except Exception:
    print("unparseable gh output"); raise SystemExit
sha = os.environ["SHA"]
if v.get("baseRefName") != os.environ["BASE"]: print("base branch %s is not %s" % (v.get("baseRefName"), os.environ["BASE"])); raise SystemExit
if v.get("headRefOid") != sha: print("head moved: %s != %s" % (v.get("headRefOid"), sha)); raise SystemExit
if v.get("mergeStateStatus") != "CLEAN": print("mergeStateStatus=%s (need CLEAN)" % v.get("mergeStateStatus")); raise SystemExit
if not isinstance(c, list) or not c: print("no checks reported"); raise SystemExit
BYDESIGN = ("NSF-R011 Full Suite Gate", "CICD-CTRL Selective Module Gate")
CRITICAL = "NSF-R011 Critical Test Gate"
names_pass = {x.get("name") for x in c if x.get("bucket") == "pass"}
for r in os.environ["REQ"].split(";"):
    same = [x for x in c if x.get("name") == r]
    if not same: print("required check missing: %s" % r); raise SystemExit
    if r not in names_pass: print("required check not passed: %s" % r); raise SystemExit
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
)"
[ "$verdict" = "OK" ] || refuse "$verdict"

if ! out="$("$HERE/release-reservation.sh" check-merge --pr "$pr" 2>&1)"; then refuse "release reservation: ${out//$'\n'/ }"; fi

validated_base="$(base_sha "$EXPECTED_BASE")" || refuse "could not read the tip of $EXPECTED_BASE"

cmd="gh pr merge $pr --squash --match-head-commit $sha"
if [ "$execute" -eq 0 ]; then
  echo "GO: PR $pr head $sha clean, required checks green, reservation clear, base $validated_base. Run: $cmd (or rerun with --execute for the locked, base-verified merge)"
  exit 0
fi

# Immediately before merging (still under the lock): head and base must not have moved.
now_head="$("$GH_BIN" pr view "$pr" --json headRefOid)" || refuse "gh pr view failed before merge"
now_head="$(RAW="$now_head" py 'import json,os;print(json.loads(os.environ["RAW"]).get("headRefOid",""))')"
[ "$now_head" = "$sha" ] || refuse "head moved before merge: $now_head != $sha"
now_base="$(base_sha "$EXPECTED_BASE")" || refuse "could not re-read the base before merge"
[ "$now_base" = "$validated_base" ] || refuse "base moved before merge: $now_base != $validated_base (re-run the guard)"

"$GH_BIN" pr merge "$pr" --squash --match-head-commit "$sha" || refuse "gh pr merge failed"

merged="$("$GH_BIN" pr view "$pr" --json mergeCommit)" || { echo "POST-MERGE ALERT: merged but could not read the merge commit; verify its parent manually"; exit 3; }
moid="$(RAW="$merged" py 'import json,os;m=json.loads(os.environ["RAW"]).get("mergeCommit") or {};print(m.get("oid",""))')"
[[ "$moid" =~ ^[0-9a-f]{40}$ ]] || { echo "POST-MERGE ALERT: no merge commit oid reported; verify manually"; exit 3; }
parent="$(RAW="$("$GH_BIN" api "repos/{owner}/{repo}/commits/$moid")" py 'import json,os;print(json.loads(os.environ["RAW"])["parents"][0]["sha"])')" \
  || { echo "POST-MERGE ALERT: could not read the parent of $moid; verify manually"; exit 3; }
if [ "$parent" != "$validated_base" ]; then
  echo "POST-MERGE ALERT: merge commit $moid has first parent $parent, not the validated base $validated_base — the base moved during the merge; re-verify the release guard state now"
  exit 3
fi
echo "GO: merged PR $pr as $moid on validated base $validated_base"
