/**
 * Shared Neon Cyber palette (no platform-specific font family names).
 */
export type ThemeMode = 'light' | 'dark';

export interface ThemeColors {
  background: string;
  foreground: string;
  card: string;
  cardForeground: string;
  primary: string;
  primaryForeground: string;
  secondary: string;
  secondaryForeground: string;
  muted: string;
  mutedForeground: string;
  accent: string;
  accentForeground: string;
  destructive: string;
  destructiveForeground: string;
  border: string;
  input: string;
  ring: string;
  popover: string;
  popoverForeground: string;
  chart1: string;
  chart2: string;
  chart3: string;
  chart4: string;
  chart5: string;
  /** Primary as text/icon/focus colour; lightened in dark mode for contrast. */
  primaryText: string;
  /** Backdrop behind sheets and dialogs. */
  scrim: string;
}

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
  fontWeight: '400' | '600';
}

export interface ThemeText {
  /** Screen and sheet titles. */
  title: ThemeTextStyle;
  /** Row titles, input text, paragraphs. */
  body: ThemeTextStyle;
  /** Button labels and other emphasised short text. */
  label: ThemeTextStyle;
  /** Subtitles, helper and error text, field labels. */
  caption: ThemeTextStyle;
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
  overlayMenu: ThemeOverlayMenu;
}

export const PRIMARY = '#1B00D8';

export const lightColors: ThemeColors = {
  background: '#f6f4fb',
  foreground: '#00734a',
  card: '#ffffff',
  cardForeground: '#16121f',
  primary: PRIMARY,
  primaryForeground: '#ffffff',
  secondary: '#00669c',
  secondaryForeground: '#ffffff',
  muted: '#ece8f4',
  mutedForeground: '#5c5670',
  accent: '#c4003f',
  accentForeground: '#ffffff',
  destructive: '#c4002e',
  destructiveForeground: '#ffffff',
  border: '#d8d2e6',
  input: '#ffffff',
  ring: PRIMARY,
  popover: '#ffffff',
  popoverForeground: '#00734a',
  chart1: PRIMARY,
  chart2: '#00734a',
  chart3: '#00669c',
  chart4: '#c4003f',
  chart5: '#7a7f00',
  primaryText: PRIMARY,
  scrim: 'rgba(0,0,0,0.45)',
};

export const darkColors: ThemeColors = {
  background: '#0d0221',
  foreground: '#00ff9f',
  card: '#1a1b2e',
  cardForeground: '#f0f0f0',
  primary: PRIMARY,
  primaryForeground: '#ffffff',
  secondary: '#00b8ff',
  secondaryForeground: '#04121c',
  muted: '#262635',
  mutedForeground: '#888899',
  accent: '#ff0055',
  accentForeground: '#ffffff',
  destructive: '#ff003c',
  destructiveForeground: '#ffffff',
  border: '#3d3d5c',
  input: '#1a1b2e',
  ring: PRIMARY,
  popover: '#1a1b2e',
  popoverForeground: '#00ff9f',
  chart1: PRIMARY,
  chart2: '#00ff9f',
  chart3: '#00b8ff',
  chart4: '#ff0055',
  chart5: '#f7ff00',
  primaryText: '#8f80ff',
  scrim: 'rgba(0,0,0,0.6)',
};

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
  title: { fontSize: 17, lineHeight: 22, fontWeight: '600' },
  body: { fontSize: 16, lineHeight: 22, fontWeight: '400' },
  label: { fontSize: 15, lineHeight: 20, fontWeight: '600' },
  caption: { fontSize: 13, lineHeight: 18, fontWeight: '400' },
};

export const sizes: ThemeSizes = {
  touch: 44,
  controlSm: 36,
  header: 56,
  icon: 20,
  iconLg: 24,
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

export function neonShadowStyle(theme: GochaTheme) {
  const { shadow } = theme;
  return {
    shadowColor: shadow.color,
    shadowOffset: { width: shadow.offsetX, height: shadow.offsetY },
    shadowOpacity: shadow.opacity,
    shadowRadius: shadow.blur,
    elevation: Math.max(4, shadow.spread),
  };
}
