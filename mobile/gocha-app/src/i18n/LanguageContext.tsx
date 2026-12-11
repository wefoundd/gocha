import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useState,
  type ReactNode,
} from 'react';
import { I18nManager, Platform } from 'react-native';

import { useAuth } from '../context/AuthContext';
import { reloadApp } from './appReload';
import { DirectionScope } from './DirectionScope';
import { decideDirection, resolveAppLanguage } from './directionPolicy';
import {
  readDirectionReload,
  readStoredLanguage,
  writeDirectionReload,
  writeStoredLanguage,
} from './languageStore';
import {
  DEFAULT_LANGUAGE,
  detectLanguage,
  isRtlLanguage,
  LANGUAGE_OPTIONS,
  normalizeLanguage,
  type AppLanguageCode,
  type LanguageOption,
} from './languages';
import { translate, type StringKey } from './strings';

type LanguageContextValue = {
  language: AppLanguageCode;
  rtl: boolean;
  options: LanguageOption[];
  t: (key: StringKey) => string;
  setLanguage: (code: AppLanguageCode) => void;
  /**
   * Native only: the layout direction could not be switched by a reload in
   * this build; the language screen asks the person to restart Gocha.
   */
  restartForDirection: boolean;
};

const LanguageContext = createContext<LanguageContextValue | null>(null);

function applyDocumentLocale(code: AppLanguageCode): void {
  if (typeof document === 'undefined') {
    return;
  }
  document.documentElement.lang = code;
  document.documentElement.dir = isRtlLanguage(code) ? 'rtl' : 'ltr';
}

/** Gives the reader a moment to see the choice land before the bundle reloads. */
const DIRECTION_RELOAD_DELAY_MS = 600;

export function LanguageProvider({ children }: { children: ReactNode }) {
  const { user, loading } = useAuth();
  // The language last chosen on this device beats the device language, so a
  // cold start draws the chosen language (and direction) before /api/me.
  const [guestLanguage, setGuestLanguage] = useState<AppLanguageCode>(() =>
    resolveAppLanguage({
      userLanguage: null,
      savedLanguage: readStoredLanguage(),
      deviceLanguage: detectLanguage(),
    }),
  );
  const [restartForDirection, setRestartForDirection] = useState(false);

  const language = normalizeLanguage(user?.language) ?? guestLanguage ?? DEFAULT_LANGUAGE;
  const rtl = isRtlLanguage(language);

  // Remember the account's language on this device for the next cold start.
  useEffect(() => {
    const accountLanguage = normalizeLanguage(user?.language);
    if (accountLanguage) {
      writeStoredLanguage(accountLanguage);
      setGuestLanguage(accountLanguage);
    }
  }, [user?.language]);

  useEffect(() => {
    applyDocumentLocale(language);
  }, [language]);

  // Native layout direction: switch it (and reload) only once the language
  // is settled, and only when it really differs from this run's direction.
  useEffect(() => {
    if (Platform.OS === 'web') {
      return undefined;
    }
    const decision = decideDirection({
      language,
      nativeRtl: I18nManager.isRTL,
      settled: !loading,
      reloadStartedFor: readDirectionReload(),
    });
    if (decision.action === 'none') {
      if (decision.clearReloadMark) {
        writeDirectionReload(null);
      }
      setRestartForDirection(false);
      return undefined;
    }
    const wantRtl = decision.direction === 'rtl';
    try {
      I18nManager.allowRTL(wantRtl);
      I18nManager.forceRTL(wantRtl);
    } catch {
      // Saved for the next start at worst.
    }
    if (decision.action === 'prompt') {
      setRestartForDirection(true);
      return undefined;
    }
    writeDirectionReload(decision.direction);
    const timer = setTimeout(() => {
      if (!reloadApp('layout direction changed')) {
        setRestartForDirection(true);
      }
    }, DIRECTION_RELOAD_DELAY_MS);
    return () => clearTimeout(timer);
  }, [language, loading]);

  const setLanguage = useCallback((code: AppLanguageCode) => {
    const next = normalizeLanguage(code) ?? DEFAULT_LANGUAGE;
    writeStoredLanguage(next);
    setGuestLanguage(next);
  }, []);

  const t = useCallback((key: StringKey) => translate(language, key), [language]);

  const value = useMemo(
    () => ({
      language,
      rtl,
      options: LANGUAGE_OPTIONS,
      t,
      setLanguage,
      restartForDirection,
    }),
    [language, rtl, t, setLanguage, restartForDirection],
  );

  return (
    <LanguageContext.Provider value={value}>
      <DirectionScope rtl={rtl}>{children}</DirectionScope>
    </LanguageContext.Provider>
  );
}

/**
 * English, for a screen rendered outside the provider (isolated tests). The
 * app always mounts `LanguageProvider` above every screen.
 */
const FALLBACK_LANGUAGE: LanguageContextValue = {
  language: DEFAULT_LANGUAGE,
  rtl: false,
  options: LANGUAGE_OPTIONS,
  t: (key) => translate(DEFAULT_LANGUAGE, key),
  setLanguage: () => undefined,
  restartForDirection: false,
};

export function useLanguage(): LanguageContextValue {
  return useContext(LanguageContext) ?? FALLBACK_LANGUAGE;
}
