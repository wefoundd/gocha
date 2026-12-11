import { useEffect, useRef } from 'react';
import { Animated, StyleSheet, Text, View } from 'react-native';

import { useGochaTheme } from '../../theme';

type Props = {
  label?: string;
};

function TypingDot({ delay, color }: { delay: number; color: string }) {
  const opacity = useRef(new Animated.Value(0.35)).current;

  useEffect(() => {
    const animation = Animated.loop(
      Animated.sequence([
        Animated.delay(delay),
        Animated.timing(opacity, {
          toValue: 1,
          duration: 350,
          useNativeDriver: true,
        }),
        Animated.timing(opacity, {
          toValue: 0.35,
          duration: 350,
          useNativeDriver: true,
        }),
      ]),
    );

    animation.start();

    return () => {
      animation.stop();
    };
  }, [delay, opacity]);

  return <Animated.View style={[styles.dot, { opacity, backgroundColor: color }]} />;
}

export function TypingIndicator({ label }: Props) {
  const { theme } = useGochaTheme();

  return (
    <View style={styles.row}>
      <View style={styles.wrap}>
        {label ? (
          <Text
            accessibilityLiveRegion="polite"
            style={[
              theme.text.small,
              {
                color: theme.colors.textSecondary,
                fontFamily: theme.typography.sans,
                fontWeight: '400',
                marginBottom: theme.spacing.xs / 2,
                paddingHorizontal: theme.spacing.xs,
              },
            ]}>
            {label}
          </Text>
        ) : null}
        <View
          style={[
            styles.bubble,
            {
              backgroundColor: theme.colors.surface,
              borderRadius: theme.radii.card,
              borderBottomLeftRadius: theme.spacing.xs,
            },
          ]}>
          <View style={styles.dots}>
            <TypingDot delay={0} color={theme.colors.textSecondary} />
            <TypingDot delay={150} color={theme.colors.textSecondary} />
            <TypingDot delay={300} color={theme.colors.textSecondary} />
          </View>
        </View>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  row: {
    width: '100%',
    flexDirection: 'row',
    justifyContent: 'flex-start',
    marginTop: 8,
  },
  wrap: {
    maxWidth: '82%',
  },
  bubble: {
    paddingHorizontal: 14,
    paddingVertical: 12,
  },
  dots: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    minWidth: 42,
    minHeight: 8,
  },
  dot: {
    width: 7,
    height: 7,
    borderRadius: 4,
  },
});
