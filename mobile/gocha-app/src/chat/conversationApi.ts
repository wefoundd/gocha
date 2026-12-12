import {
  actOnConversationMessage,
  deleteConversationMessage,
  createConversation,
  startBusinessConversation,
  createGroupConversation,
  createBroadcastConversation,
  addConversationParticipant,
  removeConversationParticipant,
  fetchConversation,
  fetchConversationMessages,
  fetchConversationTyping,
  fetchConversations,
  markConversationRead,
  postConversationTyping,
  sendConversationAttachmentMessage,
  sendConversationImageMessage,
  sendConversationMessage,
  sendGroupPost,
  type ConversationRecord,
  type ConversationTypingUser,
  type GroupPostInput,
  type UploadProgressHandler,
} from '../api/client';
import { fetchConversationMessagePage, fetchConversationPage } from '../api/chatSyncApi';
import { chatFlagsFromRecord, chatFlagsOf, DEFAULT_CHAT_FLAGS } from './chatPreferencesStore';
import { mapMessageRecord } from './messageMapping';
import type { MessagePage, MessagePageQuery } from './messageSync';
import { isGochaAiChat } from './gochaAiChat';
import type { ChatFlags, ChatRecord } from './types';
import { formatIsoNumericDate } from '../utils/formatDateTime';

const RECENT_LOCAL_MS = 30_000;

function formatDateLabel(iso: string | null | undefined): string {
  return formatIsoNumericDate(iso);
}

/**
 * `cachedFlags` is the device copy of this chat's mute/hidden/locked flags. It
 * is only used when the server sent none (a server older than 1A-09) and the
 * chat is not on screen yet.
 */
export function mapConversationRecord(
  record: ConversationRecord,
  existing?: ChatRecord,
  cachedFlags?: ChatFlags,
): ChatRecord {
  // The server owns these flags; what it sends replaces the local value.
  const flags =
    chatFlagsFromRecord(record) ??
    (existing ? chatFlagsOf(existing) : (cachedFlags ?? DEFAULT_CHAT_FLAGS));

  const apiLastActivityAt = record.lastActivityAt
    ? new Date(record.lastActivityAt).getTime()
    : Date.now();

  const existingActivity = existing?.lastActivityAt ?? 0;
  const lastActivityAt = Math.max(apiLastActivityAt, existingActivity);
  const useApiMeta = apiLastActivityAt >= existingActivity;

  return {
    id: String(record.id),
    name: record.name,
    avatarLabel: record.avatarLabel,
    avatarColor: record.avatarColor,
    preview: useApiMeta ? record.preview : (existing?.preview ?? record.preview),
    dateLabel: useApiMeta
      ? formatDateLabel(record.lastActivityAt)
      : (existing?.dateLabel ?? formatDateLabel(record.lastActivityAt)),
    lastActivityAt,
    unreadCount: record.unreadCount,
    pinned: existing?.pinned ?? false,
    archived: existing?.archived ?? false,
    muted: flags.muted,
    muteUntil: flags.muteUntil,
    // The server knows about blocks for direct chats; local state covers groups.
    blocked: record.isBlocked ?? existing?.blocked ?? false,
    locked: flags.locked,
    hidden: flags.hidden,
    favorite: existing?.favorite ?? false,
    markedUnread: existing?.markedUnread ?? false,
    isGroup: record.type === 'group' || record.isGroup === true,
    isBroadcast: record.type === 'broadcast' || record.isBroadcast === true,
    createdByUserId: record.createdByUserId ?? existing?.createdByUserId,
    members: record.members ?? existing?.members,
    groupCount: record.groupCount ?? existing?.groupCount,
    isBusiness: record.isBusiness,
    businessRole: record.businessRole ?? undefined,
    business: record.business ?? undefined,
    isSecret: existing?.isSecret ?? false,
    listIds: existing?.listIds ?? [],
    labelIds: existing?.labelIds ?? [],
    otherUserId: record.otherUserId ?? undefined,
    hasStatus: record.hasStatus ?? existing?.hasStatus ?? false,
    statusUnseen: record.statusUnseen ?? existing?.statusUnseen ?? false,
    // 4-07: sent only while the feature is on; a row without it keeps what was known.
    suggestedReplies:
      typeof record.suggestedReplies === 'boolean' ? record.suggestedReplies : (existing?.suggestedReplies ?? false),
  };
}

export async function loadConversations(
  existing: ChatRecord[],
  cachedFlags: Record<string, ChatFlags> = {},
): Promise<ChatRecord[]> {
  const records = await fetchConversations();
  const byId = new Map(existing.map((chat) => [chat.id, chat]));

  return records.map((record) =>
    mapConversationRecord(record, byId.get(String(record.id)), cachedFlags[String(record.id)]),
  );
}

