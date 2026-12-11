#!/usr/bin/env bash
# shellcheck disable=SC2034 # globals shared between r6c-host-lib.sh and r6c-host-steps.sh
# R6-C PR-7 — host scripts HF, HI, CS, CR and RB of OD-R6-2 v19 (§6.6 path 3, §7).
#
# Authority: G6-R6C (owner-signed 2026-12-11). Spec: OD-R6-2 v19
# (sha256 fa18a4b738467f0757b9f81cca439df2dab02db3b6fa054154a2086aa3c4674d),
# §6.6 path 3 (RB), §7.1 (manifest), §7.2 (content copies), §7.3 (CS/CR/HF/HI),
# §7.4 (the reload gate). Every name here is a placeholder: the real values live
# only in a host configuration file outside this repository (§0.3, §0.5).
#
# Shared library, sourced by r6c-hf.sh, r6c-hi.sh, r6c-cs.sh, r6c-cr.sh and
# r6c-rb.sh (each: `r6c_entry <tool> "$@"`). It is never sourced into a shell
# that holds secrets, and it reads the host configuration as DATA (key=value,
# one per line), never as code.
#
# Safety contract (fail closed):
#   - runs only as root (rule 235: through the administrator's password sudo or
#     the held root shell of B3; NEVER through the deploy operator entrypoint);
#   - refuses any target it cannot positively classify: R6C_TARGET=synthetic is
#     refused on a host whose hostname or address is production's or a frozen
#     legacy host's (deploy/production-host.conf); R6C_TARGET=production is
#     refused unless --production-window-record names a root-owned record of an
#     authorised window (B0) for THIS hostname. No production window is
#     authorised today (G6-R6C);
#   - plans by default: without --apply it validates the configuration, the
#     target and the staged hashes, prints the actions and changes nothing;
#   - starts no service on its own: a CR step whose M-pre state is "active"
#     prints START_PENDING and starts the unit only with --start-recorded-active
#     (v19 §7.3 "start it only if M-pre shows it active");
#   - every psql call names <pg16 bin> by absolute path, through runuser to the
#     PostgreSQL OS account, under `env -i` (no PG* variable or anything else is
#     inherited; 67d finding 2) with explicit -h <socket dir> -p <port>;
#   - never reloads PostgreSQL while pg_hba_file_rules or pg_ident_file_mappings
#     reports an error, nor PHP-FPM or nginx without a passing configuration
#     test; B1 (superuser identity, compared as a digest) after every reload.
#
# Exit codes: 0 done (or plan printed), 1 refused / check failed, 2 usage or
# configuration error, 75 BUSY (RB lock held by another process).

# ─── Overridable fixed values (functions, so a test can redefine them after
# sourcing; nothing is taken from the caller's environment) ────────────────────
_r6c_system_path() { printf '%s' '/usr/sbin:/usr/bin:/sbin:/bin'; }
_r6c_euid() { id -u; }
_r6c_hostname() { hostname; }
_r6c_host_addresses() { hostname -I 2>/dev/null || true; }
_r6c_root_uid() { printf '0'; }
_r6c_systemd_etc() { printf '%s' '/etc/systemd/system'; }
_r6c_systemd_run() { printf '%s' '/run/systemd/system'; }
_r6c_now() { date +%s; }
# The top of the ancestry check of HF4 (v19: every parent up to /).
_r6c_ancestry_stop() { printf '%s' '/'; }
_r6c_sleep() { sleep "$1"; }
# The condition of a hold drop-in: a path under /proc can never be created, so
# the condition never holds (A8 item 10 may name another).
_r6c_hold_condition() { printf '%s' 'ConditionPathExists=/proc/r6c-hold-condition-never-holds'; }

R6C_EXIT_REFUSED=1
R6C_EXIT_USAGE=2
R6C_EXIT_BUSY=75

