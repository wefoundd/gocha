import { Pressable, StyleSheet, Text, View } from 'react-native';

import { itemsSummary, orderStatusTone, reservationStatusTone } from '../../business/orderActions';
import type { Order, Reservation } from '../../business/orderApi';
import {
  formatBookingTime,
  formatOrderMoment,
  orderStatusLabel,
  orderTotal,
  reservationPrice,
  reservationStatusLabel,
} from '../../business/orderFormat';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { Button } from '../ui';
import { isolate } from '../ui/structuredCardModel';
import { OrderStatusBadge } from './OrderStatusBadge';

type Common = {
  /** Business view: the customer's name; customer view: the business name. */
  viewer: 'business' | 'customer';
  onPress: () => void;
  /** The one-tap next step on the row (business view), e.g. "Mark received". */
  stepLabel?: string | null;
  onStep?: () => void;
  stepBusy?: boolean;
  stepDisabled?: boolean;
};

type Props = Common & ({ kind: 'order'; order: Order } | { kind: 'reservation'; reservation: Reservation });

/**
 * One order or reservation in a list (3-12): who, what, total, when and a
 * status badge, with the next step as a small primary button when there is one.
 */
export function OrderListRow(props: Props) {
  const { theme } = useGochaTheme();
  const { t, language, rtl } = useLanguage();
  const { colors, spacing, radii } = theme;
  const font = { fontFamily: theme.typography.sans };
  const line = { writingDirection: rtl ? 'rtl' : 'ltr', textAlign: 'auto' } as const;

  let who: string;
  let what: string;
  let amount: string;
  let when: string;
  let badge: { label: string; tone: ReturnType<typeof orderStatusTone> };
  let number: string;

  if (props.kind === 'order') {
    const { order } = props;
    who =
      props.viewer === 'business'
        ? order.customerName ?? t('orders.customerUnknown')
        : order.businessName ?? t('orders.businessUnknown');
    const summary = itemsSummary(order.lines.map((l) => ({ ...l, name: isolate(l.name) })));
    what = summary.more > 0 ? `${summary.text} ${t('orders.moreItems').replace('{count}', String(summary.more))}` : summary.text;
    amount = orderTotal(order, language);
    when = formatOrderMoment(order.createdAt, language);
    badge = { label: orderStatusLabel(t, order.status, props.viewer), tone: orderStatusTone(order.status) };
    number = t('orders.number').replace('{id}', String(order.id));
  } else {
    const { reservation } = props;
    who =
      props.viewer === 'business'
        ? reservation.customerName ?? t('orders.customerUnknown')
        : reservation.businessName ?? t('orders.businessUnknown');
    what = `${isolate(reservation.serviceName)} · ${t('orders.party').replace('{count}', String(reservation.partySize))}`;
    amount = reservationPrice(reservation, language, t);
    when = formatBookingTime(reservation.startsAt, language);
    badge = { label: reservationStatusLabel(t, reservation.status), tone: reservationStatusTone(reservation.status) };
    number = t('orders.reservationNumber').replace('{id}', String(reservation.id));
  }

  return (
    <View
      style={[
        styles.card,
        { backgroundColor: colors.surface, borderColor: colors.border, borderRadius: radii.card },
      ]}>
      <Pressable
        onPress={props.onPress}
        accessibilityRole="button"
        accessibilityLabel={`${who}, ${number}, ${what}, ${amount}, ${when}, ${badge.label}`}
        accessibilityHint={t('orders.openHint')}
        style={({ pressed }) => [
          { padding: spacing.md, gap: spacing.xs },
          pressed ? { backgroundColor: colors.surfaceAlt } : null,
        ]}>
        <View style={[styles.row, { gap: spacing.sm }]}>
          <Text style={[theme.text.label, font, line, styles.flex, { color: colors.text }]} numberOfLines={1}>
            {isolate(who)}
          </Text>
          <Text style={[theme.text.label, font, { color: colors.text }]}>{amount}</Text>
        </View>
        <Text style={[theme.text.caption, font, line, { color: colors.textSecondary }]} numberOfLines={2}>
          {what}
        </Text>
        <View style={[styles.row, { gap: spacing.sm }]}>
          <OrderStatusBadge label={badge.label} tone={badge.tone} />
          <Text style={[theme.text.caption, font, line, styles.flex, { color: colors.textSecondary }]} numberOfLines={1}>
            {number}
          </Text>
          <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>{when}</Text>
        </View>
      </Pressable>
      {props.stepLabel && props.onStep ? (
        <View
          style={{
            paddingHorizontal: spacing.md,
            paddingBottom: spacing.md,
          }}>
          <Button
            label={props.stepLabel}
            variant="secondary"
            size="small"
            fullWidth
            loading={props.stepBusy}
            disabled={props.stepDisabled}
            onPress={props.onStep}
          />
        </View>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  card: { borderWidth: StyleSheet.hairlineWidth, overflow: 'hidden' },
  row: { flexDirection: 'row', alignItems: 'center' },
  flex: { flex: 1, minWidth: 0 },
});
