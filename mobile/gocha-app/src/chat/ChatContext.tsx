import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useRef,
  useState,
  useSyncExternalStore,
  type ReactNode,
} from 'react';
import { AppState, Platform } from 'react-native';

import {
  readStoredDisappearingOverrides,
  setStoredDisappearingOverride,
  writeStoredDisappearingOverrides,
  withDisappearingOverrides,
} from './chatDisappearingStore';
import {
  cacheChatFlags,
  cacheOneChatFlags,
  chatFlagsFromRecord,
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
import { EMOJI_GRID, STICKER_EMOJI } from './seedData';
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
  mapMessageRecord,
  previewForMessage,
  previewFromMessages,
} from './messageMapping';
import { MessageStore } from './messageStore';
import { TypingStore } from './typingStore';
import { ChatSync } from './chatSync';
import {
  acknowledgeDelivery,
  loadChatTyping,
  loadConversation,
  loadConversationPages,
  loadMessagePage,
  mapConversationRecord,
  mergeConversationLists,
  upsertConversationRows,
  markChatReadOnServer,
  actOnGroupPost,
  deleteChatMessage,
  openDirectConversation,
  openBusinessConversation,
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
  fetchAppMeta,
  fetchConversation,
  unblockUser,
  type GroupPostInput,
  type UploadProgressHandler,
} from '../api/client';
import { authorizeRealtimeChannel, fetchBlockedUserIds } from '../api/chatSyncApi';
import { loadPusherClient } from '../realtime/pusherClient';
import { parseRealtimeConfig } from '../realtime/realtimeConfig';
import { UserSocket } from '../realtime/userSocket';
import { emitCallEvent, setCallSocketLive } from '../calls/callEvents';
import { formatActivityLabel, formatClockTime } from '../utils/formatDateTime';
import { sendGochaAiMessage } from './gochaAiApi';
import {
  createGochaAiChat,
  createGochaAiWelcomeMessages,
  isGochaAiChat,
  GOCHA_AI_NAME,
} from './gochaAiChat';
import { useAuth } from '../context/AuthContext';
import { newestIncomingRow, type IncomingMessageNotice } from '../notifications/messageBanner';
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
  /** Start or reopen the chat with a business listing (3-02); resolves to the chat id. */
  startBusinessChat: (listingId: number) => Promise<string>;
  startGroupConversation: (name: string, participantUserIds: number[]) => Promise<string>;
  createBroadcast: (name: string, participantUserIds: number[]) => Promise<string>;
  addBroadcastMember: (chatId: string, userId: number) => Promise<void>;
  removeBroadcastMember: (chatId: string, userId: number) => Promise<void>;
  ensureConversationLoaded: (chatId: string) => Promise<boolean>;
  ensureMessagesLoaded: (chatId: string) => Promise<void>;
  refreshMessagesForChat: (chatId: string) => Promise<void>;
  refreshTypingForChat: (chatId: string) => Promise<void>;
  /**
   * A chat screen tells the provider it is showing (or stopped showing) a chat.
   * Realtime events for an open chat are applied at once and mark it read.
   */
  setChatOpen: (chatId: string, open: boolean) => void;
  /** A photo, voice note or file failed to load: its signed link may have expired. */
  refreshExpiredMedia: (chatId: string, mediaUrl?: string | null) => void;
  /** Reads the chat again now, after any read in flight (3-11: an order card after its button). */
  refreshChatNow: (chatId: string) => Promise<void>;
  signalComposerTyping: (chatId: string, active: boolean) => void;
  /** Not reactive: read at call time. Screens use `useChatTyping`. */
  isChatTyping: (chatId: string) => boolean;
  typingLabelNames: (chatId: string) => string[];
  conversationsLoading: boolean;
  /** The account whose conversations `chats` holds (null before the first load). */
  chatsAccountId: number | null;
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
  /**
   * A group-post action (claim, vote, ...). `action` is the card's action id;
   * the server validates it. `selected` makes a vote explicit (2-05).
   */
  actOnMessage: (
    chatId: string,
    messageId: string,
    action: string,
    choice?: string,
    selected?: boolean,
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

/** Whether the realtime socket is connected and subscribed. */
class LiveFlag {
  private value = false;
  private listeners = new Set<() => void>();

  get = (): boolean => this.value;

  set(value: boolean): void {
    if (this.value !== value) {
      this.value = value;
      this.listeners.forEach((listener) => listener());
    }
  }

  subscribe = (listener: () => void): (() => void) => {
    this.listeners.add(listener);
    return () => {
      this.listeners.delete(listener);
    };
  };
}

type IncomingListener = (notice: IncomingMessageNotice, openChatIds: string[]) => void;

/** New incoming messages for the active account, for the in-app banner. */
class IncomingFeed {
  private listeners = new Set<IncomingListener>();

  /** Chats on screen, with how many screens show each. ChatProvider writes it. */
  readonly openChats = new Map<string, number>();

  /** When the last complete conversation list was applied (0: never). */
  listRefreshedAt = 0;

  emit(notice: IncomingMessageNotice): void {
    const open = [...this.openChats.keys()];
    this.listeners.forEach((listener) => listener(notice, open));
  }

  subscribe(listener: IncomingListener): () => void {
    this.listeners.add(listener);
    return () => {
      this.listeners.delete(listener);
    };
  }
}

type ChatStores = {
  messages: MessageStore;
  typing: TypingStore;
  live: LiveFlag;
  incoming: IncomingFeed;
};

/**
 * Messages, typing and the socket state live outside ChatContext's value, so a
 * new message, a receipt or a typing change redraws only the screens that
 * subscribed to that chat.
 */
const ChatStoresContext = createContext<ChatStores | null>(null);

/** While the socket is live, REST polling is only a slow safety net. */
const LIVE_LIST_FULL_PASS_MS = 10 * 60_000;
/**
 * The API allows 60 requests a minute per user. In a busy group every incoming
 * message asks to mark the chat read; these are collapsed into one call at the
 * end of each gap (12 a minute at most), leaving the budget for sends.
 */
const MARK_READ_MIN_GAP_MS = 5_000;
/** A socket that keeps reconnecting gets one catch-up per gap, not one per reconnect. */
const CATCH_UP_MIN_GAP_MS = 10_000;
const DELIVERY_ACK_MIN_GAP_MS = 4_000;
/** The Gocha AI chat's entry in the typing store. */
const ASSISTANT_TYPING_ID = 0;

/**
 * Runs `run` at once, then at most once per `gapMs`: calls made in between
 * collapse into one run at the end of the gap.
 */
function makeThrottle(gapMs: number) {
  const state = new Map<string, { last: number; timer: ReturnType<typeof setTimeout> | null }>();
  const pending = new Map<string, () => void>();
  return {
    run(key: string, run: () => void): void {
      const entry = state.get(key) ?? { last: 0, timer: null };
      state.set(key, entry);
      pending.set(key, run);
      if (entry.timer) {
        return;
      }
      const wait = entry.last + gapMs - Date.now();
      if (wait <= 0) {
        entry.last = Date.now();
        run();
        return;
      }
      entry.timer = setTimeout(() => {
        entry.timer = null;
        entry.last = Date.now();
        run();
      }, wait);
    },
    /** Runs a pending trailing call now, if there is one. */
    flush(key: string): void {
      const entry = state.get(key);
      if (!entry?.timer) {
        return;
      }
      clearTimeout(entry.timer);
      entry.timer = null;
      entry.last = Date.now();
      pending.get(key)?.();
    },
    clear(): void {
      state.forEach((entry) => entry.timer && clearTimeout(entry.timer));
      state.clear();
      pending.clear();
    },
  };
}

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
  const gochaAiChat = useMemo(() => createGochaAiChat(), []);
  const gochaAiMessages = useMemo(() => createGochaAiWelcomeMessages(), []);
  const [chats, setChats] = useState<ChatRecord[]>([gochaAiChat]);
  const stores = useMemo<ChatStores>(() => {
    const messages = new MessageStore();
    messages.reset({ [gochaAiChat.id]: gochaAiMessages });
    return { messages, typing: new TypingStore(), live: new LiveFlag(), incoming: new IncomingFeed() };
  }, [gochaAiChat, gochaAiMessages]);
  const store = stores.messages;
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
  /** The account `chats` belongs to; it changes together with the list. */
  const [chatsAccountId, setChatsAccountId] = useState<number | null>(null);
  const chatsRef = useRef(chats);
  chatsRef.current = chats;
  const userIdRef = useRef<number | null>(user?.id ?? null);
  userIdRef.current = user?.id ?? null;
  /** Chats a screen is showing right now, with how many screens show each. */
  const openChats = stores.incoming.openChats;
  /** People this account blocked: their typing is never shown. */
  const blockedUserIdsRef = useRef(new Set<number>());
  /** The account whose list has loaded once: later loads can show a banner for new messages. */
  const listBaselineRef = useRef<number | null>(null);
  /** When the whole list was last fetched, and the newest activity it held. */
  const listSyncRef = useRef<{ fullAt: number; newestActivityAt: number | null }>({
    fullAt: 0,
    newestActivityAt: null,
  });
  const markReadThrottle = useMemo(() => makeThrottle(MARK_READ_MIN_GAP_MS), []);
  const deliveryAckThrottle = useMemo(() => makeThrottle(DELIVERY_ACK_MIN_GAP_MS), []);
  /** Set below; the sync controller is created once and calls the latest handlers. */
  const syncHandlersRef = useRef<{
    onMessagesChanged: (chatId: string, added: ChatMessage[]) => void;
    applyMessageToRow: (chatId: string, message: ChatMessage, countUnread: boolean) => boolean;
    markRead: (chatId: string) => void;
    onIncoming: (chatId: string, message: ChatMessage) => void;
    refreshConversation: (chatId: string) => void;
    removeConversation: (chatId: string) => void;
  } | null>(null);
  const sync = useMemo(
    () =>
      new ChatSync({
        store: stores.messages,
        typing: stores.typing,
        fetchPage: (chatId, query) => loadMessagePage(chatId, query, userIdRef.current),
        mapMessage: (record) => mapMessageRecord(record, userIdRef.current),
        openChatIds: () => [...openChats.keys()],
        isBlockedUser: (userId) => blockedUserIdsRef.current.has(userId),
        onMessagesChanged: (chatId, added) =>
          syncHandlersRef.current?.onMessagesChanged(chatId, added),
        applyMessageToRow: (chatId, message, countUnread) =>
          syncHandlersRef.current?.applyMessageToRow(chatId, message, countUnread) ?? true,
        markRead: (chatId) => syncHandlersRef.current?.markRead(chatId),
        acknowledgeDelivery: () =>
          deliveryAckThrottle.run('all', () => {
            void acknowledgeDelivery().catch(() => undefined);
          }),
        onIncoming: (chatId, message) => syncHandlersRef.current?.onIncoming(chatId, message),
        refreshConversation: (chatId) => syncHandlersRef.current?.refreshConversation(chatId),
        removeConversation: (chatId) => syncHandlersRef.current?.removeConversation(chatId),
      }),
    [deliveryAckThrottle, stores],
  );
  const [activeFilter, setActiveFilter] = useState<ChatFilterId | string>('all');
  const [selectedChatIds, setSelectedChatIds] = useState<string[]>([]);
  const [bulkMode, setBulkMode] = useState(false);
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

  const runListRefresh = useCallback(async () => {
    if (userIdRef.current === null) {
      setChats([gochaAiChat]);
      store.reset({ [gochaAiChat.id]: gochaAiMessages });
      sync.reset();
      return;
    }

    const isFirstLoad = chatsRef.current.filter((chat) => !isGochaAiChat(chat.id)).length === 0;
    if (isFirstLoad) {
      setConversationsLoading(true);
    }
    try {
      // Row changes that arrive by socket during the fetch wait until it is applied.
      await sync.trackListRefresh(async () => {
        const existing = chatsRef.current.filter((chat) => !isGochaAiChat(chat.id));
        const idsAtFetchStart = new Set(chatsRef.current.map((chat) => chat.id));
        const listUserId = userIdRef.current;
        // While the socket is live, events keep the rows current, so the slow
        // safety poll only looks at recently active chats. Anything else
        // (first load, catch-up, no socket) reads the whole list as before.
        const listSync = listSyncRef.current;
        const recentOnly =
          sync.isLive() &&
          listSync.newestActivityAt !== null &&
          Date.now() - listSync.fullAt < LIVE_LIST_FULL_PASS_MS;
        const result = await loadConversationPages(
          existing,
          readCachedChatFlags(listUserId),
          recentOnly ? listSync.newestActivityAt : null,
        );
        if (userIdRef.current !== listUserId) {
          // The account changed while the request was in flight.
          return;
        }
        if (result.complete) {
          listSync.fullAt = Date.now();
          stores.incoming.listRefreshedAt = listSync.fullAt;
        }
        if (result.newestActivityAt !== null) {
          listSync.newestActivityAt = Math.max(
            listSync.newestActivityAt ?? 0,
            result.newestActivityAt,
          );
        }
        // Mute, hidden and locked come from the server with each chat. A change
        // the user made that is still being saved wins over this older answer.
        const apiChats = withPendingChatFlags(listUserId, result.chats);
        // Without a socket this is how a new message elsewhere is noticed.
        const incomingRow =
          listUserId !== null && listBaselineRef.current === listUserId && !sync.isLive()
            ? newestIncomingRow(chatsRef.current, apiChats, {
                openChatIds: [...openChats.keys()],
                now: Date.now(),
              })
            : null;
        listBaselineRef.current = listUserId;
        cacheChatFlags(
          listUserId,
          result.complete
            ? apiChats
            : upsertConversationRows(chatsRef.current, apiChats).filter((chat) =>
                /^\d+$/.test(chat.id),
              ),
        );
        setChats((prev) => {
          const next = result.complete
            ? mergeConversationLists(gochaAiChat, apiChats, prev, idsAtFetchStart)
            : upsertConversationRows(prev, apiChats);
          chatsRef.current = next;
          return next;
        });
        if (incomingRow && listUserId !== null) {
          stores.incoming.emit({
            accountId: listUserId,
            chatId: incomingRow.id,
            key: `${incomingRow.id}:${incomingRow.lastActivityAt}`,
            preview: incomingRow.preview,
            chat: incomingRow,
          });
        }
      });
    } catch {
      // Transient failure; keep the current list and let the next poll retry.
    } finally {
      if (isFirstLoad) {
        setConversationsLoading(false);
      }
    }
  }, [gochaAiChat, gochaAiMessages, store, stores, sync]);

  /**
   * One list fetch at a time per account: a caller that arrives while one is
   * running gets that one. `afterRunning` is for catch-up, which needs a fetch
   * that began after the socket subscribed: it runs once more when the
   * current one ends (again shared by everyone who asks meanwhile).
   */
  const listRefreshRef = useRef<{
    userId: number | null;
    promise: Promise<void>;
    again: Promise<void> | null;
  } | null>(null);
  const startListRefresh = useCallback(
    (afterRunning: boolean): Promise<void> => {
      const userId = userIdRef.current;
      const running = listRefreshRef.current;
      if (running && running.userId === userId) {
        if (!afterRunning) {
          return running.promise;
        }
        running.again ??= running.promise.then(() =>
          userIdRef.current === userId ? startListRefreshRef.current(false) : undefined,
        );
        return running.again;
      }
      const entry: NonNullable<typeof listRefreshRef.current> = {
        userId,
        promise: Promise.resolve(),
        again: null,
      };
      listRefreshRef.current = entry;
      entry.promise = runListRefresh().finally(() => {
        if (listRefreshRef.current === entry) {
          listRefreshRef.current = null;
        }
      });
      return entry.promise;
    },
    [runListRefresh],
  );
  const startListRefreshRef = useRef(startListRefresh);
  startListRefreshRef.current = startListRefresh;
  const refreshConversations = useCallback(() => startListRefresh(false), [startListRefresh]);

  useEffect(() => {
    // Chats and messages are viewer-relative (isOutgoing, "You:" previews,
    // unread counts). When the signed-in user changes, the previous account's
    // cache must be dropped entirely, not refreshed in place.
    const freshChats = [gochaAiChat];
    chatsRef.current = freshChats;
    listSyncRef.current = { fullAt: 0, newestActivityAt: null };
    listBaselineRef.current = null;
    blockedUserIdsRef.current = new Set();
    markReadThrottle.clear();
    deliveryAckThrottle.clear();
    store.reset({ [gochaAiChat.id]: gochaAiMessages });
    sync.reset();
    stores.incoming.listRefreshedAt = 0;
    setChats(freshChats);
    setChatsAccountId(user?.id ?? null);
    void refreshConversations();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [user?.id, refreshConversations, gochaAiChat, gochaAiMessages]);

  const insertChat = useCallback(
    (chat: ChatRecord) => {
      const prev = chatsRef.current;
      const assistant = prev.find((item) => isGochaAiChat(item.id)) ?? gochaAiChat;
      const rest = prev.filter(
        (item) => !isGochaAiChat(item.id) && item.id !== chat.id,
      );
      const next = [assistant, chat, ...rest];
      chatsRef.current = next;
      setChats(next);
      store.ensure(chat.id);
    },
    [gochaAiChat, store],
  );

  const startDirectMessage = useCallback(
    async (userId: number) => {
      const chat = await openDirectConversation(userId);
      insertChat(chat);
      return chat.id;
    },
    [insertChat],
  );

  const startBusinessChat = useCallback(
    async (listingId: number) => {
      const chat = await openBusinessConversation(listingId);
      // Reopening keeps the row (and its local pins, lists, labels) as it is.
      if (!chatsRef.current.some((item) => item.id === chat.id)) {
        insertChat(chat);
      }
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
      if (isGochaAiChat(chatId) || !/^\d+$/.test(chatId)) {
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
    setChats((prev) => {
      const chat = prev.find((item) => item.id === chatId);
      const keys = Object.keys(patch) as (keyof ChatRecord)[];
      if (!chat || keys.every((key) => chat[key] === patch[key])) {
        // Nothing to change: keep the list as it is so no consumer redraws.
        return prev;
      }
      return prev.map((item) => (item.id === chatId ? { ...item, ...patch } : item));
    });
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

  /** Tells the server the chat was read, at most once per short interval. */
  const markReadSoon = useCallback(
    (chatId: string) => {
      updateChat(chatId, { unreadCount: 0, markedUnread: false });
      const userId = userIdRef.current;
      markReadThrottle.run(chatId, () => {
        // A delayed call after the chat was closed would mark unseen messages read.
        if (userIdRef.current === userId && openChats.has(chatId)) {
          void markChatReadOnServer(chatId).catch(() => undefined);
        }
      });
    },
    [markReadThrottle, updateChat],
  );

  const removeConversationLocally = useCallback(
    (chatId: string) => {
      setChats((prev) => {
        const next = prev.filter((chat) => chat.id !== chatId);
        chatsRef.current = next;
        return next;
      });
      store.deleteChat(chatId);
    },
    [store],
  );

  /** Refetch one list row (after `conversation.updated`). Calls for the same chat collapse. */
  const rowRefreshesRef = useRef(new Map<string, { again: boolean }>());
  const refreshConversationRow = useCallback(
    (chatId: string) => {
      const running = rowRefreshesRef.current.get(chatId);
      if (running) {
        running.again = true;
        return;
      }
      const entry = { again: false };
      rowRefreshesRef.current.set(chatId, entry);
      const userId = userIdRef.current;
      void fetchConversation(Number(chatId))
        .then((record) => {
          if (userIdRef.current !== userId) {
            return;
          }
          setChats((prev) => {
            const existing = prev.find((chat) => chat.id === chatId);
            const [row] = withPendingChatFlags(userId, [
              mapConversationRecord(record, existing, readCachedChatFlags(userId)[chatId]),
            ]);
            // The server's row is the truth for these two, even if it is not newer.
            const mapped = { ...row, unreadCount: record.unreadCount, preview: record.preview };
            const next = existing
              ? prev.map((chat) => (chat.id === chatId ? mapped : chat))
              : upsertConversationRows(prev, [mapped]);
            chatsRef.current = next;
            return next;
          });
          store.ensure(chatId);
          const flags = chatFlagsFromRecord(record);
          if (flags) {
            cacheOneChatFlags(userId, chatId, flags);
          }
        })
        .catch((error: unknown) => {
          // No longer a member (or the chat is gone): drop the row. Anything
          // else is transient and the next list refresh repairs it.
          if (
            userIdRef.current === userId &&
            error instanceof ApiError &&
            (error.status === 403 || error.status === 404)
          ) {
            removeConversationLocally(chatId);
          }
        })
        .finally(() => {
          rowRefreshesRef.current.delete(chatId);
          if (entry.again && userIdRef.current === userId) {
            refreshConversationRow(chatId);
          }
        });
    },
    [removeConversationLocally, store],
  );

  syncHandlersRef.current = {
    onMessagesChanged: (chatId, added) => {
      syncChatFromMessages(chatId, store.get(chatId));
      // A new incoming message in a chat that is on screen has been seen.
      if (openChats.has(chatId) && added.some((message) => !message.isOutgoing)) {
        markReadSoon(chatId);
      }
    },
    applyMessageToRow: (chatId, message, countUnread) => {
      const chat = chatsRef.current.find((item) => item.id === chatId);
      if (!chat) {
        return false;
      }
      const activityAt = message.sentAtMs ?? Date.now();
      setChats((prev) =>
        prev.map((item) => {
          if (item.id !== chatId) {
            return item;
          }
          const newer = activityAt >= item.lastActivityAt;
          return {
            ...item,
            ...(newer
              ? {
                  preview: listPreviewForMessage(message),
                  dateLabel: activityDateLabel(activityAt),
                  lastActivityAt: activityAt,
                }
              : {}),
            unreadCount: message.isOutgoing
              ? 0
              : item.unreadCount + (countUnread ? 1 : 0),
          };
        }),
      );
      return true;
    },
    markRead: markReadSoon,
    onIncoming: (chatId, message) => {
      const accountId = userIdRef.current;
      if (
        accountId === null ||
        (message.senderUserId != null && blockedUserIdsRef.current.has(message.senderUserId))
      ) {
        return;
      }
      stores.incoming.emit({
        accountId,
        chatId,
        key: message.id,
        preview: previewForMessage(message),
        senderName: message.senderName,
        outgoing: message.isOutgoing,
      });
    },
    refreshConversation: refreshConversationRow,
    removeConversation: removeConversationLocally,
  };

  const ensureMessagesLoaded = useCallback(
    async (chatId: string) => {
      if (isGochaAiChat(chatId)) return;
      if (!/^\d+$/.test(chatId)) return;
      // Live and fetched under this subscription: events keep it current.
      if (sync.isFresh(chatId)) return;
      // No socket: one load, then the polls keep it current (as before).
      if (!sync.isLive() && sync.hasLoaded(chatId)) return;
      await sync.syncChat(chatId);
    },
    [sync],
  );

  const refreshMessagesForChat = useCallback(
    async (chatId: string) => {
      if (isGochaAiChat(chatId)) return;
      if (!/^\d+$/.test(chatId)) return;
      await sync.syncChat(chatId);
    },
    [sync],
  );

  /**
   * Media links are signed and expire after a few hours. When one fails to
   * load, refetch the chat's page once per link and take the fresh links.
   */
  const refreshedMediaRef = useRef(new Set<string>());
  const refreshExpiredMedia = useCallback(
    (chatId: string, mediaUrl?: string | null) => {
      if (isGochaAiChat(chatId) || !/^\d+$/.test(chatId)) return;
      if (!mediaUrl || !/^https?:/i.test(mediaUrl)) return;
      if (refreshedMediaRef.current.has(mediaUrl)) return;
      refreshedMediaRef.current.add(mediaUrl);
      void sync.syncChat(chatId, { force: true, wide: true });
    },
    [sync],
  );

  const refreshChatNow = useCallback(
    async (chatId: string) => {
      if (isGochaAiChat(chatId) || !/^\d+$/.test(chatId)) return;
      await sync.syncChat(chatId, { force: true });
    },
    [sync],
  );

  const setChatOpen = useCallback(
    (chatId: string, open: boolean) => {
      const count = (openChats.get(chatId) ?? 0) + (open ? 1 : -1);
      if (count > 0) {
        openChats.set(chatId, count);
      } else {
        // Send a held mark-read now, while the chat still counts as open.
        markReadThrottle.flush(chatId);
        openChats.delete(chatId);
        // The assistant's "typing…" belongs to its pending reply, not to the socket.
        if (!isGochaAiChat(chatId)) {
          stores.typing.clearChat(chatId);
        }
      }
    },
    [markReadThrottle, stores],
  );

  const refreshTypingForChat = useCallback(
    async (chatId: string) => {
      if (isGochaAiChat(chatId) || !/^\d+$/.test(chatId)) {
        return;
      }
      // The socket delivers typing; the poll is only the fallback.
      if (sync.isLive()) {
        return;
      }

      try {
        const typing = await loadChatTyping(chatId);
        if (!sync.isLive()) {
          stores.typing.replace(
            chatId,
            typing.filter((entry) => !blockedUserIdsRef.current.has(entry.userId)),
          );
        }
      } catch {
        // Transient failure; the next poll retries.
      }
    },
    [stores, sync],
  );

  const clearComposerTypingTimers = useCallback((chatId: string) => {
    const debounce = typingDebounceRef.current.get(chatId);
    if (debounce) {
      clearTimeout(debounce);
      typingDebounceRef.current.delete(chatId);
    }
  }, []);

  const signalComposerTyping = useCallback(
    (chatId: string, active: boolean) => {
      if (isGochaAiChat(chatId) || !/^\d+$/.test(chatId)) {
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

  const setAssistantTypingForChat = useCallback(
    (chatId: string, typing: boolean) => {
      stores.typing.set(chatId, ASSISTANT_TYPING_ID, GOCHA_AI_NAME, typing, null);
    },
    [stores],
  );

  const isChatTyping = useCallback(
    (chatId: string) => stores.typing.namesFor(chatId).length > 0,
    [stores],
  );

  const typingLabelNames = useCallback(
    (chatId: string) => stores.typing.namesFor(chatId),
    [stores],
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

  // Not reactive: screens that show messages subscribe with `useChatMessages`.
  const messagesFor = useCallback(
    (chatId: string) => filterExpiredMessages(store.get(chatId)),
    [store],
  );

  useEffect(() => {
    store.purgeExpired(expiryTick);
  }, [expiryTick, store]);

  const sortedChats = useMemo(() => {
    return [...resolvedChats].sort((a, b) => {
      if (isGochaAiChat(a.id)) return -1;
      if (isGochaAiChat(b.id)) return 1;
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
    } else if (activeFilter === 'customers') {
      // Business inbox (3-02): chats customers started with the owner's business.
      pool = pool.filter((chat) => chat.businessRole === 'owner');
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
      if (isGochaAiChat(chatId)) return;
      updateChat(chatId, { pinned: true });
    },
    [updateChat],
  );
  const unpinChat = useCallback(
    (chatId: string) => {
      if (isGochaAiChat(chatId)) return;
      updateChat(chatId, { pinned: false });
    },
    [updateChat],
  );
  const archiveChat = useCallback((chatId: string) => updateChat(chatId, { archived: true }), [updateChat]);
  const unarchiveChat = useCallback((chatId: string) => updateChat(chatId, { archived: false }), [updateChat]);
  const markChatRead = useCallback(
    (chatId: string) => {
      updateChat(chatId, { unreadCount: 0, markedUnread: false });
      if (!isGochaAiChat(chatId) && /^\d+$/.test(chatId)) {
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
      const setBlockedId = (value: boolean) => {
        if (value) {
          blockedUserIdsRef.current.add(otherUserId);
        } else {
          blockedUserIdsRef.current.delete(otherUserId);
        }
      };
      setBlockedId(blocked);
      // Blocking is enforced by the server for direct chats; undo the local
      // change if the request fails so the screen matches reality.
      (blocked ? blockUser(otherUserId) : unblockUser(otherUserId)).catch(() => {
        updateChat(chatId, { blocked: !blocked });
        setBlockedId(!blocked);
      });
    },
    [updateChat],
  );
  const blockChat = useCallback((chatId: string) => setChatBlocked(chatId, true), [setChatBlocked]);
  const blockSender = useCallback(
    async (chatId: string, userId: number) => {
      await blockUser(userId);
      blockedUserIdsRef.current.add(userId);
      stores.typing.set(chatId, userId, '', false, null);
      // The server stops returning their messages; drop the ones already shown.
      store.removeWhere(chatId, (message) => message.senderUserId === userId);
      await refreshMessagesForChat(chatId);
    },
    [refreshMessagesForChat, store, stores],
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
    if (isGochaAiChat(chatId)) return;
    setChats((prev) => prev.filter((chat) => chat.id !== chatId));
    store.deleteChat(chatId);
    setLists((prev) =>
      prev.map((list) => ({
        ...list,
        chatIds: list.chatIds.filter((id) => id !== chatId),
      })),
    );
  }, [store]);

  const clearChat = useCallback((chatId: string) => {
    // The store remembers cleared ids so background refreshes do not resurrect them.
    store.clearChat(chatId);
    updateChat(chatId, { preview: 'Messages cleared', unreadCount: 0 });
  }, [store, updateChat]);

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

  /**
   * Adds a message made on this device. `sending` marks one whose send is on
   * its way: its id is the client id until the server's copy replaces it.
   */
  const appendMessage = useCallback(
    (chatId: string, message: ChatMessage, sending = false) => {
      const storedMessage = message.isOutgoing ? decorateOutgoingMessage(chatId, message) : message;
      if (sending) {
        store.addOptimistic(chatId, storedMessage);
      } else {
        store.append(chatId, storedMessage);
      }
      updateChat(chatId, {
        preview: listPreviewForMessage(storedMessage),
        dateLabel: activityDateLabel(),
        lastActivityAt: Date.now(),
        ...(storedMessage.isOutgoing ? { unreadCount: 0 } : {}),
      });
    },
    [decorateOutgoingMessage, store, updateChat],
  );

  /**
   * Swaps an optimistic message for the saved server copy. The socket may have
   * echoed the same message already, or a refresh may have fetched it: the
   * store keeps one copy per id either way.
   */
  const commitSavedMessage = useCallback(
    (chatId: string, optimistic: ChatMessage, savedRecord: ChatMessage) => {
      store.resolveOptimistic(chatId, optimistic.id, savedRecord);
      const saved = savedRecord;
      updateChat(chatId, {
        preview: listPreviewForMessage(saved),
        dateLabel: activityDateLabel(saved.sentAtMs ?? Date.now()),
        lastActivityAt: saved.sentAtMs ?? Date.now(),
        unreadCount: 0,
      });
    },
    [store, updateChat],
  );

  const patchMessage = useCallback(
    (chatId: string, messageId: string, patch: Partial<ChatMessage>) => {
      store.patch(chatId, messageId, patch);
    },
    [store],
  );

  /** Uploads that failed and can be sent again, by the id of their unsent message. */
  const retrySendsRef = useRef(new Map<string, () => void>());

  /**
   * Appends an optimistic message, then reconciles it with the saved server
   * copy. When the send fails for a reason a retry can fix (no connection, a
   * rate limit, a server error) the bubble stays, marked as not sent with
   * "Try again". Only a refusal (blocked, not a member, invalid) removes it.
   */
  const deliverMessage = useCallback(
    (chatId: string, optimistic: ChatMessage, send: () => Promise<ChatMessage>) => {
      const attempt = () => {
        void send()
          .then((savedRecord) => {
            retrySendsRef.current.delete(optimistic.id);
            commitSavedMessage(chatId, optimistic, savedRecord);
          })
          .catch((error: unknown) => {
            const failure = describeSendFailure(error);
            if (failure.canRetry) {
              patchMessage(chatId, optimistic.id, { sendState: 'failed', ...failure });
              store.endSend(chatId, optimistic.id);
              retrySendsRef.current.set(optimistic.id, () => {
                store.beginSend(chatId, optimistic.id);
                patchMessage(chatId, optimistic.id, {
                  sendState: 'sending',
                  sendError: undefined,
                });
                attempt();
              });
              return;
            }
            retrySendsRef.current.delete(optimistic.id);
            store.removeWhere(chatId, (message) => message.id === optimistic.id);
            store.endSend(chatId, optimistic.id);
            updateChat(chatId, { preview: previewFromMessages(store.get(chatId)) });
            // The server refuses messages between blocked people; show the blocked state.
            if (error instanceof ApiError && error.body.code === 'USER_BLOCKED') {
              updateChat(chatId, { blocked: true });
            }
          });
      };

      appendMessage(chatId, optimistic, true);
      attempt();
    },
    [appendMessage, commitSavedMessage, patchMessage, store, updateChat],
  );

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
            store.endSend(chatId, optimistic.id);
            if (failure.canRetry) {
              retrySendsRef.current.set(optimistic.id, () => {
                store.beginSend(chatId, optimistic.id);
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

      appendMessage(chatId, { ...optimistic, sendState: 'sending', uploadProgress: 0 }, true);
      attempt();
    },
    [appendMessage, commitSavedMessage, patchMessage, store, updateChat],
  );

  const retryMessage = useCallback((_chatId: string, messageId: string) => {
    retrySendsRef.current.get(messageId)?.();
  }, []);

  const sendTextMessage = useCallback(
    (chatId: string, text: string, replyToId?: string) => {
      const trimmed = text.trim();
      if (!trimmed) return;

      if (isGochaAiChat(chatId)) {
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

        const priorMessages = store.get(chatId);
        setAssistantTypingForChat(chatId, true);
        void sendGochaAiMessage(trimmed, priorMessages)
          .then(({ reply, foundMessages, aiDrafts }) => {
            appendMessage(chatId, {
              id: `ai-${Date.now()}`,
              type: 'text',
              text: reply,
              sentAt: formatTimeLabel(),
              sentAtMs: Date.now(),
              isOutgoing: false,
              ...(foundMessages.length > 0 ? { foundMessages } : {}),
              ...(aiDrafts.length > 0 ? { aiDrafts } : {}),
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
    [appendMessage, deliverMessage, setAssistantTypingForChat, signalComposerTyping, store, user?.aiFeaturesEnabled, user?.id],
  );

  const sendEmojiMessage = useCallback(
    (chatId: string, emoji: string) => {
      if (isGochaAiChat(chatId) || !/^\d+$/.test(chatId)) {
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

      if (isGochaAiChat(chatId) || !/^\d+$/.test(chatId)) {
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
      // The socket may have delivered the same post already: one copy per id.
      store.upsert(chatId, [saved]);
      syncChatFromMessages(chatId, store.get(chatId));
    },
    [store, syncChatFromMessages, user?.id],
  );

  const actOnMessage = useCallback(
    async (
      chatId: string,
      messageId: string,
      action: string,
      choice?: string,
      selected?: boolean,
    ) => {
      if (!/^\d+$/.test(chatId)) {
        return;
      }
      let saved: ChatMessage;
      try {
        saved = await actOnGroupPost(chatId, messageId, action, choice, user?.id, selected);
      } catch (error) {
        // Refused (a stale card: taken, closed) or failed: reread the chat so
        // the card shows the server's state, then let the caller know.
        void sync.syncChat(chatId, { force: true });
        throw error;
      }
      if (store.get(chatId).some((message) => message.id === saved.id)) {
        store.upsert(chatId, [saved]);
      }
      syncChatFromMessages(chatId, store.get(chatId));
    },
    [store, sync, syncChatFromMessages, user?.id],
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
      retrySendsRef.current.delete(messageId);
      store.remove(chatId, messageId);
      store.endSend(chatId, messageId);
      updateChat(chatId, { preview: previewFromMessages(store.get(chatId)) });

      if (isGochaAiChat(chatId) || !/^\d+$/.test(chatId) || !/^\d+$/.test(messageId)) {
        return;
      }

      void deleteChatMessage(chatId, messageId, scope).catch(() => {
        store.allowAgain(messageId);
        void refreshMessagesForChat(chatId);
      });
    },
    [refreshMessagesForChat, store, updateChat],
  );

  const starMessage = useCallback(
    (chatId: string, messageId: string) => store.patch(chatId, messageId, { starred: true }),
    [store],
  );

  const unstarMessage = useCallback(
    (chatId: string, messageId: string) => store.patch(chatId, messageId, { starred: false }),
    [store],
  );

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

  /**
   * The realtime socket: one for the signed-in account, closed and reopened
   * when the account changes. It is only opened when the server publishes
   * where it is (`realtime` in /api/meta); otherwise the app polls as before.
   *
   * Session rule: nothing here can sign anyone out. A socket or channel-auth
   * failure means "not live" and the polling intervals take over.
   */
  useEffect(() => {
    if (accountId === null) {
      return;
    }
    let disposed = false;
    let socket: UserSocket | null = null;

    const catchUpThrottle = makeThrottle(CATCH_UP_MIN_GAP_MS);
    const catchUp = () => {
      // Subscribed: read the whole list again and refetch the chats on screen.
      // Their events are buffered until each fetch is applied. Runs at once,
      // then at most once per gap: reconnects in between share the run at the
      // end of it, which still starts after the latest subscription.
      catchUpThrottle.run('catch-up', () => {
        if (disposed || !sync.isLive()) {
          return;
        }
        listSyncRef.current.fullAt = 0;
        void sync.catchUp();
        void startListRefresh(true);
      });
    };

    const openSocket = async () => {
      if (socket || disposed) {
        return;
      }
      try {
        const config = parseRealtimeConfig((await fetchAppMeta()).realtime);
        if (!config || disposed || socket) {
          return;
        }
        // Only now is the socket library loaded: with realtime off it never is.
        const createClient = await loadPusherClient();
        if (disposed || socket) {
          return;
        }
        socket = new UserSocket({
          config,
          userId: accountId,
          authorize: authorizeRealtimeChannel,
          createClient,
          onEvent: (event, payload) => {
            if (!disposed) {
              sync.handleEvent(event, payload);
            }
          },
          onCallEvent: (event, payload) => {
            if (!disposed) {
              emitCallEvent(event, payload);
            }
          },
          onStatus: (status) => {
            if (disposed) {
              return;
            }
            const live = status === 'live';
            sync.setLive(live);
            stores.live.set(live);
            setCallSocketLive(live);
            if (live) {
              catchUp();
            }
          },
        });
        socket.start();
      } catch {
        // /api/meta failed: stay on polling; the next foreground tries again.
      }
    };
    void openSocket();

    void fetchBlockedUserIds()
      .then((ids) => {
        if (!disposed) {
          ids.forEach((id) => blockedUserIdsRef.current.add(id));
        }
      })
      .catch(() => undefined);

    const appState = AppState.addEventListener('change', (state) => {
      if (state === 'active') {
        if (socket) {
          socket.resume();
        } else {
          void openSocket();
        }
        // Back in front: reread the chat on screen now, whatever the socket is
        // doing. Signed media links held since before the pause may have
        // expired, and a browser tab that kept its socket gets no reconnect
        // catch-up.
        openChats.forEach((_count, chatId) => {
          void sync.syncChat(chatId, { force: true, wide: true });
        });
      } else if (state === 'background' && Platform.OS !== 'web') {
        // The OS suspends sockets in the background; a browser tab keeps its own.
        socket?.pause();
      }
    });

    const onOnline = () => socket?.resume();
    const canListen =
      typeof window !== 'undefined' && typeof window.addEventListener === 'function';
    if (canListen) {
      window.addEventListener('online', onOnline);
    }

    return () => {
      disposed = true;
      catchUpThrottle.clear();
      appState.remove();
      if (canListen) {
        window.removeEventListener('online', onOnline);
      }
      socket?.stop();
      sync.setLive(false);
      stores.live.set(false);
      setCallSocketLive(false);
    };
  }, [accountId, startListRefresh, stores, sync]);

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
      startBusinessChat,
      startGroupConversation,
      ensureConversationLoaded,
      ensureMessagesLoaded,
      refreshMessagesForChat,
      refreshTypingForChat,
      setChatOpen,
      refreshExpiredMedia,
      refreshChatNow,
      signalComposerTyping,
      isChatTyping,
      typingLabelNames,
      conversationsLoading,
      chatsAccountId,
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
      startBusinessChat,
      startGroupConversation,
      ensureConversationLoaded,
      ensureMessagesLoaded,
      refreshMessagesForChat,
      refreshTypingForChat,
      setChatOpen,
      refreshExpiredMedia,
      refreshChatNow,
      signalComposerTyping,
      isChatTyping,
      typingLabelNames,
      conversationsLoading,
      chatsAccountId,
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

  return (
    <ChatStoresContext.Provider value={stores}>
      <ChatContext.Provider value={value}>{children}</ChatContext.Provider>
    </ChatStoresContext.Provider>
  );
}

function useChatStores(): ChatStores {
  const stores = useContext(ChatStoresContext);
  if (!stores) {
    throw new Error('Chat hooks must be used within ChatProvider');
  }
  return stores;
}

/** The chat's messages. Redraws only when this chat's messages change. */
export function useChatMessages(chatId: string): ChatMessage[] {
  const { messages } = useChatStores();
  const list = useSyncExternalStore(
    useCallback((listener: () => void) => messages.subscribe(chatId, listener), [messages, chatId]),
    () => messages.get(chatId),
    () => messages.get(chatId),
  );
  return useMemo(() => filterExpiredMessages(list), [list]);
}

/** Names of the people typing in the chat. Redraws only when they change. */
export function useChatTyping(chatId: string): string[] {
  const { typing } = useChatStores();
  return useSyncExternalStore(
    useCallback((listener: () => void) => typing.subscribe(chatId, listener), [typing, chatId]),
    () => typing.namesFor(chatId),
    () => typing.namesFor(chatId),
  );
}

/**
 * True while the realtime socket is connected and subscribed. Screens poll
 * slowly then; when it is false they poll at the usual fast intervals.
 */
export function useRealtimeLive(): boolean {
  const { live } = useChatStores();
  return useSyncExternalStore(live.subscribe, live.get, live.get);
}

/**
 * Calls `listener` for each new incoming message of the active account in a
 * chat that is not on screen (socket), or seen in a list refresh (polling).
 */
export function useIncomingMessages(listener: IncomingListener): void {
  const { incoming } = useChatStores();
  const listenerRef = useRef(listener);
  listenerRef.current = listener;
  useEffect(
    () => incoming.subscribe((notice, openChatIds) => listenerRef.current(notice, openChatIds)),
    [incoming],
  );
}

/** When the last complete conversation list was applied (ms, 0: never). */
export function useListRefreshedAt(): () => number {
  const { incoming } = useChatStores();
  return useCallback(() => incoming.listRefreshedAt, [incoming]);
}

export function useChat(): ChatContextValue {
  const context = useContext(ChatContext);
  if (!context) {
    throw new Error('useChat must be used within ChatProvider');
  }
  return context;
}
