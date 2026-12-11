import { NavigationContainer, DefaultTheme, DarkTheme } from '@react-navigation/native';
import type { LinkingOptions } from '@react-navigation/native';
import { createNativeStackNavigator } from '@react-navigation/native-stack';
import { useEffect, useState } from 'react';
import { BackHandler } from 'react-native';
import { SafeAreaProvider } from 'react-native-safe-area-context';

import {
  hydrateStoredAccounts,
  isStoredAccountsHydrated,
  readStoredAccounts,
} from './src/accounts/accountStore';
import { hydrateAccountState } from './src/chat/accountScopedKv';
import { hydrateStoredThemeMode } from './src/theme/themeStore';
import { hydrateDeviceId } from './src/push/deviceId';
import { AiConsentReask } from './src/components/app/AiConsentUpdateSheet';
import { BootstrapErrorBoundary } from './src/components/app/BootstrapErrorBoundary';
import { AccountsProvider, useAccounts } from './src/context/AccountsContext';
import { AccountSettingsProvider } from './src/context/AccountSettingsContext';
import { AuthNavigator } from './src/navigation/AuthNavigator';
import { RootNavigator } from './src/navigation/RootNavigator';
import { appNavigationRef } from './src/navigation/rootNavigation';
import { shouldKeepSignedInOnBack } from './src/navigation/sessionBackPolicy';
import type { AppStackParamList } from './src/navigation/types';
import { ConsentScreen } from './src/screens/auth/ConsentScreen';
import { OnboardingScreen } from './src/screens/auth/OnboardingScreen';
import { PublicProfileCardScreen } from './src/screens/chats/PublicProfileCardScreen';
import { StatusComposerScreen } from './src/screens/status/StatusComposerScreen';
import { StatusViewerScreen } from './src/screens/status/StatusViewerScreen';
import { SplashScreen, useSplashGate } from './src/screens/splash/SplashScreen';
import { AuthProvider, useAuthGate } from './src/context/AuthContext';
import { LanguageProvider } from './src/i18n/LanguageContext';
import { ChatProvider } from './src/chat/ChatContext';
import { ChatLinkRouter } from './src/notifications/ChatLinkRouter';
import { InAppMessageBanner } from './src/notifications/InAppMessageBanner';
import { CallProvider } from './src/calls/CallProvider';
import { CallOverlay } from './src/components/calls/CallOverlay';
import { PaymentReturnRouter } from './src/components/commerce/PaymentReturnRouter';
import { PaymentSheetHost } from './src/components/commerce/PaymentSheetHost';
import { ThemeProvider, useGochaTheme } from './src/theme';
import { useBrandFonts } from './src/theme/fonts';
import { isWebClient } from './src/utils/isWebClient';

const AppStack = createNativeStackNavigator<AppStackParamList>();

const linking: LinkingOptions<AppStackParamList> = {
  prefixes: [
    'https://app.gocha.ai',
    'https://gocha.ai',
    'https://www.gocha.ai',
    ...(typeof window !== 'undefined' && window.location?.origin ? [window.location.origin] : []),
  ],
  config: {
    screens: {
      PublicProfileCard: 'c/:slug',
      Main: '',
    },
  },
};

function SessionBackGuard() {
  const { appPhase } = useAuthGate();

  useEffect(() => {
    const sub = BackHandler.addEventListener('hardwareBackPress', () => {
      const canGoBack = appNavigationRef.isReady() && appNavigationRef.canGoBack();
      if (canGoBack) {
        appNavigationRef.goBack();
        return true;
      }
      return shouldKeepSignedInOnBack({ appPhase, canGoBack: false });
    });
    return () => sub.remove();
  }, [appPhase]);

  useEffect(() => {
    // React Native defines `window` but has no history or DOM events.
    if (!isWebClient()) {
      return;
    }
    const staySignedIn = appPhase !== 'auth';
    if (!staySignedIn) {
      return;
    }
    const trap = () => {
      window.history.pushState(null, '', window.location.pathname || '/');
    };
    const onPopState = () => {
      const canGoBack = appNavigationRef.isReady() && appNavigationRef.canGoBack();
      if (shouldKeepSignedInOnBack({ appPhase, canGoBack })) {
        trap();
      }
    };
    trap();
    window.addEventListener('popstate', onPopState);
    return () => window.removeEventListener('popstate', onPopState);
  }, [appPhase]);

  return null;
}

