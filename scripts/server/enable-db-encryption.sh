#!/usr/bin/env bash
# Encrypt Gocha's MariaDB tables at rest (task 1A-19). Run ON the server as root:
#
#   bash scripts/server/enable-db-encryption.sh             # dry-run: checks and the exact plan
#   GOCHA_CONFIRM_DB_RESTART=yes bash scripts/server/enable-db-encryption.sh --apply
#
# Loads MariaDB's file_key_management plugin with a key file on this server, restarts MariaDB
# once (Rydit shares the server: its connections drop during the restart), then rebuilds only
# Gocha's tables with ENCRYPTED=YES. Rydit's tables are not rewritten. The ALTER step runs only
# once the key has been copied off the server (GOCHA_DB_KEY_BACKED_UP=yes).
# Optional and off by default because it is server-wide: GOCHA_DB_ENCRYPT_LOGS=yes also encrypts
# the redo log, temporary files and binary logs of every database.
# Idempotent: re-run after migrations add tables (no restart once the plugin is loaded).
# Runbook: docs/ops/encryption-at-rest.md
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/server/lib.sh
source "$SCRIPT_DIR/lib.sh"

PROD_PATH="${GOCHA_PROD_PATH:-/var/www/html/gocha}"
STAGING_PATH="${GOCHA_STAGING_PATH:-/var/www/html/gocha-staging}"
MYSQL_BIN="${GOCHA_MYSQL_BIN:-}"
KEY_DIR="${GOCHA_DB_KEY_DIR:-/etc/mysql/encryption}"
KEY_FILE="$KEY_DIR/keyfile"
CONF_DIR="${GOCHA_DB_CONF_DIR:-}"
DB_SERVICE="${GOCHA_DB_SERVICE:-}"
ENCRYPT_LOGS="${GOCHA_DB_ENCRYPT_LOGS:-no}"
KEY_BACKED_UP="${GOCHA_DB_KEY_BACKED_UP:-no}"
CONFIRM_RESTART="${GOCHA_CONFIRM_DB_RESTART:-no}"
DB_UID="${GOCHA_DB_OS_USER:-mysql}"

usage() {
  sed -n '2,15p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
}

parse_mode "$@"
require_root

if [[ -z "$MYSQL_BIN" ]]; then
  if command -v mariadb >/dev/null 2>&1; then MYSQL_BIN="mariadb"; else MYSQL_BIN="mysql"; fi
fi
sql() { "$MYSQL_BIN" --protocol=socket -uroot -N -B -e "$1"; }
indent() {
  local line
  while IFS= read -r line; do printf '%s%s\n' "$1" "$line"; done
}

# The statement each Gocha table gets. lock_wait_timeout makes the ALTER give up after 10 seconds
# instead of queueing behind a long transaction (a queued ALTER blocks every later query on the
# table). LOCK=NONE makes MariaDB refuse rather than block writes if it cannot rebuild online.
alter_sql() {
  # shellcheck disable=SC2016  # backticks are SQL identifier quotes
  printf 'SET SESSION lock_wait_timeout=10; ALTER TABLE `%s`.`%s` ENCRYPTED=YES, ALGORITHM=INPLACE, LOCK=NONE' "$1" "$2"
}

mysql_alternative() {
  cat <<EOF

This server runs MySQL ($1), not MariaDB. The file_key_management plugin does not exist in MySQL.
MySQL's equivalent, NOT automated by this script:
  - a keyring: component_keyring_file (MySQL 8.0.24+; the older keyring_file plugin is deprecated
    in 8.0 and removed in 8.4). It is set up with a manifest file next to mysqld and needs a
    restart, which drops Rydit's connections too.
  - per table: ALTER TABLE t ENCRYPTION='Y'. MySQL copies the table (ALGORITHM=COPY): writes to it
    are blocked until the copy ends. Plan a maintenance window for large tables.
  - per database: ALTER DATABASE <gocha db> DEFAULT ENCRYPTION='Y' (8.0.16+), so tables added by
    later migrations are encrypted too. Rydit's databases are not affected.
  - logs (server-wide): innodb_redo_log_encrypt, innodb_undo_log_encrypt, binlog_encryption.
  Same limit as MariaDB: the keyring file sits on this server.
See docs/ops/encryption-at-rest.md. Nothing was changed.
EOF
}

