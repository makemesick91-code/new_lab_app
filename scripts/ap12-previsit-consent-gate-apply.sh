#!/usr/bin/env bash
#
# AP-12 — isolated candidate procedure for
# rme:previsit-consent-gate:enforce --apply (A2 ACTIVE) and
# --state=SUSPENDED --apply (R2).
#
# Canonical runbook AP-12: the --apply of A2 and R2 runs as the
# dedicated migration OS account, through pgsql_migrate with peer
# authentication: never as the runtime user, never with a password or a URL.
# Connection names come only from the migrator switch file, never from the
# environment file. APP_ENV=pilot. FEATURE_RME_PREVISIT_CONSENT_GATE is set
# deliberately. Production is refused. This candidate is NOT owner-approved
# and is NOT canonical.
#
# Effective Sunu path (canonical 7be49826 + ODAS-SUNU-SUCCESSOR-EFFECTIVENESS-20261223):
# apply and rollback require --branch=SPN4. MAIN is never accepted.
# Non-allowlisted branches are refused. Global apply without --branch is refused.
#
# Usage:
#   bash scripts/ap12-previsit-consent-gate-apply.sh --isolated \
#       --switch-file <file> --branch SPN4 --state ACTIVE|SUSPENDED --reason <text> \
#       --flag on|off [--activation-ref <ref>] [--actor <id>] [--apply]
#
# Dry run is the default. --apply writes the switch. Production execution is
# refused: this tree is not an owner-approved AP-12 procedure.
#
# Exit: 0 success; 1 refused; 64 usage.
set -euo pipefail
umask 077

SELF_DIR="$(cd -P -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
REPO_DIR="$(cd -P -- "${SELF_DIR}/.." && pwd -P)"

refuse() {
  echo "AP-12: REFUSED — $*" >&2
  echo "AP-12 NOT RUN" >&2
  exit 1
}

usage() {
  sed -n '20,26p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//' >&2
  exit 64
}

ISOLATED=0
SWITCH_FILE=""
BRANCH=""
STATE=""
REASON=""
FLAG=""
ACTIVATION_REF=""
ACTOR=""
APPLY=0
PREFLIGHT_ONLY=0

while [ "$#" -gt 0 ]; do
  case "$1" in
    --isolated) ISOLATED=1; shift ;;
    --switch-file) SWITCH_FILE="${2:-}"; shift 2 ;;
    --branch) BRANCH="${2:-}"; shift 2 ;;
    --state) STATE="${2:-}"; shift 2 ;;
    --reason) REASON="${2:-}"; shift 2 ;;
    --flag) FLAG="${2:-}"; shift 2 ;;
    --activation-ref) ACTIVATION_REF="${2:-}"; shift 2 ;;
    --actor) ACTOR="${2:-}"; shift 2 ;;
    --apply) APPLY=1; shift ;;
    --preflight-only) PREFLIGHT_ONLY=1; shift ;;
    -h|--help) usage ;;
    *) refuse "unknown argument: $1" ;;
  esac
done

[ "$ISOLATED" = 1 ] || refuse "production AP-12 is not authorized; pass --isolated for engineering only"
[ -n "$SWITCH_FILE" ] || refuse "--switch-file is required"
[ -n "$STATE" ] || refuse "--state is required"
[ -n "$REASON" ] || refuse "--reason is required"
[ -n "$FLAG" ] || refuse "--flag on|off is required so the plan lines do not read the default OFF"
[ -n "$BRANCH" ] || refuse "--branch=SPN4 is required for Sunu apply and rollback"

BRANCH="$(printf '%s' "$BRANCH" | tr '[:lower:]' '[:upper:]')"
if [ "$BRANCH" = "MAIN" ]; then
  refuse "MAIN remains non-RME and cannot receive a General Consent activation"
fi
if [ "$BRANCH" != "SPN4" ]; then
  refuse "branch ${BRANCH} is not on the Sunu activation allowlist; only SPN4 is accepted"
