# Calls: spike result and design (1B-01)

Status: spike done 2026-12-11. All web facts were checked on that date. **Ran** = proven on this machine with the code in `spikes/calls/`. **Read** = from docs, registries or issue trackers, not run by us.

## 1. Decision

**Go with LiveKit, on LiveKit Cloud**, behind the 1B-02 provider interface. It fits, so no second provider was compared.
- Web and Android: plain and end-to-end encrypted calls ran.
- iOS: the SDK builds and runs in the simulator and receives plain and encrypted calls. Sending from iOS, and everything on a real iPhone, is not proven.
- E2EE is a **conditional go**: it stays behind a server flag until 1B-07 passes it on real iPhones (section 4).

## 2. SDK fit

| Package | Version | Peer deps | Result |
|---|---|---|---|
| `livekit-client` | 2.26.3 (2026-12-08) | none that matter | Ran: built with Vite 5, Chromium 160 and Firefox 162 |
| `@livekit/react-native` | 3.2.0 (2026-11-17) | `react *`, `react-native *`, `livekit-client ^2.20.0`, `@livekit/react-native-webrtc ^150.2.0` | Ran: Android and iOS simulator, RN 0.87, React 19.2.3, New Architecture, Hermes |
| `@livekit/react-native-webrtc` | 150.2.0 (2026-11-17) | `react-native >=0.60.0` | Ran: Android debug build on an API 34 emulator; iOS simulator build |

- Neither RN package is a TurboModule (no `codegenConfig`): they run through the New Architecture interop layer. That worked here. The SDK's own repo develops against RN 0.83, so 0.87 is our test, not theirs.
- iOS built for the simulator with the documented setup (below). This machine has Xcode 26.5 with simulators at `/Applications/Xcode-26-beta.app`, used through `DEVELOPER_DIR`.
- iOS needs two `source` lines at the top of the `Podfile` (`livekit/podspecs`, then `cdn.cocoapods.org`): CocoaPods trunk stopped taking new pods on 2026-12-02 and `LiveKitWebRTC 150.7871.04` is not on it. Ran: `pod install` fails without them and works with them.
- Web: the client is about 165 KB gzip plus a 103 KB E2EE worker. Load both with a dynamic `import()` when a call starts. The spike used its own Vite 5 project, not the app's `vite.config.ts`; the package needs no aliases. Since 1B-07 the app's own build emits the worker as `assets/livekit-client.e2ee.worker-*.js` (import with `?worker`), fetched only when an encrypted call connects.
- Open upstream issues to watch (read):
  - `livekit/client-sdk-react-native#468`: `new Room()` throws on Hermes/Android with RN 0.81. Not reproduced here.
  - `#436`: iOS link failure under dynamic frameworks with prebuilt React-Core. React Native Firebase 27 (push, 1A-10) needs dynamic frameworks, so 1B-03 must build both together first.
  - `#450`, `#422`: iOS audio stops or sends silence. `livekit/react-native-webrtc#121`: harmless Android E2EE error on a fast leave.

## 3. What ran

Server: `livekit/livekit-server` 1.14.0 in Docker.

| Scenario | Result |
|---|---|
| Chromium ↔ Chromium, audio + video | Both sides decode video (VP8) and audio |
| Chromium ↔ Chromium, E2EE, same key | Both decode; both report the other as encrypted |
| E2EE, different keys | 0 video frames, no audio, `InvalidKey: Decryption failed` on both sides |
| E2EE sender, receiver with no key | 0 video frames; audio decodes to noise only |
| Chromium ↔ Firefox, and Firefox ↔ Firefox, plain and E2EE | Both decode |
| Playwright WebKit | Could not open a peer connection even without E2EE. A tool limit: it says nothing about Safari |
| Android (RN 0.87) ↔ Chromium, plain | Both decode audio and video; video renders on the emulator |
| Android ↔ Chromium, E2EE, same key | Both decode. With a wrong key on the web side: 0 frames both ways |
| iOS simulator (iOS 18.6, RN 0.87, Xcode 26.5) ← Chromium | Builds, joins, decodes and renders video and audio, plain and E2EE; wrong key gives 0 frames. The simulator has no camera and sent no audio, so iOS → others did not run |
| Tokens | HS256; wrong secret and missing `roomJoin` get 401; a token 5 s past `exp` is still accepted, 120 s past is refused |
| Webhooks | Received and signature-verified: `room_started`, `participant_joined`, `participant_left`, `participant_connection_aborted`, `track_published`, `track_unpublished`, `room_finished` |
| Reconnect | Signal-only reconnect: no webhook. Full reconnect: `participant_left` then `participant_joined` about 0.1 s later, same identity, **new participant `sid`** |
| Same identity joins twice | `participant_left` (old `sid`) and `participant_joined` (new `sid`) at once; the first client is disconnected with `DUPLICATE_IDENTITY` |

