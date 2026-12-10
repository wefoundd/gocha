import {
  isPersistedKvUnread,
  loadPersistedKv,
  persistKvRemove,
  persistKvSet,
  persistKvSetDurably,
  retryPersistedKvRead,
  setPersistedKvRecoveryListener,
} from './persistentKv';

const memory = new Map<string, string>();
const recoveryListeners = new Set<(key: string) => void>();

// A key whose disk read failed at launch was read after all. What the app
// holds right now is combined with what was on disk; the result is taken and
// written once more behind any write still queued with an older value.
setPersistedKvRecoveryListener((key, merge) => {
  const current = memory.get(key) ?? null;
  const next = merge(current);
  if (next === null) {
    memory.delete(key);
  } else {
    memory.set(key, next);
    persistKvSet(key, next);
  }
  if (next !== current) {
    for (const listener of recoveryListeners) {
      listener(key);
    }
  }
  return next;
});

/** Called with the key after its in-memory value was replaced from disk. */
export function subscribeToMemoryKvRecovery(listener: (key: string) => void): () => void {
  recoveryListeners.add(listener);
  return () => {
    recoveryListeners.delete(listener);
  };
}

/**
 * True when the stored value of a key is unknown: its disk read failed or
 * timed out. That is different from the key being empty. Never on web.
 */
export function memoryKvIsUnread(key: string): boolean {
  return !hasLocalStorage() && isPersistedKvUnread(key);
}

/** Tries the disk read again. Resolves true once the key is read. */
export function memoryKvRetryRead(key: string): Promise<boolean> {
  if (hasLocalStorage()) {
    return Promise.resolve(true);
  }
  return retryPersistedKvRead(key).catch(() => false);
}

function hasLocalStorage(): boolean {
  try {
    return typeof localStorage !== 'undefined' && localStorage !== null;
  } catch {
    return false;
  }
}

/**
 * Native has no localStorage, so values are kept in memory for synchronous
 * reads and written through to disk. Call this once before anything reads
 * the keys so a saved session survives an app restart.
 */
export async function hydrateMemoryKv(keys: string[]): Promise<void> {
  if (hasLocalStorage()) {
    return;
  }
  try {
    const stored = await loadPersistedKv(keys);
    for (const key of keys) {
      const value = stored[key];
      if (value != null && !memory.has(key)) {
        memory.set(key, value);
      }
    }
  } catch {
    // Unreadable storage behaves like a fresh install.
  }
}

export function memoryKvNeedsHydration(): boolean {
  return !hasLocalStorage();
}

export function memoryKvGet(key: string): string | null {
  try {
    if (hasLocalStorage()) {
      const value = localStorage.getItem(key);
      if (value != null) {
        memory.set(key, value);
        return value;
      }
    }
  } catch {
    // Fall back to the in-memory copy.
  }
  return memory.get(key) ?? null;
}

export function memoryKvSet(key: string, value: string): void {
  memory.set(key, value);
  if (!hasLocalStorage()) {
    persistKvSet(key, value);
    return;
  }
  try {
    localStorage.setItem(key, value);
  } catch {
    // Keep the in-memory copy.
  }
}

/**
 * Writes a value to disk without changing what the app currently reads, and
 * resolves once it is stored (rejects if it could not be stored). Follow up
 * with memoryKvSet to start using the value.
 */
export async function memoryKvPersistAhead(key: string, value: string): Promise<void> {
  if (!hasLocalStorage()) {
    await persistKvSetDurably(key, value);
    return;
  }
  localStorage.setItem(key, value);
}

export function memoryKvRemove(key: string): void {
  memory.delete(key);
  if (!hasLocalStorage()) {
    persistKvRemove(key);
    return;
  }
  try {
    localStorage.removeItem(key);
  } catch {
    // Keep the in-memory copy cleared.
  }
}
