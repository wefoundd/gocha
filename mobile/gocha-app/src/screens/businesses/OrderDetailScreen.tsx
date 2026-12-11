import { useCallback, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { useFocusEffect, useNavigation, useRoute } from '@react-navigation/native';
import type { RouteProp } from '@react-navigation/native';

import { formatApiError } from '../../api/formatApiError';
import { formatDelta, formatMinor } from '../../business/catalogMoney';
import {
  businessCancelChoices,
  orderPrimaryStep,
  orderStatusTone,
  reservationButtons,
  reservationHasPaidPayment,
  reservationStatusTone,
  type CancelChoice,
} from '../../business/orderActions';
import {
  cancelMyOrder,
  cancelMyReservation,
  fetchBusinessOrder,
  fetchBusinessReservation,
  fetchMyOrder,
  fetchMyReservation,
  transitionBusinessOrder,
  transitionBusinessReservation,
  type CommerceHistoryEntry,
  type Order,
  type OrderLine,
  type OrderStatus,
  type Reservation,
  type ReservationStatus,
} from '../../business/orderApi';
import {
  formatBookingTime,
  formatOrderMoment,
  historyReason,
  historyStatusLabel,
  orderStatusLabel,
  orderStepLabel,
  orderTotal,
  reservationPrice,
  reservationStatusLabel,
  reservationStepLabel,
} from '../../business/orderFormat';
import { runOrderAction } from '../../business/runOrderAction';
import { SettingsGroup, SettingsPage } from '../../components/app';
import { OrderConfirmSheet, type ConfirmChoice } from '../../components/business/OrderConfirmSheet';
import { OrderStatusBadge } from '../../components/business/OrderStatusBadge';
import { Banner, Button, ListRow, SkeletonRow } from '../../components/ui';
import { isolate } from '../../components/ui/structuredCardModel';
import type { StringKey } from '../../i18n/strings';
import { useLanguage } from '../../i18n/LanguageContext';
import type { SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

type Subject = { kind: 'order'; order: Order } | { kind: 'reservation'; reservation: Reservation };
type Confirm = 'cancel' | 'decline' | null;

/**
 * One order or reservation (3-12): lines with options, note, fulfilment,
 * the status history from the audit trail, and the actions this viewer may
 * take now. With `listingId` it is the owner's view (one-tap next step,
 * cancel with the refund rule); without, the customer's (cancel while allowed).
 * Every action waits for the server; a 409 reloads and says so.
 */
export function OrderDetailScreen() {
  const navigation = useNavigation();
  const route = useRoute<RouteProp<SettingsStackParamList, 'OrderDetail'>>();
  const { kind, id, listingId } = route.params;
  const business = listingId !== undefined;
  const { theme } = useGochaTheme();
  const { t, language, rtl } = useLanguage();
  const { spacing, colors } = theme;
  const line = { writingDirection: rtl ? 'rtl' : 'ltr', textAlign: 'auto' } as const;

  const [subject, setSubject] = useState<Subject | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{ text: string; tone: 'info' | 'error' } | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [confirm, setConfirm] = useState<Confirm>(null);

  const fetchOne = useCallback(async (): Promise<Subject> => {
    if (kind === 'order') {
      const order = listingId !== undefined ? await fetchBusinessOrder(listingId, id) : await fetchMyOrder(id);
      return { kind: 'order', order };
    }
    const reservation =
      listingId !== undefined ? await fetchBusinessReservation(listingId, id) : await fetchMyReservation(id);
    return { kind: 'reservation', reservation };
  }, [id, kind, listingId]);

  const load = useCallback(async () => {
    setError(null);
    try {
      setSubject(await fetchOne());
    } catch (err) {
      setError(formatApiError(err, t('orders.loadFailed')));
    }
  }, [fetchOne, t]);

  useFocusEffect(
    useCallback(() => {
      void load();
    }, [load]),
  );

  async function act(key: string, action: () => Promise<Subject>) {
    setBusy(key);
    setNotice(null);
    const outcome = await runOrderAction(action, fetchOne, {
      conflict: t('orders.conflict'),
      failed: t('orders.actionFailed'),
    });
    if (outcome.row) setSubject(outcome.row);
    if (!outcome.ok) setNotice({ text: outcome.message, tone: outcome.conflict ? 'info' : 'error' });
    setConfirm(null);
    setBusy(null);
  }

  const moveOrder = (to: OrderStatus, refund?: boolean) =>
    act(`${to}:${String(refund)}`, async () => ({
      kind: 'order',
      order: await transitionBusinessOrder(listingId as number, id, to, refund),
    }));
  const moveReservation = (to: ReservationStatus) =>
    act(to, async () => ({
      kind: 'reservation',
      reservation: await transitionBusinessReservation(listingId as number, id, to),
    }));
  const customerCancel = () =>
    act('cancelled', async () =>
      kind === 'order'
        ? { kind: 'order', order: await cancelMyOrder(id) }
        : { kind: 'reservation', reservation: await cancelMyReservation(id) },
    );

  const title = t(kind === 'order' ? 'orders.detailTitle' : 'orders.reservationTitle');
  const font = { fontFamily: theme.typography.sans };

  if (!subject) {
    return (
      <SettingsPage title={title} onBack={() => navigation.goBack()}>
        {error ? (
          <Banner tone="error" message={error} actionLabel={t('orders.retry')} onAction={() => void load()} />
        ) : (
          <View style={{ gap: spacing.md }} accessibilityState={{ busy: true }}>
            <SkeletonRow />
            <SkeletonRow />
            <SkeletonRow />
          </View>
        )}
      </SettingsPage>
    );
  }

  // ---- What this viewer may do now ----------------------------------------

  const actions: { key: string; label: string; variant: 'primary' | 'secondary'; onPress: () => void }[] = [];
  let cancelLabel: string | null = null;
  let confirmTitle = '';
  let confirmLines: string[] = [];
  let confirmChoices: ConfirmChoice[] = [];
  const hints: { tone: 'info' | 'warning'; text: string }[] = [];

  if (subject.kind === 'order') {
    const { order } = subject;
    if (order.refundRequested && !order.refundedAt) {
      hints.push({ tone: 'info', text: t(business ? 'orders.refundRequested' : 'orders.refundRequestedCustomer') });
    }
    if (business) {
      const step = orderPrimaryStep(order);
      if (step) {
        actions.push({ key: step, label: orderStepLabel(t, step), variant: 'primary', onPress: () => void moveOrder(step) });
      }
      const choices = businessCancelChoices(order);
      if (choices.length > 0) {
        cancelLabel = t('orders.cancelOrder');
        confirmTitle = t('orders.cancelTitle');
        const keep = choices.find((c): c is Extract<CancelChoice, { refund: false }> => c.refund === false);
        confirmLines =
          order.paidAt === null
            ? [t('orders.unpaidNote'), t('orders.customerSees')]
            : [
                t('orders.refundNote'),
                ...(keep
                  ? [t('orders.keepPaymentNote').replace('{choice}', t(`orders.choice.${keep.kind}` as StringKey))]
                  : []),
              ];
        confirmChoices = choices.map((choice) => ({
          key: choice.kind,
          label: t(`orders.choice.${choice.kind}` as StringKey),
          variant: choice.refund === false ? 'secondary' : 'destructive',
          onPress: () => void moveOrder('cancelled', choice.refund),
        }));
      }
    } else if (order.canCancel) {
      cancelLabel = t('orders.cancelOrder');
      confirmTitle = t('orders.customerCancelTitle');
      confirmLines = [t('orders.customerCancelBody')];
      confirmChoices = [
        { key: 'cancel', label: t('orders.cancelOrder'), variant: 'destructive', onPress: () => void customerCancel() },
      ];
    }
  } else {
    const { reservation } = subject;
    const paid = reservationHasPaidPayment(reservation);
    if (reservation.payment?.refundRequested && !reservation.payment.refundedAt) {
      hints.push({ tone: 'info', text: t(business ? 'orders.refundRequested' : 'orders.refundRequestedCustomer') });
    }
    if (business) {
      const buttons = reservationButtons(reservation);
      if (buttons.waitingForPayment) hints.push({ tone: 'warning', text: t('orders.waitingPayment') });
      if (reservation.status === 'confirmed' && !buttons.primary) {
        hints.push({ tone: 'info', text: t('orders.notStarted') });
      }
      if (buttons.primary) {
        const to = buttons.primary;
        actions.push({
          key: to,
          label: reservationStepLabel(t, to),
          variant: 'primary',
          onPress: () => void moveReservation(to),
        });
      }
      if (buttons.secondary === 'no_show') {
        actions.push({
          key: 'no_show',
          label: reservationStepLabel(t, 'no_show'),
          variant: 'secondary',
          onPress: () => void moveReservation('no_show'),
        });
      } else if (buttons.secondary === 'declined') {
        actions.push({
          key: 'declined',
          label: reservationStepLabel(t, 'declined'),
          variant: 'secondary',
          onPress: () => setConfirm('decline'),
        });
      }
      if (buttons.canCancel) {
        cancelLabel = t('orders.cancelReservation');
        confirmTitle = t('orders.cancelReservationTitle');
        confirmLines = [paid ? t('orders.refundNote') : t('orders.customerSees')];
        confirmChoices = [
          {
            key: 'cancel',
            label: t('orders.cancelReservation'),
            variant: 'destructive',
            onPress: () => void moveReservation('cancelled'),
          },
        ];
      }
      if (confirm === 'decline') {
        confirmTitle = t('orders.declineTitle');
        confirmLines = [paid ? t('orders.refundNote') : t('orders.customerSees')];
        confirmChoices = [
          {
            key: 'decline',
            label: reservationStepLabel(t, 'declined'),
            variant: 'destructive',
            onPress: () => void moveReservation('declined'),
          },
        ];
      }
    } else if (reservation.canCancel) {
      cancelLabel = t('orders.cancelReservation');
      confirmTitle = t('orders.customerCancelReservationTitle');
      confirmLines = [
        t('orders.customerCancelBody'),
        ...(paid && reservation.status === 'confirmed' ? [t('orders.customerLateCancelNote')] : []),
      ];
      confirmChoices = [
        {
          key: 'cancel',
          label: t('orders.cancelReservation'),
          variant: 'destructive',
          onPress: () => void customerCancel(),
        },
      ];
    }
  }

  // ---- Summary ------------------------------------------------------------

  const summary =
    subject.kind === 'order'
      ? {
          who: business
            ? subject.order.customerName ?? t('orders.customerUnknown')
            : subject.order.businessName ?? t('orders.businessUnknown'),
          number: t('orders.number').replace('{id}', String(subject.order.id)),
          when: formatOrderMoment(subject.order.createdAt, language),
          amount: orderTotal(subject.order, language),
          badge: {
            label: orderStatusLabel(t, subject.order.status, business ? 'business' : 'customer'),
            tone: orderStatusTone(subject.order.status),
          },
        }
      : {
          who: business
            ? subject.reservation.customerName ?? t('orders.customerUnknown')
            : subject.reservation.businessName ?? t('orders.businessUnknown'),
          number: t('orders.reservationNumber').replace('{id}', String(subject.reservation.id)),
          when: formatBookingTime(subject.reservation.startsAt, language),
          amount: reservationPrice(subject.reservation, language, t),
          badge: {
            label: reservationStatusLabel(t, subject.reservation.status),
            tone: reservationStatusTone(subject.reservation.status),
          },
        };
  const history = (subject.kind === 'order' ? subject.order.history : subject.reservation.history) ?? [];

  return (
    <SettingsPage title={title} onBack={() => navigation.goBack()}>
      <View
        style={[
          styles.summary,
          {
            backgroundColor: colors.surface,
            borderColor: colors.border,
            borderRadius: theme.radii.card,
            padding: spacing.lg,
            gap: spacing.xs,
            marginBottom: spacing.lg,
          },
        ]}>
        <View style={[styles.row, { gap: spacing.sm }]}>
          <Text style={[theme.text.title, font, line, styles.flex, { color: colors.text }]} numberOfLines={2}>
            {isolate(summary.who)}
          </Text>
          <Text style={[theme.text.title, font, { color: colors.text }]}>{summary.amount}</Text>
        </View>
        <Text style={[theme.text.caption, font, line, { color: colors.textSecondary }]}>
          {summary.number} · {summary.when}
        </Text>
        <View style={{ marginTop: spacing.xs }}>
          <OrderStatusBadge label={summary.badge.label} tone={summary.badge.tone} />
        </View>
      </View>

      <View style={{ gap: spacing.md, marginBottom: spacing.xl }}>
        {notice ? (
          <Banner
            tone={notice.tone}
            message={notice.text}
            onDismiss={() => setNotice(null)}
            dismissLabel={t('common.close')}
          />
        ) : null}
        {error ? <Banner tone="error" message={error} actionLabel={t('orders.retry')} onAction={() => void load()} /> : null}
        {hints.map((hint) => (
          <Banner key={hint.text} tone={hint.tone} message={hint.text} />
        ))}
        {actions.map((action) => (
          <Button
            key={action.key}
            label={action.label}
            variant={action.variant}
            fullWidth
            loading={busy === action.key}
            disabled={busy !== null && busy !== action.key}
            onPress={action.onPress}
          />
        ))}
        {cancelLabel ? (
          <Button
            label={cancelLabel}
            variant="ghost"
            fullWidth
            disabled={busy !== null}
            onPress={() => setConfirm('cancel')}
          />
        ) : null}
      </View>

      {subject.kind === 'order' ? (
        <OrderBody order={subject.order} business={business} />
      ) : (
        <ReservationBody reservation={subject.reservation} business={business} />
      )}

      {history.length > 0 ? (
        <SettingsGroup title={t('orders.section.history')}>
          {history.map((entry, index) => (
            <HistoryRow
              key={`${entry.at}-${entry.to}-${index}`}
              entry={entry}
              kind={kind}
              business={business}
              divider={index < history.length - 1}
            />
          ))}
        </SettingsGroup>
      ) : null}

      <OrderConfirmSheet
        visible={confirm !== null && confirmChoices.length > 0}
        title={confirmTitle}
        lines={confirmLines}
        choices={confirmChoices}
        busy={busy !== null}
        onClose={() => setConfirm(null)}
      />
    </SettingsPage>
  );
}

/**
 * A direction mark for text in a ListRow that starts with user text or a
 * number: the row's text aligns by its first strong character and an isolate
 * does not count, so without it "2× Margherita" sits on the left in Arabic.
 */
function useMark(): string {
  const { rtl } = useLanguage();
  return rtl ? '\u200F' : '\u200E';
}

function lineSubtitle(
  line: OrderLine,
  currency: string,
  decimals: number,
  language: string,
  t: (k: StringKey) => string,
  mark: string,
) {
  if (line.options.length === 0) return undefined;
  const list = line.options
    .map((option) => {
      const delta = formatDelta(option.priceDeltaMinor, currency, decimals, language);
      return `${isolate(option.group)}: ${isolate(option.value)}${delta ? ` (${delta})` : ''}`;
    })
    .join(', ');
  return mark + t('orders.options').replace('{list}', list);
}

function OrderBody({ order, business }: { order: Order; business: boolean }) {
  const { t, language } = useLanguage();
  const mark = useMark();
  const delivery = order.fulfilment.type === 'delivery';
  return (
    <>
      <SettingsGroup title={t('orders.section.items')}>
        {order.lines.map((line) => (
          <ListRow
            key={line.id}
            title={`${mark}${line.quantity}× ${isolate(line.name)}`}
            subtitle={lineSubtitle(line, order.currency, order.currencyDecimals, language, t, mark)}
            value={formatMinor(line.lineTotalMinor, order.currency, order.currencyDecimals, language)}
          />
        ))}
        <ListRow title={t('orders.total')} value={orderTotal(order, language)} divider={false} />
      </SettingsGroup>
      <SettingsGroup title={t('orders.section.details')}>
        <ListRow
          icon={delivery ? 'bicycle-outline' : 'bag-handle-outline'}
          title={t('orders.fulfilment')}
          value={t(delivery ? 'orders.delivery' : 'orders.pickup')}
        />
        {delivery && order.fulfilment.address ? (
          <ListRow icon="location-outline" title={t('orders.address')} subtitle={mark + isolate(order.fulfilment.address)} />
        ) : null}
        {!delivery && order.fulfilment.pickupNote ? (
          <ListRow
            icon="chatbox-ellipses-outline"
            title={t('orders.pickupNote')}
            subtitle={mark + isolate(order.fulfilment.pickupNote)}
          />
        ) : null}
        {order.note ? (
          <ListRow icon="document-text-outline" title={t('orders.note')} subtitle={mark + isolate(order.note)} />
        ) : null}
        <ListRow
          icon={business ? 'person-outline' : 'storefront-outline'}
          title={t(business ? 'orders.customer' : 'orders.business')}
          subtitle={
            business
              ? mark + isolate(order.customerName ?? t('orders.customerUnknown'))
              : mark + isolate(order.businessName ?? t('orders.businessUnknown'))
          }
        />
        <ListRow
          icon="time-outline"
          title={t('orders.placed')}
          value={formatOrderMoment(order.createdAt, language)}
          divider={false}
        />
      </SettingsGroup>
    </>
  );
}

function ReservationBody({ reservation, business }: { reservation: Reservation; business: boolean }) {
  const { t, language } = useLanguage();
  const mark = useMark();
  const payment = reservation.payment;
  return (
    <SettingsGroup title={t('orders.section.details')}>
      <ListRow
        icon="cut-outline"
        title={t('orders.service')}
        subtitle={`${mark}${isolate(reservation.serviceName)} · ${t('orders.minutes').replace('{count}', String(reservation.durationMinutes))}`}
        value={reservationPrice(reservation, language, t)}
      />
      <ListRow icon="calendar-outline" title={t('orders.when')} subtitle={formatBookingTime(reservation.startsAt, language)} />
      <ListRow icon="people-outline" title={t('orders.partySize')} value={String(reservation.partySize)} />
      <ListRow
        icon="card-outline"
        title={t('orders.payment')}
        subtitle={
          payment === null
            ? t('orders.paymentNone')
            : payment.paidAt
              ? t('orders.paymentPaid')
              : t('orders.paymentDue')
        }
      />
      {reservation.note ? (
        <ListRow icon="document-text-outline" title={t('orders.note')} subtitle={mark + isolate(reservation.note)} />
      ) : null}
      <ListRow
        icon={business ? 'person-outline' : 'storefront-outline'}
        title={t(business ? 'orders.customer' : 'orders.business')}
        subtitle={
          business
            ? mark + isolate(reservation.customerName ?? t('orders.customerUnknown'))
            : mark + isolate(reservation.businessName ?? t('orders.businessUnknown'))
        }
        divider={false}
      />
    </SettingsGroup>
  );
}

function HistoryRow({
  entry,
  kind,
  business,
  divider,
}: {
  entry: CommerceHistoryEntry;
  kind: 'order' | 'reservation';
  business: boolean;
  divider: boolean;
}) {
  const { t, language } = useLanguage();
  const mark = useMark();
  const actor =
    !business && entry.actor === 'customer'
      ? t('orders.actor.you')
      : t(`orders.actor.${entry.actor}` as StringKey);
  const parts = [`${actor} · ${formatOrderMoment(entry.at, language)}`];
  const reason = historyReason(t, entry);
  if (reason) parts.push(reason);
  if (entry.note) parts.push(isolate(entry.note));
  return (
    <ListRow
      icon={entry.from === null ? 'add-circle-outline' : 'ellipse-outline'}
      title={historyStatusLabel(t, kind, entry.to)}
      subtitle={parts.map((part) => mark + part).join('\n')}
      divider={divider}
    />
  );
}

const styles = StyleSheet.create({
  summary: { borderWidth: StyleSheet.hairlineWidth },
  row: { flexDirection: 'row', alignItems: 'center' },
  flex: { flex: 1, minWidth: 0 },
});
