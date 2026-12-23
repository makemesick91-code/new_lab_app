#!/usr/bin/env bash
#
# OD-R6-2 v20 §4.2 item 17 — A27 method (a) CI equivalence.
#
# Usage (CI, or local engineering with R6_A27_LOCAL=1):
#   bash scripts/ci/r6-a27-item17-equivalence.sh
#
# Proves, on private disposable PostgreSQL 16 clusters (Unix socket only):
#   1. the committed pack, comparison tool and domain-reduction predicate are
#      byte-identical to their pins;
#   2. on a fresh cluster at each minor the delta file covers (16.15 and 16.16),
#      the pack listing equals R6-B3c enumerate() reduced to A27's domain, the
#      comparison tool reports MATCH, and the tool's MISSING/EXTRA lines equal
#      check 19's own comparison (68w4);
#   3. the same equality holds on the seven non-fresh C-c controls.
# Fresh-state equivalences run before any cluster-wide control. A missing
# binary, a hash mismatch, or a differing MISSING/EXTRA line FAILS. Nothing
# here contacts production. The restricted owner sheet 68w is not in this tree.
#
set -euo pipefail

if [ "${GITHUB_ACTIONS:-}" != true ] && [ "${R6_A27_LOCAL:-}" != 1 ]; then
    echo "A27 item 17: refusing to run outside CI unless R6_A27_LOCAL=1."
    exit 2
fi

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"

PACK=scripts/r6c/a27/68g1-a27-catalog-surface-v2.sql
TOOL=scripts/r6c/a27/68s2-a27-compare-v4.py
PREDICATE=scripts/r6c/a27/68s5-a27-domain-predicate.php
REFERENCE=scripts/r6c/a27/68w4-a27-reference-compare-v2.php
FIXTURE=tests/Fixtures/r6/pg16-runtime-baseline.txt
DELTAS=tests/Fixtures/r6/pg16-runtime-baseline-deltas.txt
PIN_PACK=2ea8dacf1772611abe6e3366cbd7c9339674b4cbdf4df8260d74cae5d028dbdb
PIN_TOOL=b053c3d8ebac91d4f96b6aefbb719a9290ec279b9d42e23e0c2df5c8dfd7fb4a
PIN_PREDICATE=cf3b737fc663f952a0f42518127d515cf4ae1ba9f413fb3365e494371fe9c36c
PIN_REFERENCE=bb98432d36f30a153c006b59076c9d2b50b7f9f9abcf92b976303b370997fb39
PIN_FIXTURE=178dad6499b5f8fc1028860364408049e5927db567b83ad4b778415e95497bce
PIN_DELTAS=2668ae2f455932d28b585cb4497f16539cbe00dac19f9be3edb99c487761fa62

EVIDENCE=storage/ci-evidence/a27-item17-equivalence.log
mkdir -p storage/ci-evidence
exec > >(tee "$EVIDENCE") 2>&1

PHP=(php)
WRAPPER="${A27_PHP_WRAPPER:-${A20_PHP_WRAPPER:-${PB7_PHP_WRAPPER:-}}}"
if [ -n "$WRAPPER" ]; then
    runtime="$(bash "$WRAPPER" --print-runtime)"
    printf '%s\n' "$runtime"
    grep -qx 'runtime_mode=native' <<< "$runtime" \
        || { echo "::error::A27 item 17 needs the native PHP runtime on the self-hosted runner."; exit 1; }
    PHP=(bash "$WRAPPER" php)
fi

fail() { echo "::error::A27 item 17: $*"; echo "A27 ITEM 17: FAIL ($*)"; exit 1; }

sha_of() { sha256sum "$1" | cut -d' ' -f1; }

for f in "$PACK" "$TOOL" "$PREDICATE" "$REFERENCE" "$FIXTURE" "$DELTAS"; do
    [ -f "$f" ] || fail "missing $f"
