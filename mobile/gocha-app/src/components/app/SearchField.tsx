import { forwardRef, type ComponentRef } from 'react';
import {
  Platform,
  Pressable,
  View,
  TextInput,
  StyleSheet,
  type TextStyle,
} from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useGochaTheme } from '../../theme';

type Props = {
  value: string;
  onChangeText: (text: string) => void;
  placeholder?: string;
  /** Spoken name of the field; defaults to the placeholder. */
  accessibilityLabel?: string;
  /** Spoken label of the clear button; the button shows only when this is set and there is text. */
  clearLabel?: string;
};

// The rounded fill already marks the field; no browser focus ring on web.
const webNoOutline =
  Platform.OS === 'web' ? ({ outlineStyle: 'none' } as unknown as TextStyle) : null;

/** Rounded search input for the top of a list (Chats). */
export const SearchField = forwardRef<ComponentRef<typeof TextInput>, Props>(function SearchField(
  { value, onChangeText, placeholder, accessibilityLabel, clearLabel },
  ref,
) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes, radii } = theme;

  return (
    <View
      style={[
        styles.wrap,
        {
          minHeight: sizes.controlSm + spacing.xs,
          paddingStart: spacing.md,
          paddingEnd: spacing.xs,
          gap: spacing.sm,
          backgroundColor: colors.surfaceAlt,
          borderRadius: radii.control,
        },
      ]}>
      <Ionicons name="search" size={sizes.icon - 2} color={colors.textSecondary} />
      <TextInput
        ref={ref}
        value={value}
        onChangeText={onChangeText}
        placeholder={placeholder}
        placeholderTextColor={colors.textSecondary}
        selectionColor={colors.primaryText}
        accessibilityLabel={accessibilityLabel ?? placeholder}
        returnKeyType="search"
        style={[
          theme.text.body,
          styles.input,
          webNoOutline,
          { color: colors.text, fontFamily: theme.typography.sans },
        ]}
      />
      {clearLabel && value.length > 0 ? (
        <Pressable
          accessibilityRole="button"
          accessibilityLabel={clearLabel}
          hitSlop={spacing.sm}
          onPress={() => onChangeText('')}
          style={[styles.clear, { width: sizes.controlSm, height: sizes.controlSm }]}>
          <Ionicons name="close-circle" size={sizes.icon - 2} color={colors.textSecondary} />
        </Pressable>
      ) : null}
    </View>
  );
});

const styles = StyleSheet.create({
  wrap: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  input: {
    flex: 1,
    minWidth: 0,
    paddingVertical: 0,
    margin: 0,
  },
  clear: {
    alignItems: 'center',
    justifyContent: 'center',
  },
});
