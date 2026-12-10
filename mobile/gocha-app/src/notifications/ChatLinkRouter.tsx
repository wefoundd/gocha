import { useEffect, useRef, useState, useSyncExternalStore } from 'react';

import { useChat } from '../chat/ChatContext';
import { ConfirmDialog } from '../components/app/ConfirmDialog';
import { useAccounts } from '../context/AccountsContext';
import { useAuth, useAuthGate } from '../context/AuthContext';
import { useLanguage } from '../i18n/LanguageContext';
import { openChatsScreen } from '../navigation/rootNavigation';
import {
  finishChatLink,
  getPendingChatLink,
  openChatFromNotification,
  planChatLink,
  subscribeChatLink,
  type PendingChatLink,
} from './chatLink';

type Attempt = {
  link: PendingChatLink;
  /** The account switch was asked for (once per request). */
  switched: boolean;
  /** The conversation was asked for (once per request). */
  requested: boolean;
};

/**
 * Carries out a pending chat link (see chatLink.ts) once the app can. Rendered
 * inside the NavigationContainer once it is ready.
 *
 * - Active account: the chat opens; a hidden chat opens Hidden chats (its
 *   PIN), a locked chat the chat lock screen.
 * - Another account saved on this device: a link from inside the app switches
 *   to it; a link from the address bar asks first (a yes becomes an in-app
 *   request). A refused switch keeps the saved account and shows the chat list.
 * - Any other account: the chat list. Nobody is signed in, out or removed.
 *
 * The request expires by itself (chatLink.ts), whatever happens here.
 */
export function ChatLinkRouter() {
  const link = useSyncExternalStore(subscribeChatLink, getPendingChatLink, getPendingChatLink);
  const { accounts, switchAccount, isAddingAccount } = useAccounts();
  const { refresh } = useAuth();
  const { user, appPhase } = useAuthGate();
  const { chats, chatsAccountId, ensureConversationLoaded, openChat } = useChat();
  const { t } = useLanguage();
  const attemptRef = useRef<Attempt | null>(null);
  const [confirmFor, setConfirmFor] = useState<{ link: PendingChatLink; name: string } | null>(
    null,
  );
  const userId = user?.id ?? null;

  useEffect(() => {
    if (!link) {
      return;
    }
    if (attemptRef.current?.link !== link) {
      attemptRef.current = { link, switched: false, requested: false };
    }
    const attempt = attemptRef.current;

    if (appPhase === 'auth' && !isAddingAccount) {
      // Nobody is signed in on this device.
      finishChatLink(link);
      return;
    }
    if (appPhase !== 'main' || isAddingAccount || userId === null) {
      return;
    }

    if (userId !== link.accountId) {
      if (attempt.switched) {
        return;
      }
      const plan = planChatLink(link, userId, accounts);
      if (plan.kind === 'list') {
        finishChatLink(link);
        openChatsScreen({ screen: 'ChatsList' });
      } else if (plan.kind === 'confirm') {
        // The address-bar request ends here; only a yes in the dialog goes on.
        finishChatLink(link);
        setConfirmFor({ link, name: plan.accountName });
      } else if (plan.kind === 'switch') {
        attempt.switched = true;
        void switchAccount(link.accountId, { keepOnFailure: true })
          .then(async (switched) => {
            if (!switched) {
              finishChatLink(link);
              openChatsScreen({ screen: 'ChatsList' });
              return;
            }
            await refresh();
          })
          .catch(() => finishChatLink(link));
      }
      return;
    }

    // Until ChatProvider has swapped in this account's list, `chats` may be another account's.
    if (chatsAccountId !== link.accountId) {
      return;
    }

    const chatId = String(link.conversationId);
    const row = chats.find((chat) => chat.id === chatId);
    if (!row) {
      if (!attempt.requested) {
        attempt.requested = true;
        void ensureConversationLoaded(chatId).then((found) => {
          // Found: the row arrives with the next render and is opened there.
          if (!found) {
            finishChatLink(link);
            openChatsScreen({ screen: 'ChatsList' });
          }
        });
      }
      return;
    }

    finishChatLink(link);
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
    chatsAccountId,
    ensureConversationLoaded,
    isAddingAccount,
    link,
    openChat,
    refresh,
    switchAccount,
    userId,
  ]);

  if (!confirmFor) {
    return null;
  }
  return (
    <ConfirmDialog
      visible
      title={t('notifications.switchTitle')}
      message={t('notifications.switchBody').replace('{name}', confirmFor.name)}
      confirmLabel={t('notifications.switchConfirm')}
      onConfirm={() => {
        setConfirmFor(null);
        openChatFromNotification(confirmFor.link);
      }}
      onCancel={() => setConfirmFor(null)}
    />
  );
}
