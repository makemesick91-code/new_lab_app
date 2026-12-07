#!/usr/bin/env bash
#
# R6-B6-REOPEN-1 T8 — S-UNIT-ENV gate (validation branch validation/r6-b6-reopen-1-t8 only). TEST TOOLING on a
# disposable GitHub-hosted runner, after provision-drill-host.sh. Synthetic data only: the archives are built here
# from a throwaway decoy cluster, or are repository fixtures.
#
# Drives the INSTALLED root supervisor's `inspect` mode (the drill host's DynamicUser system unit) exactly as the
# drill runner account does (`sudo -n -u dmsdrill-runner sudo -n <supervisor> inspect dmsinspect-<12 hex>`), and checks
# what the unit's environment and bounds produce (68k: "the inspection unit under DynamicUser exports TZ=UTC /
# LC_ALL=C; @@DEFACL bounded and refused above its cap"):
#   U1  the installed inspection script exports TZ=UTC and LC_ALL=C (static, root-owned copy)
#   U2  the listing's "Archive created at" line equals the UTC rendering, with the host's zone set to UTC+8
#   U3  the unit's byte count of multibyte data equals the C-locale (byte) count computed on the host
#   U4  exactly the unit cap of DEFAULT ACL entries: INSPECT ok, @@END, one @@DEFACL section per entry
#   U5  one entry above the unit cap: refused (INSPECT defacl_too_many), no @@END, non-zero exit
#   U6  one DEFAULT ACL text above its byte cap: refused (INSPECT defacl_too_large), no @@END, non-zero exit
# Usage: s-unit-env-gate.sh <out dir>.  Exit 0 only when no check failed.
set -uo pipefail
OUT="$(mkdir -p "${1:?out dir}" && cd "$1" && pwd)"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../../.." && pwd)"
[ -n "${GITHUB_ACTIONS:-}" ] && [ "${RUNNER_ENVIRONMENT:-}" = github-hosted ] || { echo "refusing: GitHub-hosted runner only"; exit 2; }
# shellcheck source=/dev/null
. "$REPO/scripts/lib/restore-archive.sh"
PGBIN=/usr/lib/postgresql/16/bin
L=/usr/local/lib/dms-restore-drill
SUP="$L/supervisor/restore-drill-supervisor.sh"
RESULTS="$OUT/results-s-unit-env.txt"
: > "$RESULTS"
PASS=0; FAIL=0
check() { if [ "$3" -eq 0 ]; then PASS=$((PASS + 1)); echo "PASS   $1  $2  [$4]" >> "$RESULTS"; else FAIL=$((FAIL + 1)); echo "FAIL   $1  $2  [$4]" >> "$RESULTS"; fi; }
W="$(mktemp -d)"; SOCK="$W/sock"; PORT=55491
cleanup() { "$PGBIN/pg_ctl" -D "$W/data" -m immediate stop > /dev/null 2>&1 || true; rm -rf -- "$W"; }
trap cleanup EXIT

# inspect <archive> <label>: the supervisor's DynamicUser unit, called as the drill runner; stream in <label>.raw
inspect() {
  local n rc
  n="dmsinspect-$(od -An -N6 -tx1 /dev/urandom | tr -d ' \n')"
  sudo -n -u dmsdrill-runner -- sudo -n -- "$SUP" inspect "$n" < "$1" > "$OUT/$2.raw" 2> "$OUT/$2.err"; rc=$?
  echo "$rc" > "$OUT/$2.rc"
  echo "$rc"
}
first() { head -n 1 "$OUT/$1.raw"; }
last() { tail -n 1 "$OUT/$1.raw"; }
section() { awk -v s="@@$2" '$0 == s { on = 1; next } /^@@/ { on = 0 } on' "$OUT/$1.raw"; }

# --- U1: the installed inspection script --------------------------------------------------------------------------
lib="$L/supervisor/lib/restore-archive.sh"
check U1 "the installed (root-owned) inspection script exports TZ=UTC and LC_ALL=C" \
  "$([ "$(stat -c %u -- "$lib")" = 0 ] && grep -qx 'export TZ=UTC' "$lib" && grep -qx 'export LC_ALL=C' "$lib"; echo $?)" "$(stat -c '%U %a' -- "$lib")"

