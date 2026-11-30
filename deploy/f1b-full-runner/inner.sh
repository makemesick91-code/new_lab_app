#!/usr/bin/env bash
# F1-B full-pass harness — runs INSIDE the disposable, network-isolated systemd-nspawn container, as root.
#
# Synthetic only. Every account, key, approval, database and secret below is generated here, per run. The trees
# that run come from the git OBJECTS of the tested commit (R1, F1B_TESTED_SHA) and the earlier release (R0 = b560005c)
# in the local bare origin; the synthetic commits S1..S3 carry exactly R1's tree. No repository script is edited,
# stubbed, wrapped or bypassed: the deploy runner, the approval submission and the rollback run as whole programs,
# with the environment the operator entrypoint gives them. Production identity values (hostname, address, domain,
# pinned host-key fingerprint, paths, account names) are read from R1's deploy/production-host.conf and
# deploy/runtime-identity.conf. Secret values are never printed; the leak scan reports names and counts only.
#
# Output: /f1b/out/inner.log (stdout), /f1b/out/evidence/* and /f1b/out/inner.rc.
#
# Modes (refs.env F1B_MODE):
#   evidence  R1 is the code under test itself. The host presents production's PUBLIC host key only when the owner
#             supplied it (D-12 (a), d12.state MATCH); then P10 runs the full deploy runner. Otherwise a synthetic
#             host key is presented and F1B-3 is NOT RUN, exactly as before.
#   selftest  MACHINERY SELF-TEST — NON-EVIDENCE. R0/R1 are copies whose authority is re-pinned to a throwaway public
#             key; their trees differ from the code under test by that one line. Used only to debug the origin,
#             contract-2 and runner path before D-12. Nothing it produces is F1B evidence.
set -uo pipefail
umask 022
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin LANG=C.UTF-8
OUT=/f1b/out
EV="$OUT/evidence"
H=/f1b/harness
mkdir -p "$EV"
: > "$EV/results.txt"
echo 1 > "$OUT/inner.rc"
SAFE_PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin
OPENV=(/usr/bin/env -i "PATH=${SAFE_PATH}" HOME=/root USER=root LOGNAME=root SHELL=/usr/bin/bash LANG=C.UTF-8)

# ── refs and authority ──────────────────────────────────────────────────────
# shellcheck disable=SC1091
. /srv/f1b/refs.env
ORIGIN=/srv/f1b/origin.git
G() { git -C "$ORIGIN" "$@"; }
R0="$F1B_R0"; R1="$F1B_R1"; S1="$F1B_S1"; S2="$F1B_S2"; S3="$F1B_S3"; S4="$F1B_S4"; S5="$F1B_S5"
F1B_MODE="${F1B_MODE:-evidence}"
# D-12 (a): written on the runner by d12-hostkey.sh before the boot (evidence mode only).
D12_STATE="$(head -n 1 /srv/f1b/d12.state 2>/dev/null || echo ABSENT)"
G show "${R1}:deploy/production-host.conf" > /root/f1b-authority.conf
G show "${R1}:deploy/runtime-identity.conf" > /root/f1b-identity.conf
av() { grep -E "^$1=" /root/f1b-authority.conf | tail -n 1 | cut -d= -f2- | sed 's/^"//; s/"$//'; }
iv() { ( set +u; . /root/f1b-identity.conf; eval "printf '%s' \"\${$1:-}\"" ); }
APP="$(av DMS_PRODUCTION_APP_DIR)"
PROD_HOST="$(av DMS_PRODUCTION_HOSTNAME)"
PROD_ADDR="$(av DMS_PRODUCTION_ADDRESS)"
PROD_DOMAIN="$(av DMS_PRODUCTION_DOMAIN)"
LEGACY_ADDRS="$(av DMS_FROZEN_LEGACY_ADDRESSES)"
LEGACY_HOSTS="$(av DMS_FROZEN_LEGACY_HOSTNAMES)"
ADMIN="$(av DMS_PRODUCTION_ADMIN_USER)"
BUILD="$(av DMS_PRODUCTION_BUILD_USER)"
BUILD_HOME="$(av DMS_PRODUCTION_BUILD_HOME)"
ANCHOR="$(av DMS_PRODUCTION_RELEASE_TRUST_ANCHOR)"
HOSTKEY_FILE="$(av DMS_PRODUCTION_HOST_KEY_FILE)"
PINNED_FP="$(av DMS_PRODUCTION_HOST_KEY_SHA256)"
REPO="$(av DMS_PRODUCTION_REPOSITORY)"
EVID_DIR="$(av DMS_PRODUCTION_DEPLOY_EVIDENCE_DIR)"
STORE="$(av DMS_PRODUCTION_RELEASE_APPROVAL_STORE)"
APPROVER="$(av DMS_PRODUCTION_RELEASE_APPROVERS)"
RT="$(iv DMS_RUNTIME_USER)"
RG="$(iv DMS_RUNTIME_GROUP)"
PRIVATE="$(iv DMS_PRIVATE_PATHS)"
FPM_POOL_FILE="$(iv DMS_FPM_POOL_FILE)"
FPM_DEFAULT="$(iv DMS_FPM_DEFAULT_POOL_FILE)"
FPM_SOCKET="$(iv DMS_FPM_SOCKET)"
NGINX_SITE="$(iv DMS_NGINX_SITE)"
QUEUE_UNIT="$(iv DMS_QUEUE_SERVICE)"
QUEUE_SRC="$(iv DMS_QUEUE_UNIT_SOURCE)"
BG_SERVICES="$(iv DMS_BACKGROUND_SERVICES)"
CO=f1bco; MIG=f1bmig; PRIM=f1bprim; OWNER=f1bowner
RELEASE_ID=f1b-synthetic-release-1
DB_NAME=dms_f1b; DB_USER=dms_f1b_rt
SWITCH_FILE=/etc/dms-r6/migrator.conf
SECRETS=/root/f1b-secrets

# ── result accounting ───────────────────────────────────────────────────────
RES=0
declare -A CP=() CF=() CN=()
pass()  { echo "PASS  $*" | tee -a "$EV/results.txt"; }
fail()  { echo "FAIL  $*" | tee -a "$EV/results.txt"; RES=1; }
note()  { echo "NOTE  $*" | tee -a "$EV/results.txt"; }
phase() { echo; echo "######## $* ($(date -u +%FT%TZ))"; echo "## $*" >> "$EV/results.txt"; }
crit()  { # crit <criterion> pass|fail|notrun <message>
  local c="$1" r="$2"; shift 2
  case "$r" in
    pass) CP[$c]=$(( ${CP[$c]:-0} + 1 )); pass "[$c] $*" ;;
    fail) CF[$c]=$(( ${CF[$c]:-0} + 1 )); fail "[$c] $*" ;;
    *)    CN[$c]=$(( ${CN[$c]:-0} + 1 )); note "[$c] NOT RUN — $*" ;;
  esac
}
ok_if() { # ok_if <criterion> <message> <command...>  (PASS when the command succeeds)
  local c="$1" m="$2"; shift 2
  if "$@" >/dev/null 2>&1; then crit "$c" pass "$m"; else crit "$c" fail "$m"; fi
}
harness_abort() {
  echo "HARNESS ERROR: $*" | tee -a "$EV/results.txt"
  stop_bg
  echo 3 > "$OUT/inner.rc"
  exit 3
}
setup() { echo "+ $*"; "$@" || harness_abort "setup step failed: $*"; }

# ── helpers ─────────────────────────────────────────────────────────────────
as_user() { local u="$1"; shift; ( cd / && env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin runuser -u "$u" -- "$@" ) </dev/null; }
as_rt() { ( cd "$APP" && GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=safe.directory GIT_CONFIG_VALUE_0="$APP" dms_privsep_as_runtime "$RT" "$@" ); }
mode_of() { stat -c '%a' -- "$1" 2>/dev/null || echo absent; }
own_of()  { stat -c '%U:%G' -- "$1" 2>/dev/null || echo absent; }
head_of() { git -C "$APP" rev-parse --verify HEAD 2>/dev/null; }
MON_PID=""; SAMP_PID=""
start_monitor() { setsid bash "$H/monitor.sh" "$EV/isolation-monitor.log" 10 & MON_PID=$!; }
SAMP_STOP=/run/f1b-sampler.stop
sampler_start() { SAMP_LOG="$EV/modes-$1.log"; : > "$SAMP_LOG"; rm -f "$SAMP_STOP"; setsid bash "$H/sampler.sh" "$SAMP_LOG" "$APP" "$SAMP_STOP" & SAMP_PID=$!; sleep 0.5; }
sampler_stop()  { # the stop file; at most 5 s for a clean stop, then the sampler's whole process group is killed
  local i
  if [ -n "$SAMP_PID" ]; then
    : > "$SAMP_STOP"
    for i in $(seq 1 100); do kill -0 "$SAMP_PID" 2>/dev/null || break; sleep 0.05; done
    if kill -0 "$SAMP_PID" 2>/dev/null; then
      kill -KILL -- "-$SAMP_PID" 2>/dev/null; echo "NOTE  sampler ${SAMP_LOG##*/} did not stop on its stop file; its process group was killed" | tee -a "$EV/results.txt"
    fi
    wait "$SAMP_PID" 2>/dev/null
  fi
  rm -f "$SAMP_STOP"; SAMP_PID=""
}
stop_bg() { sampler_stop; [ -n "$MON_PID" ] && kill -TERM -- "-$MON_PID" 2>/dev/null; MON_PID=""; }

layout_line() {
  printf 'bootstrap %s %s | bootstrap/cache %s %s | config.php %s %s | .env %s %s\n' \
    "$(own_of "$APP/bootstrap")" "$(mode_of "$APP/bootstrap")" \
    "$(own_of "$APP/bootstrap/cache")" "$(mode_of "$APP/bootstrap/cache")" \
    "$(own_of "$APP/bootstrap/cache/config.php")" "$(mode_of "$APP/bootstrap/cache/config.php")" \
    "$(own_of "$APP/.env")" "$(mode_of "$APP/.env")"
}
layout_ok() { # the production layout of Pack 62 §2.2
  [ "$(own_of "$APP/bootstrap")" = "root:root" ] && [ "$(mode_of "$APP/bootstrap")" = 755 ] \
    && [ "$(own_of "$APP/bootstrap/cache")" = "${RT}:${RG}" ] && [ "$(mode_of "$APP/bootstrap/cache")" = 2770 ] \
    && [ "$(own_of "$APP/bootstrap/cache/config.php")" = "${RT}:${RG}" ] && [ "$(mode_of "$APP/bootstrap/cache/config.php")" = 640 ] \
    && [ "$(own_of "$APP/.env")" = "root:${RG}" ] && [ "$(mode_of "$APP/.env")" = 640 ]
}
# eval_modes <sampler log> → prints a summary; fails on any observed config.php wider than 0640 or a directory
# other than 2770 owned by the runtime, or when config.php was never observed. Observations of a config.php that
# existed BEFORE the run (up to the run's first DELETE of it) are reported separately as the inherited state;
# everything from that DELETE on is what the run itself produced.
eval_modes() {
  awk -v rt="${RT}:${RG}" '
    function filemode_ok(m) { return (m ~ /^[0246][04]0$/) }
    function fields(  i) { d = "?"; f = "?"; for (i = 1; i <= NF; i++) { if ($i ~ /^D=/) d = substr($i, 3); if ($i ~ /^F=/) f = substr($i, 3) } }
    NR == FNR { if ($1 == "I" && $4 == "config.php" && $3 ~ /DELETE/ && cut == "") cut = $2; next }
    {
      fields(); name = ($1 == "I") ? $4 : "config.php"; n++;
      pre = (cut != "" && $2 < cut);
      split(d, dd, ":");
      if (!(d == "absent" || (dd[1] == "2770" && dd[2] ":" dd[3] == rt))) { if (pre) { prebad++ } else { bad++; print "VIOLATION dir: " $0 } }
      if (name == "config.php" && f != "absent") {
        split(f, ff, ":");
        if (pre) { pseen++; pmodes[ff[1]]++; if (!filemode_ok(ff[1]) || ff[2] ":" ff[3] != rt) prebad++; next }
        seen++; modes[ff[1]]++;
        if (!filemode_ok(ff[1]) || ff[2] ":" ff[3] != rt) { bad++; print "VIOLATION config.php: " $0 }
      }
    }
    END {
      printf "samples=%d config.php-observations=%d violations=%d modes-seen:", n, seen, bad + 0;
      for (m in modes) printf " %s(x%d)", m, modes[m];
      printf " | inherited-before-the-run: %d observation(s)", pseen + 0;
      for (m in pmodes) printf " %s(x%d)", m, pmodes[m];
      if (prebad) printf " (%d wider than 0640/2770)", prebad;
      printf "\n";
      exit (bad > 0 || seen == 0) ? 1 : 0
    }' "$1" "$1"
}

# denial_battery <criterion> <account>... : the account cannot stat, read or include config.php, list the cache,
# or read the environment file. stdout of every probe goes to /dev/null: nothing secret can reach the evidence.
denial_battery() {
  local c="$1" u cfg="$APP/bootstrap/cache/config.php" f="$EV/denials.txt" e
  shift
  for u in "$@"; do
    id "$u" >/dev/null 2>&1 || continue
    {
      echo "== $(date -u +%FT%TZ) account ${u}: $(id "$u")"
      echo "stat config.php: $(as_user "$u" stat -c %a "$cfg" 2>&1 >/dev/null; echo "rc=$?")"
      echo "cat config.php: $(as_user "$u" cat "$cfg" 2>&1 >/dev/null; echo "rc=$?")"
      echo "php include config.php: $(as_user "$u" php -d display_errors=stderr -r '$r = include $argv[1]; exit(is_array($r) ? 0 : 1);' "$cfg" 2>&1 >/dev/null | tr '\n' ' '; echo "rc=${PIPESTATUS[0]}")"
      echo "ls bootstrap/cache: $(as_user "$u" ls "$APP/bootstrap/cache" 2>&1 >/dev/null; echo "rc=$?")"
      echo "cat .env: $(as_user "$u" cat "$APP/.env" 2>&1 >/dev/null; echo "rc=$?")"
    } >> "$f"
    e=0
    as_user "$u" stat "$cfg" >/dev/null 2>&1 && e=1
    as_user "$u" cat "$cfg" >/dev/null 2>&1 && e=1
    as_user "$u" php -r '$r = @include $argv[1]; exit(is_array($r) ? 0 : 1);' "$cfg" >/dev/null 2>&1 && e=1
    as_user "$u" ls "$APP/bootstrap/cache" >/dev/null 2>&1 && e=1
    as_user "$u" cat "$APP/.env" >/dev/null 2>&1 && e=1
    if [ "$e" = 0 ]; then crit "$c" pass "${u}: stat/cat/include of config.php, listing the cache and reading the environment file are all denied"
    else crit "$c" fail "${u}: at least one of stat/cat/include config.php, list cache, read environment file SUCCEEDED"; fi
  done
}
runtime_reads_cache() {
  as_user "$RT" php -r '$c = include $argv[1]; echo is_array($c) ? "RUNTIME-CACHE-READABLE" : "RUNTIME-CACHE-UNREADABLE";' "$APP/bootstrap/cache/config.php" 2>/dev/null
}

isolation_probe() { # isolation_probe <label>
  local label="$1" f="$EV/isolation-$1.txt" ok=1 u a n
  {
    echo "== isolation probe '${label}' $(date -u +%FT%TZ)"
    echo "hostname: $(hostname)   hostname -I: $(hostname -I 2>/dev/null)"
    echo "netns: $(readlink /proc/self/ns/net)"
    echo "-- ip -br link"; ip -br link
    echo "-- ip -br addr"; ip -br addr
    echo "-- ip -4 route show table all"; ip -4 route show table all
    echo "-- ip -6 route show table all"; ip -6 route show table all
    echo "-- /etc/resolv.conf"; cat /etc/resolv.conf
    echo "-- route lookups"
    for a in "$PROD_ADDR" $LEGACY_ADDRS 1.1.1.1 8.8.8.8 140.82.112.3; do
      printf 'ip route get %s -> %s\n' "$a" "$(ip route get "$a" 2>&1 | head -n 1)"
    done
    echo "-- name lookups"
    for n in "$PROD_DOMAIN" $LEGACY_HOSTS github.com api.github.com azure.archive.ubuntu.com registry.npmjs.org repo.packagist.org; do
      if getent ahosts "$n" >/dev/null 2>&1; then echo "getent ahosts ${n} -> RESOLVED"; else echo "getent ahosts ${n} -> no resolution"; fi
    done
    echo "-- outbound attempts (each must fail inside the namespace)"
    for u in "https://${PROD_DOMAIN}/" "https://api.github.com/" "https://github.com/" "https://repo.packagist.org/" "http://1.1.1.1/" "http://140.82.112.3/"; do
      r="$(curl -sS -o /dev/null --max-time 8 "$u" 2>&1)"; rc=$?
      echo "curl ${u} -> ${r%%$'\n'*} (rc=${rc})"
    done
    for a in $LEGACY_ADDRS; do
      r="$(timeout 8 bash -c "exec 3<>/dev/tcp/${a}/22" 2>&1)"; rc=$?
      echo "tcp ${a}:22 -> ${r%%$'\n'*} (rc=${rc})"
    done
    echo "-- inner nftables (egress through any non-loopback interface is dropped and counted)"
    nft list table inet f1b_inner 2>&1
  } > "$f" 2>&1
  [ -z "$(ip -4 route show default 2>/dev/null)" ] && [ -z "$(ip -6 route show default 2>/dev/null)" ] || ok=0
  [ -z "$(ip -4 route show table main 2>/dev/null)" ] || ok=0
  ip -6 route show table main 2>/dev/null | grep -v ' dev lo ' | grep -q . && ok=0
  grep -q -- '-> RESOLVED' "$f" && ok=0
  grep -Eq '^(curl|tcp) .*\(rc=0\)$' "$f" && ok=0
  case "$(ip route get "$PROD_ADDR" 2>&1 | head -n 1)" in
    local*|*unreachable*) ;;
    *) ok=0 ;;
  esac
  for a in $LEGACY_ADDRS 1.1.1.1 8.8.8.8; do
    ip route get "$a" >/dev/null 2>&1 && ok=0
  done
  if [ "$ok" = 1 ]; then crit ISOLATION pass "${label}: no default route, empty main table, no resolution, every outbound attempt failed, the production address is local-only (${f##*/})"
  else crit ISOLATION fail "${label}: the namespace shows a way out (${f##*/})"; fi
}

