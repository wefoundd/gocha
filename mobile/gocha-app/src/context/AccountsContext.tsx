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
import { AppState } from 'react-native';

import {
  isStoredAccountsUnread,
  readActiveAccountId,
  retryStoredAccountsRead,
  subscribeToRecoveredAccounts,
  readStoredAccounts,
  mergeLinkedAccounts,
  updateStoredAccountDeviceToken,
  updateStoredAccountProfile,
  writeActiveAccountId,
  writeStoredAccounts,
  type StoredAccount,
} from '../accounts/accountStore';
import { installTokenRotation, subscribeToRotatedAccounts } from '../accounts/tokenRotation';
import {
  ApiError,
  fetchLinkedAccounts,
  linkAccount as apiLinkAccount,
  setActiveDeviceToken,
  switchSession,
  unlinkAccount as apiUnlinkAccount,
} from '../api/client';
import { registerPushToken, watchPushToken } from '../push/pushRegistration';
import { forgetsAccountAfterFailedSwitch } from '../accounts/switchFailure';
import { endCallsBeforeSessionChange } from '../calls/callEvents';

type AccountsContextValue = {
  accounts: StoredAccount[];
  activeAccountId: number | null;
  isAddingAccount: boolean;
  beginAddAccount: () => void;
  cancelAddAccount: () => void;
  registerAccount: (account: StoredAccount) => void;
  /**
   * `promptSignIn` opens the add-account sign-in when the account was only
   * linked on another device and has no token here. Use it for taps.
   * `keepOnFailure` never drops the saved account when the switch is refused
   * (chat links).
   */
  switchAccount: (
    userId: number,
    options?: { promptSignIn?: boolean; keepOnFailure?: boolean },
  ) => Promise<boolean>;
  adoptActiveAccount: (userId: number) => void;
  removeAccount: (userId: number) => void;
  /** Drops an account from the saved list only; the active account and token are untouched. */
  forgetAccount: (userId: number) => void;
  unlinkAccount: (userId: number) => Promise<void>;
  persistAccountLink: (counterpartDeviceToken: string) => Promise<void>;
  completeAddAccount: () => void;
  hydrateLinkedAccounts: (current?: StoredAccount | null) => Promise<void>;
  patchAccountDeviceToken: (userId: number, deviceToken: string) => void;
  syncAccountProfile: (
    userId: number,
    profile: Pick<StoredAccount, 'displayName' | 'avatarUrl' | 'label'>,
  ) => void;
};

const AccountsContext = createContext<AccountsContextValue | null>(null);

