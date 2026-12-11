# Server runtime runbook (1A-02)

Redis, queue worker, Reverb, cron, the `/ws/` proxy and a staging site, on the Contabo VPS that Gocha
shares with Rydit. Design: `docs/design/realtime.md` section 7.

**How the scripts run.** `scripts/server/*.sh` run **on the server as root** and never open SSH: copy
the folder over and run them there. Only the deploy script runs from a laptop with `GOCHA_SSH_KEY`.

```bash
scp -i "$GOCHA_SSH_KEY" -r scripts/server root@212.47.68.106:/root/gocha-server   # then ssh in
```

Every provisioning script is a dry-run unless called with `--apply`, can be run again safely, and copies
each file it changes to `/var/backups/gocha-runtime/<timestamp>/<full path>` first.

**Rules that keep Rydit safe.** No Rydit file, supervisor program, cron line or config is edited (paths
and program names containing `rydit` are refused). Redis, PHP-FPM and php.ini are shared and are not
reconfigured. Gocha uses its own ports (8091, staging 8092), program names (`gocha-*`), Redis databases
(4/5, staging 6/7) and prefixes. Only `supervisorctl update gocha-...` is used, never a bare `update`.

## 1. Inspect (read-only)

```bash
bash /root/gocha-server/inspect.sh | tee /root/gocha-inspect.txt
```

Prints no secret (`.env` keys are names only). Read the SUMMARY and confirm before going on:

- ports 8091 and 8092 are free, and which port Rydit's Reverb uses;
- Redis: installed or not, password or not, and databases 4 to 7 hold no keys;
- `QUEUE_CONNECTION` is `sync` and `BROADCAST_DRIVER` is not `reverb` in production today;
- FPM: `user_ini.filename` is `.user.ini`, `proc_open` is not disabled, which sites share Gocha's pool;
- root reaches the database over the unix socket; engine, version, encryption at rest, backups;
- the nginx site file is `/etc/nginx/sites-available/app.gocha.ai` with a 443 block and no `/ws`; no
  supervisor program is already called `gocha-*`; disk and RAM leave room (ffmpeg needs about 500 MB).

## 2. Production runtime

`bash /root/gocha-server/provision-runtime.sh` (read the plan), then the same with `--apply`.

In order: preflight (aborts if 8091 is taken) → packages `redis-server`, `supervisor`, `ffmpeg`,
`php8.3-redis` (only the missing ones) → Redis checks → `public/.user.ini` upload limits → missing `.env`
keys (`REDIS_*`, `REVERB_*`; existing keys are never changed) → programs `gocha-queue`, `gocha-website-reader` (queue `website-reader`, one process, 3-04), `gocha-ai` (queue `ai`, one process, 4-01; idle until `GOCHA_AI_PIPELINE_ENABLED` is on, `docs/design/ai-pipeline.md`) and `gocha-reverb`
→ Gocha's `schedule:run` cron → nginx include for `/ws/` (`nginx -t`, automatic restore on failure).
It does **not** touch `QUEUE_CONNECTION` or `BROADCAST_DRIVER`.

- Installing `php8.3-redis` restarts php-fpm once (about a second, Rydit included). Pick a quiet moment.
- If Redis was already there it is reused. Reverb keys: pass `GOCHA_REVERB_APP_KEY` / `_SECRET` from
  Infisical, or let the script generate them and copy them from `.env` into Infisical afterwards.

Verify: `supervisorctl status` shows `gocha-queue:*`, `gocha-website-reader:*`, `gocha-ai:*` and `gocha-reverb:*` RUNNING and Rydit's programs
unchanged; `ss -ltnp | grep 8091` shows `127.0.0.1` only; `scripts/smoke-realtime.sh <key>` passes.

Rollback: `supervisorctl stop gocha-queue:* gocha-website-reader:* gocha-ai:* gocha-reverb:*`, delete
`/etc/supervisor/conf.d/gocha-{queue,website-reader,ai,reverb}.conf`, `supervisorctl update gocha-queue gocha-website-reader gocha-ai gocha-reverb`;
restore the nginx site file and `.env` from the backup folder, `nginx -t && systemctl reload nginx`;
`crontab -e` to drop the line. Packages can stay installed: nothing uses them.

## 3. Staging

Before: an A record `staging.app.gocha.ai → 212.47.68.106` (the script checks with `dig` and aborts).

`bash /root/gocha-server/provision-staging.sh` (read the plan), then the same with `--apply`.

