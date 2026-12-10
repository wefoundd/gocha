#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
# GOCHA_WEB_SRC_DIR: build another checkout of the app (the staging deploy uses it).
APP_DIR="${GOCHA_WEB_SRC_DIR:-$ROOT/mobile/gocha-app}"
REMOTE_HOST="${GOCHA_DEPLOY_HOST:-212.47.68.106}"
REMOTE_USER="${GOCHA_DEPLOY_USER:-root}"
REMOTE_PATH="${GOCHA_WEB_APP_PATH:-/var/www/html/gocha/public}"
SSH_KEY="${GOCHA_SSH_KEY:-}"

if [[ -z "$SSH_KEY" ]]; then
  echo "Set GOCHA_SSH_KEY to the Contabo private key path" >&2
  exit 1
fi

SSH_OPTS=(-i "$SSH_KEY" -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new)

APP_HOST="${GOCHA_APP_HOSTNAME:-app.gocha.ai}"
echo "Building web app for https://${APP_HOST}/ ..."
(
  cd "$APP_DIR"
  VITE_BASE_PATH=/ npm run build:web
)

echo "Publishing static shell to $REMOTE_USER@$REMOTE_HOST:$REMOTE_PATH"
rsync -az -e "ssh -i ${SSH_KEY} -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new" \
  --exclude 'index.php' \
  --exclude '.htaccess' \
  --exclude 'favicon.ico' \
  "$APP_DIR/web/dist/" "$REMOTE_USER@$REMOTE_HOST:$REMOTE_PATH/"

echo "Live: https://${APP_HOST}/"
