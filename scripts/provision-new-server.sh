#!/usr/bin/env bash
# Prepare a fresh Ubuntu 24.04 server (e.g. a DigitalOcean Droplet) to run Gocha,
# so the normal deploy (scripts/deploy-to-contabo.sh) can then target it.
#
# Runs from your machine over SSH as root. Safe to re-run: every step checks first.
# Full runbook: docs/ops/new-server.md
#
#   GOCHA_NEW_HOST=1.2.3.4 GOCHA_SSH_KEY=~/.ssh/key ./scripts/provision-new-server.sh base
#   ... restore-db /path/dump.sql[.gz]     # optional: load an old database
#   ... restore-files /path/storage.tar.gz # optional: load old uploaded files
#   ... tls                                # after DNS points app.gocha.ai here
#   ... check                              # what is installed / running
#
# Never prints secrets. The database password is generated on the server and
# only written to the server's .env and /root/.my.cnf (mode 600).
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
HOST="${GOCHA_NEW_HOST:-}"
USER_NAME="${GOCHA_DEPLOY_USER:-root}"
SSH_KEY="${GOCHA_SSH_KEY:-}"
REMOTE_PATH="${GOCHA_DEPLOY_PATH:-/var/www/html/gocha}"
APP_HOST="${GOCHA_APP_HOSTNAME:-app.gocha.ai}"
CERTBOT_EMAIL="${GOCHA_CERTBOT_EMAIL:-}"
CMD="${1:-}"

usage() {
  sed -n '2,15p' "$0" | sed 's/^# \{0,1\}//'
  exit 1
}

[[ -n "$CMD" ]] || usage
if [[ -z "$HOST" || -z "$SSH_KEY" ]]; then
  echo "Set GOCHA_NEW_HOST (the new server IP) and GOCHA_SSH_KEY (private key path)." >&2
  exit 1
fi
if [[ "$HOST" == "212.47.68.106" ]]; then
  echo "GOCHA_NEW_HOST is the old Contabo server. This script is for a fresh server only." >&2
  exit 1
fi

SSH_OPTS=(-i "$SSH_KEY" -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new)
TARGET="$USER_NAME@$HOST"
remote() { ssh "${SSH_OPTS[@]}" "$TARGET" "$@"; }
upload() { scp -q "${SSH_OPTS[@]}" "$1" "$TARGET:$2"; }

