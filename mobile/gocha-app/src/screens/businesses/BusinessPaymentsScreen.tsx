import { useCallback, useEffect, useRef, useState } from 'react';
import { AppState, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useFocusEffect, useNavigation, useRoute } from '@react-navigation/native';
import type { RouteProp } from '@react-navigation/native';

import { fetchAppMeta, fetchMyBusinessListings } from '../../api/client';
import { currencyDecimals, formatMinor } from '../../business/catalogMoney';
import { openStripePage } from '../../business/openStripePage';
import {
  SETUP_LABEL,
  createOnboardingLink,
  createPaymentAccount,
  fetchBusinessPayments,
  fetchBusinessPayouts,
  paymentAccountErrorKey,
  paymentAccountView,
  payoutStatusKey,
  type BalanceRow,
  type OwnerPayments,
  type Payout,
} from '../../business/paymentAccount';
import { paymentsEnabled } from '../../commerce/paymentFlow';
import { SettingsGroup, SettingsPage } from '../../components/app';
import { Banner, Button, EmptyState, ListRow, Skeleton } from '../../components/ui';
import { isolate } from '../../components/ui/structuredCardModel';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import type { SettingsStackParamList } from '../../navigation/types';
import { useGochaTheme } from '../../theme';
import { intlLocale } from '../../utils/localeDateTime';

function formatDay(iso: string | null, language: string): string {
  if (!iso) return '';
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return iso;
  try {
    return new Intl.DateTimeFormat(intlLocale(language), { day: 'numeric', month: 'short', year: 'numeric' }).format(date);
  } catch {
    return iso.slice(0, 10);
  }
}

function money(row: BalanceRow, language: string): string {
  return formatMinor(row.amount, row.currency, currencyDecimals(row.currency), language);
}

/**
 * The owner's payments screen (3-15): the business's Stripe account status,
 * Stripe-hosted onboarding, balance and payouts (3-14 routes, owner only).
 * Pure React Native, the same on web, iOS and Android. Reached from My
 * business listings → Payments, only while `/api/meta` `payments.enabled` is
 * true. Onboarding opens in the browser; coming back (the app returning to
 * the front, or the web return page) reads the account again from Stripe.
 */
