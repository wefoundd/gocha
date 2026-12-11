import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';

import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import type { DateTimeFieldProps } from './DateTimeField';

export type { DateTimeFieldProps } from './DateTimeField';

/**
 * Web twin of `DateTimeField` (task 2-07): the browser's own
 * `<input type="date">` / `<input type="time">`, which give a real picker on
 * desktop and mobile browsers and keep the same raw values (`YYYY-MM-DD`,
 * `HH:mm`). Same props, same look as the native field. The browser shows the
 * value in its own locale format.
 */
export function DateTimeField({
  mode,
  label,
  value,
  onChange,
  placeholder,
  error,
  min,
  style,
}: DateTimeFieldProps) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes, radii } = theme;
  const { language } = useLanguage();
  const [focused, setFocused] = useState(false);
  const font = { fontFamily: theme.typography.sans };
  const borderColor = error ? colors.dangerText : focused ? colors.primaryText : colors.border;

  return (
    <View style={[{ gap: spacing.xs }, style]}>
      <Text style={[theme.text.caption, font, { color: colors.textSecondary }]}>{label}</Text>
      <View
        style={[
          styles.box,
          {
            minHeight: sizes.touch,
            paddingHorizontal: spacing.md,
            gap: spacing.sm,
            borderRadius: radii.control,
            borderColor,
            backgroundColor: colors.surface,
          },
        ]}>
        {/* No leading icon: the browser draws its own picker button in the input. */}
        <input
          type={mode}
          lang={language}
          value={value}
          min={mode === 'date' ? min : undefined}
          step={mode === 'time' ? 300 : undefined}
          aria-label={label}
          aria-invalid={error ? true : undefined}
          placeholder={placeholder}
          onChange={(event) => onChange(event.currentTarget.value)}
          onFocus={() => setFocused(true)}
          onBlur={() => setFocused(false)}
          style={{
            flex: 1,
            minWidth: 0,
            alignSelf: 'stretch',
            border: 'none',
            outline: 'none',
            background: 'transparent',
            color: value ? colors.text : colors.textSecondary,
            fontFamily: theme.typography.sans,
            fontSize: theme.text.body.fontSize,
            lineHeight: `${theme.text.body.lineHeight}px`,
            // The browser's picker follows the app theme, not the system one.
            colorScheme: theme.mode,
            padding: 0,
          }}
        />
      </View>
      {error ? (
        <Text accessibilityLiveRegion="polite" style={[theme.text.caption, font, { color: colors.dangerText }]}>
          {error}
        </Text>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  box: {
    flexDirection: 'row',
    alignItems: 'center',
    borderWidth: 1,
  },
});
