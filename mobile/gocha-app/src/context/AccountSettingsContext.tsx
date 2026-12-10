import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useRef,
  useState,
  type ReactNode,
} from 'react';

import {
  fetchAccountSettings,
  updateAccountSettings,
  type AccountSettings,
  type AccountSettingsPatch,
} from '../api/client';
import {
  ACCOUNT_SCOPED_KEYS,
  readAccountScoped,
  writeAccountScoped,
} from '../chat/accountScopedKv';
import { useAuth } from './AuthContext';

/**
 * The signed-in account's privacy and notification settings (1A-11). The
 * server owns them: it enforces read receipts and push (1A-08) reads the
 * notification preferences. This keeps a copy per account on the device so
 * Settings shows the saved values at once, loads the server copy whenever the
 * active account changes, and saves changes optimistically, undoing them if
 * the request fails.
 */

export const DEFAULT_ACCOUNT_SETTINGS: AccountSettings = {
  privacy: { readReceipts: true, discoverable: false },
  notifications: { messages: true, previews: true, sound: true },
};

type AccountSettingsContextValue = {
  /** Saved values, or the defaults (everything on) until the first load. */
  settings: AccountSettings;
  /** True once the server copy (or a device copy of it) is known. */
  loaded: boolean;
  /** Applies the change at once; throws, after undoing it, if saving fails. */
  updateSettings: (patch: AccountSettingsPatch) => Promise<void>;
};

const AccountSettingsContext = createContext<AccountSettingsContextValue | null>(null);

function mergeSettings(base: AccountSettings, patch: AccountSettingsPatch): AccountSettings {
  return {
    privacy: { ...base.privacy, ...patch.privacy },
    notifications: { ...base.notifications, ...patch.notifications },
  };
}

function readCachedSettings(userId: number | null): AccountSettings | null {
  try {
    const raw = readAccountScoped(ACCOUNT_SCOPED_KEYS.accountSettings, userId);
    const parsed = raw ? (JSON.parse(raw) as Partial<AccountSettings>) : null;
    if (!parsed || typeof parsed !== 'object') {
      return null;
    }
    return mergeSettings(DEFAULT_ACCOUNT_SETTINGS, {
      privacy: parsed.privacy,
      notifications: parsed.notifications,
    });
  } catch {
    return null;
  }
}

function writeCachedSettings(userId: number | null, settings: AccountSettings): void {
  writeAccountScoped(ACCOUNT_SCOPED_KEYS.accountSettings, userId, JSON.stringify(settings));
}

export function AccountSettingsProvider({ children }: { children: ReactNode }) {
  const { user } = useAuth();
  const userId = user?.id ?? null;
  const [settings, setSettings] = useState<AccountSettings | null>(() => readCachedSettings(userId));

  const userIdRef = useRef(userId);
  userIdRef.current = userId;
  // Last state the server confirmed; a failed save goes back to it.
  const confirmedRef = useRef<AccountSettings | null>(settings);
  // Only the newest save may set the state, so quick taps settle on the last answer.
  const saveSeqRef = useRef(0);

  useEffect(() => {
    const cached = readCachedSettings(userId);
    setSettings(cached);
    confirmedRef.current = cached;
    saveSeqRef.current += 1;
    if (userId === null) {
      return;
    }

    let active = true;
    fetchAccountSettings()
      .then((server) => {
        if (!active || userIdRef.current !== userId) {
          return;
        }
        confirmedRef.current = server;
        setSettings(server);
        writeCachedSettings(userId, server);
      })
      .catch(() => {
        // Offline or an older server: keep the device copy (or the defaults).
      });
    return () => {
      active = false;
    };
  }, [userId]);

  // Discoverability is also saved from Edit profile; keep the copy in step.
  const discoverable = user?.discoverable;
  useEffect(() => {
    if (discoverable === undefined) {
      return;
    }
    setSettings((current) =>
      current && current.privacy.discoverable !== discoverable
        ? mergeSettings(current, { privacy: { discoverable } })
        : current,
    );
  }, [discoverable]);

  const updateSettings = useCallback(async (patch: AccountSettingsPatch) => {
    const forUserId = userIdRef.current;
    if (forUserId === null) {
      return;
    }
    const seq = ++saveSeqRef.current;
    setSettings((current) => mergeSettings(current ?? DEFAULT_ACCOUNT_SETTINGS, patch));

    try {
      const saved = await updateAccountSettings(patch);
      if (userIdRef.current !== forUserId) {
        return;
      }
      confirmedRef.current = saved;
      writeCachedSettings(forUserId, saved);
      if (seq === saveSeqRef.current) {
        setSettings(saved);
      }
    } catch (error) {
      if (userIdRef.current === forUserId && seq === saveSeqRef.current) {
        setSettings(confirmedRef.current);
      }
      throw error;
    }
  }, []);

  const value = useMemo<AccountSettingsContextValue>(
    () => ({
      settings: settings ?? DEFAULT_ACCOUNT_SETTINGS,
      loaded: settings !== null,
      updateSettings,
    }),
    [settings, updateSettings],
  );

  return <AccountSettingsContext.Provider value={value}>{children}</AccountSettingsContext.Provider>;
}

export function useAccountSettings(): AccountSettingsContextValue {
  const context = useContext(AccountSettingsContext);
  if (!context) {
    throw new Error('useAccountSettings must be used within AccountSettingsProvider');
  }
  return context;
}
