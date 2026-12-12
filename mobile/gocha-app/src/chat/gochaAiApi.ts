import { postGochaAiChat, type FoundMessage, type GochaAiHistoryItem } from '../api/client';
import { normalizeAiDrafts, type AiDraft } from './aiOrdering';
import { normalizeFoundMessages } from './findIt';
import type { ChatMessage } from './types';

const MAX_HISTORY = 20;

export function buildGochaAiHistory(messages: ChatMessage[]): GochaAiHistoryItem[] {
  return messages
    .filter((message) => message.type === 'text' && Boolean(message.text?.trim()))
    .slice(-MAX_HISTORY)
    .map((message) => ({
      role: message.isOutgoing ? 'user' : 'assistant',
      content: message.text!.trim(),
    }));
}

export type GochaAiAnswer = {
  reply: string;
  /** 4-08 Find it: the messages the reply points to; empty when Find it is off. */
  foundMessages: FoundMessage[];
  /** 4-09 AI ordering: the drafts of this turn; empty when ordering is off. */
  aiDrafts: AiDraft[];
};

export async function sendGochaAiMessage(message: string, messages: ChatMessage[]): Promise<GochaAiAnswer> {
  const history = buildGochaAiHistory(messages);
  const payload = await postGochaAiChat(message, history);
  return {
    reply: payload.reply.trim(),
    foundMessages: normalizeFoundMessages(payload.findIt?.messages),
    aiDrafts: normalizeAiDrafts(payload.ordering?.drafts),
  };
}
