import { ACCOUNT_SCOPED_KEYS, readAccountScoped, writeAccountScoped } from './accountScopedKv';

export type StoredDisappearingOverrides = Record<string, number | null>;

export function readStoredDisappearingOverrides(userId: number | null): StoredDisappearingOverrides {
  try {
    const raw = readAccountScoped(ACCOUNT_SCOPED_KEYS.disappearing, userId);
    const parsed = raw ? (JSON.parse(raw) as StoredDisappearingOverrides) : {};
    return parsed && typeof parsed === 'object' ? parsed : {};
  } catch {
    return {};
  }
}

export function writeStoredDisappearingOverrides(
  userId: number | null,
  overrides: StoredDisappearingOverrides,
): void {
  writeAccountScoped(ACCOUNT_SCOPED_KEYS.disappearing, userId, JSON.stringify(overrides));
}

export function setStoredDisappearingOverride(
  overrides: StoredDisappearingOverrides,
  chatId: string,
  value: number | null | 'inherit',
): StoredDisappearingOverrides {
  const next = { ...overrides };
  if (value === 'inherit') {
    delete next[chatId];
  } else {
    next[chatId] = value;
  }
  return next;
}

export function withDisappearingOverrides<T extends { id: string }>(
  chats: T[],
  overrides: StoredDisappearingOverrides,
): (T & { disappearingOverride?: number | null })[] {
  return chats.map((chat) => {
    if (!(chat.id in overrides)) {
      return chat;
    }
    return { ...chat, disappearingOverride: overrides[chat.id] };
  });
}
