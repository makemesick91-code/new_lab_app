#!/usr/bin/env bash
# shellcheck disable=SC2034 # globals shared between r6c-host-lib.sh and r6c-host-steps.sh
# R6-C PR-7 — the steps of OD-R6-2 v20 §7.3 (HF1–HF4, HI1–HI4, CS1–CS6,
# CR1–CR6) and §6.6 path 3 (RB). Sourced by r6c-host-lib.sh; see its header
# for the safety contract. Each step is idempotent where v20 lets RB re-run it
# ("CS1 if the DMS pool file is in <FPM pool dir>", "every drop-in that is
# missing"): a step whose effect is already in place checks it and changes
# nothing.
#
# Staged material (B6) lives in <window dir> under fixed relative names:
#   copies/   root-only M-pre content copies (pg_hba.conf, pg_ident.conf,
#             switch, nginx-site, cs5/<name>)
#   staged/   the new contents (pg_hba.conf.new, pg_ident.conf.new,
#             switch.new, nginx-site.maintenance, cs5/<name>)
#   pool/     the DMS pool file while CS1 holds it
#   state/    what each CS step found (links, active state), written once

# ─── HF: host forward ─────────────────────────────────────────────────────────
r6c_step_HF1() {
  local acct shell line status
  acct="$(r6c_cfg_account R6C_MIGRATION_OS_ACCOUNT)"
  shell="$(r6c_cfg_abs R6C_NOLOGIN_SHELL)"
  if line="$(getent passwd "$acct")"; then
    [ "$(cut -d: -f7 <<<"$line")" = "$shell" ] || r6c_die "<migration OS account> exists with another shell: not HF1's account"
    r6c_log "<migration OS account> already present with the no-login shell"
  else
    r6c_do useradd --system --user-group --no-create-home --home-dir /nonexistent --shell "$shell" -- "$acct"
  fi
  [ "$R6C_APPLY" = 1 ] || return 0
  line="$(getent passwd "$acct")" || r6c_die "<migration OS account> not created"
  [ "$(cut -d: -f7 <<<"$line")" = "$shell" ] || r6c_die "<migration OS account> has a login shell"
  status="$(passwd -S -- "$acct" | awk '{print $2}')"
  case "$status" in L|LK) ;; *) r6c_die "<migration OS account> password is not locked (status ${status})" ;; esac
}

# _r6c_install_conf <label> <target key> <new key> <copy name> <new name> <errors fn>
_r6c_install_conf() {
  local label="$1" tkey="$2" nkey="$3" cname="$4" nname="$5" errfn="$6" w target new copy cur meta
  w="$(r6c_window)"
  target="$(r6c_cfg_abs "$tkey")"
  new="${w}/staged/${nname}"
  copy="${w}/copies/${cname}"
  r6c_require_hash "$new" "$(r6c_cfg_sha "$nkey")" "staged ${label}"
  r6c_require_hash "$copy" "$(r6c_cfg_sha "${tkey}_MPRE_SHA256")" "M-pre copy of ${label}"
  cur="$(r6c_sha "$target")"
  if [ "$cur" = "$(r6c_sha "$new")" ]; then
    r6c_log "${label} already carries the staged content"
  else
    [ "$cur" = "$(r6c_sha "$copy")" ] || r6c_die "${label} is neither M-pre nor the staged content"
    meta="$(r6c_meta "$target")"
    r6c_do r6c_atomic_write "$new" "$target" "${meta% *}" "${meta#* }"
  fi
  [ "$R6C_APPLY" = 1 ] || return 0
  if [ "$("$errfn")" != 0 ]; then
    meta="$(r6c_meta "$target")"
    r6c_atomic_write "$copy" "$target" "${meta% *}" "${meta#* }"
    r6c_die "${label} reports an error: M-pre copy restored, nothing reloaded (§7.4)"
  fi
}

r6c_step_HF2() {
  _r6c_install_conf pg_ident R6C_PG_IDENT_FILE R6C_IDENT_NEW_SHA256 pg_ident.conf pg_ident.conf.new r6c_ident_errors
}

