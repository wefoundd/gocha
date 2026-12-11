# Security hotfix: script in uploaded SVG files (stored XSS)

Status: **live on app.gocha.ai** until this hotfix is deployed or the nginx block below is
applied. Found while reviewing the `phase/3` work; the full fix there is commit `29da363`.
This file describes the port to `main` (what production runs today).

Nothing in this file has been run on the server.

## 1. The issue

- Every upload endpoint on `main` used Laravel's `image` rule. In Laravel 10 that rule
  accepts **SVG**. An SVG is an XML document and may contain `<script>`.
- On `main` all uploads are stored as uploaded on the **public disk** and served by nginx
  from `https://app.gocha.ai/storage/...`, the same origin as the web app and the API.
- Anyone signed in could upload an SVG with a script (as an avatar, a profile card photo,
  a status, a business cover or logo, a chat image, an offer image or a verification
  document) and send the direct `/storage/...` link to someone. Opening that link runs the
  script **as app.gocha.ai**: it can read the web app's stored session and call the API
  as the victim.
- Shown inside the app the file is harmless: `<img>` never runs scripts. Only opening the
  file URL directly (a link, a new tab) is the risk.

| Endpoint | Stored under (public disk) | Before |
|---|---|---|
| `POST /api/profile/avatar` | `avatars/` | SVG accepted |
| `POST /api/profile-cards/{id}/photo` | `profile-cards/` | SVG accepted |
| `POST /api/statuses/media`, `POST/PATCH /api/statuses/{id}` (image) | `statuses/<user>/` | SVG accepted |
| `POST /api/businesses/mine/{id}/cover`, `.../logo` | `business-covers/`, `business-logos/` | SVG accepted |
| `POST /api/conversations/{id}/messages` (`type=image`) | `conversation-media/<user>/` | SVG accepted |
| `POST /api/conversations/{id}/messages` (`type=offer`, `image`) | `conversation-posts/<user>/` | SVG accepted |
| `POST /api/verifications/user` | `verification/user/` | SVG accepted |
| `POST /api/verifications/business/{id}` | `verification/business/` | SVG accepted |

Status videos keep their existing `mimetypes:video/mp4,video/quicktime,video/webm` rule
(no SVG/HTML possible there). Google business import photos are fetched by the server from
Google and refused when the response is HTML or JSON; they are not user uploads.

The server itself writes one kind of SVG: the default character avatar
(`CharacterAvatarService::assignDefault`, `avatars/<id>-<uuid>.svg`). Its content is built
only from a SHA-256 hash (colours and positions); no user text goes into it. It is safe,
and the app shows it through `<img>`.

## 2. The code fix (this hotfix)

- `App\Rules\SniffedUpload::image()` replaces `image` on every upload path above: an
  explicit `mimes:jpg,jpeg,png,webp,gif` list and a check of the file's first bytes against
  the JPEG, PNG, GIF and WebP signatures. SVG, HTML and XML have none of these and are
  refused whatever the file is called (`avatar.png` holding an SVG is refused). The stored
  extension comes from the content, never the client name.
- BMP is no longer accepted (the old `image` rule allowed it). The apps send JPEG/PNG from
  the camera and photo library, so this should not be noticed.
- Tests: `app_gocha/tests/Feature/SvgUploadRefusedTest.php` (every endpoint, SVG, SVG named
  `.png`/`.jpg`, HTML named `.jpg`, nothing written to the public disk).

## 3. Server mitigation the owner can apply now (no deploy needed)

Add this block to `/etc/nginx/sites-available/app.gocha.ai` inside the `server { ... }`
for port 443, next to the `/api` block (it is also in
`deploy/nginx/app.gocha.ai.conf.template`):

```nginx
    location ^~ /storage/ {
        add_header X-Content-Type-Options "nosniff" always;
        add_header Content-Security-Policy "sandbox; default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'" always;

        location ~ /\. {
            deny all;
        }

        # Documents that a browser would render as a page download instead.
        location ~* \.(svgz?|html?|xhtml|xht|xml|xsl|xslt)$ {
            add_header X-Content-Type-Options "nosniff" always;
            add_header Content-Security-Policy "sandbox; default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'" always;
            add_header Content-Disposition "attachment" always;
            try_files $uri =404;
        }

        try_files $uri =404;
    }
```

```bash
cp /etc/nginx/sites-available/app.gocha.ai /root/app.gocha.ai.before-storage   # backup
# edit, then:
nginx -t && systemctl reload nginx
```

What it does:

