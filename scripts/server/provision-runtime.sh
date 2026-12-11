#!/usr/bin/env bash
# Production runtime for Gocha on the VPS it shares with Rydit (task 1A-02).
# Run ON the server as root, after inspect.sh:
#
#   bash scripts/server/provision-runtime.sh            # dry-run: prints the plan, changes nothing
#   bash scripts/server/provision-runtime.sh --apply    # makes the changes
#
# Idempotent: a second --apply changes nothing. Every file it changes is first copied to
# /var/backups/gocha-runtime/<timestamp>/. It never edits a Rydit file or program, and it
# never changes QUEUE_CONNECTION or BROADCAST_DRIVER (that is the last runbook step).
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/server/lib.sh
source "$SCRIPT_DIR/lib.sh"

PROD_PATH="${GOCHA_PROD_PATH:-/var/www/html/gocha}"
APP_HOST="${GOCHA_APP_HOSTNAME:-app.gocha.ai}"
REVERB_PORT="${GOCHA_REVERB_PORT:-8091}"
REVERB_APP_ID="${GOCHA_REVERB_APP_ID:-gocha-prod}"
REDIS_DB="${GOCHA_REDIS_DB:-4}"
REDIS_CACHE_DB="${GOCHA_REDIS_CACHE_DB:-5}"
REDIS_PREFIX="${GOCHA_REDIS_PREFIX:-gocha_database_}"
CACHE_PREFIX="${GOCHA_CACHE_PREFIX:-gocha_cache_}"
QUEUE_PROCS="${GOCHA_QUEUE_PROCS:-2}"
AI_PROCS="${GOCHA_AI_PROCS:-1}"
SITE_FILE="${GOCHA_NGINX_SITE_FILE:-$NGINX_SITES_AVAILABLE/$APP_HOST}"
WS_SNIPPET="$NGINX_SNIPPETS/gocha-reverb-ws.conf"
ENV_FILE="$PROD_PATH/.env"
PHP_BIN="${GOCHA_PHP_BIN:-/usr/bin/php}"

usage() {
  sed -n '2,11p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
}

parse_mode "$@"
require_root

REDIS_PREEXISTING=0
APT_UPDATED=0

apt_install() {
  export DEBIAN_FRONTEND=noninteractive
  if [[ "$APT_UPDATED" -eq 0 ]]; then
    run apt-get update -qq
    APT_UPDATED=1
  fi
  run apt-get install -y --no-install-recommends "$@"
}

redis_ping() { redis-cli -h 127.0.0.1 ping 2>&1 || true; }

# ---------------------------------------------------------------------------------------
section "0. Preflight (nothing is changed before all of these pass)"

[[ -f "$PROD_PATH/artisan" ]] || die "$PROD_PATH/artisan not found: is this the Gocha server?"
[[ -f "$ENV_FILE" ]] || die "$ENV_FILE not found"
[[ -x "$PHP_BIN" ]] || die "$PHP_BIN not found (set GOCHA_PHP_BIN)"
refuse_rydit "$PROD_PATH"
PHP_MM="$("$PHP_BIN" -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
log "php $PHP_MM, app at $PROD_PATH, host $APP_HOST"

# Reverb's port. Free, or already held by our own program from an earlier run. Anything else aborts.
if port_in_use "$REVERB_PORT"; then
  if [[ -f "$(supervisor_conf_path gocha-reverb)" ]] && supervisorctl status "gocha-reverb:*" 2>/dev/null | grep -q RUNNING; then
    log "port $REVERB_PORT is held by gocha-reverb (earlier run): ok"
  else
    port_listeners "$REVERB_PORT" >&2
    die "port $REVERB_PORT is in use by something that is not gocha-reverb. Pick another with GOCHA_REVERB_PORT (and update REVERB_* in Infisical)."
  fi
else
  log "port $REVERB_PORT is free"
fi

supervisor_name_is_ours gocha-reverb
supervisor_name_is_ours gocha-queue
supervisor_name_is_ours gocha-website-reader
supervisor_name_is_ours gocha-ai

