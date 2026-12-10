import { Platform } from 'react-native';

import { deletePushToken, putPushToken, type PushTokenRegistration } from '../api/client';
import { getDeviceId } from './deviceId';

/**
 * Where this install's push token comes from. The default has none: Firebase
 * is not set up yet (1A-10 part B). Part B swaps in the FCM implementation
 * with `setPushTokenSource` at startup; nothing else changes.
 */
export type PushTokenSource = {
  platform: PushTokenRegistration['platform'];
  /** The current token, or null (no permission, no Firebase). */
  getToken: () => Promise<string | null>;
  /** Called with a new token when the provider rotates it. Returns an unsubscribe. */
  onTokenRefresh: (listener: (token: string) => void) => () => void;
};

export const noPushTokenSource: PushTokenSource = {
  platform: Platform.OS === 'ios' ? 'ios' : Platform.OS === 'android' ? 'android' : 'web',
  getToken: async () => null,
  onTokenRefresh: () => () => undefined,
};

let source: PushTokenSource = noPushTokenSource;

export function setPushTokenSource(next: PushTokenSource): void {
  source = next;
}

type SignedInAccount = { userId: number; deviceToken: string };

/** `userId:token` pairs sent (or being sent) in this launch. */
const registered = new Set<string>();

/**
 * PUT the token once per signed-in account, each with its own device token.
 * Accounts already registered with this token in this launch are skipped.
 * Failures are dropped (the next launch or token refresh tries again); push
 * bookkeeping never touches the session.
 */
export async function registerPushToken(
  accounts: SignedInAccount[],
  token?: string | null,
): Promise<void> {
  try {
    const current = token ?? (await source.getToken());
    const deviceId = getDeviceId();
    if (!current || !deviceId) {
      return;
    }
    await Promise.all(
      accounts
        .filter((account) => account.deviceToken && !registered.has(`${account.userId}:${current}`))
        .map(async (account) => {
          const key = `${account.userId}:${current}`;
          registered.add(key);
          try {
            await putPushToken(account.deviceToken, {
              deviceId,
              platform: source.platform,
              token: current,
            });
          } catch {
            // Next launch or refresh.
            registered.delete(key);
          }
        }),
    );
  } catch {
    // The token provider failed: same as having no token.
  }
}

/** DELETE the token for these accounts (notifications turned off on this device). */
export async function unregisterPushToken(accounts: SignedInAccount[]): Promise<void> {
  const deviceId = getDeviceId();
  if (!deviceId) {
    return;
  }
  await Promise.all(
    accounts
      .filter((account) => account.deviceToken)
      .map(async (account) => {
        try {
          await deletePushToken(account.deviceToken, deviceId);
          for (const key of [...registered]) {
            if (key.startsWith(`${account.userId}:`)) {
              registered.delete(key);
            }
          }
        } catch {
          // The server also drops the row on sign-out and when the token dies.
        }
      }),
  );
}

/**
 * Registers every signed-in account again whenever the provider hands out a
 * new token. Returns the unsubscribe. (Launch and new sign-ins call
 * `registerPushToken` directly.)
 */
export function watchPushToken(getAccounts: () => SignedInAccount[]): () => void {
  return source.onTokenRefresh((token) => {
    void registerPushToken(getAccounts(), token);
  });
}