# run_rollback <tag> <target>: the whole scripts/rollback-vps.sh of the checkout, as the administrator's sudo would
# run it (root, the entrypoint's clean environment), in its own transient unit. Sets RB_RC and RB_LOG.
run_rollback() {
  local tag="$1" target="$2"
  RB_LOG="$EV/rollback-${tag}.log"
  echo "== rollback ${tag}: HEAD $(head_of) -> ${target} ($(date -u +%FT%TZ))" | tee -a "$EV/results.txt"
  systemd-run --unit="f1b-rb-${tag}" --collect --wait --pipe --quiet --service-type=exec -p WorkingDirectory="$APP" \
    -- "${OPENV[@]}" /usr/bin/bash --noprofile --norc "$APP/scripts/rollback-vps.sh" "$target" > "$RB_LOG" 2>&1 < /dev/null
  RB_RC=$?
  echo "rollback ${tag} exit=${RB_RC}; HEAD now $(head_of)" | tee -a "$EV/results.txt"
  tail -n 6 "$RB_LOG" | sed 's/^/    | /'
}
# runner <tag> <args...>: scripts/deploy-vps-runner.sh of the checkout, same environment. Sets RN_RC and RN_LOG.
runner() {
  local tag="$1"; shift
  RN_LOG="$EV/runner-${tag}.log"
  systemd-run --unit="f1b-runner-${tag}" --collect --wait --pipe --quiet --service-type=exec -p WorkingDirectory="$APP" \
    -- "${OPENV[@]}" /usr/bin/bash --noprofile --norc "$APP/scripts/deploy-vps-runner.sh" "$@" > "$RN_LOG" 2>&1 < /dev/null
  RN_RC=$?
  echo "runner ${tag} ($*) exit=${RN_RC}" | tee -a "$EV/results.txt"
  sed 's/^/    | /' "$RN_LOG" | tail -n 12
}
# submit <tag> <bundle>: scripts/release-approval-submit.sh as the operator entrypoint execs it (SUDO_USER set).
submit() {
  local tag="$1" bundle="$2"
  SB_LOG="$EV/submit-${tag}.log"
  systemd-run --unit="f1b-submit-${tag}" --collect --wait --pipe --quiet --service-type=exec -p WorkingDirectory="$APP" \
    -- "${OPENV[@]}" SUDO_USER=f1boperator /usr/bin/bash --noprofile --norc "$APP/scripts/release-approval-submit.sh" \
       --release-id "$RELEASE_ID" > "$SB_LOG" 2>&1 < "$bundle"
  SB_RC=$?
  echo "submit-approval ${tag} exit=${SB_RC}" | tee -a "$EV/results.txt"
  sed 's/^/    | /' "$SB_LOG" | tail -n 8
}
nothing_mutated_snapshot() { # prints the facts a refused deploy must leave unchanged
  printf 'HEAD=%s\nstatus=%s\nevidence_dir=%s\nstore=%s\nlock_root=%s\nconfig_sha=%s\nbackups=%s\nprocs=%s\n' \
    "$(head_of)" "$(git -C "$APP" status --porcelain --untracked-files=no | wc -l)" \
    "$( [ -e "$EVID_DIR" ] && echo present || echo absent)" "$( [ -e "$STORE" ] && echo present || echo absent)" \
    "$(ls -A /run/daengtisiams-deploy 2>/dev/null | grep -v -E '^(release|deploy|rollback|check-approval)\.lock$|^release\.holder$' | tr '\n' ' ')" \
    "$(sha256sum "$APP/bootstrap/cache/config.php" 2>/dev/null | cut -c1-16)" \
    "$(ls "$APP/storage/app/backups/deploy" 2>/dev/null | wc -l)" \
    "$(pgrep -fc 'deploy-vps.sh|deploy-immutable-exec.sh' 2>/dev/null || echo 0)"
}

trap 'stop_bg' EXIT

###############################################################################
phase "P0 isolation before anything runs; the production identity inside this namespace only"
echo "refs: R0=${R0} R1=${R1} S1=${S1} S2=${S2} S3=${S3} S4=${S4} S5=${S5} base=${F1B_BASE}"
nft -f - <<'EOF' || note "inner nftables table could not be installed"
table inet f1b_inner {
  chain out {
    type filter hook output priority 0; policy accept;
    oifname "lo" accept
    counter drop comment "f1b: anything leaving by a non-loopback interface"
  }
}
EOF
isolation_probe before-identity
if ip link add f1bprod0 type dummy 2>"$EV/dummy.err" && ip link set f1bprod0 addrgenmode none \
   && ip addr add "${PROD_ADDR}/32" dev f1bprod0 noprefixroute && ip link set f1bprod0 up; then
  note "the production address is on the dummy interface f1bprod0 inside this namespace only (a dummy device discards every packet)"
else
  harness_abort "the dummy interface for the production address could not be created: $(cat "$EV/dummy.err")"
fi
[ "$(hostname)" = "$PROD_HOST" ] || harness_abort "the container hostname is '$(hostname)', expected the production hostname"
isolation_probe after-identity
start_monitor

###############################################################################
phase "P1 synthetic stack (accounts, PostgreSQL 16, environment file, PHP-FPM pool, nginx site, units, approval anchors)"
mksys() { id "$1" >/dev/null 2>&1 || useradd --system --user-group --shell /usr/sbin/nologin --home-dir /nonexistent --no-create-home "$1"; }
setup mksys "$RT"
setup mksys "$CO"
setup mksys "$MIG"
id "$ADMIN" >/dev/null 2>&1 || setup useradd --create-home --shell /bin/bash --user-group "$ADMIN"
setup usermod -aG sudo "$ADMIN"
id "$OWNER" >/dev/null 2>&1 || setup useradd --create-home --shell /bin/bash --user-group "$OWNER"
setup id "$BUILD"
setup id www-data
for u in "$RT" "$BUILD" "$ADMIN" "$CO" "$MIG" www-data postgres nobody; do echo "account: $(id "$u")"; done | tee "$EV/accounts.txt"

( umask 077; mkdir -p "$SECRETS" )
rnd() { head -c 96 /dev/urandom | base64 -w0 | tr -dc 'A-Za-z0-9' | head -c "$1"; }
APP_KEY_RAW="$(head -c 32 /dev/urandom | base64 -w0)"
DB_PW="$(rnd 40)"; MAIL_PW="$(rnd 32)"; AWS_SEC="$(rnd 40)"
( umask 077
  printf '%s\n' "$APP_KEY_RAW" "${APP_KEY_RAW//\//\\/}" "$DB_PW" "$MAIL_PW" "$AWS_SEC" | sort -u > "$SECRETS/patterns"
  printf 'APP_KEY\nAPP_KEY(json-escaped)\nDB_PASSWORD\nMAIL_PASSWORD\nAWS_SECRET_ACCESS_KEY\n' > "$SECRETS/names"
  cat > "$SECRETS/env" <<ENV
APP_NAME="DaengtisiaMS F1B synthetic"
APP_ENV=production
APP_KEY=base64:${APP_KEY_RAW}
APP_DEBUG=false
APP_URL=https://${PROD_DOMAIN}
CLINICAL_TIMEZONE=Asia/Makassar
LOG_CHANNEL=stack
LOG_STACK=single
LOG_LEVEL=info
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=${DB_NAME}
DB_USERNAME=${DB_USER}
DB_PASSWORD=${DB_PW}
SESSION_DRIVER=database
SESSION_LIFETIME=120
QUEUE_CONNECTION=database
CACHE_STORE=file
FILESYSTEM_DISK=local
BROADCAST_CONNECTION=log
MAIL_MAILER=log
MAIL_PASSWORD=${MAIL_PW}
AWS_SECRET_ACCESS_KEY=${AWS_SEC}
ENV
)
note "synthetic secrets generated ($(wc -l < "$SECRETS/names") names; values withheld, root 0600)"

for _ in $(seq 1 30); do runuser -u postgres -- /usr/lib/postgresql/16/bin/pg_isready -q -h /var/run/postgresql && break; sleep 1; done
setup bash -c "cd / && printf \"CREATE ROLE ${DB_USER} LOGIN PASSWORD '%s';\n\" \"\$(cat)\" | runuser -u postgres -- psql -X -q -v ON_ERROR_STOP=1 -f -" <<< "$DB_PW"
setup bash -c "cd / && runuser -u postgres -- psql -X -q -v ON_ERROR_STOP=1 -c 'CREATE DATABASE ${DB_NAME} OWNER ${DB_USER} ENCODING UTF8 LC_COLLATE \"C.UTF-8\" LC_CTYPE \"C.UTF-8\" TEMPLATE template0' -c 'GRANT pg_read_all_stats, pg_read_all_settings TO ${DB_USER}'"
runuser -u postgres -- psql -X -At -c "select version()" 2>/dev/null | head -n 1 | tee -a "$EV/accounts.txt"

setup mkdir -p "$(dirname "$FPM_POOL_FILE")"
G show "${R1}:deploy/php-fpm/daengtisiams.conf" > "$FPM_POOL_FILE" || harness_abort "no pool template"
chmod 0644 "$FPM_POOL_FILE"
rm -f "$FPM_DEFAULT"
mkdir -p "$(dirname "$NGINX_SITE")"
cat > "$NGINX_SITE" <<NGX
# f1b harness: synthetic stand-in for the production site (served only inside the isolated namespace)
server {
    listen 80 default_server;
    listen [::]:80 default_server;
    server_name ${PROD_DOMAIN} localhost 127.0.0.1;
    root ${APP}/public;
    index index.php;
    charset utf-8;
    location / { try_files \$uri \$uri/ /index.php?\$query_string; }
    location ~ \.php\$ {
        fastcgi_pass unix:${FPM_SOCKET};
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ /\.(?!well-known).* { deny all; }
}
NGX
ln -sfn "$NGINX_SITE" /etc/nginx/sites-enabled/asia-dental-lab
rm -f /etc/nginx/sites-enabled/default
G show "${R1}:${QUEUE_SRC}" > "/etc/systemd/system/${QUEUE_UNIT}" || harness_abort "no queue unit source"
for u in $BG_SERVICES; do
  cat > "/etc/systemd/system/${u}" <<UNIT
# f1b harness: synthetic stand-in for the production background unit ${u} (never enabled here)
[Unit]
Description=f1b synthetic stand-in for ${u}
[Service]
Type=oneshot
User=${RT}
Group=${RG}
ExecStart=/bin/true
UNIT
done
systemctl daemon-reload
systemctl disable "$QUEUE_UNIT" >/dev/null 2>&1 || true

install -d -m 0755 /etc/daengtisiams "$(dirname "$HOSTKEY_FILE")"
# A second throwaway public key: the fingerprint a "wrong host-key binding" record names when the host presents the
# pinned one. Public half only.
( umask 077; rm -rf /root/f1b-other-hostkey; mkdir -p /root/f1b-other-hostkey )
setup ssh-keygen -q -t ed25519 -N '' -C f1b-other-host-key -f /root/f1b-other-hostkey/k
rm -f /root/f1b-other-hostkey/k
OTHER_FP="$(ssh-keygen -l -E sha256 -f /root/f1b-other-hostkey/k.pub | awk '{print $2}')"
RUNNER_PATH=0; NOTRUN_WHY=""
case "${F1B_MODE}:${D12_STATE}" in
  selftest:*)
    rm -f -- "${HOSTKEY_FILE%.pub}" "$HOSTKEY_FILE"
    install -o root -g root -m 0644 /srv/f1b/selftest-hostkey.pub "$HOSTKEY_FILE"
    HK_KIND="SELF-TEST throwaway public key (NON-EVIDENCE; the re-pinned authority copy pins it)"; RUNNER_PATH=1 ;;
  evidence:MATCH\ *)
    HK_KIND="production's PUBLIC host key (owner decision D-12 (a); validated against the pin on the runner)"
    if [ -f "$HOSTKEY_FILE" ] && [ ! -L "$HOSTKEY_FILE" ] && [ ! -e "${HOSTKEY_FILE%.pub}" ] \
       && [ "$(stat -c '%U:%G %a' "$HOSTKEY_FILE")" = "root:root 644" ] \
       && [ "$(ssh-keygen -l -E sha256 -f "$HOSTKEY_FILE" | awk '{print $2}')" = "$PINNED_FP" ] && [ "${D12_STATE#MATCH }" = "$PINNED_FP" ]; then
      RUNNER_PATH=1
    else
      harness_abort "the D-12 public host key is not installed as validated (file, owner, mode, private path or fingerprint)"
    fi ;;
  evidence:ABSENT) NOTRUN_WHY="D-12 secret absent" ;;
  *) NOTRUN_WHY="fail closed: ${D12_STATE#FAIL }" ;;
esac
if [ "$RUNNER_PATH" = 0 ]; then
  HK_KIND="synthetic host key (no D-12 public key: ${NOTRUN_WHY})"
  rm -f "${HOSTKEY_FILE%.pub}" "$HOSTKEY_FILE"
  setup ssh-keygen -q -t ed25519 -N '' -C f1b-synthetic-host-key -f "${HOSTKEY_FILE%.pub}"
fi
PRESENT_FP="$(ssh-keygen -l -E sha256 -f "$HOSTKEY_FILE" | awk '{print $2}')"
# The fingerprint a record binds when it must NOT match this host: the synthetic key (no D-12) or the other key.
if [ "$RUNNER_PATH" = 1 ]; then SYNTH_FP="$OTHER_FP"; else SYNTH_FP="$PRESENT_FP"; fi
install -d -o "$OWNER" -g "$OWNER" -m 0700 "/home/${OWNER}/.ssh"
setup runuser -u "$OWNER" -- ssh-keygen -q -t ed25519 -N '' -C f1b-synthetic-approver -f "/home/${OWNER}/.ssh/dms_release_approval_ed25519"
setup runuser -u "$OWNER" -- ssh-keygen -q -t ed25519 -N '' -C f1b-synthetic-wrong-key -f "/home/${OWNER}/.ssh/f1b_wrong_ed25519"
printf '%s namespaces="dms-release-approval" %s\n' "$APPROVER" "$(cat "/home/${OWNER}/.ssh/dms_release_approval_ed25519.pub")" > "$ANCHOR"
chown root:root "$ANCHOR"; chmod 0644 "$ANCHOR"
{
  echo "mode: ${F1B_MODE}; D-12 state: ${D12_STATE}"
  echo "host key presented at ${HOSTKEY_FILE}: ${HK_KIND}: ${PRESENT_FP}"
  echo "private key beside it (${HOSTKEY_FILE%.pub}): $([ -e "${HOSTKEY_FILE%.pub}" ] && echo "present (synthetic pair, no D-12)" || echo absent)"
  [ "$RUNNER_PATH" = 1 ] && echo "NOTE: the release guard reads a public-key FILE; a fingerprint match proves that binding only, never possession of the production host's private key (no such key exists here)"
  echo "a non-matching fingerprint for negative records: ${SYNTH_FP}"
  echo "pinned production host key fingerprint (R1 deploy/production-host.conf): ${PINNED_FP}"
  echo "synthetic approver key: $(ssh-keygen -l -E sha256 -f "/home/${OWNER}/.ssh/dms_release_approval_ed25519.pub" | awk '{print $2}')"
  echo "synthetic wrong key:    $(ssh-keygen -l -E sha256 -f "/home/${OWNER}/.ssh/f1b_wrong_ed25519.pub" | awk '{print $2}')"
  echo "trust anchor ${ANCHOR}: $(stat -c '%U:%G %a' "$ANCHOR")"
} | tee "$EV/anchors.txt"

