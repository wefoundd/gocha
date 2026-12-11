# Calls: store declarations checklist (1B-09)

What Apple and Google ask for when Gocha calls ship to the stores, written so the
owner can paste it into the consoles. Prepared on `phase/1b` on 2026-12-11.
Policy sources are listed at the end with the date they were checked.

**State today.** The call client (1B-05) is in the app behind `calls.enabled`
(off in production). Calls ring only while the app is open. Nothing below is in
the native config yet: the background modes, foreground service and full-screen
intent come with the ringing work, **1B-03 (iOS)** and **1B-04 (Android)**.
Declaring them before the code that uses them exists is a common rejection reason
(Apple 2.5.4; Play asks for a demo video of each foreground service type), so
they are listed here, not added.

## 1. What 1B-03 and 1B-04 will add

### iOS (1B-03, `ios/GochaApp/Info.plist` and the Xcode target)

| Item | Value | Why |
|---|---|---|
| `UIBackgroundModes` | `voip` | Receive PushKit VoIP pushes and report them to CallKit. |
| `UIBackgroundModes` | `audio` | Keep call audio running with the screen locked or the app in the background. |
| `UIBackgroundModes` | `remote-notification` | Only if push (1A-10) has not already added it. Not needed for VoIP pushes. |
| Capability | Push Notifications (`aps-environment` entitlement) | APNs, VoIP topic `com.gochaapp.voip`. |
| Usage strings | none new | Camera and microphone strings already cover calls (section 4). |

Rules to respect in the code:
- Every VoIP push must be reported to CallKit (`reportNewIncomingCall`) before the
  PushKit completion handler returns, including a call that was already
  cancelled (report it, then end it). If the app does not, iOS terminates it and,
  after repeated failures, stops delivering VoIP pushes.
- `audio` must be used only during a call. Apple 2.5.4: background services only
  for their intended purpose.

### Android (1B-04, `android/app/src/main/AndroidManifest.xml`)

| Item | When it is used | Notes |
|---|---|---|
| `FOREGROUND_SERVICE` | Ringing and in-call service | Currently **removed** in the manifest (`tools:node="remove"`). 1B-04 must delete that line. |
| `FOREGROUND_SERVICE_PHONE_CALL` | Service type `phoneCall` while ringing and during the call | Needs `MANAGE_OWN_CALLS` declared (self-managed `ConnectionService`) or the dialer role. |
| `MANAGE_OWN_CALLS` | Self-managed `ConnectionService` (react-native-callkeep) | Also makes the app exempt from `POST_NOTIFICATIONS` for `CallStyle` notifications once a phone account is registered. |
| `USE_FULL_SCREEN_INTENT` | Incoming-call screen on a locked phone | Android 14+: granted by default only to calling and alarm apps, and only after the Play declaration (section 2.2). Check `NotificationManager.canUseFullScreenIntent()`; if false, fall back to a heads-up notification and offer `ACTION_MANAGE_APP_USE_FULL_SCREEN_INTENT`. |
| `POST_NOTIFICATIONS` | Missed-call and normal push notifications (Android 13+) | Probably added first by push (1A-10). Not needed to start a foreground service, and `CallStyle` from a self-managed calling app is exempt. |
| `FOREGROUND_SERVICE_MICROPHONE` | Add type `microphone` **after the user answers** | `RECORD_AUDIO` is a while-in-use permission: a `microphone` service cannot be created from the background. Start or upgrade the service from the answer tap (notification action or activity). |
| `FOREGROUND_SERVICE_CAMERA` | Add type `camera` after answering a **video** call, only if the camera must keep running with the app in the background | Same while-in-use rule. If the camera is stopped when the app leaves the screen, skip this type and its declaration. |
| `<service android:foregroundServiceType="phoneCall\|microphone[\|camera]">` | The call service | Each type listed here must be declared in Play Console. |
| `BLUETOOTH_CONNECT` | Headset routing | Already declared (1B-05); 1B-04 asks for it at call time. |

Rules to respect in the code:
- Start the ringing service only from a high-priority FCM data message and check
  `RemoteMessage.getPriority() == PRIORITY_HIGH`. A downgraded message cannot start
  a foreground service; fall back to a normal notification.
- Apps targeting Android 15+ (Gocha targets 36) cannot start a `phoneCall`
  service from `BOOT_COMPLETED`.

### Web

Nothing to declare. Web rings only while the tab is open.

## 2. Google Play Console

Path: **Play Console → Gocha → Policy and programs → App content**.

### 2.1 Foreground service permissions declaration

