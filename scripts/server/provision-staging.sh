#!/usr/bin/env bash
# Staging environment for Gocha on the same VPS: https://staging.app.gocha.ai (task 1A-02).
# Run ON the server as root, after provision-runtime.sh:
#
#   bash scripts/server/provision-staging.sh            # dry-run: prints the plan, changes nothing
#   bash scripts/server/provision-staging.sh --apply    # makes the changes
#
# Run it twice: once before the first staging deploy (directory, database, .env, nginx, TLS)
# and once after it (the supervisor programs need the deployed code). It is idempotent.
# DNS for the staging host must already point to this server, or the script aborts.
#
# Staging may hold a copy of production data (staging-refresh-db.sh). Its .env therefore has
# no mail, SMS or push credentials, and the staging deploy keeps it that way.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/server/lib.sh
source "$SCRIPT_DIR/lib.sh"

PROD_PATH="${GOCHA_PROD_PATH:-/var/www/html/gocha}"
PROD_HOST="${GOCHA_APP_HOSTNAME:-app.gocha.ai}"
STAGING_PATH="${GOCHA_STAGING_PATH:-/var/www/html/gocha-staging}"
STAGING_HOST="${GOCHA_STAGING_HOSTNAME:-staging.app.gocha.ai}"
STAGING_DB="${GOCHA_STAGING_DB:-gocha_staging}"
STAGING_DB_USER="${GOCHA_STAGING_DB_USER:-gocha_staging}"
REVERB_PORT="${GOCHA_STAGING_REVERB_PORT:-8092}"
REDIS_DB="${GOCHA_STAGING_REDIS_DB:-6}"
REDIS_CACHE_DB="${GOCHA_STAGING_REDIS_CACHE_DB:-7}"
SERVER_IP="${GOCHA_SERVER_IP:-212.47.68.106}"
CERTBOT_EMAIL="${GOCHA_CERTBOT_EMAIL:-}"
PHP_BIN="${GOCHA_PHP_BIN:-/usr/bin/php}"
MYSQL_BIN="${GOCHA_MYSQL_BIN:-}"
SITE_FILE="$NGINX_SITES_AVAILABLE/$STAGING_HOST"
SITE_LINK="$NGINX_SITES_ENABLED/$STAGING_HOST"
ENV_FILE="$STAGING_PATH/.env"
CERT_DIR="${GOCHA_LETSENCRYPT_LIVE:-/etc/letsencrypt/live}/$STAGING_HOST"

usage() {
  sed -n '2,13p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
}

parse_mode "$@"
require_root

if [[ -z "$MYSQL_BIN" ]]; then
  if command -v mariadb >/dev/null 2>&1; then MYSQL_BIN="mariadb"; else MYSQL_BIN="mysql"; fi
fi
# SQL goes in on stdin, so a password never appears in the process list.
sql() { "$MYSQL_BIN" --protocol=socket -uroot -N -B; }

# ---------------------------------------------------------------------------------------
section "0. Preflight (nothing is changed before all of these pass)"

refuse_rydit "$STAGING_PATH"
[[ "$STAGING_PATH" != "$PROD_PATH" ]] || die "staging path equals the production path"
[[ "$STAGING_HOST" != "$PROD_HOST" ]] || die "staging host equals the production host"
case "$STAGING_DB" in
  *staging*) ;;
  *) die "the staging database name must contain 'staging': $STAGING_DB" ;;
esac
PROD_DB="$(env_get "$PROD_PATH/.env" DB_DATABASE)"
[[ "$STAGING_DB" != "$PROD_DB" ]] || die "staging database equals the production database"
[[ "$STAGING_DB" =~ ^[A-Za-z0-9_]+$ && "$STAGING_DB_USER" =~ ^[A-Za-z0-9_]+$ ]] || die "database and user names: letters, digits and _ only"

