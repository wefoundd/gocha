import { hydrateMemoryKv, memoryKvGet, memoryKvSet } from '../accounts/memoryKv';
import { darkColors, lightColors, type ThemeMode } from './palette';

// One theme per device, not per account: it also styles the sign-in screens,
// where no account is active yet.
const STORAGE_KEY = 'gocha.theme.mode.v1';

/** Loads the saved theme from disk on native; call before ThemeProvider mounts. */
export function hydrateStoredThemeMode(): Promise<void> {
  return hydrateMemoryKv([STORAGE_KEY]);
}

export function readStoredThemeMode(): ThemeMode {
  return memoryKvGet(STORAGE_KEY) === 'light' ? 'light' : 'dark';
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