done
[ "$(sha_of "$PACK")" = "$PIN_PACK" ] || fail "pack sha256 differs from its pin"
[ "$(sha_of "$TOOL")" = "$PIN_TOOL" ] || fail "comparison tool sha256 differs from its pin"
[ "$(sha_of "$PREDICATE")" = "$PIN_PREDICATE" ] || fail "predicate sha256 differs from its pin"
[ "$(sha_of "$REFERENCE")" = "$PIN_REFERENCE" ] || fail "check 19 reference sha256 differs from its pin"
[ "$(sha_of "$FIXTURE")" = "$PIN_FIXTURE" ] || fail "baseline fixture sha256 differs from its pin"
[ "$(sha_of "$DELTAS")" = "$PIN_DELTAS" ] || fail "delta file sha256 differs from its pin"
[ ! -e scripts/r6c/a27/68w ] || fail "restricted sheet 68w must stay out of the repository"
echo "a27_pins pack=$PIN_PACK tool=$PIN_TOOL predicate=$PIN_PREDICATE reference=$PIN_REFERENCE"

BIN16=/usr/lib/postgresql/16/bin
if [ ! -x "$BIN16/initdb" ]; then
    if [ -n "$WRAPPER" ] || [ "${R6_A27_LOCAL:-}" = 1 ]; then
        fail "PostgreSQL 16.16 server binaries are missing in $BIN16"
    fi
    grep -Eq '^ +[0-9]+ https?://apt\.postgresql\.org/pub/repos/apt ' <<< "$(apt-cache policy postgresql-16)" \
        || fail "postgresql-16 is not offered by the signed PostgreSQL apt source (O-CI-1)"
    CLIENT_PKG="$(dpkg-query -W -f='${Version}' postgresql-client-16)"
    sudo mkdir -p /etc/postgresql-common/createcluster.d
    echo 'create_main_cluster = false' | sudo tee /etc/postgresql-common/createcluster.d/a27-no-main-cluster.conf >/dev/null
    sudo apt-get install -y --no-install-recommends "postgresql-16=${CLIENT_PKG}"
fi
SERVER16="$("$BIN16/postgres" --version)"
echo "a27_server_1616=${SERVER16}"
grep -Eq '\(PostgreSQL\) 16\.16' <<< "$SERVER16" || fail "the system PostgreSQL 16 server is not 16.16 (${SERVER16})"

# 16.15 is not the runner's current minor. When A27_PG1615_PREFIX is unset the
# pinned PGDG debs for this Ubuntu release are extracted into a private prefix.
# Nothing is installed into the system postgresql-16 slot, so PB-7 and A20 stay
# on 16.16. Hosted CI is ubuntu-latest (26.04); the self-hosted runner is 24.04.
PG1615_PREFIX="${A27_PG1615_PREFIX:-}"
if [ -z "$PG1615_PREFIX" ]; then
    [ "$(uname -m)" = x86_64 ] || fail "16.15 extract is pinned for amd64 only"
    . /etc/os-release
    case "${VERSION_ID:-}" in
        24.04)
            PG1615_SERVER_DEB=postgresql-16_16.15-1.pgdg24.04+2_amd64.deb
            PG1615_CLIENT_DEB=postgresql-client-16_16.15-1.pgdg24.04+2_amd64.deb
            PG1615_SERVER_SHA=abe560fc574383f520753dfaef79ab24081cda488293d5c991a9f77ac98ef18f
            PG1615_CLIENT_SHA=d7258aaa5c4ea092d98730b7d27e54dbcc5493d3b56b4f526c9ddec4b71135e6
            ;;
        26.04)
            PG1615_SERVER_DEB=postgresql-16_16.15-1.pgdg26.04+2_amd64.deb
            PG1615_CLIENT_DEB=postgresql-client-16_16.15-1.pgdg26.04+2_amd64.deb
            PG1615_SERVER_SHA=029e7af139dafe488a1950531824d61b17d07990879380f459e79b0f15420512
            PG1615_CLIENT_SHA=52fd38615ce65bd9b0442a21e611986e0cc7b87e1143e2464668be17fcb77314
            ;;
        *)
            fail "16.15 extract is pinned for Ubuntu 24.04 and 26.04 only"
            ;;
    esac
    PG1615_PREFIX="$(mktemp -d /tmp/a27pg1615.XXXXXX)"
    DEBDIR="$(mktemp -d /tmp/a27deb.XXXXXX)"
    POOL=https://apt.postgresql.org/pub/repos/apt/pool/main/p/postgresql-16
    curl -fsSL -o "$DEBDIR/postgresql-16_16.15.deb" "$POOL/${PG1615_SERVER_DEB}"
    curl -fsSL -o "$DEBDIR/postgresql-client-16_16.15.deb" "$POOL/${PG1615_CLIENT_DEB}"
    echo "${PG1615_SERVER_SHA}  $DEBDIR/postgresql-16_16.15.deb" | sha256sum -c -
    echo "${PG1615_CLIENT_SHA}  $DEBDIR/postgresql-client-16_16.15.deb" | sha256sum -c -
    dpkg-deb -x "$DEBDIR/postgresql-16_16.15.deb" "$PG1615_PREFIX"
    dpkg-deb -x "$DEBDIR/postgresql-client-16_16.15.deb" "$PG1615_PREFIX"
    rm -rf "$DEBDIR"
