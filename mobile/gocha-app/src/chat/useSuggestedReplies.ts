import { useCallback, useEffect, useRef, useState } from 'react';

import { API_PATHS } from '../config/api';
import { ApiError, apiRequest } from '../api/client';
import {
  chatMemoryKey,
  createOpenQuestionHints,
  createUnavailableMemory,
  openQuestionChatIds,
  shouldAskForSuggestedReplies,
  suggestedRepliesFailureScope,
  visibleSuggestedReplies,
  type SuggestedRepliesState,
  type SuggestedReply,
} from './suggestedReplies';

/** A new message often comes with more; wait this long before asking. */
const ASK_DELAY_MS = 600;

const unavailable = createUnavailableMemory();
const openQuestions = createOpenQuestionHints();

/**
 * Catch Up just showed these items: their chats with an open question count as
 * flagged before the chat list is loaded again (it carries the flag too).
 */
export function noteOpenQuestionsFromCatchUp(
  account: string,
  payload: Parameters<typeof openQuestionChatIds>[0],
): void {
  if (account) {
    openQuestions.note(account, openQuestionChatIds(payload), Date.now());
  }
}

function path(chatId: string): string {
  return `${API_PATHS.conversations}/${Number(chatId)}/suggested-replies`;
}

type Chat = {
  id: string;
  isGochaAi?: boolean;
  isBroadcast?: boolean;
  isSecret?: boolean;
  blocked?: boolean;
  suggestedReplies?: boolean;
};
type Message = { id: string; isOutgoing?: boolean };

/**
 * The suggested replies of the chat on screen (4-07). Asks the server when
 * the chat opens and when its newest message changes; returns what may be
 * shown now (src/chat/suggestedReplies.ts). `hide()` takes the row away at
 * once (after a tap or a long-press); `dismiss()` also tells the server, so
 * they stay away for that question on every device.
 *
 * A failure of any kind shows nothing: the chat works without them.
 */
export function useSuggestedReplies(
  chat: Chat | undefined,
  newest: Message | undefined,
  options: { aiEnabled: boolean; account: string; paused?: boolean },
): { suggestions: SuggestedReply[]; hide: () => void; dismiss: () => void } {
  const { aiEnabled, account, paused = false } = options;
  const [state, setState] = useState<SuggestedRepliesState | null>(null);
  const [hiddenFor, setHiddenFor] = useState<string | null>(null);
  const chatId = chat?.id ?? '';
  const newestId = newest?.id ?? '';
  const hinted = Boolean(chatId) && openQuestions.has(account, chatId, Date.now());
  const ask = !paused && shouldAskForSuggestedReplies(chat, newest, aiEnabled, hinted);
  const stateRef = useRef(state);
  stateRef.current = state;

  useEffect(() => {
    const now = Date.now();
    if (!ask || unavailable.isUnavailable(account, now) || unavailable.isUnavailable(chatMemoryKey(account, chatId), now)) {
      return;
    }
    let cancelled = false;
    const timer = setTimeout(() => {
      void apiRequest<{ suggestions?: SuggestedReply[] }>(path(chatId))
        .then((payload) => {
          if (!cancelled) {
            setState({
              chatId,
              newestMessageId: newestId,
              suggestions: Array.isArray(payload.suggestions) ? payload.suggestions : [],
            });
          }
        })
        .catch((error: unknown) => {
          const scope =
            error instanceof ApiError ? suggestedRepliesFailureScope(error.status, error.body?.code) : 'none';
          if (scope === 'account') {
            // Off on this server, or not agreed to: stop asking on this account for a while.
            unavailable.mark(account, Date.now());
          } else if (scope === 'chat') {
            // Only this chat (no access any more): the others are still asked.
            unavailable.mark(chatMemoryKey(account, chatId), Date.now());
          }
        });
    }, ASK_DELAY_MS);
    return () => {
      cancelled = true;
      clearTimeout(timer);
    };
  }, [account, ask, chatId, newestId]);

  const hide = useCallback(() => {
    setHiddenFor(stateRef.current?.newestMessageId ?? null);
  }, []);

  const dismiss = useCallback(() => {
    const current = stateRef.current;
    if (!current) {
      return;
    }
    setHiddenFor(current.newestMessageId);
    void apiRequest(path(current.chatId), { method: 'DELETE' }).catch(() => undefined);
  }, []);

  return {
    suggestions: paused ? [] : visibleSuggestedReplies(state, chatId, newest, hiddenFor),
    hide,
    dismiss,
  };
}
