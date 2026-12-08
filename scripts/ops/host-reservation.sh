#!/bin/bash
#
# OD-MG-CENTRAL-HOST-1 — central release reservation store on the production
# host, reached ONLY through the rule-235 deploy operator entrypoint
# (scripts/deploy-operator-entrypoint.sh actions reservation-status,
# reservation-reserve, reservation-release). It is the host-side backend of the
# optional central mode of scripts/ops/release-reservation.sh.
#
#   status
#   reserve --release-id <id> --target-sha <40-hex> --base-sha <40-hex>
#           --not-after <YYYYmmdd-HHMMSS, UTC> --creator <64-hex>
#   release --release-id <id> (--deploy-id <YYYYmmdd-HHMMSS>
#           | --cancel-code <superseded|aborted|expired|install-verification|other>
#             --reason-commit <64-hex>)
#           (--creator <64-hex> | --break-glass)
#
# --creator is never typed by the caller: the entrypoint's SSH gateway derives
# it from the public key sshd authenticated (ExposeAuthInfo / SSH_USER_AUTH) and
# appends it after validating the caller's words.
#
# Store: a root-owned 0700 directory OUTSIDE the web root and the checkout
# (constant below; as root no environment variable can move it). One file per
# active reservation (<id>.reservation, fixed keys, fixed order), released
# records kept under released/, and an append-only audit.log. Writers hold
# flock -x on <store>/.lock; status holds flock -s. At most ONE reservation may
# be active at a time (single owner); an EXPIRED reservation is still active and
# still blocks until it is released with a deploy id or a reasoned cancel.
#
# No free text ever reaches the host (68or M-1): a cancel carries a fixed code
# and a SALTED commitment to the operator's reason, sha256("dms-reason-v1:" salt
# ":" text) with a fresh 256-bit salt that stays, with the text, in the
# workstation's own log (68p2 N-2: an unsalted digest of short text could be
# confirmed by guessing; without the salt it cannot). A release or cancel must
# come from the SAME key that created the reservation (68or L-4, exit 6 otherwise).
#
# Provenance (68p2 N-1). A reserve or a creator release is accepted only when it
# arrives through the operator channel: the dispatcher sets the fixed marker
# DMS_RESERVATION_VIA=operator-channel in the otherwise empty environment it runs
# this script with. Anything else that writes is the administrator acting
# directly, and that is ONLY the break-glass release:
#   sudo <this script> release --release-id <id> (--deploy-id ... | --cancel-code ...
#        --reason-commit ...) --break-glass
# (--reason-commit is OPTIONAL here and should be omitted: never hash a reason
# yourself, an unsalted digest is what 68p2 N-2 removed; it is stored as
# reason_commit=none), which takes no --creator (it overrides the binding),
# names the real actor from
# the SUDO_USER sudo sets, and is audited as <EVENT>_BREAK_GLASS with
# by=admin:<account> and the record's creator kept as record_creator=. An
# administrator can therefore no longer write a line that reads as the creator's
# own release by mistake. The marker is a plain environment variable: it stops
# the accidental case, not a deliberate root/sudo forgery (e.g. `sudo VAR=… …`
# under an ALL rule) — that remains residual R2; the host's sudo log is the
# corroborating record.
#
# Fail closed: a missing, symlinked, foreign-owned or group/other-writable store,
# an unexpected entry, or a record that does not parse exactly is reported as
# RESERVATION_STORE=UNAVAILABLE / INCONSISTENT and nothing is written.
#
# Exit codes: 0 done; 2 refused (invalid request, conflict, already reserved);
# 3 store unavailable or inconsistent; 4 lock busy; 5 no such reservation;
# 6 not the creator of the reservation.
# No database, no network, no secrets: SHAs, UTC instants, key fingerprints.
set -euo pipefail
umask 077
export LC_ALL=C

