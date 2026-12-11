import { useMemo, useState, type ReactNode } from 'react';
import { Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { ApiError, type BusinessIndustry } from '../../api/client';
import { formatApiError } from '../../api/formatApiError';
import {
  applyBusinessDraft,
  type ApplyResult,
  type BusinessDraftResult,
  type BusinessDraftRun,
} from '../../business/aiDraftApi';
import {
  buildApplyPayload,
  changeCurrency,
  chosenCounts,
  draftToForm,
  hoursTag,
  itemTag,
  mapApplyErrors,
  textFieldTag,
  type FieldTag,
  type ProfileFieldKey,
  type ReviewErrors,
  type ReviewForm,
  type ServerErrors,
  type TextFieldKey,
} from '../../business/aiDraftReview';
import type { OwnerCatalog } from '../../business/catalogApi';
import type { ItemDraft } from '../../business/catalogDraft';
import { currencyDecimals, formatMinor, parsePriceInput } from '../../business/catalogMoney';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import { useGochaTheme } from '../../theme';
import { AddressAutocompleteField } from '../places/AddressAutocompleteField';
import { Banner, Button, Chip, Switch, TextField } from '../ui';
import { isolate } from '../ui/structuredCardModel';
import { DraftItemSheet } from './DraftItemSheet';
import { IndustryPicker } from './IndustryPicker';
import { OpeningHoursEditor } from './OpeningHoursEditor';

type Props = {
  listingId: number;
  run: BusinessDraftRun & { draft: BusinessDraftResult };
  /** Profile details are written only while the listing is not under review or live. */
  profileEditable: boolean;
  catalog: OwnerCatalog;
  industries: BusinessIndustry[];
  showPhotosLink: boolean;
  onOpenPhotos: () => void;
  onApplied: (result: ApplyResult) => void;
  /** The draft is gone (already approved elsewhere, or expired). */
  onGone: () => void;
  onStartOver: () => void;
};

const FIELD_LABELS: Record<ProfileFieldKey, StringKey> = {
  category: 'aiSetup.field.category',
  description: 'aiSetup.field.description',
  phone: 'aiSetup.field.phone',
  email: 'aiSetup.field.email',
  address: 'aiSetup.field.address',
  openingHours: 'aiSetup.field.openingHours',
};

const TAG_LABELS: Record<FieldTag, StringKey> = {
  aiDraft: 'aiSetup.tag.aiDraft',
  edited: 'aiSetup.tag.edited',
  notFound: 'aiSetup.tag.notFound',
};

/**
 * The owner checks the AI draft (3-06): every detail and item is marked as an
 * AI draft, can be edited and included or left out, and one "Approve and
 * save" sends all of it in one call. Draft text is shown as plain text only.
 */
export function AiDraftReview({
  listingId,
  run,
  profileEditable,
  catalog,
  industries,
  showPhotosLink,
  onOpenPhotos,
  onApplied,
  onGone,
  onStartOver,
}: Props) {
  const { theme } = useGochaTheme();
  const { t, language } = useLanguage();
  const { colors, spacing, radii, sizes } = theme;
  const font = { fontFamily: theme.typography.sans };

  const decimalsFor = useMemo(
    () => (code: string) => currencyDecimals(code, catalog.currencies.find((entry) => entry.code === code)?.decimals),
    [catalog.currencies],
  );
  const [form, setForm] = useState<ReviewForm>(() =>
    draftToForm(run.draft, {
      catalogCurrency: catalog.items.length > 0 ? catalog.currency : null,
      fallbackCurrency: catalog.currencies[0]?.code ?? 'USD',
      decimalsFor,
      profileEditable,
    }),
  );
  const [localErrors, setLocalErrors] = useState<ReviewErrors | null>(null);
  const [serverErrors, setServerErrors] = useState<ServerErrors | null>(null);
  const [generalError, setGeneralError] = useState<string | null>(null);
  const [applying, setApplying] = useState(false);
  const [editingKey, setEditingKey] = useState<string | null>(null);

  const decimals = decimalsFor(form.currency);
  const counts = chosenCounts(form);
  const editing = form.items.find((entry) => entry.key === editingKey) ?? null;

  const card = {
    borderWidth: StyleSheet.hairlineWidth,
    borderColor: colors.border,
    borderRadius: radii.card,
    backgroundColor: colors.surface,
  };
  const sectionTitle = [theme.text.title, font, { color: colors.text }];
  const caption = [theme.text.caption, font, { color: colors.textSecondary }];

  function fieldError(key: ProfileFieldKey): string | undefined {
    const server = serverErrors?.fields[key];
    if (server) return server;
    const local = localErrors?.fields[key];
    return local ? t(local) : undefined;
  }

  function setText(key: TextFieldKey, value: string, placeId?: string | null) {
    setForm((prev) => ({
      ...prev,
      placeId: placeId !== undefined ? placeId : prev.placeId,
      text: {
        ...prev.text,
        // Typing into a detail means the owner wants it.
        [key]: { ...prev.text[key], value, include: prev.text[key].include || value.trim() !== '' },
      },
    }));
  }

  function setInclude(key: ProfileFieldKey, include: boolean) {
    setForm((prev) =>
      key === 'openingHours'
        ? { ...prev, hours: { ...prev.hours, include } }
        : { ...prev, text: { ...prev.text, [key]: { ...prev.text[key], include } } },
    );
  }

  function saveItem(key: string, draft: ItemDraft) {
    setForm((prev) => ({
      ...prev,
      items: prev.items.map((entry) => (entry.key === key ? { ...entry, draft, include: true } : entry)),
    }));
    setEditingKey(null);
  }

  function setItemInclude(key: string, include: boolean) {
    setForm((prev) => ({
      ...prev,
      items: prev.items.map((entry) => (entry.key === key ? { ...entry, include } : entry)),
    }));
  }

  async function approve() {
    if (applying) return;
    setServerErrors(null);
    setGeneralError(null);
    const built = buildApplyPayload(form, decimalsFor, catalog.limits.maxPriceMinor);
    if (!built.ok) {
      setLocalErrors(built.errors);
      setGeneralError(built.errors.general ? t(built.errors.general) : t('aiSetup.error.fix'));
      return;
    }
    setLocalErrors(null);
    setApplying(true);
    try {
      onApplied(await applyBusinessDraft(listingId, run.id, built.payload));
    } catch (error) {
      if (error instanceof ApiError && error.status === 422) {
        const mapped = mapApplyErrors(error.body.errors);
        setServerErrors(mapped);
        setGeneralError(mapped.general[0] ?? t('aiSetup.error.fix'));
      } else if (error instanceof ApiError && error.status === 404) {
        onGone();
      } else {
        setGeneralError(formatApiError(error, t('aiSetup.error.applyFailed')));
      }
    } finally {
      setApplying(false);
    }
  }

  function tag(kind: FieldTag) {
    const tone =
      kind === 'aiDraft'
        ? { bg: colors.primarySoft, fg: colors.primaryText }
        : { bg: colors.surfaceAlt, fg: colors.textSecondary };
    return (
      <View
        style={[
          styles.tag,
          { backgroundColor: tone.bg, borderRadius: radii.pill, paddingHorizontal: spacing.sm, gap: spacing.xs },
        ]}>
        {kind === 'aiDraft' ? <Ionicons name="sparkles-outline" size={12} color={tone.fg} /> : null}
        <Text style={[theme.text.small, font, { color: tone.fg }]}>{t(TAG_LABELS[kind])}</Text>
      </View>
    );
  }

  function fieldBlock(key: ProfileFieldKey, kind: FieldTag, include: boolean, editor: ReactNode, divider: boolean) {
    const label = t(FIELD_LABELS[key]);
    const error = fieldError(key);
    return (
      <View
        key={key}
        style={[
          { padding: spacing.lg, gap: spacing.sm },
          divider ? { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: colors.border } : null,
        ]}>
        <View style={[styles.row, { gap: spacing.sm, minHeight: sizes.touch }]}>
          <View style={[styles.flex, styles.wrapRow, { gap: spacing.sm }]}>
            <Text style={[theme.text.label, font, { color: colors.text }]}>{label}</Text>
            {tag(kind)}
          </View>
          <Switch
            value={include}
            disabled={!profileEditable}
            onValueChange={(next) => setInclude(key, next)}
            accessibilityLabel={t('aiSetup.include').replace('{name}', label)}
          />
        </View>
        <View style={{ opacity: include || !profileEditable ? 1 : 0.6 }}>{editor}</View>
        {error ? (
          <Text accessibilityRole="alert" style={[theme.text.caption, font, { color: colors.dangerText }]}>
            {error}
          </Text>
        ) : null}
      </View>
    );
  }

  const text = form.text;
  const disabled = !profileEditable;

  function itemPrice(draft: ItemDraft): string | null {
    const parsed = parsePriceInput(draft.price, decimals);
    return parsed.ok ? formatMinor(parsed.minor, form.currency, decimals, language) : null;
  }

  function itemError(key: string): string | undefined {
    const server = serverErrors?.items[key];
    if (server) return server;
    const local = localErrors?.items[key];
    return local && Object.keys(local).length > 0 ? t('aiSetup.error.item') : undefined;
  }

  return (
    <View style={{ gap: spacing.lg }}>
      <Banner tone="info" title={t('aiSetup.review.title')} message={t('aiSetup.review.notPublic')} />
      {run.draft.dropped > 0 ? <Text style={caption}>{t('aiSetup.review.dropped')}</Text> : null}

      <Text accessibilityRole="header" style={sectionTitle}>
        {t('aiSetup.review.details')}
      </Text>
      {disabled ? <Banner tone="warning" message={t('aiSetup.review.profileLocked')} /> : null}
      <View style={[card, styles.clip]}>
        {fieldBlock(
          'category',
          textFieldTag(text.category),
          text.category.include,
          disabled ? (
            <Text style={[theme.text.body, font, { color: colors.text }]}>
              {industries.find((entry) => entry.id === text.category.value)?.label ?? (text.category.value || '-')}
            </Text>
          ) : (
            <IndustryPicker value={text.category.value} onChange={(id) => setText('category', id)} options={industries} />
          ),
          false,
        )}
        {fieldBlock(
          'description',
          textFieldTag(text.description),
          text.description.include,
          <TextField
            accessibilityLabel={t(FIELD_LABELS.description)}
            value={text.description.value}
            onChangeText={(value) => setText('description', value)}
            disabled={disabled}
            multiline
            maxLength={2000}
          />,
          true,
        )}
        {fieldBlock(
          'phone',
          textFieldTag(text.phone),
          text.phone.include,
          <TextField
            accessibilityLabel={t(FIELD_LABELS.phone)}
            value={text.phone.value}
            onChangeText={(value) => setText('phone', value)}
            disabled={disabled}
            keyboardType="phone-pad"
            maxLength={32}
          />,
          true,
        )}
        {fieldBlock(
          'email',
          textFieldTag(text.email),
          text.email.include,
          <TextField
            accessibilityLabel={t(FIELD_LABELS.email)}
            value={text.email.value}
            onChangeText={(value) => setText('email', value)}
            disabled={disabled}
            keyboardType="email-address"
            autoCapitalize="none"
            autoCorrect={false}
            maxLength={254}
          />,
          true,
        )}
        {fieldBlock(
          'address',
          textFieldTag(text.address),
          text.address.include,
          // The field itself asks for a Google suggestion; apply needs its place id.
          <AddressAutocompleteField
            value={text.address.value}
            placeId={form.placeId}
            editable={!disabled}
            onChangeText={(value) => setText('address', value, null)}
            onSelect={(place) => setText('address', place.formattedAddress, place.placeId)}
          />,
          true,
        )}
        {fieldBlock(
          'openingHours',
          hoursTag(form.hours),
          form.hours.include,
          <OpeningHoursEditor
            rows={form.hours.rows}
            disabled={disabled}
            onChange={(rows) =>
              setForm((prev) => ({ ...prev, hours: { ...prev.hours, rows, include: prev.hours.include || rows.length > 0 } }))
            }
          />,
          true,
        )}
      </View>

      <Text accessibilityRole="header" style={sectionTitle}>
        {t('aiSetup.review.catalog')}
      </Text>
      <View style={{ gap: spacing.sm }}>
        <Text style={[theme.text.small, font, { color: colors.textSecondary }]}>{t('catalog.currency')}</Text>
        {form.currencyLocked ? (
          <Text style={caption}>{t('aiSetup.review.currencyLocked').replace('{currency}', form.currency)}</Text>
        ) : (
          <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: spacing.sm }}>
            {catalog.currencies.map((entry) => (
              <Chip
                key={entry.code}
                label={entry.code}
                selected={form.currency === entry.code}
                onPress={() => setForm((prev) => changeCurrency(prev, entry.code, decimalsFor))}
              />
            ))}
          </ScrollView>
        )}
        {form.draftCurrency && form.draftCurrency !== form.currency ? (
          <Banner
            tone="warning"
            message={t('aiSetup.review.currencyChanged')
              .replace('{draft}', form.draftCurrency)
              .replace('{currency}', form.currency)}
          />
        ) : null}
      </View>

      {form.items.length === 0 ? (
        <Text style={caption}>{t('aiSetup.review.noItems')}</Text>
      ) : (
        <View style={[card, styles.clip]}>
          {form.items.map((entry, index) => {
            const price = itemPrice(entry.draft);
            const error = itemError(entry.key);
            const kind = itemTag(entry, decimals);
            const name = entry.draft.name.trim() || t('aiSetup.item.untitled');
            return (
              <View
                key={entry.key}
                style={[
                  styles.row,
                  { paddingEnd: spacing.lg, gap: spacing.sm },
                  index > 0 ? { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: colors.border } : null,
                ]}>
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel={t('aiSetup.item.edit').replace('{name}', name)}
                  onPress={() => setEditingKey(entry.key)}
                  style={({ pressed }) => [
                    styles.flex,
                    { padding: spacing.lg, paddingEnd: 0, gap: spacing.xs, opacity: entry.include ? 1 : 0.6 },
                    pressed ? { backgroundColor: colors.surfaceAlt } : null,
                  ]}>
                  <Text style={[theme.text.label, font, { color: colors.text }]} numberOfLines={2}>
                    {isolate(name)}
                  </Text>
                  <View style={[styles.wrapRow, { gap: spacing.sm }]}>
                    <Text style={[theme.text.body, font, { color: price ? colors.text : colors.dangerText }]}>
                      {price ?? t('aiSetup.item.priceNeeded')}
                    </Text>
                    {entry.draft.type === 'service' ? (
                      <Text style={caption}>
                        {t('catalog.minutes').replace('{count}', String(entry.draft.durationMinutes))}
                      </Text>
                    ) : null}
                    {entry.draft.options.length > 0 ? (
                      <Text style={caption}>
                        {t('aiSetup.item.options').replace('{count}', String(entry.draft.options.length))}
                      </Text>
                    ) : null}
                    {tag(kind)}
                  </View>
                  {error ? (
                    <Text accessibilityRole="alert" style={[theme.text.caption, font, { color: colors.dangerText }]}>
                      {error}
                    </Text>
                  ) : null}
                </Pressable>
                <Switch
                  value={entry.include}
                  onValueChange={(next) => setItemInclude(entry.key, next)}
                  accessibilityLabel={t('aiSetup.include').replace('{name}', name)}
                />
              </View>
            );
          })}
        </View>
      )}

      {showPhotosLink ? (
        <Button label={t('aiSetup.review.photos')} variant="secondary" icon="images-outline" onPress={onOpenPhotos} />
      ) : null}

      <View style={{ gap: spacing.sm }}>
        {generalError ? <Banner tone="error" message={generalError} /> : null}
        <Button
          label={t('aiSetup.review.approve')}
          fullWidth
          loading={applying}
          disabled={applying}
          onPress={() => void approve()}
        />
        <Text style={[caption, styles.center]}>
          {t('aiSetup.review.summary')
            .replace('{details}', String(counts.details))
            .replace('{items}', String(counts.items))}
        </Text>
        <Button label={t('aiSetup.review.startOver')} variant="ghost" fullWidth disabled={applying} onPress={onStartOver} />
      </View>

      <DraftItemSheet
        visible={editing !== null}
        item={editing}
        onClose={() => setEditingKey(null)}
        currency={form.currency}
        decimals={decimals}
        currencies={catalog.currencies}
        limits={catalog.limits}
        serverError={editing ? serverErrors?.items[editing.key] ?? null : null}
        onSave={(draft) => editing && saveItem(editing.key, draft)}
      />
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center' },
  wrapRow: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center' },
  flex: { flex: 1, minWidth: 0 },
  clip: { overflow: 'hidden' },
  center: { textAlign: 'center' },
  tag: { flexDirection: 'row', alignItems: 'center', paddingVertical: 2 },
});
