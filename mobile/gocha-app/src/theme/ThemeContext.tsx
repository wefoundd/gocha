import React, {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useState,
  type ReactNode,
} from 'react';

import {
  darkTheme,
  lightTheme,
  type GochaTheme,
  type ThemeMode,
} from './tokens';
import { subscribeToMemoryKvRecovery } from '../accounts/memoryKv';
import {
  applyWebThemeShell,
  readStoredThemeMode,
  THEME_STORAGE_KEY,
  writeStoredThemeMode,
} from './themeStore';

type ThemeContextValue = {
  theme: GochaTheme;
  mode: ThemeMode;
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
  const [mode, setModeState] = useState<ThemeMode>(
    () => initialMode ?? readStoredThemeMode(),
  );

  const setMode = useCallback(
    (next: ThemeMode) => {
      setModeState(next);
      if (!scoped) {
        writeStoredThemeMode(next);
        applyWebThemeShell(next);
      }
    },
    [scoped],
  );

  const toggleMode = useCallback(() => {
    setModeState((current) => {
      const next = current === 'dark' ? 'light' : 'dark';
      if (!scoped) {
        writeStoredThemeMode(next);
        applyWebThemeShell(next);
      }
      return next;
    });
  }, [scoped]);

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
        setModeState(readStoredThemeMode());
      }
    });
  }, [scoped]);

  const value = useMemo<ThemeContextValue>(() => {
    const theme = mode === 'dark' ? darkTheme : lightTheme;
    return {
      theme,
      mode,
      setMode,
      toggleMode,
    };
  }, [mode, setMode, toggleMode]);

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
