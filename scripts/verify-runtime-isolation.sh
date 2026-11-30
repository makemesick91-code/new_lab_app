#!/usr/bin/env bash
#
# INFRA-SEC-RUNTIME-1 — DaengtisiaMS runtime isolation verifier.
#
# READ-ONLY. Proves that DaengtisiaMS runs under its own dedicated Unix identity
# and that the co-tenant application sharing this host cannot reach DaengtisiaMS
# secrets or private clinical storage.
#
# It never creates, moves, deletes, chowns or chmods anything, never restarts a
# service, never prints the contents of a secret or a patient file, and never
# runs a database command. Access is proven with `test -r` / `test -w` on the
# metadata only.
#
# Usage:
#   bash scripts/verify-runtime-isolation.sh [options]
#
# Options:
#   --app-dir DIR        Application root            (default: from identity file)
#   --identity-file F    Runtime identity authority  (default: deploy/runtime-identity.conf)
#   --fpm-pool-dir DIR   Override PHP-FPM pool dir   (tests)
#   --nginx-site F       Override nginx site file    (tests)
#   --systemd-dir DIR    Override systemd unit dir   (default: /etc/systemd/system)
#   --require-host       Treat "cannot inspect this host fact" as FAIL, not SKIP.
#                        Used by the deploy/rollback path on the production VPS.
#   --skip-os-account    Skip live OS-account inspection (existence, shell,
#                        supplementary groups) and evaluate only the file and
#                        configuration invariants. FOR AUTOMATED CONTRACT TESTS
#                        against synthetic fixtures, where the declared identity
#                        is the unprivileged test user rather than the real
#                        production account. Mutually exclusive with
#                        --require-host, so the production path can never use it.
#   --additional-private-paths LIST
#                        Space-separated private storage paths to check IN
#                        ADDITION to DMS_PRIVATE_PATHS from the identity file
#                        (union; it can only add checks). The deploy passes the
#                        target release's declaration here, because the identity
#                        file it verifies against is the live host copy.
#   --quiet              Only print the summary and failures.
#
# Exit: 0 = every applicable check passed. 1 = at least one FAIL.
set -euo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(cd -- "${SCRIPT_DIR}/.." && pwd)"

IDENTITY_FILE="${REPO_DIR}/deploy/runtime-identity.conf"
APP_DIR=""
FPM_POOL_DIR_OVERRIDE=""
NGINX_SITE_OVERRIDE=""
SYSTEMD_DIR="/etc/systemd/system"
REQUIRE_HOST=0
SKIP_OS_ACCOUNT=0
QUIET=0
ADDITIONAL_PRIVATE_PATHS=""
ADDITIONAL_FORBIDDEN_USERS=""

while [ $# -gt 0 ]; do
  case "$1" in
    --app-dir) APP_DIR="${2:?--app-dir needs a value}"; shift 2 ;;
    --identity-file) IDENTITY_FILE="${2:?--identity-file needs a value}"; shift 2 ;;
    --fpm-pool-dir) FPM_POOL_DIR_OVERRIDE="${2:?--fpm-pool-dir needs a value}"; shift 2 ;;
    --nginx-site) NGINX_SITE_OVERRIDE="${2:?--nginx-site needs a value}"; shift 2 ;;
    --systemd-dir) SYSTEMD_DIR="${2:?--systemd-dir needs a value}"; shift 2 ;;
    --require-host) REQUIRE_HOST=1; shift ;;
    --skip-os-account) SKIP_OS_ACCOUNT=1; shift ;;
    --additional-private-paths) ADDITIONAL_PRIVATE_PATHS="${2?--additional-private-paths needs a value}"; shift 2 ;;
    --additional-forbidden-users) ADDITIONAL_FORBIDDEN_USERS="${2?--additional-forbidden-users needs a value}"; shift 2 ;;
    --quiet) QUIET=1; shift ;;
    -h|--help) sed -n '2,30p' "${BASH_SOURCE[0]}"; exit 0 ;;
    *) echo "verify-runtime-isolation: unknown option '$1'" >&2; exit 2 ;;
  esac
done

# The fixture escape hatch must never be reachable from the production path.
if [ "$REQUIRE_HOST" -eq 1 ] && [ "$SKIP_OS_ACCOUNT" -eq 1 ]; then
  echo "FATAL: --skip-os-account is a test-fixture flag and cannot be combined with --require-host" >&2
  exit 2
fi

PASS_COUNT=0
FAIL_COUNT=0
SKIP_COUNT=0

