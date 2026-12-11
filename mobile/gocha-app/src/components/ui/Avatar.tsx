import { useMemo, useState } from 'react';
import { Image, StyleSheet, Text, View } from 'react-native';

import { isSvgAvatarUrl } from '../../branding/characterAvatarCore';
import { useGochaTheme } from '../../theme';

export type AvatarSize = 'small' | 'medium' | 'large';

export type AvatarProps = {
  /** Person or group name: gives the initials and the spoken label. */
  name: string;
  /** Photo URL. Falls back to initials when missing, SVG or broken. */
  uri?: string | null;
  /**
   * `small` 32, `medium` 40 (list rows), `large` 56 (profile headers). A
   * number only for the few places with a fixed layout (profile editor 96,
   * status ring 36); prefer the named sizes.
   */
  size?: AvatarSize | number;
  /** Letters to show instead of the ones taken from `name` (kept for older callers). */
  initials?: string;
  /** Spoken label; defaults to `name`. Set `decorative` when a row already says the name. */
  accessibilityLabel?: string;
  /** Hide from screen readers (the name is read elsewhere, e.g. the row title). */
  decorative?: boolean;
  testID?: string;
};

/**
 * First letter of the first two words; one letter for a single word, so a
 * one-word Arabic or Hebrew name does not show its article ("ال").
 */
function initialsOf(name: string): string {
  const words = name.trim().split(/\s+/).filter(Boolean);
  const first = (word: string | undefined) => (word ? Array.from(word)[0] ?? '' : '');
  return (first(words[0]) + first(words[1])).toLocaleUpperCase() || '?';
}

/** Round photo or initials. Initials use the brand tint so they read in light and dark. */
export function Avatar({
  name,
  uri,
  size = 'medium',
  initials: initialsOverride,
  accessibilityLabel,
  decorative = false,
  testID,
}: AvatarProps) {
  const { theme } = useGochaTheme();
  const { colors, sizes } = theme;
  const [failed, setFailed] = useState(false);
  const initials = useMemo(() => initialsOverride || initialsOf(name), [initialsOverride, name]);
  const diameter =
    typeof size === 'number'
      ? size
      : { small: sizes.avatarSm, medium: sizes.avatarMd, large: sizes.avatarLg }[size];
  const showImage = Boolean(uri) && !failed && !isSvgAvatarUrl(uri);

  const a11y = decorative
    ? { accessible: false, importantForAccessibility: 'no-hide-descendants' as const }
    : { accessible: true, accessibilityRole: 'image' as const, accessibilityLabel: accessibilityLabel ?? name };

  const box = { width: diameter, height: diameter, borderRadius: diameter / 2 };

  if (showImage) {
    return (
      <Image
        {...a11y}
        testID={testID}
        source={{ uri: uri as string }}
        onError={() => setFailed(true)}
        style={[box, { backgroundColor: colors.surfaceAlt }]}
      />
    );
  }

  return (
    <View {...a11y} testID={testID} style={[styles.center, box, { backgroundColor: colors.primarySoft }]}>
      <Text
        allowFontScaling={false}
        numberOfLines={1}
        style={{
          color: colors.primaryText,
          fontFamily: theme.typography.sans,
          fontSize: Math.round(diameter * 0.38),
          fontWeight: '600',
        }}>
        {initials}
      </Text>
    </View>
  );
}

const styles = StyleSheet.create({
  center: { alignItems: 'center', justifyContent: 'center', overflow: 'hidden' },
});
