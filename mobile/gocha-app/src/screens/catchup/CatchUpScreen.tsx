import { useCallback, useEffect, useRef, useState } from 'react';
import { AppState, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import type { AppStateStatus } from 'react-native';
import { useFocusEffect, useNavigation } from '@react-navigation/native';
import type { BottomTabNavigationProp } from '@react-navigation/bottom-tabs';
import Ionicons from '@expo/vector-icons/Ionicons';

import { fetchCatchUp, type CatchUpItem, type CatchUpPayload } from '../../api/client';
import { catchUpItemRoute, catchUpSections } from '../../catchup/catchUpSections';
import { emptyCatchUp, mergeCatchUp } from '../../catchup/mergeCatchUp';
import { ScreenContainer } from '../../components/app/ScreenContainer';
import { Avatar, EmptyState, IconButton, ListRow, ScreenHeader, Skeleton, SkeletonRow } from '../../components/ui';
import { useIsRtl } from '../../components/ui/internal';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import type { RootTabParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

const POLL_MS = 60_000;
const catchUpCache = new Map<number, CatchUpPayload>();

export function CatchUpScreen() {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { user } = useAuth();
  const rtl = useIsRtl();
  const navigation = useNavigation<BottomTabNavigationProp<RootTabParamList>>();
  const userId = user?.id ?? null;
  const [data, setData] = useState<CatchUpPayload | null>(() =>
    userId != null ? catchUpCache.get(userId) ?? null : null,
  );
  const [loading, setLoading] = useState(data === null);
  const [error, setError] = useState<string | null>(null);
  const inFlightRef = useRef(false);
  const backoffRef = useRef(POLL_MS);
  const dataRef = useRef(data);
  dataRef.current = data;

  const load = useCallback(
    async (mode: 'initial' | 'poll') => {
      if (userId == null || inFlightRef.current) {
        return;
      }
      inFlightRef.current = true;
      if (mode === 'initial' && dataRef.current === null) {
        setLoading(true);
      }
      try {
        const next = await fetchCatchUp();
        const merged = mergeCatchUp(dataRef.current, next);
        catchUpCache.set(userId, merged);
        setData(merged);
        setError(null);
        backoffRef.current = POLL_MS;
      } catch {
        if (dataRef.current === null) {
          setError('unavailable');
        }
        backoffRef.current = Math.min(backoffRef.current * 2, 240_000);
      } finally {
        inFlightRef.current = false;
        setLoading(false);
      }
    },
    [userId],
  );

  useEffect(() => {
    const cached = userId != null ? catchUpCache.get(userId) ?? null : null;
    setData(cached);
    dataRef.current = cached;
    setError(null);
    setLoading(cached === null && userId != null);
    if (userId != null) {
      void load('initial');
    }
  }, [userId, load]);

  useFocusEffect(
    useCallback(() => {
      if (userId == null) {
        return undefined;
      }
      void load(dataRef.current ? 'poll' : 'initial');
      let timer: ReturnType<typeof setInterval> | null = null;
      const startTimer = () => {
        if (timer) {
          clearInterval(timer);
        }
        timer = setInterval(() => {
          if (isPageVisible()) {
            void load('poll');
          }
        }, backoffRef.current);
      };
      startTimer();
      const onAppState = (state: AppStateStatus) => {
        if (state === 'active') {
          void load('poll');
          startTimer();
        }
      };
      const appSub = AppState.addEventListener('change', onAppState);
      const onVisibility = () => {
        if (isPageVisible()) {
          void load('poll');
        }
      };
      if (typeof document !== 'undefined') {
        document.addEventListener('visibilitychange', onVisibility);
      }
      return () => {
        if (timer) {
          clearInterval(timer);
        }
        appSub.remove();
        if (typeof document !== 'undefined') {
          document.removeEventListener('visibilitychange', onVisibility);
        }
      };
    }, [load, userId]),
  );

  const openConversation = (conversationId: number) => {
    navigation.navigate('ChatsTab', {
      screen: 'ChatDetail',
      params: { chatId: String(conversationId) },
    });
  };

  /** A "needs attention" / "follow up" item: the chat, at its message when there is one. */
  const openItem = (item: CatchUpItem) => {
    navigation.navigate('ChatsTab', {
      screen: 'ChatDetail',
      params: catchUpItemRoute(item),
    });
  };

  const { colors, spacing, radii, sizes } = theme;
  // Names and summaries may be in another script than the app language: keep the line in the app's direction.
  const font = { fontFamily: theme.typography.sans, writingDirection: rtl ? 'rtl' : 'ltr', textAlign: 'auto' } as const;
  const secondary = [theme.text.body, font, { color: colors.textSecondary }];
  const sectionLabel = [theme.text.small, font, { color: colors.textSecondary }];
  const card = {
    borderWidth: StyleSheet.hairlineWidth,
    borderColor: colors.border,
    borderRadius: radii.card,
    backgroundColor: colors.surface,
  };
  const refreshButton = (
    <IconButton
      icon="refresh"
      accessibilityLabel={t('catchUp.refresh')}
      onPress={() => void load('poll')}
    />
  );

  if (loading && data === null) {
    return (
      <ScreenContainer>
        <ScreenHeader title={t('catchUp.title')} />
        <View
          accessibilityLabel={t('common.loading')}
          accessibilityState={{ busy: true }}
          style={[styles.column, { padding: spacing.lg, gap: spacing.md }]}>
          <Skeleton variant="block" height={88} />
          <SkeletonRow />
          <SkeletonRow />
          <SkeletonRow />
        </View>
      </ScreenContainer>
    );
  }

  if (error && data === null) {
    return (
      <ScreenContainer>
        <ScreenHeader title={t('catchUp.title')} right={refreshButton} />
        <EmptyState
          icon="cloud-offline-outline"
          title={t('catchUp.unavailable')}
          message={t('catchUp.unavailableMessage')}
          actionLabel={t('catchUp.retry')}
          onAction={() => void load('initial')}
        />
      </ScreenContainer>
    );
  }

  const payload = data ?? emptyCatchUp();
  const sections = catchUpSections(payload);
  const hasItems = sections.needsAttention.length > 0 || sections.followUp.length > 0;
  const empty = payload.conversations.length === 0 && !hasItems;
  const aiOff = user?.aiFeaturesEnabled === false;

  const itemRows = (items: CatchUpItem[], kind: CatchUpItem['kind']) => (
    <View style={[card, styles.clip]}>
      {items.map((item, index) => {
        const icon =
          kind === 'follow_up' ? 'bookmark-outline' : item.tone === 'critical' ? 'alert-circle' : 'time-outline';
        const color =
          kind === 'follow_up' ? colors.primaryText : item.tone === 'critical' ? colors.dangerText : colors.warning;
        return (
          <ListRow
            key={item.id}
            title={item.reason}
            subtitle={item.conversationName || undefined}
            numberOfLines={2}
            onPress={() => openItem(item)}
            accessibilityHint={item.messageId ? t('catchUp.itemHint') : undefined}
            divider={index < items.length - 1}
            left={<Ionicons name={icon} size={sizes.icon} color={color} />}
            chevron
          />
        );
      })}
    </View>
  );

  return (
    <ScreenContainer>
      <ScreenHeader title={t('catchUp.title')} right={refreshButton} />
      <ScrollView contentContainerStyle={{ padding: spacing.lg, gap: spacing.md }}>
        <View style={[styles.column, { gap: spacing.md }]}>
          {sections.overall ? (
            <View
              style={{
                backgroundColor: colors.primarySoft,
                borderRadius: radii.card,
                padding: spacing.lg,
                gap: spacing.sm,
              }}>
              <View style={[styles.row, { gap: spacing.sm }]}>
                <Ionicons name="sparkles-outline" size={sizes.icon} color={colors.primaryText} />
                <Text accessibilityRole="header" style={[theme.text.title, font, styles.flex, { color: colors.text }]}>
                  {t('catchUp.briefing')}
                </Text>
                {sections.overall.conversationCount ? (
                  <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>
                    {t('catchUp.overallAcross').replace('{count}', String(sections.overall.conversationCount))}
                  </Text>
                ) : null}
              </View>
              <Text style={[theme.text.body, font, { color: colors.text }]}>{sections.overall.summary}</Text>
            </View>
          ) : null}

          {sections.needsAttention.length > 0 ? (
            <>
              <Text accessibilityRole="header" style={sectionLabel}>
                {t('catchUp.needsAttention')}
              </Text>
              {itemRows(sections.needsAttention, 'needs_attention')}
            </>
          ) : null}

          {sections.followUp.length > 0 ? (
            <>
              <Text accessibilityRole="header" style={sectionLabel}>
                {t('catchUp.followUp')}
              </Text>
              {itemRows(sections.followUp, 'follow_up')}
            </>
          ) : null}

          {!empty && !hasItems ? (
            <View style={[styles.row, { gap: spacing.sm }]}>
              <Ionicons name="checkmark-circle-outline" size={sizes.icon} color={colors.success} />
              <Text style={secondary}>{t('catchUp.nothingOpen')}</Text>
            </View>
          ) : null}

          {!empty ? (
            <Text accessibilityRole="header" style={sectionLabel}>
              {t('catchUp.conversations')}
            </Text>
          ) : null}
          {empty ? (
            <EmptyState
              icon={aiOff ? 'sparkles-outline' : 'chatbubbles-outline'}
              title={aiOff ? t('catchUp.aiOffTitle') : t('catchUp.emptyTitle')}
              message={aiOff ? t('catchUp.aiOffMessage') : t('catchUp.emptyMessage')}
              actionLabel={aiOff ? t('catchUp.openSettings') : undefined}
              onAction={
                aiOff
                  ? () => navigation.navigate('SettingsTab', { screen: 'SettingsHome' })
                  : undefined
              }
            />
          ) : null}
          {payload.conversations.map((brief) => {
            const meta = [
              t('catchUp.unread').replace('{count}', String(brief.unreadCount)),
              priorityLabel(brief.priority, t),
              brief.isGroup ? t('catchUp.group') : null,
            ].filter(Boolean);
            const counts = [
              brief.needsAttentionCount
                ? t('catchUp.needsYouCount').replace('{count}', String(brief.needsAttentionCount))
                : null,
              brief.followUpCount
                ? t('catchUp.followUpCount').replace('{count}', String(brief.followUpCount))
                : null,
            ].filter(Boolean);
            return (
              <Pressable
                key={brief.id}
                accessibilityRole="button"
                onPress={() => openConversation(brief.id)}
                style={({ pressed }) => [
                  card,
                  {
                    padding: spacing.lg,
                    gap: spacing.sm,
                    backgroundColor: pressed ? colors.surfaceAlt : colors.surface,
                  },
                ]}>
                <View style={[styles.row, { gap: spacing.md }]}>
                  <Avatar name={brief.name} uri={brief.avatarUrl} size="medium" decorative />
                  <View style={styles.flex}>
                    <Text numberOfLines={1} style={[theme.text.label, font, { color: colors.text }]}>
                      {brief.name}
                    </Text>
                    <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>
                      {meta.join(' · ')}
                    </Text>
                  </View>
                  {brief.isGroup ? (
                    <Ionicons name="people-outline" size={sizes.icon - 4} color={colors.textSecondary} />
                  ) : null}
                </View>
                <Text style={secondary}>{brief.summary}</Text>
                {counts.length > 0 ? (
                  <Text style={[theme.text.caption, font, { color: colors.primaryText }]}>{counts.join(' · ')}</Text>
                ) : null}
                {brief.plans.length > 0 ? (
                  <View style={{ gap: spacing.xs }}>
                    <View style={[styles.row, { gap: spacing.xs }]}>
                      <Ionicons name="calendar-outline" size={sizes.icon} color={colors.primaryText} />
                      <Text style={[theme.text.label, font, { color: colors.text }]}>
                        {t('catchUp.plans')}
                      </Text>
                    </View>
                    {brief.plans.map((plan) => (
                      <Text key={plan} style={secondary}>
                        • {plan}
                      </Text>
                    ))}
                  </View>
                ) : null}
              </Pressable>
            );
          })}

          {!empty ? (
            <Text style={[theme.text.small, font, { color: colors.textSecondary, fontWeight: '400' }]}>
              {t('catchUp.aiNote')}
            </Text>
          ) : null}
        </View>
      </ScrollView>
    </ScreenContainer>
  );
}

const PRIORITY_KEYS: Record<string, StringKey> = {
  high: 'catchUp.priorityHigh',
  medium: 'catchUp.priorityMedium',
  low: 'catchUp.priorityLow',
};

/** The API sends "High" / "Medium" / "Low"; anything else shows as sent. */
function priorityLabel(priority: string, t: (key: StringKey) => string): string {
  const key = PRIORITY_KEYS[priority.toLowerCase()];
  return key ? t(key) : priority;
}

function isPageVisible(): boolean {
  if (typeof document !== 'undefined') {
    return document.visibilityState === 'visible';
  }
  return AppState.currentState === 'active';
}

// Readable line length for the briefing on a wide web window.
const styles = StyleSheet.create({
  column: { width: '100%', maxWidth: 720, alignSelf: 'center' },
  row: { flexDirection: 'row', alignItems: 'center' },
  flex: { flex: 1 },
  clip: { overflow: 'hidden' },
});