readonly DMS_HOST_RESERVATION_STORE=/var/lib/daengtisiams-release/reservations
readonly RE_ID='^[a-z0-9][a-z0-9-]{2,79}$'
readonly RE_SHA='^[0-9a-f]{40}$'
readonly RE_FP='^[0-9a-f]{64}$'
readonly RE_STAMP='^[0-9]{8}-[0-9]{6}$'
readonly RE_ISO='^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$'
readonly RE_CANCEL_CODE='^(superseded|aborted|expired|install-verification|other)$'
readonly RE_ACCOUNT='^[a-z_][a-z0-9_-]{0,31}$'
readonly VIA_CHANNEL=operator-channel
readonly MAX_AHEAD=259200     # 72h, the release approval's maximum validity
readonly CLOCK_SKEW=300

# As root the store is the constant, full stop. A non-root caller (the hermetic
# test suite only) must name a private directory it owns.
if [ "$(id -u)" = "0" ]; then
  STORE="$DMS_HOST_RESERVATION_STORE"
else
  STORE="${DMS_HOST_RESERVATION_DIR:-}"
fi
MY_UID="$(id -u)"

out() { printf '%s\n' "$*"; }
refuse() { echo "REFUSE: host-reservation: $1" >&2; exit "${2:-2}"; }
unavailable() { out "RESERVATION_STORE=UNAVAILABLE"; refuse "store unavailable: $*" 3; }
inconsistent() { out "RESERVATION_STORE=INCONSISTENT"; refuse "store inconsistent: $*" 3; }

# private_node <path> <kind d|f> — not a symlink, owned by us, no group/other bits.
private_node() {
  local p="$1" kind="$2" st
  [ ! -L "$p" ] || return 1
  if [ "$kind" = d ]; then [ -d "$p" ] || return 1; else [ -f "$p" ] || return 1; fi
  st="$(stat -c '%u %a' -- "$p" 2>/dev/null)" || return 1
  [ "${st% *}" = "$MY_UID" ] || return 1
  [ $(( 8#${st#* } & 8#077 )) -eq 0 ]
}

check_store() {
  [ -n "$STORE" ] || unavailable "no store configured"
  case "$STORE" in /*) ;; *) unavailable "store path is not absolute" ;; esac
  private_node "$STORE" d || unavailable "store directory missing, symlinked, foreign-owned or not 0700"
  local parent; parent="$(dirname -- "$STORE")"
  [ ! -L "$parent" ] && [ -d "$parent" ] || unavailable "store parent missing or symlinked"
  local pst; pst="$(stat -c '%u %a' -- "$parent")" || unavailable "store parent unreadable"
  { [ "${pst% *}" = "$MY_UID" ] || [ "${pst% *}" = 0 ]; } && [ $(( 8#${pst#* } & 8#022 )) -eq 0 ] \
    || unavailable "store parent is foreign-owned or group/other-writable"
}

take_lock() { # take_lock -x|-s
  command -v flock >/dev/null 2>&1 || unavailable "flock is required"
  if [ ! -e "$STORE/.lock" ] && [ ! -L "$STORE/.lock" ]; then : >"$STORE/.lock"; fi
  private_node "$STORE/.lock" f || inconsistent "lock file symlinked, foreign-owned or not private"
  exec 9<"$STORE/.lock"
  flock "$1" -w 20 9 || refuse "lock busy: another reservation change is in progress" 4
}

iso_epoch() {
  local e back
  [[ "${1:-}" =~ $RE_ISO ]] || return 1
  e="$(date -u -d "$1" +%s 2>/dev/null)" || return 1
  back="$(date -u -d "@$e" +%Y-%m-%dT%H:%M:%SZ)"; [ "$back" = "$1" ] || return 1
  printf '%s' "$e"
}
stamp_iso() { # YYYYmmdd-HHMMSS -> canonical ISO, or fail
  [[ "${1:-}" =~ $RE_STAMP ]] || return 1
  local s="$1" iso
  iso="${s:0:4}-${s:4:2}-${s:6:2}T${s:9:2}:${s:11:2}:${s:13:2}Z"
  iso_epoch "$iso" >/dev/null || return 1
  printf '%s' "$iso"
}

# The only keys a record may hold, in this order.
readonly RECORD_KEYS="format id target_sha base_sha not_after created_at creator"
declare -A REC=()
# parse_record <file> — fills REC or fails; the id must equal the file name.
parse_record() {
  local f="$1" line key val n=0 expect
  local -a keys=($RECORD_KEYS)
  REC=()
  private_node "$f" f || return 1
  [ "$(stat -c %s -- "$f")" -le 2048 ] || return 1
  while IFS= read -r line || [ -n "$line" ]; do
    [ "$n" -lt "${#keys[@]}" ] || return 1
    expect="${keys[$n]}"
    key="${line%%=*}"; val="${line#*=}"
    [ "$key" = "$expect" ] && [ "$line" != "$key" ] || return 1
    REC[$key]="$val"; n=$((n + 1))
  done < "$f"
  [ "$n" -eq "${#keys[@]}" ] || return 1
  [ "${REC[format]}" = 1 ] || return 1
  [[ "${REC[id]}" =~ $RE_ID ]] && [ "$(basename -- "$f" .reservation)" = "${REC[id]}" ] || return 1
  [[ "${REC[target_sha]}" =~ $RE_SHA ]] && [[ "${REC[base_sha]}" =~ $RE_SHA ]] || return 1
  [[ "${REC[creator]}" =~ $RE_FP ]] || return 1
  local na ca
  na="$(iso_epoch "${REC[not_after]}")" && ca="$(iso_epoch "${REC[created_at]}")" || return 1
  [ "$na" -gt "$ca" ] && [ $((na - ca)) -le "$MAX_AHEAD" ] || return 1
  [ "$ca" -le $(( $(date -u +%s) + CLOCK_SKEW )) ] || return 1
}

# scan — validates every entry of the store; fills ACTIVE with the active
# record paths (no subshell: a refusal must exit the script itself).
declare -a ACTIVE=()
scan() {
  local e name
  ACTIVE=()
  shopt -s nullglob dotglob
  for e in "$STORE"/*; do
    name="${e##*/}"
    case "$name" in
      .lock) ;;
      audit.log) private_node "$e" f || inconsistent "audit.log symlinked, foreign-owned or not private" ;;
      released) private_node "$e" d || inconsistent "released/ symlinked, foreign-owned or not private" ;;
      *.reservation)
        parse_record "$e" || inconsistent "a record does not parse or is not private"
        ACTIVE+=("$e") ;;
      *) inconsistent "unexpected entry in the store" ;;
    esac
  done
  shopt -u nullglob dotglob
  [ "${#ACTIVE[@]}" -le 1 ] || inconsistent "more than one active reservation"
}

