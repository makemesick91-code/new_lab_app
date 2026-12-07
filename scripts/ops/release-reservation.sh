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
# This is a VOLUNTARY tool, not an enforcement boundary (see the runbook).
set -euo pipefail

STATE_DIR="${DMS_RESERVATION_DIR:-$HOME/.local/state/daengtisiams/release-reservations}"
GH_BIN="${GH_BIN:-gh}"
CENTRAL="${DMS_RESERVATION_CENTRAL_REMOTE:-}"
GITDIR="${DMS_RESERVATION_GIT_DIR:-.}"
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

die() { echo "release-reservation: $*" >&2; exit 2; }
ensure_dir() { (umask 077; mkdir -p "$STATE_DIR"); }
log() { ensure_dir; printf '%s %s\n' "$(date -u +%FT%TZ)" "$*" >> "$LOG"; }
lock() {
  command -v flock >/dev/null 2>&1 || die "flock is required"
  ensure_dir; exec 9>>"$STATE_DIR/.lock"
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
all_ids() { { local_ids; central_ids || return 1; } | sort -u; }

cmd="${1:-}"; shift || true
release_id=""; target_sha=""; not_after=""; deploy_id=""; cancel=0; reason=""; pr=""; ref=""; pfile=""
while [ $# -gt 0 ]; do
  case "$1" in
    --release-id) release_id="${2:-}"; shift 2 ;;
    --target-sha) target_sha="${2:-}"; shift 2 ;;
    --not-after) not_after="${2:-}"; shift 2 ;;
    --deploy-id) deploy_id="${2:-}"; shift 2 ;;
    --cancel) cancel=1; shift ;;
    --reason) reason="${2:-}"; shift 2 ;;
    --pr) pr="${2:-}"; shift 2 ;;
    --paths-from-ref) ref="${2:-}"; shift 2 ;;
    --paths-file) pfile="${2:-}"; shift 2 ;;
    *) die "unknown argument: $1" ;;
  esac
done
now="$(date -u +%s)"

