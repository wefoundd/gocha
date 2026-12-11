/**
 * Gocha palette and tokens (design system, plan 6.1 / task 2-01).
 * Shared by native and web; platform font names live in tokens(.web).ts.
 */
export type ThemeMode = 'light' | 'dark';

/**
 * Semantic colours (design system, plan task 2-01). Use these names in new
 * code. Every text/background pair is checked for WCAG AA in
 * `__tests__/themePalette.test.ts`.
 */
export interface SemanticColors {
  /** Screen background. */
  background: string;
  /** Cards, sheets, rows, inputs, headers. */
  surface: string;
  /** Pressed rows, secondary buttons, chips, skeletons, grouped fills. */
  surfaceAlt: string;
  /** Main text and icons. */
  text: string;
  /** Subtitles, captions, placeholders, inactive icons. */
  textSecondary: string;
  /** Hairlines and control outlines. */
  border: string;
  /** Brand fill (`#1B00D8`), with `onPrimary` on top. */
  primary: string;
  onPrimary: string;
  /** Brand as text, icon or focus ring. Equals `primary` in light, lightened in dark. */
  primaryText: string;
  /** Tinted fill for selected chips and info banners; put `primaryText` or `text` on it. */
  primarySoft: string;
  /** Destructive fill (Delete button), with `onDanger` on top. */
  danger: string;
  onDanger: string;
  /** Destructive or error text and icons. */
  dangerText: string;
  dangerSoft: string;
  /** Success text and icons. */
  success: string;
  successSoft: string;
  /** Warning text and icons. */
  warning: string;
  warningSoft: string;
  /** Badge count fill (unread), with `onBadge` on top. */
  badge: string;
  onBadge: string;
  /** Backdrop behind sheets and dialogs. */
  scrim: string;
  /**
   * Full-screen media (status viewer, photo and video stages): the stage fill,
   * the text and icons on it or on a coloured status, and the bar behind
   * captions and viewer lists. Same in light and dark.
   */
  media: string;
  onMedia: string;
  onMediaSecondary: string;
  mediaScrim: string;
  /** Unfilled part of the status progress bars. */
  mediaTrack: string;
}

/**
 * Names from the old Neon Cyber palette. They stay so existing screens
 * compile; each now points at a semantic colour. Do not use them in new code;
 * 2-03 moves screens off them.
 */
export interface LegacyColors {
  /** @deprecated Was neon green text. Now `text`. */
  foreground: string;
  /** @deprecated Use `surface`. */
  card: string;
  /** @deprecated Use `text`. */
  cardForeground: string;
  /** @deprecated Use `onPrimary`. */
  primaryForeground: string;
  /** @deprecated Was neon blue. Now a calm blue fill with white text. */
  secondary: string;
  /** @deprecated */
  secondaryForeground: string;
  /** @deprecated Use `surfaceAlt`. */
  muted: string;
  /** @deprecated Use `textSecondary`. */
  mutedForeground: string;
  /** @deprecated Was neon pink. Now `badge`. */
  accent: string;
  /** @deprecated Now `onBadge`. */
  accentForeground: string;
  /** @deprecated Now `dangerText`. Use `danger` (fill) or `dangerText` (text). */
  destructive: string;
  /** @deprecated Use `onDanger`. */
  destructiveForeground: string;
  /** @deprecated Use `surface`. */
  input: string;
  /** @deprecated Use `primaryText`. */
  ring: string;
  /** @deprecated Use `surface`. */
  popover: string;
  /** @deprecated Use `text`. */
  popoverForeground: string;
  /** @deprecated */
  chart1: string;
  /** @deprecated */
  chart2: string;
  /** @deprecated */
  chart3: string;
  /** @deprecated */
  chart4: string;
  /** @deprecated */
  chart5: string;
}

export type ThemeColors = SemanticColors & LegacyColors;

export interface ThemeShadow {
  color: string;
  offsetX: number;
  offsetY: number;
  blur: number;
  spread: number;
  opacity: number;
}

export interface ThemeTypography {
  sans: string;
  serif: string;
  mono: string;
  letterSpacing: number;
  title: number;
  body: number;
  caption: number;
  label: number;
}

/** One step of the type scale used by `src/components/ui`. */
export interface ThemeTextStyle {
  fontSize: number;
  lineHeight: number;
  fontWeight: '400' | '600' | '700';
}

