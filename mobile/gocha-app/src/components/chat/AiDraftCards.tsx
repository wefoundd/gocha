import { useCallback, useEffect, useRef, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';

import { ApiError } from '../../api/client';
import { formatBookingTime } from '../../business/orderFormat';
import { reservationProposalCard, type AiDraft, type ReservationProposal } from '../../chat/aiOrdering';
import { useChat } from '../../chat/ChatContext';
import { fetchOrderCard } from '../../commerce/commerceApi';
import { parseCommerceSubject } from '../../commerce/commerceCard';
import { isoWithOffset, localMoment } from '../../commerce/reservationTime';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { CommerceCard } from '../commerce/CommerceCard';
import { ReservationSheet } from '../commerce/ReservationSheet';
import { StructuredCard } from '../ui';
import { parseStructuredCard, type StructuredCardData } from '../ui/structuredCardModel';

/** The small line above a draft: what it is and that nothing was sent. */
function DraftLabel({ label, hint }: { label: string; hint?: string }) {
  const { theme } = useGochaTheme();
  const { rtl } = useLanguage();
  const line = { fontFamily: theme.typography.sans, writingDirection: rtl ? 'rtl' : 'ltr', textAlign: 'auto' } as const;
  return (
    <View style={{ gap: theme.spacing.xs / 2 }}>
      <Text accessibilityRole="header" style={[theme.text.label, line, { color: theme.colors.text }]}>
        {label}
      </Text>
      {hint ? <Text style={[theme.text.caption, line, { color: theme.colors.textSecondary }]}>{hint}</Text> : null}
    </View>
  );
}

/**
 * An order Gocha AI drafted (4-09). It is a real order in `draft`: the card is
 * the Phase 3 customer card, read again from the order route so it is never
 * stale, and its buttons are the normal ones (Place order, Cancel order, then
 * Pay). "Place order" names the person's chat with the business, so the card
 * also goes there and the business hears of it like any order.
 */
function OrderDraft({ chatId, orderId, stored }: { chatId: string; orderId: number; stored: StructuredCardData }) {
  const { theme } = useGochaTheme();
  const { t, rtl } = useLanguage();
  const { startBusinessChat } = useChat();
  const [card, setCard] = useState<StructuredCardData>(stored);
  const [gone, setGone] = useState(false);
  const mounted = useRef(true);
  useEffect(() => () => {
    mounted.current = false;
  }, []);

  const refresh = useCallback(async () => {
    try {
      const fresh = parseStructuredCard(await fetchOrderCard(orderId));
      if (mounted.current && fresh) setCard(fresh);
    } catch (error) {
      // Not this account's order (another account on this device) or deleted.
      if (mounted.current && error instanceof ApiError && (error.status === 403 || error.status === 404)) setGone(true);
    }
  }, [orderId]);

  useEffect(() => {
    void refresh();
  }, [refresh]);

  const subject = parseCommerceSubject(card.subject);
  const isDraft = subject?.status === 'draft';
  const businessId = subject?.businessId ?? null;

  if (gone) {
    return (
      <Text
        style={[
          theme.text.caption,
          { color: theme.colors.textSecondary, fontFamily: theme.typography.sans, writingDirection: rtl ? 'rtl' : 'ltr', textAlign: 'auto' },
        ]}>
        {t('aiOrdering.gone')}
      </Text>
    );
  }

  return (
    <View style={{ gap: theme.spacing.xs }}>
      {isDraft ? <DraftLabel label={t('aiOrdering.label')} hint={t('aiOrdering.hint')} /> : null}
      <CommerceCard
        chatId={chatId}
        card={card}
        onRefresh={refresh}
        submitBody={async () => {
          if (businessId === null) return {};
          try {
            return { conversationId: Number(await startBusinessChat(businessId)) };
          } catch {
            // No chat with this business (closed, or the new-chat limit): the order is still placed.
            return {};
          }
        }}
      />
    </View>
  );
}

/**
 * A reservation Gocha AI proposed (4-09). Nothing is stored: "Review booking"
 * opens the normal reservation sheet filled in, and the person sends the
 * normal request, which lands as a card in their chat with the business.
 */
function ReservationDraft({ proposal, onOpenChat }: { proposal: ReservationProposal; onOpenChat: (chatId: string) => void }) {
  const { theme } = useGochaTheme();
  const { t, language, rtl } = useLanguage();
  const { startBusinessChat } = useChat();
  const [open, setOpen] = useState(false);
  const [requested, setRequested] = useState(false);

  const moment = localMoment(proposal.date, proposal.time);
  const when = moment ? formatBookingTime(isoWithOffset(moment), language) : `${proposal.date} ${proposal.time}`;
  const card = reservationProposalCard(
    proposal,
    {
      draft: t('aiOrdering.draft'),
      review: t('aiOrdering.review'),
      when: t('aiOrdering.when'),
      party: t('aiOrdering.party'),
      price: t('aiOrdering.price'),
      notSent: t('aiOrdering.notSent'),
      requested: t('aiOrdering.requested'),
    },
    when,
    requested,
  );

  return (
    <View style={{ gap: theme.spacing.xs }}>
      {requested ? null : <DraftLabel label={t('aiOrdering.labelBooking')} hint={t('aiOrdering.hint')} />}
      <View style={styles.column}>
        <StructuredCard
          card={card}
          onAct={async (request) => {
            if (request.action === 'review') setOpen(true);
          }}
        />
      </View>
      {/* The card sits in the left-to-right message list; the sheet takes the app's direction (web). */}
      <View {...({ dir: rtl ? 'rtl' : 'ltr' } as object)} style={styles.portal}>
        <ReservationSheet
          visible={open}
          onClose={() => setOpen(false)}
          businessId={proposal.businessId}
          businessName={proposal.businessName}
          resolveConversation={async () => Number(await startBusinessChat(proposal.businessId))}
          onPlaced={(conversationId) => {
            setOpen(false);
            setRequested(true);
            onOpenChat(String(conversationId));
          }}
          initial={{
            itemId: proposal.itemId,
            date: proposal.date,
            time: proposal.time,
            party: proposal.partySize,
            note: proposal.note ?? '',
          }}
        />
      </View>
    </View>
  );
}

/** The drafts under a Gocha AI answer (4-09). Same on web and native. */
export function AiDraftCards({
  chatId,
  drafts,
  onOpenChat,
}: {
  chatId: string;
  drafts: AiDraft[];
  onOpenChat: (chatId: string) => void;
}) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  if (drafts.length === 0) {
    return null;
  }

  return (
    <View
      accessibilityLabel={t('aiOrdering.cards')}
      style={[styles.cards, { gap: theme.spacing.sm, marginTop: theme.spacing.xs, marginBottom: theme.spacing.sm }]}>
      {drafts.map((draft, index) =>
        draft.kind === 'order' ? (
          <OrderDraft key={`order-${draft.id}`} chatId={chatId} orderId={draft.id} stored={draft.card} />
        ) : (
          <ReservationDraft key={`reservation-${index}`} proposal={draft.proposal} onOpenChat={onOpenChat} />
        ),
      )}
    </View>
  );
}

const styles = StyleSheet.create({
  cards: { alignSelf: 'flex-start', maxWidth: '88%', width: 260 },
  // The card's own width (StructuredCard is 260 wide).
  column: { width: 260, maxWidth: '100%' },
  portal: { position: 'absolute', width: 0, height: 0 },
});