ok()   { PASS_COUNT=$((PASS_COUNT + 1)); [ "$QUIET" -eq 1 ] || echo "  GO   $1"; }
bad()  { FAIL_COUNT=$((FAIL_COUNT + 1)); echo "  FAIL $1"; }
# A host fact we cannot inspect from here. Under --require-host this is a FAIL:
# the production path must never report GO on evidence it could not actually see.
skip() {
  if [ "$REQUIRE_HOST" -eq 1 ]; then
    bad "$1 (host evidence required but not inspectable)"
  else
    SKIP_COUNT=$((SKIP_COUNT + 1))
    [ "$QUIET" -eq 1 ] || echo "  SKIP $1"
  fi
}
section() { [ "$QUIET" -eq 1 ] || echo "== $1 =="; }

# ── 1. Identity authority ───────────────────────────────────────────────────
section "RUNTIME IDENTITY AUTHORITY"

if [ ! -r "$IDENTITY_FILE" ]; then
  bad "identity file unreadable: ${IDENTITY_FILE}"
  echo "RUNTIME ISOLATION: NOT GO (no identity authority — refusing to guess)"
  exit 1
fi
# The file is committed, contains no secrets, and is KEY=value only.
# shellcheck disable=SC1090
. "$IDENTITY_FILE"
ok "identity authority readable (${IDENTITY_FILE})"

# Scalar keys that must carry a value.
for key in DMS_RUNTIME_USER DMS_RUNTIME_GROUP DMS_FPM_POOL DMS_FPM_SOCKET \
           DMS_FPM_POOL_FILE DMS_NGINX_SITE DMS_QUEUE_SERVICE DMS_APP_DIR \
           DMS_RUNTIME_WRITABLE_PATHS; do
  if [ -z "${!key:-}" ]; then
    bad "identity authority missing required key ${key}"
  fi
done
# List keys that must be DECLARED but may legitimately be scoped to empty (a
# caller verifying a narrower surface). An undeclared key, by contrast, means the
# authority is incomplete and the corresponding invariant would be skipped
# silently — which is exactly the failure mode this gate exists to prevent.
for key in DMS_SOURCE_IMMUTABLE_PATHS DMS_PRIVATE_PATHS DMS_FORBIDDEN_RUNTIME_USERS; do
  if ! grep -qE "^[[:space:]]*${key}=" "$IDENTITY_FILE"; then
    bad "identity authority does not declare ${key}"
  fi
done

# SECURITY-F8-PRIVATE-STORAGE-PATHS-1: widen the private-path check set, never
# narrow it. An invalid entry is a FAIL, not a silently dropped check.
if [ -n "$ADDITIONAL_PRIVATE_PATHS" ]; then
  # shellcheck source=lib/private-paths.sh
  . "${SCRIPT_DIR}/lib/private-paths.sh"
  if MERGED_PRIVATE_PATHS="$(dms_private_paths_union "${DMS_PRIVATE_PATHS:-}" "$ADDITIONAL_PRIVATE_PATHS")"; then
    DMS_PRIVATE_PATHS="$MERGED_PRIVATE_PATHS"
    ok "private path set includes the additional declaration"
  else
    bad "additional private path declaration is invalid"
  fi
fi

RUNTIME_USER="${DMS_RUNTIME_USER:-}"
RUNTIME_GROUP="${DMS_RUNTIME_GROUP:-}"
[ -n "$APP_DIR" ] || APP_DIR="${DMS_APP_DIR:-$REPO_DIR}"
FPM_POOL_FILE="${FPM_POOL_DIR_OVERRIDE:+${FPM_POOL_DIR_OVERRIDE}/$(basename "${DMS_FPM_POOL_FILE}")}"
[ -n "$FPM_POOL_FILE" ] || FPM_POOL_FILE="${DMS_FPM_POOL_FILE}"
DEFAULT_POOL_FILE="${DMS_FPM_DEFAULT_POOL_FILE:-}"
if [ -n "$FPM_POOL_DIR_OVERRIDE" ] && [ -n "$DEFAULT_POOL_FILE" ]; then
  DEFAULT_POOL_FILE="${FPM_POOL_DIR_OVERRIDE}/$(basename "$DEFAULT_POOL_FILE")"
fi
NGINX_SITE="${NGINX_SITE_OVERRIDE:-${DMS_NGINX_SITE}}"

# The runtime must never be a privileged or shared/co-tenant account. This is the
# invariant that replaces the old "first FPM pool user wins" heuristic.
for forbidden in ${DMS_FORBIDDEN_RUNTIME_USERS:-root www-data}; do
  if [ "$RUNTIME_USER" = "$forbidden" ]; then
    bad "declared runtime user '${RUNTIME_USER}' is forbidden (privileged or shared with a co-tenant)"
  fi
