# Encryption at rest (1A-19)

For the owner and the operator. Scripts: `scripts/server/encrypt-backups.sh`, `scripts/server/enable-db-encryption.sh`.
Both run **on the server as root**, are a dry-run unless called with `--apply`, and refuse any Rydit path.

**What it protects, in plain words (for the client).** Encryption at rest protects copies of the data
that leave the server: backups, and database files copied off on their own. It does **not** protect
against someone who controls the running server (root, or the Gocha app itself): the server has to
decrypt the data to work, so whoever controls it can read it. Because the database key sits on the same
server, a full copy of the server's disk carries the key with it. The backups are the strong part: their
decryption key never comes to the server.

We do not encrypt single fields such as `messages.body`: search (`GlobalSearchController.php`, SQL
`LIKE`) and the Phase 4 retrieval would stop working, and the key would sit on the same server anyway.

## What is encrypted today

| Data | Today |
|---|---|
| Traffic (app, web, API) | Yes: HTTPS (TLS) |
| Private media (`storage/app/private`) | No: plain files. Signed URLs control *access*; they do not encrypt |
| Database | Unknown: `inspect.sh` section 2 shows the engine, version, encryption variables and key plugins |
| Backups | Unknown: `inspect.sh` lists backup files and jobs (`.age`/`.gpg`/`.enc` means encrypted) |
| Disk | Almost certainly not: `inspect.sh` shows a `crypt` device in `lsblk` if it were |

## Options for the database