# ---------------------------------------------------------------------------------------
section "0. Preflight (read-only)"

refuse_rydit "$KEY_DIR"
command -v "$MYSQL_BIN" >/dev/null 2>&1 || die "no database client ($MYSQL_BIN) found (set GOCHA_MYSQL_BIN)"
sql "SELECT 1" >/dev/null 2>&1 || die "root cannot reach the database over the unix socket"

VERSION_STR="$(sql "SELECT VERSION()")"
log "server: $VERSION_STR"
if [[ "$VERSION_STR" != *MariaDB* ]]; then
  mysql_alternative "$VERSION_STR"
  exit 2
fi
[[ "$VERSION_STR" =~ ^([0-9]+)\.([0-9]+)\.([0-9]+) ]] || die "cannot parse the version: $VERSION_STR"
VERSION_NUM=$((BASH_REMATCH[1] * 10000 + BASH_REMATCH[2] * 100 + BASH_REMATCH[3]))
if [[ "$VERSION_NUM" -lt 100300 ]]; then
  die "MariaDB $VERSION_STR is too old for this script (needs 10.3 or later; upgrade first)"
fi
if [[ "$VERSION_NUM" -lt 100600 ]]; then
  warn "MariaDB $VERSION_STR is past end of life: encryption works, but plan an upgrade"
fi

VARS="$(sql "SHOW GLOBAL VARIABLES WHERE Variable_name IN ('datadir','innodb_file_per_table','innodb_encrypt_tables','innodb_encrypt_log','innodb_encryption_threads','encrypt_tmp_files','encrypt_binlog','log_bin','innodb_encrypt_temporary_tables','file_key_management_filename','innodb_online_alter_log_max_size')")"
var() { awk -F'\t' -v k="$1" '$1 == k { print $2 }' <<<"$VARS"; }
log "-- current settings"
indent '    ' <<<"$VARS"

[[ "$(var innodb_file_per_table)" == "ON" ]] \
  || die "innodb_file_per_table is OFF: tables in the shared system tablespace cannot be encrypted one by one"
case "$(var innodb_encrypt_tables)" in
  ON | FORCE) log "NOTE: innodb_encrypt_tables is $(var innodb_encrypt_tables): the server already encrypts all tables (set outside this script)" ;;
esac

# Which key-management plugin is loaded. Only one may be active; another one means someone else
# already manages encryption here and the owner decides.
PLUGINS="$(sql "SELECT PLUGIN_NAME, PLUGIN_STATUS FROM information_schema.PLUGINS WHERE PLUGIN_TYPE = 'ENCRYPTION'")"
PLUGIN_ACTIVE=0
if grep -Eiq $'^file_key_management\tACTIVE$' <<<"$PLUGINS"; then
  PLUGIN_ACTIVE=1
  log "file_key_management: ACTIVE (key file $(var file_key_management_filename))"
elif [[ -n "$PLUGINS" ]]; then
  die "another key-management plugin is loaded ($(tr '\t\n' ' ;' <<<"$PLUGINS")). Stop: the owner decides."
else
  log "file_key_management: not loaded"
fi

