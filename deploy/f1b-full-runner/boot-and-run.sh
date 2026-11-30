#!/usr/bin/env bash
# F1-B full-pass harness — boot the synthetic host as a systemd-nspawn container with --private-network (its own
# network namespace with loopback only) and run the full pass inside it.
#
#   boot-and-run.sh <workspace> <output dir>
#
# The container gets the production hostname (UTS namespace of the container only). The runner's own hostname,
# DNS and network are never changed. Bind mounts: the harness scripts read-only at /f1b/harness, the evidence
# directory read-write at /f1b/out. Nothing else of the runner is visible inside.
set -uo pipefail
[ "${GITHUB_ACTIONS:-}" = true ] && [ "$(id -u)" = 0 ] || { echo "refusing: only as root on a disposable GitHub-hosted runner"; exit 2; }
WS="${1:?workspace}"
OUT="${2:?output dir}"
TESTED="${F1B_TESTED_SHA:-6cf14788bee24d4c3304ce2977071518f1253a20}"
ROOT=/var/lib/machines/f1b
HARN="$WS/deploy/f1b-full-runner"
M=f1b
AUTHF="$(mktemp)"
git -c safe.directory='*' -C "$WS" show "${TESTED}:deploy/production-host.conf" > "$AUTHF"
PROD_HOST="$(grep -E '^DMS_PRODUCTION_HOSTNAME=' "$AUTHF" | tail -n 1 | cut -d= -f2- | sed 's/^"//; s/"$//')"
rm -f "$AUTHF"

rm -rf "$OUT"
mkdir -p "$OUT/evidence"
echo "== runner identity (unchanged by this harness): hostname=$(hostname)"
modprobe dummy 2>/dev/null || echo "NOTE: modprobe dummy failed (the container reports it)"
modprobe nf_tables 2>/dev/null || true

echo "== boot ${M} (systemd-nspawn --boot --private-network)"
systemd-run --unit=f1b-machine --slice=machine.slice -p Type=notify -p KillMode=mixed -p Delegate=yes \
  -p TasksMax=16384 -p "StandardOutput=file:${OUT}/nspawn-console.log" -p StandardError=inherit -- \
  systemd-nspawn --quiet --keep-unit --boot --notify-ready=yes --console=read-only --machine="$M" \
    --directory="$ROOT" --private-network --hostname="$PROD_HOST" --resolv-conf=off --link-journal=no \
    --bind-ro="${HARN}:/f1b/harness" --bind="${OUT}:/f1b/out" \
  || { echo "BOOT FAILED"; systemctl status f1b-machine --no-pager | tail -n 30; tail -n 80 "$OUT/nspawn-console.log"; exit 1; }

for _ in $(seq 1 90); do
  state="$(systemctl -M "$M" is-system-running 2>/dev/null || true)"
  case "$state" in running|degraded) break ;; esac
  sleep 2
done
echo "container state: ${state:-unknown}"
systemctl -M "$M" --failed --no-pager 2>/dev/null | head -n 20 || true

LEADER="$(machinectl show "$M" -p Leader --value 2>/dev/null || true)"
{
  echo "== outside view of the container's network namespace $(date -u +%FT%TZ)"
  echo "container leader pid: ${LEADER}"
  echo "runner netns:    $(readlink /proc/self/ns/net)"
  echo "container netns: $(readlink "/proc/${LEADER}/ns/net" 2>/dev/null)"
  echo "-- links inside the container namespace (seen from the runner):"
  nsenter -t "$LEADER" -n ip -br link 2>&1
  echo "-- routes inside the container namespace (all tables, seen from the runner):"
  nsenter -t "$LEADER" -n ip -4 route show table all 2>&1
  nsenter -t "$LEADER" -n ip -6 route show table all 2>&1
  echo "-- no veth / no bridge on the runner for this machine:"
  ip -br link | grep -E 've-|vb-' || echo "(none)"
} | tee "$OUT/evidence/isolation-outside-before.txt"

echo "== run the full pass inside ${M} (output: ${OUT}/inner.log)"
: > "$OUT/inner.log"
tail -n +1 -F "$OUT/inner.log" &
TAIL=$!
rc=0
if systemd-run -M "$M" --wait --quiet --collect --unit=f1b-inner --service-type=exec \
     -p TimeoutStartSec=infinity -p "StandardOutput=append:/f1b/out/inner.log" -p StandardError=inherit \
     -- /bin/bash /f1b/harness/inner.sh; then
  rc=0
else
  rc=$?
fi
sleep 2
kill "$TAIL" 2>/dev/null || true
echo "inner exit (systemd-run): ${rc}; inner.rc: $(cat "$OUT/inner.rc" 2>/dev/null || echo missing)"

{
  echo "== outside view after the run $(date -u +%FT%TZ)"
  echo "container netns: $(readlink "/proc/${LEADER}/ns/net" 2>/dev/null)"
  nsenter -t "$LEADER" -n ip -br link 2>&1
  nsenter -t "$LEADER" -n ip -br addr 2>&1
  nsenter -t "$LEADER" -n ip -4 route show table all 2>&1
  nsenter -t "$LEADER" -n ip -6 route show table all 2>&1
} | tee "$OUT/evidence/isolation-outside-after.txt"

machinectl poweroff "$M" 2>/dev/null || true
for _ in $(seq 1 30); do machinectl show "$M" >/dev/null 2>&1 || break; sleep 2; done
systemctl stop f1b-machine 2>/dev/null || true
[ -f "$OUT/inner.rc" ] && [ "$(cat "$OUT/inner.rc")" = 0 ] && [ "$rc" = 0 ] && exit 0
exit 1
