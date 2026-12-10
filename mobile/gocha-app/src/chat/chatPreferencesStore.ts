import {
  updateConversationPreferences,
  type ConversationFlagsRecord,
  type ConversationPreferencesInput,
} from '../api/client';
import {
  ACCOUNT_SCOPED_KEYS,
  readAccountScoped,
  writeAccountScoped,
} from './accountScopedKv';
import type { ChatFlags, ChatPreferences } from './types';

/**
 * Two kinds of chat settings live here.
 *
 * 1. Device settings (swipe actions, the hidden-chats PIN, the chat lock PIN).
 *    They are saved on this device for each account and are never sent to the
 *    server. A PIN is a short number: stored on a server, even hashed, it
 *    could be guessed in seconds by anyone who got hold of the table, and the
 *    lock has to open with no network. The server only knows that a chat is
 *    locked.
 *
 * 2. Per-chat flags (muted, hidden, locked). The server owns them, so they
 *    follow the account to every device and push can respect them. This file
 *    keeps a copy on the device and sends changes with an optimistic update
 *    that is undone if the request fails.
 */

export const DEFAULT_CHAT_PREFERENCES: ChatPreferences = {
  labelsEnabled: true,
  listsEnabled: true,
  swipeRight: 'pin',
  swipeLeft: 'archive',
  hiddenChatsPin: null,
  chatLockPin: null,
  showArchived: true,
  defaultDisappearingTimerSec: null,
};

/**
 * Older builds kept one shared copy on web only (and nothing on native).
 * accountScopedKv hands that copy to the first account that reads it.
 */
export function readStoredChatPreferences(
  userId: number | null,
): ChatPreferences {
  try {
    const raw = readAccountScoped(ACCOUNT_SCOPED_KEYS.preferences, userId);
    const parsed = raw ? (JSON.parse(raw) as Partial<ChatPreferences>) : null;
    return parsed && typeof parsed === 'object'
      ? { ...DEFAULT_CHAT_PREFERENCES, ...parsed }
      : DEFAULT_CHAT_PREFERENCES;
  } catch {
    return DEFAULT_CHAT_PREFERENCES;
  }
}

export function writeStoredChatPreferences(
  userId: number | null,
  preferences: ChatPreferences,
): void {
  writeAccountScoped(
    ACCOUNT_SCOPED_KEYS.preferences,
    userId,
    JSON.stringify(preferences),
  );
}

export const DEFAULT_CHAT_FLAGS: ChatFlags = {
  muted: false,
  muteUntil: null,
  hidden: false,
  locked: false,
};

export function chatFlagsOf(chat: Partial<ChatFlags>): ChatFlags {
  return {
    muted: chat.muted ?? false,
    muteUntil: chat.muteUntil ?? null,
    hidden: chat.hidden ?? false,
    locked: chat.locked ?? false,
  };
}

/** The flags a server response carries, or null from a server that has none yet. */
export function chatFlagsFromRecord(
  record: Partial<ConversationFlagsRecord>,
): ChatFlags | null {
  if (typeof record.muted !== 'boolean') {
    return null;
  }
  const until = record.mutedUntil ? new Date(record.mutedUntil).getTime() : NaN;
  return {
    muted: record.muted,
    muteUntil: record.muted && Number.isFinite(until) ? until : null,
    hidden: record.hidden === true,
    locked: record.locked === true,
  };
}

function isDefaultFlags(flags: ChatFlags): boolean {
  return !flags.muted && !flags.hidden && !flags.locked;
}

/** The device copy of the account's flags, by chat id. Only chats with a flag set are kept. */
export function readCachedChatFlags(
  userId: number | null,
): Record<string, ChatFlags> {
  try {
    const raw = readAccountScoped(ACCOUNT_SCOPED_KEYS.flags, userId);
    const parsed = raw
      ? (JSON.parse(raw) as Record<string, Partial<ChatFlags>>)
      : {};
    if (!parsed || typeof parsed !== 'object') {
      return {};
    }
    return Object.fromEntries(
      Object.entries(parsed).map(([chatId, flags]) => [
        chatId,
        chatFlagsOf(flags ?? {}),
      ]),
    );
  } catch {
    return {};
  }
}

