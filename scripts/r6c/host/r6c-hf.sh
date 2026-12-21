#!/usr/bin/env bash
# R6-C PR-7 — OD-R6-2 v20 host step tool 'hf' (steps HF1-HF4).
# Usage: bash r6c-hf.sh <step> --config <host configuration> [--apply]
#        [--start-recorded-active] [--only <pkg,...>] [--production-window-record <file>]
# Plans by default; changes the host only with --apply. Root only (rule 235).
# See r6c-host-lib.sh for the safety contract.
set -euo pipefail
# shellcheck source=scripts/r6c/host/r6c-host-lib.sh
. "$(dirname -- "$(readlink -f -- "${BASH_SOURCE[0]}")")/r6c-host-lib.sh"
r6c_entry hf "$@"