Needed for every foreground service type in the release manifest (targetSdk 34+).
For each type Play asks for: what the feature does, the user impact if the
system delays or interrupts it, a **video link**, and a use case from its list.

**Video requirement.** One short video per type (a single video can cover
`phoneCall` and `microphone`), uploaded to YouTube as unlisted or to Drive with
link access. It must show the steps a user takes to start the feature:
1. Sign in with the review account on phone A.
2. Open a 1:1 chat, tap the voice (or video) call button.
3. Show the incoming-call screen on phone B with its screen locked, answer from
   the lock screen.
4. Press Home on one phone and show the ongoing-call notification while the
   other person keeps talking.
5. Hang up and show the notification disappears.

**Type `phoneCall`**
- Use case: *Calling via Cellular/VoIP/Telecom APIs*.
- Description to paste:
  > Gocha lets people make voice and video calls to their chat contacts. When a
  > call comes in or is in progress, Gocha runs a phone call foreground service
  > with an ongoing call notification, so the call keeps ringing and connected
  > while the screen is locked or the user switches to another app. The service
  > starts only when a call rings or the user places a call, and stops as soon
  > as the call ends.
- User impact to paste:
  > If the service were delayed, an incoming call would not ring and the caller
  > would hear no answer. If it were stopped, an ongoing call would drop the
  > moment the user locked the phone or left the app.

**Type `microphone`**
- Use case: *Background Audio Access* (if the list offers a calling entry, pick
  that instead).
- Description to paste:
  > During a voice or video call the user answered, Gocha keeps capturing the
  > microphone so the other person can still hear them when the screen locks or
  > the user switches apps. The microphone is used only during an active call,
  > never recorded or stored, and released when the call ends.
- User impact to paste:
  > If interrupted, the other person in the call would stop hearing the user as
  > soon as they left the app.

**Type `camera`** (only if 1B-04 adds it)
- Use case: *Background Camera Streaming*.
- Description to paste:
  > During a video call, Gocha keeps the user's camera stream running while they
  > briefly switch to another app, so the call continues with video, like other
  > video chat apps. The camera is used only during a video call the user
  > started or answered, and stops when the call ends or the user turns video off.
- User impact to paste:
  > If interrupted, the other person would see the user's video freeze for the
  > rest of the call.

### 2.2 Full-screen intent declaration

Since Android 14, `USE_FULL_SCREEN_INTENT` is a special app access. Since
2025-01-22, for apps targeting Android 14+, Play keeps it on by default only for
apps whose core functionality is **calling** or **alarms**; others must ask the
user. Apps that use the permission must complete the declaration.

- Answer: **Yes, the app uses full-screen intent**, core functionality:
  **Calling** (receiving voice and video calls).
- Text to paste:
  > Gocha is a messaging app with voice and video calls. It uses a full-screen
  > intent only to show an incoming call screen (accept and decline) when a call
  > arrives while the phone is locked or the screen is off, like the phone app.
  > It is not used for messages, marketing or any other notification.
- Expect Google to judge whether calling is "core functionality" for a messaging
  app. If it is refused, the app still works: the ring shows as a heads-up
  notification and the app can send the user to the "Full screen
  notifications" setting. 1B-04 must handle `canUseFullScreenIntent() == false`.

### 2.3 Data safety

Update with `store/privacy/data-safety-questionnaire.md` ("Calls" section) in the
same release that turns calls on.

### 2.4 Review access

Play's review uses the `google-review@gocha.ai` login (Infisical
`GOCHA_REVIEW_LOGIN_PASSWORD`). A call needs a second account; see 3.2 for the
callee account and add the same text to **App content → App access**.

## 3. App Store Connect

### 3.1 Background modes and CallKit

No separate form. App Review checks that `voip` and `audio` are used for calls
only (2.5.4) and that every VoIP push shows a CallKit call. The VoIP push topic
needs the APNs key (or VoIP certificate) set up in the developer account; that is
the owner's step (section 5).

**China.** In 2018 Apple told developers that CallKit is not allowed in apps on
the China mainland storefront (MIIT request). No current Apple page was found to
confirm whether this still applies. Before release, either leave China out of the
app's availability or check with Apple; disabling CallKit for one region is not
planned.

### 3.2 Notes for the reviewer (add to `apple-app-store/REVIEW_NOTES.md` when calls ship)

Calls need two signed-in accounts. Prepare a second review account (for example
`google-review-2@gocha.ai`, a password login like the first; it does not exist
yet, see section 5) and put both in an existing 1:1 chat. Paste:

