# Gocha mobile store release kit

Prepared listing copy, graphics, and build scripts for Google Play and the Apple App Store.

## App identity

| Field | Value |
| --- | --- |
| App name | Gocha |
| Android package | `com.gochaapp` |
| iOS bundle ID | `com.gochaapp` |
| Marketing version | `1.0.0` (see `version.json`) |
| Production API / web | https://app.gocha.ai/ |
| Marketing site | https://gocha.ai/ |
| Support email | support@gocha.ai |
| Privacy policy | https://gocha.ai/privacy |
| Terms of service | https://gocha.ai/terms |

## Folder layout

```
store/
  version.json
  google-play/
    listing/en-US/          # Play Console text fields
    graphics/               # 512 icon, 1024x500 feature graphic
    screenshots/phone/      # Phone screenshots, 1080x1920 (9:16)
  apple-app-store/
    metadata/en-US/         # App Store Connect text fields
    graphics/               # 1024 App Store icon
    screenshots/iphone-6.9/ # 1320x2868 (the size App Store Connect asks for)
    screenshots/iphone-6.7/ # 1290x2796
    screenshots/iphone-6.3/ # 1206x2622
  privacy/                  # App Privacy + Data safety answer sheets (update when push, phone sign-in or calls ship; "Phase 3" sections for Gocha Business)
    policy-and-terms-phase-3.md  # What gocha.ai/privacy and /terms must add for Phase 3, and the decisions for the client and lawyer
  release-notes/            # "What's new" drafts in 8 languages (phase-3.md)
  calls-declarations.md     # Calls: background modes, Play foreground service + full-screen intent, review notes, export compliance
fastlane/                   # Optional upload automation
scripts/
  generate-store-assets.sh  # Regenerate launcher and store icons from Logo.jpeg
  build-android-release.sh  # Build signed AAB
  capture-store-screenshots.mjs  # Screenshots + Play feature graphic
```

## Regenerate icons and graphics

From `mobile/gocha-app/`:

```bash
./scripts/generate-store-assets.sh
```

Source logo: `assets/branding/Logo.jpeg`. The script needs ImageMagick and bash 4. It does not draw the Play feature graphic; `capture-store-screenshots.mjs` does (brand blue `#1B00D8`, logo, name, the App Store subtitle).

## Android release (Google Play)

1. Create an upload keystore and store credentials in Infisical (never commit the keystore).
2. Copy `android/keystore.properties.example` to `android/keystore.properties` locally, or export the `GOCHA_ANDROID_KEYSTORE*` env vars documented in that file. `android/app/build.gradle` reads either (env vars win), so `./scripts/build-android-release.sh`, `fastlane android bundle` and a plain `./gradlew bundleRelease` all sign with the upload key.
   A release build without a keystore stops with "Release signing is not set up". It is never signed with the debug key. Debug builds do not need a keystore.
3. Build the release bundle:

```bash
./scripts/build-android-release.sh
```

Output: `android/app/build/outputs/bundle/release/app-release.aab`

4. Upload the AAB in Play Console.
5. Paste listing text from `store/google-play/listing/en-US/`.
6. Upload `store/google-play/graphics/icon-512.png` and `feature-graphic.png`.
7. Upload phone screenshots from `store/google-play/screenshots/phone/`.
8. Complete the Data safety form using `store/privacy/data-safety-questionnaire.md` (it also lists the Delete account URL Play asks for).

## iOS release (App Store)

Requires macOS with Xcode 16+ and an Apple Developer account.

1. Open `ios/GochaApp.xcworkspace` (run `pod install` in `ios/` first).
2. Set your Team in Signing & Capabilities for the `GochaApp` target.
3. Confirm bundle ID `com.gochaapp` is registered in App Store Connect.
4. Archive: Product → Archive → Distribute App → App Store Connect.
   Or use `fastlane ios release` after configuring `fastlane/Appfile`.
