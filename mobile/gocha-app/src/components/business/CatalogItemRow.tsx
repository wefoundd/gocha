import type { ReactNode } from 'react';
import { Image, Pressable, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import type { PublicCatalogItem } from '../../business/catalogApi';
import { formatDelta, formatMinor } from '../../business/catalogMoney';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { isolate } from '../ui/structuredCardModel';

export type CatalogTag = { label: string; tone: 'neutral' | 'danger' | 'primary' };

type Props = {
  item: PublicCatalogItem;
  /** Small status words under the price, e.g. "Hidden", "Sold out". */
  tags?: CatalogTag[];
  /** Show each option group with its choices (public page). */
  showOptions?: boolean;
  /** Trailing controls, e.g. the availability switch. */
  right?: ReactNode;
  onPress?: () => void;
  divider?: boolean;
  accessibilityHint?: string;
};

/**
 * One catalog item: photo, name, description, price and tags. Used by the
 * owner's editor and the read-only section on the business page (3-09).
 */
export function CatalogItemRow({ item, tags = [], showOptions = false, right, onPress, divider = false, accessibilityHint }: Props) {
  const { theme } = useGochaTheme();
  const { t, language, rtl } = useLanguage();
  // Every line starts on the app's side whatever script the owner typed in;
  // user text sits in a first-strong isolate (as the structured card does).
  const line = { writingDirection: rtl ? 'rtl' : 'ltr', textAlign: 'auto' } as const;
  const { colors, spacing, radii, sizes } = theme;
  const font = { fontFamily: theme.typography.sans };
  const price = formatMinor(item.priceMinor, item.currency, item.currencyDecimals, language);
  const allTags: CatalogTag[] = [
    ...(item.type === 'service' && item.durationMinutes
      ? [{ label: t('catalog.minutes').replace('{count}', String(item.durationMinutes)), tone: 'primary' as const }]
      : []),
    ...tags,
  ];

  const tagColors = {
    neutral: { bg: colors.surfaceAlt, fg: colors.textSecondary },
    danger: { bg: colors.dangerSoft, fg: colors.dangerText },
    primary: { bg: colors.primarySoft, fg: colors.primaryText },
  };

  const body = (
    <View
      style={[
        styles.row,
        { gap: spacing.md, padding: spacing.md, borderTopColor: colors.border },
        divider ? styles.divider : null,
      ]}>
      {item.photoUrl ? (
        <Image
          source={{ uri: item.photoUrl }}
          accessibilityIgnoresInvertColors
          style={[styles.photo, { borderRadius: radii.control, backgroundColor: colors.surfaceAlt }]}
        />
      ) : (
        <View style={[styles.photo, styles.center, { borderRadius: radii.control, backgroundColor: colors.surfaceAlt }]}>
          <Ionicons
            name={item.type === 'service' ? 'time-outline' : 'pricetag-outline'}
            size={sizes.iconLg}
            color={colors.textSecondary}
          />
        </View>
      )}
      <View style={[styles.flex, { gap: spacing.xs / 2 }]}>
        <Text style={[theme.text.label, font, line, { color: colors.text }]} numberOfLines={2}>
          {isolate(item.name)}
        </Text>
        {item.description ? (
          <Text style={[theme.text.caption, font, line, { color: colors.textSecondary }]} numberOfLines={3}>
            {isolate(item.description)}
          </Text>
        ) : null}
        {showOptions
          ? item.options.map((group) => (
              <Text key={group.id} style={[theme.text.caption, font, line, { color: colors.textSecondary }]}>
                {isolate(group.name)}
                {group.required ? ` (${t('catalog.required')})` : ''}:{' '}
                {group.values
                  .map((value) => {
                    const delta = formatDelta(value.priceDeltaMinor, item.currency, item.currencyDecimals, language);
                    return delta ? `${isolate(value.name)} ${isolate(delta)}` : isolate(value.name);
                  })
                  .join(' · ')}
              </Text>
            ))
          : null}
        <View style={[styles.tags, { gap: spacing.sm, marginTop: spacing.xs / 2 }]}>
          <Text style={[theme.text.label, font, { color: colors.text }]}>{price}</Text>
          {allTags.map((tag) => (
            <View
              key={tag.label}
              style={{
                backgroundColor: tagColors[tag.tone].bg,
                borderRadius: radii.pill,
                paddingHorizontal: spacing.sm,
                paddingVertical: 2,
              }}>
              <Text style={[theme.text.small, font, { color: tagColors[tag.tone].fg }]}>{tag.label}</Text>
            </View>
          ))}
        </View>
      </View>
      {right}
    </View>
  );

  if (!onPress) {
    return body;
  }
  return (
    <Pressable
      onPress={onPress}
      accessibilityRole="button"
      accessibilityHint={accessibilityHint}
      style={({ pressed }) => (pressed ? { backgroundColor: colors.surfaceAlt } : null)}>
      {body}
    </Pressable>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center' },
  divider: { borderTopWidth: StyleSheet.hairlineWidth },
  photo: { width: 64, height: 64, overflow: 'hidden' },
  center: { alignItems: 'center', justifyContent: 'center' },
  flex: { flex: 1, minWidth: 0 },
  tags: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center' },
});
