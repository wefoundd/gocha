import { ACCOUNT_SCOPED_KEYS, readAccountScoped, writeAccountScoped } from './accountScopedKv';

export type ChatDraft = {
  text: string;
  updatedAt: number;
};

export function readStoredChatDrafts(userId: number | null): Record<string, ChatDraft> {
  try {
    const raw = readAccountScoped(ACCOUNT_SCOPED_KEYS.drafts, userId);
    if (!raw) {
      return {};
    }
    const parsed = JSON.parse(raw) as Record<string, ChatDraft>;
    return parsed && typeof parsed === 'object' ? parsed : {};
  } catch {
    return {};
  }
}

export function writeStoredChatDrafts(userId: number | null, drafts: Record<string, ChatDraft>): void {
  writeAccountScoped(ACCOUNT_SCOPED_KEYS.drafts, userId, JSON.stringify(drafts));
}

/** Returns the drafts with this chat's text saved, or cleared when blank. Same object if unchanged. */
export function withChatDraft(
  drafts: Record<string, ChatDraft>,
  chatId: string,
  text: string,
): Record<string, ChatDraft> {
  if (!text.trim()) {
    return withoutChatDraft(drafts, chatId);
  }
  if (drafts[chatId]?.text === text) {
    return drafts;
  }
  return { ...drafts, [chatId]: { text, updatedAt: Date.now() } };
}

export function withoutChatDraft(
  drafts: Record<string, ChatDraft>,
  chatId: string,
): Record<string, ChatDraft> {
  if (!(chatId in drafts)) {
    return drafts;
  }
  const next = { ...drafts };
  delete next[chatId];
  return next;
}