const CONVERSATION_PAGE_SIZE = 100;

/**
 * The conversation list, a page at a time (docs/design/realtime.md, section 5).
 *
 * `since` null: every page, the whole list (`complete` is true).
 * `since` set to the newest activity seen by the last full pass (a server
 * time, so device clocks do not matter): stop at the first page whose last
 * row is older. `complete` is then false and the rows are only the recently
 * active ones. A server that does not page answers with the whole list.
 */
export async function loadConversationPages(
  existing: ChatRecord[],
  cachedFlags: Record<string, ChatFlags> = {},
  since: number | null = null,
): Promise<{ chats: ChatRecord[]; complete: boolean; newestActivityAt: number | null }> {
  const byId = new Map(existing.map((chat) => [chat.id, chat]));
  const chats: ChatRecord[] = [];
  let newestActivityAt: number | null = null;
  let cursor: string | undefined;
  let pages = 0;

  for (;;) {
    const page = await fetchConversationPage({ limit: CONVERSATION_PAGE_SIZE, cursor });
    let oldestOnPage = Infinity;
    for (const record of page.conversations) {
      const activityAt = record.lastActivityAt ? new Date(record.lastActivityAt).getTime() : NaN;
      if (!Number.isNaN(activityAt)) {
        newestActivityAt = Math.max(newestActivityAt ?? 0, activityAt);
      }
      oldestOnPage = Math.min(oldestOnPage, Number.isNaN(activityAt) ? 0 : activityAt);
      chats.push(
        mapConversationRecord(record, byId.get(String(record.id)), cachedFlags[String(record.id)]),
      );
    }

    pages += 1;
    if (!page.paging?.hasMore || !page.paging.nextCursor) {
      if (pages > 1) {
        // A chat that got a message while the later pages were being read has
        // moved to the top, behind the cursor. Read the first page once more
        // and let its rows win.
        const first = await fetchConversationPage({ limit: CONVERSATION_PAGE_SIZE });
        const firstRows = first.conversations.map((record) =>
          mapConversationRecord(record, byId.get(String(record.id)), cachedFlags[String(record.id)]),
        );
        const firstIds = new Set(firstRows.map((chat) => chat.id));
        return {
          chats: [...firstRows, ...chats.filter((chat) => !firstIds.has(chat.id))],
          complete: true,
          newestActivityAt,
        };
      }
      return { chats, complete: true, newestActivityAt };
    }
    if (since !== null && oldestOnPage < since) {
      return { chats, complete: false, newestActivityAt };
    }
    cursor = page.paging.nextCursor;
  }
}

/** One page of a chat's messages, mapped for the viewer. See `messageSync.ts`. */
export async function loadMessagePage(
  chatId: string,
  query: MessagePageQuery,
  viewerUserId?: number | null,
): Promise<MessagePage> {
  const page = await fetchConversationMessagePage(Number(chatId), query);
  return {
    messages: page.messages.map((record) => mapMessageRecord(record, viewerUserId)),
    paging: page.paging
      ? {
          hasMore: page.paging.hasMore,
          oldestSequence: page.paging.oldestSequence,
          newestSequence: page.paging.newestSequence,
        }
      : null,
  };
}

/**
 * Tells the server this device has received its incoming messages, so senders
 * see "delivered". Messages that arrive by socket are not fetched, and the
 * server marks delivery when the list is read: one row is enough.
 */
export async function acknowledgeDelivery(): Promise<void> {
  await fetchConversationPage({ limit: 1 });
}

export async function loadConversation(chatId: string): Promise<ChatRecord> {
  const record = await fetchConversation(Number(chatId));
  return mapConversationRecord(record);
}

/**
 * Apply a conversation list fetch without dropping a thread that was created
 * after the request started. Stale in-flight refreshes were wiping new groups
 * and leaving ChatDetail with nothing to render.
 */
export function mergeConversationLists(
  assistant: ChatRecord,
  apiChats: ChatRecord[],
  current: ChatRecord[],
  idsAtFetchStart: ReadonlySet<string>,
  now = Date.now(),
): ChatRecord[] {
  const apiIds = new Set(apiChats.map((chat) => chat.id));
  const keep = current.filter((chat) => {
    if (isGochaAiChat(chat.id) || apiIds.has(chat.id)) {
      return false;
    }
    if (!/^\d+$/.test(chat.id)) {
      return true;
    }
    return !idsAtFetchStart.has(chat.id) || now - chat.lastActivityAt < RECENT_LOCAL_MS;
  });

  return [assistant, ...apiChats, ...keep];
}

