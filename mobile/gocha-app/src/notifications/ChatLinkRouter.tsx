import { useEffect, useRef, useSyncExternalStore } from 'react';

import { useChat } from '../chat/ChatContext';
import { useAccounts } from '../context/AccountsContext';
import { useAuth, useAuthGate } from '../context/AuthContext';
import { openChatsScreen } from '../navigation/rootNavigation';
import {
  finishChatLink,
  getPendingChatLink,
  subscribeChatLink,
  type ChatLinkTarget,
} from './chatLink';

/** A request that cannot be carried out by then (account never loads, onboarding) is dropped. */
const LINK_TIMEOUT_MS = 20_000;

type Attempt = {
  target: ChatLinkTarget;
  /** The account switch was asked for (once per request). */
  switched: boolean;
  /** The conversation was asked for (once per request). */
  requested: boolean;
  userId: number | null;
};

/**
 * Carries out `openChatFromNotification` (see chatLink.ts). Rendered inside
 * the NavigationContainer once it is ready. Renders nothing.
 *
 * - The account must be signed in on this device (saved with a token). If it
 *   is not, the chat list opens and nothing else happens: no sign-in, no
 *   sign-out. A failed switch leaves the current account active.
 * - A hidden chat opens Hidden chats (its PIN), a locked chat the chat lock
 *   screen; only then the chat.
 */
export function ChatLinkRouter() {
  const target = useSyncExternalStore(subscribeChatLink, getPendingChatLink, getPendingChatLink);
  const { accounts, switchAccount, isAddingAccount } = useAccounts();
  const { refresh } = useAuth();
  const { user, appPhase } = useAuthGate();
  const { chats, ensureConversationLoaded, openChat } = useChat();
  const attemptRef = useRef<Attempt | null>(null);

  useEffect(() => {
    if (!target) {
      return;
    }
    const timer = setTimeout(() => finishChatLink(target), LINK_TIMEOUT_MS);
    return () => clearTimeout(timer);
  }, [target]);

  const userId = user?.id ?? null;

  useEffect(() => {
    if (!target) {
      return;
    }
    if (attemptRef.current?.target !== target) {
      attemptRef.current = { target, switched: false, requested: false, userId };
    }
    const attempt = attemptRef.current;
    // In the render where the account changes, `chats` still holds the previous
    // account's list (ChatProvider swaps it right after). Wait for that.
    const accountJustChanged = attempt.userId !== userId;
    attempt.userId = userId;

    if (appPhase === 'auth' && !isAddingAccount) {
      // Nobody is signed in on this device.
      finishChatLink(target);
      return;
    }
    if (appPhase !== 'main' || isAddingAccount || userId === null) {
      return;
    }

    if (userId !== target.accountId) {
      if (attempt.switched) {
        return;
      }
      const onDevice = accounts.some(
        (account) => account.userId === target.accountId && Boolean(account.deviceToken),
      );
      if (!onDevice) {
        finishChatLink(target);
        openChatsScreen({ screen: 'ChatsList' });
        return;
      }
      attempt.switched = true;
      void switchAccount(target.accountId)
        .then(async (switched) => {
          if (!switched) {
            finishChatLink(target);
            return;
          }
          await refresh();
        })
        .catch(() => finishChatLink(target));
      return;
    }

    if (accountJustChanged) {
      return;
    }

    const chatId = String(target.conversationId);
    const row = chats.find((chat) => chat.id === chatId);
    if (!row) {
      if (!attempt.requested) {
        attempt.requested = true;
        void ensureConversationLoaded(chatId).then((found) => {
          // Found: the row arrives with the next render and is opened there.
          if (!found) {
            finishChatLink(target);
            openChatsScreen({ screen: 'ChatsList' });
          }
        });
      }
      return;
    }

    finishChatLink(target);
    if (row.hidden) {
      openChatsScreen({ screen: 'HiddenChats' });
    } else if (row.locked) {
      openChatsScreen({ screen: 'ChatLock', params: { chatId } });
    } else {
      openChat(chatId);
      openChatsScreen({ screen: 'ChatDetail', params: { chatId } });
    }
  }, [
    accounts,
    appPhase,
    chats,
    ensureConversationLoaded,
    isAddingAccount,
    openChat,
    refresh,
    switchAccount,
    target,
    userId,
  ]);

  return null;
}