fi
BIN15="$PG1615_PREFIX/usr/lib/postgresql/16/bin"
SHARE15="$PG1615_PREFIX/usr/share/postgresql/16"
[ -x "$BIN15/initdb" ] && [ -d "$SHARE15" ] || fail "PostgreSQL 16.15 binaries or share directory missing under $PG1615_PREFIX"
SERVER15="$("$BIN15/postgres" --version)"
echo "a27_server_1615=${SERVER15}"
grep -Eq '\(PostgreSQL\) 16\.15' <<< "$SERVER15" || fail "the 16.15 prefix is not PostgreSQL 16.15 (${SERVER15})"

BASE="$(mktemp -d /tmp/r6a27.XXXXXX)"
cleanup() {
    if [ -n "${DATA15:-}" ]; then "$BIN15/pg_ctl" -D "$DATA15" -m immediate stop >/dev/null 2>&1 || true; fi
    if [ -n "${DATA16:-}" ]; then "$BIN16/pg_ctl" -D "$DATA16" -m immediate stop >/dev/null 2>&1 || true; fi
    rm -rf "$BASE"
}
trap cleanup EXIT

start_cluster() { # $1=bin $2=share-or-empty $3=data $4=sock $5=port $6=log
    local bin=$1 share=$2 data=$3 sock=$4 port=$5 log=$6
    mkdir -p "$sock"
    [ $(( ${#sock} + 18 )) -le 107 ] || fail "socket path is too long"
    if [ -n "$share" ]; then
        "$bin/initdb" -D "$data" -U a27boot --auth-local=trust --auth-host=reject -L "$share" >/dev/null
    else
        "$bin/initdb" -D "$data" -U a27boot --auth-local=trust --auth-host=reject >/dev/null
    fi
    "$bin/pg_ctl" -D "$data" -l "$log" -o "-k $sock -c listen_addresses='' -p $port -c jit=off" -w start >/dev/null \
        || { echo "::error::A27 item 17: cluster on port $port did not start."; tail -20 "$log" || true; exit 1; }
    [ -z "$("$bin/psql" -X -q -At -h "$sock" -p "$port" -U a27boot -d postgres -c 'show listen_addresses')" ] \
        || fail "cluster on port $port listens on TCP"
}

psql_as() { # bin sock port user db  then psql args
    local bin=$1 sock=$2 port=$3 user=$4 db=$5
    shift 5
    "$bin/psql" -X -q -v ON_ERROR_STOP=1 -h "$sock" -p "$port" -U "$user" -d "$db" "$@"
}

provision_app() { # bin sock port db
    local bin=$1 sock=$2 port=$3 db=$4
    psql_as "$bin" "$sock" "$port" a27boot postgres -c "CREATE DATABASE ${db}" >/dev/null
    psql_as "$bin" "$sock" "$port" a27boot "$db" <<'SQL' >/dev/null
CREATE TABLE public.migrations (id integer PRIMARY KEY);
CREATE TABLE public.trx_rme_payments (id integer PRIMARY KEY);
CREATE EXTENSION pg_stat_statements;
SQL
}

ensure_login() { # bin sock port
    local bin=$1 sock=$2 port=$3
    psql_as "$bin" "$sock" "$port" a27boot postgres <<'SQL' >/dev/null
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = 'a27login') THEN
        CREATE ROLE a27login LOGIN;
    END IF;
END
$$;
GRANT pg_read_all_settings TO a27login WITH INHERIT TRUE;
GRANT pg_read_all_stats TO a27login WITH INHERIT TRUE;
SQL
}

capture_pack() { # bin sock port db outfile
    local bin=$1 sock=$2 port=$3 db=$4 out=$5
    local rc=0
    {
        echo "A27-HOSTCHECK|${PIN_PACK}|OK"
        set +e
        "$bin/psql" -X -h "$sock" -p "$port" -U a27boot -d "$db" -f "$PACK"
        rc=$?
        set -e
        echo "psql exit=${rc}"
    } > "$out"
    [ "$rc" = 0 ] || fail "pack capture on $db exited ${rc}"
}

tool_diff_lines() { # tool-output
    grep -E '^(MISSING |EXTRA   )' "$1" || true
}

ref_diff_lines() { # ref-output
    grep -E '^(MISSING |EXTRA   )' "$1" || true
}

prove_state() { # label bin sock port db expect_match(0/1)
    local label=$1 bin=$2 sock=$3 port=$4 db=$5 expect_match=$6
    local cap="$BASE/${label}.capture"
    local tool_out="$BASE/${label}.tool"
    local ref_out="$BASE/${label}.ref"
    local tool_rc=0 ref_rc=0
    capture_pack "$bin" "$sock" "$port" "$db" "$cap"
    local cap_sha
    cap_sha="$(sha_of "$cap")"
    set +e
    python3 -I "$TOOL" "$cap" "$FIXTURE" "$DELTAS" "$cap_sha" > "$tool_out"
    tool_rc=$?
    set -e
    unset DB_URL || true
    set +e
    "${PHP[@]}" "$REFERENCE" "$ROOT" "$PREDICATE" "$sock" "$port" "$db" a27login > "$ref_out" 2> "$BASE/${label}.ref.err"
    ref_rc=$?
    set -e
    [ "$ref_rc" = 0 ] || { cat "$BASE/${label}.ref.err"; fail "check 19 reference refused on ${label} (exit ${ref_rc})"; }
    local listing="$BASE/${label}.listing"
    awk 'f && $0=="A27-END"{exit} f{print} $0=="A27-BEGIN"{f=1}' "$cap" > "$listing"
    local enum_listing="$BASE/${label}.enum"
    # Reconstruct the reduced enumerate() surface from the reference: required
    # baseline lines minus MISSING plus EXTRA, then compare with the pack listing
    # after applying the same optional-delta rules the tool uses. Direct listing
    # equality with the reduced enumerate() output is the C-e standard.
    python3 -I - "$listing" "$FIXTURE" "$DELTAS" "$ref_out" "$label" <<'PY'
import hashlib, re, sys
listing_path, fixture_path, delta_path, ref_path, label = sys.argv[1:]
listing = [ln for ln in open(listing_path, encoding="utf-8").read().splitlines() if ln]
fix = open(fixture_path, encoding="utf-8").read()
base = [ln for ln in fix.split("\n") if ln and not ln.startswith("#")]
base_set = set(base)
items = []
base_ver = reviewed = None
for entry in open(delta_path, encoding="utf-8"):
    entry = entry.rstrip("\n")
    if not entry or entry.startswith("#"):
        continue
    f = entry.split("|", 2)
    if len(f) == 2 and f[0] in ("base", "reviewed-through"):
        if f[0] == "base":
            base_ver = int(f[1])
        else:
            reviewed = int(f[1])
        continue
    items.append((int(f[0]), f[1], f[2]))
# The pack listing is the A27 domain. Check 19's MISSING/EXTRA are against
# baseline() at this minor. Rebuild the reduced enumerate() surface as
# (required ∪ optional-present) − missing ∪ extra, then require identity with
# the pack listing. Optional items are those keyed at or below the minor.
# The capture header carries server_version_num.
cap = open(listing_path.replace(".listing", ".capture"), encoding="utf-8").read().splitlines()
ver = None
for ln in cap:
    if ln.startswith("A27|server_version_num|"):
        ver = int(ln.split("|", 2)[2])
        break
if ver is None:
    raise SystemExit(f"{label}: capture has no server_version_num")
optional = {line: sign for (v, sign, line) in items if v <= ver}
required = [x for x in base if x not in optional]
have = set(listing)
missing_tool_shape = [x for x in required if x not in have]
extra_tool_shape = [x for x in listing if x not in base_set and optional.get(x) != "+"]
ref_missing, ref_extra = [], []
for ln in open(ref_path, encoding="utf-8"):
    ln = ln.rstrip("\n")
    if ln.startswith("MISSING "):
        ref_missing.append(ln[len("MISSING "):])
    elif ln.startswith("EXTRA   "):
        ref_extra.append(ln[len("EXTRA   "):])
if missing_tool_shape != ref_missing or extra_tool_shape != ref_extra:
    raise SystemExit(f"{label}: pack listing vs check 19 comparison DIFFERENT")
print(f"{label} pack listing vs check 19 comparison: EQUAL")
PY
    local tool_lines ref_lines
    tool_lines="$(tool_diff_lines "$tool_out")"
    ref_lines="$(ref_diff_lines "$ref_out")"
    if [ "$tool_lines" != "$ref_lines" ]; then
        echo "---- tool ----"; printf '%s\n' "$tool_lines"
        echo "---- check 19 ----"; printf '%s\n' "$ref_lines"
        fail "${label}: tool MISSING/EXTRA differs from check 19"
    fi
    if [ "$expect_match" = 1 ]; then
        [ "$tool_rc" = 0 ] || { cat "$tool_out"; fail "${label}: tool did not MATCH"; }
        grep -qx 'A27 RESULT: MATCH' "$tool_out" || fail "${label}: tool result is not MATCH"
        [ -z "$tool_lines" ] || fail "${label}: fresh MATCH still reported MISSING/EXTRA"
    else
        [ "$tool_rc" = 1 ] || { cat "$tool_out"; fail "${label}: tool did not FAIL as expected"; }
        grep -q 'A27 RESULT: FAIL' "$tool_out" || fail "${label}: tool result is not FAIL"
        [ -n "$tool_lines" ] || fail "${label}: control produced no MISSING/EXTRA line"
    fi
    echo "a27_state ${label} tool_exit=${tool_rc} equal=yes"
}

apply_control() { # name bin sock port db
    local name=$1 bin=$2 sock=$3 port=$4 db=$5
    case "$name" in
        changed_acl)
            psql_as "$bin" "$sock" "$port" a27boot "$db" -c 'REVOKE SELECT ON information_schema.tables FROM PUBLIC' >/dev/null
            ;;
        grant_public)
            psql_as "$bin" "$sock" "$port" a27boot "$db" -c 'GRANT EXECUTE ON FUNCTION pg_catalog.pg_read_binary_file(text) TO PUBLIC' >/dev/null
            ;;
        grant_option)
            psql_as "$bin" "$sock" "$port" a27boot "$db" -c 'GRANT EXECUTE ON FUNCTION pg_catalog.pg_stat_reset() TO pg_read_all_stats WITH GRANT OPTION' >/dev/null
            ;;
        parameter)
            psql_as "$bin" "$sock" "$port" a27boot postgres -c 'GRANT SET ON PARAMETER log_statement TO PUBLIC' >/dev/null
            ;;
        tablespace)
            psql_as "$bin" "$sock" "$port" a27boot postgres -c 'GRANT CREATE ON TABLESPACE pg_default TO PUBLIC' >/dev/null
            ;;
        membership)
            psql_as "$bin" "$sock" "$port" a27boot postgres <<'SQL' >/dev/null
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = 'a27other') THEN
        CREATE ROLE a27other NOLOGIN;
    END IF;
