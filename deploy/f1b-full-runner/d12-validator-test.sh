#!/usr/bin/env bash
# F1-B full-pass harness — the D-12 validator's fail-closed cases, on SYNTHETIC keys only, into a scratch root.
# No production key is used here: every key below is generated now and is never the pinned one, so the only
# acceptable outcomes are ABSENT and FAIL, with nothing installed.
#
#   d12-validator-test.sh <workspace>
set -uo pipefail
[ "${GITHUB_ACTIONS:-}" = true ] && [ "$(id -u)" = 0 ] || { echo "refusing: only as root on a disposable GitHub-hosted runner"; exit 2; }
WS="${1:?workspace}"
H="$(dirname "$(readlink -f "$0")")"
T="$(mktemp -d)"; chmod 0700 "$T"
ssh-keygen -q -t ed25519 -N '' -C 'synthetic-ed25519 comment' -f "$T/ed"
ssh-keygen -q -t rsa -b 2048 -N '' -C synthetic-rsa -f "$T/rsa"
ssh-keygen -q -t ecdsa -N '' -C synthetic-ecdsa -f "$T/ecdsa"
ED="$(cat "$T/ed.pub")"; ED_BODY="$(awk '{print $2}' "$T/ed.pub")"
bad=0
case_run() { # case_run <label> <expected state prefix> <value>
  local label="$1" want="$2" root="$T/root-$RANDOM" got
  mkdir -p "$root/etc"
  F1B_D12_PUBKEY="$3" bash "$H/d12-hostkey.sh" install "$WS" "$root" >/dev/null 2>&1
  got="$(cat "$root/srv/f1b/d12.state" 2>/dev/null || echo NO-STATE)"
  if [[ "$got" == "$want"* ]] && [ -z "$(find "$root/etc" -type f 2>/dev/null)" ]; then
    echo "PASS  ${label}: ${got}"
  else
    echo "FAIL  ${label}: state '${got}', files under etc: $(find "$root/etc" -type f | wc -l)"; bad=1
  fi
}
case_run "absent"                                   ABSENT ""
case_run "synthetic ed25519 (not the pinned key)"   FAIL   "$ED"
case_run "synthetic ed25519, no comment"            FAIL   "ssh-ed25519 ${ED_BODY}"
case_run "rsa key"                                  FAIL   "$(cat "$T/rsa.pub")"
case_run "ecdsa key"                                FAIL   "$(cat "$T/ecdsa.pub")"
case_run "two lines"                                FAIL   "${ED}"$'\n'"${ED}"
case_run "carriage return"                          FAIL   "${ED}"$'\r'
case_run "truncated body"                           FAIL   "ssh-ed25519 ${ED_BODY:0:60}"
case_run "body with a bad character"                FAIL   "ssh-ed25519 ${ED_BODY:0:67}!"
case_run "fingerprint text instead of a key"        FAIL   "SHA256:$(printf '%043d' 0)"
case_run "private key text"                         FAIL   "$(cat "$T/ed")"
case_run "authorized_keys options prefix"           FAIL   "restrict ${ED}"
rm -rf "$T"
[ "$bad" = 0 ] && echo "D12 VALIDATOR NEGATIVE CASES: 12/12 PASS (nothing installed in any case)" || { echo "D12 VALIDATOR NEGATIVE CASES: FAIL"; exit 1; }
