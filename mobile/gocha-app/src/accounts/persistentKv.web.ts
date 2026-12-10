// Web persists through localStorage in memoryKv; nothing extra to load or write.
export async function loadPersistedKv(_keys: string[]): Promise<Record<string, string | null>> {
  return {};
}

export function persistKvSet(_key: string, _value: string): void {}

export async function persistKvSetDurably(_key: string, _value: string): Promise<void> {}

export function isPersistedKvUnread(_key: string): boolean {
  return false;
}

export async function retryPersistedKvRead(
  _key: string,
  _current: () => string | null,
): Promise<boolean> {
  return true;
}

export function setPersistedKvRecoveryListener(
  _listener: ((key: string, value: string | null) => void) | null,
): void {}

export function persistKvRemove(_key: string): void {}
