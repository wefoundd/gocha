/**
 * WCAG 2.x contrast ratio between two opaque `#rrggbb` colours.
 * Used by the palette test to keep text tokens at AA (4.5:1) or better.
 */
function channel(value: number): number {
  const c = value / 255;
  return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
}

export function relativeLuminance(hex: string): number {
  const match = /^#([0-9a-f]{6})$/i.exec(hex.trim());
  if (!match) {
    throw new Error(`Expected an opaque #rrggbb colour, got "${hex}"`);
  }
  const hex6 = match[1];
  const r = channel(parseInt(hex6.slice(0, 2), 16));
  const g = channel(parseInt(hex6.slice(2, 4), 16));
  const b = channel(parseInt(hex6.slice(4, 6), 16));
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

export function contrastRatio(a: string, b: string): number {
  const la = relativeLuminance(a);
  const lb = relativeLuminance(b);
  return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
}

/** WCAG AA minimums. */
export const AA_TEXT = 4.5;
export const AA_NON_TEXT = 3;