# --- Synthetic archives from a throwaway cluster ------------------------------------------------------------------
mkdir -m 0700 "$SOCK"
"$PGBIN/initdb" -D "$W/data" -U envgate_super --auth=trust -E UTF8 --locale=C.UTF-8 > "$OUT/initdb.log" 2>&1
"$PGBIN/pg_ctl" -D "$W/data" -l "$OUT/pg.log" -w -o "-k $SOCK -c listen_addresses= -p $PORT" start > /dev/null
q() { "$PGBIN/psql" -X -q -v ON_ERROR_STOP=1 -h "$SOCK" -p "$PORT" -U envgate_super -d "$1" -c "$2" > /dev/null; }
dump() { "$PGBIN/pg_dump" -Fc -h "$SOCK" -p "$PORT" -U envgate_super -d "$1" -f "$W/$1.dump"; }
cap="$DMS_ARCHIVE_DEFACL_UNIT_MAX_ENTRIES"
for db in defacl_cap defacl_over defacl_big multibyte; do q postgres "CREATE DATABASE $db"; done
for i in $(seq 1 $((cap + 1))); do
  q postgres "CREATE ROLE gr_$i"
  q defacl_over "ALTER DEFAULT PRIVILEGES FOR ROLE gr_$i IN SCHEMA public GRANT SELECT ON TABLES TO PUBLIC"
  [ "$i" -le "$cap" ] && q defacl_cap "ALTER DEFAULT PRIVILEGES FOR ROLE gr_$i IN SCHEMA public GRANT SELECT ON TABLES TO PUBLIC"
done
q postgres "CREATE ROLE big_owner"
grantees=""
for k in $(seq 1 60); do
  g="$(printf 'grantee_%s_%02d' "$(printf 'x%.0s' {1..48})" "$k")"
  q postgres "CREATE ROLE $g"; grantees="${grantees:+$grantees, }$g"
done
q defacl_big "ALTER DEFAULT PRIVILEGES FOR ROLE big_owner IN SCHEMA public GRANT SELECT ON TABLES TO $grantees"
q multibyte "CREATE TABLE t (v text); INSERT INTO t SELECT repeat(U&'\\00E9\\4E2D', 40) FROM generate_series(1, 500)"
for db in defacl_cap defacl_over defacl_big multibyte; do dump "$db"; done

# --- U2: the listing's zone, with the host on UTC+8 ---------------------------------------------------------------
sudo ln -sf /usr/share/zoneinfo/Asia/Makassar /etc/localtime
rc="$(inspect "$REPO/tests/Fixtures/restore-drill/clean.dump" clean)"
unit="$(section clean TOC | grep -m1 'Archive created at ')"
utc="$(TZ=UTC LC_ALL=C "$PGBIN/pg_restore" -l "$REPO/tests/Fixtures/restore-drill/clean.dump" | grep -m1 'Archive created at ')"
wita="$(TZ=Asia/Makassar LC_ALL=C "$PGBIN/pg_restore" -l "$REPO/tests/Fixtures/restore-drill/clean.dump" | grep -m1 'Archive created at ')"
host_zone="$(date +%z)"
sudo ln -sf /usr/share/zoneinfo/Etc/UTC /etc/localtime
check U2 "with the host zone at UTC+8, the unit renders the listing in UTC (INSPECT ok, @@END)" \
  "$([ "$rc" = 0 ] && [ "$(first clean)" = 'INSPECT ok' ] && [ "$(last clean)" = '@@END' ] && [ -n "$unit" ] && [ "$unit" = "$utc" ] && [ "$host_zone" = +0800 ]; echo $?)" \
  "rc=$rc host_zone=$host_zone unit='${unit#; }' utc='${utc#; }' utc8='${wita#; }' utc8_differs=$([ "$wita" != "$utc" ] && echo yes || echo no)"