MISSING=""
for bin in "$MYSQL_BIN" nginx certbot dig supervisorctl redis-cli openssl "$PHP_BIN"; do
  command -v "$bin" >/dev/null 2>&1 || MISSING="$MISSING $bin"
done
if [[ -n "$MISSING" ]]; then
  if is_apply; then
    die "missing tools:$MISSING (run provision-runtime.sh first; dig is in dnsutils)"
  fi
  warn "missing tools:$MISSING (--apply would abort here)"
fi

# DNS must already point here, otherwise certbot fails and burns a rate-limit attempt.
RESOLVED="$(dig +short A "$STAGING_HOST" 2>/dev/null | tr '\n' ' ' || true)"
if grep -qw "$SERVER_IP" <<<"$RESOLVED"; then
  log "DNS: $STAGING_HOST -> $SERVER_IP"
elif is_apply; then
  die "DNS: $STAGING_HOST resolves to '${RESOLVED:-nothing}', not $SERVER_IP. Add the A record, wait for it, run again."
else
  warn "DNS: $STAGING_HOST resolves to '${RESOLVED:-nothing}', not $SERVER_IP (--apply would abort here)"
fi

if port_in_use "$REVERB_PORT"; then
  if [[ -f "$(supervisor_conf_path gocha-staging-reverb)" ]] && supervisorctl status "gocha-staging-reverb:*" 2>/dev/null | grep -q RUNNING; then
    log "port $REVERB_PORT is held by gocha-staging-reverb (earlier run): ok"
  else
    port_listeners "$REVERB_PORT" >&2
    die "port $REVERB_PORT is in use by something that is not gocha-staging-reverb (set GOCHA_STAGING_REVERB_PORT)"
  fi
else
  log "port $REVERB_PORT is free"
fi
supervisor_name_is_ours gocha-staging-reverb
supervisor_name_is_ours gocha-staging-queue
supervisor_name_is_ours gocha-staging-ai

if command -v redis-cli >/dev/null 2>&1 && [[ "$(redis-cli -h 127.0.0.1 ping 2>&1 || true)" == "PONG" ]]; then
  for db in "$REDIS_DB" "$REDIS_CACHE_DB"; do
    FOREIGN="$(redis-cli -h 127.0.0.1 -n "$db" --scan --count 200 2>/dev/null | head -n 200 | grep -v "^gocha_staging_" | head -n 3 || true)"
    [[ -z "$FOREIGN" ]] || die "redis database $db holds keys that are not staging's (set GOCHA_STAGING_REDIS_DB / GOCHA_STAGING_REDIS_CACHE_DB)"
    log "redis database $db is free for staging"
  done
else
  warn "redis did not answer PONG without a password: check by hand that databases $REDIS_DB and $REDIS_CACHE_DB are free, and add REDIS_PASSWORD to $ENV_FILE"
fi

if [[ -e "$SITE_FILE" ]] && ! grep -q 'Managed by Gocha scripts/server' "$SITE_FILE"; then
  die "$SITE_FILE exists and was not written by this script"
fi

# ---------------------------------------------------------------------------------------
section "1. Directory $STAGING_PATH"

if [[ -d "$STAGING_PATH" ]]; then
  log "exists: $STAGING_PATH"
else
  run mkdir -p "$STAGING_PATH"
fi
for dir in public storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache; do
  [[ -d "$STAGING_PATH/$dir" ]] || run mkdir -p "$STAGING_PATH/$dir"
done
if is_apply; then
  chown -R "$RUN_USER:$RUN_USER" "$STAGING_PATH/storage" "$STAGING_PATH/bootstrap/cache"
  chmod -R ug+rwx "$STAGING_PATH/storage" "$STAGING_PATH/bootstrap/cache"
fi

# ---------------------------------------------------------------------------------------
section "2. Database $STAGING_DB and user $STAGING_DB_USER"

NEW_DB_PASSWORD=""
DB_PASSWORD="$(env_get "$ENV_FILE" DB_PASSWORD)"
if [[ -n "$DB_PASSWORD" ]]; then
  log "staging .env already has a database password: it is kept and not printed"