export interface ThemeText {
  /** Large screen title (top of a tab, empty-state headline). */
  largeTitle: ThemeTextStyle;
  /** Screen and sheet titles. */
  title: ThemeTextStyle;
  /** Row titles, input text, paragraphs. */
  body: ThemeTextStyle;
  /** Button labels and other emphasised short text. */
  label: ThemeTextStyle;
  /** Subtitles, helper and error text, field labels. */
  caption: ThemeTextStyle;
  /** Badge counts, chip-sized metadata. Use sparingly. */
  small: ThemeTextStyle;
}

export interface ThemeSpacing {
  unit: number;
  screen: number;
  section: number;
  stack: number;
  /** 4-pt scale for new code: 4, 8, 12, 16, 24. */
  xs: number;
  sm: number;
  md: number;
  lg: number;
  xl: number;
}

export interface ThemeRadii {
  sharp: number;
  card: number;
  pill: number;
  avatar: number;
  /** Buttons and inputs. */
  control: number;
  /** Top corners of a bottom sheet. */
  sheet: number;
}

export interface ThemeSizes {
  /** Minimum touch target (iOS 44 pt; Android rounds up with hitSlop). */
  touch: number;
  /** Visual height of a small control; hitSlop extends it to `touch`. */
  controlSm: number;
  /** Header bar height on Android and web (iOS uses `touch`). */
  header: number;
  /** Icon inside a control or row. */
  icon: number;
  /** Navigation icon in a header. */
  iconLg: number;
  /** Avatar diameters. */
  avatarSm: number;
  avatarMd: number;
  avatarLg: number;
}

/** Cross-platform shadow (RN `boxShadow`, works on iOS, Android and web). */
export interface ThemeElevationStyle {
  boxShadow: string;
}

export interface ThemeElevation {
  /** Flat. */
  none: ThemeElevationStyle;
  /** Raised card or floating button. */
  low: ThemeElevationStyle;
  /** Menus, popovers, sheets. */
  high: ThemeElevationStyle;
}

/** Dropdown / header overflow menus (not bottom sheets). */
export interface ThemeOverlayMenu {
  backdropColor: string;
  panelMinWidth: number;
  panelMaxHeight: number;
  zIndex: number;
  headerZIndex: number;
  triggerZIndex: number;
}

export interface GochaTheme {
  mode: ThemeMode;
  colors: ThemeColors;
  radius: number;
  radii: ThemeRadii;
  shadow: ThemeShadow;
  typography: ThemeTypography;
  text: ThemeText;
  spacing: ThemeSpacing;
  sizes: ThemeSizes;
  elevation: ThemeElevation;
  overlayMenu: ThemeOverlayMenu;
}

export const PRIMARY = '#1B00D8';

/** Light: the default for everyone who has not chosen a theme. */
export const lightSemantic: SemanticColors = {
  background: '#f4f4f7',
  surface: '#ffffff',
  surfaceAlt: '#ebebf0',
  text: '#16151c',
  textSecondary: '#5b5a66',
  border: '#d6d5de',
  primary: PRIMARY,
  onPrimary: '#ffffff',
  primaryText: PRIMARY,
  primarySoft: '#ebe8fd',
  danger: '#c62828',
  onDanger: '#ffffff',
  dangerText: '#c62828',
  dangerSoft: '#fdecec',
  success: '#1d7a34',
  successSoft: '#e6f4ea',
  warning: '#8a5300',
  warningSoft: '#fdf1d8',
  badge: '#d32f2f',
  onBadge: '#ffffff',
  scrim: 'rgba(0,0,0,0.45)',
  media: '#000000',
  onMedia: '#ffffff',
  onMediaSecondary: '#c4c4cc',
  mediaScrim: 'rgba(0,0,0,0.72)',
  mediaTrack: 'rgba(255,255,255,0.3)',
};

export const darkSemantic: SemanticColors = {
  background: '#0f0f12',
  surface: '#1b1b20',
  surfaceAlt: '#29292f',
  text: '#f2f2f5',
  textSecondary: '#a9a8b3',
  border: '#3a3a43',
  primary: PRIMARY,
  onPrimary: '#ffffff',
  primaryText: '#aaa0ff',
  primarySoft: '#26214f',
  danger: '#c62828',
  onDanger: '#ffffff',
  dangerText: '#ff8a80',
  dangerSoft: '#3b1c1e',
  success: '#6fcf87',
  successSoft: '#17301f',
  warning: '#f0b44a',
  warningSoft: '#3a2c12',
  badge: '#d32f2f',
  onBadge: '#ffffff',
  scrim: 'rgba(0,0,0,0.6)',
  media: '#000000',
  onMedia: '#ffffff',
  onMediaSecondary: '#c4c4cc',
  mediaScrim: 'rgba(0,0,0,0.72)',
  mediaTrack: 'rgba(255,255,255,0.3)',
};