done
if [ "$FAIL_COUNT" -eq 0 ]; then
  ok "declared runtime identity ${RUNTIME_USER}:${RUNTIME_GROUP} is dedicated and unprivileged"
fi

# ── 2. OS account ───────────────────────────────────────────────────────────
section "DEDICATED OS ACCOUNT"

if [ "$SKIP_OS_ACCOUNT" -eq 1 ]; then
  [ "$QUIET" -eq 1 ] || echo "  ---- OS account inspection skipped (fixture mode)"
elif command -v getent >/dev/null 2>&1; then
  if getent passwd "$RUNTIME_USER" >/dev/null 2>&1; then
    ok "user '${RUNTIME_USER}' exists"

    RUNTIME_SHELL="$(getent passwd "$RUNTIME_USER" | awk -F: '{print $7}')"
    case "$RUNTIME_SHELL" in
      */nologin|*/false) ok "user '${RUNTIME_USER}' has a no-login shell (${RUNTIME_SHELL})" ;;
      *) bad "user '${RUNTIME_USER}' has an interactive shell (${RUNTIME_SHELL})" ;;
    esac

    PRIMARY_GROUP="$(id -gn "$RUNTIME_USER" 2>/dev/null || echo '')"
    if [ "$PRIMARY_GROUP" = "$RUNTIME_GROUP" ]; then
      ok "primary group is '${RUNTIME_GROUP}'"
    else
      bad "primary group is '${PRIMARY_GROUP}', expected '${RUNTIME_GROUP}'"
    fi

    # Least privilege: no administrative or co-tenant supplementary groups.
    RUNTIME_GROUPS="$(id -Gn "$RUNTIME_USER" 2>/dev/null || echo '')"
    LEAKED=""
    for g in sudo docker adm www-data postgres staff admin; do
      case " ${RUNTIME_GROUPS} " in *" ${g} "*) LEAKED="${LEAKED} ${g}" ;; esac
    done
    if [ -n "$LEAKED" ]; then
      bad "user '${RUNTIME_USER}' holds privileged/shared group(s):${LEAKED}"
    else
      ok "user '${RUNTIME_USER}' holds no privileged or co-tenant group"
    fi
  else
    skip "user '${RUNTIME_USER}' exists"
  fi

  if getent group "$RUNTIME_GROUP" >/dev/null 2>&1; then
    ok "group '${RUNTIME_GROUP}' exists"
    # The whole point: the co-tenant identity must NOT be able to reach
    # DaengtisiaMS group-readable material.
    GROUP_MEMBERS="$(getent group "$RUNTIME_GROUP" | awk -F: '{print $4}')"
    INTRUDERS=""
    for m in $(echo "$GROUP_MEMBERS" | tr ',' ' '); do
      [ -n "$m" ] || continue
      [ "$m" = "$RUNTIME_USER" ] && continue
      INTRUDERS="${INTRUDERS} ${m}"
    done
    if [ -n "$INTRUDERS" ]; then
      bad "group '${RUNTIME_GROUP}' has non-runtime member(s):${INTRUDERS} — co-tenant isolation broken"
    else
      ok "group '${RUNTIME_GROUP}' has no foreign member"
    fi
    # R6-B4 / F1-B (F1B-12): the member list above names only SUPPLEMENTARY
    # members; an account whose PRIMARY group is the runtime group reads every
    # group-readable secret just the same.
    RUNTIME_GID="$(getent group "$RUNTIME_GROUP" | cut -d: -f3)"
    PRIMARY_INTRUDERS="$(getent passwd | awk -F: -v gid="$RUNTIME_GID" -v me="$RUNTIME_USER" '$4 == gid && $1 != me { printf " %s", $1 }')"
    if [ -n "$PRIMARY_INTRUDERS" ]; then
      bad "account(s) with '${RUNTIME_GROUP}' as their primary group:${PRIMARY_INTRUDERS} — co-tenant isolation broken"
    else
      ok "no other account has '${RUNTIME_GROUP}' as its primary group"
    fi
    # R6-B4 review #9: a second group NAME with the runtime gid grants the same
    # access, and `id -nG` shows a gid only under its first name — compare numbers.
    ALIAS_GROUPS="$(getent group | awk -F: -v gid="$RUNTIME_GID" -v me="$RUNTIME_GROUP" '$3 == gid && $1 != me { printf " %s", $1 }')"
    if [ -n "$ALIAS_GROUPS" ]; then
      bad "group name(s) sharing the gid of '${RUNTIME_GROUP}':${ALIAS_GROUPS} — co-tenant isolation broken"
    else
      ok "no other group name shares the gid of '${RUNTIME_GROUP}'"
    fi
    # Enumeration lists local accounts only; network sources (LDAP, SSSD, NIS…)
    # may hold accounts getent does not enumerate. Say so instead of a silent PASS.
    if grep -Eq '^(passwd|group|initgroups):.*[[:space:]](ldap|sss|nis|nisplus|winbind|db|extrausers|hesiod)([[:space:]]|$)' /etc/nsswitch.conf 2>/dev/null; then
      skip "complete account enumeration (the name service has sources beyond local files)"
    fi
  else
    skip "group '${RUNTIME_GROUP}' exists"
  fi