fi

STATE="$(printf '%s' "$STATE" | tr '[:lower:]' '[:upper:]')"
case "$STATE" in
  ACTIVE|SUSPENDED) ;;
  *) refuse "--state must be ACTIVE or SUSPENDED; INACTIVE is never offered" ;;
esac

FLAG="$(printf '%s' "$FLAG" | tr '[:upper:]' '[:lower:]')"
case "$FLAG" in
  on|true|1) FLAG_VALUE=true ;;
  off|false|0) FLAG_VALUE=false ;;
  *) refuse "--flag must be on or off" ;;
esac

# A2 ACTIVE is recorded with the flag ON; R2 SUSPENDED with the flag OFF.
if [ "$STATE" = ACTIVE ] && [ "$FLAG_VALUE" != true ]; then
  refuse "A2 ACTIVE requires --flag on so the plan lines do not read the default OFF"
fi
if [ "$STATE" = SUSPENDED ] && [ "$FLAG_VALUE" != false ]; then
  refuse "R2 SUSPENDED requires --flag off"
fi

REASON_LEN="${#REASON}"
if [ "$REASON_LEN" -lt 10 ] || [ "$REASON_LEN" -gt 1000 ]; then
  refuse "--reason must be 10 to 1000 characters"
fi

if [ "$APPLY" = 1 ]; then
  [ -n "$ACTOR" ] || refuse "--actor is required with --apply"
  [[ "$ACTOR" =~ ^[1-9][0-9]*$ ]] || refuse "--actor must be a positive integer"
fi

# Never a password, never a URL, never names from the environment file.
for banned in DB_PASSWORD DB_MIGRATE_PASSWORD DATABASE_URL DB_URL DB_MIGRATE_URL PGPASSWORD; do
  if [ -n "${!banned:-}" ]; then
    refuse "${banned} is set; AP-12 uses peer authentication only"
  fi
done
for banned in PGHOSTADDR PGSERVICE PGSERVICEFILE; do
  if [ -n "${!banned:-}" ]; then
    refuse "${banned} is set; AP-12 refuses a libpq redirect of the Unix socket"
  fi
done

if [ -n "${APP_ENV:-}" ] && [ "${APP_ENV}" != "pilot" ]; then
  refuse "APP_ENV=${APP_ENV} is not a model for AP-12; P-1 requires pilot"
fi

# Isolated engineering must not target production identity.
if [ -f "${REPO_DIR}/deploy/production-host.conf" ]; then
  # shellcheck disable=SC1091
  . "${REPO_DIR}/deploy/production-host.conf"
  host_now="$(hostname -s 2>/dev/null || hostname || true)"
  if [ "${host_now}" = "${DMS_PRODUCTION_HOSTNAME:-}" ]; then
    refuse "this host is the production host"
  fi
fi

RUNTIME_USER="daengtisiams"
if [ -f "${REPO_DIR}/deploy/runtime-identity.conf" ]; then
  # shellcheck disable=SC1091
  . "${REPO_DIR}/deploy/runtime-identity.conf"
  RUNTIME_USER="${DMS_RUNTIME_USER:-daengtisiams}"
fi
CURRENT_USER="$(id -un)"
if [ "$CURRENT_USER" = "$RUNTIME_USER" ]; then
  refuse "refusing to run as the runtime user ${RUNTIME_USER}"
fi

# Connection names come only from the switch file.
[ -e "$SWITCH_FILE" ] || [ -L "$SWITCH_FILE" ] || refuse "the migrator switch file is absent"
[ -L "$SWITCH_FILE" ] && refuse "the migrator switch file is a symlink"
[ -f "$SWITCH_FILE" ] || refuse "the migrator switch file is not a regular file"

