#!/usr/bin/env bash
#
# OD-R6-2 v20 §4.2 item 7 — the A20 extension of the PostgreSQL 16
# role-separation CI job (PB-7 remains scripts/ci/r6-role-test-cluster.sh).
#
# Usage (CI, or local engineering with R6_A20_LOCAL=1):
#   bash scripts/ci/r6-a20-role-test-cluster.sh
#
# Same kind as PB-7: a private, disposable PostgreSQL 16 cluster on a Unix
# socket only, synthetic role names, no production value. This job provisions
# F's post-state shape (zero pg_default_acl rows), migrates as the migration
# login acting as the owner, applies foundation:db-privilege-apply --apply
# after every migrate:fresh, runs the rule 248 layer-1 suite as the owner and
# the REM-1 critical suites as the runtime, and logs identities and counts.
# A suite that cannot run is NOT RUN, never PASS. No skip is allowed.
#
# AppendOnlyOwnerWrite::update() is never placed on a side connection. The
# only caller of that helper, RmeZeroValueClosureClinicalConsistencyOversightTest,
# is not in this job's set.
#
set -euo pipefail

if [ "${GITHUB_ACTIONS:-}" != true ] && [ "${R6_A20_LOCAL:-}" != 1 ]; then
    echo "A20: refusing to run outside CI unless R6_A20_LOCAL=1."
    exit 2
fi

LAYER1_SUITE=tests/Feature/Foundation/FoundationGovernanceAuditAppendOnlyTest.php
REM1_SUITES=(
    tests/Feature/Branch/BranchContextTest.php
    tests/Feature/Branch/BranchContextFallbackTest.php
    tests/Feature/RME/FixClinicOpsWorkingBranchContextTest.php
    tests/Feature/RME/PatientDataCompletenessAuditTest.php
    tests/Feature/RME/LabIntegrationTest.php
)
for f in "$LAYER1_SUITE" "${REM1_SUITES[@]}"; do
    [ -f "$f" ] || { echo "::error::A20: $f does not exist"; echo "A20 NOT RUN: missing suite $f"; exit 1; }
done
if grep -nE -- '->(only|todo)\(' "$LAYER1_SUITE" "${REM1_SUITES[@]}"; then
    echo "::error::A20: a suite uses ->only( or ->todo(."
    exit 1
fi

BIN=/usr/lib/postgresql/16/bin
EVIDENCE=storage/ci-evidence/a20-role-separation.log
mkdir -p storage/ci-evidence
exec 3>&1
exec > >(tee "$EVIDENCE") 2>&1

PHP=(php)
WRAPPER="${A20_PHP_WRAPPER:-${PB7_PHP_WRAPPER:-}}"
if [ -n "$WRAPPER" ]; then
    runtime="$(bash "$WRAPPER" --print-runtime)"
    printf '%s\n' "$runtime"
    grep -qx 'runtime_mode=native' <<< "$runtime" \
        || { echo "::error::A20 needs the native PHP runtime on the self-hosted runner."; exit 1; }
    PHP=(bash "$WRAPPER" php)
fi

if [ ! -x "$BIN/initdb" ]; then
    if [ -n "$WRAPPER" ] || [ "${R6_A20_LOCAL:-}" = 1 ]; then
        echo "::error::A20: PostgreSQL 16 server binaries are missing in $BIN."
        exit 1
    fi
    grep -Eq '^ +[0-9]+ https?://apt\.postgresql\.org/pub/repos/apt ' <<< "$(apt-cache policy postgresql-16)" \
        || { echo "::error::A20: postgresql-16 is not offered by the signed PostgreSQL apt source (O-CI-1)."; exit 1; }
    CLIENT_PKG="$(dpkg-query -W -f='${Version}' postgresql-client-16)"
    sudo mkdir -p /etc/postgresql-common/createcluster.d
    echo 'create_main_cluster = false' | sudo tee /etc/postgresql-common/createcluster.d/a20-no-main-cluster.conf >/dev/null
    sudo apt-get install -y --no-install-recommends "postgresql-16=${CLIENT_PKG}"
