import { Pressable, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useGochaTheme } from '../../theme';

export type CheckboxProps = {
  /** The statement or option; pass it through `t()`. Wraps to as many lines as it needs. */
  label: string;
  checked: boolean;
  onChange: (checked: boolean) => void;
  disabled?: boolean;
  testID?: string;
};

const BOX = 22;

/**
 * A tick box with its label (3-07: the photo rights statement). The whole row
 * is the touch target (at least 44 high) and is announced as a checkbox with
 * its state. Brand fill and an `onPrimary` tick when checked.
 */
export function Checkbox({ label, checked, onChange, disabled = false, testID }: CheckboxProps) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes, radii } = theme;

  return (
    <Pressable
      accessibilityRole="checkbox"
      accessibilityLabel={label}
      accessibilityState={{ checked, disabled }}
      disabled={disabled}
      onPress={() => onChange(!checked)}
      testID={testID}
      style={({ pressed }) => [
        styles.row,
        { minHeight: sizes.touch, gap: spacing.md, paddingVertical: spacing.sm, opacity: disabled ? 0.5 : pressed ? 0.7 : 1 },
      ]}>
      <View
        style={[
          styles.box,
          {
            borderRadius: radii.control / 2,
            borderColor: checked ? colors.primary : colors.textSecondary,
            backgroundColor: checked ? colors.primary : colors.surface,
          },
        ]}>
        {checked ? <Ionicons name="checkmark" size={BOX - 6} color={colors.onPrimary} /> : null}
      </View>
      <Text style={[theme.text.caption, styles.label, { color: colors.text, fontFamily: theme.typography.sans }]}>
        {label}
      </Text>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'flex-start' },
  box: { width: BOX, height: BOX, borderWidth: 2, alignItems: 'center', justifyContent: 'center', marginTop: 1 },
  label: { flex: 1, textAlign: 'auto' },
});
