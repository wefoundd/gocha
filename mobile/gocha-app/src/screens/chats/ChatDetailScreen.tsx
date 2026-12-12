import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import {
  AppState,
  FlatList,
  Keyboard,
  Platform,
  Pressable,
  ScrollView,
  Text,
  TextInput,
  View,
  StyleSheet,
} from 'react-native';
import { useNavigation, useRoute } from '@react-navigation/native';
import type { RouteProp } from '@react-navigation/native';
import type { BottomTabNavigationProp } from '@react-navigation/bottom-tabs';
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
  type ComposerSendPayload,
  MessageBubble,
  TypingIndicator,
} from '../../components/chat';
import { GroupPostComposer, type GroupPostKind } from '../../components/chat/GroupPostComposer';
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
import { useLanguage } from '../../i18n/LanguageContext';
import { ORDER_ASSISTANT_SUGGESTIONS } from '../../chat/orderAssistant';
import type { ChatMessage } from '../../chat/types';
import { copyText } from '../../utils/copyText';
import { formatLongDate } from '../../utils/formatDateTime';
import { useKeyboardInset } from '../../components/ui/useKeyboardInset';
import { isNearBottom, isOwnNewMessage, shouldAutoScroll } from '../../chat/chatAutoScroll';
import { useGochaTheme } from '../../theme';
import type { ChatsStackParamList, RootTabParamList } from '../../navigation/types';

const MESSAGE_POLL_MS = 4_000;
const TYPING_POLL_MS = 2_000;
/** Safety net while the realtime socket is live. */
const LIVE_MESSAGE_POLL_MS = 45_000;

