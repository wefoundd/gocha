import React, {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useState,
  type ReactNode,
} from 'react';
import { useColorScheme } from 'react-native';

import {
  darkTheme,
  lightTheme,
  type GochaTheme,
  type ThemeMode,
} from './tokens';
import { subscribeToMemoryKvRecovery } from '../accounts/memoryKv';
import {
  applyWebThemeShell,
  readStoredThemePreference,
  resolveThemeMode,
  THEME_STORAGE_KEY,
  writeStoredThemePreference,
  type ThemePreference,
} from './themeStore';

type ThemeContextValue = {
  theme: GochaTheme;
  /** The theme being drawn. */
  mode: ThemeMode;
  /** Settings → Appearance: System (default), Light or Dark. */
  preference: ThemePreference;
  setPreference: (preference: ThemePreference) => void;
  /** Picks Light or Dark explicitly. */
  setMode: (mode: ThemeMode) => void;
  toggleMode: () => void;
};

const ThemeContext = createContext<ThemeContextValue | null>(null);

/**
 * App theme. With `initialMode` it is a scoped preview (component gallery,
 * tests): it starts in that mode and never saves the choice or repaints the
 * web page behind the app.
 */
export function ThemeProvider({
  children,
  initialMode,
}: {
  children: ReactNode;
  initialMode?: ThemeMode;
}) {
  const scoped = initialMode !== undefined;
  const [preference, setPreferenceState] = useState<ThemePreference>(
    () => initialMode ?? readStoredThemePreference(),
  );
  // Follows the device's light / dark setting while the preference is 'system'.
  const systemScheme = useColorScheme();
  const mode = resolveThemeMode(preference, systemScheme);

  const setPreference = useCallback(
    (next: ThemePreference) => {
      setPreferenceState(next);
      if (!scoped) {
        writeStoredThemePreference(next);
      }
    },
    [scoped],
  );

  const setMode = useCallback((next: ThemeMode) => setPreference(next), [setPreference]);

  const toggleMode = useCallback(() => {
    setPreference(mode === 'dark' ? 'light' : 'dark');
  }, [mode, setPreference]);

  useEffect(() => {
    if (!scoped) {
      applyWebThemeShell(mode);
    }
  }, [mode, scoped]);

  // Native: if the saved choice could not be read at launch and is read
  // later, follow it instead of staying on the default.
  useEffect(() => {
    if (scoped) {
      return undefined;
    }
    return subscribeToMemoryKvRecovery((key) => {
      if (key === THEME_STORAGE_KEY) {
        setPreferenceState(readStoredThemePreference());
      }
    });
  }, [scoped]);

  const value = useMemo<ThemeContextValue>(() => {
    const theme = mode === 'dark' ? darkTheme : lightTheme;
    return {
      theme,
      mode,
      preference,
      setPreference,
      setMode,
      toggleMode,
    };
  }, [mode, preference, setPreference, setMode, toggleMode]);

  return (
    <ThemeContext.Provider value={value}>{children}</ThemeContext.Provider>
  );
}

export function useGochaTheme(): ThemeContextValue {
  const ctx = useContext(ThemeContext);
  if (!ctx) {
    throw new Error('useGochaTheme must be used within ThemeProvider');
  }
  return ctx;
}

export function useThemeStyles<T>(factory: (theme: GochaTheme) => T): T {
  const { theme } = useGochaTheme();
  return useMemo(() => factory(theme), [factory, theme]);
}
