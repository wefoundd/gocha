# Calls: load and network test (1B-10)

Status: run 2026-12-11 on one laptop. Harness: `tests/load/calls/` (scripts only, no app code changed). Raw JSON stays out of git.

**Read this first.** Every client, the SFU, the API and the database ran on one 2019 MacBook Pro (i9-9980HK, 8 cores / 16 threads, 32 GB; Docker = OrbStack VM with 6 CPUs), which other work was using at the same time (load average up to 340). Real calls have one phone per person and LiveKit Cloud's servers. So these numbers are a **pessimistic, unrealistic proxy**: they say where this laptop breaks, not where Gocha breaks. Group sizes are the weakest part of the data.

## Setup

- LiveKit 1.14.0 in Docker, key and 48-character secret made per run by `up.sh`, never committed; webhooks to the local API.
- Laravel API (`php -S`, 12 workers, no opcache, `QUEUE_CONNECTION=sync`, no Reverb so the app polls) on MariaDB 10.11 in Docker; calls on through a temporary `app_gocha/.env` that `down.sh` deletes.
- The real web build (`npm run build:web`, gzip like nginx), one headless Chromium page per user (fake 720p camera at 20 fps, fake mic), signed in with a seeded device token, opened on the chat. Caller taps the call button, others tap Accept on the ring (found by polling) or Join on the banner.
- `getStats` per page: inbound fps, height, loss, jitter, freezes, audio loss and concealment, selected-pair RTT, send limit. Connect time = tap to first peer connection connected; first media = answer to first decoded frame (audio sample for voice).
- Group pages use a 1280×720 window (9 tiles a page). "Good" = at least 15 fps, under 3% audio loss, no client in audio-only, every remote video decoding.

## How network conditions were applied (and what did not work)

| Method | Result |
|---|---|
| CDP `Network.emulateNetworkConditions`, `packetLoss` | **No effect on WebRTC.** 15% set, 0% loss in stats (run twice). |
| CDP `latency`, throughput | Work, **but only for peer connections created after they are set**: RTT 302 ms, send limit `bandwidth` at 360p. Changing them mid-call changed nothing. |
| `tc netem` sidecar in LiveKit's network namespace, filtered by the client's UDP port (egress direct, ingress via `ifb`) | **Used for all results.** One participant's link, both directions, mid-call. Proven: RTT 304 ms, loss 5.0% / 12.4% measured on that side only. Needs `--force-webrtc-ip-handling-policy=default_public_interface_only`; without it ICE moved to another local interface and escaped the filter (LiveKit log: "ice reconnected or switched pair"). |
| Network cut | netem 100% on the UDP port and on ICE-TCP 17881, plus CDP offline for HTTP, plus a Playwright WebSocket relay that drops LiveKit signal traffic (CDP offline does not touch an open WebSocket). |

Media path: LiveKit on its container IP (OrbStack routes it directly). Through the published UDP port (`--node-ip 127.0.0.1`) 9 video and 16 voice participants lost 17-72% of audio, so that path is not used.

## 1:1 video, one side on a bad link

| Condition (bad side, both ways) | Good side receives | Bad side receives | "Poor connection" | Connect / first media |
|---|---|---|---|---|
| none | 20 fps, 720p, 0% loss | 20 fps, 720p | no | 0.8-3.5 s / 0.9-1.3 s |
| 5% loss | 17 fps, 720p, audio loss 5.4%, concealment 0.2% | 20 fps, 720p, video loss 5.0% before repair | no | 1.5-3.5 s / 3.7-4.2 s |
| 15% loss | 16 fps, 360p, 3.7 s frozen in 30 s, audio loss 15% | 19 fps, 720p, video loss 12%; sends 360p | **no** | 1.0-3.9 s / 1.1-1.5 s |
| 300 ms RTT | 20 fps, 720p | 20 fps, 720p, RTT 304 ms | no | 0.7-1.9 s / 0.9-1.3 s |
| 500 kbps | 15 fps, 180p | 9 fps, concealment 12%; sends 360p | yes, both | 1.3-5.3 s / 1.4-1.7 s |

