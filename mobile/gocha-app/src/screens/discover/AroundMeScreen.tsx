import { useCallback, useEffect, useMemo, useState } from 'react';
import { ScrollView, StyleSheet, Text, View } from 'react-native';

import { Avatar, Banner, Button, EmptyState, SkeletonRow } from '../../components/ui';
import {
  ApiError,
  approveCommunityGroupJoinRequest,
  declineCommunityGroupJoinRequest,
  fetchDiscoverableGroups,
  requestJoinCommunityGroup,
  type CommunityGroupRecord,
} from '../../api/client';
import { formatApiError } from '../../api/formatApiError';
import type { StringKey } from '../../i18n/strings';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';

type AroundMeCard = {
  id: string;
  liveId: number;
  name: string;
  description: string;
  memberCount: number;
  location: string | null;
  membershipStatus: 'none' | 'pending' | 'member' | 'owner';
  pendingRequests: NonNullable<CommunityGroupRecord['pendingRequests']>;
};

function mapApiGroup(group: CommunityGroupRecord): AroundMeCard {
  const location = group.city && group.state ? `${group.city}, ${group.state}` : group.address;
  return {
    id: String(group.id),
    liveId: group.id,
    name: group.name,
    description: group.description ?? '',
    memberCount: group.memberCount,
    location: location || null,
    membershipStatus: group.membershipStatus ?? 'none',
    pendingRequests: group.pendingRequests ?? [],
  };
}

function joinButtonLabelKey(status: AroundMeCard['membershipStatus']): StringKey {
  if (status === 'pending') return 'aroundMe.requested';
  if (status === 'member') return 'aroundMe.joined';
  if (status === 'owner') return 'aroundMe.yourGroup';
  return 'aroundMe.requestToJoin';
}

