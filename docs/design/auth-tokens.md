# Device token lifecycle and auth hardening (1A-17, 1A-18)

Scope: Sanctum device tokens (`device:<uuid>`), native token storage, `/auth/switch`, `/auth/clear-session`, auth rate limits.

Rule above all others (`.cursor/rules/auth-session-stability.mdc`): only a confirmed 401/419 from `/api/me` or an explicit sign-out ends a session. Nothing here may sign a user out because of a lost response, 429, 5xx, timeout, storage error or a race.

Owner decisions (approved, relayed by the lead engineer on 2026-12-10): switching to a linked account requires that account's device token, with the `GOCHA_SWITCH_REQUIRES_DEVICE_TOKEN` kill switch kept; new builds are signed out after 180 idle days; Keychain items survive an uninstall and are `ThisDeviceOnly`.

## 1. Who takes part

| Client | Sends `X-Gocha-Token-Rotation: 1` | Token it holds | Result |
|---|---|---|---|
| Shipped store builds (<= 1.0.1) | no | no expiry (`expires_at` null) | Nothing changes. Never hinted, never expired at request time. |
| Web (any build) | no | no expiry | Unchanged. Web authenticates with the cookie session + CSRF; the bearer token is secondary. |
| New native builds | yes | sliding expiry + rotation | This design. |

The capability header is the opt-in. The server never expires or retires a token unless a client that understands rotation asked for a successor and then used it.

## 2. Numbers (`config/gocha.php`, `auth.device_tokens`)

| Setting | Value | Meaning |
|---|---|---|
| `idle_days` | 180 | A rotation-era token dies after this long without use. Each use pushes `expires_at` forward (written at most once a day). |
| `rotate_after_days` | 14 | Age at which the server asks a capable client to rotate. |
| `grace_minutes` | 10 | How long the old token still works after its successor was first used. |
| `legacy_prune_days` | 365 | Tokens with no expiry are deleted on the user's next token issue only when unused for this long. Before: when *created* over a year ago, which could sign out an active device. |

`config/sanctum.php` `expiration` stays null on purpose: it is an absolute age from `created_at` applied to every token and would sign out every shipped build.

## 3. Rotation protocol

1. Every response to a token-authenticated request that carried the capability header gets `X-Gocha-Token-Rotate: due` when the token is a device token that is grandfathered (no `expires_at`) or older than `rotate_after_days`. This is a hint; no state changes.
2. The client calls `POST /api/auth/token/rotate` with the old token as bearer. The server creates a successor (`rotated_from_id` = old id, `expires_at` = now + `idle_days`) and returns `{rotated: true, deviceToken, userId, expiresAt}`. The old token is not touched. If rotation is not due, or the caller is a cookie session or lacks the header: `{rotated: false}`.
3. The client writes the new token to disk and starts using it only after that write succeeded.
4. The first authenticated request made with the successor confirms it: the old token gets `rotated_at = now` and `expires_at = now + grace_minutes`, and the successor counts as confirmed (it has a `last_used_at`). After the grace period the old token returns 401.

Why a dedicated endpoint and confirm-on-first-use, instead of handing a new token back on any response:

- **Lost response** (timeout, network drop, app killed, disk write failed): the client still holds the old token and it is still fully valid, because nobody used the successor. The client rotates again later. The orphan successor was never seen by anyone and expires by itself.
- **Parallel requests**: requests already in flight with the old token finish inside the grace period. The client runs one rotation at a time per token (single flight) and waits 5 minutes after a failure, so there is no chain of competing successors.
- **One unconfirmed rotation successor.** Each successor records how it was issued (`rotated_via`: `rotate` or `switch`). A rotate call replaces an earlier *rotation* successor of the same token that was never used, and confirming a rotation successor deletes its unused rotation siblings. So retries cannot pile up credentials. The client only rotates a token that a saved account still holds, so a late hint for a token it already replaced never reaches the API.
- **Switch successors are never cleaned up at request time.** A token issued by `/auth/switch` may still be on its way to the client when a sibling is confirmed (two quick switches) or when the same token rotates (rotation of a non-active account racing a switch to it); deleting it would sign the account out as soon as the client stores it. Neither a rotation nor a confirmation deletes one, and confirming a switch successor deletes nothing. Whichever token the client ends up storing is valid. Leftovers go in the daily `gocha:device-tokens-prune`: successors never used, older than a day, whose replaced token is retired or gone. While the replaced token is still live a successor is kept (the client may hold it without having used it yet, for example offline right after a switch) and ends with its own expiry. The app also sends only one switch request at a time.
- **No reuse detection.** Presenting a retired token returns 401 for that token only. Revoking the whole family on reuse would sign out the legitimate device after a backup restore, which breaks the rule above.

Multiple accounts: each saved account has its own token and rotates independently. The hint belongs to the token that made the request (active account through `apiRequest`, other accounts through the 30 s unread poll). The client stores the successor on the account whose stored token equals the old token and whose id equals `userId` in the response; if that account was removed or re-issued meanwhile the successor is dropped. The active bearer is swapped only if it still equals the old token.

Sliding expiry and confirmation run from Sanctum's `TokenAuthenticated` event and from `DeviceTokenService::resolveUser`, so every route that accepts a device token behaves the same.

Kill switch: `GOCHA_TOKEN_ROTATION_ENABLED=false` stops the hint and makes the rotate endpoint answer `{rotated: false}`. Sliding expiry keeps running, so nobody is signed out by turning it off.

