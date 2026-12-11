import { Pressable, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useGochaTheme } from '../../theme';
import type { IconName } from './internal';

export type BannerTone = 'info' | 'warning' | 'error' | 'success';

export type BannerProps = {
  tone?: BannerTone;
  /** Main text. Pass it through `t()`. */
  message: string;
  /** Optional bold first line. */
  title?: string;
  /** One text action at the end, e.g. "Retry". */
  actionLabel?: string;
  onAction?: () => void;
  /** Adds a close button; give `dismissLabel` for screen readers. */
  onDismiss?: () => void;
  dismissLabel?: string;
  testID?: string;
};

const ICONS: Record<BannerTone, IconName> = {
  info: 'information-circle',
  warning: 'warning',
  error: 'alert-circle',
  success: 'checkmark-circle',
};

/**
 * Inline status message inside a screen (offline, permission needed, failed
 * to load). Not a toast: it stays until the cause is fixed or dismissed.
 * Errors and warnings are announced by screen readers when they appear.
 */
export function Banner({
  tone = 'info',
  message,
  title,
  actionLabel,
  onAction,
  onDismiss,
  dismissLabel,
  testID,
}: BannerProps) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes, radii } = theme;
  const palette = {
    info: { bg: colors.primarySoft, fg: colors.primaryText },
    warning: { bg: colors.warningSoft, fg: colors.warning },
    error: { bg: colors.dangerSoft, fg: colors.dangerText },
    success: { bg: colors.successSoft, fg: colors.success },
  }[tone];
  const urgent = tone === 'error' || tone === 'warning';
  const font = { fontFamily: theme.typography.sans };

  return (
    <View
      testID={testID}
      accessibilityRole={urgent ? 'alert' : undefined}
      accessibilityLiveRegion={urgent ? 'assertive' : 'polite'}
      style={[
        styles.row,
        {
          backgroundColor: palette.bg,
          borderRadius: radii.control,
          paddingStart: spacing.md,
          paddingEnd: onDismiss ? 0 : spacing.md,
          paddingVertical: spacing.sm,
          gap: spacing.sm,
          minHeight: sizes.touch,
        },
      ]}>
      <Ionicons name={ICONS[tone]} size={sizes.icon} color={palette.fg} />
      <View style={styles.text}>
        {title ? (
          <Text style={[theme.text.label, font, { color: colors.text }]}>{title}</Text>
        ) : null}
        <Text style={[theme.text.caption, font, { color: colors.text }]}>{message}</Text>
        {actionLabel && onAction ? (
          <Pressable
            accessibilityRole="button"
            accessibilityLabel={actionLabel}
            onPress={onAction}
            hitSlop={spacing.md}
            style={({ pressed }) => [{ marginTop: spacing.xs, opacity: pressed ? 0.6 : 1 }]}>
            <Text style={[theme.text.label, font, { color: palette.fg }]}>{actionLabel}</Text>
          </Pressable>
        ) : null}
      </View>
      {onDismiss ? (
        <Pressable
          accessibilityRole="button"
          accessibilityLabel={dismissLabel}
          onPress={onDismiss}
          style={({ pressed }) => [
            styles.close,
            { width: sizes.touch, height: sizes.touch, marginVertical: -spacing.sm, opacity: pressed ? 0.6 : 1 },
          ]}>
          <Ionicons name="close" size={sizes.icon} color={colors.textSecondary} />
        </Pressable>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'flex-start' },
  text: { flex: 1, justifyContent: 'center' },
  close: { alignItems: 'center', justifyContent: 'center' },
});
