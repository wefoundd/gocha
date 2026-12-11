import { useEffect, useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import {
  approveBusinessListing,
  fetchPendingBusinessListings,
  rejectBusinessListing,
  type OwnerBusinessListing,
} from '../../api/client';
import { SettingsGroup, SettingsPage } from '../../components/app';
import { Button, EmptyState, ListRow } from '../../components/ui';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import type { SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

// Sent to the server as the rejection note; kept in English for the admin log.
const REJECT_REASON = 'Needs more detail before approval.';

export function AdminReviewScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<SettingsStackParamList>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { user } = useAuth();
  const [listings, setListings] = useState<OwnerBusinessListing[]>([]);

  useEffect(() => {
    if (user?.isAdmin) {
      fetchPendingBusinessListings().then(setListings).catch(() => setListings([]));
    }
  }, [user?.isAdmin]);

  if (!user?.isAdmin) {
    return (
      <SettingsPage title={t('settings.adminReview')} onBack={() => navigation.goBack()}>
        <EmptyState icon="lock-closed-outline" title={t('admin.required')} />
      </SettingsPage>
    );
  }

  async function approve(id: number) {
    const updated = await approveBusinessListing(id);
    setListings((prev) => prev.filter((entry) => entry.id !== updated.id));
  }

  async function reject(id: number) {
    const updated = await rejectBusinessListing(id, REJECT_REASON);
    setListings((prev) => prev.filter((entry) => entry.id !== updated.id));
  }

  const { colors, spacing } = theme;

  return (
    <SettingsPage title={t('settings.adminReview')} onBack={() => navigation.goBack()}>
      {listings.length === 0 ? (
        <EmptyState icon="checkmark-done-outline" title={t('admin.empty')} />
      ) : (
        <SettingsGroup>
          {listings.map((listing, index) => (
            <View
              key={listing.id}
              style={
                index < listings.length - 1
                  ? { borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: colors.border }
                  : null
              }>
              <ListRow
                title={listing.name}
                subtitle={listing.description ?? t('admin.noDescription')}
                divider={false}
              />
              <View
                style={[
                  styles.actions,
                  { gap: spacing.sm, paddingHorizontal: spacing.lg, paddingBottom: spacing.md },
                ]}>
                <Button
                  label={t('admin.reject')}
                  variant="secondary"
                  size="small"
                  onPress={() => void reject(listing.id)}
                />
                <Button label={t('admin.approve')} size="small" onPress={() => void approve(listing.id)} />
              </View>
            </View>
          ))}
        </SettingsGroup>
      )}
    </SettingsPage>
  );
}

const styles = StyleSheet.create({
  actions: { flexDirection: 'row', justifyContent: 'flex-end' },
});
