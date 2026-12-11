import type { AuthUser } from '../src/api/client';
import {
  AI_CONSENT_ALWAYS_ON_VERSION,
  aiConsentUpdateAvailable,
  aiConsentWordingVersion,
  shouldAskAiConsentAgain,
} from '../src/auth/aiConsent';

function user(patch: Partial<AuthUser>): AuthUser {
  return { id: 1, aiFeaturesEnabled: true, ...patch } as AuthUser;
}

const status = { enabled: true, version: 1, agreedAt: null, requiredVersion: 2, upToDate: false, reask: true };

describe('AI consent re-ask (4-02)', () => {
  it('changes nothing for an API that does not send aiConsent', () => {
    const old = user({});
    expect(aiConsentWordingVersion(old)).toBe(1);
    expect(shouldAskAiConsentAgain(old)).toBe(false);
    expect(aiConsentUpdateAvailable(old)).toBe(false);
    expect(aiConsentWordingVersion(null)).toBe(1);
  });

  it('asks a user on the older wording once, and offers it in Settings after Not now', () => {
    expect(shouldAskAiConsentAgain(user({ aiConsent: status }))).toBe(true);

    const deferred = user({ aiConsent: { ...status, reask: false } });
    expect(shouldAskAiConsentAgain(deferred)).toBe(false);
    expect(aiConsentUpdateAvailable(deferred)).toBe(true);

    const agreed = user({ aiConsent: { ...status, version: 2, upToDate: true, reask: false } });
    expect(shouldAskAiConsentAgain(agreed)).toBe(false);
    expect(aiConsentUpdateAvailable(agreed)).toBe(false);
  });

  it('never asks someone who has AI off', () => {
    const off = user({
      aiFeaturesEnabled: false,
      aiConsent: { ...status, enabled: false, version: null, reask: false },
    });
    expect(shouldAskAiConsentAgain(off)).toBe(false);
    expect(aiConsentUpdateAvailable(off)).toBe(false);
    // Turning it on now records the wording the server asks for.
    expect(aiConsentWordingVersion(off)).toBe(2);
  });

  it('does not offer a wording newer than this build ships, so the sheet cannot loop', () => {
    // The server asks for version 3; this build can only show up to 2. Agreeing
    // would record 2, the server would still say reask, and the sheet would return.
    const newer = user({ aiConsent: { ...status, requiredVersion: AI_CONSENT_ALWAYS_ON_VERSION + 1 } });
    expect(shouldAskAiConsentAgain(newer)).toBe(false);
    expect(aiConsentUpdateAvailable(newer)).toBe(false);

    const shipped = user({ aiConsent: { ...status, requiredVersion: AI_CONSENT_ALWAYS_ON_VERSION } });
    expect(shouldAskAiConsentAgain(shipped)).toBe(true);
    expect(aiConsentUpdateAvailable(shipped)).toBe(true);
  });

  it('never records a wording this build has no copy for', () => {
    expect(aiConsentWordingVersion(user({ aiConsent: { ...status, requiredVersion: 7 } }))).toBe(2);
    expect(aiConsentWordingVersion(user({ aiConsent: { ...status, requiredVersion: 1 } }))).toBe(1);
  });
});
