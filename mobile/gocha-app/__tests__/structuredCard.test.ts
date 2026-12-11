import {
  actionRequest,
  cardMode,
  choiceRequest,
  requestKey,
  choiceShare,
  parseStructuredCard,
  resolveCardLabel,
  rowIcon,
  rowLine,
} from '../src/components/ui/structuredCardModel';
import { cardString } from '../src/i18n/cardStrings';
import { mapMessageRecord, previewForMessage, sameMessageList } from '../src/chat/messageMapping';
import type { ConversationMessageRecord } from '../src/api/client';

const offerCard = {
  version: 1,
  type: 'offer',
  media: { kind: 'image', url: 'https://app.gocha.ai/api/media/x?signature=1' },
  title: 'Free chair',
  body: 'Good condition',
  rows: [{ icon: 'location', labelKey: 'card.offer.pickup', label: 'Pickup', text: 'Woodmere' }],
  choices: [],
  choiceMode: 'single',
  primaryAction: { id: 'claim', choice: null, labelKey: 'card.action.claim', label: 'Claim', enabled: true, style: 'primary' },
  secondaryAction: null,
  statusBadge: null,
  footnote: null,
  compact: false,
};

function record(overrides: Partial<ConversationMessageRecord> = {}): ConversationMessageRecord {
  return {
    id: '7',
    type: 'offer',
    text: 'Free chair',
    sentAt: '2026-12-11T10:00:00Z',
    isOutgoing: false,
    post: {},
    card: offerCard,
    ...overrides,
  };
}

describe('parseStructuredCard', () => {
  it('reads a full server card', () => {
    const card = parseStructuredCard(offerCard);
    expect(card).not.toBeNull();
    expect(card?.title).toBe('Free chair');
    expect(card?.media?.url).toContain('signature');
    expect(card?.primaryAction).toEqual({
      id: 'claim',
      choice: null,
      labelKey: 'card.action.claim',
      label: 'Claim',
      enabled: true,
      style: 'primary',
    });
    expect(card?.rows[0]?.text).toBe('Woodmere');
  });

  it('returns null for missing or malformed cards instead of throwing', () => {
    expect(parseStructuredCard(undefined)).toBeNull();
    expect(parseStructuredCard(null)).toBeNull();
    expect(parseStructuredCard([])).toBeNull();
    expect(parseStructuredCard({ type: 'offer' })).toBeNull();
    expect(parseStructuredCard({ title: 'No type' })).toBeNull();
  });

  it('drops broken slots and fills safe defaults', () => {
    const card = parseStructuredCard({
      type: 'ride',
      title: 'To the airport',
      rows: [{ icon: 'route', text: 'JFK' }, 'junk', {}, {}, {}, {}],
      choices: [{ label: 'no id' }, { id: 'a', count: 'x' }],
      primaryAction: { label: 'No id' },
      secondaryAction: { id: 'leave', style: 'weird', enabled: false },
      statusBadge: { label: 'Full', tone: 'purple' },
      footnote: { labelKey: 'card.x', label: '2 seats', params: { count: 2, bad: {} } },
      media: { kind: 'video', url: 'x' },
    });
    expect(card?.version).toBe(1);
    expect(card?.rows).toHaveLength(4);
    expect(card?.choices).toEqual([
      { id: 'a', action: 'vote', labelKey: null, label: 'a', count: 0, selected: false, enabled: true },
    ]);
    expect(card?.primaryAction).toBeNull();
    expect(card?.secondaryAction?.style).toBe('primary');
    expect(card?.secondaryAction?.enabled).toBe(false);
    expect(card?.statusBadge?.tone).toBe('neutral');
    expect(card?.footnote?.params).toEqual({ count: 2 });
    expect(card?.media).toBeNull();
    expect(card?.compact).toBe(false);
  });
});

describe('cardMode', () => {
  it('draws known types fully, done states compact', () => {
    const card = parseStructuredCard(offerCard)!;
    expect(cardMode(card)).toBe('full');
    expect(cardMode({ ...card, compact: true })).toBe('compact');
  });

  it('falls back for an unknown type or a newer contract version', () => {
    const card = parseStructuredCard(offerCard)!;
    expect(cardMode({ ...card, type: 'quote' })).toBe('fallback');
    expect(cardMode({ ...card, version: 2 })).toBe('fallback');
    expect(cardMode({ ...card, type: 'quote', compact: true })).toBe('fallback');
    expect(cardMode({ ...card, type: 'quote' }, 1, ['offer', 'quote'])).toBe('full');
  });

  it('draws a ride (2-06) as a known type', () => {
    const card = parseStructuredCard(offerCard)!;
    expect(cardMode({ ...card, type: 'ride' })).toBe('full');
  });
});

