import { useCallback, useEffect, useRef, useState } from 'react';
import { Dimensions, Image, Pressable, ScrollView, Text, TextInput, View, StyleSheet } from 'react-native';
import { CommonActions, useFocusEffect, useNavigation, useRoute } from '@react-navigation/native';
import type { RouteProp } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import Ionicons from '@expo/vector-icons/Ionicons';

import {
  deleteStatus,
  fetchStatusViewers,
  fetchUserStatuses,
  markStatusViewed,
  type StatusItemRecord,
  type StatusViewerRecord,
} from '../../api/client';
import { formatApiError } from '../../api/formatApiError';
import { ConfirmDialog, ProfileAvatar, UniversalLoader } from '../../components/app';
import { Banner } from '../../components/ui/Banner';
import { useKeyboardInset } from '../../components/ui/useKeyboardInset';
import { ActionSheet } from '../../components/chat/ActionSheet';
import { blockUser, reportContent, type ReportReason } from '../../api/client';
import { StatusVideo } from '../../components/status/StatusVideo';
import { useChat } from '../../chat/ChatContext';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import type { AppStackParamList } from '../../navigation/types';
import {
  isStatusSwipeUp,
  isStatusTap,
  nextAuthorIndex,
  nextStatusIndex,
  previousAuthorIndex,
  previousStatusIndex,
  shouldAdvanceStatus,
  statusDurationMs,
  statusProgressRatio,
  tapSide,
  tickStatusElapsed,
} from '../../status/statusLogic';
import { useGochaTheme } from '../../theme';
import { isWebClient } from '../../utils/isWebClient';

type Route = RouteProp<AppStackParamList, 'StatusViewer'>;

const REPORT_REASONS: ReadonlyArray<readonly [ReportReason, StringKey]> = [
  ['spam', 'report.spam'],
  ['harassment', 'report.harassment'],
  ['hate', 'report.hate'],
  ['sexual', 'report.sexual'],
  ['violence', 'report.violence'],
  ['scam', 'report.scam'],
  ['other', 'report.other'],
];

