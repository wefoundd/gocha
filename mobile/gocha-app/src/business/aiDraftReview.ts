/**
 * The AI draft review form (3-06), pure logic: a finished draft becomes an
 * editable form (every value marked as an AI draft, each with an include
 * switch), and the form becomes the one approve call. The server checks
 * everything again (BusinessDraftApplier); this only builds the call.
 *
 * Money rule (docs/design/business-extraction.md): an amount read in one
 * currency is never shown or sent as another currency's amount. A price the
 * AI read in a currency other than the one the items will be created in is
 * left empty for the owner to type, never converted.
 */
import type { StringKey } from '../i18n/strings';
import type {
  ApplyPayload,
  BusinessDraftResult,
  DraftItem,
  DraftOptionGroup,
  DraftSource,
  OpeningHour,
  Weekday,
} from './aiDraftApi';
import { WEEKDAYS } from './aiDraftApi';
import type { CatalogItemInput } from './catalogApi';
import { DEFAULT_DURATION, draftKey, draftToInput, type DraftErrors, type ItemDraft } from './catalogDraft';
import { minorToInput } from './catalogMoney';

export const PROFILE_FIELDS = ['category', 'description', 'phone', 'email', 'address', 'openingHours'] as const;
export type ProfileFieldKey = (typeof PROFILE_FIELDS)[number];
export type TextFieldKey = Exclude<ProfileFieldKey, 'openingHours'>;
export const TEXT_FIELDS: readonly TextFieldKey[] = ['category', 'description', 'phone', 'email', 'address'];

export type TextFieldState = {
  /** The draft had a value for this detail. */
  found: boolean;
  include: boolean;
  value: string;
  /** The draft's value ('' when not found), to tell an edit from the draft. */
  original: string;
  source: DraftSource | null;
};

export type HoursRow = { key: string; day: Weekday; opens: string; closes: string };

export type HoursFieldState = {
  found: boolean;
  include: boolean;
  rows: HoursRow[];
  original: OpeningHour[];
  source: DraftSource | null;
};

export type ReviewItem = {
  key: string;
  include: boolean;
  source: DraftSource;
  draft: ItemDraft;
  original: DraftItem;
  /** Choice key → the surcharge the draft had for it (null: unreadable). Choices the owner adds are absent. */
  choiceOrigin: Record<string, number | null>;
};

export type ReviewForm = {
  text: Record<TextFieldKey, TextFieldState>;
  hours: HoursFieldState;
  /** The Google suggestion the owner picked for the address (apply needs it). */
  placeId: string | null;
  /** Every item is created in this one currency (one currency per business). */
  currency: string;
  /** The draft's currency: what the server uses when no currency edit is sent. */
  draftCurrency: string | null;
  /** The catalog already has items, so its currency cannot change. */
  currencyLocked: boolean;
  /** Profile details can be written (not while the listing is under review or live). */
  profileEditable: boolean;
  items: ReviewItem[];
};

export type FormContext = {
  /** The owner's catalog currency, null when the catalog is empty. */
  catalogCurrency: string | null;
  /** When neither the catalog nor the draft has one. */
  fallbackCurrency: string;
  decimalsFor: (currency: string) => number;
  profileEditable: boolean;
};

function hoursRows(hours: OpeningHour[]): HoursRow[] {
  return hours.map((entry) => ({ key: draftKey(), day: entry.day, opens: entry.opens, closes: entry.closes }));
}

/** The text a draft amount shows in `currency`: empty unless it was read in exactly that currency. */
export function draftAmountText(
  minor: number | null,
  readIn: string | null,
  currency: string,
  decimals: number,
): string {
  if (minor === null || readIn === null || readIn !== currency) {
    return '';
  }
  return minorToInput(minor, decimals);
}

function deltaText(minor: number | null, readIn: string | null, currency: string, decimals: number): string {
  // A zero surcharge is zero in any currency; the form shows it empty.
  if (minor === 0) return '';
  return draftAmountText(minor, readIn, currency, decimals);
}

