# Private media (1A-16): runbook

Chat media (images, voice notes, files), group-post offer images and verification
documents are stored on the `private` disk (`app_gocha/storage/app/private`), outside
the web root. They are served only through short-lived signed URLs. Avatars, statuses,
profile cards and business photos stay on the `public` disk.

## How it works

| What | Folder (same relative path on both disks) | URL in the API |
|---|---|---|
| Chat image, voice note, file | `conversation-media/{userId}/…` | `mediaUrl` |
| Group-post offer image | `conversation-posts/{userId}/…` | `post.offer.imageUrl` |
| Verification document | `verification/user/…`, `verification/business/…` | `documentUrl`, admin responses only |

- URL scheme:
  - Chat media and offer images: `https://app.gocha.ai/api/media/{path}?expires=…&signature=…`. Files also get `dl=1&name=…`, so they download under their original name.
  - Verification documents: `https://app.gocha.ai/api/media/verification/{submissionId}?expires=…&signature=…`.
- The signature (HMAC with `APP_KEY`) covers the path and query, not the host. A changed path, query, signature or a past `expires` answers 403. **Rotating `APP_KEY` invalidates every media URL already handed out.** Clients get new ones on their next fetch.
- Expiry: 6 hours (`GOCHA_MEDIA_URL_TTL_MINUTES`, default 360), rounded up to the next full hour. A link therefore works for 6 to 7 hours, and every fetch within the same hour returns the same URL, so browser and image caches keyed by URL keep working.
- Payloads are rebuilt on every fetch, so clients always get fresh URLs. No auth header is needed, so `<img>`, `<audio>`, `<video>`, expo-av and `Linking.openURL` work unchanged.
- Responses set `Content-Type` from the server-chosen extension, `X-Content-Type-Options: nosniff`, a sandboxing `Content-Security-Policy` and `Content-Disposition`. Images, audio and video are `inline`. Files and anything else (including SVG) are `attachment`. Range requests work for seeking (`206`).
- The routes skip the per-user `api` rate limit and use the `media` limiter (600 a minute per IP).
- **Transition fallback:** if a file is not on the private disk yet, the media route serves it from the public disk. Deploying before the copy step therefore breaks nothing.
- Old `/storage/conversation-media/…`, `/storage/conversation-posts/…` and `/storage/verification/…` URLs are served by nginx straight from `public/storage` and keep working until the delete step below. No nginx change is needed: `storage/app/private` is not under `public/`.

## Shipped 1.0.1 clients

1.0.1 reads `mediaUrl` (and `post.offer.imageUrl`) from the message payload and uses it as is (`src/chat/messageMapping.ts` on `main`). It now receives the signed URL and keeps working with no app update. The only things still holding old `/storage/…` URLs are payloads already in memory in running sessions, and links someone copied. Those break after the delete step, which is intended.

## Production migration

Run everything on the server from `/var/www/html/gocha`, **as `www-data`**, so php-fpm can later delete the files (account deletion). The command is idempotent and resumable: stop it at any time and run it again.

1. **Before deploying:** check disk space. The copy step doubles these folders until the delete step.

   ```bash
   du -sh storage/app/public/{conversation-media,conversation-posts,verification} 2>/dev/null
   df -h .
   ```

2. **Deploy** the release with 1A-16 (`scripts/deploy-to-contabo.sh`). New uploads go to the private disk. Old files are still served from the public disk through the fallback.

3. **Dry run** (writes nothing):

   ```bash
   sudo -u www-data php artisan gocha:media-make-private --dry-run
   ```

   Prints `would_copy …` per file, then `scanned=`, `would_copy=`, `already_private=`.

4. **Copy** to the private disk. Each file is written under a temporary name, its SHA-256 is checked against the public copy, then it is renamed into place. The public copies stay.

   ```bash
   sudo -u www-data php artisan gocha:media-make-private
   ```

   Ends with `copied=N` and `failed=0`. A non-zero `failed` exits 1 and names each file (`copy_failed …`). Rerun until it reports `failed=0`.

5. **Verify:** rerun the copy. It should report `copied=0` and `already_private` equal to `scanned`. Then open a few chats on web, iOS and Android, and check that photos, voice notes (including seeking) and files load, and that a verification document opens from Settings → Admin review.

6. **Transition period:** leave the public copies in place for about a week. Running 1.0.1 sessions refresh their payloads during that time. Make sure the server backup includes `storage/app/private` before going on.

7. **Delete the public copies.** This deletes a public file only when its private copy exists and has the same SHA-256. Anything else is kept and listed as `kept_not_copied …`, and the command exits 1.

   ```bash
   sudo -u www-data php artisan gocha:media-make-private --delete-public --dry-run
   sudo -u www-data php artisan gocha:media-make-private --delete-public
   ```

   If anything is kept, run step 4 again, then this step again. A second run reports `scanned=0`.

8. **Check** that an old URL no longer returns the file. nginx falls back to the SPA shell for a missing path, so expect `content-type: text/html`, never the file's own type:

   ```bash
   curl -sI "https://app.gocha.ai/storage/conversation-media/<userId>/<file>" | grep -i '^content-type'
   ```

No database rows change: the stored paths are relative and identical on both disks.

## Rollback

- **Before the delete step:** a plain code rollback works for files uploaded before the deploy, because they are still on the public disk. Files uploaded after the deploy exist only on the private disk, so copy them back first:

  ```bash
  sudo -u www-data rsync -a storage/app/private/{conversation-media,conversation-posts,verification} storage/app/public/
  ```

- **After the delete step:** run the same `rsync` before rolling the code back.

## Staging check (release gate)

Before running this on production, run steps 3 to 7 on a copy of production `storage/app/public` and the database, as the Phase 1A release gate requires.
