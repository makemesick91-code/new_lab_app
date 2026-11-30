#!/usr/bin/env bash
# F1-B full-pass harness — warm the composer and npm caches ON THE RUNNER while it has network, for the tested tree
# (and the earlier release when its lock files differ). The isolated container later installs offline from copies
# of these caches. The composer GitHub token that setup-php configures stays on the runner: no credential is ever
# copied into the container.
set -euo pipefail
WS="${1:?workspace}"
C="${2:?cache dir}"
TESTED="${F1B_TESTED_SHA:?}"
EARLIER="${F1B_EARLIER_SHA:?}"
W="${RUNNER_TEMP:?}/f1b-warm"
rm -rf "$W" "$C"
mkdir -p "$W" "$C/composer-files" "$C/npm"
cd "$WS"
echo "== toolchain on the runner: $(php -r 'echo PHP_VERSION;') / $(composer --version --no-ansi 2>/dev/null | head -n 1) / node $(node --version) / npm $(npm --version)"
for sha in "$TESTED" "$EARLIER"; do
  if [ "$sha" = "$EARLIER" ] && git diff --quiet "$TESTED" "$EARLIER" -- composer.lock package-lock.json; then
    echo "== earlier release ${EARLIER}: composer.lock and package-lock.json are identical to ${TESTED}; the cache is shared"
    continue
  fi
  echo "== warming for ${sha}"
  rm -rf "$W/tree"
  mkdir -p "$W/tree"
  git archive "$sha" | tar -x -C "$W/tree"
  (cd "$W/tree" && COMPOSER_CACHE_DIR="$C/composer-files" composer install --no-dev --optimize-autoloader --no-scripts \
      --no-interaction --ignore-platform-reqs --no-progress)
  (cd "$W/tree" && npm ci --cache "$C/npm" --no-audit --no-fund)
done
rm -rf "$W"
du -sh "$C"/*
