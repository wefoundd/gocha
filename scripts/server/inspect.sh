#!/usr/bin/env bash
# Read-only inventory of the shared VPS for task 1A-02. Run ON the server as root:
#
#   bash scripts/server/inspect.sh | tee /root/gocha-inspect-$(date +%F).txt
#
# It changes nothing and prints no secret: .env files are listed as key names only,
# and passwords in crontabs, supervisor commands and redis.conf are masked.
set -euo pipefail

PROD_PATH="${GOCHA_PROD_PATH:-/var/www/html/gocha}"
STAGING_PATH="${GOCHA_STAGING_PATH:-/var/www/html/gocha-staging}"
APP_HOST="${GOCHA_APP_HOSTNAME:-app.gocha.ai}"
STAGING_HOST="${GOCHA_STAGING_HOSTNAME:-staging.app.gocha.ai}"
REVERB_PORT="${GOCHA_REVERB_PORT:-8091}"
STAGING_REVERB_PORT="${GOCHA_STAGING_REVERB_PORT:-8092}"
SERVER_IP="${GOCHA_SERVER_IP:-212.47.68.106}"
MYSQL_BIN="${GOCHA_MYSQL_BIN:-}"

section() { printf '\n===== %s =====\n' "$*"; }
have() { command -v "$1" >/dev/null 2>&1; }
# Run a probe; a missing tool or a failure never stops the report.
probe() { "$@" 2>&1 || printf '(failed or unavailable: %s)\n' "$1"; }

# Mask anything that looks like a credential on a command line.
redact() {
  sed -E \
    -e 's/(^|[[:space:]])(-p)[^ ]+/\1\2***/g' \
    -e 's/((pass(word)?|secret|token|key|auth)[A-Za-z_]*[=: ]+)[^ ]+/\1***/Ig' \
    -e 's/^([A-Za-z_][A-Za-z0-9_]*)=.*/\1=***/'
}

# Key names of a dotenv file. Everything after "=" is dropped, also on commented-out keys.
env_key_names() {
  sed -nE 's/^[[:space:]]*(#?)[[:space:]]*([A-Za-z_][A-Za-z0-9_]*)=.*/\1\2=***/p' "$1"
}

# Values of a fixed list of settings that are not secrets (drivers, ports, flags).
env_safe_values() {
  local file="$1" key
  for key in APP_NAME APP_ENV APP_DEBUG QUEUE_CONNECTION BROADCAST_DRIVER CACHE_DRIVER SESSION_DRIVER \
    MAIL_MAILER DB_CONNECTION REDIS_CLIENT REDIS_DB REDIS_CACHE_DB REDIS_PREFIX CACHE_PREFIX \
    REVERB_APP_ID REVERB_PORT REVERB_SERVER_HOST REVERB_SERVER_PORT REVERB_ALLOWED_ORIGINS; do
    if grep -Eq "^$key=" "$file"; then
      printf '%s\n' "$(grep -E "^$key=" "$file" | tail -n 1)"
    else
      printf '%s (not set)\n' "$key"
    fi
  done
  for key in DB_PASSWORD REDIS_PASSWORD REVERB_APP_KEY REVERB_APP_SECRET RESEND_API_KEY FIREBASE_WEB_API_KEY; do
    if grep -Eq "^$key=.+" "$file" && ! grep -Eq "^$key=(null|\"\"|'')$" "$file"; then
      printf '%s is set\n' "$key"
    else
      printf '%s is empty or missing\n' "$key"
    fi
  done
}

mysql_cmd() {
  if [[ -n "$MYSQL_BIN" ]]; then
    printf '%s' "$MYSQL_BIN"
  elif have mariadb; then
    printf 'mariadb'
  elif have mysql; then
    printf 'mysql'
  fi
}

sql() { "$(mysql_cmd)" --protocol=socket -uroot -N -B -e "$1" 2>&1; }

php_fpm_bin() {
  local candidate
  for candidate in "php-fpm$PHP_MM" php-fpm; do
    if have "$candidate"; then
      printf '%s' "$candidate"
      return 0
    fi
  done
  for candidate in /usr/sbin/php-fpm*; do
    if [[ -x "$candidate" ]]; then
      printf '%s' "$candidate"
      return 0
    fi
  done
}

OK_LINES=""
note() { OK_LINES="${OK_LINES}$1"$'\n'; }

echo "Gocha server inspection (read-only) $(date -u +%Y-%m-%dT%H:%M:%SZ)"
echo "prod=$PROD_PATH staging=$STAGING_PATH host=$APP_HOST staging_host=$STAGING_HOST"

