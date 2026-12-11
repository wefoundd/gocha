import { Component, type ErrorInfo, type ReactNode } from 'react';
import { StyleSheet, View } from 'react-native';

import { EmptyState } from '../ui';
import { detectLanguage } from '../../i18n/languages';
import { translate } from '../../i18n/strings';
import { ThemeProvider, useGochaTheme, type ThemeMode } from '../../theme';
import { readStoredThemeMode } from '../../theme/themeStore';
import { isWebClient } from '../../utils/isWebClient';

type Props = {
  children: ReactNode;
};

type State = {
  error: Error | null;
};

// The boundary sits above every provider, so the fallback reads the saved
// theme and the device language itself, and never lets that read throw.
function safeThemeMode(): ThemeMode {
  try {
    return readStoredThemeMode();
  } catch {
    return 'light';
  }
}

function safeLanguage(): string {
  try {
    return detectLanguage();
  } catch {
    return 'en';
  }
}

function FallbackBody({ onRetry }: { onRetry: () => void }) {
  const { theme } = useGochaTheme();
  const language = safeLanguage();
  return (
    <View style={[styles.screen, { backgroundColor: theme.colors.background }]}>
      <EmptyState
        icon="alert-circle-outline"
        title={translate(language, 'bootstrap.title')}
        message={translate(language, 'bootstrap.message')}
        actionLabel={translate(language, 'bootstrap.reload')}
        onAction={onRetry}
      />
    </View>
  );
}

function BootstrapErrorFallback({ onRetry }: { onRetry: () => void }) {
  // Scoped: shows the saved theme without writing it or repainting the page.
  return (
    <ThemeProvider initialMode={safeThemeMode()}>
      <FallbackBody onRetry={onRetry} />
    </ThemeProvider>
  );
}

export class BootstrapErrorBoundary extends Component<Props, State> {
  state: State = { error: null };

  static getDerivedStateFromError(error: Error): State {
    return { error };
  }

  componentDidCatch(error: Error, info: ErrorInfo): void {
    console.error('Bootstrap render failed', error, info.componentStack);
  }

  private handleRetry = (): void => {
    // Native has no window.location; resetting the boundary remounts the app tree.
    if (isWebClient()) {
      window.location.reload();
      return;
    }
    this.setState({ error: null });
  };

  render(): ReactNode {
    if (this.state.error) {
      return <BootstrapErrorFallback onRetry={this.handleRetry} />;
    }

    return this.props.children;
  }
}

const styles = StyleSheet.create({
  screen: { flex: 1 },
});