Connect includes the lazy load of the call SDK on the first call and the caller's own ringing. With CDP set before the call (both pages): 500 kbps connect 3.4-7.3 s, first media 3.5-4.9 s; 300 ms RTT first media 1.7-1.9 s.

## Groups (all pages on this laptop)

| Size | Kind | Result | Notes |
|---|---|---|---|
| 3 | video | **good**: 20 fps, 360p tiles, 0% loss, first media 1.3-1.5 s | host CPU 52% |
| 6 | video | **borderline**: run A 19 fps, audio loss 1.5%; run B 18 fps (min 15), audio loss 8.7%, one page fell back to audio-only | host CPU 79%, SFU 117-214% |
| 9, 12, 16 | video | **broken**: audio loss 53-86%, most pages in audio-only, joins up to 57 s | laptop saturated |
| 8 | voice | **good**: 0% loss, first audio 1.8-3.6 s | |
| 12, 16 | voice | broken: audio loss 55% / 86% | |
| 24 / 32 | voice | 24: no page received audio; 32: pages did not render the chat in 30 s | not measurable here |

Without browsers (`sfu-only.sh`, LiveKit's own load tester in the SFU's namespace): 16 video publishers and 16 subscribers on a 4×4 layout got 256/256 tracks, 60 Mbit/s, **0% loss, SFU at 34% CPU**; 32 voice publishers and 32 subscribers, 0% loss, SFU 81%. So the local SFU was not the limit: **the laptop running every browser was.**

**Largest group that stayed good on this machine: 3 with video (6 is borderline), 8 voice only.**

## Weak-connection audio-only fallback (groups)

One person on 20% loss + 200 ms + 300 kbps both ways for 40 s, then a clean link:

| Group | "Poor connection" | Audio-only | During the weak 40 s | Video back after recovery |
|---|---|---|---|---|
| 4 | 8 s | 12 s | held | 28 s |
| 3 (two runs) | 4 s | 8 s | **video came back at about 30 s, audio-only again at 38 s** | 18 s |

The fallback works and video returns. On a lasting weak link it could flap (finding 1, since fixed with a backoff).

## Reconnect (full cut: media, signal and HTTP)

| Cut | 1:1 | Group of 3 |
|---|---|---|
| 5 s | no "Reconnecting", media back 0.5 s after restore | same |
| 20 s | "Reconnecting…", media back 7.7 s after restore, same call | not run |
| 45 s | **call ended for both** ("Call ended") | dropped user removed, call goes on for the others |

`POST /calls/{id}/token` was **never called**: the SDK's own resume handled short cuts, and after about 30 s LiveKit closed the participant, the server's 15 s grace ran out and the user was out. The app's token-rejoin path is still unexercised.

## Server: start, accept, leave under concurrency (MariaDB 10.11)

| Burst | p50 / p95 / max ms | Result |
|---|---|---|
| one at a time (baseline; `/api/health` alone p50 277 ms) | start 462, accept 383, leave 487 | |
| 50 1:1 starts at once | 3626 / 13575 / 14526 | 50 × 201 |
| 50 accepts at once | 3159 / 11897 / 12648 | 50 × 200 |
| 100 token refreshes at once | 2945 / 13173 / 14490 | 100 × 200 |
| 100 leaves at once (both sides of 50 calls) | 3447 / 15967 / 17445 | 50 ended, 50 call-log messages, 0 live columns left |
| 20 members of one group press call at once | 1211 / 3900 | 1 call, 19 × `409 CALL_IN_PROGRESS` with its id |
| 32-person group, 31 accepts at once | 965 / 4185 | 32 accepted, then ended `hangup` |

No deadlock, no 5xx, no duplicate call. Latency is queueing on 12 `php -S` workers without opcache, not a property of the code; production php-fpm will differ.

## Findings