[[ -f "$SITE_FILE" ]] || die "nginx site file $SITE_FILE not found (set GOCHA_NGINX_SITE_FILE)"
refuse_rydit "$SITE_FILE"
if grep -Eq 'location[^{]*/ws' "$SITE_FILE" && ! grep -Fq "$WS_SNIPPET" "$SITE_FILE"; then
  die "$SITE_FILE already has a /ws location that this script did not add. Resolve by hand."
fi

if command -v redis-cli >/dev/null 2>&1 && [[ "$(redis_ping)" != *"refused"* ]] && port_in_use 6379; then
  REDIS_PREEXISTING=1
fi

# ---------------------------------------------------------------------------------------
section "1. Packages: redis-server, supervisor, ffmpeg, php$PHP_MM-redis"

if [[ "$REDIS_PREEXISTING" -eq 1 ]]; then
  log "redis is already running on this server (Rydit may use it). It is reused, not reinstalled and"
  log "not reconfigured. Gocha is kept apart by its own database numbers ($REDIS_DB queue, $REDIS_CACHE_DB cache)"
  log "and key prefixes. A second Redis instance would cost RAM and another service to watch for no gain."
elif pkg_installed redis-server; then
  log "redis-server is installed but not answering: starting it"
  svc start redis-server
else
  apt_install redis-server
fi
if is_apply && ! port_in_use 6379; then
  svc start redis-server
  sleep 2
fi

if pkg_installed supervisor; then
  log "supervisor already installed"
else
  apt_install supervisor
fi
if is_apply && ! supervisorctl pid >/dev/null 2>&1; then
  svc start supervisor
  sleep 2
fi

if command -v ffmpeg >/dev/null 2>&1; then
  log "ffmpeg already installed"
else
  apt_install ffmpeg
fi

PHP_MODS="$("$PHP_BIN" -m 2>/dev/null || true)"
if grep -qix redis <<<"$PHP_MODS"; then
  log "php redis extension already loaded"
else
  log "NOTE: installing php$PHP_MM-redis makes apt restart php$PHP_MM-fpm once (about a second)."
  log "      That pool also serves Rydit if Rydit uses PHP $PHP_MM. Do it in a quiet moment."
  apt_install "php$PHP_MM-redis"
fi
if ! grep -qix pcntl <<<"$PHP_MODS"; then
  warn "pcntl is not loaded in the PHP CLI: queue workers and Reverb cannot restart cleanly"
fi

# ---------------------------------------------------------------------------------------
section "2. Redis: loopback only, and Gocha's databases are free"

if port_in_use 6379; then
  if port_loopback_only 6379; then
    log "redis listens on loopback only"
  elif [[ "$REDIS_PREEXISTING" -eq 1 ]]; then
    warn "redis listens on a public address. It was here before this script, so it is NOT changed. Check Rydit's setup and the firewall."
  else
    # We installed it a moment ago, so it is ours to fix.
    backup_file /etc/redis/redis.conf
    run sed -i -E 's/^bind .*/bind 127.0.0.1 -::1/; s/^protected-mode .*/protected-mode yes/' /etc/redis/redis.conf
    svc restart redis-server
  fi
  PING="$(redis_ping)"
  case "$PING" in
    PONG)
      for db in "$REDIS_DB" "$REDIS_CACHE_DB"; do
        FOREIGN="$(redis-cli -h 127.0.0.1 -n "$db" --scan --count 200 2>/dev/null | head -n 200 | grep -v "^gocha_" | head -n 3 || true)"
        if [[ -n "$FOREIGN" ]]; then
          # `cache:clear` on a Redis cache store runs FLUSHDB, so a shared database number is not safe.
          die "redis database $db already holds keys that are not Gocha's. Choose free numbers with GOCHA_REDIS_DB / GOCHA_REDIS_CACHE_DB."
        fi
        log "redis database $db is free for Gocha"
      done
      ;;
    *NOAUTH* | *AUTH*)
      if [[ -n "$(env_get "$ENV_FILE" REDIS_PASSWORD)" && "$(env_get "$ENV_FILE" REDIS_PASSWORD)" != "null" ]]; then
        log "redis needs a password and $ENV_FILE has REDIS_PASSWORD"
      else
        die "redis needs a password. Add REDIS_PASSWORD to $ENV_FILE (from Infisical) and run again."
      fi
      warn "could not check that redis databases $REDIS_DB and $REDIS_CACHE_DB are empty (password needed): check by hand"
      ;;
    *) warn "redis did not answer PONG: $PING" ;;
  esac