###############################################################################
phase "P1c the emulated GitHub origin: a container-local sshd on 127.0.0.2 with its OWN synthetic host key (no DNS, no route)"
# git remote get-url origin must literally be a GitHub URL of the declared repository (the guard expands insteadOf, so
# no URL rewrite is used). Root's SSH client maps the name github.com to 127.0.0.2 through a Host block (HostName,
# HostKeyAlias): nothing resolves github.com, and the isolation probes are unchanged. The endpoint's host key and the
# client key are synthetic and per run; known_hosts pins the endpoint key. Nothing in the code under test checks
# GitHub's real host keys. The emulated endpoint's sshd never reads the host key file the release guard reads.
EMU=/etc/f1b-github-emu
rm -rf "$EMU"; install -d -o root -g root -m 0755 "$EMU" "$EMU/authorized_keys"; install -d -o root -g root -m 0700 "$EMU/client"
setup ssh-keygen -q -t ed25519 -N '' -C f1b-emulated-github-endpoint -f "$EMU/ssh_host_ed25519_key"
setup ssh-keygen -q -t ed25519 -N '' -C f1b-root-git-client -f "$EMU/client/id_ed25519"
id git >/dev/null 2>&1 || setup useradd --system --user-group --home-dir /srv/f1b-github --create-home --shell /usr/bin/git-shell git
setup usermod -p '*' git
install -d -o git -g git -m 0755 "/srv/f1b-github/${REPO%%/*}"
ln -sfn "$ORIGIN" "/srv/f1b-github/${REPO}.git"
printf '[safe]\n\tdirectory = *\n' > /srv/f1b-github/.gitconfig; chown git:git /srv/f1b-github/.gitconfig
printf 'restrict %s\n' "$(cut -d' ' -f1,2 "$EMU/client/id_ed25519.pub")" > "$EMU/authorized_keys/git"; chmod 0644 "$EMU/authorized_keys/git"
cat > "$EMU/sshd_config" <<CFG
# f1b harness: the emulated GitHub endpoint, inside the isolated namespace only
Port 22
ListenAddress 127.0.0.2
AddressFamily inet
HostKey ${EMU}/ssh_host_ed25519_key
PidFile none
AuthorizedKeysFile ${EMU}/authorized_keys/%u
AllowUsers git
PubkeyAuthentication yes
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitRootLogin no
UsePAM no
AllowTcpForwarding no
AllowAgentForwarding no
X11Forwarding no
PermitTunnel no
PermitTTY no
StrictModes yes
LogLevel VERBOSE
CFG
printf 'github.com %s\n' "$(cut -d' ' -f1,2 "$EMU/ssh_host_ed25519_key.pub")" > "$EMU/known_hosts"
install -d -m 0755 /etc/ssh/ssh_config.d
cat > /etc/ssh/ssh_config.d/00-f1b-github-emu.conf <<CFG
# f1b harness: github.com is the emulated endpoint inside this namespace (no DNS; no route out)
Host github.com
  HostName 127.0.0.2
  Port 22
  User git
  HostKeyAlias github.com
  UserKnownHostsFile ${EMU}/known_hosts
  GlobalKnownHostsFile ${EMU}/known_hosts
  StrictHostKeyChecking yes
  CheckHostIP no
  UpdateHostKeys no
  IdentityFile ${EMU}/client/id_ed25519
  IdentitiesOnly yes
  BatchMode yes
  ConnectTimeout 5
CFG
install -d -o root -g root -m 0755 /run/sshd
setup /usr/sbin/sshd -t -f "$EMU/sshd_config"
setup systemd-run --quiet --unit=f1b-github-emu -- /usr/sbin/sshd -D -e -f "$EMU/sshd_config"
for _ in $(seq 1 25); do ss -Hltn 'sport = :22' 2>/dev/null | grep -q '127.0.0.2:22' && break; sleep 0.2; done
{
  echo "== emulated GitHub endpoint $(date -u +%FT%TZ)"
  echo "endpoint host key (synthetic): $(ssh-keygen -l -E sha256 -f "$EMU/ssh_host_ed25519_key.pub")"
  echo "sshd -T host keys: $(/usr/sbin/sshd -T -f "$EMU/sshd_config" 2>/dev/null | grep -i '^hostkey ' | tr '\n' ' ')"
  echo "listeners on port 22: $(ss -Hltn 'sport = :22' 2>/dev/null | awk '{print $4}' | tr '\n' ' ')"
  echo "system sshd units: ssh.service=$(systemctl is-enabled ssh.service 2>&1) ssh.socket=$(systemctl is-enabled ssh.socket 2>&1)"
  echo "sshd processes: $(pgrep -a sshd | sed 's/^[0-9]* //' | tr '\n' ';')"
  echo "-- ssh -G github.com (root)"
  ssh -G github.com 2>&1 | grep -E '^(hostname|port|user|hostkeyalias|stricthostkeychecking|userknownhostsfile|globalknownhostsfile|identityfile|batchmode) '
  echo "-- getent ahosts github.com: $(getent ahosts github.com >/dev/null 2>&1 && echo RESOLVED || echo 'no resolution')"
  echo "-- git ls-remote git@github.com:${REPO}.git (root, the operator entrypoint's environment)"
  ( cd / && "${OPENV[@]}" git ls-remote "git@github.com:${REPO}.git" "refs/heads/${F1B_BASE}" 2>&1 )
} > "$EV/github-emulation.txt" 2>&1
cat "$EV/github-emulation.txt"
grep -q "refs/heads/${F1B_BASE}" "$EV/github-emulation.txt" && pass "the emulated GitHub origin answers git@github.com:${REPO}.git inside the namespace (no DNS, no route)" \
  || harness_abort "the emulated GitHub origin does not answer"
[ ! -e "${HOSTKEY_FILE%.pub}" ] || [ "$RUNNER_PATH" = 0 ] || harness_abort "a private key exists beside the presented host key"
/usr/sbin/sshd -T -f "$EMU/sshd_config" 2>/dev/null | grep -i '^hostkey ' | grep -qv "^hostkey ${EMU}/" && harness_abort "the emulated sshd would read another host key"
for _ in $(seq 1 50); do pgrep -a sshd | grep -v -- "-f ${EMU}/sshd_config" | grep -q . || break; sleep 0.2; done
pgrep -a sshd | grep -v -- "-f ${EMU}/sshd_config" | grep -q . && harness_abort "an sshd other than the emulated endpoint is running: $(pgrep -a sshd | tr '\n' ';')"
pass "no sshd pairs ${HOSTKEY_FILE} with a private key: the system sshd units are masked, the only sshd is the emulated endpoint with its own key"