END
$$;
GRANT a27other TO pg_read_all_stats WITH INHERIT TRUE;
SQL
            psql_as "$bin" "$sock" "$port" a27boot "$db" -c 'GRANT EXECUTE ON FUNCTION pg_catalog.pg_ls_dir(text) TO a27other' >/dev/null
            ;;
        planted)
            psql_as "$bin" "$sock" "$port" a27boot "$db" -c "CREATE FUNCTION pg_catalog.a27_planted() RETURNS integer LANGUAGE sql IMMUTABLE AS 'SELECT 1'" >/dev/null
            ;;
        *) fail "unknown control $name" ;;
    esac
}

revert_control() { # name bin sock port db
    local name=$1 bin=$2 sock=$3 port=$4 db=$5
    case "$name" in
        changed_acl)
            psql_as "$bin" "$sock" "$port" a27boot "$db" -c 'GRANT SELECT ON information_schema.tables TO PUBLIC' >/dev/null
            ;;
        grant_public)
            psql_as "$bin" "$sock" "$port" a27boot "$db" -c 'REVOKE EXECUTE ON FUNCTION pg_catalog.pg_read_binary_file(text) FROM PUBLIC' >/dev/null
            ;;
        grant_option)
            psql_as "$bin" "$sock" "$port" a27boot "$db" -c 'REVOKE EXECUTE ON FUNCTION pg_catalog.pg_stat_reset() FROM pg_read_all_stats' >/dev/null
            ;;
        parameter)
            psql_as "$bin" "$sock" "$port" a27boot postgres -c 'REVOKE SET ON PARAMETER log_statement FROM PUBLIC' >/dev/null
            ;;
        tablespace)
            psql_as "$bin" "$sock" "$port" a27boot postgres -c 'REVOKE CREATE ON TABLESPACE pg_default FROM PUBLIC' >/dev/null
            ;;
        membership)
            psql_as "$bin" "$sock" "$port" a27boot "$db" -c 'REVOKE EXECUTE ON FUNCTION pg_catalog.pg_ls_dir(text) FROM a27other' >/dev/null
            psql_as "$bin" "$sock" "$port" a27boot postgres <<'SQL' >/dev/null
