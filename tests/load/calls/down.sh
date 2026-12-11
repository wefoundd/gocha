#!/usr/bin/env bash
# 1B-10: stop everything up.sh started and remove the temporary env and secrets.
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../../.." && pwd)"
STATE="${LOAD_STATE_DIR:-$HERE/.state}"

# Only what up.sh started: its pids, their children (php -S workers), and this port's server.
for f in api schedule web; do
  if [ -f "$STATE/$f.pid" ]; then
    pid="$(cat "$STATE/$f.pid")"
    pkill -TERM -P "$pid" 2>/dev/null
    kill "$pid" 2>/dev/null
  fi
done
pkill -f "php -S 127.0.0.1:18000" 2>/dev/null
docker rm -f gocha-load-livekit gocha-load-mariadb gocha-load-netem >/dev/null 2>&1
rm -f "$ROOT/app_gocha/.env"
(cd "$ROOT/app_gocha" && rm -f bootstrap/cache/config.php)
rm -f "$STATE/secrets.env" "$STATE/seed.json" "$STATE"/*.pid
echo "stopped; app_gocha/.env and the generated secrets removed"
