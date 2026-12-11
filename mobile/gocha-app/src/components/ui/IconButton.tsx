import { Pressable, StyleSheet, Text, View, type StyleProp, type ViewStyle } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useGochaTheme } from '../../theme';
import type { IconName } from './internal';

export type IconButtonVariant = 'primary' | 'secondary' | 'ghost' | 'destructive' | 'selected';

export type IconButtonProps = {
  icon: IconName;
  /** Spoken label; icon-only buttons always need one. Pass it through `t()`. */
  accessibilityLabel: string;
  onPress?: () => void;
  variant?: IconButtonVariant;
  /** `medium`: 44 (headers). `large`: 56 round (call controls). */
  size?: 'medium' | 'large';
  /** Optional caption under a large button. */
  caption?: string;
  disabled?: boolean;
  testID?: string;
  style?: StyleProp<ViewStyle>;
};

/**
 * Icon-only button (design system, added for 1B-05). `medium` is a 44 pt
 * header action with no fill; `large` is a 56 pt round control as used on the
 * call screens, optionally with a caption.
 */
export function IconButton({
  icon,
  accessibilityLabel,
  onPress,
  variant = 'ghost',
  size = 'medium',
  caption,
  disabled = false,
  testID,
  style,
}: IconButtonProps) {
  const { theme } = useGochaTheme();
  const { colors, sizes, spacing } = theme;
  const large = size === 'large';
  const diameter = large ? sizes.touch + spacing.md : sizes.touch;

  const tone = {
    primary: { bg: colors.primary, fg: colors.primaryForeground },
    secondary: { bg: colors.muted, fg: colors.cardForeground },
    ghost: { bg: 'transparent', fg: colors.primaryText },
    destructive: { bg: colors.destructive, fg: colors.destructiveForeground },
    selected: { bg: colors.cardForeground, fg: colors.card },
  }[variant];

  return (
    <View style={[styles.wrap, { gap: spacing.xs }, style]}>
      <Pressable
        accessibilityRole="button"
        accessibilityLabel={accessibilityLabel}
        accessibilityState={{ disabled }}
        disabled={disabled}
        onPress={onPress}
        testID={testID}
        style={({ pressed }) => [
          styles.button,
          {
            width: diameter,
            height: diameter,
            borderRadius: diameter / 2,
            backgroundColor: tone.bg,
            opacity: disabled ? 0.5 : pressed ? 0.75 : 1,
          },
        ]}>
        <Ionicons name={icon} size={large ? sizes.iconLg + 4 : sizes.iconLg} color={tone.fg} />
      </Pressable>
      {caption ? (
        <Text
          numberOfLines={1}
          style={[theme.text.caption, { color: colors.mutedForeground, fontFamily: theme.typography.sans }]}>
          {caption}
        </Text>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  wrap: { alignItems: 'center' },
  button: { alignItems: 'center', justifyContent: 'center' },
});