fi
SERVER="$("$BIN/postgres" --version)"
CLIENT="$("$BIN/psql" --version)"
echo "a20_server=${SERVER}"
echo "a20_client=${CLIENT}"
grep -Eq '\(PostgreSQL\) 16\.[0-9]+' <<< "$SERVER" || { echo "::error::A20: the server is not PostgreSQL 16."; exit 1; }
[ "${SERVER##* }" = "${CLIENT##* }" ] || { echo "::error::A20: server ${SERVER##* } and client ${CLIENT##* } differ."; exit 1; }

BASE="$(mktemp -d /tmp/r6a20.XXXXXX)"
DATA="$BASE/d"
SOCK="$BASE/s"
PORT=55433
OSUSER="$(id -un)"
[ $(( ${#SOCK} + 18 )) -le 107 ] || { echo "::error::A20: the socket path is too long."; exit 1; }
mkdir -p "$SOCK"
cleanup() {
    "$BIN/pg_ctl" -D "$DATA" -m immediate stop >/dev/null 2>&1 || true
    rm -rf "$BASE"
}
trap cleanup EXIT
RT_PW="$(head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 24)"
echo "::add-mask::${RT_PW}" >&3

"$BIN/initdb" -D "$DATA" -U pgboot --auth-local=trust --auth-host=reject >/dev/null
"$BIN/pg_ctl" -D "$DATA" -l "$BASE/postgres.log" -o "-k $SOCK -c listen_addresses='' -p $PORT" -w start >/dev/null \
    || { echo "::error::A20: the role-test cluster did not start."; tail -20 "$BASE/postgres.log" || true; exit 1; }
PSQL=("$BIN/psql" -X -q -v ON_ERROR_STOP=1 -h "$SOCK" -p "$PORT" -U pgboot)
"${PSQL[@]}" -d postgres <<SQL
CREATE ROLE r6t_owner NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;
CREATE ROLE r6t_migrator LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;
GRANT r6t_owner TO r6t_migrator WITH INHERIT FALSE, SET TRUE, ADMIN FALSE;
CREATE ROLE r6t_runtime LOGIN PASSWORD '${RT_PW}' NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;
GRANT pg_read_all_stats TO r6t_runtime WITH INHERIT TRUE, ADMIN FALSE;
GRANT pg_read_all_settings TO r6t_runtime WITH INHERIT TRUE, ADMIN FALSE;
CREATE DATABASE r6t_a20 OWNER pgboot;
REVOKE CREATE, TEMPORARY ON DATABASE r6t_a20 FROM PUBLIC;
REVOKE CREATE ON DATABASE r6t_a20 FROM r6t_runtime;
GRANT CONNECT ON DATABASE r6t_a20 TO r6t_migrator, r6t_runtime;
REVOKE CONNECT, TEMPORARY ON DATABASE postgres FROM PUBLIC;
REVOKE CONNECT, TEMPORARY ON DATABASE template1 FROM PUBLIC;
SQL
"${PSQL[@]}" -d r6t_a20 <<'SQL'
ALTER SCHEMA public OWNER TO r6t_owner;
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO r6t_runtime;
CREATE EXTENSION pg_stat_statements SCHEMA public;
SQL
# F post-state: zero default-privilege rows.
DEFAULT_ACL="$("${PSQL[@]}" -d r6t_a20 -At -c 'SELECT count(*) FROM pg_catalog.pg_default_acl')"
echo "a20_pg_default_acl_rows=${DEFAULT_ACL}"
[ "$DEFAULT_ACL" = 0 ] || { echo "::error::A20: pg_default_acl must have zero rows (got ${DEFAULT_ACL})."; exit 1; }

printf 'boot %s pgboot\nmig %s r6t_migrator\n' "$OSUSER" "$OSUSER" > "$DATA/pg_ident.conf"
printf 'local all pgboot peer map=boot\nlocal all r6t_migrator peer map=mig\nlocal all r6t_runtime scram-sha-256\nlocal all all reject\n' > "$DATA/pg_hba.conf"
"$BIN/pg_ctl" -D "$DATA" reload >/dev/null
sleep 1
[ -z "$("${PSQL[@]}" -d postgres -At -c 'show listen_addresses')" ] || { echo "::error::A20: the role-test cluster listens on TCP."; exit 1; }

echo "a20_side_connection name=owner purpose=DDL_and_owner_fixtures"
echo "a20_side_connection name=superuser purpose=session_replication_role_and_CREATE_ROLE"
echo "a20_append_only_owner_write_update_in_set=false"
echo "a20_append_only_owner_write_update_caller=tests/Feature/RmeZeroValueClosure/RmeZeroValueClosureClinicalConsistencyOversightTest.php"

suite_min_tests() { # $1 = suite path
    case "$1" in
        tests/Feature/Foundation/FoundationGovernanceAuditAppendOnlyTest.php) echo 21 ;;
        tests/Feature/Branch/BranchContextTest.php) echo 3 ;;
        tests/Feature/Branch/BranchContextFallbackTest.php) echo 6 ;;
        tests/Feature/RME/FixClinicOpsWorkingBranchContextTest.php) echo 19 ;;
        tests/Feature/RME/PatientDataCompletenessAuditTest.php) echo 14 ;;
        tests/Feature/RME/LabIntegrationTest.php) echo 11 ;;
        *) echo 0 ;;
    esac
}

