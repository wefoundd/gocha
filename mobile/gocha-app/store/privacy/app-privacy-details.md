# App Store privacy details (Gocha iOS, Phase 1A build)

Answer sheet for **App Store Connect → App Privacy**. A person fills in the form;
this file says what to pick and why. Checked against the code on `phase/1a`
(December 2026, after PRs #58 media picking, #59 Keychain tokens, #62/#64 server
chat flags and settings, #63 voice and file messages, #65 private media).

The same list is declared in the app's privacy manifest,
`ios/GochaApp/PrivacyInfo.xcprivacy`. If you change one, change the other.

## What the iOS app does with data today

- **Account:** sign-in by email code (or the review login). Name, username, bio,
  status text, avatar and language go to our API (`app.gocha.ai`).
- **Messages:** text, photos (camera or library), videos, voice messages and files
  (document picker) are uploaded to our server and stored there, linked to the
  sender's account. Chat media sits on a private disk behind signed URLs.
- **Statuses, profile cards, business listings, community groups and group posts:**
  text, photos and videos the user enters, stored on our server. Addresses for
  businesses and groups are typed by the user (Google Places autocomplete runs on
  our server); the app never reads the device location.
- **Interaction records:** delivered/read times on messages and "who viewed my
  status" records, shown to other people in the app.
- **Settings:** read receipts, notification switches, and mute/hidden/locked chat
  flags are saved on the server so they follow the account.
- **On-device only (not "collected"):** sign-in tokens in the iOS Keychain, drafts,
  chat lists and theme in local storage.
- **AI (opt-in, off by default):** when a user turns on AI features, message text
  (with sender display names and file names) is sent to **OpenAI** for Catch Up
  summaries, translation and Gocha AI replies. No photos or files. Once voice-note
  transcription is switched on (2-08, server switch `GOCHA_TRANSCRIPTION_ENABLED`,
  off by default), the **audio of voice messages** sent by an opted-in user is
  also sent to OpenAI to make a transcript, shown only to opted-in readers. A
  transcript is kept as long as its voice message and deleted with it, and all of a
  user's transcripts are wiped when they turn AI features off.
- **Not present:** no analytics, crash reporting, advertising or attribution SDKs;
  no device location; no device contacts or address book; no Firebase on iPhone
  (phone sign-in is web-only for now); no push notifications yet; no device
  identifiers (IDFA/IDFV) sent to us.

## The form, question by question

**Do you or your third-party partners collect data from this app?** Yes.

For **every** data type below:

- **Purpose:** App Functionality only. (Not Analytics, not Product
  Personalization, not Developer's Advertising, not Third-Party Advertising.)
- **Linked to the user's identity:** Yes.
- **Used for tracking:** No.

| App Store category | Data type | Why it is collected |
|---|---|---|
| Contact Info | Email Address | Sign-in and the account |
| Contact Info | Name | Display name and username shown in chats |
| Identifiers | User ID | Account id used by the API |
| User Content | Emails or Text Messages | Chat messages stored on our server (Apple's "messages" type covers in-app messages) |
| User Content | Photos or Videos | Chat photos and videos, status media, avatar, profile card and business pictures |
| User Content | Audio Data | Voice messages recorded in a chat |
| User Content | Other User Content | Files sent in chats, bio and status text, profile cards, business listings, group posts and polls, reports a user files |
| Usage Data | Product Interaction | Message delivered/read times and status view records, used only to show receipts and viewers |

**Tracking:** No. Nothing is used to track users across other companies' apps or
websites, and the app has no `NSPrivacyTrackingDomains`.

## Answer "not collected" for these

| Category | Why not |
|---|---|
| Contact Info: Phone Number | The iOS app has no phone sign-in or phone entry yet (web only). Changes with native phone sign-in (1A-21), see below. |
| Contact Info: Physical Address, Other Contact Info | Not asked for. Business or group addresses are content the user publishes, declared as Other User Content. |
| Health and Fitness, Financial Info, Sensitive Info | Not collected. |
| Location (Precise, Coarse) | The app never reads device location. |
| Contacts | No access to the address book. |
| User Content: Gameplay Content, Customer Support | Not collected in the app (support is by email). |
| Browsing History, Search History | Search terms are sent to our API to run the search and are not stored. |
| Identifiers: Device ID | No device identifier is sent today. Changes with push (1A-08), see below. |
| Purchases | No purchases in Phase 1A. |
| Usage Data: Advertising Data, Other Usage Data | Not collected. |
| Diagnostics (Crash Data, Performance Data, Other) | No crash or performance SDK. Server error logs do not count as collected app data. |
| Other Data | Settings switches and chat flags are part of the account, not a separate data type. |

## Third parties

- **OpenAI** processes message text, and (once transcription is on) the audio of
  voice messages, for users who opted in to AI features. It
  acts as our service provider, so there is no separate answer in this form, but
  the privacy policy at https://gocha.ai/privacy must name it.
- **Google Places** receives the address text a user types (from our server, not
  from the device, with no user id attached).
- **react-native-image-picker** ships its own privacy manifest declaring Photos or
  Videos as not linked. That entry describes the SDK on its own. Gocha links the
  photos to the account, which is why the app declares them as linked.

## Required-reason APIs (privacy manifest only, not in this form)

`PrivacyInfo.xcprivacy` lists File Timestamp (C617.1, 3B52.1), System Boot Time
(35F9.1) and User Defaults (CA92.1). These come from React Native core,
AsyncStorage and react-native-image-picker, which also ship their own manifests.
React Native's `pod install` merges every pod's required-reason APIs into the app
manifest, so the list is kept here and `pod install` leaves the file unchanged.
The Phase 1A pods without a manifest (react-native-keychain, NitroSound,
NitroModules, @react-native-documents/picker, react-native-screens,
react-native-gesture-handler, react-native-safe-area-context) were checked and do
not call any required-reason API.

## Calls (Phase 1B): answers for the release that turns calls on

Calls are in the `phase/1b` code behind `calls.enabled` (off in production). Use
this section in the same release that switches calls on for store users. Checked
against `app_gocha/` (`calls` and `call_participants` tables, the call-log
message) and the call client in `src/calls/` on 2026-12-11.

**What happens to data in a call**

- **Live audio and video:** sent in real time from the device to the call
  service and on to the other participants. Gocha does **not record or store**
  call audio or video, and the call service is not asked to record (join tokens
  never grant recording). Under Apple's definition ("collect" means access for
  longer than needed to service the request in real time) live call media is
  **not collected**. Audio Data and Photos or Videos stay declared anyway, for
  voice messages and photos.
- **Encryption:** media is encrypted in transit with DTLS-SRTP (WebRTC). It is
  **not end-to-end encrypted yet**: the call service's media server can decrypt
  it in order to forward it. End-to-end media encryption is task 1B-07 and is off.
  Do not say "end-to-end encrypted calls" in the listing, review notes or privacy
  policy until 1B-07 ships.
- **Call records stored on our server** (kept until the account is deleted; no
  automatic pruning today):
  - `calls`: conversation, who started it, voice or video, state and end reason
    (ended, declined, missed, cancelled, busy…), started, answered and ended times.
  - `call_participants`: each participant's state and reason, joined and left
    times, the call service's session id, and `accepted_device`, the app's
    random install id (`X-Gocha-Device-Id`) of the device that answered, used to
    tell "answered on another device".
  - A chat message of type `call` per finished call, with kind, outcome and
    duration ("Voice call · 2:14", "Missed video call"), visible to the
    participants like any message.
- **Call service (processor): LiveKit Cloud. Pending the owner's account
  decision; not live until the LiveKit project and keys exist.** It receives the
  live media, the participant identity `u:{userId}` (no name, no metadata), the
  room name `call-{uuid}` and the device's IP address for the connection. It
  sends us webhooks (participant joined or left, room finished). Its own
  retention of connection logs must be checked in the LiveKit DPA before launch.
- **Camera and microphone:** asked the first time a call needs them (camera
  only for video calls). Microphone refused: the call goes on muted.
- **Account deletion:** deletes the user's participant rows, the calls they
  started and the call-log messages of those calls. A call they received stays
  in the caller's chat history with the other person's account.

**Changes in App Store Connect**

| Data type | Change | Purpose, linked, tracking |
|---|---|---|
| Identifiers → **Device ID** | **Add** (the random install id stored in `call_participants.accepted_device`; push will store it too) | App Functionality, linked, no tracking |
| Usage Data → Product Interaction | Already declared; now also covers call records (who called whom, when, how long, outcome) | unchanged |
| User Content → Emails or Text Messages | Already declared; the call-log rows are chat messages | unchanged |
| User Content → Audio Data, Photos or Videos | Already declared (voice messages, photos). Live call media is not collected | unchanged |
| Identifiers → User ID | Already declared; also sent to LiveKit as `u:{id}` | unchanged |

**Changes in `PrivacyInfo.xcprivacy`:** add `NSPrivacyCollectedDataTypeDeviceID`
(linked, App Functionality, not tracking), unless push already added it. Check
the LiveKit and WebRTC pods' own manifests and any required-reason APIs they use
after `pod install`.

**Changes in Info.plist:** none for this form. Background modes `voip` and
`audio` come with 1B-03 (see `store/calls-declarations.md`). Export compliance
changes because WebRTC brings its own encryption (same file, section 3.4).

**Third parties:** LiveKit (call media, pending), as a third-party partner whose
SDK is in the app and which processes data for us only. Name it in the privacy
policy.

## Answers that change when later features ship

| When this ships | Change in App Store Connect | Change in `PrivacyInfo.xcprivacy` |
|---|---|---|
| **Push notifications (1A-08, 1A-10):** the app registers an APNs device token with our API | Add **Identifiers → Device ID**: App Functionality, linked, no tracking. Push content goes through Apple (APNs) and Google (FCM) as service providers; hidden or locked chats send no sender or text. | Add `NSPrivacyCollectedDataTypeDeviceID` (linked, App Functionality). Check the Firebase Messaging pod's own manifest and do not repeat its entries. Push needs `UIBackgroundModes` `remote-notification` in Info.plist at that point. |
| **Native phone sign-in (1A-21):** Firebase Auth on iOS | Add **Contact Info → Phone Number**: App Functionality, linked. Firebase acts as our service provider. | Add `NSPrivacyCollectedDataTypePhoneNumber`. Firebase Auth brings its own manifest. |
| **Calls (Phase 1B)** | See the "Calls" section above: add Device ID; live media is not collected; call records fall under Product Interaction and messages. | Add Device ID. Camera and microphone strings already cover calls (1B-05). 1B-03 adds `voip` and `audio` to `UIBackgroundModes`. |
| **AI transcription (2-08, built, off) and Phase 4 AI** | Voice audio goes to OpenAI when transcription is on. Audio Data is already declared (App Functionality); no new type. The privacy policy must say voice messages of opted-in users are sent to OpenAI for transcription before the switch is turned on. If AI output is used to tailor what a user sees, add the **Product Personalization** purpose to the affected types. | Same purpose change. |
| **Any analytics or crash SDK** | Add Diagnostics (and Usage Data if it records taps). | Check the SDK's manifest; add only what it does not declare. |
| **Payments (Phase 3)** | Add Purchases / Financial Info as the payment flow requires. | Same. |

## Other App Store Connect answers

- **Privacy Policy URL:** https://gocha.ai/privacy. It must mention voice
  messages, files, photos and videos, read receipts, and OpenAI for AI features.
- **Support URL:** https://gocha.ai (support@gocha.ai)
- **Account deletion:** in the app at Settings → Delete account (guideline
  5.1.1(v)). It deletes the account, messages, statuses, profile cards, listings,
  uploaded files and sign-in tokens. Reports filed about a user are kept for
  moderation.
- **Age rating questionnaire:** "Unrestricted Web Access" = **No**.
  "User-Generated Content / Messaging and Chat" = **Yes**. The app has report,
  block, a word filter and account deletion. Expect 12+ or 17+ depending on the
  other answers.
- **Export compliance:** the Phase 1A build uses standard HTTPS only and
  `ITSAppUsesNonExemptEncryption` is `false` in Info.plist. Builds from
  `phase/1b` link WebRTC (its own DTLS-SRTP crypto), so this answer must be
  re-decided before the next upload: see `store/calls-declarations.md` section 3.4.
- **Content rights:** the app contains no third-party content you do not own.
