#!/usr/bin/env bash
# Release reservation lock (ops tooling, rule 236 companion).
#
# A signed release target must stay mergeable-onto: scripts/lib/release-approval.sh
# (section 9) denies a release when anything but approval records and docs/*.md
# follows the approved commit on the base. Reserve the target here before it is
# approved/deployed, so that nothing else is merged onto the base meanwhile.
#
#   release-reservation.sh reserve --release-id ID --target-sha SHA --not-after ISO
#   release-reservation.sh release --release-id ID (--deploy-id ID | --cancel --reason TEXT)
#   release-reservation.sh status
#   release-reservation.sh check-merge (--pr N | --paths-from-ref REF | --paths-file FILE)
#
# --not-after is the approval's not_after (canonical YYYY-MM-DDTHH:MM:SSZ, in
# the future, at most 72h ahead — the approval's own maximum validity). An
# expired reservation is FLAGGED by status and STILL BLOCKS check-merge (fail
# closed) until it is released or cancelled with a reason.
#
# State lives OUTSIDE the repository: $DMS_RESERVATION_DIR, default
# $HOME/.local/state/daengtisiams/release-reservations/ (one file per id plus an
# append-only reservations.log). reserve/release are serialised with flock on
# $DMS_RESERVATION_DIR/.lock, the same lock auto-merge-guard.sh --execute holds.
#
# Optional central reservation (off by default): with
# DMS_RESERVATION_CENTRAL_REMOTE=<git remote> a reservation is also pushed as
# refs/release-reservations/<id> (pointing at the target SHA) and check-merge /
# status read the union of local and central reservations; an unreadable remote
# refuses. Local files then act as a cache plus metadata (not_after).
#
# Optional central HOST reservation (OD-MG-CENTRAL-HOST-1, off by default): with
# DMS_RESERVATION_CENTRAL_HOST=<ssh destination of the rule-235 deploy operator
# key> the reservation is ALSO held on the production host through the
# entrypoint's reservation-* actions (scripts/ops/host-reservation.sh): one
# active reservation at a time, flock-serialised, attributed to the SSH key.
# reserve then also needs --base-sha; a cancel may name --reason-code
# (superseded|aborted|expired|install-verification|other, default other). The
# host receives only that code and a SALTED commitment to --reason,
# sha256("dms-reason-v1:" salt ":" text), never the text; the fresh random salt
# is written with the text to this workstation's own log only (68p2 N-2).
# With the host backend OFF, --base-sha and --reason-code are unknown arguments
# exactly as before. status / check-merge read the union of
# the local and host reservations; an unreachable host, a non-zero exit or any
# output that does not parse exactly refuses (fail closed). The SSH program is
# DMS_RESERVATION_SSH_BIN (default ssh; the tests stub it).
#
# This is a VOLUNTARY tool, not an enforcement boundary (see the runbook).
set -euo pipefail

STATE_DIR="${DMS_RESERVATION_DIR:-$HOME/.local/state/daengtisiams/release-reservations}"
GH_BIN="${GH_BIN:-gh}"
CENTRAL="${DMS_RESERVATION_CENTRAL_REMOTE:-}"
GITDIR="${DMS_RESERVATION_GIT_DIR:-.}"
HOST="${DMS_RESERVATION_CENTRAL_HOST:-}"
SSH_BIN="${DMS_RESERVATION_SSH_BIN:-ssh}"
LOG="$STATE_DIR/reservations.log"
ID_RE='^[a-z0-9][a-z0-9-]{2,79}$'
SHA_RE='^[0-9a-f]{40}$'
ISO_RE='^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$'
MAX_AHEAD=259200   # = DMS_RELEASE_APPROVAL_MAX_VALIDITY_SECONDS