run_suite() { # $1 = suite path, $2 = layer (owner|runtime)
    local suite="$1" layer="$2"
    echo "== A20: suite=${suite} layer=${layer}"
    local ident
    if [ "$layer" = owner ]; then
        ident="$("${PSQL[@]}" -d r6t_a20 -U r6t_migrator -At -c "SET ROLE r6t_owner; SELECT current_user || ' ' || session_user")"
    else
        ident="$(PGPASSWORD="$RT_PW" "${PSQL[@]}" -d r6t_a20 -U r6t_runtime -At -c "SELECT current_user || ' ' || session_user")"
    fi
    echo "a20_suite_identity suite=${suite} layer=${layer} current_user_session_user=${ident}"
    local owner_side super_side
    owner_side="$("${PSQL[@]}" -d r6t_a20 -U r6t_migrator -At -c "SET ROLE r6t_owner; SELECT current_user || ' ' || session_user")"
    super_side="$("${PSQL[@]}" -d r6t_a20 -U pgboot -At -c "SELECT current_user || ' ' || session_user")"
    echo "a20_side_connection suite=${suite} name=owner current_user_session_user=${owner_side}"
    echo "a20_side_connection suite=${suite} name=superuser current_user_session_user=${super_side}"

    set +e
    (
        export R6_A20_REQUIRED=1 R6_A20_LAYER="$layer" \
            R6_A20_SOCKET_DIR="$SOCK" R6_A20_PORT="$PORT" R6_A20_DATABASE=r6t_a20 \
            R6_A20_MIGRATOR=r6t_migrator R6_A20_OWNER=r6t_owner R6_A20_RUNTIME=r6t_runtime \
            R6_A20_RUNTIME_PASSWORD="$RT_PW" R6_A20_SUPERUSER=pgboot \
            DB_CONNECTION=pgsql DB_HOST="$SOCK" DB_PORT="$PORT" DB_DATABASE=r6t_a20 \
            DB_USERNAME=r6t_migrator DB_PASSWORD= DB_SSLMODE=disable \
            DB_MIGRATE_SOCKET_DIR="$SOCK" DB_MIGRATE_PORT="$PORT" DB_MIGRATE_DATABASE=r6t_a20 \
            DB_MIGRATE_USERNAME=r6t_migrator DB_MIGRATE_OWNER_ROLE=r6t_owner \
            DB_PRIVILEGE_RUNTIME_ROLE=r6t_runtime CACHE_STORE=array
        "${PHP[@]}" artisan test --display-skipped --log-junit "$BASE/junit.xml" "$suite"
    ) | tee "$BASE/pest.log"
    local status="${PIPESTATUS[0]}"
    set -e
    echo "a20_suite_exit suite=${suite} status=${status}"
    if [ "$status" != 0 ]; then
        echo "A20 NOT RUN: suite ${suite} failed (exit ${status})"
        echo "::error::A20: ${suite} failed (exit ${status})."
        exit 1
    fi
    local summary
    summary="$(grep -E '^ *Tests: ' "$BASE/pest.log" | tail -1 | sed 's/^ *//' || true)"
    echo "a20_suite_summary suite=${suite} summary=${summary}"
    [ -n "$summary" ] || { echo "A20 NOT RUN: suite ${suite} printed no summary"; echo "::error::A20: ${suite} printed no summary."; exit 1; }
    if grep -Eqi 'skipped|failed|incomplete|risky|todo|pending' <<< "$summary"; then
        echo "A20 NOT RUN: suite ${suite} must run every test: ${summary}"
        echo "::error::A20: ${suite} must run every test: ${summary}"
        exit 1
    fi
    local counts
    counts="$("${PHP[@]}" -r '$x = @simplexml_load_file($argv[1]); if (! $x) { exit(1); } $s = $x->testsuite[0] ?? $x; $a = $s->attributes(); echo (int) $a["tests"], " ", (int) $a["failures"], " ", (int) $a["errors"], " ", (int) $a["skipped"];' "$BASE/junit.xml" || true)"
    echo "a20_suite_junit suite=${suite} tests_failures_errors_skipped=${counts}"
    read -r j_tests j_fail j_err j_skip <<< "${counts:-0 1 1 1}"
    echo "a20_suite_counts suite=${suite} run=${j_tests} failed=${j_fail} errors=${j_err} skipped=${j_skip}"
    local min_tests
    min_tests="$(suite_min_tests "$suite")"
    if [ "${min_tests:-0}" -lt 1 ]; then
        echo "A20 NOT RUN: suite ${suite} has no pinned minimum test count"
        echo "::error::A20: ${suite} has no pinned minimum test count."
        exit 1
    fi
    if [ "${j_tests:-0}" -lt "$min_tests" ] || [ "${j_fail:-1}" != 0 ] || [ "${j_err:-1}" != 0 ] || [ "${j_skip:-1}" != 0 ]; then
        echo "A20 NOT RUN: suite ${suite} JUnit counts ${counts:-none}"
        echo "::error::A20: ${suite} JUnit must show at least ${min_tests} tests with no failure, error or skip (got: ${counts:-none})."
        exit 1
    fi
    local expected_identity
    if [ "$layer" = owner ]; then
        expected_identity='a20_identity when=after-migrate layer=owner current_user=r6t_owner session_user=r6t_migrator'
    else
        expected_identity='a20_identity when=after-migrate layer=runtime current_user=r6t_runtime session_user=r6t_runtime'
    fi
    if ! grep -Fq "$expected_identity" "$BASE/pest.log"; then
        echo "A20 NOT RUN: suite ${suite} did not prove Laravel identity ${expected_identity}"
        echo "::error::A20: ${suite} must log ${expected_identity}."
        exit 1
    fi
    echo "a20_suite_laravel_identity suite=${suite} ${expected_identity}"
}

echo "== A20: layer 1 rule 248 suite as the migration login acting as the owner"
run_suite "$LAYER1_SUITE" owner

echo "== A20: REM-1 critical suites as the runtime"
for suite in "${REM1_SUITES[@]}"; do
    run_suite "$suite" runtime
done

# Probe roles left behind fail the job.
LEFTOVER="$("${PSQL[@]}" -d postgres -At -c "SELECT count(*) FROM pg_catalog.pg_roles WHERE rolname LIKE 'r6a20_probe_%'")"
echo "a20_leftover_probe_roles=${LEFTOVER}"
[ "$LEFTOVER" = 0 ] || { echo "::error::A20: a probe role was left behind."; exit 1; }

echo "A20 ROLE SEPARATION: GO"
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
    {
        echo "### A20 role separation: GO"
        echo "- server: ${SERVER}; client: ${CLIENT}"
        echo "- layer 1: ${LAYER1_SUITE} as owner"
        echo "- REM-1: runtime"
        echo "- pg_default_acl rows: ${DEFAULT_ACL}"
    } >> "$GITHUB_STEP_SUMMARY"
fi
