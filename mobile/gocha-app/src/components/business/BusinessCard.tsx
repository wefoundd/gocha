import { Pressable, StyleSheet, Text, View } from 'react-native';

import type { Business } from '../../data/mock';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';

type Props = {
  business: Business;
  onPress: () => void;
};

export function BusinessCard({ business, onPress }: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { colors, spacing, radii, sizes } = theme;
  const font = { fontFamily: theme.typography.sans };
  const secondary = [theme.text.caption, font, { color: colors.textSecondary }];
  const reviews = t('businesses.ratingLine')
    .replace('{rating}', String(business.rating))
    .replace('{count}', String(business.reviewCount));

  return (
    <Pressable
      accessibilityRole="button"
      onPress={onPress}
      style={({ pressed }) => [
        styles.card,
        {
          gap: spacing.md,
          padding: spacing.md,
          borderColor: colors.border,
          borderRadius: radii.card,
          backgroundColor: pressed ? colors.surfaceAlt : colors.surface,
        },
      ]}>
      {/* The listing's own colour stands in for a photo (mock data). */}
      <View
        style={{
          width: sizes.avatarLg,
          height: sizes.avatarLg,
          backgroundColor: business.imageColor,
          borderRadius: radii.control,
        }}
      />
      <View style={[styles.body, { gap: spacing.xs }]}>
        <Text style={[theme.text.title, font, { color: colors.text }]}>{business.name}</Text>
        <Text style={secondary}>
          {reviews} · {business.priceLevel}
        </Text>
        <Text style={secondary}>
          {business.etaLabel} · {business.feeLabel}
        </Text>
        <Text style={secondary} numberOfLines={1}>
          {business.tags.join(' · ')}
        </Text>
      </View>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  card: { flexDirection: 'row', borderWidth: StyleSheet.hairlineWidth },
  body: { flex: 1 },
});