function itemForm(item: DraftItem, currency: string, decimals: number): ReviewItem {
  const choiceOrigin: Record<string, number | null> = {};
  const draft: ItemDraft = {
    type: item.type,
    name: item.name,
    description: item.description ?? '',
    price: draftAmountText(item.priceMinor, item.currency, currency, decimals),
    currency,
    available: true,
    trackStock: false,
    stock: '',
    durationMinutes: item.durationMinutes ?? DEFAULT_DURATION,
    options: item.options.map((group) => ({
      key: draftKey(),
      name: group.name,
      required: group.required,
      selection: group.selection,
      values: group.values.map((value) => {
        const key = draftKey();
        choiceOrigin[key] = value.priceDeltaMinor;
        return { key, name: value.name, price: deltaText(value.priceDeltaMinor, item.currency, currency, decimals) };
      }),
    })),
  };
  return { key: item.key, include: true, source: item.source, draft, original: item, choiceOrigin };
}

/** A finished draft → the review form. Items already added to the catalog are left out. */
export function draftToForm(result: BusinessDraftResult, ctx: FormContext): ReviewForm {
  const draftCurrency = result.currency?.value ?? null;
  const currency = ctx.catalogCurrency ?? draftCurrency ?? ctx.fallbackCurrency;
  const decimals = ctx.decimalsFor(currency);

  const text = {} as Record<TextFieldKey, TextFieldState>;
  for (const key of TEXT_FIELDS) {
    const field = result.profile?.[key] ?? null;
    const value = field && typeof field.value === 'string' ? field.value : '';
    const found = value !== '' && field?.status !== 'applied';
    text[key] = {
      found,
      include: found && ctx.profileEditable,
      value: found ? value : '',
      original: found ? value : '',
      source: found ? field!.source : null,
    };
  }

  const hoursField = result.profile?.openingHours ?? null;
  const hours = hoursField && Array.isArray(hoursField.value) && hoursField.status !== 'applied' ? hoursField.value : [];
  const hoursFound = hours.length > 0;

  return {
    text,
    hours: {
      found: hoursFound,
      include: hoursFound && ctx.profileEditable,
      rows: hoursRows(hours),
      original: hours,
      source: hoursFound ? hoursField!.source : null,
    },
    placeId: null,
    currency,
    draftCurrency,
    currencyLocked: ctx.catalogCurrency !== null,
    profileEditable: ctx.profileEditable,
    items: (result.items ?? [])
      .filter((item) => item.catalogItemId === null && item.status !== 'applied')
      .map((item) => itemForm(item, currency, decimals)),
  };
}

/**
 * The owner picks another currency for the items. Amounts still showing what
 * the draft read are refilled for the new currency, which empties them unless
 * the draft read them in it. Amounts the owner typed stay as typed.
 */
export function changeCurrency(form: ReviewForm, next: string, decimalsFor: (currency: string) => number): ReviewForm {
  if (form.currencyLocked || next === form.currency) return form;
  const before = form.currency;
  const decBefore = decimalsFor(before);
  const decNext = decimalsFor(next);
  return {
    ...form,
    currency: next,
    items: form.items.map((item) => {
      const { original } = item;
      const priceUntouched =
        item.draft.price === draftAmountText(original.priceMinor, original.currency, before, decBefore);
      return {
        ...item,
        draft: {
          ...item.draft,
          currency: next,
          price: priceUntouched
            ? draftAmountText(original.priceMinor, original.currency, next, decNext)
            : item.draft.price,
          options: item.draft.options.map((group) => ({
            ...group,
            values: group.values.map((value) => {
              if (!(value.key in item.choiceOrigin)) return value;
              const origin = item.choiceOrigin[value.key];
              const untouched = value.price === deltaText(origin, original.currency, before, decBefore);
              return untouched ? { ...value, price: deltaText(origin, original.currency, next, decNext) } : value;
            }),
          })),
        },
      };
    }),
  };
}