elif is_apply; then
  DB_PASSWORD="$(rand_hex 24)"
  NEW_DB_PASSWORD="$DB_PASSWORD"
fi
if is_apply; then
  # shellcheck disable=SC2016  # the backticks are SQL identifier quotes
  {
    printf 'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n' "$STAGING_DB"
    printf "CREATE USER IF NOT EXISTS '%s'@'localhost' IDENTIFIED BY '%s';\n" "$STAGING_DB_USER" "$DB_PASSWORD"
    if [[ -n "$NEW_DB_PASSWORD" ]]; then
      printf "ALTER USER '%s'@'localhost' IDENTIFIED BY '%s';\n" "$STAGING_DB_USER" "$DB_PASSWORD"
    fi
    # Rights on the staging database only. This user cannot read production.
    printf 'GRANT ALL PRIVILEGES ON `%s`.* TO '"'%s'@'localhost'"';\n' "$STAGING_DB" "$STAGING_DB_USER"
    printf 'FLUSH PRIVILEGES;\n'
  } | sql
  log "database and user are in place"
else
  log "[dry-run] would run as the database root (unix socket):"
  log "    CREATE DATABASE IF NOT EXISTS \`$STAGING_DB\` (utf8mb4)"
  log "    CREATE USER IF NOT EXISTS '$STAGING_DB_USER'@'localhost' with a generated password"
  log "    GRANT ALL PRIVILEGES ON \`$STAGING_DB\`.* TO '$STAGING_DB_USER'@'localhost'"
fi

# ---------------------------------------------------------------------------------------
section "3. $ENV_FILE"

# Set KEY=VALUE in the staging .env, replacing an existing line. Used for the values that
# must hold on staging whatever anyone put there.
enforce_env() {
  local key="$1" value="$2"
  if [[ "$(grep -E "^$key=" "$ENV_FILE" | tail -n 1)" == "$key=$value" ]]; then
    return 0
  fi
  if is_apply; then
    if [[ "$ENV_BACKED_UP" -eq 0 ]]; then
      backup_file "$ENV_FILE"
      ENV_BACKED_UP=1
    fi
    sed -i -E "/^$key=/d" "$ENV_FILE"
    printf '%s=%s\n' "$key" "$value" >> "$ENV_FILE"
    log "enforced: $key"
  else
    log "[dry-run] would enforce $key"
  fi
}

NEW_REVERB_KEY=""
if [[ -f "$ENV_FILE" ]]; then
  log "exists: $ENV_FILE (only the safety settings below are enforced)"
  ENV_BACKED_UP=0
  enforce_env APP_ENV staging
  enforce_env APP_DEBUG false
  enforce_env MAIL_MAILER log
  enforce_env RESEND_API_KEY ""
  enforce_env FIREBASE_WEB_API_KEY ""
  enforce_env GOCHA_PUSH_ENABLED false
  if [[ -n "$NEW_DB_PASSWORD" ]]; then
    enforce_env DB_PASSWORD "$NEW_DB_PASSWORD"
  fi
elif is_apply; then
  NEW_REVERB_KEY="$(rand_hex 16)"
  install_file "$ENV_FILE" 640 "root:$RUN_USER" secret <<EOF
# Gocha STAGING. Written $GOCHA_TS by scripts/server/provision-staging.sh.
# Staging can hold a copy of production data, so it must never contact real users:
# no mail, SMS or push credentials belong in this file.
APP_NAME=gocha
APP_ENV=staging
APP_KEY=base64:$(openssl rand -base64 32)
APP_DEBUG=false
APP_URL=https://$STAGING_HOST
APP_BUILD_SHA=none
GOCHA_PLANNED_HOSTNAME=$STAGING_HOST

LOG_CHANNEL=stack
LOG_LEVEL=info

DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=$STAGING_DB
DB_USERNAME=$STAGING_DB_USER
DB_PASSWORD=$DB_PASSWORD

