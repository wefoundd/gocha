import { useCallback, useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useFocusEffect, useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import { formatApiError } from '../../api/formatApiError';
import {
  approveProfileCardAccess,
  declineProfileCardAccess,
  fetchProfileCardRequests,
  type ProfileCardAccessRecord,
} from '../../api/client';
import { LoadingShell, SettingsGroup, SettingsPage } from '../../components/app';
import { Avatar, Banner, Button, EmptyState, ListRow } from '../../components/ui';
import { useLanguage } from '../../i18n/LanguageContext';
import type { SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

export function ProfileCardRequestsScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<SettingsStackParamList>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const [requests, setRequests] = useState<ProfileCardAccessRecord[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busyId, setBusyId] = useState<number | null>(null);

  const load = useCallback(() => {
    fetchProfileCardRequests()
      .then(setRequests)
      .catch((err) => {
        setError(formatApiError(err, t('requests.loadFailed')));
        setRequests([]);
      });
  }, [t]);

  useFocusEffect(
    useCallback(() => {
      load();
    }, [load]),
  );

  async function decide(id: number, action: 'approve' | 'decline') {
    setBusyId(id);
    setError(null);
    try {
      if (action === 'approve') {
        await approveProfileCardAccess(id);
      } else {
        await declineProfileCardAccess(id);
      }
      setRequests((prev) => (prev ?? []).filter((item) => item.id !== id));
    } catch (err) {
      setError(formatApiError(err, t('requests.updateFailed')));
    } finally {
      setBusyId(null);
    }
  }

  if (requests === null && !error) {
    return <LoadingShell label={t('requests.loading')} />;
  }

  const { colors, spacing } = theme;
  const list = requests ?? [];

  return (
    <SettingsPage
      title={t('profileCards.requests')}
      intro={t('requests.intro')}
      onBack={() => navigation.goBack()}>
      {error ? (
        <View style={{ marginBottom: spacing.lg }}>
          <Banner tone="error" message={error} />
        </View>
      ) : null}

      {list.length === 0 ? (
        <EmptyState icon="mail-open-outline" title={t('requests.empty')} />
      ) : (
        <SettingsGroup>
          {list.map((item, index) => {
            const name = item.viewer?.displayName ?? t('requests.someone');
            return (
              <View
                key={item.id}
                style={
                  index < list.length - 1
                    ? { borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: colors.border }
                    : null
                }>
                <ListRow
                  title={name}
                  subtitle={t('requests.wantsAccess').replace(
                    '{card}',
                    item.cardTitle ?? t('requests.aProfile'),
                  )}
                  left={<Avatar name={name} decorative />}
                  divider={false}
                />
                <View
                  style={[
                    styles.actions,
                    { gap: spacing.sm, paddingHorizontal: spacing.lg, paddingBottom: spacing.md },
                  ]}>
                  <Button
                    label={t('requests.decline')}
                    variant="secondary"
                    size="small"
                    disabled={busyId === item.id}
                    onPress={() => void decide(item.id, 'decline')}
                  />
                  <Button
                    label={t('requests.approve')}
                    size="small"
                    loading={busyId === item.id}
                    onPress={() => void decide(item.id, 'approve')}
                  />
                </View>
              </View>
            );
          })}
        </SettingsGroup>
      )}
    </SettingsPage>
  );
}

const styles = StyleSheet.create({
  actions: { flexDirection: 'row', justifyContent: 'flex-end' },
});