/** Replace the rows that came back and add the new ones; every other row is left alone. */
export function upsertConversationRows(current: ChatRecord[], rows: ChatRecord[]): ChatRecord[] {
  if (rows.length === 0) {
    return current;
  }
  const byId = new Map(rows.map((chat) => [chat.id, chat]));
  const known = new Set(current.map((chat) => chat.id));
  return [
    ...current.map((chat) => byId.get(chat.id) ?? chat),
    ...rows.filter((chat) => !known.has(chat.id)),
  ];
}

export async function loadConversationMessages(
  chatId: string,
  viewerUserId?: number | null,
) {
  const records = await fetchConversationMessages(Number(chatId));
  return records.map((record) => mapMessageRecord(record, viewerUserId));
}

export async function openDirectConversation(userId: number): Promise<ChatRecord> {
  const record = await createConversation(userId);
  return mapConversationRecord(record);
}

export async function openBusinessConversation(listingId: number): Promise<ChatRecord> {
  const record = await startBusinessConversation(listingId);
  return mapConversationRecord(record);
}

export async function openGroupConversation(
  name: string,
  participantUserIds: number[],
): Promise<ChatRecord> {
  const record = await createGroupConversation({ name, participantUserIds });
  return mapConversationRecord(record);
}

export async function openBroadcastConversation(
  name: string,
  participantUserIds: number[],
): Promise<ChatRecord> {
  const record = await createBroadcastConversation({ name, participantUserIds });
  return mapConversationRecord(record);
}

export async function addBroadcastMember(
  chatId: string,
  userId: number,
): Promise<ChatRecord> {
  if (!/^\d+$/.test(chatId)) {
    throw new Error('Create a new broadcast to add people.');
  }
  const record = await addConversationParticipant(Number(chatId), userId);
  return mapConversationRecord(record);
}

export async function removeBroadcastMember(
  chatId: string,
  userId: number,
): Promise<ChatRecord> {
  if (!/^\d+$/.test(chatId)) {
    throw new Error('Create a new broadcast to remove people.');
  }
  const record = await removeConversationParticipant(Number(chatId), userId);
  return mapConversationRecord(record);
}

export async function postTextMessage(
  chatId: string,
  text: string,
  viewerUserId?: number | null,
) {
  const record = await sendConversationMessage(Number(chatId), text);
  return mapMessageRecord(record, viewerUserId);
}

export async function postEmojiMessage(
  chatId: string,
  emoji: string,
  viewerUserId?: number | null,
) {
  const record = await sendConversationMessage(Number(chatId), emoji, 'emoji');
  return mapMessageRecord(record, viewerUserId);
}

export async function postImageMessage(
  chatId: string,
  file: Blob,
  options: { fileName: string; mimeType: string; text?: string },
  viewerUserId?: number | null,
) {
  const record = await sendConversationImageMessage(Number(chatId), file, options);
  return mapMessageRecord(record, viewerUserId);
}

export async function postAttachmentMessage(
  chatId: string,
  file: Blob,
  options: {
    type: 'voice' | 'file';
    fileName: string;
    text?: string;
    durationSec?: number;
    onProgress?: UploadProgressHandler;
  },
  viewerUserId?: number | null,
) {
  const record = await sendConversationAttachmentMessage(Number(chatId), file, options);
  return mapMessageRecord(record, viewerUserId);
}

export async function postGroupPost(
  chatId: string,
  input: GroupPostInput,
  viewerUserId?: number | null,
) {
  const record = await sendGroupPost(Number(chatId), input);
  return mapMessageRecord(record, viewerUserId);
}

export async function deleteChatMessage(
  chatId: string,
  messageId: string,
  scope: 'me' | 'everyone',
): Promise<void> {
  if (!/^\d+$/.test(chatId) || !/^\d+$/.test(messageId)) {
    return;
  }
  await deleteConversationMessage(Number(chatId), messageId, scope);
}

export async function actOnGroupPost(
  chatId: string,
  messageId: string,
  action: string,
  choice?: string,
  viewerUserId?: number | null,
  selected?: boolean,
) {
  const record = await actOnConversationMessage(Number(chatId), messageId, action, choice, selected);
  return mapMessageRecord(record, viewerUserId);
}

export async function markChatReadOnServer(chatId: string): Promise<void> {
  await markConversationRead(Number(chatId));
}

export async function signalChatTyping(chatId: string, typing: boolean): Promise<void> {
  if (!/^\d+$/.test(chatId)) {
    return;
  }
  await postConversationTyping(Number(chatId), typing);
}

export async function loadChatTyping(chatId: string): Promise<ConversationTypingUser[]> {
  if (!/^\d+$/.test(chatId)) {
    return [];
  }
  return fetchConversationTyping(Number(chatId));
}
