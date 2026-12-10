#!/usr/bin/env bash
# Post-deploy smoke check for the websocket path (README "Smoke checks").
#
#   scripts/smoke-realtime.sh <REVERB_APP_KEY> [host]        host defaults to app.gocha.ai
#
# Passes when wss://<host>/ws/app/<key> answers with the Pusher "connection_established" frame
# and Reverb's publish API (/ws/apps/*) is not reachable. The key is public (the apps ship it).
set -euo pipefail

KEY="${1:-}"
HOST="${2:-app.gocha.ai}"
# GOCHA_SMOKE_CURL_OPTS: extra curl options, for example "-k --resolve host:443:127.0.0.1" on the server.
read -r -a EXTRA <<<"${GOCHA_SMOKE_CURL_OPTS:-}"

if [[ -z "$KEY" ]]; then
  echo "usage: $0 <REVERB_APP_KEY> [host]" >&2
  exit 2
fi

FAILED=0

# The server keeps the socket open, so curl ends on --max-time. Only the first frame matters.
FRAME="$(curl -s --http1.1 --max-time 5 -o - ${EXTRA[@]+"${EXTRA[@]}"} \
  -H 'Connection: Upgrade' -H 'Upgrade: websocket' -H 'Sec-WebSocket-Version: 13' \
  -H 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==' -H "Origin: https://$HOST" \
  "https://$HOST/ws/app/$KEY" | tr -d '\0' || true)"
if grep -aq 'pusher:connection_established' <<<"$FRAME"; then
  echo "websocket=ok wss://$HOST/ws/app/<key> sent pusher:connection_established"
else
  echo "websocket=FAIL no pusher:connection_established from wss://$HOST/ws/app/<key>" >&2
  FAILED=1
fi

for path in "/ws/apps/x/events" "/ws/" "/ws"; do
  CODE="$(curl -s --max-time 10 -o /dev/null -w '%{http_code}' ${EXTRA[@]+"${EXTRA[@]}"} -X POST "https://$HOST$path" || true)"
  if [[ "$CODE" == "404" ]]; then
    echo "private_path=ok $path -> 404"
  else
    echo "private_path=FAIL $path -> $CODE (expected 404)" >&2
    FAILED=1
  fi
done

exit "$FAILED"
