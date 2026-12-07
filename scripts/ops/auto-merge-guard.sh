#!/usr/bin/env bash
# Deterministic auto-merge guard. Prints one verdict line.
#   auto-merge-guard.sh --pr N --head-sha SHA [--execute]
# GO only when: head == SHA, mergeable CLEAN, every check terminal and green (or a
# documented by-design skip), and release-reservation check-merge passes.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
GH_BIN="${GH_BIN:-gh}"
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

view="$("$GH_BIN" pr view "$pr" --json headRefOid,mergeStateStatus)" || refuse "gh pr view failed"
checks="$("$GH_BIN" pr checks "$pr" --json name,bucket,state)" || refuse "gh pr checks failed"

verdict="$(VIEW="$view" CHECKS="$checks" SHA="$sha" python3 -I - <<'PY'
import json, os
v = json.loads(os.environ["VIEW"]); c = json.loads(os.environ["CHECKS"]); sha = os.environ["SHA"]
if v.get("headRefOid") != sha: print("head moved: %s != %s" % (v.get("headRefOid"), sha)); raise SystemExit
if v.get("mergeStateStatus") != "CLEAN": print("mergeStateStatus=%s (need CLEAN)" % v.get("mergeStateStatus")); raise SystemExit
if not c: print("no checks reported"); raise SystemExit
BYDESIGN = ("Full Suite Gate", "Selective Module Gate")
names_pass = {x["name"] for x in c if x.get("bucket") == "pass"}
for x in c:
    n, b = x.get("name", "?"), x.get("bucket")
    if b == "pass": continue
    if b in ("pending",) or x.get("state") in ("PENDING", "QUEUED", "IN_PROGRESS", "WAITING"):
        print("check not terminal: %s" % n); raise SystemExit
    if b == "skipping":
        if any(k in n for k in BYDESIGN): continue
        if "Critical Test Gate" in n and n in names_pass: continue  # inactive runner variant
        print("undocumented skip: %s" % n); raise SystemExit
    print("check %s: %s" % (b or x.get("state"), n)); raise SystemExit
print("OK")
PY
)"
[ "$verdict" = "OK" ] || refuse "$verdict"

if ! out="$("$HERE/release-reservation.sh" check-merge --pr "$pr" 2>&1)"; then refuse "release reservation: ${out//$'\n'/ }"; fi

cmd="gh pr merge $pr --squash --match-head-commit $sha"
echo "GO: PR $pr head $sha clean, all checks terminal+green, reservation clear. Run: $cmd"
if [ "$execute" -eq 1 ]; then "$GH_BIN" pr merge "$pr" --squash --match-head-commit "$sha"; fi