export function StatusViewerScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<AppStackParamList>>();
  const route = useRoute<Route>();
  const insets = useSafeAreaInsets();
  const keyboardInset = useKeyboardInset();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { user } = useAuth();
  const { startDirectMessage, sendTextMessage } = useChat();
  const viewerUserId = route.params?.userId;
  const playlist = route.params?.userIds?.length
    ? route.params.userIds
    : viewerUserId
      ? [viewerUserId]
      : [];
  const [authorUserId, setAuthorUserId] = useState(viewerUserId ?? 0);
  const [items, setItems] = useState<StatusItemRecord[]>([]);
  const [displayName, setDisplayName] = useState('');
  const [avatarUrl, setAvatarUrl] = useState<string | null>(null);
  const [index, setIndex] = useState(0);
  const [progress, setProgress] = useState(0);
  const [paused, setPaused] = useState(false);
  const [reportOpen, setReportOpen] = useState(false);
  const [reportNotice, setReportNotice] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [viewers, setViewers] = useState<StatusViewerRecord[] | null>(null);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const [replyOpen, setReplyOpen] = useState(false);
  const [reply, setReply] = useState('');
  const [replyBusy, setReplyBusy] = useState(false);
  const holdingRef = useRef(false);
  const pausedRef = useRef(false);
  const pressX = useRef(0);
  const pressY = useRef(0);
  const downAt = useRef(0);
  const videoRef = useRef<HTMLVideoElement | null>(null);
  const elapsedRef = useRef(0);
  const lastTickRef = useRef<number | null>(null);
  const indexRef = useRef(0);
  const itemsRef = useRef<StatusItemRecord[]>([]);
  const authorRef = useRef(authorUserId);
  const item = items[index];
  const isOwn = user?.id === authorUserId;
  indexRef.current = index;
  itemsRef.current = items;
  authorRef.current = authorUserId;
  pausedRef.current = paused || replyOpen || Boolean(viewers);

  const close = useCallback(() => {
    navigation.goBack();
  }, [navigation]);

  const loadAuthor = useCallback(
    (userId: number, startAt: 'first' | 'last' | number = 'first') => {
      setLoading(true);
      setError(null);
      setReplyOpen(false);
      setViewers(null);
      fetchUserStatuses(userId)
        .then((payload) => {
          setAuthorUserId(userId);
          setDisplayName(payload.displayName);
          setAvatarUrl(payload.avatarUrl);
          setItems(payload.items);
          const start =
            startAt === 'last'
              ? Math.max(0, payload.items.length - 1)
              : typeof startAt === 'number'
                ? payload.items.findIndex((entry) => entry.id === startAt)
                : 0;
          setIndex(start >= 0 ? start : 0);
          setProgress(0);
          setLoading(false);
          if (payload.items.length === 0 && user?.id === userId) {
            navigation.replace('StatusComposer', {});
            return;
          }
          if (payload.items.length === 0) {
            close();
          }
        })
        .catch((err) => {
          setLoading(false);
          setError(formatApiError(err, t('status.loadFailed')));
        });
    },
    [close, navigation, t, user?.id],
  );

  const goNext = useCallback(() => {
    const next = nextStatusIndex(indexRef.current, itemsRef.current.length);
    if (next != null) {
      setIndex(next);
      setProgress(0);
      setViewers(null);
      return;
    }
    const authorPos = playlist.indexOf(authorRef.current);
    const nextAuthor = nextAuthorIndex(authorPos < 0 ? 0 : authorPos, playlist.length);
    if (nextAuthor == null) {
      close();
      return;
    }
    loadAuthor(playlist[nextAuthor] as number, 'first');
  }, [close, loadAuthor, playlist]);

  const goPrev = useCallback(() => {
    if (indexRef.current > 0) {
      setIndex(previousStatusIndex(indexRef.current));
      setProgress(0);
      setViewers(null);
      return;
    }
    const authorPos = playlist.indexOf(authorRef.current);
    if (authorPos <= 0) {
      setIndex(0);
      setProgress(0);
      return;
    }
    loadAuthor(playlist[previousAuthorIndex(authorPos)] as number, 'last');
  }, [loadAuthor, playlist]);

  useFocusEffect(
    useCallback(() => {
      if (!viewerUserId) {
        close();
        return;
      }
      const startId = route.params?.startItemId;
      loadAuthor(viewerUserId, startId ?? 'first');
    }, [close, loadAuthor, route.params?.startItemId, viewerUserId]),
  );

  useEffect(() => {
    if (!item || isOwn || item.viewed) {
      return;
    }
    void markStatusViewed(item.id).catch(() => undefined);
  }, [isOwn, item]);

  useEffect(() => {
    elapsedRef.current = 0;
    lastTickRef.current = null;
    setProgress(0);
  }, [item?.id]);

  useEffect(() => {
    if (!item) {
      lastTickRef.current = null;
      return;
    }
    const duration = statusDurationMs(item);
    let advanced = false;
    const timer = setInterval(() => {
      if (!shouldAdvanceStatus(holdingRef.current, pausedRef.current)) {
        lastTickRef.current = null;
        return;
      }
      const tick = tickStatusElapsed(elapsedRef.current, lastTickRef.current, Date.now());
      elapsedRef.current = tick.elapsedMs;
      lastTickRef.current = tick.lastTickMs;
      const ratio = statusProgressRatio(tick.elapsedMs, duration);
      setProgress(ratio);
      if (ratio >= 1 && !advanced) {
        advanced = true;
        goNext();
      }
    }, 50);
    return () => clearInterval(timer);
  }, [goNext, item]);

  useEffect(() => {
    const node = videoRef.current;
    if (!node) {
      return;
    }
    if (!shouldAdvanceStatus(holdingRef.current, pausedRef.current)) {
      node.pause();
    } else {
      void node.play().catch(() => undefined);
    }
  }, [paused, replyOpen, viewers, item?.id]);

  function releasePointer(endX: number, endY: number) {
    const holdMs = Date.now() - downAt.current;
    const swiped = isStatusSwipeUp(pressY.current, endY);
    holdingRef.current = false;
    setPaused(false);
    if (viewers) {
      return;
    }
    if (swiped && !isOwn) {
      setReplyOpen(true);
      setPaused(true);
      return;
    }
    if (isStatusTap(holdMs, swiped)) {
      const width = isWebClient() ? window.innerWidth : Dimensions.get('window').width;
      if (tapSide(endX || pressX.current, width) === 'prev') {
        goPrev();
      } else {
        goNext();
      }
    }
  }

  function handlePressIn(event: {
    nativeEvent: { pageX?: number; pageY?: number; locationX?: number; locationY?: number };
  }) {
    pressX.current = event.nativeEvent.pageX ?? event.nativeEvent.locationX ?? 0;
    pressY.current = event.nativeEvent.pageY ?? event.nativeEvent.locationY ?? 0;
    downAt.current = Date.now();
    holdingRef.current = true;
    lastTickRef.current = null;
    setPaused(true);
  }

  function handlePressOut(event?: {
    nativeEvent?: { pageX?: number; pageY?: number; locationX?: number; locationY?: number };
  }) {
    // On web the window pointerup listener below releases the hold instead.
    if (isWebClient()) {
      return;
    }
    if (!holdingRef.current) {
      return;
    }
    const endX = event?.nativeEvent?.pageX ?? event?.nativeEvent?.locationX ?? pressX.current;
    const endY = event?.nativeEvent?.pageY ?? event?.nativeEvent?.locationY ?? pressY.current;
    releasePointer(endX, endY);
  }

  useEffect(() => {
    // React Native defines `window` but not its DOM event API.
    if (!isWebClient()) {
      return;
    }
    const end = (event: PointerEvent) => {
      if (!holdingRef.current) {
        return;
      }
      releasePointer(event.clientX, event.clientY);
    };
    window.addEventListener('pointerup', end);
    window.addEventListener('pointercancel', end);
    return () => {
      window.removeEventListener('pointerup', end);
      window.removeEventListener('pointercancel', end);
    };
  }, [goNext, goPrev, isOwn, viewers]);

  async function handleDelete() {
    if (!item || !isOwn) {
      return;
    }
    try {
      await deleteStatus(item.id);
      const remaining = items.filter((entry) => entry.id !== item.id);
      if (remaining.length === 0) {
        close();
        return;
      }
      setItems(remaining);
      setIndex(Math.min(index, remaining.length - 1));
      setProgress(0);
    } catch (err) {
      setError(formatApiError(err, t('status.deleteFailed')));
    }
  }

  async function handleViewers() {
    if (!item || !isOwn) {
      return;
    }
    setPaused(true);
    try {
      setViewers(await fetchStatusViewers(item.id));
    } catch (err) {
      setError(formatApiError(err, t('status.viewersFailed')));
      setPaused(false);
    }
  }

  async function openDirectMessage(text?: string) {
    if (isOwn || replyBusy) {
      return;
    }
    setReplyBusy(true);
    try {
      const chatId = await startDirectMessage(authorUserId);
      if (text?.trim()) {
        sendTextMessage(chatId, text.trim());
      }
      navigation.dispatch(
        CommonActions.navigate({
          name: 'Main',
          params: {
            screen: 'ChatsTab',
            params: { screen: 'ChatDetail', params: { chatId } },
          },
        }),
      );
    } catch (err) {
      setError(formatApiError(err, t('status.loadFailed')));
      setReplyBusy(false);
    }
  }

  const { colors, spacing, sizes, radii } = theme;
  const background = item?.type === 'text' ? item.backgroundColor : colors.media;
  const font = { fontFamily: theme.typography.sans };
  const onMedia = { color: colors.onMedia, ...font };
  const label = [theme.text.caption, onMedia];
  const slop = (sizes.touch - sizes.iconLg) / 2;

  return (
    <View
      style={[
        styles.root,
        { backgroundColor: background || colors.background, paddingTop: insets.top + spacing.sm },
      ]}>
      <View style={[styles.row, { gap: spacing.xs, paddingHorizontal: spacing.md }]}>
        {items.map((entry, entryIndex) => (
          <View key={entry.id} style={[styles.track, { backgroundColor: colors.mediaTrack }]}>
            <View
              style={[
                styles.fill,
                {
                  width:
                    entryIndex < index
                      ? '100%'
                      : entryIndex === index
                        ? `${Math.round(progress * 100)}%`
                        : '0%',
                  backgroundColor: colors.onMedia,
                },
              ]}
            />
          </View>
        ))}
      </View>

      <View style={[styles.row, { gap: spacing.sm, paddingHorizontal: spacing.md, paddingVertical: spacing.sm }]}>
        <ProfileAvatar
          avatarUrl={avatarUrl}
          displayName={displayName}
          userId={authorUserId}
          size={sizes.avatarSm + spacing.xs}
        />
        <Text style={[theme.text.label, onMedia, styles.flex]} numberOfLines={1}>
          {isOwn ? t('status.myStatus') : displayName}
        </Text>
        {!isOwn && item ? (
          <Pressable
            onPress={() => {
              setPaused(true);
              setReportOpen(true);
            }}
            hitSlop={slop}
            accessibilityRole="button"
            accessibilityLabel={t('report.statusLabel')}>
            <Ionicons name="flag-outline" size={sizes.iconLg} color={colors.onMedia} />
          </Pressable>
        ) : null}
        <Pressable
          onPress={close}
          hitSlop={slop}
          accessibilityRole="button"
          accessibilityLabel={t('common.close')}>
          <Ionicons name="close" size={sizes.iconLg} color={colors.onMedia} />
        </Pressable>
      </View>

      {error ? (
        <View style={{ paddingHorizontal: spacing.lg, marginBottom: spacing.sm }}>
          <Banner tone="error" message={error} />
        </View>
      ) : null}

      {loading && !item ? (
        <View style={styles.stage}>
          <UniversalLoader size={0.4} />
        </View>
      ) : (
        <Pressable
          style={[styles.stage, { paddingHorizontal: spacing.xl }]}
          onPressIn={handlePressIn}
          onPressOut={handlePressOut}
          accessibilityRole="button"
          accessibilityLabel={t('status.viewer')}>
          {item?.type === 'text' ? (
            <Text style={[theme.text.largeTitle, onMedia, styles.centerText]}>{item.text}</Text>
          ) : null}
          {item?.type === 'image' && item.mediaUrl ? (
            <Image source={{ uri: item.mediaUrl }} style={styles.media} resizeMode="contain" />
          ) : null}
          {item?.type === 'video' && item.mediaUrl ? (
            <StatusVideo
              uri={item.mediaUrl}
              paused={!shouldAdvanceStatus(holdingRef.current, pausedRef.current)}
              caption={item.text}
              videoRef={videoRef}
            />
          ) : null}
          {item?.type !== 'text' && item?.text ? (
            <View
              style={[
                styles.captionBar,
                {
                  bottom: spacing.md,
                  padding: spacing.sm,
                  marginHorizontal: spacing.lg,
                  borderRadius: radii.control,
                  backgroundColor: colors.mediaScrim,
                },
              ]}>
              <Text style={[theme.text.body, onMedia, styles.centerText]}>{item.text}</Text>
            </View>
          ) : null}
        </Pressable>
      )}

      {isOwn && item ? (
        <View style={[styles.ownBar, { paddingTop: spacing.sm, paddingBottom: insets.bottom + spacing.md }]}>
          <OwnAction icon="eye-outline" onPress={() => void handleViewers()}>
            {`${t('status.seenBy')} ${item.viewCount ?? 0}`}
          </OwnAction>
          <OwnAction
            icon="create-outline"
            onPress={() => navigation.navigate('StatusComposer', { itemId: item.id, afterSave: 'viewer' })}>
            {t('status.edit')}
          </OwnAction>
          <OwnAction icon="add" onPress={() => navigation.navigate('StatusComposer', {})}>
            {t('status.add')}
          </OwnAction>
          <OwnAction icon="trash-outline" onPress={() => setConfirmDelete(true)}>
            {t('status.delete')}
          </OwnAction>
        </View>
      ) : replyOpen && !isOwn ? (
        <View
          style={[
            styles.row,
            {
              gap: spacing.sm,
              paddingHorizontal: spacing.md,
              paddingTop: spacing.sm,
              // Above the keyboard while replying (Android draws edge-to-edge).
              paddingBottom: keyboardInset > 0 ? keyboardInset + spacing.sm : insets.bottom + spacing.md,
            },
          ]}>
          <Pressable
            onPress={() => void openDirectMessage()}
            style={[styles.row, { gap: spacing.xs, minHeight: sizes.touch }]}
            accessibilityRole="button">
            <Ionicons name="chatbubble-outline" size={sizes.icon} color={colors.onMedia} />
            <Text style={label}>{t('status.message')}</Text>
          </Pressable>
          <TextInput
            value={reply}
            onChangeText={setReply}
            placeholder={t('status.replyPlaceholder')}
            placeholderTextColor={colors.onMediaSecondary}
            style={[
              theme.text.body,
              onMedia,
              styles.flex,
              {
                minHeight: sizes.controlSm,
                borderWidth: StyleSheet.hairlineWidth,
                borderColor: colors.onMediaSecondary,
                borderRadius: radii.pill,
                paddingHorizontal: spacing.md,
                paddingVertical: spacing.sm,
              },
            ]}
            onFocus={() => setPaused(true)}
          />
          <Pressable
            onPress={() => void openDirectMessage(reply)}
            disabled={replyBusy}
            hitSlop={slop}
            accessibilityRole="button"
            accessibilityLabel={t('status.reply')}>
            <Ionicons name="send" size={sizes.icon} color={colors.onMedia} />
          </Pressable>
        </View>
      ) : (
        <View style={{ height: insets.bottom + spacing.lg }} />
      )}

      {viewers ? (
        <View
          style={[
            styles.viewersSheet,
            {
              backgroundColor: colors.mediaScrim,
              padding: spacing.lg,
              paddingBottom: insets.bottom + spacing.lg,
              borderTopLeftRadius: radii.sheet,
              borderTopRightRadius: radii.sheet,
            },
          ]}>
          <Pressable
            onPress={() => {
              setViewers(null);
              setPaused(false);
            }}
            accessibilityRole="button"
            style={{ minHeight: sizes.touch, justifyContent: 'center' }}>
            <Text style={[theme.text.label, onMedia]}>{t('status.closeViewers')}</Text>
          </Pressable>
          <ScrollView style={{ maxHeight: 220, marginTop: spacing.sm }}>
            {viewers.length === 0 ? (
              <Text style={label}>{t('status.noViews')}</Text>
            ) : (
              viewers.map((viewer) => (
                <Text key={viewer.userId} style={[theme.text.body, onMedia, { marginBottom: spacing.sm }]}>
                  {viewer.displayName}
                </Text>
              ))
            )}
          </ScrollView>
        </View>
      ) : null}

      {reportOpen ? (
        <ActionSheet
          visible
          title={t('report.title')}
          items={REPORT_REASONS.map(([reason, reasonLabel]) => ({
            id: `report-${reason}`,
            label: t(reasonLabel),
            onPress: () => {
              const statusItemId = Number(item?.id);
              reportContent({ reason, statusItemId })
                .then((message) => setReportNotice(message))
                .catch(() => setReportNotice(t('report.failed')));
            },
          }))}
          onClose={() => {
            setReportOpen(false);
            setPaused(false);
          }}
        />
      ) : null}

      <ConfirmDialog
        visible={reportNotice !== null}
        title={t('report.dialogTitle')}
        message={`${reportNotice ?? ''} ${t('report.canBlock')}`}
        confirmLabel={t('report.block')}
        destructive
        onConfirm={() => {
          setReportNotice(null);
          void blockUser(authorUserId).then(close, close);
        }}
        onCancel={() => setReportNotice(null)}
      />

      <ConfirmDialog
        visible={confirmDelete}
        title={t('status.confirmDeleteTitle')}
        message={t('status.confirmDeleteBody')}
        confirmLabel={t('status.delete')}
        destructive
        onConfirm={() => {
          void handleDelete();
        }}
        onCancel={() => setConfirmDelete(false)}
      />
    </View>
  );
}

