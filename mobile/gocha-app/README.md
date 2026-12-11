# gocha mobile shell

React Native mobile-first super-app shell: Chats, Catch Up (AI briefing), Businesses (AI order assistant), Calls, Settings.

## Brand

Neon Cyber color tokens in `src/theme/tokens.ts`. Primary `#1B00D8`, dark default. System UI fonts (San Francisco / Roboto).

## Navigation

Bottom tabs map to PRODUCT_ROADMAP.md:

- Chats — Build 1 messaging (personal, group, business)
- Catch up — Build 1 AI summaries
- Discover — Around Me (Build 1) + Businesses (Build 2)
- Calls — voice shell
- Settings — privacy, notifications, AI, Collective stub (Build 3)

## Data

Mock content in `src/data/mock.ts` until Laravel API routes ship.

## Preview

Browser (fastest):

```bash
cd mobile/gocha-app
npm install
npm run web
```

Open http://localhost:5173. Logo asset: `assets/branding/Logo.jpeg`.

Hosted preview: https://app.gocha.ai/

Android emulator:

```bash
cd mobile/gocha-app
npm install
npm start
```

In a second terminal (Android Studio emulator running, SDK configured):

```bash
cd mobile/gocha-app
npm run android
```

iOS simulator (macOS + Xcode):

```bash
cd mobile/gocha-app
npm run ios
```

## Commands

- `npm start` — Metro bundler
- `npm run web` — Vite browser preview (react-native-web)
- `npm run web:host` — same, bound to 0.0.0.0 for LAN access
- `npm run android` — Android build
- `npm run ios` — iOS build (macOS + Xcode)
- `npm test` — Jest
- `npm run lint` — ESLint (build output such as `web/dist/` is ignored via `.eslintignore`)
- `npm run typecheck` — plain `tsc --noEmit`
- `npm run typecheck:baseline` — type-check gate used by CI

## Type-check baseline

`tsc` is not clean yet. The remaining error count is recorded in `tsc-baseline.txt` (currently **6**: plan task 1A-01 fixed the tsconfig, taking it from 199 to 50; later fixes in 1A-20, 1A-24 and 2-03 brought it down to 6). `scripts/tsc-baseline.sh` fails when the count rises above that number, and CI (`.github/workflows/ci.yml`) runs it on every pull request and on pushes to `main` and `phase/**`.

- Never raise the number to make CI pass; fix the new errors instead.
- When you fix type errors, the script tells you the new count. Lower `tsc-baseline.txt` to that number in the same PR.
- Once it reaches 0, CI can run `npm run typecheck` directly.

## API config

Production host: `https://app.gocha.ai` in `src/config/api.ts`.

## App Store and Google Play

Store listing copy, graphics, screenshots, privacy notes, and release scripts live in `store/`. Start with `store/README.md`.

```bash
./scripts/generate-store-assets.sh   # icons + Play graphics from Logo.jpeg
npm run build:web
npm run capture:store-screenshots    # optional; refresh screenshots
./scripts/build-android-release.sh   # signed AAB (needs upload keystore)
```

iOS archives require macOS/Xcode. See `store/README.md` and `ios/ExportOptions.plist`.
