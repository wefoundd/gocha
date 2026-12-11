import { ApiError } from '../src/api/client';
import type { PublicCatalogItem } from '../src/business/catalogApi';
import {
  addToCart,
  cartTotalMinor,
  cartUnits,
  defaultOptions,
  itemUnits,
  MAX_QUANTITY,
  optionProblems,
  orderRequestLines,
  setLineQuantity,
  toggleOption,
  unitPriceMinor,
} from '../src/commerce/cart';
import { commerceStepFor, confirmKind, confirmPlan, isStaleAnswer, keepsPayment, parseCommerceSubject, type CommerceSubject } from '../src/commerce/commerceCard';
import { newIdempotencyKey } from '../src/commerce/idempotency';
import { paymentsEnabled } from '../src/commerce/payment';
import { localMoment, reservationStartsAt } from '../src/commerce/reservationTime';
import { localizeCardRows } from '../src/chat/cardLocale';
import { cardString } from '../src/i18n/cardStrings';
import { parseStructuredCard } from '../src/components/ui/structuredCardModel';

const pizza: PublicCatalogItem = {
  id: 1,
  type: 'product',
  name: 'Pizza',
  description: null,
  priceMinor: 1000,
  currency: 'USD',
  currencyDecimals: 2,
  photoUrl: null,
  durationMinutes: null,
  soldOut: false,
  options: [
    {
      id: 10,
      name: 'Size',
      required: true,
      selection: 'single',
      values: [
        { id: 11, name: 'Small', priceDeltaMinor: 0 },
        { id: 12, name: 'Large', priceDeltaMinor: 400 },
      ],
    },
    {
      id: 20,
      name: 'Extras',
      required: false,
      selection: 'multi',
      values: [
        { id: 21, name: 'Olives', priceDeltaMinor: 100 },
        { id: 22, name: 'Basil', priceDeltaMinor: 50 },
      ],
    },
  ],
};
const soda: PublicCatalogItem = { ...pizza, id: 2, name: 'Soda', priceMinor: 250, options: [] };

describe('cart', () => {
  it('prices an item with its chosen option deltas', () => {
    expect(unitPriceMinor(pizza, [12, 21, 22])).toBe(1550);
    // Values of another item are ignored.
    expect(unitPriceMinor(soda, [12])).toBe(250);
  });

  it('starts required single groups on their first value and flags bad choices', () => {
    expect(defaultOptions(pizza)).toEqual([11]);
    expect(optionProblems(pizza, [])).toEqual([{ groupId: 10, reason: 'required' }]);
    expect(optionProblems(pizza, [11, 12])).toEqual([{ groupId: 10, reason: 'single' }]);
    expect(optionProblems(pizza, [12, 21, 22])).toEqual([]);
  });

  it('toggles single choices by replacing and multi choices by adding or removing', () => {
    expect(toggleOption(pizza, [11], 12)).toEqual([12]);
    // A required single choice cannot be emptied.
    expect(toggleOption(pizza, [11], 11)).toEqual([11]);
    expect(toggleOption(pizza, [11], 21)).toEqual([11, 21]);
    expect(toggleOption(pizza, [11, 21], 21)).toEqual([11]);
  });

  it('merges the same choice into one line, keeps different choices apart and totals in minor units', () => {
    let lines = addToCart([], 1, [21, 12]);
    lines = addToCart(lines, 1, [12, 21], 2);
    lines = addToCart(lines, 1, [11]);
    lines = addToCart(lines, 2, [], 3);
    expect(lines).toHaveLength(3);
    expect(lines[0]).toMatchObject({ itemId: 1, quantity: 3, options: [12, 21] });
    expect(itemUnits(lines, 1)).toBe(4);
    expect(cartUnits(lines)).toBe(7);
    // 3 × 15.00 + 1 × 10.00 + 3 × 2.50
    expect(cartTotalMinor([pizza, soda], lines)).toBe(4500 + 1000 + 750);
    // An item that left the catalog counts as nothing.
    expect(cartTotalMinor([soda], lines)).toBe(750);
    expect(orderRequestLines(lines)[0]).toEqual({ itemId: 1, quantity: 3, options: [12, 21] });
  });

  it('caps quantities and removes a line at zero', () => {
    const lines = addToCart([], 2, [], 500);
    expect(lines[0].quantity).toBe(MAX_QUANTITY);
    expect(setLineQuantity(lines, lines[0].key, 0)).toEqual([]);
  });
});

const orderSubject = (over: Partial<CommerceSubject> = {}): CommerceSubject => ({
  kind: 'order',
  id: 7,
  businessId: 3,
  role: 'customer',
  status: 'awaiting_payment',
  totalMinor: 2200,
  currency: 'USD',
  currencyDecimals: 2,
  startsAt: null,
  paymentOrderId: 7,
  keepPaymentAllowed: false,
  paid: false,
  ...over,
});

