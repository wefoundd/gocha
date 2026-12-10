import { useState, type ComponentRef, type ReactNode, type Ref } from 'react';
import {
  Platform,
  StyleSheet,
  Text,
  TextInput,
  View,
  type StyleProp,
  type TextInputProps,
  type TextStyle,
  type ViewStyle,
} from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useGochaTheme } from '../../theme';
import type { IconName } from './internal';

export type TextFieldProps = Omit<TextInputProps, 'style' | 'editable'> & {
  /** Shown above the field and read by screen readers. Pass `t(...)`. */
  label?: string;
  /** Hint under the field. Replaced by `error` when set. */
  helperText?: string;
  /** Validation message; also turns the border red. */
  error?: string;
  /** Leading Ionicon. */
  icon?: IconName;
  /** Trailing element, e.g. a show-password or clear button. */
  right?: ReactNode;
  disabled?: boolean;
  ref?: Ref<ComponentRef<typeof TextInput>>;
  /** Style for the outer wrapper (margins, flex). */
  style?: StyleProp<ViewStyle>;
};

// The focused border replaces the browser focus ring.
const webNoOutline =
  Platform.OS === 'web' ? ({ outlineStyle: 'none' } as unknown as TextStyle) : null;

export function TextField({
  label,
  helperText,
  error,
  icon,
  right,
  disabled = false,
  ref,
  style,
  multiline,
  onFocus,
  onBlur,
  accessibilityLabel,
  accessibilityHint,
  ...inputProps
}: TextFieldProps) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes, radii } = theme;
  const [focused, setFocused] = useState(false);
  const font = { fontFamily: theme.typography.sans };
  const message = error || helperText;
  const borderColor = error
    ? colors.destructive
    : focused
      ? colors.primaryText
      : colors.border;

  return (
    <View style={[{ gap: spacing.xs, opacity: disabled ? 0.5 : 1 }, style]}>
      {label ? (
        <Text style={[theme.text.caption, font, { color: colors.mutedForeground }]}>
          {label}
        </Text>
      ) : null}
      <View
        style={[
          styles.box,
          {
            minHeight: multiline ? sizes.touch * 2 : sizes.touch,
            paddingHorizontal: spacing.md,
            gap: spacing.sm,
            borderRadius: radii.control,
            borderColor,
            backgroundColor: colors.input,
            alignItems: multiline ? 'flex-start' : 'center',
          },
        ]}>
        {icon ? (
          <Ionicons name={icon} size={sizes.icon} color={colors.mutedForeground} />
        ) : null}
        <TextInput
          ref={ref}
          editable={!disabled}
          multiline={multiline}
          placeholderTextColor={colors.mutedForeground}
          selectionColor={colors.primaryText}
          accessibilityLabel={accessibilityLabel ?? label}
          accessibilityHint={accessibilityHint ?? message}
          {...inputProps}
          onFocus={(e) => {
            setFocused(true);
            onFocus?.(e);
          }}
          onBlur={(e) => {
            setFocused(false);
            onBlur?.(e);
          }}
          style={[
            theme.text.body,
            font,
            styles.input,
            { color: colors.cardForeground, paddingVertical: spacing.sm },
            multiline ? styles.multiline : null,
            webNoOutline,
          ]}
        />
        {right}
      </View>
      {message ? (
        <Text
          accessibilityLiveRegion={error ? 'polite' : 'none'}
          style={[
            theme.text.caption,
            font,
            { color: error ? colors.destructive : colors.mutedForeground },
          ]}>
          {message}
        </Text>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  box: {
    flexDirection: 'row',
    borderWidth: 1,
  },
  input: {
    flex: 1,
    minWidth: 0,
  },
  multiline: {
    textAlignVertical: 'top',
  },
});