###############################################################################
phase "P2 install the current release S5 (harness setup; S5 carries exactly the tree of R1 = ${R1:0:8})"
install -d -o root -g root -m 0755 "$(dirname "$APP")"
rm -rf "$APP"
setup git clone -q --no-hardlinks --branch "$F1B_BASE" "$ORIGIN" "$APP"
setup git -C "$APP" remote set-url origin "git@github.com:${REPO}.git"
chown -R root:root "$APP"
chmod -R go-w "$APP"
install -o root -g "$RG" -m 0640 "$SECRETS/env" "$APP/.env"
cd "$APP" || harness_abort "no app dir"
# shellcheck disable=SC1091
. scripts/lib/runtime-privsep.sh
# shellcheck disable=SC1091
. scripts/lib/build-privsep.sh
setup dms_privsep_prepare 0 0 "$RT" "$RG"
setup as_rt mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
for p in $PRIVATE; do case "$p" in storage/*) setup as_rt mkdir -p "$p" ;; esac; done
setup as_rt sh -c 'printf "f1b synthetic private evidence (no patient data)\n" > storage/app/clinical-evidence-private/f1b-synthetic.txt'
setup as_rt chmod 2770 bootstrap/cache
BUILD_GROUP="$(id -gn "$BUILD")"
MASKS="$(dms_build_env_masks "$APP")"
setup dms_build_identity_check "$BUILD" "$BUILD_HOME" "$RT" "$RG"
setup dms_build_handover "$BUILD" "$BUILD_GROUP" vendor
setup dms_build_run "$BUILD" "$BUILD_HOME" "$APP" "$APP/vendor" "$MASKS" composer install --no-dev --optimize-autoloader --no-scripts --no-interaction
setup dms_build_claim "$BUILD" vendor
setup as_rt rm -f -- bootstrap/cache/config.php bootstrap/cache/services.php bootstrap/cache/packages.php
setup as_rt php artisan package:discover --ansi
setup dms_build_handover "$BUILD" "$BUILD_GROUP" node_modules public/build
setup dms_build_run "$BUILD" "$BUILD_HOME" "$APP" "$APP/node_modules $APP/public/build" "$MASKS" npm ci
setup dms_build_run "$BUILD" "$BUILD_HOME" "$APP" "$APP/node_modules $APP/public/build" "$MASKS" npm run build
setup dms_build_claim "$BUILD" node_modules public/build
setup as_rt php artisan migrate --force
for s in PermissionSeeder RoleSeeder; do
  if [ -f "database/seeders/${s}.php" ]; then as_rt php artisan db:seed --class="$s" --force || note "seeder ${s} failed (diagnostic)"; fi
done
for c in config:cache route:cache view:cache event:cache; do setup as_rt php artisan "$c"; done
setup dms_privsep_repair_runtime_ownership "$RT" "$RG" storage bootstrap/cache
# shellcheck disable=SC2086
setup dms_privsep_as_runtime_fn "$RT" "" dms_privsep_normalize_modes $PRIVATE
setup systemctl restart php8.3-fpm
setup nginx -t
setup systemctl reload nginx
{
  echo "HEAD $(head_of) tree $(git -C "$APP" rev-parse 'HEAD^{tree}') (R1 tree ${F1B_TREE})"
  echo "tracked files modified: $(git -C "$APP" status --porcelain --untracked-files=no | wc -l)"
  layout_line
} | tee "$EV/install-current.txt"
[ "$(head_of)" = "$S5" ] && [ "$(git -C "$APP" rev-parse 'HEAD^{tree}')" = "$F1B_TREE" ] \
  && [ -z "$(git -C "$APP" status --porcelain --untracked-files=no)" ] && pass "the current release is S5 with exactly R1's tree, clean" \
  || harness_abort "the installed release is not S5 with R1's tree"
layout_ok && pass "baseline production layout: $(layout_line)" || harness_abort "baseline layout differs: $(layout_line)"

###############################################################################
phase "P3 diagnostics: every command the rollback and the deploy run after the switch, as the runtime (not evidence; finds environment gaps)"
DIAG="$EV/diag-gates.txt"; : > "$DIAG"
for cmd in about architecture:foundation-roadmap-check foundation:queue-retry-failed-job-check foundation:idempotency-outbox-check \
  foundation:developer-console-check foundation:health-check foundation:security-compliance-check foundation:cicd-enterprise-gate-check \
  foundation:deployment-rollback-check foundation:deployment-entrypoint-check foundation:release-safety-check \
  architecture:foundation-governance-summary "release:automated-smoke --base-url=http://127.0.0.1" \
  data-quality:dq1-audit\ --fail-on=error inventory:batch-governance-audit\ --fail-on=error inventory:source-document-batch-audit\ --fail-on=error \
  inventory:ambiguous-batch-review-pack architecture:dmo-governance-check "architecture:nsf-governance-check --include-observability" \
  foundation:feature-flags foundation:cache-governance-check foundation:queue-governance-check foundation:backup-dr-check \
  foundation:load-test-baseline-check foundation:load-test-scale-projection-check foundation:enterprise-documentation-check \
  foundation:enterprise-closure-check foundation:ent-1-4-audit-check foundation:queue-worker-runtime-check foundation:runtime-hardening-check \
  foundation:devflow-check foundation:idempotency-audit foundation:outbox-audit "foundation:db-performance-check --include-db-stats" \
  "foundation:postgres-runtime-check --include-db-stats" "foundation:reporting-summary-check --include-db-inventory" \
  "foundation:reporting-summary-refresh --dry-run" release:automated-smoke "deploy:auth-landing-smoke --strict"; do
  # shellcheck disable=SC2086
  out="$(as_rt php artisan $cmd 2>&1)"; rc=$?
  echo "DIAG rc=${rc} php artisan ${cmd}" | tee -a "$DIAG"
  [ "$rc" = 0 ] || printf '%s\n' "$out" | tail -n 25 | sed 's/^/    /' >> "$DIAG"
done
echo "HTTP /login through nginx: $(curl -s -o /dev/null -w '%{http_code}' -H "Host: ${PROD_DOMAIN}" http://127.0.0.1/login)" | tee -a "$DIAG"

###############################################################################
phase "P4 failure path: a group-writable environment file is refused BEFORE it is read (rollback S5 -> S4)"
chmod 0660 "$APP/.env"
setsid inotifywait -m -q -e open,access,modify --format '%T %e %f' --timefmt '%s' "$APP/.env" > "$EV/env-watch-fp-env.log" 2>/dev/null &
W_PID=$!; sleep 0.5
before_backups="$(ls "$APP/storage/app/backups/deploy" 2>/dev/null | wc -l)"
run_rollback fp-env "$S4"
kill -TERM -- "-$W_PID" 2>/dev/null; sleep 0.3
if [ "$RB_RC" != 0 ] && grep -q 'is group- or world-writable' "$RB_LOG" && [ "$(head_of)" = "$S5" ] \
   && ! grep -q '== Backup DB' "$RB_LOG" && [ "$(ls "$APP/storage/app/backups/deploy" 2>/dev/null | wc -l)" = "$before_backups" ]; then
  crit FAILPATH pass "group-writable environment file: the rollback refused (exit ${RB_RC}) before the backup and the checkout; HEAD unchanged"
else
  crit FAILPATH fail "group-writable environment file was not refused as expected (exit ${RB_RC})"
fi
if [ ! -s "$EV/env-watch-fp-env.log" ]; then crit FAILPATH pass "no process opened or read the group-writable environment file during the refused run (inotify: 0 events)"
else crit FAILPATH fail "the environment file was opened during the refused run: $(wc -l < "$EV/env-watch-fp-env.log") event(s)"; fi
chmod 0640 "$APP/.env"

###############################################################################
phase "P5 failure path: switch 1 refuses a rollback to a release that predates R6-B4 (rollback S5 -> R0)"
install -d -o root -g root -m 0755 "$(dirname "$SWITCH_FILE")"
cat > "$SWITCH_FILE" <<SW
DMS_R6_MIGRATOR=1
DMS_R6_MIGRATION_OS_USER=${MIG}
DMS_MIGRATE_SOCKET_DIR=/var/run/postgresql
DMS_MIGRATE_PORT=5432
DMS_MIGRATE_DATABASE=${DB_NAME}
DMS_MIGRATE_USERNAME=dms_f1b_migrator
DMS_MIGRATE_OWNER_ROLE=dms_f1b_owner
DMS_PRIVILEGE_RUNTIME_ROLE=${DB_USER}
SW
chown root:root "$SWITCH_FILE"; chmod 0640 "$SWITCH_FILE"
run_rollback fp-switch "$R0"
if [ "$RB_RC" != 0 ] && grep -q 'the role split is active (switch on) and the rollback target predates R6-B4' "$RB_LOG" \
   && [ "$(head_of)" = "$S5" ] && ! grep -q '== Backup DB' "$RB_LOG"; then
  crit FAILPATH pass "switch 1 + pre-R6-B4 target: refused before the backup and the checkout (IAR-A12); HEAD unchanged"
else
  crit FAILPATH fail "switch 1 + pre-R6-B4 target was not refused as expected (exit ${RB_RC})"
fi

###############################################################################
phase "P5b F-1 pre-mutation check: an ACL already on bootstrap/cache refuses the rollback before any change (S5 -> S4, twice)"
acl_pre_case() { # acl_pre_case <tag> <description> <plant command...>
  local tag="$1" desc="$2" cfg_before backups_before acl_before; shift 2
  setup as_rt "$@"
  acl_before="$(getfacl -R -p --skip-base --omit-header "$APP/bootstrap/cache" 2>/dev/null | grep -cE '^(default:|mask::|(user|group):[^:]+:)' || true)"
  getfacl -R -p "$APP/bootstrap/cache" > "$EV/acl-pre-${tag}-planted.txt" 2>&1
  cfg_before="$(sha256sum "$APP/bootstrap/cache/config.php" | cut -c1-16) $(stat -c '%a %i' "$APP/bootstrap/cache/config.php")"
  backups_before="$(ls "$APP/storage/app/backups/deploy" 2>/dev/null | wc -l)"
  run_rollback "acl-pre-${tag}" "$S4"
  if [ "$RB_RC" = 2 ] && grep -q 'FATAL: the configuration cache ACL preflight refused the rollback — nothing was backed up or checked out' "$RB_LOG" \
     && [ "$(head_of)" = "$S5" ] && ! grep -q '== Backup DB' "$RB_LOG" && ! grep -q 'DEPLOY_PRIVSEP_RUNTIME_FOREIGN_BEFORE_REPAIR' "$RB_LOG" \
     && [ "$(ls "$APP/storage/app/backups/deploy" 2>/dev/null | wc -l)" = "$backups_before" ] \
     && [ "$(sha256sum "$APP/bootstrap/cache/config.php" | cut -c1-16) $(stat -c '%a %i' "$APP/bootstrap/cache/config.php")" = "$cfg_before" ]; then
    crit F1B-13 pass "${desc}: the pre-mutation check refused the rollback (exit 2) before the ownership repair, the backup and the checkout; HEAD, backups and config.php unchanged"
  else
    crit F1B-13 fail "${desc}: not refused before any change as expected (exit ${RB_RC}, HEAD $(head_of))"
  fi
  local acl_after
  acl_after="$(getfacl -R -p --skip-base --omit-header "$APP/bootstrap/cache" 2>/dev/null | grep -cE '^(default:|mask::|(user|group):[^:]+:)' || true)"
  [ "$acl_after" = "$acl_before" ] && [ "$acl_before" -gt 0 ] && note "the check is read-only: the planted ACL is still there (${acl_after} entries); the operator removes it as the runtime user"
  setup as_rt setfacl -R -b bootstrap/cache
}
acl_pre_case default "a named DEFAULT (and access) ACL on bootstrap/cache" sh -c "setfacl -m u:${CO}:rx bootstrap/cache && setfacl -d -m u:${CO}:r bootstrap/cache"
acl_pre_case file "a named access ACL on bootstrap/cache/config.php only" setfacl -m "u:${CO}:r" bootstrap/cache/config.php

###############################################################################
phase "P6 failure path: an account whose PRIMARY group is the runtime group is detected by the gate (rollback S5 -> S4, switch 1)"
useradd --system --no-user-group --gid "$RG" --shell /usr/sbin/nologin --home-dir /nonexistent --no-create-home "$PRIM"
echo "planted: $(id "$PRIM"); runtime group members: '$(getent group "$RG" | cut -d: -f4)'" | tee -a "$EV/results.txt"
sampler_start fp-prim
run_rollback fp-prim "$S4"
sampler_stop
if [ "$RB_RC" != 0 ] && grep -q "as their primary group: ${PRIM}" "$RB_LOG" && grep -q 'RUNTIME ISOLATION: NOT GO' "$RB_LOG"; then
  crit F1B-12 pass "the isolation gate inside the full rollback reported '${PRIM}' (primary group ${RG}) and the rollback stopped NOT GO (exit ${RB_RC})"
else
  crit F1B-12 fail "the primary-group account was not detected by the gate in the full rollback (exit ${RB_RC})"
fi
grep -q 'ROLLBACK STATE: stopped after the code switch began' "$RB_LOG" && note "the rollback stated the between-releases state and the recovery (R6-B7)"
if grep -q "'${MIG}' cannot read the environment file" "$RB_LOG" && grep -q "'${MIG}' cannot read bootstrap/cache/config.php" "$RB_LOG"; then
  crit F1B-9 pass "switch 1: the gate inside the full rollback proved the migration account cannot read the environment file or config.php"
else
  crit F1B-9 fail "switch 1: the gate did not cover the migration account"
fi
eval_modes "$SAMP_LOG" > "$EV/modes-fp-prim.eval" && crit F1B-2 pass "rollback fp-prim config:cache regeneration: $(cat "$EV/modes-fp-prim.eval")" \
  || crit F1B-2 fail "rollback fp-prim modes: $(head -n 3 "$EV/modes-fp-prim.eval" | tr '\n' ' ')"
userdel "$PRIM"
rm -f "$SWITCH_FILE"
note "primary-group account removed; the switch file removed (switch absent again)"

# run_rollback_staged <tag> <target> <action function>: the whole rollback in its own unit; once its log shows the
# governance gates (after the pre-mutation check, the backup, the checkout and the ownership repair; before the cache
# rebuild) the harness runs <action> once. Sets RB_RC (the unit's own exit status) and RB_LOG.
run_rollback_staged() {
  local tag="$1" target="$2" action="$3" unit="f1b-rb-$1" sub
  RB_LOG="$EV/rollback-${tag}.log"; : > "$RB_LOG"
  echo "== rollback ${tag} (staged): HEAD $(head_of) -> ${target} ($(date -u +%FT%TZ))" | tee -a "$EV/results.txt"
  systemd-run --unit="$unit" --quiet --service-type=exec -p RemainAfterExit=yes -p WorkingDirectory="$APP" \
    -p "StandardOutput=append:${RB_LOG}" -p StandardError=inherit \
    -- "${OPENV[@]}" /usr/bin/bash --noprofile --norc "$APP/scripts/rollback-vps.sh" "$target" < /dev/null
  STAGED=0
  while :; do
    sub="$(systemctl show -p SubState --value "$unit" 2>/dev/null)"
    if [ "$STAGED" = 0 ] && grep -q '== Foundation rollback governance gates' "$RB_LOG"; then
      STAGED_AT="$(date -u +%FT%T.%NZ)"
      STAGED_PRE="$(grep -c 'DEPLOY_PRIVSEP_CACHE_ACL=NONE' "$RB_LOG") $(grep -c '== Laravel cache rebuild ==' "$RB_LOG")"
      "$action"; STAGED=1
    fi
    case "$sub" in running|start|start-pre) sleep 0.05 ;; *) break ;; esac
  done
  RB_RC="$(systemctl show -p ExecMainStatus --value "$unit" 2>/dev/null)"
  systemctl stop "$unit" >/dev/null 2>&1; systemctl reset-failed "$unit" >/dev/null 2>&1
  echo "rollback ${tag} exit=${RB_RC}; staged=${STAGED} at ${STAGED_AT:-never} (pre-check passed / rebuild started before the plant: ${STAGED_PRE:-?}); HEAD now $(head_of)" | tee -a "$EV/results.txt"
  tail -n 6 "$RB_LOG" | sed 's/^/    | /'
}

###############################################################################
phase "P6b F-1 in-rebuild strip: a REMOVABLE default ACL planted after the pre-mutation check, before the rebuild (S4 -> S3)"
plant_runtime_default_acl() {
  as_rt sh -c "setfacl -m u:${CO}:rx bootstrap/cache && setfacl -d -m u:${CO}:r bootstrap/cache"
  getfacl -p "$APP/bootstrap/cache" > "$EV/acl-strip-planted.txt" 2>&1
}
sampler_start strip
run_rollback_staged strip "$S3" plant_runtime_default_acl
sampler_stop
if [ "$STAGED" = 1 ] && [ "$STAGED_PRE" = "1 0" ] && grep -q "default:user:${CO}:r" "$EV/acl-strip-planted.txt"; then
  crit F1B-13 pass "staged: a default named ACL was on bootstrap/cache after the pre-mutation check passed and before the cache rebuild started (acl-strip-planted.txt)"
else crit F1B-13 fail "the default ACL could not be staged between the pre-mutation check and the rebuild (staged=${STAGED}, ${STAGED_PRE:-?})"; fi
if [ "$RB_RC" = 0 ] && grep -q 'ROLLBACK OK' "$RB_LOG" && ! grep -q 'an extended ACL remains' "$RB_LOG"; then
  crit F1B-13 pass "the in-rebuild step removed the ACL (it was removable) and the rollback completed: ROLLBACK OK"
else crit F1B-13 fail "the staged-ACL rollback did not complete (exit ${RB_RC})"; fi
eval_modes "$SAMP_LOG" > "$EV/modes-strip.eval" \
  && crit F1B-2 pass "regeneration right after a planted default ACL: config.php created under the umask, never wider than 0640 — $(cat "$EV/modes-strip.eval")" \
  || crit F1B-2 fail "regeneration after a planted default ACL: $(tail -n 1 "$EV/modes-strip.eval")"
getfacl -p "$APP/bootstrap/cache" "$APP/bootstrap/cache/config.php" > "$EV/acl-strip-after.txt" 2>&1
[ "$(getfacl -R -p --skip-base --omit-header "$APP/bootstrap/cache" 2>/dev/null | grep -cE '^(default:|mask::|(user|group):[^:]+:)' || true)" = 0 ] \
  && crit F1B-13 pass "no access or default ACL is left on bootstrap/cache or config.php" || crit F1B-13 fail "an ACL is left on the cache"
grep -q 'bootstrap/cache/config.php is 0640 or stricter' "$RB_LOG" && grep -q 'bootstrap/cache/config.php carries no extended ACL' "$RB_LOG" \
  && grep -q 'RUNTIME ISOLATION: GO' "$RB_LOG" && crit F1B-13 pass "the gate inside this rollback proved config.php 0640 or stricter and ACL-free: GO" \
  || crit F1B-13 fail "the gate's new config.php checks did not run or did not pass"
layout_ok && crit F1B-2 pass "after the staged-ACL rollback: $(layout_line)" || crit F1B-2 fail "after the staged-ACL rollback: $(layout_line)"

###############################################################################
phase "P6c F-1 in-rebuild fail-closed: an ACL the runtime CANNOT remove, planted after the pre-mutation check (S3 -> S2)"
plant_unremovable_acl() {
  install -o root -g root -m 0644 /dev/null "$APP/bootstrap/cache/f1b-root-owned-probe"
  setfacl -m "u:${CO}:r" "$APP/bootstrap/cache/f1b-root-owned-probe"
  getfacl -p "$APP/bootstrap/cache/f1b-root-owned-probe" > "$EV/acl-failclosed-planted.txt" 2>&1
}
sampler_start failclosed
run_rollback_staged failclosed "$S2" plant_unremovable_acl
sampler_stop
if [ "$STAGED" = 1 ] && [ "$STAGED_PRE" = "1 0" ] && [ "$RB_RC" = 1 ] \
   && grep -q 'FATAL: an extended ACL remains on the configuration cache directory before the cache rebuild — NOT GO' "$RB_LOG" \
   && ! grep -q 'Configuration cached successfully' "$RB_LOG" && ! grep -q 'CREATE config.php' "$SAMP_LOG"; then
  crit F1B-13 pass "an ACL that survives the removal stops the rollback BEFORE config:cache (exit 1, 'an extended ACL remains … before the cache rebuild'); no config.php was written"
else
  crit F1B-13 fail "the surviving ACL did not stop the rollback before config:cache as expected (exit ${RB_RC}, staged ${STAGED})"
fi
if [ -e "$APP/bootstrap/cache/config.php" ]; then note "after the stop config.php exists: $(stat -c '%a %U:%G' "$APP/bootstrap/cache/config.php")"
else note "after the stop no compiled configuration exists (the post-autoload-dump step had removed it; config:cache never ran)"; fi
getfacl -R -p "$APP/bootstrap/cache" > "$EV/acl-failclosed-after.txt" 2>&1
grep -q 'ROLLBACK STATE: stopped after the code switch began' "$RB_LOG" && note "the rollback stated the between-releases state (HEAD $(head_of)) and the recovery"
rm -f -- "$APP/bootstrap/cache/f1b-root-owned-probe"
note "operator cleanup: the root-owned probe removed"

###############################################################################
phase "P7 F1B-5: the rollback is killed between config:cache and normalisation (S2 -> S1), then the next run (S1 -> R1)"
sampler_start interrupt
INT_LOG="$EV/rollback-interrupt.log"; : > "$INT_LOG"
systemd-run --unit=f1b-rb-interrupt --collect --quiet --service-type=exec -p WorkingDirectory="$APP" \
  -p "StandardOutput=append:${INT_LOG}" -p StandardError=inherit \
  -- "${OPENV[@]}" /usr/bin/bash --noprofile --norc "$APP/scripts/rollback-vps.sh" "$S1" < /dev/null
killed=0
for _ in $(seq 1 12000); do
  if grep -q 'CREATE config.php' "$SAMP_LOG" && grep -q 'CREATE routes-v7.php' "$SAMP_LOG"; then
    systemctl kill --signal=SIGKILL f1b-rb-interrupt.service; killed=1; break
  fi
  systemctl is-active --quiet f1b-rb-interrupt.service || break
  sleep 0.05
done
sleep 1
sampler_stop
{
  echo "killed=${killed} at $(date -u +%FT%TZ); last log lines at the kill:"; tail -n 5 "$INT_LOG"
  echo "unit active: $(systemctl is-active f1b-rb-interrupt.service 2>&1)"
  echo "rollback processes left: $(pgrep -fc 'rollback-vps.sh|deploy-immutable-exec.sh' || true)"
  echo "lock root: $(ls -A /run/daengtisiams-deploy 2>&1 | tr '\n' ' ')"
  echo "release lock free now: $(flock -n /run/daengtisiams-deploy/release.lock true && echo yes || echo no)"
  echo "normalisation reached: $(grep -c '== Permissions ==' "$INT_LOG")"
  echo "layout at the interruption: $(layout_line)"
  echo "cache files: $(ls -l "$APP/bootstrap/cache" | tail -n +2 | awk '{print $1, $3":"$4, $NF}' | tr '\n' ';')"
} | tee "$EV/interrupt-state.txt"
if [ "$killed" = 1 ] && ! grep -q '== Permissions ==' "$INT_LOG" && grep -q 'config:cache\|Laravel cache rebuild' "$INT_LOG"; then
  crit F1B-5 pass "the whole rollback was SIGKILLed after config:cache and before its normalisation"
else
  crit F1B-5 fail "the kill did not land between config:cache and normalisation (killed=${killed})"
fi
eval_modes "$SAMP_LOG" > "$EV/modes-interrupt.eval" && crit F1B-5 pass "up to the kill: $(cat "$EV/modes-interrupt.eval")" \
  || crit F1B-5 fail "up to the kill: $(head -n 3 "$EV/modes-interrupt.eval" | tr '\n' ' ')"
[ "$(mode_of "$APP/bootstrap/cache")" = 2770 ] && crit F1B-5 pass "after the kill the directory boundary holds: bootstrap/cache $(own_of "$APP/bootstrap/cache") 2770" \
  || crit F1B-5 fail "after the kill bootstrap/cache is $(mode_of "$APP/bootstrap/cache")"
denial_battery F1B-5 "$CO" "$MIG" "$ADMIN" www-data nobody
ls -d /run/daengtisiams-deploy/rollback-* >/dev/null 2>&1 && note "the killed run left its snapshot in the lock root (the next run must reconcile it)"
isolation_probe after-interrupt
run_rollback after-interrupt "$R1"
if [ "$RB_RC" = 0 ] && grep -q 'ROLLBACK OK' "$RB_LOG" && grep -q 'DEPLOY_STALE_SNAPSHOT_RECONCILED=rollback-' "$RB_LOG"; then
  crit F1B-5 pass "the next run reconciled the killed run's snapshot and completed (ROLLBACK OK)"
else
  crit F1B-5 fail "the next run after the interruption did not complete as expected (exit ${RB_RC})"
fi
layout_ok && crit F1B-5 pass "the next run normalised: $(layout_line)" || crit F1B-5 fail "after the next run: $(layout_line)"
grep -q 'RUNTIME ISOLATION: GO' "$RB_LOG" && crit F1B-5 pass "the next run's isolation gate: GO" || crit F1B-5 fail "the next run's isolation gate was not GO"

###############################################################################
phase "P8 F1B-4 main: the complete rollback from R1 (${R1:0:8} exactly) to the earlier release R0 (${R0:0:8}), with plants"
[ "$(head_of)" = "$R1" ] || harness_abort "HEAD is $(head_of), expected R1 before the main rollback"
[ "$(git -C "$APP" rev-parse 'HEAD^{tree}')" = "$F1B_TREE" ] && pass "before the main rollback the checkout is R1 itself (tree ${F1B_TREE})"
# F1B-13 plants: a named access ACL in a private tree other than the cache (an ACL on bootstrap/cache is refused
# before any change since R6-B4 F-1, P5b) and in a non-private path.
PRIV_T=storage/app/clinical-evidence-private
setup as_rt setfacl -m "u:${CO}:rx" "$PRIV_T"
setup as_rt setfacl -m "u:${CO}:r" "$PRIV_T/f1b-synthetic.txt"
setup as_rt mkdir -p storage/app/public
setup as_rt sh -c 'printf "f1b non-private ACL probe\n" > storage/app/public/f1b-acl-probe.txt'
setup as_rt setfacl -m "u:${CO}:r" storage/app/public/f1b-acl-probe.txt
as_user "$CO" cat "$APP/$PRIV_T/f1b-synthetic.txt" >/dev/null 2>&1 \
  && note "control: with the planted ACL the co-tenant CAN read the private synthetic file by path (the plant is effective)" \
  || note "control: the co-tenant still cannot read the private file (an ancestor blocks traversal)"
getfacl -R -p "$APP/$PRIV_T" "$APP/storage/app/public/f1b-acl-probe.txt" > "$EV/acl-before.txt" 2>&1
# F1B-6 plants: symlinks from the cache to the environment file and to a root file; a hardlink attempt.
setup as_rt ln -s ../../.env bootstrap/cache/f1b-symlink-env
setup as_rt ln -s /etc/shadow bootstrap/cache/f1b-symlink-shadow
if as_rt ln "$APP/.env" bootstrap/cache/f1b-hardlink-env >/dev/null 2>&1; then crit F1B-6 fail "the runtime could hardlink the root-owned environment file into the cache"
else crit F1B-6 pass "the runtime cannot hardlink the root-owned environment file into the cache (protected_hardlinks)"; fi
ENV_STAT_BEFORE="$(stat -c '%U:%G %a %i' "$APP/.env") $(getfacl -cp --skip-base "$APP/.env" 2>/dev/null | tr '\n' ' ')"
SHADOW_STAT_BEFORE="$(stat -c '%U:%G %a %i %z' /etc/shadow) $(getfacl -cp --skip-base /etc/shadow 2>/dev/null | tr '\n' ' ')"
sampler_start main
isolation_probe during-main-start
( for _ in 1 2 3 4 5 6 7 8 9 10 11 12; do sleep 20; isolation_probe "during-main-$(date +%H%M%S)" >/dev/null 2>&1; done ) &
ISO_LOOP=$!
run_rollback main "$R0"
kill "$ISO_LOOP" 2>/dev/null
sampler_stop
n_iso="$(ls "$EV"/isolation-during-main-*.txt 2>/dev/null | wc -l)"
if grep -q '^FAIL  \[ISOLATION\]' "$EV/results.txt"; then crit ISOLATION fail "a probe during the main rollback found a way out"
else crit ISOLATION pass "${n_iso} isolation probes ran DURING the main rollback; none found a way out"; fi
if [ "$RB_RC" = 0 ] && grep -q 'ROLLBACK OK' "$RB_LOG" && [ "$(head_of)" = "$R0" ]; then
  crit F1B-4 pass "the complete rollback-vps.sh ran from ${R1:0:8} to ${R0:0:8}: ROLLBACK OK, HEAD = R0"
else
  crit F1B-4 fail "the main rollback did not complete (exit ${RB_RC}, HEAD $(head_of))"
fi
[ "$(git -C "$APP" rev-parse 'HEAD^{tree}')" = "$(G rev-parse "${R0}^{tree}")" ] && [ -z "$(git -C "$APP" status --porcelain --untracked-files=no)" ] \
  && crit F1B-4 pass "the checkout is exactly ${R0:0:8}'s tree, clean" || crit F1B-4 fail "the checkout after the rollback is not ${R0:0:8}'s tree"
snap_sha="$(sed -n 's/^SNAPSHOT_DEPLOY_SCRIPT_SHA256=//p' "$RB_LOG" | head -n 1)"
[ -n "$snap_sha" ] && [ "$snap_sha" = "$(G show "${R1}:scripts/rollback-vps.sh" | sha256sum | cut -d' ' -f1)" ] \
  && crit F1B-4 pass "the rollback program ran from the immutable snapshot of ${R1:0:8} (sha256 ${snap_sha:0:16}…)" \
  || crit F1B-4 fail "the snapshot program digest does not match ${R1:0:8}'s rollback-vps.sh"
for step in '== Backup DB before rollback ==' 'Composer install (build identity' 'NPM build (build identity' '== Laravel cache rebuild ==' \
            '== Permissions ==' 'Verify runtime identity isolation' 'RUNTIME ISOLATION: GO' 'DEPLOY_PRIVSEP=ENFORCED' '== Restart services ==' \
            'SMOKE-HTTP-HEALTH' 'ROLLBACK_HEAD_TARGET_MATCH=YES'; do
  grep -qF -- "$step" "$RB_LOG" && crit F1B-4 pass "step present in the rollback log: ${step}" || crit F1B-4 fail "step missing from the rollback log: ${step}"
done
eval_modes "$SAMP_LOG" > "$EV/modes-main.eval" && crit F1B-2 pass "main rollback (optimize:clear deletes, config:cache rebuilds, then normalisation): $(cat "$EV/modes-main.eval")" \
  || crit F1B-2 fail "main rollback modes: $(head -n 3 "$EV/modes-main.eval" | tr '\n' ' ')"
cp "$EV/modes-main.eval" "$EV/modes-main.F1B-4.eval"
layout_ok && crit F1B-4 pass "modes preserved after the rollback: $(layout_line)" || crit F1B-4 fail "after the rollback: $(layout_line)"
grep -q 'RUNTIME ISOLATION: GO' "$RB_LOG" && crit F1B-4 pass "verify-runtime-isolation.sh inside the rollback: GO"
# F1B-13
getfacl -R -p "$APP/$PRIV_T" "$APP/bootstrap/cache" "$APP/storage/app/public/f1b-acl-probe.txt" > "$EV/acl-after.txt" 2>&1
if ! getfacl -R -p --skip-base "$APP/$PRIV_T" "$APP/bootstrap/cache" 2>/dev/null | grep -qE "^(default:)?user:${CO}:"; then
  crit F1B-13 pass "the rollback's normalisation stripped the named ACLs from the private tree ${PRIV_T}; the cache carries none"
else crit F1B-13 fail "a named ACL survived in a private tree"; fi
as_user "$CO" cat "$APP/$PRIV_T/f1b-synthetic.txt" >/dev/null 2>&1 && crit F1B-13 fail "the co-tenant can still read the private file" \
  || crit F1B-13 pass "the co-tenant can no longer read the private file"
if getfacl -p "$APP/storage/app/public/f1b-acl-probe.txt" 2>/dev/null | grep -qE "^user:${CO}:r"; then
  crit F1B-13 pass "the non-private path kept its named ACL (normalisation strips only the private trees)"
else crit F1B-13 fail "the non-private ACL was removed or never planted"; fi
# F1B-6
[ "$(stat -c '%U:%G %a %i' "$APP/.env") $(getfacl -cp --skip-base "$APP/.env" 2>/dev/null | tr '\n' ' ')" = "$ENV_STAT_BEFORE" ] \
  && [ "$(stat -c '%U:%G %a %i %z' /etc/shadow) $(getfacl -cp --skip-base /etc/shadow 2>/dev/null | tr '\n' ' ')" = "$SHADOW_STAT_BEFORE" ] \
  && crit F1B-6 pass "the planted symlinks redirected no chmod/ACL: the environment file ($ENV_STAT_BEFORE) and /etc/shadow unchanged" \
  || crit F1B-6 fail "a symlink target changed"
ls -l "$APP/bootstrap/cache" > "$EV/cache-listing-after-main.txt" 2>&1
# F1B-7 PHP-FPM through nginx; the pool reads the cached configuration.
systemctl restart php8.3-fpm; sleep 1
nginx -t > "$EV/nginx-t.txt" 2>&1 && crit F1B-7 pass "nginx -t: $(tail -n 1 "$EV/nginx-t.txt")" || crit F1B-7 fail "nginx -t failed"
systemctl reload nginx && crit F1B-7 pass "nginx reload" || crit F1B-7 fail "nginx reload failed"
setsid inotifywait -m -q -e open,access --format '%T %e %w%f' --timefmt '%s' "$APP/bootstrap/cache/config.php" "$APP/.env" > "$EV/fpm-open-watch.log" 2>/dev/null &
W_PID=$!; sleep 0.5
code="$(curl -s -o /dev/null -w '%{http_code}' -H "Host: ${PROD_DOMAIN}" http://127.0.0.1/login)"
sleep 0.5; kill -TERM -- "-$W_PID" 2>/dev/null
ps -o user:32=,group:32=,args= -C php-fpm8.3 > "$EV/fpm-processes.txt" 2>&1
case "$code" in 2??|3??) crit F1B-7 pass "GET /login through nginx -> PHP-FPM pool: HTTP ${code}" ;; *) crit F1B-7 fail "GET /login returned ${code}" ;; esac
grep -q "config.php" "$EV/fpm-open-watch.log" && crit F1B-7 pass "the pool opened bootstrap/cache/config.php while serving the request (inotify)" \
  || crit F1B-7 fail "no open of config.php observed during the request"
grep -q '/\.env' "$EV/fpm-open-watch.log" && note "the environment file was also opened during the request" \
  || note "the environment file was not opened during the request (the cached configuration served it)"
grep -q "pool ${RT}" "$EV/fpm-processes.txt" && ! grep -E "pool ${RT}" "$EV/fpm-processes.txt" | grep -vqE "^ *${RT} " \
  && crit F1B-7 pass "every pool worker runs as ${RT}" || crit F1B-7 fail "pool workers: $(tr '\n' ';' < "$EV/fpm-processes.txt")"
[ "$(runtime_reads_cache)" = RUNTIME-CACHE-READABLE ] && crit F1B-7 pass "the runtime account reads the cached configuration" || crit F1B-7 fail "the runtime cannot read the cache"
as_rt php artisan about > "$EV/about-after-main.txt" 2>&1
grep -Ei '^ *Config .*CACHED' "$EV/about-after-main.txt" >/dev/null && crit F1B-7 pass "artisan about (runtime): Config CACHED" || note "artisan about did not report Config CACHED"
# F1B-8 the queue worker (synthetic; production keeps it disabled)
setsid inotifywait -m -q -e open --format '%T %e %w%f' --timefmt '%s' "$APP/bootstrap/cache/config.php" "$APP/.env" > "$EV/worker-open-watch.log" 2>/dev/null &
W_PID=$!; sleep 0.5
systemctl start "$QUEUE_UNIT"; sleep 12
kill -TERM -- "-$W_PID" 2>/dev/null
qpid="$(systemctl show -p MainPID --value "$QUEUE_UNIT")"
journalctl -u "$QUEUE_UNIT" --no-pager -n 30 > "$EV/queue-worker-journal.txt" 2>&1
if systemctl is-active --quiet "$QUEUE_UNIT" && [ "$(ps -o user:32= -p "$qpid" 2>/dev/null | tr -d ' ')" = "$RT" ]; then
  crit F1B-8 pass "the queue worker unit is active as ${RT} (pid ${qpid}) and booted from the cached configuration"
else crit F1B-8 fail "the queue worker did not stay active as ${RT}"; fi
grep -q 'config.php' "$EV/worker-open-watch.log" && crit F1B-8 pass "the worker opened bootstrap/cache/config.php when it booted (inotify)" || crit F1B-8 fail "no open of config.php observed when the worker booted"
grep -q '/\.env' "$EV/worker-open-watch.log" && note "the worker also opened the environment file" || note "the worker did not open the environment file (cached configuration)"
grep -qi 'processing jobs' "$EV/queue-worker-journal.txt" && note "worker journal: processing jobs" || note "worker journal shows no 'processing jobs' line (no job was queued)"
systemctl stop "$QUEUE_UNIT"
# F1B-9 / F1B-11 denials after the full rollback
denial_battery F1B-9 "$MIG"
id -nG "$MIG" | grep -qw "$RG" && crit F1B-9 fail "the migration account is in the runtime group" || crit F1B-9 pass "the migration account holds no primary or supplementary runtime-group membership ($(id "$MIG"))"
denial_battery F1B-11 "$CO" "$ADMIN" www-data nobody
id -nG "$ADMIN" | grep -qw "$RG" && crit F1B-11 fail "the administrator is in the runtime group" || crit F1B-11 pass "the administrator is outside the runtime group ($(id "$ADMIN"))"
# F1B-12 scan
rgid="$(getent group "$RG" | cut -d: -f3)"
prim="$(getent passwd | awk -F: -v g="$rgid" '$4 == g { print $1 }' | tr '\n' ' ')"
[ "$prim" = "$RT " ] && [ -z "$(getent group "$RG" | cut -d: -f4)" ] \
  && crit F1B-12 pass "getent passwd: only ${RT} has gid ${rgid} as primary; the group has no supplementary member" \
  || crit F1B-12 fail "primary-group scan: '${prim}', members '$(getent group "$RG" | cut -d: -f4)'"
isolation_probe after-main

###############################################################################
phase "P9 the gate of ${R1:0:8} (archived copy) fails on a named ACL, a widened config.php and group intruders; GO when clean"
GATE=/root/gate-tested
rm -rf "$GATE"; ( umask 077; mkdir -p "$GATE" ); G archive "$R1" scripts deploy | tar -x -C "$GATE"
gate() { bash "$GATE/scripts/verify-runtime-isolation.sh" --app-dir "$APP" --identity-file "$GATE/deploy/runtime-identity.conf" \
           --additional-private-paths "$PRIVATE" --require-host > "$EV/gate-$1.log" 2>&1; }
gate clean && crit F1B-13 pass "${R1:0:8} gate on the rolled-back host: GO ($(grep 'SUMMARY' "$EV/gate-clean.log"))" || crit F1B-13 fail "${R1:0:8} gate on the clean host: NOT GO"
as_rt setfacl -m "u:${CO}:r" bootstrap/cache/config.php
if ! gate acl && grep -q 'bootstrap/cache carries' "$EV/gate-acl.log"; then crit F1B-13 pass "named ACL on config.php: the gate FAILS ($(grep 'bootstrap/cache carries' "$EV/gate-acl.log" | head -n 1 | sed 's/^ *//'))"
else crit F1B-13 fail "the gate did not fail on a named ACL in the cache"; fi
as_rt setfacl -b bootstrap/cache/config.php
grep -q 'config.php carries an extended ACL' "$EV/gate-acl.log" && crit F1B-13 pass "the gate also names it: 'bootstrap/cache/config.php carries an extended ACL'"
as_rt chmod 0660 bootstrap/cache/config.php
if ! gate widened && grep -q 'config.php carries a permission bit beyond 0640' "$EV/gate-widened.log"; then crit F1B-2 pass "config.php widened to 0660: the gate FAILS ('carries a permission bit beyond 0640')"
else crit F1B-2 fail "the gate did not fail on a 0660 config.php"; fi
as_rt chmod 0640 bootstrap/cache/config.php
useradd --system --no-user-group --gid "$RG" --shell /usr/sbin/nologin --home-dir /nonexistent --no-create-home "$PRIM"
if ! gate primary && grep -q "as their primary group: ${PRIM}" "$EV/gate-primary.log"; then crit F1B-12 pass "standalone ${R1:0:8} gate FAILS on the primary-group account"
else crit F1B-12 fail "the standalone gate did not detect the primary-group account"; fi
userdel "$PRIM"
useradd --system --user-group --shell /usr/sbin/nologin --home-dir /nonexistent --no-create-home f1bsupp
usermod -aG "$RG" f1bsupp
if ! gate supplementary && grep -q "has non-runtime member(s): f1bsupp" "$EV/gate-supplementary.log"; then crit F1B-12 pass "standalone ${R1:0:8} gate FAILS on a SUPPLEMENTARY member of the runtime group ($(id f1bsupp))"
else crit F1B-12 fail "the standalone gate did not detect the supplementary member"; fi
userdel f1bsupp
gate clean-again && crit F1B-12 pass "gate GO again once the accounts are removed" || crit F1B-12 fail "gate not GO after cleanup"
for p in $PRIVATE; do
  [ -e "$APP/$p" ] && printf '%-45s %s %s acl-entries=%s\n' "$p" "$(own_of "$APP/$p")" "$(mode_of "$APP/$p")" \
    "$(getfacl -R -p --skip-base --omit-header "$APP/$p" 2>/dev/null | grep -cE '^(default:)?(user|group):[^:]+:' || true)"