r6c_log() { printf '[r6c %s] %s\n' "${R6C_STEP:-?}" "$*" >&2; }
r6c_die() { r6c_log "REFUSED: $*"; printf 'R6C_STEP=%s RESULT=REFUSED\n' "${R6C_STEP:-?}" >&2; exit "$R6C_EXIT_REFUSED"; }
r6c_usage_die() { r6c_log "USAGE: $*"; exit "$R6C_EXIT_USAGE"; }
r6c_pass() { printf 'R6C_STEP=%s RESULT=PASS\n' "$R6C_STEP"; }

# r6c_do <command…> — every mutation goes through here: printed in plan mode,
# run in apply mode. Read-only probes are called directly.
r6c_do() {
  if [ "${R6C_APPLY:-0}" = 1 ]; then
    "$@"
  else
    printf 'PLAN %s:' "$R6C_STEP"
    printf ' %q' "$@"
    printf '\n'
  fi
}

# ─── Configuration (data, never sourced) ──────────────────────────────────────
declare -gA R6C_CFG=()

r6c_config_load() {
  local file="$1" line key value
  [ -f "$file" ] && [ -r "$file" ] || r6c_usage_die "configuration file not readable: ${file}"
  [ ! -L "$file" ] || r6c_usage_die "configuration file is a symlink: ${file}"
  while IFS= read -r line || [ -n "$line" ]; do
    case "$line" in ''|'#'*) continue ;; esac
    [[ "$line" =~ ^(R6C_[A-Z0-9_]+)=(.*)$ ]] || r6c_usage_die "configuration line is not KEY=value: ${line%%=*}"
    key="${BASH_REMATCH[1]}"
    value="${BASH_REMATCH[2]}"
    [ -z "${R6C_CFG[$key]+x}" ] || r6c_usage_die "configuration key set twice: ${key}"
    R6C_CFG[$key]="$value"
  done <"$file"
}

r6c_cfg() {
  local key="$1"
  [ -n "${R6C_CFG[$key]+x}" ] && [ -n "${R6C_CFG[$key]}" ] || r6c_usage_die "configuration key missing or empty: ${key}"
  printf '%s' "${R6C_CFG[$key]}"
}

r6c_cfg_opt() { printf '%s' "${R6C_CFG[$1]:-}"; }

