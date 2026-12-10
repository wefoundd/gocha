#!/usr/bin/env bash
# Shared helpers for scripts/server/*.sh. Sourced, never executed.
# These scripts run ON the server as root (see docs/ops/server-runtime.md). They never open SSH.
# shellcheck shell=bash
# shellcheck disable=SC2034  # variables here are used by the scripts that source this file

GOCHA_MODE="${GOCHA_MODE:-dry-run}"
GOCHA_TS="${GOCHA_TS:-$(date +%Y%m%d-%H%M%S)}"
GOCHA_BACKUP_ROOT="${GOCHA_BACKUP_ROOT:-/var/backups/gocha-runtime}"
GOCHA_BACKUP_DIR="$GOCHA_BACKUP_ROOT/$GOCHA_TS"

NGINX_SITES_AVAILABLE="${GOCHA_NGINX_SITES_AVAILABLE:-/etc/nginx/sites-available}"
NGINX_SITES_ENABLED="${GOCHA_NGINX_SITES_ENABLED:-/etc/nginx/sites-enabled}"
NGINX_SNIPPETS="${GOCHA_NGINX_SNIPPETS:-/etc/nginx/snippets}"
SUPERVISOR_CONF_DIR="${GOCHA_SUPERVISOR_CONF_DIR:-/etc/supervisor/conf.d}"
SUPERVISOR_LOG_DIR="${GOCHA_SUPERVISOR_LOG_DIR:-/var/log/supervisor}"
RUN_USER="${GOCHA_RUN_USER:-www-data}"

LAST_CHANGED=0
WARNINGS=0

log() { printf '%s\n' "$*"; }
section() { printf '\n== %s ==\n' "$*"; }
warn() {
  WARNINGS=$((WARNINGS + 1))
  printf 'WARN: %s\n' "$*" >&2
}
die() {
  printf 'ABORT: %s\n' "$*" >&2
  exit 1
}

is_apply() { [[ "$GOCHA_MODE" == "apply" ]]; }

# parse_mode "$@": --dry-run (default) or --apply. Anything else is an error.
parse_mode() {
  local arg
  for arg in "$@"; do
    case "$arg" in
      --apply) GOCHA_MODE="apply" ;;
      --dry-run) GOCHA_MODE="dry-run" ;;
      -h | --help) usage; exit 0 ;;
      *) die "unknown argument: $arg (use --dry-run or --apply)" ;;
    esac
  done
  if is_apply; then
    log "MODE: apply (changes will be made; backups in $GOCHA_BACKUP_DIR)"
  else
    log "MODE: dry-run (nothing is changed; re-run with --apply)"
  fi
}

require_root() {
  if [[ "$(id -u)" -ne 0 ]]; then
    if is_apply; then
      die "run as root on the server"
    fi
    warn "not root: some checks will be incomplete"
  fi
}

# Run a command in apply mode, print it in dry-run. Never pass a secret as an argument.
run() {
  if is_apply; then
    log "+ $*"
    "$@"
  else
    log "[dry-run] would run: $*"
  fi
}

# The hard rule: nothing that belongs to Rydit is ever written, moved or removed.
refuse_rydit() {
  local lowered
  lowered="$(printf '%s' "$1" | tr '[:upper:]' '[:lower:]')"
  case "$lowered" in
    *rydit*) die "refusing to touch a Rydit path or program: $1" ;;
  esac
}

backup_file() {
  local path="$1"
  refuse_rydit "$path"
  [[ -e "$path" ]] || return 0
  if is_apply; then
    mkdir -p "$GOCHA_BACKUP_DIR$(dirname "$path")"
    chmod 700 "$GOCHA_BACKUP_ROOT" "$GOCHA_BACKUP_DIR"
    cp -a "$path" "$GOCHA_BACKUP_DIR$path"
    log "backup: $path -> $GOCHA_BACKUP_DIR$path"
  else
    log "[dry-run] would back up $path to $GOCHA_BACKUP_DIR$path"
  fi
}

# install_file DEST MODE OWNER:GROUP [secret]   (content on stdin)
# Writes only when the content differs. Backs the old file up first. Sets LAST_CHANGED.
install_file() {
  local dest="$1" mode="$2" owner="$3" secret="${4:-}" tmp
  refuse_rydit "$dest"
  tmp="$(mktemp)"
  cat > "$tmp"
  LAST_CHANGED=0
  if [[ -f "$dest" ]] && cmp -s "$tmp" "$dest"; then
    log "unchanged: $dest"
    rm -f "$tmp"
    return 0
  fi
  LAST_CHANGED=1
  if is_apply; then
    backup_file "$dest"
    mkdir -p "$(dirname "$dest")"
    install -m "$mode" -o "${owner%%:*}" -g "${owner##*:}" "$tmp" "$dest"
    log "wrote: $dest"
  else
    log "[dry-run] would write $dest (mode $mode, owner $owner)"
    if [[ -z "$secret" ]]; then
      if [[ -f "$dest" ]]; then
        diff -u "$dest" "$tmp" | sed 's/^/    /' || true
      else
        sed 's/^/    | /' "$tmp"
      fi
    else
      log "    (content not shown: it holds secrets)"
    fi
  fi
  rm -f "$tmp"
}

# --- small readers -----------------------------------------------------------------------

env_has() { [[ -f "$1" ]] && grep -Eq "^$2=" "$1"; }

# Value of KEY in a dotenv file, without surrounding quotes. Empty when missing.
env_get() {
  local value=""
  if [[ -f "$1" ]]; then
    value="$(grep -E "^$2=" "$1" | tail -n 1 | cut -d= -f2- || true)"
  fi
  value="${value%\"}"
  value="${value#\"}"
  value="${value%\'}"
  value="${value#\'}"
  printf '%s' "$value"
}

