import type { ReactNode } from 'react';
import { KeyboardAvoidingView, Platform, ScrollView, StyleSheet, Text, View } from 'react-native';

import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { ScreenHeader } from '../ui/ScreenHeader';
import { ScreenContainer } from './ScreenContainer';
import { SectionLabel } from './SectionLabel';

type GroupProps = {
  /** Section heading above the card. Pass `t(...)`. */
  title?: string;
  /** Explanation under the card. */
  footer?: string;
  children: ReactNode;
};

/**
 * Inset grouped list (iOS Settings, Material list card): `ListRow`s on one
 * surface with hairline dividers, an optional heading and footer note.
 * Turn `divider` off on the last row.
 */
export function SettingsGroup({ title, footer, children }: GroupProps) {
  const { theme } = useGochaTheme();
  const { colors, spacing, radii } = theme;
  return (
    <View style={{ marginBottom: spacing.xl }}>
      {title ? <SectionLabel>{title}</SectionLabel> : null}
      <View
        style={[
          styles.card,
          { backgroundColor: colors.surface, borderColor: colors.border, borderRadius: radii.card },
        ]}>
        {children}
      </View>
      {footer ? (
        <Text
          style={[
            theme.text.caption,
            {
              color: colors.textSecondary,
              fontFamily: theme.typography.sans,
              marginTop: spacing.sm,
              paddingHorizontal: spacing.xs,
            },
          ]}>
          {footer}
        </Text>
      ) : null}
    </View>
  );
}

type PageProps = {
  title: string;
  /** Back button; omit on the Settings root. */
  onBack?: () => void;
  /** Trailing header actions. */
  right?: ReactNode;
  /** Short intro under the header. */
  intro?: string;
  /** Lift the content above the keyboard on iOS (forms). */
  keyboard?: boolean;
  children: ReactNode;
};

/**
 * Settings-style screen: safe area, `ScreenHeader` with a translated back
 * label, and a scrolling body with the standard side padding.
 */
export function SettingsPage({ title, onBack, right, intro, keyboard = false, children }: PageProps) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { colors, spacing } = theme;

  const body = (
    <ScrollView
      style={styles.flex}
      keyboardShouldPersistTaps="handled"
      contentContainerStyle={[
        styles.content,
        { padding: spacing.lg, paddingBottom: spacing.xl * 2 },
      ]}>
      {intro ? (
        <Text
          style={[
            theme.text.body,
            { color: colors.textSecondary, fontFamily: theme.typography.sans, marginBottom: spacing.xl },
          ]}>
          {intro}
        </Text>
      ) : null}
      {children}
    </ScrollView>
  );

  return (
    <ScreenContainer>
      <ScreenHeader title={title} onBack={onBack} backLabel={t('common.back')} right={right} />
      {keyboard ? (
        <KeyboardAvoidingView
          style={styles.flex}
          behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
          {body}
        </KeyboardAvoidingView>
      ) : (
        body
      )}
    </ScreenContainer>
  );
}

const styles = StyleSheet.create({
  flex: { flex: 1 },
  // Readable column on desktop web; full width on phones.
  content: { width: '100%', maxWidth: 720, alignSelf: 'center' },
  card: {
    borderWidth: StyleSheet.hairlineWidth,
    overflow: 'hidden',
  },
});
