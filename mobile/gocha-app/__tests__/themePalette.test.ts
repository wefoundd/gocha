import { AA_NON_TEXT, AA_TEXT, contrastRatio } from '../src/theme/contrast';
import {
  darkColors,
  darkSemantic,
  lightColors,
  lightSemantic,
  PRIMARY,
  type SemanticColors,
} from '../src/theme/palette';
import { resolveThemeMode, themePreferenceFromStored } from '../src/theme/themeStore';

type Key = keyof SemanticColors;

// Every text colour against every surface it is drawn on. AA: 4.5:1.
const TEXT_PAIRS: Array<[Key, Key]> = [
  ['text', 'background'],
  ['text', 'surface'],
  ['text', 'surfaceAlt'],
  ['textSecondary', 'background'],
  ['textSecondary', 'surface'],
  ['textSecondary', 'surfaceAlt'],
  ['primaryText', 'background'],
  ['primaryText', 'surface'],
  ['primaryText', 'primarySoft'],
  ['onPrimary', 'primary'],
  ['onDanger', 'danger'],
  ['onBadge', 'badge'],
  ['dangerText', 'background'],
  ['dangerText', 'surface'],
  ['success', 'background'],
  ['success', 'surface'],
  ['warning', 'background'],
  ['warning', 'surface'],
  // Banners: body text on the tinted fill, and the tone colour itself.
  ['text', 'primarySoft'],
  ['text', 'dangerSoft'],
  ['text', 'successSoft'],
  ['text', 'warningSoft'],
  ['dangerText', 'dangerSoft'],
  ['success', 'successSoft'],
  ['warning', 'warningSoft'],
  // Status viewer and composer: text and icons on the media stage.
  ['onMedia', 'media'],
  ['onMediaSecondary', 'media'],
];

describe.each([
  ['light', lightSemantic],
  ['dark', darkSemantic],
])('%s palette', (_mode, palette) => {
  it.each(TEXT_PAIRS)('%s on %s meets WCAG AA for text', (fg, bg) => {
    expect(contrastRatio(palette[fg], palette[bg])).toBeGreaterThanOrEqual(AA_TEXT);
  });

  it('keeps the brand primary', () => {
    expect(palette.primary).toBe(PRIMARY);
    expect(PRIMARY).toBe('#1B00D8');
  });
});

// Light only: on a dark screen #1B00D8 is a dark fill (about 1.9:1). Primary
// buttons there are identified by their white label (about 9.9:1), which is
// what WCAG 1.4.11 asks for; brand text and icons use `primaryText`.
it('light primary fill is visible against the screen (non-text 3:1)', () => {
  expect(contrastRatio(lightSemantic.primary, lightSemantic.background)).toBeGreaterThanOrEqual(
    AA_NON_TEXT,
  );
});

describe('legacy colour aliases', () => {
  it.each([
    ['light', lightColors, lightSemantic],
    ['dark', darkColors, darkSemantic],
  ])('%s: old names point at semantic colours', (_mode, colors, semantic) => {
    expect(colors.foreground).toBe(semantic.text);
    expect(colors.cardForeground).toBe(semantic.text);
    expect(colors.card).toBe(semantic.surface);
    expect(colors.muted).toBe(semantic.surfaceAlt);
    expect(colors.mutedForeground).toBe(semantic.textSecondary);
    expect(colors.primaryForeground).toBe(semantic.onPrimary);
    expect(colors.destructive).toBe(semantic.dangerText);
    expect(contrastRatio(colors.secondaryForeground, colors.secondary)).toBeGreaterThanOrEqual(
      AA_TEXT,
    );
    expect(contrastRatio(colors.accentForeground, colors.accent)).toBeGreaterThanOrEqual(AA_TEXT);
  });
});

describe('contrastRatio', () => {
  it('matches the WCAG reference values', () => {
    expect(contrastRatio('#000000', '#ffffff')).toBeCloseTo(21, 5);
    expect(contrastRatio('#ffffff', '#ffffff')).toBeCloseTo(1, 5);
    expect(contrastRatio('#777777', '#ffffff')).toBeCloseTo(4.48, 2);
  });

  it('rejects colours it cannot check', () => {
    expect(() => contrastRatio('rgba(0,0,0,0.5)', '#ffffff')).toThrow();
  });
});

describe('theme preference (System / Light / Dark)', () => {
  it('follows the device when nothing was chosen', () => {
    expect(themePreferenceFromStored(null)).toBe('system');
    expect(themePreferenceFromStored(undefined)).toBe('system');
    expect(themePreferenceFromStored('')).toBe('system');
    expect(themePreferenceFromStored('sepia')).toBe('system');
  });

  it('keeps the choice saved by older versions (the "Light mode" switch)', () => {
    expect(themePreferenceFromStored('dark')).toBe('dark');
    expect(themePreferenceFromStored('light')).toBe('light');
    expect(themePreferenceFromStored('system')).toBe('system');
  });

  it('draws the device scheme only for System', () => {
    expect(resolveThemeMode('system', 'dark')).toBe('dark');
    expect(resolveThemeMode('system', 'light')).toBe('light');
    expect(resolveThemeMode('system', null)).toBe('light');
    expect(resolveThemeMode('light', 'dark')).toBe('light');
    expect(resolveThemeMode('dark', 'light')).toBe('dark');
  });
});
