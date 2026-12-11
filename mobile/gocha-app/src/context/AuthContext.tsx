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
  clearAllStoredAccounts,
  readStoredAccounts,
  subscribeToRecoveredAccounts,
} from '../accounts/accountStore';
import { clearAccountState } from '../chat/accountScopedKv';
import { endCallsBeforeSessionChange } from '../calls/callEvents';
import {
  ApiError,
  acceptTerms as apiAcceptTerms,
  completeOnboarding,
  deleteAccount as apiDeleteAccount,
  fetchCurrentUser,
  getActiveDeviceToken,
  issueDeviceToken,
  clearSession,
  loginWithReviewPassword,
  logout as apiLogout,
  primeCsrfCookie,
  requestOtp,
  resetAppMetaCache,
  resetCsrfPrimed,
  setActiveDeviceToken,
  updateAiConsent as apiUpdateAiConsent,
  deferAiConsent as apiDeferAiConsent,
  updateLanguage as apiUpdateLanguage,
  updateProfile as apiUpdateProfile,
  uploadAvatar,
  verifyOtp,
  type AuthUser,
  type OtpAuthMode,
} from '../api/client';
import { isWebClient } from '../utils/isWebClient';
import { aiConsentWordingVersion } from '../auth/aiConsent';
import { useAccounts } from './AccountsContext';

type AuthContextValue = {
  user: AuthUser | null;
  loading: boolean;
  error: string | null;
  clearError: () => void;
  refresh: () => Promise<void>;
  verifyWithOtp: (
    identifier: string,
    code: string,
    mode: OtpAuthMode,
    options?: {
      channel?: 'email' | 'phone';
      firebaseIdToken?: string;
      language?: string;
      country?: string | null;
    },
  ) => Promise<void>;
  requestAuthCode: (
    identifier: string,
    mode: OtpAuthMode,
    options?: { channel?: 'email' | 'phone' },
  ) => Promise<{ resendAvailableInSeconds: number }>;
  signInWithReviewPassword: (email: string, password: string) => Promise<void>;
  /** Permanently deletes the signed-in account, then signs out of it. */
  deleteAccount: () => Promise<'auth' | 'switched'>;
  /** Records the Terms agreement and/or the AI choice from the consent screen. */
  completeConsent: (input: { acceptTerms: boolean; aiEnabled: boolean | null }) => Promise<void>;
  setAiFeaturesEnabled: (enabled: boolean) => Promise<void>;
  /** Agree on the sheet that asks again after the AI wording changed (4-02). */
  agreeToAiConsentUpdate: () => Promise<void>;
  /** Not now on that sheet: keeps what the user had and stops the sheet. */
  deferAiConsentUpdate: () => Promise<void>;
  finishOnboarding: (input: {
    displayName: string;
    username?: string;
    status?: string;
    bio?: string;
    phone?: string;
    discoverable: boolean;
  }) => Promise<void>;
  updateProfile: (input: {
    displayName: string;
    status?: string;
    bio?: string;
    phone?: string;
    discoverable: boolean;
  }) => Promise<void>;
  uploadProfileAvatar: (file: Blob, filename?: string) => Promise<void>;
  updateLanguage: (language: string) => Promise<void>;
  signOut: () => Promise<'auth' | 'switched'>;
};

const AuthContext = createContext<AuthContextValue | null>(null);

function isAuthFailure(error: unknown): boolean {
  return (
    error instanceof ApiError &&
    (error.status === 401 ||
      error.status === 419 ||
      error.body.code === 'UNAUTHENTICATED' ||
      error.body.code === 'CSRF_MISMATCH')
  );
}