cmd_base() {
  echo "==> Uploading config files"
  upload "$ROOT/app_gocha/.env.example" /tmp/gocha.env.example
  upload "$ROOT/deploy/nginx/app.gocha.ai.http.conf" /tmp/gocha-app.http.conf

  echo "==> Provisioning $TARGET (packages, firewall, MariaDB, nginx, .env, backups)"
  remote bash -s "$REMOTE_PATH" "$APP_HOST" <<'REMOTE'
set -euo pipefail
REMOTE_PATH="$1"
APP_HOST="$2"
export DEBIAN_FRONTEND=noninteractive

. /etc/os-release
if [[ "${VERSION_ID:-}" != "24.04" ]]; then
  echo "warning: tested on Ubuntu 24.04, this is ${PRETTY_NAME:-unknown}" >&2
fi

# --- swap (helps composer and builds on small droplets) ---
if ! swapon --show | grep -q .; then
  fallocate -l 2G /swapfile && chmod 600 /swapfile && mkswap /swapfile >/dev/null && swapon /swapfile
  grep -q '^/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
  echo "swap=created"
fi

# --- packages: Ubuntu 24.04 ships PHP 8.3 and MariaDB 10.11 (same as CI) ---
apt-get update -q
apt-get install -y -q \
  nginx mariadb-server certbot python3-certbot-nginx \
  php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-xml php8.3-curl \
  php8.3-zip php8.3-bcmath php8.3-intl php8.3-gd \
  composer unzip rsync python3 ufw fail2ban unattended-upgrades >/dev/null
echo "packages=ok php=$(php -r 'echo PHP_VERSION;') mariadb=$(mariadb --version | awk '{print $5}' | tr -d ',')"

# --- PHP upload limits (nginx allows 100M) ---
for ini in /etc/php/8.3/fpm/php.ini /etc/php/8.3/cli/php.ini; do
  sed -i -E 's/^upload_max_filesize = .*/upload_max_filesize = 100M/; s/^post_max_size = .*/post_max_size = 105M/' "$ini"
done
systemctl enable --now php8.3-fpm >/dev/null
systemctl restart php8.3-fpm

# --- firewall: SSH, HTTP, HTTPS only ---
ufw allow OpenSSH >/dev/null
ufw allow 'Nginx Full' >/dev/null
ufw --force enable >/dev/null
systemctl enable --now fail2ban >/dev/null
echo "firewall=ok"

# --- MariaDB: local only, database + user with a generated password ---
systemctl enable --now mariadb >/dev/null
if [[ ! -f /root/.my.cnf ]]; then
  DB_PASS="$(openssl rand -hex 24)"
  mariadb <<SQL
CREATE DATABASE IF NOT EXISTS gocha CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'gocha'@'localhost' IDENTIFIED BY '${DB_PASS}';
ALTER USER 'gocha'@'localhost' IDENTIFIED BY '${DB_PASS}';
GRANT ALL PRIVILEGES ON gocha.* TO 'gocha'@'localhost';
DELETE FROM mysql.global_priv WHERE User='';
DROP DATABASE IF EXISTS test;
FLUSH PRIVILEGES;
SQL
  umask 077
  printf '[client]\nuser=gocha\npassword=%s\ndatabase=gocha\n' "$DB_PASS" > /root/.my.cnf
  echo "database=created"
else
  DB_PASS="$(awk -F= '/^password=/{print $2}' /root/.my.cnf)"
  echo "database=present"
fi

# --- app folder and production .env (deploy keeps an existing .env) ---
mkdir -p "$REMOTE_PATH/public"
if [[ ! -f "$REMOTE_PATH/.env" ]]; then
  ENV_PATH="$REMOTE_PATH/.env" DB_PASS="$DB_PASS" APP_HOST="$APP_HOST" python3 - <<'PY'
import os
from pathlib import Path
src = Path("/tmp/gocha.env.example").read_text().splitlines()
host = os.environ["APP_HOST"]
updates = {
    "APP_ENV": "production",
    "APP_DEBUG": "false",
    "APP_URL": f"https://{host}",
    "LOG_LEVEL": "warning",
    "DB_CONNECTION": "mysql",
    "DB_HOST": "127.0.0.1",
    "DB_PORT": "3306",
    "DB_DATABASE": "gocha",
    "DB_USERNAME": "gocha",
    "DB_PASSWORD": os.environ["DB_PASS"],
}
out, seen = [], set()
for line in src:
    key = line.split("=", 1)[0] if "=" in line and not line.startswith("#") else ""
    if key in updates:
        out.append(f"{key}={updates[key]}")
        seen.add(key)
    else:
        out.append(line)
out += [f"{k}={v}" for k, v in updates.items() if k not in seen]
p = Path(os.environ["ENV_PATH"])
p.write_text("\n".join(out) + "\n")
p.chmod(0o640)
PY
  chown root:www-data "$REMOTE_PATH/.env"
  echo "env=created (production, debug off)"
else
  echo "env=present (left as is)"
fi
rm -f /tmp/gocha.env.example

# --- nginx: app.gocha.ai over HTTP until `tls` runs ---
if [[ ! -f /etc/letsencrypt/live/$APP_HOST/fullchain.pem ]]; then
  install -m 644 /tmp/gocha-app.http.conf /etc/nginx/sites-available/app.gocha.ai
fi
rm -f /tmp/gocha-app.http.conf
ln -sf /etc/nginx/sites-available/app.gocha.ai /etc/nginx/sites-enabled/app.gocha.ai
rm -f /etc/nginx/sites-enabled/default
nginx -t 2>&1 | tail -1
systemctl enable --now nginx >/dev/null
systemctl reload nginx

# --- nightly database backup, 14 days kept on the server ---
install -d -m 700 /var/backups/gocha
cat > /etc/cron.d/gocha-db-backup <<'CRON'
# Nightly Gocha database dump; keep 14 days. Off-server copies: droplet backups.
30 2 * * * root mariadb-dump --defaults-file=/root/.my.cnf --single-transaction --quick --routines gocha | gzip > /var/backups/gocha/gocha-$(date +\%F).sql.gz && find /var/backups/gocha -name 'gocha-*.sql.gz' -mtime +14 -delete
CRON
chmod 644 /etc/cron.d/gocha-db-backup
echo "backups=nightly 02:30 -> /var/backups/gocha"

echo "base=done"
REMOTE

  cat <<NEXT

Server is ready for the app. Next:
  1. Deploy the code (this also builds and publishes the web app):
       GOCHA_DEPLOY_HOST=$HOST GOCHA_SSH_KEY=$SSH_KEY ./scripts/deploy-to-contabo.sh
  2. Optional: restore-db / restore-files (before going live).
  3. Point the DNS A record for $APP_HOST to $HOST, then run: $0 tls
NEXT
}

cmd_restore_db() {
  local file="${2:-}"
  [[ -f "$file" ]] || { echo "Usage: $0 restore-db /path/dump.sql[.gz]" >&2; exit 1; }
  echo "==> Uploading database dump"
  local remote_file="/root/gocha-restore-$(date +%s).${file##*.}"
  upload "$file" "$remote_file"
  remote bash -s "$remote_file" "$REMOTE_PATH" <<'REMOTE'
set -euo pipefail
F="$1"; REMOTE_PATH="$2"
TABLES="$(mariadb --defaults-file=/root/.my.cnf -N -e 'SHOW TABLES' | wc -l)"
if [[ "$TABLES" -gt 0 ]]; then
  SNAP="/var/backups/gocha/before-restore-$(date +%F-%H%M).sql.gz"
  mariadb-dump --defaults-file=/root/.my.cnf --single-transaction gocha | gzip > "$SNAP"
  echo "existing_db_saved=$SNAP"
  mariadb --defaults-file=/root/.my.cnf -e 'DROP DATABASE gocha; CREATE DATABASE gocha CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'
fi
case "$F" in
  *.gz) gunzip -c "$F" | mariadb --defaults-file=/root/.my.cnf gocha ;;
  *)    mariadb --defaults-file=/root/.my.cnf gocha < "$F" ;;