Not run: real devices, Safari, sending from iOS, TURN, weak networks, group size (1B-10), LiveKit Cloud itself.

## 4. End-to-end media encryption

**Status after 1B-07 (2026-12-11).** Built in the app and the API, off by default (`GOCHA_CALLS_E2EE=false`). "Spike" = the throwaway code in `spikes/calls/`. "App" = the real call code of `mobile/gocha-app` against the real API.

| Platform | Spike (1B-01) | App (1B-07) |
|---|---|---|
| Chrome | Ran | **Ran**: 1:1 and 3-person group video calls in headless Chromium, both directions decode; a client with a wrong key decodes 0 frames and hears nothing |
| Firefox | Ran. Upstream `client-sdk-js#2103` (open) reports Firefox-to-Chrome failures; not reproduced | Not run |
| Safari (macOS, iOS) | Read only. The client needs `RTCRtpScriptTransform`, which MDN lists as available in all current browsers since October 2025 | Not run. Test on real Safari |
| Android (RN) | Ran on the emulator against Chromium, VP8 | Built (`assembleDebug`), same SDK calls as the spike. No call run |
| iOS (RN) | Ran in the simulator for receiving only. Sending is not proven, and that is the direction of the open bug below | Same code as Android. Not built or run in 1B-07 |

How the app run was done and how to repeat it: `spikes/calls/README.md`, "App call proof". What must pass on real devices before the flag is turned on: `calls-backend.md` section 12.

- Risk: `livekit/react-native-webrtc#88` (open since 2026-06, no maintainer reply): with E2EE, iPhone video shows black on one Samsung subscriber, any codec. The RN E2EE classes are marked `@experimental`.
- So `e2ee` is a per-call server flag (`calls.e2ee`, from `GOCHA_CALLS_E2EE`). It is turned on only after iPhone ↔ Android ↔ web pass on real devices; otherwise we ship transport encryption (DTLS-SRTP, always on) and say so, as the plan allows.
- AV1 does not work with E2EE (read, client source). Keep the default VP8.
- **Key exchange for 1B (built in 1B-07):** the server makes a random 32-byte key per call and returns it only in the join response (HTTPS, Sanctum), with the token. It is never put in a push, a Reverb event or a log, is encrypted in the database, and is deleted when the call ends. Clients use shared-key mode (`ExternalE2EEKeyProvider.setKey` on web, `RNKeyProvider.setSharedKey` on native); the two interoperate (ran in the spike). Both get the key as the same base64 text and pass that text as it is (a string, so both sides derive with PBKDF2, the mode LiveKit recommends across SDKs).
- **Join rule (1B-07):** a client that is asked for encryption joins encrypted or leaves. It never falls back to a plain room, a local track that is not marked encrypted ends the call on that device, and a call that was joined encrypted is left (not rejoined) if a later token comes without a key.
- **Native is not proven fail-closed on the first frames.** `RNE2EEManager` attaches the sender cryptor on `LocalTrackPublished`, and `RNKeyProvider` uses `discardFrameWhenCryptorNotReady=false`, so iOS and Android may send the first frames of a track unencrypted. Until a packet capture on real devices shows ciphertext from the first packet, do not call native fail-closed (`calls-backend.md` section 12, item 7).
- A remote participant who publishes plain tracks only clears the "Encrypted" label on the others; the call goes on. That is acceptable because the server refuses builds without the capability header, so only an old or modified client could do it.
- Decryption errors (`RoomEvent.EncryptionError`) are counted and logged (`console.warn`, at 1, 2, 4, 8...). The user sees nothing.
- **What that protects:** LiveKit and the network cannot read the media. Gocha's server holds the key during the call, so this is not "only the participants can ever read it". Do not word it that way. Closing that gap needs per-device keys, which is the unscheduled E2E chat work (L-01).
- A member removed mid-call keeps the old key: the server calls `RemoveParticipant` and gives no new token, so they get no media. The key is not rotated (not built in 1B-07).

