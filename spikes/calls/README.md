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
