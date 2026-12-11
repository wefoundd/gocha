import {
  currencyDecimals,
  formatMinor,
  minorToInput,
  parsePriceInput,
} from '../src/business/catalogMoney';
import { draftToInput, emptyDraft, emptyOption, type ItemDraft } from '../src/business/catalogDraft';

/** Catalog prices (3-09): typed text ↔ integer minor units, per currency decimals. */

describe('parsePriceInput, 2-decimal currency', () => {
  const ok = (text: string) => parsePriceInput(text, 2);

  it('converts to cents without float error', () => {
    expect(ok('12.50')).toEqual({ ok: true, minor: 1250 });
    expect(ok('12.5')).toEqual({ ok: true, minor: 1250 });
    expect(ok('12')).toEqual({ ok: true, minor: 1200 });
    expect(ok('0.29')).toEqual({ ok: true, minor: 29 });
    expect(ok('1.10')).toEqual({ ok: true, minor: 110 });
    expect(ok('4.35')).toEqual({ ok: true, minor: 435 });
    expect(ok('.99')).toEqual({ ok: true, minor: 99 });
    expect(ok('7.')).toEqual({ ok: true, minor: 700 });
    expect(ok('0')).toEqual({ ok: true, minor: 0 });
    expect(ok('0007.05')).toEqual({ ok: true, minor: 705 });
  });

  it('takes a comma decimal separator, spaces and Arabic-Indic digits', () => {
    expect(ok('12,5')).toEqual({ ok: true, minor: 1250 });
    expect(ok(' 3.20 ')).toEqual({ ok: true, minor: 320 });
    expect(ok('١٢٫٥٠')).toEqual({ ok: true, minor: 1250 });
    expect(ok('۹٫۹۹')).toEqual({ ok: true, minor: 999 });
  });

  it('refuses extra decimals instead of rounding, and a thousands separator', () => {
    expect(ok('12.505')).toEqual({ ok: false, error: 'tooManyDecimals' });
    expect(ok('1,250')).toEqual({ ok: false, error: 'tooManyDecimals' });
    expect(ok('12.500')).toEqual({ ok: false, error: 'tooManyDecimals' });
  });

  it('refuses junk, negatives and amounts over the cap', () => {
    expect(ok('')).toEqual({ ok: false, error: 'empty' });
    expect(ok('abc')).toEqual({ ok: false, error: 'invalid' });
    expect(ok('-1')).toEqual({ ok: false, error: 'invalid' });
    expect(ok('1.2.3')).toEqual({ ok: false, error: 'invalid' });
    expect(ok('1e3')).toEqual({ ok: false, error: 'invalid' });
    expect(ok('.')).toEqual({ ok: false, error: 'invalid' });
    expect(ok('999999.99')).toEqual({ ok: true, minor: 99_999_999 });
    expect(ok('1000000')).toEqual({ ok: false, error: 'tooLarge' });
    expect(ok('99999999999999999999')).toEqual({ ok: false, error: 'tooLarge' });
  });
});

describe('parsePriceInput, 0-decimal currency (JPY)', () => {
  const yen = (text: string) => parsePriceInput(text, 0);

  it('keeps whole amounts as they are', () => {
    expect(yen('1200')).toEqual({ ok: true, minor: 1200 });
    expect(yen('0')).toEqual({ ok: true, minor: 0 });
    expect(yen('1200.')).toEqual({ ok: true, minor: 1200 });
  });

  it('refuses fractions and a thousands separator', () => {
    expect(yen('1200.5')).toEqual({ ok: false, error: 'tooManyDecimals' });
    expect(yen('1,200')).toEqual({ ok: false, error: 'tooManyDecimals' });
    expect(yen('1200.00')).toEqual({ ok: false, error: 'tooManyDecimals' });
  });
});

describe('minorToInput and round trips', () => {
  it('writes minor units back as typed text', () => {
    expect(minorToInput(1250, 2)).toBe('12.50');
    expect(minorToInput(5, 2)).toBe('0.05');
    expect(minorToInput(0, 2)).toBe('0.00');
    expect(minorToInput(1200, 0)).toBe('1200');
  });

  it('round-trips every cent amount in a range', () => {
    for (let minor = 0; minor <= 2000; minor += 1) {
      expect(parsePriceInput(minorToInput(minor, 2), 2)).toEqual({ ok: true, minor });
    }
    expect(parsePriceInput(minorToInput(99_999_999, 2), 2)).toEqual({ ok: true, minor: 99_999_999 });
    expect(parsePriceInput(minorToInput(98_765, 0), 0)).toEqual({ ok: true, minor: 98_765 });
  });
});

describe('currencyDecimals and formatMinor', () => {
  it('prefers the server value and falls back to the table', () => {
    expect(currencyDecimals('JPY')).toBe(0);
    expect(currencyDecimals('usd')).toBe(2);
    expect(currencyDecimals('XXX')).toBe(2);
    expect(currencyDecimals('USD', 0)).toBe(0);
  });

  it('formats with the currency decimals', () => {
    expect(formatMinor(1250, 'USD', 2, 'en-US')).toBe('$12.50');
    expect(formatMinor(1200, 'JPY', 0, 'en-US')).toMatch(/^[¥￥]1,200$/);
    expect(formatMinor(5, 'EUR', 2, 'en-US')).toBe('€0.05');
  });
});

describe('draftToInput (item form → API input)', () => {

  it('sends every price, option deltas included, in minor units', () => {
    const draft: ItemDraft = { ...emptyDraft('JPY'), name: ' Ramen ', price: '980' };
    const option = emptyOption();
    option.name = 'Size';
    option.values = [
      { key: 'a', name: 'Regular', price: '' },
      { key: 'b', name: 'Large', price: '150' },
    ];
    draft.options = [option];
    const result = draftToInput(draft, 0);
    if (!result.ok) throw new Error('expected ok');
    expect(result.input).toMatchObject({
      name: 'Ramen',
      priceMinor: 980,
      currency: 'JPY',
      stock: null,
      durationMinutes: null,
      options: [{ name: 'Size', values: [{ priceDeltaMinor: 0 }, { priceDeltaMinor: 150 }] }],
    });
  });

  it('keeps stock only for products and duration only for services', () => {
    const product: ItemDraft = { ...emptyDraft('USD'), name: 'Mug', price: '9.99', trackStock: true, stock: '12' };
    expect(draftToInput(product, 2)).toMatchObject({ ok: true, input: { priceMinor: 999, stock: 12, durationMinutes: null } });

    const service: ItemDraft = { ...product, type: 'service', durationMinutes: 45 };
    expect(draftToInput(service, 2)).toMatchObject({ ok: true, input: { stock: null, durationMinutes: 45 } });
  });

  it('reports field errors instead of sending a bad price', () => {
    const draft: ItemDraft = { ...emptyDraft('JPY'), name: '', price: '12.5', trackStock: true, stock: '-1' };
    const result = draftToInput(draft, 0);
    if (result.ok) throw new Error('expected errors');
    expect(result.errors).toMatchObject({
      name: 'catalog.error.name',
      price: 'catalog.error.priceWhole',
      stock: 'catalog.error.stock',
    });
  });
});
