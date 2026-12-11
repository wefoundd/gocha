/**
 * 3-06 AI draft review: draft → form, form → the one approve call. Money
 * read in one currency must never be sent as another currency's amount, and
 * a surcharge the AI could not read must never silently become 0.
 */
import type { BusinessDraftResult, DraftItem } from '../src/business/aiDraftApi';
import {
  buildApplyPayload,
  changeCurrency,
  draftToForm,
  mapApplyErrors,
  textFieldTag,
  type FormContext,
  type ReviewForm,
} from '../src/business/aiDraftReview';
import { currencyDecimals } from '../src/business/catalogMoney';

const decimalsFor = (code: string) => currencyDecimals(code);

function item(overrides: Partial<DraftItem> = {}): DraftItem {
  return {
    key: 'i1',
    status: 'ai_draft',
    source: 'website',
    type: 'product',
    name: 'Margherita',
    description: 'Tomato, mozzarella, basil.',
    priceMinor: 950,
    currency: 'EUR',
    durationMinutes: null,
    options: [],
    catalogItemId: null,
    ...overrides,
  };
}

function draft(overrides: Partial<BusinessDraftResult> = {}): BusinessDraftResult {
  const field = <T>(value: T) => ({ value, status: 'ai_draft' as const, source: 'website' as const });
  return {
    version: 1,
    profile: {
      category: field('restaurant'),
      description: field('Family pizzeria since 1990.'),
      phone: field('+39 06 1234 5678'),
      email: null,
      address: field('Via Roma 1, Rome'),
      openingHours: field([{ day: 'mon' as const, opens: '12:00', closes: '23:00' }]),
    },
    currency: field('EUR'),
    items: [
      item(),
      item({
        key: 'i2',
        name: 'Calzone',
        priceMinor: 1100,
        options: [
          {
            name: 'Size',
            required: true,
            selection: 'single',
            values: [
              { name: 'Regular', priceDeltaMinor: 0 },
              { name: 'Large', priceDeltaMinor: 250 },
            ],
          },
        ],
      }),
      item({ key: 'i3', name: 'Truffle special', priceMinor: null, currency: null }),
      item({ key: 'i4', name: 'Cooking class', type: 'service', priceMinor: 4000, durationMinutes: null }),
    ],
    dropped: 2,
    ...overrides,
  };
}

const ctx: FormContext = { catalogCurrency: null, fallbackCurrency: 'USD', decimalsFor, profileEditable: true };

function ok(form: ReviewForm) {
  const result = buildApplyPayload(form, decimalsFor);
  if (!result.ok) throw new Error(`Expected a payload, got ${JSON.stringify(result.errors)}`);
  return result.payload;
}

describe('draftToForm', () => {
  it('marks found details as AI drafts, included, and leaves missing ones out', () => {
    const form = draftToForm(draft(), ctx);
    expect(form.text.category).toMatchObject({ found: true, include: true, value: 'restaurant' });
    expect(textFieldTag(form.text.category)).toBe('aiDraft');
    expect(form.text.email).toMatchObject({ found: false, include: false, value: '' });
    expect(textFieldTag(form.text.email)).toBe('notFound');
    expect(form.hours.include).toBe(true);
    expect(form.hours.rows).toHaveLength(1);
    expect(form.placeId).toBeNull();
    expect(form.currency).toBe('EUR');
    expect(form.items.map((entry) => entry.key)).toEqual(['i1', 'i2', 'i3', 'i4']);
    expect(form.items[0].draft.price).toBe('9.50');
    expect(form.items[2].draft.price).toBe('');
    expect(form.items[1].draft.options[0].values.map((value) => value.price)).toEqual(['', '2.50']);
  });

  it('includes no profile detail while the listing cannot be edited', () => {
    const form = draftToForm(draft(), { ...ctx, profileEditable: false });
    expect(form.text.category.include).toBe(false);
    expect(form.hours.include).toBe(false);
    const payload = buildApplyPayload(
      { ...form, items: form.items.filter((entry) => entry.key === 'i1') },
      decimalsFor,
    );
    expect(payload.ok && payload.payload.fields).toEqual([]);
  });

  it('never shows an amount read in another currency than the catalog uses', () => {
    const form = draftToForm(draft(), { ...ctx, catalogCurrency: 'USD' });
    expect(form.currency).toBe('USD');
    expect(form.currencyLocked).toBe(true);
    expect(form.items[0].draft.price).toBe('');
    expect(form.items[1].draft.options[0].values.map((value) => value.price)).toEqual(['', '']);
  });

  it('leaves out items already in the catalog', () => {
    const form = draftToForm(draft({ items: [item(), item({ key: 'i2', catalogItemId: 7, status: 'applied' })] }), ctx);
    expect(form.items.map((entry) => entry.key)).toEqual(['i1']);
  });
});

