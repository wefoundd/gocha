import { useEffect, useRef, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';

import { fetchPublicCatalog, type PublicCatalogItem } from '../../business/catalogApi';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { CatalogItemRow } from './CatalogItemRow';

type Props = {
  /** The business's slug or id. */
  business: string | number;
  /** The loaded items, so the page can offer Order / Book (3-11). */
  onLoaded?: (items: PublicCatalogItem[]) => void;
};

/**
 * Read-only catalog on the public business page (3-09): available items of
 * an approved business. Draws nothing while loading, on an error, for a
 * business that is not approved (404) or when the catalog is empty, so it can
 * sit on any business page without its own states.
 */
export function BusinessCatalogSection({ business, onLoaded }: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { colors, spacing, radii } = theme;
  const [items, setItems] = useState<PublicCatalogItem[]>([]);
  const loadedRef = useRef(onLoaded);
  loadedRef.current = onLoaded;

  useEffect(() => {
    let live = true;
    setItems([]);
    fetchPublicCatalog(business)
      .then((catalog) => {
        if (live) {
          setItems(catalog.items);
          loadedRef.current?.(catalog.items);
        }
      })
      .catch(() => {
        if (live) setItems([]);
      });
    return () => {
      live = false;
    };
  }, [business]);

  if (items.length === 0) {
    return null;
  }

  return (
    <View style={{ gap: spacing.sm }} testID="business-catalog">
      <Text
        accessibilityRole="header"
        style={[theme.text.title, { color: colors.text, fontFamily: theme.typography.sans }]}>
        {t('catalog.publicTitle')}
      </Text>
      <View
        style={[
          styles.group,
          { borderColor: colors.border, borderRadius: radii.card, backgroundColor: colors.surface },
        ]}>
        {items.map((item, index) => (
          <CatalogItemRow
            key={item.id}
            item={item}
            showOptions
            divider={index > 0}
            tags={item.soldOut ? [{ label: t('catalog.soldOut'), tone: 'danger' }] : []}
          />
        ))}
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  group: { borderWidth: StyleSheet.hairlineWidth, overflow: 'hidden' },
});
