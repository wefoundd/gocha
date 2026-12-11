import { ScrollView, StyleSheet, Text, View } from 'react-native';
import { useNavigation, useRoute } from '@react-navigation/native';
import type { RouteProp } from '@react-navigation/native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { ScreenContainer } from '../../components/app/ScreenContainer';
import { BusinessCatalogSection } from '../../components/business/BusinessCatalogSection';
import { IconButton, ScreenHeader, type IconName } from '../../components/ui';
import { getBusinessById } from '../../data/mock';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import type { DiscoverStackParamList } from '../../navigation/types';

export function BusinessDetailScreen() {
  const navigation = useNavigation();
  const route = useRoute<RouteProp<DiscoverStackParamList, 'BusinessDetail'>>();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { colors, spacing, radii, sizes } = theme;
  const font = { fontFamily: theme.typography.sans };
  const business = getBusinessById(route.params.businessId);

  if (!business) {
    return null;
  }

  const meta: { icon: IconName; label: string }[] = [
    { icon: 'time-outline', label: business.etaLabel },
    { icon: 'car-outline', label: business.feeLabel },
    { icon: 'location-outline', label: business.address },
  ];
  const ratingLine = t('businesses.ratingLine')
    .replace('{rating}', String(business.rating))
    .replace('{count}', String(business.reviewCount));

  return (
    <ScreenContainer>
      <ScreenHeader
        title={business.name}
        onBack={() => navigation.goBack()}
        backLabel={t('common.back')}
      />

      <ScrollView contentContainerStyle={[styles.column, { padding: spacing.lg, gap: spacing.md }]}>
        {/* The listing's own colour stands in for a cover photo (mock data). */}
        <View
          style={[styles.hero, { backgroundColor: business.imageColor, borderRadius: radii.card }]}
        />
        <View style={{ gap: spacing.xs }}>
          <Text accessibilityRole="header" style={[theme.text.largeTitle, font, { color: colors.text }]}>
            {business.name}
          </Text>
          <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>
            {ratingLine} · {business.priceLevel}
          </Text>
        </View>

        <View style={[styles.metaRow, { gap: spacing.md }]}>
          {meta.map((item) => (
            <View key={item.icon} style={[styles.row, { gap: spacing.xs }]}>
              <Ionicons name={item.icon} size={sizes.icon} color={colors.textSecondary} />
              <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>
                {item.label}
              </Text>
            </View>
          ))}
        </View>

        <Text style={[theme.text.body, font, { color: colors.textSecondary }]}>
          {business.description}
        </Text>

        {/* 3-09: the real catalog (slug or id); draws nothing until the business has one. */}
        <BusinessCatalogSection business={route.params.businessId} />

        {business.menu.map((section) => (
          <View key={section.id} style={{ gap: spacing.sm }}>
            <Text accessibilityRole="header" style={[theme.text.title, font, { color: colors.text }]}>
              {section.title}
            </Text>
            <View
              style={[
                styles.group,
                { borderColor: colors.border, borderRadius: radii.card, backgroundColor: colors.surface },
              ]}>
              {section.items.map((item, index) => (
                <View
                  key={item.id}
                  style={[
                    styles.row,
                    {
                      gap: spacing.md,
                      padding: spacing.md,
                      borderTopColor: colors.border,
                    },
                    index > 0 ? styles.divider : null,
                  ]}>
                  <View style={[styles.flex, { gap: spacing.xs }]}>
                    <Text style={[theme.text.label, font, { color: colors.text }]}>{item.name}</Text>
                    <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>
                      {item.description}
                    </Text>
                    <Text style={[theme.text.label, font, { color: colors.text }]}>{item.price}</Text>
                  </View>
                  <IconButton
                    icon="add"
                    variant="secondary"
                    accessibilityLabel={t('businesses.addItem').replace('{item}', item.name)}
                  />
                </View>
              ))}
            </View>
          </View>
        ))}
      </ScrollView>
    </ScreenContainer>
  );
}

const styles = StyleSheet.create({
  // Readable width on a wide web window.
  column: { width: '100%', maxWidth: 720, alignSelf: 'center' },
  hero: { width: '100%', aspectRatio: 3 },
  metaRow: { flexDirection: 'row', flexWrap: 'wrap' },
  row: { flexDirection: 'row', alignItems: 'center' },
  flex: { flex: 1 },
  group: { borderWidth: StyleSheet.hairlineWidth, overflow: 'hidden' },
  divider: { borderTopWidth: StyleSheet.hairlineWidth },
});