r6c_step_HF3() {
  local sd before after su
  sd="$(r6c_state_dir)"
  if [ "$R6C_APPLY" = 1 ] && [ ! -f "$sd/hba-first-rule" ]; then
    r6c_hba_first_rule >"$sd/hba-first-rule"
  fi
  _r6c_install_conf pg_hba R6C_PG_HBA_FILE R6C_HBA_NEW_SHA256 pg_hba.conf pg_hba.conf.new r6c_hba_errors
  if [ "$R6C_APPLY" = 1 ]; then
    [ "$(r6c_ident_errors)" = 0 ] || r6c_die "pg_ident reports an error: no reload (§7.4)"
    before="$(cat -- "$sd/hba-first-rule")"
    after="$(r6c_hba_first_rule)"
    [ "$before" = "$after" ] || r6c_die "the superuser's rule is no longer first and unchanged: no reload"
    su="$(r6c_cfg R6C_SUPERUSER_ROLE)"
    _r6c_word_in "$su" "$(cut -d'|' -f3 <<<"$after")" || r6c_die "the first rule is not the superuser's"
  fi
  r6c_pg_reload
}

r6c_step_HF4() {
  local w new target owner sd dir created=() d m
  w="$(r6c_window)"
  target="$(r6c_cfg_abs R6C_SWITCH_FILE)"
  owner="$(r6c_cfg R6C_SWITCH_OWNER)"
  [[ "$owner" =~ ^[0-9]+:[0-9]+$ ]] || r6c_usage_die "R6C_SWITCH_OWNER must be uid:gid"
  new="${w}/staged/switch.new"
  r6c_require_hash "$new" "$(r6c_cfg_sha R6C_SWITCH_NEW_SHA256)" "staged switch file"
  [ "$(r6c_cfg_opt R6C_HF4_REBUILD_CONFIG_CACHE)" != 1 ] || r6c_die "a config-cache rebuild is not implemented here: A8 has not listed it"
  sd="$(r6c_state_dir)"
  dir="$(dirname -- "$target")"
  while [ ! -d "$dir" ]; do created=("$dir" "${created[@]}"); dir="$(dirname -- "$dir")"; done
  if [ "${#created[@]}" -gt 0 ]; then
    if [ "$R6C_APPLY" = 1 ] && [ ! -f "$sd/hf4-created-dirs" ]; then printf '%s\n' "${created[@]}" >"$sd/hf4-created-dirs"; fi
    for d in "${created[@]}"; do
      r6c_do mkdir -m 0755 -- "$d"
      r6c_do chown -- "$(_r6c_root_uid):$(_r6c_root_uid)" "$d"
    done
  fi
  if [ "$R6C_APPLY" = 1 ]; then
    d="$(dirname -- "$target")"
    while :; do
      m="$(stat -c '%u %a' -- "$d")"
      [ "${m%% *}" = "$(_r6c_root_uid)" ] || r6c_die "a directory above the switch file is not root-owned: ${d}"
      [ $(( 8#${m##* } & 8#022 )) -eq 0 ] || r6c_die "a directory above the switch file is group- or other-writable: ${d}"
      [ "$d" = / ] || [ "$d" = "$(_r6c_ancestry_stop)" ] && break
      d="$(dirname -- "$d")"
    done
  fi
  if [ -f "$target" ] && [ "$(r6c_sha "$target")" = "$(r6c_sha "$new")" ] && [ "$(r6c_meta "$target")" = "${owner} 640" ]; then
    r6c_log "switch file already carries the staged content"
    return 0
  fi
  r6c_do r6c_atomic_write "$new" "$target" "$owner" 0640
}

# ─── HI: host inverse ─────────────────────────────────────────────────────────
r6c_step_HI1() {
  local w target present copy meta sd d
  w="$(r6c_window)"
  target="$(r6c_cfg_abs R6C_SWITCH_FILE)"
  present="$(r6c_cfg_bool R6C_SWITCH_PRESENT_AT_MPRE)"
  sd="${w}/state"
  if [ "$present" = 1 ]; then
    copy="${w}/copies/switch"
    r6c_require_hash "$copy" "$(r6c_cfg_sha R6C_SWITCH_MPRE_SHA256)" "M-pre copy of the switch file"
    meta="$(r6c_cfg R6C_SWITCH_MPRE_META)"
    [[ "$meta" =~ ^[0-9]+:[0-9]+\ [0-7]{3,4}$ ]] || r6c_usage_die "R6C_SWITCH_MPRE_META must be 'uid:gid mode'"
    if [ -f "$target" ] && [ "$(r6c_sha "$target")" = "$(r6c_sha "$copy")" ] && [ "$(r6c_meta "$target")" = "$meta" ]; then
      r6c_log "switch file already equals M-pre"
    else
      r6c_do r6c_atomic_write "$copy" "$target" "${meta% *}" "${meta#* }"
    fi
  else
    if [ -e "$target" ] || [ -L "$target" ]; then r6c_do rm -f -- "$target"; fi
    if [ -f "$sd/hf4-created-dirs" ]; then
      # deepest first; a directory that is not empty is a FAIL at HI4, never forced
      while IFS= read -r d; do
        [ -d "$d" ] && r6c_do rmdir -- "$d"
      done < <(tac -- "$sd/hf4-created-dirs")
    fi
  fi
}

_r6c_restore_conf() {
  local label="$1" tkey="$2" cname="$3" w target copy meta
  w="$(r6c_window)"
  target="$(r6c_cfg_abs "$tkey")"
  copy="${w}/copies/${cname}"
  r6c_require_hash "$copy" "$(r6c_cfg_sha "${tkey}_MPRE_SHA256")" "M-pre copy of ${label}"
  if [ "$(r6c_sha "$target")" = "$(r6c_sha "$copy")" ]; then r6c_log "${label} already equals M-pre"; return 0; fi
  meta="$(r6c_meta "$target")"
  r6c_do r6c_atomic_write "$copy" "$target" "${meta% *}" "${meta#* }"
}

r6c_step_HI2() {
  _r6c_restore_conf pg_hba R6C_PG_HBA_FILE pg_hba.conf
  _r6c_restore_conf pg_ident R6C_PG_IDENT_FILE pg_ident.conf
  if [ "$R6C_APPLY" = 1 ]; then
    [ "$(r6c_hba_errors)" = 0 ] || r6c_die "pg_hba reports an error after the restore: no reload (§7.4)"
    [ "$(r6c_ident_errors)" = 0 ] || r6c_die "pg_ident reports an error after the restore: no reload (§7.4)"
  fi
  r6c_pg_reload
}

r6c_step_HI3() {
  local acct n list owned roots
  acct="$(r6c_cfg_account R6C_MIGRATION_OS_ACCOUNT)"
  list="$(r6c_cfg_abs R6C_MANIFEST_PATHS)"
  roots="$(r6c_cfg R6C_OWNERSHIP_SCAN_ROOTS)"
  if ! getent passwd "$acct" >/dev/null; then
    r6c_log "<migration OS account> already absent"
  else
    n="$(pgrep -c -u "$acct" 2>/dev/null)" || n=0
    [ "$n" = 0 ] || r6c_die "<migration OS account> runs ${n} process(es)"
    # shellcheck disable=SC2086 # roots is a configured, space-separated list
    owned="$(find $roots -xdev -user "$acct" -print 2>/dev/null | LC_ALL=C sort | comm -23 - <(grep -v '^#' "$list" | LC_ALL=C sort) || true)"
    [ -z "$owned" ] || r6c_die "<migration OS account> owns files outside the manifest"
    r6c_do userdel -- "$acct"
  fi
  if getent group "$acct" >/dev/null; then r6c_do groupdel -- "$acct"; fi
  [ "$R6C_APPLY" = 1 ] || return 0
  ! getent passwd "$acct" >/dev/null || r6c_die "<migration OS account> still exists"
  ! getent group "$acct" >/dev/null || r6c_die "<migration OS account>'s group still exists"
}

r6c_step_HI4() {
  local list expect got
  list="$(r6c_cfg_abs R6C_MANIFEST_PATHS)"
  expect="$(r6c_cfg_abs R6C_HI4_EXPECTED)"
  r6c_require_hash "$expect" "$(r6c_cfg_sha R6C_HI4_EXPECTED_SHA256)" "expected manifest"
  got="$(r6c_manifest_render "$list")"
  if [ "$got" != "$(cat -- "$expect")" ]; then
    diff <(printf '%s\n' "$got") "$expect" | grep -E '^[<>]' | cut -d'|' -f1 | sort -u >&2 || true
    r6c_die "the host manifest differs from its expected value (paths above)"
  fi
  r6c_log "manifest equals its expected value"
}

# ─── CS: client stop ──────────────────────────────────────────────────────────
_r6c_pool_paths() {
  local w name
  w="$(r6c_window)"
  name="$(r6c_cfg R6C_FPM_POOL_FILE)"
  [[ "$name" =~ ^[A-Za-z0-9._-]+$ ]] || r6c_usage_die "R6C_FPM_POOL_FILE must be a bare file name"
  R6C_POOL_LIVE="$(r6c_cfg_abs R6C_FPM_POOL_DIR)/${name}"
  R6C_POOL_HELD="${w}/pool/${name}"
}

r6c_step_CS1() {
  local want unit
  _r6c_pool_paths
  want="$(r6c_cfg_sha R6C_FPM_POOL_SHA256)"
  unit="$(r6c_cfg R6C_FPM_MASTER_UNIT)"
  r6c_unit_ok "$unit"
  if [ -e "$R6C_POOL_LIVE" ] && [ -e "$R6C_POOL_HELD" ]; then r6c_die "the pool file is both live and held"; fi
  if [ -e "$R6C_POOL_HELD" ] && [ ! -e "$R6C_POOL_LIVE" ]; then
    r6c_require_hash "$R6C_POOL_HELD" "$want" "held pool file"
    r6c_log "pool file already held"
  else
    r6c_require_hash "$R6C_POOL_LIVE" "$want" "live pool file"
    [ -d "$(dirname -- "$R6C_POOL_HELD")" ] || r6c_do mkdir -m 0700 -- "$(dirname -- "$R6C_POOL_HELD")"
    r6c_do mv -T -- "$R6C_POOL_LIVE" "$R6C_POOL_HELD"
    if [ "$R6C_APPLY" = 1 ] && ! r6c_fpm_test; then
      mv -T -- "$R6C_POOL_HELD" "$R6C_POOL_LIVE"
      r6c_die "PHP-FPM configuration test fails: pool file moved back, nothing reloaded (§7.4)"
    fi
    r6c_do systemctl reload -- "$unit"
  fi
  r6c_pool_wait stopped
}

_r6c_nginx_conf() {
  local mode="$1" w target new copy meta bin unit
  w="$(r6c_window)"
  target="$(r6c_cfg_abs R6C_NGINX_SITE_FILE)"
  bin="$(r6c_cfg_abs R6C_NGINX_BIN)"
  unit="$(r6c_cfg R6C_NGINX_UNIT)"
  r6c_unit_ok "$unit"
  new="${w}/staged/nginx-site.maintenance"
  copy="${w}/copies/nginx-site"
  r6c_require_hash "$copy" "$(r6c_cfg_sha R6C_NGINX_SITE_MPRE_SHA256)" "M-pre copy of the site configuration"
  if [ "$mode" = install ]; then
    r6c_require_hash "$new" "$(r6c_cfg_sha R6C_NGINX_MAINT_SHA256)" "staged maintenance configuration"
    if [ "$(r6c_sha "$target")" = "$(r6c_sha "$new")" ]; then r6c_log "maintenance configuration already installed"; return 0; fi
    [ "$(r6c_sha "$target")" = "$(r6c_sha "$copy")" ] || r6c_die "site configuration is neither M-pre nor the maintenance one"
    meta="$(r6c_meta "$target")"
    r6c_do r6c_atomic_write "$new" "$target" "${meta% *}" "${meta#* }"
  else
    if [ "$(r6c_sha "$target")" = "$(r6c_sha "$copy")" ]; then r6c_log "site configuration already equals M-pre"; return 0; fi
    meta="$(r6c_meta "$target")"
    r6c_do r6c_atomic_write "$copy" "$target" "${meta% *}" "${meta#* }"
  fi
  if [ "$R6C_APPLY" = 1 ] && ! "$bin" -t >/dev/null 2>&1; then
    meta="$(r6c_meta "$target")"
    r6c_atomic_write "$copy" "$target" "${meta% *}" "${meta#* }"
    r6c_die "nginx -t fails: M-pre copy restored, nothing reloaded (§7.4)"
  fi
  r6c_do systemctl reload -- "$unit"
}

r6c_step_CS2() {
  if [ "$(r6c_cfg_bool R6C_CS2_MAINTENANCE)" = 0 ]; then r6c_log "A8 lists no maintenance page: CS2 does nothing"; return 0; fi
  _r6c_nginx_conf install
}

r6c_step_CS3() {
  local unit
  unit="$(r6c_cfg R6C_QUEUE_UNIT)"
  r6c_hold_unit "$unit" "$(_r6c_systemd_run)"
  r6c_do systemctl daemon-reload
  r6c_assert_held "$unit"
}

r6c_step_CS4() {
  local list u run
  list="$(r6c_cfg_opt R6C_TS_PAUSE_UNITS)"
  run="$(_r6c_systemd_run)"
  [ -n "$list" ] || { r6c_log "the B4 decision pauses no TS entry"; return 0; }
  for u in $list; do r6c_hold_unit "$u" "$run"; done
  r6c_do systemctl daemon-reload
  for u in $list; do r6c_assert_held "$u"; done
}

# The OD-UPD (ii) record (A24-S, A8 item 11). Without it CS5 and CR5 refuse:
# OD-UPD names what is held, nothing here guesses it. Lines:
#   systemd|<unit>|mask      (unit installed only under /usr/lib)
#   systemd|<unit>|dropin    (persistent drop-in in /etc/systemd/system/<unit>.d)
#   file|<absolute target>|<name under staged/cs5 and copies/cs5>
# A timer's services and path or socket units are listed as their own lines.
_r6c_odupd_record() {
  local rec
  rec="$(r6c_cfg_opt R6C_ODUPD_RECORD)"
  [ -n "$rec" ] || r6c_die "no OD-UPD record configured: CS5/CR5 hold until the OD-UPD record (A24-S, A8 item 11) exists"
  case "$rec" in /*) ;; *) r6c_usage_die "R6C_ODUPD_RECORD must be an absolute path" ;; esac
  r6c_require_hash "$rec" "$(r6c_cfg_sha R6C_ODUPD_RECORD_SHA256)" "OD-UPD record"
  printf '%s' "$rec"
}

r6c_step_CS5() {
  local rec kind a b etc w held=()
  rec="$(_r6c_odupd_record)"
  etc="$(_r6c_systemd_etc)"
  w="$(r6c_window)"
  while IFS='|' read -r kind a b || [ -n "$kind" ]; do
    case "$kind" in ''|'#'*) continue ;; esac
    case "$kind:$b" in
      systemd:mask)
        r6c_unit_ok "$a"
        if [ -L "$etc/$a" ] && [ "$(readlink -- "$etc/$a")" = /dev/null ]; then r6c_log "${a} already masked"; held+=("$a"); continue; fi
        [ ! -e "$etc/$a" ] && [ ! -L "$etc/$a" ] || r6c_die "${a} has a unit file in /etc: a mask cannot hold it (A8 must name a drop-in)"
        r6c_hold_unit "$a" "$etc"
        # the mask replaces the drop-in for this kind
        r6c_remove_hold_dropin "$etc" "$a"
        r6c_do ln -s -- /dev/null "$etc/$a"
        held+=("$a")
        ;;
      systemd:dropin)
        r6c_hold_unit "$a" "$etc"
        held+=("$a")
        ;;
      file:*)
        case "$a" in /*) ;; *) r6c_usage_die "OD-UPD file target not absolute" ;; esac
        [[ "$b" =~ ^[A-Za-z0-9._-]+$ ]] || r6c_usage_die "OD-UPD file entry needs a bare staged name"
        [ -f "$w/staged/cs5/$b" ] && [ -f "$w/copies/cs5/$b" ] || r6c_die "staged or copied content for ${b} missing"
        if [ "$(r6c_sha "$a")" = "$(r6c_sha "$w/staged/cs5/$b")" ]; then r6c_log "${a} already held"; continue; fi
        [ "$(r6c_sha "$a")" = "$(r6c_sha "$w/copies/cs5/$b")" ] || r6c_die "${a} is neither M-pre nor its held content"
        local meta
        meta="$(r6c_meta "$a")"
        r6c_do r6c_atomic_write "$w/staged/cs5/$b" "$a" "${meta% *}" "${meta#* }"
        ;;
      *) r6c_die "OD-UPD record kind not supported here: ${kind} (a snap hold or other mechanism needs its own step)" ;;
    esac
  done <"$rec"
  r6c_do systemctl daemon-reload
  for a in "${held[@]}"; do r6c_assert_held "$a"; done
}

_r6c_packages() {
  local list p
  list="$(r6c_cfg R6C_HOLD_PACKAGES)"
  for p in $list; do
    [[ "$p" =~ ^([a-z0-9][a-z0-9.+-]+)=([A-Za-z0-9.+:~-]+)$ ]] || r6c_usage_die "R6C_HOLD_PACKAGES entry is not name=version: ${p}"
    if [ -n "$R6C_ONLY" ] && ! _r6c_word_in "${BASH_REMATCH[1]}" "$R6C_ONLY"; then continue; fi
    printf '%s %s\n' "${BASH_REMATCH[1]}" "${BASH_REMATCH[2]}"
  done
}

_r6c_is_held() { apt-mark showhold | grep -qxF -- "$1"; }

# --only (PHR-E) may name only packages of the held set: checked in this shell,
# before any loop, so a refusal stops the step.
_r6c_check_only() {
  local list p
  [ -n "$R6C_ONLY" ] || return 0
  list="$(r6c_cfg R6C_HOLD_PACKAGES)"
  for p in ${R6C_ONLY//,/ }; do
    _r6c_word_in "$p" "$(printf '%s ' $list | sed 's/=[^ ]*//g')" || r6c_usage_die "--only names a package outside the held set: ${p}"
  done
}

r6c_step_CS6() {
  local name ver cur
  _r6c_check_only
  while read -r name ver; do
    cur="$(dpkg-query -W -f '${Version}' -- "$name" 2>/dev/null)" || r6c_die "${name} is not installed"
    [ "$cur" = "$ver" ] || r6c_die "${name} is at another version than IAR-0's"
    if _r6c_is_held "$name"; then r6c_log "${name} already held"; continue; fi
    r6c_do apt-mark hold -- "$name"
    if [ "$R6C_APPLY" = 1 ]; then
      _r6c_is_held "$name" || r6c_die "${name} hold did not read back"
      [ "$(dpkg-query -W -f '${Version}' -- "$name")" = "$ver" ] || r6c_die "${name} version changed"
    fi
  done < <(_r6c_packages)
}

# ─── CR: client restore ───────────────────────────────────────────────────────
r6c_step_CR1() {
  local want unit
  _r6c_pool_paths
  want="$(r6c_cfg_sha R6C_FPM_POOL_SHA256)"
  unit="$(r6c_cfg R6C_FPM_MASTER_UNIT)"
  r6c_unit_ok "$unit"
  if [ -e "$R6C_POOL_LIVE" ] && [ -e "$R6C_POOL_HELD" ]; then r6c_die "the pool file is both live and held"; fi
  if [ -e "$R6C_POOL_LIVE" ]; then
    r6c_require_hash "$R6C_POOL_LIVE" "$want" "live pool file"
    r6c_log "pool file already back"
  else
    r6c_require_hash "$R6C_POOL_HELD" "$want" "held pool file"
    r6c_do mv -T -- "$R6C_POOL_HELD" "$R6C_POOL_LIVE"
    if [ "$R6C_APPLY" = 1 ] && ! r6c_fpm_test; then
      mv -T -- "$R6C_POOL_LIVE" "$R6C_POOL_HELD"
      r6c_die "PHP-FPM configuration test fails: pool file held again, nothing reloaded (§7.4)"
    fi
    r6c_do systemctl reload -- "$unit"
  fi
  r6c_pool_wait serving
}

r6c_step_CR2() {
  if [ "$(r6c_cfg_bool R6C_CS2_MAINTENANCE)" = 0 ]; then r6c_log "CS2 did not run: CR2 does nothing"; return 0; fi
  _r6c_nginx_conf restore
}

r6c_step_CR3() {
  RELEASED_ACTIVE=()
  r6c_release_unit "$(r6c_cfg R6C_QUEUE_UNIT)" "$(_r6c_systemd_run)"
  r6c_start_recorded
}

r6c_step_CR4() {
  local list u run
  RELEASED_ACTIVE=()
  list="$(r6c_cfg_opt R6C_TS_PAUSE_UNITS)"
  run="$(_r6c_systemd_run)"
  [ -n "$list" ] || { r6c_log "no TS entry was paused"; return 0; }
  for u in $list; do r6c_release_unit "$u" "$run"; done
  r6c_start_recorded
  r6c_log "a Persistent=true timer whose time passed may run once now: that run is caused by the pause and is recorded (§7.3 CR4)"
}

r6c_step_CR5() {
  local rec kind a b etc w meta
  RELEASED_ACTIVE=()
  rec="$(_r6c_odupd_record)"
  etc="$(_r6c_systemd_etc)"
  w="$(r6c_window)"
  while IFS='|' read -r kind a b || [ -n "$kind" ]; do
    case "$kind" in ''|'#'*) continue ;; esac
    case "$kind:$b" in
      systemd:mask)
        r6c_unit_ok "$a"
        if [ -L "$etc/$a" ]; then
          [ "$(readlink -- "$etc/$a")" = /dev/null ] || r6c_die "${a} in /etc is a link but not CS5's mask"
          r6c_do rm -f -- "$etc/$a"
        fi
        r6c_release_unit "$a" "$etc"
        ;;
      systemd:dropin) r6c_release_unit "$a" "$etc" ;;
      file:*)
        [ -f "$w/copies/cs5/$b" ] || r6c_die "M-pre copy for ${b} missing"
        if [ "$(r6c_sha "$a")" = "$(r6c_sha "$w/copies/cs5/$b")" ]; then continue; fi
        meta="$(r6c_meta "$a")"
        r6c_do r6c_atomic_write "$w/copies/cs5/$b" "$a" "${meta% *}" "${meta#* }"
        ;;
      *) r6c_die "OD-UPD record kind not supported here: ${kind}" ;;
    esac
  done <"$rec"
  r6c_start_recorded
}

