/**
 * The order sheet's cart (3-11): pure functions over catalog items and
 * chosen lines. Money stays integer minor units (catalog.md section 2); the
 * server prices the order again from its own catalog copy, so these totals
 * are for display and the "Place order" button only.
 */
import type { PublicCatalogItem } from '../business/catalogApi';

/** Server limits (config/orders.php `limits`). */
export const MAX_QUANTITY = 99;
export const MAX_LINES = 50;

export type CartLine = {
  /** Item id plus its sorted option ids: the same choice adds to one line. */
  key: string;
  itemId: number;
  quantity: number;
  /** Chosen option value ids, sorted. */
  options: number[];
};

export type OptionProblem = { groupId: number; reason: 'required' | 'single' };

export function lineKey(itemId: number, options: readonly number[]): string {
  return `${itemId}:${[...options].sort((a, b) => a - b).join(',')}`;
}

/** Item price plus the deltas of the chosen values (values of other items are ignored). */
export function unitPriceMinor(item: PublicCatalogItem, options: readonly number[]): number {
  const chosen = new Set(options);
  let total = item.priceMinor;
  for (const group of item.options) {
    for (const value of group.values) {
      if (chosen.has(value.id)) total += value.priceDeltaMinor;
    }
  }
  return total;
}

/** What is wrong with a choice: a required group left empty, or two values in a single group. */
export function optionProblems(item: PublicCatalogItem, options: readonly number[]): OptionProblem[] {
  const chosen = new Set(options);
  const problems: OptionProblem[] = [];
  for (const group of item.options) {
    const picked = group.values.filter((value) => chosen.has(value.id)).length;
    if (group.required && picked === 0) problems.push({ groupId: group.id, reason: 'required' });
    if (group.selection === 'single' && picked > 1) problems.push({ groupId: group.id, reason: 'single' });
  }
  return problems;
}

/**
 * Toggles a value: a single-choice group keeps one value (tapping another
 * replaces it), a multi-choice group adds or removes it.
 */
export function toggleOption(item: PublicCatalogItem, options: readonly number[], valueId: number): number[] {
  const group = item.options.find((candidate) => candidate.values.some((value) => value.id === valueId));
  if (!group) return [...options];
  if (options.includes(valueId)) {
    // A required single choice cannot be emptied by tapping it again.
    if (group.required && group.selection === 'single') return [...options];
    return options.filter((id) => id !== valueId);
  }
  const groupIds = new Set(group.values.map((value) => value.id));
  const kept = group.selection === 'single' ? options.filter((id) => !groupIds.has(id)) : [...options];
  return [...kept, valueId];
}

/** The first value of every required single-choice group: a sensible start for the options sheet. */
export function defaultOptions(item: PublicCatalogItem): number[] {
  return item.options
    .filter((group) => group.required && group.selection === 'single' && group.values.length > 0)
    .map((group) => group.values[0].id);
}

/** Adds `quantity` of an item with these options; the same choice adds to its line. */
export function addToCart(lines: readonly CartLine[], itemId: number, options: readonly number[], quantity = 1): CartLine[] {
  const sorted = [...options].sort((a, b) => a - b);
  const key = lineKey(itemId, sorted);
  const existing = lines.find((line) => line.key === key);
  if (existing) {
    return lines.map((line) =>
      line.key === key ? { ...line, quantity: Math.min(MAX_QUANTITY, line.quantity + quantity) } : line,
    );
  }
  if (lines.length >= MAX_LINES) return [...lines];
  return [...lines, { key, itemId, quantity: Math.min(MAX_QUANTITY, Math.max(1, quantity)), options: sorted }];
}

/** Sets a line's quantity; 0 removes it. */
export function setLineQuantity(lines: readonly CartLine[], key: string, quantity: number): CartLine[] {
  if (quantity <= 0) return lines.filter((line) => line.key !== key);
  return lines.map((line) => (line.key === key ? { ...line, quantity: Math.min(MAX_QUANTITY, quantity) } : line));
}

/** Units of one item across its lines (the catalog row's counter). */
export function itemUnits(lines: readonly CartLine[], itemId: number): number {
  return lines.filter((line) => line.itemId === itemId).reduce((sum, line) => sum + line.quantity, 0);
}

export function cartUnits(lines: readonly CartLine[]): number {
  return lines.reduce((sum, line) => sum + line.quantity, 0);
}

/** Lines whose item is gone from the catalog count as 0 (the server would refuse them anyway). */
export function cartTotalMinor(items: readonly PublicCatalogItem[], lines: readonly CartLine[]): number {
  const byId = new Map(items.map((item) => [item.id, item]));
  return lines.reduce((sum, line) => {
    const item = byId.get(line.itemId);
    return item ? sum + unitPriceMinor(item, line.options) * line.quantity : sum;
  }, 0);
}

/** The `lines` of POST /businesses/{id}/orders. */
export function orderRequestLines(lines: readonly CartLine[]): { itemId: number; quantity: number; options: number[] }[] {
  return lines.map((line) => ({ itemId: line.itemId, quantity: line.quantity, options: [...line.options] }));
}

/** The catalog's one currency (catalog.md: one per business), from its first item. */
export function catalogCurrency(items: readonly PublicCatalogItem[]): { currency: string; decimals: number } | null {
  const first = items[0];
  return first ? { currency: first.currency, decimals: first.currencyDecimals } : null;
}