describe('commerce card buttons', () => {
  it('reads only well-formed subjects', () => {
    expect(parseCommerceSubject({ kind: 'order', id: 7, role: 'owner', paid: true })).toMatchObject({ kind: 'order', id: 7, role: 'owner', paid: true });
    expect(parseCommerceSubject({ kind: 'offer', id: 7 })).toBeNull();
    expect(parseCommerceSubject({ kind: 'order', id: '7' })).toBeNull();
    expect(parseCommerceSubject(null)).toBeNull();
  });

  it('sends the customer buttons to the customer endpoints and Pay to the payment hook', () => {
    const subject = orderSubject();
    expect(commerceStepFor(subject, { id: 'pay', choice: null })).toEqual({ type: 'pay', orderId: 7 });
    expect(commerceStepFor(subject, { id: 'cancel', choice: null })).toEqual({ type: 'request', path: '/api/orders/7/cancel', body: {} });
    expect(commerceStepFor(subject, { id: 'submit', choice: null })).toEqual({ type: 'request', path: '/api/orders/7/submit', body: {} });
    expect(commerceStepFor(orderSubject({ kind: 'reservation' }), { id: 'cancel', choice: null })).toMatchObject({ path: '/api/reservations/7/cancel' });
    // The owner never pays, and a customer never moves the order.
    expect(commerceStepFor(orderSubject({ role: 'owner' }), { id: 'pay', choice: null })).toEqual({ type: 'none' });
    expect(commerceStepFor(subject, { id: 'transition', choice: 'received' })).toEqual({ type: 'none' });
  });

  it('sends owner steps to the business transition endpoint', () => {
    const owner = orderSubject({ role: 'owner', status: 'paid', paid: true });
    expect(commerceStepFor(owner, { id: 'transition', choice: 'received' })).toEqual({
      type: 'request',
      path: '/api/businesses/mine/3/orders/7/transition',
      body: { to: 'received' },
    });
    expect(commerceStepFor(orderSubject({ kind: 'reservation', role: 'owner' }), { id: 'transition', choice: 'confirmed' })).toMatchObject({
      path: '/api/businesses/mine/3/reservations/7/transition',
      body: { to: 'confirmed' },
    });
  });

  it('keeps the payment on an owner cancel only where the server allows it', () => {
    const cancel = { id: 'cancel', choice: null };
    // Unpaid: no refund flag at all.
    expect(commerceStepFor(orderSubject({ role: 'owner' }), cancel)).toMatchObject({ body: { to: 'cancelled' } });
    expect(commerceStepFor(orderSubject({ role: 'owner' }), cancel)).not.toHaveProperty('body.refund');
    // Paid, before ready: always refunds, whatever the choice.
    const paid = orderSubject({ role: 'owner', status: 'preparing', paid: true });
    expect(commerceStepFor(paid, cancel, { refund: false })).toMatchObject({ body: { to: 'cancelled', refund: true } });
    // Paid at ready / out for delivery: the owner may keep it.
    const ready = orderSubject({ role: 'owner', status: 'ready', paid: true, keepPaymentAllowed: true });
    expect(commerceStepFor(ready, cancel, { refund: false })).toMatchObject({ body: { refund: false } });
    expect(commerceStepFor(ready, cancel)).toMatchObject({ body: { refund: true } });
  });

  it('never keeps the payment outside a failed handover, even if the card says so', () => {
    const preparing = orderSubject({ role: 'owner', status: 'preparing', paid: true, keepPaymentAllowed: true });
    expect(keepsPayment(preparing)).toBe(false);
    expect(commerceStepFor(preparing, { id: 'cancel', choice: null }, { refund: false })).toMatchObject({ body: { refund: true } });
    expect(keepsPayment(orderSubject({ role: 'owner', status: 'out_for_delivery', paid: true, keepPaymentAllowed: true }))).toBe(true);
  });

  it('asks in the 3-12 words, with the keep-payment choice only where allowed', () => {
    const ready = confirmPlan(orderSubject({ role: 'owner', status: 'ready', paid: true, keepPaymentAllowed: true }), 'cancel');
    expect(ready.choices.map((c) => [c.labelKey, c.choice])).toEqual([
      ['orders.choice.refund', { refund: true }],
      ['orders.choice.notCollected', { refund: false }],
    ]);
    expect(ready.lines.map((l) => l.key)).toEqual(['orders.refundNote', 'orders.keepPaymentNote']);
    const unpaid = confirmPlan(orderSubject({ role: 'owner', status: 'awaiting_payment' }), 'cancel');
    expect(unpaid.choices).toEqual([{ key: 'unpaid', labelKey: 'orders.choice.unpaid', variant: 'destructive', choice: {} }]);
    expect(confirmPlan(orderSubject({ kind: 'reservation', role: 'owner', status: 'requested' }), 'decline').titleKey).toBe('orders.declineTitle');
    expect(confirmPlan(orderSubject(), 'cancel').titleKey).toBe('orders.customerCancelTitle');
  });

  it('asks before cancels and declines, and treats 409 moves as a refresh', () => {
    expect(confirmKind({ id: 'cancel', choice: null })).toBe('cancel');
    expect(confirmKind({ id: 'transition', choice: 'declined' })).toBe('decline');
    expect(confirmKind({ id: 'transition', choice: 'confirmed' })).toBeNull();
    expect(isStaleAnswer(new ApiError({ code: 'INVALID_TRANSITION', message: 'x' }, 409))).toBe(true);
    expect(isStaleAnswer(new ApiError({ code: 'ALREADY_IN_STATUS', message: 'x' }, 409))).toBe(true);
    expect(isStaleAnswer(new ApiError({ code: 'REFUND_REQUIRED', message: 'x' }, 422))).toBe(false);
  });

  it('reads the payments flag strictly', () => {
    expect(paymentsEnabled(null)).toBe(false);
    expect(paymentsEnabled({ payments: null })).toBe(false);
    expect(paymentsEnabled({ payments: { enabled: true } })).toBe(true);
  });
});

