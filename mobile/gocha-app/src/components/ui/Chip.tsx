import { Pressable, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useGochaTheme } from '../../theme';
import type { IconName } from './internal';

export type ChipProps = {
  /** Visible text; pass it through `t()`. */
  label: string;
  /** Filter or choice chips: shows the selected state and announces it. */
  selected?: boolean;
  onPress?: () => void;
  /** Secondary action, e.g. manage the list a filter chip stands for. Needs `onPress`. */
  onLongPress?: () => void;
  /** Spoken after the label, e.g. what a long press does. Pass it through `t()`. */
  accessibilityHint?: string;
  /**
   * Name of the long-press action for screen readers (e.g. "Edit"), offered as
   * an accessibility action that runs `onLongPress`. Pass it through `t()`.
   */
  longPressActionLabel?: string;
  /** Leading Ionicon (outline). */
  icon?: IconName;
  /** Adds a trailing remove button (input chips, e.g. a picked contact). */
  onRemove?: () => void;
  /** Spoken label of the remove button, e.g. t('x.remove'). Required with `onRemove`. */
  removeLabel?: string;
  disabled?: boolean;
  testID?: string;
};

const HEIGHT = 32;

/**
 * Compact filter, choice or input chip (Material chips, iOS token style).
 * 32 high; hitSlop keeps the touch target at 44.
 */
export function Chip({
  label,
  selected = false,
  onPress,
  onLongPress,
  accessibilityHint,
  longPressActionLabel,
  icon,
  onRemove,
  removeLabel,
  disabled = false,
  testID,
}: ChipProps) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes, radii } = theme;
  const fg = selected ? colors.primaryText : colors.text;
  const slop = (sizes.touch - HEIGHT) / 2;

  const body = (
    <>
      {selected && !icon ? (
        <Ionicons name="checkmark" size={sizes.icon - 4} color={fg} />
      ) : icon ? (
        <Ionicons name={icon} size={sizes.icon - 4} color={fg} />
      ) : null}
      <Text
        numberOfLines={1}
        style={[theme.text.caption, styles.label, { color: fg, fontFamily: theme.typography.sans }]}>
        {label}
      </Text>
    </>
  );

  const shell = {
    minHeight: HEIGHT,
    borderRadius: radii.pill,
    paddingStart: spacing.md,
    paddingEnd: onRemove ? spacing.xs : spacing.md,
    gap: spacing.xs,
    backgroundColor: selected ? colors.primarySoft : colors.surface,
    borderColor: selected ? colors.primaryText : colors.border,
    opacity: disabled ? 0.5 : 1,
  };

  const remove = onRemove ? (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={removeLabel ?? label}
      disabled={disabled}
      hitSlop={slop}
      onPress={onRemove}
      style={({ pressed }) => [styles.remove, { opacity: pressed ? 0.6 : 1 }]}>
      <Ionicons name="close-circle" size={sizes.icon - 2} color={colors.textSecondary} />
    </Pressable>
  ) : null;

  if (!onPress) {
    return (
      <View testID={testID} style={[styles.chip, shell]}>
        {body}
        {remove}
      </View>
    );
  }

  const pressable = (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={label}
      accessibilityHint={accessibilityHint}
      accessibilityState={{ selected, disabled }}
      accessibilityActions={
        onLongPress && longPressActionLabel ? [{ name: 'longpress', label: longPressActionLabel }] : undefined
      }
      onAccessibilityAction={
        onLongPress && longPressActionLabel
          ? (event) => {
              if (event.nativeEvent.actionName === 'longpress') {
                onLongPress();
              }
            }
          : undefined
      }
      disabled={disabled}
      hitSlop={slop}
      onPress={onPress}
      onLongPress={onLongPress}
      testID={remove ? undefined : testID}
      style={({ pressed }) => [
        styles.chip,
        remove ? [styles.inner, { gap: spacing.xs }] : shell,
        pressed ? { opacity: 0.6 } : null,
      ]}>
      {body}
    </Pressable>
  );

  // Two buttons side by side, never one inside the other (nested buttons
  // are invalid on web and confuse screen readers).
  return remove ? (
    <View testID={testID} style={[styles.chip, shell]}>
      {pressable}
      {remove}
    </View>
  ) : (
    pressable
  );
}

const styles = StyleSheet.create({
  chip: {
    flexDirection: 'row',
    alignItems: 'center',
    alignSelf: 'flex-start',
    borderWidth: StyleSheet.hairlineWidth,
  },
  inner: { borderWidth: 0, flexShrink: 1 },
  label: { flexShrink: 1, fontWeight: '600' },
  remove: { alignItems: 'center', justifyContent: 'center' },
});
