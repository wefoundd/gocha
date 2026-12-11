import { useCallback, useEffect, useReducer, useRef } from 'react';
import { ActivityIndicator, FlatList, RefreshControl, Text, View, StyleSheet } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useFocusEffect, useNavigation } from '@react-navigation/native';
import type { BottomTabNavigationProp } from '@react-navigation/bottom-tabs';

import { isCallableChat, useCallActions, useCallState, useCallsEnabled } from '../../calls/CallProvider';
import {
  canLoadMore,
  historyReducer,
  initialHistory,
  toHistoryRow,
  type CallHistoryRow,
  type CallHistoryState,
} from '../../calls/callHistory';
import { formatCallDuration } from '../../calls/types';
import { useChat } from '../../chat/ChatContext';
import { Avatar } from '../../components/app/Avatar';
import { ScreenContainer } from '../../components/app/ScreenContainer';
import { Button, ListRow, ScreenHeader } from '../../components/ui';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import type { RootTabParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';
import { formatActivityLabel } from '../../utils/formatDateTime';

/**
 * The Calls tab. With calls switched on (`calls.enabled`): the call history
 * from `GET /api/calls`, newest first, paged by cursor; tap a 1:1 row to call
 * back, a group row to open the chat. With calls off it is the web-only
 * "Coming soon" placeholder it was before (the tab is not shown on native).
 */
export function CallsScreen() {
  return useCallsEnabled() ? <CallHistoryScreen /> : <CallsComingSoon />;
}

function CallHistoryScreen() {
  // Narrow reads: the list must not re-render on every call update.
  const calls = useCallActions();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { user } = useAuth();
  const { getChat } = useChat();
  const navigation = useNavigation<BottomTabNavigationProp<RootTabParamList>>();
  const [state, dispatch] = useReducer(historyReducer, initialHistory);
  const stateRef = useRef<CallHistoryState>(state);
  stateRef.current = state;
  const historyRef = useRef(calls.history);
  historyRef.current = calls.history;
  const requestSeq = useRef(0);

  const load = useCallback((mode: 'refresh' | 'more') => {
    const current = stateRef.current;
    if (mode === 'more' && !canLoadMore(current)) return;
    const requestId = ++requestSeq.current;
    dispatch({ type: 'request', mode, requestId });
    historyRef.current(mode === 'more' ? current.nextCursor : null).then(
      (page) => dispatch({ type: 'loaded', mode, requestId, page }),
      () => dispatch({ type: 'failed', requestId }),
    );
  }, []);

  useFocusEffect(
    useCallback(() => {
      load('refresh');
    }, [load]),
  );

  // A call that just ended on this device shows up at once.
  const endedKey = useCallState((s) => (s.session?.phase === 'ended' ? s.session.key : null));
  useEffect(() => {
    if (endedKey !== null) load('refresh');
  }, [endedKey, load]);

  const viewerId = user?.id ?? 0;
  const rows = state.calls.map((call) => {
    const chat = getChat(String(call.conversationId));
    return { row: toHistoryRow(call, viewerId, chat ? { name: chat.name, isGroup: chat.isGroup } : null), chat };
  });

  const open = (row: CallHistoryRow) => {
    const chat = getChat(String(row.conversationId));
    if (!row.isGroup && chat && isCallableChat(chat)) {
      calls.start(row.conversationId, row.kind, chat.name);
      return;
    }
    navigation.navigate('ChatsTab', { screen: 'ChatDetail', params: { chatId: String(row.conversationId) } });
  };

  const subtitleFor = (row: CallHistoryRow) => {
    const direction = row.missed ? t('calls.missed') : t(row.direction === 'outgoing' ? 'calls.outgoing' : 'calls.incoming');
    const parts = [direction];
    if (row.startedAtMs !== null) parts.push(formatActivityLabel(row.startedAtMs));
    if (row.durationSec !== null) parts.push(formatCallDuration(row.durationSec));
    return parts.join(' · ');
  };

  const muted = [theme.text.body, { color: theme.colors.mutedForeground, fontFamily: theme.typography.sans }];
  const firstLoad = state.calls.length === 0 && (state.status === 'idle' || state.status === 'loading');

  return (
    <ScreenContainer>
      <ScreenHeader title={t('tabs.calls')} />
      {firstLoad ? (
        <View style={styles.center}>
          <ActivityIndicator color={theme.colors.primary} />
        </View>
      ) : state.status === 'error' ? (
        <View style={[styles.center, { gap: theme.spacing.md, padding: theme.spacing.xl }]}>
          <Text style={muted}>{t('calls.historyFailed')}</Text>
          <Button label={t('calls.retry')} variant="secondary" onPress={() => load('refresh')} />
        </View>
      ) : (
        <FlatList
          data={rows}
          keyExtractor={({ row }) => String(row.id)}
          renderItem={({ item: { row, chat } }) => {
            const title = row.title || t(row.isGroup ? 'calls.groupCall' : 'calls.unknownPeer');
            const kindLabel = t(row.kind === 'video' ? 'calls.videoCall' : 'calls.voiceCall');
            return (
              <ListRow
                title={title}
                subtitle={subtitleFor(row)}
                numberOfLines={1}
                destructive={row.missed}
                left={
                  <Avatar
                    label={chat?.avatarLabel ?? title.slice(0, 1).toUpperCase()}
                    color={chat?.avatarColor}
                    size={40}
                  />
                }
                right={
                  <Ionicons
                    name={row.kind === 'video' ? 'videocam-outline' : 'call-outline'}
                    size={theme.sizes.iconLg}
                    color={theme.colors.primaryText}
                  />
                }
                onPress={() => open(row)}
                accessibilityLabel={`${title}, ${kindLabel}, ${subtitleFor(row)}`}
                accessibilityHint={t(row.isGroup ? 'calls.openChat' : 'calls.callBack')}
                testID={`call-history-${row.id}`}
              />
            );
          }}
          onEndReached={() => load('more')}
          onEndReachedThreshold={0.5}
          refreshControl={
            <RefreshControl
              refreshing={state.status === 'loading'}
              onRefresh={() => load('refresh')}
              tintColor={theme.colors.primary}
            />
          }
          ListEmptyComponent={
            <View style={[styles.center, { padding: theme.spacing.xl }]}>
              <Text style={muted}>{t('calls.historyEmpty')}</Text>
            </View>
          }
          ListFooterComponent={
            state.status === 'loadingMore' ? (
              <ActivityIndicator style={{ margin: theme.spacing.lg }} color={theme.colors.primary} />
            ) : undefined
          }
          contentContainerStyle={rows.length === 0 ? styles.grow : undefined}
        />
      )}
    </ScreenContainer>
  );
}

/** Web only, while calls are switched off: unchanged from before 1B-08. */
function CallsComingSoon() {
  const { theme } = useGochaTheme();

  return (
    <View style={{ flex: 1, backgroundColor: theme.colors.background }}>
      <View style={styles.header}>
        <Text
          style={{
            color: theme.colors.cardForeground,
            fontFamily: theme.typography.serif,
            fontSize: 28,
          }}>
          Calls
        </Text>
      </View>
      <View style={styles.body}>
        <Ionicons name="call-outline" size={40} color={theme.colors.mutedForeground} />
        <Text
          style={{
            color: theme.colors.cardForeground,
            fontFamily: theme.typography.sans,
            fontSize: 18,
            fontWeight: '600',
          }}>
          Coming soon
        </Text>
        <Text
          style={{
            color: theme.colors.mutedForeground,
            fontFamily: theme.typography.sans,
            fontSize: 14,
            textAlign: 'center',
            lineHeight: 20,
          }}>
          Voice and video need a call provider.
        </Text>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  header: {
    paddingHorizontal: 16,
    paddingTop: 8,
    paddingBottom: 12,
  },
  body: {
    flex: 1,
    alignItems: 'center',
    justifyContent: 'center',
    paddingHorizontal: 32,
    gap: 10,
  },
  center: { flex: 1, alignItems: 'center', justifyContent: 'center' },
  grow: { flexGrow: 1 },
});