rand_hex() { openssl rand -hex "$1"; }

pkg_installed() { dpkg -s "$1" 2>/dev/null | grep -q '^Status: install ok installed'; }

# --- ports -------------------------------------------------------------------------------

port_listeners() { ss -H -ltn "sport = :$1" 2>/dev/null || true; }

port_in_use() { [[ -n "$(port_listeners "$1")" ]]; }

# True when every listener on the port is bound to loopback.
port_loopback_only() {
  local addrs
  addrs="$(port_listeners "$1" | awk '{print $4}')"
  [[ -n "$addrs" ]] || return 1
  ! grep -Evq '^(127\.|\[::1\])' <<<"$addrs"
}

# --- services ----------------------------------------------------------------------------

svc() {
  local action="$1" name="$2"
  if [[ -d /run/systemd/system ]]; then
    run systemctl "$action" "$name"
  else
    run service "$name" "$action"
  fi
}

# --- supervisor --------------------------------------------------------------------------

supervisor_conf_path() { printf '%s/%s.conf' "$SUPERVISOR_CONF_DIR" "$1"; }

# Abort when a program of this name is already defined in a file that is not ours.
supervisor_name_is_ours() {
  local name="$1" ours hit
  ours="$(supervisor_conf_path "$name")"
  [[ -d "$SUPERVISOR_CONF_DIR" ]] || return 0
  while IFS= read -r hit; do
    [[ -z "$hit" || "$hit" == "$ours" ]] && continue
    die "supervisor program '$name' is already defined in $hit (not created by this script)"
  done < <(grep -ls "^\[program:$name\]" "$SUPERVISOR_CONF_DIR"/* 2>/dev/null || true)
}

# write_supervisor_program NAME DIRECTORY NUMPROCS STOPWAITSECS COMMAND...
write_supervisor_program() {
  local name="$1" directory="$2" numprocs="$3" stopwait="$4"
  shift 4
  case "$name" in
    gocha-*) ;;
    *) die "supervisor program names must start with gocha-: $name" ;;
  esac
  supervisor_name_is_ours "$name"
  install_file "$(supervisor_conf_path "$name")" 644 root:root <<EOF
; Managed by Gocha scripts/server (docs/ops/server-runtime.md). Edit the script, not this file.
[program:$name]
process_name=%(program_name)s_%(process_num)02d
command=$*
directory=$directory
user=$RUN_USER
numprocs=$numprocs
autostart=true
autorestart=true
startsecs=3
startretries=5
stopasgroup=true
killasgroup=true
stopwaitsecs=$stopwait
redirect_stderr=true
stdout_logfile=$SUPERVISOR_LOG_DIR/$name.log
stdout_logfile_maxbytes=10MB
stdout_logfile_backups=5
EOF
}

# Load new or changed definitions for the named programs only. Other programs are not touched:
# `supervisorctl update NAME...` limits the update to those groups.
supervisor_update() {
  run supervisorctl reread
  run supervisorctl update "$@"
}

# Wait until every process of the program is RUNNING.
supervisor_wait_running() {
  local name="$1" tries=0 status
  is_apply || return 0
  while [[ "$tries" -lt 20 ]]; do
    status="$(supervisorctl status "$name:*" 2>&1 || true)"
    if [[ -n "$status" ]] && ! grep -vq 'RUNNING' <<<"$status"; then
      log "running: $name"
      return 0
    fi
    tries=$((tries + 1))
    sleep 1
  done
  warn "$name is not RUNNING:"
  supervisorctl status "$name:*" >&2 || true
  tail -n 20 "$SUPERVISOR_LOG_DIR/$name.log" >&2 2>/dev/null || true
  return 1
}

# --- nginx -------------------------------------------------------------------------------

# The websocket proxy for one Reverb port. Only the Pusher client path /ws/app/... is proxied.
# Everything else under /ws/ (above all /ws/apps/*, Reverb's publish API) answers 404.
nginx_ws_locations() {
  local port="$1"
  cat <<EOF
# Managed by Gocha scripts/server (docs/ops/server-runtime.md).
# wss://<host>/ws/app/<key> -> Reverb on 127.0.0.1:$port as /app/<key>. The /ws prefix is stripped.
location ^~ /ws/app/ {
    proxy_pass http://127.0.0.1:$port/app/;
    proxy_http_version 1.1;
    proxy_set_header Upgrade \$http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host \$host;
    proxy_set_header X-Real-IP \$remote_addr;
    proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto \$scheme;
    proxy_connect_timeout 5s;
    proxy_read_timeout 120s;
    proxy_send_timeout 120s;
    proxy_buffering off;
    access_log off;
}

# Reverb's publish API (/apps/*) and anything else under /ws/ is never exposed.
location ^~ /ws/ {
    return 404;
}

location = /ws {
    return 404;
}
EOF
}

# nginx_reload_or_rollback RESTORE_FUNCTION
# Tests the config. On failure calls the restore function, tests again and aborts.
nginx_reload_or_rollback() {
  local restore="$1"
  is_apply || {
    log "[dry-run] would run: nginx -t, then reload nginx (restore the backup if the test fails)"
    return 0
  }
  if nginx -t; then
    svc reload nginx
    log "nginx reloaded"
    return 0
  fi
  warn "nginx -t failed: restoring the previous files"
  "$restore"
  if nginx -t; then
    die "nginx config was rolled back; nginx was NOT reloaded and still serves the old config"
  fi
  die "nginx -t still fails after the rollback: fix by hand before any reload (backups: $GOCHA_BACKUP_DIR)"
}
