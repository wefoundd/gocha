# Google Play Data safety (Gocha Android, Phase 1A build)

Answer sheet for **Play Console → App content → Data safety**. A person fills in
the form; this file says what to pick and why. Checked against the code on
`phase/1a` (December 2026). The iOS answers are in `app-privacy-details.md`; keep
the two in step.

## What the Android app does with data today

- Sign-in by email code (or the review login). Phone sign-in is web-only for now.
- Messages, photos (system photo picker or camera app), videos, voice messages and
  files (system document picker) are uploaded to our API at `app.gocha.ai` and
  stored there, linked to the account. Chat media is on a private disk behind
  signed URLs.
- Profile, statuses, profile cards, business listings, community groups and group
  posts are stored on our server. Business and group addresses are typed by the
  user; the app never reads device location.
- Message delivered/read times and status view records are stored and shown to
  other people in the app.
- Settings (read receipts, notification switches, mute/hidden/locked chats) are
  saved on the server.
- Sign-in tokens stay on the device in the Android Keystore (react-native-keychain).
- AI features are off by default. When a user turns them on, message text is sent
  to OpenAI for summaries, translation and Gocha AI replies (text only).
- No analytics, crash reporting or ad SDKs, no device location, no contacts, no
  push notifications yet, no advertising ID, no Firebase on Android yet.

Android permissions in the release manifest: `INTERNET` and `RECORD_AUDIO`
(voice messages, asked the first time the user records). No camera, storage,
location, contacts, biometric or notification permission.

## Section 1: Data collection and security

| Question | Answer |
|---|---|
| Does your app collect or share any of the required user data types? | **Yes** |
| Is all of the user data collected by your app encrypted in transit? | **Yes** (HTTPS only; release builds set `usesCleartextTraffic=false`) |
| Which of the following methods of account creation does your app support? | **Username and other authentication** (email address plus a one-time code). The Play review account signs in with a password, but users cannot create password accounts. |
| Do you provide a way for users to request that their data is deleted? | **Yes**, in the app (Settings → Delete account) and on the web app at https://app.gocha.ai/ (same screen). |
| Delete account URL | A public page that explains the steps; see "Owner actions" below. |

## Section 2: Data types

"Shared" means sent to a third party. Under Play's rules, transfers to service
providers that process data on our behalf (OpenAI for opted-in AI features) and
transfers the user starts (sending a message to another user) are **not** sharing.
So every row below is **Shared: No**.

For every collected row: **Processed ephemerally: No**, **Purpose: App
functionality** (plus Account management where noted). No row is used for
analytics, advertising, personalisation or fraud prevention.

| Play category | Data type | Collected | Shared | Required or optional | Purpose |
|---|---|---|---|---|---|
| Personal info | Name | Yes | No | Required | App functionality, Account management |
| Personal info | Email address | Yes | No | Required | App functionality, Account management |
| Personal info | User IDs | Yes | No | Required | App functionality, Account management |
| Personal info | Phone number | **No** (web only today) | | | |
| Personal info | Address, Race and ethnicity, Political or religious beliefs, Sexual orientation, Other info | No | | | |
| Financial info | All | No | | | |
| Health and fitness | All | No | | | |
| Messages | Other in-app messages | Yes | No | Required | App functionality |
| Messages | Emails, SMS or MMS | No | | | |
| Photos and videos | Photos | Yes | No | Optional | App functionality |
| Photos and videos | Videos | Yes | No | Optional | App functionality |
| Audio files | Voice or sound recordings | Yes | No | Optional | App functionality |
| Audio files | Music files, Other audio files | No (an audio file sent with the file picker is counted under Files and docs) | | | |
| Files and docs | Files and docs | Yes | No | Optional | App functionality |
| Calendar | Calendar events | No | | | |
| Contacts | Contacts | No | | | |
| App activity | App interactions | Yes | No | Required | App functionality (message read times and status views, shown to other users; not analytics) |
| App activity | In-app search history | No (search terms are not stored) | | | |
| App activity | Installed apps | No | | | |
| App activity | Other user-generated content | Yes | No | Optional | App functionality (bio, status text, profile cards, business listings, group posts and polls, reports) |
| App activity | Other actions | No | | | |
| Web browsing | Web browsing history | No | | | |
| App info and performance | Crash logs, Diagnostics, Other app performance data | No | | | |
| Device or other IDs | Device or other IDs | **No** (until push ships) | | | |
| Location | Approximate, Precise | No | | | |

## Answers that change when later features ship

| When this ships | Change in Play Console | Native config change |
|---|---|---|
| **Push notifications (1A-08, 1A-10):** the app registers an FCM token | **Device or other IDs: Yes**, Shared No (Google FCM is our service provider), Required, App functionality. Google counts FCM registration tokens as device IDs. | Add `POST_NOTIFICATIONS` (Android 13+) to the manifest, with the prompt at a sensible moment. |
| **Native phone sign-in (1A-21):** Firebase Auth on Android | **Phone number: Yes**, Shared No, Optional, App functionality and Account management. Firebase Auth may also use Play Integrity / reCAPTCHA; check Firebase's Data safety guidance for the SDK version added. | None expected beyond the Firebase SDK. |
| **Calls (Phase 1B)** | Live call audio and video are not stored (no change). Call history: App interactions (already Yes). | `CAMERA` (video calls), `FOREGROUND_SERVICE_*` and the Play declarations for calls; full-screen intent declaration if used. |
| **AI transcription (2-08) and Phase 4 AI** | Voice recordings are already declared. Keep OpenAI (or the chosen provider) as a service provider and named in the privacy policy. If AI output personalises what a user sees, add the **Personalization** purpose to the affected rows. | None. |
| **Any analytics or crash SDK** | Crash logs / Diagnostics / App interactions with the Analytics purpose. | Per SDK. |
| **Payments (Phase 3)** | Financial info and Purchase history as the payment flow requires. | Per SDK. |

## Data retained after account deletion

Deleting an account removes the user, their messages, statuses, profile cards,
listings, uploaded files and sign-in tokens. Reports filed about the user are kept
for moderation. Say this in the privacy policy.

## Owner actions in Play Console

1. Fill in the form with the answers above.
2. **Delete account URL:** Play needs a public web page. Either publish a page such
   as `https://gocha.ai/delete-account` that says "Sign in at https://app.gocha.ai/,
   open Settings → Delete account, or email support@gocha.ai from your account
   email", or enter `https://app.gocha.ai/` if Play accepts it.
3. **Privacy policy:** https://gocha.ai/privacy must cover voice messages, files,
   photos and videos, read receipts and OpenAI for AI features.
4. Re-check this form when push, phone sign-in or calls ship (table above).
