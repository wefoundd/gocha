import type { ChatRecord } from '../chat/types';

/**
 * The in-app banner for a message in a chat that is not on screen (1A-10).
 * Same rules as a push (docs/design/push.md, sections 4 and 5), decided here
 * as plain functions so they can be tested.
 */

/** A message for the active account arrived (by socket, or seen in a list refresh). */
export type IncomingMessageNotice = {
  accountId: number;
  chatId: string;
  /** Tells repeats of the same message apart from a new one. */
  key: string;
  /** Text preview without the sender ("Photo", "hello"). */
  preview: string;
  /** Known for socket messages; a polled list row only has its preview. */
  senderName?: string;
  outgoing?: boolean;
  /** A polled notice carries its fresh list row (the list state may not have it yet). */
  chat?: BannerChat;
};

export type BannerChat = Pick<
  ChatRecord,
  'name' | 'isGroup' | 'muted' | 'muteUntil' | 'hidden' | 'locked' | 'blocked' | 'isOrderAssistant'
>;

export type MessageBannerDecision =
  | { kind: 'suppress' }
  /** Hidden or locked chat, previews off, chat or settings not known yet. */
  | { kind: 'generic' }
  | { kind: 'show'; title: string; body: string };

export const BANNER_DURATION_MS = 4_000;
const BODY_MAX_LENGTH = 120;

function isMuted(chat: BannerChat, now: number): boolean {
  if (!chat.muted) {
    return false;
  }
  // A timed mute ends by itself.
  return chat.muteUntil == null || chat.muteUntil > now;
}

function shorten(text: string): string {
  const flat = text.replace(/\s+/g, ' ').trim();
  return flat.length > BODY_MAX_LENGTH ? `${flat.slice(0, BODY_MAX_LENGTH - 1).trimEnd()}…` : flat;
}

export function decideMessageBanner(input: {
  notice: IncomingMessageNotice;
  /** The chat's list row, if the list has it. */
  chat: BannerChat | undefined;
  activeAccountId: number | null;
  openChatIds: readonly string[];
  /** The chat is in a list the user muted on this device. */
  mutedByList?: boolean;
  settings: { messages: boolean; previews: boolean };
  /** False until the account's saved settings are known: `previews` may really be off. */
  settingsLoaded: boolean;
  now: number;
}): MessageBannerDecision {
  const { notice, chat, settings } = input;
  if (
    notice.accountId !== input.activeAccountId ||
    notice.outgoing ||
    !settings.messages ||
    !/^\d+$/.test(notice.chatId) ||
    input.openChatIds.includes(notice.chatId)
  ) {
    return { kind: 'suppress' };
  }
  if (chat && (chat.isOrderAssistant || chat.blocked || isMuted(chat, input.now) || input.mutedByList)) {
    return { kind: 'suppress' };
  }
  // Nothing about a hidden or locked chat is shown: not its name, not the text.
  if (
    !chat ||
    chat.hidden ||
    chat.locked ||
    !input.settingsLoaded ||
    !settings.previews ||
    !chat.name.trim()
  ) {
    return { kind: 'generic' };
  }
  const preview = shorten(notice.preview);
  const sender = notice.senderName?.trim();
  return {
    kind: 'show',
    title: chat.name,
    body: chat.isGroup && sender && preview ? shorten(`${sender}: ${preview}`) : preview,
  };
}

/** A polled row only counts if its message is this recent (server time vs. device clock). */
export const POLLED_MESSAGE_MAX_AGE_MS = 2 * 60_000;

/**
 * Without a socket, new messages show up as list rows whose unread count and
 * last activity both went up since the previous list. Returns the newest such
 * row that is not on screen, or null. A row that is new to the list counts
 * too; the caller does not call this for the first load of an account.
 */
export function newestIncomingRow(
  previous: readonly ChatRecord[],
  next: readonly ChatRecord[],
  options: { openChatIds: readonly string[]; now: number },
): ChatRecord | null {
  const before = new Map(previous.map((chat) => [chat.id, chat]));
  let newest: ChatRecord | null = null;
  for (const chat of next) {
    const prior = before.get(chat.id);
    if (
      /^\d+$/.test(chat.id) &&
      !options.openChatIds.includes(chat.id) &&
      chat.unreadCount > (prior?.unreadCount ?? 0) &&
      chat.lastActivityAt > (prior?.lastActivityAt ?? 0) &&
      options.now - chat.lastActivityAt <= POLLED_MESSAGE_MAX_AGE_MS &&
      (!newest || chat.lastActivityAt > newest.lastActivityAt)
    ) {
      newest = chat;
    }
  }
  return newest;
}
