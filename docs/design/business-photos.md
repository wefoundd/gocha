# Business photos (3-07)

A business owner gives their listing a cover and a gallery. Photos come from an upload, or from images found on the owner's own website by the website reader (3-04). Before any photo is saved the owner ticks a rights statement. No customer photos and no Google-hosted photos are ever imported.

Code: `app_gocha/app/Services/Business/BusinessPhotoService.php`, `BusinessPhotoProcessor.php`, job `Jobs/Business/ImportBusinessPhoto`, controller `Api/BusinessPhotoController`, model `BusinessPhoto`, `Support/GoogleHostedImage`, config `gocha.business_photos`. Tests: `tests/Feature/BusinessPhotoTest.php`. App: `screens/businesses/BusinessPhotosScreen.tsx`, `components/business/WebsitePhotoPicker.tsx`, `components/business/BusinessPhotoGallery.tsx`, `business/photoApi.ts`, `i18n/photoStrings.ts`, `components/ui/Checkbox.tsx`.

## 1. Rules

| Rule | Where it is enforced |
|---|---|
| Owner only (admins too are refused) | `BusinessListingPolicy::managePhotos`; a photo of another listing is 404 |
| Rights statement before any save | `BusinessPhotoService::assertRights` runs first in upload and import (422 `RIGHTS_STATEMENT_REQUIRED`); `BusinessPhoto::creating` refuses a row without `rights_confirmed_by_user_id`, `rights_confirmed_at` and `rights_statement` |
| Who ticked it and when, per photo | `rights_confirmed_by_user_id`, `rights_confirmed_at`, `rights_statement` (wording version, `gocha.business_photos.rights_statement`) |
| No Google-hosted photos | `GoogleHostedImage::matches` before anything else in import (422 `GOOGLE_PHOTO_NOT_ALLOWED` with the `urls`), and again for every redirect hop in the download (`google_hosted`) |
| Website images only through `SafeFetcher` | `SafeFetcher::fetchImage` in the queued job; the reader's pin, address checks, redirect checks, ports and proxy rules all apply |
| The server fetches only what the read found | Each URL must be in `result.images` of the latest `done` read of that listing (422 `NOT_A_WEBSITE_IMAGE`); none: 409 `NO_WEBSITE_IMAGES` |
| Files are clean | `BusinessPhotoProcessor`: type from the bytes, pixel cap before decoding, EXIF orientation applied, re-encoded to JPEG by GD (no EXIF, GPS, XMP, ICC or comments), longest side capped, transparency on white |
| Count limit | `max_photos` (12) per listing, cover included; pending imports count; checked under the listing row lock (422 `PHOTO_LIMIT_REACHED` with `remaining`) |

