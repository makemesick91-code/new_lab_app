# shellcheck shell=bash
#
# R6-B6 isolated restore drill — the authenticated role manifest (owner directive D3, 2026-11-25).
#
# The disposable drill VM never connects to production PostgreSQL. The roles it must create (names only, NOLOGIN)
# come from a manifest that an authorised principal signed with `ssh-keygen -Y sign -n dms-restore-role-manifest`,
# verified against a root-owned allowed_signers trust anchor, as rule 236 does for release approvals.
#
# Manifest: exactly the keys of its CONTRACT, each once, nothing else, at most 4096 bytes. Contract 2:
#   DMS_ROLE_MANIFEST_CONTRACT=2
#   DMS_ROLE_MANIFEST_ID=<[a-z0-9-]{8,64}>
#   DMS_ROLE_MANIFEST_ROLES=<space-separated role names>
#   DMS_ROLE_MANIFEST_RUNTIME_ROLE=<one of ROLES>
#   DMS_ROLE_MANIFEST_R6_OWNER_ROLE=<one of ROLES, or none before R6-D>
#   DMS_ROLE_MANIFEST_ENV_CONTRACT_SHA256=<sha256 of the signed environment contract (F3)>
#   DMS_ROLE_MANIFEST_ISSUED_BY=<signer principal>
#   DMS_ROLE_MANIFEST_ISSUED_AT=<YYYY-MM-DDTHH:MM:SSZ>
#   DMS_ROLE_MANIFEST_NOT_AFTER=<YYYY-MM-DDTHH:MM:SSZ>
# Contract 3 (R6-B6-REOPEN-1; Pack 67b §2.2 G-O1, G-O2; owner decision D-5) = contract 2's keys and:
#   DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES=<roles of ROLES that may own DEFAULT ACL entries and nothing else, or none>
#   DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES=<roles of ROLES that receive privileges or memberships and own nothing, or none>
# The two lists are disjoint. The R6 owner role is never grant-only; the runtime role is grant-only only after R6
# (R6_OWNER_ROLE set: after R6 the runtime owns nothing, P5). A contract-2 manifest reads both lists as none, and the
# TOC validator then admits no DEFAULT ACL entry (fail closed; restore-archive.sh).
# The signature (<manifest>.sig) must verify for the principal ISSUED_BY names, in the namespace above.
# Uses: D-Q6-a (every owner in the archive's TOC is in the manifest: restore-archive.sh) and P5 (after R6, the runtime
# owns nothing: from the TOC before the VM boots and from the restored catalog after), decided against the manifest
# instead of a live production cluster.

if [ -n "${DMS_RESTORE_MANIFEST_LOADED:-}" ]; then
  return 0
fi
DMS_RESTORE_MANIFEST_LOADED=1

DMS_ROLE_MANIFEST_NAMESPACE="dms-restore-role-manifest"
DMS_ROLE_MANIFEST_MAX_BYTES=4096
DMS_ROLE_MANIFEST_MAX_SIG_BYTES=4096
DMS_ROLE_MANIFEST_MAX_VALIDITY_SECONDS=$((90 * 86400))
DMS_ROLE_MANIFEST_CLOCK_SKEW_SECONDS=300
# Contract 2 (F3): the manifest names the sha256 of the signed Restore Environment Compatibility Contract the drill
# must restore under (scripts/lib/restore-envcontract.sh), binding the two.
DMS_ROLE_MANIFEST_KEYS_2="DMS_ROLE_MANIFEST_CONTRACT DMS_ROLE_MANIFEST_ID DMS_ROLE_MANIFEST_ROLES DMS_ROLE_MANIFEST_RUNTIME_ROLE DMS_ROLE_MANIFEST_R6_OWNER_ROLE DMS_ROLE_MANIFEST_ENV_CONTRACT_SHA256 DMS_ROLE_MANIFEST_ISSUED_BY DMS_ROLE_MANIFEST_ISSUED_AT DMS_ROLE_MANIFEST_NOT_AFTER"
# Contract 3 (R6-B6-REOPEN-1, D-5): two role lists more. The key list is selected by the signed CONTRACT value.
DMS_ROLE_MANIFEST_KEYS_3="${DMS_ROLE_MANIFEST_KEYS_2} DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES"
# Every key any supported contract knows; a key outside it is unknown whatever the contract says.
DMS_ROLE_MANIFEST_KEYS="$DMS_ROLE_MANIFEST_KEYS_3"
DMS_ROLE_MANIFEST_MAX_ROLES=64
declare -gA DMS_ROLE_MANIFEST=()

