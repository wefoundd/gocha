import { ACCOUNT_SCOPED_KEYS, readAccountScoped, writeAccountScoped } from './accountScopedKv';
import type { ChatLabel, ChatList } from './types';

function readArray<T>(raw: string | null): T[] {
  try {
    const parsed = raw ? (JSON.parse(raw) as T[]) : [];
    return Array.isArray(parsed) ? parsed : [];
  } catch {
    return [];
  }
}

export function readStoredChatLists(userId: number | null): ChatList[] {
  return readArray<ChatList>(readAccountScoped(ACCOUNT_SCOPED_KEYS.lists, userId));
}

export function writeStoredChatLists(userId: number | null, lists: ChatList[]): void {
  writeAccountScoped(ACCOUNT_SCOPED_KEYS.lists, userId, JSON.stringify(lists));
}

export function readStoredChatLabels(userId: number | null): ChatLabel[] {
  return readArray<ChatLabel>(readAccountScoped(ACCOUNT_SCOPED_KEYS.labels, userId));
}

export function writeStoredChatLabels(userId: number | null, labels: ChatLabel[]): void {
  writeAccountScoped(ACCOUNT_SCOPED_KEYS.labels, userId, JSON.stringify(labels));
}