else
  skip "OS account inspection (getent unavailable)"
fi

# ── 3. PHP-FPM pool ─────────────────────────────────────────────────────────
section "DEDICATED PHP-FPM POOL"

if [ -r "$FPM_POOL_FILE" ]; then
  ok "pool file present (${FPM_POOL_FILE})"
  pool_val() { grep -E "^[[:space:]]*$1[[:space:]]*=" "$FPM_POOL_FILE" | head -1 | sed -E 's/^[^=]*=[[:space:]]*//' | tr -d '[:space:]'; }

  if grep -qE "^[[:space:]]*\[${DMS_FPM_POOL}\][[:space:]]*$" "$FPM_POOL_FILE"; then
    ok "pool name is [${DMS_FPM_POOL}]"
  else
    bad "pool file does not declare [${DMS_FPM_POOL}]"
  fi

  POOL_USER="$(pool_val user)"
  POOL_GROUP="$(pool_val group)"
  POOL_LISTEN="$(pool_val listen)"

  if [ "$POOL_USER" = "$RUNTIME_USER" ]; then
    ok "pool runs as user '${POOL_USER}'"
  else
    bad "pool user is '${POOL_USER}', expected '${RUNTIME_USER}'"
  fi
  if [ "$POOL_GROUP" = "$RUNTIME_GROUP" ]; then
    ok "pool runs as group '${POOL_GROUP}'"
  else
    bad "pool group is '${POOL_GROUP}', expected '${RUNTIME_GROUP}'"
  fi
  if [ "$POOL_LISTEN" = "$DMS_FPM_SOCKET" ]; then
    ok "pool listens on the dedicated socket"
  else
    bad "pool listens on '${POOL_LISTEN}', expected '${DMS_FPM_SOCKET}'"
  fi
else
  skip "dedicated pool file present (${FPM_POOL_FILE})"
fi

# The distribution default pool runs as the shared account. Once DaengtisiaMS has
# its own pool the default one must not remain active on this PHP version, or a
# www-data worker can still execute DaengtisiaMS code.
if [ -n "$DEFAULT_POOL_FILE" ]; then
  if [ -e "$DEFAULT_POOL_FILE" ]; then
    bad "default shared pool still active: ${DEFAULT_POOL_FILE}"
  else
    ok "default shared pool is not active"
  fi
fi

if [ -n "${DMS_FPM_SOCKET:-}" ]; then
  if [ -S "$DMS_FPM_SOCKET" ]; then
    ok "dedicated FPM socket exists (${DMS_FPM_SOCKET})"
  else
    skip "dedicated FPM socket exists (${DMS_FPM_SOCKET})"
  fi
fi

# ── 4. nginx binding ────────────────────────────────────────────────────────
section "NGINX BINDING"

if [ -r "$NGINX_SITE" ]; then
  BOUND="$(grep -E '^[[:space:]]*fastcgi_pass' "$NGINX_SITE" | head -1 | sed -E 's/.*fastcgi_pass[[:space:]]+//; s/;[[:space:]]*$//' | tr -d '[:space:]')"
  if [ "$BOUND" = "unix:${DMS_FPM_SOCKET}" ]; then
    ok "site binds the dedicated socket"
  else
    bad "site binds '${BOUND}', expected 'unix:${DMS_FPM_SOCKET}'"
  fi
else
  skip "nginx site readable (${NGINX_SITE})"
fi

# ── 5. Service identities ───────────────────────────────────────────────────
section "SERVICE IDENTITIES"