OWNER_UID="$(stat -c '%u' -- "$SWITCH_FILE")"
MODE="$(stat -c '%a' -- "$SWITCH_FILE")"
if [ "$ISOLATED" = 1 ]; then
  [ "$OWNER_UID" = "$(id -u)" ] || refuse "isolated switch file must be owned by the current account"
else
  [ "$OWNER_UID" = 0 ] || refuse "the migrator switch file must be owned by root"
fi
if [ $(( 8#${MODE} & 8#037 )) -ne 0 ]; then
  refuse "the migrator switch file must not be group-writable or accessible by others"
fi

KEYS="DMS_R6_MIGRATOR DMS_R6_MIGRATION_OS_USER DMS_MIGRATE_SOCKET_DIR DMS_MIGRATE_PORT DMS_MIGRATE_DATABASE DMS_MIGRATE_USERNAME DMS_MIGRATE_OWNER_ROLE DMS_PRIVILEGE_RUNTIME_ROLE"
declare -A SEEN=()
DMS_R6_MIGRATOR=""
while IFS= read -r line || [ -n "$line" ]; do
  case "$line" in ''|'#'*) continue ;; esac
  key="${line%%=*}"
  value="${line#*=}"
  if [ "$key" = "$line" ] || ! [[ "$key" =~ ^[A-Z0-9_]+$ ]] || [[ " ${KEYS} " != *" ${key} "* ]]; then
    refuse "the migrator switch file holds an unknown or malformed line"
  fi
  if [ -n "${SEEN[$key]:-}" ]; then
    refuse "the migrator switch file sets ${key} twice"
  fi
  SEEN[$key]=1
  case "$value" in
    *[!A-Za-z0-9_./-]*|'') refuse "the migrator switch file holds a value outside the plain character class (${key})" ;;
  esac
  printf -v "$key" '%s' "$value"
done < "$SWITCH_FILE"

[ "${DMS_R6_MIGRATOR:-}" = 1 ] || refuse "the migrator switch is not 1; AP-11/R6-D comes first"
for key in $KEYS; do
  [ -n "${!key:-}" ] || refuse "the migrator switch is on but ${key} is missing"
done
case "$DMS_MIGRATE_SOCKET_DIR" in /*) ;; *) refuse "DMS_MIGRATE_SOCKET_DIR must be absolute" ;; esac
case "$DMS_MIGRATE_PORT" in *[!0-9]*) refuse "DMS_MIGRATE_PORT must be numeric" ;; esac
[ "$DMS_MIGRATE_USERNAME" != "$DMS_MIGRATE_OWNER_ROLE" ] || refuse "the migration login and the owner role must differ"
[ "$DMS_MIGRATE_USERNAME" != "$DMS_PRIVILEGE_RUNTIME_ROLE" ] || refuse "the migration login must not be the runtime role"
[ "$DMS_R6_MIGRATION_OS_USER" != "$RUNTIME_USER" ] || refuse "the dedicated migration OS account must not be the runtime user"

# Dedicated migration OS account, including isolated engineering. Isolated
# mode may name the current non-runtime account in the switch file; it still
# refuses any other OS user and still refuses the runtime user.
[ "$CURRENT_USER" = "$DMS_R6_MIGRATION_OS_USER" ] || refuse "AP-12 must run as the dedicated migration OS account named by the switch file"

if [ "$PREFLIGHT_ONLY" != 1 ]; then
  [ -d "$DMS_MIGRATE_SOCKET_DIR" ] || refuse "the migration Unix socket directory is absent"
  SOCK="${DMS_MIGRATE_SOCKET_DIR}/.s.PGSQL.${DMS_MIGRATE_PORT}"
  [ -S "$SOCK" ] || refuse "the migration Unix socket is absent"
fi

# Drop every inherited database name; reload only from the switch file.
unset DB_CONNECTION DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD DB_URL DATABASE_URL
unset DB_MIGRATE_SOCKET_DIR DB_MIGRATE_PORT DB_MIGRATE_DATABASE DB_MIGRATE_USERNAME DB_MIGRATE_OWNER_ROLE
unset DB_MIGRATE_PASSWORD DB_MIGRATE_URL PGPASSWORD PGHOST PGPORT PGDATABASE PGUSER
unset PGHOSTADDR PGSERVICE PGSERVICEFILE

echo "AP-12 preflight: isolated=${ISOLATED} user=${CURRENT_USER} switch=1 app_env=pilot flag=${FLAG_VALUE} state=${STATE} branch=${BRANCH}"
echo "AP-12 connection: peer pgsql_migrate names from switch file only; password unset; url unset"

if [ "$PREFLIGHT_ONLY" = 1 ]; then
  echo "AP-12 PREFLIGHT: PASS"
  exit 0
fi

[ -f "${REPO_DIR}/artisan" ] || refuse "artisan is missing"
[ -f "${REPO_DIR}/vendor/autoload.php" ] || refuse "vendor/autoload.php is missing; composer install is required"
PHP_BIN="${AP12_PHP:-php}"

# Isolated throwaway key. Never read from a production environment file.
if [ -n "${AP12_APP_KEY:-}" ]; then
  APP_KEY_VALUE="$AP12_APP_KEY"
else
  APP_KEY_VALUE="base64:$(${PHP_BIN} -r 'echo base64_encode(random_bytes(32));')"
fi

CACHE="$(mktemp -d "${TMPDIR:-/tmp}/ap12-cache.XXXXXX")"
cleanup() { rm -rf -- "$CACHE"; }
trap cleanup EXIT

ARTISAN=(
  env -i
  PATH="/usr/local/bin:/usr/bin:/bin"
  HOME="/nonexistent"
  APP_ENV=pilot
  APP_KEY="$APP_KEY_VALUE"
  APP_DEBUG=false
  LOG_CHANNEL=stderr
  CACHE_STORE=array
  QUEUE_CONNECTION=sync
  SESSION_DRIVER=array
  DB_CONNECTION=pgsql_migrate
  DB_MIGRATE_SOCKET_DIR="$DMS_MIGRATE_SOCKET_DIR"
  DB_MIGRATE_PORT="$DMS_MIGRATE_PORT"
  DB_MIGRATE_DATABASE="$DMS_MIGRATE_DATABASE"
  DB_MIGRATE_USERNAME="$DMS_MIGRATE_USERNAME"
  DB_MIGRATE_OWNER_ROLE="$DMS_MIGRATE_OWNER_ROLE"
  DB_PRIVILEGE_RUNTIME_ROLE="$DMS_PRIVILEGE_RUNTIME_ROLE"
  FEATURE_RME_PREVISIT_CONSENT_GATE="$FLAG_VALUE"
  APP_CONFIG_CACHE="$CACHE/config.php"
  APP_SERVICES_CACHE="$CACHE/services.php"
  APP_PACKAGES_CACHE="$CACHE/packages.php"
  APP_ROUTES_CACHE="$CACHE/routes.php"
  APP_EVENTS_CACHE="$CACHE/events.php"
  "$PHP_BIN" "${REPO_DIR}/artisan"
  rme:previsit-consent-gate:enforce
  --branch="$BRANCH"
  --state="$STATE"
  --reason="$REASON"
)
if [ -n "$ACTIVATION_REF" ]; then
  ARTISAN+=(--activation-ref="$ACTIVATION_REF")
fi
if [ "$APPLY" = 1 ]; then
  ARTISAN+=(--actor="$ACTOR" --apply)
fi

cd "$REPO_DIR"
set +e
"${ARTISAN[@]}"
status=$?
set -e
if [ "$status" != 0 ]; then
  refuse "the owner command exited ${status}"
fi
if [ "$APPLY" = 1 ]; then
  echo "AP-12 APPLY: command returned 0"
else
  echo "AP-12 DRY RUN: command returned 0"
fi
