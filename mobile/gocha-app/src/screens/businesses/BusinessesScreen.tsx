import { useCallback, useEffect, useRef, useState } from 'react';
import { ScrollView, StyleSheet, View } from 'react-native';
import { useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import {
  fetchPublicBusinesses,
  type BusinessDirectoryCategory,
  type PublicBusinessListing,
} from '../../api/client';
import { BusinessCard } from '../../components/business';
import {
  Banner,
  Button,
  Chip,
  EmptyState,
  IconButton,
  ScreenHeader,
  SkeletonRow,
  TextField,
} from '../../components/ui';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import type { DiscoverStackParamList } from '../../navigation/types';

type Props = {
  /** When true, hides the screen title row (used inside Discover hub). */
  embedded?: boolean;
};

const PAGE_SIZE = 20;
const SEARCH_DELAY_MS = 300;

/**
 * Discover → Businesses (3-01): approved listings from `GET /api/businesses`.
 * Search and category are filtered on the server; pages load with "Show more".
 */
export function BusinessesScreen({ embedded = false }: Props) {
  const navigation = useNavigation<NativeStackNavigationProp<DiscoverStackParamList>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { colors, spacing } = theme;

  const [input, setInput] = useState('');
  const [search, setSearch] = useState('');
  const [category, setCategory] = useState<string | null>(null);
  const [listings, setListings] = useState<PublicBusinessListing[]>([]);
  const [categories, setCategories] = useState<BusinessDirectoryCategory[]>([]);
  const [nextPage, setNextPage] = useState<number | null>(null);
  const [loadState, setLoadState] = useState<'loading' | 'ready' | 'error'>('loading');
  const [moreState, setMoreState] = useState<'idle' | 'loading' | 'error'>('idle');
  // Only the newest request may change the list; slower older answers are dropped.
  const requestRef = useRef(0);

  useEffect(() => {
    const timer = setTimeout(() => setSearch(input.trim()), SEARCH_DELAY_MS);
    return () => clearTimeout(timer);
  }, [input]);

  const loadFirstPage = useCallback(() => {
    const request = ++requestRef.current;
    setLoadState('loading');
    setMoreState('idle');
    fetchPublicBusinesses({ q: search, category, limit: PAGE_SIZE })
      .then((page) => {
        if (request !== requestRef.current) return;
        setListings(page.listings);
        setCategories(page.categories);
        setNextPage(page.paging.hasMore ? page.paging.nextPage : null);
        setLoadState('ready');
      })
      .catch(() => {
        if (request !== requestRef.current) return;
        setListings([]);
        setNextPage(null);
        setLoadState('error');
      });
  }, [category, search]);

  useEffect(() => {
    loadFirstPage();
  }, [loadFirstPage]);

  const loadMore = useCallback(() => {
    if (nextPage === null || moreState === 'loading') return;
    const request = requestRef.current;
    setMoreState('loading');
    fetchPublicBusinesses({ q: search, category, page: nextPage, limit: PAGE_SIZE })
      .then((page) => {
        if (request !== requestRef.current) return;
        setListings((prev) => {
          const seen = new Set(prev.map((item) => item.id));
          return [...prev, ...page.listings.filter((item) => !seen.has(item.id))];
        });
        setNextPage(page.paging.hasMore ? page.paging.nextPage : null);
        setMoreState('idle');
      })
      .catch(() => {
        if (request !== requestRef.current) return;
        setMoreState('error');
      });
  }, [category, moreState, nextPage, search]);

  const filtering = search !== '' || category !== null;
  const chips = category && !categories.some((item) => item.id === category)
    ? [{ id: category, label: category, count: 0 }, ...categories]
    : categories;

  return (
    <View style={[styles.flex, { backgroundColor: colors.background }]}>
      {!embedded ? <ScreenHeader title={t('discover.businesses')} /> : null}

      <ScrollView
        keyboardShouldPersistTaps="handled"
        contentContainerStyle={[styles.column, { padding: spacing.lg, gap: spacing.md }]}>
        <Button
          fullWidth
          variant="secondary"
          icon="add"
          label={t('businesses.listYourBusiness')}
          onPress={() => navigation.navigate('BusinessListingForm')}
        />

        <TextField
          icon="search-outline"
          value={input}
          onChangeText={setInput}
          placeholder={t('businesses.searchPlaceholder')}
          accessibilityLabel={t('businesses.searchPlaceholder')}
          autoCapitalize="none"
          autoCorrect={false}
          returnKeyType="search"
          onSubmitEditing={() => setSearch(input.trim())}
          right={
            input ? (
              <IconButton
                icon="close-circle"
                variant="ghost"
                accessibilityLabel={t('business.directory.clearSearch')}
                onPress={() => {
                  setInput('');
                  setSearch('');
                }}
              />
            ) : undefined
          }
        />

        {chips.length > 0 ? (
          <ScrollView
            horizontal
            showsHorizontalScrollIndicator={false}
            accessibilityLabel={t('business.directory.categories')}>
            <View style={[styles.row, { gap: spacing.sm }]}>
              <Chip
                label={t('businesses.categoryAll')}
                selected={category === null}
                onPress={() => setCategory(null)}
              />
              {chips.map((item) => (
                <Chip
                  key={item.id}
                  label={item.label}
                  selected={item.id === category}
                  onPress={() => setCategory(item.id === category ? null : item.id)}
                />
              ))}
            </View>
          </ScrollView>
        ) : null}

        {loadState === 'loading' ? (
          <View accessibilityLabel={t('common.loading')} accessibilityState={{ busy: true }}>
            <SkeletonRow />
            <SkeletonRow />
            <SkeletonRow />
          </View>
        ) : null}

        {loadState === 'error' ? (
          <EmptyState
            icon="cloud-offline-outline"
            title={t('business.directory.loadFailedTitle')}
            message={t('business.directory.loadFailedMessage')}
            actionLabel={t('common.tryAgain')}
            onAction={loadFirstPage}
          />
        ) : null}

        {loadState === 'ready' && listings.length === 0 ? (
          filtering ? (
            <EmptyState
              icon="search-outline"
              title={t('businesses.noResults')}
              message={t('business.directory.noResultsMessage')}
            />
          ) : (
            <EmptyState
              icon="storefront-outline"
              title={t('business.directory.emptyTitle')}
              message={t('business.directory.emptyMessage')}
            />
          )
        ) : null}

        {loadState === 'ready'
          ? listings.map((business) => (
              <BusinessCard
                key={business.id}
                business={business}
                onPress={() =>
                  navigation.navigate('BusinessDetail', { slug: business.slug, listing: business })
                }
              />
            ))
          : null}

        {loadState === 'ready' && moreState === 'error' ? (
          <Banner
            tone="error"
            message={t('business.directory.loadFailedMessage')}
            actionLabel={t('common.tryAgain')}
            onAction={loadMore}
          />
        ) : null}

        {loadState === 'ready' && nextPage !== null && moreState !== 'error' ? (
          <Button
            variant="ghost"
            label={t('business.directory.showMore')}
            loading={moreState === 'loading'}
            onPress={loadMore}
          />
        ) : null}
      </ScrollView>
    </View>
  );
}

const styles = StyleSheet.create({
  flex: { flex: 1 },
  // Readable width on a wide web window.
  column: { width: '100%', maxWidth: 720, alignSelf: 'center' },
  row: { flexDirection: 'row', alignItems: 'center' },
});
