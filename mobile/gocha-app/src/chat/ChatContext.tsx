import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useRef,
  useState,
  type ReactNode,
} from 'react';

import {
  readStoredDisappearingOverrides,
  setStoredDisappearingOverride,
  writeStoredDisappearingOverrides,
  withDisappearingOverrides,
} from './chatDisappearingStore';
import {
  cacheChatFlags,
  chatFlagsOf,
  readCachedChatFlags,
  readStoredChatPreferences,
  saveChatFlags,
  withPendingChatFlags,
  writeStoredChatPreferences,
} from './chatPreferencesStore';
import {
  readStoredChatLabels,
  readStoredChatLists,
  writeStoredChatLabels,
  writeStoredChatLists,
} from './chatListsStore';
import { hydrateAccountState, isAccountStateHydrated } from './accountScopedKv';
import {
  applyDisappearingToMessage,
  effectiveDisappearingTimerForChat,
  filterExpiredMessages,
} from './disappearingMessages';
import {
  readStoredChatDrafts,
  withChatDraft,
  withoutChatDraft,
  writeStoredChatDrafts,
  type ChatDraft,
} from './chatDraftsStore';
import {
  EMOJI_GRID,
  STICKER_EMOJI,
  createOrderAssistantChat,
  createOrderAssistantMessages,
} from './seedData';
import { toUploadFile } from './pickMedia';
import { releaseVoiceRecording } from './voiceRecording';
import {
  FILE_MAX_BYTES,
  VOICE_MAX_BYTES,
  baseMimeType,
  describeSendFailure,
  voiceUploadName,
} from './attachments';
import {
  listPreviewForMessage,
  mergeMessages,
  previewFromMessages,
  sameMessageList,
} from './messageMapping';
import {
  loadChatTyping,
  loadConversation,
  loadConversationMessages,
  loadConversations,
  mergeConversationLists,
  markChatReadOnServer,
  actOnGroupPost,
  deleteChatMessage,
  openDirectConversation,
  openGroupConversation,
  openBroadcastConversation,
  addBroadcastMember as addBroadcastMemberOnServer,
  removeBroadcastMember as removeBroadcastMemberOnServer,
  postAttachmentMessage,
  postEmojiMessage,
  postGroupPost,
  postImageMessage,
  postTextMessage,
  signalChatTyping,
} from './conversationApi';
import {
  ApiError,
  blockUser,
  unblockUser,
  type GroupPostInput,
  type UploadProgressHandler,
} from '../api/client';
import { formatActivityLabel, formatClockTime } from '../utils/formatDateTime';
import { sendGochaAiMessage } from './gochaAiApi';
import { isOrderAssistantChat, ORDER_ASSISTANT_DEFAULT_NAME } from './orderAssistant';
import { useAuth } from '../context/AuthContext';
import type {
  ChatFilterId,
  ChatFlags,
  ChatLabel,
  ChatList,
  ChatMessage,
  ChatPreferences,
  ChatRecord,
  MessageType,
  MuteDuration,
  SwipeAction,
} from './types';

type ChatContextValue = {
  chats: ChatRecord[];
  lists: ChatList[];
  labels: ChatLabel[];
  preferences: ChatPreferences;
  messagesFor: (chatId: string) => ChatMessage[];
  getChat: (chatId: string) => ChatRecord | undefined;
  activeFilter: ChatFilterId | string;
  setActiveFilter: (filter: ChatFilterId | string) => void;
  filteredChats: ChatRecord[];
  archivedChats: ChatRecord[];
  hiddenChats: ChatRecord[];
  blockedChats: ChatRecord[];
  selectedChatIds: string[];
  bulkMode: boolean;
  setBulkMode: (value: boolean) => void;
  toggleSelectChat: (chatId: string) => void;
  clearSelection: () => void;
  pinChat: (chatId: string) => void;
  unpinChat: (chatId: string) => void;
  archiveChat: (chatId: string) => void;
  unarchiveChat: (chatId: string) => void;
  muteChat: (chatId: string, duration: MuteDuration | number) => void;
  unmuteChat: (chatId: string) => void;
  markChatRead: (chatId: string) => void;
  markChatUnread: (chatId: string) => void;
  favoriteChat: (chatId: string) => void;
  unfavoriteChat: (chatId: string) => void;
  blockChat: (chatId: string) => void;
  /** Blocks one person (e.g. a group member) and reloads the chat without their messages. */
  blockSender: (chatId: string, userId: number) => Promise<void>;
  unblockChat: (chatId: string) => void;
  lockChat: (chatId: string) => void;
  unlockChat: (chatId: string) => void;
  hideChat: (chatId: string) => void;
  unhideChat: (chatId: string) => void;
  deleteChat: (chatId: string) => void;
  clearChat: (chatId: string) => void;
  addChatToList: (chatId: string, listId: string) => void;
  removeChatFromList: (chatId: string, listId: string) => void;
  createList: (name: string) => string;
  deleteList: (listId: string) => void;
  muteList: (listId: string) => void;
  unmuteList: (listId: string) => void;
  addLabelToChat: (chatId: string, labelId: string) => void;
  removeLabelFromChat: (chatId: string, labelId: string) => void;
  createLabel: (name: string, color: string) => string;
  updateLabel: (labelId: string, updates: { name?: string; color?: string }) => void;
  deleteLabel: (labelId: string) => void;
  setLabelsEnabled: (enabled: boolean) => void;
  setListsEnabled: (enabled: boolean) => void;
  setSwipeRight: (action: SwipeAction) => void;
  setSwipeLeft: (action: SwipeAction) => void;
  setHiddenChatsPin: (pin: string | null) => void;
  setChatLockPin: (pin: string | null) => void;
  verifyHiddenPin: (pin: string) => boolean;
  verifyLockPin: (pin: string) => boolean;
  applySwipeAction: (chatId: string, action: SwipeAction) => void;
  bulkPin: () => void;
  bulkArchive: () => void;
  bulkMute: () => void;
  bulkDelete: () => void;
  bulkMarkRead: () => void;
  openChat: (chatId: string) => void;
  refreshConversations: () => Promise<void>;
  startDirectMessage: (userId: number) => Promise<string>;
  startGroupConversation: (name: string, participantUserIds: number[]) => Promise<string>;
  createBroadcast: (name: string, participantUserIds: number[]) => Promise<string>;
  addBroadcastMember: (chatId: string, userId: number) => Promise<void>;
  removeBroadcastMember: (chatId: string, userId: number) => Promise<void>;
  ensureConversationLoaded: (chatId: string) => Promise<boolean>;
  ensureMessagesLoaded: (chatId: string) => Promise<void>;
  refreshMessagesForChat: (chatId: string) => Promise<void>;
  refreshTypingForChat: (chatId: string) => Promise<void>;
  signalComposerTyping: (chatId: string, active: boolean) => void;
  isChatTyping: (chatId: string) => boolean;
  typingLabelNames: (chatId: string) => string[];
  conversationsLoading: boolean;
  sendTextMessage: (chatId: string, text: string, replyToId?: string) => void;
  sendEmojiMessage: (chatId: string, emoji: string) => void;
  sendStickerMessage: (chatId: string, stickerKey: string) => void;
  sendVoiceMessage: (
    chatId: string,
    voice: { durationSec: number; uri?: string; mimeType?: string },
  ) => void;
  /** Sends again a photo, voice note or file whose upload failed. */
  retryMessage: (chatId: string, messageId: string) => void;
  sendMediaMessage: (
    chatId: string,
    type: 'image' | 'video' | 'file',
    media?: { fileName?: string; mediaUrl?: string; mimeType?: string; text?: string },
  ) => void;
  sendGroupPost: (chatId: string, input: GroupPostInput) => Promise<void>;
  actOnMessage: (
    chatId: string,
    messageId: string,
    action: 'claim' | 'unclaim' | 'taken' | 'release' | 'vote' | 'close',
    choice?: string,
  ) => Promise<void>;
  getChatDraft: (chatId: string) => string;
  getChatDraftUpdatedAt: (chatId: string) => number | null;
  setChatDraft: (chatId: string, text: string) => void;
  clearChatDraft: (chatId: string) => void;
  deleteMessage: (chatId: string, messageId: string, forEveryone?: boolean) => void;
  starMessage: (chatId: string, messageId: string) => void;
  unstarMessage: (chatId: string, messageId: string) => void;
  setDefaultDisappearingTimer: (seconds: number | null) => void;
  setDisappearingTimer: (chatId: string, seconds: number | null | 'inherit') => void;
  getEffectiveDisappearingTimer: (chatId: string) => number | null;
  toggleSecretChat: (chatId: string) => void;
  emojiGrid: string[];
  stickerEmoji: Record<string, string>;
};

