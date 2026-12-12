import type { CatchUpItem, CatchUpPayload } from '../api/client';

/**
 * Dismissing Catch Up items (4-06). The server leaves a dismissed item out
 * for good; this is the part the tab does itself: hide it at once, keep it
 * hidden while the request is on its way (a poll in between must not bring it
 * back), and show it again when the request fails.
 */

/** What identifies a dismissal: the message and the server's key. Null when the item cannot be dismissed. */
export function dismissTarget(item: Pick<CatchUpItem, 'messageId' | 'dismissKey'>): { messageId: string; dismissKey: string; id: string } | null {
  if (!item.messageId || !item.dismissKey) {
    return null;
  }
  return { messageId: String(item.messageId), dismissKey: item.dismissKey, id: `${item.messageId}:${item.dismissKey}` };
}

/**
 * The payload without the items in `hidden` (ids from dismissTarget): out of
 * both sections, out of the list older servers send, and out of each chat's
 * counts.
 */
export function hideDismissed(payload: CatchUpPayload, hidden: ReadonlySet<string>): CatchUpPayload {
  if (hidden.size === 0) {
    return payload;
  }

  const removed: CatchUpItem[] = [];
  const keep = (items: CatchUpItem[] | undefined) =>
    items?.filter((item) => {
      const target = dismissTarget(item);
      if (target && hidden.has(target.id)) {
        removed.push(item);
        return false;
      }
      return true;
    });

  const needsAttention = keep(payload.needsAttention);
  const followUp = keep(payload.followUp);
  if (removed.length === 0) {
    return payload;
  }

  const removedIds = new Set(removed.map((item) => item.id));
  const count = (conversationId: number, kind: CatchUpItem['kind']) =>
    removed.filter((item) => item.conversationId === conversationId && item.kind === kind).length;

  return {
    ...payload,
    needsAttention,
    followUp,
    attention: payload.attention.filter((item) => !removedIds.has(item.id)),
    conversations: payload.conversations.map((brief) => {
      const attention = count(brief.id, 'needs_attention');
      const follow = count(brief.id, 'follow_up');
      if (attention === 0 && follow === 0) {
        return brief;
      }
      return {
        ...brief,
        needsAttentionCount: Math.max(0, (brief.needsAttentionCount ?? 0) - attention),
        followUpCount: Math.max(0, (brief.followUpCount ?? 0) - follow),
      };
    }),
  };
}

/**
 * After a request to dismiss failed: show the item again, unless the server
 * says it is gone (404: resolved or removed meanwhile), then it stays hidden
 * and the next load drops it.
 */
export function restoreAfterFailure(status: number | null): boolean {
  return status !== 404;
}

/**
 * Undo (PR #122 review): put a dismissed item back into the payload at once,
 * from the copy the tab still holds, instead of waiting for the next load (a
 * poll in flight would skip it, up to 60 s). When the payload already has it
 * (no load has dropped it yet) it is returned as it is; un-hiding is enough.
 * Otherwise it goes back into its section, the list older servers send and
 * its chat's count. The next load replaces all of this with the server's
 * answer.
 */
export function restoreItem(payload: CatchUpPayload, item: CatchUpItem): CatchUpPayload {
  const target = dismissTarget(item);
  if (!target) {
    return payload;
  }
  const section = item.kind === 'follow_up' ? 'followUp' : 'needsAttention';
  const current = payload[section] ?? [];
  if (current.some((entry) => dismissTarget(entry)?.id === target.id)) {
    return payload;
  }

  const attention =
    item.kind === 'needs_attention' && !payload.attention.some((entry) => entry.id === item.id)
      ? [
          ...payload.attention,
          { id: item.id, conversationId: item.conversationId, tone: item.tone === 'critical' ? ('critical' as const) : ('warning' as const), text: item.reason },
        ]
      : payload.attention;

  return {
    ...payload,
    [section]: [...current, item],
    attention,
    conversations: payload.conversations.map((brief) =>
      brief.id !== item.conversationId
        ? brief
        : item.kind === 'follow_up'
          ? { ...brief, followUpCount: (brief.followUpCount ?? 0) + 1 }
          : { ...brief, needsAttentionCount: (brief.needsAttentionCount ?? 0) + 1 },
    ),
  };
}