> **Voice and video calls.** Calls need a second account. We have signed in a
> second test account, "Gocha Review 2", on our own device and will keep it
> online during review hours (times and time zone: _fill in_). To test:
> 1. Sign in as `google-review@gocha.ai` (password above).
> 2. Open the chat "Gocha Review 2" and tap the phone or video icon at the top.
>    Our device answers; you can talk, mute, turn video on and off and hang up.
> 3. To see an incoming call, send any message in that chat. We will call you
>    back within a few minutes. Lock the iPhone first to see the CallKit screen.
> Alternatively, sign in to the second account yourself on another device
> (`google-review-2@gocha.ai`, password in the "Sign-in information" field
> notes) and call between the two devices.
> Call audio and video go through our call provider and are never recorded or
> stored. Only the call record (who, when, how long) is kept, shown as a row in
> the chat.

Fill the times, keep the device online and on the latest TestFlight build during
review.

### 3.3 App Privacy

Update with `store/privacy/app-privacy-details.md` ("Calls" section) and
`ios/GochaApp/PrivacyInfo.xcprivacy` in the same release.

### 3.4 Export compliance (encryption)

**This needs the owner's decision before the next iOS upload from `phase/1b`.**

- Today `Info.plist` has `ITSAppUsesNonExemptEncryption` = `false`, written when
  the app used only HTTPS through the operating system.
- Since 1B-05 the iOS build links `LiveKitWebRTC` (WebRTC 150.7871.04). Call media
  uses DTLS-SRTP (IETF standards: DTLS for key exchange, SRTP with AES) through
  WebRTC's own bundled crypto (BoringSSL and libsrtp), **not** Apple's operating
  system crypto. This applies even with `calls.enabled` off, because the code is in
  the binary.
- Apple's table: encryption "limited to that within the Apple operating system"
  needs no documents; "an industry standard algorithm, not provided within the
  Apple operating system" needs a **French encryption declaration** if the app is
  sold in France; proprietary algorithms need a CCATS as well. WebRTC is the
  second case.
- E2EE (1B-07, not on yet) would use LiveKit's frame encryption (AES-GCM, also a
  standard algorithm, implemented in WebRTC). Same category.
- So the likely answer: set `ITSAppUsesNonExemptEncryption` to `true`, answer the
  App Store Connect export questions (standard encryption, not proprietary), and
  either upload the French declaration or remove France from availability.
  Apple also notes that apps using exempt encryption may need the US annual
  self-classification report to BIS. **This is a legal answer the owner (or their
  adviser) must confirm; Apple says the developer is responsible for the
  classification.** The plist is not changed in this PR.

## 4. Permission strings (checked in 1B-09)

| Platform | Key | Current text | Verdict |
|---|---|---|---|
| iOS | `NSCameraUsageDescription` | "Gocha uses the camera when you take a photo to send in a chat or turn on your video in a call." | Accurate: the in-app camera takes photos only (`pickMedia.ts`), and video calls. Keep. |
| iOS | `NSMicrophoneUsageDescription` | "Gocha uses the microphone when you record a voice message or talk in a call." | Accurate (voice messages, voice and video calls). Keep. |
| iOS | `NSPhotoLibraryUsageDescription` | "…choose a photo or video to send in a chat, post to your status, or use as a profile, profile card or business picture." | Not call related. Keep. |
| iOS | `NSBluetoothAlwaysUsageDescription` | none | Not needed: headset routing goes through `AVAudioSession`, not CoreBluetooth. If an upload ever reports ITMS-90683 for it (a library linking CoreBluetooth), add: "Gocha uses Bluetooth only to play calls through your Bluetooth headset or car." |
| Android | `RECORD_AUDIO`, `CAMERA`, `BLUETOOTH_CONNECT` | System dialogs, no app text | Android shows its own localised text. Asked at call time (camera only for video). |

**Localisation.** iOS permission prompts are English only: the project has no
`InfoPlist.strings` (only `CFBundleDevelopmentRegion` `en`), and the app's 8
languages live in `src/i18n/strings.ts`, which iOS cannot use for these prompts.
Adding `InfoPlist.strings` for he, es, fr, ar, ru, de, pt is a separate small task
(needs `knownRegions` in the Xcode project); not done here.

## 5. Owner steps (consoles and accounts)

Only the owner can do these. None is needed until calls are switched on for a
store build.

1. **LiveKit Cloud account** (pending decision): create the project, put
   `LIVEKIT_URL`, `LIVEKIT_API_KEY`, `LIVEKIT_API_SECRET` in Infisical. Sign the
   LiveKit DPA, and name LiveKit in the privacy policy as the call processor.
