#!/usr/bin/env bash
# Release reservation lock (ops tooling, rule 236 companion).
#
# A signed release target must stay mergeable-onto: scripts/lib/release-approval.sh
# (section 9) denies a release when anything but approval records and docs/*.md
# follows the approved commit on the base. Reserve the target here before it is
# approved/deployed, so that nothing else is merged onto the base meanwhile.
#
#   release-reservation.sh reserve --release-id ID --target-sha SHA
#   release-reservation.sh release --release-id ID
#   release-reservation.sh status
#   release-reservation.sh check-merge (--pr N | --paths-from-ref REF | --paths-file FILE)
#
# State lives OUTSIDE the repository: $DMS_RESERVATION_DIR, default
# $HOME/.local/state/daengtisiams/release-reservations/ (one file per id plus an
# append-only reservations.log). check-merge exits 1 when an active reservation
# exists and a changed path is outside the release guard's allowlist.
set -euo pipefail

STATE_DIR="${DMS_RESERVATION_DIR:-$HOME/.local/state/daengtisiams/release-reservations}"
GH_BIN="${GH_BIN:-gh}"
LOG="$STATE_DIR/reservations.log"
ID_RE='^[a-z0-9][a-z0-9-]{2,79}$'
SHA_RE='^[0-9a-f]{40}$'

# The allowlist is the one release-approval.sh section 9 enforces; the Pest
# contract test fails if the two ever disagree.
dms_reservation_path_allowed() {
  local p="$1"
  [[ "$p" =~ ^deploy/release-approvals/[a-z0-9][a-z0-9-]{2,79}\.approval(\.sig)?$ ]] && return 0
  [[ "$p" =~ ^docs/[A-Za-z0-9._/-]+\.md$ && "$p" != *..* ]] && return 0
  return 1
}

die() { echo "release-reservation: $*" >&2; exit 2; }
log() { mkdir -p "$STATE_DIR"; printf '%s %s\n' "$(date -u +%FT%TZ)" "$*" >> "$LOG"; }

active_files() { shopt -s nullglob; local f; for f in "$STATE_DIR"/*.reservation; do echo "$f"; done; }

cmd="${1:-}"; shift || true
release_id=""; target_sha=""; pr=""; ref=""; pfile=""
while [ $# -gt 0 ]; do
  case "$1" in
    --release-id) release_id="${2:-}"; shift 2 ;;
    --target-sha) target_sha="${2:-}"; shift 2 ;;
    --pr) pr="${2:-}"; shift 2 ;;
    --paths-from-ref) ref="${2:-}"; shift 2 ;;
    --paths-file) pfile="${2:-}"; shift 2 ;;
    *) die "unknown argument: $1" ;;
  esac
done

case "$cmd" in
  reserve)
    [[ "$release_id" =~ $ID_RE ]] || die "--release-id must match $ID_RE"
    [[ "$target_sha" =~ $SHA_RE ]] || die "--target-sha must be a full 40-hex SHA"
    mkdir -p "$STATE_DIR"
    f="$STATE_DIR/$release_id.reservation"
    [ ! -e "$f" ] || die "reservation $release_id already exists"
    printf 'release_id=%s\ntarget_sha=%s\nreserved_at=%s\n' "$release_id" "$target_sha" "$(date -u +%FT%TZ)" > "$f"
    log "RESERVE $release_id $target_sha"
    echo "RESERVED $release_id $target_sha"
    ;;
  release)
    [[ "$release_id" =~ $ID_RE ]] || die "--release-id must match $ID_RE"
    f="$STATE_DIR/$release_id.reservation"
    [ -e "$f" ] || die "no active reservation $release_id"
    rm -f -- "$f"
    log "RELEASE $release_id"
    echo "RELEASED $release_id"
    ;;
  status)
    n=0
    while IFS= read -r f; do [ -n "$f" ] || continue; n=$((n+1)); tr '\n' ' ' < "$f"; echo; done < <(active_files)
    echo "ACTIVE_RESERVATIONS=$n"
    ;;
  check-merge)
    n=0; while IFS= read -r f; do [ -n "$f" ] && n=$((n+1)); done < <(active_files)
    if [ -n "$pr" ]; then
      [[ "$pr" =~ ^[0-9]+$ ]] || die "--pr must be a number"
      raw="$("$GH_BIN" pr view "$pr" --json files)" || die "gh could not list files of PR $pr"
      paths="$(RAW="$raw" python3 -I -c 'import json,os;print("\n".join(f["path"] for f in json.loads(os.environ["RAW"])["files"]))')" || die "unparseable gh output"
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
      echo "REFUSE: $n active reservation(s); non-docs paths would break the release guard: $bad" >&2
      exit 1
    fi
    echo "GO: $n active reservation(s); only approval records / docs/*.md changed"
    ;;
  *) die "usage: reserve|release|status|check-merge" ;;
esac