const ChatContext = createContext<ChatContextValue | null>(null);

function formatTimeLabel(): string {
  return formatClockTime(new Date());
}

function muteUntilFor(duration: MuteDuration): number | null {
  const now = Date.now();
  switch (duration) {
    case '1h':
      return now + 3600000;
    case '8h':
      return now + 8 * 3600000;
    case '1w':
      return now + 7 * 86400000;
    default:
      return null;
  }
}

function activityDateLabel(timestamp = Date.now()): string {
  return formatActivityLabel(timestamp);
}

/**
 * Stops an upload the server would refuse for its size. Only browsers know the
 * size before sending; on phones the server's answer is shown instead.
 */
function assertUploadSize(file: Blob, maxBytes: number, message: string): void {
  if (typeof file.size === 'number' && file.size > maxBytes) {
    throw new ApiError({ code: 'FILE_TOO_LARGE', message }, 413);
  }
}

export function ChatProvider({ children }: { children: ReactNode }) {
  const { user } = useAuth();
  const orderAssistantChat = useMemo(() => createOrderAssistantChat(), []);
  const orderAssistantMessages = useMemo(() => createOrderAssistantMessages(), []);
  const [chats, setChats] = useState<ChatRecord[]>([orderAssistantChat]);
  const [messages, setMessages] = useState<Record<string, ChatMessage[]>>({
    [orderAssistantChat.id]: orderAssistantMessages,
  });
  // Lists, labels, chat settings (with the lock PINs), disappearing overrides
  // and drafts belong to one account and are saved per account on the device. `stateAccountId` is whose they are.
  const accountId = user?.id ?? null;
  const [stateAccountId, setStateAccountId] = useState<number | null>(accountId);
  const [lists, setLists] = useState<ChatList[]>(() => readStoredChatLists(accountId));
  const [labels, setLabels] = useState<ChatLabel[]>(() => readStoredChatLabels(accountId));
  const [preferences, setPreferences] = useState<ChatPreferences>(() =>
    readStoredChatPreferences(accountId),
  );
  const [disappearingOverrides, setDisappearingOverrides] = useState(() =>
    readStoredDisappearingOverrides(accountId),
  );
  const [drafts, setDrafts] = useState<Record<string, ChatDraft>>(() => readStoredChatDrafts(accountId));
  const loadAccountState = useCallback((id: number | null) => {
    setStateAccountId(id);
    setLists(readStoredChatLists(id));
    setLabels(readStoredChatLabels(id));
    setPreferences(readStoredChatPreferences(id));
    setDisappearingOverrides(readStoredDisappearingOverrides(id));
    setDrafts(readStoredChatDrafts(id));
  }, []);
  if (stateAccountId !== accountId) {
    // Swap in the new account's state during render, so no effect ever saves
    // one account's state under another account's keys.
    loadAccountState(accountId);
  }
  const [expiryTick, setExpiryTick] = useState(() => Date.now());
  const [conversationsLoading, setConversationsLoading] = useState(false);
  const loadedMessageChatsRef = useRef<Set<string>>(new Set());
  const messageLoadPromisesRef = useRef<Map<string, Promise<void>>>(new Map());
  const deletedMessageIdsRef = useRef<Set<string>>(new Set());
  const chatsRef = useRef(chats);
  chatsRef.current = chats;
  const messagesRef = useRef(messages);
  messagesRef.current = messages;
  const [activeFilter, setActiveFilter] = useState<ChatFilterId | string>('all');
  const [selectedChatIds, setSelectedChatIds] = useState<string[]>([]);
  const [bulkMode, setBulkMode] = useState(false);
  const [remoteTyping, setRemoteTyping] = useState<Record<string, { userId: number; name: string }[]>>(
    {},
  );
  const [assistantTyping, setAssistantTyping] = useState<Record<string, boolean>>({});
  const typingDebounceRef = useRef<Map<string, ReturnType<typeof setTimeout>>>(new Map());
  const lastTypingSentRef = useRef<Map<string, number>>(new Map());

  useEffect(() => {
    writeStoredChatPreferences(stateAccountId, preferences);
  }, [stateAccountId, preferences]);

  useEffect(() => {
    // Accounts saved at launch are loaded before the first render; an account
    // signed in later is loaded here, then its saved state is read.
    if (accountId === null || isAccountStateHydrated(accountId)) {
      return;
    }
    let active = true;
    void hydrateAccountState([accountId]).then(() => {
      if (active) {
        loadAccountState(accountId);
      }
    });
    return () => {
      active = false;
    };
  }, [accountId, loadAccountState]);

  useEffect(() => {
    writeStoredDisappearingOverrides(stateAccountId, disappearingOverrides);
  }, [stateAccountId, disappearingOverrides]);

  useEffect(() => {
    writeStoredChatDrafts(stateAccountId, drafts);
  }, [stateAccountId, drafts]);

  useEffect(() => {
    const interval = setInterval(() => {
      setExpiryTick(Date.now());
    }, 30000);
    return () => clearInterval(interval);
  }, []);

  useEffect(() => {
    writeStoredChatLists(stateAccountId, lists);
  }, [stateAccountId, lists]);

  useEffect(() => {
    writeStoredChatLabels(stateAccountId, labels);
  }, [stateAccountId, labels]);

  const userIdRef = useRef<number | null>(user?.id ?? null);
  userIdRef.current = user?.id ?? null;

  const refreshConversations = useCallback(async () => {
    if (userIdRef.current === null) {
      setChats([orderAssistantChat]);
      setMessages({ [orderAssistantChat.id]: orderAssistantMessages });
      loadedMessageChatsRef.current = new Set();
      return;
    }

    const isFirstLoad = chatsRef.current.filter((chat) => !isOrderAssistantChat(chat.id)).length === 0;
    if (isFirstLoad) {
      setConversationsLoading(true);
    }
    try {
      const existing = chatsRef.current.filter((chat) => !isOrderAssistantChat(chat.id));
      const idsAtFetchStart = new Set(chatsRef.current.map((chat) => chat.id));
      // Mute, hidden and locked come from the server with each chat. A change
      // the user made that is still being saved wins over this older answer.
      const listUserId = userIdRef.current;
      const apiChats = withPendingChatFlags(
        listUserId,
        await loadConversations(existing, readCachedChatFlags(listUserId)),
      );
      cacheChatFlags(listUserId, apiChats);
      setChats((prev) => {
        const next = mergeConversationLists(
          orderAssistantChat,
          apiChats,
          prev,
          idsAtFetchStart,
        );
        chatsRef.current = next;
        return next;
      });
    } catch {
      // Transient failure; keep the current list and let the next poll retry.
    } finally {
      if (isFirstLoad) {
        setConversationsLoading(false);
      }
    }
  }, [orderAssistantChat, orderAssistantMessages]);

  useEffect(() => {
    // Chats and messages are viewer-relative (isOutgoing, "You:" previews,
    // unread counts). When the signed-in user changes, the previous account's
    // cache must be dropped entirely, not refreshed in place.
    loadedMessageChatsRef.current = new Set();
    deletedMessageIdsRef.current = new Set();
    const freshChats = [orderAssistantChat];
    const freshMessages = { [orderAssistantChat.id]: orderAssistantMessages };
    chatsRef.current = freshChats;
    messagesRef.current = freshMessages;
    setChats(freshChats);
    setMessages(freshMessages);
    void refreshConversations();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [user?.id, refreshConversations, orderAssistantChat, orderAssistantMessages]);

  const insertChat = useCallback(
    (chat: ChatRecord) => {
      const prev = chatsRef.current;
      const assistant = prev.find((item) => isOrderAssistantChat(item.id)) ?? orderAssistantChat;
      const rest = prev.filter(
        (item) => !isOrderAssistantChat(item.id) && item.id !== chat.id,
      );
      const next = [assistant, chat, ...rest];
      chatsRef.current = next;
      setChats(next);
      setMessages((prevMessages) => ({ ...prevMessages, [chat.id]: prevMessages[chat.id] ?? [] }));
    },
    [orderAssistantChat],
  );

  const startDirectMessage = useCallback(
    async (userId: number) => {
      const chat = await openDirectConversation(userId);
      insertChat(chat);
      return chat.id;
    },
    [insertChat],
  );

  const startGroupConversation = useCallback(
    async (name: string, participantUserIds: number[]) => {
      const chat = await openGroupConversation(name, participantUserIds);
      insertChat(chat);
      return chat.id;
    },
    [insertChat],
  );

  const createBroadcast = useCallback(
    async (name: string, participantUserIds: number[]) => {
      const chat = await openBroadcastConversation(name, participantUserIds);
      insertChat(chat);
      return chat.id;
    },
    [insertChat],
  );

  const addBroadcastMember = useCallback(
    async (chatId: string, userId: number) => {
      const chat = await addBroadcastMemberOnServer(chatId, userId);
      insertChat(chat);
    },
    [insertChat],
  );

  const removeBroadcastMember = useCallback(
    async (chatId: string, userId: number) => {
      const chat = await removeBroadcastMemberOnServer(chatId, userId);
      insertChat(chat);
    },
    [insertChat],
  );

  const ensureConversationLoaded = useCallback(
    async (chatId: string): Promise<boolean> => {
      if (chatsRef.current.some((chat) => chat.id === chatId)) {
        return true;
      }
      if (isOrderAssistantChat(chatId) || !/^\d+$/.test(chatId)) {
        return false;
      }
      try {
        const chat = await loadConversation(chatId);
        insertChat(chat);
        return true;
      } catch {
        await refreshConversations();
        return chatsRef.current.some((chat) => chat.id === chatId);
      }
    },
    [insertChat, refreshConversations],
  );

  const updateChat = useCallback((chatId: string, patch: Partial<ChatRecord>) => {
    setChats((prev) =>
      prev.map((chat) => (chat.id === chatId ? { ...chat, ...patch } : chat)),
    );
  }, []);

  const syncChatFromMessages = useCallback(
    (chatId: string, records: ChatMessage[]) => {
      const last = records[records.length - 1];
      if (!last) {
        return;
      }

      const activityAt = last.sentAtMs ?? Date.now();
      updateChat(chatId, {
        preview: listPreviewForMessage(last),
        dateLabel: activityDateLabel(activityAt),
        lastActivityAt: activityAt,
        ...(last.isOutgoing ? { unreadCount: 0 } : {}),
      });
    },
    [updateChat],
  );

  const applyServerMessages = useCallback(
    (chatId: string, records: ChatMessage[]): void => {
      const previous = messagesRef.current[chatId] ?? [];
      const merged = mergeMessages(previous, records, deletedMessageIdsRef.current);
      if (sameMessageList(previous, merged)) {
        return;
      }

      setMessages((prev) => ({ ...prev, [chatId]: merged }));
      syncChatFromMessages(chatId, merged);

      // Only tell the server we read it when a new incoming message arrived
      // while this chat is being actively refreshed (i.e. it is open).
      const previousIds = new Set(previous.map((message) => message.id));
      const hasNewIncoming = records.some(
        (record) => !record.isOutgoing && !previousIds.has(record.id),
      );
      if (hasNewIncoming) {
        updateChat(chatId, { unreadCount: 0, markedUnread: false });
        void markChatReadOnServer(chatId).catch(() => undefined);
      }
    },
    [syncChatFromMessages, updateChat],
  );

  const ensureMessagesLoaded = useCallback(
    async (chatId: string) => {
      if (isOrderAssistantChat(chatId)) return;
      if (loadedMessageChatsRef.current.has(chatId)) return;
      if (!/^\d+$/.test(chatId)) return;

      const inFlight = messageLoadPromisesRef.current.get(chatId);
      if (inFlight) {
        return inFlight;
      }

      const load = (async () => {
        try {
          const records = await loadConversationMessages(chatId, user?.id);
          loadedMessageChatsRef.current.add(chatId);
          applyServerMessages(chatId, records);
        } catch {
          // Leave the chat unloaded so the next open or poll retries.
        } finally {
          messageLoadPromisesRef.current.delete(chatId);
        }
      })();

      messageLoadPromisesRef.current.set(chatId, load);
      return load;
    },
    [applyServerMessages, user?.id],
  );

  const refreshMessagesForChat = useCallback(
    async (chatId: string) => {
      if (isOrderAssistantChat(chatId)) return;
      if (!/^\d+$/.test(chatId)) return;

      try {
        const records = await loadConversationMessages(chatId, user?.id);
        loadedMessageChatsRef.current.add(chatId);
        applyServerMessages(chatId, records);
      } catch {
        // Transient failure; the next poll retries.
      }
    },
    [applyServerMessages, user?.id],
  );

  const refreshTypingForChat = useCallback(async (chatId: string) => {
    if (isOrderAssistantChat(chatId) || !/^\d+$/.test(chatId)) {
      return;
    }

    try {
      const typing = await loadChatTyping(chatId);
      setRemoteTyping((prev) => ({ ...prev, [chatId]: typing }));
    } catch {
      // Transient failure; the next poll retries.
    }
  }, []);

  const clearComposerTypingTimers = useCallback((chatId: string) => {
    const debounce = typingDebounceRef.current.get(chatId);
    if (debounce) {
      clearTimeout(debounce);
      typingDebounceRef.current.delete(chatId);
    }
  }, []);

  const signalComposerTyping = useCallback(
    (chatId: string, active: boolean) => {
      if (isOrderAssistantChat(chatId) || !/^\d+$/.test(chatId)) {
        return;
      }

      if (!active) {
        clearComposerTypingTimers(chatId);
        lastTypingSentRef.current.delete(chatId);
        void signalChatTyping(chatId, false).catch(() => undefined);
        return;
      }

      const now = Date.now();
      const lastSent = lastTypingSentRef.current.get(chatId) ?? 0;
      if (now - lastSent < 2500) {
        return;
      }

      clearComposerTypingTimers(chatId);
      typingDebounceRef.current.set(
        chatId,
        setTimeout(() => {
          typingDebounceRef.current.delete(chatId);
          lastTypingSentRef.current.set(chatId, Date.now());
          void signalChatTyping(chatId, true).catch(() => undefined);
        }, 300),
      );
    },
    [clearComposerTypingTimers],
  );

  const setAssistantTypingForChat = useCallback((chatId: string, typing: boolean) => {
    setAssistantTyping((prev) => {
      if (!typing) {
        if (!prev[chatId]) {
          return prev;
        }
        const next = { ...prev };
        delete next[chatId];
        return next;
      }

      return { ...prev, [chatId]: true };
    });
  }, []);

  const isChatTyping = useCallback(
    (chatId: string) =>
      Boolean(assistantTyping[chatId]) || (remoteTyping[chatId]?.length ?? 0) > 0,
    [assistantTyping, remoteTyping],
  );

  const typingLabelNames = useCallback(
    (chatId: string) => {
      if (assistantTyping[chatId]) {
        return [ORDER_ASSISTANT_DEFAULT_NAME];
      }

      return (remoteTyping[chatId] ?? []).map((entry) => entry.name);
    },
    [assistantTyping, remoteTyping],
  );

  const resolvedChats = useMemo(
    () => withDisappearingOverrides(chats, disappearingOverrides),
    [chats, disappearingOverrides],
  );

  const getChat = useCallback(
    (chatId: string) => resolvedChats.find((chat) => chat.id === chatId),
    [resolvedChats],
  );

  const getEffectiveDisappearingTimer = useCallback(
    (chatId: string) =>
      effectiveDisappearingTimerForChat(
        getChat(chatId),
        preferences.defaultDisappearingTimerSec,
      ),
    [getChat, preferences.defaultDisappearingTimerSec],
  );

  const decorateOutgoingMessage = useCallback(
    (chatId: string, message: ChatMessage): ChatMessage => {
      const timerSec = getEffectiveDisappearingTimer(chatId);
      return applyDisappearingToMessage(message, timerSec);
    },
    [getEffectiveDisappearingTimer],
  );

  const messagesFor = useCallback(
    (chatId: string) => filterExpiredMessages(messages[chatId] ?? [], expiryTick),
    [expiryTick, messages],
  );

  useEffect(() => {
    setMessages((prev) => {
      let changed = false;
      const next: Record<string, ChatMessage[]> = {};
      for (const [chatId, records] of Object.entries(prev)) {
        const filtered = filterExpiredMessages(records, expiryTick);
        next[chatId] = filtered;
        if (filtered.length !== records.length) {
          changed = true;
        }
      }
      return changed ? next : prev;
    });
  }, [expiryTick]);

  const sortedChats = useMemo(() => {
    return [...resolvedChats].sort((a, b) => {
      if (isOrderAssistantChat(a.id)) return -1;
      if (isOrderAssistantChat(b.id)) return 1;
      if (a.pinned !== b.pinned) return a.pinned ? -1 : 1;

      const aDraft = drafts[a.id]?.text.trim();
      const bDraft = drafts[b.id]?.text.trim();
      if (aDraft && !bDraft) return -1;
      if (!aDraft && bDraft) return 1;
      if (aDraft && bDraft) {
        return (drafts[b.id]?.updatedAt ?? 0) - (drafts[a.id]?.updatedAt ?? 0);
      }

      return b.lastActivityAt - a.lastActivityAt;
    });
  }, [drafts, resolvedChats]);

  const filteredChats = useMemo(() => {
    let pool = sortedChats.filter((chat) => !chat.hidden && !chat.archived && !chat.blocked);

    if (activeFilter === 'unread') {
      pool = pool.filter((chat) => chat.unreadCount > 0 || chat.markedUnread);
    } else if (activeFilter === 'groups') {
      pool = pool.filter((chat) => chat.isGroup);
    } else if (activeFilter === 'favorites') {
      pool = pool.filter((chat) => chat.favorite);
    } else if (activeFilter.startsWith('list:')) {
      const listId = activeFilter.replace('list:', '');
      pool = pool.filter((chat) => chat.listIds.includes(listId));
    } else if (activeFilter.startsWith('label:')) {
      const labelId = activeFilter.replace('label:', '');
      pool = pool.filter((chat) => chat.labelIds.includes(labelId));
    }

    return pool;
  }, [activeFilter, sortedChats]);

  const archivedChats = useMemo(
    () => sortedChats.filter((chat) => chat.archived && !chat.hidden),
    [sortedChats],
  );

  const hiddenChats = useMemo(
    () => sortedChats.filter((chat) => chat.hidden),
    [sortedChats],
  );

  const blockedChats = useMemo(
    () => sortedChats.filter((chat) => chat.blocked),
    [sortedChats],
  );

  const pinChat = useCallback(
    (chatId: string) => {
      if (isOrderAssistantChat(chatId)) return;
      updateChat(chatId, { pinned: true });
    },
    [updateChat],
  );
  const unpinChat = useCallback(
    (chatId: string) => {
      if (isOrderAssistantChat(chatId)) return;
      updateChat(chatId, { pinned: false });
    },
    [updateChat],
  );
  const archiveChat = useCallback((chatId: string) => updateChat(chatId, { archived: true }), [updateChat]);
  const unarchiveChat = useCallback((chatId: string) => updateChat(chatId, { archived: false }), [updateChat]);
  const markChatRead = useCallback(
    (chatId: string) => {
      updateChat(chatId, { unreadCount: 0, markedUnread: false });
      if (!isOrderAssistantChat(chatId) && /^\d+$/.test(chatId)) {
        void markChatReadOnServer(chatId).catch(() => undefined);
      }
    },
    [updateChat],
  );
  const markChatUnread = useCallback(
    (chatId: string) => updateChat(chatId, { markedUnread: true }),
    [updateChat],
  );
  const favoriteChat = useCallback((chatId: string) => updateChat(chatId, { favorite: true }), [updateChat]);
  const unfavoriteChat = useCallback((chatId: string) => updateChat(chatId, { favorite: false }), [updateChat]);
  const setChatBlocked = useCallback(
    (chatId: string, blocked: boolean) => {
      updateChat(chatId, { blocked });
      const otherUserId = chatsRef.current.find((chat) => chat.id === chatId)?.otherUserId;
      if (!otherUserId) {
        return;
      }
      // Blocking is enforced by the server for direct chats; undo the local
      // change if the request fails so the screen matches reality.
      (blocked ? blockUser(otherUserId) : unblockUser(otherUserId)).catch(() => {
        updateChat(chatId, { blocked: !blocked });
      });
    },
    [updateChat],
  );
  const blockChat = useCallback((chatId: string) => setChatBlocked(chatId, true), [setChatBlocked]);
  const blockSender = useCallback(
    async (chatId: string, userId: number) => {
      await blockUser(userId);
      // The server stops returning their messages; drop the ones already shown.
      setMessages((prev) => ({
        ...prev,
        [chatId]: (prev[chatId] ?? []).filter((message) => message.senderUserId !== userId),
      }));
      await refreshMessagesForChat(chatId);
    },
    [refreshMessagesForChat],
  );
  const unblockChat = useCallback((chatId: string) => setChatBlocked(chatId, false), [setChatBlocked]);
  // Mute, hidden and locked are saved on the server so they reach the user's
  // other devices and push can respect them. The change shows at once and is
  // undone if the save fails.
  const setChatFlags = useCallback(
    (chatId: string, patch: Partial<ChatFlags>) => {
      const userId = userIdRef.current;
      const chat = chatsRef.current.find((item) => item.id === chatId);
      if (!chat) {
        return;
      }
      void saveChatFlags({
        userId,
        chatId,
        current: chatFlagsOf(chat),
        patch,
        apply: (id, flags) => {
          // An answer that arrives after an account switch belongs to the other account.
          if (userIdRef.current === userId) {
            updateChat(id, flags);
          }
        },
      });
    },
    [updateChat],
  );
  const lockChat = useCallback((chatId: string) => setChatFlags(chatId, { locked: true }), [setChatFlags]);
  const unlockChat = useCallback((chatId: string) => setChatFlags(chatId, { locked: false }), [setChatFlags]);
  const hideChat = useCallback((chatId: string) => setChatFlags(chatId, { hidden: true }), [setChatFlags]);
  const unhideChat = useCallback((chatId: string) => setChatFlags(chatId, { hidden: false }), [setChatFlags]);

  const muteChat = useCallback(
    (chatId: string, duration: MuteDuration | number) => {
      const muteUntil =
        typeof duration === 'number'
          ? Date.now() + duration * 1000
          : muteUntilFor(duration);
      setChatFlags(chatId, { muted: true, muteUntil });
    },
    [setChatFlags],
  );

  const unmuteChat = useCallback(
    (chatId: string) => setChatFlags(chatId, { muted: false, muteUntil: null }),
    [setChatFlags],
  );

  const deleteChat = useCallback((chatId: string) => {
    if (isOrderAssistantChat(chatId)) return;
    setChats((prev) => prev.filter((chat) => chat.id !== chatId));
    setMessages((prev) => {
      const next = { ...prev };
      delete next[chatId];
      return next;
    });
    setLists((prev) =>
      prev.map((list) => ({
        ...list,
        chatIds: list.chatIds.filter((id) => id !== chatId),
      })),
    );
  }, []);

  const clearChat = useCallback((chatId: string) => {
    // Remember cleared ids so background refreshes do not resurrect them.
    for (const message of messagesRef.current[chatId] ?? []) {
      deletedMessageIdsRef.current.add(message.id);
    }
    setMessages((prev) => ({ ...prev, [chatId]: [] }));
    updateChat(chatId, { preview: 'Messages cleared', unreadCount: 0 });
  }, [updateChat]);

  const addChatToList = useCallback((chatId: string, listId: string) => {
    setLists((prev) =>
      prev.map((list) =>
        list.id === listId
          ? { ...list, chatIds: list.chatIds.includes(chatId) ? list.chatIds : [...list.chatIds, chatId] }
          : list,
      ),
    );
    updateChat(chatId, {
      listIds: [...(getChat(chatId)?.listIds ?? []), listId].filter(
        (id, index, arr) => arr.indexOf(id) === index,
      ),
    });
  }, [getChat, updateChat]);

  const removeChatFromList = useCallback((chatId: string, listId: string) => {
    setLists((prev) =>
      prev.map((list) =>
        list.id === listId
          ? { ...list, chatIds: list.chatIds.filter((id) => id !== chatId) }
          : list,
      ),
    );
    updateChat(chatId, {
      listIds: (getChat(chatId)?.listIds ?? []).filter((id) => id !== listId),
    });
  }, [getChat, updateChat]);

  const createList = useCallback((name: string) => {
    const id = `list-${Date.now()}`;
    setLists((prev) => [...prev, { id, name, chatIds: [], muted: false }]);
    return id;
  }, []);

  const deleteList = useCallback((listId: string) => {
    setLists((prev) => prev.filter((list) => list.id !== listId));
    setChats((prev) =>
      prev.map((chat) => ({
        ...chat,
        listIds: chat.listIds.filter((id) => id !== listId),
      })),
    );
  }, []);

  const muteList = useCallback((listId: string) => {
    setLists((prev) => prev.map((list) => (list.id === listId ? { ...list, muted: true } : list)));
  }, []);

  const unmuteList = useCallback((listId: string) => {
    setLists((prev) => prev.map((list) => (list.id === listId ? { ...list, muted: false } : list)));
  }, []);

  const addLabelToChat = useCallback((chatId: string, labelId: string) => {
    const chat = getChat(chatId);
    if (!chat) return;
    updateChat(chatId, {
      labelIds: [...chat.labelIds, labelId].filter((id, i, arr) => arr.indexOf(id) === i),
    });
  }, [getChat, updateChat]);

  const removeLabelFromChat = useCallback((chatId: string, labelId: string) => {
    const chat = getChat(chatId);
    if (!chat) return;
    updateChat(chatId, { labelIds: chat.labelIds.filter((id) => id !== labelId) });
  }, [getChat, updateChat]);

  const createLabel = useCallback((name: string, color: string) => {
    const id = `label-${Date.now()}`;
    setLabels((prev) => [...prev, { id, name, color }]);
    return id;
  }, []);

  const updateLabel = useCallback((labelId: string, updates: { name?: string; color?: string }) => {
    setLabels((prev) =>
      prev.map((label) =>
        label.id === labelId
          ? {
              ...label,
              ...(updates.name !== undefined ? { name: updates.name.trim() || label.name } : {}),
              ...(updates.color !== undefined ? { color: updates.color } : {}),
            }
          : label,
      ),
    );
  }, []);

  const deleteLabel = useCallback((labelId: string) => {
    setLabels((prev) => prev.filter((label) => label.id !== labelId));
    setChats((prev) =>
      prev.map((chat) => ({
        ...chat,
        labelIds: chat.labelIds.filter((id) => id !== labelId),
      })),
    );
  }, []);

  const setLabelsEnabled = useCallback((enabled: boolean) => {
    setPreferences((prev) => ({ ...prev, labelsEnabled: enabled }));
  }, []);

  const setListsEnabled = useCallback((enabled: boolean) => {
    setPreferences((prev) => ({ ...prev, listsEnabled: enabled }));
    if (!enabled) {
      setActiveFilter('all');
    }
  }, []);

  const setSwipeRight = useCallback((action: SwipeAction) => {
    setPreferences((prev) => ({ ...prev, swipeRight: action }));
  }, []);

  const setSwipeLeft = useCallback((action: SwipeAction) => {
    setPreferences((prev) => ({ ...prev, swipeLeft: action }));
  }, []);

  const setHiddenChatsPin = useCallback((pin: string | null) => {
    setPreferences((prev) => ({ ...prev, hiddenChatsPin: pin }));
  }, []);

  const setChatLockPin = useCallback((pin: string | null) => {
    setPreferences((prev) => ({ ...prev, chatLockPin: pin }));
  }, []);

  const setDefaultDisappearingTimer = useCallback((seconds: number | null) => {
    setPreferences((prev) => ({ ...prev, defaultDisappearingTimerSec: seconds }));
  }, []);

  const verifyHiddenPin = useCallback(
    (pin: string) => Boolean(preferences.hiddenChatsPin && preferences.hiddenChatsPin === pin),
    [preferences.hiddenChatsPin],
  );

  const verifyLockPin = useCallback(
    (pin: string) => Boolean(preferences.chatLockPin && preferences.chatLockPin === pin),
    [preferences.chatLockPin],
  );

  const applySwipeAction = useCallback(
    (chatId: string, action: SwipeAction) => {
      switch (action) {
        case 'pin':
          const chat = getChat(chatId);
          if (chat?.pinned) unpinChat(chatId);
          else pinChat(chatId);
          break;
        case 'read':
          const c = getChat(chatId);
          if (c && (c.unreadCount > 0 || c.markedUnread)) markChatRead(chatId);
          else markChatUnread(chatId);
          break;
        case 'archive':
          archiveChat(chatId);
          break;
        case 'mute':
          muteChat(chatId, '8h');
          break;
        case 'delete':
          deleteChat(chatId);
          break;
      }
    },
    [archiveChat, deleteChat, getChat, markChatRead, markChatUnread, muteChat, pinChat, unpinChat],
  );

  const toggleSelectChat = useCallback((chatId: string) => {
    setSelectedChatIds((prev) =>
      prev.includes(chatId) ? prev.filter((id) => id !== chatId) : [...prev, chatId],
    );
  }, []);

  const clearSelection = useCallback(() => setSelectedChatIds([]), []);

  const bulkPin = useCallback(() => {
    selectedChatIds.forEach((id) => pinChat(id));
    clearSelection();
    setBulkMode(false);
  }, [clearSelection, pinChat, selectedChatIds]);

  const bulkArchive = useCallback(() => {
    selectedChatIds.forEach((id) => archiveChat(id));
    clearSelection();
    setBulkMode(false);
  }, [archiveChat, clearSelection, selectedChatIds]);

  const bulkMute = useCallback(() => {
    selectedChatIds.forEach((id) => muteChat(id, '8h'));
    clearSelection();
    setBulkMode(false);
  }, [clearSelection, muteChat, selectedChatIds]);

  const bulkDelete = useCallback(() => {
    selectedChatIds.forEach((id) => deleteChat(id));
    clearSelection();
    setBulkMode(false);
  }, [clearSelection, deleteChat, selectedChatIds]);

  const bulkMarkRead = useCallback(() => {
    selectedChatIds.forEach((id) => markChatRead(id));
    clearSelection();
    setBulkMode(false);
  }, [clearSelection, markChatRead, selectedChatIds]);

  const openChat = useCallback(
    (chatId: string) => {
      markChatRead(chatId);
      void ensureMessagesLoaded(chatId);
    },
    [ensureMessagesLoaded, markChatRead],
  );

  const getChatDraft = useCallback(
    (chatId: string) => drafts[chatId]?.text ?? '',
    [drafts],
  );

  const getChatDraftUpdatedAt = useCallback(
    (chatId: string) => drafts[chatId]?.updatedAt ?? null,
    [drafts],
  );

  const setChatDraft = useCallback((chatId: string, text: string) => {
    setDrafts((prev) => withChatDraft(prev, chatId, text));
  }, []);

  const clearChatDraft = useCallback((chatId: string) => {
    setDrafts((prev) => withoutChatDraft(prev, chatId));
  }, []);

  const appendMessage = useCallback(
    (chatId: string, message: ChatMessage) => {
      const storedMessage = message.isOutgoing ? decorateOutgoingMessage(chatId, message) : message;
      setMessages((prev) => ({
        ...prev,
        [chatId]: [...(prev[chatId] ?? []), storedMessage],
      }));
      updateChat(chatId, {
        preview: listPreviewForMessage(storedMessage),
        dateLabel: activityDateLabel(),
        lastActivityAt: Date.now(),
        ...(storedMessage.isOutgoing ? { unreadCount: 0 } : {}),
      });
    },
    [decorateOutgoingMessage, updateChat],
  );

  /**
   * Swaps an optimistic message for the saved server copy. If a background
   * refresh replaced the message list while the POST was in flight, the saved
   * message is appended instead of silently lost.
   */
  const commitSavedMessage = useCallback(
    (chatId: string, optimistic: ChatMessage, savedRecord: ChatMessage) => {
      const saved: ChatMessage = {
        ...savedRecord,
        ...(optimistic.replyToId ? { replyToId: optimistic.replyToId } : {}),
      };
      setMessages((prev) => {
        const current = (prev[chatId] ?? []).filter(
          (message) => message.id !== optimistic.id && message.id !== saved.id,
        );
        return { ...prev, [chatId]: [...current, saved] };
      });
      updateChat(chatId, {
        preview: listPreviewForMessage(saved),
        dateLabel: activityDateLabel(saved.sentAtMs ?? Date.now()),
        lastActivityAt: saved.sentAtMs ?? Date.now(),
        unreadCount: 0,
      });
    },
    [updateChat],
  );

  /** Appends an optimistic message, then reconciles it with the saved server copy. */
  const deliverMessage = useCallback(
    (chatId: string, optimistic: ChatMessage, send: () => Promise<ChatMessage>) => {
      appendMessage(chatId, optimistic);

      void send()
        .then((savedRecord) => commitSavedMessage(chatId, optimistic, savedRecord))
        .catch((error: unknown) => {
          setMessages((prev) => {
            const remaining = (prev[chatId] ?? []).filter(
              (message) => message.id !== optimistic.id,
            );
            updateChat(chatId, {
              preview: previewFromMessages(remaining),
            });
            return { ...prev, [chatId]: remaining };
          });
          // The server refuses messages between blocked people; show the blocked state.
          if (error instanceof ApiError && error.body.code === 'USER_BLOCKED') {
            updateChat(chatId, { blocked: true });
          }
        });
    },
    [appendMessage, commitSavedMessage, updateChat],
  );

  const patchMessage = useCallback(
    (chatId: string, messageId: string, patch: Partial<ChatMessage>) => {
      setMessages((prev) => {
        const list = prev[chatId];
        if (!list || !list.some((message) => message.id === messageId)) {
          return prev;
        }
        return {
          ...prev,
          [chatId]: list.map((message) =>
            message.id === messageId ? { ...message, ...patch } : message,
          ),
        };
      });
    },
    [],
  );

  /** Uploads that failed and can be sent again, by the id of their unsent message. */
  const retrySendsRef = useRef(new Map<string, () => void>());

  /**
   * Like deliverMessage, for photos, voice notes and files: the bubble shows
   * upload progress, and a failed upload stays in the chat marked as not sent
   * so the sender can retry it instead of recording or picking again.
   */
  const deliverUpload = useCallback(
    (
      chatId: string,
      optimistic: ChatMessage,
      send: (onProgress: UploadProgressHandler) => Promise<ChatMessage>,
      onSent?: () => void,
    ) => {
      let shownProgress = 0;
      const onProgress: UploadProgressHandler = (fraction) => {
        // Progress events arrive many times a second; redraw the chat in 5% steps.
        if (fraction < 1 && fraction - shownProgress < 0.05) {
          return;
        }
        shownProgress = fraction;
        patchMessage(chatId, optimistic.id, { uploadProgress: fraction });
      };

      const attempt = () => {
        shownProgress = 0;
        void send(onProgress)
          .then((savedRecord) => {
            retrySendsRef.current.delete(optimistic.id);
            commitSavedMessage(chatId, optimistic, savedRecord);
            onSent?.();
          })
          .catch((error: unknown) => {
            const failure = describeSendFailure(error);
            patchMessage(chatId, optimistic.id, {
              sendState: 'failed',
              uploadProgress: undefined,
              ...failure,
            });
            if (failure.canRetry) {
              retrySendsRef.current.set(optimistic.id, () => {
                patchMessage(chatId, optimistic.id, {
                  sendState: 'sending',
                  uploadProgress: 0,
                  sendError: undefined,
                });
                attempt();
              });
            } else {
              retrySendsRef.current.delete(optimistic.id);
            }
            if (error instanceof ApiError && error.body.code === 'USER_BLOCKED') {
              updateChat(chatId, { blocked: true });
            }
          });
      };

      appendMessage(chatId, { ...optimistic, sendState: 'sending', uploadProgress: 0 });
      attempt();
    },
    [appendMessage, commitSavedMessage, patchMessage, updateChat],
  );

  const retryMessage = useCallback((_chatId: string, messageId: string) => {
    retrySendsRef.current.get(messageId)?.();
  }, []);

  const sendTextMessage = useCallback(
    (chatId: string, text: string, replyToId?: string) => {
      const trimmed = text.trim();
      if (!trimmed) return;

      if (isOrderAssistantChat(chatId)) {
        const optimisticId = `m-${Date.now()}`;
        appendMessage(chatId, {
          id: optimisticId,
          type: 'text',
          text: trimmed,
          sentAt: formatTimeLabel(),
          sentAtMs: Date.now(),
          isOutgoing: true,
          status: 'sent',
          replyToId,
        });

        const aiOffReply = 'Gocha AI is off. Turn on AI features in Settings to chat with Gocha AI.';
        if (user?.aiFeaturesEnabled === false) {
          // Nothing is sent to the AI provider without the user's opt-in.
          appendMessage(chatId, {
            id: `ai-off-${Date.now()}`,
            type: 'text',
            text: aiOffReply,
            sentAt: formatTimeLabel(),
            sentAtMs: Date.now(),
            isOutgoing: false,
          });
          return;
        }

        const priorMessages = messagesRef.current[chatId] ?? [];
        setAssistantTypingForChat(chatId, true);
        void sendGochaAiMessage(trimmed, priorMessages)
          .then((reply) => {
            appendMessage(chatId, {
              id: `ai-${Date.now()}`,
              type: 'text',
              text: reply,
              sentAt: formatTimeLabel(),
              sentAtMs: Date.now(),
              isOutgoing: false,
            });
          })
          .catch((error: unknown) => {
            const consentMissing =
              error instanceof ApiError && error.body.code === 'AI_CONSENT_REQUIRED';
            appendMessage(chatId, {
              id: `ai-err-${Date.now()}`,
              type: 'text',
              text: consentMissing
                ? aiOffReply
                : 'Sorry, I could not respond right now. Please try again.',
              sentAt: formatTimeLabel(),
              sentAtMs: Date.now(),
              isOutgoing: false,
            });
          })
          .finally(() => {
            setAssistantTypingForChat(chatId, false);
          });
        return;
      }

      if (!/^\d+$/.test(chatId)) {
        appendMessage(chatId, {
          id: `m-${Date.now()}`,
          type: 'text',
          text: trimmed,
          sentAt: formatTimeLabel(),
          sentAtMs: Date.now(),
          isOutgoing: true,
          status: 'sent',
          replyToId,
        });
        return;
      }

      signalComposerTyping(chatId, false);

      deliverMessage(
        chatId,
        {
          id: `pending-${Date.now()}`,
          type: 'text',
          text: trimmed,
          sentAt: formatTimeLabel(),
          sentAtMs: Date.now(),
          isOutgoing: true,
          status: 'sent',
          replyToId,
        },
        () => postTextMessage(chatId, trimmed, user?.id),
      );
    },
    [appendMessage, deliverMessage, setAssistantTypingForChat, signalComposerTyping, user?.aiFeaturesEnabled, user?.id],
  );

  const sendEmojiMessage = useCallback(
    (chatId: string, emoji: string) => {
      if (isOrderAssistantChat(chatId) || !/^\d+$/.test(chatId)) {
        appendMessage(chatId, {
          id: `m-${Date.now()}`,
          type: 'emoji',
          text: emoji,
          sentAt: formatTimeLabel(),
          sentAtMs: Date.now(),
          isOutgoing: true,
          status: 'sent',
        });
        return;
      }

      deliverMessage(
        chatId,
        {
          id: `pending-${Date.now()}`,
          type: 'emoji',
          text: emoji,
          sentAt: formatTimeLabel(),
          sentAtMs: Date.now(),
          isOutgoing: true,
          status: 'sent',
        },
        () => postEmojiMessage(chatId, emoji, user?.id),
      );
    },
    [appendMessage, deliverMessage, user?.id],
  );

  const sendStickerMessage = useCallback(
    (chatId: string, stickerKey: string) => {
      const stickerGlyph = STICKER_EMOJI[stickerKey] ?? '⭐';

      if (isOrderAssistantChat(chatId) || !/^\d+$/.test(chatId)) {
        appendMessage(chatId, {
          id: `m-${Date.now()}`,
          type: 'sticker',
          stickerKey,
          sentAt: formatTimeLabel(),
          sentAtMs: Date.now(),
          isOutgoing: true,
          status: 'sent',
        });
        return;
      }

      // Stickers are delivered to the other user as their emoji glyph so the
      // message persists on the server and renders on every platform.
      deliverMessage(
        chatId,
        {
          id: `pending-${Date.now()}`,
          type: 'sticker',
          stickerKey,
          sentAt: formatTimeLabel(),
          sentAtMs: Date.now(),
          isOutgoing: true,
          status: 'sent',
        },
        () => postEmojiMessage(chatId, stickerGlyph, user?.id),
      );
    },
    [appendMessage, deliverMessage, user?.id],
  );

  const sendVoiceMessage = useCallback(
    (
      chatId: string,
      voice: { durationSec: number; uri?: string; mimeType?: string },
    ) => {
      const localUri = voice.uri;
      const optimistic: ChatMessage = {
        id: `pending-${Date.now()}`,
        type: 'voice',
        durationSec: voice.durationSec,
        mediaUrl: localUri || undefined,
        mimeType: voice.mimeType,
        sentAt: formatTimeLabel(),
        sentAtMs: Date.now(),
        isOutgoing: true,
        status: 'sent',
      };

      // No recording (microphone unavailable) or a chat that only exists on this device.
      if (!localUri || !/^\d+$/.test(chatId)) {
        appendMessage(chatId, { ...optimistic, id: `m-${Date.now()}` });
        return;
      }

      const fileName = voiceUploadName(voice.mimeType);
      const mimeType = baseMimeType(voice.mimeType, 'audio/mp4');
      deliverUpload(
        chatId,
        optimistic,
        async (onProgress) => {
          const file = await toUploadFile({ uri: localUri, fileName, mimeType });
          assertUploadSize(file, VOICE_MAX_BYTES, 'This voice message is too long to send.');
          return postAttachmentMessage(
            chatId,
            file,
            { type: 'voice', fileName, durationSec: voice.durationSec, onProgress },
            user?.id,
          );
        },
        // The server has it now: let go of the recording on this device.
        () => releaseVoiceRecording(localUri),
      );
    },
    [appendMessage, deliverUpload, user?.id],
  );

  const sendGroupPost = useCallback(
    async (chatId: string, input: GroupPostInput) => {
      if (!/^\d+$/.test(chatId)) {
        return;
      }
      const saved = await postGroupPost(chatId, input, user?.id);
      appendMessage(chatId, saved);
    },
    [appendMessage, user?.id],
  );

  const actOnMessage = useCallback(
    async (
      chatId: string,
      messageId: string,
      action: 'claim' | 'unclaim' | 'taken' | 'release' | 'vote' | 'close',
      choice?: string,
    ) => {
      if (!/^\d+$/.test(chatId)) {
        return;
      }
      const saved = await actOnGroupPost(chatId, messageId, action, choice, user?.id);
      setMessages((prev) => ({
        ...prev,
        [chatId]: (prev[chatId] ?? []).map((message) => (message.id === saved.id ? saved : message)),
      }));
      syncChatFromMessages(chatId, [
        ...((messagesRef.current[chatId] ?? []).filter((message) => message.id !== saved.id)),
        saved,
      ]);
    },
    [syncChatFromMessages, user?.id],
  );

  const sendMediaMessage = useCallback(
    (
      chatId: string,
      type: MessageType,
      media?: { fileName?: string; mediaUrl?: string; mimeType?: string; text?: string },
    ) => {
      if (type !== 'image' && type !== 'video' && type !== 'file') return;

      const optimistic: ChatMessage = {
        id: `pending-${Date.now()}`,
        type,
        text: media?.text,
        fileName: media?.fileName,
        mediaUrl: media?.mediaUrl,
        mimeType: media?.mimeType,
        sentAt: formatTimeLabel(),
        sentAtMs: Date.now(),
        isOutgoing: true,
        status: 'sent',
      };

      const localUri = media?.mediaUrl;
      if (!localUri || !/^\d+$/.test(chatId)) {
        appendMessage(chatId, {
          ...optimistic,
          id: `m-${Date.now()}`,
        });
        return;
      }

      if (type === 'image') {
        const fileName = media.fileName ?? 'image.jpg';
        deliverUpload(chatId, optimistic, async () => {
          const blob = await toUploadFile({
            uri: localUri,
            fileName,
            mimeType: media.mimeType ?? 'image/jpeg',
          });
          return postImageMessage(
            chatId,
            blob,
            {
              fileName,
              mimeType: media.mimeType ?? blob.type ?? 'image/jpeg',
              text: media.text,
            },
            user?.id,
          );
        });
        return;
      }

      // Documents, and videos picked as documents: the server has no video
      // message type yet, so a video is delivered as a file to download.
      const fileName = media.fileName ?? 'file';
      deliverUpload(chatId, { ...optimistic, type: 'file' }, async (onProgress) => {
        const file = await toUploadFile({
          uri: localUri,
          fileName,
          mimeType: baseMimeType(media.mimeType, 'application/octet-stream'),
        });
        assertUploadSize(file, FILE_MAX_BYTES, 'This file is too large. The limit is 20 MB.');
        return postAttachmentMessage(
          chatId,
          file,
          { type: 'file', fileName, text: media.text, onProgress },
          user?.id,
        );
      });
    },
    [appendMessage, deliverUpload, user?.id],
  );

  const deleteMessage = useCallback(
    (chatId: string, messageId: string, forEveryone?: boolean) => {
      const scope = forEveryone ? 'everyone' : 'me';
      deletedMessageIdsRef.current.add(messageId);
      retrySendsRef.current.delete(messageId);
      setMessages((prev) => {
        const remaining = (prev[chatId] ?? []).filter((message) => message.id !== messageId);
        updateChat(chatId, { preview: previewFromMessages(remaining) });
        return { ...prev, [chatId]: remaining };
      });

      if (isOrderAssistantChat(chatId) || !/^\d+$/.test(chatId) || !/^\d+$/.test(messageId)) {
        return;
      }

      void deleteChatMessage(chatId, messageId, scope).catch(() => {
        deletedMessageIdsRef.current.delete(messageId);
        void refreshMessagesForChat(chatId);
      });
    },
    [refreshMessagesForChat, updateChat],
  );

  const starMessage = useCallback((chatId: string, messageId: string) => {
    setMessages((prev) => ({
      ...prev,
      [chatId]: (prev[chatId] ?? []).map((message) =>
        message.id === messageId ? { ...message, starred: true } : message,
      ),
    }));
  }, []);

  const unstarMessage = useCallback((chatId: string, messageId: string) => {
    setMessages((prev) => ({
      ...prev,
      [chatId]: (prev[chatId] ?? []).map((message) =>
        message.id === messageId ? { ...message, starred: false } : message,
      ),
    }));
  }, []);

  const setDisappearingTimer = useCallback((chatId: string, seconds: number | null | 'inherit') => {
    setDisappearingOverrides((prev) => setStoredDisappearingOverride(prev, chatId, seconds));
  }, []);

  const toggleSecretChat = useCallback(
    (chatId: string) => {
      const chat = getChat(chatId);
      if (!chat) return;
      updateChat(chatId, { isSecret: !chat.isSecret });
    },
    [getChat, updateChat],
  );

  const value = useMemo(
    () => ({
      chats: sortedChats,
      lists,
      labels,
      preferences,
      messagesFor,
      getChat,
      activeFilter,
      setActiveFilter,
      filteredChats,
      archivedChats,
      hiddenChats,
      blockedChats,
      selectedChatIds,
      bulkMode,
      setBulkMode,
      toggleSelectChat,
      clearSelection,
      pinChat,
      unpinChat,
      archiveChat,
      unarchiveChat,
      muteChat,
      unmuteChat,
      markChatRead,
      markChatUnread,
      favoriteChat,
      unfavoriteChat,
      blockChat,
      blockSender,
      unblockChat,
      lockChat,
      unlockChat,
      hideChat,
      unhideChat,
      deleteChat,
      clearChat,
      addChatToList,
      removeChatFromList,
      createList,
      deleteList,
      muteList,
      unmuteList,
      addLabelToChat,
      removeLabelFromChat,
      createLabel,
      updateLabel,
      deleteLabel,
      setLabelsEnabled,
      setListsEnabled,
      setSwipeRight,
      setSwipeLeft,
      setHiddenChatsPin,
      setChatLockPin,
      verifyHiddenPin,
      verifyLockPin,
      applySwipeAction,
      bulkPin,
      bulkArchive,
      bulkMute,
      bulkDelete,
      bulkMarkRead,
      openChat,
      refreshConversations,
      startDirectMessage,
      startGroupConversation,
      ensureConversationLoaded,
      ensureMessagesLoaded,
      refreshMessagesForChat,
      refreshTypingForChat,
      signalComposerTyping,
      isChatTyping,
      typingLabelNames,
      conversationsLoading,
      createBroadcast,
      addBroadcastMember,
      removeBroadcastMember,
      sendTextMessage,
      sendEmojiMessage,
      sendStickerMessage,
      sendVoiceMessage,
      retryMessage,
      sendMediaMessage,
      sendGroupPost,
      actOnMessage,
      getChatDraft,
      getChatDraftUpdatedAt,
      setChatDraft,
      clearChatDraft,
      deleteMessage,
      starMessage,
      unstarMessage,
      setDefaultDisappearingTimer,
      setDisappearingTimer,
      getEffectiveDisappearingTimer,
      toggleSecretChat,
      emojiGrid: EMOJI_GRID,
      stickerEmoji: STICKER_EMOJI,
    }),
    [
      sortedChats,
      lists,
      labels,
      preferences,
      messagesFor,
      getChat,
      activeFilter,
      filteredChats,
      archivedChats,
      hiddenChats,
      blockedChats,
      selectedChatIds,
      bulkMode,
      toggleSelectChat,
      clearSelection,
      pinChat,
      unpinChat,
      archiveChat,
      unarchiveChat,
      muteChat,
      unmuteChat,
      markChatRead,
      markChatUnread,
      favoriteChat,
      unfavoriteChat,
      blockChat,
      blockSender,
      unblockChat,
      lockChat,
      unlockChat,
      hideChat,
      unhideChat,
      deleteChat,
      clearChat,
      addChatToList,
      removeChatFromList,
      createList,
      deleteList,
      muteList,
      unmuteList,
      addLabelToChat,
      removeLabelFromChat,
      createLabel,
      updateLabel,
      deleteLabel,
      setLabelsEnabled,
      setListsEnabled,
      setSwipeRight,
      setSwipeLeft,
      setHiddenChatsPin,
      setChatLockPin,
      verifyHiddenPin,
      verifyLockPin,
      applySwipeAction,
      bulkPin,
      bulkArchive,
      bulkMute,
      bulkDelete,
      bulkMarkRead,
      openChat,
      refreshConversations,
      startDirectMessage,
      startGroupConversation,
      ensureConversationLoaded,
      ensureMessagesLoaded,
      refreshMessagesForChat,
      refreshTypingForChat,
      signalComposerTyping,
      isChatTyping,
      typingLabelNames,
      conversationsLoading,
      createBroadcast,
      addBroadcastMember,
      removeBroadcastMember,
      sendTextMessage,
      sendEmojiMessage,
      sendStickerMessage,
      sendVoiceMessage,
      retryMessage,
      sendMediaMessage,
      sendGroupPost,
      actOnMessage,
      getChatDraft,
      getChatDraftUpdatedAt,
      setChatDraft,
      clearChatDraft,
      deleteMessage,
      starMessage,
      unstarMessage,
      setDefaultDisappearingTimer,
      setDisappearingTimer,
      getEffectiveDisappearingTimer,
      toggleSecretChat,
    ],
  );

  return <ChatContext.Provider value={value}>{children}</ChatContext.Provider>;
}

export function useChat(): ChatContextValue {
  const context = useContext(ChatContext);
  if (!context) {
    throw new Error('useChat must be used within ChatProvider');
  }
  return context;
}