**Rollback hazard.** Once new builds hold expiring tokens, rolling the API *code* back to a version without this change stops the slide: Sanctum still enforces `expires_at`, nothing extends it, and those users are signed out 180 days after their last slide. Roll back with the kill switch, not by reverting the code. If the code must be reverted, first run `UPDATE personal_access_tokens SET expires_at = NULL WHERE name LIKE 'device:%' AND rotated_at IS NULL`.

## 4. Existing tokens

No data migration. The schema migration adds three nullable columns (`rotated_from_id`, `rotated_via`, `rotated_at`). Existing rows keep `expires_at` null: they are grandfathered and work exactly as today for old builds and web. When a new native build presents one, step 1 flags it as due and it is replaced on next use. Tokens issued on login or switch get an expiry only when the request carried the capability header.

## 5. Client failure handling

`rotateDeviceToken` never throws and never touches session state on failure. 401, 429, 5xx, network errors, a malformed body and a failed disk write all end the same way: keep the old token, retry no sooner than 5 minutes later. A 401 from the rotate endpoint is not a sign-out signal; `/api/me` remains the only judge.

## 6. Keychain / Keystore storage (native)

Library: `react-native-keychain` 11.0.0 (peers: react >= 19.1.1, react-native >= 0.82; New Architecture TurboModule). iOS: Keychain generic password, `AfterFirstUnlockThisDeviceOnly`. Android: Keystore-backed AES-GCM (`AES_GCM_NO_AUTH`), no biometric prompt.

What moves: the saved-accounts value (`gocha.accounts.v1`, which holds the tokens). The active-account id and all other keys stay in AsyncStorage. Web is untouched (`persistentKv.web.ts`, localStorage).

One-time migration at hydration: read AsyncStorage; if the old plain value exists, use it for this launch, write it to the secure store, read it back, and delete the plain copy only when the read-back matches. If any step fails the plain copy stays and the migration is retried next launch.

Every secure value is wrapped as `{"s": <sequence>, "v": "<value>"}`. If a secure write fails at runtime the value goes to an AsyncStorage fallback key with the same envelope, so the session survives a restart; at the next launch the copy with the highest sequence wins and is moved back into the secure store. A storage problem costs some security for a while, never the session.

**Unread is not empty.** If the secure store throws or does not answer (1.2 s per try, 3 tries at launch, about 4.6 s at most before the first render), the saved accounts are *unknown*. The app may show the sign-in screen, but it keeps retrying (with backoff, and whenever the app returns to the foreground) and shows the accounts as soon as they can be read. Nothing is written over the secure copy while it is unread, and it is not reset either. What the user does in that state goes to the plain fallback, flagged, with the ids of accounts signed out meanwhile.

**Recovery is a merge, not a replacement.** When the secure copy is read after all, it is merged with what the app holds *at that moment* (not a value captured when the read started, so a sign-in made during the read is kept): all accounts of both are kept, the app's entry and token win for an account in both, and accounts signed out while unread are left out, so a signed-out account does not return with its old, still valid token. The merged list is written behind any write still queued with an older value. A sign-out the secure store refuses (in the normal, read state) leaves a newer empty plain copy that wins at the next launch, which writes it through.

**Older build after this one.** If a raw AsyncStorage value written by an older build is found next to a secure copy with different content, the older build ran more recently: both lists are merged, with the older build's entries winning.

Known limits the owner should know:

- Keychain items survive an app uninstall on iOS, so a reinstall on the same phone comes back signed in. We do not wipe on "first launch", because inferring first launch from an unreadable AsyncStorage would sign people out.
- `ThisDeviceOnly` means a restore to a new phone needs a fresh sign-in. Deliberate: one token on two phones cannot both survive rotation.
- If Android loses its Keystore key (rare OEM bug) the secure value is unreadable and that device must sign in again. Inherent to Keystore storage.
- The Keychain cannot be read between a reboot and the first unlock. The app has no background launches today; when push (1A-08) adds them, a launch in that window must not treat "no accounts" as signed out.

## 7. Auth hardening (1A-18)

- **`POST /auth/switch`** needs a valid device token owned by the target account (`deviceToken`; if `userId` is also sent it must match the owner). Being linked is no longer enough: `{userId}` alone returns 403 `DEVICE_TOKEN_REQUIRED` unless it is the caller's own id. Shipped builds send the stored token whenever they have one, so switching between accounts signed in on the device keeps working. What stops working: switching to an account that was only linked on another device and never signed in on this one; the new client opens the add-account sign-in instead. Owner kill switch: `GOCHA_SWITCH_REQUIRES_DEVICE_TOKEN=false` restores the link-only path.
- Switch no longer deletes the presented token at once for token clients (a lost response used to strand the account). The new token is issued as its successor and the old one is retired on first use, as in section 3. Cookie-session (web) requests keep the immediate revoke, because there the bearer is shadowed by the session and would never be confirmed.
- **`POST /auth/clear-session`** is the supported route. `GET` stays for shipped builds, marked deprecated, and is ignored for browser requests that are not same-origin (`Sec-Fetch-Site`), which closes cross-site forced sign-out by navigation. Native clients do not send that header and are unaffected.
- Explicit sign-out revokes the token, the token it replaced, and every unused successor of either (its own and its siblings). A successor that is in use is left alone.
- **Rate limits** (per minute): `auth/token/rotate` 12 per token; `auth/device-token` 20 per user (was only the global 60); `auth/switch` 30 per IP (unchanged); OTP request/verify and review login unchanged; logout and clear-session stay on the global limiter so sign-out is never blocked by a tight limit.

Websocket auth is covered in `docs/design/realtime.md` section 2: one `private-user.{id}` channel, authorised at `POST /api/broadcasting/auth` with the same token. Not covered yet: rotating the web's localStorage tokens.