export type FieldTag = 'aiDraft' | 'edited' | 'notFound';

export function textFieldTag(field: TextFieldState): FieldTag {
  if (!field.found) return field.value.trim() === '' ? 'notFound' : 'edited';
  return field.value.trim() === field.original.trim() ? 'aiDraft' : 'edited';
}

function sameHours(rows: HoursRow[], original: OpeningHour[]): boolean {
  return (
    rows.length === original.length &&
    rows.every(
      (row, index) =>
        row.day === original[index].day &&
        row.opens.trim() === original[index].opens &&
        row.closes.trim() === original[index].closes,
    )
  );
}

export function hoursTag(hours: HoursFieldState): FieldTag {
  if (!hours.found) return hours.rows.length === 0 ? 'notFound' : 'edited';
  return sameHours(hours.rows, hours.original) ? 'aiDraft' : 'edited';
}

/** Choices of an item whose surcharge the draft could not give in this currency and the owner has not typed. */
export function missingSurcharges(item: ReviewItem): string[] {
  const missing: string[] = [];
  for (const group of item.draft.options) {
    for (const value of group.values) {
      if (!(value.key in item.choiceOrigin) || value.price.trim() !== '') continue;
      const origin = item.choiceOrigin[value.key];
      if (origin === 0) continue;
      // Null (unreadable) or read in another currency: never silently 0.
      if (origin === null || item.original.currency !== item.draft.currency) {
        missing.push(value.key);
      }
    }
  }
  return missing;
}

/** Checks one item like the catalog form does, plus the surcharges the owner must type. */
export function checkItem(item: ReviewItem, decimals: number, maxPriceMinor?: number) {
  const result = draftToInput(item.draft, decimals, maxPriceMinor);
  const errors: DraftErrors = result.ok ? {} : { ...result.errors };
  for (const key of missingSurcharges(item)) {
    errors[`choicePrice.${key}`] = 'aiSetup.error.surcharge';
  }
  return { result, errors };
}

export function itemTag(item: ReviewItem, decimals: number): FieldTag {
  const { result, errors } = checkItem(item, decimals);
  if (!result.ok || Object.keys(errors).length > 0) {
    // Still unfinished: keep calling it the AI's draft until it is fixed.
    return 'aiDraft';
  }
  return Object.keys(itemEdits(item, result.input, item.draft.currency)).length > 0 ? 'edited' : 'aiDraft';
}

type NormalOption = { name: string; required: boolean; selection: string; values: { name: string; priceDeltaMinor: number | null }[] };

function normalOptions(groups: DraftOptionGroup[] | NormalOption[]): string {
  return JSON.stringify(
    groups.map((group) => ({
      name: group.name,
      required: group.required,
      selection: group.selection,
      values: group.values.map((value) => ({ name: value.name, priceDeltaMinor: value.priceDeltaMinor })),
    })),
  );
}

/**
 * The owner's values that differ from the draft, under the catalog API's
 * names. An amount is sent whenever the item is created in a currency other
 * than the one the draft read it in, so the server never takes a draft
 * amount across currencies.
 */
function itemEdits(
  item: ReviewItem,
  input: CatalogItemInput,
  draftCurrency: string | null,
): Record<string, unknown> {
  const { original } = item;
  const edits: Record<string, unknown> = {};
  const crossCurrency = original.currency !== input.currency;
  if (input.type !== original.type) edits.type = input.type;
  if (input.name !== original.name) edits.name = input.name;
  if ((input.description ?? null) !== (original.description ?? null)) edits.description = input.description;
  if (input.priceMinor !== original.priceMinor || crossCurrency) edits.priceMinor = input.priceMinor;
  // The server creates items in the draft's currency unless told otherwise (and a draft may have none).
  if (input.currency !== draftCurrency) edits.currency = input.currency;
  if (input.type === 'service' && input.durationMinutes !== original.durationMinutes) {
    edits.durationMinutes = input.durationMinutes;
  }
  const hasSurcharge = original.options.some((group) => group.values.some((value) => value.priceDeltaMinor !== 0));
  if (normalOptions(input.options) !== normalOptions(original.options) || (crossCurrency && hasSurcharge)) {
    edits.options = input.options.map((group) => ({
      name: group.name,
      required: group.required,
      selection: group.selection,
      values: group.values.map((value) => ({ name: value.name, priceDeltaMinor: value.priceDeltaMinor })),
    }));
  }
  return edits;
}