export function BusinessPaymentsScreen() {
  const navigation = useNavigation();
  const route = useRoute<RouteProp<SettingsStackParamList, 'BusinessPayments'>>();
  const { listingId, returned } = route.params;
  const { theme } = useGochaTheme();
  const { colors, spacing, radii, sizes } = theme;
  const { t, language, rtl } = useLanguage();
  const font = { fontFamily: theme.typography.sans };
  // The listing name is user content: it starts on the app language's side.
  const line = { writingDirection: rtl ? 'rtl' : 'ltr', textAlign: 'auto' } as const;

  const [enabled, setEnabled] = useState<boolean | null>(null);
  const [listing, setListing] = useState<{ name: string; approved: boolean } | null>(null);
  const [payments, setPayments] = useState<OwnerPayments | null>(null);
  const [payouts, setPayouts] = useState<Payout[] | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<StringKey | null>(null);
  const [error, setError] = useState<StringKey | null>(null);
  const [opening, setOpening] = useState(false);
  const [refreshing, setRefreshing] = useState(false);
  const [notice, setNotice] = useState<StringKey | null>(returned === 'retry' ? 'payments.linkExpired' : null);
  // Set when the owner went to Stripe from here; the next return reads Stripe again.
  const awaitingReturn = useRef(returned === 'return');

  const load = useCallback(
    async (refresh = false) => {
      try {
        const meta = await fetchAppMeta().catch(() => null);
        const on = paymentsEnabled(meta);
        setEnabled(on);
        if (!on) return;
        const [account, list, mine] = await Promise.all([
          fetchBusinessPayments(listingId, { refresh }),
          fetchBusinessPayouts(listingId).catch(() => null),
          fetchMyBusinessListings().catch(() => null),
        ]);
        setPayments(account);
        if (list) setPayouts(list);
        const own = mine?.find((item) => item.id === listingId);
        if (own) setListing({ name: own.name, approved: own.status === 'approved' });
        setLoadError(null);
      } catch (err) {
        setLoadError(paymentAccountErrorKey(err));
      } finally {
        setLoading(false);
      }
    },
    [listingId],
  );

  useFocusEffect(
    useCallback(() => {
      const refresh = awaitingReturn.current;
      awaitingReturn.current = false;
      void load(refresh);
    }, [load]),
  );

  // Back from the browser on native (and a returning tab on web): read Stripe again.
  useEffect(() => {
    const sub = AppState.addEventListener('change', (state) => {
      if (state === 'active' && awaitingReturn.current) {
        awaitingReturn.current = false;
        setRefreshing(true);
        void load(true).finally(() => setRefreshing(false));
      }
    });
    return () => sub.remove();
  }, [load]);

  async function startSetup() {
    if (!payments) return;
    setOpening(true);
    setError(null);
    setNotice(null);
    try {
      if (payments.status === 'not_started' || payments.status === 'disconnected') {
        setPayments(await createPaymentAccount(listingId));
      }
      const url = await createOnboardingLink(listingId);
      awaitingReturn.current = true;
      await openStripePage(url, 'onboarding');
    } catch (err) {
      setError(paymentAccountErrorKey(err));
    } finally {
      setOpening(false);
    }
  }

  async function refreshNow() {
    setRefreshing(true);
    setError(null);
    await load(true);
    setRefreshing(false);
  }

  const view = payments ? paymentAccountView(payments) : null;
  const notApproved = listing !== null && !listing.approved && payments?.status === 'not_started';
  const toneColor = view
    ? { info: colors.primaryText, warning: colors.warning, error: colors.dangerText, success: colors.success }[view.tone]
    : colors.textSecondary;
  const toneIcon = view
    ? ({ info: 'card-outline', warning: 'alert-circle-outline', error: 'close-circle-outline', success: 'checkmark-circle-outline' } as const)[view.tone]
    : 'card-outline';

  if (enabled === false) {
    return (
      <SettingsPage title={t('payments.title')} onBack={() => navigation.goBack()}>
        <EmptyState icon="card-outline" title={t('payments.offTitle')} message={t('payments.offBody')} />
      </SettingsPage>
    );
  }

  return (
    <SettingsPage title={t('payments.title')} onBack={() => navigation.goBack()}>
      <View style={{ gap: spacing.md, marginBottom: spacing.xl }}>
        {listing ? (
          <Text style={[theme.text.body, font, line, { color: colors.textSecondary }]}>{isolate(listing.name)}</Text>
        ) : null}
        {loadError ? (
          <Banner tone="error" message={t(loadError)} actionLabel={t('orders.retry')} onAction={() => void load()} />
        ) : null}
        {error ? <Banner tone="error" message={t(error)} onDismiss={() => setError(null)} dismissLabel={t('common.close')} /> : null}
        {notice ? <Banner tone="info" message={t(notice)} onDismiss={() => setNotice(null)} dismissLabel={t('common.close')} /> : null}

        {loading && !payments ? (
          <View style={{ gap: spacing.sm }} accessibilityLabel={t('common.loading')} accessibilityState={{ busy: true }}>
            <Skeleton variant="block" height={120} />
            <Skeleton variant="block" height={44} />
          </View>
        ) : view && payments ? (
          <>
            <View
              testID="payments-status"
              style={[
                styles.card,
                { backgroundColor: colors.surface, borderColor: colors.border, borderRadius: radii.card, padding: spacing.lg, gap: spacing.sm },
              ]}>
              <View style={[styles.row, { gap: spacing.sm }]}>
                <Ionicons name={toneIcon} size={sizes.iconLg} color={toneColor} />
                <Text accessibilityRole="header" style={[theme.text.title, font, styles.flex, { color: colors.text }]}>
                  {t(view.titleKey)}
                </Text>
              </View>
              <Text style={[theme.text.body, font, { color: colors.textSecondary }]}>
                {t(view.bodyKey).replace('{date}', formatDay(view.deadline, language))}
              </Text>
              {view.hints.length > 0 ? (
                <View style={{ gap: spacing.xs, marginTop: spacing.xs }}>
                  <Text style={[theme.text.label, font, { color: colors.text }]}>{t('payments.needsTitle')}</Text>
                  {view.hints.map((key) => (
                    <View key={key} style={[styles.row, { gap: spacing.sm }]}>
                      <Ionicons name="ellipse" size={6} color={colors.textSecondary} />
                      <Text style={[theme.text.caption, font, styles.flex, { color: colors.text }]}>{t(key)}</Text>
                    </View>
                  ))}
                </View>
              ) : null}
              {view.deadline && view.bodyKey !== 'payments.body.action_needed_by' ? (
                <Text style={[theme.text.caption, font, { color: colors.warning }]}>
                  {t('payments.dueBy').replace('{date}', formatDay(view.deadline, language))}
                </Text>
              ) : null}
            </View>

            {notApproved ? <Banner tone="info" message={t('payments.error.notApproved')} /> : null}
            {view.payoutsPaused ? <Banner tone="warning" message={t('payments.payoutsPaused')} /> : null}

            <View style={{ gap: spacing.sm }}>
              {view.action ? (
                <Button
                  label={t(SETUP_LABEL[view.action])}
                  icon="open-outline"
                  fullWidth
                  loading={opening}
                  disabled={notApproved || refreshing}
                  onPress={() => void startSetup()}
                  testID="payments-setup"
                />
              ) : null}
              {view.connected && payments.dashboardUrl ? (
                <Button
                  label={t('payments.dashboard')}
                  icon="stats-chart-outline"
                  variant="secondary"
                  fullWidth
                  onPress={() => void openStripePage(payments.dashboardUrl!, 'dashboard')}
                />
              ) : null}
              {payments.status !== 'not_started' ? (
                <Button
                  label={t('payments.refresh')}
                  icon="refresh-outline"
                  variant="ghost"
                  fullWidth
                  loading={refreshing}
                  disabled={opening}
                  onPress={() => void refreshNow()}
                />
              ) : null}
              {view.action ? (
                <Text style={[theme.text.small, font, styles.center, { color: colors.textSecondary }]}>{t('payments.stripeHosted')}</Text>
              ) : null}
            </View>
          </>
        ) : null}
      </View>

      {payments && view?.connected ? (
        <>
          {payments.balance && (payments.balance.available.length > 0 || payments.balance.pending.length > 0) ? (
            <SettingsGroup title={t('payments.balance')}>
              {payments.balance.available.map((row) => (
                <ListRow key={`a-${row.currency}`} icon="wallet-outline" title={t('payments.available')} value={money(row, language)} />
              ))}
              {payments.balance.pending.map((row, index, all) => (
                <ListRow
                  key={`p-${row.currency}`}
                  icon="time-outline"
                  title={t('payments.pending')}
                  value={money(row, language)}
                  divider={index < all.length - 1}
                />
              ))}
            </SettingsGroup>
          ) : null}

          <SettingsGroup title={t('payments.payouts')} footer={t('payments.payoutsNote')}>
            {payouts === null ? (
              <View style={{ padding: spacing.lg }}>
                <Skeleton variant="block" height={44} />
              </View>
            ) : payouts.length === 0 ? (
              <ListRow icon="business-outline" title={t('payments.noPayouts')} divider={false} />
            ) : (
              payouts.map((payout, index) => {
                const failed = payout.status === 'failed';
                const day = formatDay(payout.arrivalDate, language);
                const subtitle = failed
                  ? t('payments.payoutFailed')
                  : day
                    ? t(payout.status === 'paid' ? 'payments.arrived' : 'payments.arrives').replace('{date}', day)
                    : undefined;
                return (
                  <ListRow
                    key={payout.id}
                    icon={failed ? 'alert-circle-outline' : 'arrow-down-circle-outline'}
                    title={formatMinor(payout.amountMinor, payout.currency, currencyDecimals(payout.currency), language)}
                    subtitle={subtitle}
                    value={t(payoutStatusKey(payout.status))}
                    destructive={failed}
                    divider={index < payouts.length - 1}
                  />
                );
              })
            )}
          </SettingsGroup>
        </>
      ) : null}
    </SettingsPage>
  );
}

const styles = StyleSheet.create({
  card: { borderWidth: StyleSheet.hairlineWidth },
  row: { flexDirection: 'row', alignItems: 'center' },
  flex: { flex: 1 },
  center: { textAlign: 'center' },
});
