import { useCallback, useEffect, useMemo, useState } from 'react';
import {
  ActivityIndicator,
  Image,
  Linking,
  Pressable,
  ScrollView,
  Text,
  View,
  StyleSheet,
} from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useFocusEffect, useNavigation, useRoute } from '@react-navigation/native';
import type { RouteProp } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import {
  ApiError,
  deleteBusinessListing,
  fetchAppMeta,
  fetchMyBusinessListings,
  setBusinessAssistantEnabled,
  setBusinessChatEnabled,
  submitBusinessListingForReview,
  unpublishBusinessListing,
  type OwnerBusinessListing,
} from '../../api/client';
import { formatApiError } from '../../api/formatApiError';
import { listingsForTab, pickListingsTab, type ListingsTabId } from '../../business/listingsTabs';
import { paymentsEnabled } from '../../commerce/paymentFlow';
import { industryLabel } from '../../data/businessIndustries';
import type { SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import { useIsRtl } from '../../components/ui/internal';
import { ListRow, Switch } from '../../components/ui';

type TabId = ListingsTabId;

const STATUS_KEYS: Record<string, StringKey> = {
  approved: 'myListings.status.live',
  pending_review: 'myListings.status.pending',
  draft: 'myListings.status.draft',
  unpublished: 'myListings.status.unpublished',
  rejected: 'myListings.status.rejected',
  suspended: 'myListings.status.suspended',
};

function statusLabel(status: string, t: (key: StringKey) => string): string {
  const key = STATUS_KEYS[status];
  return key ? t(key) : status;
}

export function MyBusinessListingsScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<SettingsStackParamList>>();
  const route = useRoute<RouteProp<SettingsStackParamList, 'MyBusinessListings'>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const rtl = useIsRtl();
  const [tab, setTab] = useState<TabId | null>(route.params?.tab ?? null);
  const [listings, setListings] = useState<OwnerBusinessListing[]>([]);
  const [loading, setLoading] = useState(true);
  const [actionId, setActionId] = useState<number | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [chatSaving, setChatSaving] = useState<number | null>(null);
  // 3-15: the Payments entry exists only while the server has payments switched on.
  const [paymentsOn, setPaymentsOn] = useState(false);
  // 4-10: the "Automated replies" switch exists only while the server can run the assistant.
  const [assistantOn, setAssistantOn] = useState(false);
  const [assistantSaving, setAssistantSaving] = useState<number | null>(null);

  async function toggleAssistant(listing: OwnerBusinessListing, enabled: boolean) {
    setAssistantSaving(listing.id);
    setError(null);
    setListings((prev) => prev.map((item) => (item.id === listing.id ? { ...item, assistantEnabled: enabled } : item)));
    try {
      const saved = await setBusinessAssistantEnabled(listing.id, enabled);
      setListings((prev) => prev.map((item) => (item.id === saved.id ? saved : item)));
    } catch {
      setListings((prev) =>
        prev.map((item) => (item.id === listing.id ? { ...item, assistantEnabled: listing.assistantEnabled } : item)),
      );
      setError(t('business.myListings.chatFailed'));
    } finally {
      setAssistantSaving(null);
    }
  }

  async function toggleChat(listing: OwnerBusinessListing, enabled: boolean) {
    setChatSaving(listing.id);
    setError(null);
    // Show the change at once; put it back if the save fails.
    setListings((prev) => prev.map((item) => (item.id === listing.id ? { ...item, chatEnabled: enabled } : item)));
    try {
      const saved = await setBusinessChatEnabled(listing.id, enabled);
      setListings((prev) => prev.map((item) => (item.id === saved.id ? saved : item)));
    } catch {
      setListings((prev) =>
        prev.map((item) => (item.id === listing.id ? { ...item, chatEnabled: listing.chatEnabled } : item)),
      );
      setError(t('business.myListings.chatFailed'));
    } finally {
      setChatSaving(null);
    }
  }

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    void fetchAppMeta()
      .then((meta) => {
        setPaymentsOn(paymentsEnabled(meta));
        setAssistantOn(meta.businessAi?.assistant === true);
      })
      .catch(() => {
        setPaymentsOn(false);
        setAssistantOn(false);
      });
    try {
      setListings(await fetchMyBusinessListings());
    } catch (err) {
      setError(formatApiError(err, t('myListings.loadFailed')));
    } finally {
      setLoading(false);
    }
  }, [t]);

  useFocusEffect(
    useCallback(() => {
      void load();
    }, [load]),
  );

  useEffect(() => {
    if (tab !== null || loading) {
      return;
    }
    setTab(pickListingsTab(listings));
  }, [listings, loading, tab]);

  const activeTab = tab ?? 'drafts';
  const visible = useMemo(() => listingsForTab(listings, activeTab), [listings, activeTab]);

  async function runAction(id: number, action: () => Promise<unknown>) {
    setActionId(id);
    setError(null);
    try {
      await action();
      await load();
    } catch (err) {
      setError(err instanceof ApiError ? err.message : t('myListings.actionFailed'));
    } finally {
      setActionId(null);
    }
  }

  function openMaps(address: string) {
    const url = `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(address)}`;
    Linking.openURL(url);
  }

  const tabs: { id: TabId; label: string }[] = [
    { id: 'live', label: t('myListings.tab.live') },
    { id: 'drafts', label: t('myListings.tab.drafts') },
    { id: 'pending', label: t('myListings.tab.pending') },
  ];

  return (
    <ScrollView
      style={{ flex: 1, backgroundColor: theme.colors.background }}
      contentContainerStyle={styles.content}>
      <Pressable onPress={() => navigation.goBack()} style={styles.back}>
        <Ionicons name={rtl ? 'chevron-forward' : 'chevron-back'} size={22} color={theme.colors.primaryText} />
        <Text style={{ color: theme.colors.primaryText, fontFamily: theme.typography.sans }}>{t('settings.title')}</Text>
      </Pressable>

      <Text style={[styles.title, { color: theme.colors.cardForeground, fontFamily: theme.typography.serif }]}>
        {t('myListings.title')}
      </Text>

      <View style={styles.tabRow}>
        {tabs.map((item) => {
          const active = activeTab === item.id;
          return (
            <Pressable
              key={item.id}
              onPress={() => setTab(item.id)}
              style={[
                styles.tab,
                {
                  backgroundColor: active ? theme.colors.primary : theme.colors.card,
                  borderColor: theme.colors.border,
                },
              ]}>
              <Text
                style={{
                  color: active ? theme.colors.primaryForeground : theme.colors.cardForeground,
                  fontFamily: theme.typography.sans,
                  fontSize: 13,
                }}>
                {item.label}
              </Text>
            </Pressable>
          );
        })}
      </View>

      <Pressable
        onPress={() => navigation.navigate('BusinessListingForm')}
        style={[styles.addRow, { borderColor: theme.colors.primaryText }]}>
        <Ionicons name="add" size={20} color={theme.colors.primaryText} />
        <Text style={{ color: theme.colors.primaryText, fontFamily: theme.typography.sans }}>{t('myListings.add')}</Text>
      </Pressable>

      {error ? <Text style={{ color: theme.colors.destructive, marginBottom: 8 }}>{error}</Text> : null}

      {loading ? (
        <ActivityIndicator color={theme.colors.primaryText} />
      ) : visible.length === 0 ? (
        <Text style={{ color: theme.colors.mutedForeground, fontFamily: theme.typography.sans }}>
          {t('myListings.empty')}
        </Text>
      ) : (
        visible.map((listing) => {
          const busy = actionId === listing.id;
          const canEdit = !['pending_review', 'approved', 'suspended'].includes(listing.status);
          const canRepublish =
            ['draft', 'unpublished', 'rejected'].includes(listing.status);
          const canUnpublish = listing.status === 'approved';
          const canNavigate = listing.address && !listing.noPhysicalAddress;

          return (
            <View
              key={listing.id}
              style={[
                styles.card,
                {
                  backgroundColor: theme.colors.card,
                  borderColor: theme.colors.border,
                  borderRadius: theme.radii.card,
                },
              ]}>
              {listing.coverPhotoUrl ? (
                <Image source={{ uri: listing.coverPhotoUrl }} style={styles.cover} />
              ) : null}
              <View style={styles.cardBody}>
                <View style={styles.cardHeader}>
                  {listing.logoPhotoUrl ? (
                    <Image source={{ uri: listing.logoPhotoUrl }} style={styles.logo} />
                  ) : null}
                  <Text
                    style={{
                      color: theme.colors.cardForeground,
                      fontFamily: theme.typography.sans,
                      fontSize: 17,
                      fontWeight: '600',
                      flex: 1,
                    }}>
                    {listing.name}
                  </Text>
                  <Text style={{ color: theme.colors.primaryText, fontSize: 12 }}>{statusLabel(listing.status, t)}</Text>
                </View>
                <Text style={{ color: theme.colors.mutedForeground, fontSize: 13 }}>
                  {industryLabel(listing.category)}
                </Text>
                {listing.rejectionReason ? (
                  <Text style={{ color: theme.colors.destructive, fontSize: 13, marginTop: 6 }}>
                    {listing.rejectionReason}
                  </Text>
                ) : null}
                {listing.status === 'suspended' ? (
                  <Text style={{ color: theme.colors.destructive, fontSize: 13, marginTop: 6 }}>
                    {t('myListings.suspendedHelp')}
                    {listing.suspensionReason ? `\n${listing.suspensionReason}` : ''}
                  </Text>
                ) : null}

                {listing.status === 'approved' ? (
                  <ListRow
                    title={t('business.myListings.chat')}
                    subtitle={t('business.myListings.chatHelp')}
                    divider={false}
                    right={
                      <Switch
                        accessibilityLabel={t('business.myListings.chat')}
                        value={listing.chatEnabled}
                        disabled={chatSaving === listing.id}
                        onValueChange={(value) => void toggleChat(listing, value)}
                      />
                    }
                  />
                ) : null}
                {listing.status === 'approved' && assistantOn ? (
                  <ListRow
                    title={t('business.myListings.assistant')}
                    subtitle={t('business.myListings.assistantHelp')}
                    divider={false}
                    right={
                      <Switch
                        accessibilityLabel={t('business.myListings.assistant')}
                        value={listing.assistantEnabled === true}
                        disabled={assistantSaving === listing.id}
                        onValueChange={(value) => void toggleAssistant(listing, value)}
                      />
                    }
                  />
                ) : null}

                <View style={styles.actionRow}>
                  {canEdit ? (
                    <Pressable
                      onPress={() =>
                        navigation.navigate('BusinessListingForm', { listingId: listing.id })
                      }>
                      <Text style={{ color: theme.colors.primaryText }}>{t('myListings.edit')}</Text>
                    </Pressable>
                  ) : null}
                  {canRepublish ? (
                    <Pressable
                      disabled={busy}
                      onPress={() =>
                        runAction(listing.id, () => submitBusinessListingForReview(listing.id))
                      }>
                      <Text style={{ color: theme.colors.primaryText }}>
                        {listing.status === 'rejected' ? t('myListings.republish') : t('myListings.submit')}
                      </Text>
                    </Pressable>
                  ) : null}
                  {canUnpublish ? (
                    <Pressable
                      disabled={busy}
                      onPress={() => runAction(listing.id, () => unpublishBusinessListing(listing.id))}>
                      <Text style={{ color: theme.colors.primaryText }}>{t('myListings.unpublish')}</Text>
                    </Pressable>
                  ) : null}
                  <Pressable
                    accessibilityRole="button"
                    onPress={() => navigation.navigate('BusinessVerification', { listingId: listing.id })}>
                    <Text style={{ color: theme.colors.primaryText }}>{t('business.myListings.verify')}</Text>
                  </Pressable>
                  <Pressable
                    accessibilityRole="button"
                    onPress={() => navigation.navigate('BusinessCatalog', { listingId: listing.id })}>
                    <Text style={{ color: theme.colors.primaryText }}>{t('catalog.title')}</Text>
                  </Pressable>
                  <Pressable
                    accessibilityRole="button"
                    onPress={() => navigation.navigate('BusinessPhotos', { listingId: listing.id })}>
                    <Text style={{ color: theme.colors.primaryText }}>{t('photos.title')}</Text>
                  </Pressable>
                  <Pressable
                    accessibilityRole="button"
                    onPress={() => navigation.navigate('BusinessOrders', { listingId: listing.id })}>
                    <Text style={{ color: theme.colors.primaryText }}>{t('orders.title')}</Text>
                  </Pressable>
                  {paymentsOn ? (
                    <Pressable
                      accessibilityRole="button"
                      testID={`listing-payments-${listing.id}`}
                      onPress={() => navigation.navigate('BusinessPayments', { listingId: listing.id })}>
                      <Text style={{ color: theme.colors.primaryText }}>{t('payments.title')}</Text>
                    </Pressable>
                  ) : null}
                  {canNavigate ? (
                    <Pressable onPress={() => openMaps(listing.address!)}>
                      <Text style={{ color: theme.colors.primaryText }}>{t('myListings.navigate')}</Text>
                    </Pressable>
                  ) : null}
                  <Pressable
                    disabled={busy}
                    onPress={() => runAction(listing.id, () => deleteBusinessListing(listing.id))}>
                    <Text style={{ color: theme.colors.destructive }}>{t('myListings.delete')}</Text>
                  </Pressable>
                </View>
              </View>
            </View>
          );
        })
      )}
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  content: { padding: 16, paddingBottom: 40 },
  back: { flexDirection: 'row', alignItems: 'center', gap: 4, marginBottom: 12 },
  title: { fontSize: 28, marginBottom: 12 },
  tabRow: { flexDirection: 'row', gap: 8, marginBottom: 12 },
  tab: {
    borderWidth: 1,
    borderRadius: 999,
    paddingHorizontal: 14,
    paddingVertical: 8,
  },
  addRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    borderWidth: 1,
    borderRadius: 12,
    padding: 12,
    marginBottom: 12,
  },
  card: {
    borderWidth: 1,
    marginBottom: 12,
    overflow: 'hidden',
  },
  cover: { width: '100%', height: 120 },
  logo: { width: 36, height: 36, borderRadius: 8 },
  cardBody: { padding: 12, gap: 4 },
  cardHeader: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  actionRow: { flexDirection: 'row', flexWrap: 'wrap', gap: 12, marginTop: 10 },
});