export type ReviewErrors = {
  fields: Partial<Record<ProfileFieldKey, StringKey>>;
  items: Record<string, DraftErrors>;
  general: StringKey | null;
};

export type BuildResult = { ok: true; payload: ApplyPayload } | { ok: false; errors: ReviewErrors };

const TIME = /^([01]\d|2[0-3]):[0-5]\d$/;
const CLOSE = /^(([01]\d|2[0-3]):[0-5]\d|24:00)$/;

export function hoursValid(rows: HoursRow[]): boolean {
  if (rows.length === 0 || rows.length > 21) return false;
  const perDay = new Map<string, number>();
  for (const row of rows) {
    const opens = row.opens.trim();
    const closes = row.closes.trim();
    if (!WEEKDAYS.includes(row.day) || !TIME.test(opens) || !CLOSE.test(closes) || opens === closes) return false;
    perDay.set(row.day, (perDay.get(row.day) ?? 0) + 1);
  }
  return [...perDay.values()].every((count) => count <= 3);
}

/**
 * The form → the one approve call: the included details and items, the
 * owner's edits (only what differs from the draft) and the picked Google
 * place for the address. Returns errors instead when something is missing.
 */
export function buildApplyPayload(
  form: ReviewForm,
  decimalsFor: (currency: string) => number,
  maxPriceMinor?: number,
): BuildResult {
  const errors: ReviewErrors = { fields: {}, items: {}, general: null };
  const payload: ApplyPayload = { fields: [], items: [], edits: { fields: {}, items: {} } };

  if (form.profileEditable) {
    for (const key of TEXT_FIELDS) {
      const field = form.text[key];
      if (!field.include) continue;
      const value = field.value.trim();
      if (value === '') {
        errors.fields[key] = 'aiSetup.error.empty';
        continue;
      }
      if (key === 'description' && value.length > 2000) {
        errors.fields[key] = 'aiSetup.error.tooLong';
        continue;
      }
      if (key === 'address') {
        if (!form.placeId) {
          errors.fields.address = 'aiSetup.error.pickAddress';
          continue;
        }
        payload.googlePlaceId = form.placeId;
      }
      payload.fields.push(key);
      if (value !== field.original.trim()) {
        payload.edits.fields[key] = value;
      }
    }

    if (form.hours.include) {
      if (!hoursValid(form.hours.rows)) {
        errors.fields.openingHours = 'aiSetup.error.hours';
      } else {
        payload.fields.push('openingHours');
        if (!sameHours(form.hours.rows, form.hours.original)) {
          payload.edits.fields.openingHours = form.hours.rows.map((row) => ({
            day: row.day,
            opens: row.opens.trim(),
            closes: row.closes.trim(),
          }));
        }
      }
    }
  }

  const decimals = decimalsFor(form.currency);
  for (const item of form.items) {
    if (!item.include) continue;
    const withCurrency: ReviewItem = { ...item, draft: { ...item.draft, currency: form.currency } };
    const { result, errors: itemErrors } = checkItem(withCurrency, decimals, maxPriceMinor);
    if (!result.ok || Object.keys(itemErrors).length > 0) {
      errors.items[item.key] = itemErrors;
      continue;
    }
    payload.items.push(item.key);
    const edits = itemEdits(withCurrency, result.input, form.draftCurrency);
    if (Object.keys(edits).length > 0) {
      payload.edits.items[item.key] = edits;
    }
  }

  const hasErrors = Object.keys(errors.fields).length > 0 || Object.keys(errors.items).length > 0;
  if (!hasErrors && payload.fields.length === 0 && payload.items.length === 0) {
    errors.general = 'aiSetup.error.nothingChosen';
  }
  if (hasErrors || errors.general) {
    return { ok: false, errors };
  }
  return { ok: true, payload };
}