r6c_step_CR6() {
  local name ver
  _r6c_check_only
  while read -r name ver; do
    if _r6c_is_held "$name"; then r6c_do apt-mark unhold -- "$name"; else r6c_log "${name} not held"; fi
    if [ "$R6C_APPLY" = 1 ]; then
      ! _r6c_is_held "$name" || r6c_die "${name} still held"
      printf 'PACKAGE %s installed=%s hold=released\n' "$name" "$(dpkg-query -W -f '${Version}' -- "$name")"
    fi
  done < <(_r6c_packages)
}

# ─── RB: §6.6 path 3 (a console that cannot paste) ────────────────────────────
_r6c_rb_locks() {
  local root held name path pids p fd
  root="$(r6c_cfg_abs R6C_LOCK_ROOT)"
  held="$(r6c_cfg_opt R6C_HELD_SHELL_PID)"
  [ -z "$held" ] || [[ "$held" =~ ^[0-9]+$ ]] || r6c_usage_die "R6C_HELD_SHELL_PID is not a pid"
  [ -d "$root" ] || { mkdir -m 0700 -- "$root"; }
  for name in release.lock deploy.lock rollback.lock; do
    path="${root}/${name}"
    pids="$(fuser "$path" 2>/dev/null || true)"
    if [ -n "${pids// /}" ]; then
      for p in $pids; do
        [ -n "$held" ] && [ "$p" = "$held" ] || { r6c_log "BUSY: ${name} is held by pid ${p}"; printf 'R6C_STEP=RB RESULT=BUSY\n' >&2; exit "$R6C_EXIT_BUSY"; }
      done
      r6c_log "${name} stays with the held root shell (pid ${held})"
      continue
    fi
    exec {fd}>>"$path"
    flock -n "$fd" || { r6c_log "BUSY: ${name}"; printf 'R6C_STEP=RB RESULT=BUSY\n' >&2; exit "$R6C_EXIT_BUSY"; }
    R6C_RB_LOCK_FDS+=("$fd")
  done
}

