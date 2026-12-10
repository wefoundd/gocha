import {
  hydrateMemoryKv,
  memoryKvGet,
  memoryKvIsUnread,
  memoryKvNeedsHydration,
  memoryKvPersistAhead,
  memoryKvRemove,
  memoryKvRetryRead,
  memoryKvSet,
  subscribeToMemoryKvRecovery,
} from './memoryKv';

export type StoredAccount = {
  userId: number;
  label: string;
  displayName: string;
  avatarUrl: string | null;
  deviceToken: string;
  primaryLoginChannel: string;
};

export type LinkedAccountEntry = {
  id: number;
  label: string;
  displayName: string;
  avatarUrl: string | null;
  primaryLoginChannel: string;
};

const STORAGE_KEY = 'gocha.accounts.v1';
const ACTIVE_KEY = 'gocha.accounts.active.v1';

let hydrated = !memoryKvNeedsHydration();
let hydration: Promise<void> | null = null;

export function isStoredAccountsHydrated(): boolean {
  return hydrated;
}

/** Loads saved accounts from disk on native; resolves immediately on web. */
export function hydrateStoredAccounts(): Promise<void> {
  if (!hydration) {
    hydration = hydrateMemoryKv([STORAGE_KEY, ACTIVE_KEY]).finally(() => {
      hydrated = true;
    });
  }
  return hydration;
}

/**
 * True when the secure store could not be read at launch (Keychain error or
 * timeout). The saved accounts are then unknown, not absent: the app may show
 * the sign-in screen, but nothing written meanwhile replaces what is stored.
 */
export function isStoredAccountsUnread(): boolean {
  return hydrated && memoryKvIsUnread(STORAGE_KEY);
}

/** Tries to read the saved accounts again. Resolves true once they are read. */
export function retryStoredAccountsRead(): Promise<boolean> {
  return memoryKvRetryRead(STORAGE_KEY);
}

/** Called after the saved accounts were replaced by what the disk holds. */
export function subscribeToRecoveredAccounts(listener: () => void): () => void {
  return subscribeToMemoryKvRecovery((key) => {
    if (key === STORAGE_KEY) {
      listener();
    }
  });
}

export function readStoredAccounts(): StoredAccount[] {
  try {
    const raw = memoryKvGet(STORAGE_KEY);
    if (!raw) {
      return [];
    }
    const parsed = JSON.parse(raw) as StoredAccount[];
    return Array.isArray(parsed) ? parsed : [];
  } catch {
    return [];
  }
}

export function writeStoredAccounts(accounts: StoredAccount[]): void {
  memoryKvSet(STORAGE_KEY, JSON.stringify(accounts));
}

/**
 * Stores an account list on disk before the app starts using it. Rejects if
 * it could not be stored; the in-memory list is left as it was either way.
 */
export function persistStoredAccountsAhead(accounts: StoredAccount[]): Promise<void> {
  return memoryKvPersistAhead(STORAGE_KEY, JSON.stringify(accounts));
}

export function readActiveAccountId(): number | null {
  const raw = memoryKvGet(ACTIVE_KEY);
  if (!raw) {
    return null;
  }
  const id = Number(raw);
  return Number.isFinite(id) ? id : null;
}

export function writeActiveAccountId(userId: number | null): void {
  if (userId === null) {
    memoryKvRemove(ACTIVE_KEY);
    return;
  }
  memoryKvSet(ACTIVE_KEY, String(userId));
}

export function clearAllStoredAccounts(): void {
  memoryKvRemove(STORAGE_KEY);
  memoryKvRemove(ACTIVE_KEY);
}

export function updateStoredAccountProfile(
  userId: number,
  profile: Pick<StoredAccount, 'displayName' | 'avatarUrl' | 'label'>,
): StoredAccount[] {
  const current = readStoredAccounts();
  const index = current.findIndex((account) => account.userId === userId);
  if (index === -1) {
    return current;
  }

  const existing = current[index];
  if (
    existing.displayName === profile.displayName &&
    existing.avatarUrl === profile.avatarUrl &&
    existing.label === profile.label
  ) {
    return current;
  }

  const accounts = current.map((account) =>
    account.userId === userId ? { ...account, ...profile } : account,
  );
  writeStoredAccounts(accounts);
  return accounts;
}

export function mergeLinkedAccounts(
  prev: StoredAccount[],
  linked: LinkedAccountEntry[],
  current?: StoredAccount | null,
): StoredAccount[] {
  const byId = new Map(prev.map((entry) => [entry.userId, entry]));
  if (current) {
    const existing = byId.get(current.userId);
    // The caller captured `current` before a network call. A token already
    // saved for this account is at least as new (it may have been rotated
    // meanwhile), so `current` only supplies one when none is saved.
    byId.set(
      current.userId,
      existing
        ? { ...existing, ...current, deviceToken: existing.deviceToken || current.deviceToken }
        : current,
    );
  }
  for (const item of linked) {
    byId.set(item.id, toStoredFromSwitcher(item, byId.get(item.id)));
  }
  return Array.from(byId.values());
}

function toStoredFromSwitcher(
  entry: LinkedAccountEntry,
  existing?: StoredAccount,
): StoredAccount {
  return {
    userId: entry.id,
    label: entry.label,
    displayName: entry.displayName,
    avatarUrl: entry.avatarUrl,
    deviceToken: existing?.deviceToken ?? '',
    primaryLoginChannel: entry.primaryLoginChannel,
  };
}

export function updateStoredAccountDeviceToken(userId: number, deviceToken: string): StoredAccount[] {
  const accounts = readStoredAccounts().map((account) =>
    account.userId === userId ? { ...account, deviceToken } : account,
  );
  writeStoredAccounts(accounts);
  return accounts;
}
