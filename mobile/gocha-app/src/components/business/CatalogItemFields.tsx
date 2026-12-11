import type { ReactNode } from 'react';
import { ScrollView, StyleSheet, Text, View } from 'react-native';

import type { CatalogCurrencyOption } from '../../business/catalogApi';
import { draftKey, emptyOption, type DraftErrors, type ItemDraft, type OptionDraft } from '../../business/catalogDraft';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import { useGochaTheme } from '../../theme';
import { Button, Chip, IconButton, SegmentedControl, Stepper, Switch, TextField } from '../ui';

type Props = {
  draft: ItemDraft;
  setDraft: (update: (prev: ItemDraft) => ItemDraft) => void;
  /** Field → message key, as catalogDraft.draftToInput returns them. */
  errors: DraftErrors;
  decimals: number;
  currencies: CatalogCurrencyOption[];
  currencyLocked: boolean;
  /** Shown instead of the currency chips while locked; default: the catalog's one-currency note. */
  currencyLockedNote?: string;
  limits: { minDurationMinutes: number; maxDurationMinutes: number };
  /** Stock and availability (the live catalog editor). Off for AI draft items (3-06). */
  inventory?: boolean;
  /** Drawn right after the product/service switch (the catalog editor's photo row). */
  afterType?: ReactNode;
};

/**
 * The fields of one catalog item (3-09; shared with the 3-06 AI draft review):
 * type, name, description, price, currency, duration or stock, availability
 * and option groups. Edits a text draft only; the caller converts it with
 * catalogDraft.draftToInput and saves it.
 */
export function CatalogItemFields({
  draft,
  setDraft,
  errors,
  decimals,
  currencies,
  currencyLocked,
  currencyLockedNote,
  limits,
  inventory = true,
  afterType,
}: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { colors, spacing, radii } = theme;
  const font = { fontFamily: theme.typography.sans };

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
  const priceHelp = t('catalog.priceHelp').replace('{currency}', draft.currency);

  return (
    <>
      <SegmentedControl
        accessibilityLabel={t('catalog.type')}
        value={draft.type}
        onChange={(type) => patch({ type })}
        options={[
          { value: 'product', label: t('catalog.type.product') },
          { value: 'service', label: t('catalog.type.service') },
        ]}
      />

      {afterType}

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
            {currencyLockedNote ?? t('catalog.currencyLocked').replace('{currency}', draft.currency)}
          </Text>
        ) : (
          <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: spacing.sm }}>
            {currencies.map((currency) => (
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
          min={limits.minDurationMinutes}
          max={limits.maxDurationMinutes}
          step={5}
          onChange={(durationMinutes) => patch({ durationMinutes })}
          decrementLabel={t('catalog.shorter')}
          incrementLabel={t('catalog.longer')}
        />
      ) : inventory ? (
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
      ) : null}

      {inventory ? (
        <ToggleRow
          label={t('catalog.availableToggle')}
          value={draft.available}
          onChange={(available) => patch({ available })}
        />
      ) : null}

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
    </>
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
  group: { borderWidth: StyleSheet.hairlineWidth },
  rowCenter: { flexDirection: 'row', alignItems: 'center' },
  rowStart: { flexDirection: 'row', alignItems: 'flex-start' },
  selfStart: { alignSelf: 'flex-start' },
});
