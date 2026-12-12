import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import {
  FlatList,
  Platform,
  Pressable,
  ScrollView,
  Text,
  TextInput,
  View,
  StyleSheet,
  type TextStyle,
} from 'react-native';
import { useNavigation, useRoute } from '@react-navigation/native';
import type { RouteProp } from '@react-navigation/native';
import type { BottomTabNavigationProp } from '@react-navigation/bottom-tabs';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import Ionicons from '@expo/vector-icons/Ionicons';

import {
  Avatar,
  ConfirmDialog,
  HeaderOverflowMenu,
  UniversalLoader,
  type DropdownMenuItem,
} from '../../components/app';
import { reportContent, type ReportReason } from '../../api/client';
import { formatApiError } from '../../api/formatApiError';
import {
  ActionSheet,
  ChatComposer,
  DurationPickerSheet,
  AiDraftCards,
  FoundMessageCards,
  type ComposerSendPayload,
  MessageBubble,
  SuggestedRepliesRow,
  TypingIndicator,
} from '../../components/chat';
import { GroupPostComposer, type GroupPostKind } from '../../components/chat/GroupPostComposer';
import { OrderSheet } from '../../components/commerce/OrderSheet';
import { ReservationSheet } from '../../components/commerce/ReservationSheet';
import { StatusRing } from '../../components/status/StatusRing';
import { ChatCallButtons } from '../../components/calls/ChatCallButtons';
import { GroupCallBanner } from '../../components/calls/GroupCallBanner';
import { isCallableChat, useCallActions, useCallsEnabled } from '../../calls/CallProvider';
import { openStatusViewer } from '../../navigation/rootNavigation';
import { statusRingTone } from '../../status/statusLogic';
import type { ActionSheetItem } from '../../components/chat/ActionSheet';
import {
  useChat,
  useChatMessages,
  useChatTyping,
  useRealtimeLive,
} from '../../chat/ChatContext';
import {
  disappearingSettingSummary,
  formatDurationLabelShort,
} from '../../chat/disappearingMessages';
import { formatTypingLabel } from '../../chat/typingLabel';
import { toUploadFile } from '../../chat/pickMedia';
import { createJumpHold, JUMP_SETTLE_MS } from '../../chat/jumpHold';
import { useSuggestedReplies } from '../../chat/useSuggestedReplies';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import { GOCHA_AI_SUGGESTIONS } from '../../chat/gochaAiChat';
import { foundMessageRoute } from '../../chat/findIt';
import type { ChatMessage } from '../../chat/types';
import { copyText } from '../../utils/copyText';
import { formatLongDate } from '../../utils/formatDateTime';
import { Banner, Button, Chip, IconButton } from '../../components/ui';
import { useIsRtl } from '../../components/ui/internal';
import type { ChatRecord } from '../../chat/types';
import type { StringKey } from '../../i18n/strings';
import { useGochaTheme } from '../../theme';
import type { ChatsStackParamList, RootTabParamList } from '../../navigation/types';

const MESSAGE_POLL_MS = 4_000;
const TYPING_POLL_MS = 2_000;
/** Safety net while the realtime socket is live. */
const LIVE_MESSAGE_POLL_MS = 45_000;

/** Local calendar day of a timestamp, for date separators. */
function dayKey(ms: number): string {
  const date = new Date(ms);
  return `${date.getFullYear()}-${date.getMonth()}-${date.getDate()}`;
}

/** "Today", "Yesterday" or the long date, above the first message of each day. */
function daySeparatorLabel(ms: number, t: (key: StringKey) => string): string {
  const now = new Date();
  if (dayKey(ms) === dayKey(now.getTime())) {
    return t('chat.today');
  }
  const yesterday = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
  if (dayKey(ms) === dayKey(yesterday.getTime())) {
    return t('chat.yesterday');
  }
  return formatLongDate(new Date(ms));
}

function DateSeparator({ label }: { label: string }) {
  const { theme } = useGochaTheme();
  const { colors, spacing, radii } = theme;
  return (
    <View style={[styles.datePillWrap, { marginVertical: spacing.md }]}>
      <View
        style={{
          paddingHorizontal: spacing.md,
          paddingVertical: spacing.xs,
          backgroundColor: colors.surface,
          borderColor: colors.border,
          borderWidth: StyleSheet.hairlineWidth,
          borderRadius: radii.pill,
        }}>
        <Text
          accessibilityRole="header"
          style={[theme.text.small, { color: colors.textSecondary, fontFamily: theme.typography.sans }]}>
          {label}
        </Text>
      </View>
    </View>
  );
}

/** Subtitle under the chat name: members, recipients or what tapping does. */
function chatSubtitle(chat: ChatRecord, t: (key: StringKey) => string): string {
  if (chat.isBroadcast) {
    return t('chat.recipients').replace('{count}', String(chat.groupCount ?? chat.members?.length ?? 0));
  }
  if (chat.isGroup) {
    return t('chat.members').replace('{count}', String(chat.groupCount ?? 0));
  }
  if (chat.isSecret) {
    return t('chat.secretChat');
  }
  if (chat.isGochaAi) {
    return t('chat.aiAssistant');
  }
  if (chat.businessRole === 'owner') {
    return t('business.inbox.customerOf').replace('{business}', chat.business?.name ?? '');
  }
  if (chat.businessRole === 'customer') {
    return t('business.chat.subtitle');
  }
  return t('chat.contactInfo');
}