# --- U3: bytes, not characters ------------------------------------------------------------------------------------
rc="$(inspect "$W/multibyte.dump" multibyte)"
awk_bin="$(dms_archive_awk_binary)"
dms_archive_count_program > "$W/count.awk"
"$PGBIN/pg_restore" --section=data --restrict-key=dmsinspect0 -f - "$W/multibyte.dump" 2> /dev/null | LC_ALL=C "$awk_bin" -v bytes_out="$W/bytes.c" -f "$W/count.awk" > /dev/null
"$PGBIN/pg_restore" --section=data --restrict-key=dmsinspect0 -f - "$W/multibyte.dump" 2> /dev/null | LC_ALL=C.UTF-8 "$awk_bin" -v bytes_out="$W/bytes.utf8" -f "$W/count.awk" > /dev/null
ub="$(section multibyte BYTES | head -n 1)"; cb="$(cat "$W/bytes.c")"; u8="$(cat "$W/bytes.utf8")"
check U3 "the unit counts multibyte data in bytes (equal to the host's LC_ALL=C count)" \
  "$([ "$rc" = 0 ] && [ "$(first multibyte)" = 'INSPECT ok' ] && [ "$(last multibyte)" = '@@END' ] && [ -n "$ub" ] && [ "$ub" = "$cb" ]; echo $?)" \
  "rc=$rc awk=$awk_bin unit=$ub c=$cb c_utf8=$u8 locale_discriminates=$([ "$cb" != "$u8" ] && echo yes || echo no)"

# --- U4..U6: the DEFAULT ACL bounds of the unit -------------------------------------------------------------------
rc="$(inspect "$W/defacl_cap.dump" defacl_cap)"
n="$(grep -c '^@@DEFACL [0-9]*$' "$OUT/defacl_cap.raw")"
check U4 "exactly ${cap} DEFAULT ACL entries (the unit cap): INSPECT ok, @@END, ${cap} @@DEFACL sections" \
  "$([ "$rc" = 0 ] && [ "$(first defacl_cap)" = 'INSPECT ok' ] && [ "$(last defacl_cap)" = '@@END' ] && [ "$n" = "$cap" ]; echo $?)" "rc=$rc sections=$n"
rc="$(inspect "$W/defacl_over.dump" defacl_over)"
check U5 "$((cap + 1)) DEFAULT ACL entries: refused inside the unit (defacl_too_many), no @@END" \
  "$([ "$rc" != 0 ] && [ "$(first defacl_over)" = 'INSPECT defacl_too_many' ] && ! grep -qx '@@END' "$OUT/defacl_over.raw"; echo $?)" "rc=$rc first='$(first defacl_over)'"
big="$("$PGBIN/pg_restore" -l "$W/defacl_big.dump" | grep -E '^[0-9]+; 826 [0-9]+ DEFAULT ACL ' | head -n 1 > "$W/big.list"; "$PGBIN/pg_restore" -L "$W/big.list" -f - "$W/defacl_big.dump" | wc -c)"
rc="$(inspect "$W/defacl_big.dump" defacl_big)"
check U6 "a DEFAULT ACL text of ${big} bytes (cap ${DMS_ARCHIVE_DEFACL_TEXT_MAX_BYTES}): refused inside the unit (defacl_too_large), no @@END" \
  "$([ "$big" -gt "$DMS_ARCHIVE_DEFACL_TEXT_MAX_BYTES" ] && [ "$rc" != 0 ] && [ "$(first defacl_big)" = 'INSPECT defacl_too_large' ] && ! grep -qx '@@END' "$OUT/defacl_big.raw"; echo $?)" "rc=$rc first='$(first defacl_big)'"

# The raw streams carry only synthetic listings; keep the decisions, drop the bodies.
for f in clean multibyte defacl_cap defacl_over defacl_big; do head -n 1 "$OUT/$f.raw" > "$OUT/$f.first"; tail -n 1 "$OUT/$f.raw" > "$OUT/$f.last"; done
echo "TOTAL pass=${PASS} fail=${FAIL}" >> "$RESULTS"
cat "$RESULTS"
[ "$FAIL" -eq 0 ] && echo "S-UNIT-ENV GO" || echo "S-UNIT-ENV FAIL"
[ "$FAIL" -eq 0 ]
