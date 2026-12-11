/**
 * What the app shows about AI consent (4-02, docs/design/ai-consent.md). The
 * server decides everything (`user.aiConsent` in /api/me); these helpers only
 * read it. An API from before 4-02 omits the field: then nothing changes,
 * the first wording is shown and nobody is asked again.
 */
import type { AuthUser } from '../api/client';

/** The always-on wording this build has copy for (draft, needs lawyer review). */
export const AI_CONSENT_ALWAYS_ON_VERSION = 2;

/** The consent wording to show and to record when the user turns AI on: 1 or 2. */
export function aiConsentWordingVersion(user: AuthUser | null | undefined): number {
  const required = user?.aiConsent?.requiredVersion;
  if (typeof required !== 'number' || !Number.isFinite(required)) {
    return 1;
  }
  return Math.min(AI_CONSENT_ALWAYS_ON_VERSION, Math.max(1, Math.floor(required)));
}

/** Show the one-time sheet that asks again? The server stops saying so after Agree or Not now. */
export function shouldAskAiConsentAgain(user: AuthUser | null | undefined): boolean {
  return user?.aiFeaturesEnabled === true && user.aiConsent?.reask === true;
}

/** AI is on, on an older wording than the app asks for now (Settings offers the update). */
export function aiConsentUpdateAvailable(user: AuthUser | null | undefined): boolean {
  return (
    user?.aiFeaturesEnabled === true &&
    user.aiConsent?.enabled === true &&
    user.aiConsent.upToDate === false
  );
}