done > "$EV/private-paths.txt"
cat "$EV/private-paths.txt"
if awk '{ m = $3; if (substr(m, length(m), 1) != "0" || $4 != "acl-entries=0") bad = 1 } END { exit bad }' "$EV/private-paths.txt"; then
  crit F1B-14 pass "every declared private path that exists carries no 'other' bit and no named ACL ($(wc -l < "$EV/private-paths.txt") paths)"
else crit F1B-14 fail "a private path carries an 'other' bit"; fi

###############################################################################
phase "P10 F1B-3: the deploy runner, ${R1:0:8} over ${R0:0:8} (trust-check, contract-3 and contract-2 approvals, start -> verify)"
echo "current release (the runner that runs is its own): HEAD $(head_of)" | tee -a "$EV/results.txt"
echo "mode ${F1B_MODE}; host key presented: ${HK_KIND} ${PRESENT_FP}; pinned by the authority: ${PINNED_FP}; full runner path: $([ "$RUNNER_PATH" = 1 ] && echo YES || echo "NO — ${NOTRUN_WHY}")" | tee -a "$EV/results.txt"
[ "$F1B_MODE" = selftest ] && note "SELF-TEST — NON-EVIDENCE: the authority copy is re-pinned; nothing below is F1B-3 evidence"
for f in scripts/deploy-vps-runner.sh scripts/lib/release-approval.sh scripts/deploy-immutable-exec.sh scripts/release-approval-submit.sh scripts/lib/trusted-path.sh; do
  [ "$(git -C "$APP" rev-parse "HEAD:${f}")" = "$(G rev-parse "${R1}:${f}")" ] && echo "identical in R0 and R1: ${f}" || echo "DIFFERS between R0 and R1: ${f}"
