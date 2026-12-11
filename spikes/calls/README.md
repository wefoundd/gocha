# Calls spike (1B-01)

Throwaway code behind `docs/design/calls.md`. Nothing here is imported by `mobile/gocha-app/` or `app_gocha/`, and nothing here ships. `devkey` / `secret` are LiveKit's public dev-mode defaults, not real keys.

## Local server

```bash
docker run -d --name gocha-spike-livekit -p 7880:7880 -p 7881:7881 -p 7882:7882/udp \
  -v "$PWD/livekit.yaml:/livekit.yaml:ro" livekit/livekit-server \
  --dev --config /livekit.yaml --bind 0.0.0.0 --node-ip <this machine's LAN IP>
```

The LAN IP (not `127.0.0.1`) lets host browsers, the Android emulator and the iOS simulator all reach the media port.

**To test against the 1B-02 backend, do not use `devkey` / `secret`.** Its JWT library (`firebase/php-jwt` v7) refuses HS256 secrets shorter than 32 characters. Start the server with your own key and a long secret (generated locally, never committed), and give the same pair to the scripts and to the backend:

```bash
export LIVEKIT_API_KEY=gocha-local LIVEKIT_API_SECRET=$(openssl rand -hex 24)
docker run -d --name gocha-spike-livekit -p 7880:7880 -p 7881:7881 -p 7882:7882/udp \
  -e LIVEKIT_CONFIG="$(sed "s/devkey: secret/$LIVEKIT_API_KEY: $LIVEKIT_API_SECRET/; s/api_key: devkey/api_key: $LIVEKIT_API_KEY/" livekit.yaml)" \
  livekit/livekit-server --bind 0.0.0.0 --node-ip <this machine's LAN IP>
```

## Web proof (`web/`)

```bash
cd web && npm install && npx playwright install chromium firefox
BROWSERS=chromium,firefox npm run prove   # builds with Vite 5, then drives two headless pages per scenario
node token-check.mjs                      # token claims and how the server answers bad tokens
node reconnect-check.mjs                  # webhooks on reconnect and on a second join with the same identity
```

`run.mjs` also runs a webhook receiver on port 5198 and verifies each webhook signature.

## React Native proof (`rn-app/`)

`setup.sh <work dir>` generates a fresh React Native 0.87 app (New Architecture, Hermes) outside the repo, adds the LiveKit SDK and copies `App.tsx` / `index.js` in. Then:

```bash
(cd web && node peer.mjs config <room> [e2ee key]) > <work dir>/config.json
cd <work dir> && npx react-native run-android        # emulator; grant camera + mic
(cd web && node peer.mjs join <room> [e2ee key])     # the web side of the call
adb logcat -s ReactNativeJS | grep SPIKE              # what the Android side decodes
```

iOS simulator: `cd <work dir>/ios && pod install`, build the `CallsSpike` scheme for a simulator, install it with `xcrun simctl`, grant camera and microphone with `xcrun simctl privacy`, and read the numbers on the screen. The simulator has no camera and sent no audio, so it only proves receiving.

## App call proof (1B-07)

Unlike the rest of this folder, this drives the **app's real call code** (`CallEngine`, `callApi`, `loadCallMedia`, the e2ee worker) against the real API. `mobile/gocha-app/web/call-proof/` is a small page without screens, built with the app's own Vite config; it is not part of `npm run build:web`. `web/app-e2ee-proof.mjs` opens it in headless Chromium with a fake camera and microphone and reads what WebRTC decoded.

1. A local LiveKit server with your own key and a 32+ character secret (see "Local server" above).
2. `app_gocha/.env` for a **local** database (SQLite is enough), never committed: `GOCHA_CALLS_ENABLED=true`, `GOCHA_CALLS_PROVIDER=livekit`, `LIVEKIT_URL`, `LIVEKIT_API_KEY`, `LIVEKIT_API_SECRET`, and `GOCHA_CALLS_E2EE=true`. Then `php artisan migrate` and `php artisan serve --port 8000`.
3. The page:

```bash
cd mobile/gocha-app
npx vite build --config web/call-proof/vite.config.ts
PROOF_API=http://127.0.0.1:8000 npx vite preview --config web/call-proof/vite.config.ts --host 127.0.0.1   # port 4317
```

4. The run:

```bash
cd spikes/calls/web && npm install && npx playwright install chromium
node app-e2ee-proof.mjs                 # GOCHA_CALLS_E2EE=true: 1:1, 3-person group, wrong key, server rules
EXPECT_E2EE=0 node app-e2ee-proof.mjs   # after setting GOCHA_CALLS_E2EE=false: the same calls, plain
```

`proof-seed.php` creates three users with device tokens and reads the `calls` table; it refuses to run unless `APP_ENV=local`. The wrong-key case swaps the key in the page after the server sent it, so both sides encrypt with different keys.
