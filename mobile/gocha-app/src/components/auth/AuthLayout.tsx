import type { ReactNode } from 'react';
import { KeyboardAvoidingView, Platform, ScrollView, StyleSheet, Text, View } from 'react-native';

import { ScreenContainer } from '../app/ScreenContainer';
import { ScreenHeader } from '../ui';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';

/** Forms stay readable on a wide web window. */
export const AUTH_FORM_MAX_WIDTH = 440;

type Props = {
  /** Top bar title. Omit for the welcome screen (no bar). */
  title?: string;
  /** Short line under the bar, above the form. */
  subtitle?: string;
  onBack?: () => void;
  /** Centre the column vertically (welcome, consent). */
  centered?: boolean;
  children: ReactNode;
};

/**
 * Shared frame for the signed-out and first-run screens (welcome, sign in,
 * code, onboarding, consent): safe area, optional top bar, keyboard avoidance
 * and one centred column. Visual only; each screen keeps its own logic.
 */
export function AuthLayout({ title, subtitle, onBack, centered = false, children }: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { colors, spacing } = theme;

  return (
    <ScreenContainer edges={['top', 'left', 'right', 'bottom']}>
      {title ? (
        <ScreenHeader
          title={title}
          onBack={onBack}
          backLabel={onBack ? t('common.back') : undefined}
          border={false}
        />
      ) : null}
      <KeyboardAvoidingView
        behavior={Platform.OS === 'ios' ? 'padding' : undefined}
        style={styles.flex}>
        <ScrollView
          keyboardShouldPersistTaps="handled"
          contentContainerStyle={[
            styles.scroll,
            { padding: spacing.lg, justifyContent: centered ? 'center' : 'flex-start' },
          ]}>
          <View style={[styles.column, { gap: spacing.md }]}>
            {subtitle ? (
              <Text
                style={[
                  theme.text.body,
                  { color: colors.textSecondary, fontFamily: theme.typography.sans },
                ]}>
                {subtitle}
              </Text>
            ) : null}
            {children}
          </View>
        </ScrollView>
      </KeyboardAvoidingView>
    </ScreenContainer>
  );
}

const styles = StyleSheet.create({
  flex: { flex: 1 },
  scroll: { flexGrow: 1 },
  column: { width: '100%', maxWidth: AUTH_FORM_MAX_WIDTH, alignSelf: 'center' },
});
