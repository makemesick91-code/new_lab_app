#!/usr/bin/env bash
# Rule 256 — prepare a routine production deploy after CI GREEN.
# This script never opens a production SSH session and never deploys from CI.
# It fail-closes unless required CI is GREEN on the exact SHA, then prints the
# canonical host runner command.
# Usage: bash scripts/release/standing-deploy-after-green.sh <release-id> <40-hex-sha>
set -euo pipefail

release_id="${1:-}"
sha="${2:-}"
root="$(cd "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)"

[[ "$release_id" =~ ^[a-z0-9][a-z0-9-]{2,79}$ ]] || { echo "DEPLOYMENT=DENIED"; echo "REASON=invalid release id"; exit 77; }
[[ "$sha" =~ ^[0-9a-f]{40}$ ]] || { echo "DEPLOYMENT=DENIED"; echo "REASON=invalid SHA"; exit 77; }

bash "${root}/scripts/ci/require-green-ci.sh" "$sha"

echo "STANDING_AUTHORIZATION=RULE_256"
echo "DEPLOY_ON_HOST=bash scripts/deploy-vps-runner.sh start --release-id ${release_id} --approved-sha ${sha}"
echo "VERIFY=bash scripts/deploy-vps-runner.sh verify <deploy-id>"
echo "NOTE=run the deploy on the production host through the operator entrypoint; GitHub Actions must not deploy"
