import { Appearance } from 'react-native';

import { hydrateMemoryKv, memoryKvGet, memoryKvSet } from '../accounts/memoryKv';
import { darkColors, lightColors, type ThemeMode } from './palette';

// One theme per device, not per account: it also styles the sign-in screens,
// where no account is active yet.
// Only Settings → Appearance writes this key, so a missing key means the
// person never chose. Keep the key name: saved choices from older versions
// ('dark' or 'light') must keep working; 'system' is new.
export const THEME_STORAGE_KEY = 'gocha.theme.mode.v1';
const STORAGE_KEY = THEME_STORAGE_KEY;

/**
 * What the person chose in Settings → Appearance (device test fixes):
 * follow the device, or always light, or always dark.
 */
export type ThemePreference = 'system' | 'light' | 'dark';

/**
 * The theme for people who never chose one.
 *
 * OPEN OWNER DECISION: 'system' (follow the phone, what PR #106 chose) or
 * 'light'. Before this change the default was dark. Change only this line;
 * `web/index.html` reads the same default (keep them in step).
 */
export const DEFAULT_THEME_PREFERENCE: ThemePreference = 'system';

/**
 * Preference for a stored value. Saved 'dark' and 'light' (every version
 * since 1.0 wrote one of these) are kept; nothing saved, or anything else,
 * gives DEFAULT_THEME_PREFERENCE.
 */
export function themePreferenceFromStored(value: string | null | undefined): ThemePreference {
  if (value === 'dark' || value === 'light' || value === 'system') {
    return value;
  }
  return DEFAULT_THEME_PREFERENCE;
}

/** The theme to draw: the preference, or the device's scheme for 'system' (light when unknown). */
export function resolveThemeMode(
  preference: ThemePreference,
  systemScheme: string | null | undefined,
): ThemeMode {
  if (preference === 'system') {
    return systemScheme === 'dark' ? 'dark' : 'light';
  }
  return preference;
}

/** Loads the saved theme from disk on native; call before ThemeProvider mounts. */
export function hydrateStoredThemeMode(): Promise<void> {
  return hydrateMemoryKv([STORAGE_KEY]);
}

export function readStoredThemePreference(): ThemePreference {
  return themePreferenceFromStored(memoryKvGet(STORAGE_KEY));
}

/** The theme to draw right now, for code above ThemeProvider. */
export function readStoredThemeMode(): ThemeMode {
  return resolveThemeMode(readStoredThemePreference(), Appearance.getColorScheme());
}

export function writeStoredThemePreference(preference: ThemePreference): void {
  memoryKvSet(STORAGE_KEY, preference);
}

export function applyWebThemeShell(mode: ThemeMode): void {
  if (typeof document === 'undefined') {
    return;
  }

  const background = mode === 'dark' ? darkColors.background : lightColors.background;
  document.documentElement.style.backgroundColor = background;
  document.body.style.backgroundColor = background;

  const root = document.getElementById('root');
  if (root) {
    root.style.backgroundColor = background;
  }

  const meta = document.querySelector('meta[name="theme-color"]');
  if (meta) {
    meta.setAttribute('content', background);
  }
}