function MainSwitch() {
  const { isAddingAccount } = useAccounts();
  const { appPhase } = useAuthGate();

  if (appPhase === 'auth' || isAddingAccount) {
    return <AuthNavigator />;
  }
  if (appPhase === 'onboarding') {
    return <OnboardingScreen />;
  }
  if (appPhase === 'consent') {
    return <ConsentScreen />;
  }
  return (
    <>
      <RootNavigator />
      {/* Asks again when the AI consent wording changed (4-02). */}
      <AiConsentReask />
    </>
  );
}

function AppShell() {
  const { ready } = useBrandFonts();
  const { theme } = useGochaTheme();
  const { loading } = useAuthGate();
  const splashReady = useSplashGate(ready && !loading);
  const [navigationReady, setNavigationReady] = useState(false);

  const navTheme =
    theme.mode === 'dark'
      ? {
          ...DarkTheme,
          colors: {
            ...DarkTheme.colors,
            background: theme.colors.background,
            card: theme.colors.card,
            text: theme.colors.cardForeground,
            border: theme.colors.border,
            primary: theme.colors.primary,
          },
        }
      : {
          ...DefaultTheme,
          colors: {
            ...DefaultTheme.colors,
            background: theme.colors.background,
            card: theme.colors.card,
            text: theme.colors.cardForeground,
            border: theme.colors.border,
            primary: theme.colors.primary,
          },
        };

  if (!splashReady) {
    return <SplashScreen />;
  }

  return (
    <NavigationContainer
      ref={appNavigationRef}
      linking={linking}
      theme={navTheme}
      onReady={() => setNavigationReady(true)}>
      <SessionBackGuard />
      <AppStack.Navigator screenOptions={{ headerShown: false }}>
        <AppStack.Screen name="Main" component={MainSwitch} />
        <AppStack.Screen name="PublicProfileCard" component={PublicProfileCardScreen} />
        <AppStack.Screen name="StatusViewer" component={StatusViewerScreen} />
        <AppStack.Screen name="StatusComposer" component={StatusComposerScreen} />
      </AppStack.Navigator>
      {navigationReady ? (
        <>
          <ChatLinkRouter />
          <InAppMessageBanner />
          <CallOverlay />
          <PaymentSheetHost />
          <PaymentReturnRouter />
        </>
      ) : null}
    </NavigationContainer>
  );
}

/**
 * Native reads saved state from disk before anything renders: accounts, the
 * theme (so the first frame is the right theme), each saved account's chat
 * state, and the install's device id. Web reads localStorage synchronously, so all of this resolves
 * at once there.
 */
let deviceStateReady = isStoredAccountsHydrated();

function hydrateDeviceState(): Promise<void> {
  const accounts = hydrateStoredAccounts().then(() =>
    hydrateAccountState(readStoredAccounts().map((account) => account.userId)),
  );
  return Promise.all([accounts, hydrateStoredThemeMode(), hydrateDeviceId()]).then(() => {
    deviceStateReady = true;
  });
}

function useStoredAccountsReady(): boolean {
  const [ready, setReady] = useState(() => deviceStateReady);

  useEffect(() => {
    if (ready) {
      return;
    }
    let active = true;
    void hydrateDeviceState().then(() => {
      if (active) {
        setReady(true);
      }
    });
    return () => {
      active = false;
    };
  }, [ready]);

  return ready;
}

function App() {
  // Native reads the saved session, theme and chat state from disk before the
  // providers read them, so a restart keeps them. Web is ready immediately.
  const storageReady = useStoredAccountsReady();
  if (!storageReady) {
    return null;
  }

  return (
    <BootstrapErrorBoundary>
      <SafeAreaProvider>
        <ThemeProvider>
          <AccountsProvider>
            <AuthProvider>
              <LanguageProvider>
                <ChatProvider>
                  <AccountSettingsProvider>
                    <CallProvider>
                      <AppShell />
                    </CallProvider>
                  </AccountSettingsProvider>
                </ChatProvider>
              </LanguageProvider>
            </AuthProvider>
          </AccountsProvider>
        </ThemeProvider>
      </SafeAreaProvider>
    </BootstrapErrorBoundary>
  );
}

export default App;
