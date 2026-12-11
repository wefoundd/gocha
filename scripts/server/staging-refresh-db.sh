#!/usr/bin/env bash
# Replace the STAGING database with a copy of PRODUCTION, to rehearse migrations (plan 7.1).
# Run ON the server as root:
#
#   bash scripts/server/staging-refresh-db.sh --dry-run   # prints the plan, changes nothing
#   bash scripts/server/staging-refresh-db.sh             # asks you to type the staging database name
#
# Production is only read (dump with --single-transaction: no locks, no file left on disk).
# Everything in the staging database is destroyed. After this, staging holds REAL USER DATA:
# keep its .env free of mail, SMS and push credentials (provision-staging.sh enforces that).
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/server/lib.sh
source "$SCRIPT_DIR/lib.sh"

PROD_PATH="${GOCHA_PROD_PATH:-/var/www/html/gocha}"
STAGING_PATH="${GOCHA_STAGING_PATH:-/var/www/html/gocha-staging}"
PHP_BIN="${GOCHA_PHP_BIN:-/usr/bin/php}"
MYSQL_BIN="${GOCHA_MYSQL_BIN:-}"
MYSQLDUMP_BIN="${GOCHA_MYSQLDUMP_BIN:-}"

usage() {
  sed -n '2,10p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
}

DRY=0
for arg in "$@"; do
  case "$arg" in
    --dry-run) DRY=1 ;;
    -h | --help) usage; exit 0 ;;
    *) die "unknown argument: $arg (use --dry-run or no argument)" ;;
  esac
done
if [[ "$DRY" -eq 0 ]]; then
  GOCHA_MODE="apply"
  [[ "$(id -u)" -eq 0 ]] || die "run as root on the server"
fi

if [[ -z "$MYSQL_BIN" ]]; then
  if command -v mariadb >/dev/null 2>&1; then MYSQL_BIN="mariadb"; else MYSQL_BIN="mysql"; fi
fi
if [[ -z "$MYSQLDUMP_BIN" ]]; then
  if command -v mariadb-dump >/dev/null 2>&1; then MYSQLDUMP_BIN="mariadb-dump"; else MYSQLDUMP_BIN="mysqldump"; fi
fi

PROD_ENV="$PROD_PATH/.env"
STAGING_ENV="$STAGING_PATH/.env"
[[ -f "$PROD_ENV" ]] || die "$PROD_ENV not found"
[[ -f "$STAGING_ENV" ]] || die "$STAGING_ENV not found (run provision-staging.sh first)"

PROD_DB="$(env_get "$PROD_ENV" DB_DATABASE)"
STAGING_DB="$(env_get "$STAGING_ENV" DB_DATABASE)"

# Guards: the target must be the staging database and nothing else, and staging must be silent.
[[ -n "$PROD_DB" && -n "$STAGING_DB" ]] || die "DB_DATABASE missing in one of the .env files"
[[ "$PROD_DB" =~ ^[A-Za-z0-9_]+$ && "$STAGING_DB" =~ ^[A-Za-z0-9_]+$ ]] || die "unexpected characters in a database name"
[[ "$PROD_DB" != "$STAGING_DB" ]] || die "staging and production use the same database: refusing"
case "$STAGING_DB" in
  *staging*) ;;
  *) die "the staging database name must contain 'staging': $STAGING_DB" ;;
esac
[[ "$(env_get "$STAGING_ENV" APP_ENV)" == "staging" ]] || die "$STAGING_ENV does not say APP_ENV=staging: refusing"
[[ "$(env_get "$STAGING_ENV" MAIL_MAILER)" == "log" ]] || die "staging MAIL_MAILER is not log: refusing (staging must not send mail)"
for key in RESEND_API_KEY FIREBASE_WEB_API_KEY; do
  [[ -z "$(env_get "$STAGING_ENV" "$key")" ]] || die "staging $key is set: refusing (staging must not send email or SMS)"
done
[[ "$(env_get "$STAGING_ENV" GOCHA_PUSH_ENABLED)" == "false" ]] || die "staging GOCHA_PUSH_ENABLED is not false: refusing (staging must not send push)"

section "Plan"
log "source (read only):   database '$PROD_DB' (production, $PROD_PATH)"
log "target (DESTROYED):   database '$STAGING_DB' (staging, $STAGING_PATH)"
log "steps: staging into maintenance mode, stop the staging workers, drop and recreate '$STAGING_DB',"
log "       copy '$PROD_DB' into it, empty device_push_tokens, start the workers, staging out of maintenance mode"
log "After the copy staging holds real user data. Uploaded media files are not copied."

if [[ "$DRY" -eq 1 ]]; then
  log "Dry-run finished. Nothing was changed."
  exit 0
fi

printf '\nType the staging database name (%s) to continue: ' "$STAGING_DB"
read -r ANSWER < "${GOCHA_CONFIRM_TTY:-/dev/tty}" || die "no terminal to confirm on"
[[ "$ANSWER" == "$STAGING_DB" ]] || die "confirmation did not match: nothing was changed"

artisan_staging() {
  if [[ -f "$STAGING_PATH/artisan" && -d "$STAGING_PATH/vendor" ]]; then
    (cd "$STAGING_PATH" && "$PHP_BIN" artisan "$@") || true
  fi
}
staging_programs() {
  local action="$1" name
  command -v supervisorctl >/dev/null 2>&1 || return 0
  for name in gocha-staging-queue gocha-staging-ai gocha-staging-reverb; do
    if [[ -f "$(supervisor_conf_path "$name")" ]]; then
      supervisorctl "$action" "$name:*" || true
    fi
  done
}
finish() {
  staging_programs start
  artisan_staging up
}

section "Copy"
trap finish EXIT
artisan_staging down --retry=30
staging_programs stop

# shellcheck disable=SC2016
printf 'DROP DATABASE IF EXISTS `%s`;\nCREATE DATABASE `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n' \
  "$STAGING_DB" "$STAGING_DB" | "$MYSQL_BIN" --protocol=socket -uroot
log "staging database emptied"

STARTED="$(date +%s)"
"$MYSQLDUMP_BIN" --protocol=socket -uroot --single-transaction --quick --skip-lock-tables \
  --routines --triggers --no-tablespaces "$PROD_DB" \
  | "$MYSQL_BIN" --protocol=socket -uroot "$STAGING_DB"
log "copied '$PROD_DB' into '$STAGING_DB' in $(($(date +%s) - STARTED)) seconds"

# Staging must never push to real devices: drop the copied push tokens (docs/design/push.md).
# The table only exists once production has the push migration.
HAS_PUSH_TOKENS="$("$MYSQL_BIN" --protocol=socket -uroot -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$STAGING_DB' AND table_name='device_push_tokens'")"
if [[ "$HAS_PUSH_TOKENS" == "1" ]]; then
  "$MYSQL_BIN" --protocol=socket -uroot "$STAGING_DB" -e 'TRUNCATE TABLE device_push_tokens'
  log "push tokens removed from staging"
fi

TABLES="$("$MYSQL_BIN" --protocol=socket -uroot -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$STAGING_DB'")"
log "tables in staging: $TABLES"

section "Done"
log "Staging now holds a copy of production. Rehearse the migration with a staging deploy:"
log "  GOCHA_DEPLOY_TARGET=staging GOCHA_SSH_KEY=... scripts/deploy-to-contabo.sh"
log "or on the server: cd $STAGING_PATH && php artisan migrate:status && time php artisan migrate --force"