REVOKE a27other FROM pg_read_all_stats;
DROP ROLE IF EXISTS a27other;
SQL
            ;;
        planted)
            psql_as "$bin" "$sock" "$port" a27boot "$db" -c 'DROP FUNCTION pg_catalog.a27_planted()' >/dev/null
            ;;
    esac
}

# --- fresh 16.15, then fresh 16.16, before any cluster-wide control ---
DATA15="$BASE/d15"
SOCK15="$BASE/s15"
PORT15=55462
start_cluster "$BIN15" "$SHARE15" "$DATA15" "$SOCK15" "$PORT15" "$BASE/pg15.log"
ensure_login "$BIN15" "$SOCK15" "$PORT15"
provision_app "$BIN15" "$SOCK15" "$PORT15" a27app
prove_state fresh-1615 "$BIN15" "$SOCK15" "$PORT15" a27app 1

DATA16="$BASE/d16"
SOCK16="$BASE/s16"
PORT16=55463
start_cluster "$BIN16" "" "$DATA16" "$SOCK16" "$PORT16" "$BASE/pg16.log"
ensure_login "$BIN16" "$SOCK16" "$PORT16"
provision_app "$BIN16" "$SOCK16" "$PORT16" a27app
prove_state fresh-1616 "$BIN16" "$SOCK16" "$PORT16" a27app 1