unit_identity_ok() {
  # $1 unit name. Reads the installed unit plus any drop-in override.
  local unit="$1" unit_file="${SYSTEMD_DIR}/$1" u="" g="" f
  [ -r "$unit_file" ] || return 2
  u="$(grep -hE '^[[:space:]]*User[[:space:]]*=' "$unit_file" | tail -1 | sed -E 's/^[^=]*=[[:space:]]*//' | tr -d '[:space:]')"
  g="$(grep -hE '^[[:space:]]*Group[[:space:]]*=' "$unit_file" | tail -1 | sed -E 's/^[^=]*=[[:space:]]*//' | tr -d '[:space:]')"
  if [ -d "${SYSTEMD_DIR}/${unit}.d" ]; then
    for f in "${SYSTEMD_DIR}/${unit}.d"/*.conf; do
      [ -r "$f" ] || continue
      local du dg
      du="$(grep -hE '^[[:space:]]*User[[:space:]]*=' "$f" | tail -1 | sed -E 's/^[^=]*=[[:space:]]*//' | tr -d '[:space:]')"
      dg="$(grep -hE '^[[:space:]]*Group[[:space:]]*=' "$f" | tail -1 | sed -E 's/^[^=]*=[[:space:]]*//' | tr -d '[:space:]')"
      [ -n "$du" ] && u="$du"
      [ -n "$dg" ] && g="$dg"
    done
  fi
  [ "$u" = "$RUNTIME_USER" ] && [ "$g" = "$RUNTIME_GROUP" ] && return 0
  echo "${u:-<unset>}:${g:-<unset>}"
  return 1
}

for unit in "$DMS_QUEUE_SERVICE" ${DMS_BACKGROUND_SERVICES:-}; do
  [ -n "$unit" ] || continue
  set +e
  actual="$(unit_identity_ok "$unit")"
  rc=$?
  set -e
  case "$rc" in
    0) ok "unit ${unit} runs as ${RUNTIME_USER}:${RUNTIME_GROUP}" ;;
    2) skip "unit ${unit} installed" ;;
    *) bad "unit ${unit} runs as ${actual}, expected ${RUNTIME_USER}:${RUNTIME_GROUP}" ;;
  esac
done

# The tracked unit source must already declare the dedicated identity, so a
# reinstall from the repository can never restore the shared account.
TRACKED_UNIT="${REPO_DIR}/${DMS_QUEUE_UNIT_SOURCE:-}"
if [ -n "${DMS_QUEUE_UNIT_SOURCE:-}" ] && [ -r "$TRACKED_UNIT" ]; then
  if grep -qE "^[[:space:]]*User[[:space:]]*=[[:space:]]*${RUNTIME_USER}[[:space:]]*$" "$TRACKED_UNIT" \
     && grep -qE "^[[:space:]]*Group[[:space:]]*=[[:space:]]*${RUNTIME_GROUP}[[:space:]]*$" "$TRACKED_UNIT"; then
    ok "tracked queue unit source declares the dedicated identity"
  else
    bad "tracked queue unit source does not declare ${RUNTIME_USER}:${RUNTIME_GROUP}"
  fi
fi

# ── 6. Secret isolation ─────────────────────────────────────────────────────
section "SECRET ISOLATION"

ENV_FILE="${APP_DIR}/.env"
if [ -e "$ENV_FILE" ]; then
  if [ -L "$ENV_FILE" ]; then
    bad "environment file is a symlink — refusing to reason about its target"
  else
    E_OWNER="$(stat -c '%U' "$ENV_FILE")"
    E_GROUP="$(stat -c '%G' "$ENV_FILE")"
    E_MODE="$(stat -c '%a' "$ENV_FILE")"
    EXPECTED_SECRET_OWNER="${DMS_SECRET_OWNER:-root}"

    if [ "$E_OWNER" = "$EXPECTED_SECRET_OWNER" ]; then
      ok "environment file owned by ${EXPECTED_SECRET_OWNER}"
    else
      bad "environment file owned by '${E_OWNER}', expected '${EXPECTED_SECRET_OWNER}'"
    fi

    if [ "$E_GROUP" = "$RUNTIME_GROUP" ]; then
      ok "environment file group is the dedicated runtime group"
    else
      bad "environment file group is '${E_GROUP}', expected '${RUNTIME_GROUP}' (a shared group re-opens co-tenant read)"
    fi

    case "$E_MODE" in
      640|600) ok "environment file mode ${E_MODE} (not world-readable)" ;;
      *) bad "environment file mode is ${E_MODE}, expected 640 or stricter" ;;
    esac
  fi
else
  skip "environment file present (${ENV_FILE})"
fi

