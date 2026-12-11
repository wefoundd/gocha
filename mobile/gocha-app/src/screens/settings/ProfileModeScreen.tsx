import { useEffect, useState } from 'react';
import { View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import { SettingsGroup, SettingsPage } from '../../components/app';
import { Banner, Button, ListRow, SegmentedControl, TextField } from '../../components/ui';
import {
  ApiError,
  fetchMyBusinessListings,
  updateProfileMode,
  type OwnerBusinessListing,
} from '../../api/client';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import type { SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

export function ProfileModeScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<SettingsStackParamList>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { user, refresh } = useAuth();
  const [listings, setListings] = useState<OwnerBusinessListing[]>([]);
  const [mode, setMode] = useState<'personal' | 'business'>(user?.profileMode ?? 'personal');
  const [businessName, setBusinessName] = useState(user?.businessChatName ?? '');
  const [website, setWebsite] = useState(user?.businessChatWebsite ?? '');
  const [listingId, setListingId] = useState<number | null>(user?.activeBusinessListingId ?? null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    fetchMyBusinessListings()
      .then(setListings)
      .catch(() => setListings([]));
  }, []);

  async function save() {
    setLoading(true);
    setError(null);
    try {
      await updateProfileMode({
        profileMode: mode,
        businessChatName: mode === 'business' ? businessName : undefined,
        businessChatWebsite: mode === 'business' ? website : undefined,
        activeBusinessListingId: mode === 'business' ? listingId : null,
      });
      await refresh();
      navigation.goBack();
    } catch (err) {
      setError(err instanceof ApiError ? err.message : t('profileMode.saveFailed'));
    } finally {
      setLoading(false);
    }
  }

  const approvedListings = listings.filter((entry) => entry.status === 'approved');
  const gap = { gap: theme.spacing.lg, marginBottom: theme.spacing.xl };

  return (
    <SettingsPage
      title={t('settings.chatProfile')}
      intro={t('profileMode.intro')}
      onBack={() => navigation.goBack()}
      keyboard>
      <View style={gap}>
        <SegmentedControl
          accessibilityLabel={t('profileMode.mode')}
          value={mode}
          onChange={setMode}
          options={[
            { value: 'personal', label: t('profileMode.personal') },
            { value: 'business', label: t('profileMode.business') },
          ]}
        />

        {mode === 'business' ? (
          <>
            <TextField
              label={t('profileMode.businessName')}
              value={businessName}
              onChangeText={setBusinessName}
              placeholder={t('profileMode.businessNamePlaceholder')}
            />
            <TextField
              label={t('profileMode.website')}
              value={website}
              onChangeText={setWebsite}
              placeholder="https://"
              autoCapitalize="none"
              keyboardType="url"
            />
          </>
        ) : null}
      </View>

      {mode === 'business' && approvedListings.length > 0 ? (
        <SettingsGroup title={t('profileMode.linkedListing')}>
          {approvedListings.map((listing, index) => (
            <ListRow
              key={listing.id}
              title={listing.name}
              divider={index < approvedListings.length - 1}
              onPress={() => setListingId(listing.id)}
              right={
                listingId === listing.id ? (
                  <Ionicons name="checkmark" size={theme.sizes.icon} color={theme.colors.primaryText} />
                ) : undefined
              }
            />
          ))}
        </SettingsGroup>
      ) : null}

      <View style={gap}>
        {error ? <Banner tone="error" message={error} /> : null}
        <Button label={t('common.save')} loading={loading} fullWidth onPress={() => void save()} />
      </View>
    </SettingsPage>
  );
}