case "$cmd" in
  reserve)
    [[ "$release_id" =~ $ID_RE ]] || die "--release-id must match $ID_RE"
    [[ "$target_sha" =~ $SHA_RE ]] || die "--target-sha must be a full 40-hex SHA"
    na="$(iso_epoch "$not_after")" || die "--not-after must be a canonical UTC instant YYYY-MM-DDTHH:MM:SSZ (the approval's not_after)"
    [ "$na" -gt "$now" ] || die "--not-after $not_after is already in the past"
    [ $((na - now)) -le "$MAX_AHEAD" ] || die "--not-after is more than 72h ahead (approvals are valid at most 72h)"
    lock
    f="$STATE_DIR/$release_id.reservation"
    [ ! -e "$f" ] || die "reservation $release_id already exists"
    if [ -n "$CENTRAL" ]; then
      rc=0; git -C "$GITDIR" ls-remote --exit-code "$CENTRAL" "refs/release-reservations/$release_id" >/dev/null 2>&1 || rc=$?
      [ "$rc" -eq 2 ] || { [ "$rc" -eq 0 ] && die "reservation $release_id already exists centrally"; die "central remote unreadable (rc=$rc)"; }
      git -C "$GITDIR" push -q "$CENTRAL" "$target_sha:refs/release-reservations/$release_id" >/dev/null 2>&1 \
        || die "could not push the central reservation (does $target_sha exist locally?)"
    fi
    printf 'release_id=%s\ntarget_sha=%s\nnot_after=%s\nreserved_at=%s\n' "$release_id" "$target_sha" "$not_after" "$(date -u +%FT%TZ)" > "$f"
    log "RESERVE $release_id $target_sha not_after=$not_after${CENTRAL:+ central}"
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
    if [ -n "$CENTRAL" ]; then
      rc=0; git -C "$GITDIR" ls-remote --exit-code "$CENTRAL" "refs/release-reservations/$release_id" >/dev/null 2>&1 || rc=$?
      if [ "$rc" -eq 0 ]; then
        git -C "$GITDIR" push -q "$CENTRAL" ":refs/release-reservations/$release_id" >/dev/null 2>&1 || die "could not delete the central reservation"
        found=1
      elif [ "$rc" -ne 2 ]; then die "central remote unreadable (rc=$rc)"; fi
    fi
    [ "$found" -eq 1 ] || die "no active reservation $release_id"
    rm -f -- "$f"
    if [ "$cancel" -eq 1 ]; then printf '%s CANCEL %s reason=%s\n' "$(date -u +%FT%TZ)" "$release_id" "${reason//$'\n'/ }" >> "$LOG"; fi
    log "RELEASE $release_id $why"
    echo "RELEASED $release_id ($why)"
    ;;
  status)
    ids="$(all_ids)" || die "central remote unreadable"
    n=0
    while IFS= read -r id; do
      [ -n "$id" ] || continue; n=$((n+1)); f="$STATE_DIR/$id.reservation"
      if [ -e "$f" ]; then
        na="$(iso_epoch "$(field not_after "$f")")" || na=0
        state=active; [ "$na" -gt "$now" ] || state=EXPIRED
        echo "$id target_sha=$(field target_sha "$f") not_after=$(field not_after "$f") state=$state"
      else
        echo "$id state=central-only (no local metadata)"
      fi
    done <<< "$ids"
    echo "ACTIVE_RESERVATIONS=$n"
    ;;
  check-merge)
    ids="$(all_ids)" || { echo "REFUSE: central reservation remote unreadable (fail closed)" >&2; exit 1; }
    n=0; expired=""
    while IFS= read -r id; do
      [ -n "$id" ] || continue; n=$((n+1)); f="$STATE_DIR/$id.reservation"
      if [ -e "$f" ]; then na="$(iso_epoch "$(field not_after "$f")")" || na=0; [ "$na" -gt "$now" ] || expired+="$id "; fi
    done <<< "$ids"
    if [ -n "$pr" ]; then
      [[ "$pr" =~ ^[0-9]+$ ]] || die "--pr must be a number"
      command -v python3 >/dev/null 2>&1 || die "python3 is required (fail closed)"
      raw="$("$GH_BIN" pr view "$pr" --json files,changedFiles)" || die "gh could not list files of PR $pr"
      # gh returns at most 100 files; a truncated list could hide a non-docs path.
      paths="$(RAW="$raw" python3 -I -c '
import json,os,sys
d=json.loads(os.environ["RAW"]); fs=[f["path"] for f in d["files"]]
if d.get("changedFiles") != len(fs): sys.exit(3)
print("\n".join(fs))')" || { [ "$n" -eq 0 ] || die "PR $pr file list unparseable or truncated (changedFiles mismatch); cannot prove docs-only"; paths=""; }
    elif [ -n "$ref" ]; then
      paths="$(git diff --name-only --no-renames "$ref"...HEAD)" || die "git diff failed for $ref"
    elif [ -n "$pfile" ]; then
      paths="$(cat -- "$pfile")"
    else
      die "check-merge needs --pr, --paths-from-ref or --paths-file"
    fi
    if [ "$n" -eq 0 ]; then echo "GO: no active release reservation"; exit 0; fi
    bad=""
    while IFS= read -r p; do
      [ -n "$p" ] || continue
      dms_reservation_path_allowed "$p" || bad+="$p "
    done <<< "$paths"
    if [ -n "$bad" ]; then
      echo "REFUSE: $n active reservation(s)${expired:+ (EXPIRED, cancel them: $expired)}; non-docs paths would break the release guard: $bad" >&2
      exit 1
    fi
    echo "GO: $n active reservation(s)${expired:+ (EXPIRED: $expired)}; only approval records / docs/*.md changed"
    ;;
  *) die "usage: reserve|release|status|check-merge" ;;
esac
