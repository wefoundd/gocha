import { useEffect, useMemo, useState } from 'react';
import { Image, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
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
import {
  draftFromItem,
  draftKey,
  draftToInput,
  emptyDraft,
  emptyOption,
  type DraftErrors,
  type ItemDraft,
  type OptionDraft,
} from '../../business/catalogDraft';
import { currencyDecimals } from '../../business/catalogMoney';
import { MEDIA_PICKING_SUPPORTED, pickImage, toUploadFile } from '../../chat/pickMedia';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import { useGochaTheme } from '../../theme';
import {
  Banner,
  Button,
  Chip,
  IconButton,
  SegmentedControl,
  Sheet,
  Stepper,
  Switch,
  TextField,
} from '../ui';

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

  const err = (key: string): string | undefined => {
    const k = errors[key];
    return k ? t(k as StringKey).replace('{currency}', draft.currency) : undefined;
  };
  const patch = (next: Partial<ItemDraft>) => setDraft((prev) => ({ ...prev, ...next }));
  const patchOption = (key: string, next: Partial<OptionDraft>) =>
    setDraft((prev) => ({
      ...prev,
      options: prev.options.map((group) => (group.key === key ? { ...group, ...next } : group)),
    }));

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
  const priceHelp = t('catalog.priceHelp').replace('{currency}', draft.currency);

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
        <SegmentedControl
          accessibilityLabel={t('catalog.type')}
          value={draft.type}
          onChange={(type) => patch({ type })}
          options={[
            { value: 'product', label: t('catalog.type.product') },
            { value: 'service', label: t('catalog.type.service') },
          ]}
        />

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

        <TextField
          label={t('catalog.name')}
          value={draft.name}
          onChangeText={(name) => patch({ name })}
          placeholder={t('catalog.namePlaceholder')}
          maxLength={120}
          error={err('name')}
        />
        <TextField
          label={t('catalog.description')}
          value={draft.description}
          onChangeText={(description) => patch({ description })}
          multiline
          maxLength={1000}
        />

        <TextField
          label={`${t('catalog.price')} (${draft.currency})`}
          value={draft.price}
          onChangeText={(price) => patch({ price })}
          keyboardType={decimals === 0 ? 'number-pad' : 'decimal-pad'}
          placeholder={decimals === 0 ? '0' : '0.00'}
          helperText={priceHelp}
          error={err('price')}
        />

        <View style={{ gap: spacing.sm }}>
          <Text style={[theme.text.small, font, { color: colors.textSecondary }]}>{t('catalog.currency')}</Text>
          {currencyLocked ? (
            <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>
              {t('catalog.currencyLocked').replace('{currency}', draft.currency)}
            </Text>
          ) : (
            <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: spacing.sm }}>
              {catalog.currencies.map((currency) => (
                <Chip
                  key={currency.code}
                  label={currency.code}
                  selected={draft.currency === currency.code}
                  onPress={() => patch({ currency: currency.code })}
                />
              ))}
            </ScrollView>
          )}
        </View>

        {draft.type === 'service' ? (
          <Stepper
            label={t('catalog.duration')}
            value={draft.durationMinutes}
            min={catalog.limits.minDurationMinutes}
            max={catalog.limits.maxDurationMinutes}
            step={5}
            onChange={(durationMinutes) => patch({ durationMinutes })}
            decrementLabel={t('catalog.shorter')}
            incrementLabel={t('catalog.longer')}
          />
        ) : (
          <View style={{ gap: spacing.sm }}>
            <ToggleRow
              label={t('catalog.trackStock')}
              hint={t('catalog.stockHelp')}
              value={draft.trackStock}
              onChange={(trackStock) => patch({ trackStock })}
            />
            {draft.trackStock ? (
              <TextField
                label={t('catalog.stock')}
                value={draft.stock}
                onChangeText={(stock) => patch({ stock })}
                keyboardType="number-pad"
                placeholder="0"
                error={err('stock')}
              />
            ) : null}
          </View>
        )}

        <ToggleRow
          label={t('catalog.availableToggle')}
          value={draft.available}
          onChange={(available) => patch({ available })}
        />

        <View style={{ gap: spacing.md }}>
          <View style={{ gap: spacing.xs }}>
            <Text accessibilityRole="header" style={[theme.text.title, font, { color: colors.text }]}>
              {t('catalog.options')}
            </Text>
            <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>{t('catalog.optionsHelp')}</Text>
          </View>

          {draft.options.map((group) => (
            <View
              key={group.key}
              style={[
                styles.group,
                { gap: spacing.md, padding: spacing.md, borderRadius: radii.card, borderColor: colors.border },
              ]}>
              <View style={[styles.rowCenter, { gap: spacing.sm }]}>
                <TextField
                  style={styles.flex}
                  label={t('catalog.optionName')}
                  value={group.name}
                  onChangeText={(name) => patchOption(group.key, { name })}
                  placeholder={t('catalog.optionNamePlaceholder')}
                  maxLength={60}
                  error={err(`options.${group.key}`)}
                />
                <IconButton
                  icon="trash-outline"
                  variant="ghost"
                  accessibilityLabel={t('catalog.removeOption')}
                  onPress={() =>
                    setDraft((prev) => ({ ...prev, options: prev.options.filter((g) => g.key !== group.key) }))
                  }
                />
              </View>
              <SegmentedControl
                accessibilityLabel={t('catalog.selection')}
                value={group.selection}
                onChange={(selection) => patchOption(group.key, { selection })}
                options={[
                  { value: 'single', label: t('catalog.selection.single') },
                  { value: 'multi', label: t('catalog.selection.multi') },
                ]}
              />
              <ToggleRow
                label={t('catalog.optionRequired')}
                value={group.required}
                onChange={(required) => patchOption(group.key, { required })}
              />
              {group.values.map((value) => (
                <View key={value.key} style={[styles.rowStart, { gap: spacing.sm }]}>
                  <TextField
                    style={styles.flex2}
                    label={t('catalog.choice')}
                    value={value.name}
                    maxLength={60}
                    onChangeText={(name) =>
                      patchOption(group.key, {
                        values: group.values.map((v) => (v.key === value.key ? { ...v, name } : v)),
                      })
                    }
                    error={err(`choice.${value.key}`)}
                  />
                  <TextField
                    style={styles.flex}
                    label={`${t('catalog.choicePrice')} (${draft.currency})`}
                    value={value.price}
                    keyboardType={decimals === 0 ? 'number-pad' : 'decimal-pad'}
                    placeholder="0"
                    onChangeText={(price) =>
                      patchOption(group.key, {
                        values: group.values.map((v) => (v.key === value.key ? { ...v, price } : v)),
                      })
                    }
                    error={err(`choicePrice.${value.key}`)}
                  />
                  <IconButton
                    icon="close"
                    variant="ghost"
                    disabled={group.values.length <= 1}
                    accessibilityLabel={t('catalog.removeChoice')}
                    style={{ marginTop: spacing.xl }}
                    onPress={() =>
                      patchOption(group.key, { values: group.values.filter((v) => v.key !== value.key) })
                    }
                  />
                </View>
              ))}
              <Button
                label={t('catalog.addChoice')}
                variant="ghost"
                size="small"
                icon="add"
                disabled={group.values.length >= 30}
                onPress={() =>
                  patchOption(group.key, { values: [...group.values, { key: draftKey(), name: '', price: '' }] })
                }
                style={styles.selfStart}
              />
            </View>
          ))}

          <Button
            label={t('catalog.addOption')}
            variant="secondary"
            icon="add"
            disabled={draft.options.length >= 10}
            onPress={() => setDraft((prev) => ({ ...prev, options: [...prev.options, emptyOption()] }))}
            style={styles.selfStart}
          />
        </View>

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

function ToggleRow({
  label,
  hint,
  value,
  onChange,
}: {
  label: string;
  hint?: string;
  value: boolean;
  onChange: (next: boolean) => void;
}) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes } = theme;
  const font = { fontFamily: theme.typography.sans };
  return (
    <View style={[styles.rowCenter, { gap: spacing.md, minHeight: sizes.touch }]}>
      <View style={styles.flex}>
        <Text style={[theme.text.body, font, { color: colors.text }]}>{label}</Text>
        {hint ? <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>{hint}</Text> : null}
      </View>
      <Switch value={value} onValueChange={onChange} accessibilityLabel={label} />
    </View>
  );
}

const styles = StyleSheet.create({
  flex: { flex: 1 },
  flex2: { flex: 2 },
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
  group: { borderWidth: StyleSheet.hairlineWidth },
  rowCenter: { flexDirection: 'row', alignItems: 'center' },
  rowStart: { flexDirection: 'row', alignItems: 'flex-start' },
  selfStart: { alignSelf: 'flex-start' },
});