else
  is_apply && die "redis is not listening on 6379 after install"
  log "[dry-run] redis is not installed yet: checks run after the install in --apply"
fi

# ---------------------------------------------------------------------------------------
section "3. PHP upload limits and proc_open (1A-14)"

log "Gocha's limits (upload_max_filesize 20M, post_max_size 25M) live in public/.user.ini, which PHP-FPM"
log "reads for that docroot only. The shared pool and php.ini are not edited, so Rydit is not affected and"
log "php-fpm is not reloaded. The CLI needs no change: uploads only arrive through FPM."
USER_INI="$PROD_PATH/public/.user.ini"
if [[ -f "$USER_INI" ]] && grep -Eq '^upload_max_filesize[[:space:]]*=[[:space:]]*20M' "$USER_INI"; then
  log "unchanged: $USER_INI"
else
  # The same file is in the repo (app_gocha/public/.user.ini), so deploys keep it.
  install_file "$USER_INI" 644 root:root <<'EOF'
; Chat uploads (1A-14): voice notes and files up to 20 MB.
; PHP-FPM reads this file for this docroot only, so other sites on the server are not affected.
upload_max_filesize = 20M
post_max_size = 25M
EOF
fi

FPM_BIN="$(command -v "php-fpm$PHP_MM" || true)"
if [[ -n "$FPM_BIN" ]]; then
  FPM_INFO="$("$FPM_BIN" -i 2>/dev/null || true)"
  if ! grep -Eq '^user_ini.filename => \.user\.ini' <<<"$FPM_INFO"; then
    warn "FPM user_ini.filename is not .user.ini, so the limits above are ignored. Fixing that means editing the shared php.ini (affects Rydit): decide with the owner."
  fi
  FPM_DISABLED="$(grep -E '^disable_functions ' <<<"$FPM_INFO" || true)"
  if grep -q 'proc_open' <<<"$FPM_DISABLED"; then
    warn "proc_open is disabled in FPM. It can only be enabled in the shared php.ini or pool (affects Rydit), so this script leaves it. Until then voice notes from browsers are stored unconverted (1A-14 degrades safely)."
  else
    log "proc_open is enabled in FPM"
  fi
  FASTCGI="$(grep -Eo 'fastcgi_pass[[:space:]]+[^;]+' "$SITE_FILE" | head -n 1 | awk '{print $2}' || true)"
  SOCKET="${FASTCGI#unix:}"
  POOL_FILE="$(grep -ls "^listen[[:space:]]*=[[:space:]]*$SOCKET" /etc/php/*/fpm/pool.d/*.conf 2>/dev/null | head -n 1 || true)"
  if [[ -n "$POOL_FILE" ]]; then
    SHARED_WITH="$(grep -Rls "fastcgi_pass[[:space:]]*$FASTCGI" "$NGINX_SITES_ENABLED"/ 2>/dev/null | grep -vc "$APP_HOST" || true)"
    log "Gocha's FPM pool: $POOL_FILE (socket $SOCKET), also used by $SHARED_WITH other enabled site file(s)"
    if grep -Eq '^php_admin_value\[(upload_max_filesize|post_max_size)\]' "$POOL_FILE"; then
      warn "$POOL_FILE sets php_admin_value upload limits, which override .user.ini. Raise them there by hand if they are below 20M / 25M."
    fi
  fi
else
  warn "php-fpm$PHP_MM binary not found: could not check user_ini.filename and disable_functions"
fi

# ---------------------------------------------------------------------------------------
section "4. Gocha .env: add missing runtime keys (keys already set are never changed)"