# The hard gate is rehearsed here first: QUEUE_CONNECTION=redis, then BROADCAST_DRIVER=reverb.
QUEUE_CONNECTION=sync
BROADCAST_DRIVER=null
CACHE_DRIVER=file
FILESYSTEM_DISK=local
SESSION_DRIVER=file
SESSION_LIFETIME=43200
SESSION_DOMAIN=
SESSION_SECURE_COOKIE=true
SANCTUM_STATEFUL_DOMAINS=$STAGING_HOST
CORS_ALLOWED_ORIGINS=https://$STAGING_HOST

REDIS_HOST=127.0.0.1
REDIS_PASSWORD=null
REDIS_PORT=6379
REDIS_DB=$REDIS_DB
REDIS_CACHE_DB=$REDIS_CACHE_DB
REDIS_PREFIX=gocha_staging_database_
CACHE_PREFIX=gocha_staging_cache_

REVERB_APP_ID=gocha-staging
REVERB_APP_KEY=$NEW_REVERB_KEY
REVERB_APP_SECRET=$(rand_hex 32)
REVERB_HOST=127.0.0.1
REVERB_PORT=$REVERB_PORT
REVERB_SCHEME=http
REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=$REVERB_PORT
REVERB_ALLOWED_ORIGINS=$STAGING_HOST

# No outbound messages from staging. Keep these empty / off.
MAIL_MAILER=log
RESEND_API_KEY=
FIREBASE_WEB_API_KEY=
FIREBASE_PROJECT_ID=
GOCHA_PUSH_ENABLED=false
OPENAI_API_KEY=
OPEN_AI_API_KEY=
GOOGLE_PLACES_API_KEY=
GOCHA_CLOSED_MEMBERSHIP=false
EOF
else
  log "[dry-run] would write $ENV_FILE (640 root:$RUN_USER) with: APP_ENV=staging, APP_DEBUG=false, its own APP_KEY,"
  log "    DB $STAGING_DB / $STAGING_DB_USER, QUEUE_CONNECTION=sync, BROADCAST_DRIVER=null, redis db $REDIS_DB/$REDIS_CACHE_DB"
  log "    with prefix gocha_staging_, Reverb app gocha-staging on 127.0.0.1:$REVERB_PORT with its own key and secret,"
  log "    MAIL_MAILER=log and empty RESEND / FIREBASE / OPENAI keys, GOCHA_PUSH_ENABLED=false"
fi

# ---------------------------------------------------------------------------------------
section "4. nginx and TLS for $STAGING_HOST"

FASTCGI="$(grep -Eo 'fastcgi_pass[[:space:]]+[^;]+' "$NGINX_SITES_AVAILABLE/$PROD_HOST" 2>/dev/null | head -n 1 | awk '{print $2}' || true)"
FASTCGI="${FASTCGI:-unix:/var/run/php/php8.3-fpm.sock}"
log "PHP-FPM socket (same pool as production Gocha): $FASTCGI"