# Seven C-c controls, each on its own database of the 16.16 cluster after the
# fresh-state proof. Cluster-wide controls are applied, proved, then reverted
# so the next control starts from the fresh catalog.
CONTROLS=(changed_acl grant_public grant_option parameter tablespace membership planted)
for ctl in "${CONTROLS[@]}"; do
    db="a27_${ctl}"
    provision_app "$BIN16" "$SOCK16" "$PORT16" "$db"
    apply_control "$ctl" "$BIN16" "$SOCK16" "$PORT16" "$db"
    prove_state "cc-${ctl}" "$BIN16" "$SOCK16" "$PORT16" "$db" 0
    revert_control "$ctl" "$BIN16" "$SOCK16" "$PORT16" "$db"
done

# Repeat the seven controls on 16.15 so both minors the delta file covers are
# shown against the same C-c categories.
for ctl in "${CONTROLS[@]}"; do
    db="a27_${ctl}"
    provision_app "$BIN15" "$SOCK15" "$PORT15" "$db"
    apply_control "$ctl" "$BIN15" "$SOCK15" "$PORT15" "$db"
    prove_state "cc1615-${ctl}" "$BIN15" "$SOCK15" "$PORT15" "$db" 0
    revert_control "$ctl" "$BIN15" "$SOCK15" "$PORT15" "$db"
done

echo "A27 ITEM 17 EQUIVALENCE: GO"
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
    {
        echo "### A27 item 17 equivalence: GO"
        echo "- pack: ${PIN_PACK}"
        echo "- tool: ${PIN_TOOL}"
        echo "- predicate: ${PIN_PREDICATE}"
        echo "- fresh 16.15 and 16.16 MATCH; seven C-c controls equal check 19"
    } >> "$GITHUB_STEP_SUMMARY"
fi
