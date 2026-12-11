/**
 * The catalog item form (3-09): an editable text draft of an item, and its
 * conversion into the API input with every price in integer minor units.
 */
import type { StringKey } from '../i18n/strings';
import type {
  CatalogItemInput,
  CatalogItemType,
  CatalogSelection,
  OwnerCatalogItem,
} from './catalogApi';
import { minorToInput, parsePriceInput, type PriceParseError } from './catalogMoney';

export type ChoiceDraft = { key: string; id?: number; name: string; price: string };
export type OptionDraft = {
  key: string;
  id?: number;
  name: string;
  required: boolean;
  selection: CatalogSelection;
  values: ChoiceDraft[];
};

export type ItemDraft = {
  type: CatalogItemType;
  name: string;
  description: string;
  price: string;
  currency: string;
  available: boolean;
  trackStock: boolean;
  stock: string;
  durationMinutes: number;
  options: OptionDraft[];
};

/** Field → message key; option errors use `options.<key>` and `choice.<key>`. */
export type DraftErrors = Partial<Record<string, StringKey>>;

let counter = 0;
export function draftKey(): string {
  counter += 1;
  return `d${counter}`;
}

export const DEFAULT_DURATION = 30;

export function emptyDraft(currency: string): ItemDraft {
  return {
    type: 'product',
    name: '',
    description: '',
    price: '',
    currency,
    available: true,
    trackStock: false,
    stock: '',
    durationMinutes: DEFAULT_DURATION,
    options: [],
  };
}

export function draftFromItem(item: OwnerCatalogItem): ItemDraft {
  const decimals = item.currencyDecimals;
  return {
    type: item.type,
    name: item.name,
    description: item.description ?? '',
    price: minorToInput(item.priceMinor, decimals),
    currency: item.currency,
    available: item.available,
    trackStock: item.stock !== null,
    stock: item.stock === null ? '' : String(item.stock),
    durationMinutes: item.durationMinutes ?? DEFAULT_DURATION,
    options: item.options.map((group) => ({
      key: draftKey(),
      id: group.id,
      name: group.name,
      required: group.required,
      selection: group.selection,
      values: group.values.map((value) => ({
        key: draftKey(),
        id: value.id,
        name: value.name,
        price: value.priceDeltaMinor > 0 ? minorToInput(value.priceDeltaMinor, decimals) : '',
      })),
    })),
  };
}

export function emptyOption(): OptionDraft {
  return {
    key: draftKey(),
    name: '',
    required: false,
    selection: 'single',
    values: [{ key: draftKey(), name: '', price: '' }],
  };
}

function priceErrorKey(error: PriceParseError, decimals: number): StringKey {
  switch (error) {
    case 'empty':
      return 'catalog.error.priceEmpty';
    case 'tooLarge':
      return 'catalog.error.priceTooLarge';
    case 'tooManyDecimals':
      return decimals === 0 ? 'catalog.error.priceWhole' : 'catalog.error.priceDecimals';
    default:
      return 'catalog.error.priceInvalid';
  }
}

export type DraftResult = { ok: true; input: CatalogItemInput } | { ok: false; errors: DraftErrors };

/**
 * Checks the draft the way the server does and builds the API input. An empty
 * option price is 0; the item price must be filled in.
 */
export function draftToInput(draft: ItemDraft, decimals: number, maxPriceMinor?: number): DraftResult {
  const errors: DraftErrors = {};
  const name = draft.name.trim();
  if (name === '') {
    errors.name = 'catalog.error.name';
  }

  const price = parsePriceInput(draft.price, decimals, maxPriceMinor);
  if (!price.ok) {
    errors.price = priceErrorKey(price.error, decimals);
  }

  let stock: number | null = null;
  if (draft.type === 'product' && draft.trackStock) {
    const text = draft.stock.trim();
    if (!/^\d{1,7}$/.test(text)) {
      errors.stock = 'catalog.error.stock';
    } else {
      stock = Number(text);
    }
  }

  const options = draft.options.map((group) => {
    if (group.name.trim() === '') {
      errors[`options.${group.key}`] = 'catalog.error.optionName';
    }
    return {
      ...(group.id ? { id: group.id } : {}),
      name: group.name.trim(),
      required: group.required,
      selection: group.selection,
      values: group.values.map((value) => {
        if (value.name.trim() === '') {
          errors[`choice.${value.key}`] = 'catalog.error.choiceName';
        }
        let delta = 0;
        if (value.price.trim() !== '') {
          const parsed = parsePriceInput(value.price, decimals, maxPriceMinor);
          if (parsed.ok) {
            delta = parsed.minor;
          } else {
            errors[`choicePrice.${value.key}`] = priceErrorKey(parsed.error, decimals);
          }
        }
        return { ...(value.id ? { id: value.id } : {}), name: value.name.trim(), priceDeltaMinor: delta };
      }),
    };
  });

  if (Object.keys(errors).length > 0 || !price.ok) {
    return { ok: false, errors };
  }

  return {
    ok: true,
    input: {
      type: draft.type,
      name,
      description: draft.description.trim() === '' ? null : draft.description.trim(),
      priceMinor: price.minor,
      currency: draft.currency,
      available: draft.available,
      stock,
      durationMinutes: draft.type === 'service' ? draft.durationMinutes : null,
      options,
    },
  };
}
