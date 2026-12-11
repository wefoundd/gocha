import { useCallback, useEffect, useState } from 'react';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { Image, Linking, ScrollView, StyleSheet, Text, View } from 'react-native';
import { useNavigation, useRoute } from '@react-navigation/native';
import type { RouteProp } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import Ionicons from '@expo/vector-icons/Ionicons';

import { ApiError, fetchPublicBusiness, type PublicBusinessListing } from '../../api/client';
import { useChat } from '../../chat/ChatContext';
import { ScreenContainer } from '../../components/app/ScreenContainer';
import { BusinessCatalogSection } from '../../components/business/BusinessCatalogSection';
import { BusinessPhotoGallery } from '../../components/business/BusinessPhotoGallery';
import { OrderSheet } from '../../components/commerce/OrderSheet';
import { ReservationSheet } from '../../components/commerce/ReservationSheet';
import { SettingsGroup } from '../../components/app/SettingsGroup';
import { Avatar, Banner, Button, EmptyState, ListRow, ScreenHeader, SkeletonRow } from '../../components/ui';
import { isolate } from '../../components/ui/structuredCardModel';
import { useAuth } from '../../context/AuthContext';
import { industryLabel } from '../../data/businessIndustries';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import type { DiscoverStackParamList, RootTabParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

/** What a refused "Message" tap says (server rules in BusinessChatService, 3-02). */
function startChatErrorKey(error: unknown): StringKey {
  const code = error instanceof ApiError ? error.body.code : undefined;
  switch (code) {
    case 'BUSINESS_CHAT_DISABLED':
    case 'NOT_FOUND':
      return 'business.chat.disabled';
    case 'USER_BLOCKED':
      return 'business.chat.blocked';
    case 'RATE_LIMITED':
      return 'business.chat.rateLimited';
    case 'OWN_BUSINESS':
      return 'business.detail.ownListing';
    default:
      return 'business.chat.startFailed';
  }
}

/** A public business page (3-01) with "Message" when the business takes chats (3-02). */
export function BusinessDetailScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<DiscoverStackParamList>>();
  const route = useRoute<RouteProp<DiscoverStackParamList, 'BusinessDetail'>>();
  const { theme } = useGochaTheme();
  const insets = useSafeAreaInsets();
  const { t, rtl } = useLanguage();
  const { user } = useAuth();
  const { startBusinessChat } = useChat();
  const { colors, spacing, radii, sizes } = theme;
  // Names and descriptions are often in another script than the app language;
  // every line starts on the app language's side (as in StructuredCard).
  const font = { fontFamily: theme.typography.sans, writingDirection: rtl ? 'rtl' : 'ltr', textAlign: 'auto' } as const;
  const { slug, listing: initial } = route.params;

  const [listing, setListing] = useState<PublicBusinessListing | null>(initial ?? null);
  const [loadState, setLoadState] = useState<'loading' | 'ready' | 'notFound' | 'error'>(
    initial ? 'ready' : 'loading',
  );
  const [starting, setStarting] = useState(false);
  const [chatError, setChatError] = useState<StringKey | null>(null);
  // 3-11: what the catalog offers, and the open order / booking sheet.
  const [offers, setOffers] = useState({ products: false, services: false });
  const [commerceSheet, setCommerceSheet] = useState<'order' | 'book' | null>(null);

  const load = useCallback(() => {
    setLoadState((prev) => (prev === 'ready' ? prev : 'loading'));
    fetchPublicBusiness(slug)
      .then((fresh) => {
        setListing(fresh);
        setLoadState('ready');
      })
      .catch((error: unknown) => {
        if (error instanceof ApiError && error.status === 404) {
          setListing(null);
          setLoadState('notFound');
          return;
        }
        // Keep showing the directory copy when only the refresh failed.
        setLoadState((prev) => (prev === 'ready' ? prev : 'error'));
      });
  }, [slug]);

  useEffect(() => {
    load();
  }, [load]);

  /** The customer's chat with this business (opened if new), as the order's conversation. */
  async function businessConversation(target: PublicBusinessListing): Promise<number> {
    return Number(await startBusinessChat(target.id));
  }

  function showChat(conversationId: number) {
    setCommerceSheet(null);
    navigation
      .getParent<NativeStackNavigationProp<RootTabParamList>>()
      ?.navigate('ChatsTab', { screen: 'ChatDetail', params: { chatId: String(conversationId) } });
  }

  async function openChat(target: PublicBusinessListing) {
    setStarting(true);
    setChatError(null);
    try {
      const chatId = await startBusinessChat(target.id);
      navigation
        .getParent<NativeStackNavigationProp<RootTabParamList>>()
        ?.navigate('ChatsTab', { screen: 'ChatDetail', params: { chatId } });
    } catch (error) {
      setChatError(startChatErrorKey(error));
      // The business may have closed chat since this page loaded.
      load();
    } finally {
      setStarting(false);
    }
  }

  const header = (
    <ScreenHeader
      title={listing?.name ?? t('discover.businesses')}
      onBack={() => navigation.goBack()}
      backLabel={t('common.back')}
    />
  );

  if (!listing) {
    return (
      <ScreenContainer>
        {header}
        <View style={[styles.column, { padding: spacing.lg }]}>
          {loadState === 'loading' ? (
            <View accessibilityLabel={t('common.loading')} accessibilityState={{ busy: true }}>
              <SkeletonRow />
              <SkeletonRow />
            </View>
          ) : loadState === 'notFound' ? (
            <EmptyState
              icon="storefront-outline"
              title={t('business.detail.notFoundTitle')}
              message={t('business.detail.notFoundMessage')}
            />
          ) : (
            <EmptyState
              icon="cloud-offline-outline"
              title={t('business.directory.loadFailedTitle')}
              message={t('business.directory.loadFailedMessage')}
              actionLabel={t('common.tryAgain')}
              onAction={load}
            />
          )}
        </View>
      </ScreenContainer>
    );
  }

  const isOwner = user?.id != null && user.id === listing.ownerUserId;
  const category = listing.category ? industryLabel(listing.category) : null;
  const address = listing.noPhysicalAddress ? null : listing.address;

  return (
    <ScreenContainer>
      {header}
      <ScrollView
        contentContainerStyle={[
          styles.column,
          // The tab bar is hidden here: keep the last rows clear of the system bar.
          { padding: spacing.lg, gap: spacing.lg, paddingBottom: spacing.lg + insets.bottom },
        ]}>
        {listing.coverPhotoUrl ? (
          <Image
            source={{ uri: listing.coverPhotoUrl }}
            accessibilityIgnoresInvertColors
            style={[styles.cover, { borderRadius: radii.card, backgroundColor: colors.surfaceAlt }]}
          />
        ) : null}

        <View style={[styles.row, { gap: spacing.md }]}>
          <Avatar name={listing.name} uri={listing.logoPhotoUrl} size="large" decorative />
          <View style={[styles.flex, { gap: spacing.xs }]}>
            <Text accessibilityRole="header" style={[theme.text.largeTitle, font, { color: colors.text }]}>
              {isolate(listing.name)}
            </Text>
            {listing.isVerified ? (
              <View style={[styles.row, { gap: spacing.xs }]}>
                <Ionicons name="checkmark-circle" size={sizes.icon - 4} color={colors.primaryText} />
                <Text style={[theme.text.small, font, { color: colors.primaryText }]}>{t('business.verified')}</Text>
              </View>
            ) : null}
          </View>
        </View>

        {/* 3-07: gallery photos (the cover is drawn above); nothing when there are none. */}
        <BusinessPhotoGallery photos={listing.photos} />

        {isOwner ? (
          <Banner message={t('business.detail.ownListing')} />
        ) : listing.chatEnabled ? (
          <Button
            fullWidth
            icon="chatbubble-ellipses-outline"
            label={t('business.detail.message')}
            accessibilityLabel={t('business.detail.messageA11y').replace('{name}', listing.name)}
            loading={starting}
            onPress={() => void openChat(listing)}
          />
        ) : (
          <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>
            {t('business.chat.disabled')}
          </Text>
        )}

        {!isOwner && listing.chatEnabled && (offers.products || offers.services) ? (
          <View style={[styles.commerceRow, { gap: spacing.sm }]}>
            {offers.products ? (
              <Button
                variant="secondary"
                icon="bag-handle-outline"
                label={t('commerce.entry.order')}
                onPress={() => setCommerceSheet('order')}
                style={styles.commerceButton}
                testID="business-order"
              />
            ) : null}
            {offers.services ? (
              <Button
                variant="secondary"
                icon="calendar-outline"
                label={t('commerce.entry.book')}
                onPress={() => setCommerceSheet('book')}
                style={styles.commerceButton}
                testID="business-book"
              />
            ) : null}
          </View>
        ) : null}

        {chatError ? <Banner tone="error" message={t(chatError)} onDismiss={() => setChatError(null)} dismissLabel={t('common.close')} /> : null}

        {listing.description ? (
          <SettingsGroup title={t('business.detail.about')}>
            <Text style={[theme.text.body, font, { color: colors.text, padding: spacing.lg }]}>
              {isolate(listing.description)}
            </Text>
          </SettingsGroup>
        ) : null}

        {/* 3-09: the real catalog; draws nothing until the business has one. */}
        <BusinessCatalogSection
          business={listing.slug}
          onLoaded={(items) =>
            setOffers({
              products: items.some((item) => item.type === 'product'),
              services: items.some((item) => item.type === 'service'),
            })
          }
        />

        <SettingsGroup>
          {category ? (
            <ListRow icon="pricetag-outline" title={t('business.detail.category')} subtitle={category} />
          ) : null}
          {address ? (
            <ListRow
              icon="location-outline"
              title={t('business.detail.address')}
              subtitle={address}
              chevron
              onPress={() =>
                void Linking.openURL(
                  `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(address)}`,
                )
              }
            />
          ) : (
            <ListRow icon="globe-outline" title={t('business.onlineOnly')} />
          )}
          {listing.website ? (
            <ListRow
              icon="open-outline"
              title={t('business.detail.website')}
              subtitle={listing.website.replace(/^https?:\/\//i, '')}
              chevron
              divider={false}
              onPress={() => void Linking.openURL(listing.website!)}
            />
          ) : null}
        </SettingsGroup>
      </ScrollView>
      {!isOwner && listing.chatEnabled ? (
        <>
          <OrderSheet
            visible={commerceSheet === 'order'}
            onClose={() => setCommerceSheet(null)}
            businessId={listing.id}
            businessName={listing.name}
            resolveConversation={() => businessConversation(listing)}
            onPlaced={showChat}
          />
          <ReservationSheet
            visible={commerceSheet === 'book'}
            onClose={() => setCommerceSheet(null)}
            businessId={listing.id}
            businessName={listing.name}
            resolveConversation={() => businessConversation(listing)}
            onPlaced={showChat}
          />
        </>
      ) : null}
    </ScreenContainer>
  );
}

const styles = StyleSheet.create({
  // Readable width on a wide web window.
  column: { width: '100%', maxWidth: 720, alignSelf: 'center' },
  cover: { width: '100%', aspectRatio: 3 },
  row: { flexDirection: 'row', alignItems: 'center' },
  commerceRow: { flexDirection: 'row' },
  commerceButton: { flex: 1 },
  flex: { flex: 1 },
});
