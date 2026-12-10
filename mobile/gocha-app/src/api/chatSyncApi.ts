import { API_PATHS } from '../config/api';
import {
  ApiError,
  apiRequest,
  type ConversationMessageRecord,
  type ConversationRecord,
} from './client';

/**
 * REST calls of the realtime and sync protocol (docs/design/realtime.md).
 * Every call goes through `apiRequest`, so it carries the active account's
 * credentials exactly like the rest of the API.
 */

export type MessagePagingRecord = {
  direction: 'before' | 'after';
  limit: number;
  hasMore: boolean;
  oldestSequence: number | null;
  newestSequence: number | null;
};

export type MessagePageRecord = {
  messages: ConversationMessageRecord[];
  /** Null from a server that does not know cursors yet. */
  paging: MessagePagingRecord | null;
};

/**
 * `limit` alone: the newest page. `after`: the oldest messages newer than that
 * sequence. Falls back to the plain list when the server cannot page yet.
 */
export async function fetchConversationMessagePage(
  conversationId: number,
  query: { limit: number; after?: number; legacy?: boolean },
): Promise<MessagePageRecord> {
  const base = `${API_PATHS.conversations}/${conversationId}/messages`;
  if (query.legacy) {
    const payload = await apiRequest<{ messages: ConversationMessageRecord[] }>(base);
    return { messages: payload.messages, paging: null };
  }
  const params = [`limit=${query.limit}`];
  if (query.after !== undefined) {
    params.push(`after=${query.after}`);
  }
  try {
    const payload = await apiRequest<{
      messages: ConversationMessageRecord[];
      paging?: MessagePagingRecord | null;
    }>(`${base}?${params.join('&')}`);
    return { messages: payload.messages, paging: payload.paging ?? null };
  } catch (error) {
    if (error instanceof ApiError && error.body.code === 'SYNC_UNAVAILABLE') {
      // The server is mid-deploy and has no sequences yet: use the plain list.
      const payload = await apiRequest<{ messages: ConversationMessageRecord[] }>(base);
      return { messages: payload.messages, paging: null };
    }
    throw error;
  }
}

export type ConversationPageRecord = {
  conversations: ConversationRecord[];
  /** Null from a server that does not page: `conversations` is the whole list. */
  paging: { limit: number; hasMore: boolean; nextCursor: string | null } | null;
};

export async function fetchConversationPage(query: {
  limit: number;
  cursor?: string;
}): Promise<ConversationPageRecord> {
  const params = [`limit=${query.limit}`];
  if (query.cursor) {
    params.push(`cursor=${encodeURIComponent(query.cursor)}`);
  }
  const payload = await apiRequest<{
    conversations: ConversationRecord[];
    paging?: ConversationPageRecord['paging'];
  }>(`${API_PATHS.conversations}?${params.join('&')}`);
  return { conversations: payload.conversations, paging: payload.paging ?? null };
}

/**
 * Signs the socket's subscription to this account's private channel. A failure
 * here (401, 403, 429, network) is the socket's problem only: it is retried
 * later and must never touch the session.
 */
export async function authorizeRealtimeChannel(
  socketId: string,
  channelName: string,
): Promise<{ auth: string; channel_data?: string }> {
  return apiRequest<{ auth: string; channel_data?: string }>(API_PATHS.broadcastingAuth, {
    method: 'POST',
    body: JSON.stringify({ socket_id: socketId, channel_name: channelName }),
  });
}

/** Ids of the people this account has blocked. */
export async function fetchBlockedUserIds(): Promise<number[]> {
  const payload = await apiRequest<{ blocks: { userId: number }[] }>(API_PATHS.blocks);
  return payload.blocks.map((block) => Number(block.userId));
}
