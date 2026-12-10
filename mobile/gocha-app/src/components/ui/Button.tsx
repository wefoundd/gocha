import {
  ActivityIndicator,
  Pressable,
  StyleSheet,
  Text,
  type StyleProp,
  type ViewStyle,
} from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useGochaTheme } from '../../theme';
import type { IconName } from './internal';

export type ButtonVariant = 'primary' | 'secondary' | 'ghost' | 'destructive';
export type ButtonSize = 'small' | 'medium';

export type ButtonProps = {
  /** Visible text; pass it through `t()`. */
  label: string;
  onPress?: () => void;
  variant?: ButtonVariant;
  size?: ButtonSize;
  /** Shows a spinner, blocks presses, keeps the label so width does not jump. */
  loading?: boolean;
  disabled?: boolean;
  /** Leading Ionicon. */
  icon?: IconName;
  /** Stretch to the container width (form submit, sheet footer). */
  fullWidth?: boolean;
  /** Only when the label alone is not enough for a screen reader. */
  accessibilityLabel?: string;
  accessibilityHint?: string;
  testID?: string;
  style?: StyleProp<ViewStyle>;
};

export function Button({
  label,
  onPress,
  variant = 'primary',
  size = 'medium',
  loading = false,
  disabled = false,
  icon,
  fullWidth = false,
  accessibilityLabel,
  accessibilityHint,
  testID,
  style,
}: ButtonProps) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes, radii } = theme;
  const small = size === 'small';
  const inactive = disabled || loading;

  const tone = {
    primary: { bg: colors.primary, fg: colors.primaryForeground, border: colors.primary },
    secondary: { bg: colors.muted, fg: colors.cardForeground, border: colors.border },
    ghost: { bg: 'transparent', fg: colors.primaryText, border: 'transparent' },
    destructive: {
      bg: colors.destructive,
      fg: colors.destructiveForeground,
      border: colors.destructive,
    },
  }[variant];

  // A small button is 36 high; hitSlop keeps the touch target at 44.
  const slop = small ? (sizes.touch - sizes.controlSm) / 2 : 0;

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={accessibilityLabel ?? label}
      accessibilityHint={accessibilityHint}
      accessibilityState={{ disabled: inactive, busy: loading }}
      disabled={inactive}
      onPress={onPress}
      hitSlop={slop}
      testID={testID}
      style={({ pressed }) => [
        styles.base,
        {
          minHeight: small ? sizes.controlSm : sizes.touch,
          paddingHorizontal: small ? spacing.md : spacing.lg,
          paddingVertical: small ? spacing.xs : spacing.sm,
          gap: spacing.sm,
          borderRadius: radii.control,
          backgroundColor: tone.bg,
          borderColor: tone.border,
          alignSelf: fullWidth ? 'stretch' : 'flex-start',
          opacity: disabled ? 0.5 : pressed ? 0.75 : 1,
        },
        style,
      ]}>
      {loading ? (
        <ActivityIndicator size="small" color={tone.fg} />
      ) : icon ? (
        <Ionicons name={icon} size={sizes.icon} color={tone.fg} />
      ) : null}
      <Text
        numberOfLines={1}
        style={[
          theme.text.label,
          styles.label,
          { color: tone.fg, fontFamily: theme.typography.sans },
        ]}>
        {label}
      </Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  base: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    borderWidth: StyleSheet.hairlineWidth,
  },
  label: {
    flexShrink: 1,
    textAlign: 'center',
  },
});
