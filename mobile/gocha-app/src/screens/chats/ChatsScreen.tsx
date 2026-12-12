import { useEffect, useMemo, useRef, useState, useCallback, type ComponentRef } from 'react';
import { AppState, FlatList, Pressable, Text, TextInput, View, StyleSheet } from 'react-native';
import type { AppStateStatus } from 'react-native';
import { useFocusEffect, useNavigation } from '@react-navigation/native';
import type { BottomTabNavigationProp } from '@react-navigation/bottom-tabs';
import type { CompositeNavigationProp } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import Ionicons from '@expo/vector-icons/Ionicons';

import {
  AccountLogoButton,
  AccountSwitcherMenu,
  ConfirmDialog,
  HeaderOverflowMenu,
  SearchField,
  type DropdownMenuItem,
} from '../../components/app';
import {
  ActionSheet,
  ChatFilterBar,
  GlobalSearchResults,
  SwipeableChatListItem,
  type ActionSheetItem,
} from '../../components/chat';
import { useChat, useRealtimeLive } from '../../chat/ChatContext';
import { takePendingDirectChatUserId } from '../../profileCards/postAuthIntent';
import {
  searchLocalContacts,
  searchLocalConversations,
} from '../../chat/globalSearchLocal';
import type { ChatRecord } from '../../chat/types';
import { findItAvailable, foundMessageRoute, normalizeFoundMessages } from '../../chat/findIt';
import { GOCHA_AI_CHAT_ID } from '../../chat/gochaAiChat';
import { useOtherAccountUnread } from '../../accounts/useOtherAccountUnread';
import { shouldShowAccountLogoBadge } from '../../accounts/otherAccountUnread';
import { useAccounts } from '../../context/AccountsContext';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import {
  fetchAppMeta,
  fetchStatusFeed,
  findInChats,
  globalSearch,
  type FoundMessage,
  type GlobalSearchContactResult,
  type GlobalSearchMessageResult,
  type PublicUserProfile,
  type StatusAuthorRecord,
} from '../../api/client';
import { StatusHeaderButton } from '../../components/status/StatusHeaderButton';
import { openStatusComposer, openStatusFeed, openStatusViewer } from '../../navigation/rootNavigation';
import { statusPlaylistUserIds, statusRingTone } from '../../status/statusLogic';
import { useGochaTheme } from '../../theme';
import { EmptyState, ListRow } from '../../components/ui';
import { useIsRtl } from '../../components/ui/internal';
import type { ChatsStackParamList, RootTabParamList } from '../../navigation/types';

type ChatsNavigationProp = CompositeNavigationProp<
  NativeStackNavigationProp<ChatsStackParamList, 'ChatsList'>,
  BottomTabNavigationProp<RootTabParamList>
>;

const LIST_POLL_MS = 8_000;
/** Safety net while the realtime socket is live. */
const LIVE_LIST_POLL_MS = 60_000;

