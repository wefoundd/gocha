import { Component, type ErrorInfo, type ReactNode } from 'react';
import { Pressable, Text, View, StyleSheet } from 'react-native';

import { detectLanguage } from '../../i18n/languages';
import { translate } from '../../i18n/strings';
import { lightSemantic as colors, radii, sizes, spacing, text } from '../../theme/palette';
import { isWebClient } from '../../utils/isWebClient';

type Props = {
  children: ReactNode;
};

type State = {
  error: Error | null;
};

/**
 * Shown when the app tree itself fails to render. It sits outside the theme
 * and language providers, so it reads the light palette and the device
 * language directly (light is the default theme).
 */
function BootstrapErrorFallback({ onRetry }: { onRetry: () => void }) {
  const language = detectLanguage();
  return (
    <View style={styles.screen}>
      <Text accessibilityRole="header" style={styles.title}>
        {translate(language, 'bootstrap.title')}
      </Text>
      <Text style={styles.message}>{translate(language, 'bootstrap.body')}</Text>
      <Pressable onPress={onRetry} style={styles.button} accessibilityRole="button">
        <Text style={styles.buttonLabel}>{translate(language, 'bootstrap.reload')}</Text>
      </Pressable>
    </View>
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
  screen: {
    flex: 1,
    alignItems: 'center',
    justifyContent: 'center',
    gap: spacing.lg,
    padding: spacing.xl,
    backgroundColor: colors.background,
  },
  title: {
    ...text.title,
    textAlign: 'center',
    color: colors.text,
  },
  message: {
    ...text.body,
    textAlign: 'center',
    maxWidth: 320,
    color: colors.textSecondary,
  },
  button: {
    backgroundColor: colors.primary,
    borderRadius: radii.control,
    minHeight: sizes.touch,
    justifyContent: 'center',
    paddingHorizontal: spacing.lg,
    paddingVertical: spacing.sm,
  },
  buttonLabel: {
    ...text.label,
    color: colors.onPrimary,
  },
});
