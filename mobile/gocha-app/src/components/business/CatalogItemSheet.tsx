import { useEffect, useMemo, useState } from 'react';
import { Image, Pressable, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { formatApiError } from '../../api/formatApiError';
import {
  createCatalogItem,
  deleteCatalogItem,
  removeCatalogItemPhoto,
  updateCatalogItem,
  uploadCatalogItemPhoto,
  type CatalogCurrencyOption,
  type OwnerCatalog,
  type OwnerCatalogItem,
} from '../../business/catalogApi';
import { draftFromItem, draftToInput, emptyDraft, type DraftErrors, type ItemDraft } from '../../business/catalogDraft';
import { currencyDecimals } from '../../business/catalogMoney';
import { MEDIA_PICKING_SUPPORTED, pickImage, toUploadFile } from '../../chat/pickMedia';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { Banner, Button, Sheet } from '../ui';
import { CatalogItemFields } from './CatalogItemFields';

type Props = {
  visible: boolean;
  onClose: () => void;
  listingId: number;
  /** null: a new item. */
  item: OwnerCatalogItem | null;
  catalog: OwnerCatalog;
  onSaved: (item: OwnerCatalogItem) => void;
  onDeleted: (itemId: number) => void;
};

type PendingPhoto = { file: Blob; name: string; preview: string };

/**
 * Add / edit one catalog item (3-09): type, name, description, price in the
 * catalog currency, stock or duration, availability, photo and option groups.
 * Prices are converted to integer minor units before they are sent.
 */
export function CatalogItemSheet({ visible, onClose, listingId, item, catalog, onSaved, onDeleted }: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { colors, spacing, radii, sizes } = theme;
  const font = { fontFamily: theme.typography.sans };

  const defaultCurrency = catalog.currency ?? catalog.currencies[0]?.code ?? 'USD';
  const [draft, setDraft] = useState<ItemDraft>(() => emptyDraft(defaultCurrency));
  const [errors, setErrors] = useState<DraftErrors>({});
  const [serverError, setServerError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [photo, setPhoto] = useState<PendingPhoto | null>(null);
  const [dropPhoto, setDropPhoto] = useState(false);
  const [deleteArmed, setDeleteArmed] = useState(false);

  useEffect(() => {
    if (!visible) return;
    setDraft(item ? draftFromItem(item) : emptyDraft(defaultCurrency));
    setErrors({});
    setServerError(null);
    setPhoto(null);
    setDropPhoto(false);
    setDeleteArmed(false);
    // Reset only when the sheet opens for an item.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [visible, item?.id]);

  // One currency per business: it can only be chosen while no other item exists.
  const otherItems = catalog.items.filter((entry) => entry.id !== item?.id).length;
  const currencyLocked = otherItems > 0 && catalog.currency !== null;
  const decimals = useMemo(() => {
    const known: CatalogCurrencyOption | undefined = catalog.currencies.find((c) => c.code === draft.currency);
    return currencyDecimals(draft.currency, known?.decimals);
  }, [catalog.currencies, draft.currency]);

  async function choosePhoto() {
    const picked = await pickImage();
    if (!picked) return;
    const file = await toUploadFile(picked);
    setPhoto({ file, name: picked.fileName, preview: picked.uri });
    setDropPhoto(false);
  }

  async function save() {
    const result = draftToInput(draft, decimals, catalog.limits.maxPriceMinor);
    if (!result.ok) {
      setErrors(result.errors);
      return;
    }
    setErrors({});
    setServerError(null);
    setSaving(true);
    try {
      let saved = item
        ? await updateCatalogItem(listingId, item.id, result.input)
        : await createCatalogItem(listingId, result.input);
      if (photo) {
        saved = await uploadCatalogItemPhoto(listingId, saved.id, photo.file, photo.name);
      } else if (dropPhoto && saved.photoUrl) {
        saved = await removeCatalogItemPhoto(listingId, saved.id);
      }
      onSaved(saved);
    } catch (error) {
      setServerError(formatApiError(error, t('catalog.saveFailed')));
    } finally {
      setSaving(false);
    }
  }

  async function remove() {
    if (!item) return;
    if (!deleteArmed) {
      setDeleteArmed(true);
      return;
    }
    setSaving(true);
    try {
      await deleteCatalogItem(listingId, item.id);
      onDeleted(item.id);
    } catch (error) {
      setServerError(formatApiError(error, t('catalog.saveFailed')));
    } finally {
      setSaving(false);
    }
  }

  const preview = photo?.preview ?? (dropPhoto ? null : item?.photoUrl ?? null);

  return (
    <Sheet
      visible={visible}
      onClose={onClose}
      closeLabel={t('common.close')}
      title={item ? t('catalog.editItem') : t('catalog.newItem')}
      footer={
        <View style={{ gap: spacing.sm }}>
          {serverError ? <Banner tone="error" message={serverError} /> : null}
          <Button label={t('common.save')} loading={saving} fullWidth onPress={() => void save()} />
        </View>
      }>
      <View style={{ gap: spacing.lg, paddingBottom: spacing.lg }}>
        <CatalogItemFields
          draft={draft}
          setDraft={setDraft}
          errors={errors}
          decimals={decimals}
          currencies={catalog.currencies}
          currencyLocked={currencyLocked}
          limits={catalog.limits}
          afterType={
          <View style={[styles.photoRow, { gap: spacing.md }]}>
            <Pressable
              onPress={MEDIA_PICKING_SUPPORTED ? () => void choosePhoto() : undefined}
              accessibilityRole="button"
              accessibilityLabel={preview ? t('catalog.changePhoto') : t('catalog.addPhoto')}
              style={[
                styles.photo,
                { borderRadius: radii.control, backgroundColor: colors.surfaceAlt, borderColor: colors.border },
              ]}>
              {preview ? (
                <Image source={{ uri: preview }} style={StyleSheet.absoluteFill} />
              ) : (
                <Ionicons name="camera-outline" size={sizes.iconLg} color={colors.textSecondary} />
              )}
            </Pressable>
            <View style={{ gap: spacing.xs, flex: 1, alignItems: 'flex-start' }}>
              <Button
                label={preview ? t('catalog.changePhoto') : t('catalog.addPhoto')}
                variant="secondary"
                size="small"
                icon="image-outline"
                onPress={() => void choosePhoto()}
              />
              {preview ? (
                <Button
                  label={t('catalog.removePhoto')}
                  variant="ghost"
                  size="small"
                  onPress={() => {
                    setPhoto(null);
                    setDropPhoto(true);
                  }}
                />
              ) : null}
            </View>
          </View>
          }
        />

        {item ? (
          <View style={{ gap: spacing.sm }}>
            <Button
              label={t('catalog.delete')}
              variant="destructive"
              icon="trash-outline"
              disabled={saving}
              fullWidth
              onPress={() => void remove()}
            />
            {deleteArmed ? (
              <Text style={[theme.text.caption, font, styles.center, { color: colors.dangerText }]}>
                {t('catalog.deleteConfirm')}
              </Text>
            ) : null}
          </View>
        ) : null}
      </View>
    </Sheet>
  );
}

const styles = StyleSheet.create({
  center: { textAlign: 'center' },
  photoRow: { flexDirection: 'row', alignItems: 'center' },
  photo: {
    width: 88,
    height: 88,
    overflow: 'hidden',
    alignItems: 'center',
    justifyContent: 'center',
    borderWidth: StyleSheet.hairlineWidth,
  },
});