## 5. Managed or self-hosted

**Recommend LiveKit Cloud.**
- The VPS is shared with Rydit. LiveKit's guide says capacity is bound by CPU and bandwidth, recommends compute-optimised hosts with host networking, and needs UDP 50000-60000 (or 7882), TCP 7881 and Redis.
- TURN/TLS must be on port 443 with its own domain and certificate. nginx already owns 443 on the VPS, so self-hosting needs a second IP or another machine.
- Cloud includes TURN/UDP and TURN/TLS on 443 and a global edge. Users behind strict firewalls need `*.livekit.cloud` and `*.turn.livekit.cloud` on TCP 443.
- Lock-in is low: the server is open source and the SDKs are the same, so moving to self-hosting later changes config behind the provider interface.

Pricing, from https://livekit.com/pricing on 2026-12-11 (LiveKit can change it):

| Plan | Price | WebRTC minutes included, then | Downstream data included, then | Concurrent connections |
|---|---|---|---|---|
| Build | $0 | 5,000, no overage listed | 50 GB | 100 |
| Ship | from $50/month | 150,000, then $0.0005/min | 250 GB, then $0.12/GB | 1,000 |
| Scale | from $500/month | 1.5M, then $0.0004/min | 3 TB, then $0.10/GB | 5,000 |

- **Example only, not a forecast**, assuming a minute is counted per connected participant: 1,000 five-minute 1:1 calls a day is 300,000 minutes a month, so on Ship $50 + 150,000 × $0.0005 = $125, plus data. Video data depends on quality and is not estimated here.

Owner decides or buys: the LiveKit Cloud account and plan (Build is enough to develop), the region, and three secrets for Infisical: `LIVEKIT_URL`, `LIVEKIT_API_KEY`, `LIVEKIT_API_SECRET`. Use a separate project for staging. The secret must be 32 characters or more: the backend's JWT library (`firebase/php-jwt` v7) refuses shorter HS256 secrets, so the `devkey` / `secret` pair of `livekit-server --dev` does not work with it (LiveKit Cloud secrets are longer; for a local server see `spikes/calls/README.md`).

## 6. Ringing (1B-03, 1B-04)

Signalling is ours: REST changes state, Reverb `private-user.{id}` carries `call.*` events, push only wakes the device.

