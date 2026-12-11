import { hydrateMemoryKv, memoryKvGet, memoryKvRemove, memoryKvSet } from '../accounts/memoryKv';

/**
 * The app language last chosen on this device (device test fixes). The
 * account's language lives on the server (`user.language`), which the app
 * only knows after `/api/me`; this copy lets the first frame of a cold start
 * use the chosen language and direction instead of the device language.
 * Written whenever the account's language is known or the person picks one.
 */
export const LANGUAGE_STORAGE_KEY = 'gocha.language.v1';

/**
 * The layout direction a reload was last started for ('rtl' | 'ltr'). If the
 * app comes back still in the other direction, it asks for a manual restart
 * instead of reloading again.
 */
export const DIRECTION_RELOAD_KEY = 'gocha.direction.reload.v1';

export function hydrateStoredLanguage(): Promise<void> {
  return hydrateMemoryKv([LANGUAGE_STORAGE_KEY, DIRECTION_RELOAD_KEY]);
}

export function readStoredLanguage(): string | null {
  return memoryKvGet(LANGUAGE_STORAGE_KEY);
}

export function writeStoredLanguage(code: string): void {
  if (memoryKvGet(LANGUAGE_STORAGE_KEY) !== code) {
    memoryKvSet(LANGUAGE_STORAGE_KEY, code);
  }
}

export function readDirectionReload(): 'rtl' | 'ltr' | null {
  const value = memoryKvGet(DIRECTION_RELOAD_KEY);
  return value === 'rtl' || value === 'ltr' ? value : null;
}

export function writeDirectionReload(direction: 'rtl' | 'ltr' | null): void {
  if (direction === null) {
    if (memoryKvGet(DIRECTION_RELOAD_KEY) !== null) {
      memoryKvRemove(DIRECTION_RELOAD_KEY);
    }
    return;
  }
  memoryKvSet(DIRECTION_RELOAD_KEY, direction);
}
