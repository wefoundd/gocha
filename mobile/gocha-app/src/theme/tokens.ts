/**
 * Neon Cyber brand tokens (native: system UI fonts).
 */
import {
  darkColors,
  lightColors,
  neonShadowStyle,
  overlayMenu,
  PRIMARY,
  radii,
  sizes,
  spacing,
  text,
  uiMonoFamily,
  uiSansFamily,
  type GochaTheme,
  type ThemeMode,
  type ThemeTypography,
} from './palette';

export type {
  GochaTheme,
  ThemeColors,
  ThemeMode,
  ThemeOverlayMenu,
  ThemeRadii,
  ThemeShadow,
  ThemeSizes,
  ThemeSpacing,
  ThemeText,
  ThemeTextStyle,
  ThemeTypography,
} from './palette';

export {
  darkColors,
  lightColors,
  neonShadowStyle,
  overlayMenu,
  spacing,
} from './palette';

const traditionalTypography: ThemeTypography = {
  sans: uiSansFamily,
  serif: uiSansFamily,
  mono: uiMonoFamily,
  letterSpacing: 0,
  title: 28,
  body: 16,
  caption: 13,
  label: 12,
};

export const lightTheme: GochaTheme = {
  mode: 'light',
  colors: lightColors,
  radius: 0,
  radii,
  shadow: {
    color: PRIMARY,
    offsetX: 0,
    offsetY: 0,
    blur: 12,
    spread: 2,
    opacity: 0.25,
  },
  typography: traditionalTypography,
  text,
  spacing,
  sizes,
  overlayMenu,
};

export const darkTheme: GochaTheme = {
  mode: 'dark',
  colors: darkColors,
  radius: 0,
  radii,
  shadow: {
    color: PRIMARY,
    offsetX: 0,
    offsetY: 0,
    blur: 20,
    spread: 4,
    opacity: 0.6,
  },
  typography: traditionalTypography,
  text,
  spacing,
  sizes,
  overlayMenu,
};

export function themeForMode(mode: ThemeMode): GochaTheme {
  return mode === 'dark' ? darkTheme : lightTheme;
}