_r6c_rb_w4_checks() {
  local acct n held
  for acct in "$(r6c_cfg_account R6C_RUNTIME_OS_ACCOUNT)" "$(r6c_cfg_account R6C_MIGRATION_OS_ACCOUNT)"; do
    n="$(pgrep -c -u "$acct" 2>/dev/null)" || n=0
    [ "$n" = 0 ] || r6c_die "W4 item 1: ${n} process(es) run as ${acct}"
  done
  held="$(r6c_cfg_opt R6C_HELD_BACKEND_PID)"
  [ -z "$held" ] || [[ "$held" =~ ^[0-9]+$ ]] || r6c_usage_die "R6C_HELD_BACKEND_PID is not a pid"
  n="$(r6c_psql "select count(*) from pg_catalog.pg_stat_activity where backend_type = 'client backend' and pid <> pg_catalog.pg_backend_pid() and pid <> ${held:-0}")" || r6c_die "W4 item 1: cannot read pg_stat_activity"
  [ "$n" = 0 ] || r6c_die "W4 item 1: ${n} other client backend(s) connected"
  n="$(r6c_psql 'select count(*) from pg_catalog.pg_prepared_xacts')" || r6c_die "W4 item 1: cannot read pg_prepared_xacts"
  [ "$n" = 0 ] || r6c_die "W4 item 1: ${n} prepared transaction(s)"
  n="$(r6c_psql "select count(*) from pg_catalog.pg_stat_activity where xact_start < pg_catalog.now() - interval '60 seconds' and pid <> pg_catalog.pg_backend_pid()")" || r6c_die "W4 item 1: cannot read transaction ages"
  [ "$n" = 0 ] || r6c_die "W4 item 1: ${n} transaction(s) older than 60 s"
}