# Gocha's databases: production, plus staging when it exists (after a refresh it holds real data).
DATABASES=""
add_database() {
  local db="$1" label="$2"
  [[ "$db" =~ ^[A-Za-z0-9_]+$ ]] || die "unexpected characters in the $label database name: $db"
  refuse_rydit "$db"
  if [[ -z "$(sql "SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '$db'")" ]]; then
    die "the $label database '$db' does not exist on this server"
  fi
  DATABASES="$DATABASES $db"
  log "$label database: $db"
}
refuse_rydit "$PROD_PATH"
[[ -f "$PROD_PATH/.env" ]] || die "$PROD_PATH/.env not found: is this the Gocha server?"
PROD_DB="$(env_get "$PROD_PATH/.env" DB_DATABASE)"
[[ -n "$PROD_DB" ]] || die "DB_DATABASE missing in $PROD_PATH/.env"
add_database "$PROD_DB" production
if [[ -f "$STAGING_PATH/.env" ]]; then
  refuse_rydit "$STAGING_PATH"
  STAGING_DB="$(env_get "$STAGING_PATH/.env" DB_DATABASE)"
  if [[ "$STAGING_DB" == *staging* && "$STAGING_DB" != "$PROD_DB" ]]; then
    add_database "$STAGING_DB" staging
  else
    warn "staging .env names database '$STAGING_DB' (no 'staging' in it): skipped"
  fi
fi

# Every base table of Gocha's databases: name, engine, MB, already encrypted.
TODO=""
LARGEST=0
log "-- tables (database, table, engine, MB, encrypted)"
for db in $DATABASES; do
  ROWS="$(sql "SELECT TABLE_SCHEMA, TABLE_NAME, ENGINE, ROUND((DATA_LENGTH + INDEX_LENGTH) / 1048576, 1), IF(LOWER(CREATE_OPTIONS) LIKE '%encrypted%yes%', 'yes', 'no'), DATA_LENGTH + INDEX_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$db' AND TABLE_TYPE = 'BASE TABLE' ORDER BY DATA_LENGTH + INDEX_LENGTH DESC")"
  [[ -n "$ROWS" ]] || { warn "database $db has no tables"; continue; }
  while IFS=$'\t' read -r schema table engine mb encrypted bytes; do
    printf '    %-20s %-40s %-8s %8s MB  %s\n' "$schema" "$table" "$engine" "$mb" "$encrypted"
    if [[ "$engine" != "InnoDB" ]]; then
      warn "$schema.$table uses $engine: not encrypted by this script (convert it to InnoDB first)"
      continue
    fi
    if [[ "$encrypted" == "yes" ]]; then continue; fi
    TODO="$TODO $schema.$table"
    if [[ "$bytes" -gt "$LARGEST" ]]; then LARGEST="$bytes"; fi
  done <<<"$ROWS"
done
TODO_COUNT="$(wc -w <<<"$TODO" | tr -d ' ')"
log "tables to encrypt: $TODO_COUNT (largest $((LARGEST / 1048576)) MB)"

# An online rebuild writes a full new copy of the table, plus a log of the writes made meanwhile.
DATADIR="${GOCHA_DB_DATADIR:-$(var datadir)}"
NEED_KB=$((LARGEST * 3 / 2 / 1024 + 1048576))
if [[ -d "$DATADIR" ]]; then
  FREE_KB="$(df -Pk "$DATADIR" | awk 'NR == 2 { print $4 }')"
  log "free space on $DATADIR: $((FREE_KB / 1024)) MB, needed: $((NEED_KB / 1024)) MB (1.5 x largest table + 1 GB)"
  if [[ "$FREE_KB" -lt "$NEED_KB" ]]; then
    if is_apply; then die "not enough free disk space for the table rebuilds"; fi
    warn "not enough free disk space for the table rebuilds"
  fi
else
  if is_apply; then die "datadir $DATADIR not found: cannot check free space (set GOCHA_DB_DATADIR)"; fi
  warn "datadir $DATADIR not found here: free space not checked"
fi
log "innodb_online_alter_log_max_size: $(var innodb_online_alter_log_max_size) bytes (an ALTER fails safely if more writes arrive meanwhile; re-run)"

# The key file. Never overwritten: a new key would make every encrypted table unreadable.
KEY_STATE="missing"
if [[ "$PLUGIN_ACTIVE" -eq 1 && -n "$(var file_key_management_filename)" ]]; then
  KEY_FILE="$(var file_key_management_filename)"