export function ChatDetailScreen() {
  const navigation = useNavigation();
  const tabNavigation =
    navigation.getParent<BottomTabNavigationProp<RootTabParamList>>();
  const route = useRoute<RouteProp<ChatsStackParamList, 'ChatDetail'>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const insets = useSafeAreaInsets();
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
  // Measured heights of the message list's content and viewport.
  const listContentHeight = useRef(0);
  const listViewportHeight = useRef(0);
  /**
   * Device test fixes: follow the newest message only while the reader is at
   * the bottom (updated from their own drags, never from programmatic
   * scrolls) or right after they send. `chat/chatAutoScroll.ts`.
   */
  const nearBottomRef = useRef(true);
  const programmaticScrollAtRef = useRef(0);
  const userScrollingRef = useRef(false);
  const ownMessagePendingRef = useRef(false);
  const lastMessageIdRef = useRef<string | null>(null);
  /**
   * Shows the newest message. Native (Fabric) reports the new content height
   * before the scroll view has it and clamps a scroll past the old end, so a
   * cold start could stay at the oldest message: scroll again once the frame
   * is mounted.
   */
  const scrollToNewest = useCallback((animated = false) => {
    const go = () => {
      if (listViewportHeight.current > 0 && listContentHeight.current > 0) {
        const offset = Math.max(0, listContentHeight.current - listViewportHeight.current);
        listRef.current?.scrollToOffset({ offset, animated });
      } else {
        listRef.current?.scrollToEnd({ animated });
      }
    };
    go();
    requestAnimationFrame(go);
    nearBottomRef.current = true;
    programmaticScrollAtRef.current = Date.now();
  }, []);
  const followNewest = useCallback(
    (searching: boolean, animated = false) => {
      const ownMessageSent = ownMessagePendingRef.current;
      if (shouldAutoScroll({ wasNearBottom: nearBottomRef.current, ownMessageSent, searching })) {
        ownMessagePendingRef.current = false;
        scrollToNewest(animated);
      }
    },
    [scrollToNewest],
  );
  const keyboardInset = useKeyboardInset();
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
  const [openFailed, setOpenFailed] = useState(false);
  const [reportTarget, setReportTarget] = useState<
    { messageId?: number; conversationId?: number; userId?: number } | null
  >(null);
  const [reportNotice, setReportNotice] = useState<string | null>(null);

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
    void chatApi.ensureMessagesLoaded(chatId);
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
    if (showTypingIndicator && !searchOpen) {
      followNewest(false, true);
    }
  }, [followNewest, searchOpen, showTypingIndicator]);

  // A message this person just sent always comes into view.
  const lastMessage = messages[messages.length - 1];
  useEffect(() => {
    const last = lastMessage ? { id: lastMessage.id, isOutgoing: lastMessage.isOutgoing } : undefined;
    if (lastMessageIdRef.current !== null && isOwnNewMessage(lastMessageIdRef.current, last)) {
      ownMessagePendingRef.current = true;
      followNewest(searchOpen);
    }
    lastMessageIdRef.current = last?.id ?? null;
    // Only a change of the newest message matters here.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [lastMessage]);

  // Opening a chat starts at the newest message.
  useEffect(() => {
    nearBottomRef.current = true;
    lastMessageIdRef.current = null;
  }, [chatId]);

  // Coming back from another app (the "Open with" chooser, camera, file
  // picker) must not pop the keyboard back over the chat: drop the focus
  // when the app leaves the foreground.
  useEffect(() => {
    const subscription = AppState.addEventListener('change', (state) => {
      if (state !== 'active') {
        Keyboard.dismiss();
      }
    });
    return () => subscription.remove();
  }, []);

  if (!chat) {
    return (
      <View style={[styles.root, { backgroundColor: theme.colors.background }]}>
        <View
          style={[
            styles.header,
            {
              backgroundColor: theme.colors.card,
              borderBottomColor: theme.colors.border,
              paddingTop: insets.top + 6,
            },
          ]}>
          <Pressable onPress={() => navigation.goBack()} hitSlop={12}>
            <Ionicons name="chevron-back" size={26} color={theme.colors.primary} />
          </Pressable>
          <Text
            style={{
              color: theme.colors.cardForeground,
              fontFamily: theme.typography.sans,
              fontSize: 17,
              fontWeight: '600',
            }}>
            {openFailed ? 'Conversation' : 'Opening…'}
          </Text>
        </View>
        <View style={styles.openState}>
          {openFailed ? (
            <Text
              style={{
                color: theme.colors.mutedForeground,
                fontFamily: theme.typography.sans,
                textAlign: 'center',
              }}>
              Couldn't open this conversation.
            </Text>
          ) : (
            <UniversalLoader size={0.3} />
          )}
        </View>
      </View>
    );
  }

  // Only chats that exist on the server can be reported (not the local order assistant).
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
      setReportNotice(formatApiError(err, 'Could not send your report. Please try again.'));
    }
  }

  const reportReasonItems: ActionSheetItem[] = (
    [
      ['spam', 'Spam'],
      ['harassment', 'Harassment or bullying'],
      ['hate', 'Hate speech'],
      ['sexual', 'Sexual content'],
      ['violence', 'Violence or threats'],
      ['scam', 'Scam or fraud'],
      ['other', 'Something else'],
    ] as const
  ).map(([reason, label]) => ({
    id: `report-${reason}`,
    label,
    onPress: () => void submitReport(reason),
  }));

  const visibleMessages = searchOpen && searchQuery.trim()
    ? messages.filter((message) =>
        (message.text ?? '').toLowerCase().includes(searchQuery.trim().toLowerCase()),
      )
    : messages;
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
    chatApi.sendTextMessage(chatId, message, replyTo?.id);
    chatApi.clearChatDraft(chatId);
    setDraft('');
    setReplyTo(null);
  }

  const headerMenuTop = insets.top + 56;

  const chatMenuItems: DropdownMenuItem[] = [
    {
      id: 'search',
      label: 'Search in chat',
      icon: 'search-outline',
      onPress: () => setSearchOpen(true),
    },
    {
      id: 'clear',
      label: 'Clear chat',
      icon: 'trash-outline',
      onPress: () => chatApi.clearChat(route.params.chatId),
    },
    ...(chat.isOrderAssistant
      ? []
      : [
          chat.pinned
            ? {
                id: 'unpin',
                label: 'Unpin',
                icon: 'pin-outline',
                onPress: () => chatApi.unpinChat(chat.id),
              }
            : {
                id: 'pin',
                label: 'Pin',
                icon: 'pin-outline',
                onPress: () => chatApi.pinChat(chat.id),
              },
        ]),
    chat.muted
      ? {
          id: 'unmute',
          label: 'Unmute',
          icon: 'volume-high-outline',
          onPress: () => chatApi.unmuteChat(chat.id),
        }
      : {
          id: 'mute',
          label: 'Mute notifications',
          icon: 'volume-mute-outline',
          onPress: () => setMutePickerOpen(true),
        },
    chat.isSecret
      ? {
          id: 'regular',
          label: 'Switch to regular chat',
          icon: 'lock-open-outline',
          onPress: () => chatApi.toggleSecretChat(chat.id),
        }
      : {
          id: 'secret',
          label: 'Start secret chat',
          icon: 'lock-closed-outline',
          onPress: () => chatApi.toggleSecretChat(chat.id),
        },
    chat.hidden
      ? {
          id: 'unhide',
          label: 'Unhide chat',
          icon: 'eye-outline',
          onPress: () => chatApi.unhideChat(chat.id),
        }
      : {
          id: 'hide',
          label: 'Hide chat',
          icon: 'eye-off-outline',
          onPress: () => chatApi.hideChat(chat.id),
        },
    {
      id: 'disappear',
      label: (() => {
        const effective = chatApi.getEffectiveDisappearingTimer(chat.id);
        if (effective) {
          return `Disappearing: ${formatDurationLabelShort(effective)}`;
        }
        return `Disappearing: ${disappearingSettingSummary(chat.disappearingOverride, chatApi.preferences.defaultDisappearingTimerSec)}`;
      })(),
      icon: 'timer-outline',
      onPress: () => setDisappearPickerOpen(true),
    },
    ...(serverChatId !== null
      ? [
          {
            id: 'report',
            label: 'Report',
            icon: 'flag-outline',
            onPress: () =>
              setReportTarget({ conversationId: serverChatId, userId: chat.otherUserId }),
          },
        ]
      : []),
    {
      id: 'block',
      label: chat.blocked ? 'Unblock' : 'Block',
      icon: 'ban-outline',
      onPress: () =>
        chat.blocked ? chatApi.unblockChat(chat.id) : chatApi.blockChat(chat.id),
    },
    ...(chat.isOrderAssistant
      ? []
      : [
          {
            id: 'delete',
            label: 'Delete chat',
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
                label: 'Reply',
                onPress: () => setReplyTo(messageMenu),
              },
            ]),
        {
          id: 'copy',
          label: 'Copy',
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
              label: 'Unstar',
              onPress: () =>
                chatApi.unstarMessage(route.params.chatId, messageMenu.id),
            }
          : {
              id: 'star',
              label: 'Star',
              onPress: () =>
                chatApi.starMessage(route.params.chatId, messageMenu.id),
            },
        ...(!messageMenu.isOutgoing && Number.isFinite(Number(messageMenu.id))
          ? [
              {
                id: 'report-message',
                label: 'Report message',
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
                label: `Block ${messageMenu.senderName ?? 'sender'}`,
                destructive: true,
                onPress: () => {
                  const senderUserId = messageMenu.senderUserId as number;
                  chatApi.blockSender(chat.id, senderUserId).catch((err: unknown) => {
                    setReportNotice(formatApiError(err, 'Could not block this person.'));
                  });
                },
              },
            ]
          : []),
        {
          id: 'delete-me',
          label: 'Delete for me',
          onPress: () =>
            chatApi.deleteMessage(route.params.chatId, messageMenu.id),
        },
        {
          id: 'delete-all',
          label: 'Delete for everyone',
          destructive: true,
          onPress: () =>
            chatApi.deleteMessage(route.params.chatId, messageMenu.id, true),
        },
      ]
    : [];

  return (
    <View
      style={[
        styles.root,
        // The composer already pads the bottom inset; lift the rest above the keyboard.
        { backgroundColor: theme.colors.background, paddingBottom: Math.max(0, keyboardInset - insets.bottom) },
      ]}>
      <View
        style={[
          styles.header,
          {
            backgroundColor: theme.colors.card,
            borderBottomColor: theme.colors.border,
            paddingTop: insets.top + 6,
          },
          menuOpen
            ? { position: 'relative', zIndex: theme.overlayMenu.headerZIndex + 2 }
            : null,
        ]}>
        <Pressable onPress={() => navigation.goBack()} hitSlop={12}>
          <Ionicons name="chevron-back" size={26} color={theme.colors.primary} />
        </Pressable>
        <Pressable
          onPress={() => {
            if (chat.hasStatus && chat.otherUserId) {
              openStatusViewer(chat.otherUserId);
              return;
            }
            navigation.navigate('ChatInfo', { chatId: chat.id });
          }}
          accessibilityRole="button">
          <StatusRing tone={statusRingTone(Boolean(chat.hasStatus), Boolean(chat.statusUnseen))} size={40}>
            <Avatar label={chat.avatarLabel} color={chat.avatarColor} size={40} />
          </StatusRing>
        </Pressable>
        <Pressable
          style={styles.headerText}
          onPress={() => navigation.navigate('ChatInfo', { chatId: chat.id })}>
          <Text
            style={{
              color: theme.colors.cardForeground,
              fontFamily: theme.typography.sans,
              fontSize: 17,
              fontWeight: '600',
            }}>
            {chat.name}
          </Text>
          <Text
            style={{
              color: theme.colors.mutedForeground,
              fontFamily: theme.typography.sans,
              fontSize: 12,
            }}>
            {chat.isBroadcast
              ? `${chat.groupCount ?? chat.members?.length ?? 0} recipients`
              : chat.isGroup
              ? `${chat.groupCount ?? 0} members`
              : chat.isSecret
                ? 'Secret chat'
                : chat.isOrderAssistant
                  ? 'AI assistant'
                  : 'Tap for contact info'}
          </Text>
        </Pressable>
        <View style={styles.headerActions}>
          <ChatCallButtons chat={chat} />
          <Pressable onPress={() => setSearchOpen((value) => !value)} hitSlop={8}>
            <Ionicons name="search" size={22} color={theme.colors.primary} />
          </Pressable>
          <HeaderOverflowMenu
            open={menuOpen}
            menuTop={headerMenuTop}
            items={chatMenuItems}
            onPress={() => setMenuOpen((value) => !value)}
            onClose={() => setMenuOpen(false)}
            accessibilityLabel="Chat options"
            strokeColor={theme.colors.primary}
          />
        </View>
      </View>

      <GroupCallBanner chat={chat} />

      {searchOpen ? (
        <View style={[styles.searchBar, { backgroundColor: theme.colors.muted }]}>
          <TextInput
            value={searchQuery}
            onChangeText={setSearchQuery}
            placeholder="Search messages"
            placeholderTextColor={theme.colors.mutedForeground}
            style={{
              flex: 1,
              color: theme.colors.cardForeground,
              fontFamily: theme.typography.sans,
            }}
          />
          <Pressable onPress={() => setSearchOpen(false)}>
            <Ionicons name="close" size={20} color={theme.colors.mutedForeground} />
          </Pressable>
        </View>
      ) : null}

      <FlatList
        ref={listRef}
        data={visibleMessages}
        keyExtractor={(item) => item.id}
        contentContainerStyle={styles.messages}
        style={{ flex: 1, backgroundColor: theme.colors.card, direction: 'ltr' } as object}
        onLayout={(event) => {
          listViewportHeight.current = event.nativeEvent.layout.height;
          followNewest(searchOpen);
        }}
        onContentSizeChange={(_width, height) => {
          listContentHeight.current = height;
          followNewest(searchOpen);
        }}
        onScrollBeginDrag={() => {
          userScrollingRef.current = true;
        }}
        onMomentumScrollBegin={() => {
          userScrollingRef.current = true;
        }}
        onScroll={(event) => {
          // Native: only the reader's own drags count (a programmatic scroll can
          // report a clamped offset). Web has no drag events for the wheel:
          // there, any scroll not just caused by `scrollToNewest` counts.
          const readerScrolled =
            userScrollingRef.current ||
            (Platform.OS === 'web' && Date.now() - programmaticScrollAtRef.current > 400);
          if (!readerScrolled) return;
          const { contentOffset, contentSize, layoutMeasurement } = event.nativeEvent;
          nearBottomRef.current = isNearBottom(contentSize.height, layoutMeasurement.height, contentOffset.y);
        }}
        onScrollEndDrag={(event) => {
          userScrollingRef.current = false;
          const { contentOffset, contentSize, layoutMeasurement } = event.nativeEvent;
          nearBottomRef.current = isNearBottom(contentSize.height, layoutMeasurement.height, contentOffset.y);
        }}
        onMomentumScrollEnd={(event) => {
          userScrollingRef.current = false;
          const { contentOffset, contentSize, layoutMeasurement } = event.nativeEvent;
          nearBottomRef.current = isNearBottom(contentSize.height, layoutMeasurement.height, contentOffset.y);
        }}
        scrollEventThrottle={100}
        ListFooterComponent={
          showTypingIndicator ? <TypingIndicator label={typingLabel} /> : null
        }
        renderItem={({ item }) => {
          const replySource = item.replyToId
            ? messages.find((message) => message.id === item.replyToId)
            : null;
          return (
            <MessageBubble
              message={item}
              replyPreview={replySource?.text ?? replySource?.stickerKey}
              showSender={Boolean(chat?.isGroup)}
              onAct={(action, choice) => {
                void chatApi.actOnMessage(chatId, item.id, action, choice).catch(() => undefined);
              }}
              onRetry={() => chatApi.retryMessage(chatId, item.id)}
              onMediaError={(mediaUrl) => chatApi.refreshExpiredMedia(chatId, mediaUrl)}
              onLongPress={() => setMessageMenu(item)}
              onCallBack={canCallBack ? (kind) => calls.start(Number(chat.id), kind, chat.name) : undefined}
            />
          );
        }}
        ListHeaderComponent={
          <View style={styles.datePillWrap}>
            <View
              style={[
                styles.datePill,
                {
                  backgroundColor: theme.colors.muted,
                  borderRadius: theme.radii.pill,
                },
              ]}>
              <Text
                style={{
                  color: theme.colors.mutedForeground,
                  fontFamily: theme.typography.sans,
                  fontSize: 12,
                }}>
                {formatLongDate(new Date())}
              </Text>
            </View>
          </View>
        }
      />

      {chat.isOrderAssistant ? (
        <ScrollView
          horizontal
          showsHorizontalScrollIndicator={false}
          style={styles.suggestionScroll}
          contentContainerStyle={styles.suggestionRow}>
          {ORDER_ASSISTANT_SUGGESTIONS.map((suggestion) => (
            <Pressable
              key={suggestion}
              onPress={() => handleSend(suggestion)}
              style={[
                styles.suggestionChip,
                {
                  borderColor: theme.colors.border,
                  backgroundColor: theme.colors.muted,
                  borderRadius: theme.radii.pill,
                },
              ]}>
              <Text
                style={{
                  color: theme.colors.cardForeground,
                  fontFamily: theme.typography.sans,
                  fontSize: 13,
                }}>
                {suggestion}
              </Text>
            </Pressable>
          ))}
        </ScrollView>
      ) : null}

      {chat.blocked && chat.otherUserId ? (
        <View
          style={[
            styles.blockedBar,
            {
              backgroundColor: theme.colors.card,
              borderTopColor: theme.colors.border,
              paddingBottom: insets.bottom + 12,
            },
          ]}>
          <Text style={{ color: theme.colors.mutedForeground, fontFamily: theme.typography.sans, flex: 1 }}>
            You blocked this contact. Unblock to send messages.
          </Text>
          <Pressable onPress={() => chatApi.unblockChat(chat.id)} accessibilityRole="button" hitSlop={8}>
            <Text style={{ color: theme.colors.primary, fontFamily: theme.typography.sans, fontWeight: '600' }}>
              Unblock
            </Text>
          </Pressable>
        </View>
      ) : (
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
        replyLabel={replyTo?.text ?? replyTo?.stickerKey}
        onCancelReply={() => setReplyTo(null)}
      />
      )}

      <ActionSheet
        visible={postMenuOpen}
        title="Post"
        items={[
          { id: 'offer', label: 'Offer item', onPress: () => setPostKind('offer') },
          { id: 'poll', label: 'Poll', onPress: () => setPostKind('poll') },
          { id: 'rsvp', label: 'RSVP', onPress: () => setPostKind('rsvp') },
        ]}
        onClose={() => setPostMenuOpen(false)}
      />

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
            image,
          });
        }}
      />

      <ActionSheet
        visible={messageMenu !== null}
        title="Message"
        items={messageMenuItems}
        onClose={() => setMessageMenu(null)}
      />

      <ActionSheet
        visible={reportTarget !== null}
        title="Why are you reporting this?"
        items={reportReasonItems}
        onClose={() => setReportTarget(null)}
      />

      <ConfirmDialog
        visible={reportNotice !== null}
        title="Report"
        message={
          chat.otherUserId && !chat.blocked
            ? `${reportNotice ?? ''} You can also block this person so they can't message you.`
            : (reportNotice ?? '')
        }
        confirmLabel={chat.otherUserId && !chat.blocked ? 'Block' : 'OK'}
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
        title="Mute notifications"
        showOff={false}
        onClose={() => setMutePickerOpen(false)}
        onSelect={(seconds) => {
          if (seconds !== null) {
            chatApi.muteChat(chat.id, seconds);
          }
        }}
      />

      <DurationPickerSheet
        visible={disappearPickerOpen}
        title="Disappearing messages"
        showInherit
        inheritLabel={disappearingSettingSummary(
          undefined,
          chatApi.preferences.defaultDisappearingTimerSec,
        )}
        showOff
        offLabel="Turn off for this chat"
        onClose={() => setDisappearPickerOpen(false)}
        onSelect={(selection) => chatApi.setDisappearingTimer(chat.id, selection)}
      />
    </View>
  );
}