describe('order card model', () => {
  const raw = {
    version: 1,
    type: 'order',
    media: null,
    title: '2× Pizza',
    body: 'Large, Olives',
    rows: [{ icon: 'price', labelKey: 'card.order.total', label: 'Total', text: '$22.00' }],
    choices: [],
    choiceMode: 'single',
    primaryAction: { id: 'transition', choice: 'received', labelKey: 'card.order.accept', label: 'Accept order', enabled: true, style: 'primary' },
    secondaryAction: { id: 'cancel', choice: null, labelKey: 'card.order.decline', label: 'Decline order', enabled: true, style: 'secondary' },
    extraActions: [{ id: 'transition', choice: 'x', labelKey: null, label: 'X', enabled: true, style: 'secondary' }, 'bad'],
    statusBadge: { id: 'paid', labelKey: 'card.orderStatus.paid', label: 'Paid', tone: 'success' },
    footnote: { labelKey: 'card.order.number', label: 'Order #7', params: { number: 7 } },
    compact: false,
    subject: { kind: 'order', id: 7, role: 'owner', totalMinor: 220000, currency: 'EUR', currencyDecimals: 2 },
  };

  it('parses extra actions and the subject', () => {
    const card = parseStructuredCard(raw);
    expect(card?.extraActions).toHaveLength(1);
    expect(card?.subject).toMatchObject({ kind: 'order', id: 7 });
    expect(parseStructuredCard({ ...raw, extraActions: undefined, subject: undefined })).toMatchObject({ extraActions: [], subject: null });
  });

  it('formats the total from minor units in the viewer language', () => {
    const card = parseStructuredCard(raw)!;
    const localized = localizeCardRows(card, undefined, 'de');
    expect(localized.rows[0].text).toMatch(/2\.200,00\s?€/);
  });

  it('has card words for every order and reservation status', () => {
    for (const status of ['draft', 'awaiting_payment', 'paid', 'received', 'preparing', 'out_for_delivery', 'ready', 'delivered', 'completed', 'cancelled', 'expired', 'refunded']) {
      expect(cardString('ar', `card.orderStatus.${status}`)).not.toBeNull();
    }
    for (const status of ['requested', 'confirmed', 'declined', 'completed', 'no_show', 'cancelled']) {
      expect(cardString('he', `card.reservationStatus.${status}`)).not.toBeNull();
    }
    expect(cardString('fr', 'card.order.number')).toContain('{number}');
  });
});

describe('reservation time and keys', () => {
  it('refuses missing, impossible and past times and sends an offset otherwise', () => {
    const now = new Date(2027, 0, 5, 12, 0);
    expect(reservationStartsAt('', '19:30', now)).toEqual({ ok: false, error: 'missing' });
    expect(localMoment('2027-02-31', '10:00')).toBeNull();
    expect(reservationStartsAt('2027-01-05', '11:59', now)).toEqual({ ok: false, error: 'past' });
    const ok = reservationStartsAt('2027-01-05', '19:30', now);
    expect(ok.ok).toBe(true);
    if (ok.ok) {
      expect(ok.startsAt).toMatch(/^2027-01-05T19:30:00[+-]\d{2}:\d{2}$/);
      expect(new Date(ok.startsAt).getTime()).toBe(new Date(2027, 0, 5, 19, 30).getTime());
    }
  });

  it('makes idempotency keys the server accepts', () => {
    const key = newIdempotencyKey('ord');
    expect(key).toMatch(/^ord-[a-z0-9]+-[a-z0-9]{16}$/);
    expect(key.length).toBeGreaterThanOrEqual(8);
    expect(key.length).toBeLessThanOrEqual(64);
    expect(newIdempotencyKey('res')).not.toBe(newIdempotencyKey('res'));
  });
});
