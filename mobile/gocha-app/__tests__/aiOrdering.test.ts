import { normalizeAiDrafts, reservationProposalCard, type ReservationProposal } from '../src/chat/aiOrdering';

const card = (id: number, type = 'order') => ({
  version: 1,
  type,
  media: null,
  title: '2× Margherita',
  body: null,
  rows: [],
  choices: [],
  choiceMode: 'single',
  primaryAction: { id: 'submit', choice: null, labelKey: 'card.order.placeOrder', label: 'Place order', enabled: true, style: 'primary' },
  secondaryAction: null,
  statusBadge: { key: 'draft', labelKey: 'card.orderStatus.draft', label: 'Draft', tone: 'neutral' },
  footnote: null,
  compact: false,
  extraActions: [],
  subject: { kind: 'order', id, businessId: 7, role: 'customer', status: 'draft', totalMinor: 2500, currency: 'USD', currencyDecimals: 2 },
});

const proposal = {
  businessId: 7,
  businessName: 'Luigi Pizza',
  itemId: 12,
  serviceName: 'Cooking class',
  durationMinutes: 90,
  priceMinor: 3000,
  currency: 'USD',
  currencyDecimals: 2,
  date: '2027-01-05',
  time: '19:30',
  partySize: 4,
  note: 'Window table',
};

const words = { draft: 'Draft', review: 'Review booking', when: 'When', party: 'People', price: 'Price', notSent: 'Not sent', requested: 'Request sent' };

describe('normalizeAiDrafts', () => {
  it('keeps well-formed order and reservation drafts', () => {
    const drafts = normalizeAiDrafts([{ kind: 'order', id: 5, card: card(5) }, { kind: 'reservation', proposal }]);
    expect(drafts.map((draft) => draft.kind)).toEqual(['order', 'reservation']);
    expect(drafts[0]).toMatchObject({ id: 5 });
    expect(drafts[1]).toMatchObject({ proposal: { itemId: 12, date: '2027-01-05', time: '19:30', partySize: 4 } });
  });

  it('drops anything half-formed instead of showing it', () => {
    expect(normalizeAiDrafts(null)).toEqual([]);
    expect(normalizeAiDrafts('drafts')).toEqual([]);
    expect(
      normalizeAiDrafts([
        null,
        { kind: 'order', id: 5 },
        // A card that is about another order, or not an order card.
        { kind: 'order', id: 5, card: card(6) },
        { kind: 'order', id: 5, card: card(5, 'poll') },
        { kind: 'order', id: -1, card: card(-1) },
        { kind: 'reservation', proposal: { ...proposal, date: 'tomorrow' } },
        { kind: 'reservation', proposal: { ...proposal, time: '25:00' } },
        { kind: 'reservation', proposal: { ...proposal, itemId: 0 } },
        { kind: 'payment', id: 1 },
      ]),
    ).toEqual([]);
  });

  it('shows one order once and caps the list', () => {
    const drafts = normalizeAiDrafts([
      { kind: 'order', id: 5, card: card(5) },
      { kind: 'order', id: 5, card: card(5) },
      { kind: 'order', id: 6, card: card(6) },
      { kind: 'order', id: 7, card: card(7) },
    ]);
    expect(drafts.map((draft) => (draft.kind === 'order' ? draft.id : 0))).toEqual([5, 6]);
  });
});

describe('reservationProposalCard', () => {
  it('is a draft with one review button until the request is sent', () => {
    const draft = reservationProposalCard(proposal as ReservationProposal, words, 'Tue 5 Jan, 7:30 PM');
    expect(draft.title).toBe('Cooking class · Luigi Pizza');
    expect(draft.primaryAction).toMatchObject({ id: 'review', enabled: true });
    expect(draft.secondaryAction).toBeNull();
    expect(draft.statusBadge?.key).toBe('draft');
    expect(draft.rows.map((row) => row.text)).toEqual(['Tue 5 Jan, 7:30 PM', '4', expect.stringContaining('30')]);

    const sent = reservationProposalCard(proposal as ReservationProposal, words, 'Tue 5 Jan, 7:30 PM', true);
    expect(sent.primaryAction).toBeNull();
    expect(sent.statusBadge?.key).toBe('requested');
  });

  it('leaves the price row out for a free service', () => {
    const free = reservationProposalCard({ ...proposal, priceMinor: 0 } as ReservationProposal, words, 'soon');
    expect(free.rows).toHaveLength(2);
  });
});
