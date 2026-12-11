import { Pressable, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import type { PublicBusinessListing } from '../../api/client';
import { industryLabel } from '../../data/businessIndustries';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { Avatar } from '../ui';
import { isolate } from '../ui/structuredCardModel';

type Props = {
  business: PublicBusinessListing;
  onPress: () => void;
};

/** One approved listing in Discover → Businesses (3-01). */
export function BusinessCard({ business, onPress }: Props) {
  const { theme } = useGochaTheme();
  const { t, rtl } = useLanguage();
  const { colors, spacing, radii, sizes } = theme;
  // Names and descriptions are often in another script than the app language;
  // every line starts on the app language's side (as in StructuredCard).
  const font = { fontFamily: theme.typography.sans, writingDirection: rtl ? 'rtl' : 'ltr', textAlign: 'auto' } as const;
  const secondary = [theme.text.caption, font, { color: colors.textSecondary }];
  const category = business.category ? industryLabel(business.category) : null;
  const place = business.noPhysicalAddress ? t('business.onlineOnly') : business.address;

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={[business.name, business.isVerified ? t('business.verified') : null, category, place]
        .filter(Boolean)
        .join(', ')}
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
      <Avatar name={business.name} uri={business.logoPhotoUrl} size="large" decorative />
      <View style={[styles.body, { gap: spacing.xs }]}>
        <View style={[styles.row, { gap: spacing.xs }]}>
          <Text numberOfLines={1} style={[theme.text.title, font, styles.shrink, { color: colors.text }]}>
            {isolate(business.name)}
          </Text>
          {business.isVerified ? (
            <Ionicons name="checkmark-circle" size={sizes.icon - 4} color={colors.primaryText} />
          ) : null}
        </View>
        {category ? <Text style={secondary} numberOfLines={1}>{isolate(category)}</Text> : null}
        {place ? <Text style={secondary} numberOfLines={1}>{isolate(place)}</Text> : null}
        {business.description ? (
          <Text style={secondary} numberOfLines={2}>
            {isolate(business.description)}
          </Text>
        ) : null}
      </View>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  card: { flexDirection: 'row', alignItems: 'flex-start', borderWidth: StyleSheet.hairlineWidth },
  body: { flex: 1 },
  row: { flexDirection: 'row', alignItems: 'center' },
  shrink: { flexShrink: 1 },
});