ADD_LINES=""
add_env() {
  if env_has "$ENV_FILE" "$1"; then
    log "kept: $1 (already set)"
  else
    ADD_LINES="${ADD_LINES}$1=$2"$'\n'
    log "add:  $1"
  fi
}
NEW_KEY=0
add_env REDIS_HOST 127.0.0.1
add_env REDIS_PORT 6379
add_env REDIS_DB "$REDIS_DB"
add_env REDIS_CACHE_DB "$REDIS_CACHE_DB"
add_env REDIS_PREFIX "$REDIS_PREFIX"
add_env CACHE_PREFIX "$CACHE_PREFIX"
# gocha-local is the placeholder from .env.example, not a choice someone made on this server.
PLACEHOLDER_ID=0
if [[ "$(env_get "$ENV_FILE" REVERB_APP_ID)" == "gocha-local" ]]; then
  PLACEHOLDER_ID=1
  ADD_LINES="${ADD_LINES}REVERB_APP_ID=$REVERB_APP_ID"$'\n'
  log "set:  REVERB_APP_ID (replaces the .env.example placeholder gocha-local)"
else
  add_env REVERB_APP_ID "$REVERB_APP_ID"
fi
if [[ -z "$(env_get "$ENV_FILE" REVERB_APP_KEY)" ]]; then
  NEW_KEY=1
elif [[ -z "$(env_get "$ENV_FILE" REVERB_APP_SECRET)" ]]; then
  warn "REVERB_APP_KEY is set but REVERB_APP_SECRET is empty in $ENV_FILE: set it from Infisical"
fi
# Take the key and secret from the environment (copied from Infisical) or generate them.
if is_apply; then
  REVERB_KEY_VALUE="${GOCHA_REVERB_APP_KEY:-$(rand_hex 16)}"
  REVERB_SECRET_VALUE="${GOCHA_REVERB_APP_SECRET:-$(rand_hex 32)}"
else
  REVERB_KEY_VALUE="(generated on --apply)"
  REVERB_SECRET_VALUE="(generated on --apply)"
fi
if [[ "$NEW_KEY" -eq 1 ]]; then
  # An empty REVERB_APP_KEY= line from .env.example is replaced, not duplicated.
  ADD_LINES="${ADD_LINES}REVERB_APP_KEY=$REVERB_KEY_VALUE"$'\n'"REVERB_APP_SECRET=$REVERB_SECRET_VALUE"$'\n'
  log "add:  REVERB_APP_KEY, REVERB_APP_SECRET"
else
  log "kept: REVERB_APP_KEY, REVERB_APP_SECRET (already set)"
fi
add_env REVERB_HOST 127.0.0.1
add_env REVERB_PORT "$REVERB_PORT"
add_env REVERB_SCHEME http
add_env REVERB_SERVER_HOST 127.0.0.1
add_env REVERB_SERVER_PORT "$REVERB_PORT"
add_env REVERB_ALLOWED_ORIGINS "$APP_HOST"

if env_has "$ENV_FILE" REVERB_SERVER_PORT && [[ "$(env_get "$ENV_FILE" REVERB_SERVER_PORT)" != "$REVERB_PORT" ]]; then
  warn ".env REVERB_SERVER_PORT differs from $REVERB_PORT. The supervisor program passes --port=$REVERB_PORT; fix REVERB_PORT / REVERB_SERVER_PORT in .env so Laravel publishes to the same port."
fi

if [[ -n "$ADD_LINES" ]]; then
  if is_apply; then
    backup_file "$ENV_FILE"
    if [[ "$NEW_KEY" -eq 1 ]]; then
      sed -i -E '/^REVERB_APP_(KEY|SECRET)=$/d' "$ENV_FILE"
    fi
    if [[ "$PLACEHOLDER_ID" -eq 1 ]]; then
      sed -i -E '/^REVERB_APP_ID=gocha-local$/d' "$ENV_FILE"
    fi
    printf '\n# Runtime (1A-02), added %s by scripts/server/provision-runtime.sh\n%s' "$GOCHA_TS" "$ADD_LINES" >> "$ENV_FILE"
    log "updated: $ENV_FILE"
    if [[ -f "$PROD_PATH/bootstrap/cache/config.php" ]]; then
      (cd "$PROD_PATH" && "$PHP_BIN" artisan config:cache)
      chown -R "$RUN_USER:$RUN_USER" "$PROD_PATH/bootstrap/cache"
    fi
  else
    log "[dry-run] would back up $ENV_FILE, append the keys above and rebuild the config cache"
  fi
else
  log "nothing to add"