export type ServerErrors = {
  fields: Partial<Record<ProfileFieldKey, string>>;
  items: Record<string, string>;
  general: string[];
};

/**
 * The approve call's 422 `errors` (keys `fields.{name}`, `items.{key}.{field}`,
 * `googlePlaceId`, `listing`, `draft`, `approval`) → messages per detail, per
 * item and for the whole draft. `googlePlaceId` belongs to the address.
 */
export function mapApplyErrors(errors: Record<string, string[]> | undefined): ServerErrors {
  const out: ServerErrors = { fields: {}, items: {}, general: [] };
  for (const [key, messages] of Object.entries(errors ?? {})) {
    const message = messages?.[0];
    if (!message) continue;
    const parts = key.split('.');
    if (key === 'googlePlaceId') {
      out.fields.address ??= message;
    } else if (parts[0] === 'fields' && parts.length === 2 && (PROFILE_FIELDS as readonly string[]).includes(parts[1])) {
      out.fields[parts[1] as ProfileFieldKey] = message;
    } else if (parts[0] === 'items' && parts.length >= 2 && !/^\d+$/.test(parts[1])) {
      out.items[parts[1]] ??= message;
    } else if (!out.general.includes(message)) {
      out.general.push(message);
    }
  }
  return out;
}

/** How many details and items the approve button will send. */
export function chosenCounts(form: ReviewForm): { details: number; items: number } {
  const details = form.profileEditable
    ? TEXT_FIELDS.filter((key) => form.text[key].include).length + (form.hours.include ? 1 : 0)
    : 0;
  return { details, items: form.items.filter((item) => item.include).length };
}

// ------------------------------------------------------------ progress

/** What a failed website read says, by the server's reason code (3-04). */
export function websiteReasonKey(reason: string | null): StringKey {
  switch (reason) {
    case 'robots_disallowed':
    case 'robots_unreachable':
      return 'aiSetup.reason.robots';
    case 'not_html':
      return 'aiSetup.reason.notHtml';
    case 'dns_failed':
    case 'connect_failed':
    case 'http_error':
    case 'timeout':
    case 'budget_exceeded':
      return 'aiSetup.reason.unreachable';
    case 'invalid_url':
    case 'scheme_not_allowed':
    case 'userinfo_not_allowed':
    case 'port_not_allowed':
    case 'host_not_allowed':
    case 'address_blocked':
    case 'too_many_redirects':
    case 'bad_redirect':
      return 'aiSetup.reason.badUrl';
    case 'disabled':
      return 'aiSetup.reason.unavailable';
    default:
      return 'aiSetup.reason.websiteFailed';
  }
}

/** What a failed draft run says, by the server's reason code (3-05). */
export function draftReasonKey(reason: string | null): StringKey {
  switch (reason) {
    case 'consent':
      return 'aiSetup.reason.consent';
    case 'nothing_found':
      return 'aiSetup.reason.nothingFound';
    case 'source_missing':
      return 'aiSetup.reason.sourceMissing';
    case 'budget':
    case 'disabled':
      return 'aiSetup.reason.busy';
    case 'timeout':
      return 'aiSetup.reason.timeout';
    default:
      return 'aiSetup.reason.draftFailed';
  }
}

export function isRunActive(status: string | null | undefined): boolean {
  return status === 'queued' || status === 'running';
}

/** "https://" in front of a bare domain, as the server does. */
export function normalizeWebsiteUrl(url: string): string {
  const trimmed = url.trim();
  if (trimmed === '') return '';
  return /^https?:\/\//i.test(trimmed) ? trimmed : `https://${trimmed}`;
}