fi
if [[ -e "$KEY_FILE" ]]; then
  [[ -r "$KEY_FILE" ]] || die "$KEY_FILE exists but is not readable by this user (run as root)"
  grep -Eq '^1;[0-9A-Fa-f]{64}$' "$KEY_FILE" || die "$KEY_FILE has no key 1 in the form 1;<64 hex characters>: fix by hand"
  KEY_STATE="present"
  log "key file $KEY_FILE: present, key id 1 found (content not shown)"
  KEY_MODE="$(stat -c '%a %U' "$KEY_FILE" 2>/dev/null || stat -f '%Lp %Su' "$KEY_FILE")"
  [[ "$KEY_MODE" == "600 $DB_UID" || "$KEY_MODE" == "400 $DB_UID" ]] || warn "$KEY_FILE is '$KEY_MODE', expected '600 $DB_UID'"
else
  log "key file $KEY_FILE: missing (will be created)"
fi

# The config snippet: which directory MariaDB reads, and which service to restart.
if [[ -z "$CONF_DIR" ]]; then
  for dir in /etc/mysql/mariadb.conf.d /etc/mysql/conf.d /etc/my.cnf.d; do
    if [[ -d "$dir" ]]; then CONF_DIR="$dir"; break; fi
  done
fi
[[ -n "$CONF_DIR" ]] || CONF_DIR="/etc/mysql/mariadb.conf.d"
refuse_rydit "$CONF_DIR"
CONF_FILE="$CONF_DIR/99-gocha-encryption.cnf"
if [[ -z "$DB_SERVICE" ]]; then
  if systemctl cat mariadb.service >/dev/null 2>&1; then DB_SERVICE="mariadb"; else DB_SERVICE="mysql"; fi
fi

CONF_CONTENT="# Managed by Gocha scripts/server/enable-db-encryption.sh (docs/ops/encryption-at-rest.md).
# Do NOT remove while any table is ENCRYPTED=YES (those tables become unreadable) or while the log
# settings below are ON (MariaDB will not start at all). Undo in the runbook's order.
[mariadb]
plugin_load_add = file_key_management
file_key_management_filename = $KEY_FILE
# Only tables altered with ENCRYPTED=YES are encrypted (Gocha's). Other databases are not rewritten."
if [[ "$ENCRYPT_LOGS" == "yes" ]]; then
  CONF_CONTENT="$CONF_CONTENT
# Server-wide, approved by the owner: redo log, temporary files and binary logs of EVERY database.
# From now on MariaDB (Rydit included) cannot start without the key file.
innodb_encrypt_log = ON
encrypt_tmp_files = ON
encrypt_binlog = ON"
  if [[ -n "$(var innodb_encrypt_temporary_tables)" ]]; then
    CONF_CONTENT="$CONF_CONTENT
innodb_encrypt_temporary_tables = ON"
  fi
fi

NEED_RESTART=0
WRITE_CONF=1
if [[ "$PLUGIN_ACTIVE" -eq 1 ]]; then
  if [[ ! -f "$CONF_FILE" ]]; then
    WRITE_CONF=0
    log "the plugin is configured outside this script: no config change, no restart"
    if [[ "$ENCRYPT_LOGS" == "yes" ]]; then
      warn "GOCHA_DB_ENCRYPT_LOGS=yes ignored: add the log settings to the existing config by hand"
    fi
  elif [[ "$(cat "$CONF_FILE")" == "$CONF_CONTENT" ]]; then
    WRITE_CONF=0
    log "$CONF_FILE is up to date: no restart"
  else
    NEED_RESTART=1
  fi
else
  NEED_RESTART=1
fi

log "-- who is connected now (user, database, connections): all of them drop during a restart"
sql "SELECT USER, IFNULL(DB, '-'), COUNT(*) FROM information_schema.PROCESSLIST GROUP BY USER, DB ORDER BY USER" | sed 's/^/    /' || true

# ---------------------------------------------------------------------------------------
section "1. Plan"

STEP=1
if [[ "$KEY_STATE" == "missing" ]]; then
  log "$STEP. create $KEY_DIR (mode 750, owner $DB_UID) and $KEY_FILE (mode 600, owner $DB_UID)"
  log "   holding one line '1;<64 hex characters>' from openssl rand -hex 32. The key is never printed."
  STEP=$((STEP + 1))
