/**
 * Web twin of `appReload`: the page direction follows `dir` at once
 * (`DirectionScope.web.tsx`), so nothing ever needs a reload.
 */
export function reloadApp(_reason: string): boolean {
  return false;
}
