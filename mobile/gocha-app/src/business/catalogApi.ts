/**
 * Business catalog API (3-09, docs/design/catalog.md). Prices are integer
 * minor units in both directions; see catalogMoney.ts for the conversion.
 */
import { apiRequest } from '../api/client';
import { API_PATHS } from '../config/api';

export type CatalogItemType = 'product' | 'service';
export type CatalogSelection = 'single' | 'multi';

export type CatalogOptionValue = {
  id: number;
  name: string;
  priceDeltaMinor: number;
};

export type CatalogOptionGroup = {
  id: number;
  name: string;
  required: boolean;
  selection: CatalogSelection;
  values: CatalogOptionValue[];
};

export type PublicCatalogItem = {
  id: number;
  type: CatalogItemType;
  name: string;
  description: string | null;
  priceMinor: number;
  currency: string;
  currencyDecimals: number;
  photoUrl: string | null;
  durationMinutes: number | null;
  soldOut: boolean;
  options: CatalogOptionGroup[];
};

export type OwnerCatalogItem = PublicCatalogItem & {
  available: boolean;
  /** null = unlimited. */
  stock: number | null;
  sortOrder: number;
  updatedAt: string | null;
};

export type CatalogCurrencyOption = { code: string; decimals: number };

export type OwnerCatalog = {
  businessId: number;
  /** The one currency every item uses; null until the first item exists. */
  currency: string | null;
  currencies: CatalogCurrencyOption[];
  limits: {
    maxItems: number;
    maxPriceMinor: number;
    maxStock: number;
    minDurationMinutes: number;
    maxDurationMinutes: number;
  };
  items: OwnerCatalogItem[];
};

export type PublicCatalog = {
  businessId: number;
  currency: string | null;
  items: PublicCatalogItem[];
};

/** Option group as sent: an `id` keeps the existing group/value, none creates one. */
export type CatalogOptionGroupInput = {
  id?: number;
  name: string;
  required: boolean;
  selection: CatalogSelection;
  values: { id?: number; name: string; priceDeltaMinor: number }[];
};

export type CatalogItemInput = {
  type: CatalogItemType;
  name: string;
  description: string | null;
  priceMinor: number;
  currency: string;
  available: boolean;
  stock: number | null;
  durationMinutes: number | null;
  options: CatalogOptionGroupInput[];
};

const ownerBase = (listingId: number) => `${API_PATHS.businessesMine}/${listingId}/catalog`;

/** Public: available items of an approved business. `business` is its slug or id. */
export async function fetchPublicCatalog(business: string | number): Promise<PublicCatalog> {
  return apiRequest<PublicCatalog>(
    `${API_PATHS.businesses}/${encodeURIComponent(String(business))}/catalog`,
  );
}

export async function fetchOwnerCatalog(listingId: number): Promise<OwnerCatalog> {
  return apiRequest<OwnerCatalog>(ownerBase(listingId));
}

export async function createCatalogItem(listingId: number, input: CatalogItemInput): Promise<OwnerCatalogItem> {
  const payload = await apiRequest<{ item: OwnerCatalogItem }>(ownerBase(listingId), {
    method: 'POST',
    body: JSON.stringify(input),
  });
  return payload.item;
}

export async function updateCatalogItem(
  listingId: number,
  itemId: number,
  input: Partial<CatalogItemInput>,
): Promise<OwnerCatalogItem> {
  const payload = await apiRequest<{ item: OwnerCatalogItem }>(`${ownerBase(listingId)}/${itemId}`, {
    method: 'PUT',
    body: JSON.stringify(input),
  });
  return payload.item;
}

export async function setCatalogItemAvailability(
  listingId: number,
  itemId: number,
  available: boolean,
): Promise<OwnerCatalogItem> {
  const payload = await apiRequest<{ item: OwnerCatalogItem }>(
    `${ownerBase(listingId)}/${itemId}/availability`,
    { method: 'POST', body: JSON.stringify({ available }) },
  );
  return payload.item;
}

/** `ids` must list every live item exactly once (the server refuses anything else). */
export async function reorderCatalog(listingId: number, ids: number[]): Promise<OwnerCatalog> {
  return apiRequest<OwnerCatalog>(`${ownerBase(listingId)}/reorder`, {
    method: 'POST',
    body: JSON.stringify({ ids }),
  });
}

export async function deleteCatalogItem(listingId: number, itemId: number): Promise<void> {
  await apiRequest(`${ownerBase(listingId)}/${itemId}`, { method: 'DELETE' });
}

export async function uploadCatalogItemPhoto(
  listingId: number,
  itemId: number,
  file: Blob,
  filename = 'photo.jpg',
): Promise<OwnerCatalogItem> {
  const form = new FormData();
  form.append('photo', file, filename);
  const payload = await apiRequest<{ item: OwnerCatalogItem }>(`${ownerBase(listingId)}/${itemId}/photo`, {
    method: 'POST',
    body: form,
  });
  return payload.item;
}

export async function removeCatalogItemPhoto(listingId: number, itemId: number): Promise<OwnerCatalogItem> {
  const payload = await apiRequest<{ item: OwnerCatalogItem }>(`${ownerBase(listingId)}/${itemId}/photo`, {
    method: 'DELETE',
  });
  return payload.item;
}

/** Move one id up or down in a list; returns the same list when it cannot move. */
export function moveId(ids: number[], id: number, delta: -1 | 1): number[] {
  const from = ids.indexOf(id);
  const to = from + delta;
  if (from < 0 || to < 0 || to >= ids.length) {
    return ids;
  }
  const next = ids.slice();
  next.splice(from, 1);
  next.splice(to, 0, id);
  return next;
}
