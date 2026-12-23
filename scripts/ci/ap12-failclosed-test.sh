#!/usr/bin/env bash
# Fail-closed tests for AP-12. No database. No production.
# Sunu path: --branch=SPN4 is required. MAIN and non-allowlisted branches refuse.
set -euo pipefail

# Isolated tests must not inherit a caller APP_ENV or database secrets.
unset APP_ENV DB_PASSWORD DB_MIGRATE_PASSWORD DATABASE_URL DB_URL DB_MIGRATE_URL PGPASSWORD PGHOSTADDR

ROOT="$(cd -P -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd -P)"
SCRIPT="${ROOT}/scripts/ap12-previsit-consent-gate-apply.sh"
WORKDIR="$(mktemp -d /tmp/ap12-test.XXXXXX)"
trap 'rm -rf -- "$WORKDIR"' EXIT

pass=0
fail=0
expect_refuse() {
  local name="$1"; shift
  set +e
  out="$("$@" 2>&1)"
  status=$?
  set -e
  if [ "$status" != 0 ] && printf '%s\n' "$out" | grep -q 'AP-12: REFUSED'; then
    echo "PASS ${name}"
    pass=$((pass + 1))
  else
    echo "FAIL ${name} status=${status}"
    printf '%s\n' "$out"
    fail=$((fail + 1))
  fi
}
expect_pass() {
  local name="$1"; shift
  set +e
  out="$("$@" 2>&1)"
  status=$?
  set -e
  if [ "$status" = 0 ] && printf '%s\n' "$out" | grep -q 'AP-12 PREFLIGHT: PASS'; then
    echo "PASS ${name}"
    pass=$((pass + 1))
  else
    echo "FAIL ${name} status=${status}"
    printf '%s\n' "$out"
    fail=$((fail + 1))
  fi
}

OSUSER="$(id -un)"
SWITCH="${WORKDIR}/migrator.conf"
cat > "$SWITCH" <<EOF
DMS_R6_MIGRATOR=1
DMS_R6_MIGRATION_OS_USER=${OSUSER}
DMS_MIGRATE_SOCKET_DIR=/tmp/ap12-sock
DMS_MIGRATE_PORT=55490
DMS_MIGRATE_DATABASE=ap12_iso
DMS_MIGRATE_USERNAME=ap12_migrator
DMS_MIGRATE_OWNER_ROLE=ap12_owner
DMS_PRIVILEGE_RUNTIME_ROLE=ap12_runtime
EOF
chmod 0600 "$SWITCH"

expect_refuse "production default refused" \
  bash "$SCRIPT" --state ACTIVE --reason "owner decision ref" --flag on --preflight-only

expect_refuse "missing isolated flag refused" \
  bash "$SCRIPT" --switch-file "$SWITCH" --branch SPN4 --state ACTIVE --reason "owner decision ref" --flag on --preflight-only

expect_refuse "APP_ENV production refused" \
  env APP_ENV=production bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch SPN4 --state ACTIVE --reason "owner decision ref" --flag on --preflight-only

expect_refuse "password refused" \
  env DB_PASSWORD=secret bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch SPN4 --state ACTIVE --reason "owner decision ref" --flag on --preflight-only

expect_refuse "url refused" \
  env DATABASE_URL=pgsql://x bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch SPN4 --state ACTIVE --reason "owner decision ref" --flag on --preflight-only

expect_refuse "PGPASSWORD refused" \
  env PGPASSWORD=secret bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch SPN4 --state ACTIVE --reason "owner decision ref" --flag on --preflight-only

expect_refuse "PGHOSTADDR refused" \
  env PGHOSTADDR=127.0.0.1 bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch SPN4 --state ACTIVE --reason "owner decision ref" --flag on --preflight-only

expect_refuse "INACTIVE refused" \
  bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch SPN4 --state INACTIVE --reason "owner decision ref" --flag on --preflight-only

expect_refuse "apply without actor refused" \
  bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch SPN4 --state ACTIVE --reason "owner decision ref" --flag on --apply --preflight-only

