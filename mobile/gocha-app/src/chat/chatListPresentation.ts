import type { ChatRecord } from './types';
import { formatActivityLabel } from '../utils/formatDateTime';

/**
 * Chat-list avatars must not show member count. That badge uses the same
 * primary pill as unread mail, so a new group looks like unread messages.
 * Member count stays on the thread header and Chat info.
 */
export function chatListAvatarBadge(
  _chat: Pick<ChatRecord, 'isGroup' | 'groupCount' | 'unreadCount'>,
): number | undefined {
  return undefined;
}

/**
 * The time or date on a chat-list row, worked out when the row is drawn so it
 * never goes stale: today shows the clock time, older activity the date. A
 * draft shows when it was last edited. The Gocha AI row keeps its fixed
 * label (its timestamp only pins it to the top), and a row with no usable
 * timestamp keeps the label it was mapped with.
 */
export function chatListDateLabel(
  chat: Pick<ChatRecord, 'lastActivityAt' | 'dateLabel' | 'isOrderAssistant'>,
  draftUpdatedAt?: number | null,
  now: number = Date.now(),
): string {
  if (draftUpdatedAt) {
    return formatActivityLabel(draftUpdatedAt, now);
  }
  if (chat.isOrderAssistant) {
    return chat.dateLabel;
  }
  if (Number.isFinite(chat.lastActivityAt) && chat.lastActivityAt > 0) {
    return formatActivityLabel(chat.lastActivityAt, now) || chat.dateLabel;
  }
  return chat.dateLabel;
}