5. Upload metadata from `store/apple-app-store/metadata/en-US/`.
6. Upload `store/apple-app-store/graphics/app-icon-1024.png` if not embedded from Xcode.
7. Upload 6.9" screenshots from `store/apple-app-store/screenshots/iphone-6.9/` (Apple scales them for smaller iPhones; the 6.7" and 6.3" sets are there if a size is asked for).
8. Complete App Privacy details using `store/privacy/app-privacy-details.md`. Keep it in step with `ios/GochaApp/PrivacyInfo.xcprivacy`.
9. Review notes: `store/apple-app-store/REVIEW_NOTES.md` (Phase 3 builds: its "Phase 3" section, which needs a demo business in production first). Release notes: `store/release-notes/`.

The first build from `phase/3` has its own release checklist: `docs/ops/release-3-18.md` section 11.

## Screenshots

Six screens, light mode, English, in the same order in every set:

| File | Screen |
| --- | --- |
| `01-chats` | Chat list (unread badges, status rings) |
| `02-group-posts` | Group chat with poll, giveaway and community ride cards |
| `03-catch-up` | Catch Up briefing |
| `04-discover` | Discover, Around Me groups |
| `05-status` | A text status |
| `06-profile-card` | A shared profile card page |

| Set | Folder | Pixels |
| --- | --- | --- |
| Google Play phone | `google-play/screenshots/phone/` | 1080x1920 |
| iPhone 6.9" | `apple-app-store/screenshots/iphone-6.9/` | 1320x2868 |
| iPhone 6.7" | `apple-app-store/screenshots/iphone-6.7/` | 1290x2796 |
| iPhone 6.3" | `apple-app-store/screenshots/iphone-6.3/` | 1206x2622 |

`screenshots-manifest.json` records the last run. Play needs the long side at most twice the short side, so the Play set is 9:16, not a tall iPhone shape.

They are shot from the local web build (the same UI as the apps) against a local API with fictional demo data. Nobody and no business in them is real.

1. In `app_gocha/`, use a throwaway `.env` with no real secrets: copy `.env.example`, set `DB_CONNECTION=sqlite` and `DB_DATABASE` to an empty file, `APP_URL=http://127.0.0.1:8000`, run `php artisan key:generate` and `php artisan storage:link`.
2. `php artisan migrate:fresh --seed --seeder=StoreScreenshotSeeder` (refuses to run outside `local`/`testing`). It writes the demo sign-in to `storage/app/store-demo/session.json`.
3. `php artisan serve --port=8000`
4. In `mobile/gocha-app/`: `npm run build:web`, then `npm run capture:store-screenshots`. Playwright with Chromium must be installed, or set `GOCHA_PLAYWRIGHT` to a `playwright-core` folder. `GOCHA_SHOTS_ONLY=02-group-posts` and `GOCHA_DEVICES_ONLY=iphone-6.9` re-shoot a part; `GOCHA_SHOTS_ONLY=feature-graphic` redraws only the feature graphic (a full run draws it too).
5. Look at every image, then delete the throwaway `.env` and database.

The script freezes the browser clock at the seeded time (UTC), stops read receipts and status views so every set shows the same state, and hides the web-only Calls tab: calls are off and the native apps have no Calls tab. Do not add screens for features that are off or not built (calls, voice-note transcription, Rydit rides, payments). Change the seeder and the `SCREENS` list in the script together.

## Version bumps

Edit `store/version.json`, then sync:

- `package.json` → `version`
- `android/app/build.gradle` → `versionCode`, `versionName`
- Xcode target → `MARKETING_VERSION`, `CURRENT_PROJECT_VERSION`

Increment `androidVersionCode` on every Play upload. Increment `iosBuildNumber` on every App Store upload.

## Google Play review login

Reviewers use `google-review@gocha.ai` and the Infisical password. The password field must appear after they type that email on both Sign in and Create account. Do not remove this path.