done | tee "$EV/runner-code-identity.txt"
nothing_mutated_snapshot > "$EV/runner-state-before.txt"
runner trust-check trust-check
if [ "$RUNNER_PATH" = 1 ]; then
  if grep -qF "HOST_KEY=OK (${PINNED_FP})" "$RN_LOG"; then
    crit GATES pass "trust-check: HOST_KEY=OK — the presented public host key file's fingerprint is the pinned one (a public-key file binding only; no private key exists here)"
  else crit GATES fail "trust-check did not report HOST_KEY=OK for the presented key"; fi
else
  grep -q 'HOST_KEY=MISMATCH' "$RN_LOG" && note "trust-check: the synthetic host key is not the pinned production key (expected without D-12)"
fi

# ── contract 3: owner-signed bundles through submit-approval (a release id of their own) ───────────────────────
C3_RELEASE=f1b-synthetic-c3
rm -rf "/home/${OWNER}/repo"; git clone -q --no-hardlinks --branch "$F1B_BASE" "$ORIGIN" "/home/${OWNER}/repo"; chown -R "$OWNER:$OWNER" "/home/${OWNER}/repo"
( printf 'YES\n'; sleep 15 ) | runuser -u "$OWNER" -- script -qec \
  "bash /home/${OWNER}/repo/scripts/release-approval-sign.sh --release-id ${C3_RELEASE} --target-sha ${R1} --go-tag ${F1B_GOTAG} --hours 2 --repo-dir /home/${OWNER}/repo" \
  /dev/null > "$EV/sign-A.log" 2>&1
BUNDLE_A="$(sed -n 's/^RELEASE APPROVAL BUNDLE: //p' "$EV/sign-A.log" | tr -d '\r' | head -n 1)"
[ -n "$BUNDLE_A" ] && [ -s "$BUNDLE_A" ] && pass "bundle A signed by the synthetic approver through release-approval-sign.sh" || fail "bundle A was not produced ($(tail -n 3 "$EV/sign-A.log" | tr '\n' ' '))"
WORKB="/home/${OWNER}/f1b-bundles"; install -d -o "$OWNER" -g "$OWNER" -m 0700 "$WORKB"
now="$(date -u +%s)"
runuser -u "$OWNER" -- bash -c '
  set -euo pipefail; source "$1/scripts/lib/release-approval.sh"; cd "$2"
  dms_release_approval_render_direct "$(od -An -tx1 -N16 /dev/urandom | tr -d " \n")" "$3" "$4" "$5" "$6" "$7" "$8" "$9" "${10}" "${11}" "${12}" "${13}" > B.approval
  dms_release_approval_parse_direct B.approval
  ssh-keygen -q -Y sign -f "$HOME/.ssh/dms_release_approval_ed25519" -n dms-release-approval B.approval
  cat B.approval B.approval.sig > B.bundle
  cp B.approval C.bundle
  dms_release_approval_render_direct "$(od -An -tx1 -N16 /dev/urandom | tr -d " \n")" "$3" "$4" "$5" "${14}" "$7" "$8" "$9" "${10}" "${11}" "${12}" "${13}" > D.approval
  ssh-keygen -q -Y sign -f "$HOME/.ssh/f1b_wrong_ed25519" -n dms-release-approval D.approval
  cat D.approval D.approval.sig > D.bundle
' f1b "/home/${OWNER}/repo" "$WORKB" "$C3_RELEASE" "$REPO" "$PROD_HOST" "$SYNTH_FP" "$F1B_BASE" "$R1" "$F1B_TREE" "$F1B_GOTAG" "$APPROVER" \
  "$(date -u -d "@${now}" +%Y-%m-%dT%H:%M:%SZ)" "$(date -u -d "@$((now + 7200))" +%Y-%m-%dT%H:%M:%SZ)" "$PINNED_FP" > "$EV/sign-BCD.log" 2>&1 \
  || fail "bundles B/C/D could not be produced ($(tail -n 3 "$EV/sign-BCD.log" | tr '\n' ' '))"
submit_c3() { # submit_c3 <tag> <bundle>
  local tag="$1" bundle="$2"
  SB_LOG="$EV/submit-${tag}.log"
  systemd-run --unit="f1b-submit-${tag}" --collect --wait --pipe --quiet --service-type=exec -p WorkingDirectory="$APP" \
    -- "${OPENV[@]}" SUDO_USER=f1boperator /usr/bin/bash --noprofile --norc "$APP/scripts/release-approval-submit.sh" \
       --release-id "$C3_RELEASE" > "$SB_LOG" 2>&1 < "$bundle"
  SB_RC=$?
  echo "submit-approval ${tag} exit=${SB_RC}" | tee -a "$EV/results.txt"
  sed 's/^/    | /' "$SB_LOG" | tail -n 8
}
for b in B C D; do
  case "$b" in B) f="$WORKB/B.bundle"; d="valid synthetic signature, binds a host key that is NOT this host's" ;;
               C) f="$WORKB/C.bundle"; d="unsigned record" ;;
               D) f="$WORKB/D.bundle"; d="signed by a key that is not in the trust anchor" ;; esac
  [ -s "$f" ] || { fail "bundle ${b} missing"; continue; }
  submit_c3 "$b" "$f"
  if [ "$SB_RC" = 77 ] && grep -q 'DENIED' "$SB_LOG"; then crit GATES pass "submit-approval bundle ${b} (${d}): DENIED — $(grep -m1 'DENIED —' "$SB_LOG" | sed 's/.*DENIED — //' | cut -c1-170)"
  else crit GATES fail "submit-approval bundle ${b} (${d}) was not denied (exit ${SB_RC})"; fi
done
if [ "$RUNNER_PATH" = 1 ]; then
  grep -qi 'signature' "$EV/submit-D.log" && note "bundle D was refused at the SIGNATURE layer (the host-key binding passed first): the signature check is reached and enforced"
fi
runner check-approval check-approval --release-id "$C3_RELEASE" --approved-sha "$R1"
[ "$RN_RC" = 77 ] && grep -q 'DEPLOYMENT=DENIED' "$RN_LOG" && crit GATES pass "check-approval ${C3_RELEASE} (no valid stored approval): DENIED — $(grep -m1 'DENIED —' "$RN_LOG" | sed 's/.*DENIED — //' | cut -c1-170)" \
  || crit GATES fail "check-approval was not denied (exit ${RN_RC})"
runner start start --release-id "$C3_RELEASE" --approved-sha "$R1"
[ "$RN_RC" = 77 ] && grep -q 'refused before launch' "$RN_LOG" && crit GATES pass "start ${C3_RELEASE}: DENIED before launch (exit 77) — $(grep -m1 'DENIED —' "$RN_LOG" | sed 's/.*DENIED — //' | cut -c1-170)" \
  || crit GATES fail "start was not denied before launch (exit ${RN_RC})"
nothing_mutated_snapshot > "$EV/runner-state-after.txt"
diff "$EV/runner-state-before.txt" "$EV/runner-state-after.txt" > "$EV/runner-state-diff.txt" 2>&1 \
  && crit GATES pass "the refused approvals and deploy changed nothing: HEAD, tree, evidence directory, approval store, lock root, cache, backups, processes" \
  || crit GATES fail "a refused approval or deploy changed state: $(tr '\n' ' ' < "$EV/runner-state-diff.txt")"
# Bundle A, the owner flow (binds the pinned key): denied at the host key without D-12; with the key presented it is
# STORED (a valid signed approval is accepted), and contract 3 then still fails closed because the host cannot ask
# GitHub for the commit's required CI (no network) — no deploy can start from it.
submit_c3 A "$BUNDLE_A"
if [ "$RUNNER_PATH" = 0 ]; then
  [ "$SB_RC" = 77 ] && grep -q 'DENIED' "$SB_LOG" && crit GATES pass "submit-approval bundle A (valid synthetic signature, binds the pinned host key): DENIED — $(grep -m1 'DENIED —' "$SB_LOG" | sed 's/.*DENIED — //' | cut -c1-170)" \
    || crit GATES fail "bundle A was not denied without the pinned host key (exit ${SB_RC})"
else
  [ "$SB_RC" = 0 ] && grep -q '^store=' "$SB_LOG" && crit GATES pass "submit-approval bundle A (the owner flow, binds the pinned key, good signature): stored ($(grep -m1 '^Nothing was deployed' "$SB_LOG" | cut -c1-40))" \
    || crit GATES fail "the valid owner-flow bundle A was not stored (exit ${SB_RC})"
  # The deploy pre-state (below) first, so this check passes every step before the required-CI query.
  setup git -C "$APP" checkout -q -B "$F1B_BASE" "$R0"
  runner check-approval-c3 check-approval --release-id "$C3_RELEASE" --approved-sha "$R1"
  [ "$RN_RC" = 77 ] && grep -q 'DENIED — required CI:' "$RN_LOG" && grep -q 'the GitHub API could not be reached' "$RN_LOG" \
    && crit GATES pass "contract 3 with a valid stored approval: every host check passes, then the required-CI query cannot reach GitHub and the check is DENIED (fails closed) — $(grep -m1 'DENIED —' "$RN_LOG" | sed 's/.*DENIED — //' | cut -c1-170)" \
    || crit GATES fail "contract 3 was not denied at the required-CI query (exit ${RN_RC}): $(grep -m1 'DENIED —' "$RN_LOG" | sed 's/.*DENIED — //' | cut -c1-170)"
fi

if [ "$RUNNER_PATH" = 0 ]; then
  if grep -q "this host presents host key '${SYNTH_FP}', the declared production host key is '${PINNED_FP}'" "$RN_LOG"; then
    crit F1B-3 notrun "${NOTRUN_WHY}: the release guard refuses this synthetic host before any approval is read — it presents the synthetic host key ${SYNTH_FP}, and R1's deploy/production-host.conf pins ${PINNED_FP} (a repository file the harness must not change). start -> verify (DEPLOY RUNNER OK) is unreachable"
  else
    crit F1B-3 fail "the runner did not stop at the host-key binding as analysed (see runner-start.log)"
  fi
  crit F1B-1 notrun "${NOTRUN_WHY} (with F1B-3): the initial creation through the deploy step needs a deploy that passes the release guard"
  crit F1B-10 notrun "${NOTRUN_WHY} (with F1B-3): the migrate step (pgsql_migrate, switch 1) runs only inside an approved deploy"
  crit F1B-5 notrun "${NOTRUN_WHY}: the DEPLOY variant of the interruption (the rollback variant above ran)"