# The allowlist is the one release-approval.sh section 9 enforces; the Pest
# contract test fails if the two ever disagree.
dms_reservation_path_allowed() {
  local p="$1"
  [[ "$p" =~ ^deploy/release-approvals/[a-z0-9][a-z0-9-]{2,79}\.approval(\.sig)?$ ]] && return 0
  [[ "$p" =~ ^docs/[A-Za-z0-9._/-]+\.md$ && "$p" != *..* ]] && return 0
  return 1
}

verdict_printed=0
# Every exit path prints a verdict line; an unexpected set -e exit is turned into
# a REFUSE line by this trap.
trap 'rc=$?; if [ "$rc" -ne 0 ] && [ "$verdict_printed" -eq 0 ]; then echo "REFUSE: release-reservation: unexpected failure (rc=$rc)" >&2; fi' EXIT
die() { verdict_printed=1; echo "REFUSE: release-reservation: $*" >&2; exit 2; }
# State dir hygiene (L8): never use a symlinked, foreign-owned or group/other-writable dir or lock.
check_state_dir() {
  [ -e "$STATE_DIR" ] || [ -L "$STATE_DIR" ] || return 0
  { [ ! -L "$STATE_DIR" ] && [ -d "$STATE_DIR" ] && [ -O "$STATE_DIR" ]; } || die "state dir $STATE_DIR is a symlink or not owned by this user"
  [ $(( 8#$(stat -c %a "$STATE_DIR") & 8#022 )) -eq 0 ] || die "state dir $STATE_DIR is group/other-writable"
  if [ -e "$STATE_DIR/.lock" ] || [ -L "$STATE_DIR/.lock" ]; then
    { [ ! -L "$STATE_DIR/.lock" ] && [ -O "$STATE_DIR/.lock" ] && [ $(( 8#$(stat -c %a "$STATE_DIR/.lock") & 8#022 )) -eq 0 ]; } \
      || die "lock file $STATE_DIR/.lock is a symlink, foreign-owned or group/other-writable"
  fi
}
ensure_dir() { (umask 077; mkdir -p "$STATE_DIR"); check_state_dir; }
log() { ensure_dir; printf '%s %s\n' "$(date -u +%FT%TZ)" "$*" >> "$LOG"; }
lock() {
  command -v flock >/dev/null 2>&1 || die "flock is required"
  ensure_dir; (umask 077; : >>"$STATE_DIR/.lock"); check_state_dir
  exec 9>>"$STATE_DIR/.lock"
  flock -w "${DMS_MERGE_LOCK_WAIT:-60}" 9 || die "lock busy: a guarded merge or another reservation change is in progress"
}
iso_epoch() {
  local e back
  [[ "${1:-}" =~ $ISO_RE ]] || return 1
  e="$(date -u -d "$1" +%s 2>/dev/null)" || return 1
  back="$(date -u -d "@$e" +%Y-%m-%dT%H:%M:%SZ)"; [ "$back" = "$1" ] || return 1
  printf '%s' "$e"
}
field() { sed -n "s/^$1=//p" "$2" | head -1; }

active_files() { shopt -s nullglob; local f; for f in "$STATE_DIR"/*.reservation; do echo "$f"; done; }
local_ids() { local f; while IFS= read -r f; do [ -n "$f" ] && basename "$f" .reservation; done < <(active_files); }
central_ids() { # prints ids; returns 1 when the remote cannot be read
  [ -n "$CENTRAL" ] || return 0
  local out rc=0
  out="$(git -C "$GITDIR" ls-remote "$CENTRAL" 'refs/release-reservations/*')" || rc=$?
  [ "$rc" -eq 0 ] || return 1
  printf '%s\n' "$out" | sed -n 's#^[0-9a-f]\{40\}\trefs/release-reservations/##p'
}
# ── central host backend ────────────────────────────────────────────────────
declare -A H_TSHA=() H_NA=() H_STATE=()
HOST_IDS=""
HOST_RC=0; HOST_OUT=""; HOST_ERR=""
host_call() { # host_call <request words...> — sets HOST_RC / HOST_OUT / HOST_ERR
  local errf
  errf="$(mktemp)"
  HOST_RC=0
  HOST_OUT="$("$SSH_BIN" -o BatchMode=yes -o ConnectTimeout=15 -T -- "$HOST" "$*" 2>"$errf")" || HOST_RC=$?
  HOST_ERR="$(head -c 400 "$errf" | tr -cd '[:print:]\n' | tr '\n' ' ')"
  rm -f -- "$errf"
}
# host_status — reads the host's reservations; returns 1 unless the answer is
# exactly the documented format (fail closed on anything else).
host_status() {
  [ -n "$HOST" ] || return 0
  host_call reservation-status
  [ "$HOST_RC" -eq 0 ] || return 1
  local line n=0 first=1 total=""
  local re_res='^RESERVATION id=([a-z0-9][a-z0-9-]{2,79}) target_sha=([0-9a-f]{40}) base_sha=[0-9a-f]{40} not_after=([0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z) created_at=[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z creator=[0-9a-f]{64} state=(active|expired)$'
  while IFS= read -r line; do
    if [ "$first" -eq 1 ]; then [ "$line" = "RESERVATION_STORE=OK" ] || return 1; first=0; continue; fi
    [ -z "$total" ] || return 1
    if [[ "$line" =~ $re_res ]]; then
      H_TSHA[${BASH_REMATCH[1]}]="${BASH_REMATCH[2]}"; H_NA[${BASH_REMATCH[1]}]="${BASH_REMATCH[3]}"
      H_STATE[${BASH_REMATCH[1]}]="${BASH_REMATCH[4]}"; HOST_IDS+="${BASH_REMATCH[1]}"$'\n'; n=$((n+1))
    elif [[ "$line" =~ ^ACTIVE_RESERVATIONS=([0-9]+)$ ]]; then total="${BASH_REMATCH[1]}"
    else return 1; fi
  done <<< "$HOST_OUT"
  [ "$first" -eq 0 ] && [ "$total" = "$n" ]
}
host_ids() { printf '%s' "$HOST_IDS"; }
iso_stamp() { date -u -d "@$1" +%Y%m%d-%H%M%S; }
# reason_salt — 256 fresh random bits, lowercase hex; never leaves this machine.
reason_salt() {
  local s; s="$(head -c 32 /dev/urandom | od -An -v -tx1 | tr -d ' \n')" || return 1
  [[ "$s" =~ ^[0-9a-f]{64}$ ]] || return 1; printf '%s' "$s"
}
# reason_commit <salt> <text> — what the host stores in place of the text.
reason_commit() { local h; h="$(printf 'dms-reason-v1:%s:%s' "$1" "$2" | sha256sum)" || return 1; printf '%s' "${h%% *}"; }

# cancel_log — the workstation's CANCEL line. With the host backend on it also
# carries the salt and commitment, so it can be matched to (and checked against)
# the host's reason_commit; the base (local-only) line is unchanged.
cancel_logged=0
cancel_log() {
  ensure_dir
  printf '%s CANCEL %s %sreason=%s\n' "$(date -u +%FT%TZ)" "$release_id" \
    "${digest:+reason_commit=$digest reason_salt=$salt }" "${reason//$'\n'/ }" >> "$LOG"
  cancel_logged=1
}

all_ids() { { local_ids; central_ids || return 1; host_ids; } | sort -u; }

val() { [ "$#" -ge 2 ] || return 1; printf '%s' "$2"; }  # no die here: a subshell die + the parent trap would print two REFUSE lines
cmd="${1:-}"; shift || true
release_id=""; target_sha=""; base_sha=""; reason_code=""; salt=""; digest=""; not_after=""; deploy_id=""; cancel=0; reason=""; pr=""; ref=""; pfile=""
while [ $# -gt 0 ]; do
  case "$1" in
    --release-id) release_id="$(val "$@")" || die "option $1 needs a value"; shift 2 ;;
    --target-sha) target_sha="$(val "$@")" || die "option $1 needs a value"; shift 2 ;;
    --base-sha) [ -n "$HOST" ] || die "unknown argument: $1"; base_sha="$(val "$@")" || die "option $1 needs a value"; shift 2 ;;
    --reason-code) [ -n "$HOST" ] || die "unknown argument: $1"; reason_code="$(val "$@")" || die "option $1 needs a value"; shift 2 ;;
    --not-after) not_after="$(val "$@")" || die "option $1 needs a value"; shift 2 ;;
    --deploy-id) deploy_id="$(val "$@")" || die "option $1 needs a value"; shift 2 ;;
    --cancel) cancel=1; shift ;;
    --reason) reason="$(val "$@")" || die "option $1 needs a value"; shift 2 ;;
    --pr) pr="$(val "$@")" || die "option $1 needs a value"; shift 2 ;;
    --paths-from-ref) ref="$(val "$@")" || die "option $1 needs a value"; shift 2 ;;
    --paths-file) pfile="$(val "$@")" || die "option $1 needs a value"; shift 2 ;;
    *) die "unknown argument: $1" ;;
  esac
done
now="$(date -u +%s)"
check_state_dir
if [ -n "$HOST" ]; then
  [[ "$HOST" =~ ^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$ ]] || die "DMS_RESERVATION_CENTRAL_HOST must be a plain ssh destination name"
fi

case "$cmd" in
  reserve)
    [[ "$release_id" =~ $ID_RE ]] || die "--release-id must match $ID_RE"
    [[ "$target_sha" =~ $SHA_RE ]] || die "--target-sha must be a full 40-hex SHA"
    na="$(iso_epoch "$not_after")" || die "--not-after must be a canonical UTC instant YYYY-MM-DDTHH:MM:SSZ (the approval's not_after)"
    [ "$na" -gt "$now" ] || die "--not-after $not_after is already in the past"
    [ $((na - now)) -le "$MAX_AHEAD" ] || die "--not-after is more than 72h ahead (approvals are valid at most 72h)"
    if [ -n "$HOST" ]; then [[ "$base_sha" =~ $SHA_RE ]] || die "--base-sha (full 40-hex) is required with a central host"; fi
    lock
    f="$STATE_DIR/$release_id.reservation"
    [ ! -e "$f" ] || die "reservation $release_id already exists"
    if [ -n "$HOST" ]; then
      host_call reservation-reserve --release-id "$release_id" --target-sha "$target_sha" --base-sha "$base_sha" --not-after "$(iso_stamp "$na")"
      [ "$HOST_RC" -eq 0 ] && [[ "$HOST_OUT" == "RESERVED $release_id $target_sha "* ]] \
        || die "central host refused or unreachable (rc=$HOST_RC): ${HOST_ERR:-no answer}"
    fi
    if [ -n "$CENTRAL" ]; then
      rc=0; git -C "$GITDIR" ls-remote --exit-code "$CENTRAL" "refs/release-reservations/$release_id" >/dev/null 2>&1 || rc=$?
      [ "$rc" -eq 2 ] || { [ "$rc" -eq 0 ] && die "reservation $release_id already exists centrally"; die "central remote unreadable (rc=$rc)"; }
      git -C "$GITDIR" push -q "$CENTRAL" "$target_sha:refs/release-reservations/$release_id" >/dev/null 2>&1 \
        || die "could not push the central reservation (does $target_sha exist locally?)"
    fi
    printf 'release_id=%s\ntarget_sha=%s\nnot_after=%s\nreserved_at=%s\n' "$release_id" "$target_sha" "$not_after" "$(date -u +%FT%TZ)" > "$f"
    log "RESERVE $release_id $target_sha not_after=$not_after${CENTRAL:+ central}${HOST:+ host}"
    echo "RESERVED $release_id $target_sha until $not_after"
    ;;
  release)
    [[ "$release_id" =~ $ID_RE ]] || die "--release-id must match $ID_RE"
    if [ -n "$deploy_id" ]; then
      [ "$cancel" -eq 0 ] || die "use either --deploy-id or --cancel, not both"
      [[ "$deploy_id" =~ ^[0-9]{8}-[0-9]{6}$ ]] || die "--deploy-id must look like YYYYMMDD-HHMMSS (the verified deploy)"
      why="deploy=$deploy_id"
    elif [ "$cancel" -eq 1 ]; then
      [ "${#reason}" -ge 10 ] || die "--cancel needs --reason of at least 10 characters"
      why="cancel reason_len=${#reason}"
    else
      die "release needs --deploy-id ID (deployed) or --cancel --reason TEXT"
    fi
    lock
    f="$STATE_DIR/$release_id.reservation"
    found=0; [ -e "$f" ] && found=1
    if [ -n "$HOST" ]; then
      if [ -n "$deploy_id" ]; then
        host_call reservation-release --release-id "$release_id" --deploy-id "$deploy_id"
      else
        code="${reason_code:-other}"
        [[ "$code" =~ ^(superseded|aborted|expired|install-verification|other)$ ]] \
          || die "--reason-code must be superseded|aborted|expired|install-verification|other"
        salt="$(reason_salt)" || die "cannot draw a random salt from /dev/urandom"
        digest="$(reason_commit "$salt" "$reason")" || die "sha256sum is required"
        host_call reservation-release --release-id "$release_id" --cancel-code "$code" --reason-commit "$digest"
      fi
      case "$HOST_RC" in
        0) [[ "$HOST_OUT" == "RELEASED $release_id "* ]] || die "central host answered unexpectedly"; found=1
           # Record the salt with the text NOW: the host has committed, so a
           # later local failure must not lose what makes its record checkable.
           [ "$cancel" -eq 0 ] || cancel_log ;;
        5) salt=""; digest="" ;;  # nothing was committed on the host: log no commitment
        6) die "the central reservation was created by another key; only its creator may release it" ;;
        *) die "central host refused or unreachable (rc=$HOST_RC): ${HOST_ERR:-no answer}" ;;
      esac
    fi
    if [ -n "$CENTRAL" ]; then
      rc=0; git -C "$GITDIR" ls-remote --exit-code "$CENTRAL" "refs/release-reservations/$release_id" >/dev/null 2>&1 || rc=$?
      if [ "$rc" -eq 0 ]; then
        git -C "$GITDIR" push -q "$CENTRAL" ":refs/release-reservations/$release_id" >/dev/null 2>&1 || die "could not delete the central reservation"
        found=1
      elif [ "$rc" -ne 2 ]; then die "central remote unreadable (rc=$rc)"; fi
    fi
    [ "$found" -eq 1 ] || die "no active reservation $release_id"
    rm -f -- "$f"
    [ "$cancel" -eq 0 ] || [ "$cancel_logged" -eq 1 ] || cancel_log
    log "RELEASE $release_id $why"
    echo "RELEASED $release_id ($why)"
    ;;
  status)
    host_status || die "central host unreachable or its answer is not well-formed (fail closed)"
    ids="$(all_ids)" || die "central remote unreadable"
    n=0
    while IFS= read -r id; do
      [ -n "$id" ] || continue; n=$((n+1)); f="$STATE_DIR/$id.reservation"
      if [ -e "$f" ]; then
        na="$(iso_epoch "$(field not_after "$f")")" || na=0
        state=active; [ "$na" -gt "$now" ] || state=EXPIRED
        echo "$id target_sha=$(field target_sha "$f") not_after=$(field not_after "$f") state=$state"
      elif [ -n "${H_TSHA[$id]:-}" ]; then
        state=active; [ "${H_STATE[$id]}" = active ] || state=EXPIRED
        echo "$id target_sha=${H_TSHA[$id]} not_after=${H_NA[$id]} state=$state (central host)"
      else
        echo "$id state=central-only (no local metadata)"
      fi
    done <<< "$ids"
    echo "ACTIVE_RESERVATIONS=$n"
    ;;
  check-merge)
    host_status || { verdict_printed=1; echo "REFUSE: central reservation host unreachable or answer malformed (fail closed)" >&2; exit 1; }
    ids="$(all_ids)" || { verdict_printed=1; echo "REFUSE: central reservation remote unreadable (fail closed)" >&2; exit 1; }
    n=0; expired=""
    while IFS= read -r id; do
      [ -n "$id" ] || continue; n=$((n+1)); f="$STATE_DIR/$id.reservation"
      if [ -e "$f" ]; then na="$(iso_epoch "$(field not_after "$f")")" || na=0; [ "$na" -gt "$now" ] || expired+="$id "
      elif [ "${H_STATE[$id]:-}" = expired ]; then expired+="$id "; fi
    done <<< "$ids"
    if [ -n "$pr" ]; then
      [[ "$pr" =~ ^[0-9]+$ ]] || die "--pr must be a number"
      command -v python3 >/dev/null 2>&1 || die "python3 is required (fail closed)"
      raw="$("$GH_BIN" pr view "$pr" --json files,changedFiles)" || die "gh could not list files of PR $pr"
      # gh returns at most 100 files; a truncated list could hide a non-docs path.
      paths="$(printf '%s' "$raw" | python3 -I -c '
import json,sys
d=json.load(sys.stdin); files=d["files"]; fs=[f["path"] for f in files]
if d.get("changedFiles") != len(fs): sys.exit(3)
# Only plain add/modify/delete entries can be judged by their path alone: a rename or
# copy hides the removed/source path (GraphQL carries no previous path), so fail closed.
if any(f.get("changeType") not in ("ADDED", "MODIFIED", "DELETED") or f.get("previous_filename") or f.get("previousPath") for f in files): sys.exit(5)
if any(any(ord(ch) < 32 or ord(ch) == 127 for ch in x) for x in fs): sys.exit(4)
print("\n".join(fs))')" || { rc=$?; [ "$n" -eq 0 ] && paths="" || case "$rc" in
        5) die "PR $pr contains a RENAMED/COPIED/unknown-type file entry; cannot prove docs-only (the source path is not visible)" ;;
        4) die "PR $pr contains a path with control characters; refusing" ;;
        *) die "PR $pr file list unparseable or truncated (changedFiles mismatch); cannot prove docs-only" ;;
      esac; }
    elif [ -n "$ref" ]; then
      case "$ref" in -*|"") die "--paths-from-ref must be a ref, not an option" ;; esac
      paths="$(git diff --name-only --no-renames "$ref"...HEAD --)" || die "git diff failed for $ref"
    elif [ -n "$pfile" ]; then
      paths="$(cat -- "$pfile")"
    else
      die "check-merge needs --pr, --paths-from-ref or --paths-file"
    fi
    if [ "$n" -eq 0 ]; then echo "GO: no active release reservation"; exit 0; fi
    bad=""
    while IFS= read -r p; do
      [ -n "$p" ] || continue
      if [[ "$p" == *[[:cntrl:]]* ]]; then bad+="<path with control characters> "; continue; fi
      dms_reservation_path_allowed "$p" || bad+="$p "
    done <<< "$paths"
    if [ -n "$bad" ]; then
      verdict_printed=1; echo "REFUSE: $n active reservation(s)${expired:+ (EXPIRED, cancel them: $expired)}; non-docs paths would break the release guard: $bad" >&2
      exit 1
    fi
    echo "GO: $n active reservation(s)${expired:+ (EXPIRED: $expired)}; only approval records / docs/*.md changed"
    ;;
  *) die "usage: reserve|release|status|check-merge" ;;
esac