audit() { # audit <fields...> — one line, appended
  local line
  line="ts=$(date -u +%Y-%m-%dT%H:%M:%SZ) $*"
  if [ -e "$STORE/audit.log" ] || [ -L "$STORE/audit.log" ]; then
    private_node "$STORE/audit.log" f || return 1
  fi
  printf '%s\n' "$line" >>"$STORE/audit.log"
}

# ── arguments ────────────────────────────────────────────────────────────────
cmd="${1:-}"; [ "$#" -gt 0 ] && shift
release_id=""; target_sha=""; base_sha=""; not_after=""; creator=""; deploy_id=""; code=""; digest=""; break_glass=0
have() { [ "$#" -ge 2 ] || refuse "option $1 needs a value"; }
while [ "$#" -gt 0 ]; do
  case "$1" in
    --release-id) have "$@"; [ -z "$release_id" ] || refuse "duplicate $1"; release_id="$2"; shift 2 ;;
    --target-sha) have "$@"; [ -z "$target_sha" ] || refuse "duplicate $1"; target_sha="$2"; shift 2 ;;
    --base-sha) have "$@"; [ -z "$base_sha" ] || refuse "duplicate $1"; base_sha="$2"; shift 2 ;;
    --not-after) have "$@"; [ -z "$not_after" ] || refuse "duplicate $1"; not_after="$2"; shift 2 ;;
    --creator) have "$@"; [ -z "$creator" ] || refuse "duplicate $1"; creator="$2"; shift 2 ;;
    --deploy-id) have "$@"; [ -z "$deploy_id" ] || refuse "duplicate $1"; deploy_id="$2"; shift 2 ;;
    --cancel-code) have "$@"; [ -z "$code" ] || refuse "duplicate $1"; code="$2"; shift 2 ;;
    --reason-commit) have "$@"; [ -z "$digest" ] || refuse "duplicate $1"; digest="$2"; shift 2 ;;
    --break-glass) [ "$break_glass" -eq 0 ] || refuse "duplicate $1"; break_glass=1; shift ;;
    *) refuse "unknown argument" ;;
  esac
