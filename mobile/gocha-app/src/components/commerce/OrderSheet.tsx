import { useEffect, useMemo, useRef, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';

import { ApiError } from '../../api/client';
import { fetchPublicCatalog, type PublicCatalogItem } from '../../business/catalogApi';
import { formatDelta, formatMinor } from '../../business/catalogMoney';
import {
  addToCart,
  cartTotalMinor,
  cartUnits,
  catalogCurrency,
  defaultOptions,
  itemUnits,
  MAX_QUANTITY,
  optionProblems,
  orderRequestLines,
  setLineQuantity,
  toggleOption,
  unitPriceMinor,
  type CartLine,
} from '../../commerce/cart';
import { placeOrder, type FulfilmentType } from '../../commerce/commerceApi';
import { newIdempotencyKey } from '../../commerce/idempotency';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import { useGochaTheme } from '../../theme';
import { CatalogItemRow } from '../business/CatalogItemRow';
import { Banner, Button, Chip, EmptyState, IconButton, SegmentedControl, Sheet, SkeletonRow, Stepper, TextField } from '../ui';
import { isolate } from '../ui/structuredCardModel';

type Props = {
  visible: boolean;
  onClose: () => void;
  businessId: number;
  businessName: string;
  /** The business chat the card goes into (the chat itself, or one opened from the business page). */
  resolveConversation: () => Promise<number>;
  /** The order is placed; its card is in that chat. */
  onPlaced: (conversationId: number) => void;
  /** Test hook for screenshots: start on a step with a ready cart. */
  initialLines?: CartLine[];
  initialStep?: Step;
};

type Step = 'items' | 'options' | 'details';

/** What a refused order says (orders.md section 3 codes). */
function orderErrorKey(error: unknown): StringKey {
  const code = error instanceof ApiError ? error.body.code : undefined;
  switch (code) {
    case 'OUT_OF_STOCK':
      return 'order.error.outOfStock';
    case 'ITEM_UNAVAILABLE':
    case 'ITEM_NOT_ORDERABLE':
      return 'order.error.unavailable';
    case 'INVALID_OPTIONS':
      return 'order.error.invalidOptions';
    case 'BUSINESS_UNAVAILABLE':
    case 'FORBIDDEN':
      return 'order.error.businessUnavailable';
    case 'BUSINESS_CHAT_UNAVAILABLE':
    case 'BUSINESS_CHAT_DISABLED':
      return 'order.error.chatClosed';
    case 'TOO_MANY_OPEN_ORDERS':
      return 'order.error.tooMany';
    case 'RATE_LIMITED':
      return 'order.error.rateLimited';
    default:
      return 'order.error.generic';
  }
}

/**
 * Ordering from a business's catalog (3-11), in one sheet: pick items (and
 * their options), then one small step for delivery or pickup and a note.
 * Placing calls the 3-10 create-order API with an idempotency key and the
 * business chat, which puts one order card in that chat. Totals here are for
 * display; the server prices the order from its own catalog.
 */
export function OrderSheet({
  visible,
  onClose,
  businessId,
  businessName,
  resolveConversation,
  onPlaced,
  initialLines,
  initialStep,
}: Props) {
  const { theme } = useGochaTheme();
  const { colors, spacing, radii } = theme;
  const { t, language, rtl } = useLanguage();
  const font = { fontFamily: theme.typography.sans };
  const line = { writingDirection: rtl ? 'rtl' : 'ltr', textAlign: 'auto' } as const;

  const [items, setItems] = useState<PublicCatalogItem[] | null>(null);
  const [loadFailed, setLoadFailed] = useState(false);
  const [lines, setLines] = useState<CartLine[]>(initialLines ?? []);
  const [step, setStep] = useState<Step>(initialStep ?? 'items');
  const [picking, setPicking] = useState<{ item: PublicCatalogItem; options: number[]; quantity: number } | null>(null);
  const [fulfilment, setFulfilment] = useState<FulfilmentType>('pickup');
  const [address, setAddress] = useState('');
  const [pickupNote, setPickupNote] = useState('');
  const [note, setNote] = useState('');
  const [addressError, setAddressError] = useState(false);
  const [placing, setPlacing] = useState(false);
  const [error, setError] = useState<StringKey | null>(null);
  // One key per request body: a retry of the same order reuses it, so a lost
  // answer never places a second order; any change starts a new key.
  const keyRef = useRef<{ body: string; key: string } | null>(null);

  const load = () => {
    setLoadFailed(false);
    setItems(null);
    fetchPublicCatalog(businessId)
      .then((catalog) => setItems(catalog.items.filter((item) => item.type === 'product')))
      .catch(() => setLoadFailed(true));
  };

  useEffect(() => {
    if (!visible) return;
    load();
    setError(null);
    if (!initialStep) setStep('items');
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [visible, businessId]);

  const products = useMemo(() => items ?? [], [items]);
  const money = catalogCurrency(products);
  const format = (minor: number) => (money ? formatMinor(minor, money.currency, money.decimals, language) : String(minor));
  const total = cartTotalMinor(products, lines);
  const units = cartUnits(lines);

  const startPicking = (item: PublicCatalogItem) => {
    if (item.options.length === 0) {
      setLines((current) => addToCart(current, item.id, []));
      return;
    }
    setPicking({ item, options: defaultOptions(item), quantity: 1 });
    setStep('options');
  };

  const removeOne = (item: PublicCatalogItem) => {
    // The newest line of that item loses one.
    const last = [...lines].reverse().find((candidate) => candidate.itemId === item.id);
    if (last) setLines((current) => setLineQuantity(current, last.key, last.quantity - 1));
  };

  const submit = async () => {
    if (fulfilment === 'delivery' && address.trim() === '') {
      setAddressError(true);
      return;
    }
    setPlacing(true);
    setError(null);
    try {
      const conversationId = await resolveConversation();
      const body = {
        conversationId,
        fulfilment,
        ...(fulfilment === 'delivery' ? { address: address.trim() } : {}),
        ...(fulfilment === 'pickup' && pickupNote.trim() ? { pickupNote: pickupNote.trim() } : {}),
        ...(note.trim() ? { note: note.trim() } : {}),
        lines: orderRequestLines(lines),
      };
      const signature = JSON.stringify([businessId, body]);
      if (keyRef.current?.body !== signature) {
        keyRef.current = { body: signature, key: newIdempotencyKey('ord') };
      }
      await placeOrder(businessId, { idempotencyKey: keyRef.current.key, ...body });
      keyRef.current = null;
      setLines([]);
      setNote('');
      onPlaced(conversationId);
    } catch (caught) {
      setError(orderErrorKey(caught));
    } finally {
      setPlacing(false);
    }
  };

  const itemsStep = (
    <View style={{ gap: spacing.md }}>
      {items === null && !loadFailed ? (
        <View accessibilityLabel={t('common.loading')} accessibilityState={{ busy: true }}>
          <SkeletonRow />
          <SkeletonRow />
        </View>
      ) : loadFailed ? (
        <EmptyState
          icon="cloud-offline-outline"
          title={t('order.sheet.loadFailed')}
          actionLabel={t('common.tryAgain')}
          onAction={load}
        />
      ) : products.length === 0 ? (
        <EmptyState icon="bag-outline" title={t('order.sheet.empty')} />
      ) : (
        <View style={[styles.group, { borderColor: colors.border, borderRadius: radii.card }]}>
          {products.map((item, index) => {
            const count = itemUnits(lines, item.id);
            const name = item.name;
            return (
              <CatalogItemRow
                key={item.id}
                item={item}
                divider={index > 0}
                tags={item.soldOut ? [{ label: t('catalog.soldOut'), tone: 'danger' }] : []}
                onPress={item.soldOut ? undefined : () => startPicking(item)}
                accessibilityHint={t('order.sheet.addA11y').replace('{name}', name)}
                right={
                  item.soldOut ? null : count > 0 ? (
                    <View style={[styles.row, { gap: spacing.xs }]}>
                      <IconButton
                        icon="remove-circle-outline"
                        accessibilityLabel={t('order.sheet.removeA11y').replace('{name}', name)}
                        onPress={() => removeOne(item)}
                      />
                      <Text style={[theme.text.label, font, { color: colors.text, minWidth: 20, textAlign: 'center' }]}>{count}</Text>
                      <IconButton
                        icon="add-circle-outline"
                        accessibilityLabel={t('order.sheet.addA11y').replace('{name}', name)}
                        onPress={() => startPicking(item)}
                      />
                    </View>
                  ) : (
                    <Button
                      size="small"
                      variant="secondary"
                      label={t('order.sheet.add')}
                      accessibilityLabel={t('order.sheet.addA11y').replace('{name}', name)}
                      onPress={() => startPicking(item)}
                    />
                  )
                }
              />
            );
          })}
        </View>
      )}
    </View>
  );

  const optionsStep = picking ? (
    <View style={{ gap: spacing.lg }}>
      {picking.item.options.map((group) => {
        const hint = group.required
          ? t('order.sheet.required')
          : group.selection === 'single'
            ? t('order.sheet.chooseOne')
            : t('order.sheet.chooseAny');
        return (
          <View key={group.id} style={{ gap: spacing.sm }}>
            <Text style={[theme.text.label, font, line, { color: colors.text }]}>
              {isolate(group.name)}
              <Text style={[theme.text.caption, { color: colors.textSecondary }]}>{`  ${hint}`}</Text>
            </Text>
            <View style={[styles.wrap, { gap: spacing.sm }]}>
              {group.values.map((value) => {
                const delta = formatDelta(value.priceDeltaMinor, picking.item.currency, picking.item.currencyDecimals, language);
                return (
                  <Chip
                    key={value.id}
                    label={delta ? `${value.name} ${delta}` : value.name}
                    selected={picking.options.includes(value.id)}
                    onPress={() =>
                      setPicking((current) =>
                        current ? { ...current, options: toggleOption(current.item, current.options, value.id) } : current,
                      )
                    }
                  />
                );
              })}
            </View>
          </View>
        );
      })}
      <Stepper
        label={t('order.sheet.quantity')}
        value={picking.quantity}
        min={1}
        max={MAX_QUANTITY}
        onChange={(quantity) => setPicking((current) => (current ? { ...current, quantity } : current))}
        decrementLabel={t('order.sheet.fewer')}
        incrementLabel={t('order.sheet.more')}
      />
    </View>
  ) : null;

  const detailsStep = (
    <View style={{ gap: spacing.md }}>
      <SegmentedControl
        accessibilityLabel={t('order.details.title')}
        value={fulfilment}
        onChange={(value) => {
          setFulfilment(value);
          setAddressError(false);
        }}
        options={[
          { value: 'pickup', label: t('order.details.pickup') },
          { value: 'delivery', label: t('order.details.delivery') },
        ]}
      />
      {fulfilment === 'delivery' ? (
        <TextField
          label={t('order.details.address')}
          value={address}
          onChangeText={(value) => {
            setAddress(value);
            setAddressError(false);
          }}
          maxLength={300}
          autoComplete="street-address"
          error={addressError ? t('order.details.addressRequired') : undefined}
        />
      ) : (
        <TextField
          label={t('order.details.pickupNote')}
          placeholder={t('order.details.pickupNotePlaceholder')}
          value={pickupNote}
          onChangeText={setPickupNote}
          maxLength={300}
        />
      )}
      <TextField label={t('order.details.note')} value={note} onChangeText={setNote} maxLength={500} multiline />
      <View style={[styles.group, { borderColor: colors.border, borderRadius: radii.card, padding: spacing.md, gap: spacing.xs }]}>
        {lines.map((cartLine) => {
          const item = products.find((candidate) => candidate.id === cartLine.itemId);
          if (!item) return null;
          const chosen = item.options
            .flatMap((group) => group.values)
            .filter((value) => cartLine.options.includes(value.id))
            .map((value) => value.name)
            .join(', ');
          return (
            <View key={cartLine.key} style={[styles.row, { gap: spacing.sm }]}>
              <Text style={[theme.text.caption, font, line, styles.flex, { color: colors.text }]}>
                {isolate(`${cartLine.quantity}× ${item.name}${chosen ? ` (${chosen})` : ''}`)}
              </Text>
              <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>
                {format(unitPriceMinor(item, cartLine.options) * cartLine.quantity)}
              </Text>
            </View>
          );
        })}
        <View style={[styles.row, { gap: spacing.sm, marginTop: spacing.xs }]}>
          <Text style={[theme.text.label, font, line, styles.flex, { color: colors.text }]}>{t('order.details.total')}</Text>
          <Text style={[theme.text.label, font, { color: colors.text }]}>{format(total)}</Text>
        </View>
      </View>
      <Text style={[theme.text.caption, font, line, { color: colors.textSecondary }]}>{t('order.details.paymentNote')}</Text>
      {error ? <Banner tone="error" message={t(error)} onDismiss={() => setError(null)} dismissLabel={t('common.close')} /> : null}
    </View>
  );

  const title =
    step === 'options' && picking
      ? picking.item.name
      : step === 'details'
        ? t('order.details.title')
        : t('order.sheet.title').replace('{name}', businessName);

  const footer =
    step === 'items' ? (
      <Button
        fullWidth
        label={units > 0 ? t('order.sheet.continue').replace('{total}', format(total)) : t('order.sheet.pickItems')}
        disabled={units === 0}
        onPress={() => setStep('details')}
        testID="order-continue"
      />
    ) : step === 'options' && picking ? (
      <>
        <Button
          fullWidth
          label={t('order.sheet.addToOrder').replace(
            '{price}',
            format(unitPriceMinor(picking.item, picking.options) * picking.quantity),
          )}
          disabled={optionProblems(picking.item, picking.options).length > 0}
          onPress={() => {
            setLines((current) => addToCart(current, picking.item.id, picking.options, picking.quantity));
            setPicking(null);
            setStep('items');
          }}
        />
        <Button fullWidth variant="ghost" label={t('common.back')} onPress={() => setStep('items')} />
      </>
    ) : (
      <>
        <Button fullWidth label={t('order.details.place')} loading={placing} disabled={units === 0} onPress={() => void submit()} testID="order-place" />
        <Button fullWidth variant="ghost" label={t('common.back')} disabled={placing} onPress={() => setStep('items')} />
      </>
    );

  return (
    <Sheet visible={visible} onClose={onClose} closeLabel={t('common.close')} title={title} footer={footer} testID="order-sheet">
      {step === 'items' ? itemsStep : step === 'options' ? optionsStep : detailsStep}
    </Sheet>
  );
}

const styles = StyleSheet.create({
  group: { borderWidth: StyleSheet.hairlineWidth, overflow: 'hidden' },
  row: { flexDirection: 'row', alignItems: 'center' },
  wrap: { flexDirection: 'row', flexWrap: 'wrap' },
  flex: { flex: 1, minWidth: 0 },
});