export function ChatsScreen() {
  const navigation = useNavigation<ChatsNavigationProp>();
  const { theme } = useGochaTheme();
  const insets = useSafeAreaInsets();
  const chat = useChat();
  const realtimeLive = useRealtimeLive();
  const realtimeLiveRef = useRef(realtimeLive);
  realtimeLiveRef.current = realtimeLive;
  const { accounts, activeAccountId, switchAccount, beginAddAccount } = useAccounts();
  const { user, refresh } = useAuth();
  const { t } = useLanguage();
  const rtl = useIsRtl();
  const otherUnreadIds = useOtherAccountUnread(accounts, activeAccountId);
  const showAccountBadge = shouldShowAccountLogoBadge(otherUnreadIds);
  const searchRef = useRef<ComponentRef<typeof TextInput>>(null);
  const [query, setQuery] = useState('');
  const [contextChat, setContextChat] = useState<ChatRecord | null>(null);
  const [headerMenuOpen, setHeaderMenuOpen] = useState(false);
  const [accountMenuOpen, setAccountMenuOpen] = useState(false);
  const [listPickerChat, setListPickerChat] = useState<ChatRecord | null>(null);
  const [clearTarget, setClearTarget] = useState<ChatRecord | null>(null);
  const [remoteContacts, setRemoteContacts] = useState<GlobalSearchContactResult[]>([]);
  const [messageResults, setMessageResults] = useState<GlobalSearchMessageResult[]>([]);
  const [peopleResults, setPeopleResults] = useState<PublicUserProfile[]>([]);
  const [remoteSearchLoading, setRemoteSearchLoading] = useState(false);
  const [startingChatUserId, setStartingChatUserId] = useState<number | null>(null);
  const [statusMine, setStatusMine] = useState<StatusAuthorRecord | null>(null);
  const [statusRecent, setStatusRecent] = useState<StatusAuthorRecord[]>([]);
  // 4-08 Find it: shown only when the server has it on and this person agreed to retrieval.
  const [findItOn, setFindItOn] = useState(false);
  const [findItState, setFindItState] = useState<'idle' | 'loading' | 'done' | 'error'>('idle');
  const [findItResults, setFindItResults] = useState<FoundMessage[]>([]);
  const findItQueryRef = useRef('');

  const accountMenuTop = insets.top + theme.spacing.sm + theme.sizes.header;
  const trimmedQuery = query.trim();
  const isSearching = trimmedQuery.length > 0;

  useEffect(() => {
    let cancelled = false;
    fetchAppMeta()
      .then((meta) => {
        if (!cancelled) setFindItOn(findItAvailable(meta, user));
      })
      .catch(() => {
        if (!cancelled) setFindItOn(false);
      });
    return () => {
      cancelled = true;
    };
  }, [user]);

  // A new question starts Find it again; it only runs when asked (each run is a paid lookup).
  useEffect(() => {
    findItQueryRef.current = trimmedQuery;
    setFindItState('idle');
    setFindItResults([]);
  }, [trimmedQuery]);

  const runFindIt = useCallback(() => {
    const asked = trimmedQuery;
    if (asked.length < 2) return;
    setFindItState('loading');
    findInChats(asked)
      .then((payload) => {
        if (findItQueryRef.current !== asked) return;
        setFindItResults(normalizeFoundMessages(payload.results, 10));
        setFindItState('done');
      })
      .catch(() => {
        // 403/404/offline: a short note. Never a sign-out.
        if (findItQueryRef.current === asked) setFindItState('error');
      });
  }, [trimmedQuery]);

  useEffect(() => {
    if (trimmedQuery.length < 2) {
      setRemoteContacts([]);
      setMessageResults([]);
      setPeopleResults([]);
      setRemoteSearchLoading(false);
      return;
    }

    const handle = setTimeout(() => {
      setRemoteSearchLoading(true);
      globalSearch(trimmedQuery)
        .then((payload) => {
          setRemoteContacts(payload.contacts);
          setMessageResults(payload.messages);
          setPeopleResults(payload.people);
        })
        .catch(() => {
          setRemoteContacts([]);
          setMessageResults([]);
          setPeopleResults([]);
        })
        .finally(() => setRemoteSearchLoading(false));
    }, 250);

    return () => clearTimeout(handle);
  }, [trimmedQuery]);

  const switcherAccounts = useMemo(() => {
    const withLiveProfile = accounts.map((account) => {
      if (!user || account.userId !== user.id) {
        return account;
      }

      return {
        ...account,
        displayName: user.displayName,
        avatarUrl: user.avatarUrl,
        label: user.email ?? user.phone ?? account.label,
      };
    });

    if (!user) {
      return withLiveProfile;
    }

    if (withLiveProfile.some((account) => account.userId === user.id)) {
      return withLiveProfile;
    }

    return [
      {
        userId: user.id,
        label: user.email ?? user.phone ?? 'This device',
        displayName: user.displayName,
        avatarUrl: user.avatarUrl,
        deviceToken: '',
        primaryLoginChannel: user.primaryLoginChannel,
      },
      ...withLiveProfile,
    ];
  }, [accounts, user]);

  const { refreshConversations, startDirectMessage, openChat: markChatOpen } = chat;
  useFocusEffect(
    useCallback(() => {
      const pendingUserId = takePendingDirectChatUserId();
      if (pendingUserId) {
        void startDirectMessage(pendingUserId)
          .then((chatId) => {
            markChatOpen(chatId);
            navigation.navigate('ChatDetail', { chatId });
          })
          .catch(() => undefined);
      }
      void refreshConversations();
      let lastPollAt = Date.now();
      // Polling is the fallback: fast when there is no live socket, a slow
      // safety net while list changes arrive by event. The socket status is
      // read on each tick, so a reconnect does not fetch the list by itself
      // (the catch-up does that), and losing the socket brings the fast poll
      // back within one tick.
      const interval = setInterval(() => {
        if (realtimeLiveRef.current && Date.now() - lastPollAt < LIVE_LIST_POLL_MS) {
          return;
        }
        lastPollAt = Date.now();
        void refreshConversations();
      }, LIST_POLL_MS);
      return () => clearInterval(interval);
    }, [refreshConversations, startDirectMessage, markChatOpen, navigation]),
  );

  const listData = useMemo(() => {
    if (chat.activeFilter === 'archived') return chat.archivedChats;
    return chat.filteredChats;
  }, [chat.activeFilter, chat.archivedChats, chat.filteredChats]);

  const searchableChats = useMemo(
    () => [...chat.filteredChats, ...chat.archivedChats],
    [chat.archivedChats, chat.filteredChats],
  );

  const conversationResults = useMemo(
    () => searchLocalConversations(searchableChats, trimmedQuery),
    [searchableChats, trimmedQuery],
  );

  const localContactResults = useMemo(() => {
    const excludeIds = new Set(conversationResults.map((item) => item.id));
    return searchLocalContacts(searchableChats, trimmedQuery, excludeIds);
  }, [conversationResults, searchableChats, trimmedQuery]);

  async function startChatWithUser(profile: PublicUserProfile) {
    setStartingChatUserId(profile.id);
    try {
      const chatId = await chat.startDirectMessage(profile.id);
      setQuery('');
      openChat(chatId);
    } finally {
      setStartingChatUserId(null);
    }
  }

  function openChat(chatId: string) {
    chat.openChat(chatId);
    navigation.navigate('ChatDetail', { chatId });
  }

  function openConversationById(conversationId: number) {
    openChat(String(conversationId));
  }

  /** A Find it result: the chat, at its message (the Catch Up jump). */
  function openFoundMessage(found: FoundMessage) {
    chat.openChat(String(found.conversationId));
    navigation.navigate('ChatDetail', { ...foundMessageRoute(found), jumpSource: 'findIt' });
  }

  /** Hands the question to Gocha AI chat, which can search with its find_messages tool. */
  function askGochaAi() {
    if (trimmedQuery.length < 2) return;
    chat.sendTextMessage(GOCHA_AI_CHAT_ID, trimmedQuery);
    openChat(GOCHA_AI_CHAT_ID);
  }

  useFocusEffect(
    useCallback(() => {
      let cancelled = false;
      let inFlight = false;
      const load = async () => {
        if (inFlight) {
          return;
        }
        inFlight = true;
        try {
          const feed = await fetchStatusFeed();
          if (!cancelled) {
            setStatusMine(feed.mine);
            setStatusRecent(feed.recent);
          }
        } catch {
          // Keep the last header status. A feed error must not sign the user out.
        } finally {
          inFlight = false;
        }
      };
      void load();
      const timer = setInterval(() => {
        if (typeof document !== 'undefined' && document.visibilityState === 'hidden') {
          return;
        }
        if (AppState.currentState !== 'active' && typeof document === 'undefined') {
          return;
        }
        void load();
      }, 60_000);
      const onAppState = (state: AppStateStatus) => {
        if (state === 'active') {
          void load();
        }
      };
      const appSub = AppState.addEventListener('change', onAppState);
      const onVisibility = () => {
        if (typeof document === 'undefined' || document.visibilityState === 'visible') {
          void load();
        }
      };
      if (typeof document !== 'undefined') {
        document.addEventListener('visibilitychange', onVisibility);
      }
      return () => {
        cancelled = true;
        clearInterval(timer);
        appSub.remove();
        if (typeof document !== 'undefined') {
          document.removeEventListener('visibilitychange', onVisibility);
        }
      };
    }, []),
  );

  function openGlobalStatuses() {
    const playlist = statusPlaylistUserIds(statusRecent, statusMine);
    if (playlist.length === 0) {
      openStatusComposer();
      return;
    }
    openStatusFeed(playlist);
  }

  function openProfileStatus(chatRecord: ChatRecord) {
    if (chatRecord.hasStatus && chatRecord.otherUserId) {
      openStatusViewer(chatRecord.otherUserId);
      return;
    }
    openChat(chatRecord.id);
  }

  const headerMenuItems: DropdownMenuItem[] = [
    {
      id: 'new-chat',
      label: t('chats.menu.newChat'),
      icon: 'chatbubble-outline',
      onPress: () => {
        setHeaderMenuOpen(false);
        searchRef.current?.focus();
      },
    },
    {
      id: 'new-group',
      label: t('chats.menu.newGroup'),
      icon: 'people-outline',
      onPress: () => {
        setHeaderMenuOpen(false);
        navigation.navigate('CreateGroup');
      },
    },
    {
      id: 'new-broadcast',
      label: t('chats.menu.newBroadcast'),
      icon: 'megaphone-outline',
      onPress: () => {
        setHeaderMenuOpen(false);
        navigation.navigate('NewBroadcast');
      },
    },
  ];

  function buildContextItems(record: ChatRecord): ActionSheetItem[] {
    const items: ActionSheetItem[] = [
      {
        id: 'profile',
        label: t('chats.action.viewProfile'),
        onPress: () => navigation.navigate('ChatInfo', { chatId: record.id }),
      },
      record.markedUnread || record.unreadCount > 0
        ? { id: 'read', label: t('chats.action.markRead'), onPress: () => chat.markChatRead(record.id) }
        : { id: 'unread', label: t('chats.action.markUnread'), onPress: () => chat.markChatUnread(record.id) },
      record.locked
        ? { id: 'unlock', label: t('chats.action.unlock'), onPress: () => chat.unlockChat(record.id) }
        : { id: 'lock', label: t('chats.action.lock'), onPress: () => chat.lockChat(record.id) },
      record.favorite
        ? { id: 'unfav', label: t('chats.action.unfavorite'), onPress: () => chat.unfavoriteChat(record.id) }
        : { id: 'fav', label: t('chats.action.favorite'), onPress: () => chat.favoriteChat(record.id) },
      record.hidden
        ? { id: 'unhide', label: t('chats.action.unhide'), onPress: () => chat.unhideChat(record.id) }
        : { id: 'hide', label: t('chats.action.hide'), onPress: () => chat.hideChat(record.id) },
      record.pinned
        ? { id: 'unpin', label: t('chats.action.unpin'), onPress: () => chat.unpinChat(record.id) }
        : { id: 'pin', label: t('chats.action.pin'), onPress: () => chat.pinChat(record.id) },
      record.archived
        ? { id: 'unarchive', label: t('chats.action.unarchive'), onPress: () => chat.unarchiveChat(record.id) }
        : { id: 'archive', label: t('chats.action.archive'), onPress: () => chat.archiveChat(record.id) },
      {
        id: 'lists',
        label: t('chats.action.addToList'),
        onPress: () => setListPickerChat(record),
      },
      {
        id: 'clear',
        label: t('chats.action.clear'),
        destructive: true,
        onPress: () => setClearTarget(record),
      },
      record.blocked
        ? { id: 'unblock', label: t('chats.action.unblock'), onPress: () => chat.unblockChat(record.id) }
        : { id: 'block', label: t('chats.action.block'), onPress: () => chat.blockChat(record.id) },
    ];

    return items;
  }

  const listPickerItems: ActionSheetItem[] = listPickerChat
    ? chat.lists.map((list) => ({
        id: list.id,
        label: listPickerChat.listIds.includes(list.id)
          ? t('chats.list.removeFrom').replace('{name}', list.name)
          : t('chats.list.addTo').replace('{name}', list.name),
        onPress: () => {
          if (listPickerChat.listIds.includes(list.id)) {
            chat.removeChatFromList(listPickerChat.id, list.id);
          } else {
            chat.addChatToList(listPickerChat.id, list.id);
          }
        },
      }))
    : [];

  const { colors, spacing, sizes } = theme;
  const archivedView = chat.activeFilter === 'archived';
  const showEmpty =
    !isSearching && listData.length === 0 && !chat.conversationsLoading && chat.chatsAccountId !== null;

  return (
    <View style={[styles.root, { backgroundColor: colors.background }]}>
      <View
        style={[
          styles.topSection,
          { paddingTop: insets.top + spacing.sm, paddingHorizontal: spacing.lg, backgroundColor: colors.background },
        ]}>
        <View
          style={[
            styles.header,
            { minHeight: sizes.header, gap: spacing.sm },
            accountMenuOpen
              ? { position: 'relative', zIndex: theme.overlayMenu.headerZIndex + 2 }
              : null,
          ]}>
          {archivedView ? (
            <Pressable
              onPress={() => chat.setActiveFilter('all')}
              accessibilityRole="button"
              accessibilityLabel={t('chats.allChats')}
              hitSlop={spacing.sm}
              style={({ pressed }) => [styles.archiveBack, { minHeight: sizes.touch, opacity: pressed ? 0.6 : 1 }]}>
              <Ionicons
                name={rtl ? 'chevron-forward' : 'chevron-back'}
                size={sizes.iconLg}
                color={colors.primaryText}
              />
              <Text style={[theme.text.body, { color: colors.primaryText, fontFamily: theme.typography.sans }]}>
                {t('chats.allChats')}
              </Text>
            </Pressable>
          ) : (
            <AccountLogoButton
              onPress={openGlobalStatuses}
              onHold={() => setAccountMenuOpen(true)}
              showBadge={showAccountBadge}
              statusTone={statusRingTone(
                Boolean(statusMine?.itemCount || statusRecent.some((author) => author.itemCount > 0)),
                (statusMine?.unseenCount ?? 0) > 0 ||
                  statusRecent.some((author) => author.unseenCount > 0),
              )}
              accessibilityLabel={
                showAccountBadge ? t('accounts.logoUnread') : t('accounts.logo')
              }
            />
          )}
          <Text
            accessibilityRole="header"
            numberOfLines={1}
            style={[theme.text.largeTitle, styles.title, { color: colors.text, fontFamily: theme.typography.sans }]}>
            {archivedView ? t('chats.archivedTitle') : t('tabs.chats')}
          </Text>
          <View style={[styles.headerActions, { gap: spacing.xs }]}>
            {!archivedView ? (
              <StatusHeaderButton
                mine={statusMine}
                onOpenMine={() => user?.id && openStatusViewer(user.id)}
                onAdd={() => openStatusComposer()}
              />
            ) : null}
            <HeaderOverflowMenu
              open={headerMenuOpen}
              menuTop={accountMenuTop}
              items={headerMenuItems}
              onPress={() => setHeaderMenuOpen((value) => !value)}
              onClose={() => setHeaderMenuOpen(false)}
              accessibilityLabel={t('chats.newMenu')}
              icon="create-outline"
              size={sizes.touch}
            />
          </View>
        </View>

        <View style={{ paddingTop: spacing.xs, paddingBottom: spacing.sm }}>
          <SearchField
            ref={searchRef}
            value={query}
            onChangeText={setQuery}
            placeholder={t('chats.searchPlaceholder')}
            clearLabel={t('chats.clearSearch')}
          />
        </View>
      </View>

      {!isSearching && !archivedView ? (
        <ChatFilterBar
          onManageLists={() => navigation.navigate('ChatListsSettings')}
          onOpenHidden={() => navigation.navigate('HiddenChats')}
        />
      ) : null}

      {isSearching ? (
        <GlobalSearchResults
          query={query}
          conversations={conversationResults}
          contacts={remoteContacts}
          localContacts={localContactResults}
          messages={messageResults}
          people={peopleResults}
          loading={remoteSearchLoading}
          startingChatUserId={startingChatUserId}
          onOpenChat={openChat}
          onOpenContact={openConversationById}
          onOpenMessage={openConversationById}
          onStartChatWithPerson={startChatWithUser}
          onLongPressChat={setContextChat}
          findIt={
            findItOn
              ? {
                  state: findItState,
                  results: findItResults,
                  onSearch: runFindIt,
                  onAsk: askGochaAi,
                  onOpen: openFoundMessage,
                }
              : undefined
          }
        />
      ) : showEmpty ? (
        <EmptyState
          icon={archivedView ? 'archive-outline' : 'chatbubbles-outline'}
          title={archivedView ? t('chats.emptyArchivedTitle') : t('chats.emptyTitle')}
          message={archivedView ? undefined : t('chats.emptyBody')}
          actionLabel={archivedView ? undefined : t('chats.menu.newChat')}
          onAction={archivedView ? undefined : () => searchRef.current?.focus()}
        />
      ) : (
        <FlatList
          data={listData}
          keyExtractor={(item) => item.id}
          style={{ backgroundColor: colors.surface, flex: 1 }}
          contentContainerStyle={{ paddingBottom: spacing.sm }}
          ListHeaderComponent={
            chat.archivedChats.length > 0 && chat.activeFilter === 'all' ? (
              <ListRow
                icon="archive-outline"
                title={t('chats.archivedRow')}
                value={String(chat.archivedChats.length)}
                chevron
                onPress={() => chat.setActiveFilter('archived')}
              />
            ) : undefined
          }
          renderItem={({ item }) => (
            <SwipeableChatListItem
              chat={item}
              selected={chat.selectedChatIds.includes(item.id)}
              onPress={() => {
                if (item.locked) {
                  navigation.navigate('ChatLock', { chatId: item.id });
                  return;
                }
                openChat(item.id);
              }}
              onAvatarPress={() => {
                if (item.locked) {
                  navigation.navigate('ChatLock', { chatId: item.id });
                  return;
                }
                openProfileStatus(item);
              }}
              onLongPress={() => setContextChat(item)}
            />
          )}
        />
      )}

      <AccountSwitcherMenu
        visible={accountMenuOpen}
        accounts={switcherAccounts}
        unreadUserIds={otherUnreadIds}
        activeAccountId={activeAccountId ?? user?.id ?? null}
        menuTop={accountMenuTop}
        onClose={() => setAccountMenuOpen(false)}
        onSelectAccount={async (userId) => {
          const currentId = activeAccountId ?? user?.id ?? null;
          if (userId === currentId) return;
          const switched = await switchAccount(userId, { promptSignIn: true });
          if (switched) {
            await refresh();
          }
        }}
        onAddAccount={() => beginAddAccount()}
        onManageAccounts={() => {
          navigation.navigate('SettingsTab', { screen: 'Accounts' });
        }}
      />

      <ActionSheet
        visible={contextChat !== null}
        title={contextChat?.name}
        items={contextChat ? buildContextItems(contextChat) : []}
        onClose={() => setContextChat(null)}
      />

      <ActionSheet
        visible={listPickerChat !== null}
        title={t('chats.action.addToList')}
        items={listPickerItems}
        onClose={() => setListPickerChat(null)}
      />

      <ConfirmDialog
        visible={clearTarget !== null}
        title={t('chats.clearTitle')}
        message={t('chats.clearBody')}
        confirmLabel={t('chats.clearConfirm')}
        destructive
        onConfirm={() => {
          if (clearTarget) {
            chat.clearChat(clearTarget.id);
          }
        }}
        onCancel={() => setClearTarget(null)}
      />
    </View>
  );
}

const styles = StyleSheet.create({
  root: { flex: 1 },
  topSection: {},
  header: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  title: {
    flex: 1,
  },
  headerActions: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  archiveBack: {
    flexDirection: 'row',
    alignItems: 'center',
  },
});
