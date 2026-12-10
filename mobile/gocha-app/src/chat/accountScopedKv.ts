import {
  hydrateMemoryKv,
  memoryKvGet,
  memoryKvNeedsHydration,
  memoryKvRemove,
  memoryKvSet,
} from '../accounts/memoryKv';

/**
 * Chat state kept on the device for each signed-in account (drafts, lists,
 * labels, disappearing-message overrides, chat settings with the lock PINs,
 * and copies of the server's per-chat flags and account settings). Each value is stored under
 * `<base key>:<userId>`, so several accounts on one device never see each
 * other's state. Values go through memoryKv: localStorage on web, memory
 * written through to AsyncStorage on native.
 */
export const ACCOUNT_SCOPED_KEYS = {
  drafts: 'gocha.chat.drafts.v1',
  lists: 'gocha.chat.lists.v1',
  labels: 'gocha.chat.labels.v1',
  disappearing: 'gocha.chat.disappearing.v1',
  preferences: 'gocha.chat.preferences.v1',
  flags: 'gocha.chat.flags.v1',
  // Last copy of the server's privacy and notification settings (1A-11), so
  // Settings shows the saved values before the network answers.
  accountSettings: 'gocha.account.settings.v1',
} as const;

export type AccountScopedKey = (typeof ACCOUNT_SCOPED_KEYS)[keyof typeof ACCOUNT_SCOPED_KEYS];

const ALL_BASE_KEYS = Object.values(ACCOUNT_SCOPED_KEYS);

// Web reads localStorage synchronously, so every account counts as loaded.
const hydratedAccounts = new Set<number>();
const hydrations = new Map<number, Promise<void>>();

export function accountScopedKey(base: AccountScopedKey, userId: number): string {
  return `${base}:${userId}`;
}

function keysFor(userId: number): string[] {
  return ALL_BASE_KEYS.map((base) => accountScopedKey(base, userId));
}

export function isAccountStateHydrated(userId: number): boolean {
  return !memoryKvNeedsHydration() || hydratedAccounts.has(userId);
}

/** Loads these accounts' saved state from disk on native; resolves at once on web. */
export function hydrateAccountState(userIds: number[]): Promise<void> {
  const pending = userIds.filter((id) => !isAccountStateHydrated(id));
  return Promise.all(
    pending.map((userId) => {
      let hydration = hydrations.get(userId);
      if (!hydration) {
        hydration = hydrateMemoryKv(keysFor(userId)).finally(() => {
          hydratedAccounts.add(userId);
        });
        hydrations.set(userId, hydration);
      }
      return hydration;
    }),
  ).then(() => undefined);
}

/**
 * Before values were scoped, web kept one shared copy under the bare key.
 * The first account to read it adopts it so no one loses saved drafts or lists.
 */
function adoptLegacyValue(base: AccountScopedKey, scopedKey: string): string | null {
  const legacy = memoryKvGet(base);
  if (legacy == null) {
    return null;
  }
  memoryKvSet(scopedKey, legacy);
  memoryKvRemove(base);
  return legacy;
}

export function readAccountScoped(base: AccountScopedKey, userId: number | null): string | null {
  if (userId === null || !isAccountStateHydrated(userId)) {
    return null;
  }
  const key = accountScopedKey(base, userId);
  return memoryKvGet(key) ?? adoptLegacyValue(base, key);
}

export function writeAccountScoped(
  base: AccountScopedKey,
  userId: number | null,
  value: string,
): void {
  // Writing before the disk copy is loaded would hide that copy for good.
  if (userId === null || !isAccountStateHydrated(userId)) {
    return;
  }
  memoryKvSet(accountScopedKey(base, userId), value);
}

/** Forgets everything this device kept for the account (sign-out, deletion). */
export function clearAccountState(userId: number): void {
  for (const key of keysFor(userId)) {
    memoryKvRemove(key);
  }
}
