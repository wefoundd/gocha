# Gocha — agent context

**Read `PROJECT_KNOWLEDGE.md` first.** It is the full map of the backend, app, admin, deploy and release, with conventions, what is real vs mock, protected behaviour and known risks. Keep it updated when you change structure or behaviour.

Rulebook: https://github.com/nateadmin/personal-playbook

Product roadmap: `PRODUCT_ROADMAP.md` (Gocha phased plan). Align new work to the current build before adding scope.

## Layout

- Laravel API: `app_gocha/`
- React Native app (iOS, Android, and web): `mobile/gocha-app/`
- Deploy scripts: `scripts/`
- Production web + API host: `app.gocha.ai`

## One app, all platforms

Web and mobile are the same product from one codebase (`mobile/gocha-app/`, built for web with Vite + react-native-web). Every feature must behave the same on https://app.gocha.ai/ and on native. See `.cursor/rules/web-mobile-parity.mdc`.

## Stack

- Mobile-first React Native super-app (messaging, Catch Up AI, Discover, calls, settings)
- Laravel JSON API on Contabo (health/version today; messaging/commerce APIs per roadmap)
- Rydit integration planned as Build 2 connector (distinct project on same VPS)
- Secrets only in Infisical (project `gocha`), including Firebase Phone Auth (`FIREBASE_WEB_API_KEY`, `FIREBASE_PROJECT_ID`)

## Local development

API (from `app_gocha/`):

```bash
cp .env.example .env
php artisan key:generate
php artisan serve
```

Mobile and web (from `mobile/gocha-app/`):

```bash
npm start
npm run web          # local web dev server
npm run build:web    # production web bundle for app.gocha.ai
npm run android      # or npm run ios on macOS
```

## Delivery

Pull, test, commit, push, deploy with `scripts/deploy-to-contabo.sh`, then run post-deploy smoke checks in README before reporting complete. See personal-playbook `standards/development/ship-live-and-test.md`.

Do not remove shipped behavior unless the owner asked to remove it. Google Play review login (`google-review@gocha.ai` plus password on Sign in and Create account) is protected: `.cursor/rules/google-review-login.mdc`.

## Branding

Neon Cyber theme in `mobile/gocha-app/src/theme/`. Primary `#1B00D8`, dark default. Logo: `mobile/gocha-app/assets/branding/Logo.jpeg`. Store release kit: `mobile/gocha-app/store/README.md`.