export function AccountsProvider({ children }: { children: ReactNode }) {
  const [accounts, setAccounts] = useState<StoredAccount[]>(() => readStoredAccounts());
  const [activeAccountId, setActiveAccountId] = useState<number | null>(() => {
    const storedAccounts = readStoredAccounts();
    const id = readActiveAccountId();
    if (id === null) {
      setActiveDeviceToken(null);
      return null;
    }
    const match = storedAccounts.find((entry) => entry.userId === id);
    setActiveDeviceToken(match?.deviceToken || null);
    return id;
  });
  const [isAddingAccount, setIsAddingAccount] = useState(false);

  const applyActiveToken = useCallback((userId: number | null, list: StoredAccount[]) => {
    if (userId === null) {
      setActiveDeviceToken(null);
      return;
    }
    const match = list.find((entry) => entry.userId === userId);
    setActiveDeviceToken(match?.deviceToken || null);
  }, []);

  useEffect(() => {
    applyActiveToken(activeAccountId, accounts);
  }, [activeAccountId, accounts, applyActiveToken]);

  // Silent token rotation writes the store itself; mirror the result here.
  useEffect(() => {
    installTokenRotation();
    return subscribeToRotatedAccounts((next) => setAccounts(next));
  }, []);

  // Push: this device's token is registered for every signed-in account, with
  // that account's own token (from the store, so a rotated one is used). With
  // no push provider (Firebase is not set up yet) neither does anything.
  useEffect(() => watchPushToken(() => readStoredAccounts()), []);
  useEffect(() => {
    void registerPushToken(readStoredAccounts());
  }, [accounts]);

  // The Keychain could not be read at launch. Keep trying while the app is
  // open and whenever it comes to the foreground, and show the saved accounts
  // as soon as they are readable.
  useEffect(() => {
    const unsubscribe = subscribeToRecoveredAccounts(() => {
      const recovered = readStoredAccounts();
      const activeId = readActiveAccountId() ?? recovered[0]?.userId ?? null;
      setActiveDeviceToken(
        recovered.find((entry) => entry.userId === activeId)?.deviceToken || null,
      );
      setAccounts(recovered);
      setActiveAccountId(activeId);
    });
    if (!isStoredAccountsUnread()) {
      return unsubscribe;
    }

    let timer: ReturnType<typeof setTimeout> | null = null;
    let attempt = 0;
    let stopped = false;
    const retry = () => {
      if (timer) {
        clearTimeout(timer);
        timer = null;
      }
      void retryStoredAccountsRead().then((read) => {
        if (read || stopped) {
          return;
        }
        attempt += 1;
        timer = setTimeout(retry, Math.min(60_000, 2000 * 2 ** Math.min(attempt, 5)));
      });
    };
    const appState = AppState.addEventListener('change', (state) => {
      if (state === 'active' && isStoredAccountsUnread()) {
        attempt = 0;
        retry();
      }
    });
    retry();

    return () => {
      stopped = true;
      if (timer) {
        clearTimeout(timer);
      }
      appState.remove();
      unsubscribe();
    };
  }, []);

  const replaceAccounts = useCallback((next: StoredAccount[]) => {
    writeStoredAccounts(next);
    setAccounts(next);
    return next;
  }, []);

  // Every writer below starts from the store, never from React state: token
  // rotation updates the store first, and a list rebuilt from an older render
  // would write a retired token back over its successor.
  const forgetAccount = useCallback(
    (userId: number) => {
      replaceAccounts(readStoredAccounts().filter((entry) => entry.userId !== userId));
    },
    [replaceAccounts],
  );

  const registerAccount = useCallback(
    (account: StoredAccount) => {
      const without = readStoredAccounts().filter((entry) => entry.userId !== account.userId);
      replaceAccounts([...without, account]);
      setActiveAccountId(account.userId);
      writeActiveAccountId(account.userId);
      setActiveDeviceToken(account.deviceToken || null);
    },
    [replaceAccounts],
  );

  const hydrateLinkedAccounts = useCallback(
    async (current?: StoredAccount | null) => {
      try {
        const linked = await fetchLinkedAccounts();
        replaceAccounts(mergeLinkedAccounts(readStoredAccounts(), linked, current));
      } catch {
        // Keep the locally stored accounts if the network call fails.
      }
    },
    [replaceAccounts],
  );

  const persistAccountLink = useCallback(
    async (counterpartDeviceToken: string) => {
      const linked = await apiLinkAccount(counterpartDeviceToken);
      replaceAccounts(mergeLinkedAccounts(readStoredAccounts(), linked));
    },
    [replaceAccounts],
  );

  const removeAccount = useCallback(
    (userId: number) => {
      // From the store, not this render's list: a token rotated a moment ago
      // must not be written back as its retired predecessor.
      const remaining = readStoredAccounts().filter((entry) => entry.userId !== userId);
      replaceAccounts(remaining);

      if (activeAccountId === userId) {
        const nextActive = remaining[0]?.userId ?? null;
        setActiveAccountId(nextActive);
        writeActiveAccountId(nextActive);
        if (nextActive === null) {
          setActiveDeviceToken(null);
        } else {
          const match = remaining.find((entry) => entry.userId === nextActive);
          setActiveDeviceToken(match?.deviceToken || null);
        }
      }
    },
    [activeAccountId, replaceAccounts],
  );

  const unlinkAccount = useCallback(
    async (userId: number) => {
      await apiUnlinkAccount(userId);
      removeAccount(userId);
    },
    [removeAccount],
  );

  const performSwitch = useCallback(
    async (
      userId: number,
      options?: { promptSignIn?: boolean; keepOnFailure?: boolean },
    ): Promise<boolean> => {
      // The store has the current token even if it was rotated since this render.
      const match =
        readStoredAccounts().find((entry) => entry.userId === userId) ??
        accounts.find((entry) => entry.userId === userId);
      if (!match) {
        return false;
      }
      // A call belongs to the account that is active now: hang it up first.
      if (userId !== activeAccountId) {
        await endCallsBeforeSessionChange();
      }

      try {
        const payload = await switchSession(
          match.deviceToken
            ? { deviceToken: match.deviceToken, userId }
            : { userId },
        );
        setAccounts(() => updateStoredAccountDeviceToken(userId, payload.deviceToken));
        setActiveAccountId(userId);
        writeActiveAccountId(userId);
        setActiveDeviceToken(payload.deviceToken);
        return true;
      } catch (error) {
        if (error instanceof ApiError && error.body.code === 'DEVICE_TOKEN_REQUIRED') {
          // Linked on another device, never signed in on this one. Keep it
          // in the list; switching needs a sign-in here first.
          if (options?.promptSignIn) {
            setIsAddingAccount(true);
          }
          return false;
        }
        if (forgetsAccountAfterFailedSwitch(error, options)) {
          removeAccount(userId);
        }
        return false;
      }
    },
    [accounts, activeAccountId, removeAccount],
  );

  // One switch at a time. Each /auth/switch call issues a token, so a second
  // tap must not send a second request: the same account joins the switch
  // already running, any other account waits for the next tap.
  const switchInFlight = useRef<{ userId: number; done: Promise<boolean> } | null>(null);

  const switchAccount = useCallback(
    (userId: number, options?: { promptSignIn?: boolean; keepOnFailure?: boolean }): Promise<boolean> => {
      const running = switchInFlight.current;
      if (running) {
        return running.userId === userId ? running.done : Promise.resolve(false);
      }
      const done = performSwitch(userId, options).finally(() => {
        if (switchInFlight.current?.done === done) {
          switchInFlight.current = null;
        }
      });
      switchInFlight.current = { userId, done };
      return done;
    },
    [performSwitch],
  );

  const adoptActiveAccount = useCallback((userId: number) => {
    setActiveAccountId((current) => {
      if (current === userId) {
        return current;
      }
      writeActiveAccountId(userId);
      return userId;
    });
  }, []);

  const patchAccountDeviceToken = useCallback((userId: number, deviceToken: string) => {
    setAccounts(() => updateStoredAccountDeviceToken(userId, deviceToken));
    if (activeAccountId === userId) {
      setActiveDeviceToken(deviceToken);
    }
  }, [activeAccountId]);

  const syncAccountProfile = useCallback(
    (userId: number, profile: Pick<StoredAccount, 'displayName' | 'avatarUrl' | 'label'>) => {
      setAccounts((prev) => {
        const existing = prev.find((entry) => entry.userId === userId);
        if (!existing) {
          return prev;
        }
        if (
          existing.displayName === profile.displayName &&
          existing.avatarUrl === profile.avatarUrl &&
          existing.label === profile.label
        ) {
          return prev;
        }
        return updateStoredAccountProfile(userId, profile);
      });
    },
    [],
  );

  const beginAddAccount = useCallback(() => setIsAddingAccount(true), []);
  const cancelAddAccount = useCallback(() => setIsAddingAccount(false), []);
  const completeAddAccount = useCallback(() => setIsAddingAccount(false), []);

  const value = useMemo(
    () => ({
      accounts,
      activeAccountId,
      isAddingAccount,
      beginAddAccount,
      cancelAddAccount,
      registerAccount,
      switchAccount,
      adoptActiveAccount,
      removeAccount,
      forgetAccount,
      unlinkAccount,
      persistAccountLink,
      completeAddAccount,
      hydrateLinkedAccounts,
      patchAccountDeviceToken,
      syncAccountProfile,
    }),
    [
      forgetAccount,
      accounts,
      activeAccountId,
      isAddingAccount,
      beginAddAccount,
      cancelAddAccount,
      registerAccount,
      switchAccount,
      adoptActiveAccount,
      removeAccount,
      unlinkAccount,
      persistAccountLink,
      completeAddAccount,
      hydrateLinkedAccounts,
      patchAccountDeviceToken,
      syncAccountProfile,
    ],
  );

  return <AccountsContext.Provider value={value}>{children}</AccountsContext.Provider>;
}

export function useAccounts(): AccountsContextValue {
  const context = useContext(AccountsContext);
  if (!context) {
    throw new Error('useAccounts must be used within AccountsProvider');
  }
  return context;
}
