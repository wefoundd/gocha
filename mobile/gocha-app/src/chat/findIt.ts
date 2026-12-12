/**
 * "Find it" (4-08): search your own chats from the search screen or by asking
 * Gocha AI, and open the original message. The server decides what may be
 * found (membership now, deleted, hidden, blocked, consent); this file only
 * reads its answer defensively and builds the jump route that Catch Up items
 * use too (ChatDetail `messageId` + `jumpAt`, src/chat/jumpHold.ts).
 * Same on web and native.
 */
import type { AppMeta, AuthUser, FoundMessage } from '../api/client';

/** Retrieval needs the always-on consent wording (4-02 version 2). */
export const FIND_IT_CONSENT_VERSION = 2;

/** Most cards one Gocha AI answer shows. */
export const MAX_FOUND_CARDS = 5;

/** Whether search shows Find it for this person: the server has it on and they agreed to retrieval. */
export function findItAvailable(
  meta: Pick<AppMeta, 'findIt'> | null | undefined,
  user: Pick<AuthUser, 'aiFeaturesEnabled' | 'aiConsent'> | null | undefined,
): boolean {
  if (!meta?.findIt?.enabled || !user || user.aiFeaturesEnabled === false) {
    return false;
  }
  const version = user.aiConsent?.version ?? null;
  return Boolean(user.aiConsent?.enabled) && version !== null && version >= FIND_IT_CONSENT_VERSION;
}

function text(value: unknown, max: number): string | null {
  return typeof value === 'string' && value.trim() !== '' ? value.trim().slice(0, max) : null;
}

/**
 * The results of a response, keeping only well-formed ones (one per message,
 * at most `max`). Anything else is dropped rather than shown half-filled.
 */
export function normalizeFoundMessages(value: unknown, max: number = MAX_FOUND_CARDS): FoundMessage[] {
  if (!Array.isArray(value)) {
    return [];
  }
  const out: FoundMessage[] = [];
  const seen = new Set<string>();
  for (const raw of value) {
    if (out.length >= max) {
      break;
    }
    if (!raw || typeof raw !== 'object') {
      continue;
    }
    const row = raw as Record<string, unknown>;
    const messageId = typeof row.messageId === 'string' && /^\d{1,19}$/.test(row.messageId) ? row.messageId : null;
    const conversationId =
      typeof row.conversationId === 'number' && Number.isInteger(row.conversationId) && row.conversationId > 0
        ? row.conversationId
        : null;
    if (!messageId || !conversationId || seen.has(messageId)) {
      continue;
    }
    seen.add(messageId);
    out.push({
      messageId,
      conversationId,
      conversationName: text(row.conversationName, 120) ?? '',
      isGroup: row.isGroup === true,
      senderName: text(row.senderName, 120),
      isOutgoing: row.isOutgoing === true,
      type: text(row.type, 20) ?? 'text',
      fileName: text(row.fileName, 255),
      snippet: text(row.snippet, 400) ?? '',
      sentAt: text(row.sentAt, 40),
    });
  }
  return out;
}

/** The chat route that opens a result at its message (the Catch Up jump). */
export function foundMessageRoute(found: Pick<FoundMessage, 'conversationId' | 'messageId'>, now = Date.now()) {
  return { chatId: String(found.conversationId), messageId: found.messageId, jumpAt: now };
}

/** The Ionicons glyph of a result's kind. */
export function foundMessageIcon(type: string): 'document-outline' | 'image-outline' | 'mic-outline' | 'chatbubble-outline' {
  switch (type) {
    case 'file':
      return 'document-outline';
    case 'image':
      return 'image-outline';
    case 'voice':
      return 'mic-outline';
    default:
      return 'chatbubble-outline';
  }
}