_dms_manifest_epoch() {
  local iso="${1:-}" epoch back
  [[ "$iso" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$ ]] || return 1
  epoch="$(date -u -d "$iso" +%s 2> /dev/null)" || return 1
  back="$(date -u -d "@${epoch}" +%Y-%m-%dT%H:%M:%SZ 2> /dev/null)" || return 1
  [ "$back" = "$iso" ] || return 1
  printf '%s' "$epoch"
}

# dms_restore_manifest_verify <manifest> <allowed_signers trust anchor> [now epoch]
# Verifies the signature, then the content. Fills DMS_ROLE_MANIFEST and prints the manifest's sha256. Returns 0, or 1
# with the reason on stdout. Never trusts a value before the signature has verified.
dms_restore_manifest_verify() {
  local src="${1:?manifest}" anchor="${2:?trust anchor}" now="${3:-}" f tmp rc
  DMS_ROLE_MANIFEST=()
  [ -n "$now" ] || now="$(date -u +%s)"
  for f in "$src" "${src}.sig" "$anchor"; do
    if [ -L "$f" ] || [ ! -f "$f" ]; then echo "manifest: ${f} is missing, a symlink or not a regular file"; return 1; fi
  done
  # PR-4: read the manifest and its signature ONCE into a private copy; size, signature, values and sha256 all come
  # from that copy, so swapping the file between the reads cannot slip unsigned values in.
  tmp="$(mktemp -d)" || return 1
  if ! head -c $((DMS_ROLE_MANIFEST_MAX_BYTES + 1)) -- "$src" > "${tmp}/m" \
    || ! head -c $((DMS_ROLE_MANIFEST_MAX_SIG_BYTES + 1)) -- "${src}.sig" > "${tmp}/m.sig"; then
    rm -rf -- "$tmp"
    echo "manifest: cannot read it"
    return 1
  fi
  _dms_manifest_verify_copy "${tmp}/m" "$anchor" "$now"
  rc=$?
  rm -rf -- "$tmp"
  return "$rc"
}

_dms_manifest_verify_copy() {
  local manifest="$1" anchor="$2" now="$3" sig size line key value principal
  sig="${manifest}.sig"
  size="$(stat -c %s -- "$manifest")" || return 1
  [ "$size" -le "$DMS_ROLE_MANIFEST_MAX_BYTES" ] || { echo "manifest: larger than ${DMS_ROLE_MANIFEST_MAX_BYTES} bytes"; return 1; }
  size="$(stat -c %s -- "$sig")" || return 1
  [ "$size" -le "$DMS_ROLE_MANIFEST_MAX_SIG_BYTES" ] || { echo "manifest: signature larger than ${DMS_ROLE_MANIFEST_MAX_SIG_BYTES} bytes"; return 1; }
  # The principal to verify for is read from the signed bytes, but it only selects which trusted key must have
  # signed them: a forged ISSUED_BY cannot verify for a key the anchor does not bind to that principal.
  principal="$(sed -n 's/^DMS_ROLE_MANIFEST_ISSUED_BY=//p' -- "$manifest" | head -n 1)"
  [[ "$principal" =~ ^[A-Za-z0-9._@-]{1,64}$ ]] || { echo "manifest: ISSUED_BY is not a valid principal"; return 1; }
  if ! ssh-keygen -Y verify -f "$anchor" -I "$principal" -n "$DMS_ROLE_MANIFEST_NAMESPACE" -s "$sig" < "$manifest" > /dev/null 2>&1; then
    echo "manifest: the signature does not verify for '${principal}' in namespace ${DMS_ROLE_MANIFEST_NAMESPACE}"
    return 1
  fi
  local -A seen=()
  while IFS= read -r line || [ -n "$line" ]; do
    [[ "$line" =~ ^(DMS_ROLE_MANIFEST_[A-Z0-9_]+)=(.*)$ ]] || { echo "manifest: unexpected line"; return 1; }
    key="${BASH_REMATCH[1]}"
    value="${BASH_REMATCH[2]}"
    [[ " ${DMS_ROLE_MANIFEST_KEYS} " == *" ${key} "* ]] || { echo "manifest: unknown key ${key}"; return 1; }
    [ -z "${seen[$key]:-}" ] || { echo "manifest: ${key} appears twice"; return 1; }
    seen[$key]=1
    DMS_ROLE_MANIFEST[$key]="$value"
  done < "$manifest"
  # The signed CONTRACT value selects the exact key list (contract 2 or 3): a key of another contract is unknown, and
  # every key of this contract must be present.
  local keys
  case "${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_CONTRACT]:-}" in
    2) keys="$DMS_ROLE_MANIFEST_KEYS_2" ;;
    3) keys="$DMS_ROLE_MANIFEST_KEYS_3" ;;
    *) echo "manifest: unsupported contract"; DMS_ROLE_MANIFEST=(); return 1 ;;
  esac
  for key in "${!seen[@]}"; do
    [[ " ${keys} " == *" ${key} "* ]] || { echo "manifest: unknown key ${key} for contract ${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_CONTRACT]}"; DMS_ROLE_MANIFEST=(); return 1; }
  done
  for key in $keys; do
    [ -n "${seen[$key]:-}" ] || { echo "manifest: ${key} is missing"; DMS_ROLE_MANIFEST=(); return 1; }
  done
  # Contract 2 has neither list: both read as none (G-O1, G-O2).
  if [ "${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_CONTRACT]}" = 2 ]; then
    DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES]=none
    DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES]=none
  fi
  _dms_manifest_check_content "$now" || { DMS_ROLE_MANIFEST=(); return 1; }
  sha256sum -- "$manifest" | cut -d' ' -f1
}

