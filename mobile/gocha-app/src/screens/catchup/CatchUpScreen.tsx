import { useCallback, useEffect, useRef, useState } from 'react';
import { AppState, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import type { AppStateStatus } from 'react-native';
import { useFocusEffect, useNavigation } from '@react-navigation/native';
import type { BottomTabNavigationProp } from '@react-navigation/bottom-tabs';
import Ionicons from '@expo/vector-icons/Ionicons';

import { fetchCatchUp, type CatchUpPayload } from '../../api/client';
import { mergeCatchUp } from '../../catchup/mergeCatchUp';
import { ScreenContainer } from '../../components/app/ScreenContainer';
import { Avatar, EmptyState, IconButton, ListRow, ScreenHeader, SkeletonRow } from '../../components/ui';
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

  const { colors, spacing, radii, sizes } = theme;
  const font = { fontFamily: theme.typography.sans };
  const secondary = [theme.text.body, font, { color: colors.textSecondary }];
  const sectionLabel = [theme.text.small, font, { color: colors.textSecondary }];
  const card = {
    borderWidth: StyleSheet.hairlineWidth,
    borderColor: colors.border,
    borderRadius: radii.card,
    backgroundColor: colors.surface,
  };
  const header = <ScreenHeader title={t('catchUp.title')} />;

  if (loading && data === null) {
    return (
      <ScreenContainer>
        {header}
        <View
          accessibilityLabel={t('common.loading')}
          accessibilityState={{ busy: true }}
          style={{ paddingVertical: spacing.sm }}>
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
        {header}
        <EmptyState icon="cloud-offline-outline" title={t('catchUp.unavailable')} />
      </ScreenContainer>
    );
  }

  const payload = data ?? {
    briefing: '',
    generatedAt: null,
    attention: [],
    conversations: [],
  };
  const empty = payload.conversations.length === 0 && payload.attention.length === 0;
  const aiOff = user?.aiFeaturesEnabled === false;

  return (
    <ScreenContainer>
      <ScreenHeader
        title={t('catchUp.title')}
        right={
          <IconButton
            icon="refresh"
            accessibilityLabel={t('catchUp.refresh')}
            onPress={() => void load('poll')}
          />
        }
      />
      <ScrollView contentContainerStyle={{ padding: spacing.lg, gap: spacing.md }}>
        <View style={[styles.column, { gap: spacing.md }]}>
          {payload.briefing ? (
            <View
              style={{
                backgroundColor: colors.primarySoft,
                borderRadius: radii.card,
                padding: spacing.lg,
                gap: spacing.sm,
              }}>
              <View style={[styles.row, { gap: spacing.sm }]}>
                <Ionicons name="sparkles-outline" size={sizes.icon} color={colors.primaryText} />
                <Text accessibilityRole="header" style={[theme.text.title, font, { color: colors.text }]}>
                  {t('catchUp.briefing')}
                </Text>
              </View>
              <Text style={[theme.text.body, font, { color: colors.text }]}>{payload.briefing}</Text>
            </View>
          ) : null}

          {payload.attention.length > 0 ? (
            <>
              <Text accessibilityRole="header" style={sectionLabel}>
                {t('catchUp.needsAttention')}
              </Text>
              <View style={[card, styles.clip]}>
                {payload.attention.map((item, index) => (
                  <ListRow
                    key={item.id}
                    title={item.text}
                    onPress={() => openConversation(item.conversationId)}
                    divider={index < payload.attention.length - 1}
                    left={
                      <Ionicons
                        name={item.tone === 'critical' ? 'alert-circle' : 'time-outline'}
                        size={sizes.icon}
                        color={item.tone === 'critical' ? colors.dangerText : colors.warning}
                      />
                    }
                    chevron
                  />
                ))}
              </View>
            </>
          ) : null}

          <Text accessibilityRole="header" style={sectionLabel}>
            {t('catchUp.conversations')}
          </Text>
          {empty ? (
            <EmptyState
              icon={aiOff ? 'sparkles-outline' : 'chatbubbles-outline'}
              title={aiOff ? t('catchUp.aiOffTitle') : t('catchUp.emptyTitle')}
              message={aiOff ? t('catchUp.aiOffMessage') : undefined}
              actionLabel={aiOff ? t('catchUp.openSettings') : undefined}
              onAction={
                aiOff
                  ? () => navigation.navigate('SettingsTab', { screen: 'SettingsHome' })
                  : undefined
              }
            />
          ) : null}
          {payload.conversations.map((brief) => (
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
                  <Text style={[theme.text.label, font, { color: colors.text }]}>{brief.name}</Text>
                  <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>
                    {t('catchUp.unread').replace('{count}', String(brief.unreadCount))}
                    {' · '}
                    {priorityLabel(brief.priority, t)}
                  </Text>
                </View>
              </View>
              <Text style={secondary}>{brief.summary}</Text>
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
          ))}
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
