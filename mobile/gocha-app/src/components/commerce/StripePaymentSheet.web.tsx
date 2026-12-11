/**
 * The web payment sheet (3-15): Stripe's Payment Element inside our own
 * `Sheet`. Web only: this file and its host are the only places that import
 * the Stripe packages, and only `.web` files may (Metro must never resolve
 * them). It is loaded lazily, so Stripe's code is fetched the first time a
 * customer taps Pay.
 *
 * Card details are typed into Stripe's own frames and go straight to Stripe;
 * our server only ever saw the order id. A successful confirm closes the
 * sheet as "submitted": the order becomes paid only when the verified
 * webhook says so, and the card updates from the server.
 */
import { useMemo, useState } from 'react';
import { ActivityIndicator, StyleSheet, Text, View } from 'react-native';
import { Elements, PaymentElement, useElements, useStripe } from '@stripe/react-stripe-js';
import { loadStripe } from '@stripe/stripe-js/pure';
import type { Appearance, Stripe, StripeElementLocale } from '@stripe/stripe-js';

import { currencyDecimals, formatMinor } from '../../business/catalogMoney';
import { formatOrderMoment } from '../../business/orderFormat';
import { buildPaymentReturnUrl, confirmOutcome, stripeLocale, type PaymentSession } from '../../commerce/paymentFlow';
import type { PaymentSheetRequest } from '../../commerce/paymentSheetBus';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import { useGochaTheme } from '../../theme';
import { Banner, Button, Sheet } from '../ui';
import { isolate } from '../ui/structuredCardModel';

// One Stripe instance per business account (direct charges are confirmed on it).
const instances = new Map<string, Promise<Stripe | null>>();

function stripeFor(session: PaymentSession): Promise<Stripe | null> {
  const key = `${session.publishableKey}|${session.stripeAccountId}`;
  let instance = instances.get(key);
  if (!instance) {
    instance = loadStripe(session.publishableKey, { stripeAccount: session.stripeAccountId }).catch((error: unknown) => {
      instances.delete(key);
      throw error;
    });
    instances.set(key, instance);
  }
  return instance;
}

type Props = {
  request: PaymentSheetRequest;
  /** The signed-in account, for the redirect return link. */
  accountId: number | null;
};

export default function StripePaymentSheet({ request, accountId }: Props) {
  const { session } = request;
  const { theme } = useGochaTheme();
  const { colors } = theme;
  const { language } = useLanguage();
  const [loadFailed, setLoadFailed] = useState(false);

  // Never rejects: a Stripe.js that did not load (blocked, offline) becomes null and an error line.
  const stripe = useMemo(
    () =>
      stripeFor(session)
        .catch(() => null)
        .then((loaded) => {
          if (!loaded) setLoadFailed(true);
          return loaded;
        }),
    [session],
  );

  const appearance: Appearance = {
    theme: theme.mode === 'dark' ? 'night' : 'stripe',
    variables: {
      colorPrimary: colors.primaryText,
      colorBackground: colors.surface,
      colorText: colors.text,
      colorTextSecondary: colors.textSecondary,
      colorDanger: colors.dangerText,
      borderRadius: '10px',
      fontFamily: 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif',
    },
    rules: { '.Input': { borderColor: colors.border } },
  };

  return (
    <Elements
      stripe={stripe}
      options={{
        clientSecret: session.clientSecret,
        appearance,
        locale: stripeLocale(language) as StripeElementLocale,
      }}>
      <PaymentSheetBody request={request} accountId={accountId} loadFailed={loadFailed} />
    </Elements>
  );
}

