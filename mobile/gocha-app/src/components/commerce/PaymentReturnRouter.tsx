import { useEffect, useState, useSyncExternalStore } from 'react';
import { StyleSheet, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import {
  finishPaymentReturn,
  getPendingPaymentReturn,
  subscribePaymentReturn,
} from '../../commerce/paymentReturn';
import { useAuthGate } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import { appNavigationRef } from '../../navigation/rootNavigation';
import { useGochaTheme } from '../../theme';
import { Banner } from '../ui';

const NOTICE_MS = 8000;

/**
 * Carries out a return from Stripe (3-15, `commerce/paymentReturn.ts`). Web
 * only in practice: native never has one.
 *
 * - Customer back from a redirect check: the chat link opened the chat; this
 *   shows one short line. The card itself changes only when the webhook has
 *   marked the order paid.
 * - Owner back from Stripe onboarding: opens that listing's payments screen,
 *   which reads the account again from Stripe.
 */
export function PaymentReturnRouter() {
  const pending = useSyncExternalStore(subscribePaymentReturn, getPendingPaymentReturn, getPendingPaymentReturn);
  const { appPhase } = useAuthGate();
  const { t } = useLanguage();
  const { theme } = useGochaTheme();
  const insets = useSafeAreaInsets();
  const [notice, setNotice] = useState<{ tone: 'info' | 'error'; key: StringKey } | null>(null);

  useEffect(() => {
    if (!pending || appPhase !== 'main' || !appNavigationRef.isReady()) return;
    finishPaymentReturn(pending);
    if (pending.kind === 'order') {
      setNotice(
        pending.redirectStatus === 'failed'
          ? { tone: 'error', key: 'payment.returnFailed' }
          : { tone: 'info', key: 'payment.submitted' },
      );
      return;
    }
    appNavigationRef.navigate('Main', {
      screen: 'SettingsTab',
      params: { screen: 'BusinessPayments', params: { listingId: pending.businessId, returned: pending.state }, initial: false },
    });
  }, [appPhase, pending]);

  useEffect(() => {
    if (!notice) return undefined;
    const timer = setTimeout(() => setNotice(null), NOTICE_MS);
    return () => clearTimeout(timer);
  }, [notice]);

  if (!notice) return null;
  return (
    <View pointerEvents="box-none" style={[styles.wrap, { top: insets.top + theme.spacing.sm, paddingHorizontal: theme.spacing.md }]}>
      <Banner tone={notice.tone} message={t(notice.key)} onDismiss={() => setNotice(null)} dismissLabel={t('common.close')} />
    </View>
  );
}

const styles = StyleSheet.create({
  wrap: { position: 'absolute', start: 0, end: 0, maxWidth: 560, alignSelf: 'center', width: '100%' },
});
