import { useCallback, useRef, useState } from 'react';
import { ActivityIndicator, FlatList, RefreshControl, StyleSheet, View } from 'react-native';
import { useFocusEffect, useNavigation, useRoute } from '@react-navigation/native';
import type { RouteProp } from '@react-navigation/native';
import type { NativeStackNavigationProp } from '@react-navigation/native-stack';

import { formatApiError } from '../../api/formatApiError';
import {
  ORDER_GROUPS,
  RESERVATION_GROUPS,
  mergePage,
  orderInGroup,
  orderPrimaryStep,
  replaceRow,
  reservationButtons,
  reservationInGroup,
} from '../../business/orderActions';
import {
  fetchBusinessOrder,
  fetchBusinessOrders,
  fetchBusinessReservation,
  fetchBusinessReservations,
  fetchMyOrders,
  fetchMyReservations,
  transitionBusinessOrder,
  transitionBusinessReservation,
  type Order,
  type OrderListGroup,
  type Page,
  type Reservation,
  type ReservationListGroup,
} from '../../business/orderApi';
import { orderStepLabel, reservationStepLabel } from '../../business/orderFormat';
import { runOrderAction } from '../../business/runOrderAction';
import { onCommerceChanged } from '../../commerce/commerceEvents';
import { ScreenContainer } from '../../components/app';
import { OrderListRow } from '../../components/business/OrderListRow';
import {
  Banner,
  Button,
  Chip,
  EmptyState,
  IconButton,
  ScreenHeader,
  SegmentedControl,
  SkeletonRow,
} from '../../components/ui';
import type { StringKey } from '../../i18n/strings';
import { useLanguage } from '../../i18n/LanguageContext';
import type { SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';

type Tab = 'orders' | 'reservations';
type Group = OrderListGroup | ReservationListGroup;
type Row = { kind: 'order'; order: Order } | { kind: 'reservation'; reservation: Reservation };
type LoadMode = 'replace' | 'refresh' | 'more';

/**
 * Orders and reservations (3-12). Two routes share it:
 * - `BusinessOrders {listingId}`: the owner's list with filters and the
 *   one-tap next step on each row (decision 8: status by hand);
 * - `OrderHistory`: the customer's own orders and reservations, all statuses.
 * No optimistic UI: a row changes when the server answers; a 409 reloads the
 * row and shows a short line. Pull to refresh, the header refresh button
 * (web has no pull gesture), and a refresh whenever the screen is focused.
 */
export function OrdersScreen() {
  const navigation = useNavigation<NativeStackNavigationProp<SettingsStackParamList>>();
  const route = useRoute<RouteProp<SettingsStackParamList, 'BusinessOrders' | 'OrderHistory'>>();
  const listingId = route.name === 'BusinessOrders' ? (route.params as { listingId: number }).listingId : null;
  const initialTab = route.name === 'BusinessOrders' ? (route.params as { tab?: Tab }).tab ?? 'orders' : 'orders';
  const business = listingId !== null;
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { spacing } = theme;

  const [tab, setTab] = useState<Tab>(initialTab);
  // The customer sees everything at once; the owner works through filters.
  const [group, setGroup] = useState<Group | null>(business ? 'active' : null);
  const [orders, setOrders] = useState<Order[]>([]);
  const [reservations, setReservations] = useState<Reservation[]>([]);
  const [nextBefore, setNextBefore] = useState<number | null>(null);
  const [status, setStatus] = useState<'loading' | 'refreshing' | 'more' | 'idle'>('loading');
  const [loaded, setLoaded] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{ text: string; tone: 'info' | 'error' } | null>(null);
  const [busyId, setBusyId] = useState<number | null>(null);
  const token = useRef(0);
  const shown = useRef(0);
  shown.current = tab === 'orders' ? orders.length : reservations.length;

  const load = useCallback(
    async (mode: LoadMode, before: number | null = null) => {
      const mine = ++token.current;
      setStatus(mode === 'more' ? 'more' : mode === 'refresh' ? 'refreshing' : 'loading');
      setError(null);
      const q = { group: group ?? undefined, before: mode === 'more' ? before : null };
      try {
        if (tab === 'orders') {
          const page: Page<Order> =
            listingId !== null ? await fetchBusinessOrders(listingId, q) : await fetchMyOrders(q);
          if (mine !== token.current) return;
          setOrders((prev) => (mode === 'more' ? mergePage(prev, page.rows) : page.rows));
          setNextBefore(page.nextBefore);
        } else {
          const page: Page<Reservation> =
            listingId !== null
            ? await fetchBusinessReservations(listingId, q)
            : await fetchMyReservations(q);
          if (mine !== token.current) return;
          setReservations((prev) => (mode === 'more' ? mergePage(prev, page.rows) : page.rows));
          setNextBefore(page.nextBefore);
        }
        setLoaded(true);
      } catch (err) {
        if (mine !== token.current) return;
        setError(formatApiError(err, t('orders.loadFailed')));
      } finally {
        if (mine === token.current) setStatus('idle');
      }
    },
    [group, listingId, t, tab],
  );

  useFocusEffect(
    useCallback(() => {
      void load(shown.current > 0 ? 'refresh' : 'replace');
    }, [load]),
  );

  // 3-11: a realtime order / reservation card change refreshes the list while it is shown.
  useFocusEffect(
    useCallback(() => {
      let timer: ReturnType<typeof setTimeout> | null = null;
      const stop = onCommerceChanged(() => {
        if (timer) clearTimeout(timer);
        timer = setTimeout(() => void load('refresh'), 400);
      });
      return () => {
        stop();
        if (timer) clearTimeout(timer);
      };
    }, [load]),
  );

  function switchTab(next: Tab) {
    if (next === tab) return;
    setTab(next);
    setGroup(business ? 'active' : null);
    if (next === 'orders') setOrders([]);
    else setReservations([]);
    setNextBefore(null);
    setLoaded(false);
    setNotice(null);
  }

  function switchGroup(next: Group) {
    if (next === group) return;
    setGroup(next);
    if (tab === 'orders') setOrders([]);
    else setReservations([]);
    setNextBefore(null);
    setLoaded(false);
    setNotice(null);
  }

  function loadMore() {
    if (nextBefore !== null && status === 'idle') {
      void load('more', nextBefore);
    }
  }

  async function stepOrder(order: Order) {
    const to = orderPrimaryStep(order);
    if (!to || listingId === null) return;
    setBusyId(order.id);
    setNotice(null);
    const outcome = await runOrderAction(
      () => transitionBusinessOrder(listingId, order.id, to),
      () => fetchBusinessOrder(listingId, order.id),
      { conflict: t('orders.conflict'), failed: t('orders.actionFailed') },
    );
    if (outcome.row) {
      const row = outcome.row;
      setOrders((prev) => replaceRow(prev, row, orderInGroup(row.status, group as OrderListGroup | null)));
    }
    if (!outcome.ok) setNotice({ text: outcome.message, tone: outcome.conflict ? 'info' : 'error' });
    setBusyId(null);
  }

  async function stepReservation(reservation: Reservation) {
    const to = reservationButtons(reservation).primary;
    if (!to || listingId === null) return;
    setBusyId(reservation.id);
    setNotice(null);
    const outcome = await runOrderAction(
      () => transitionBusinessReservation(listingId, reservation.id, to),
      () => fetchBusinessReservation(listingId, reservation.id),
      { conflict: t('orders.conflict'), failed: t('orders.actionFailed') },
    );
    if (outcome.row) {
      const row = outcome.row;
      setReservations((prev) =>
        replaceRow(prev, row, reservationInGroup(row.status, group as ReservationListGroup | null)),
      );
    }
    if (!outcome.ok) setNotice({ text: outcome.message, tone: outcome.conflict ? 'info' : 'error' });
    setBusyId(null);
  }

  const rows: Row[] =
    tab === 'orders'
      ? orders.map((order) => ({ kind: 'order' as const, order }))
      : reservations.map((reservation) => ({ kind: 'reservation' as const, reservation }));
  const groups: readonly Group[] = tab === 'orders' ? ORDER_GROUPS : RESERVATION_GROUPS;
  const initialLoading = status === 'loading' && rows.length === 0;

  const header = (
    <View style={{ gap: spacing.md, marginBottom: spacing.md }}>
      <SegmentedControl
        options={[
          { value: 'orders', label: t('orders.tab.orders') },
          { value: 'reservations', label: t('orders.tab.reservations') },
        ]}
        value={tab}
        onChange={switchTab}
        accessibilityLabel={t('orders.tabsLabel')}
      />
      {business ? (
        <View style={[styles.chips, { gap: spacing.sm }]}>
          {groups.map((value) => (
            <Chip
              key={value}
              label={t(`orders.filter.${value}` as StringKey)}
              selected={group === value}
              onPress={() => switchGroup(value)}
            />
          ))}
        </View>
      ) : null}
      {error ? (
        <Banner tone="error" message={error} actionLabel={t('orders.retry')} onAction={() => void load('replace')} />
      ) : null}
      {notice ? (
        <Banner
          tone={notice.tone}
          message={notice.text}
          onDismiss={() => setNotice(null)}
          dismissLabel={t('common.close')}
        />
      ) : null}
    </View>
  );

  const empty = initialLoading ? (
    <View style={{ gap: spacing.md }} accessibilityState={{ busy: true }}>
      <SkeletonRow />
      <SkeletonRow />
      <SkeletonRow />
    </View>
  ) : loaded && !error ? (
    <EmptyState
      icon={tab === 'orders' ? 'receipt-outline' : 'calendar-outline'}
      title={
        business
          ? t(tab === 'orders' ? 'orders.empty.ordersTitle' : 'orders.empty.reservationsTitle')
          : t(tab === 'orders' ? 'orders.empty.historyOrders' : 'orders.empty.historyReservations')
      }
      message={
        business
          ? t(tab === 'orders' ? 'orders.empty.ordersBody' : 'orders.empty.reservationsBody')
          : t('orders.empty.historyBody')
      }
    />
  ) : undefined;

  return (
    <ScreenContainer>
      <ScreenHeader
        title={t(business ? 'orders.title' : 'orders.historyTitle')}
        onBack={() => navigation.goBack()}
        backLabel={t('common.back')}
        right={
          <IconButton
            icon="refresh"
            accessibilityLabel={t('orders.refresh')}
            disabled={status !== 'idle'}
            onPress={() => void load(rows.length > 0 ? 'refresh' : 'replace')}
          />
        }
      />
      <FlatList
        data={rows}
        keyExtractor={(row) => (row.kind === 'order' ? `o${row.order.id}` : `r${row.reservation.id}`)}
        contentContainerStyle={[styles.content, { padding: spacing.lg, paddingBottom: spacing.xl * 2 }]}
        ItemSeparatorComponent={() => <View style={{ height: spacing.sm }} />}
        ListHeaderComponent={header}
        ListEmptyComponent={empty}
        renderItem={({ item }) => {
          if (item.kind === 'order') {
            const { order } = item;
            const to = business ? orderPrimaryStep(order) : null;
            return (
              <OrderListRow
                kind="order"
                order={order}
                viewer={business ? 'business' : 'customer'}
                onPress={() =>
                  navigation.navigate('OrderDetail', { kind: 'order', id: order.id, listingId: listingId ?? undefined })
                }
                stepLabel={to ? orderStepLabel(t, to) : null}
                onStep={() => void stepOrder(order)}
                stepBusy={busyId === order.id}
                stepDisabled={busyId !== null && busyId !== order.id}
              />
            );
          }
          const { reservation } = item;
          const to = business ? reservationButtons(reservation).primary : null;
          return (
            <OrderListRow
              kind="reservation"
              reservation={reservation}
              viewer={business ? 'business' : 'customer'}
              onPress={() =>
                navigation.navigate('OrderDetail', {
                  kind: 'reservation',
                  id: reservation.id,
                  listingId: listingId ?? undefined,
                })
              }
              stepLabel={to ? reservationStepLabel(t, to) : null}
              onStep={() => void stepReservation(reservation)}
              stepBusy={busyId === reservation.id}
              stepDisabled={busyId !== null && busyId !== reservation.id}
            />
          );
        }}
        onEndReached={loadMore}
        onEndReachedThreshold={0.4}
        refreshControl={
          <RefreshControl
            refreshing={status === 'refreshing'}
            onRefresh={() => void load('refresh')}
            tintColor={theme.colors.primaryText}
            colors={[theme.colors.primary]}
          />
        }
        ListFooterComponent={
          status === 'more' ? (
            <ActivityIndicator style={{ margin: spacing.lg }} color={theme.colors.primaryText} />
          ) : nextBefore !== null && rows.length > 0 ? (
            <View style={{ marginTop: spacing.md }}>
              <Button label={t('orders.loadMore')} variant="secondary" fullWidth onPress={loadMore} />
            </View>
          ) : undefined
        }
      />
    </ScreenContainer>
  );
}

const styles = StyleSheet.create({
  // Readable column on desktop web; full width on phones (as SettingsPage).
  content: { width: '100%', maxWidth: 720, alignSelf: 'center' },
  chips: { flexDirection: 'row', flexWrap: 'wrap' },
});