esac
rm -f "$F"
echo "tables=$(mariadb --defaults-file=/root/.my.cnf -N -e 'SHOW TABLES' | wc -l)"
if [[ -f "$REMOTE_PATH/artisan" ]]; then
  cd "$REMOTE_PATH"
  php artisan migrate --force
  php artisan config:cache >/dev/null
fi
echo "restore_db=done"
REMOTE
}

cmd_restore_files() {
  local file="${2:-}"
  [[ -f "$file" ]] || { echo "Usage: $0 restore-files /path/storage-app.tar.gz (contents of storage/app)" >&2; exit 1; }
  echo "==> Uploading files archive"
  upload "$file" /root/gocha-files.tar.gz
  remote bash -s "$REMOTE_PATH" <<'REMOTE'
set -euo pipefail
REMOTE_PATH="$1"
mkdir -p "$REMOTE_PATH/storage/app"
tar -xzf /root/gocha-files.tar.gz -C "$REMOTE_PATH/storage/app"
rm -f /root/gocha-files.tar.gz
chown -R www-data:www-data "$REMOTE_PATH/storage"
[[ -f "$REMOTE_PATH/artisan" ]] && (cd "$REMOTE_PATH" && php artisan storage:link >/dev/null 2>&1 || true)
echo "files=$(find "$REMOTE_PATH/storage/app" -type f | wc -l)"
echo "restore_files=done"
REMOTE
}

cmd_tls() {
  local resolved
  resolved="$(dig +short "$APP_HOST" A | tail -1 || true)"
  if [[ "$resolved" != "$HOST" ]]; then
    echo "$APP_HOST resolves to '${resolved:-nothing}', not $HOST. Update DNS first, wait, then retry." >&2
    exit 1
  fi
  [[ -n "$CERTBOT_EMAIL" ]] || CERTBOT_EMAIL="admin@${APP_HOST#app.}"
  echo "==> Requesting a Let's Encrypt certificate for $APP_HOST"
  remote bash -s "$APP_HOST" "$CERTBOT_EMAIL" <<'REMOTE'
set -euo pipefail
APP_HOST="$1"; EMAIL="$2"
if [[ ! -f "/etc/letsencrypt/live/$APP_HOST/fullchain.pem" ]]; then
  certbot --nginx -d "$APP_HOST" --non-interactive --agree-tos -m "$EMAIL" --redirect
fi
nginx -t 2>&1 | tail -1
systemctl reload nginx
systemctl list-timers certbot.timer --no-pager | grep -q certbot && echo "renewal=scheduled"
echo "tls=done"
REMOTE
  echo "Check: curl -s https://$APP_HOST/api/health"
}

cmd_check() {
  remote bash -s "$REMOTE_PATH" "$APP_HOST" <<'REMOTE'
set -uo pipefail
REMOTE_PATH="$1"; APP_HOST="$2"
for s in nginx php8.3-fpm mariadb fail2ban; do echo "$s=$(systemctl is-active $s)"; done
echo "php=$(php -r 'echo PHP_VERSION;' 2>/dev/null)"
echo "mariadb=$(mariadb --defaults-file=/root/.my.cnf -N -e 'SELECT VERSION()' 2>/dev/null)"
echo "tables=$(mariadb --defaults-file=/root/.my.cnf -N -e 'SHOW TABLES' 2>/dev/null | wc -l)"
echo "app_code=$([[ -f $REMOTE_PATH/artisan ]] && echo yes || echo no)"
echo "web_shell=$([[ -f $REMOTE_PATH/public/index.html ]] && echo yes || echo no)"
echo "env_production=$(grep -q '^APP_ENV=production' $REMOTE_PATH/.env 2>/dev/null && echo yes || echo no)"
echo "env_debug_off=$(grep -q '^APP_DEBUG=false' $REMOTE_PATH/.env 2>/dev/null && echo yes || echo no)"
echo "tls_cert=$([[ -f /etc/letsencrypt/live/$APP_HOST/fullchain.pem ]] && echo yes || echo no)"
echo "scheduler_cron=$(crontab -l 2>/dev/null | grep -q 'schedule:run' && echo yes || echo no)"
echo "db_backup_cron=$([[ -f /etc/cron.d/gocha-db-backup ]] && echo yes || echo no)"
echo "health_local=$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $APP_HOST" http://127.0.0.1/api/health)"
REMOTE
}

case "$CMD" in
  base) cmd_base ;;
  restore-db) cmd_restore_db "$@" ;;
  restore-files) cmd_restore_files "$@" ;;
  tls) cmd_tls ;;
  check) cmd_check ;;
  *) usage ;;
esac