_dms_manifest_check_content() {
  local now="$1" issued not_after r runtime_ok=0 owner_ok=0
  case "${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_CONTRACT]}" in 2 | 3) ;; *) echo "manifest: unsupported contract"; return 1 ;; esac
  [[ "${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_ENV_CONTRACT_SHA256]}" =~ ^[0-9a-f]{64}$ ]] || { echo "manifest: ENV_CONTRACT_SHA256 is not a sha256"; return 1; }
  [[ "${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_ID]}" =~ ^[a-z0-9-]{8,64}$ ]] || { echo "manifest: bad ID"; return 1; }
  [ -n "${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_ROLES]}" ] || { echo "manifest: no roles"; return 1; }
  local -A uniq=()
  for r in ${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_ROLES]}; do
    [[ "$r" =~ ^[a-z_][a-z0-9_]{0,62}$ ]] || { echo "manifest: role name '${r}' is not a plain lowercase role name"; return 1; }
    # public, none and the current_/session_ role keywords are not role names in SQL (unquoted, public IS PUBLIC):
    # R6-B6-REOPEN-1, review 68mm L-1.
    case "$r" in drill_super | drill_restore* | pg_* | public | none | current_user | session_user | current_role) echo "manifest: role name '${r}' is reserved"; return 1 ;; esac
    [ -z "${uniq[$r]:-}" ] || { echo "manifest: role '${r}' listed twice"; return 1; }
    uniq[$r]=1
    [ "$r" = "${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_RUNTIME_ROLE]}" ] && runtime_ok=1
    [ "$r" = "${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_R6_OWNER_ROLE]}" ] && owner_ok=1
  done
  [ "${#uniq[@]}" -le "$DMS_ROLE_MANIFEST_MAX_ROLES" ] || { echo "manifest: more than ${DMS_ROLE_MANIFEST_MAX_ROLES} roles"; return 1; }
  [ "$runtime_ok" = 1 ] || { echo "manifest: RUNTIME_ROLE is not one of ROLES"; return 1; }
  [ "${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_R6_OWNER_ROLE]}" = none ] || [ "$owner_ok" = 1 ] || { echo "manifest: R6_OWNER_ROLE is neither none nor one of ROLES"; return 1; }
  _dms_manifest_check_role_lists || return 1
  issued="$(_dms_manifest_epoch "${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_ISSUED_AT]}")" || { echo "manifest: ISSUED_AT is not a canonical UTC time"; return 1; }
  not_after="$(_dms_manifest_epoch "${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_NOT_AFTER]}")" || { echo "manifest: NOT_AFTER is not a canonical UTC time"; return 1; }
  [ "$issued" -le $((now + DMS_ROLE_MANIFEST_CLOCK_SKEW_SECONDS)) ] || { echo "manifest: issued in the future"; return 1; }
  [ "$now" -le "$not_after" ] || { echo "manifest: expired at ${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_NOT_AFTER]}"; return 1; }
  [ "$not_after" -gt "$issued" ] && [ $((not_after - issued)) -le "$DMS_ROLE_MANIFEST_MAX_VALIDITY_SECONDS" ] || { echo "manifest: validity window is empty or longer than 90 days"; return 1; }
  return 0
}