Found with the app code unchanged; all five fixed afterwards on `fix/1b-10-findings` (tests only, not re-run under this harness).

1. **Audio-only fallback flaps under a lasting weak link** (`livekitMedia.ts`, 1B-06). Twice with 3 people: audio-only, then video back about 22 s later while the link is still weak, then audio-only again 8 s later, for as long as the link stays bad. With video unsubscribed the client's own quality reads good, so the 15 s timer brings it back. Not seen with 4 people. Repro: `up.sh`, `netem-up.sh`, `node clients.mjs --n 3 --kind video --scenario fallback`. Possible fix: lengthen the "good" wait after each return. **Fixed:** the "video back" wait doubles each time the fallback triggers again within 3 min of video returning (15, 30, 60, 120 s cap) and resets after 3 min with video on (`qualityPolicy.ts`, `nextVideoBackoff`).
2. **"Poor connection" does not show at 5-15% loss** (1:1), only under the bandwidth cap. LiveKit's quality stays good while NACK repairs video; audio still loses 15%. **Fixed:** the client also reads its own audio stats every 4 s (microphone loss as reported by the SFU, and loss and jitter of up to four remote audio streams). 4% loss or 100 ms jitter in an interval shows "Poor connection"; in a group only when every remote stream is poor, so one sender's bad link is not blamed on this client. It clears after two good intervals. It drives only the label, not the audio-only fallback (`qualityPolicy.ts`, `linkPoor`). Not run on iOS or Android.
3. **LiveKit dropped webhooks when the API was slow**: 273 dropped vs 499 sent over the group runs ("dropped webhook" in its log). Dropped `participant_left` events leave the 12 h sweep as the only end. Keep the webhook handler fast in production and consider the reconcile job from `calls.md` section 7. **Fixed:** `gocha:calls-sweep` now asks LiveKit `ListParticipants` for each active call answered 2+ min ago: no room ends it `room_finished`, someone missing from the room on two polls leaves by the normal drop rules, an empty room past the grace ends it; provider errors change nothing (`calls-backend.md` section 8).
4. A leaver's `RemoveParticipant` returns 404 when they already left the room; it is logged as `gocha.calls.livekit_api_failed` (64 times here). Log noise only. **Fixed:** a 404 `not_found` from `RemoveParticipant` counts as success and is not logged.
5. After a 45 s outage in a group call the dropped user sees "Call ended" though the call goes on (they can rejoin from the banner). **Fixed:** the ended screen says "You were disconnected" (all 8 languages) when the server still has the group call live; "Call ended" stays for a call that really ended.

## Recommendation for Q6: `max_group_participants` = 8 to start (set in `config/gocha.php`)

- The SFU is not the constraint (0% loss at 16 video / 32 voice); each person's device is. On phones the grid shows 4 tiles a page and adaptive stream only receives what is visible, so a device decodes at most 4 videos whatever the group size, plus every audio track.
- 8 matches the Q6 proposal ("8 with video on") and stays near what was measured good here (3 video on a shared laptop, 8 voice). The cap is one number for voice and video; a higher voice-only cap needs a backend change (not built).
- Raise to 12-16 only after a real-device group call on a low-end Android phone and LiveKit Cloud stays good. Until then do not promise more than 8.

## Still needed on real devices (release gate)

iOS ↔ Android ↔ web as caller and callee; background, killed, locked; Wi-Fi ↔ mobile switch mid-call (token rejoin path); headset and Bluetooth; incoming phone call during a call; group join/leave churn at 8 on a low-end Android; a 30-minute soak; the fallback and "Poor connection" on a real weak network; LiveKit Cloud (TURN, regions, its webhook delivery).

## Run it

`npm i` in `tests/load/calls`, `npm run build:web` in the app, then `./up.sh`, `./netem-up.sh`, `./run-matrix.sh [oneone cdp group audio fallback reconnect server]`, `./sfu-only.sh 16 0 16 4x4 60s`, `node report.mjs`, `./down.sh`.
