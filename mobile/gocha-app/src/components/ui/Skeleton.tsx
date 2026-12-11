import { useEffect, useRef, useState } from 'react';
import {
  AccessibilityInfo,
  Animated,
  Platform,
  StyleSheet,
  View,
  type DimensionValue,
} from 'react-native';

import { useGochaTheme } from '../../theme';

export type SkeletonProps = {
  /** `line` text placeholder, `circle` avatar, `block` image or card. */
  variant?: 'line' | 'circle' | 'block';
  /** Width; a number or a percentage. Lines default to 100%. */
  width?: DimensionValue;
  /** Height for `line` and `block`; diameter for `circle`. */
  height?: number;
  testID?: string;
};

function useReduceMotion(): boolean {
  const [reduce, setReduce] = useState(false);
  useEffect(() => {
    let active = true;
    AccessibilityInfo.isReduceMotionEnabled?.()
      .then((value) => {
        if (active) setReduce(Boolean(value));
      })
      .catch(() => {});
    const sub = AccessibilityInfo.addEventListener?.('reduceMotionChanged', setReduce);
    return () => {
      active = false;
      sub?.remove?.();
    };
  }, []);
  return reduce;
}

/**
 * Grey placeholder shown while content loads. Gently pulses, and stays still
 * when the system "Reduce motion" setting is on. Decorative: give the
 * container `accessibilityLabel={t('...loading')}` and `accessibilityState={{ busy: true }}`.
 */
export function Skeleton({ variant = 'line', width, height, testID }: SkeletonProps) {
  const { theme } = useGochaTheme();
  const { colors, radii, sizes, text } = theme;
  const reduce = useReduceMotion();
  const pulse = useRef(new Animated.Value(1)).current;

  useEffect(() => {
    if (reduce) {
      pulse.setValue(1);
      return undefined;
    }
    const native = Platform.OS !== 'web';
    const loop = Animated.loop(
      Animated.sequence([
        Animated.timing(pulse, { toValue: 0.5, duration: 700, useNativeDriver: native }),
        Animated.timing(pulse, { toValue: 1, duration: 700, useNativeDriver: native }),
      ]),
    );
    loop.start();
    return () => loop.stop();
  }, [pulse, reduce]);

  const size =
    variant === 'circle'
      ? { width: height ?? sizes.avatarMd, height: height ?? sizes.avatarMd, borderRadius: radii.pill }
      : variant === 'block'
        ? { width: width ?? '100%', height: height ?? sizes.avatarLg * 2, borderRadius: radii.card }
        : { width: width ?? '100%', height: height ?? text.body.fontSize, borderRadius: radii.control / 2 };

  return (
    <Animated.View
      accessible={false}
      importantForAccessibility="no-hide-descendants"
      testID={testID}
      style={[size, { backgroundColor: colors.surfaceAlt, opacity: pulse }]}
    />
  );
}

/** Placeholder shaped like a `ListRow` with an avatar, a title and a subtitle. */
export function SkeletonRow({ testID }: { testID?: string }) {
  const { theme } = useGochaTheme();
  const { spacing, sizes, text } = theme;
  return (
    <View
      testID={testID}
      style={[
        styles.row,
        { minHeight: sizes.touch, paddingHorizontal: spacing.lg, paddingVertical: spacing.sm, gap: spacing.md },
      ]}>
      <Skeleton variant="circle" height={sizes.avatarMd} />
      <View style={[styles.lines, { gap: spacing.sm }]}>
        <Skeleton width="55%" height={text.body.fontSize} />
        <Skeleton width="80%" height={text.caption.fontSize} />
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center' },
  lines: { flex: 1 },
});