export function ChatDetailScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<ChatsStackParamList>>();
  const tabNavigation =
    navigation.getParent<BottomTabNavigationProp<RootTabParamList>>();
  const route = useRoute<RouteProp<ChatsStackParamList, 'ChatDetail'>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const insets = useSafeAreaInsets();
  const rtl = useIsRtl();
  const { colors, spacing, sizes } = theme;
  const backIcon = rtl ? 'chevron-forward' : 'chevron-back';
  const chatApi = useChat();
  const chatId = route.params.chatId;
  const chat = chatApi.getChat(chatId);
  const messages = useChatMessages(chatId);
  const typingNames = useChatTyping(chatId);
  const realtimeLive = useRealtimeLive();
  // Narrow reads: the chat must not re-render on every call update (speaking, mute).
  const calls = useCallActions();
  const callsEnabled = useCallsEnabled();
  const canCallBack = Boolean(chat && callsEnabled && isCallableChat(chat));
  const listRef = useRef<FlatList<ChatMessage>>(null);
  // Measured heights of the message list's content and viewport (2-07 bug fix).
  const listContentHeight = useRef(0);
  const listViewportHeight = useRef(0);
  /**
   * Shows the newest message. `scrollToEnd` used the list's estimate of the
   * last row's frame, which is short until that row has been measured, and
   * no later event corrected it: the chat could open hundreds of pixels (or,
   * on a long history, pages) above the newest message. The real content
   * height from `onContentSizeChange` minus the viewport is exact on web and
   * native.
   */
  const scrollToNewest = useCallback((animated = false) => {
    if (listViewportHeight.current <= 0) return;
    const offset = Math.max(0, listContentHeight.current - listViewportHeight.current);
    listRef.current?.scrollToOffset({ offset, animated });
  }, []);
  const [draft, setDraft] = useState(() => chatApi.getChatDraft(chatId));
  const draftRef = useRef(draft);
  draftRef.current = draft;
  const [menuOpen, setMenuOpen] = useState(false);
  const [searchOpen, setSearchOpen] = useState(false);
  const [searchQuery, setSearchQuery] = useState('');
  const [replyTo, setReplyTo] = useState<ChatMessage | null>(null);
  const [messageMenu, setMessageMenu] = useState<ChatMessage | null>(null);
  const [mutePickerOpen, setMutePickerOpen] = useState(false);
  const [disappearPickerOpen, setDisappearPickerOpen] = useState(false);
  const [postMenuOpen, setPostMenuOpen] = useState(false);
  const [postKind, setPostKind] = useState<GroupPostKind | null>(null);
  // Customer in a business chat (3-11): order or book from the catalog.
  const [commerceMenuOpen, setCommerceMenuOpen] = useState(false);
  const [commerceSheet, setCommerceSheet] = useState<'order' | 'book' | null>(null);
  const [openFailed, setOpenFailed] = useState(false);
  const [reportTarget, setReportTarget] = useState<
    { messageId?: number; conversationId?: number; userId?: number } | null
  >(null);
  const [reportNotice, setReportNotice] = useState<string | null>(null);
  // Jump to a message (4-05, Catch Up items): the message to show, once it is loaded.
  const jumpMessageId = route.params.messageId;
  const jumpAt = route.params.jumpAt;
  const jumpSource = route.params.jumpSource;
  const pendingJumpRef = useRef<string | null>(null);
  const jumpRetriesRef = useRef(0);
  const jumpWaitRef = useRef(0);
  /**
   * After a jump the list stays where it is instead of following the newest
   * message, until a newer message arrives after the jump settled, the user
   * scrolls or sends (src/chat/jumpHold.ts).
   */
  const jumpHoldRef = useRef(createJumpHold());
  const isHoldingPosition = useCallback(() => {
    const loaded = visibleMessagesRef.current;
    return jumpHoldRef.current.isHolding(Date.now(), loaded[loaded.length - 1]?.id);
  }, []);
  /** While row heights settle after a jump, keep the target in view. */
  const jumpSettleRef = useRef<{ index: number; until: number } | null>(null);
  const [highlightId, setHighlightId] = useState<string | null>(null);
  const jumpSourceRef = useRef<'findIt' | undefined>(undefined);
  const [highlightSource, setHighlightSource] = useState<'findIt' | undefined>(undefined);
  const [jumpMissing, setJumpMissing] = useState(false);
  const [loadedChatId, setLoadedChatId] = useState<string | null>(null);
  const visibleMessagesRef = useRef<ChatMessage[]>([]);
  // Suggested replies (4-07): only for a chat the server flagged; nothing when off.
  const { user } = useAuth();
  const suggested = useSuggestedReplies(chat, messages[messages.length - 1], {
    aiEnabled: user?.aiFeaturesEnabled !== false && user?.aiConsent?.enabled !== false,
    account: String(user?.id ?? ''),
    // Not while searching, and not where the composer is closed (a business that takes no messages).
    paused:
      searchOpen ||
      Boolean(chat?.businessRole === 'customer' && chat.business && !chat.business.acceptingMessages),
  });

  useEffect(() => {
    setDraft(chatApi.getChatDraft(chatId));
    return () => {
      chatApi.setChatDraft(chatId, draftRef.current);
    };
    // Draft load/save is tied to the active conversation only.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [chatId]);

  useEffect(() => {
    // Realtime events for the chat on screen are applied at once and mark it read.
    chatApi.setChatOpen(chatId, true);
    void chatApi
      .ensureMessagesLoaded(chatId)
      .catch(() => undefined)
      .then(() => setLoadedChatId(chatId));
    chatApi.openChat(chatId);
    return () => chatApi.setChatOpen(chatId, false);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [chatId]);

  useEffect(() => {
    if (chat) {
      setOpenFailed(false);
      return;
    }
    let cancelled = false;
    void chatApi.ensureConversationLoaded(chatId).then((found) => {
      if (!cancelled && !found) {
        setOpenFailed(true);
      }
    });
    return () => {
      cancelled = true;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [chatId, chat]);

  // Polling is the fallback. While the realtime socket is live, messages arrive
  // by event and the poll is only a slow safety net; when the socket is down
  // (or realtime is not configured) the usual fast intervals apply.
  useEffect(() => {
    const interval = setInterval(
      () => {
        void chatApi.refreshMessagesForChat(chatId);
      },
      realtimeLive ? LIVE_MESSAGE_POLL_MS : MESSAGE_POLL_MS,
    );
    return () => clearInterval(interval);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [chatId, realtimeLive]);

  useEffect(() => {
    if (realtimeLive) {
      // Typing arrives by event; there is nothing to poll.
      return;
    }
    void chatApi.refreshTypingForChat(chatId);
    const interval = setInterval(() => {
      void chatApi.refreshTypingForChat(chatId);
    }, TYPING_POLL_MS);
    return () => clearInterval(interval);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [chatId, realtimeLive]);

  useLayoutEffect(() => {
    if (!tabNavigation) {
      return;
    }

    tabNavigation.setOptions({
      tabBarStyle: {
        display: 'none',
        height: 0,
        minHeight: 0,
        overflow: 'hidden',
        opacity: 0,
        pointerEvents: 'none',
      },
    });

    return () => {
      tabNavigation.setOptions({ tabBarStyle: undefined });
    };
  }, [tabNavigation]);

  // Hooks must stay above the `!chat` early return: the chat can load after the
  // first render (new chat, search result, deep link) and React then throws.
  const showTypingIndicator = !searchOpen && typingNames.length > 0;

  useEffect(() => {
    if (showTypingIndicator && !searchOpen && !isHoldingPosition()) {
      scrollToNewest(true);
    }
  }, [isHoldingPosition, scrollToNewest, searchOpen, showTypingIndicator]);

  // A new jump request (Catch Up item tapped).
  useEffect(() => {
    if (!jumpMessageId) {
      return;
    }
    pendingJumpRef.current = jumpMessageId;
    jumpSourceRef.current = jumpSource;
    jumpRetriesRef.current = 0;
    jumpWaitRef.current = 0;
    setJumpMissing(false);
    setSearchOpen(false);
  }, [jumpMessageId, jumpAt]);

  /**
   * Scrolls to the pending message once it is in the list. Called when the
   * messages change and on every layout, so it works whichever comes last.
   * Not loaded after the chat's messages arrived (deleted, or older than the
   * loaded history): a short note, and the chat opens at the newest message.
   */
  const tryJump = useCallback(() => {
    const target = pendingJumpRef.current;
    if (!target || listViewportHeight.current <= 0) {
      return;
    }
    const index = visibleMessagesRef.current.findIndex((message) => message.id === target);
    if (index < 0) {
      if (loadedChatId !== chatId) {
        return;
      }
      // Loaded, but the list may not have the new messages yet: look again a few times.
      if (jumpWaitRef.current < 4) {
        jumpWaitRef.current += 1;
        setTimeout(() => tryJumpRef.current(), 300);
        return;
      }
      pendingJumpRef.current = null;
      setJumpMissing(true);
      navigation.setParams({ messageId: undefined, jumpAt: undefined, jumpSource: undefined });
      return;
    }
    pendingJumpRef.current = null;
    const loaded = visibleMessagesRef.current;
    jumpHoldRef.current.start(Date.now(), loaded[loaded.length - 1]?.id);
    jumpSettleRef.current = { index, until: Date.now() + JUMP_SETTLE_MS };
    listRef.current?.scrollToIndex({ index, viewPosition: 0.4, animated: false });
    setHighlightId(target);
    setHighlightSource(jumpSourceRef.current);
    navigation.setParams({ messageId: undefined, jumpAt: undefined, jumpSource: undefined });
  }, [chatId, loadedChatId, navigation]);
  const tryJumpRef = useRef(tryJump);
  tryJumpRef.current = tryJump;

  useEffect(() => {
    tryJump();
  }, [messages, loadedChatId, tryJump]);

  useEffect(() => {
    if (!highlightId) {
      return undefined;
    }
    const timer = setTimeout(() => setHighlightId(null), 2500);
    return () => clearTimeout(timer);
  }, [highlightId]);

  useEffect(() => {
    if (!jumpMissing) {
      return undefined;
    }
    const timer = setTimeout(() => setJumpMissing(false), 4000);
    return () => clearTimeout(timer);
  }, [jumpMissing]);

  if (!chat) {
    return (
      <View style={[styles.root, { backgroundColor: theme.colors.background }]}>
        <View
          style={[
            styles.header,
            {
              minHeight: sizes.header + insets.top,
              backgroundColor: colors.surface,
              borderBottomColor: colors.border,
              paddingTop: insets.top,
              paddingHorizontal: spacing.xs,
              gap: spacing.xs,
            },
          ]}>
          <IconButton icon={backIcon} accessibilityLabel={t('common.back')} onPress={() => navigation.goBack()} />
          <Text
            accessibilityRole="header"
            style={[theme.text.title, { color: colors.text, fontFamily: theme.typography.sans }]}>
            {openFailed ? t('chat.conversation') : t('chat.opening')}
          </Text>
        </View>
        <View style={[styles.openState, { paddingHorizontal: spacing.xl }]}>
          {openFailed ? (
            <Text
              style={[
                theme.text.body,
                { color: colors.textSecondary, fontFamily: theme.typography.sans, textAlign: 'center' },
              ]}>
              {t('chat.openFailed')}
            </Text>
          ) : (
            <UniversalLoader size={0.3} />
          )}
        </View>
      </View>
    );
  }

  // Only chats that exist on the server can be reported (not the local Gocha AI chat).
  const serverChatId = /^\d+$/.test(chat.id) ? Number(chat.id) : null;

  async function submitReport(reason: ReportReason) {
    const target = reportTarget;
    setReportTarget(null);
    if (!target) {
      return;
    }
    try {
      const message = await reportContent({ reason, ...target });
      setReportNotice(message);
    } catch (err) {
      setReportNotice(formatApiError(err, t('report.failed')));
    }
  }

  const reportReasonItems: ActionSheetItem[] = (
    [
      ['spam', 'report.spam'],
      ['harassment', 'report.harassment'],
      ['hate', 'report.hate'],
      ['sexual', 'report.sexual'],
      ['violence', 'report.violence'],
      ['scam', 'report.scam'],
      ['other', 'report.other'],
    ] as const
  ).map(([reason, labelKey]) => ({
    id: `report-${reason}`,
    label: t(labelKey),
    onPress: () => void submitReport(reason),
  }));

  const visibleMessages = searchOpen && searchQuery.trim()
    ? messages.filter((message) =>
        (message.text ?? '').toLowerCase().includes(searchQuery.trim().toLowerCase()),
      )
    : messages;
  visibleMessagesRef.current = visibleMessages;
  const typingLabel = showTypingIndicator
    ? formatTypingLabel(typingNames, t)
    : '';

  function handleSend(payload: string | ComposerSendPayload) {
    const normalized =
      typeof payload === 'string' ? { text: payload } : payload;
    const message = (normalized.text ?? draft).trim();

    if (normalized.attachment) {
      chatApi.sendMediaMessage(chatId, normalized.attachment.kind, {
        fileName: normalized.attachment.media.fileName,
        mediaUrl: normalized.attachment.media.uri,
        mimeType: normalized.attachment.media.mimeType,
        text: message || undefined,
      });
      chatApi.clearChatDraft(chatId);
      setDraft('');
      setReplyTo(null);
      return;
    }

    if (!message) return;
    // Sending returns the chat to the newest message after a jump.
    jumpHoldRef.current.release();
    chatApi.sendTextMessage(chatId, message, replyTo?.id);
    chatApi.clearChatDraft(chatId);
    setDraft('');
    setReplyTo(null);
  }

  const headerMenuTop = insets.top + sizes.header;

  const chatMenuItems: DropdownMenuItem[] = [
    {
      id: 'search',
      label: t('chat.menu.search'),
      icon: 'search-outline',
      onPress: () => setSearchOpen(true),
    },
    {
      id: 'clear',
      label: t('chat.menu.clear'),
      icon: 'trash-outline',
      onPress: () => chatApi.clearChat(route.params.chatId),
    },
    ...(chat.isGochaAi
      ? []
      : [
          chat.pinned
            ? {
                id: 'unpin',
                label: t('chats.action.unpin'),
                icon: 'pin-outline',
                onPress: () => chatApi.unpinChat(chat.id),
              }
            : {
                id: 'pin',
                label: t('chats.action.pin'),
                icon: 'pin-outline',
                onPress: () => chatApi.pinChat(chat.id),
              },
        ]),
    chat.muted
      ? {
          id: 'unmute',
          label: t('chat.menu.unmute'),
          icon: 'volume-high-outline',
          onPress: () => chatApi.unmuteChat(chat.id),
        }
      : {
          id: 'mute',
          label: t('chat.menu.mute'),
          icon: 'volume-mute-outline',
          onPress: () => setMutePickerOpen(true),
        },
    chat.isSecret
      ? {
          id: 'regular',
          label: t('chat.menu.regular'),
          icon: 'lock-open-outline',
          onPress: () => chatApi.toggleSecretChat(chat.id),
        }
      : {
          id: 'secret',
          label: t('chat.menu.secret'),
          icon: 'lock-closed-outline',
          onPress: () => chatApi.toggleSecretChat(chat.id),
        },
    chat.hidden
      ? {
          id: 'unhide',
          label: t('chats.action.unhide'),
          icon: 'eye-outline',
          onPress: () => chatApi.unhideChat(chat.id),
        }
      : {
          id: 'hide',
          label: t('chats.action.hide'),
          icon: 'eye-off-outline',
          onPress: () => chatApi.hideChat(chat.id),
        },
    {
      id: 'disappear',
      label: (() => {
        const effective = chatApi.getEffectiveDisappearingTimer(chat.id);
        if (effective) {
          return t('chat.menu.disappearing').replace('{value}', formatDurationLabelShort(effective, t));
        }
        return t('chat.menu.disappearing').replace(
          '{value}',
          disappearingSettingSummary(chat.disappearingOverride, chatApi.preferences.defaultDisappearingTimerSec, t),
        );
      })(),
      icon: 'timer-outline',
      onPress: () => setDisappearPickerOpen(true),
    },
    ...(serverChatId !== null
      ? [
          {
            id: 'report',
            label: t('report.dialogTitle'),
            icon: 'flag-outline',
            onPress: () =>
              setReportTarget({ conversationId: serverChatId, userId: chat.otherUserId }),
          },
        ]
      : []),
    {
      id: 'block',
      label: chat.blocked ? t('chats.action.unblock') : t('chats.action.block'),
      icon: 'ban-outline',
      onPress: () =>
        chat.blocked ? chatApi.unblockChat(chat.id) : chatApi.blockChat(chat.id),
    },
    ...(chat.isGochaAi
      ? []
      : [
          {
            id: 'delete',
            label: t('chat.menu.delete'),
            icon: 'trash-outline',
            destructive: true,
            onPress: () => {
              chatApi.deleteChat(chat.id);
              navigation.goBack();
            },
          },
        ]),
  ];

  const messageMenuItems: ActionSheetItem[] = messageMenu
    ? [
        ...(chat.isBroadcast
          ? []
          : [
              {
                id: 'reply',
                label: t('chat.msg.reply'),
                onPress: () => setReplyTo(messageMenu),
              },
            ]),
        {
          id: 'copy',
          label: t('chat.msg.copy'),
          onPress: () => {
            const text =
              messageMenu.text ??
              (messageMenu.stickerKey ? chatApi.stickerEmoji[messageMenu.stickerKey] : '');
            void copyText(text ?? '');
          },
        },
        messageMenu.starred
          ? {
              id: 'unstar',
              label: t('chat.msg.unstar'),
              onPress: () =>
                chatApi.unstarMessage(route.params.chatId, messageMenu.id),
            }
          : {
              id: 'star',
              label: t('chat.msg.star'),
              onPress: () =>
                chatApi.starMessage(route.params.chatId, messageMenu.id),
            },
        ...(!messageMenu.isOutgoing && Number.isFinite(Number(messageMenu.id))
          ? [
              {
                id: 'report-message',
                label: t('chat.msg.report'),
                destructive: true,
                onPress: () => setReportTarget({ messageId: Number(messageMenu.id) }),
              },
            ]
          : []),
        // In groups, block the person who sent this message.
        ...(chat.isGroup && !messageMenu.isOutgoing && messageMenu.senderUserId
          ? [
              {
                id: 'block-sender',
                label: t('chat.msg.blockSender').replace('{name}', messageMenu.senderName ?? t('chat.msg.sender')),
                destructive: true,
                onPress: () => {
                  const senderUserId = messageMenu.senderUserId as number;
                  chatApi.blockSender(chat.id, senderUserId).catch((err: unknown) => {
                    setReportNotice(formatApiError(err, t('chat.blockFailed')));
                  });
                },
              },
            ]
          : []),
        {
          id: 'delete-me',
          label: t('chat.msg.deleteMe'),
          onPress: () =>
            chatApi.deleteMessage(route.params.chatId, messageMenu.id),
        },
        {
          id: 'delete-all',
          label: t('chat.msg.deleteAll'),
          destructive: true,
          onPress: () =>
            chatApi.deleteMessage(route.params.chatId, messageMenu.id, true),
        },
      ]
    : [];

  // Ordering and booking (3-11): only the customer side of an open business chat.
  const commerceBusinessId =
    chat.businessRole === 'customer' && chat.business?.id && chat.business.acceptingMessages && !chat.blocked
      ? chat.business.id
      : null;

  return (
    <View style={[styles.root, { backgroundColor: theme.colors.background }]}>
      <View
        style={[
          styles.header,
          {
            minHeight: sizes.header + insets.top,
            backgroundColor: colors.surface,
            borderBottomColor: colors.border,
            paddingTop: insets.top,
            paddingStart: spacing.xs,
            paddingEnd: spacing.xs,
            gap: spacing.xs,
          },
          menuOpen
            ? { position: 'relative', zIndex: theme.overlayMenu.headerZIndex + 2 }
            : null,
        ]}>
        <IconButton icon={backIcon} accessibilityLabel={t('common.back')} onPress={() => navigation.goBack()} />
        <Pressable
          onPress={() => {
            if (chat.hasStatus && chat.otherUserId) {
              openStatusViewer(chat.otherUserId);
              return;
            }
            navigation.navigate('ChatInfo', { chatId: chat.id });
          }}
          accessibilityRole="button"
          accessibilityLabel={
            chat.hasStatus && chat.otherUserId
              ? t('chats.viewStatus').replace('{name}', chat.name)
              : t('chat.contactInfo')
          }>
          <StatusRing tone={statusRingTone(Boolean(chat.hasStatus), Boolean(chat.statusUnseen))} size={sizes.avatarMd}>
            <Avatar label={chat.avatarLabel} color={chat.avatarColor} size={sizes.avatarMd} />
          </StatusRing>
        </Pressable>
        <Pressable
          style={({ pressed }) => [
            styles.headerText,
            { minHeight: sizes.touch, paddingStart: spacing.xs, opacity: pressed ? 0.6 : 1 },
          ]}
          accessibilityRole="button"
          accessibilityLabel={`${chat.name}, ${chatSubtitle(chat, t)}`}
          onPress={() => navigation.navigate('ChatInfo', { chatId: chat.id })}>
          <Text
            numberOfLines={1}
            style={[theme.text.label, styles.headerLine, { color: colors.text, fontFamily: theme.typography.sans }]}>
            {chat.name}
          </Text>
          <Text
            numberOfLines={1}
            style={[theme.text.small, styles.headerLine, { color: colors.textSecondary, fontFamily: theme.typography.sans, fontWeight: '400' }]}>
            {chatSubtitle(chat, t)}
          </Text>
        </Pressable>
        <View style={styles.headerActions}>
          <ChatCallButtons chat={chat} />
          <IconButton
            icon="search-outline"
            variant={searchOpen ? 'selected' : 'ghost'}
            accessibilityLabel={t('chat.menu.search')}
            onPress={() => setSearchOpen((value) => !value)}
          />
          <HeaderOverflowMenu
            open={menuOpen}
            menuTop={headerMenuTop}
            items={chatMenuItems}
            onPress={() => setMenuOpen((value) => !value)}
            onClose={() => setMenuOpen(false)}
            accessibilityLabel={t('chat.options')}
            icon="ellipsis-vertical"
            size={sizes.touch}
          />
        </View>
      </View>

      <GroupCallBanner chat={chat} />

      {jumpMissing ? (
        <Banner tone="info" message={t('chat.jumpMissing')} onDismiss={() => setJumpMissing(false)} dismissLabel={t('common.close')} />
      ) : null}

      {searchOpen ? (
        <View
          style={[
            styles.searchBar,
            {
              gap: spacing.sm,
              paddingHorizontal: spacing.md,
              paddingVertical: spacing.sm,
              backgroundColor: colors.surface,
              borderBottomColor: colors.border,
            },
          ]}>
          <View
            style={[
              styles.searchField,
              {
                minHeight: sizes.controlSm,
                gap: spacing.sm,
                paddingHorizontal: spacing.md,
                backgroundColor: colors.surfaceAlt,
                borderRadius: theme.radii.control,
              },
            ]}>
            <Ionicons name="search" size={sizes.icon - 4} color={colors.textSecondary} />
            <TextInput
              value={searchQuery}
              onChangeText={setSearchQuery}
              placeholder={t('chat.searchPlaceholder')}
              placeholderTextColor={colors.textSecondary}
              selectionColor={colors.primaryText}
              accessibilityLabel={t('chat.searchPlaceholder')}
              style={[
                theme.text.body,
                styles.searchInput,
                { color: colors.text, fontFamily: theme.typography.sans },
                webNoOutline,
              ]}
            />
          </View>
          <Button
            label={t('common.cancel')}
            variant="ghost"
            size="small"
            onPress={() => setSearchOpen(false)}
          />
        </View>
      ) : null}

      <FlatList
        ref={listRef}
        data={visibleMessages}
        keyExtractor={(item) => item.id}
        contentContainerStyle={{ paddingHorizontal: spacing.md, paddingTop: spacing.sm, paddingBottom: spacing.lg }}
        style={{ flex: 1, backgroundColor: colors.background, direction: 'ltr' } as object}
        // Web: start/end inside the list resolve LTR too, as on native (DirectionScope.web.tsx).
        {...({ dir: 'ltr' } as object)}
        onLayout={(event) => {
          listViewportHeight.current = event.nativeEvent.layout.height;
          if (!searchOpen && !isHoldingPosition()) {
            scrollToNewest();
          }
          tryJump();
        }}
        // The user scrolls the list: it follows the newest message again afterwards.
        onScrollBeginDrag={() => jumpHoldRef.current.release()}
        onContentSizeChange={(_width, height) => {
          listContentHeight.current = height;
          const settle = jumpSettleRef.current;
          if (settle && settle.until > Date.now() && settle.index < visibleMessagesRef.current.length) {
            // Rows above the target were measured late: keep it in view.
            listRef.current?.scrollToIndex({ index: settle.index, viewPosition: 0.4, animated: false });
          } else if (!searchOpen && !isHoldingPosition()) {
            scrollToNewest();
          }
          tryJump();
        }}
        onScrollToIndexFailed={(info) => {
          // The row is outside what the list has measured: go near it, then try again.
          listRef.current?.scrollToOffset({ offset: info.averageItemLength * info.index, animated: false });
          if (jumpRetriesRef.current < 5) {
            jumpRetriesRef.current += 1;
            setTimeout(() => {
              if (info.index < visibleMessagesRef.current.length) {
                listRef.current?.scrollToIndex({ index: info.index, viewPosition: 0.4, animated: false });
              }
            }, 80);
          }
        }}
        ListFooterComponent={
          showTypingIndicator ? <TypingIndicator label={typingLabel} /> : undefined
        }
        renderItem={({ item, index }) => {
          const replySource = item.replyToId
            ? messages.find((message) => message.id === item.replyToId)
            : null;
          const previous = index > 0 ? visibleMessages[index - 1] : undefined;
          const showDay =
            item.sentAtMs !== undefined &&
            (previous?.sentAtMs === undefined || dayKey(previous.sentAtMs) !== dayKey(item.sentAtMs));
          // Consecutive messages from the same person in a group show the name once.
          const sameSender =
            previous !== undefined &&
            !showDay &&
            previous.isOutgoing === item.isOutgoing &&
            previous.senderUserId === item.senderUserId &&
            previous.type !== 'call';
          return (
            <>
              {showDay && item.sentAtMs !== undefined ? (
                <DateSeparator label={daySeparatorLabel(item.sentAtMs, t)} />
              ) : null}
              <View
                accessibilityLabel={
                  highlightId === item.id
                    ? t(highlightSource === 'findIt' ? 'chat.jumpedToFindIt' : 'chat.jumpedTo')
                    : undefined
                }
                style={
                  highlightId === item.id
                    ? { backgroundColor: colors.primarySoft, borderRadius: theme.radii.card }
                    : undefined
                }>
              <MessageBubble
                message={item}
                chatId={chatId}
                replyPreview={replySource?.text ?? replySource?.stickerKey}
                replySender={
                  replySource
                    ? replySource.isOutgoing
                      ? t('chat.you')
                      : replySource.senderName ?? chat.name
                    : undefined
                }
                showSender={Boolean(chat?.isGroup) && !sameSender}
                grouped={sameSender}
                onAct={(request) =>
                  chatApi
                    .actOnMessage(chatId, item.id, request.action, request.choice, request.selected)
                    .catch(() => undefined)
                }
                onRetry={() => chatApi.retryMessage(chatId, item.id)}
                onMediaError={(mediaUrl) => chatApi.refreshExpiredMedia(chatId, mediaUrl)}
                onLongPress={() => setMessageMenu(item)}
                onCallBack={canCallBack ? (kind) => calls.start(Number(chat.id), kind, chat.name) : undefined}
              />
              {chat.isGochaAi && item.foundMessages && item.foundMessages.length > 0 ? (
                // 4-08 Find it: the messages the answer points to; each opens its chat at the message.
                <FoundMessageCards
                  messages={item.foundMessages}
                  onOpen={(found) => {
                    chatApi.openChat(String(found.conversationId));
                    navigation.push('ChatDetail', { ...foundMessageRoute(found), jumpSource: 'findIt' });
                  }}
                />
              ) : null}
              {chat.isGochaAi && item.aiDrafts && item.aiDrafts.length > 0 ? (
                // 4-09 AI ordering: drafts to review. Nothing is sent or paid until the person taps.
                <AiDraftCards
                  chatId={chatId}
                  drafts={item.aiDrafts}
                  onOpenChat={(target) => {
                    chatApi.openChat(target);
                    navigation.push('ChatDetail', { chatId: target });
                  }}
                />
              ) : null}
              </View>
            </>
          );
        }}
      />

      {chat.isGochaAi ? (
        <ScrollView
          horizontal
          showsHorizontalScrollIndicator={false}
          style={[styles.suggestionScroll, { backgroundColor: colors.background }]}
          contentContainerStyle={[
            styles.suggestionRow,
            { gap: spacing.sm, paddingHorizontal: spacing.md, paddingVertical: spacing.sm },
          ]}>
          {GOCHA_AI_SUGGESTIONS.map((suggestion) => (
            <Chip key={suggestion} label={suggestion} onPress={() => handleSend(suggestion)} />
          ))}
        </ScrollView>
      ) : null}

      {chat.businessRole === 'customer' && chat.business && !chat.business.acceptingMessages && !chat.blocked ? (
        <View
          accessibilityRole="text"
          style={[
            styles.blockedBar,
            {
              gap: spacing.md,
              paddingHorizontal: spacing.lg,
              paddingTop: spacing.md,
              backgroundColor: colors.surface,
              borderTopColor: colors.border,
              paddingBottom: insets.bottom + spacing.md,
            },
          ]}>
          <Text style={[theme.text.caption, { color: colors.textSecondary, fontFamily: theme.typography.sans, flex: 1 }]}>
            {t('business.chat.closed').replace('{name}', chat.business.name)}
          </Text>
        </View>
      ) : chat.blocked && chat.otherUserId ? (
        <View
          style={[
            styles.blockedBar,
            {
              gap: spacing.md,
              paddingHorizontal: spacing.lg,
              paddingTop: spacing.md,
              backgroundColor: colors.surface,
              borderTopColor: colors.border,
              paddingBottom: insets.bottom + spacing.md,
            },
          ]}>
          <Text style={[theme.text.caption, { color: colors.textSecondary, fontFamily: theme.typography.sans, flex: 1 }]}>
            {t('chat.blockedNotice')}
          </Text>
          <Button
            label={t('chats.action.unblock')}
            variant="secondary"
            size="small"
            onPress={() => chatApi.unblockChat(chat.id)}
          />
        </View>
      ) : (
      <>
      <SuggestedRepliesRow
        suggestions={suggested.suggestions}
        onSend={(text) => {
          // The same path as typed text; the server is told nothing else.
          suggested.hide();
          handleSend(text);
        }}
        onEdit={(text) => {
          suggested.hide();
          setDraft((current) => (current.trim() ? `${current.trimEnd()} ${text}` : text));
        }}
        onDismiss={suggested.dismiss}
      />
      <ChatComposer
        value={draft}
        onChangeText={setDraft}
        onSend={handleSend}
        onTypingActivity={(active) => {
          if (!chat.isBroadcast) {
            chatApi.signalComposerTyping(chatId, active);
          }
        }}
        onDraftBlur={() => chatApi.setChatDraft(chatId, draftRef.current)}
        onSendEmoji={(emoji) => chatApi.sendEmojiMessage(chatId, emoji)}
        onSendSticker={(key) => chatApi.sendStickerMessage(chatId, key)}
        onSendVoice={(voice) => chatApi.sendVoiceMessage(chatId, voice)}
        onOpenGroupPosts={chat.isGroup ? () => setPostMenuOpen(true) : undefined}
        onOpenCommerce={commerceBusinessId !== null ? () => setCommerceMenuOpen(true) : undefined}
        replyLabel={replyTo?.text ?? replyTo?.stickerKey}
        replySender={replyTo ? (replyTo.isOutgoing ? t('chat.you') : replyTo.senderName ?? chat.name) : undefined}
        onCancelReply={() => setReplyTo(null)}
      />
      </>
      )}

      <ActionSheet
        visible={postMenuOpen}
        title={t('chat.post.title')}
        items={[
          { id: 'offer', label: t('chat.post.offer'), icon: 'gift-outline', onPress: () => setPostKind('offer') },
          { id: 'poll', label: t('chat.post.poll'), icon: 'stats-chart-outline', onPress: () => setPostKind('poll') },
          { id: 'rsvp', label: t('chat.post.rsvp'), icon: 'calendar-outline', onPress: () => setPostKind('rsvp') },
          { id: 'ride', label: t('chat.post.ride'), icon: 'car-outline', onPress: () => setPostKind('ride') },
        ]}
        onClose={() => setPostMenuOpen(false)}
      />

      {commerceBusinessId !== null ? (
        <>
          <ActionSheet
            visible={commerceMenuOpen}
            title={t('commerce.entry.title')}
            items={[
              { id: 'order', label: t('commerce.entry.order'), icon: 'bag-handle-outline', onPress: () => setCommerceSheet('order') },
              { id: 'book', label: t('commerce.entry.book'), icon: 'calendar-outline', onPress: () => setCommerceSheet('book') },
            ]}
            onClose={() => setCommerceMenuOpen(false)}
          />
          <OrderSheet
            visible={commerceSheet === 'order'}
            onClose={() => setCommerceSheet(null)}
            businessId={commerceBusinessId}
            businessName={chat.business?.name ?? chat.name}
            resolveConversation={async () => Number(chatId)}
            onPlaced={() => {
              setCommerceSheet(null);
              void chatApi.refreshChatNow(chatId);
            }}
          />
          <ReservationSheet
            visible={commerceSheet === 'book'}
            onClose={() => setCommerceSheet(null)}
            businessId={commerceBusinessId}
            businessName={chat.business?.name ?? chat.name}
            resolveConversation={async () => Number(chatId)}
            onPlaced={() => {
              setCommerceSheet(null);
              void chatApi.refreshChatNow(chatId);
            }}
          />
        </>
      ) : null}

      <GroupPostComposer
        kind={postKind}
        onClose={() => setPostKind(null)}
        onSubmit={async (draft) => {
          const image = draft.image
            ? {
                file: await toUploadFile(draft.image),
                filename: draft.image.fileName,
              }
            : undefined;
          await chatApi.sendGroupPost(chatId, {
            type: draft.type,
            title: draft.title,
            description: draft.description,
            location: draft.location,
            question: draft.question,
            kind: draft.kind,
            options: draft.options,
            when: draft.when,
            where: draft.where,
            origin: draft.origin,
            destination: draft.destination,
            date: draft.date,
            time: draft.time,
            seats: draft.seats,
            image,
          });
        }}
      />

      <ActionSheet
        visible={messageMenu !== null}
        title={t('chat.msg.title')}
        items={messageMenuItems}
        onClose={() => setMessageMenu(null)}
      />

      <ActionSheet
        visible={reportTarget !== null}
        title={t('chat.reportTitle')}
        items={reportReasonItems}
        onClose={() => setReportTarget(null)}
      />

      <ConfirmDialog
        visible={reportNotice !== null}
        title={t('report.dialogTitle')}
        message={
          chat.otherUserId && !chat.blocked
            ? `${reportNotice ?? ''} ${t('chat.reportCanBlock')}`
            : (reportNotice ?? '')
        }
        confirmLabel={chat.otherUserId && !chat.blocked ? t('report.block') : t('chat.ok')}
        destructive={Boolean(chat.otherUserId && !chat.blocked)}
        onConfirm={() => {
          if (chat.otherUserId && !chat.blocked) {
            chatApi.blockChat(chat.id);
          }
          setReportNotice(null);
        }}
        onCancel={() => setReportNotice(null)}
      />

      <DurationPickerSheet
        visible={mutePickerOpen}
        title={t('chat.menu.mute')}
        showOff={false}
        onClose={() => setMutePickerOpen(false)}
        onSelect={(seconds) => {
          if (typeof seconds === 'number') {
            chatApi.muteChat(chat.id, seconds);
          }
        }}
      />

      <DurationPickerSheet
        visible={disappearPickerOpen}
        title={t('settings.disappearing')}
        showInherit
        inheritLabel={disappearingSettingSummary(
          undefined,
          chatApi.preferences.defaultDisappearingTimerSec,
          t,
        )}
        showOff
        offLabel={t('chat.disappearingOff')}
        onClose={() => setDisappearPickerOpen(false)}
        onSelect={(selection) => chatApi.setDisappearingTimer(chat.id, selection)}
      />
    </View>
  );
}

// The rounded fill marks the field; no browser focus ring on web.
const webNoOutline =
  Platform.OS === 'web' ? ({ outlineStyle: 'none' } as unknown as TextStyle) : null;

const styles = StyleSheet.create({
  blockedBar: {
    flexDirection: 'row',
    alignItems: 'center',
    borderTopWidth: StyleSheet.hairlineWidth,
  },
  root: { flex: 1, width: '100%', maxWidth: '100%', overflow: 'hidden' },
  header: {
    flexDirection: 'row',
    alignItems: 'center',
    borderBottomWidth: StyleSheet.hairlineWidth,
  },
  headerText: { flex: 1, minWidth: 0, justifyContent: 'center', alignItems: 'flex-start' },
  headerLine: { maxWidth: '100%' },
  headerActions: { flexDirection: 'row', alignItems: 'center' },
  searchBar: {
    flexDirection: 'row',
    alignItems: 'center',
    borderBottomWidth: StyleSheet.hairlineWidth,
  },
  searchField: {
    flex: 1,
    flexDirection: 'row',
    alignItems: 'center',
  },
  searchInput: {
    flex: 1,
    minWidth: 0,
    paddingVertical: 0,
  },
  datePillWrap: { alignItems: 'center' },
  suggestionScroll: {
    flexGrow: 0,
    flexShrink: 0,
  },
  suggestionRow: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  openState: {
    flex: 1,
    alignItems: 'center',
    justifyContent: 'center',
  },
});