2. **Apple Developer:** make sure the APNs key covers VoIP pushes for
   `com.gochaapp` (1B-03 confirms on the first real push); add the Push
   Notifications capability to the App ID.
3. **Export compliance:** decide section 3.4 before the next iOS upload from
   `phase/1b`; if sold in France, file the French declaration (ANSSI) and upload it.
4. **Second review account:** create `google-review-2@gocha.ai` (or another name)
   with a password login like the first, put its password in Infisical, and open a
   1:1 chat between the two review accounts.
5. **Play Console, App content:** foreground service declaration (2.1) with the
   demo video(s); full-screen intent declaration (2.2); Data safety update (2.3);
   App access text (2.4).
6. **App Store Connect:** App Privacy update (3.3), review notes (3.2), China
   availability decision (3.1).
7. **Privacy policy** at https://gocha.ai/privacy: add calls (live audio and video
   not recorded; call records kept; LiveKit as processor; camera, microphone and
   Bluetooth use).
8. Record the demo video after 1B-03/1B-04 are on a test build; the video must
   match the submitted build.

## Sources (checked 2026-12-11)

- Google Play, "Understanding foreground service and full-screen intent
  requirements": https://support.google.com/googleplay/android-developer/answer/13392821
  (per-type description, user impact, video link and use case; `phoneCall` use
  case "Calling via Cellular/VoIP/Telecom APIs"; full-screen intent on by default
  for apps targeting Android 14+ only with calling or alarm functionality from
  2025-01-22; declaration required since 2024-05-31).
- Android, foreground service types:
  https://developer.android.com/develop/background-work/services/fgs/service-types
  (`FOREGROUND_SERVICE_PHONE_CALL` needs `MANAGE_OWN_CALLS` or the dialer role;
  `microphone`/`camera` are while-in-use; no `phoneCall` start from
  `BOOT_COMPLETED` on Android 15+).
- Android, background start restrictions:
  https://developer.android.com/develop/background-work/services/fgs/restrictions-bg-start
  (high-priority FCM exemption and `getPriority()` check; while-in-use services
  cannot be created from the background; exemption when started from a
  notification interaction).
- Android, full-screen intent limits:
  https://source.android.com/docs/core/permissions/fsi-limits
  (`canUseFullScreenIntent()`, `ACTION_MANAGE_APP_USE_FULL_SCREEN_INTENT`,
  heads-up fallback).
- Android, notification permission:
  https://developer.android.com/develop/ui/views/notifications/notification-permission
  (`POST_NOTIFICATIONS` on 13+; not needed to launch a foreground service;
  `CallStyle` exemption for self-managed calling apps).
- Apple, App Review Guidelines: https://developer.apple.com/app-store/review/guidelines/
  (2.5.4 background services for intended purposes, VoIP included; 2.1 demo
  account; 5.1.1(ii) purpose strings).
- Apple, `pushRegistry(_:didReceiveIncomingPushWith:for:completion:)`:
  https://developer.apple.com/documentation/pushkit/pkpushregistrydelegate/pushregistry(_:didreceiveincomingpushwith:for:completion:)
  ("On iOS 13.0 and later, if you fail to report a call to CallKit, the system
  will terminate your app. Repeatedly failing to report calls may cause the
  system to stop delivering any more VoIP push notifications to your app.")
- Apple, responding to VoIP notifications from PushKit:
  https://developer.apple.com/documentation/pushkit/responding-to-voip-notifications-from-pushkit
  (`apns-expiration` 0; cancel over your own connection, not a second push).
- Google Play, Data safety form: https://support.google.com/googleplay/android-developer/answer/10787469
  (collection = leaving the device; ephemeral processing is still declared;
  end-to-end encrypted data exemption; service providers are not sharing;
  "Device or other IDs" covers identifiers of a device, browser or app).
- Apple, App privacy details: https://developer.apple.com/app-store/app-privacy-details/
  ("collect" means access longer than needed to service the request in real
  time; Device ID "or other device-level ID").
- Apple, complying with encryption export regulations:
  https://developer.apple.com/documentation/security/complying-with-encryption-export-regulations
  and export compliance documentation:
  https://developer.apple.com/help/app-store-connect/reference/app-information/export-compliance-documentation-for-encryption/
  (OS-only encryption needs no documents; standard algorithms not in the OS need
  the French declaration for France; annual self-classification report note).
- CallKit in China (2018 reports, current status not confirmed by Apple):
  https://developer.apple.com/forums/thread/103083
