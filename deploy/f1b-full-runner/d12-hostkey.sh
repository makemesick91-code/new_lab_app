#!/usr/bin/env bash
# F1-B full-pass harness — owner decision D-12 option (a): production's PUBLIC SSH host key as a trust-anchor input.
#
#   d12-hostkey.sh install   <workspace> [root]  validate F1B_D12_PUBKEY against the TESTED commit's pinned fingerprint and,
#                                         only on an exact match, install the bare public key (type + base64, no
#                                         comment) into the synthetic container's root filesystem; record the state
#   d12-hostkey.sh leakcheck <workspace> <out> [root]  count the files holding the key's base64 body, other than the one installed
#                                         copy (harness evidence, container logs, journal export, the whole root
#                                         filesystem); counts only
#
# F1B_D12_PUBKEY comes from the environment secret F1B_PROD_SSH_HOST_PUBKEY of the GitHub environment
# f1b-isolated-harness, set by the OWNER through a non-committed channel. It is a PUBLIC key: no private key, signing
# key, credential or approval artifact is ever involved. The value is never printed: only its SHA256 fingerprint and
# the verdict. A fingerprint match proves the guard's binding against a public-key FILE only; it is not, and is never
# presented as, proof of possession of the production host's private key (no private key exists in the container).
#
# States written to <rootfs>/srv/f1b/d12.state (read by inner.sh):
#   ABSENT                 no secret was supplied            -> F1B-3 NOT RUN (D-12 secret absent)
#   FAIL <reason>          malformed, wrong type or mismatch -> F1B-3 NOT RUN (fail closed); nothing installed
#   MATCH <fingerprint>    installed at DMS_PRODUCTION_HOST_KEY_FILE inside the container root only, root:root 0644
set -euo pipefail
[ "${GITHUB_ACTIONS:-}" = true ] && [ "$(id -u)" = 0 ] || { echo "refusing: only as root on a disposable GitHub-hosted runner"; exit 2; }
action="${1:?install|leakcheck}"
WS="${2:?workspace}"
TESTED="${F1B_TESTED_SHA:?}"
ROOT=/var/lib/machines/f1b
# install: an optional third argument is a scratch root, used ONLY by d12-validator-test.sh's negative cases.
[ "$action" = install ] && [ -n "${3:-}" ] && ROOT="$3"
STATE="$ROOT/srv/f1b/d12.state"
AUTHF="$(mktemp)"
git -c safe.directory='*' -C "$WS" show "${TESTED}:deploy/production-host.conf" > "$AUTHF"
av() { grep -E "^$1=" "$AUTHF" | tail -n 1 | cut -d= -f2- | sed 's/^"//; s/"$//'; }
PINNED_FP="$(av DMS_PRODUCTION_HOST_KEY_SHA256)"
PINNED_TYPE="$(av DMS_PRODUCTION_HOST_KEY_TYPE)"
KEYFILE="$(av DMS_PRODUCTION_HOST_KEY_FILE)"
rm -f "$AUTHF"
[[ "$PINNED_FP" =~ ^SHA256:[A-Za-z0-9+/]{43}$ ]] || { echo "the tested authority pins no SHA256 fingerprint"; exit 3; }
[[ "$KEYFILE" == /etc/ssh/*.pub ]] || { echo "the tested authority's host key file is not under /etc/ssh"; exit 3; }
VAL="${F1B_D12_PUBKEY:-}"
unset F1B_D12_PUBKEY

state() { install -d -m 0755 "$(dirname "$STATE")"; printf '%s\n' "$*" > "$STATE"; chmod 0644 "$STATE"; echo "D12 STATE: $*"; }

case "$action" in
  install)
    [ -d "$ROOT/etc" ] || { echo "no container root filesystem at ${ROOT}"; exit 3; }
    echo "pinned (tested commit ${TESTED:0:8}): ${PINNED_FP} (${PINNED_TYPE}); host key file ${KEYFILE} (container only)"
    if [ -z "$VAL" ]; then
      state "ABSENT"
      exit 0
    fi
    # Strict shape: one line (a single trailing newline tolerated), no CR, no control character, type ssh-ed25519,
    # the canonical 68-character base64 body of a 51-byte ed25519 public key blob, an optional comment (dropped).
    VAL="${VAL%$'\n'}"
    if [[ "$VAL" == *$'\n'* || "$VAL" == *$'\r'* ]]; then state "FAIL not exactly one line"; exit 0; fi
    if [[ "$VAL" =~ [[:cntrl:]] ]]; then state "FAIL control character"; exit 0; fi
    if [[ ! "$VAL" =~ ^ssh-ed25519\ (AAAAC3NzaC1lZDI1NTE5AAAAI[A-Za-z0-9+/]{43})(\ [[:print:]]{0,200})?$ ]]; then
      state "FAIL not a single ssh-ed25519 public key line"; exit 0
    fi
    BODY="${BASH_REMATCH[1]}"
    [ "$PINNED_TYPE" = ED25519 ] || { state "FAIL the authority pins type '${PINNED_TYPE}', not ED25519"; exit 0; }
    n="$(printf '%s' "$BODY" | base64 -d 2>/dev/null | wc -c)" || n=0
    hdr="$(printf '%s' "$BODY" | base64 -d 2>/dev/null | od -An -tx1 | tr -d ' \n')" || hdr=""
    hdr="${hdr:0:38}"
    [ "$n" = 51 ] && [ "$hdr" = 0000000b7373682d6564323535313900000020 ] || { state "FAIL the base64 body is not a 51-byte ed25519 key blob"; exit 0; }
    T="$(mktemp -d)"; chmod 0700 "$T"
    printf 'ssh-ed25519 %s\n' "$BODY" > "$T/k.pub"
    out="$(ssh-keygen -l -E sha256 -f "$T/k.pub" 2>/dev/null)" || { rm -rf "$T"; state "FAIL ssh-keygen cannot read the key"; exit 0; }
    FP="$(awk '{print $2}' <<< "$out")"; KT="$(awk '{print $NF}' <<< "$out")"
    if [ "$KT" != "(ED25519)" ] || [ "$FP" != "$PINNED_FP" ]; then
      rm -rf "$T"; state "FAIL fingerprint ${FP:-?} ${KT:-?} does not match the pinned ${PINNED_FP}"; exit 0
    fi
    # Container root filesystem only. Nothing pairs it with a private key: the private path is removed and must stay
    # absent; the package's sshd units are masked in the image (build-rootfs.sh).
    install -d -o root -g root -m 0755 "$ROOT$(dirname "$KEYFILE")"
    rm -f -- "$ROOT${KEYFILE%.pub}"
    install -o root -g root -m 0644 "$T/k.pub" "$ROOT$KEYFILE"
    rm -rf "$T"
    [ ! -e "$ROOT${KEYFILE%.pub}" ] || { echo "a private key path exists beside the installed public key"; exit 3; }
    state "MATCH ${FP}"
    echo "installed (container root only): $(stat -c '%U:%G %a' "$ROOT$KEYFILE") ${KEYFILE}; no private key at ${KEYFILE%.pub}"
    echo "NOTE: a fingerprint match binds the guard to a public-key file; it is not proof of possession of the production private key"
    ;;
  leakcheck)
    if [ -z "$VAL" ]; then echo "D12 KEY LEAK SCAN: not applicable (no key supplied)"; exit 0; fi
    BODY="$(awk '{print $2}' <<< "$VAL")"
    [ -n "$BODY" ] || { echo "D12 KEY LEAK SCAN: the supplied value has no key body (nothing installed)"; exit 0; }
    OUT_DIR="${3:?output dir}"
    [ -n "${4:-}" ] && ROOT="$4"   # a scratch root, for the harness's own test of this count only
    R="$OUT_DIR/evidence/d12-key-leak-scan.txt"
    PF="$(mktemp)"; chmod 0600 "$PF"; printf '%s\n' "$BODY" > "$PF"
    # grep exits 1 on no match: count with pipefail off, so "0 hits" is a result, never an abort.
    set +o pipefail
    n_out="$(grep -rlF -f "$PF" -- "$OUT_DIR" 2>/dev/null | wc -l)"
    n_root="$(find "$ROOT" -xdev \( -path "$ROOT/proc" -o -path "$ROOT/sys" -o -path "$ROOT/dev" \) -prune -o -type f -print0 2>/dev/null \
      | xargs -0 -r grep -lF -f "$PF" -- 2>/dev/null | grep -vxF -- "$ROOT$KEYFILE" | wc -l)"
    n_inst="$(grep -lF -f "$PF" -- "$ROOT$KEYFILE" 2>/dev/null | wc -l)"
    set -o pipefail
    rm -f "$PF"
    {
      echo "== D-12 public host key body: files holding it (counts only; the key is never printed)"
      echo "harness output on the runner (${OUT_DIR}: evidence, inner log, container console): ${n_out}"
      echo "container root filesystem except the one installed copy (logs, /root journal exports, /var/log, every file): ${n_root}"
      echo "the installed copy (${KEYFILE}, by design): ${n_inst}"
    } | tee "$R"
    if [ "$n_out" = 0 ] && [ "$n_root" = 0 ]; then echo "D12 KEY LEAK SCAN: 0 hits" | tee -a "$R"
    else echo "D12 KEY LEAK SCAN: HITS PRESENT" | tee -a "$R"; exit 1; fi
    ;;
  *) echo "usage: d12-hostkey.sh install|leakcheck <workspace> [output dir]"; exit 2 ;;
esac
