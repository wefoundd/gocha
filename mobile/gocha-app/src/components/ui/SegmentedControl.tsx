import { Pressable, StyleSheet, Text, View } from 'react-native';

import { useGochaTheme } from '../../theme';

export type SegmentedOption<T extends string> = {
  value: T;
  /** Visible text; pass it through `t()`. Keep it to one or two words. */
  label: string;
};

export type SegmentedControlProps<T extends string> = {
  /** Two to four options. More than that: use Chips or a ListRow picker. */
  options: ReadonlyArray<SegmentedOption<T>>;
  value: T;
  onChange: (value: T) => void;
  /** What the group chooses, for screen readers, e.g. t('status.type'). */
  accessibilityLabel: string;
  disabled?: boolean;
  testID?: string;
};

/**
 * iOS-style segmented control (Material "segmented button"): switches between
 * two to four views or modes of the same content. Equal-width segments,
 * mirrors in RTL with the flex row.
 */
export function SegmentedControl<T extends string>({
  options,
  value,
  onChange,
  accessibilityLabel,
  disabled = false,
  testID,
}: SegmentedControlProps<T>) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes, radii } = theme;
  const inset = 2;
  const slop = (sizes.touch - sizes.controlSm) / 2;

  return (
    <View
      accessibilityRole="radiogroup"
      accessibilityLabel={accessibilityLabel}
      testID={testID}
      style={[
        styles.track,
        {
          minHeight: sizes.controlSm,
          padding: inset,
          borderRadius: radii.control,
          backgroundColor: colors.surfaceAlt,
          opacity: disabled ? 0.5 : 1,
        },
      ]}>
      {options.map((option) => {
        const selected = option.value === value;
        return (
          <Pressable
            key={option.value}
            accessibilityRole="radio"
            accessibilityLabel={option.label}
            accessibilityState={{ selected, checked: selected, disabled }}
            disabled={disabled}
            hitSlop={{ top: slop, bottom: slop }}
            onPress={() => {
              if (!selected) {
                onChange(option.value);
              }
            }}
            style={({ pressed }) => [
              styles.segment,
              {
                borderRadius: radii.control - inset,
                paddingHorizontal: spacing.sm,
                paddingVertical: spacing.xs,
                backgroundColor: selected ? colors.surface : 'transparent',
                // The outline keeps the selected segment visible on dark,
                // where the shadow barely shows.
                borderWidth: StyleSheet.hairlineWidth,
                borderColor: selected ? colors.border : 'transparent',
                opacity: pressed && !selected ? 0.6 : 1,
              },
              selected ? theme.elevation.low : null,
            ]}>
            <Text
              numberOfLines={1}
              style={[
                theme.text.caption,
                styles.label,
                {
                  color: selected ? colors.text : colors.textSecondary,
                  fontFamily: theme.typography.sans,
                },
              ]}>
              {option.label}
            </Text>
          </Pressable>
        );
      })}
    </View>
  );
}

const styles = StyleSheet.create({
  track: { flexDirection: 'row', alignItems: 'stretch' },
  segment: { flex: 1, alignItems: 'center', justifyContent: 'center' },
  label: { fontWeight: '600', textAlign: 'center' },
});
