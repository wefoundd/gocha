#!/usr/bin/env bash
# 1B-10: SFU capacity without browsers. LiveKit's own load tester (simulated publishers and
# subscribers, no decoding, no app) in the LiveKit container's network namespace.
#   ./sfu-only.sh <video-publishers> <audio-publishers> <subscribers> [layout] [duration]
# Separates "the local SFU is the limit" from "one laptop running every browser is the limit".
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
STATE="${LOAD_STATE_DIR:-$HERE/.state}"
source "$STATE/secrets.env"
ENVF="$(mktemp)"
trap 'rm -f "$ENVF"' EXIT
printf 'LIVEKIT_URL=ws://127.0.0.1:17880\nLIVEKIT_API_KEY=%s\nLIVEKIT_API_SECRET=%s\n' "$LK_KEY" "$LK_SECRET" > "$ENVF"
docker run --rm --network container:gocha-load-livekit --env-file "$ENVF" livekit/livekit-cli:latest \
  perf load-test --legacy-auth --video-publishers "$1" --audio-publishers "$2" --subscribers "$3" \
  --layout "${4:-speaker}" --duration "${5:-30s}" --num-per-second 10 &
PID=$!
sleep 40
echo "SFU: $(docker stats --no-stream --format '{{.CPUPerc}} {{.MemUsage}}' gocha-load-livekit)"
wait $PID
