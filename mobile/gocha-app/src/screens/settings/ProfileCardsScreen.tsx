import { useCallback, useState } from 'react';
import { Platform, StyleSheet, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useFocusEffect, useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import { formatApiError } from '../../api/formatApiError';
import { fetchMyProfileCards, fetchProfileCardRequests, type ProfileCardRecord } from '../../api/client';
import { LoadingShell, SettingsGroup, SettingsPage } from '../../components/app';
import { Badge, Banner, EmptyState, IconButton, ListRow } from '../../components/ui';
import { useLanguage } from '../../i18n/LanguageContext';
import { profileCardIcon, visibilityLabelKey } from '../../profileCards/profileCardMeta';
import { profileCardShareUrl } from '../../profileCards/shareUrl';
import { copyText } from '../../utils/copyText';
import type { SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

export function ProfileCardsScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<SettingsStackParamList>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const [cards, setCards] = useState<ProfileCardRecord[] | null>(null);
  const [requestCount, setRequestCount] = useState(0);
  const [error, setError] = useState<string | null>(null);
  const [copiedId, setCopiedId] = useState<number | null>(null);

  const load = useCallback(() => {
    setError(null);
    Promise.all([fetchMyProfileCards(), fetchProfileCardRequests()])
      .then(([nextCards, requests]) => {
        setCards(nextCards);
        setRequestCount(requests.length);
      })
      .catch((err) => {
        setError(formatApiError(err, t('profileCards.loadFailed')));
        setCards([]);
      });
  }, [t]);

  useFocusEffect(
    useCallback(() => {
      load();
    }, [load]),
  );

  if (cards === null && !error) {
    return <LoadingShell label={t('profileCards.loading')} />;
  }

  const { colors, sizes, spacing } = theme;
  const list = cards ?? [];
  const pending = (count: number) => t('profileCards.pendingCount').replace('{count}', String(count));

  function copyLink(card: ProfileCardRecord) {
    void copyText(profileCardShareUrl(card.slug ?? '')).then((ok) => {
      if (ok) setCopiedId(card.id);
    });
  }

  function copyButton(card: ProfileCardRecord) {
    const copied = copiedId === card.id;
    const label = copied ? t('profileCards.copied') : t('profileCards.copyLink');
    const icon = copied ? 'checkmark' : 'copy-outline';
    // Web: a real <button> so the clipboard write runs inside the click.
    if (Platform.OS === 'web') {
      return (
        <button
          type="button"
          onClick={() => copyLink(card)}
          aria-label={label}
          style={{
            background: 'transparent',
            border: 0,
            width: sizes.touch,
            height: sizes.touch,
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
            cursor: 'pointer',
          }}>
          <Ionicons name={icon} size={sizes.icon} color={copied ? colors.primaryText : colors.textSecondary} />
        </button>
      );
    }
    return <IconButton icon={icon} variant="ghost" accessibilityLabel={label} onPress={() => copyLink(card)} />;
  }

  return (
    <SettingsPage
      title={t('settings.profileCards')}
      intro={t('profileCards.intro')}
      onBack={() => navigation.goBack()}>
      {error ? (
        <View style={{ marginBottom: spacing.lg }}>
          <Banner tone="error" message={error} />
        </View>
      ) : null}

      <SettingsGroup>
        <ListRow
          icon="mail-unread-outline"
          title={t('profileCards.requests')}
          chevron
          divider={false}
          onPress={() => navigation.navigate('ProfileCardRequests')}
          right={<Badge count={requestCount} tone="primary" accessibilityLabel={pending(requestCount)} />}
        />
      </SettingsGroup>

      <SettingsGroup title={t('profileCards.yours')}>
        {list.length === 0 ? (
          <EmptyState icon="id-card-outline" title={t('profileCards.empty')} />
        ) : (
          list.map((card) => (
            // The copy button sits beside the row, not inside it, so a click on
            // it never also opens the editor (web <button> inside a Pressable).
            <View
              key={card.id}
              style={[styles.cardRow, { borderBottomColor: colors.border, paddingEnd: spacing.sm }]}>
              <View style={styles.flex}>
                <ListRow
                  title={card.title}
                  subtitle={[
                    t(visibilityLabelKey(card.visibility)),
                    card.pendingRequestCount ? pending(card.pendingRequestCount) : '',
                  ]
                    .filter(Boolean)
                    .join(' · ')}
                  left={
                    <Ionicons name={profileCardIcon(card.type)} size={sizes.iconLg} color={colors.primaryText} />
                  }
                  divider={false}
                  onPress={() => navigation.navigate('EditProfileCard', { cardId: card.id })}
                />
              </View>
              {card.slug ? copyButton(card) : null}
            </View>
          ))
        )}
        <ListRow
          icon="add"
          title={t('profileCards.add')}
          divider={false}
          onPress={() => navigation.navigate('AddProfileCard')}
        />
      </SettingsGroup>
    </SettingsPage>
  );
}

const styles = StyleSheet.create({
  flex: { flex: 1 },
  cardRow: {
    flexDirection: 'row',
    alignItems: 'center',
    borderBottomWidth: StyleSheet.hairlineWidth,
  },
});
