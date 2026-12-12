/**
 * AI ordering (4-09): the drafts a Gocha AI answer carries. The server makes
 * them (docs/design/ai-pipeline.md section 17); this file only reads its
 * answer defensively and shapes the reservation proposal as a card.
 *
 * - An order draft is a real order in `draft` (orders.md section 3): the card
 *   is the Phase 3 customer card, and "Place order" / "Cancel order" / "Pay"
 *   go to the normal order routes. Nothing reaches the business before the
 *   person taps "Place order".
 * - A reservation draft is a proposal only: nothing is stored. "Review" opens
 *   the normal reservation sheet filled in with it; the person sends the
 *   request.
 *
 * Same on web and native.
 */
import { formatMinor } from '../business/catalogMoney';
import { parseStructuredCard, type StructuredCardData } from '../components/ui/structuredCardModel';

export type ReservationProposal = {
  businessId: number;
  businessName: string;
  itemId: number;
  serviceName: string;
  durationMinutes: number;
  priceMinor: number;
  currency: string;
  currencyDecimals: number;
  /** Local date `YYYY-MM-DD` and time `HH:mm`, as the person said them. */
  date: string;
  time: string;
  partySize: number;
  note: string | null;
};

export type AiDraft =
  | { kind: 'order'; id: number; card: StructuredCardData }
  | { kind: 'reservation'; proposal: ReservationProposal };

/** Most drafts one answer shows (the server makes one per turn). */
export const MAX_AI_DRAFTS = 2;

type Raw = Record<string, unknown>;

function isObject(value: unknown): value is Raw {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function positiveInt(value: unknown): number | null {
  return typeof value === 'number' && Number.isInteger(value) && value > 0 ? value : null;
}

function text(value: unknown, max: number): string | null {
  return typeof value === 'string' && value.trim() !== '' ? value.trim().slice(0, max) : null;
}

function proposal(raw: unknown): ReservationProposal | null {
  if (!isObject(raw)) return null;
  const businessId = positiveInt(raw.businessId);
  const itemId = positiveInt(raw.itemId);
  const partySize = positiveInt(raw.partySize);
  const serviceName = text(raw.serviceName, 200);
  const date = typeof raw.date === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(raw.date) ? raw.date : null;
  const time = typeof raw.time === 'string' && /^([01]\d|2[0-3]):[0-5]\d$/.test(raw.time) ? raw.time : null;
  if (!businessId || !itemId || !partySize || !serviceName || !date || !time) return null;
  const priceMinor = typeof raw.priceMinor === 'number' && Number.isInteger(raw.priceMinor) && raw.priceMinor >= 0 ? raw.priceMinor : 0;
  const decimals = typeof raw.currencyDecimals === 'number' && Number.isInteger(raw.currencyDecimals) ? raw.currencyDecimals : 2;
  return {
    businessId,
    businessName: text(raw.businessName, 200) ?? '',
    itemId,
    serviceName,
    durationMinutes: positiveInt(raw.durationMinutes) ?? 0,
    priceMinor,
    currency: text(raw.currency, 3) ?? 'USD',
    currencyDecimals: Math.min(4, Math.max(0, decimals)),
    date,
    time,
    partySize: Math.min(50, partySize),
    note: text(raw.note, 500),
  };
}

/** The drafts of a response, keeping only well-formed ones. Anything else is dropped, never shown half-filled. */
export function normalizeAiDrafts(value: unknown, max: number = MAX_AI_DRAFTS): AiDraft[] {
  if (!Array.isArray(value)) return [];
  const out: AiDraft[] = [];
  const seenOrders = new Set<number>();
  for (const raw of value) {
    if (out.length >= max) break;
    if (!isObject(raw)) continue;
    if (raw.kind === 'order') {
      const id = positiveInt(raw.id);
      const card = parseStructuredCard(raw.card);
      // The card must be this order's own customer card.
      const subject = card && isObject(card.subject) ? card.subject : null;
      if (!id || !card || card.type !== 'order' || !subject || subject.id !== id || seenOrders.has(id)) continue;
      seenOrders.add(id);
      out.push({ kind: 'order', id, card });
    } else if (raw.kind === 'reservation') {
      const parsed = proposal(raw.proposal);
      if (parsed) out.push({ kind: 'reservation', proposal: parsed });
    }
  }
  return out;
}

export type ProposalWords = {
  draft: string;
  review: string;
  when: string;
  party: string;
  price: string;
  notSent: string;
  requested: string;
};

/**
 * A reservation proposal as a card, drawn by the shared StructuredCard. The
 * words are the app's own (already translated); the service, the business and
 * the note are shown as they are. Once the person sent the request the card
 * is the compact done state with no button.
 */
export function reservationProposalCard(
  draft: ReservationProposal,
  words: ProposalWords,
  when: string,
  requested = false,
): StructuredCardData {
  const rows = [
    { icon: 'time', labelKey: null, label: words.when, text: when },
    { icon: 'people', labelKey: null, label: words.party, text: String(draft.partySize) },
  ];
  if (draft.priceMinor > 0) {
    rows.push({ icon: 'price', labelKey: null, label: words.price, text: formatMinor(draft.priceMinor, draft.currency, draft.currencyDecimals) });
  }
  return {
    version: 1,
    type: 'reservation',
    media: null,
    title: draft.businessName ? `${draft.serviceName} · ${draft.businessName}` : draft.serviceName,
    body: draft.note,
    rows,
    choices: [],
    choiceMode: 'single',
    primaryAction: requested
      ? null
      : { id: 'review', choice: null, labelKey: null, label: words.review, enabled: true, style: 'primary' },
    secondaryAction: null,
    statusBadge: requested
      ? { key: 'requested', labelKey: null, label: words.requested, tone: 'info' }
      : { key: 'draft', labelKey: null, label: words.draft, tone: 'neutral' },
    footnote: requested ? null : { labelKey: null, label: words.notSent, params: {} },
    compact: false,
    extraActions: [],
    subject: null,
  };
}