section "1. OS, CPU, RAM, disk"
probe grep -E '^(PRETTY_NAME|VERSION_ID)=' /etc/os-release
probe uname -srm
echo "cpus: $(probe nproc)"
probe free -h
probe df -h -x tmpfs -x devtmpfs -x overlay
probe uptime
echo "-- block devices (a 'crypt' type means disk-level encryption)"
probe lsblk -o NAME,TYPE,FSTYPE,SIZE,MOUNTPOINT

section "2. Database"
MYSQL="$(mysql_cmd)"
if [[ -z "$MYSQL" ]]; then
  echo "no mysql/mariadb client found"
  note "WARN  database client not found"
else
  probe "$MYSQL" --version
  if sql "SELECT 1" >/dev/null 2>&1; then
    note "OK    root can reach the database over the unix socket without a password"
    echo "server version: $(sql "SELECT VERSION()")"
    echo "datadir: $(sql "SELECT @@datadir")"
    echo "-- encryption at rest (variables; ON/FORCE or a keyring/key-management plugin means encrypted)"
    sql "SHOW GLOBAL VARIABLES WHERE Variable_name IN ('innodb_encrypt_tables','innodb_encrypt_log','encrypt_binlog','encrypt_tmp_files','aria_encrypt_tables','default_table_encryption','innodb_redo_log_encrypt','innodb_undo_log_encrypt','have_ssl','require_secure_transport')"
    echo "-- key management / keyring plugins"
    sql "SELECT PLUGIN_NAME, PLUGIN_STATUS FROM information_schema.PLUGINS WHERE PLUGIN_NAME LIKE '%key%' OR PLUGIN_NAME LIKE '%encrypt%'"
    echo "-- databases and size in MB"
    sql "SELECT table_schema, ROUND(SUM(data_length + index_length) / 1048576, 1) FROM information_schema.tables GROUP BY table_schema"
    echo "-- accounts (name and host only)"
    sql "SELECT user, host FROM mysql.user ORDER BY user"
  else
    echo "root cannot connect over the socket without a password (set GOCHA_MYSQL_BIN or use /root/.my.cnf)"
    note "WARN  root socket login to the database failed: provision-staging.sh needs it"
  fi
fi
echo "-- backups: files in the usual places (names only; .gpg/.enc/.age means encrypted)"
for dir in /var/backups /root/backups /backup /backups /var/lib/automysqlbackup /home/backups; do
  if [[ -d "$dir" ]]; then
    echo "[$dir]"
    find "$dir" -maxdepth 3 -type f \( -name '*.sql*' -o -name '*.dump*' -o -name '*.gpg' -o -name '*.enc' -o -name '*.age' -o -name '*.tar*' \) \
      -printf '%TY-%Tm-%Td %10s %p\n' 2>/dev/null | sort | tail -n 15 || true
  fi
