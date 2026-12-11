import { useEffect, useRef, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';

import { ApiError } from '../../api/client';
import { useChat } from '../../chat/ChatContext';
import {
  commerceStepFor,
  confirmKind,
  isStaleAnswer,
  parseCommerceSubject,
  type CommerceChoice,
  type CommerceSubject,
} from '../../commerce/commerceCard';
import { sendCommerceRequest } from '../../commerce/commerceApi';
import { startOrderPayment } from '../../commerce/payment';
import { useLanguage } from '../../i18n/LanguageContext';
import type { StringKey } from '../../i18n/strings';
import { useGochaTheme } from '../../theme';
import { Button, Sheet, StructuredCard } from '../ui';
import type { CardAction, CardActRequest, StructuredCardData } from '../ui/structuredCardModel';

type Props = {
  chatId: string;
  card: StructuredCardData;
};

type Confirm = {
  kind: 'cancel' | 'decline';
  subject: CommerceSubject;
  resolve: (choice: CommerceChoice | null) => void;
};

/** What a refused tap says; anything else gets the generic line. */
function errorKey(error: unknown): StringKey {
  const code = error instanceof ApiError ? error.body.code : undefined;
  switch (code) {
    case 'REFUND_REQUIRED':
      return 'commerce.error.refundRequired';
    case 'TOO_EARLY':
      return 'commerce.error.tooEarly';
    case 'TOO_LATE':
      return 'commerce.error.tooLate';
    case 'PAYMENT_PENDING':
      return 'commerce.error.paymentPending';
    case 'BUSINESS_UNAVAILABLE':
      return 'order.error.businessUnavailable';
    default:
      return 'commerce.error.generic';
  }
}

function findAction(card: StructuredCardData, request: CardActRequest): CardAction | null {
  const all = [card.primaryAction, card.secondaryAction, ...card.extraActions];
  return all.find((action) => action && action.id === request.action && (action.choice ?? undefined) === request.choice) ?? null;
}

/**
 * An order or reservation card (3-11). Draws the server's card with the
 * shared StructuredCard and sends its buttons to the 3-10 order API (not to
 * `act`). No optimistic UI: the pressed button spins until the chat is read
 * again, and the new card comes from the server. A stale card (409, someone
 * moved it first) just refreshes. Cancel and decline ask first; a paid
 * order's owner may keep the payment only where the server allows it.
 */
export function CommerceCard({ chatId, card }: Props) {
  const { theme } = useGochaTheme();
  const { colors, spacing } = theme;
  const { t, rtl } = useLanguage();
  const { refreshChatNow } = useChat();
  const subject = parseCommerceSubject(card.subject);
  const [confirm, setConfirm] = useState<Confirm | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const mounted = useRef(true);
  useEffect(() => () => {
    mounted.current = false;
  }, []);

  const ask = (kind: 'cancel' | 'decline', target: CommerceSubject) =>
    new Promise<CommerceChoice | null>((resolve) => setConfirm({ kind, subject: target, resolve }));

  const answer = (choice: CommerceChoice | null) => {
    confirm?.resolve(choice);
    setConfirm(null);
  };

  const onAct = async (request: CardActRequest) => {
    if (!subject) return;
    const action = findAction(card, request);
    if (!action || !action.enabled) return;
    setMessage(null);

    let choice: CommerceChoice = {};
    const kind = confirmKind(action);
    if (kind) {
      const picked = await ask(kind, subject);
      if (!picked) return;
      choice = picked;
    }

    const step = commerceStepFor(subject, action, choice);
    if (step.type === 'pay') {
      // The one payment hook (3-15). It never marks anything paid.
      const outcome = await startOrderPayment({ orderId: step.orderId });
      if (outcome.status === 'unavailable' && mounted.current) setMessage(t('commerce.paymentsSoon'));
      await refreshChatNow(chatId);
      return;
    }
    if (step.type !== 'request') return;

    try {
      await sendCommerceRequest(step.path, step.body);
    } catch (error) {
      if (!isStaleAnswer(error) && mounted.current) setMessage(t(errorKey(error)));
    }
    await refreshChatNow(chatId);
  };

  const line = { writingDirection: rtl ? 'rtl' : 'ltr', textAlign: 'auto' } as const;
  const confirmTitle = confirm
    ? confirm.kind === 'decline'
      ? confirm.subject.kind === 'order'
        ? t('commerce.confirm.declineTitle')
        : t('commerce.confirm.declineReservationTitle')
      : confirm.subject.kind === 'order'
        ? t('commerce.confirm.cancelOrderTitle')
        : t('commerce.confirm.cancelReservationTitle')
    : '';
  const refunds = Boolean(confirm && confirm.subject.role === 'owner' && confirm.subject.paid);

  return (
    <View style={[styles.column, { gap: spacing.xs }]}>
      <StructuredCard card={card} onAct={onAct} />
      {message ? (
        <Text accessibilityRole="alert" style={[theme.text.caption, line, { color: colors.dangerText, fontFamily: theme.typography.sans }]}>
          {message}
        </Text>
      ) : null}
      {/* The card sits in the left-to-right message list; the sheet takes the app's direction (web). */}
      <View {...({ dir: rtl ? 'rtl' : 'ltr' } as object)} style={styles.portal}>
      <Sheet
        visible={confirm !== null}
        onClose={() => answer(null)}
        closeLabel={t('common.close')}
        title={confirmTitle}
        footer={
          <View style={{ gap: spacing.sm }}>
            <Button
              fullWidth
              variant="destructive"
              label={confirm?.kind === 'decline' ? t('commerce.confirm.declineAction') : t('commerce.confirm.cancelAction')}
              onPress={() => answer({ refund: true })}
            />
            {confirm?.subject.keepPaymentAllowed ? (
              <Button
                fullWidth
                variant="secondary"
                label={t('commerce.confirm.keepPayment')}
                accessibilityHint={t('commerce.confirm.keepPaymentHint')}
                onPress={() => answer({ refund: false })}
              />
            ) : null}
            <Button fullWidth variant="ghost" label={t('commerce.confirm.back')} onPress={() => answer(null)} />
          </View>
        }>
        <Text style={[theme.text.body, line, { color: colors.textSecondary, fontFamily: theme.typography.sans }]}>
          {refunds ? t('commerce.confirm.refundBody') : t('commerce.confirm.body')}
        </Text>
        {confirm?.subject.keepPaymentAllowed ? (
          <Text style={[theme.text.caption, line, { color: colors.textSecondary, fontFamily: theme.typography.sans, marginTop: spacing.sm }]}>
            {t('commerce.confirm.keepPaymentHint')}
          </Text>
        ) : null}
      </Sheet>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  // The card's own width (StructuredCard is 260 wide).
  column: { width: 260, maxWidth: '100%' },
  portal: { position: 'absolute', width: 0, height: 0 },
});
