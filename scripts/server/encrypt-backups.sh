#!/usr/bin/env bash
# Nightly encrypted backup of Gocha (task 1A-19). Run ON the server as root:
#
#   bash scripts/server/encrypt-backups.sh                  # dry-run: checks + install plan
#   GOCHA_BACKUP_AGE_RECIPIENT=age1... bash scripts/server/encrypt-backups.sh --apply
#                                                           # installs the nightly timer (or cron)
#   bash scripts/server/encrypt-backups.sh --run            # dry-run of one backup
#   bash scripts/server/encrypt-backups.sh --run --apply    # one backup now (what the timer runs)
#
# One backup = Gocha's database only (dump) + storage/app/private, each streamed through gzip and
# age to the operator's PUBLIC key: no plaintext copy touches the disk and the private key never
# comes to this server. Keeps GOCHA_BACKUP_KEEP_DAYS days locally, then copies the run to the
# rclone remote in GOCHA_BACKUP_RCLONE_REMOTE when one is set. Runbook: docs/ops/encryption-at-rest.md
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/server/lib.sh
source "$SCRIPT_DIR/lib.sh"

CONFIG_FILE="${GOCHA_BACKUP_CONFIG:-/etc/gocha/encrypted-backup.env}"
INSTALL_DIR="${GOCHA_BACKUP_INSTALL_DIR:-/usr/local/lib/gocha-backup}"
SYSTEMD_DIR="${GOCHA_SYSTEMD_DIR:-/etc/systemd/system}"
CRON_FILE="${GOCHA_BACKUP_CRON_FILE:-/etc/cron.d/gocha-encrypted-backup}"
UNIT="gocha-encrypted-backup"
MYSQLDUMP_BIN="${GOCHA_MYSQLDUMP_BIN:-}"
MYSQL_BIN="${GOCHA_MYSQL_BIN:-}"
TAR_BIN="${GOCHA_TAR_BIN:-tar}"

usage() {
  sed -n '2,13p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
}

# A setting comes from the environment, else from the installed config file, else the default.
setting() {
  local name="$1" default="$2" value="${!1:-}"
  if [[ -z "$value" && -f "$CONFIG_FILE" ]]; then
    value="$(env_get "$CONFIG_FILE" "$name")"
  fi
  printf '%s' "${value:-$default}"
}

RUN_BACKUP=0
ARGS=()
for arg in "$@"; do
  if [[ "$arg" == "--run" ]]; then RUN_BACKUP=1; else ARGS+=("$arg"); fi
done
parse_mode ${ARGS[@]+"${ARGS[@]}"}
require_root

PROD_PATH="$(setting GOCHA_PROD_PATH /var/www/html/gocha)"
RECIPIENTS="$(setting GOCHA_BACKUP_AGE_RECIPIENT '')"
KEEP_DAYS="$(setting GOCHA_BACKUP_KEEP_DAYS 7)"
LOCAL_DIR="$(setting GOCHA_BACKUP_LOCAL_DIR /var/backups/gocha-encrypted)"
REMOTE="$(setting GOCHA_BACKUP_RCLONE_REMOTE '')"
WITH_MEDIA="$(setting GOCHA_BACKUP_MEDIA yes)"
WITH_PUBLIC="$(setting GOCHA_BACKUP_PUBLIC_MEDIA no)"
HOUR="$(setting GOCHA_BACKUP_HOUR 3)"
MINUTE="$(setting GOCHA_BACKUP_MINUTE 30)"

if [[ -z "$MYSQLDUMP_BIN" ]]; then
  if command -v mariadb-dump >/dev/null 2>&1; then MYSQLDUMP_BIN="mariadb-dump"; else MYSQLDUMP_BIN="mysqldump"; fi
fi
if [[ -z "$MYSQL_BIN" ]]; then
  if command -v mariadb >/dev/null 2>&1; then MYSQL_BIN="mariadb"; else MYSQL_BIN="mysql"; fi
fi

# ---------------------------------------------------------------------------------------
section "0. Preflight"

