import {
  businessCancelChoices,
  businessMayKeepPayment,
  itemsSummary,
  mergePage,
  nextFulfilmentStep,
  orderInGroup,
  orderPrimaryStep,
  reservationButtons,
  reservationInGroup,
} from '../src/business/orderActions';
import type { OrderStatus, ReservationPayment, ReservationStatus } from '../src/business/orderApi';

/** The order screens' rules (3-12): next step, refund choices, reservation buttons. */

const ALL: OrderStatus[] = [
  'draft', 'awaiting_payment', 'paid', 'received', 'preparing', 'out_for_delivery',
  'ready', 'delivered', 'completed', 'cancelled', 'expired', 'refunded',
];

describe('nextFulfilmentStep', () => {
  it('walks the delivery and pickup flows', () => {
    const walk = (fulfilment: 'delivery' | 'pickup') => {
      const steps: OrderStatus[] = [];
      let status: OrderStatus | null = 'paid';
      while (status) {
        steps.push(status);
        status = nextFulfilmentStep(status, fulfilment);
      }
      return steps;
    };
    expect(walk('delivery')).toEqual(['paid', 'received', 'preparing', 'out_for_delivery', 'delivered']);
    expect(walk('pickup')).toEqual(['paid', 'received', 'preparing', 'ready', 'completed']);
  });

  it('offers nothing before payment or after the end', () => {
    for (const status of ['draft', 'awaiting_payment', 'delivered', 'completed', 'cancelled', 'expired', 'refunded'] as const) {
      expect(nextFulfilmentStep(status, 'delivery')).toBeNull();
      expect(nextFulfilmentStep(status, 'pickup')).toBeNull();
    }
  });
});

describe('orderPrimaryStep', () => {
  it('is the next step only when the server allows it', () => {
    expect(orderPrimaryStep({ status: 'preparing', fulfilment: { type: 'pickup' }, nextStatuses: ['ready', 'cancelled'] })).toBe('ready');
    expect(
      orderPrimaryStep({ status: 'preparing', fulfilment: { type: 'delivery' }, nextStatuses: ['out_for_delivery', 'cancelled'] }),
    ).toBe('out_for_delivery');
    // The customer's view of a paid order carries no business moves.
    expect(orderPrimaryStep({ status: 'paid', fulfilment: { type: 'pickup' }, nextStatuses: [] })).toBeNull();
    // Unpaid: the business may cancel, but there is no step to take.
    expect(orderPrimaryStep({ status: 'awaiting_payment', fulfilment: { type: 'pickup' }, nextStatuses: ['cancelled'] })).toBeNull();
  });
});

describe('businessCancelChoices (refund rule)', () => {
  const paid = '2026-12-11T10:00:00+00:00';

  it('keeps the payment only from ready or out_for_delivery', () => {
    expect(ALL.filter(businessMayKeepPayment)).toEqual(['out_for_delivery', 'ready']);
  });

  it('always refunds a paid order before the handover', () => {
    for (const status of ['paid', 'received', 'preparing'] as const) {
      expect(businessCancelChoices({ status, nextStatuses: ['cancelled'], paidAt: paid })).toEqual([
        { kind: 'refund', refund: true },
      ]);
    }
  });

  it('adds the failed-handover choice by fulfilment', () => {
    expect(businessCancelChoices({ status: 'ready', nextStatuses: ['completed', 'cancelled'], paidAt: paid })).toEqual([
      { kind: 'refund', refund: true },
      { kind: 'notCollected', refund: false },
    ]);
    expect(
      businessCancelChoices({ status: 'out_for_delivery', nextStatuses: ['delivered', 'cancelled'], paidAt: paid }),
    ).toEqual([
      { kind: 'refund', refund: true },
      { kind: 'deliveryFailed', refund: false },
    ]);
  });

  it('sends no refund flag on an unpaid order and offers nothing when cancel is not allowed', () => {
    expect(businessCancelChoices({ status: 'awaiting_payment', nextStatuses: ['cancelled'], paidAt: null })).toEqual([
      { kind: 'unpaid', refund: undefined },
    ]);
    expect(businessCancelChoices({ status: 'completed', nextStatuses: [], paidAt: paid })).toEqual([]);
  });
});

describe('reservationButtons', () => {
  const unpaid: ReservationPayment = {
    orderId: 9, status: 'awaiting_payment', totalMinor: 3000, expiresAt: null, paidAt: null,
    refundRequested: false, refundedAt: null,
  };
  const r = (status: ReservationStatus, nextStatuses: ReservationStatus[], payment: ReservationPayment | null = null) =>
    reservationButtons({ status, nextStatuses, payment });

  it('confirms or declines a request', () => {
    expect(r('requested', ['confirmed', 'declined'])).toEqual({
      primary: 'confirmed', secondary: 'declined', waitingForPayment: false, canCancel: false,
    });
  });

  it('does not offer Confirm while a paid booking waits for its payment', () => {
    expect(r('requested', ['confirmed', 'declined'], unpaid)).toMatchObject({
      primary: null, secondary: 'declined', waitingForPayment: true,
    });
    expect(r('requested', ['confirmed', 'declined'], { ...unpaid, status: 'paid', paidAt: '2026-12-11T10:00:00Z' }))
      .toMatchObject({ primary: 'confirmed', waitingForPayment: false });
  });

  it('completes or marks a no-show only when the server allows it (after the start)', () => {
    expect(r('confirmed', ['cancelled'])).toEqual({
      primary: null, secondary: null, waitingForPayment: false, canCancel: true,
    });
    expect(r('confirmed', ['completed', 'no_show', 'cancelled'])).toEqual({
      primary: 'completed', secondary: 'no_show', waitingForPayment: false, canCancel: true,
    });
    expect(r('declined', [])).toEqual({ primary: null, secondary: null, waitingForPayment: false, canCancel: false });
  });
});

describe('list helpers', () => {
  it('groups match the server filters', () => {
    expect(ALL.filter((s) => orderInGroup(s, 'active'))).toEqual(['paid', 'received', 'preparing', 'out_for_delivery', 'ready']);
    expect(ALL.filter((s) => orderInGroup(s, 'cancelled'))).toEqual(['cancelled', 'expired', 'refunded']);
    expect(reservationInGroup('no_show', 'done')).toBe(true);
    expect(reservationInGroup('declined', 'active')).toBe(false);
  });

  it('summarises lines and pages without duplicates', () => {
    expect(itemsSummary([{ name: 'Margherita', quantity: 2 }, { name: 'Cola', quantity: 1 }, { name: 'Salad', quantity: 1 }]))
      .toEqual({ text: '2× Margherita, 1× Cola', more: 1 });
    expect(mergePage([{ id: 5 }, { id: 4 }], [{ id: 4 }, { id: 3 }])).toEqual([{ id: 5 }, { id: 4 }, { id: 3 }]);
  });
});
