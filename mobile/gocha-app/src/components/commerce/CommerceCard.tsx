import { useEffect, useRef, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';

import { ApiError } from '../../api/client';
import { useChat } from '../../chat/ChatContext';
import {
  commerceStepFor,
  confirmKind,
  confirmPlan,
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
import { OrderConfirmSheet } from '../business/OrderConfirmSheet';
import { StructuredCard } from '../ui';
import type { CardAction, CardActRequest, StructuredCardData } from '../ui/structuredCardModel';

type Props = {
  chatId: string;
  card: StructuredCardData;
  /**
   * 4-09: a card shown outside its chat (a draft in Gocha AI chat). Called instead
   * of rereading the chat after a button ran.
   */
  onRefresh?: () => Promise<void>;
  /** 4-09: the body of "Place order" for a draft made without a chat (its business chat). */
  submitBody?: () => Promise<Record<string, unknown>>;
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
export function CommerceCard({ chatId, card, onRefresh, submitBody }: Props) {
  const { theme } = useGochaTheme();
  const { colors, spacing } = theme;
  const { t, rtl } = useLanguage();
  const { refreshChatNow } = useChat();
  const refresh = () => (onRefresh ? onRefresh() : refreshChatNow(chatId));
  const subject = parseCommerceSubject(card.subject);
  const [confirm, setConfirm] = useState<Confirm | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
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
    setNotice(null);

    let choice: CommerceChoice = {};
    const kind = confirmKind(action);
    if (kind) {
      const picked = await ask(kind, subject);
      if (!picked) return;
      choice = picked;
    }

    const step = commerceStepFor(subject, action, choice);
    if (step.type === 'pay') {
      // The one payment hook (3-15). It never marks anything paid: the card
      // turns into the receipt when the webhook has, through realtime or the poll.
      const outcome = await startOrderPayment({ orderId: step.orderId, chatId });
      if (mounted.current) {
        if (outcome.status === 'unavailable') setMessage(t('commerce.paymentsSoon'));
        if (outcome.status === 'failed') setMessage(t(outcome.messageKey));
        if (outcome.status === 'submitted') setNotice(t('payment.submitted'));
      }
      await refresh();
      return;
    }
    if (step.type !== 'request') return;

    try {
      const extra = action.id === 'submit' && submitBody ? await submitBody() : null;
      try {
        await sendCommerceRequest(step.path, extra ? { ...step.body, ...extra } : step.body);
      } catch (error) {
        // The business chat cannot take the card (closed): the order is still placed, without one.
        const code = error instanceof ApiError ? error.body.code : undefined;
        if (!extra || (code !== 'BUSINESS_CHAT_UNAVAILABLE' && code !== 'INVALID_CONVERSATION')) throw error;
        await sendCommerceRequest(step.path, step.body);
      }
    } catch (error) {
      if (!isStaleAnswer(error) && mounted.current) setMessage(t(errorKey(error)));
    }
    await refresh();
  };

  const line = { writingDirection: rtl ? 'rtl' : 'ltr', textAlign: 'auto' } as const;
  const plan = confirm ? confirmPlan(confirm.subject, confirm.kind) : null;
  const word = (key: string) => t(key as StringKey);

  return (
    <View style={[styles.column, { gap: spacing.xs }]}>
      <StructuredCard card={card} onAct={onAct} />
      {message ? (
        <Text accessibilityRole="alert" style={[theme.text.caption, line, { color: colors.dangerText, fontFamily: theme.typography.sans }]}>
          {message}
        </Text>
      ) : null}
      {notice ? (
        <Text accessibilityLiveRegion="polite" style={[theme.text.caption, line, { color: colors.textSecondary, fontFamily: theme.typography.sans }]}>
          {notice}
        </Text>
      ) : null}
      {/* The card sits in the left-to-right message list; the sheet takes the app's direction (web). */}
      <View {...({ dir: rtl ? 'rtl' : 'ltr' } as object)} style={styles.portal}>
        <OrderConfirmSheet
          visible={plan !== null}
          title={plan ? word(plan.titleKey) : ''}
          lines={(plan?.lines ?? []).map((item) =>
            item.choiceKey ? word(item.key).replace('{choice}', word(item.choiceKey)) : word(item.key),
          )}
          choices={(plan?.choices ?? []).map((item) => ({
            key: item.key,
            label: word(item.labelKey),
            variant: item.variant,
            onPress: () => answer(item.choice),
          }))}
          onClose={() => answer(null)}
        />
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  // The card's own width (StructuredCard is 260 wide).
  column: { width: 260, maxWidth: '100%' },
  portal: { position: 'absolute', width: 0, height: 0 },
});