done
echo "-- backup jobs (cron lines that mention dump or backup, credentials masked)"
{
  crontab -l 2>/dev/null || true
  cat /etc/crontab /etc/cron.d/* 2>/dev/null || true
} | grep -iE 'dump|backup' | grep -v '^[[:space:]]*#' | redact || echo "(none found)"
for job in /etc/cron.daily/* /etc/cron.weekly/*; do
  case "$(basename "$job" | tr '[:upper:]' '[:lower:]')" in
    *backup* | *dump* | *mysql* | *maria*) echo "$job" ;;
  esac
done

section "3. PHP"
PHP_MM=""
if have php; then
  probe php -v
  PHP_MM="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true)"
  echo "-- CLI settings"
  php -i 2>/dev/null | grep -E '^(Loaded Configuration File|disable_functions|upload_max_filesize|post_max_size|memory_limit) ' || true
  echo "-- extensions we need (CLI)"
  PHP_MODS="$(php -m 2>/dev/null || true)"
  for ext in redis pcntl posix sockets pdo_mysql mbstring gd intl bcmath fileinfo; do
    if grep -qix "$ext" <<<"$PHP_MODS"; then echo "$ext: loaded"; else echo "$ext: MISSING"; fi
  done
  if grep -qix redis <<<"$PHP_MODS"; then
    note "OK    php redis extension loaded (CLI)"
  else
    note "TODO  php redis extension missing: provision-runtime.sh installs php$PHP_MM-redis (restarts php-fpm once)"
  fi
  if grep -qix pcntl <<<"$PHP_MODS"; then
    note "OK    pcntl loaded (CLI)"
  else
    note "WARN  pcntl missing in CLI: queue and Reverb cannot handle signals"
  fi
  CLI_DISABLED="$(php -i 2>/dev/null | grep -E '^disable_functions ' || true)"
  if grep -Eq 'proc_open|pcntl_signal|pcntl_alarm' <<<"$CLI_DISABLED"; then
    note "WARN  CLI disable_functions blocks proc_open or pcntl_*"
  fi
else
  echo "php not found"
  note "WARN  php not found"
fi
FPM_BIN="$(php_fpm_bin)"
if [[ -n "$FPM_BIN" ]]; then
  echo "-- FPM settings ($FPM_BIN)"
  FPM_INFO="$("$FPM_BIN" -i 2>/dev/null || true)"
  grep -E '^(Loaded Configuration File|disable_functions|upload_max_filesize|post_max_size|memory_limit|user_ini.filename|user_ini.cache_ttl) ' <<<"$FPM_INFO" || true
  FPM_DISABLED="$(grep -E '^disable_functions ' <<<"$FPM_INFO" || true)"
  if grep -q 'proc_open' <<<"$FPM_DISABLED"; then
    note "WARN  FPM disable_functions contains proc_open: voice conversion (1A-14) falls back to storing the original"
  else
    note "OK    proc_open is not disabled in FPM"
  fi
  if grep -Eq '^user_ini.filename => \.user\.ini' <<<"$FPM_INFO"; then
    note "OK    FPM reads .user.ini (Gocha's upload limits come from public/.user.ini)"
  else
    note "WARN  FPM user_ini.filename is not .user.ini: public/.user.ini will be ignored"
  fi
  FPM_MODS="$("$FPM_BIN" -m 2>/dev/null || true)"
  if grep -qix redis <<<"$FPM_MODS"; then
    echo "redis extension (FPM): loaded"
  else
    echo "redis extension (FPM): MISSING"
  fi
else
  echo "php-fpm binary not found"
fi
echo "-- FPM pools (name, user, socket, process manager, upload overrides)"
for pool in /etc/php/*/fpm/pool.d/*.conf; do
  [[ -f "$pool" ]] || continue
  echo "[$pool]"
  grep -E '^[[:space:]]*(\[[^]]+\]|user[[:space:]]*=|group[[:space:]]*=|listen[[:space:]]*=|pm(\.max_children)?[[:space:]]*=|php_(admin_)?(value|flag)\[(upload_max_filesize|post_max_size|memory_limit|disable_functions|open_basedir)\])' "$pool" || true
done
echo "-- which nginx sites use which FPM socket"
grep -RHn 'fastcgi_pass' "${GOCHA_NGINX_SITES_ENABLED:-/etc/nginx/sites-enabled}"/ /etc/nginx/conf.d/ 2>/dev/null | sed -E 's/[[:space:]]+/ /g' || true

section "4. Packages: redis, supervisor, ffmpeg"
for bin in redis-server redis-cli supervisord supervisorctl ffmpeg composer certbot dig python3 rsync; do
  if have "$bin"; then echo "$bin: $(command -v "$bin")"; else echo "$bin: NOT INSTALLED"; fi
done
have redis-server && probe redis-server --version
have supervisord && echo "supervisord $(probe supervisord --version)"
if have ffmpeg; then
  ffmpeg -hide_banner -version 2>/dev/null | head -n 1 || true
  ffmpeg -hide_banner -encoders 2>/dev/null | grep -E ' aac ' || echo "ffmpeg: native aac encoder NOT found"
  ffmpeg -hide_banner -decoders 2>/dev/null | grep -E ' (libopus|opus) ' || echo "ffmpeg: opus decoder NOT found"
  note "OK    ffmpeg installed"
else
  note "TODO  ffmpeg missing: provision-runtime.sh installs it"
fi
if have supervisorctl; then
  note "OK    supervisor installed"
else
  note "TODO  supervisor missing: provision-runtime.sh installs it"
fi

section "5. Redis"
if have redis-cli; then
  PING="$(redis-cli -h 127.0.0.1 ping 2>&1 || true)"
  echo "ping: $PING"
  case "$PING" in
    PONG)
      note "OK    redis answers on 127.0.0.1 without a password"
      echo "-- keys per database (Gocha will use 4 and 5, staging 6 and 7: they must be empty or Gocha's)"
      probe redis-cli -h 127.0.0.1 info keyspace
      echo "databases: $(redis-cli -h 127.0.0.1 config get databases 2>/dev/null | tail -n 1 || true)"
      echo "maxmemory: $(redis-cli -h 127.0.0.1 config get maxmemory 2>/dev/null | tail -n 1 || true)"
      echo "maxmemory-policy: $(redis-cli -h 127.0.0.1 config get maxmemory-policy 2>/dev/null | tail -n 1 || true)"
      probe redis-cli -h 127.0.0.1 info server | grep -E '^(redis_version|uptime_in_days)' || true
      ;;
    *NOAUTH* | *AUTH*)
      note "WARN  redis needs a password: put it in Gocha's .env as REDIS_PASSWORD before --apply"
      ;;
    *)
      note "TODO  redis not reachable on 127.0.0.1: provision-runtime.sh installs redis-server"
      ;;
  esac
else
  note "TODO  redis missing: provision-runtime.sh installs redis-server"
fi
if [[ -f /etc/redis/redis.conf ]]; then
  echo "-- /etc/redis/redis.conf (password masked)"
  grep -E '^(bind|protected-mode|port|databases|maxmemory|maxmemory-policy|appendonly|save|requirepass|unixsocket)\b' /etc/redis/redis.conf \
    | sed -E 's/^(requirepass)[[:space:]].*/\1 *** (set)/' || true
fi

section "6. Listening ports (ss -ltnp)"
probe ss -ltnp
for port in 8080 "$REVERB_PORT" "$STAGING_REVERB_PORT" 6379; do
  LISTEN="$(ss -H -ltnp "sport = :$port" 2>/dev/null || true)"
  if [[ -n "$LISTEN" ]]; then
    echo "port $port: IN USE -> $(sed -E 's/[[:space:]]+/ /g' <<<"$LISTEN" | head -n 3)"
  else
    echo "port $port: free"
  fi
done
if [[ -z "$(ss -H -ltn "sport = :$REVERB_PORT" 2>/dev/null || true)" ]]; then
  note "OK    port $REVERB_PORT is free for gocha-reverb"
else
  note "CHECK port $REVERB_PORT is in use: fine only if the owner is gocha-reverb (see above)"
fi
if [[ -z "$(ss -H -ltn "sport = :$STAGING_REVERB_PORT" 2>/dev/null || true)" ]]; then
  note "OK    port $STAGING_REVERB_PORT is free for gocha-staging-reverb"
else
  note "CHECK port $STAGING_REVERB_PORT is in use: fine only if the owner is gocha-staging-reverb"
fi
echo "-- processes that look like websocket or queue workers (Rydit's Reverb shows here)"
# shellcheck disable=SC2009
ps -eo pid,user,args 2>/dev/null | grep -E 'reverb:start|queue:work|horizon|websockets:serve|soketi' | grep -v grep | redact || echo "(none)"

section "7. Supervisor programs and services"
if have supervisorctl; then
  probe supervisorctl status
fi
for conf in "${GOCHA_SUPERVISOR_CONF_DIR:-/etc/supervisor/conf.d}"/*; do
  [[ -f "$conf" ]] || continue
  echo "[$conf]"
  grep -E '^[[:space:]]*(\[program:[^]]+\]|\[group:[^]]+\]|command[[:space:]]*=|directory[[:space:]]*=|user[[:space:]]*=|numprocs[[:space:]]*=)' "$conf" | redact || true
done
if have systemctl; then
  echo "-- systemd services of interest"
  systemctl list-units --type=service --all --no-pager --no-legend 2>/dev/null \
    | grep -iE 'reverb|queue|horizon|rydit|gocha|redis|supervisor|php|nginx|mysql|maria|certbot' || true
fi

section "8. nginx"
probe nginx -v
echo "-- enabled sites"
ls -l "${GOCHA_NGINX_SITES_ENABLED:-/etc/nginx/sites-enabled}"/ 2>/dev/null || true
echo "-- server blocks for gocha and rydit hosts (structure only)"
while IFS= read -r site; do
  [[ -n "$site" ]] || continue
  echo "[$site]"
  grep -nE '^[[:space:]]*(server[[:space:]]*\{|server_name|listen|root|location|proxy_pass|fastcgi_pass|include|client_max_body_size|return|ssl_certificate[[:space:]])' "$site" || true
done < <(grep -RlsiE 'server_name[^;]*(gocha|rydit)' "${GOCHA_NGINX_SITES_ENABLED:-/etc/nginx/sites-enabled}"/ /etc/nginx/conf.d/ 2>/dev/null | sort -u)
if grep -qs 'gocha-reverb-ws.conf' "${GOCHA_NGINX_SITES_AVAILABLE:-/etc/nginx/sites-available}/$APP_HOST" 2>/dev/null; then
  note "OK    $APP_HOST already includes Gocha's /ws snippet (provision-runtime.sh ran before)"
elif grep -RqsE 'location[^{]*/ws' "${GOCHA_NGINX_SITES_AVAILABLE:-/etc/nginx/sites-available}/$APP_HOST" 2>/dev/null; then
  note "WARN  $APP_HOST already has a /ws location that is not Gocha's: provision-runtime.sh will abort"
else
  note "OK    $APP_HOST has no /ws location yet"
fi
echo "-- certificates"
ls /etc/letsencrypt/live 2>/dev/null || echo "(no /etc/letsencrypt/live)"

section "9. Cron"
for user in root www-data; do
  echo "-- crontab of $user (credentials masked)"
  (crontab -u "$user" -l 2>/dev/null || echo "(none)") | grep -v '^[[:space:]]*$' | redact
done
echo "-- /etc/cron.d"
ls /etc/cron.d 2>/dev/null || true
ALL_CRON="$({ crontab -u root -l 2>/dev/null || true; crontab -u www-data -l 2>/dev/null || true; } | grep -v '^[[:space:]]*#' || true)"
if grep -F "cd $PROD_PATH && " <<<"$ALL_CRON" | grep -Fq 'schedule:run'; then
  note "OK    Gocha schedule:run cron exists"
else
  note "TODO  Gocha schedule:run cron is missing: provision-runtime.sh adds it (1A-17 needs it for sanctum:prune-expired)"
fi

section "10. Gocha directories"
echo "-- /var/www/html (names only; shows where Rydit lives)"
ls -l /var/www/html 2>/dev/null || true
for path in "$PROD_PATH" "$STAGING_PATH"; do
  echo "-- $path"
  if [[ ! -d "$path" ]]; then
    echo "does not exist"
    continue
  fi
  ls -ld "$path" "$path/storage" "$path/bootstrap/cache" "$path/public" 2>/dev/null || true
  if [[ -f "$path/storage/framework/down" ]]; then echo "MAINTENANCE MODE IS ON"; fi
  if [[ -f "$path/public/.user.ini" ]]; then
    echo "public/.user.ini: present"
  else
    echo "public/.user.ini: missing (arrives with the next deploy)"
  fi
  if [[ -f "$path/.env" ]]; then
    ls -l "$path/.env"
    echo "-- .env keys (names only, values masked)"
    env_key_names "$path/.env"
    echo "-- .env settings that are not secrets"
    env_safe_values "$path/.env"
  else
    echo ".env: missing"
  fi
  if [[ -f "$path/artisan" ]] && have php; then
    (cd "$path" && php artisan --version 2>&1 | head -n 1) || true
    echo "pending migrations: $( (cd "$path" && php artisan migrate:status --no-ansi 2>/dev/null | grep -Ec 'Pending[[:space:]]*$') || true)"
  fi
done
if [[ -f "$PROD_PATH/.env" ]]; then
  if grep -Eq '^QUEUE_CONNECTION=sync' "$PROD_PATH/.env" || ! grep -Eq '^QUEUE_CONNECTION=' "$PROD_PATH/.env"; then
    note "INFO  production QUEUE_CONNECTION is sync: BROADCAST_DRIVER must stay off reverb (hard gate)"
    if grep -Eq '^BROADCAST_DRIVER=reverb' "$PROD_PATH/.env"; then
      note "WARN  HARD GATE BROKEN: BROADCAST_DRIVER=reverb while the queue is sync"
    fi
  fi
fi

section "11. DNS for staging"
if have dig; then
  RESOLVED="$(dig +short A "$STAGING_HOST" 2>/dev/null | tr '\n' ' ')"
  echo "$STAGING_HOST A -> ${RESOLVED:-(nothing)}"
  if grep -qw "$SERVER_IP" <<<"$RESOLVED"; then
    note "OK    $STAGING_HOST points to $SERVER_IP"
  else
    note "TODO  $STAGING_HOST does not point to $SERVER_IP yet: provision-staging.sh will abort"
  fi
else
  echo "dig not installed (apt install dnsutils)"
  note "WARN  dig missing: provision-staging.sh needs it"
fi
echo "-- addresses on this machine"
probe hostname -I

section "SUMMARY: confirm every line before any --apply"
printf '%s' "$OK_LINES"
echo "Done. Nothing was changed."
