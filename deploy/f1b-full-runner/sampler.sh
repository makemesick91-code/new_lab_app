#!/usr/bin/env bash
# F1-B full-pass harness — mode sampler for bootstrap/cache (inside the container, as root, read-only).
#
#   sampler.sh <log file> <app dir>
#
# Records every state of the cache directory and of bootstrap/cache/config.php the harness can observe while a
# deploy or rollback runs: an inotify stream (create, moved_to, attrib, close_write, delete; each event followed by
# a stat of the directory and of the named file) and a 20 ms stat poll that logs every change. Only metadata is
# read (stat); no file content is ever opened. SIGTERM (to this process only) ends it cleanly: the poll loop
# finishes its current sample, inotifywait is stopped and the reader drains, so no half-made sample is written.
set -u
LOG="${1:?log}"
APP="${2:?app dir}"
D="$APP/bootstrap/cache"
STOP=0
trap 'STOP=1' TERM INT
st() { stat -c '%a:%U:%G:%i' -- "$1" 2>/dev/null || echo absent; }
exec 3< <(exec inotifywait -m -q -e create,moved_to,attrib,close_write,delete --format '%e %f' "$D" 2>/dev/null)
INO=$!
(
  trap '' TERM INT
  while read -r ev f <&3; do
    printf 'I %s %s %s D=%s F=%s\n' "$(date +%s.%N)" "$ev" "$f" "$(st "$D")" "$(st "$D/$f")"
  done
) >> "$LOG" &
RD=$!
exec 3<&-
last=""
while [ "$STOP" = 0 ]; do
  cur="D=$(st "$D") F=$(st "$D/config.php")"
  if [ "$cur" != "$last" ]; then
    printf 'P %s %s\n' "$(date +%s.%N)" "$cur" >> "$LOG"
    last="$cur"
  fi
  sleep 0.02
done
kill "$INO" 2>/dev/null
wait "$RD" 2>/dev/null
exit 0
