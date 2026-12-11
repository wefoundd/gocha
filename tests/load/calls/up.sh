#!/usr/bin/env bash
# 1B-10: start everything the call load test needs, locally only.
#   - LiveKit server in Docker, with a key pair generated here (never committed)
#   - MariaDB 10.11 in Docker
#   - the Laravel API with calls on (env only in app_gocha/.env, removed by down.sh)
#   - the scheduler (calls sweep: ring timeout, reconnect grace)
#   - a static server for the real web build (mobile/gocha-app/web/dist) that proxies /api
# Needs: Docker, PHP 8.3 with pdo_mysql, app_gocha/vendor, a web build (npm run build:web).
# Ports are not the usual ones, so this can run next to a normal dev setup.
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../../.." && pwd)"
API_DIR="$ROOT/app_gocha"
STATE="${LOAD_STATE_DIR:-$HERE/.state}"
mkdir -p "$STATE"

LK_PORT=17880 LK_TCP=17881 LK_UDP=17882
DB_PORT=13306 API_PORT=18000 WEB_PORT=15173
LK_IMAGE="${LK_IMAGE:-livekit/livekit-server:latest}"

if [ -f "$API_DIR/.env" ]; then
  echo "app_gocha/.env already exists; refusing to overwrite it. Move it away first." >&2
  exit 1
fi
[ -f "$ROOT/mobile/gocha-app/web/dist/index.html" ] || { echo "No web build: run npm run build:web in mobile/gocha-app" >&2; exit 1; }

# Secrets are made here and live only in $STATE (gitignored) and the temporary .env.
LK_KEY="load-$(openssl rand -hex 4)"
LK_SECRET="$(openssl rand -hex 24)"      # 48 characters (HS256 needs 32+)
DB_PASS="$(openssl rand -hex 12)"
umask 077
cat > "$STATE/secrets.env" <<EOF
LK_KEY=$LK_KEY
LK_SECRET=$LK_SECRET
DB_PASS=$DB_PASS
EOF

LK_CONFIG="port: $LK_PORT
rtc:
  tcp_port: $LK_TCP
  udp_port: $LK_UDP
  use_external_ip: false
keys:
  $LK_KEY: $LK_SECRET
webhook:
  api_key: $LK_KEY
  urls:
    - http://host.docker.internal:$API_PORT/api/calls/webhook/livekit
logging:
  level: info"

docker rm -f gocha-load-livekit gocha-load-mariadb >/dev/null 2>&1 || true
# Same port numbers inside and out: the ICE candidates name the container's port.
# Media address: by default the container's own IP, which OrbStack routes to directly from macOS.
# LK_NODE_IP=127.0.0.1 sends media through the published (forwarded) UDP port instead; that path lost
# most packets above about 8 participants here, so the results in calls-load.md use the default.
NODE_IP_ARGS=()
[ -n "${LK_NODE_IP:-}" ] && NODE_IP_ARGS=(--node-ip "$LK_NODE_IP")
docker run -d --name gocha-load-livekit --cap-add NET_ADMIN \
  -p $LK_PORT:$LK_PORT -p $LK_TCP:$LK_TCP -p $LK_UDP:$LK_UDP/udp \
  -e LIVEKIT_CONFIG="$LK_CONFIG" "$LK_IMAGE" --bind 0.0.0.0 "${NODE_IP_ARGS[@]}" >/dev/null
docker run -d --name gocha-load-mariadb -e MARIADB_ROOT_PASSWORD="$DB_PASS" \
  -e MARIADB_DATABASE=gocha_load -p 127.0.0.1:$DB_PORT:3306 mariadb:10.11 \
  --max-connections=500 >/dev/null

echo -n "waiting for MariaDB"
for _ in $(seq 1 60); do
  if docker exec gocha-load-mariadb mariadb -uroot -p"$DB_PASS" -e 'select 1' >/dev/null 2>&1; then break; fi
  echo -n .; sleep 1
done
echo

sed -e "s/^APP_ENV=.*/APP_ENV=local/" -e "s/^APP_DEBUG=.*/APP_DEBUG=false/" \
  -e "s#^APP_URL=.*#APP_URL=http://127.0.0.1:$WEB_PORT#" \
  -e "s/^DB_HOST=.*/DB_HOST=127.0.0.1/" -e "s/^DB_PORT=.*/DB_PORT=$DB_PORT/" \
  -e "s/^DB_DATABASE=.*/DB_DATABASE=gocha_load/" -e "s/^DB_PASSWORD=.*/DB_PASSWORD=$DB_PASS/" \
  "$API_DIR/.env.example" > "$API_DIR/.env"
cat >> "$API_DIR/.env" <<EOF
LOG_LEVEL=warning
SANCTUM_STATEFUL_DOMAINS=127.0.0.1:$WEB_PORT,localhost:$WEB_PORT
GOCHA_CALLS_ENABLED=true
GOCHA_CALLS_PROVIDER=livekit
LIVEKIT_URL=ws://127.0.0.1:$LK_PORT
LIVEKIT_API_KEY=$LK_KEY
LIVEKIT_API_SECRET=$LK_SECRET
EOF
(cd "$API_DIR" && php artisan key:generate --force -q && php artisan config:clear -q)
# The server answers docker exec before it takes TCP connections from the host.
for _ in $(seq 1 30); do
  (cd "$API_DIR" && php artisan migrate --force -q) && break
  sleep 2
done

# php -S with workers: the request concurrency of this local server, not of php-fpm in production.
# Run from public/, as artisan serve does (the router script resolves files from the cwd).
(cd "$API_DIR/public" && PHP_CLI_SERVER_WORKERS="${API_WORKERS:-12}" nohup php -S 127.0.0.1:$API_PORT \
  ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php > "$STATE/api.log" 2>&1 & echo $! > "$STATE/api.pid")
(cd "$API_DIR" && nohup php artisan schedule:work > "$STATE/schedule.log" 2>&1 & echo $! > "$STATE/schedule.pid")
(nohup node "$HERE/webserve.mjs" "$ROOT/mobile/gocha-app/web/dist" $WEB_PORT $API_PORT > "$STATE/web.log" 2>&1 & echo $! > "$STATE/web.pid")

for _ in $(seq 1 30); do
  curl -sf "http://127.0.0.1:$API_PORT/api/health" >/dev/null && break; sleep 1
done
curl -sf "http://127.0.0.1:$WEB_PORT/api/meta" | grep -o '"calls":{[^}]*}' || { echo "API not up" >&2; exit 1; }
echo "LiveKit $(docker exec gocha-load-livekit /livekit-server --version 2>/dev/null || echo '?') on ws://127.0.0.1:$LK_PORT"
echo "web http://127.0.0.1:$WEB_PORT  api :$API_PORT  db :$DB_PORT  state $STATE"