export function AuthProvider({ children }: { children: ReactNode }) {
  const {
    accounts,
    activeAccountId,
    adoptActiveAccount,
    removeAccount,
    forgetAccount,
    patchAccountDeviceToken,
    registerAccount,
    switchAccount,
    syncAccountProfile,
    persistAccountLink,
    hydrateLinkedAccounts,
    isAddingAccount,
    completeAddAccount,
  } = useAccounts();
  const [user, setUser] = useState<AuthUser | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const hasBootstrapped = useRef(false);
  const signingOutRef = useRef(false);
  const userRef = useRef<AuthUser | null>(null);
  const activeAccountIdRef = useRef(activeAccountId);
  const adoptActiveAccountRef = useRef(adoptActiveAccount);
  const removeAccountRef = useRef(removeAccount);
  const syncAccountProfileRef = useRef(syncAccountProfile);

  userRef.current = user;
  activeAccountIdRef.current = activeAccountId;
  adoptActiveAccountRef.current = adoptActiveAccount;
  removeAccountRef.current = removeAccount;
  syncAccountProfileRef.current = syncAccountProfile;

  const syncUserToStoredAccount = useCallback((nextUser: AuthUser) => {
    syncAccountProfileRef.current(nextUser.id, {
      displayName: nextUser.displayName,
      avatarUrl: nextUser.avatarUrl,
      label: nextUser.email ?? nextUser.phone ?? 'This device',
    });
  }, []);

  const refresh = useCallback(async (options?: { background?: boolean }) => {
    const background = options?.background ?? false;
    if (!background) {
      setLoading(true);
    }

    try {
      const hadToken = getActiveDeviceToken();
      const storedAccounts = readStoredAccounts();
      const liveSession = Boolean(userRef.current || hadToken || storedAccounts.length > 0);
      if (!liveSession) {
        await clearSession();
        setActiveDeviceToken(null);
        await primeCsrfCookie();

        const orphanUser = await fetchCurrentUser();
        if (orphanUser) {
          await clearSession();
          await primeCsrfCookie();
        }

        setUser(null);
        setError(null);
        return;
      }

      const nextUser = await fetchCurrentUser();

      if (nextUser) {
        setUser(nextUser);
        setError(null);
        syncUserToStoredAccount(nextUser);

        // The session decides who is authenticated on web. If the locally
        // stored active account claims a different user, adopt the session
        // identity so the UI never claims to be one user while requests run
        // as another.
        // The bearer belongs to the locally active account. If the session is
        // someone else, that token must not be saved on the session user's
        // entry: a switch presents it as proof of that account.
        const sessionIsActiveAccount =
          activeAccountIdRef.current === null || activeAccountIdRef.current === nextUser.id;
        if (!sessionIsActiveAccount) {
          adoptActiveAccountRef.current(nextUser.id);
        }

        if (!getActiveDeviceToken()) {
          try {
            const tokenPayload = await issueDeviceToken();
            patchAccountDeviceToken(nextUser.id, tokenPayload.deviceToken);
          } catch {
            // Session cookie auth may still work for stateful API requests.
          }
        }
        const savedToken =
          readStoredAccounts().find((entry) => entry.userId === nextUser.id)?.deviceToken ?? '';
        await hydrateLinkedAccounts({
          userId: nextUser.id,
          label: nextUser.email ?? nextUser.phone ?? 'This device',
          displayName: nextUser.displayName,
          avatarUrl: nextUser.avatarUrl,
          deviceToken: sessionIsActiveAccount ? getActiveDeviceToken() ?? savedToken : savedToken,
          primaryLoginChannel: nextUser.primaryLoginChannel,
        });
        return;
      }

      if (userRef.current) {
        setUser(userRef.current);
        setError(null);
        return;
      }

      setUser(null);
      if (hadToken && activeAccountIdRef.current !== null) {
        removeAccountRef.current(activeAccountIdRef.current);
      }
      setError(null);
    } catch (err) {
      if (userRef.current) {
        setUser(userRef.current);
        setError(err instanceof ApiError ? err.message : 'Could not refresh your session.');
      } else if (isAuthFailure(err)) {
        setUser(null);
        if (activeAccountIdRef.current !== null) {
          removeAccountRef.current(activeAccountIdRef.current);
        }
        setError(null);
      } else {
        setError(err instanceof ApiError ? err.message : 'Could not refresh your session.');
      }
    } finally {
      if (!background) {
        setLoading(false);
      }
    }
  }, [patchAccountDeviceToken, syncUserToStoredAccount, hydrateLinkedAccounts]);

  const refreshRef = useRef(refresh);
  refreshRef.current = refresh;

  useEffect(() => {
    if (!hasBootstrapped.current) {
      hasBootstrapped.current = true;
      void refreshRef.current({ background: false });
      return;
    }

    if (signingOutRef.current) {
      return;
    }

    void refreshRef.current({ background: true });
  }, [activeAccountId]);

  // Saved accounts that could not be read at launch became readable: check
  // the session again now that there is a token to check it with.
  useEffect(
    () =>
      subscribeToRecoveredAccounts(() => {
        setTimeout(() => {
          if (!signingOutRef.current) {
            void refreshRef.current({ background: userRef.current !== null });
          }
        }, 0);
      }),
    [],
  );

  const clearError = useCallback(() => setError(null), []);

  const requestAuthCode = useCallback(
    async (
      identifier: string,
      mode: OtpAuthMode,
      options?: { channel?: 'email' | 'phone' },
    ) => {
      const payload = await requestOtp(identifier, mode, options);
      return { resendAvailableInSeconds: payload.resendAvailableInSeconds };
    },
    [],
  );

  const finishAccountSignIn = useCallback(
    async (payload: {
      user: AuthUser;
      account: { id: number; label: string; displayName: string; avatarUrl: string | null; primaryLoginChannel: string };
      deviceToken: string;
    }) => {
      const origin = isAddingAccount
        ? accounts.find((entry) => entry.userId !== payload.account.id)
        : null;
      const counterpartToken = origin?.deviceToken || null;

      registerAccount({
        userId: payload.account.id,
        label: payload.account.label,
        displayName: payload.account.displayName,
        avatarUrl: payload.account.avatarUrl,
        deviceToken: payload.deviceToken,
        primaryLoginChannel: payload.account.primaryLoginChannel,
      });
      setUser(payload.user);
      setError(null);
      syncUserToStoredAccount(payload.user);

      try {
        if (counterpartToken) {
          try {
            await persistAccountLink(counterpartToken);
          } catch {
            // Server-side link during OTP/review login is the source of truth.
          }
        }

        await hydrateLinkedAccounts({
          userId: payload.account.id,
          label: payload.account.label,
          displayName: payload.account.displayName,
          avatarUrl: payload.account.avatarUrl,
          deviceToken: payload.deviceToken,
          primaryLoginChannel: payload.account.primaryLoginChannel,
        });
      } finally {
        if (isAddingAccount) {
          completeAddAccount();
        }
      }
    },
    [
      accounts,
      hydrateLinkedAccounts,
      isAddingAccount,
      completeAddAccount,
      persistAccountLink,
      registerAccount,
      syncUserToStoredAccount,
    ],
  );

  const signInWithReviewPassword = useCallback(
    async (email: string, password: string) => {
      const payload = await loginWithReviewPassword(email, password, {
        linkCurrentAccount: isAddingAccount,
      });
      if (!payload.account || !payload.deviceToken) {
        throw new Error('Could not finish sign-in.');
      }
      await finishAccountSignIn({
        user: payload.user,
        account: payload.account,
        deviceToken: payload.deviceToken,
      });
    },
    [finishAccountSignIn, isAddingAccount],
  );

  const verifyWithOtp = useCallback(
    async (
      identifier: string,
      code: string,
      mode: OtpAuthMode,
      options?: {
        channel?: 'email' | 'phone';
        firebaseIdToken?: string;
        language?: string;
        country?: string | null;
      },
    ) => {
      const payload = await verifyOtp(identifier, code, mode, {
        ...options,
        linkCurrentAccount: isAddingAccount,
      });
      if (mode === 'link') {
        setUser(payload.user);
        setError(null);
        syncUserToStoredAccount(payload.user);
        return;
      }
      if (!payload.account || !payload.deviceToken) {
        throw new Error('Could not finish sign-in.');
      }
      await finishAccountSignIn({
        user: payload.user,
        account: payload.account,
        deviceToken: payload.deviceToken,
      });
    },
    [finishAccountSignIn, isAddingAccount, syncUserToStoredAccount],
  );

  const finishOnboarding = useCallback(
    async (input: {
      displayName: string;
      username?: string;
      status?: string;
      bio?: string;
      phone?: string;
      discoverable: boolean;
    }) => {
      const nextUser = await completeOnboarding(input);
      setUser(nextUser);
      syncUserToStoredAccount(nextUser);
    },
    [syncUserToStoredAccount],
  );

  const updateProfile = useCallback(
    async (input: {
      displayName: string;
      status?: string;
      bio?: string;
      phone?: string;
      discoverable: boolean;
    }) => {
      const nextUser = await apiUpdateProfile(input);
      setUser(nextUser);
      syncUserToStoredAccount(nextUser);
    },
    [syncUserToStoredAccount],
  );

  const updateLanguage = useCallback(async (language: string) => {
    const nextUser = await apiUpdateLanguage(language);
    setUser(nextUser);
    syncUserToStoredAccount(nextUser);
  }, [syncUserToStoredAccount]);

  const uploadProfileAvatar = useCallback(async (file: Blob, filename?: string) => {
    const nextUser = await uploadAvatar(file, filename);
    setUser(nextUser);
    syncUserToStoredAccount(nextUser);
  }, [syncUserToStoredAccount]);

  const signOut = useCallback(async (): Promise<'auth' | 'switched'> => {
    if (!user) {
      return 'auth';
    }

    signingOutRef.current = true;
    let reloadAfterSignOut = false;

    try {
      // Hang up any call while this account's token is still the active one.
      await endCallsBeforeSessionChange();
      const signingOutUserId = user.id;
      const signingOutAccount = accounts.find((entry) => entry.userId === signingOutUserId);
      const remaining = accounts.filter((entry) => entry.userId !== signingOutUserId);
      const hasOtherAccounts = remaining.length > 0;

      if (signingOutAccount?.deviceToken) {
        setActiveDeviceToken(signingOutAccount.deviceToken);
      }

      try {
        await apiLogout({ deviceOnly: hasOtherAccounts });
      } catch {
        await clearSession();
      }

      // Drafts, lists, labels and disappearing settings saved on this device.
      clearAccountState(signingOutUserId);

      if (hasOtherAccounts) {
        const switched = await switchAccount(remaining[0].userId);
        if (!switched) {
          setUser(null);
          return 'auth';
        }
        await refresh({ background: false });
        return 'switched';
      }

      clearAllStoredAccounts();
      setActiveDeviceToken(null);
      resetAppMetaCache();
      resetCsrfPrimed();
      setUser(null);
      removeAccount(signingOutUserId);
      reloadAfterSignOut = isWebClient();

      return 'auth';
    } finally {
      signingOutRef.current = false;
      if (reloadAfterSignOut) {
        window.location.replace('/');
      }
    }
  }, [accounts, removeAccount, refresh, switchAccount, user]);

  const deleteAccount = useCallback(async (): Promise<'auth' | 'switched'> => {
    if (!user) {
      return 'auth';
    }

    await endCallsBeforeSessionChange();
    // Throws on failure so the caller can show the error and keep the account.
    await apiDeleteAccount();

    signingOutRef.current = true;
    let reloadAfterDelete = false;
    try {
      const deletedUserId = user.id;
      const remaining = accounts.filter((entry) => entry.userId !== deletedUserId);
      clearAccountState(deletedUserId);

      if (remaining.length > 0 && (await switchAccount(remaining[0].userId))) {
        // switchAccount already set the new active account and token; only drop
        // the deleted one from the saved list (removeAccount would reapply a
        // stale active account and its revoked token).
        forgetAccount(deletedUserId);
        await refresh({ background: false });
        return 'switched';
      }

      clearAllStoredAccounts();
      setActiveDeviceToken(null);
      resetAppMetaCache();
      resetCsrfPrimed();
      setUser(null);
      removeAccount(deletedUserId);
      reloadAfterDelete = isWebClient();
      return 'auth';
    } finally {
      signingOutRef.current = false;
      if (reloadAfterDelete) {
        window.location.replace('/');
      }
    }
  }, [accounts, forgetAccount, refresh, removeAccount, switchAccount, user]);

  const completeConsent = useCallback(
    async (input: { acceptTerms: boolean; aiEnabled: boolean | null }) => {
      let nextUser: AuthUser | null = null;
      if (input.acceptTerms) {
        nextUser = await apiAcceptTerms();
      }
      if (input.aiEnabled !== null) {
        nextUser = await apiUpdateAiConsent(input.aiEnabled, aiConsentWordingVersion(user));
      }
      if (nextUser) {
        setUser(nextUser);
        syncUserToStoredAccount(nextUser);
      }
    },
    [syncUserToStoredAccount, user],
  );

  const setAiFeaturesEnabled = useCallback(
    async (enabled: boolean) => {
      // The version is the wording Settings showed next to the switch.
      const nextUser = await apiUpdateAiConsent(enabled, aiConsentWordingVersion(user));
      setUser(nextUser);
      syncUserToStoredAccount(nextUser);
    },
    [syncUserToStoredAccount, user],
  );

  const agreeToAiConsentUpdate = useCallback(async () => {
    const nextUser = await apiUpdateAiConsent(true, aiConsentWordingVersion(user));
    setUser(nextUser);
    syncUserToStoredAccount(nextUser);
  }, [syncUserToStoredAccount, user]);

  const deferAiConsentUpdate = useCallback(async () => {
    const nextUser = await apiDeferAiConsent();
    setUser(nextUser);
    syncUserToStoredAccount(nextUser);
  }, [syncUserToStoredAccount]);

  const value = useMemo(
    () => ({
      user,
      loading,
      error,
      clearError,
      refresh: () => refresh({ background: false }),
      verifyWithOtp,
      requestAuthCode,
      signInWithReviewPassword,
      finishOnboarding,
      updateProfile,
      uploadProfileAvatar,
      updateLanguage,
      signOut,
      deleteAccount,
      completeConsent,
      setAiFeaturesEnabled,
      agreeToAiConsentUpdate,
      deferAiConsentUpdate,
    }),
    [
      user,
      loading,
      error,
      clearError,
      refresh,
      verifyWithOtp,
      requestAuthCode,
      signInWithReviewPassword,
      finishOnboarding,
      updateProfile,
      uploadProfileAvatar,
      updateLanguage,
      signOut,
      deleteAccount,
      completeConsent,
      setAiFeaturesEnabled,
      agreeToAiConsentUpdate,
      deferAiConsentUpdate,
    ],
  );

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth(): AuthContextValue {
  const context = useContext(AuthContext);
  if (!context) {
    throw new Error('useAuth must be used within AuthProvider');
  }
  return context;
}

export type AppPhase = 'auth' | 'onboarding' | 'consent' | 'main';

/**
 * Terms agreement (guideline 1.2) and the AI data-sharing choice (5.1.2) are
 * asked once after sign-in. An API that predates these fields omits them, so
 * only an explicit `false` gates the app.
 */
export function needsConsent(user: AuthUser): boolean {
  return user.termsAccepted === false || user.aiConsentDecided === false;
}

export function useAuthGate(): {
  user: AuthUser | null;
  loading: boolean;
  appPhase: AppPhase;
} {
  const { user, loading } = useAuth();

  const appPhase: AppPhase = !user
    ? 'auth'
    : user.needsOnboarding
      ? 'onboarding'
      : needsConsent(user)
        ? 'consent'
        : 'main';

  return {
    user,
    loading,
    appPhase,
  };
}