# No ACL may re-grant what the mode removed.
if command -v getfacl >/dev/null 2>&1 && [ -e "$ENV_FILE" ]; then
  if getfacl -p --omit-header "$ENV_FILE" 2>/dev/null | grep -qE '^(user|group):[^:]+:[^-]'; then
    bad "environment file carries a named-user/group ACL entry"
  else
    ok "environment file carries no named ACL entry"
  fi
elif [ -e "$ENV_FILE" ]; then
  # Without the acl tools, the kernel still reports an extended ACL as a
  # trailing '+' in the mode string. Absence of '+' proves absence of an ACL.
  if ls -ld "$ENV_FILE" | awk '{print $1}' | grep -q '+$'; then
    bad "environment file mode string reports an extended ACL"
  else
    ok "environment file carries no extended ACL"
  fi
fi

# ── 7. Runtime-writable paths ───────────────────────────────────────────────
section "RUNTIME WRITABLE PATHS"

for rel in ${DMS_RUNTIME_WRITABLE_PATHS:-}; do
  p="${APP_DIR}/${rel}"
  if [ -e "$p" ]; then
    P_OWNER="$(stat -c '%U' "$p")"
    P_GROUP="$(stat -c '%G' "$p")"
    if [ "$P_OWNER" = "$RUNTIME_USER" ] && [ "$P_GROUP" = "$RUNTIME_GROUP" ]; then
      ok "${rel} owned by ${RUNTIME_USER}:${RUNTIME_GROUP}"
    else
      bad "${rel} owned by ${P_OWNER}:${P_GROUP}, expected ${RUNTIME_USER}:${RUNTIME_GROUP}"
    fi
  else
    skip "${rel} present"
  fi
done

# ── 8. Source immutability ──────────────────────────────────────────────────
section "SOURCE IMMUTABILITY"

