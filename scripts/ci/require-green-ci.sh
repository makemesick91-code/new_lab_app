#!/usr/bin/env bash
# Rule 256 — fail-closed CI GREEN check for standing merge/deploy authorization.
# Usage: bash scripts/ci/require-green-ci.sh <40-hex-sha> [owner/repo] [branch]
# Prints CI_GREEN=YES and the run id, or CI_GREEN=NO and exits 77.
set -euo pipefail

sha="${1:-}"
repo="${2:-makemesick91-code/new_lab_app}"
branch="${3:-feature/sprint-26-phase-26-8-stabilization-closure-go-watch-no-go-report}"
workflow=".github/workflows/foundation-evidence-gates.yml"

deny() {
  echo "CI_GREEN=NO"
  echo "REASON=$1"
  exit 77
}

[[ "$sha" =~ ^[0-9a-f]{40}$ ]] || deny "SHA is not a full 40-character lowercase commit"
[[ "$repo" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]] || deny "repository is not OWNER/REPO"
command -v gh >/dev/null 2>&1 || deny "gh is not installed"

runs="$(gh api "repos/${repo}/actions/runs?head_sha=${sha}&branch=${branch}&per_page=20" 2>/dev/null)" \
  || deny "GitHub CI query failed"

python3 -I -S - "$sha" "$workflow" "$runs" <<'PY' || deny "required CI is not GREEN on the exact SHA"
import json, sys
sha, workflow, raw = sys.argv[1], sys.argv[2], sys.argv[3]
data = json.loads(raw)
runs = [r for r in data.get("workflow_runs", []) if r.get("head_sha") == sha and r.get("path") == workflow]
if not runs:
    sys.exit(1)
latest = max(runs, key=lambda r: r.get("id", 0))
if latest.get("status") != "completed" or latest.get("conclusion") != "success":
    sys.exit(1)
print(f"CI_RUN_ID={latest['id']}")
print(f"CI_EVENT={latest.get('event','')}")
PY

echo "CI_GREEN=YES"
echo "SHA=${sha}"