describe('labels', () => {
  const lookup = (language: string) => (key: string) => cardString(language, key);

  it('uses the app translation when it knows the key, filling params', () => {
    expect(resolveCardLabel('card.offer.claimedBy', 'Claimed by Bob', { name: 'Bob' }, lookup('de'))).toBe(
      'Genommen von Bob',
    );
    expect(resolveCardLabel('card.poll.votes', '3 votes', { count: 3 }, lookup('en'))).toBe('3 votes');
  });

  it('falls back to the server English for unknown keys or no key', () => {
    expect(resolveCardLabel('card.ride.join', "I'm in", {}, lookup('fr'))).toBe("I'm in");
    expect(resolveCardLabel(null, 'Saturday', {}, lookup('fr'))).toBe('Saturday');
  });

  it('translates the ride seats line with its params', () => {
    expect(resolveCardLabel('card.ride.seatsLeft', '2 of 4 seats left', { count: 2, total: 4 }, lookup('de'))).toBe(
      '2 von 4 Plätzen frei',
    );
    expect(resolveCardLabel('card.ride.oneSeatLeft', '1 of 4 seats left', { count: 1, total: 4 }, lookup('en'))).toBe(
      '1 of 4 seats left',
    );
  });

  it('uses English for a language without card words', () => {
    expect(cardString('ja', 'card.action.claim')).toBe('Claim');
    expect(cardString('ja', 'card.nope')).toBeNull();
  });

  it('joins a row prefix and text', () => {
    expect(rowLine('Pickup', 'Woodmere')).toBe('Pickup · Woodmere');
    expect(rowLine('Pickup', '')).toBe('Pickup');
    expect(rowLine(null, 'Sat 4pm')).toBe('Sat 4pm');
  });

  it('maps row icons and defaults unknown ones', () => {
    expect(rowIcon('location')).toBe('location-outline');
    expect(rowIcon('rocket')).toBe('information-circle-outline');
  });

  it('scales choice bars to the leading count', () => {
    const choices = [
      { id: 'a', action: 'vote', labelKey: null, label: 'A', count: 4, selected: false, enabled: true },
      { id: 'b', action: 'vote', labelKey: null, label: 'B', count: 1, selected: false, enabled: true },
    ];
    expect(choiceShare(4, choices)).toBe(1);
    expect(choiceShare(1, choices)).toBe(0.25);
    expect(choiceShare(0, choices.map((choice) => ({ ...choice, count: 0 })))).toBe(0);
  });
});

describe('message mapping', () => {
  it('carries the card and keeps the old post fields', () => {
    const post = { offer: { title: 'Free chair' } as never };
    const message = mapMessageRecord(record({ post }));
    expect(message.type).toBe('offer');
    expect(message.post).toBe(post);
    expect(message.card?.primaryAction?.id).toBe('claim');
  });

  it('has no card when the server sent none (older server)', () => {
    const message = mapMessageRecord(record({ card: undefined }));
    expect(message.card).toBeUndefined();
    expect('card' in message).toBe(false);
  });

  it('keeps the card of a type this build does not know, mapped to text', () => {
    const message = mapMessageRecord(record({ type: 'quote', card: { ...offerCard, type: 'quote' } }));
    expect(message.type).toBe('text');
    expect(message.card?.type).toBe('quote');
  });

  it('maps order and reservation cards (3-11) with their list preview', () => {
    const order = mapMessageRecord(record({ type: 'order', text: '2 items · $22.00', card: { ...offerCard, type: 'order' } }));
    expect(order.type).toBe('order');
    expect(previewForMessage(order)).toBe('Order: 2 items · $22.00');
    const booking = mapMessageRecord(record({ type: 'reservation', text: 'Fri 7:30 PM', card: { ...offerCard, type: 'reservation' } }));
    expect(booking.type).toBe('reservation');
    expect(previewForMessage(booking)).toBe('Reservation: Fri 7:30 PM');
  });

  it('maps a ride (2-06) with its card and a list preview', () => {
    const message = mapMessageRecord(record({ type: 'ride', text: 'Woodmere → JFK', card: { ...offerCard, type: 'ride' } }));
    expect(message.type).toBe('ride');
    expect(message.card?.type).toBe('ride');
    expect(previewForMessage(message)).toBe('Ride: Woodmere → JFK');
  });

  it('sees a card-only change as a change', () => {
    const before = mapMessageRecord(record());
    const after = mapMessageRecord(record({ card: { ...offerCard, compact: true } }));
    expect(sameMessageList([before], [before])).toBe(true);
    expect(sameMessageList([before], [after])).toBe(false);
  });
});

describe('card taps (2-05)', () => {
  const pollCard = parseStructuredCard({
    ...offerCard,
    type: 'poll',
    primaryAction: null,
    secondaryAction: { id: 'close', choice: null, labelKey: 'card.action.closePoll', label: 'Close poll', enabled: true, style: 'secondary' },
    choices: [
      { id: 'o1', action: 'vote', labelKey: null, label: 'Sat', count: 2, selected: true, enabled: true },
      { id: 'o2', action: 'vote', labelKey: null, label: 'Sun', count: 0, selected: false, enabled: true },
    ],
  })!;

  it('sends a button id unchanged, with its choice only when it has one', () => {
    const card = parseStructuredCard(offerCard)!;
    expect(actionRequest(card.primaryAction!)).toEqual({ action: 'claim' });
    expect(actionRequest(pollCard.secondaryAction!)).toEqual({ action: 'close' });
    expect(actionRequest({ ...card.primaryAction!, id: 'vote', choice: 'going' })).toEqual({ action: 'vote', choice: 'going' });
  });

  it('asks for the opposite of what the choice showed, so a stale tap cannot flip it back', () => {
    expect(choiceRequest(pollCard.choices[0])).toEqual({ action: 'vote', choice: 'o1', selected: false });
    expect(choiceRequest(pollCard.choices[1])).toEqual({ action: 'vote', choice: 'o2', selected: true });
  });

  it('uses the action the server named for a choice', () => {
    const choice = { ...pollCard.choices[1], action: 'join' };
    expect(choiceRequest(choice).action).toBe('join');
  });

  it('keys the pending control by action and choice', () => {
    expect(requestKey({ action: 'claim' })).toBe('claim:');
    expect(requestKey(choiceRequest(pollCard.choices[0]))).toBe('vote:o1');
    expect(requestKey(choiceRequest(pollCard.choices[0]))).not.toBe(requestKey(choiceRequest(pollCard.choices[1])));
  });
});
