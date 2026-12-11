#!/usr/bin/env bash
# 1B-10: a tc/netem sidecar in the LiveKit container's network namespace. clients.mjs --via one shapes one
# client's flows by port (both directions); --via netem
# then shapes the SFU's egress (server -> every client). down.sh removes it.
set -euo pipefail
docker rm -f gocha-load-netem >/dev/null 2>&1 || true
docker run -d --name gocha-load-netem --network container:gocha-load-livekit --cap-add NET_ADMIN \
  alpine:3.20 sh -c 'apk add --no-cache iproute2 tcpdump >/dev/null && touch /ready && sleep infinity' >/dev/null
for _ in $(seq 1 60); do
  docker exec gocha-load-netem test -f /ready 2>/dev/null && break; sleep 1
done
docker exec gocha-load-netem tc qdisc show dev eth0
