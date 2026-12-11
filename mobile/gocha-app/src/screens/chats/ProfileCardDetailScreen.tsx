import { useCallback, useState } from 'react';
import { ScrollView, StyleSheet, Text, View } from 'react-native';
import { useFocusEffect, useNavigation, useRoute } from '@react-navigation/native';
import type { RouteProp } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import { formatApiError } from '../../api/formatApiError';
import { fetchProfileCard, type ProfileCardRecord } from '../../api/client';
import { LoadingShell, ScreenContainer } from '../../components/app';
import { ProfileCardDetails, ProfileCardPhoto } from '../../components/profileCards/ProfileCardPage';
import { Banner, ScreenHeader } from '../../components/ui';
import { useLanguage } from '../../i18n/LanguageContext';
import type { ChatsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

export function ProfileCardDetailScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<ChatsStackParamList>>();
  const route = useRoute<RouteProp<ChatsStackParamList, 'ProfileCardDetail'>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const [card, setCard] = useState<ProfileCardRecord | null>(null);
  const [error, setError] = useState<string | null>(null);

  useFocusEffect(
    useCallback(() => {
      setCard(null);
      setError(null);
      fetchProfileCard(route.params.cardId)
        .then(setCard)
        .catch((err) => setError(formatApiError(err, t('profileCards.openFailed'))));
    }, [route.params.cardId, t]),
  );

  if (!card && !error) {
    return <LoadingShell label={t('editCard.loading')} />;
  }

  const { colors, spacing } = theme;
  const font = { fontFamily: theme.typography.sans };

  return (
    <ScreenContainer>
      <ScreenHeader
        title={card?.title ?? t('profileCards.profile')}
        onBack={() => navigation.goBack()}
        backLabel={t('common.back')}
      />
      <ScrollView contentContainerStyle={[styles.content, { padding: spacing.lg, gap: spacing.sm }]}>
        {error ? <Banner tone="error" message={error} /> : null}

        {card ? (
          <>
            <View style={styles.center}>
              <ProfileCardPhoto photoUrl={card.photoUrl} type={card.type} />
            </View>
            <Text
              accessibilityRole="header"
              style={[theme.text.largeTitle, font, styles.centerText, { color: colors.text, marginTop: spacing.sm }]}>
              {card.title}
            </Text>
            {card.headline ? (
              <Text style={[theme.text.body, font, styles.centerText, { color: colors.textSecondary }]}>
                {card.headline}
              </Text>
            ) : null}
            <View style={{ marginTop: spacing.lg }}>
              <ProfileCardDetails body={card.body} />
            </View>
          </>
        ) : null}
      </ScrollView>
    </ScreenContainer>
  );
}

const styles = StyleSheet.create({
  content: { width: '100%', maxWidth: 720, alignSelf: 'center' },
  center: { alignItems: 'center' },
  centerText: { textAlign: 'center' },
});