/** Maps the old Neon Cyber names onto the semantic colours. */
export function withLegacyAliases(c: SemanticColors, secondary: string): ThemeColors {
  return {
    ...c,
    foreground: c.text,
    card: c.surface,
    cardForeground: c.text,
    primaryForeground: c.onPrimary,
    secondary,
    secondaryForeground: '#ffffff',
    muted: c.surfaceAlt,
    mutedForeground: c.textSecondary,
    accent: c.badge,
    accentForeground: c.onBadge,
    // Old screens use `destructive` almost only as text, so it maps to the
    // readable text red; the two fills (BrandButton, BrandBadge) use `danger`.
    destructive: c.dangerText,
    destructiveForeground: c.onDanger,
    input: c.surface,
    ring: c.primaryText,
    popover: c.surface,
    popoverForeground: c.text,
    chart1: c.primary,
    chart2: c.success,
    chart3: secondary,
    chart4: c.dangerText,
    chart5: c.warning,
  };
}

export const lightColors: ThemeColors = withLegacyAliases(lightSemantic, '#0b5cad');
export const darkColors: ThemeColors = withLegacyAliases(darkSemantic, '#1c5a99');

/**
 * Swatches for chat labels (Settings → Chat labels). The chosen hex is saved
 * with the label, so these are data, not theme colours; each one is mid-tone
 * so the dot reads on light and dark surfaces.
 */
export const LABEL_SWATCHES: readonly string[] = [
  PRIMARY,
  '#0b7bd6',
  '#d0245e',
  '#1d8a4a',
  '#c77700',
  '#7b3fbf',
  '#5b5a66',
];

export const spacing: ThemeSpacing = {
  unit: 4,
  screen: 20,
  section: 16,
  stack: 12,
  xs: 4,
  sm: 8,
  md: 12,
  lg: 16,
  xl: 24,
};

export const radii: ThemeRadii = {
  sharp: 0,
  card: 14,
  pill: 999,
  avatar: 999,
  control: 10,
  sheet: 16,
};

export const text: ThemeText = {
  largeTitle: { fontSize: 28, lineHeight: 34, fontWeight: '700' },
  title: { fontSize: 17, lineHeight: 22, fontWeight: '600' },
  body: { fontSize: 16, lineHeight: 22, fontWeight: '400' },
  label: { fontSize: 15, lineHeight: 20, fontWeight: '600' },
  caption: { fontSize: 13, lineHeight: 18, fontWeight: '400' },
  small: { fontSize: 12, lineHeight: 16, fontWeight: '600' },
};

export const sizes: ThemeSizes = {
  touch: 44,
  controlSm: 36,
  header: 56,
  icon: 20,
  iconLg: 24,
  avatarSm: 32,
  avatarMd: 40,
  avatarLg: 56,
};

export const lightElevation: ThemeElevation = {
  none: { boxShadow: 'none' },
  low: { boxShadow: '0px 1px 3px rgba(0, 0, 0, 0.12)' },
  high: { boxShadow: '0px 6px 20px rgba(0, 0, 0, 0.16)' },
};

// Shadows barely show on dark surfaces; pair them with `border` there.
export const darkElevation: ThemeElevation = {
  none: { boxShadow: 'none' },
  low: { boxShadow: '0px 1px 3px rgba(0, 0, 0, 0.5)' },
  high: { boxShadow: '0px 6px 20px rgba(0, 0, 0, 0.6)' },
};

export const overlayMenu: ThemeOverlayMenu = {
  backdropColor: 'rgba(0,0,0,0.15)',
  panelMinWidth: 220,
  panelMaxHeight: 420,
  zIndex: 1000,
  headerZIndex: 1001,
  triggerZIndex: 1100,
};

export {
  uiMonoFamily,
  uiSansFamily,
  webUiMonoFamily,
  webUiSansFamily,
} from './typographyFamilies';

/**
 * @deprecated Old neon glow. Now a plain, subtle drop shadow (no glow) so
 * existing callers look sane. New code uses `theme.elevation.low`.
 */
export function neonShadowStyle(theme: GochaTheme) {
  const { shadow } = theme;
  return {
    shadowColor: shadow.color,
    shadowOffset: { width: shadow.offsetX, height: shadow.offsetY },
    shadowOpacity: shadow.opacity,
    shadowRadius: shadow.blur,
    elevation: shadow.spread,
  };
}