expect_refuse "missing flag refused" \
  bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch SPN4 --state ACTIVE --reason "owner decision ref" --preflight-only

expect_refuse "A2 ACTIVE with flag off refused" \
  bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch SPN4 --state ACTIVE --reason "owner decision ref" --flag off --preflight-only

expect_refuse "R2 SUSPENDED with flag on refused" \
  bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch SPN4 --state SUSPENDED --reason "incident ref xx" --flag on --preflight-only

expect_refuse "missing branch refused" \
  bash "$SCRIPT" --isolated --switch-file "$SWITCH" --state ACTIVE --reason "owner decision ref" --flag on --preflight-only

expect_refuse "MAIN branch refused" \
  bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch MAIN --state ACTIVE --reason "owner decision ref" --flag on --preflight-only

expect_refuse "MAIN rollback refused" \
  bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch MAIN --state SUSPENDED --reason "incident ref xx" --flag off --preflight-only

expect_refuse "TLK1 branch refused" \
  bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch TLK1 --state ACTIVE --reason "owner decision ref" --flag on --preflight-only

expect_refuse "LDK2 branch refused" \
  bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch LDK2 --state ACTIVE --reason "owner decision ref" --flag on --preflight-only

expect_refuse "ATG3 branch refused" \
  bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch ATG3 --state ACTIVE --reason "owner decision ref" --flag on --preflight-only

expect_refuse "SUN4 historical alias refused" \
  bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch SUN4 --state ACTIVE --reason "owner decision ref" --flag on --preflight-only

BAD="${WORKDIR}/bad.conf"
printf 'DMS_R6_MIGRATOR=0\n' > "$BAD"
chmod 0600 "$BAD"
expect_refuse "switch 0 refused" \
  bash "$SCRIPT" --isolated --switch-file "$BAD" --branch SPN4 --state ACTIVE --reason "owner decision ref" --flag on --preflight-only

WIDE="${WORKDIR}/wide.conf"
cp "$SWITCH" "$WIDE"
chmod 0644 "$WIDE"
expect_refuse "world-readable switch refused" \
  bash "$SCRIPT" --isolated --switch-file "$WIDE" --branch SPN4 --state SUSPENDED --reason "incident ref xx" --flag off --preflight-only

WRONG="${WORKDIR}/wrong-os.conf"
sed "s/^DMS_R6_MIGRATION_OS_USER=.*/DMS_R6_MIGRATION_OS_USER=dmsmigrate/" "$SWITCH" > "$WRONG"
chmod 0600 "$WRONG"
expect_refuse "wrong migration OS account refused" \
  bash "$SCRIPT" --isolated --switch-file "$WRONG" --branch SPN4 --state ACTIVE --reason "owner decision ref" --flag on --preflight-only

RUNTIME_NAMED="${WORKDIR}/runtime-os.conf"
sed "s/^DMS_R6_MIGRATION_OS_USER=.*/DMS_R6_MIGRATION_OS_USER=daengtisiams/" "$SWITCH" > "$RUNTIME_NAMED"
chmod 0600 "$RUNTIME_NAMED"
expect_refuse "runtime user named as migration OS account refused" \
  bash "$SCRIPT" --isolated --switch-file "$RUNTIME_NAMED" --branch SPN4 --state ACTIVE --reason "owner decision ref" --flag on --preflight-only

expect_pass "isolated preflight ACTIVE SPN4" \
  bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch SPN4 --state ACTIVE --reason "owner decision ref" --flag on --preflight-only

expect_pass "isolated preflight SUSPENDED SPN4" \
  bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch SPN4 --state SUSPENDED --reason "incident ref xx" --flag off --actor 1 --preflight-only

expect_pass "isolated preflight lowercase spn4 canonicalized" \
  bash "$SCRIPT" --isolated --switch-file "$SWITCH" --branch spn4 --state ACTIVE --reason "owner decision ref" --flag on --preflight-only

echo "AP-12 fail-closed tests: pass=${pass} fail=${fail}"
[ "$fail" = 0 ]