done

# provenance — who is writing (68p2 N-1). Read only for the two writes.
via="${DMS_RESERVATION_VIA:-}"
actor=""
if [ "$break_glass" -eq 1 ]; then
  [ "$cmd" = release ] || refuse "--break-glass is only valid for release"
  [ -z "$via" ] || refuse "--break-glass is an administrator action and never comes through the operator channel"
  [ -z "$creator" ] || refuse "--break-glass overrides the creator binding; do not pass --creator"
  actor="${SUDO_USER:-}"
  [[ "$actor" =~ $RE_ACCOUNT ]] && [ "$actor" != root ] \
    || refuse "--break-glass must be run through sudo by a named administrator account (SUDO_USER)"
elif [ "$cmd" = reserve ] || [ "$cmd" = release ]; then
  [ "$via" = "$VIA_CHANNEL" ] \
    || refuse "reservations are written only through the operator channel; an administrator releases with --break-glass"
fi

case "$cmd" in
  status)
    [ -z "$release_id$target_sha$base_sha$not_after$creator$deploy_id$code$digest" ] && [ "$break_glass" -eq 0 ] || refuse "status takes no arguments"
    check_store; take_lock -s
    scan
    now="$(date -u +%s)"; n=0; lines=""
    for f in "${ACTIVE[@]}"; do
      parse_record "$f" || inconsistent "record changed during the scan"
      state=active; [ "$(iso_epoch "${REC[not_after]}")" -gt "$now" ] || state=expired
      lines+="RESERVATION id=${REC[id]} target_sha=${REC[target_sha]} base_sha=${REC[base_sha]} not_after=${REC[not_after]} created_at=${REC[created_at]} creator=${REC[creator]} state=${state}"$'\n'
      n=$((n + 1))
    done
    out "RESERVATION_STORE=OK"
    printf '%s' "$lines"
    out "ACTIVE_RESERVATIONS=${n}"
    ;;

  reserve)
    [[ "$release_id" =~ $RE_ID ]] || refuse "--release-id must match ${RE_ID}"
    [[ "$target_sha" =~ $RE_SHA ]] || refuse "--target-sha must be a full 40-hex SHA"
    [[ "$base_sha" =~ $RE_SHA ]] || refuse "--base-sha must be a full 40-hex SHA"
    [[ "$creator" =~ $RE_FP ]] || refuse "--creator must be a 64-hex key fingerprint"
    [ -z "$deploy_id$code$digest" ] || refuse "reserve takes no release arguments"
    na_iso="$(stamp_iso "$not_after")" || refuse "--not-after must be a real UTC instant YYYYmmdd-HHMMSS"
    now="$(date -u +%s)"; na="$(iso_epoch "$na_iso")"
    [ "$na" -gt "$now" ] || refuse "--not-after is already in the past"
    [ $((na - now)) -le "$MAX_AHEAD" ] || refuse "--not-after is more than 72h ahead"
    check_store; take_lock -x
    scan
    if [ "${#ACTIVE[@]}" -gt 0 ]; then
      held="$(basename -- "${ACTIVE[0]}" .reservation)"
      [ "$held" != "$release_id" ] || refuse "reservation ${release_id} already exists"
      refuse "the release reservation is held by ${held}; release or cancel it first"
    fi
    tmp="$STORE/.tmp-${release_id}"
    created="$(date -u -d "@$now" +%Y-%m-%dT%H:%M:%SZ)"
    trap 'rm -f -- "$tmp"' EXIT
    printf 'format=1\nid=%s\ntarget_sha=%s\nbase_sha=%s\nnot_after=%s\ncreated_at=%s\ncreator=%s\n' \
      "$release_id" "$target_sha" "$base_sha" "$na_iso" "$created" "$creator" >"$tmp" || unavailable "cannot write the record"
    mv -T -- "$tmp" "$STORE/${release_id}.reservation" || unavailable "cannot commit the record"
    trap - EXIT
    if ! audit "event=RESERVE id=${release_id} target_sha=${target_sha} base_sha=${base_sha} not_after=${na_iso} creator=${creator} via=${VIA_CHANNEL}"; then
      rm -f -- "$STORE/${release_id}.reservation"
      unavailable "audit log not writable; reservation withdrawn"
    fi
    out "RESERVED ${release_id} ${target_sha} not_after=${na_iso}"
    ;;

  release)
    [[ "$release_id" =~ $RE_ID ]] || refuse "--release-id must match ${RE_ID}"
    [ "$break_glass" -eq 1 ] || [[ "$creator" =~ $RE_FP ]] || refuse "--creator must be a 64-hex key fingerprint"
    [ -z "$target_sha$base_sha$not_after" ] || refuse "release takes no reserve arguments"
    if [ -n "$deploy_id" ]; then
      [ -z "$code$digest" ] || refuse "use either --deploy-id or a cancel, not both"
      [[ "$deploy_id" =~ $RE_STAMP ]] || refuse "--deploy-id must look like YYYYmmdd-HHMMSS"
      event=RELEASE; why="deploy=${deploy_id}"
    elif [ -n "$code$digest" ]; then
      [[ "$code" =~ $RE_CANCEL_CODE ]] || refuse "--cancel-code must be superseded|aborted|expired|install-verification|other"
      if [ "$break_glass" -eq 1 ] && [ -z "$digest" ]; then
        # A break-glass cancel needs no commitment: the administrator keeps the
        # reason in their own record, and must never hash it here unsalted.
        digest=none
      else
        [[ "$digest" =~ $RE_FP ]] || refuse "--reason-commit must be the 64-hex salted commitment to the reason"
      fi
      event=CANCEL; why="code=${code} reason_commit=${digest}"
    else
      refuse "release needs --deploy-id or --cancel-code with --reason-commit"
    fi
    check_store; take_lock -x
    scan
    f="$STORE/${release_id}.reservation"
    [ -e "$f" ] || refuse "no active reservation ${release_id}" 5
    parse_record "$f" || inconsistent "record ${release_id} does not parse"
    if [ "$break_glass" -eq 1 ]; then
      event="${event}_BREAK_GLASS"; by="admin:${actor}"; extra="record_creator=${REC[creator]} break_glass=1"
    else
      [ "${REC[creator]}" = "$creator" ] || refuse "reservation ${release_id} was created by another key; only its creator may release it" 6
      by="$creator"; extra="via=${VIA_CHANNEL}"
    fi
    if [ ! -e "$STORE/released" ] && [ ! -L "$STORE/released" ]; then mkdir -m 700 -- "$STORE/released"; fi
    private_node "$STORE/released" d || inconsistent "released/ symlinked, foreign-owned or not private"
    stamp="$(date -u +%Y%m%dT%H%M%SZ)"
    dest="$STORE/released/${release_id}--${stamp}.reservation"
    [ ! -e "$dest" ] || refuse "a release of ${release_id} was recorded this second; retry" 4
    { cat -- "$f"; printf 'released_at=%s\nreleased_by=%s\n%s\n%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$by" "$why" "$extra"; } >"$dest" \
      || unavailable "cannot write the released record"
    audit "event=${event} id=${release_id} target_sha=${REC[target_sha]} ${why} by=${by} ${extra}" \
      || { rm -f -- "$dest"; unavailable "audit log not writable; nothing released"; }
    rm -f -- "$f"
    out "RELEASED ${release_id} (${why})"
    ;;

  *) refuse "usage: status | reserve ... | release ..." ;;
esac