else
  # ── contract 2 (rule 231): records, signatures and evidence documents committed on the emulated origin's base ──
  c2_record_text() { # <release> <target> <host fp> <approved_at> <not_after>
    printf 'DMS_APPROVAL_CONTRACT=2\nDMS_APPROVAL_RELEASE_ID=%s\nDMS_APPROVAL_REPOSITORY=%s\nDMS_APPROVAL_HOST=%s\nDMS_APPROVAL_HOST_KEY_SHA256=%s\nDMS_APPROVAL_BASE_BRANCH=%s\nDMS_APPROVAL_TARGET_SHA=%s\nDMS_APPROVAL_TARGET_TREE=%s\nDMS_APPROVAL_GO_TAG=%s\nDMS_APPROVAL_APPROVED_BY=%s\nDMS_APPROVAL_APPROVED_AT=%s\nDMS_APPROVAL_NOT_AFTER=%s\nDMS_APPROVAL_EVIDENCE=docs/f1b-synthetic-approvals/%s.md\n' \
      "$1" "$REPO" "$PROD_HOST" "$3" "$F1B_BASE" "$2" "$(G rev-parse "${2}^{tree}")" "$F1B_GOTAG" "$APPROVER" "$4" "$5" "$1"
  }
  mk_c2() { # mk_c2 <release> <target> <host fp> <approved_at epoch> <not_after epoch> <good|wrong|none> -> a commit on top of the base tip (the ref is not moved)
    local rel="$1" tgt="$2" fp="$3" sig="$6" d tip idx tree c
    d="$(runuser -u "$OWNER" -- mktemp -d "/home/${OWNER}/f1b-c2.XXXXXX")"
    c2_record_text "$rel" "$tgt" "$fp" "$(date -u -d "@$4" +%Y-%m-%dT%H:%M:%SZ)" "$(date -u -d "@$5" +%Y-%m-%dT%H:%M:%SZ)" \
      | runuser -u "$OWNER" -- tee "$d/r.approval" >/dev/null
    case "$sig" in
      good)  runuser -u "$OWNER" -- ssh-keygen -q -Y sign -f "/home/${OWNER}/.ssh/dms_release_approval_ed25519" -n dms-release-approval "$d/r.approval" ;;
      wrong) runuser -u "$OWNER" -- ssh-keygen -q -Y sign -f "/home/${OWNER}/.ssh/f1b_wrong_ed25519" -n dms-release-approval "$d/r.approval" ;;
    esac
    printf '# F1B synthetic approval evidence: %s\n\nSynthetic harness approval of commit %s (release %s). Not a production approval.\n' "$rel" "$tgt" "$rel" > "$d/e.md"
    tip="$(G rev-parse "refs/heads/${F1B_BASE}")"
    idx="$(mktemp -u /root/f1b-idx.XXXXXX)"
    GIT_INDEX_FILE="$idx" G read-tree "$tip"
    GIT_INDEX_FILE="$idx" G update-index --add --cacheinfo "100644,$(G hash-object -w "$d/r.approval"),deploy/release-approvals/${rel}.approval"
    [ -f "$d/r.approval.sig" ] && GIT_INDEX_FILE="$idx" G update-index --add --cacheinfo "100644,$(G hash-object -w "$d/r.approval.sig"),deploy/release-approvals/${rel}.approval.sig"
    GIT_INDEX_FILE="$idx" G update-index --add --cacheinfo "100644,$(G hash-object -w "$d/e.md"),docs/f1b-synthetic-approvals/${rel}.md"
    tree="$(GIT_INDEX_FILE="$idx" G write-tree)"; rm -f "$idx"
    c="$(G -c user.name=f1b-harness -c user.email=f1b-harness@example.invalid commit-tree "$tree" -p "$tip" -m "f1b-harness synthetic approval ${rel} (contract 2) of ${tgt}")"
    rm -rf "$d"
    printf '%s' "$c"
  }
  set_tip() { G update-ref "refs/heads/${F1B_BASE}" "$1"; }
  BASE_TIP0="$(G rev-parse "refs/heads/${F1B_BASE}")"
  # Pre-state for the deploy: R0 as a deploy leaves it (the local base branch at the running commit, HEAD on it).
  # The harness installed R1's tree first and rolled back to R0, which leaves the local branch at S5.
  setup git -C "$APP" checkout -q -B "$F1B_BASE" "$R0"
  echo "pre-state: HEAD $(head_of) on $(git -C "$APP" symbolic-ref -q --short HEAD); local ${F1B_BASE} = $(git -C "$APP" rev-parse "refs/heads/${F1B_BASE}")" | tee -a "$EV/results.txt"

  neg_c2() { # neg_c2 <tag> <release> <approved sha for start> <commit to publish> <expected denial text>
    local tag="$1" rel="$2" sha="$3" c="$4" want="$5"
    set_tip "$c"
    nothing_mutated_snapshot > "$EV/neg-${tag}-before.txt"
    runner "neg-${tag}" start --release-id "$rel" --approved-sha "$sha"
    nothing_mutated_snapshot > "$EV/neg-${tag}-after.txt"
    if [ "$RN_RC" = 77 ] && grep -q 'refused before launch' "$RN_LOG" && grep -qF -- "$want" "$RN_LOG" \
       && diff -q "$EV/neg-${tag}-before.txt" "$EV/neg-${tag}-after.txt" >/dev/null; then
      crit GATES pass "contract 2 ${tag}: start DENIED before launch, nothing changed — $(grep -m1 'DENIED —' "$RN_LOG" | sed 's/.*DENIED — //' | cut -c1-170)"
    else
      crit GATES fail "contract 2 ${tag}: not denied as expected (exit ${RN_RC}; wanted '${want}')"
    fi
    set_tip "$BASE_TIP0"
  }
  now="$(date -u +%s)"
  neg_c2 unsigned    f1b-neg-unsigned "$R1" "$(mk_c2 f1b-neg-unsigned "$R1" "$PINNED_FP" $((now - 60)) $((now + 7200)) none)"  "an unsigned record is not an approval"
  neg_c2 wrong-key   f1b-neg-wrongkey "$R1" "$(mk_c2 f1b-neg-wrongkey "$R1" "$PINNED_FP" $((now - 60)) $((now + 7200)) wrong)" "does not verify for '${APPROVER}'"
  neg_c2 wrong-sha   f1b-neg-sha      "$S5" "$(mk_c2 f1b-neg-sha      "$R1" "$PINNED_FP" $((now - 60)) $((now + 7200)) good)"  "no substitution"
  neg_c2 expired     f1b-neg-expired  "$R1" "$(mk_c2 f1b-neg-expired  "$R1" "$PINNED_FP" $((now - 7200)) $((now - 3600)) good)" "the approval expired at"
  neg_c2 wrong-host-key f1b-neg-hostkey "$R1" "$(mk_c2 f1b-neg-hostkey "$R1" "$OTHER_FP" $((now - 60)) $((now + 7200)) good)" "the record approves host key '${OTHER_FP}'"

  # ── deploy helpers: the runner as the operator entrypoint runs it; the detached deploy outlives `start` ─────────
  deploy_start() { # deploy_start <tag> <release>: sets DEP_ID DEP_PID RN_RC RN_LOG
    RN_LOG="$EV/runner-start-$1.log"
    ( cd "$APP" && exec "${OPENV[@]}" /usr/bin/bash --noprofile --norc "$APP/scripts/deploy-vps-runner.sh" start --release-id "$2" --approved-sha "$R1" ) > "$RN_LOG" 2>&1 < /dev/null
    RN_RC=$?
    DEP_ID="$(sed -n 's/^deploy-runner: deploy_id=//p' "$RN_LOG" | head -n 1)"
    DEP_PID="$(sed -n 's/^deploy-runner: started detached pid=//p' "$RN_LOG" | head -n 1)"
    echo "start $1 ($2) exit=${RN_RC} deploy_id=${DEP_ID:-none} launcher=${DEP_PID:-none}" | tee -a "$EV/results.txt"
    sed 's/^/    | /' "$RN_LOG" | tail -n 8
  }
  deploy_wait() { # deploy_wait <tag>: until the status exists or the launcher is gone (max 60 min); copies the run's files
    local st="$EVID_DIR/deploy-${DEP_ID}.status" i
    for i in $(seq 1 1800); do
      [ -s "$st" ] && break
      kill -0 "$DEP_PID" 2>/dev/null || { sleep 2; break; }
      sleep 2
    done
    DEP_STATUS="$(cat "$st" 2>/dev/null || echo none)"
    cp "$EVID_DIR/deploy-${DEP_ID}.log" "$EV/deploy-$1.log" 2>/dev/null
    cp "$EVID_DIR/deploy-${DEP_ID}.host" "$EV/deploy-$1.host" 2>/dev/null
    echo "deploy $1 (${DEP_ID}) status: ${DEP_STATUS}; HEAD $(head_of)" | tee -a "$EV/results.txt"
    tail -n 25 "$EV/deploy-$1.log" 2>/dev/null | sed 's/^/    | /'
  }
  deploy_verify() { # deploy_verify <tag>: the runner's own verify; sets VF_RC
    runner "verify-$1" verify "$DEP_ID"; VF_RC="$RN_RC"
  }
  deploy_steps() { # deploy_steps <criterion> <log> <step...>
    local c="$1" log="$2" st; shift 2
    for st in "$@"; do grep -qF -- "$st" "$log" && crit "$c" pass "step in the deploy log: ${st}" || crit "$c" fail "step missing from the deploy log: ${st}"; done
  }

  # ── deploy 1: the full runner, R0 -> R1, switch absent (F1B-3, F1B-1) ─────────────────────────────────────────
  REL1=f1b-synthetic-release-1
  C1="$(mk_c2 "$REL1" "$R1" "$PINNED_FP" $(( $(date -u +%s) - 60 )) $(( $(date -u +%s) + 7200 )) good)"
  set_tip "$C1"
  G diff-tree -r --name-only "$R1" "$C1" > "$EV/c2-${REL1}-after-target.txt"
  echo "contract 2 ${REL1}: tip ${C1}; changed after ${R1:0:8}: $(tr '\n' ' ' < "$EV/c2-${REL1}-after-target.txt")" | tee -a "$EV/results.txt"
  runner check-1 check-approval --release-id "$REL1" --approved-sha "$R1"
  [ "$RN_RC" = 0 ] && grep -q 'RELEASE APPROVAL CHECK: GO' "$RN_LOG" && crit GATES pass "check-approval ${REL1}: GO (read-only: nothing claimed, recorded or launched)" \
    || crit GATES fail "check-approval ${REL1} was not GO (exit ${RN_RC})"
  # F1B-1: no compiled configuration before the deploy; the deploy creates it.
  setup as_rt rm -f -- bootstrap/cache/config.php
  [ ! -e "$APP/bootstrap/cache/config.php" ] && note "pre-state: bootstrap/cache/config.php absent (the deploy must create it)"
  sampler_start deploy-1
  isolation_probe during-deploy-1-start
  ( for _ in $(seq 1 40); do sleep 15; isolation_probe "during-deploy-$(date +%H%M%S)" >/dev/null 2>&1; done ) &
  ISO_LOOP=$!
  deploy_start 1 "$REL1"
  if [ "$RN_RC" = 0 ] && [ -n "$DEP_ID" ]; then
    crit GATES pass "start ${REL1}: the guard approved and the runner launched the deploy detached (deploy ${DEP_ID})"
    deploy_wait 1
  else
    crit F1B-3 fail "start ${REL1} did not launch (exit ${RN_RC})"
  fi
  kill "$ISO_LOOP" 2>/dev/null
  sampler_stop
  if [ -n "${DEP_ID:-}" ]; then
    deploy_verify 1
    if [ "$DEP_STATUS" = "exit=0" ] && grep -q '^DEPLOY OK: ' "$EV/deploy-1.log" && [ "$VF_RC" = 0 ] && grep -q 'DEPLOY RUNNER OK' "$RN_LOG"; then
      crit F1B-3 pass "the full deploy runner: status exit=0, the log's DEPLOY OK, and verify ${DEP_ID} = DEPLOY RUNNER OK"
    else
      crit F1B-3 fail "deploy ${REL1}: status '${DEP_STATUS}', verify exit ${VF_RC:-?} (see deploy-1.log and runner-verify-1.log)"
    fi
    [ "$(head_of)" = "$R1" ] && [ "$(git -C "$APP" rev-parse 'HEAD^{tree}')" = "$F1B_TREE" ] && [ -z "$(git -C "$APP" status --porcelain --untracked-files=no)" ] \
      && crit F1B-3 pass "after the deploy the checkout is ${R1:0:8} itself, tree ${F1B_TREE:0:12}, clean" || crit F1B-3 fail "after the deploy HEAD is $(head_of)"
    deploy_steps F1B-3 "$EV/deploy-1.log" 'PRODUCTION HOST PREFLIGHT: GO' 'RELEASE APPROVAL: GO' "DEPLOY_APPROVED_SHA=${R1}" 'R6-B4 preflight: switch 0' \
      'R6 migrator switch: 0' '== Backup DB ==' '== Foundation deploy governance gates ==' '== NSF-10 release evidence capture/check (vps profile) ==' \
      '== Laravel cache rebuild (as PHP-FPM runtime user) ==' '== Functional runtime permission + authenticated-authorization smoke ==' \
      'RUNTIME ISOLATION: GO' '== Verify privilege separation (rule 233) ==' '== Restart services ==' "DEPLOY_HEAD_TARGET_MATCH=YES (${R1})" 'DEPLOY OK: '
    [ -f "$EVID_DIR/spent/${REL1}.spent" ] && crit GATES pass "the completed deploy spent release ${REL1} (spend record written inside the release lock)" || crit GATES fail "no spend record for ${REL1}"
    eval_modes "$SAMP_LOG" > "$EV/modes-deploy-1.eval" \
      && crit F1B-1 pass "initial creation through the deploy: config.php absent before, created by the deploy's config:cache, never wider than 0640 — $(cat "$EV/modes-deploy-1.eval")" \
      || crit F1B-1 fail "deploy-1 modes: $(head -n 3 "$EV/modes-deploy-1.eval" | tr '\n' ' ')"
    layout_ok && crit F1B-1 pass "after the deploy: $(layout_line)" || crit F1B-1 fail "after the deploy: $(layout_line)"
    grep -q 'bootstrap/cache/config.php is 0640 or stricter' "$EV/deploy-1.log" && crit F1B-2 pass "the deploy's own gate proved config.php 0640 or stricter" || crit F1B-2 fail "the deploy's gate did not report the config.php mode check"
    systemctl restart php8.3-fpm; sleep 1
    code="$(curl -s -o /dev/null -w '%{http_code}' -H "Host: ${PROD_DOMAIN}" http://127.0.0.1/login)"
    case "$code" in 2??|3??) crit F1B-7 pass "after the deploy: GET /login through nginx -> PHP-FPM: HTTP ${code}" ;; *) crit F1B-7 fail "after the deploy: GET /login returned ${code}" ;; esac
    denial_battery F1B-11 "$CO" "$ADMIN" www-data nobody
    denial_battery F1B-9 "$MIG"
    # replay: the release is spent
    runner replay-1 start --release-id "$REL1" --approved-sha "$R1"
    [ "$RN_RC" = 77 ] && grep -q 'already deployed on this host' "$RN_LOG" && crit GATES pass "replay of the spent release ${REL1}: DENIED before launch (a release deploys once)" \
      || crit GATES fail "the spent release was not refused (exit ${RN_RC})"
  fi
  isolation_probe after-deploy-1

  # ── F1B-4 after a real deploy: the complete rollback R1 -> R0 (switch absent) ───────────────────────────────────
  sampler_start rollback-after-deploy
  run_rollback after-deploy "$R0"
  sampler_stop
  if [ "$RB_RC" = 0 ] && grep -q 'ROLLBACK OK' "$RB_LOG" && [ "$(head_of)" = "$R0" ] && layout_ok; then
    crit F1B-4 pass "rollback compatibility after the runner's deploy: rollback-vps.sh ${R1:0:8} -> ${R0:0:8}, ROLLBACK OK, $(layout_line)"
  else crit F1B-4 fail "the rollback after the deploy did not complete (exit ${RB_RC}, HEAD $(head_of))"; fi
  [ -n "${DEP_ID:-}" ] && { runner verify-stale verify "$DEP_ID"; [ "$RN_RC" != 0 ] && grep -q 'STALE' "$RN_LOG" && crit GATES pass "verify of the rolled-back deploy: STALE, never OK" || crit GATES fail "verify of a rolled-back deploy did not report STALE (exit ${RN_RC})"; }

  # ── F1B-5, the DEPLOY variant: SIGKILL between config:cache and normalisation, then the retry ──────────────────
  REL2=f1b-synthetic-release-2
  set_tip "$(mk_c2 "$REL2" "$R1" "$PINNED_FP" $(( $(date -u +%s) - 60 )) $(( $(date -u +%s) + 7200 )) good)"
  sampler_start deploy-interrupt
  deploy_start 2-killed "$REL2"
  killed=0
  if [ "$RN_RC" = 0 ] && [ -n "$DEP_ID" ]; then
    for _ in $(seq 1 36000); do
      if grep -q 'CREATE config.php' "$SAMP_LOG" && grep -q 'CREATE routes-v7.php' "$SAMP_LOG"; then
        pkill -KILL -s "$DEP_PID" 2>/dev/null; killed=1; break
      fi
      kill -0 "$DEP_PID" 2>/dev/null || break
      sleep 0.05
    done
  fi
  sleep 1
  pkill -KILL -s "$DEP_PID" 2>/dev/null || true
  sampler_stop
  KILLED_ID="$DEP_ID"
  cp "$EVID_DIR/deploy-${KILLED_ID}.log" "$EV/deploy-2-killed.log" 2>/dev/null
  {
    echo "killed=${killed} at $(date -u +%FT%TZ); last log lines at the kill:"; tail -n 6 "$EV/deploy-2-killed.log"
    echo "deploy processes left: $(pgrep -fc 'deploy-vps.sh|deploy-immutable-exec.sh' || true)"
    echo "status file: $(cat "$EVID_DIR/deploy-${KILLED_ID}.status" 2>&1)"
    echo "lock root: $(ls -A /run/daengtisiams-deploy 2>&1 | tr '\n' ' ')"
    echo "release lock free now: $(flock -n /run/daengtisiams-deploy/release.lock true && echo yes || echo no)"
    echo "normalisation reached: $(grep -c '== Re-normalize ownership' "$EV/deploy-2-killed.log")"
    echo "layout at the interruption: $(layout_line)"
  } | tee "$EV/deploy-interrupt-state.txt"
  if [ "$killed" = 1 ] && ! grep -q '== Re-normalize ownership' "$EV/deploy-2-killed.log" && grep -q '== Laravel cache rebuild' "$EV/deploy-2-killed.log"; then
    crit F1B-5 pass "the detached deploy was SIGKILLed (whole session) after config:cache and before its normalisation"
  else crit F1B-5 fail "the kill did not land between config:cache and normalisation in the deploy (killed=${killed})"; fi
  eval_modes "$SAMP_LOG" > "$EV/modes-deploy-interrupt.eval" && crit F1B-5 pass "deploy up to the kill: $(cat "$EV/modes-deploy-interrupt.eval")" \
    || crit F1B-5 fail "deploy up to the kill: $(head -n 3 "$EV/modes-deploy-interrupt.eval" | tr '\n' ' ')"
  [ "$(mode_of "$APP/bootstrap/cache")" = 2770 ] && crit F1B-5 pass "after the killed deploy the directory boundary holds: bootstrap/cache $(own_of "$APP/bootstrap/cache") 2770" \
    || crit F1B-5 fail "after the killed deploy bootstrap/cache is $(mode_of "$APP/bootstrap/cache")"
  denial_battery F1B-5 "$CO" "$MIG" "$ADMIN" www-data nobody
  runner verify-killed verify "$KILLED_ID"
  [ "$RN_RC" != 0 ] && grep -q 'INTERRUPTED' "$RN_LOG" && crit GATES pass "verify of the killed deploy: INTERRUPTED, never OK (exit ${RN_RC})" || crit GATES fail "verify of the killed deploy did not report INTERRUPTED (exit ${RN_RC})"
  isolation_probe after-deploy-interrupt
  deploy_start 2-retry "$REL2"
  [ "$RN_RC" = 0 ] && [ -n "$DEP_ID" ] && deploy_wait 2-retry
  deploy_verify 2-retry
  if [ "${DEP_STATUS:-}" = "exit=0" ] && [ "$VF_RC" = 0 ] && grep -q 'DEPLOY RUNNER OK' "$RN_LOG" && grep -q 'DEPLOY_STALE_SNAPSHOT_RECONCILED=deploy-' "$EV/deploy-2-retry.log"; then
    crit F1B-5 pass "the retry of the unspent release reconciled the killed run's snapshot and completed: DEPLOY RUNNER OK (${DEP_ID})"
  else crit F1B-5 fail "the retry after the killed deploy did not complete as expected (status ${DEP_STATUS:-none}, verify ${VF_RC:-?})"; fi
  layout_ok && crit F1B-5 pass "the retry normalised: $(layout_line)" || crit F1B-5 fail "after the retry: $(layout_line)"

  # ── F1B-10: switch 1 — a synthetic role split, then a deploy whose migrate runs through pgsql_migrate ──────────
  OWNER_ROLE=dms_f1b_owner; MIG_ROLE=dms_f1b_migrator
  PSU() { ( cd / && runuser -u postgres -- psql -X -q -v ON_ERROR_STOP=1 "$@" ); }
  # 1. one migration is rolled back while the runtime still owns the schema, so the switch-1 deploy has one to apply
  as_rt php artisan migrate:status > "$EV/split-migrate-status-before.txt" 2>&1
  if as_rt php artisan migrate:rollback --step=1 --force > "$EV/split-rollback-one.txt" 2>&1; then
    note "rolled back one migration for the switch-1 deploy to apply: $(grep -Eo '[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[A-Za-z0-9_]+' "$EV/split-rollback-one.txt" | head -n 1)"
  else note "migrate:rollback --step=1 failed (see split-rollback-one.txt); the switch-1 deploy will have no pending migration"; fi
  # 2. the synthetic R6-D emulation (as the cluster superuser; PB-7's provisioning, on this database)
  {
    PSU -d postgres <<SQL
CREATE ROLE ${OWNER_ROLE} NOLOGIN;
CREATE ROLE ${MIG_ROLE} LOGIN;
GRANT ${OWNER_ROLE} TO ${MIG_ROLE} WITH INHERIT FALSE, SET TRUE;
SQL
    PSU -d "$DB_NAME" <<SQL
REASSIGN OWNED BY ${DB_USER} TO ${OWNER_ROLE};
ALTER SCHEMA public OWNER TO ${OWNER_ROLE};
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO ${DB_USER};
ALTER DEFAULT PRIVILEGES FOR ROLE ${OWNER_ROLE} IN SCHEMA public GRANT SELECT ON TABLES TO ${DB_USER};
REVOKE CREATE, TEMPORARY ON DATABASE ${DB_NAME} FROM PUBLIC;
GRANT CONNECT ON DATABASE ${DB_NAME} TO ${MIG_ROLE}, ${DB_USER};
SQL
    # As PB-7's fresh-database acceptance: the database belongs to the cluster superuser (check N-9), and PUBLIC
    # cannot connect to the maintenance databases.
    PSU -d postgres <<SQL
ALTER DATABASE ${DB_NAME} OWNER TO postgres;
REVOKE CONNECT, TEMPORARY ON DATABASE postgres FROM PUBLIC;
REVOKE CONNECT, TEMPORARY ON DATABASE template1 FROM PUBLIC;
SQL
    for fn in $(PSU -d "$DB_NAME" -At -c "select distinct p.oid::regprocedure from pg_trigger t join pg_class c on c.oid = t.tgrelid join pg_namespace n on n.oid = c.relnamespace join pg_proc p on p.oid = t.tgfoid where n.nspname = 'public' and not t.tgisinternal"); do
      PSU -d "$DB_NAME" -c "ALTER FUNCTION ${fn} SET search_path = pg_catalog, pg_temp"
    done
    HBA="$(PSU -At -c 'show hba_file')"; IDENT="$(PSU -At -c 'show ident_file')"
    printf 'f1bmig %s %s\n' "$MIG" "$MIG_ROLE" >> "$IDENT"
    { printf 'local %s %s peer map=f1bmig\n' "$DB_NAME" "$MIG_ROLE"; cat "$HBA"; } > "${HBA}.f1b" && cat "${HBA}.f1b" > "$HBA" && rm -f "${HBA}.f1b"
    PSU -c 'select pg_reload_conf()'
  } > "$EV/split-provision.txt" 2>&1 || note "the synthetic split provisioning reported an error (split-provision.txt)"
  PSU -d "$DB_NAME" -At -c "select count(*) filter (where c.relowner = '${DB_USER}'::regrole) || ' runtime-owned / ' || count(*) || ' public tables' from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = 'public' and c.relkind in ('r','p')" > "$EV/split-ownership-before.txt" 2>&1
  note "split: $(cat "$EV/split-ownership-before.txt")"
  # 3. the switch file (root 0640, the canonical socket directory)
  cat > "$SWITCH_FILE" <<SW
