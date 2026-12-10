# Gocha project audit

**Date:** 2026-11-22
**Branch:** `chore/ios-testflight-prep`
**Version:** app 1.0.1 (iOS build 1, Android versionCode 4)

This audit was read-only and no code was changed. A ✔ marks a finding checked directly against the code. Anything else was reported from code reading. The code may change after this date, so recheck a file or line before relying on it.

## How it's built

- **App** (`mobile/gocha-app`): one codebase for iOS, Android and web.
  - Libraries: React Native 0.87, React 19, React Navigation 7. The web build uses Vite and react-native-web.
  - Screens: 43, across the tabs Chats, Catch Up, Discover and Settings. Calls appears on web only.
  - State: five custom contexts (Accounts, Auth, Chat, Language, Theme). There is no data-caching layer.
  - API client: `src/api/client.ts`, 1,656 lines with about 100 endpoints.
- **Backend** (`app_gocha`): Laravel 10 on PHP 8.1+, with Sanctum for auth tokens.
  - Database: MySQL in production. Tests run on in-memory SQLite.
  - Routes: about 106, all in `routes/api.php`, served by about 20 controllers and service classes.
  - Scheduled commands: Catch Up generation (every 5 minutes), a Catch Up watchdog (every 10 minutes), and status pruning (hourly).
  - There are no queues (jobs run synchronously), no events and no websockets.
  - External services: OpenAI `gpt-4o-mini` (called over HTTP with a metered client), Firebase over REST, Resend for mail, and Google Places.
- **Delivery:**
  - `scripts/deploy-to-contabo.sh` uses rsync, with secrets pulled from Infisical.
  - GitHub Actions deploys the web build.
  - Fastlane handles store builds.

## In good shape

- **Tests pass.** App: 41 Jest suites with 141 tests ✔. API: 201 PHPUnit tests ✔. The API tests are broad and cover auth, messaging, safety, account deletion and Catch Up.
- **Store basics are covered.** The app has in-app account deletion, block and report with an admin review queue, terms acceptance, and an AI opt-in that tells users their messages go to OpenAI.
- **Chat access is protected.** Every conversation route checks that the user is a participant.
- **No secrets are committed.** The Google Play review password lives in Infisical and env.
- **Colors are mostly tokenized.** About 90% of colors come from `palette.ts`, which has light and dark palettes. 96 files read them through the `useGochaTheme()` hook.

## Fragile or risky

1. **ID documents are publicly readable ✔.** Verification uploads go to the public disk, and the API returns their URL. Chat images are stored the same way, so anyone with a link can open them. This is a privacy and legal risk.
2. **Login tokens are weak ✔.**
   - Sanctum `expiration` is `null`, so tokens never expire.
   - On native, tokens are stored in plain AsyncStorage instead of the Keychain.
   - `/auth/switch` requires no login.
   - `/auth/clear-session` changes state on a GET request.
3. **Native lags behind web ✔.**
   - On iOS and Android, media picking, voice notes, phone sign-in and the Calls tab are switched off.
   - The stores for chat preferences, lists, labels, drafts and disappearing messages use `localStorage` only. They probably don't save on native. This is inferred from the code, not tested on a device.
4. **No push notifications and no realtime.** Chat polls the server every 2–8 seconds, so users get no alerts while the app is closed.
5. **Some features are placeholders.**
   - Discover → Businesses runs on mock data (`src/data/mock.ts`).
   - Around Me shows sample groups when the API returns none.
   - The privacy and notification toggles are local state only and are not saved.
6. **Store listings and the build don't fully match the app.**
   - `PrivacyInfo.xcprivacy` declares no collected data, but the App Store privacy label lists email, phone, messages and content.
   - Android release signing falls back to the debug key if the keystore is missing.
   - Store copy may advertise phone sign-in, which native doesn't have.
7. **Quality gates fail.**
   - `tsc` reports 199 errors, mostly from a missing DOM library in the TypeScript config.
   - ESLint reports 165 errors. It is probably linting the built web bundle (not verified).

## What will slow new features and a redesign

- **Large files:**
  - `api/client.ts`: 1,656 lines.
  - `chat/ChatContext.tsx`: 1,624 lines. It is one large context that re-renders every screen using it.
  - `screens/chats/ChatDetailScreen.tsx`: 835 lines.
- **Weak design system.**
  - Spacing tokens are used 0 times, against 759 hard-coded spacing values.
  - Font sizes are hard-coded in 254 places.
  - There are no shared Header, Input, List row or Card components. 28 screens build their own back button.
  - A full redesign would mean restyling roughly 70–85% of screens by hand (an estimate). Building shared components first makes this much cheaper.
  - A color-only reskin is cheap.
- **Native device features need new libraries and permission text.** This applies to the camera, photos, mic, location and contacts. Today the Android manifest declares only `INTERNET`, and `Info.plist` has no usage descriptions.
- **Translations are partial.** The i18n system is custom, and many screens hard-code English.

## Not verified

- Behavior on real devices.
- The production `.env` (debug flag and MySQL configuration).
- The second half of `deploy-to-contabo.sh`.
- How complete the translations are.
- Possible per-message database queries in the chat endpoints.