describe('buildApplyPayload', () => {
  it('sends only what is included, and edits only where the owner changed the draft', () => {
    const form = draftToForm(draft(), ctx);
    form.text.description.value = 'Our own words';
    form.text.phone.include = false;
    form.text.address.value = 'Via Roma 1, 00100 Roma RM, Italy';
    form.placeId = 'ChIJ123';
    form.items[2].include = false; // no price yet
    form.items[3].draft.durationMinutes = 90;

    const payload = ok(form);
    expect(payload.fields).toEqual(['category', 'description', 'address', 'openingHours']);
    expect(payload.googlePlaceId).toBe('ChIJ123');
    expect(payload.edits.fields).toEqual({
      description: 'Our own words',
      address: 'Via Roma 1, 00100 Roma RM, Italy',
    });
    expect(payload.items).toEqual(['i1', 'i2', 'i4']);
    // Unchanged items send no edits: the server takes the draft's values in its currency.
    expect(payload.edits.items).toEqual({ i4: { durationMinutes: 90 } });
  });

  it('turns typed prices into integer minor units and sends changed options whole', () => {
    const form = draftToForm(draft(), ctx);
    form.text.address.include = false;
    form.items[2].draft.price = '18';
    form.items[1].draft.options[0].values[1].price = '3,00';
    const payload = ok(form);
    expect(payload.edits.items.i3).toEqual({ priceMinor: 1800 });
    expect(payload.edits.items.i2).toEqual({
      options: [
        {
          name: 'Size',
          required: true,
          selection: 'single',
          values: [
            { name: 'Regular', priceDeltaMinor: 0 },
            { name: 'Large', priceDeltaMinor: 300 },
          ],
        },
      ],
    });
  });

  it('asks for the address suggestion, a price and unreadable surcharges instead of guessing', () => {
    const base = draft();
    base.items[1].options[0].values[1].priceDeltaMinor = null;
    const form = draftToForm(base, ctx);
    const result = buildApplyPayload(form, decimalsFor);
    expect(result.ok).toBe(false);
    if (result.ok) return;
    expect(result.errors.fields.address).toBe('aiSetup.error.pickAddress');
    expect(result.errors.items.i3?.price).toBe('catalog.error.priceEmpty');
    const surchargeKey = form.items[1].draft.options[0].values[1].key;
    expect(result.errors.items.i2?.[`choicePrice.${surchargeKey}`]).toBe('aiSetup.error.surcharge');
    // Typing 0 on purpose is fine.
    form.items[1].draft.options[0].values[1].price = '0';
    form.items[2].include = false;
    form.text.address.include = false;
    expect(buildApplyPayload(form, decimalsFor).ok).toBe(true);
  });

  it('re-sends every amount when the items are created in another currency than the draft read', () => {
    const form = changeCurrency(draftToForm(draft(), ctx), 'USD', decimalsFor);
    // The EUR amounts the owner had not touched are emptied, never relabelled as dollars.
    expect(form.items[0].draft.price).toBe('');
    form.text.address.include = false;
    form.items = form.items.filter((entry) => entry.key === 'i1' || entry.key === 'i2');
    form.items[0].draft.price = '10.50';
    form.items[1].draft.price = '12';
    form.items[1].draft.options[0].values[1].price = '2.75';
    const payload = ok(form);
    expect(payload.edits.items.i1).toEqual({ priceMinor: 1050, currency: 'USD' });
    expect(payload.edits.items.i2).toMatchObject({ priceMinor: 1200, currency: 'USD' });
    expect((payload.edits.items.i2.options as { values: { priceDeltaMinor: number }[] }[])[0].values[1].priceDeltaMinor).toBe(275);
  });

  it('keeps typed amounts when the currency changes, and refills draft ones when it changes back', () => {
    let form = draftToForm(draft(), ctx);
    form.items[2].draft.price = '20';
    form = changeCurrency(form, 'USD', decimalsFor);
    expect(form.items[2].draft.price).toBe('20');
    form = changeCurrency(form, 'EUR', decimalsFor);
    expect(form.items[0].draft.price).toBe('9.50');
  });

  it('checks opening hours and refuses an empty approval', () => {
    const form = draftToForm(draft(), ctx);
    form.hours.rows[0].closes = '11pm';
    const result = buildApplyPayload(form, decimalsFor);
    expect(!result.ok && result.errors.fields.openingHours).toBe('aiSetup.error.hours');

    const none = draftToForm(draft(), ctx);
    for (const key of ['category', 'description', 'phone', 'address'] as const) none.text[key].include = false;
    none.hours.include = false;
    none.items.forEach((entry) => (entry.include = false));
    const empty = buildApplyPayload(none, decimalsFor);
    expect(!empty.ok && empty.errors.general).toBe('aiSetup.error.nothingChosen');
  });

  it('sends the currency when the draft had none', () => {
    const form = draftToForm(draft({ currency: null }), ctx);
    form.text.address.include = false;
    form.items = [form.items[2]];
    form.items[0].draft.price = '5';
    const payload = ok(form);
    expect(form.currency).toBe('USD');
    expect(payload.edits.items.i3).toEqual({ priceMinor: 500, currency: 'USD' });
  });
});

describe('mapApplyErrors', () => {
  it('puts each server message on its detail or item', () => {
    const mapped = mapApplyErrors({
      'fields.email': ['Enter a valid email address.'],
      googlePlaceId: ['Select a suggested address from Google.'],
      'items.i3.priceMinor': ['The price field is required.'],
      'items.i3.options.0.values.1.priceDeltaMinor': ['The amount must be a whole number.'],
      'items.i4.catalog': ['Too many items.'],
      listing: ['This listing cannot be edited while it is under review.'],
      'fields.0': ['The selected fields.0 is invalid.'],
    });
    expect(mapped.fields).toEqual({
      email: 'Enter a valid email address.',
      address: 'Select a suggested address from Google.',
    });
    expect(mapped.items).toEqual({ i3: 'The price field is required.', i4: 'Too many items.' });
    expect(mapped.general).toEqual([
      'This listing cannot be edited while it is under review.',
      'The selected fields.0 is invalid.',
    ]);
  });
});
