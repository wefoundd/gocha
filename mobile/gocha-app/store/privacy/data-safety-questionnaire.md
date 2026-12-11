# Google Play Data safety (Gocha Android, Phase 1A build; Phase 3 changes below)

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
  to OpenAI for summaries, translation and Gocha AI replies. Once voice-note
  transcription is switched on (2-08, off by default), the audio of their voice
  messages goes to OpenAI too, to make a transcript. Transcripts are kept as long as
  the voice message and deleted with it, and wiped when the user turns AI off.
- No analytics, crash reporting or ad SDKs, no device location, no contacts, no
  push notifications yet, no advertising ID, no Firebase on Android yet.

Android permissions in the release manifest: `INTERNET` and `RECORD_AUDIO`
(voice messages and calls, asked the first time the user records or calls). Since
1B-05 (`phase/1b`, calls behind `calls.enabled`): `CAMERA` (asked for a video
call only; photos still use the system camera app), `MODIFY_AUDIO_SETTINGS`,
`BLUETOOTH_CONNECT` (declared, not asked yet), `ACCESS_NETWORK_STATE` and
`VIBRATE`. No storage, location, contacts, biometric or notification permission,
and no foreground service yet.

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

## Calls (Phase 1B): answers for the release that turns calls on

Calls are in the `phase/1b` code behind `calls.enabled` (off in production). Use
this section in the release that switches them on. The iOS sheet has the full
description of what is stored (`app-privacy-details.md`, "Calls"); in short:

- **Live call audio and video** go from the device to the call service and on to
  the other participants in real time. Gocha does not record or store them.
  Under Play's rules this is still "collected" (it leaves the device), processed
  ephemerally. It is **not** end-to-end encrypted yet (1B-07 is off), so the
  end-to-end encryption exemption does **not** apply. It is encrypted in transit
  (DTLS-SRTP).
- **Call records** on our server until the account is deleted: participants,
  voice or video, outcome, start, answer and end times, duration, and a call row
  in the chat.
- **Install id:** the app's random per-install id is stored with the participant
  who answered (`call_participants.accepted_device`).
- **Call service: LiveKit Cloud (pending the owner's account decision).** A
  service provider processing data on our behalf, so not "sharing". It receives
  live media, the participant id `u:{userId}`, the room name and the IP address.

| Play category | Data type | Change | Notes |
|---|---|---|---|
| Device or other IDs | Device or other IDs | **Yes**, Shared No, Required, App functionality | Play's definition covers identifiers that relate to an app install. Push will need the same answer. |
| Audio files | Voice or sound recordings | Already Yes | Live call audio is also covered. Keep "processed ephemerally" **No**, because voice messages are stored. |
| Photos and videos | Videos | Already Yes | Live call video is also covered (same ephemeral answer). |
| App activity | App interactions | Already Yes | Now also call records (who called whom, when, how long, outcome). |
| Messages | Other in-app messages | Already Yes | Includes the call rows in chats. |
| Personal info | User IDs | Already Yes | Also sent to LiveKit as a service provider. |
| Security: encrypted in transit | | Still **Yes** | HTTPS for the API, DTLS-SRTP for call media. |

Do not describe calls as end-to-end encrypted anywhere in the listing until 1B-07
ships. Play Console declarations for the foreground service and full-screen intent
are in `store/calls-declarations.md`.

## Phase 3 (Gocha Business): answers for the release built from `phase/3`

Checked against `origin/phase/3` at `73a8c8e` on 2026-12-12 (3-17 admin pages
merged as #107; **(3-17)** marks what they added). The iOS sheet (`app-privacy-details.md`,
"Phase 3") has the full description of what each feature stores; in short:

- Owners: business listing (now with **phone**, email, opening hours), photos with
  a rights statement, catalog, verification documents (licence or registration,
  private, admins only), and, if AI extraction is switched on (off by default),
  website text and menu photos/PDFs sent to **OpenAI** for a draft the owner must
  review. Drafts and uploads are deleted after apply or after 30 days.
- Customers: orders and reservations with items, prices, a **delivery address**
  for delivery orders, notes, date, time and party size, linked to the account
  and shown to that business.
- Payments: **no payment sheet and no Stripe SDK in the Android app** in this
  build, and payments are switched off on the server. On the web app (when
  switched on) card details go only to Stripe from Stripe's own form; our server
  stores Stripe ids and amounts, never card data. Owner onboarding is on Stripe's
  hosted pages in the browser.
- Admin moderation: approve, reject, **(3-17)** suspend listings, review
  documents, resolve reports, **(3-17)** disable accounts. Uses data already
  collected; every admin action is in an append-only audit log.

| Play category | Data type | Change | Shared | Required or optional | Purpose |
|---|---|---|---|---|---|
| Personal info | **Phone number** | **Yes** (business contact phone on a listing) | No | Optional | App functionality |
| Personal info | **Address** | **Yes** (delivery address on a delivery order) | No (the customer sends it to the business by ordering: user-initiated) | Optional | App functionality |
| Financial info | **Purchase history** | **Yes** (orders and reservations, recorded even while payments are off) | No | Optional | App functionality |
| Financial info | Credit card, debit card or bank account number | **No** in this build (no card entry in the Android app). Re-decide when the native Stripe sheet ships | | | |
| Financial info | Credit score, Other financial info | No (payout figures are read from Stripe by our server, not collected from the device; lawyer to confirm) | | | |
| Personal info | Email address | Already Yes; now also the business contact email | No | Required | unchanged |
| Photos and videos | Photos | Already Yes; now also business, catalog and menu photos | No | Optional | unchanged |
| Files and docs | Files and docs | Already Yes; now also menu PDFs and business verification documents | No | Optional | App functionality, **add Fraud prevention, security, and compliance** (verification documents) |
| App activity | Other user-generated content | Already Yes; now also listings' catalog, hours, order and booking notes, reports | No | Optional | App functionality, **add Fraud prevention, security, and compliance** (moderation of listings and reports) |
| Personal info | User IDs | Already Yes | No | Required | App functionality, Account management, **add Fraud prevention, security, and compliance** **(3-17)** (account disable) |
| Messages | Other in-app messages | Already Yes; business chats and order cards | No | Required | unchanged |

"Shared" stays **No** for every row, on these grounds (lawyer to confirm):

- **OpenAI** processes website text and menu files on our behalf: a service
  provider, not sharing.
- **Stripe**: none of the Android app's data goes to Stripe in this build. When
  payments run (web now, native later), card data is entered by the user in
  Stripe's form for a payment they start, and Stripe processes it for the
  business and for us. Under Play's definitions that is a user-initiated transfer
  and/or a service provider. If the lawyer reads Stripe as an independent third
  party for Connect onboarding data, the business owner's email, business name and
  website (sent when the owner taps "Connect with Stripe") would be **Shared:
  Yes** under Personal info and App activity.
- **The business** receives the customer's order and address because the
  customer placed the order with it: a user-initiated transfer.

**Other Play Console items for Phase 3**

- **Financial features declaration** (App content): Play asks every app whether it
  offers financial features. This build takes no payment in the Android app, so
  the likely answer is that it offers none; re-answer when the native payment
  sheet ships. Owner decision; Google decides what its categories cover.
- **Payments policy:** orders are for physical goods and real-world services used
  outside the app, which Play's payments policy lets apps sell without Google
  Play Billing. Digital goods must stay out (merchant terms).
- **App access** (review instructions): the Phase 3 steps in
  `store/apple-app-store/REVIEW_NOTES.md` apply to Play as well.
- **Data deletion:** account deletion now also cancels open orders, deletes the
  user's businesses and documents, and keeps unlinked sale records (iOS sheet,
  "Account deletion in Phase 3"). Update the "Data retained after account
  deletion" text below and the public delete-account page. **(3-17)** A disabled
  account requests deletion by email.