function PaymentSheetBody({ request, accountId, loadFailed }: Props & { loadFailed: boolean }) {
  const { session } = request;
  const stripe = useStripe();
  const elements = useElements();
  const { theme } = useGochaTheme();
  const { colors, spacing } = theme;
  const { t, language, rtl } = useLanguage();
  const [ready, setReady] = useState(false);
  const [elementFailed, setElementFailed] = useState(false);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<{ message: string | null; key: StringKey } | null>(null);

  const amount = formatMinor(session.amountMinor, session.currency, currencyDecimals(session.currency), language);
  // The business name is user content: it starts on the app language's side.
  const font = { fontFamily: theme.typography.sans, writingDirection: rtl ? 'rtl' : 'ltr', textAlign: 'auto' } as const;
  const merchant = session.merchantDisplayName ? isolate(session.merchantDisplayName) : t('payment.business');
  const unavailable = loadFailed || elementFailed;

  const close = () => {
    // A confirm in flight decides on its own; the sheet stays until it answers.
    if (!busy) request.finish('cancelled');
  };

  async function pay() {
    if (!stripe || !elements || busy) return;
    setBusy(true);
    setProblem(null);
    const conversationId = request.chatId && /^\d+$/.test(request.chatId) ? Number(request.chatId) : null;
    try {
      const result = await stripe.confirmPayment({
        elements,
        confirmParams: {
          return_url: buildPaymentReturnUrl(window.location.origin, { accountId, conversationId, orderId: session.orderId }),
        },
        // Cards check 3-D Secure in Stripe's own frame; only redirect methods leave the page.
        redirect: 'if_required',
      });
      const step = confirmOutcome(result);
      if (step.kind === 'done') {
        request.finish('submitted');
        return;
      }
      setProblem({ message: step.message, key: step.messageKey });
    } catch {
      setProblem({ message: null, key: 'payment.error.tryAgain' });
    }
    setBusy(false);
  }

  return (
    <Sheet
      visible
      onClose={close}
      closeLabel={t('common.close')}
      title={t('payment.title')}
      testID="payment-sheet"
      footer={
        <Button
          label={t('payment.pay').replace('{amount}', amount)}
          icon="lock-closed-outline"
          fullWidth
          loading={busy}
          disabled={!ready || unavailable || !stripe || !elements}
          onPress={() => void pay()}
          testID="payment-pay"
        />
      }>
      <View style={{ gap: spacing.md }}>
        <View style={[styles.summary, { borderColor: colors.border, borderRadius: theme.radii.control, padding: spacing.md }]}>
          <View style={styles.flex}>
            <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>{t('payment.to')}</Text>
            <Text numberOfLines={2} style={[theme.text.label, font, { color: colors.text }]}>
              {merchant}
            </Text>
          </View>
          <Text style={[theme.text.title, font, { color: colors.text }]}>{amount}</Text>
        </View>
        {session.expiresAt ? (
          <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>
            {t('payment.payBy').replace('{time}', formatOrderMoment(session.expiresAt, language))}
          </Text>
        ) : null}

        {unavailable ? (
          <Banner tone="error" message={t('payment.error.stripeLoad')} />
        ) : (
          <View>
            {!ready ? (
              <View style={[styles.loading, { gap: spacing.sm }]} accessibilityLabel={t('common.loading')}>
                <ActivityIndicator color={colors.primaryText} />
              </View>
            ) : null}
            {/* Stripe's own frames: card details never pass through Gocha. */}
            <PaymentElement
              options={{ layout: 'tabs' }}
              onReady={() => setReady(true)}
              onLoadError={() => setElementFailed(true)}
            />
          </View>
        )}

        {problem ? <Banner tone="error" message={problem.message ?? t(problem.key)} /> : null}

        <Text style={[theme.text.small, font, { color: colors.textSecondary }]}>
          {t('payment.secureNote').replace('{business}', merchant)}
        </Text>
        {!session.livemode ? (
          <Text style={[theme.text.small, font, { color: colors.warning }]}>{t('payment.testMode')}</Text>
        ) : null}
      </View>
    </Sheet>
  );
}

const styles = StyleSheet.create({
  flex: { flex: 1 },
  summary: { flexDirection: 'row', alignItems: 'center', gap: 12, borderWidth: StyleSheet.hairlineWidth },
  loading: { alignItems: 'center', justifyContent: 'center', paddingVertical: 24 },
});
