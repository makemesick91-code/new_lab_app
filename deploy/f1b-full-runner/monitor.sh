#!/usr/bin/env bash
# F1-B full-pass harness — isolation monitor (inside the container, as root, read-only).
#
#   monitor.sh <log file> <seconds between samples>
#
# Every sample records the default routes (IPv4 and IPv6), the main routing tables, the interfaces with an address
# and the inner nftables counter, so the evidence shows the namespace never gained a way out at any point of any
# run, the failure paths included. Stopped with SIGTERM.
set -u
LOG="${1:?log}"
EVERY="${2:-10}"
trap 'exit 0' TERM INT
while :; do
  {
    echo "== sample $(date -u +%FT%TZ)"
    echo "default4: $(ip -4 route show default 2>&1 | tr '\n' ' ')"
    echo "default6: $(ip -6 route show default 2>&1 | tr '\n' ' ')"
    echo "main4: $(ip -4 route show table main 2>&1 | tr '\n' ';')"
    echo "main6: $(ip -6 route show table main 2>&1 | tr '\n' ';')"
    echo "addrs: $(ip -br addr 2>&1 | tr '\n' ';')"
    echo "nft-egress-drop: $(nft list chain inet f1b_inner out 2>/dev/null | grep -o 'counter packets [0-9]* bytes [0-9]*' | tr '\n' ' ')"
  } >> "$LOG"
  sleep "$EVERY"
done
