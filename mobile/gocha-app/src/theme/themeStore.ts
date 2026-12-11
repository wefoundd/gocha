import { hydrateMemoryKv, memoryKvGet, memoryKvSet } from '../accounts/memoryKv';
import { darkColors, lightColors, type ThemeMode } from './palette';

// One theme per device, not per account: it also styles the sign-in screens,
// where no account is active yet.
// Only Settings → Appearance writes this key, so a missing key means the
// person never chose. Keep the key name: saved choices from older versions
// ('dark' or 'light') must keep working.
export const THEME_STORAGE_KEY = 'gocha.theme.mode.v1';
const STORAGE_KEY = THEME_STORAGE_KEY;

/**
 * Theme for a stored value. Light is the default (plan 6.1, task 2-01); only
 * an explicit saved 'dark' gives dark. Before 2.0 the default was dark, and
 * people who never touched the switch now get light.
 */
export function themeModeFromStored(value: string | null | undefined): ThemeMode {
  return value === 'dark' ? 'dark' : 'light';
}

/** Loads the saved theme from disk on native; call before ThemeProvider mounts. */
export function hydrateStoredThemeMode(): Promise<void> {
  return hydrateMemoryKv([STORAGE_KEY]);
}

export function readStoredThemeMode(): ThemeMode {
  return themeModeFromStored(memoryKvGet(STORAGE_KEY));
}

export function writeStoredThemeMode(mode: ThemeMode): void {
  memoryKvSet(STORAGE_KEY, mode);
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