## Answers that change when later features ship

| When this ships | Change in Play Console | Native config change |
|---|---|---|
| **Push notifications (1A-08, 1A-10):** the app registers an FCM token | **Device or other IDs: Yes**, Shared No (Google FCM is our service provider), Required, App functionality. Google counts FCM registration tokens as device IDs. | Add `POST_NOTIFICATIONS` (Android 13+) to the manifest, with the prompt at a sensible moment. |
| **Native phone sign-in (1A-21):** Firebase Auth on Android | **Phone number: Yes**, Shared No, Optional, App functionality and Account management. Firebase Auth may also use Play Integrity / reCAPTCHA; check Firebase's Data safety guidance for the SDK version added. | None expected beyond the Firebase SDK. |
| **Calls (Phase 1B)** | See the "Calls" section above: Device or other IDs becomes Yes; the other rows are already Yes. | `CAMERA` and the other call permissions are in (1B-05). 1B-04 adds the `phoneCall` service and its permissions; the Play declarations are in `store/calls-declarations.md`. |
| **AI transcription (2-08, built, off) and Phase 4 AI** | Voice recordings are already declared; OpenAI receives them as a service provider (still Shared: No). Name transcription and OpenAI in the privacy policy before the switch is turned on. If AI output personalises what a user sees, add the **Personalization** purpose to the affected rows. | None. |
| **Any analytics or crash SDK** | Crash logs / Diagnostics / App interactions with the Analytics purpose. | Per SDK. |
| **Phase 3 (Gocha Business)** | See the "Phase 3" section above: Phone number, Address and Purchase history become Yes; Fraud prevention purpose on three rows. | None (no new permission or SDK). |
| **Native Stripe payment sheet (3-15 native, waits on the owner-approved build check)** | Re-check **Credit card, debit card or bank account number** and Device or other IDs against Stripe's published Data safety guidance for the `@stripe/stripe-react-native` version added. Re-answer the Financial features declaration. | Google Pay wallet meta-data in the manifest (`docs/design/payments-stripe.md` section 8). |

## Data retained after account deletion

Deleting an account removes the user, their messages, statuses, profile cards,
listings, uploaded files and sign-in tokens. Reports filed about the user are kept
for moderation. Say this in the privacy policy.

From Phase 3 it also: cancels open orders and reservations (refund requested on
anything paid) and deletes the user's businesses, catalogs, photos, AI drafts,
menu uploads and verification documents. Kept without the user link: orders and
reservations as records of the sale (delivery address and notes cleared; a paid
order being fulfilled keeps its address until finished), the payment ledger,
refunds, disputes and payouts (no card data), and the append-only admin audit
log. How long sale records are kept is a lawyer decision
(`policy-and-terms-phase-3.md`).

## Owner actions in Play Console

1. Fill in the form with the answers above.
2. **Delete account URL:** Play needs a public web page. Either publish a page such
   as `https://gocha.ai/delete-account` that says "Sign in at https://app.gocha.ai/,
   open Settings → Delete account, or email support@gocha.ai from your account
   email", or enter `https://app.gocha.ai/` if Play accepts it.
3. **Privacy policy:** https://gocha.ai/privacy must cover voice messages, files,
   photos and videos, read receipts and OpenAI for AI features.
4. Re-check this form when push, phone sign-in or calls ship (table above).
   For the first `phase/3` build use the "Phase 3" section, and re-check the
   Financial features declaration.
5. When calls ship: the "Calls" section above, plus the foreground service and
   full-screen intent declarations in `store/calls-declarations.md`.
