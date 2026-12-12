/**
 * Suggested replies (4-07): up to three short replies the server offers for
 * a question that is still open in a chat. The server decides whether there
 * are any; this is the part the chat screen decides itself, the same on web
 * and native:
 * - whether to ask at all (a real chat the user can write in, AI on);
 * - when what it fetched is still worth showing: only while the newest
 *   message is the one it was fetched for and is not the user's own. The
 *   moment the user sends anything, or anything new arrives, the row goes;
 * - not to keep asking a server that has the feature off.
 *
 * Nothing here sends a message. A tap goes through the chat's normal send.
 */

export type SuggestedReply = { id: string; text: string };

export type SuggestedRepliesState = {
  /** The chat they were fetched for. */
  chatId: string;
  /** The newest message of the chat when they were fetched. */
  newestMessageId: string;
  suggestions: SuggestedReply[];
};

type ChatLike = {
  id: string;
  isGochaAi?: boolean;
  isBroadcast?: boolean;
  /** The user marked the chat secret: no AI suggestions are asked for it. */
  isSecret?: boolean;
  blocked?: boolean;
};

type MessageLike = { id: string; isOutgoing?: boolean };

/** Most suggestions shown, whatever the server sends. */
export const MAX_SUGGESTED_REPLIES = 3;

/** After the server said the feature is not there (404), do not ask again for this long. */
export const UNAVAILABLE_RETRY_MS = 10 * 60 * 1000;

/** Only a chat that lives on the server has a numeric id; a pending or local one does not. */
function isServerId(id: string | undefined): id is string {
  return typeof id === 'string' && /^[1-9]\d*$/.test(id);
}

/**
 * Whether to ask the server for suggestions now: a server chat the user can
 * write in, AI on, and the newest message is a delivered message of someone
 * else (after the user's own message there is nothing to reply to).
 */
export function shouldAskForSuggestedReplies(
  chat: ChatLike | undefined,
  newest: MessageLike | undefined,
  aiEnabled: boolean,
): boolean {
  if (!chat || !aiEnabled || chat.isGochaAi || chat.isBroadcast || chat.isSecret || chat.blocked) {
    return false;
  }
  return isServerId(chat.id) && Boolean(newest) && isServerId(newest?.id) && newest?.isOutgoing !== true;
}

/**
 * What to show: the fetched suggestions, only while they are for this chat
 * and its newest message is still the one they were fetched for. `hidden` is
 * the fetch the user dismissed or used (its newestMessageId).
 */
export function visibleSuggestedReplies(
  state: SuggestedRepliesState | null,
  chatId: string,
  newest: MessageLike | undefined,
  hiddenFor: string | null,
): SuggestedReply[] {
  if (
    !state ||
    state.chatId !== chatId ||
    !newest ||
    newest.isOutgoing === true ||
    newest.id !== state.newestMessageId ||
    hiddenFor === state.newestMessageId
  ) {
    return [];
  }
  const seen = new Set<string>();
  const out: SuggestedReply[] = [];
  for (const suggestion of state.suggestions) {
    const text = typeof suggestion?.text === 'string' ? suggestion.text.trim() : '';
    if (!text || seen.has(text)) {
      continue;
    }
    seen.add(text);
    out.push({ id: String(suggestion.id ?? text), text });
    if (out.length === MAX_SUGGESTED_REPLIES) {
      break;
    }
  }
  return out;
}

/**
 * Remembers, per account, that the server answered 404 (the feature is off
 * or the user has not agreed to it), so opening chats does not keep asking.
 */
export function createUnavailableMemory(retryMs: number = UNAVAILABLE_RETRY_MS) {
  const until = new Map<string, number>();
  return {
    mark(account: string, now: number): void {
      until.set(account, now + retryMs);
    },
    isUnavailable(account: string, now: number): boolean {
      const end = until.get(account);
      if (end === undefined) {
        return false;
      }
      if (now >= end) {
        until.delete(account);
        return false;
      }
      return true;
    },
    clear(): void {
      until.clear();
    },
  };
}