fi
if [[ "$WRITE_CONF" -eq 1 ]]; then
  log "$STEP. write $CONF_FILE (mode 644, owner root):"
  indent '    | ' <<<"$CONF_CONTENT"
  log "   then check with my_print_defaults that MariaDB reads it (removed again if not)"
  if [[ "$ENCRYPT_LOGS" == "yes" ]]; then
    log "   WARNING: with the log settings MariaDB, Rydit included, cannot start without the key file."
  fi
  STEP=$((STEP + 1))
fi
if [[ "$NEED_RESTART" -eq 1 ]]; then
  log "$STEP. systemctl restart $DB_SERVICE"
  log "   IMPACT: the database server is SHARED WITH RYDIT. Every Rydit and Gocha connection drops,"
  log "   and both apps answer errors for the restart (usually 5 to 30 seconds). If MariaDB does not"
  log "   come back, this script removes $CONF_FILE and starts it again, then stops."
  STEP=$((STEP + 1))
fi
log "$STEP. STOP until the key is copied off this server (Infisical + an offline copy), then re-run"
log "   with GOCHA_DB_KEY_BACKED_UP=yes. Without the key the encrypted tables cannot be read again."
STEP=$((STEP + 1))
log "$STEP. rebuild Gocha's tables one at a time, online (reads and writes go on; Rydit's tables untouched):"
for item in $TODO; do
  log "    $(alter_sql "${item%%.*}" "${item#*.}");"
done
[[ -n "$TODO" ]] || log "    (none: every InnoDB table is already ENCRYPTED=YES)"
STEP=$((STEP + 1))
log "$STEP. verify in information_schema.INNODB_TABLESPACES_ENCRYPTION (ENCRYPTION_SCHEME = 1)"

if ! is_apply; then
  log ""
  log "Dry-run finished. Nothing was changed."
  log "To apply: GOCHA_CONFIRM_DB_RESTART=yes bash $0 --apply"
  exit 0
fi

# ---------------------------------------------------------------------------------------
section "2. Apply"

if [[ "$CONFIRM_RESTART" != "yes" ]]; then
  die "refusing --apply: set GOCHA_CONFIRM_DB_RESTART=yes once the owner has approved the MariaDB restart (impact above: Rydit's connections drop too)"
fi

if [[ "$NEED_RESTART" -eq 1 ]]; then
  printf '\nThis restarts %s, which Rydit also uses. Type RESTART to continue: ' "$DB_SERVICE"
  read -r ANSWER < "${GOCHA_CONFIRM_TTY:-/dev/tty}" || die "no terminal to confirm on"
  [[ "$ANSWER" == "RESTART" ]] || die "confirmation did not match: nothing was changed"
fi

if [[ "$KEY_STATE" == "missing" ]]; then
  install -d -m 750 -o "$DB_UID" -g "$DB_UID" "$KEY_DIR"
  (
    umask 077
    # printf is a shell builtin: the key never appears in a process list.
    printf '1;%s\n' "$(openssl rand -hex 32)" > "$KEY_FILE.tmp"
  )
  chown "$DB_UID:$DB_UID" "$KEY_FILE.tmp"
  chmod 600 "$KEY_FILE.tmp"
  mv "$KEY_FILE.tmp" "$KEY_FILE"
  log "created $KEY_FILE (600, $DB_UID)"
fi

remove_conf() {
  if [[ -f "$GOCHA_BACKUP_DIR$CONF_FILE" ]]; then
    cp -a "$GOCHA_BACKUP_DIR$CONF_FILE" "$CONF_FILE"
    log "restored the previous $CONF_FILE"
  else
    rm -f "$CONF_FILE"
    log "removed $CONF_FILE"
  fi
}

db_up() {
  local tries=0
  while [[ "$tries" -lt 60 ]]; do
    if sql "SELECT 1" >/dev/null 2>&1; then return 0; fi
    tries=$((tries + 1))
    sleep 1
  done
  return 1
}

if [[ "$WRITE_CONF" -eq 1 ]]; then
  install_file "$CONF_FILE" 644 root:root <<<"$CONF_CONTENT"
  if command -v my_print_defaults >/dev/null 2>&1; then
    if ! grep -q -- '--plugin[-_]load[-_]add=file_key_management' <<<"$(my_print_defaults --mysqld mariadb 2>/dev/null || true)"; then
      remove_conf
      die "MariaDB does not read $CONF_FILE (check !includedir in /etc/mysql/my.cnf; set GOCHA_DB_CONF_DIR)"
    fi
    log "my_print_defaults: MariaDB reads $CONF_FILE"
  else
    warn "my_print_defaults not found: cannot check that MariaDB reads $CONF_FILE before the restart"
  fi
fi

if [[ "$NEED_RESTART" -eq 1 ]]; then
  log "restarting $DB_SERVICE (Rydit and Gocha connections drop now)"
  STARTED="$(date +%s)"
  if ! systemctl restart "$DB_SERVICE" || ! db_up; then
    warn "$DB_SERVICE did not come back: rolling back the config"
    journalctl -u "$DB_SERVICE" -n 30 --no-pager >&2 || true
    remove_conf
    systemctl restart "$DB_SERVICE" || true
    if db_up; then
      die "rolled back: $DB_SERVICE runs again with the previous config. Read the log above."
    fi
    die "$DB_SERVICE is DOWN after the rollback (Rydit and Gocha are down): fix by hand now (backups: $GOCHA_BACKUP_DIR)"
  fi
  log "$DB_SERVICE is back after $(($(date +%s) - STARTED)) seconds"
  if [[ -z "$(sql "SELECT 1 FROM information_schema.PLUGINS WHERE PLUGIN_NAME = 'FILE_KEY_MANAGEMENT' AND PLUGIN_STATUS = 'ACTIVE'")" ]]; then
    remove_conf
    die "the server is up but file_key_management did not load (see journalctl -u $DB_SERVICE). Config removed; nothing is encrypted."
  fi
  log "file_key_management: ACTIVE"
fi

if [[ "$KEY_BACKED_UP" != "yes" ]]; then
  log ""
  log "STOP: copy $KEY_FILE off this server now (Infisical + an offline copy), then re-run with"
  log "      GOCHA_DB_KEY_BACKED_UP=yes GOCHA_CONFIRM_DB_RESTART=yes ... --apply  (no restart this time)."
  exit 0
fi

FAILED=""
for item in $TODO; do
  STARTED="$(date +%s)"
  if sql "$(alter_sql "${item%%.*}" "${item#*.}")" >/dev/null; then
    log "encrypted: $item ($(($(date +%s) - STARTED)) s)"
  else
    warn "ALTER failed for $item (re-run later; a busy table or a long transaction is the usual cause)"
    FAILED="$FAILED $item"
  fi
done

section "3. Verify"
for db in $DATABASES; do
  # Unencrypted tablespaces are not listed in INNODB_TABLESPACES_ENCRYPTION, hence the LEFT JOIN.
  sql "SELECT t.TABLE_NAME, IFNULL(e.ENCRYPTION_SCHEME, 0) FROM information_schema.TABLES t LEFT JOIN information_schema.INNODB_TABLESPACES_ENCRYPTION e ON e.NAME = CONCAT(t.TABLE_SCHEMA, '/', t.TABLE_NAME) WHERE t.TABLE_SCHEMA = '$db' AND t.ENGINE = 'InnoDB' AND t.TABLE_TYPE = 'BASE TABLE' ORDER BY t.TABLE_NAME" \
    | awk -F'\t' -v db="$db" '{ if ($2 == 1) ok++; else { bad++; print "    NOT encrypted: " db "." $1 } } END { printf "    %s: %d InnoDB tables encrypted, %d not\n", db, ok, bad }'
done
if [[ -n "$FAILED" ]]; then
  die "some tables were not encrypted:$FAILED"
fi
log "Done. Re-run after every migration that adds tables, and after staging-refresh-db.sh."
