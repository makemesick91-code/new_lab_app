#!/usr/bin/env bash
#
# OD-MG-AGG-1 — aggregate merge gate.
#
# One lightweight verdict over every required gate job, so branch protection
# can later require a single stable check ("NSF Merge Gate") instead of the
# runner-dependent set of per-job names. Reads `toJSON(needs)` on stdin (or
# $NEEDS_JSON). Fails CLOSED: malformed, empty, missing or unknown input is a
# failure, never a pass. Runs no tests and checks out no application code.
#
# Rules:
#   always success : classify, quality, nsf9, nsf10, android
#   critical       : exactly ONE variant success, the other skipped
#   selective      : success, or skipped ONLY when the classifier says no module
#                    suite was needed (outputs absent -> FAIL)
#   full suite     : success or skipped. Residual: a skip is accepted because
#                    the event/policy conditions that justify it are not
#                    visible here; a failure always blocks.
set -uo pipefail

PAYLOAD="${NEEDS_JSON:-}"
[ -n "$PAYLOAD" ] || PAYLOAD="$(cat)"
export PAYLOAD

exec python3 -I - <<'PY'
import json, os, sys

try:
    needs = json.loads(os.environ.get("PAYLOAD", ""))
except Exception:
    print("MERGE GATE: FAIL - needs input is not valid JSON")
    sys.exit(1)
if not isinstance(needs, dict) or not needs:
    print("MERGE GATE: FAIL - needs input is empty or not an object")
    sys.exit(1)

VALID = {"success", "failure", "cancelled", "skipped"}
errors = []

def result(job):
    entry = needs.get(job)
    if not isinstance(entry, dict):
        errors.append(f"{job}: missing")
        return None
    r = entry.get("result")
    if r not in VALID:
        errors.append(f"{job}: unknown result {r!r}")
        return None
    return r

for job in ("classify", "quality_gate", "release_safety_gate",
            "nsf10_release_evidence_gate", "android_clinic_app_gate"):
    r = result(job)
    if r is not None and r != "success":
        errors.append(f"{job}: {r} (must be success)")

hosted = result("critical_test_gate")
selfh = result("critical_test_gate_self_hosted")
if hosted is not None and selfh is not None:
    if {hosted, selfh} != {"success", "skipped"}:
        errors.append(
            f"critical variants: hosted={hosted} self-hosted={selfh} "
            "(exactly one success and the other skipped)")

sel = result("selective_module_gate")
if sel is not None and sel not in ("success", "skipped"):
    errors.append(f"selective_module_gate: {sel}")
if sel == "skipped":
    outs = (needs.get("classify") or {}).get("outputs")
    if not isinstance(outs, dict):
        errors.append("selective_module_gate skipped but classifier outputs absent")
    else:
        wanted = outs.get("run_critical_tests") != "false" and any(
            outs.get(k) == "true" for k in (
                "run_inventory_tests", "run_lab_tests",
                "run_ui_tests", "run_permission_tests"))
        if wanted:
            errors.append("selective_module_gate skipped but classifier required it")

full = result("full_suite_gate")
if full is not None and full not in ("success", "skipped"):
    errors.append(f"full_suite_gate: {full}")

if errors:
    print("MERGE GATE: FAIL")
    for e in errors:
        print(" - " + e)
    sys.exit(1)
print("MERGE GATE: PASS")
PY