vhost_body() {
  cat <<EOF
    server_name $STAGING_HOST;

    root $STAGING_PATH/public;
    index index.html index.php;

    client_max_body_size 100M;

    add_header X-Content-Type-Options "nosniff";
    add_header X-Robots-Tag "noindex, nofollow" always;
    charset utf-8;

    # User uploads (docs/ops/security-hotfix-svg.md): files only, never the SPA or PHP,
    # and nothing runs if one is opened directly. Server-level add_header is not inherited.
    location ^~ /storage/ {
        add_header X-Content-Type-Options "nosniff" always;
        add_header X-Robots-Tag "noindex, nofollow" always;
        add_header Content-Security-Policy "sandbox; default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'" always;

        location ~ /\\. {
            deny all;
        }

        location ~* \\.(svgz?|html?|xhtml|xht|xml|xsl|xslt)\$ {
            add_header X-Content-Type-Options "nosniff" always;
            add_header X-Robots-Tag "noindex, nofollow" always;
            add_header Content-Security-Policy "sandbox; default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'" always;
            add_header Content-Disposition "attachment" always;
            try_files \$uri =404;
        }

        try_files \$uri =404;
    }

    location ^~ /api {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ^~ /sanctum {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    # Web admin (3-16, docs/ops/admin.md): Laravel, not the SPA. Only /admin and /admin/...;
    # \`^~\` skips the regex blocks, so the dotfile deny is repeated inside.
    location = /admin {
        try_files \$uri /index.php?\$query_string;
    }

    location ^~ /admin/ {
        location ~ /\. {
            deny all;
        }
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

$(nginx_ws_locations "$REVERB_PORT" | sed 's/^/    /')

    location = /app {
        return 301 /;
    }

    location ^~ /app/ {
        return 301 /;
    }

    location = /index.html {
        add_header Cache-Control "no-cache, no-store, must-revalidate" always;
        try_files \$uri =404;
    }

    location / {
        try_files \$uri \$uri/ /index.html;
    }

    location = /favicon.ico {
        try_files /Logo.jpeg =404;
        access_log off;
        log_not_found off;
    }
    location = /robots.txt  { access_log off; log_not_found off; }

    location ~ \.php\$ {
        fastcgi_pass $FASTCGI;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
EOF
}

vhost_http() {
  cat <<EOF
# $STAGING_HOST (Gocha staging). Managed by Gocha scripts/server/provision-staging.sh.
server {
    listen 80;
$(vhost_body)
}
EOF
}

vhost_tls() {
  local extra=""
  [[ -f /etc/letsencrypt/options-ssl-nginx.conf ]] && extra="    include /etc/letsencrypt/options-ssl-nginx.conf;"$'\n'
  [[ -f /etc/letsencrypt/ssl-dhparams.pem ]] && extra="${extra}    ssl_dhparam /etc/letsencrypt/ssl-dhparams.pem;"$'\n'
  cat <<EOF
# $STAGING_HOST (Gocha staging). Managed by Gocha scripts/server/provision-staging.sh.
server {
    listen 443 ssl;
    ssl_certificate $CERT_DIR/fullchain.pem;
    ssl_certificate_key $CERT_DIR/privkey.pem;
$extra
$(vhost_body)
}

server {
    listen 80;
    server_name $STAGING_HOST;
    return 301 https://\$host\$request_uri;
}
EOF
}

SITE_EXISTED=0
[[ -f "$SITE_FILE" ]] && SITE_EXISTED=1
LINK_EXISTED=0
[[ -L "$SITE_LINK" ]] && LINK_EXISTED=1

restore_site() {
  if [[ "$SITE_EXISTED" -eq 1 ]]; then
    if [[ -f "$GOCHA_BACKUP_DIR$SITE_FILE" ]]; then
      cp -a "$GOCHA_BACKUP_DIR$SITE_FILE" "$SITE_FILE"
    fi
  else
    rm -f "$SITE_FILE"
  fi
  if [[ "$LINK_EXISTED" -eq 0 ]]; then
    rm -f "$SITE_LINK"
  fi
}

enable_site() {
  if [[ ! -L "$SITE_LINK" ]]; then
    run ln -s "$SITE_FILE" "$SITE_LINK"
    LAST_CHANGED=1
  fi
}

if [[ ! -f "$CERT_DIR/fullchain.pem" ]]; then
  # Step 1: plain HTTP vhost so certbot can answer the challenge. certonly leaves our file alone.
  install_file "$SITE_FILE" 644 root:root < <(vhost_http)
  enable_site
  nginx_reload_or_rollback restore_site
  if [[ -n "$CERTBOT_EMAIL" ]]; then
    run certbot certonly --nginx -d "$STAGING_HOST" --non-interactive --agree-tos -m "$CERTBOT_EMAIL"
  else
    # Uses the Let's Encrypt account that already exists on this server.
    run certbot certonly --nginx -d "$STAGING_HOST" --non-interactive --agree-tos
  fi
  SITE_EXISTED=1
fi
if [[ -f "$CERT_DIR/fullchain.pem" ]]; then
  # Step 2: the final vhost with TLS.
  install_file "$SITE_FILE" 644 root:root < <(vhost_tls)
  CHANGED="$LAST_CHANGED"
  enable_site
  if [[ "$CHANGED" -eq 1 || "$LAST_CHANGED" -eq 1 ]]; then
    nginx_reload_or_rollback restore_site
  fi
else
  log "[dry-run] would then write the TLS vhost (443, redirect from 80, /ws/app/ -> 127.0.0.1:$REVERB_PORT) and reload nginx"
fi

# ---------------------------------------------------------------------------------------
section "5. Supervisor programs: gocha-staging-queue, gocha-staging-ai, gocha-staging-reverb"

if [[ -f "$STAGING_PATH/artisan" && -d "$STAGING_PATH/vendor" ]]; then
  write_supervisor_program gocha-staging-queue "$STAGING_PATH" 1 75 \
    "$PHP_BIN" artisan queue:work redis --queue=default --sleep=1 --tries=3 --backoff=5 --timeout=60 --max-time=3600 --max-jobs=1000
  QUEUE_CHANGED="$LAST_CHANGED"
  # AI pipeline (4-01, docs/design/ai-pipeline.md section 13): the same `ai` queue and worker
  # shape as production (gocha-ai), one process. It idles until staging's .env has
  # QUEUE_CONNECTION=redis and GOCHA_AI_PIPELINE_ENABLED=true.
  write_supervisor_program gocha-staging-ai "$STAGING_PATH" 1 95 \
    "$PHP_BIN" artisan queue:work redis --queue=ai --sleep=3 --tries=1 --timeout=85 --max-time=3600 --max-jobs=200
  AI_CHANGED="$LAST_CHANGED"
  write_supervisor_program gocha-staging-reverb "$STAGING_PATH" 1 15 \
    "$PHP_BIN" artisan reverb:start --host=127.0.0.1 --port="$REVERB_PORT"
  if [[ "$QUEUE_CHANGED" -eq 1 || "$AI_CHANGED" -eq 1 || "$LAST_CHANGED" -eq 1 ]]; then
    supervisor_update gocha-staging-queue gocha-staging-ai gocha-staging-reverb
  fi
  supervisor_wait_running gocha-staging-queue || true
  supervisor_wait_running gocha-staging-ai || true
  supervisor_wait_running gocha-staging-reverb || true
else
  log "The code is not deployed to $STAGING_PATH yet, so the programs would only crash."
  log "Deploy first (GOCHA_DEPLOY_TARGET=staging scripts/deploy-to-contabo.sh), then run this script again."
fi
log "No scheduler cron is added for staging: Catch Up and the pruning jobs should not run by themselves on a"
log "copy of production data. Run a scheduled command by hand when a rehearsal needs it."

# ---------------------------------------------------------------------------------------
section "Done"
if is_apply; then
  if [[ -n "$NEW_DB_PASSWORD" ]]; then
    log "Shown once. It is stored only in $ENV_FILE (mode 640). Do not commit it or paste it into chat."
    log "  staging database: $STAGING_DB   user: $STAGING_DB_USER   password: $NEW_DB_PASSWORD"
  fi
  if [[ -n "$NEW_REVERB_KEY" ]]; then
    log "  staging REVERB_APP_KEY (public, the web shell needs it): $NEW_REVERB_KEY"
  fi
  if [[ -d "$GOCHA_BACKUP_DIR" ]]; then
    log "Backups: $GOCHA_BACKUP_DIR"
  fi
else
  log "Dry-run finished. Nothing was changed."
fi
if [[ "$WARNINGS" -gt 0 ]]; then
  log "$WARNINGS warning(s) above need a decision."
fi
