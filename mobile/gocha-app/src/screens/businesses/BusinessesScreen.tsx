import { useMemo, useState } from 'react';
import { ScrollView, StyleSheet, Text, View } from 'react-native';
import { useNavigation } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';
import Ionicons from '@expo/vector-icons/Ionicons';

import { BusinessCard } from '../../components/business';
import { Button, Chip, EmptyState, ScreenHeader, TextField } from '../../components/ui';
import { businessCategories, businesses } from '../../data/mock';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import { useGochaTheme } from '../../theme';
import type { DiscoverStackParamList } from '../../navigation/types';

type Props = {
  /** When true, hides the screen title row (used inside Discover hub). */
  embedded?: boolean;
};

const CATEGORY_KEYS: Record<string, StringKey> = {
  all: 'businesses.categoryAll',
  food: 'businesses.categoryFood',
  groceries: 'businesses.categoryGroceries',
  pharmacy: 'businesses.categoryPharmacy',
  services: 'businesses.categoryServices',
  shop: 'businesses.categoryShop',
};

export function BusinessesScreen({ embedded = false }: Props) {
  const navigation =
    useNavigation<NativeStackNavigationProp<DiscoverStackParamList>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { colors, spacing, sizes } = theme;
  const [query, setQuery] = useState('');
  const [category, setCategory] = useState('all');

  const filtered = useMemo(() => {
    return businesses.filter((b) => {
      const matchesCategory = category === 'all' || b.category === category;
      const q = query.trim().toLowerCase();
      const matchesQuery =
        !q ||
        b.name.toLowerCase().includes(q) ||
        b.tags.some((tag) => tag.includes(q));
      return matchesCategory && matchesQuery;
    });
  }, [category, query]);

  return (
    <View style={[styles.flex, { backgroundColor: colors.background }]}>
      {!embedded ? <ScreenHeader title={t('discover.businesses')} /> : null}

      <ScrollView
        keyboardShouldPersistTaps="handled"
        contentContainerStyle={{ padding: spacing.lg, gap: spacing.md }}>
        <Button
          fullWidth
          icon="add"
          label={t('businesses.listYourBusiness')}
          onPress={() => navigation.navigate('BusinessListingForm')}
        />

        <View style={[styles.row, { gap: spacing.xs }]}>
          <Ionicons name="location-outline" size={sizes.icon} color={colors.primaryText} />
          <Text
            style={[
              theme.text.caption,
              { color: colors.textSecondary, fontFamily: theme.typography.sans },
            ]}>
            {t('businesses.currentLocation')}
          </Text>
        </View>

        <TextField
          icon="search-outline"
          value={query}
          onChangeText={setQuery}
          placeholder={t('businesses.searchPlaceholder')}
          accessibilityLabel={t('businesses.searchPlaceholder')}
          autoCapitalize="none"
          autoCorrect={false}
        />

        <ScrollView horizontal showsHorizontalScrollIndicator={false}>
          <View style={[styles.row, { gap: spacing.sm }]}>
            {businessCategories.map((cat) => {
              const key = CATEGORY_KEYS[cat.id];
              return (
                <Chip
                  key={cat.id}
                  label={key ? t(key) : cat.label}
                  selected={cat.id === category}
                  onPress={() => setCategory(cat.id)}
                />
              );
            })}
          </View>
        </ScrollView>

        {filtered.length === 0 ? (
          <EmptyState icon="search-outline" title={t('businesses.noResults')} />
        ) : null}

        {filtered.map((business) => (
          <BusinessCard
            key={business.id}
            business={business}
            onPress={() =>
              navigation.navigate('BusinessDetail', { businessId: business.id })
            }
          />
        ))}
      </ScrollView>
    </View>
  );
}

const styles = StyleSheet.create({
  flex: { flex: 1 },
  row: { flexDirection: 'row', alignItems: 'center' },
});
