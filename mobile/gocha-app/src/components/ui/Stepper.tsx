import { StyleSheet, Text, View, type StyleProp, type ViewStyle } from 'react-native';

import { useGochaTheme } from '../../theme';
import { IconButton } from './IconButton';

export type StepperProps = {
  /** Visible label at the start of the row; also the spoken name. Pass `t(...)`. */
  label: string;
  value: number;
  min: number;
  max: number;
  /** Amount per tap (default 1), e.g. 5 for minutes. Results stay within min..max. */
  step?: number;
  onChange: (next: number) => void;
  /** Spoken labels of the minus and plus buttons, e.g. t('chat.ride.fewerSeats'). */
  decrementLabel: string;
  incrementLabel: string;
  /** Validation message under the row. */
  error?: string;
  disabled?: boolean;
  style?: StyleProp<ViewStyle>;
};

/**
 * Whole-number stepper: label, minus, value, plus (added for 2-07, ride seats).
 * Screen readers get one adjustable control that announces the value and
 * takes increment / decrement; the buttons stop at `min` and `max`.
 */
export function Stepper({
  label,
  value,
  min,
  max,
  step = 1,
  onChange,
  decrementLabel,
  incrementLabel,
  error,
  disabled = false,
  style,
}: StepperProps) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes, radii } = theme;
  const font = { fontFamily: theme.typography.sans };
  const canDown = !disabled && value > min;
  const canUp = !disabled && value < max;
  const down = () => onChange(Math.max(min, value - step));
  const up = () => onChange(Math.min(max, value + step));

  return (
    <View style={[{ gap: spacing.xs, opacity: disabled ? 0.5 : 1 }, style]}>
      <View
        accessible
        accessibilityRole="adjustable"
        accessibilityLabel={label}
        accessibilityValue={{ min, max, now: value, text: String(value) }}
        accessibilityActions={[{ name: 'increment' }, { name: 'decrement' }]}
        onAccessibilityAction={(event) => {
          if (event.nativeEvent.actionName === 'increment' && canUp) up();
          if (event.nativeEvent.actionName === 'decrement' && canDown) down();
        }}
        style={[
          styles.row,
          {
            minHeight: sizes.touch,
            paddingStart: spacing.md,
            borderRadius: radii.control,
            borderColor: error ? colors.dangerText : colors.border,
            backgroundColor: colors.surface,
          },
        ]}>
        <Text style={[theme.text.body, font, styles.label, { color: colors.text }]}>{label}</Text>
        <IconButton
          icon="remove"
          accessibilityLabel={decrementLabel}
          disabled={!canDown}
          onPress={down}
        />
        <Text
          style={[theme.text.label, font, styles.value, { color: colors.text, minWidth: spacing.xl }]}
          maxFontSizeMultiplier={1.6}>
          {value}
        </Text>
        <IconButton
          icon="add"
          accessibilityLabel={incrementLabel}
          disabled={!canUp}
          onPress={up}
        />
      </View>
      {error ? (
        <Text accessibilityRole="alert" style={[theme.text.caption, font, { color: colors.dangerText }]}>
          {error}
        </Text>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  row: {
    flexDirection: 'row',
    alignItems: 'center',
    borderWidth: 1,
  },
  label: {
    flex: 1,
    minWidth: 0,
  },
  value: {
    textAlign: 'center',
  },
});