for rel in ${DMS_SOURCE_IMMUTABLE_PATHS:-}; do
  p="${APP_DIR}/${rel}"
  if [ -e "$p" ]; then
    S_OWNER="$(stat -c '%U' "$p")"
    S_MODE="$(stat -c '%a' "$p")"
    # Writable by the runtime if the runtime owns it, or if group/other write is
    # granted (the runtime is not in the owning group here, but a world-writable
    # source file would be writable by anyone including the co-tenant).
    GROUP_W=$(( (8#${S_MODE} & 0020) != 0 ))
    OTHER_W=$(( (8#${S_MODE} & 0002) != 0 ))
    if [ "$S_OWNER" = "$RUNTIME_USER" ]; then
      bad "${rel} is owned by the runtime user — application source must not be runtime-writable"
    elif [ "$OTHER_W" -eq 1 ]; then
      bad "${rel} is world-writable (mode ${S_MODE})"
    elif [ "$GROUP_W" -eq 1 ] && [ "$(stat -c '%G' "$p")" = "$RUNTIME_GROUP" ]; then
      bad "${rel} is group-writable by the runtime group (mode ${S_MODE})"
    else
      ok "${rel} is not runtime-writable (owner ${S_OWNER}, mode ${S_MODE})"
    fi
  else
    # A path that does not exist cannot be written by anyone. Absence is not an
    # exposure, so this is a pass, not an uninspectable host fact — otherwise
    # adding a not-yet-created path to the list would fail a future deploy.
    ok "${rel} absent (nothing to protect)"
  fi
done

# ── 9. Private clinical storage + secret backups ────────────────────────────
section "PRIVATE STORAGE ISOLATION"

for rel in ${DMS_PRIVATE_PATHS:-}; do
  p="${APP_DIR}/${rel}"
  if [ -d "$p" ]; then
    D_MODE="$(stat -c '%a' "$p")"
    D_OWNER="$(stat -c '%U' "$p")"
    if [ $(( 8#${D_MODE} & 0005 )) -ne 0 ]; then
      bad "${rel} is world-readable/traversable (mode ${D_MODE}) — co-tenant can reach clinical evidence"
    elif [ "$D_OWNER" != "$RUNTIME_USER" ]; then
      bad "${rel} owned by ${D_OWNER}, expected ${RUNTIME_USER}"
    else
      ok "${rel} is private to ${RUNTIME_USER} (mode ${D_MODE})"
    fi
    # R6-B4 / F1-B (F1B-13): a mode says nothing about an access ACL. A named or
    # default ACL entry anywhere in a private tree can give another account
    # traverse and read (a traverse-only entry on the directory plus read on a
    # file is enough), so any one is a FAIL. Without the ACL tools the kernel
    # still marks an extended ACL with a trailing '+' in the mode string.
    if command -v getfacl >/dev/null 2>&1; then
      ACL_ENTRIES="$(getfacl -R -p --skip-base --omit-header "$p" 2>/dev/null | grep -cE '^(default:)?(user|group):[^:]+:' || true)"
    else
      ACL_ENTRIES="$(find -P "$p" -exec ls -ld {} + 2>/dev/null | awk '{print $1}' | grep -c '+$' || true)"
    fi
    if [ "${ACL_ENTRIES:-0}" -gt 0 ]; then
      bad "${rel} carries ${ACL_ENTRIES} extended ACL entr(ies) — another account may reach it despite the mode"
    else
      ok "${rel} carries no extended ACL"
    fi
  else
    # Same reasoning: a private directory that does not exist holds no clinical
    # evidence and therefore exposes nothing.
    ok "${rel} absent (nothing to protect)"
  fi
done

# R6-B4 / F-1: the compiled configuration carries the runtime secrets (rule 211).
# A default ACL on its directory when `config:cache` wrote it overrides the
# runtime's umask and leaves it group-writable once the ACL itself is stripped —
# which neither the directory mode nor the ACL count above can see. Declared or
# not, the file must be 0640 or stricter: no execute, no group write, no set-id
# or sticky bit, nothing for "other". Its mode is never printed. And it carries
# no extended ACL (review LOW #2): with one, the group bits of the mode are the
# ACL mask, so `user:<x>:rw-` under `mask::r--` would still read as 0640 while
# another account can read the file.
CONFIG_CACHE_DIR="${APP_DIR}/bootstrap/cache"
CONFIG_CACHE_FILE="${CONFIG_CACHE_DIR}/config.php"
if [ -d "$CONFIG_CACHE_DIR" ] && [ ! -x "$CONFIG_CACHE_DIR" ]; then
  skip "bootstrap/cache/config.php mode (its directory cannot be traversed from here)"
elif [ -L "$CONFIG_CACHE_FILE" ]; then
  bad "bootstrap/cache/config.php is a symlink — the compiled configuration must be a regular file"
elif [ -e "$CONFIG_CACHE_FILE" ]; then
  C_MODE="$(stat -c '%a' -- "$CONFIG_CACHE_FILE" 2>/dev/null || true)"
  case "$C_MODE" in
    '' | *[!0-7]*)
      bad "bootstrap/cache/config.php mode cannot be read — its permissions are unproven"
      ;;
    *)
      if [ $(( 8#${C_MODE} & 8#7137 )) -ne 0 ]; then
        bad "bootstrap/cache/config.php carries a permission bit beyond 0640 (group write, execute, set-id or an 'other' bit) — the compiled configuration must be 0640 or stricter"
      else
        ok "bootstrap/cache/config.php is 0640 or stricter"
      fi
      ;;
  esac
  if command -v getfacl >/dev/null 2>&1; then
    C_ACL="$(getfacl -p --skip-base --omit-header "$CONFIG_CACHE_FILE" 2>/dev/null | grep -cE '^(mask::|(user|group):[^:]+:)' || true)"
  else
    # Without the acl tools the kernel still marks an extended ACL with a
    # trailing '+' in the mode string.
    C_ACL="$(ls -ld "$CONFIG_CACHE_FILE" 2>/dev/null | awk '{print $1}' | grep -c '+$' || true)"
  fi
  if [ "${C_ACL:-0}" -gt 0 ]; then
    bad "bootstrap/cache/config.php carries an extended ACL — another account may read it whatever its mode says"
  else
    ok "bootstrap/cache/config.php carries no extended ACL"
  fi
fi

# ── 10. Live co-tenant denial ───────────────────────────────────────────────
# The core acceptance proof. Only root can assume another identity, so this runs
# on the production host during deploy; elsewhere it is reported as SKIP rather
# than silently claimed as passing.
section "CO-TENANT NEGATIVE PROOF"

# R6-B4 review round 2 (N2): every hop into another account starts from an EMPTY
# environment. The deploy and the rollback export every key of the environment
# file before this gate runs, and runuser keeps the caller's environment, so a
# plain hop would hand APP_KEY and the database password to each account it
# tests (readable in /proc/<pid>/environ by that account's other processes).
# runuser is resolved here, by absolute path: the emptied environment's PATH
# must not decide whether a hop runs at all, because a hop that cannot start
# would read as "cannot read" and the gate would pass without testing anything.
_GATE_RUNUSER="$(command -v runuser 2>/dev/null || true)"
_gate_as() {
  local u="$1"
  shift
  [ -n "$_GATE_RUNUSER" ] || return 125
  env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin "$_GATE_RUNUSER" -u "$u" -- "$@" </dev/null
}

if [ "$(id -u)" -eq 0 ] && command -v runuser >/dev/null 2>&1; then
  for intruder in ${DMS_FORBIDDEN_RUNTIME_USERS:-www-data} ${ADDITIONAL_FORBIDDEN_USERS}; do
    [ "$intruder" = "root" ] && continue
    getent passwd "$intruder" >/dev/null 2>&1 || continue
    # R6-B4 review round 3 (R3-3): every negative proof below reads a failed hop
    # as "cannot"; first prove that a check can run as this account at all.
    if ! _gate_as "$intruder" true 2>/dev/null; then
      bad "a check cannot be run as '${intruder}' — its isolation is unproven"
      continue
    fi

    if [ -e "$ENV_FILE" ]; then
      if _gate_as "$intruder" test -r "$ENV_FILE" 2>/dev/null; then
        bad "'${intruder}' CAN read the environment file — co-tenant isolation FAILED"
      else
        ok "'${intruder}' cannot read the environment file"
      fi
    fi

    for rel in ${DMS_PRIVATE_PATHS:-}; do
      p="${APP_DIR}/${rel}"
      [ -d "$p" ] || continue
      if _gate_as "$intruder" test -r "$p" 2>/dev/null; then
        bad "'${intruder}' CAN read ${rel} — private clinical storage exposed"
      else
        ok "'${intruder}' cannot read ${rel}"
      fi
      # R6-B4 / F1-B (F1B-13): read on a directory is not the whole question;
      # traverse alone lets a known file name be opened.
      if _gate_as "$intruder" test -x "$p" 2>/dev/null; then
        bad "'${intruder}' CAN traverse ${rel} — a known file inside it is reachable"
      else
        ok "'${intruder}' cannot traverse ${rel}"
      fi
    done
    # The compiled configuration carries the runtime secrets (rule 211): prove the
    # file itself, not only its directory.
    if [ -e "${APP_DIR}/bootstrap/cache/config.php" ] || _gate_as "$RUNTIME_USER" test -e "${APP_DIR}/bootstrap/cache/config.php" 2>/dev/null; then
      if _gate_as "$intruder" test -r "${APP_DIR}/bootstrap/cache/config.php" 2>/dev/null; then
        bad "'${intruder}' CAN read bootstrap/cache/config.php — the runtime secrets are exposed"
      else
        ok "'${intruder}' cannot read bootstrap/cache/config.php"
      fi
    fi
  done

  # Positive counterpart: the dedicated runtime must actually be able to work.
  if getent passwd "$RUNTIME_USER" >/dev/null 2>&1; then
    if [ -e "$ENV_FILE" ]; then
      if _gate_as "$RUNTIME_USER" test -r "$ENV_FILE" 2>/dev/null; then
        ok "'${RUNTIME_USER}' can read the environment file"
      else
        bad "'${RUNTIME_USER}' CANNOT read the environment file — the runtime would boot with an empty configuration"
      fi
    fi
    for rel in ${DMS_RUNTIME_WRITABLE_PATHS:-}; do
      p="${APP_DIR}/${rel}"
      [ -d "$p" ] || continue
      if _gate_as "$RUNTIME_USER" test -w "$p" 2>/dev/null; then
        ok "'${RUNTIME_USER}' can write ${rel}"
      else
        bad "'${RUNTIME_USER}' CANNOT write ${rel}"
      fi
    done
    for rel in ${DMS_SOURCE_IMMUTABLE_PATHS:-}; do
      p="${APP_DIR}/${rel}"
      [ -e "$p" ] || continue
      if _gate_as "$RUNTIME_USER" test -w "$p" 2>/dev/null; then
        bad "'${RUNTIME_USER}' CAN write ${rel} — application source is runtime-writable"
      else
        ok "'${RUNTIME_USER}' cannot write ${rel}"
      fi
    done
  fi
else
  skip "live co-tenant/runtime access proof (requires root)"
fi

# ── Summary ─────────────────────────────────────────────────────────────────
echo
echo "RUNTIME ISOLATION SUMMARY: ${PASS_COUNT} GO / ${FAIL_COUNT} FAIL / ${SKIP_COUNT} SKIP"
if [ "$FAIL_COUNT" -gt 0 ]; then
  echo "RUNTIME ISOLATION: NOT GO"
  exit 1
fi
echo "RUNTIME ISOLATION: GO (runtime=${RUNTIME_USER}:${RUNTIME_GROUP}, pool=${DMS_FPM_POOL}, socket=${DMS_FPM_SOCKET})"