**A. MariaDB data-at-rest encryption** (`file_key_management` plugin, built into MariaDB). Can encrypt
InnoDB tables and indexes, the redo log (`innodb_encrypt_log`), temporary files and tables
(`encrypt_tmp_files`, `innodb_encrypt_temporary_tables`), binary logs (`encrypt_binlog`), and the system
and undo tablespaces (only with `innodb_encrypt_tables=ON`, which rewrites **every** database). Not covered:
MyISAM tables, dumps, query results in memory. The key is a file
(`/etc/mysql/encryption/keyfile`, mode 600, owner `mysql`). **Limit:** that file is on the same server,
readable by root, and inside any full disk copy or Contabo snapshot. Keeping the key off the server
needs a key service (MariaDB's HashiCorp Vault plugin, 10.9+), which is another service to run and
must be reachable whenever MariaDB starts. Not proposed now.

**B. Gocha's tables only.** Possible: load the plugin, leave `innodb_encrypt_tables` OFF, and run
`ALTER TABLE … ENCRYPTED=YES` on Gocha's tables (production and staging). Rydit's tables are not rewritten.
Costs: one MariaDB restart to load the plugin (Rydit's connections drop, usually 5 to 30 s); each table
is rebuilt online (`ALGORITHM=INPLACE, LOCK=NONE`: reads and writes go on, short metadata locks at start
and end), one at a time; free disk of about 1.5 × the largest table during its rebuild; extra disk I/O
that Rydit shares while it runs. Gaps: tables added by later migrations are not encrypted until the
script is re-run (MariaDB has no per-database default); the redo log, undo pages and temporary files can
hold plaintext pieces of recent Gocha data unless the server-wide log settings are also on.

**C. Encrypted backups.** Dump Gocha's database only, compress, encrypt with `age` to a public key
whose private half is never on the server, upload off-site. Nothing on the server changes for Rydit.

**D. Full-disk encryption.** Not practical on a Contabo VPS: the system is installed from Contabo's
image, so it means reinstalling and moving both apps; every boot (including Contabo's maintenance
reboots) then waits for someone to type a passphrase in the VNC console; unlocking automatically puts
the key on the same disk, which cancels the gain; the provider controls the host and its memory anyway.

## Recommendation

1. **Now, no effect on Rydit:** encrypted nightly backups (C) with an off-site copy.
2. **After the owner approves one MariaDB restart** (pick a quiet hour, tell Rydit's owner): Gocha's
   tables only (B), production and staging. Rydit's tables stay as they are.
3. **Not now:** the server-wide log settings (`GOCHA_DB_ENCRYPT_LOGS=yes`). Tested: with them on,
   MariaDB will not start at all without the key, so a lost or damaged key file takes Rydit down too.
   Decide with Rydit's owner later.
4. Not full-disk (D), not per-field.

**Owner decisions:** the restart date; who holds the backup private key (recommended: the owner's
password manager plus an Infisical folder the server's identity cannot read); the off-site provider
(any rclone target: Backblaze B2, Hetzner Storage Box, S3); local retention (default 7 days); log
encryption yes/no.

## Encrypted backups: setup

1. On the owner's laptop, never on the server: `age-keygen -o gocha-backup-key.txt`. It prints the
   public key (`age1…`). Store the file in the password manager and Infisical. Lose it and every backup
   is unreadable. Several recipients (owner + operator) are allowed, comma-separated.
2. Off-site: as root on the server, `rclone config` a remote (e.g. `offsite`). Prefer a key that can
   write but not delete, plus a bucket lifecycle rule (e.g. delete after 30 days); an attacker on the
   server then cannot wipe the off-site copies. The script never deletes anything remote.
3. Plan, then install (copies itself to `/usr/local/lib/gocha-backup/`, writes
   `/etc/gocha/encrypted-backup.env` and a systemd timer `gocha-encrypted-backup.timer` at 03:30, or
   `/etc/cron.d/gocha-encrypted-backup` without systemd):
   ```bash
   export GOCHA_BACKUP_AGE_RECIPIENT=age1... GOCHA_BACKUP_RCLONE_REMOTE=offsite:gocha-backups
   bash /root/gocha-server/encrypt-backups.sh            # read the plan
   bash /root/gocha-server/encrypt-backups.sh --apply
   /usr/local/lib/gocha-backup/encrypt-backups.sh --run --apply   # first backup now
   ```
   Options: `GOCHA_BACKUP_KEEP_DAYS` (7), `GOCHA_BACKUP_LOCAL_DIR` (`/var/backups/gocha-encrypted`),
   `GOCHA_BACKUP_PUBLIC_MEDIA=yes` (also avatars and other public uploads), `GOCHA_BACKUP_HOUR`/`_MINUTE`.
4. Each run writes `<dir>/<UTC time>/`: `db-<name>.sql.gz.age`, `media-private.tar.gz.age`,
   `SHA256SUMS`, `MANIFEST`. Nothing unencrypted touches the disk. The dump uses `--single-transaction`
   (no write lock). Each run is a full copy: check that the disk holds `KEEP_DAYS` of them.
5. Check: `systemctl list-timers gocha-encrypted-backup.timer`, `journalctl -u gocha-encrypted-backup`,
   `cat /var/backups/gocha-encrypted/LAST_SUCCESS` (written only after the upload succeeded).

## Restore (with the private key, on a machine that is not the server)

```bash
rclone copy offsite:gocha-backups/<run> ./run && cd run && sha256sum -c SHA256SUMS
ssh root@212.47.68.106 'mariadb -e "CREATE DATABASE gocha_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"'
age -d -i gocha-backup-key.txt db-<name>.sql.gz.age | ssh root@212.47.68.106 'gunzip | mariadb gocha_restore'
age -d -i gocha-backup-key.txt media-private.tar.gz.age \
  | ssh root@212.47.68.106 'tar -xz -C /var/www/html/gocha/storage/app && chown -R www-data:www-data /var/www/html/gocha/storage/app/private'
```

The plaintext only exists in the pipe; the key stays on the laptop. Check `gocha_restore`, then, in
maintenance mode (`php artisan down`), either point `DB_DATABASE` at it (`php artisan config:cache`) or
import the same stream into the live database. Rehearse every quarter by restoring into staging.

## Database encryption: steps (option B)

1. `inspect.sh`: engine and version. On MySQL the script explains MySQL's keyring instead and stops.
2. `bash /root/gocha-server/enable-db-encryption.sh`: checks MariaDB ≥ 10.3, the plugin, free disk, the
   size of every Gocha table, who is connected; prints the key file, the config snippet
   (`/etc/mysql/mariadb.conf.d/99-gocha-encryption.cnf`), the restart and every `ALTER TABLE`.
3. With the owner's approval: `GOCHA_CONFIRM_DB_RESTART=yes bash …/enable-db-encryption.sh --apply`,
   then type `RESTART`. It creates the key (never printed or overwritten), writes the snippet, checks
   MariaDB reads it, restarts, and confirms the plugin is active. If MariaDB does not come back it
   restores the previous config and starts it again. Then it stops.
4. Copy the key off the server: `ssh root@212.47.68.106 cat /etc/mysql/encryption/keyfile` into
   Infisical (`MARIADB_FILE_KEY`) and an offline copy. Without it encrypted tables cannot be read.
5. Re-run with `GOCHA_DB_KEY_BACKED_UP=yes GOCHA_CONFIRM_DB_RESTART=yes … --apply`: no restart, it
   encrypts each table (10 s lock wait limit; a busy table is skipped and reported, re-run later) and
   verifies in `information_schema.INNODB_TABLESPACES_ENCRYPTION`.
6. Re-run step 5 after every deploy whose migrations add tables, and after `staging-refresh-db.sh`.

**Undo, in this order** (tested): `ALTER TABLE … ENCRYPTED=NO, ALGORITHM=INPLACE, LOCK=NONE` on each
table; if the log settings were on, remove them from the snippet and restart (plugin still loaded); then
remove the snippet and restart. Removing the plugin first makes the encrypted Gocha tables fail with
"Table is corrupted" (Rydit keeps working); with log encryption on, MariaDB does not start at all.

## Private media

`storage/app/private` is in every backup, encrypted. Encrypting it on the server's disk as well
(gocryptfs, fscrypt, or in the app) adds little while the key lives on the same server, and would
complicate streaming and range requests. Not recommended now.

## Tested and not verified

Tested in Docker on MariaDB 10.11.20 (Ubuntu 22.04): dry-run, both `--apply` gates, key and snippet
creation, restart and rollback after a failed restart (with a systemctl stand-in), table encryption
(a marker string disappears from Gocha's `.ibd` and stays readable in Rydit's), the re-run after a new
table, log settings on and the undo order; backup run, failure cleanup, retention, rclone upload to a
local remote, install and re-install, and a full restore of database and media with the private key.
`shellcheck` and `bash -n` clean.

Not verified: production engine and version, binlog on or off, the real table sizes and rebuild times,
AppArmor or custom MariaDB config on the server, and the restart time with production's buffer pool.