**iOS: PushKit VoIP → CallKit**
- Apple: every VoIP push must report a call to CallKit, or iOS kills the app and may stop delivering them. So the native `AppDelegate` reports the call before JS runs, including for a call that was already cancelled (report it, then end it).
- FCM does not carry VoIP pushes (read; no official statement found). The backend sends to APNs directly: `apns-push-type: voip`, topic `com.gochaapp.voip`, `apns-expiration` 0, with the VoIP token stored as its own token kind. The same `.p8` key as normal push should work (inferred from Apple's docs; confirm on the first real push).
- A cancelled ring is ended over the socket or on answer, not by a second push. Background modes: `voip`, `audio`.

**Android: high-priority FCM data message → ringing**
- Start a foreground service of type `phoneCall` (needs `FOREGROUND_SERVICE_PHONE_CALL` and `MANAGE_OWN_CALLS`) and show a `CallStyle` notification with a full-screen intent.
- Microphone and camera service types cannot start from the background: add them after the user answers.
- Check `RemoteMessage.getPriority()`: a downgraded message cannot start the service, so fall back to a normal notification.
- Play Console: declare the full-screen intent (calling apps keep it by default on Android 14+) and each foreground service type, with a demo video. Approval is Google's.

**Web:** rings only while the app is open, from `call.ringing` on the Reverb channel. A closed tab can get at most a normal web push.

**Libraries**

| Library | Version | RN 0.87 status (read) | Use |
|---|---|---|---|
| `react-native-callkeep` | 4.6.1 (2026-10-18) | README: tested on 0.87 with New Architecture. Interop module. Revived in October after years idle | CallKit and Android `ConnectionService`, behind our own wrapper |
| `react-native-voip-push-notification` | 3.4.0 (2026-11-24) | Interop module, no New Architecture statement | PushKit token and events |
| `@react-native-firebase/messaging` | 27.2.0 | TurboModule; needs dynamic frameworks on iOS | FCM (already planned in 1A-10) |
| `@notifee/react-native` | archived | | Do not use |

Proposal: start with callkeep and voip-push-notification behind a thin `callRinging` module. LiveKit's archived example used a custom PushKit module, so replacing them with our own Swift and Kotlin is the fallback if either misbehaves on 0.87. Neither was built in this spike.

## 7. Backend contract (1B-02)

**Provider interface.** `mintJoinToken(room, identity, ttl)`, `createRoom(room, maxParticipants, emptyTimeout)`, `deleteRoom(room)`, `removeParticipant(room, identity)`, `parseWebhook(rawBody, authorizationHeader)`. The PHP SDK `agence104/livekit-server-sdk` 1.3.5 (community, PHP ^8.1) covers all five; a token is also easy to sign by hand (ran in `token-check.mjs`).

**Room.** One room per call, never per conversation: `call-{callUuid}`. Our database maps a conversation to its one active call. A stable per-conversation name would let an old token join a later call.
- Call `createRoom` before handing out any token, with `max_participants` (2 for 1:1, the Q6 cap for groups) and `empty_timeout` just above the ring timeout. A join token alone creates the room with default settings (ran).
- When a call ends, call `deleteRoom`: it disconnects everyone.

**Token (JWT, HS256, signed with the API secret).**

| Claim | Value |
|---|---|
| `iss` | API key |
| `sub` | `u:{userId}`. One live connection per user per call: a second device joining with the same identity replaces the first |
| `nbf`, `exp` | now, now + 60 s. Expiry only gates the first connect; the server refreshes connected clients itself (read). Allow about a minute of leeway on top (ran) |
| `video` | `{room, roomJoin: true, canPublish: true, canSubscribe: true, canPublishData: true, canPublishSources: ["microphone", "camera"]}` |
| never | `roomCreate`, `roomAdmin`, `roomList`, `roomRecord`, `hidden`, `name`, `metadata` (no personal data goes to the provider) |

- Mint only for a user who may list the conversation now, is not blocked, and whose call is ringing or active: on start (caller), on accept (callee), and on `POST /calls/{id}/token` for a reconnect.
- Join response: `{url, token, room, e2ee: {key, keyIndex} | null}`. `url` comes from server config, never hard-coded in the app.

**Webhooks.** `POST /api/webhooks/livekit`, no Sanctum.
- Verify before parsing: the `Authorization` header is a JWT signed with the API secret whose `sha256` claim is the hash of the raw body. Content type is `application/webhook+json`, so read `$request->getContent()`.
- Answer 200 fast and queue the work. Delivery is not guaranteed and can repeat: dedupe on the event `id`, order by `createdAt`, keep handlers idempotent.

| Event | Action |
|---|---|
| `participant_joined` | store the participant `sid` as the user's current one, set `joined_at`, clear `left_at`; first callee join makes the call active |
| `participant_left`, `participant_connection_aborted` | ignore if its `sid` is not the user's current one; otherwise set `left_at` and start a grace timer (about 15 s). End a 1:1 call only if that user has no joined participant when it fires |
| `room_finished` | end the call if still open; this is the final duration |
| `room_started`, `track_*`, others | acknowledge and ignore |

- Ring timeout, missed, declined, busy and cancelled are **our** state machine and scheduler, not webhooks.
- **A reconnect looks like leave then join (ran, section 3).** Without the grace timer and the `sid` check, a network switch or a second device would end a 1:1 call.
- Reconcile: a scheduled job closes calls that are active in our database but have no room at the provider. Built in `gocha:calls-sweep` after 1B-10 (calls-backend.md section 8).
