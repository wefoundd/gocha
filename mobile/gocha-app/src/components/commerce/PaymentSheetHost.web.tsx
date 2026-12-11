import { lazy, Suspense, useEffect, useSyncExternalStore } from 'react';
import { ActivityIndicator, View } from 'react-native';

import { getPaymentSheetRequest, registerPaymentSheetHost, subscribePaymentSheet } from '../../commerce/paymentSheetBus';
import { useAuthGate } from '../../context/AuthContext';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { Sheet } from '../ui';

// Stripe's packages load with the first sheet, not with the app.
const StripePaymentSheet = lazy(() => import('./StripePaymentSheet.web'));

/**
 * The one payment sheet of the web app (3-15). Rendered once in the app
 * shell, inside every provider (theme, language and direction), and opened by
 * `startOrderPayment` through `paymentSheetBus`.
 */
export function PaymentSheetHost() {
  const request = useSyncExternalStore(subscribePaymentSheet, getPaymentSheetRequest, getPaymentSheetRequest);
  const { user } = useAuthGate();
  const { t } = useLanguage();
  const { theme } = useGochaTheme();

  useEffect(() => registerPaymentSheetHost(), []);

  if (!request) return null;

  const loading = (
    <Sheet visible onClose={() => request.finish('cancelled')} closeLabel={t('common.close')} title={t('payment.title')}>
      <View style={{ paddingVertical: theme.spacing.xl, alignItems: 'center' }} accessibilityLabel={t('common.loading')}>
        <ActivityIndicator color={theme.colors.primaryText} />
      </View>
    </Sheet>
  );

  return (
    <Suspense fallback={loading}>
      <StripePaymentSheet key={`${request.session.orderId}:${request.session.clientSecret}`} request={request} accountId={user?.id ?? null} />
    </Suspense>
  );
}