export function AroundMeScreen() {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const [apiGroups, setApiGroups] = useState<CommunityGroupRecord[]>([]);
  const [loadState, setLoadState] = useState<'loading' | 'ready' | 'error'>('loading');
  const [busyId, setBusyId] = useState<string | null>(null);
  const [cardMessage, setCardMessage] = useState<Record<string, string>>({});

  const load = useCallback(() => {
    setLoadState('loading');
    fetchDiscoverableGroups()
      .then((list) => {
        setApiGroups(list);
        setLoadState('ready');
      })
      .catch(() => {
        setApiGroups([]);
        setLoadState('error');
      });
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  const groups = useMemo<AroundMeCard[]>(() => apiGroups.map(mapApiGroup), [apiGroups]);

  function mergeGroup(updated: CommunityGroupRecord) {
    setApiGroups((prev) => {
      const index = prev.findIndex((item) => item.id === updated.id);
      if (index === -1) {
        return prev;
      }
      const next = [...prev];
      next[index] = updated;
      return next;
    });
  }

  async function handleJoin(card: AroundMeCard) {
    if (card.membershipStatus !== 'none') {
      return;
    }
    setBusyId(card.id);
    setCardMessage((prev) => {
      const next = { ...prev };
      delete next[card.id];
      return next;
    });
    try {
      const payload = await requestJoinCommunityGroup(card.liveId);
      mergeGroup(payload.group);
      setCardMessage((prev) => ({
        ...prev,
        [card.id]: t('aroundMe.requestSent'),
      }));
    } catch (err) {
      setCardMessage((prev) => ({
        ...prev,
        [card.id]: err instanceof ApiError
          ? formatApiError(err, t('aroundMe.requestFailed'))
          : t('aroundMe.requestFailed'),
      }));
    } finally {
      setBusyId(null);
    }
  }

  async function handleDecide(card: AroundMeCard, requestId: number, decision: 'approve' | 'decline') {
    setBusyId(`${card.id}:${requestId}`);
    try {
      const payload =
        decision === 'approve'
          ? await approveCommunityGroupJoinRequest(card.liveId, requestId)
          : await declineCommunityGroupJoinRequest(card.liveId, requestId);
      mergeGroup(payload.group);
    } catch (err) {
      setCardMessage((prev) => ({
        ...prev,
        [card.id]: err instanceof ApiError
          ? formatApiError(err, t('aroundMe.updateFailed'))
          : t('aroundMe.updateFailed'),
      }));
    } finally {
      setBusyId(null);
    }
  }

  const { colors, spacing, radii } = theme;
  const font = { fontFamily: theme.typography.sans };
  const secondary = [theme.text.caption, font, { color: colors.textSecondary }];

  return (
    <ScrollView
      style={[styles.flex, { backgroundColor: colors.background }]}
      contentContainerStyle={[styles.content, { padding: spacing.lg, gap: spacing.md }]}>
      <Text style={secondary}>{t('aroundMe.intro')}</Text>

      {loadState === 'loading' && groups.length === 0 ? (
        <View accessibilityLabel={t('common.loading')} accessibilityState={{ busy: true }}>
          <SkeletonRow />
          <SkeletonRow />
          <SkeletonRow />
        </View>
      ) : null}

      {loadState !== 'loading' && groups.length === 0 ? (
        <EmptyState
          icon={loadState === 'error' ? 'cloud-offline-outline' : 'people-outline'}
          title={loadState === 'error' ? t('aroundMe.loadFailedTitle') : t('aroundMe.emptyTitle')}
          message={loadState === 'error' ? t('aroundMe.loadFailedMessage') : t('aroundMe.emptyMessage')}
          actionLabel={loadState === 'error' ? t('common.tryAgain') : undefined}
          onAction={loadState === 'error' ? load : undefined}
        />
      ) : null}

      {groups.map((group) => (
        <View
          key={group.id}
          style={[
            styles.card,
            {
              backgroundColor: colors.surface,
              borderColor: colors.border,
              borderRadius: radii.card,
              padding: spacing.lg,
              gap: spacing.md,
            },
          ]}>
          <View style={[styles.row, { gap: spacing.md }]}>
            <Avatar name={group.name} size="medium" decorative />
            <View style={styles.flex}>
              <Text style={[theme.text.title, font, { color: colors.text }]}>{group.name}</Text>
              <Text style={secondary}>
                {[t('aroundMe.members').replace('{count}', String(group.memberCount)), group.location]
                  .filter(Boolean)
                  .join(' · ')}
              </Text>
            </View>
            <View
              style={[
                styles.tag,
                {
                  backgroundColor: colors.primarySoft,
                  borderRadius: radii.pill,
                  paddingHorizontal: spacing.sm,
                  paddingVertical: spacing.xs,
                },
              ]}>
              <Text style={[theme.text.small, font, { color: colors.primaryText }]}>
                {t('aroundMe.discoverable')}
              </Text>
            </View>
          </View>
          {group.description ? (
            <Text style={[theme.text.body, font, { color: colors.textSecondary }]}>
              {group.description}
            </Text>
          ) : null}
          <Button
            size="small"
            variant={group.membershipStatus === 'none' ? 'primary' : 'secondary'}
            label={t(joinButtonLabelKey(group.membershipStatus))}
            loading={busyId === group.id}
            disabled={group.membershipStatus !== 'none'}
            onPress={() => handleJoin(group)}
          />
          {cardMessage[group.id] ? (
            <Text style={[theme.text.caption, font, { color: colors.primaryText }]}>
              {cardMessage[group.id]}
            </Text>
          ) : null}
          {group.membershipStatus === 'owner' && group.pendingRequests.length > 0 ? (
            <View style={{ gap: spacing.sm }}>
              <Text accessibilityRole="header" style={[theme.text.label, font, { color: colors.text }]}>
                {t('aroundMe.joinRequests')}
              </Text>
              {group.pendingRequests.map((request) => (
                <View key={request.id} style={[styles.row, { gap: spacing.sm }]}>
                  <Text style={[theme.text.body, font, styles.flex, { color: colors.text }]}>
                    {request.user?.displayName ?? t('common.gochaUser')}
                  </Text>
                  <Button
                    size="small"
                    label={t('aroundMe.joinRequestApprove')}
                    loading={busyId === `${group.id}:${request.id}`}
                    onPress={() => handleDecide(group, request.id, 'approve')}
                  />
                  <Button
                    size="small"
                    variant="secondary"
                    label={t('aroundMe.joinRequestDecline')}
                    disabled={busyId === `${group.id}:${request.id}`}
                    onPress={() => handleDecide(group, request.id, 'decline')}
                  />
                </View>
              ))}
            </View>
          ) : null}
        </View>
      ))}

      <Banner message={t('aroundMe.privateNote')} />
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  content: { flexGrow: 1 },
  card: { borderWidth: StyleSheet.hairlineWidth },
  row: { flexDirection: 'row', alignItems: 'center' },
  tag: { alignSelf: 'flex-start' },
  flex: { flex: 1 },
});
