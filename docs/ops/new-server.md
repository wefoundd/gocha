# Moving Gocha to a new server (DigitalOcean or any Ubuntu 24.04 VPS)

Written after the Contabo server (212.47.68.106) stopped answering in December 2026.
The code is in GitHub and secrets are in Infisical; the database and uploaded files
lived only on Contabo.

## 1. Create the server
- DigitalOcean Droplet, **Ubuntu 24.04**, Basic 4 vCPU / 8 GB, region Frankfurt or Amsterdam.
- Turn on **weekly backups** in the Droplet settings.
- Authentication: SSH key. Use the public half of the deploy key, so the existing
  `CONTABO_PRIVATE_SSH_KEY` (Infisical / GitHub secret) keeps working:
  `ssh-keygen -y -f /path/to/deploy-key` and paste the output into DigitalOcean.

## 2. Prepare it
```bash
export GOCHA_NEW_HOST=<droplet IP> GOCHA_SSH_KEY=/path/to/deploy-key
./scripts/provision-new-server.sh base
```
Installs nginx, PHP 8.3, MariaDB 10.11, certbot, firewall (22/80/443), fail2ban, 2 GB swap;
creates database `gocha` with a generated password (only in the server's `.env` and
`/root/.my.cnf`); writes a production `.env` (`APP_DEBUG=false`); adds a nightly DB dump
to `/var/backups/gocha` (14 days). Safe to re-run.

## 3. Deploy the code
```bash
GOCHA_DEPLOY_HOST=$GOCHA_NEW_HOST GOCHA_SSH_KEY=$GOCHA_SSH_KEY ./scripts/deploy-to-contabo.sh
```
Same script as before: code, `composer install`, migrations, Infisical secrets, scheduler
cron, then the web app. A new `APP_KEY` is fine: nothing on `main` is encrypted with it, and
Sanctum device tokens are stored hashed, so restored users stay signed in.

## 4. Old data (optional)
Only if a database dump or files archive is recovered:
```bash
./scripts/provision-new-server.sh restore-db /path/dump.sql.gz      # saves any existing DB first
./scripts/provision-new-server.sh restore-files /path/storage-app.tar.gz  # contents of storage/app
```

## 5. Go live
1. DNS: A record `app.gocha.ai` → droplet IP (low TTL helps).
2. `./scripts/provision-new-server.sh tls` (refuses until DNS points at the new IP).
3. `./scripts/provision-new-server.sh check`, then the README smoke checks.
4. GitHub → Settings → Variables: set `GOCHA_DEPLOY_HOST` to the new IP, so the web deploy
   on merge to `main` goes to the new server (the workflow defaults to the Contabo IP).

## Not covered
- Rydit (separate repo, shared the Contabo server).
- `gocha.ai` marketing site (different host).
- Phase branches' runtime (Redis, queue, Reverb: `docs/ops/server-runtime.md` on `phase/1a`) is
  added when Phase 1 is released.
