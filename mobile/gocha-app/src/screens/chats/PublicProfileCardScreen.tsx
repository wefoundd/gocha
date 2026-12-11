import { useCallback, useState } from 'react';
import { ScrollView, Platform } from 'react-native';
import { useFocusEffect, useNavigation, useRoute } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import type { RouteProp } from '@react-navigation/native';

import { formatApiError } from '../../api/formatApiError';
import { fetchPublicProfileCard, type PublicProfileCardRecord } from '../../api/client';
import { LoadingShell, ScreenContainer } from '../../components/app';
import { ProfileCardPage } from '../../components/profileCards/ProfileCardPage';
import { Banner, ScreenHeader } from '../../components/ui';
import { useAuth } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import { queueDirectChat, queueSignInThenDirectChat } from '../../profileCards/postAuthIntent';
import { profileCardShareUrl } from '../../profileCards/shareUrl';
import { copyText } from '../../utils/copyText';
import type { AppStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

export function PublicProfileCardScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<AppStackParamList>>();
  const route = useRoute<RouteProp<AppStackParamList, 'PublicProfileCard'>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { user } = useAuth();
  const slug = route.params.slug;
  const [card, setCard] = useState<PublicProfileCardRecord | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [primaryLoading, setPrimaryLoading] = useState(false);
  const [copied, setCopied] = useState(false);

  useFocusEffect(
    useCallback(() => {
      setCard(null);
      setError(null);
      fetchPublicProfileCard(slug)
        .then(setCard)
        .catch((err) => setError(formatApiError(err, t('profileCards.openFailed'))));
    }, [slug, t]),
  );

  async function copyLink() {
    if (!card?.slug) {
      return;
    }
    const ok = await copyText(profileCardShareUrl(card.slug));
    setCopied(ok);
  }

  async function handlePrimary() {
    if (!card) {
      return;
    }
    if (card.viewerIsOwner || (user && user.id === card.owner.id)) {
      setPrimaryLoading(true);
      try {
        await copyLink();
      } finally {
        setPrimaryLoading(false);
      }
      return;
    }

    setPrimaryLoading(true);
    try {
      if (!user) {
        queueSignInThenDirectChat(card.owner.id);
        if (Platform.OS === 'web' && typeof window !== 'undefined') {
          window.history.replaceState(null, '', '/');
        }
        navigation.navigate('Main');
        return;
      }
      queueDirectChat(card.owner.id);
      navigation.navigate('Main');
    } finally {
      setPrimaryLoading(false);
    }
  }

  const ownerView = Boolean(card && (card.viewerIsOwner || user?.id === card.owner.id));
  const primaryLabel = ownerView
    ? copied
      ? t('profileCards.copied')
      : t('profileCards.copyLink')
    : t('profileCards.chat');

  if (!card && !error) {
    return <LoadingShell label={t('editCard.loading')} />;
  }

  return (
    <ScreenContainer>
      <ScreenHeader
        title={t('profileCards.profile')}
        onBack={() => navigation.navigate('Main')}
        backLabel={t('common.back')}
      />
      <ScrollView contentContainerStyle={{ padding: theme.spacing.lg, gap: theme.spacing.lg }}>
        {error ? <Banner tone="error" message={error} /> : null}

        {card ? (
          <ProfileCardPage
            displayName={card.owner.displayName}
            title={card.title}
            type={card.type}
            headline={card.headline}
            photoUrl={card.photoUrl}
            body={card.body}
            primaryLabel={primaryLabel}
            primaryLoading={primaryLoading}
            onPrimary={() => void handlePrimary()}
            onLogoPress={() => navigation.navigate('Main')}
          />
        ) : null}
      </ScrollView>
    </ScreenContainer>
  );
}