const styles = StyleSheet.create({
  blockedBar: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
    paddingHorizontal: 16,
    paddingTop: 12,
    borderTopWidth: StyleSheet.hairlineWidth,
  },
  root: { flex: 1, width: '100%', maxWidth: '100%', overflow: 'hidden' },
  header: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    paddingHorizontal: 12,
    paddingBottom: 10,
    borderBottomWidth: StyleSheet.hairlineWidth,
  },
  headerText: { flex: 1 },
  headerActions: { flexDirection: 'row', gap: 12, alignItems: 'center' },
  searchBar: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingHorizontal: 12,
    paddingVertical: 8,
    gap: 8,
  },
  messages: { paddingHorizontal: 16, paddingBottom: 16 },
  datePillWrap: { alignItems: 'center', marginVertical: 12 },
  datePill: { paddingHorizontal: 12, paddingVertical: 6 },
  suggestionScroll: {
    flexGrow: 0,
    flexShrink: 0,
  },
  suggestionRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    paddingHorizontal: 12,
    paddingVertical: 8,
  },
  suggestionChip: {
    borderWidth: 1,
    paddingHorizontal: 12,
    paddingVertical: 8,
    alignSelf: 'flex-start',
  },
  openState: {
    flex: 1,
    alignItems: 'center',
    justifyContent: 'center',
    paddingHorizontal: 24,
  },
});