Creates `/var/www/html/gocha-staging`, database and user `gocha_staging` (rights on that database only;
the password is printed once and lives only in the staging `.env`), the `.env`, the nginx site and its
certificate. Staging starts with `QUEUE_CONNECTION=sync` and `BROADCAST_DRIVER=null`.

Rollback: remove `/etc/nginx/sites-enabled/staging.app.gocha.ai`, reload nginx; delete the three
`gocha-staging-*` supervisor files and `supervisorctl update gocha-staging-queue gocha-staging-ai gocha-staging-reverb`;
`DROP DATABASE gocha_staging; DROP USER 'gocha_staging'@'localhost';` `certbot delete --cert-name staging.app.gocha.ai`.

## 4. Deploy `phase/1a` to staging (from a laptop)

```bash
GOCHA_DEPLOY_TARGET=staging GOCHA_SSH_KEY=/path/to/key ./scripts/deploy-to-contabo.sh
```

Deploys `origin/phase/1a` (or `GOCHA_DEPLOY_BRANCH`) and its web build to staging only. It refuses to run
if the remote `.env` is not `APP_ENV=staging`. Then run `provision-staging.sh --apply` **again** on the
server: the supervisor programs `gocha-staging-queue` / `gocha-staging-ai` / `gocha-staging-reverb` need the deployed code
(`gocha-staging-ai` serves the 4-01 `ai` queue and idles until the pipeline is turned on there).

Verify: `https://staging.app.gocha.ai/api/health` is 200 and `/api/version` shows the branch commit.
Sign in with the review login; email codes and phone SMS are off on staging by design.

## 5. Rehearse migrations on a copy of production

```bash
bash /root/gocha-server/staging-refresh-db.sh --dry-run
bash /root/gocha-server/staging-refresh-db.sh          # type the staging database name to confirm
```

Then deploy to staging again (step 4): the deploy runs the pending migrations inside its maintenance
window, exactly as production will. Note the time it takes and check `php artisan migrate:status`, sign-in,
chat lists and message history on staging. Repeat the refresh to rehearse again.

**After a refresh staging holds real user data.** It must not send push, email or SMS. This is enforced:
the staging `.env` has `MAIL_MAILER=log`, empty `RESEND_API_KEY` and `FIREBASE_WEB_API_KEY`, and
`GOCHA_PUSH_ENABLED=false`; every staging deploy resets those; the refresh script refuses to run if any
of them is set; no scheduler cron runs on staging. Push (1A-08) must honour `GOCHA_PUSH_ENABLED`.
Do not add real provider keys to staging, and treat access to staging like access to production.

## 6. The hard gate: queue first, then broadcasting

Rehearse on staging first (`/var/www/html/gocha-staging`, `gocha-staging-*`), then production.

1. `.env`: `QUEUE_CONNECTION=redis`, then `php artisan config:cache`, `php artisan queue:restart`.
2. `runuser -u www-data -- php artisan gocha:queue-ping` → `queue_ping=ok connection=redis`. Stop here if not.
3. Only now `.env`: `BROADCAST_DRIVER=reverb`, then `php artisan config:cache`, `queue:restart`,
   `reverb:restart`.
4. README smoke checks "Realtime and queue". Send a message between two accounts and watch
   `/var/log/supervisor/gocha-queue.log`; check `storage/logs/laravel.log` for broadcast errors.
5. Last, switch the apps on (1A-06): `.env` `REVERB_CLIENT_HOST=<public host>` (`app.gocha.ai` in
   production), `REVERB_CLIENT_PORT=443`, `REVERB_CLIENT_SCHEME=https`, `REVERB_CLIENT_PATH=/ws`, then
   `php artisan config:cache`. `GET /api/meta` then answers `realtime: {key, host, port, scheme, path}`
   and the apps open sockets on their next start. Until then it answers `realtime: null` and they poll.

Never set `BROADCAST_DRIVER=reverb` while the queue is `sync`: every event would be published inside
the request that caused it.

Rollback: empty `REVERB_CLIENT_HOST` (apps stop opening sockets), `BROADCAST_DRIVER=null`, `config:cache`; then, if needed, `QUEUE_CONNECTION=sync`,
`config:cache`. The apps keep working on REST polling. Jobs still waiting in Redis are run by the
worker, which keeps consuming `redis` whatever the default connection is.

## 7. Encryption at rest (1A-19)

Encrypted nightly backups and encryption of Gocha's tables: `docs/ops/encryption-at-rest.md`.