/** Icon over a caption on the owner's bar under their status. */
function OwnAction({
  icon,
  onPress,
  children,
}: {
  icon: 'eye-outline' | 'create-outline' | 'add' | 'trash-outline';
  onPress: () => void;
  children: string;
}) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes } = theme;
  return (
    <Pressable
      onPress={onPress}
      accessibilityRole="button"
      style={[styles.ownAction, { gap: spacing.xs, minWidth: sizes.touch, minHeight: sizes.touch }]}>
      <Ionicons name={icon} size={sizes.icon} color={colors.onMedia} />
      <Text style={[theme.text.caption, { color: colors.onMedia, fontFamily: theme.typography.sans }]}>
        {children}
      </Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  root: {
    flex: 1,
  },
  row: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  flex: {
    flex: 1,
  },
  track: {
    flex: 1,
    height: 3,
    borderRadius: 2,
    overflow: 'hidden',
  },
  fill: {
    height: 3,
  },
  stage: {
    flex: 1,
    alignItems: 'center',
    justifyContent: 'center',
    userSelect: 'none',
  } as object,
  centerText: {
    textAlign: 'center',
  },
  media: {
    width: '100%',
    height: '100%',
  },
  captionBar: {
    position: 'absolute',
    start: 0,
    end: 0,
  },
  ownBar: {
    flexDirection: 'row',
    justifyContent: 'space-around',
  },
  ownAction: {
    alignItems: 'center',
    justifyContent: 'center',
  },
  viewersSheet: {
    position: 'absolute',
    start: 0,
    end: 0,
    bottom: 0,
  },
});