fi
QUEUE_NOW="$(env_get "$ENV_FILE" QUEUE_CONNECTION)"
BROADCAST_NOW="$(env_get "$ENV_FILE" BROADCAST_DRIVER)"
log "QUEUE_CONNECTION=${QUEUE_NOW:-sync (default)} BROADCAST_DRIVER=${BROADCAST_NOW:-null (default)} (left as they are)"
if [[ "$BROADCAST_NOW" == "reverb" && ( -z "$QUEUE_NOW" || "$QUEUE_NOW" == "sync" ) ]]; then
  warn "HARD GATE BROKEN: BROADCAST_DRIVER=reverb while the queue is sync. Set BROADCAST_DRIVER=null until the queue is on redis."
fi

# ---------------------------------------------------------------------------------------
section "5. Supervisor programs: gocha-queue, gocha-website-reader, gocha-ai, gocha-reverb"

# --timeout (60) stays below retry_after (90, config/queue.php) so a job is never run twice.
# --max-time recycles a worker every hour; supervisor starts it again.
write_supervisor_program gocha-queue "$PROD_PATH" "$QUEUE_PROCS" 75 \
  "$PHP_BIN" artisan queue:work redis --queue=default --sleep=1 --tries=3 --backoff=5 --timeout=60 --max-time=3600 --max-jobs=1000
QUEUE_CHANGED="$LAST_CHANGED"
# Website reader (3-04) and AI business drafts (3-05): their own queues and one process, so slow
# third-party sites and model calls never hold back the default queue. --timeout (85) matches both
# jobs and stays below retry_after (90).
write_supervisor_program gocha-website-reader "$PROD_PATH" 1 95 \
  "$PHP_BIN" artisan queue:work redis --queue=website-reader,business-extraction --sleep=3 --tries=1 --timeout=85 --max-time=3600 --max-jobs=200
READER_CHANGED="$LAST_CHANGED"
# AI pipeline (4-01, docs/design/ai-pipeline.md): its own queue and one process, so model calls
# never hold back the default queue or the website reader. It idles until
# GOCHA_AI_PIPELINE_ENABLED is on. --timeout (85) matches the job and stays below retry_after (90).
write_supervisor_program gocha-ai "$PROD_PATH" "$AI_PROCS" 95 \
  "$PHP_BIN" artisan queue:work redis --queue=ai --sleep=3 --tries=1 --timeout=85 --max-time=3600 --max-jobs=200
AI_CHANGED="$LAST_CHANGED"
write_supervisor_program gocha-reverb "$PROD_PATH" 1 15 \
  "$PHP_BIN" artisan reverb:start --host=127.0.0.1 --port="$REVERB_PORT"
REVERB_CHANGED="$LAST_CHANGED"

if [[ "$QUEUE_CHANGED" -eq 1 || "$READER_CHANGED" -eq 1 || "$AI_CHANGED" -eq 1 || "$REVERB_CHANGED" -eq 1 ]]; then
  run mkdir -p "$SUPERVISOR_LOG_DIR"
  supervisor_update gocha-queue gocha-website-reader gocha-ai gocha-reverb
fi
PROGRAMS_OK=1
supervisor_wait_running gocha-queue || PROGRAMS_OK=0
supervisor_wait_running gocha-website-reader || PROGRAMS_OK=0
supervisor_wait_running gocha-ai || PROGRAMS_OK=0
supervisor_wait_running gocha-reverb || PROGRAMS_OK=0
if is_apply; then
  if port_in_use "$REVERB_PORT" && port_loopback_only "$REVERB_PORT"; then
    log "gocha-reverb listens on 127.0.0.1:$REVERB_PORT"
  else
    PROGRAMS_OK=0
    warn "nothing listens on 127.0.0.1:$REVERB_PORT (or it is not loopback only)"
  fi
  [[ "$PROGRAMS_OK" -eq 1 ]] || die "supervisor programs are not healthy. nginx was not changed. See $SUPERVISOR_LOG_DIR/gocha-*.log"
fi

# ---------------------------------------------------------------------------------------
section "6. Cron: Gocha schedule:run"