DMS_R6_MIGRATOR=1
DMS_R6_MIGRATION_OS_USER=${MIG}
DMS_MIGRATE_SOCKET_DIR=/run/postgresql
DMS_MIGRATE_PORT=5432
DMS_MIGRATE_DATABASE=${DB_NAME}
DMS_MIGRATE_USERNAME=${MIG_ROLE}
DMS_MIGRATE_OWNER_ROLE=${OWNER_ROLE}
DMS_PRIVILEGE_RUNTIME_ROLE=${DB_USER}
SW
  chown root:root "$SWITCH_FILE"; chmod 0640 "$SWITCH_FILE"
  # 4. R6-D's first grants (as the migration account, the deploy's allowlisted environment) and the check as the runtime
  MC="$(mktemp -d /run/f1b-mig-cache.XXXXXX)"; chown "$MIG" "$MC"; chmod 0700 "$MC"
  ( cd "$APP" && runuser -u "$MIG" -- env -i PATH=/usr/local/bin:/usr/bin:/bin HOME=/nonexistent APP_ENV=production LOG_CHANNEL=stderr \
      CACHE_STORE=array QUEUE_CONNECTION=sync SESSION_DRIVER=array DB_CONNECTION=pgsql_migrate DB_MIGRATE_SOCKET_DIR=/run/postgresql \
      DB_MIGRATE_PORT=5432 DB_MIGRATE_DATABASE="$DB_NAME" DB_MIGRATE_USERNAME="$MIG_ROLE" DB_MIGRATE_OWNER_ROLE="$OWNER_ROLE" \
      DB_PRIVILEGE_RUNTIME_ROLE="$DB_USER" APP_CONFIG_CACHE="$MC/config.php" APP_SERVICES_CACHE="$MC/services.php" \
      APP_PACKAGES_CACHE="$MC/packages.php" APP_ROUTES_CACHE="$MC/routes.php" APP_EVENTS_CACHE="$MC/events.php" \
      php artisan foundation:db-privilege-apply --apply ) < /dev/null > "$EV/split-apply.txt" 2>&1
  APPLY_RC=$?
  rm -rf "$MC"
  NC="$(mktemp -d /run/f1b-rt-nocache.XXXXXX)"; chown "$RT" "$NC"; chmod 0700 "$NC"
  ( export DB_MIGRATE_OWNER_ROLE="$OWNER_ROLE" DB_PRIVILEGE_RUNTIME_ROLE="$DB_USER" APP_CONFIG_CACHE="$NC/config.php"; as_rt php artisan foundation:db-privilege-check ) > "$EV/split-check-before.txt" 2>&1
  CHECK_RC=$?
  rm -rf "$NC"
  [ "$APPLY_RC" = 0 ] && [ "$CHECK_RC" = 0 ] && note "synthetic R6-D: first apply exit 0, check MATCH as the runtime before the switch-1 deploy" \
    || note "synthetic R6-D: apply exit ${APPLY_RC}, check exit ${CHECK_RC} (split-apply.txt, split-check-before.txt)"
  # 5. the switch-1 deploy (watch every process of the migration account: environment variable NAMES and secret hits)
  REL3=f1b-synthetic-release-3
  set_tip "$(mk_c2 "$REL3" "$R1" "$PINNED_FP" $(( $(date -u +%s) - 60 )) $(( $(date -u +%s) + 7200 )) good)"
  MIG_UID="$(id -u "$MIG")"
  ( while :; do
      for p in $(pgrep -u "$MIG_UID" 2>/dev/null); do
        e="$(tr '\0' '\n' < "/proc/${p}/environ" 2>/dev/null)" || continue
        printf 'comm=%s secret_hits=%s names=%s\n' "$(cat "/proc/${p}/comm" 2>/dev/null)" "$(printf '%s\n' "$e" | grep -cF -f "$SECRETS/patterns")" \
          "$(printf '%s\n' "$e" | cut -d= -f1 | LC_ALL=C sort | tr '\n' ' ')"
      done
      sleep 0.05
    done ) > /root/f1b-mig-env.raw 2>/dev/null &
  MIG_SAMP=$!
  sampler_start deploy-switch1
  deploy_start 3-switch1 "$REL3"
  [ "$RN_RC" = 0 ] && [ -n "$DEP_ID" ] && deploy_wait 3-switch1
  sampler_stop
  kill "$MIG_SAMP" 2>/dev/null; wait "$MIG_SAMP" 2>/dev/null
  LC_ALL=C sort -u /root/f1b-mig-env.raw > "$EV/migrator-process-environments.txt"; rm -f /root/f1b-mig-env.raw
  deploy_verify 3-switch1
  D3="$EV/deploy-3-switch1.log"
  if [ "${DEP_STATUS:-}" = "exit=0" ] && [ "$VF_RC" = 0 ] && grep -q 'DEPLOY RUNNER OK' "$RN_LOG"; then
    crit F1B-10 pass "switch 1: the full deploy completed, DEPLOY RUNNER OK (${DEP_ID})"
  else crit F1B-10 fail "switch 1: the deploy did not complete (status ${DEP_STATUS:-none}, verify ${VF_RC:-?}; see deploy-3-switch1.log)"; fi
  deploy_steps F1B-10 "$D3" 'R6-B4 preflight: switch 1, the database state agrees' 'R6 migrator switch: 1 (migrations as the dedicated migration OS account through pgsql_migrate)' \
    '== R6-B4 migrate (migration OS account, pgsql_migrate) ==' '== R6-B4 runtime grants (foundation:db-privilege-apply --apply) ==' \
    '== R6-B4 privilege check as the runtime (foundation:db-privilege-check) ==' 'R6-B4: migrations, runtime grants and the privilege check: GO' 'DEPLOY OK: '
  sed -n '/^== R6-B4 migrate (migration OS account, pgsql_migrate) ==/,/^== R6-B4 runtime grants/p' "$D3" | sed 's/\x1b\[[0-9;]*m//g' > "$EV/switch1-migrate-lines.txt"
  grep -q 'DONE' "$EV/switch1-migrate-lines.txt" && crit F1B-10 pass "a migration was applied through pgsql_migrate as the owner role: $(grep -m1 DONE "$EV/switch1-migrate-lines.txt" | sed 's/  */ /g' | cut -c1-120)" \
    || note "no migration line with DONE in the switch-1 migrate (see switch1-migrate-lines.txt)"
  PSU -d "$DB_NAME" -At -c "select count(*) filter (where c.relowner = '${DB_USER}'::regrole) || ' runtime-owned / ' || count(*) || ' public tables' from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = 'public' and c.relkind in ('r','p')" > "$EV/split-ownership-after.txt" 2>&1
  grep -q '^0 runtime-owned' "$EV/split-ownership-after.txt" && crit F1B-10 pass "after the switch-1 deploy the runtime owns no table ($(cat "$EV/split-ownership-after.txt"))" \
    || crit F1B-10 fail "after the switch-1 deploy: $(cat "$EV/split-ownership-after.txt")"
  n_mig="$(wc -l < "$EV/migrator-process-environments.txt")"
  if [ "$n_mig" -gt 0 ] && ! grep -qv 'secret_hits=0 ' "$EV/migrator-process-environments.txt"; then
    crit F1B-10 pass "every observed process of the migration account (${n_mig} distinct environment shapes) held 0 synthetic secret values in its environment"
  elif [ "$n_mig" = 0 ]; then note "no process of the migration account was observed by the 50 ms sampler"
  else crit F1B-10 fail "a migration-account process held a synthetic secret in its environment (migrator-process-environments.txt)"; fi
  grep -q "'${MIG}' cannot read the environment file" "$D3" && grep -q "'${MIG}' cannot read bootstrap/cache/config.php" "$D3" \
    && crit F1B-9 pass "switch 1: the deploy's own isolation gate proved the migration account cannot read the environment file or config.php" \
    || crit F1B-9 fail "switch 1: the deploy's gate did not cover the migration account"
  layout_ok && crit F1B-10 pass "after the switch-1 deploy: $(layout_line)" || crit F1B-10 fail "after the switch-1 deploy: $(layout_line)"
  denial_battery F1B-9 "$MIG"
  # 6. with the role split live, a rollback to a release older than R6-B4 is refused before any change
  run_rollback after-split "$R0"
  [ "$RB_RC" != 0 ] && grep -q 'predates R6-B4' "$RB_LOG" && [ "$(head_of)" = "$R1" ] && ! grep -q '== Backup DB' "$RB_LOG" \
    && crit FAILPATH pass "after the split: a rollback to ${R0:0:8} (pre-R6-B4) is refused before the backup and the checkout" \
    || crit FAILPATH fail "after the split: the rollback to a pre-R6-B4 release was not refused as expected (exit ${RB_RC})"
  isolation_probe after-deploys
fi

###############################################################################
phase "P11 no runtime-secret leakage (patterns from a root-0600 file; names and counts only)"
LEAK="$EV/leak-scan.txt"; : > "$LEAK"; leaks=0
scan() { # scan <label> <paths...>
  local label="$1" hits; shift
  hits="$(grep -rIlF -f "$SECRETS/patterns" -- "$@" 2>/dev/null | wc -l)"
  echo "${label}: ${hits} file(s) holding a synthetic secret value" >> "$LEAK"
  [ "$hits" = 0 ] || { grep -rIlF -f "$SECRETS/patterns" -- "$@" 2>/dev/null | sed 's/^/    file: /' >> "$LEAK"; leaks=$((leaks + hits)); }
}
scan "harness evidence (/f1b/out)" "$OUT"
scan "application logs (storage/logs)" "$APP/storage/logs"
scan "release evidence (storage/release-evidence)" "$APP/storage/release-evidence"
scan "system logs (/var/log)" /var/log
scan "deploy lock root and evidence directories" /run/daengtisiams-deploy /var/lib/daengtisiams-deploy
journalctl --no-pager -o cat > /root/f1b-journal.txt 2>/dev/null
scan "the systemd journal" /root/f1b-journal.txt
find / -xdev \( -path /proc -o -path /sys -o -path /root -o -path /f1b -o -path "$APP/vendor" -o -path "$APP/node_modules" \) -prune -o \
  -type f -perm -o=r -size -20M -print0 2>/dev/null | xargs -0 -r grep -IlF -f "$SECRETS/patterns" 2>/dev/null > /root/f1b-world.txt
echo "world-readable files: $(wc -l < /root/f1b-world.txt) holding a synthetic secret value" >> "$LEAK"
[ -s /root/f1b-world.txt ] && { sed 's/^/    file: /' /root/f1b-world.txt >> "$LEAK"; leaks=$((leaks + $(wc -l < /root/f1b-world.txt))); }
pa=0; for p in /proc/[0-9]*; do tr '\0' '\n' < "$p/cmdline" 2>/dev/null | grep -qF -f "$SECRETS/patterns" && pa=$((pa + 1)); done
echo "process argument vectors (all processes, read by root): ${pa}" >> "$LEAK"; leaks=$((leaks + pa))
for u in "$CO" "$MIG" "$ADMIN"; do
  ev="$(as_user "$u" bash -c 'cat /proc/[0-9]*/environ 2>/dev/null; ps -eo args 2>/dev/null' | grep -cF -f "$SECRETS/patterns")"
  echo "visible to ${u} (other processes' environments + process list): ${ev}" >> "$LEAK"; leaks=$((leaks + ev))
done
echo "by design (not scanned as a leak): the environment file root:${RG} 0640 and bootstrap/cache/config.php ${RT}:${RG} 0640 in 2770" >> "$LEAK"
cat "$LEAK"
[ "$leaks" = 0 ] && crit LEAK pass "no synthetic secret value in any log, evidence file, world-readable file, journal, argument vector or another account's view" \
  || crit LEAK fail "${leaks} leak hit(s) — see leak-scan.txt (names only)"

###############################################################################
phase "P12 isolation after everything; persistence; results"
isolation_probe after-all
if grep -q '^default4: $' "$EV/isolation-monitor.log" && ! grep -Eq '^default[46]: .+' "$EV/isolation-monitor.log" \
   && ! grep -Eq '^main4: .+' "$EV/isolation-monitor.log"; then
  crit ISOLATION pass "isolation monitor: $(grep -c '^== sample' "$EV/isolation-monitor.log") samples across every run (failure paths included): never a default route, the IPv4 main table always empty"
else
  crit ISOLATION fail "the isolation monitor saw a route out"
fi
stop_bg
layout_ok && crit F1B-14 pass "persistence after F1B-2…F1B-13 and every run: $(layout_line)" || crit F1B-14 fail "final layout: $(layout_line)"
if G show "${R1}:tests/Feature/Deploy/RuntimeIdentityIsolationPrivatePathsTest.php" 2>/dev/null | grep -q 'bootstrap/cache'; then
  crit F1B-14 pass "repository regression test present at ${R1:0:8} (RuntimeIdentityIsolationPrivatePathsTest references bootstrap/cache)"
else
  t="$(G grep -l 'bootstrap/cache' "$R1" -- tests 2>/dev/null | grep -i 'PrivatePaths' | head -n 1)"
  [ -n "$t" ] && crit F1B-14 pass "repository regression test present at ${R1:0:8}: ${t#*:}" || crit F1B-14 fail "no repository regression test found for bootstrap/cache in DMS_PRIVATE_PATHS"
fi

journalctl --no-pager -o cat > /root/f1b-journal-final.txt 2>/dev/null
grep -q '^FAIL  \[ISOLATION\]' "$EV/results.txt" && ! [ "${CF[ISOLATION]:-0}" -gt 0 ] && crit ISOLATION fail "a background isolation probe (during a deploy or rollback) found a way out"
{
  [ "$F1B_MODE" = selftest ] && echo "######## MACHINERY SELF-TEST — NON-EVIDENCE: re-pinned authority copy; R1 here is ${R1:0:12}, NOT the code under test ${F1B_REAL_R1:0:12}; nothing below is F1-B evidence"
  echo "== F1-B criteria (full-pass context, this run; mode ${F1B_MODE}; D-12 state ${D12_STATE}; host key: ${HK_KIND})"
  for c in F1B-1 F1B-2 F1B-3 F1B-4 F1B-5 F1B-6 F1B-7 F1B-8 F1B-9 F1B-10 F1B-11 F1B-12 F1B-13 F1B-14 ISOLATION GATES FAILPATH LEAK; do
    p=${CP[$c]:-0}; f=${CF[$c]:-0}; n=${CN[$c]:-0}
    if [ "$f" -gt 0 ]; then r=FAIL; elif [ "$n" -gt 0 ] && [ "$p" -eq 0 ]; then r="NOT RUN"; elif [ "$p" -gt 0 ]; then r=PASS; else r="NOT RUN"; fi
    printf '%-10s %-8s (pass %d, fail %d, not run %d)\n' "$c" "$r" "$p" "$f" "$n"
  done
} | tee "$EV/criteria.txt"
echo "RESULT: $([ "$RES" = 0 ] && echo 'no FAIL' || echo 'FAIL present')"
echo "$RES" > "$OUT/inner.rc"
exit 0