# _dms_manifest_check_role_lists — contract 3's two role lists (Pack 67b §2.2 G-O1, G-O2; M-3…M-6). Each is the word
# none or plain role names of ROLES, each once (never mixed with none). They are disjoint. R6_OWNER_ROLE is never
# grant-only (M-6); RUNTIME_ROLE is grant-only only when R6_OWNER_ROLE is set (M-5, K-16: before R6 the runtime owns
# the public schema; after R6 it owns nothing).
_dms_manifest_check_role_lists() {
  local key short value r runtime owner
  local -A in_list=() roles=() uniq=()
  runtime="${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_RUNTIME_ROLE]}"
  owner="${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_R6_OWNER_ROLE]}"
  for r in ${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_ROLES]}; do roles[$r]=1; done
  for key in DMS_ROLE_MANIFEST_DEFAULT_ACL_ONLY_ROLES DMS_ROLE_MANIFEST_GRANT_ONLY_ROLES; do
    short="${key#DMS_ROLE_MANIFEST_}"
    value="${DMS_ROLE_MANIFEST[$key]:-}"
    [ "$value" = none ] && continue
    # Checked as a whole first, so that no word can expand as a glob in the loop below.
    [[ "$value" =~ ^[a-z0-9_]+(\ [a-z0-9_]+)*$ ]] || { echo "manifest: ${short} is neither none nor a single-space-separated list of plain lowercase role names"; return 1; }
    uniq=()
    for r in $value; do
      [ "$r" != none ] || { echo "manifest: ${short} mixes none with role names"; return 1; }
      [[ "$r" =~ ^[a-z_][a-z0-9_]{0,62}$ ]] || { echo "manifest: ${short} role name '${r}' is not a plain lowercase role name"; return 1; }
      case "$r" in drill_super | drill_restore* | pg_* | public | current_user | session_user | current_role) echo "manifest: ${short} role name '${r}' is reserved"; return 1 ;; esac
      [ -z "${uniq[$r]:-}" ] || { echo "manifest: ${short} lists '${r}' twice"; return 1; }
      uniq[$r]=1
      [ -n "${roles[$r]:-}" ] || { echo "manifest: ${short} role '${r}' is not one of ROLES"; return 1; }
      [ -z "${in_list[$r]:-}" ] || { echo "manifest: role '${r}' is both DEFAULT_ACL_ONLY and GRANT_ONLY; the lists must be disjoint"; return 1; }
      in_list[$r]="$short"
      if [ "$short" = GRANT_ONLY_ROLES ]; then
        [ "$r" != "$owner" ] || { echo "manifest: R6_OWNER_ROLE '${r}' can never be grant-only"; return 1; }
        [ "$r" != "$runtime" ] || [ "$owner" != none ] || { echo "manifest: RUNTIME_ROLE '${r}' can be grant-only only after R6 (R6_OWNER_ROLE set)"; return 1; }
      fi
    done
  done
  return 0
}

# dms_restore_manifest_revocation_check <revocation list>
# PR-9: after dms_restore_manifest_verify. The revocation list is a trusted file (root- or operator-owned, never
# writable by others: the caller checks that) holding lines of exactly two kinds:
#   revoked <manifest id>               this manifest must never be used again
#   not-before <YYYY-MM-DDTHH:MM:SSZ>   every manifest issued earlier is revoked (e.g. after R6-D changes the roles)
# Comments (#) and blank lines are allowed; anything else makes the whole check fail closed.
dms_restore_manifest_revocation_check() {
  local list="${1:?revocation list}" line id="${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_ID]:-}" issued nb
  [ -n "$id" ] || { echo "manifest: not verified"; return 1; }
  [ -f "$list" ] && [ ! -L "$list" ] || { echo "manifest: the revocation list ${list} is missing"; return 1; }
  issued="$(_dms_manifest_epoch "${DMS_ROLE_MANIFEST[DMS_ROLE_MANIFEST_ISSUED_AT]}")" || { echo "manifest: bad ISSUED_AT"; return 1; }
  while IFS= read -r line || [ -n "$line" ]; do
    case "$line" in '' | '#'*) continue ;; esac
    if [[ "$line" =~ ^revoked\ ([a-z0-9-]{8,64})$ ]]; then
      [ "${BASH_REMATCH[1]}" != "$id" ] || { echo "manifest: ${id} is revoked"; return 1; }
    elif [[ "$line" =~ ^not-before\ ([0-9TZ:-]{20})$ ]]; then
      nb="$(_dms_manifest_epoch "${BASH_REMATCH[1]}")" || { echo "manifest: the revocation list has a bad not-before"; return 1; }
      [ "$issued" -ge "$nb" ] || { echo "manifest: ${id} was issued before ${BASH_REMATCH[1]} and is revoked"; return 1; }
    else
      echo "manifest: the revocation list has an unexpected line"
      return 1
    fi
  done < "$list"
  return 0
}