Google hosts refused: `googleusercontent.com`, `ggpht.com`, `gstatic.com`, `googleapis.com` (except `storage.googleapis.com` and `firebasestorage.googleapis.com`, which are a business's own file buckets), `goo.gl`, `g.page`, and `google.<tld>` / `google.co.<cc>` with any subdomain. Images a site keeps on Blogger or Google Sites (`googleusercontent.com`) are refused too: by URL they cannot be told apart from Maps photos.

## 2. Website import

1. The owner opens "Choose from my website". `GET .../photos/website-candidates` returns the latest read (any status, for the "Reading..." state) and the images of the latest successful read, each with `allowed`, `blockedReason` (`google_hosted`, `invalid_url`) and `imported`. With no read the picker offers "Read my website" (the 3-04 `POST .../website-read`).
2. The owner picks some and ticks the statement. `POST .../photos/import {urls, rightsConfirmed}`. Checks in order: owner, statement, Google hosts, known candidates, URL syntax, the reader switch and queue (503 `UNAVAILABLE`), then under the listing lock: already imported (skipped), count limit, hourly limits (429 `RATE_LIMITED` with `retryAfterSeconds`). It creates one `pending` row per image (with the rights fields) and queues one `ImportBusinessPhoto` per row after commit. 202 with the gallery.
3. The job (photo id only, queue `website-reader`, one try, 60 s) claims the row (`pending` → `importing`), downloads through `SafeFetcher::fetchImage` (1 + `max_redirects` requests, 30 s deadline, 8 MB cap while streaming, a non-image Content-Type refused on the headers), re-encodes, stores the file, and marks the row `ready` under the lock. Every failure ends as `failed` with a reason code: `address_blocked`, `dns_failed`, `google_hosted`, `not_image`, `image_too_large`, `image_too_small`, `unsupported_image`, `http_error`, `timeout`, `disabled`, `internal`... A row still pending after 10 minutes (no worker) is reported `failed` / `timeout` when the owner next loads the gallery.
4. robots.txt is not checked for image downloads: each one is a single fetch the owner asked for, of an image on a page the reader was allowed to read, not crawling.

Hourly limits (images, counted atomically like website reads): 30 per business, 40 per user, 300 for the service.

Kill switch: imports use the website reader's switch (`GOCHA_WEBSITE_READER_ENABLED`, off by default) and its worker (`gocha-website-reader`). Uploads do not depend on it.

## 3. Upload

`POST .../photos` multipart `photo` + `rightsConfirmed`. The statement is checked before the file is looked at. Size cap 10 MB (`max_upload_kb`, 422 `VALIDATION_ERROR`), then the processor: JPEG, PNG, WebP or GIF by content (422 `UNSUPPORTED_IMAGE`; SVG, HEIC and anything else refused), at most 32 megapixels (422 `IMAGE_TOO_LARGE`), at least 160 px on the shorter side (422 `IMAGE_TOO_SMALL`). The processor raises the PHP memory limit for the request when GD needs more (about 5 bytes per pixel). The native picker already resizes to 2048 px and asks iOS for JPEG.

## 4. Order, cover, delete

- `POST .../photos/reorder {ids}`: every ready photo exactly once (422 `PHOTO_ORDER_MISMATCH`).
- `POST .../photos/{photo}/cover`: one cover per listing (409 `PHOTO_NOT_READY` for a pending one). The first ready photo becomes the cover when the listing has no cover at all.
- `DELETE .../photos/{photo}`: removes the row and the file; a removed cover goes to the first remaining photo unless the listing has its own cover upload.
- Listing delete and account deletion remove every photo file.
- **Cover precedence.** `coverPhotoUrl` is the gallery cover when there is one, otherwise the older single cover upload (`cover_photo_path`). A new single cover upload clears the gallery cover, so the owner's latest choice shows. Directory and "mine" queries eager-load `coverPhoto`.
- Photos can be changed while the listing is live (like the catalog). They are not re-reviewed by an admin.

## 5. Payloads

Owner (`GET .../photos` and every change): `{businessId, photos[], coverPhotoUrl, limits{maxPhotos, maxUploadBytes, minEdge}}`, each photo `{id, url, width, height, isCover, status, reason, source, sourceUrl, sortOrder, rightsConfirmedAt, rightsConfirmedByUserId, createdAt}`. Upload adds `photo`.

Public: `GET /businesses/{slug}` adds `listing.photos[]` with `{id, url, width, height, isCover}` (ready photos only, owner's order). Directory rows do not carry photos.

## 6. App

- Settings → My business listings → Photos (`BusinessPhotos {listingId}`). The rights statement is a ui `Checkbox`, unticked on every visit; Upload and "Choose from my website" stay disabled until it is ticked. A grid of square tiles (3 columns on phones, 4 from 600 px) with a Cover badge, "Importing..." and the failure reason. Tapping a photo opens a sheet: Set as cover, Move earlier, Move later, Delete (tap twice). The gallery refreshes every 3 s while an import runs.
- The picker (`WebsitePhotoPicker`) shows the candidates as a grid: selectable tiles with a tick, Google images greyed with "Google photo", already imported ones "Added", and the selection capped at the free places. Thumbnails load straight from the owner's website on the owner's device, https only (an http image would be mixed content on app.gocha.ai), so the owner's device makes those requests, not our server.
- The public business page shows the cover as before and a horizontal strip of the other photos under the name; a tap opens a full-screen viewer with previous / next buttons.

## 7. Not covered

- We cannot prove the owner owns a photo: the statement is the owner's word, recorded with who and when.
- No moderation of photos (a report on the listing is the path today; 3-17 admin pages).
- HEIC uploads from the web (Safari on a Mac can pick them) are refused; the native iOS picker sends JPEG.
- Not tried on a real iPhone or Android phone, and not against real websites.