- `Content-Security-Policy: sandbox ...` on every stored file: opened directly, the file
  is put in a sandbox with a unique origin and may run no script, so it cannot reach the
  app's storage or API even if it is an SVG or HTML file.
- `Content-Disposition: attachment` for `.svg`, `.html` and similar: the browser downloads
  them instead of showing them.
- `nosniff` again: an `add_header` inside a `location` replaces the server-level ones.
- `try_files $uri =404`: a missing file is a 404, no longer the SPA shell; and `^~` keeps
  the `\.php$` block from ever running a file under `/storage/`.

What it does not change: a policy or `Content-Disposition` on an image, audio or video
response has no effect when the app embeds it with `<img>`, `<video>` or `<audio>`, and
the native apps ignore both. Avatars (including the default SVG ones), photos, chat
images, status videos and covers keep showing.

Checks after the reload:

```bash
F=$(cd /var/www/html/gocha/storage/app/public && find avatars -type f \( -name '*.jpg' -o -name '*.png' \) | head -1)
curl -sI "https://app.gocha.ai/storage/$F" | grep -iE 'HTTP/|content-type|content-security|nosniff'
# 200, image/..., the sandbox policy, nosniff

S=$(cd /var/www/html/gocha/storage/app/public && find avatars -type f -name '*.svg' | head -1)
curl -sI "https://app.gocha.ai/storage/$S" | grep -iE 'HTTP/|content-disposition'
# 200, content-disposition: attachment

curl -s -o /dev/null -w '%{http_code}\n' https://app.gocha.ai/storage/does-not-exist.png
# 404
```

Then open the web app and check that avatars, a chat image, a status with a photo and a
status video still show.

Roll back: restore the backup, `nginx -t`, reload.

## 4. Find SVG and HTML files already stored

Run on the server as root (read-only; nothing is changed):

```bash
cd /var/www/html/gocha/storage/app

# a) Every SVG, HTML or XML file by name, oldest first.
find public -type f \( -iname '*.svg' -o -iname '*.svgz' -o -iname '*.htm' -o -iname '*.html' \
  -o -iname '*.xhtml' -o -iname '*.xht' -o -iname '*.xml' -o -iname '*.xsl*' \) \
  -printf '%TY-%Tm-%Td %TH:%TM  %10s  %p\n' | sort

# b) SVGs that are NOT the server's default character avatar (these were uploaded).
find public -type f -iname '*.svg' -exec grep -L 'aria-label="Gocha character avatar"' {} +

# c) Any stored file whose content contains script-like markup, whatever its name.
find public -type f -size -20M -exec grep -lisE '<script|javascript:|<foreignObject|<iframe|<html|onload=|onerror=' {} +

# d) Files whose content is not one of the accepted media types (needs `file`).
find public -type f -exec file --mime-type {} + \
  | grep -vE ': (image/(jpeg|png|gif|webp|bmp)|video/(mp4|quicktime|webm))$'
```

Which record points at a file (read-only queries, run with the app's database):

```sql
SELECT id, avatar_path FROM users WHERE avatar_path = 'avatars/<file>.svg';
SELECT id, photo_path FROM profile_cards WHERE photo_path LIKE '%.svg';
SELECT id, media_path FROM status_items WHERE media_path LIKE '%.svg';
SELECT id, cover_photo_path, logo_photo_path FROM business_listings
  WHERE cover_photo_path LIKE '%.svg' OR logo_photo_path LIKE '%.svg';
SELECT id, document_path FROM verification_submissions WHERE document_path LIKE '%.svg';
-- chat images and offer images keep the path in messages.metadata (JSON):
SELECT id, conversation_id, sender_user_id FROM messages
  WHERE metadata LIKE '%conversation-media/%.svg%' OR metadata LIKE '%conversation-posts/%.svg%';
```

(Every user who never uploaded a photo has an `avatars/...svg` default avatar; only the
files listed by command b) are uploads.)

If b) or c) lists a file: move it out of the web root (for example to
`/root/gocha-upload-quarantine/`, keeping the path), keep it as evidence, and clear the
column that points at it so the app shows initials. Who uploaded it is the user id at the
start of an avatar file name or in the `<user>/` folder, or the row's owner. Consider
signing that account out (`personal_access_tokens`) and checking the API log around the
upload time.

## 5. Not changed by this hotfix

- On `main`, chat images, offer images and verification documents are still on the public
  disk (the move to a private disk with signed URLs is task 1A-16 in `docs/PLAN.md`, built
  on the phase branches, not on `main`). This hotfix only stops script-bearing files from
  being stored there.
