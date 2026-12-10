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
  summaries, translation and Gocha AI replies. Text only: no audio, photos or files.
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

- **OpenAI** processes message text for users who opted in to AI features. It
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

## Answers that change when later features ship

| When this ships | Change in App Store Connect | Change in `PrivacyInfo.xcprivacy` |
|---|---|---|
| **Push notifications (1A-08, 1A-10):** the app registers an APNs device token with our API | Add **Identifiers → Device ID**: App Functionality, linked, no tracking. Push content goes through Apple (APNs) and Google (FCM) as service providers; hidden or locked chats send no sender or text. | Add `NSPrivacyCollectedDataTypeDeviceID` (linked, App Functionality). Check the Firebase Messaging pod's own manifest and do not repeat its entries. Push needs `UIBackgroundModes` `remote-notification` in Info.plist at that point. |
| **Native phone sign-in (1A-21):** Firebase Auth on iOS | Add **Contact Info → Phone Number**: App Functionality, linked. Firebase acts as our service provider. | Add `NSPrivacyCollectedDataTypePhoneNumber`. Firebase Auth brings its own manifest. |
| **Calls (Phase 1B)** | Live call audio and video are not stored, so they are not collected. Call history (who called whom, when, how long) is **Other User Content** or **Product Interaction**, App Functionality. | Same as the form. In Info.plist, widen the camera and microphone strings to cover calls, and VoIP push adds `voip` to `UIBackgroundModes`. |
| **AI transcription (2-08) and Phase 4 AI** | If voice audio is sent to an AI provider, Audio Data is already declared; update the privacy policy to name the provider. If AI output is used to tailor what a user sees, add the **Product Personalization** purpose to the affected types. | Same purpose change. |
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
- **Export compliance:** standard HTTPS only. `ITSAppUsesNonExemptEncryption` is
  `false` in Info.plist.
- **Content rights:** the app contains no third-party content you do not own.