# Same line as scripts/deploy-to-contabo.sh, so the deploy finds it and does not add a second one.
CRON_LINE="* * * * * cd $PROD_PATH && $PHP_BIN artisan schedule:run >> $PROD_PATH/storage/logs/scheduler.log 2>&1"
ALL_CRON="$({ crontab -u root -l 2>/dev/null || true; crontab -u "$RUN_USER" -l 2>/dev/null || true; } | grep -v '^[[:space:]]*#' || true)"
if grep -F "cd $PROD_PATH && " <<<"$ALL_CRON" | grep -Fq 'schedule:run'; then
  log "Gocha schedule:run cron already present"
else
  if is_apply; then
    mkdir -p "$GOCHA_BACKUP_DIR"
    chmod 700 "$GOCHA_BACKUP_ROOT" "$GOCHA_BACKUP_DIR"
    (crontab -u root -l 2>/dev/null || true) > "$GOCHA_BACKUP_DIR/root.crontab"
    { cat "$GOCHA_BACKUP_DIR/root.crontab"; echo "$CRON_LINE"; } | crontab -u root -
    log "added to root's crontab (backup: $GOCHA_BACKUP_DIR/root.crontab)"
  else
    log "[dry-run] would add to root's crontab: $CRON_LINE"
  fi
fi

# ---------------------------------------------------------------------------------------
section "7. nginx: /ws/ proxy for $APP_HOST"

SNIPPET_EXISTED=0
[[ -f "$WS_SNIPPET" ]] && SNIPPET_EXISTED=1
install_file "$WS_SNIPPET" 644 root:root < <(nginx_ws_locations "$REVERB_PORT")
SNIPPET_CHANGED="$LAST_CHANGED"

SITE_CHANGED=0
if grep -Fq "include $WS_SNIPPET;" "$SITE_FILE"; then
  log "unchanged: $SITE_FILE already includes the snippet"
else
  NEW_SITE="$(mktemp)"
  # Add one include line after server_name, in the TLS server block of this host only.
  if awk -v host="$APP_HOST" -v inc="$WS_SNIPPET" -f "$SCRIPT_DIR/nginx-add-include.awk" "$SITE_FILE" > "$NEW_SITE"; then
    SITE_CHANGED=1
    if is_apply; then
      backup_file "$SITE_FILE"
      cat "$NEW_SITE" > "$SITE_FILE"
      log "wrote: $SITE_FILE"
    else
      log "[dry-run] would change $SITE_FILE:"
      diff -u "$SITE_FILE" "$NEW_SITE" | sed 's/^/    /' || true
    fi
    rm -f "$NEW_SITE"
  else
    rm -f "$NEW_SITE"
    die "no TLS server block for $APP_HOST found in $SITE_FILE. Nothing was changed in nginx."
  fi
fi

restore_nginx() {
  if [[ "$SITE_CHANGED" -eq 1 ]]; then
    cp -a "$GOCHA_BACKUP_DIR$SITE_FILE" "$SITE_FILE"
  fi
  if [[ "$SNIPPET_CHANGED" -eq 1 ]]; then
    if [[ "$SNIPPET_EXISTED" -eq 1 ]]; then
      cp -a "$GOCHA_BACKUP_DIR$WS_SNIPPET" "$WS_SNIPPET"
    else
      rm -f "$WS_SNIPPET"
    fi
  fi
}
if [[ "$SITE_CHANGED" -eq 1 || "$SNIPPET_CHANGED" -eq 1 ]]; then
  nginx_reload_or_rollback restore_nginx
fi

# ---------------------------------------------------------------------------------------
section "Done"
if is_apply; then
  if [[ "$NEW_KEY" -eq 1 && -z "${GOCHA_REVERB_APP_KEY:-}" ]]; then
    log "A new Reverb key and secret were generated into $ENV_FILE."
    log "  REVERB_APP_KEY (public, the apps need it): $REVERB_KEY_VALUE"
    log "  REVERB_APP_SECRET is not printed. Copy both from $ENV_FILE into Infisical (project gocha, prod)."
  fi
  if [[ -d "$GOCHA_BACKUP_DIR" ]]; then
    log "Backups: $GOCHA_BACKUP_DIR"
  fi
  log "Next: README smoke checks (websocket, queue). QUEUE_CONNECTION and BROADCAST_DRIVER are unchanged."
else
  log "Dry-run finished. Nothing was changed."
fi
if [[ "$WARNINGS" -gt 0 ]]; then
  log "$WARNINGS warning(s) above need a decision."
fi
