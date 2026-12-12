import type { CatchUpItem, CatchUpPayload } from '../api/client';

/**
 * What the Catch Up tab shows (4-05), from any server version: the overall
 * summary, the "needs attention" and "follow up" items, and the per-chat
 * summaries. An older server sends only `briefing` and `attention`; those
 * become the overall text and "needs attention" items without a message to
 * jump to, so the tab looks the same either way.
 */
export type CatchUpSections = {
  overall: { summary: string; conversationCount: number | null; generatedAt: string | null } | null;
  needsAttention: CatchUpItem[];
  followUp: CatchUpItem[];
};

export function catchUpSections(payload: CatchUpPayload): CatchUpSections {
  const names = new Map(payload.conversations.map((brief) => [brief.id, brief.name]));

  const overallText = payload.overall?.summary?.trim() || payload.briefing.trim();
  const overall = overallText
    ? {
        summary: overallText,
        conversationCount: payload.overall?.conversationCount ?? null,
        generatedAt: payload.overall?.summary ? payload.overall.generatedAt : payload.generatedAt,
      }
    : null;

  if (Array.isArray(payload.needsAttention) || Array.isArray(payload.followUp)) {
    return {
      overall,
      needsAttention: (payload.needsAttention ?? []).filter(isUsable),
      followUp: (payload.followUp ?? []).filter(isUsable),
    };
  }

  return {
    overall,
    needsAttention: payload.attention
      .filter((item) => item.text.trim() !== '')
      .map((item) => ({
        id: item.id,
        kind: 'needs_attention' as const,
        reason: item.text,
        conversationId: item.conversationId,
        conversationName: names.get(item.conversationId) ?? '',
        messageId: null,
        tone: item.tone,
      })),
    followUp: [],
  };
}

function isUsable(item: CatchUpItem): boolean {
  return typeof item.reason === 'string' && item.reason.trim() !== '' && Number.isFinite(item.conversationId);
}

/** The chat route for an item: at its message when there is one. */
export function catchUpItemRoute(item: Pick<CatchUpItem, 'conversationId' | 'messageId'>, now = Date.now()) {
  return item.messageId
    ? { chatId: String(item.conversationId), messageId: String(item.messageId), jumpAt: now }
    : { chatId: String(item.conversationId) };
}
