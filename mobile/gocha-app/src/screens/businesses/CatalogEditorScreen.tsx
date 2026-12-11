import { useCallback, useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useFocusEffect, useNavigation, useRoute } from '@react-navigation/native';
import type { RouteProp } from '@react-navigation/native';

import { formatApiError } from '../../api/formatApiError';
import {
  fetchOwnerCatalog,
  moveId,
  reorderCatalog,
  setCatalogItemAvailability,
  type OwnerCatalog,
  type OwnerCatalogItem,
} from '../../business/catalogApi';
import { SettingsGroup, SettingsPage } from '../../components/app';
import { CatalogItemRow, type CatalogTag } from '../../components/business/CatalogItemRow';
import { CatalogItemSheet } from '../../components/business/CatalogItemSheet';
import { Banner, Button, EmptyState, IconButton, SkeletonRow, Switch } from '../../components/ui';
import { useLanguage } from '../../i18n/LanguageContext';
import type { SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

/**
 * The business owner's catalog editor (3-09): list, add/edit sheet,
 * availability switch per item, reorder with up/down buttons (works the same
 * with touch, mouse, keyboard and screen readers on every platform).
 */
export function CatalogEditorScreen() {
  const navigation = useNavigation();
  const route = useRoute<RouteProp<SettingsStackParamList, 'BusinessCatalog'>>();
  const { listingId } = route.params;
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { spacing } = theme;

  const [catalog, setCatalog] = useState<OwnerCatalog | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [busyId, setBusyId] = useState<number | null>(null);
  const [reordering, setReordering] = useState(false);
  const [editing, setEditing] = useState<OwnerCatalogItem | null>(null);
  const [sheetOpen, setSheetOpen] = useState(false);

  const load = useCallback(async () => {
    setError(null);
    try {
      setCatalog(await fetchOwnerCatalog(listingId));
    } catch (err) {
      setError(formatApiError(err, t('catalog.loadFailed')));
    } finally {
      setLoading(false);
    }
  }, [listingId, t]);

  useFocusEffect(
    useCallback(() => {
      void load();
    }, [load]),
  );

  function replaceItem(next: OwnerCatalogItem) {
    setCatalog((prev) => {
      if (!prev) return prev;
      const exists = prev.items.some((entry) => entry.id === next.id);
      const items = exists
        ? prev.items.map((entry) => (entry.id === next.id ? next : entry))
        : [...prev.items, next];
      // Every item shares one currency, so any item tells it.
      return { ...prev, items, currency: items[0]?.currency ?? null };
    });
  }

  async function toggle(item: OwnerCatalogItem, available: boolean) {
    setBusyId(item.id);
    setError(null);
    replaceItem({ ...item, available });
    try {
      replaceItem(await setCatalogItemAvailability(listingId, item.id, available));
    } catch (err) {
      replaceItem(item);
      setError(formatApiError(err, t('catalog.saveFailed')));
    } finally {
      setBusyId(null);
    }
  }

  async function move(item: OwnerCatalogItem, delta: -1 | 1) {
    if (!catalog) return;
    const ids = catalog.items.map((entry) => entry.id);
    const next = moveId(ids, item.id, delta);
    if (next === ids) return;
    const previous = catalog;
    const byId = new Map(catalog.items.map((entry) => [entry.id, entry]));
    setCatalog({ ...catalog, items: next.map((id) => byId.get(id)!) });
    setBusyId(item.id);
    setError(null);
    try {
      setCatalog(await reorderCatalog(listingId, next));
    } catch (err) {
      setCatalog(previous);
      setError(formatApiError(err, t('catalog.saveFailed')));
      void load();
    } finally {
      setBusyId(null);
    }
  }

  function openItem(item: OwnerCatalogItem | null) {
    setEditing(item);
    setSheetOpen(true);
  }

  function tagsFor(item: OwnerCatalogItem): CatalogTag[] {
    const tags: CatalogTag[] = [];
    if (!item.available) tags.push({ label: t('catalog.hidden'), tone: 'neutral' });
    if (item.soldOut) tags.push({ label: t('catalog.soldOut'), tone: 'danger' });
    else if (item.stock !== null) {
      tags.push({ label: t('catalog.inStock').replace('{count}', String(item.stock)), tone: 'neutral' });
    }
    return tags;
  }

  const items = catalog?.items ?? [];
  const full = catalog ? items.length >= catalog.limits.maxItems : false;

  return (
    <SettingsPage
      title={t('catalog.title')}
      intro={t('catalog.intro')}
      onBack={() => navigation.goBack()}
      right={
        items.length > 1 ? (
          <Button
            label={reordering ? t('catalog.done') : t('catalog.reorder')}
            variant="ghost"
            size="small"
            onPress={() => setReordering((value) => !value)}
          />
        ) : undefined
      }>
      <View style={{ gap: spacing.md, marginBottom: spacing.xl }}>
        {error ? (
          <Banner tone="error" message={error} actionLabel={t('catalog.retry')} onAction={() => void load()} />
        ) : null}
        {catalog?.currency ? (
          <Banner tone="info" message={t('catalog.currencyNote').replace('{currency}', catalog.currency)} />
        ) : null}
        {full ? <Banner tone="warning" message={t('catalog.limitReached')} /> : null}
        {catalog ? (
          <Button label={t('catalog.add')} icon="add" fullWidth disabled={full} onPress={() => openItem(null)} />
        ) : null}
      </View>

      {loading && !catalog ? (
        <View style={{ gap: spacing.md }}>
          <SkeletonRow />
          <SkeletonRow />
          <SkeletonRow />
        </View>
      ) : catalog && items.length === 0 ? (
        <EmptyState icon="pricetags-outline" title={t('catalog.emptyTitle')} message={t('catalog.emptyBody')} />
      ) : items.length > 0 ? (
        <SettingsGroup>
          {items.map((item, index) => (
            <CatalogItemRow
              key={item.id}
              item={item}
              divider={index > 0}
              tags={tagsFor(item)}
              onPress={reordering ? undefined : () => openItem(item)}
              right={
                reordering ? (
                  <View style={styles.moves}>
                    <IconButton
                      icon="chevron-up"
                      variant="ghost"
                      disabled={index === 0 || busyId !== null}
                      accessibilityLabel={t('catalog.moveUp').replace('{name}', item.name)}
                      onPress={() => void move(item, -1)}
                    />
                    <IconButton
                      icon="chevron-down"
                      variant="ghost"
                      disabled={index === items.length - 1 || busyId !== null}
                      accessibilityLabel={t('catalog.moveDown').replace('{name}', item.name)}
                      onPress={() => void move(item, 1)}
                    />
                  </View>
                ) : (
                  <Switch
                    value={item.available}
                    disabled={busyId === item.id}
                    onValueChange={(value) => void toggle(item, value)}
                    accessibilityLabel={t('catalog.availableFor').replace('{name}', item.name)}
                  />
                )
              }
            />
          ))}
        </SettingsGroup>
      ) : null}

      {catalog ? (
        <CatalogItemSheet
          visible={sheetOpen}
          onClose={() => setSheetOpen(false)}
          listingId={listingId}
          item={editing}
          catalog={catalog}
          onSaved={(saved) => {
            replaceItem(saved);
            setSheetOpen(false);
          }}
          onDeleted={(id) => {
            setCatalog((prev) => {
              if (!prev) return prev;
              const rest = prev.items.filter((entry) => entry.id !== id);
              return { ...prev, items: rest, currency: rest.length === 0 ? null : prev.currency };
            });
            setSheetOpen(false);
          }}
        />
      ) : null}
    </SettingsPage>
  );
}

const styles = StyleSheet.create({
  moves: { flexDirection: 'row' },
});
