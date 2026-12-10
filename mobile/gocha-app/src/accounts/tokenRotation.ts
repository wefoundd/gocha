import {
  getActiveDeviceToken,
  requestDeviceTokenRotation,
  setActiveDeviceToken,
  setTokenRotationDueHandler,
} from '../api/client';
import {
  persistStoredAccountsAhead,
  readStoredAccounts,
  writeStoredAccounts,
  type StoredAccount,
} from './accountStore';
import { TOKEN_ROTATION_SUPPORTED } from './tokenRotationSupport';

/**
 * Silent device token rotation (docs/design/auth-tokens.md).
 *
 * The one rule: nothing in here signs anyone out. Whatever goes wrong (401,
 * 429, 5xx, no network, a bad response, a failed disk write) the account
 * keeps the token it had, which the API keeps valid until a successor has
 * actually been used. Only `/api/me` decides whether a session is over.
 */

const RETRY_AFTER_FAILURE_MS = 5 * 60_000;

const inFlight = new Map<string, Promise<boolean>>();
const retryNotBefore = new Map<string, number>();
const listeners = new Set<(accounts: StoredAccount[]) => void>();

/** Called with the new account list after a token was replaced. */
export function subscribeToRotatedAccounts(
  listener: (accounts: StoredAccount[]) => void,
): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

/**
 * The saved accounts with `oldToken` replaced, or null when no saved account
 * holds that token any more (signed out, removed, or re-issued by a switch).
 * The successor then goes unused, which leaves the old token valid.
 */
function replaceToken(
  accounts: StoredAccount[],
  oldToken: string,
  newToken: string,
  userId: number | undefined,
): StoredAccount[] | null {
  const index = accounts.findIndex(
    (account) =>
      account.deviceToken === oldToken && (userId === undefined || account.userId === userId),
  );
  if (index === -1) {
    return null;
  }
  return accounts.map((account, position) =>
    position === index ? { ...account, deviceToken: newToken } : account,
  );
}

async function rotate(oldToken: string): Promise<boolean> {
  const payload = await requestDeviceTokenRotation(oldToken);
  if (!payload || payload.rotated !== true) {
    return false;
  }
  const newToken = payload.deviceToken;
  if (typeof newToken !== 'string' || newToken === '' || newToken === oldToken) {
    return false;
  }
  const userId = typeof payload.userId === 'number' ? payload.userId : undefined;

  const candidate = replaceToken(readStoredAccounts(), oldToken, newToken, userId);
  if (!candidate) {
    return false;
  }

  // On disk first. Using a token that is not stored would retire the stored
  // one, and the next launch would then start with a dead token.
  await persistStoredAccountsAhead(candidate);

  // The list may have changed during the write; apply to what is current.
  // (If the account is gone, whatever removed it wrote the list after us.)
  const next = replaceToken(readStoredAccounts(), oldToken, newToken, userId);
  if (!next) {
    return false;
  }
  writeStoredAccounts(next);
  if (getActiveDeviceToken() === oldToken) {
    setActiveDeviceToken(newToken);
  }
  for (const listener of listeners) {
    listener(next);
  }
  return true;
}

/**
 * Replaces one saved account's device token. Never throws. Resolves true only
 * when the new token is stored and in use. One rotation runs per token at a
 * time, and after anything but success the token is left alone for a while.
 */
export function rotateDeviceToken(oldToken: string): Promise<boolean> {
  if (!TOKEN_ROTATION_SUPPORTED || !oldToken) {
    return Promise.resolve(false);
  }
  const running = inFlight.get(oldToken);
  if (running) {
    return running;
  }
  const now = Date.now();
  // Forget waits that are over, so tokens long gone do not accumulate here.
  for (const [token, notBefore] of retryNotBefore) {
    if (notBefore <= now) {
      retryNotBefore.delete(token);
    }
  }
  if (retryNotBefore.has(oldToken)) {
    return Promise.resolve(false);
  }
  // Only tokens a saved account still holds. After a successful rotation a
  // late hint for the old token must not ask again: the API would replace the
  // successor this device just stored.
  if (!readStoredAccounts().some((account) => account.deviceToken === oldToken)) {
    return Promise.resolve(false);
  }

  const run = rotate(oldToken)
    .catch(() => false)
    .then((rotated) => {
      inFlight.delete(oldToken);
      if (rotated) {
        retryNotBefore.delete(oldToken);
      } else {
        retryNotBefore.set(oldToken, Date.now() + RETRY_AFTER_FAILURE_MS);
      }
      return rotated;
    });
  inFlight.set(oldToken, run);
  return run;
}

/** Starts rotating whenever the API says a token is due. Safe to call again. */
export function installTokenRotation(): void {
  setTokenRotationDueHandler((deviceToken) => {
    void rotateDeviceToken(deviceToken);
  });
}
