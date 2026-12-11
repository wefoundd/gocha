/**
 * Catalog money on the client (3-09, docs/design/catalog.md).
 *
 * The API stores and sends prices as integer minor units (cents for USD, yen
 * for JPY). This file turns what the owner types into minor units and back
 * with string arithmetic only, so "0.29" is 29 cents, never 28.999…
 * The decimals per currency come from the server (`currencyDecimals`); the
 * table below is the fallback and must match `config/catalog.php`.
 */

export const CURRENCY_DECIMALS: Readonly<Record<string, number>> = {
  USD: 2, EUR: 2, GBP: 2, ILS: 2, CAD: 2, AUD: 2, NZD: 2, CHF: 2, SEK: 2, NOK: 2,
  DKK: 2, PLN: 2, CZK: 2, RON: 2, AED: 2, SAR: 2, QAR: 2, EGP: 2, MAD: 2, TRY: 2,
  RUB: 2, BRL: 2, MXN: 2, INR: 2, CNY: 2, HKD: 2, SGD: 2, ZAR: 2,
  JPY: 0, KRW: 0, CLP: 0, VND: 0, ISK: 0,
};

/** Largest price the server accepts, in minor units (config/catalog.php). */
export const MAX_PRICE_MINOR = 99_999_999;

export function currencyDecimals(currency: string, fromServer?: number | null): number {
  if (typeof fromServer === 'number' && Number.isInteger(fromServer) && fromServer >= 0) {
    return fromServer;
  }
  return CURRENCY_DECIMALS[currency.toUpperCase()] ?? 2;
}

export type PriceParseError = 'empty' | 'invalid' | 'tooManyDecimals' | 'tooLarge';
export type PriceParseResult = { ok: true; minor: number } | { ok: false; error: PriceParseError };

// Arabic-Indic (U+0660…) and Persian (U+06F0…) digits from RTL keyboards.
function asciiDigits(text: string): string {
  return text.replace(/[٠-٩۰-۹]/g, (ch) => {
    const code = ch.charCodeAt(0);
    return String(code >= 0x06f0 ? code - 0x06f0 : code - 0x0660);
  });
}

/**
 * "12.5" with 2 decimals → 1250; "1200" with 0 decimals → 1200.
 * One decimal separator, "." or "," (or the Arabic "٫"), is accepted. A
 * thousands separator is not: "1,250" in a 2-decimal currency is refused
 * rather than guessed. A 0-decimal currency takes whole numbers only.
 */
export function parsePriceInput(
  input: string,
  decimals: number,
  max: number = MAX_PRICE_MINOR,
): PriceParseResult {
  const text = asciiDigits(input).replace(/[\s  ]/g, '').replace('٫', '.');
  if (text === '') {
    return { ok: false, error: 'empty' };
  }
  const match = /^(\d*)(?:[.,](\d*))?$/.exec(text);
  if (!match || (match[1] === '' && (match[2] ?? '') === '')) {
    return { ok: false, error: 'invalid' };
  }
  const whole = match[1] || '0';
  const fraction = match[2] ?? '';
  const hasSeparator = match[2] !== undefined;
  // Strict on length, trailing zeros included: "1,250" must never become 1.25.
  if (hasSeparator && fraction.length > decimals) {
    return { ok: false, error: 'tooManyDecimals' };
  }
  const digits = (whole + fraction.slice(0, decimals).padEnd(decimals, '0')).replace(/^0+(?=\d)/, '');
  if (digits.length > 15) {
    return { ok: false, error: 'tooLarge' };
  }
  const minor = Number(digits);
  if (!Number.isSafeInteger(minor) || minor > max) {
    return { ok: false, error: 'tooLarge' };
  }
  return { ok: true, minor };
}

/** 1250 with 2 decimals → "12.50"; 1200 with 0 → "1200". For an input field. */
export function minorToInput(minor: number, decimals: number): string {
  const safe = Math.max(0, Math.trunc(minor));
  if (decimals <= 0) {
    return String(safe);
  }
  const digits = String(safe).padStart(decimals + 1, '0');
  return `${digits.slice(0, -decimals)}.${digits.slice(-decimals)}`;
}

/**
 * Display text, e.g. "$12.50", "¥1,200", "12,50 €" for the app language.
 * The division here only feeds the formatter; amounts are never computed
 * from it. Falls back to "USD 12.50" when Intl lacks the currency.
 */
export function formatMinor(minor: number, currency: string, decimals: number, locale?: string): string {
  const plain = minorToInput(minor, decimals);
  try {
    return new Intl.NumberFormat(locale, {
      style: 'currency',
      currency,
      minimumFractionDigits: decimals,
      maximumFractionDigits: decimals,
    }).format(Number(plain));
  } catch {
    return `${currency} ${plain}`;
  }
}

/** "+$1.00" for an option's price delta; empty for 0. */
export function formatDelta(minor: number, currency: string, decimals: number, locale?: string): string {
  return minor > 0 ? `+${formatMinor(minor, currency, decimals, locale)}` : '';
}