_r6c_run_step() {
  local saved="$R6C_STEP"
  R6C_STEP="$1"
  "r6c_step_$1"
  R6C_STEP="$saved"
}

r6c_step_RB() {
  local w here hashes t dig name out
  w="$(r6c_window)"
  here="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
  case "$here" in "$(cd -- "$w" && pwd -P)"|"$(cd -- "$w" && pwd -P)"/*) ;; *) r6c_die "RB runs only from its staged, hash-checked copy under <window dir>" ;; esac
  hashes="$(r6c_cfg_abs R6C_RB_HASHES)"
  t="$(r6c_cfg_abs R6C_T_FILE)"
  dig="$(r6c_cfg_abs R6C_DIGEST_PACK_FILE)"
  # 1. hashes of T, HI, the CS steps, the library and the digest pack
  for name in r6c-host-lib.sh r6c-host-steps.sh r6c-hi.sh r6c-cs.sh r6c-rb.sh "$(basename -- "$t")" "$(basename -- "$dig")"; do
    grep -qE "^[0-9a-f]{64}  (.*/)?${name//./\\.}\$" "$hashes" || r6c_die "the RB hash list does not cover ${name}"
  done
  ( cd -- "$w" && sha256sum --strict --quiet -c -- "$hashes" ) || r6c_die "a hash of T, HI, CS or the digest pack does not match"
  r6c_log "1. hashes PASS"
  if [ "$R6C_APPLY" != 1 ]; then
    printf 'PLAN RB: locks, CS1 CS3 CS4 CS5 CS6, W4 item 1 checks, HI1, T (path 1), HI2, HI3, HI4, D-cat\n'
    return 0
  fi
  # 2. the three locks
  R6C_RB_LOCK_FDS=()
  _r6c_rb_locks
  r6c_log "2. locks PASS"
  # 3. re-establish the client stop (each step changes only what is not in place)
  _r6c_run_step CS1
  _r6c_run_step CS3
  _r6c_run_step CS4
  _r6c_run_step CS5
  _r6c_run_step CS6
  r6c_log "3. client stop PASS"
  # 4. refuse unless W4 item 1 holds
  _r6c_rb_w4_checks
  r6c_log "4. W4 item 1 PASS"
  # 5. HI1, T through path 1, HI2, HI3, HI4 (RB never runs CR)
  _r6c_run_step HI1
  sha256sum --strict --quiet -c - <<<"$(r6c_cfg_sha R6C_T_SHA256)  ${t}" || r6c_die "T's sha256 does not match"
  r6c_psql_file_single_tx "$t" >/dev/null || r6c_die "T failed: its single transaction rolled back; classify the state (W0)"
  r6c_log "5. T PASS"
  _r6c_run_step HI2
  _r6c_run_step HI3
  _r6c_run_step HI4
  # 6. hash PR-2's canonical D-cat output in the B1 read-only form.
  out="$(r6c_psql_digest_hash "$dig")" || r6c_die "the digest pack failed or returned no canonical rows"
  [[ "$out" =~ ^[0-9a-f]{64}$ ]] || r6c_die "the digest capture did not yield one sha256"
  printf 'D_CAT_HASH=%s\n' "$out"
}
