#!/usr/bin/env bash
#
# DMS-SPN4-READY-PILOT-1 R6-B4 follow-ups F-PB8-1 (design S1, owner decision
# D-13) and F-PB8-2 — the STANDALONE, READ-ONLY database privilege
# verification, for every check outside a deploy (OD-R6-2: W2 part 2, C1 days
# 1/7/14, §11.3 item 4, §12.1 step 2, any Gate A or Gate B check).
#
# Run on the host as root, from the application directory:
#   cd <application directory> && sudo -n bash scripts/r6-privilege-verify.sh
#
# It takes no argument and no value from the environment. It reads the two
# role names from the trusted, root-owned migrator switch file with the
# deploy's own reader (scripts/lib/r6-migrate.sh), trust-checks the environment
# file and reads it (with D-16's guard, never printing it) to refuse a database
# URL there, in root's environment or in the live compiled configuration, and
# runs, as the runtime account with an empty environment plus an allowlist and
# a fresh private configuration path:
#   1. D-16 — --url-state: the effective configuration has no database URL;
#   2. F-PB8-2 — the switch file's runtime role must be the application's actual
#      database login acting as itself (session_user and current_user);
#   3. php artisan foundation:db-privilege-check.
# The live bootstrap/cache is never written, regenerated or deleted. No value,
# role name or credential is printed.
#
# Exit 0 and "R6 PRIVILEGE VERIFY: MATCH"; 1 and DRIFT; 2 and CANNOT VERIFY for
# everything else: not root, not the application directory, an argument, an
# untrusted source, an absent, untrusted, malformed or off switch, a missing
# name, an untrusted environment file, a database URL anywhere (D-16), a
# runtime identity mismatch, a failed
# hop, or an answer it cannot read. Before R6-D the switch file is absent, so
# the answer is CANNOT VERIFY by design; CANNOT VERIFY is never a pass.
set -uo pipefail
umask 077
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
export PATH
unset CDPATH GLOBIGNORE BASH_ENV ENV

r6v_cannot() {
  echo "r6-privilege-verify: CANNOT VERIFY: $*" >&2
  echo "R6 PRIVILEGE VERIFY: CANNOT VERIFY"
  exit 2
}

# r6v_trusted_source <trusted uid> <file>: a regular file, not a symlink, owned
# by <trusted uid> and writable by nobody else; every directory from its own up
# to / is owned by <trusted uid> or root and writable by nobody else (or sticky).
# A file another identity could have written is never sourced by root.
r6v_trusted_source() {
  local trusted="$1" file="$2" dir meta
  [ -f "$file" ] && [ ! -L "$file" ] || return 1
  meta="$(stat -c '%u %a' -- "$file" 2>/dev/null)" || return 1
  [ "${meta%% *}" = "$trusted" ] && [ $(( 8#${meta##* } & 8#022 )) -eq 0 ] || return 1
  dir="$(dirname -- "$file")"
  while :; do
    [ -d "$dir" ] && [ ! -L "$dir" ] || return 1
    meta="$(stat -c '%u %a' -- "$dir" 2>/dev/null)" || return 1
    [ "${meta%% *}" = "$trusted" ] || [ "${meta%% *}" = 0 ] || return 1
    # A sticky directory (such as /tmp) lets only an entry's owner replace it.
    [ $(( 8#${meta##* } & 8#022 )) -eq 0 ] || [ $(( 8#${meta##* } & 8#1000 )) -ne 0 ] || return 1
    [ "$dir" = / ] && break
    dir="$(dirname -- "$dir")"
  done
  return 0
}

# r6v_exit_map: the EXIT trap. Only 0, 1 and 2 are answers; any other status —
# a fatal shell error while sourcing (an unset variable under set -u exits
# 127, which no `||` can catch), a missing command — is CANNOT VERIFY (exit 2)
# (review N-2).
r6v_exit_map() {
  local rc=$?
  case "$rc" in 0 | 1 | 2) exit "$rc" ;; esac
  echo "r6-privilege-verify: CANNOT VERIFY: an unexpected failure (exit ${rc})" >&2
  echo "R6 PRIVILEGE VERIFY: CANNOT VERIFY"
  exit 2
}

r6v_main() {
  local self_dir app_dir f runtime_user forbidden
  trap r6v_exit_map EXIT
  [ "$#" -eq 0 ] || r6v_cannot "it takes no argument (usage: cd <application directory> && sudo -n bash scripts/r6-privilege-verify.sh)"
  [ "$(id -u)" = 0 ] || r6v_cannot "run it as root (sudo -n)"
  self_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)" || r6v_cannot "its own directory cannot be resolved"
  app_dir="$(cd -- "${self_dir}/.." && pwd -P)" || r6v_cannot "the application directory cannot be resolved"
  [ "$(pwd -P)" = "$app_dir" ] || r6v_cannot "run it from the application directory (cd there first)"
  for f in scripts/r6-privilege-verify.sh scripts/lib/runtime-privsep.sh scripts/lib/r6-migrate.sh deploy/runtime-identity.conf; do
    r6v_trusted_source 0 "${app_dir}/${f}" || r6v_cannot "${f} or a directory above it could have been written by another account"
  done

  # Every step is checked: a library that cannot be sourced or locked is
  # CANNOT VERIFY (exit 2), never an unrelated exit code (review L-5).
  # shellcheck source=lib/runtime-privsep.sh
  . "${app_dir}/scripts/lib/runtime-privsep.sh" || r6v_cannot "scripts/lib/runtime-privsep.sh could not be loaded"
  # shellcheck source=lib/r6-migrate.sh
  . "${app_dir}/scripts/lib/r6-migrate.sh" || r6v_cannot "scripts/lib/r6-migrate.sh could not be loaded"
  dms_r6_lock_constants || r6v_cannot "the library's fixed values could not be locked"

  DMS_RUNTIME_USER=""
  DMS_FORBIDDEN_RUNTIME_USERS=""
  # shellcheck disable=SC1091 # trust-checked above (root-owned, writable by nobody else)
  . "${app_dir}/deploy/runtime-identity.conf" || r6v_cannot "the identity authority could not be loaded"
  runtime_user="${DMS_RUNTIME_USER:-}"
  [ -n "$runtime_user" ] || r6v_cannot "the identity authority declares no runtime user"
  for forbidden in root ${DMS_FORBIDDEN_RUNTIME_USERS:-root www-data}; do
    [ "$runtime_user" != "$forbidden" ] || r6v_cannot "the declared runtime user is forbidden (privileged or shared)"
  done

  dms_r6_privilege_verify "$runtime_user"
  exit $?
}

if [ "${BASH_SOURCE[0]}" = "$0" ]; then
  r6v_main "$@"
fi
