/**
 * Gocha theme objects (web: system UI font stack). Values live in palette.ts.
 * Keep in step with tokens.ts.
 */
import {
  darkColors,
  darkElevation,
  lightColors,
  lightElevation,
  overlayMenu,
  radii,
  sizes,
  spacing,
  text,
  webUiMonoFamily,
  webUiSansFamily,
  type GochaTheme,
  type ThemeMode,
  type ThemeTypography,
} from './palette';

export type {
  GochaTheme,
  SemanticColors,
  ThemeColors,
  ThemeElevation,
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
  darkSemantic,
  lightColors,
  lightSemantic,
  neonShadowStyle,
  overlayMenu,
  spacing,
} from './palette';

const webTypography: ThemeTypography = {
  sans: webUiSansFamily,
  serif: webUiSansFamily,
  mono: webUiMonoFamily,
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
  // Legacy `neonShadowStyle` input: a plain drop shadow, no brand glow.
  shadow: {
    color: '#000000',
    offsetX: 0,
    offsetY: 1,
    blur: 3,
    spread: 2,
    opacity: 0.12,
  },
  typography: webTypography,
  text,
  spacing,
  sizes,
  elevation: lightElevation,
  overlayMenu,
};

export const darkTheme: GochaTheme = {
  mode: 'dark',
  colors: darkColors,
  radius: 0,
  radii,
  shadow: {
    color: '#000000',
    offsetX: 0,
    offsetY: 1,
    blur: 3,
    spread: 2,
    opacity: 0.5,
  },
  typography: webTypography,
  text,
  spacing,
  sizes,
  elevation: darkElevation,
  overlayMenu,
};

export function themeForMode(mode: ThemeMode): GochaTheme {
  return mode === 'dark' ? darkTheme : lightTheme;
}
