#!/usr/bin/env bash
# F1-B full-pass harness — host-side defence in depth on the DISPOSABLE GitHub-hosted runner.
#
#   host-guard.sh install <workspace>   drop + count every packet to the production address and the frozen legacy
#                                        address (output, forward, prerouting), before anything else runs
#   host-guard.sh report  <workspace>   print the table with its counters
#
# The addresses are read at run time from deploy/production-host.conf of the TESTED commit (public values the
# repository already holds); this file names none. Refuses anywhere but as root on a GitHub-hosted runner.
set -euo pipefail
[ "${GITHUB_ACTIONS:-}" = true ] && [ "$(id -u)" = 0 ] || { echo "refusing: only as root on a disposable GitHub-hosted runner"; exit 2; }
action="${1:?install|report}"
WS="${2:?workspace}"
TESTED="${F1B_TESTED_SHA:-6cf14788bee24d4c3304ce2977071518f1253a20}"
AUTHF="$(mktemp)"
git -c safe.directory='*' -C "$WS" show "${TESTED}:deploy/production-host.conf" > "$AUTHF"
av() { grep -E "^$1=" "$AUTHF" | tail -n 1 | cut -d= -f2- | sed 's/^"//; s/"$//'; }
PROD_ADDR="$(av DMS_PRODUCTION_ADDRESS)"
LEGACY_ADDRS="$(av DMS_FROZEN_LEGACY_ADDRESSES)"
rm -f "$AUTHF"
[[ "$PROD_ADDR" =~ ^[0-9.]+$ ]] || { echo "no production address in the authority"; exit 3; }
elements="$PROD_ADDR"
for a in $LEGACY_ADDRS; do [[ "$a" =~ ^[0-9.]+$ ]] && elements="${elements}, ${a}"; done

case "$action" in
  install)
    command -v nft >/dev/null 2>&1 || { DEBIAN_FRONTEND=noninteractive apt-get -qq update && apt-get -qq install -y nftables >/dev/null; }
    nft -f - <<EOF
table inet f1b_guard {
  set blocked {
    type ipv4_addr
    elements = { ${elements} }
  }
  chain c_out {
    type filter hook output priority -200; policy accept;
    ip daddr @blocked counter drop comment "runner -> production/legacy"
  }
  chain c_fwd {
    type filter hook forward priority -200; policy accept;
    ip daddr @blocked counter drop comment "forwarded -> production/legacy"
  }
  chain c_pre {
    type filter hook prerouting priority -200; policy accept;
    ip daddr @blocked counter drop comment "any interface -> production/legacy"
  }
  chain c_control {
    type filter hook output priority -210; policy accept;
    ip daddr 192.0.2.10 counter drop comment "positive control: RFC 5737 documentation address"
  }
}
EOF
    echo "== host guard installed $(date -u +%FT%TZ) (blocked set: the production address and the frozen legacy address)"
    nft list table inet f1b_guard
    # Positive control of the mechanism on a documentation address (RFC 5737, never routed): the drop rule really
    # drops and counts on this runner. The production address itself is never contacted to "test" the guard.
    if timeout 5 bash -c 'exec 3<>/dev/tcp/192.0.2.10/443' 2>/dev/null; then
      echo "HOST GUARD: FAIL — the control connection was NOT dropped"; exit 1
    fi
    echo "== after the positive control (expected: the c_control chain counted the dropped SYN(s))"
    nft list chain inet f1b_guard c_control
    ;;
  report)
    echo "== host guard counters $(date -u +%FT%TZ)"
    nft list table inet f1b_guard
    ;;
  *) echo "usage: host-guard.sh install|report <workspace>"; exit 2 ;;
esac