/** Replace the device copy with the flags of a freshly loaded chat list. */
export function cacheChatFlags(
  userId: number | null,
  chats: (Partial<ChatFlags> & { id: string })[],
): void {
  const next: Record<string, ChatFlags> = {};
  for (const chat of chats) {
    const flags = chatFlagsOf(chat);
    if (!isDefaultFlags(flags)) {
      next[chat.id] = flags;
    }
  }
  writeAccountScoped(ACCOUNT_SCOPED_KEYS.flags, userId, JSON.stringify(next));
}

/** Update the device copy for one chat. */
export function cacheOneChatFlags(
  userId: number | null,
  chatId: string,
  flags: ChatFlags,
): void {
  const next = readCachedChatFlags(userId);
  if (isDefaultFlags(flags)) {
    delete next[chatId];
  } else {
    next[chatId] = flags;
  }
  writeAccountScoped(ACCOUNT_SCOPED_KEYS.flags, userId, JSON.stringify(next));
}

type InFlight = {
  /** The newest change for this chat; only its answer may touch the screen. */
  latest: number;
  /** The last state the server confirmed: what a failure goes back to. */
  confirmed: ChatFlags;
  optimistic: ChatFlags;
};

const inFlight = new Map<string, InFlight>();
let ticketCounter = 0;

function inFlightKey(userId: number | null, chatId: string): string {
  return `${userId ?? 'none'}:${chatId}`;
}

/**
 * A list refresh that started before a change was saved still carries the old
 * flags. Until the save is answered, the change the user just made wins.
 */
export function withPendingChatFlags<
  T extends Partial<ChatFlags> & { id: string },
>(userId: number | null, chats: T[]): T[] {
  if (inFlight.size === 0) {
    return chats;
  }
  return chats.map(chat => {
    const pending = inFlight.get(inFlightKey(userId, chat.id));
    return pending ? { ...chat, ...pending.optimistic } : chat;
  });
}

function toRequest(patch: Partial<ChatFlags>): ConversationPreferencesInput {
  const body: ConversationPreferencesInput = {};
  if (patch.muted !== undefined) {
    body.muted = patch.muted;
    if (patch.muted) {
      body.mutedUntil = patch.muteUntil
        ? new Date(patch.muteUntil).toISOString()
        : null;
    }
  }
  if (patch.hidden !== undefined) {
    body.hidden = patch.hidden;
  }
  if (patch.locked !== undefined) {
    body.locked = patch.locked;
  }
  return body;
}

/**
 * Change a chat's flags: show the change at once, save it on the server, and
 * put the last confirmed state back if the save fails. `apply` updates the
 * screen. Resolves to whether the change was saved.
 */
export async function saveChatFlags(input: {
  userId: number | null;
  chatId: string;
  current: ChatFlags;
  patch: Partial<ChatFlags>;
  apply: (chatId: string, flags: ChatFlags) => void;
}): Promise<boolean> {
  const { userId, chatId, patch, apply } = input;
  const optimistic = { ...chatFlagsOf(input.current), ...patch };

  // Chats that only exist on this device (the order assistant) have no server row.
  if (userId === null || !/^\d+$/.test(chatId)) {
    apply(chatId, optimistic);
    return true;
  }

  const key = inFlightKey(userId, chatId);
  const entry: InFlight = inFlight.get(key) ?? {
    latest: 0,
    confirmed: chatFlagsOf(input.current),
    optimistic,
  };
  const ticket = ++ticketCounter;
  entry.latest = ticket;
  entry.optimistic = optimistic;
  inFlight.set(key, entry);

  apply(chatId, optimistic);
  cacheOneChatFlags(userId, chatId, optimistic);

  const settle = (flags: ChatFlags) => {
    if (entry.latest !== ticket) {
      // A newer change for this chat is on its way and will decide.
      return;
    }
    inFlight.delete(key);
    apply(chatId, flags);
    cacheOneChatFlags(userId, chatId, flags);
  };

  try {
    const saved = await updateConversationPreferences(
      Number(chatId),
      toRequest(patch),
    );
    entry.confirmed = chatFlagsFromRecord(saved) ?? optimistic;
    settle(entry.confirmed);
    return true;
  } catch {
    settle(entry.confirmed);
    return false;
  }
}