r6c_cfg_abs() {
  local v
  v="$(r6c_cfg "$1")"
  case "$v" in /*) ;; *) r6c_usage_die "${1} must be an absolute path" ;; esac
  case "$v" in *..*) r6c_usage_die "${1} must not contain '..'" ;; esac
  printf '%s' "$v"
}

r6c_cfg_bool() {
  local v
  v="$(r6c_cfg "$1")"
  case "$v" in 0|1) printf '%s' "$v" ;; *) r6c_usage_die "${1} must be 0 or 1" ;; esac
}

r6c_cfg_account() {
  local v
  v="$(r6c_cfg "$1")"
  [[ "$v" =~ ^[a-z_][a-z0-9_-]{0,31}$ ]] || r6c_usage_die "${1} is not a valid account name"
  printf '%s' "$v"
}

r6c_cfg_sha() {
  local v
  v="$(r6c_cfg "$1")"
  [[ "$v" =~ ^[0-9a-f]{64}$ ]] || r6c_usage_die "${1} must be a lowercase sha256"
  printf '%s' "$v"
}

# ─── Target guard ─────────────────────────────────────────────────────────────
_r6c_authority_value() {
  local file="$1" key="$2" line
  line="$(grep -E "^${key}=" "$file" | tail -n 1)" || true
  line="${line#*=}"
  line="${line%\"}"
  printf '%s' "${line#\"}"
}

_r6c_word_in() {
  local needle="$1" list="$2" w
  [ -n "$needle" ] || return 1
  for w in ${list//,/ }; do [ "$w" = "$needle" ] && return 0; done
  return 1
}

r6c_target_guard() {
  local target authority host addrs a prod_host prod_addr legacy_hosts legacy_addrs record meta
  target="$(r6c_cfg R6C_TARGET)"
  host="$(_r6c_hostname)"
  [ -n "$host" ] || r6c_die "cannot read this host's name"
  case "$target" in
    synthetic)
      authority="$(r6c_cfg_abs R6C_PRODUCTION_AUTHORITY)"
      [ -r "$authority" ] || r6c_die "production authority file not readable: cannot prove this is not production"
      prod_host="$(_r6c_authority_value "$authority" DMS_PRODUCTION_HOSTNAME)"
      prod_addr="$(_r6c_authority_value "$authority" DMS_PRODUCTION_ADDRESS)"
      legacy_hosts="$(_r6c_authority_value "$authority" DMS_FROZEN_LEGACY_HOSTNAMES)"
      legacy_addrs="$(_r6c_authority_value "$authority" DMS_FROZEN_LEGACY_ADDRESSES)"
      [ -n "$prod_host" ] && [ -n "$prod_addr" ] || r6c_die "production authority file names no production host: cannot prove this is not production"
      if [ "$host" = "$prod_host" ] || _r6c_word_in "$host" "$legacy_hosts"; then
        r6c_die "R6C_TARGET=synthetic on a production or frozen legacy host"
      fi
      addrs="$(_r6c_host_addresses)"
      for a in $addrs; do
        if [ "$a" = "$prod_addr" ] || _r6c_word_in "$a" "$legacy_addrs"; then
          r6c_die "R6C_TARGET=synthetic on a host carrying a production or frozen legacy address"
        fi
      done
      ;;
    production)
      record="${R6C_WINDOW_RECORD:-}"
      [ -n "$record" ] || r6c_die "R6C_TARGET=production needs --production-window-record (an authorised window, B0); none is authorised under G6-R6C"
      [ -f "$record" ] && [ ! -L "$record" ] || r6c_die "production window record is not a regular file"
      meta="$(stat -c '%u %a' -- "$record")"
      [ "${meta%% *}" = "$(_r6c_root_uid)" ] || r6c_die "production window record is not root-owned"
      [ $(( 8#${meta##* } & 8#022 )) -eq 0 ] || r6c_die "production window record is writable by group or other"
      grep -qE '^R6C_WINDOW_B0=.+$' "$record" || r6c_die "production window record carries no B0 decision"
      [ "$(_r6c_authority_value "$record" R6C_WINDOW_HOST)" = "$host" ] || r6c_die "production window record names another host"
      ;;
    *) r6c_usage_die "R6C_TARGET must be synthetic or production" ;;
  esac
}

# ─── psql (pinned binary, cleared environment, explicit socket and port) ─────
_r6c_psql_base() {
  local bin
  bin="$(r6c_cfg_abs R6C_PG16_BIN)/psql"
  [ -x "$bin" ] || r6c_die "pinned psql not executable: ${bin}"
  printf '%s' "$bin"
}

# r6c_psql <sql> — one read-only-in-intent query as the bootstrap superuser;
# prints the unaligned, tuples-only result. Nothing from the caller's
# environment reaches psql (env -i), so no PGHOST/PGSERVICE/PGOPTIONS redirects it.
_r6c_pg_conn() {
  # Every value is resolved by an assignment first, so a missing key stops the
  # caller here (set -e) instead of reaching psql as an empty argument.
  local os sock port su db
  os="$(r6c_cfg_account R6C_PG_OS_ACCOUNT)"
  sock="$(r6c_cfg_abs R6C_PG_SOCKET_DIR)"
  port="$(r6c_cfg R6C_PG_PORT)"
  [[ "$port" =~ ^[0-9]{1,5}$ ]] || r6c_usage_die "R6C_PG_PORT is not a port"
  su="$(r6c_cfg R6C_SUPERUSER_ROLE)"
  db="$(r6c_cfg R6C_APP_DB)"
  R6C_PG_ARGS=("$os" "$sock" "$port" "$su" "$db")
}

r6c_psql() {
  local sql="$1" bin
  bin="$(_r6c_psql_base)"
  _r6c_pg_conn
  runuser -u "${R6C_PG_ARGS[0]}" -- env -i LC_ALL=C PATH=/usr/bin:/bin \
    "$bin" -X -A -t -q -v ON_ERROR_STOP=1 \
    -h "${R6C_PG_ARGS[1]}" -p "${R6C_PG_ARGS[2]}" \
    -U "${R6C_PG_ARGS[3]}" -d "${R6C_PG_ARGS[4]}" -c "$sql"
}

# r6c_psql_file_single_tx <file> — §6.6 path 1: the file on stdin, one transaction.
r6c_psql_file_single_tx() {
  local file="$1" bin
  bin="$(_r6c_psql_base)"
  _r6c_pg_conn
  runuser -u "${R6C_PG_ARGS[0]}" -- env -i LC_ALL=C PATH=/usr/bin:/bin \
    "$bin" -X -v ON_ERROR_STOP=1 --single-transaction \
    -h "${R6C_PG_ARGS[1]}" -p "${R6C_PG_ARGS[2]}" \
    -U "${R6C_PG_ARGS[3]}" -d "${R6C_PG_ARGS[4]}" -f - <"$file"
}

# B1 and §5.1 use a new, direct read-only connection. Reload and T use
# their separate, unchanged paths: the read-only setting is not enforcement.
r6c_psql_readonly() {
  local sql="$1" bin
  bin="$(_r6c_psql_base)"
  _r6c_pg_conn
  runuser -u "${R6C_PG_ARGS[0]}" -- env -i LC_ALL=C PATH=/usr/bin:/bin \
    PGOPTIONS='-c default_transaction_read_only=on' \
    "$bin" -X -A -t -q -v ON_ERROR_STOP=1 \
    -h "${R6C_PG_ARGS[1]}" -p "${R6C_PG_ARGS[2]}" \
    -U "${R6C_PG_ARGS[3]}" -d "${R6C_PG_ARGS[4]}" -c "$sql"
}

# B1 — retain the existing identity digest format, but return no row unless
# the fresh connection is the bootstrap superuser in a read-only transaction.
r6c_b1() {
  local got want
  want="$(r6c_cfg_sha R6C_B1_IDENTITY)"
  got="$(r6c_psql_readonly "select pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(pg_catalog.concat_ws('|', current_user, r.rolsuper::pg_catalog.text, pg_catalog.current_setting('port'), pg_catalog.current_setting('data_directory'), (pg_catalog.pg_control_system()).system_identifier::pg_catalog.text, pg_catalog.current_database()), 'UTF8')), 'hex') from pg_catalog.pg_roles r where r.rolname OPERATOR(pg_catalog.=) current_user and current_user OPERATOR(pg_catalog.=) session_user and r.rolsuper and pg_catalog.current_setting('default_transaction_read_only') OPERATOR(pg_catalog.=) 'on' and pg_catalog.current_setting('transaction_read_only') OPERATOR(pg_catalog.=) 'on'")" \
    || r6c_die "B1: the read-only superuser path does not answer"
  [[ "$got" =~ ^[0-9a-f]{64}$ ]] || r6c_die "B1: read-only superuser proof missing or malformed"
  [ "$got" = "$want" ] || r6c_die "B1: the superuser path reaches another identity than IAR-0's"
  r6c_log "B1 PASS (read-only superuser identity equals IAR-0)"
}

# §5.1/§5.2: the committed psql pack emits canonical rows, not a hash.
# Hash the exact stdout bytes (including final LF), never a shell variable
# containing those rows. A failed psql or empty stream must not yield a digest.
r6c_psql_digest_hash() (
  set -o pipefail
  local file="$1" bin result digest
  bin="$(_r6c_psql_base)"
  _r6c_pg_conn
  result="$(runuser -u "${R6C_PG_ARGS[0]}" -- env -i LC_ALL=C PATH=/usr/bin:/bin \
    PGOPTIONS='-c default_transaction_read_only=on' \
    "$bin" -X -A -t -q -v ON_ERROR_STOP=1 --single-transaction \
    -h "${R6C_PG_ARGS[1]}" -p "${R6C_PG_ARGS[2]}" \
    -U "${R6C_PG_ARGS[3]}" -d "${R6C_PG_ARGS[4]}" -f - <"$file" | sha256sum)" || return 1
  digest="${result%% *}"
  [[ "$digest" =~ ^[0-9a-f]{64}$ ]] || return 1
  [ "$digest" != e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855 ] || return 1
  printf '%s\n' "$digest"
)

_r6c_pg_reload_exec() { r6c_psql 'select pg_catalog.pg_reload_conf()' >/dev/null; }

r6c_pg_reload() {
  r6c_do _r6c_pg_reload_exec
  if [ "${R6C_APPLY:-0}" = 1 ]; then r6c_b1; fi
}

r6c_hba_errors() { r6c_psql 'select count(*) from pg_catalog.pg_hba_file_rules where error is not null'; }
r6c_ident_errors() { r6c_psql 'select count(*) from pg_catalog.pg_ident_file_mappings where error is not null'; }

# The superuser's rule: the first error-free rule, without its line number.
r6c_hba_first_rule() {
  r6c_psql "select type || '|' || pg_catalog.array_to_string(database, ',') || '|' || pg_catalog.array_to_string(user_name, ',') || '|' || coalesce(address, '') || '|' || auth_method from pg_catalog.pg_hba_file_rules where error is null order by rule_number limit 1"
}

# ─── Files ────────────────────────────────────────────────────────────────────
r6c_sha() { sha256sum -- "$1" | cut -d' ' -f1; }

# r6c_atomic_write <source> <destination> <uid:gid> <mode>
# A temporary file in the destination's own directory, written, fsynced, given
# its owner and mode, then renamed over the destination (no reader ever sees a
# partial file; v19 HF4).
r6c_atomic_write() {
  local src="$1" dst="$2" owner="$3" mode="$4" tmp
  tmp="$(mktemp -- "$(dirname -- "$dst")/.r6c-tmp.XXXXXX")"
  cat -- "$src" >"$tmp"
  chown -- "$owner" "$tmp"
  chmod -- "$mode" "$tmp"
  sync -- "$tmp"
  mv -fT -- "$tmp" "$dst"
  sync -- "$(dirname -- "$dst")"
}

r6c_meta() { stat -c '%u:%g %a' -- "$1"; }

r6c_require_hash() {
  local file="$1" want="$2" label="$3"
  [ -f "$file" ] && [ ! -L "$file" ] || r6c_die "${label}: missing or not a regular file"
  [ "$(r6c_sha "$file")" = "$want" ] || r6c_die "${label}: sha256 differs from the recorded value"
}

r6c_window() {
  local w meta
  w="$(r6c_cfg_abs R6C_WINDOW_DIR)"
  [ -d "$w" ] && [ ! -L "$w" ] || r6c_die "<window dir> does not exist (created at B6)"
  meta="$(stat -c '%u %a' -- "$w")"
  [ "$meta" = "$(_r6c_root_uid) 700" ] || r6c_die "<window dir> must be root:root 0700"
  printf '%s' "$w"
}

# ─── systemd: links, holds, state ─────────────────────────────────────────────
r6c_unit_ok() { [[ "$1" =~ ^[A-Za-z0-9@._-]+\.(service|timer|path|socket)$ ]] || r6c_usage_die "not a unit name: $1"; }

# Every enablement link in /etc/systemd/system whose name is the unit (a
# `*.wants/`, `*.requires/` or `*.upholds/` link), as "link<TAB>target".
r6c_unit_links() {
  local unit="$1" etc l
  etc="$(_r6c_systemd_etc)"
  for l in "$etc"/*.wants/"$unit" "$etc"/*.requires/"$unit" "$etc"/*.upholds/"$unit"; do
    [ -L "$l" ] || continue
    printf '%s\t%s\n' "$l" "$(readlink -- "$l")"
  done | LC_ALL=C sort
}

r6c_state_dir() {
  local d
  d="$(r6c_window)/state"
  [ -d "$d" ] || r6c_do mkdir -m 0700 -- "$d"
  printf '%s' "$d"
}

# r6c_record_unit <unit> — the unit's links and active state at the moment of
# the stop step (B5 has proven it equal to M-pre). Written once: a re-run keeps
# the first record, so CR restores the pre-window value, not a held one.
r6c_record_unit() {
  local unit="$1" sd
  sd="$(r6c_state_dir)"
  [ -e "$sd/$unit.links" ] && return 0
  if [ "${R6C_APPLY:-0}" != 1 ]; then printf 'PLAN %s: record links and state of %s\n' "$R6C_STEP" "$unit"; return 0; fi
  r6c_unit_links "$unit" >"$sd/$unit.links.tmp"
  systemctl is-active -- "$unit" >"$sd/$unit.active.tmp" 2>/dev/null || true
  mv -f -- "$sd/$unit.active.tmp" "$sd/$unit.active"
  mv -f -- "$sd/$unit.links.tmp" "$sd/$unit.links"
}

r6c_dropin_path() { printf '%s/%s.d/%s' "$1" "$2" "$(r6c_cfg R6C_HOLD_DROPIN)"; }

r6c_write_hold_dropin() {
  local dir="$1" unit="$2" path tmp
  path="$(r6c_dropin_path "$dir" "$unit")"
  [ -f "$path" ] && return 0
  if [ "${R6C_APPLY:-0}" != 1 ]; then printf 'PLAN %s: install hold drop-in %s\n' "$R6C_STEP" "$path"; return 0; fi
  mkdir -p -- "$(dirname -- "$path")"
  tmp="$(mktemp)"
  printf '# R6-C hold (OD-R6-2 v19 §7.3); removed only by its CR step.\n[Unit]\n%s\n' "$(_r6c_hold_condition)" >"$tmp"
  r6c_atomic_write "$tmp" "$path" "$(_r6c_root_uid):$(_r6c_root_uid)" 0644
  rm -f -- "$tmp"
}

r6c_remove_hold_dropin() {
  local path
  path="$(r6c_dropin_path "$1" "$2")"
  [ -e "$path" ] || return 0
  r6c_do rm -f -- "$path"
  r6c_do rmdir --ignore-fail-on-non-empty -- "$(dirname -- "$path")"
}

# Stop, remove the recorded enablement links (the disable), install a hold.
r6c_hold_unit() {
  local unit="$1" holddir="$2" link _target
  r6c_unit_ok "$unit"
  r6c_record_unit "$unit"
  if systemctl is-active --quiet -- "$unit"; then r6c_do systemctl stop -- "$unit"; fi
  while IFS=$'\t' read -r link _target; do
    [ -n "$link" ] || continue
    r6c_do rm -f -- "$link"
  done < <(r6c_unit_links "$unit")
  r6c_write_hold_dropin "$holddir" "$unit"
}

# Remove the hold, re-create exactly the recorded links, and report (or, with
# --start-recorded-active, perform) the start the recorded state asks for.
r6c_release_unit() {
  local unit="$1" holddir="$2" sd link target active
  r6c_unit_ok "$unit"
  sd="$(r6c_window)/state"
  [ -f "$sd/$unit.links" ] && [ -f "$sd/$unit.active" ] || r6c_die "no CS record of ${unit}: nothing proves its pre-window state"
  r6c_remove_hold_dropin "$holddir" "$unit"
  while IFS=$'\t' read -r link target; do
    [ -n "$link" ] || continue
    [ -L "$link" ] && [ "$(readlink -- "$link")" = "$target" ] && continue
    [ ! -e "$link" ] || r6c_die "a different file sits where ${unit}'s link was: ${link}"
    r6c_do mkdir -p -- "$(dirname -- "$link")"
    r6c_do ln -s -- "$target" "$link"
  done <"$sd/$unit.links"
  active="$(cat -- "$sd/$unit.active")"
  RELEASED_ACTIVE+=("$unit=$active")
}

r6c_start_recorded() {
  local entry unit active
  r6c_do systemctl daemon-reload
  for entry in "${RELEASED_ACTIVE[@]}"; do
    unit="${entry%%=*}"
    active="${entry#*=}"
    [ "$active" = active ] || continue
    if [ "${R6C_START_ACTIVE:-0}" = 1 ]; then
      r6c_do systemctl start -- "$unit"
    else
      printf 'START_PENDING unit=%s (recorded active; re-run with --start-recorded-active)\n' "$unit"
    fi
  done
}

# Effective state read back after daemon-reload (§7.4): a held unit is neither
# active nor enabled.
r6c_assert_held() {
  local unit="$1" en
  [ "${R6C_APPLY:-0}" = 1 ] || return 0
  ! systemctl is-active --quiet -- "$unit" || r6c_die "${unit} is still active after its hold"
  [ -z "$(r6c_unit_links "$unit")" ] || r6c_die "${unit} still has an enablement link after its hold"
  en="$(systemctl is-enabled -- "$unit" 2>/dev/null || true)"
  case "$en" in enabled|enabled-runtime) r6c_die "${unit} still reads ${en}" ;; esac
}

# ─── The DMS pool predicate (§7.1) ───────────────────────────────────────────
r6c_pool_processes() {
  local n acct
  acct="$(r6c_cfg_account R6C_RUNTIME_OS_ACCOUNT)"
  n="$(pgrep -c -u "$acct" 2>/dev/null)" || n=0
  printf '%s' "${n:-0}"
}

r6c_pool_socket_accepts() {
  local sock php
  sock="$(r6c_cfg_abs R6C_FPM_SOCKET)"
  php="$(r6c_cfg_abs R6C_PHP_BIN)"
  [ -S "$sock" ] || return 1
  "$php" -r 'exit(@stream_socket_client("unix://".$argv[1], $e, $s, 1) ? 0 : 1);' "$sock" >/dev/null 2>&1
}

r6c_pool_predicate() {
  local n accepts=0
  n="$(r6c_pool_processes)"
  if r6c_pool_socket_accepts; then accepts=1; fi
  if [ "$n" = 0 ] && [ "$accepts" = 0 ]; then echo stopped
  elif [ "$n" != 0 ] && [ "$accepts" = 1 ]; then echo serving
  else echo neither; fi
}

# r6c_pool_wait <stopped|serving> — re-read within the bound A11 item 7 fixes;
# not there at the bound is FAIL.
r6c_pool_wait() {
  local want="$1" deadline p bound now
  [ "${R6C_APPLY:-0}" = 1 ] || return 0
  bound="$(r6c_cfg R6C_FPM_WAIT_SECONDS)"
  [[ "$bound" =~ ^[0-9]{1,5}$ ]] || r6c_usage_die "R6C_FPM_WAIT_SECONDS is not a number of seconds"
  now="$(_r6c_now)"
  deadline=$(( now + bound ))
  while :; do
    p="$(r6c_pool_predicate)"
    [ "$p" = "$want" ] && { r6c_log "pool predicate: ${p}"; return 0; }
    [ "$(_r6c_now)" -ge "$deadline" ] && r6c_die "pool predicate reads ${p}, not ${want}, at the bound"
    _r6c_sleep "${R6C_POLL_SECONDS:-1}"
  done
}

r6c_fpm_test() {
  local bin
  bin="$(r6c_cfg_abs R6C_FPM_TEST_BIN)"
  "$bin" -t >/dev/null 2>&1
}

# ─── Manifest (§7.1): metadata and hashes only ────────────────────────────────
r6c_manifest_line() {
  local p="$1" acl="-"
  if [ -L "$p" ]; then printf '%s|link|%s|%s\n' "$p" "$(readlink -- "$p")" "$(stat -c '%u:%g' -- "$p")"; return; fi
  if [ ! -e "$p" ]; then printf '%s|absent\n' "$p"; return; fi
  if command -v getfacl >/dev/null 2>&1; then
    local a
    a="$(getfacl -c -s -p -- "$p" 2>/dev/null || true)"
    [ -z "$a" ] || acl="$(printf '%s' "$a" | sha256sum | cut -d' ' -f1)"
  fi
  if [ -d "$p" ]; then printf '%s|dir|-|%s|%s\n' "$p" "$(stat -c '%u:%g|%a' -- "$p")" "$acl"
  else printf '%s|file|%s|%s|%s\n' "$p" "$(r6c_sha "$p")" "$(stat -c '%u:%g|%a' -- "$p")" "$acl"; fi
}

r6c_manifest_render() {
  local list="$1" p
  while IFS= read -r p || [ -n "$p" ]; do
    case "$p" in ''|'#'*) continue ;; /*) ;; *) r6c_usage_die "manifest path not absolute: ${p}" ;; esac
    r6c_manifest_line "$p"
  done <"$list"
}

# ─── Entry ────────────────────────────────────────────────────────────────────
declare -ga RELEASED_ACTIVE=()

r6c_entry() {
  local tool="$1" config="" step="" arg
  shift
  set -euo pipefail
  # A failure inside $(…) must stop the step too, not only at the top level:
  # without this a missing key in a nested substitution would reach a command
  # as an empty argument (fail closed).
  shopt -s inherit_errexit
  umask 077
  PATH="$(_r6c_system_path)"
  export PATH
  # Nothing PG* (or any libpq setting) survives in this process either.
  for arg in $(compgen -e); do case "$arg" in PG*) unset "$arg" ;; esac; done
  R6C_APPLY=0
  R6C_START_ACTIVE=0
  R6C_WINDOW_RECORD=""
  R6C_ONLY=""
  while [ $# -gt 0 ]; do
    case "$1" in
      --config) [ $# -ge 2 ] || r6c_usage_die "--config needs a file"; config="$2"; shift 2 ;;
      --apply) R6C_APPLY=1; shift ;;
      --start-recorded-active) R6C_START_ACTIVE=1; shift ;;
      --production-window-record) [ $# -ge 2 ] || r6c_usage_die "--production-window-record needs a file"; R6C_WINDOW_RECORD="$2"; shift 2 ;;
      --only) [ $# -ge 2 ] || r6c_usage_die "--only needs a list"; R6C_ONLY="$2"; shift 2 ;;
      -*) r6c_usage_die "unknown option: $1" ;;
      *) [ -z "$step" ] || r6c_usage_die "one step per run"; step="$1"; shift ;;
    esac
  done
  [ -n "$config" ] || r6c_usage_die "--config <host configuration> is required"
  if [ "$tool" = rb ]; then step="${step:-RB}"; fi
  [ -n "$step" ] || r6c_usage_die "a step is required"
  R6C_STEP="$step"
  [ "$(_r6c_euid)" = 0 ] || { R6C_STEP="$step"; r6c_die "must run as root (rule 235: administrator sudo or the held root shell; never the deploy operator)"; }
  r6c_config_load "$config"
  r6c_target_guard
  case "$tool:$step" in
    hf:HF1|hf:HF2|hf:HF3|hf:HF4|hi:HI1|hi:HI2|hi:HI3|hi:HI4|cs:CS1|cs:CS2|cs:CS3|cs:CS4|cs:CS5|cs:CS6|cr:CR1|cr:CR2|cr:CR3|cr:CR4|cr:CR5|cr:CR6|rb:RB) ;;
    *) r6c_usage_die "step ${step} does not belong to ${tool}" ;;
  esac
  [ "$R6C_APPLY" = 1 ] || r6c_log "plan mode: nothing is changed (add --apply)"
  "r6c_step_${step}"
  if [ "$R6C_APPLY" = 1 ]; then r6c_pass; else printf 'R6C_STEP=%s RESULT=PLAN\n' "$step"; fi
}

# shellcheck source=scripts/r6c/host/r6c-host-steps.sh
. "$(dirname -- "${BASH_SOURCE[0]}")/r6c-host-steps.sh"