for path in "$PROD_PATH" "$LOCAL_DIR" "$CONFIG_FILE" "$INSTALL_DIR" "$CRON_FILE" "$SYSTEMD_DIR/$UNIT.service"; do
  refuse_rydit "$path"
done
refuse_rydit "$REMOTE"
[[ "$LOCAL_DIR" == /?* && "$LOCAL_DIR" != *..* ]] || die "GOCHA_BACKUP_LOCAL_DIR must be an absolute path: $LOCAL_DIR"
case "$LOCAL_DIR/" in
  "$PROD_PATH"/*) die "GOCHA_BACKUP_LOCAL_DIR must not be inside the app ($PROD_PATH)" ;;
esac
[[ "$KEEP_DAYS" =~ ^[0-9]+$ && "$KEEP_DAYS" -ge 1 ]] || die "GOCHA_BACKUP_KEEP_DAYS must be a whole number of days, 1 or more"
[[ "$HOUR" =~ ^[0-9]+$ && "$HOUR" -le 23 && "$MINUTE" =~ ^[0-9]+$ && "$MINUTE" -le 59 ]] \
  || die "GOCHA_BACKUP_HOUR / GOCHA_BACKUP_MINUTE out of range"

# Public keys only. A private age key here would defeat the point: refuse it loudly.
if grep -q 'AGE-SECRET-KEY' <<<"$RECIPIENTS"; then
  die "GOCHA_BACKUP_AGE_RECIPIENT holds an age PRIVATE key. Give the public key (age1...) only, and treat that private key as exposed."
fi
AGE_ARGS=()
for recipient in ${RECIPIENTS//,/ }; do
  [[ "$recipient" =~ ^age1[02-9ac-hj-np-z]{58}$ ]] || die "not an age public key: $recipient"
  AGE_ARGS+=(-r "$recipient")
done
[[ "${#AGE_ARGS[@]}" -gt 0 ]] || die "set GOCHA_BACKUP_AGE_RECIPIENT to the age public key(s) (age1..., comma separated)"
log "recipients: $((${#AGE_ARGS[@]} / 2)) age public key(s)"

[[ -f "$PROD_PATH/.env" ]] || die "$PROD_PATH/.env not found: is this the Gocha server?"
DB="$(env_get "$PROD_PATH/.env" DB_DATABASE)"
[[ "$DB" =~ ^[A-Za-z0-9_]+$ ]] || die "DB_DATABASE in $PROD_PATH/.env is missing or has unexpected characters"
refuse_rydit "$DB"
log "database: $DB (only this one is dumped)"

MEDIA_DIRS=""
if [[ "$WITH_MEDIA" == "yes" ]]; then MEDIA_DIRS="private"; fi
if [[ "$WITH_PUBLIC" == "yes" ]]; then MEDIA_DIRS="$MEDIA_DIRS public"; fi
for dir in $MEDIA_DIRS; do
  [[ -d "$PROD_PATH/storage/app/$dir" ]] || die "$PROD_PATH/storage/app/$dir not found"
done
log "media: ${MEDIA_DIRS:-none} (under $PROD_PATH/storage/app)"
log "local copies: $LOCAL_DIR, kept $KEEP_DAYS days"
if [[ -n "$REMOTE" ]]; then
  [[ "$REMOTE" == *:* ]] || die "GOCHA_BACKUP_RCLONE_REMOTE must look like remote:bucket/path"
  log "off-site: rclone remote $REMOTE"
else
  warn "no GOCHA_BACKUP_RCLONE_REMOTE: backups stay on this server only (a lost server loses them too)"
fi

missing_tools() {
  local tool
  for tool in age gzip "$TAR_BIN" "$MYSQLDUMP_BIN" "$MYSQL_BIN" sha256sum; do
    command -v "$tool" >/dev/null 2>&1 || printf '%s ' "$tool"
  done
  if [[ -n "$REMOTE" ]]; then command -v rclone >/dev/null 2>&1 || printf 'rclone '; fi
}

PARTIAL_DIR=""
partial_cleanup() {
  local rc=$?
  if [[ -n "$PARTIAL_DIR" ]]; then rm -rf -- "$PARTIAL_DIR"; fi
  if [[ "$rc" -ne 0 ]]; then printf 'ABORT: backup failed (exit %s): nothing was kept from this run\n' "$rc" >&2; fi
}

# ---------------------------------------------------------------------------------------
# One backup run.
run_backup() {
  local missing
  missing="$(missing_tools)"
  [[ -z "$missing" ]] || die "missing tools: $missing(apt install age; rclone from rclone.org)"
  if [[ -n "$REMOTE" ]] && ! grep -qx "${REMOTE%%:*}:" <<<"$(rclone listremotes)"; then
    die "rclone has no remote called ${REMOTE%%:*} (run rclone config as root)"
  fi
  "$MYSQL_BIN" --protocol=socket -uroot -N -B -e "SELECT 1" >/dev/null 2>&1 \
    || die "root cannot reach the database over the unix socket"

  local db_kb media_kb=0 dir need_kb free_kb
  db_kb="$("$MYSQL_BIN" --protocol=socket -uroot -N -B -e "SELECT COALESCE(ROUND(SUM(DATA_LENGTH + INDEX_LENGTH) / 1024), 0) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$DB'")"
  for dir in $MEDIA_DIRS; do
    media_kb=$((media_kb + $(du -sk "$PROD_PATH/storage/app/$dir" | awk '{ print $1 }')))
  done
  need_kb=$((db_kb + media_kb + 524288))
  dir="$LOCAL_DIR"
  while [[ ! -d "$dir" ]]; do dir="$(dirname "$dir")"; done
  free_kb="$(df -Pk "$dir" | awk 'NR == 2 { print $4 }')"
  log "size: database ~$((db_kb / 1024)) MB, media ~$((media_kb / 1024)) MB; free near $LOCAL_DIR: $((free_kb / 1024)) MB"
  [[ "$free_kb" -ge "$need_kb" ]] || die "not enough free space for one more backup (need about $((need_kb / 1024)) MB)"
  if [[ "$free_kb" -lt $((need_kb * (KEEP_DAYS + 1))) ]]; then
    warn "free space may not hold $KEEP_DAYS days of backups: lower GOCHA_BACKUP_KEEP_DAYS or free space"
  fi

  local name tmp final
  name="$(date -u +%Y%m%d-%H%M%S)"
  tmp="$LOCAL_DIR/$name.partial"
  final="$LOCAL_DIR/$name"

  section "Backup $name"
  if ! is_apply; then
    log "[dry-run] would write $final/ (mode 700):"
    log "    db-$DB.sql.gz.age      $MYSQLDUMP_BIN --single-transaction $DB | gzip | age -r ... (no lock on writes)"
    for dir in $MEDIA_DIRS; do
      log "    media-$dir.tar.gz.age  tar -C $PROD_PATH/storage/app $dir | gzip | age -r ..."
    done
    log "    SHA256SUMS, MANIFEST"
    log "[dry-run] would delete local runs older than $KEEP_DAYS days:"
    expired_runs | sed 's/^/    /'
    if [[ -n "$REMOTE" ]]; then log "[dry-run] would run: rclone copy $final $REMOTE/$name"; fi
    log "Dry-run finished. Nothing was changed."
    return 0
  fi

  umask 077
  mkdir -p "$LOCAL_DIR"
  chmod 700 "$LOCAL_DIR"
  if command -v flock >/dev/null 2>&1; then
    exec 9> "$LOCAL_DIR/.lock"
    flock -n 9 || die "another backup is running"
  fi
  mkdir "$tmp"
  # A failed run leaves nothing behind but its log line, and exits non-zero (the unit shows failed).
  PARTIAL_DIR="$tmp"
  trap partial_cleanup EXIT

  local started out
  started="$(date +%s)"
  out="$tmp/db-$DB.sql.gz.age"
  "$MYSQLDUMP_BIN" --protocol=socket -uroot --single-transaction --quick --skip-lock-tables \
    --routines --triggers --hex-blob --no-tablespaces --default-character-set=utf8mb4 "$DB" \
    | gzip -c | age "${AGE_ARGS[@]}" -o "$out"
  log "database: $(du -h "$out" | awk '{ print $1 }') in $(($(date +%s) - started)) s"

  for dir in $MEDIA_DIRS; do
    started="$(date +%s)"
    out="$tmp/media-$dir.tar.gz.age"
    # GNU tar exits 1 when a file changed while it was read (an upload during the backup): fine.
    { "$TAR_BIN" -C "$PROD_PATH/storage/app" -cf - "$dir" || [[ $? -eq 1 ]]; } \
      | gzip -c | age "${AGE_ARGS[@]}" -o "$out"
    log "media $dir: $(du -h "$out" | awk '{ print $1 }') in $(($(date +%s) - started)) s"
  done

  local file
  for file in "$tmp"/*.age; do
    [[ "$(head -c 21 "$file")" == "age-encryption.org/v1" ]] || die "$file does not start with an age header"
  done
  (cd "$tmp" && sha256sum -- *.age > SHA256SUMS)
  {
    echo "created_utc=$name"
    echo "host=$(hostname)"
    echo "database=$DB"
    echo "server=$("$MYSQL_BIN" --protocol=socket -uroot -N -B -e 'SELECT VERSION()')"
    echo "media=${MEDIA_DIRS:-none}"
    echo "recipients=${RECIPIENTS//,/ }"
    echo "restore=docs/ops/encryption-at-rest.md"
  } > "$tmp/MANIFEST"
  mv "$tmp" "$final"
  trap - EXIT
  log "saved: $final"

  local old
  while IFS= read -r old; do
    [[ -n "$old" ]] || continue
    rm -rf -- "$old"
    log "deleted expired: $old"
  done < <(expired_runs)
  # Leftovers of runs that died (power loss, kill -9).
  find "$LOCAL_DIR" -mindepth 1 -maxdepth 1 -type d -name '*.partial' -mmin +1440 -exec rm -rf -- {} + 2>/dev/null || true

  if [[ -n "$REMOTE" ]]; then
    started="$(date +%s)"
    rclone copy --no-traverse "$final" "$REMOTE/$name"
    log "uploaded to $REMOTE/$name in $(($(date +%s) - started)) s"
  fi
  date -u +%Y-%m-%dT%H:%M:%SZ > "$LOCAL_DIR/LAST_SUCCESS"
  log "Done."
}

# Local runs (YYYYMMDD-HHMMSS folders) older than KEEP_DAYS days. Nothing else is ever deleted.
expired_runs() {
  [[ -d "$LOCAL_DIR" ]] || return 0
  find "$LOCAL_DIR" -mindepth 1 -maxdepth 1 -type d \
    -name '[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]-[0-9][0-9][0-9][0-9][0-9][0-9]' \
    -mmin +$((KEEP_DAYS * 1440)) | sort
}

if [[ "$RUN_BACKUP" -eq 1 ]]; then
  run_backup
  exit 0
fi

# ---------------------------------------------------------------------------------------
# Install: the script, its config and a nightly timer (systemd) or cron line. Idempotent.
section "1. Install"

MISSING="$(missing_tools)"
if [[ " $MISSING " == *" age "* ]]; then
  if is_apply; then
    export DEBIAN_FRONTEND=noninteractive
    run apt-get install -y --no-install-recommends age
  else
    log "[dry-run] would run: apt-get install -y --no-install-recommends age"
  fi
  MISSING="${MISSING//age /}"
fi
[[ -z "$MISSING" ]] || die "missing tools: $MISSING(install them first; rclone from rclone.org, then rclone config)"

# Never adopt a unit or cron file that someone else wrote.
for file in "$SYSTEMD_DIR/$UNIT.service" "$SYSTEMD_DIR/$UNIT.timer" "$CRON_FILE"; do
  if [[ -f "$file" ]] && ! grep -q 'Managed by Gocha' "$file"; then
    die "$file exists and was not written by this script"
  fi
done

# Copy this script and lib.sh to a fixed place, so the timer does not depend on /root/gocha-server.
install_copy() {
  local src="$1" dest="$2" mode="$3"
  refuse_rydit "$dest"
  if [[ -f "$dest" ]] && cmp -s "$src" "$dest"; then
    log "unchanged: $dest"
  elif is_apply; then
    backup_file "$dest"
    mkdir -p "$(dirname "$dest")"
    install -m "$mode" -o root -g root "$src" "$dest"
    log "wrote: $dest"
  else
    log "[dry-run] would copy $src to $dest (mode $mode)"
  fi
}
install_copy "$SCRIPT_DIR/encrypt-backups.sh" "$INSTALL_DIR/encrypt-backups.sh" 755
install_copy "$SCRIPT_DIR/lib.sh" "$INSTALL_DIR/lib.sh" 644

install_file "$CONFIG_FILE" 600 root:root <<EOF
# Managed by Gocha scripts/server/encrypt-backups.sh (docs/ops/encryption-at-rest.md).
# Public keys only. The matching private key is never stored on this server.
GOCHA_PROD_PATH=$PROD_PATH
GOCHA_BACKUP_AGE_RECIPIENT=$RECIPIENTS
GOCHA_BACKUP_KEEP_DAYS=$KEEP_DAYS
GOCHA_BACKUP_LOCAL_DIR=$LOCAL_DIR
GOCHA_BACKUP_RCLONE_REMOTE=$REMOTE
GOCHA_BACKUP_MEDIA=$WITH_MEDIA
GOCHA_BACKUP_PUBLIC_MEDIA=$WITH_PUBLIC
GOCHA_BACKUP_HOUR=$HOUR
GOCHA_BACKUP_MINUTE=$MINUTE
EOF

COMMAND="$INSTALL_DIR/encrypt-backups.sh --run --apply"
if [[ -d /run/systemd/system || -n "${GOCHA_SYSTEMD_DIR:-}" ]]; then
  CHANGED=0
  install_file "$SYSTEMD_DIR/$UNIT.service" 644 root:root <<EOF
# Managed by Gocha scripts/server/encrypt-backups.sh (docs/ops/encryption-at-rest.md).
[Unit]
Description=Gocha encrypted backup (database + private media)
After=mariadb.service mysql.service

[Service]
Type=oneshot
Environment=GOCHA_BACKUP_CONFIG=$CONFIG_FILE
ExecStart=$COMMAND
Nice=10
IOSchedulingClass=idle
EOF
  CHANGED=$((CHANGED + LAST_CHANGED))
  install_file "$SYSTEMD_DIR/$UNIT.timer" 644 root:root <<EOF
# Managed by Gocha scripts/server/encrypt-backups.sh (docs/ops/encryption-at-rest.md).
[Unit]
Description=Nightly Gocha encrypted backup

[Timer]
OnCalendar=*-*-* $(printf '%02d:%02d' "$HOUR" "$MINUTE"):00
RandomizedDelaySec=10min
Persistent=true

[Install]
WantedBy=timers.target
EOF
  CHANGED=$((CHANGED + LAST_CHANGED))
  if [[ "$CHANGED" -gt 0 ]]; then run systemctl daemon-reload; fi
  run systemctl enable --now "$UNIT.timer"
  if [[ -f "$CRON_FILE" ]]; then
    backup_file "$CRON_FILE"
    run rm -f "$CRON_FILE"
  fi
else
  install_file "$CRON_FILE" 644 root:root <<EOF
# Managed by Gocha scripts/server/encrypt-backups.sh (docs/ops/encryption-at-rest.md).
$MINUTE $HOUR * * * root GOCHA_BACKUP_CONFIG=$CONFIG_FILE $COMMAND >> /var/log/$UNIT.log 2>&1
EOF
fi

section "2. Next"
log "Run one backup now and read its output:  $COMMAND"
log "Then rehearse a restore on another machine (runbook). Check later with:"
log "  systemctl list-timers $UNIT.timer; journalctl -u $UNIT -n 50; cat $LOCAL_DIR/LAST_SUCCESS"
if ! is_apply; then log "Dry-run finished. Nothing was changed."; fi
