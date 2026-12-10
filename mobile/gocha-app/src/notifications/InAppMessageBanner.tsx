import { useEffect, useRef, useState } from 'react';
import { AppState, StyleSheet, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import {
  useChat,
  useIncomingMessages,
  useListRefreshedAt,
  useRealtimeLive,
} from '../chat/ChatContext';
import { ListRow } from '../components/ui';
import { useAccountSettings } from '../context/AccountSettingsContext';
import { useAccounts } from '../context/AccountsContext';
import { useAuthGate } from '../context/AuthContext';
import { useLanguage } from '../i18n/LanguageContext';
import { useGochaTheme } from '../theme';
import { openChatFromNotification } from './chatLink';
import { BANNER_DURATION_MS, decideMessageBanner } from './messageBanner';

/**
 * Without a socket nothing tells the app about a message in another chat
 * while the chat list is not on screen, so the list is reread this often.
 */
const BACKGROUND_LIST_POLL_MS = 30_000;
/** A tick is skipped when a complete list arrived this recently (the Chats screen polls every 8 s). */
const RECENT_LIST_REFRESH_MS = 25_000;
/** Keeps the banner phone-sized in a wide browser window. */
const BANNER_MAX_WIDTH = 560;

type Banner = { key: string; accountId: number; chatId: string; title: string; body: string };

function isForeground(): boolean {
  if (typeof document !== 'undefined') {
    return document.visibilityState === 'visible';
  }
  return AppState.currentState === 'active';
}

/**
 * The in-app banner (1A-10): a new message in a chat that is not on screen.
 * Tap opens the chat (through the chat lock if it has one); it goes away by
 * itself after a few seconds, and a newer message replaces it.
 */
export function InAppMessageBanner() {
  const { user, appPhase } = useAuthGate();
  const { isAddingAccount } = useAccounts();
  const { chats, lists, refreshConversations } = useChat();
  const { settings, loaded: settingsLoaded } = useAccountSettings();
  const listRefreshedAt = useListRefreshedAt();
  const live = useRealtimeLive();
  const { t } = useLanguage();
  const { theme } = useGochaTheme();
  const insets = useSafeAreaInsets();
  const [banner, setBanner] = useState<Banner | null>(null);
  const userId = user?.id ?? null;
  const latest = useRef({ chats, lists, settings, settingsLoaded, userId, t });
  latest.current = { chats, lists, settings, settingsLoaded, userId, t };
  const lastKeyRef = useRef<string | null>(null);

  useIncomingMessages((notice, openChatIds) => {
    const current = latest.current;
    if (notice.key === lastKeyRef.current) {
      return;
    }
    const decision = decideMessageBanner({
      notice,
      chat: notice.chat ?? current.chats.find((chat) => chat.id === notice.chatId),
      activeAccountId: current.userId,
      openChatIds,
      mutedByList: current.lists.some((list) => list.muted && list.chatIds.includes(notice.chatId)),
      settings: current.settings.notifications,
      settingsLoaded: current.settingsLoaded,
      now: Date.now(),
    });
    if (decision.kind === 'suppress') {
      return;
    }
    lastKeyRef.current = notice.key;
    setBanner({
      key: notice.key,
      accountId: notice.accountId,
      chatId: notice.chatId,
      title: decision.kind === 'show' ? decision.title : current.t('notifications.genericTitle'),
      body: decision.kind === 'show' ? decision.body : current.t('notifications.newMessage'),
    });
  });

  useEffect(() => {
    if (!banner) {
      return;
    }
    const timer = setTimeout(() => setBanner(null), BANNER_DURATION_MS);
    return () => clearTimeout(timer);
  }, [banner]);

  useEffect(() => {
    setBanner(null);
  }, [userId]);

  const messagesOn = settings.notifications.messages;
  useEffect(() => {
    if (live || userId === null || !messagesOn) {
      return;
    }
    const timer = setInterval(() => {
      if (isForeground() && Date.now() - listRefreshedAt() >= RECENT_LIST_REFRESH_MS) {
        void refreshConversations();
      }
    }, BACKGROUND_LIST_POLL_MS);
    return () => clearInterval(timer);
  }, [listRefreshedAt, live, messagesOn, refreshConversations, userId]);

  if (!banner || appPhase !== 'main' || isAddingAccount) {
    return null;
  }

  const open = () => {
    setBanner(null);
    openChatFromNotification({ accountId: banner.accountId, conversationId: banner.chatId });
  };

  return (
    <View
      pointerEvents="box-none"
      style={[
        styles.host,
        { top: insets.top + theme.spacing.sm, paddingHorizontal: theme.spacing.md },
      ]}>
      <View
        accessibilityLiveRegion="polite"
        style={[
          styles.card,
          {
            backgroundColor: theme.colors.card,
            borderColor: theme.colors.border,
            borderRadius: theme.radii.card,
          },
        ]}>
        <ListRow
          icon="chatbubble-outline"
          title={banner.title}
          subtitle={banner.body}
          numberOfLines={1}
          divider={false}
          onPress={open}
          accessibilityHint={t('notifications.openChatHint')}
        />
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  host: {
    position: 'absolute',
    left: 0,
    right: 0,
    zIndex: 1000,
    alignItems: 'center',
  },
  card: {
    width: '100%',
    maxWidth: BANNER_MAX_WIDTH,
    borderWidth: StyleSheet.hairlineWidth,
    overflow: 'hidden',
  },
});
