import { useRef, type ReactNode } from 'react';
import {
  Animated,
  PanResponder,
  Platform,
  View,
  Text,
  StyleSheet,
  type ViewStyle,
} from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useGochaTheme } from '../../theme';
import type { SwipeAction } from '../../chat/types';
import type { StringKey } from '../../i18n/strings';

const SWIPE_THRESHOLD = 72;
const MAX_SWIPE = 96;
const USE_NATIVE_DRIVER = Platform.OS !== 'web';

type Props = {
  children: ReactNode;
  onSwipeRight?: () => void;
  onSwipeLeft?: () => void;
  rightLabel?: string;
  leftLabel?: string;
  rightIcon?: keyof typeof Ionicons.glyphMap;
  leftIcon?: keyof typeof Ionicons.glyphMap;
  style?: ViewStyle;
};

function useSwipeHandlers(
  onSwipeRight?: () => void,
  onSwipeLeft?: () => void,
) {
  const translateX = useRef(new Animated.Value(0)).current;

  const panResponder = useRef(
    PanResponder.create({
      onMoveShouldSetPanResponder: (_, gesture) =>
        Math.abs(gesture.dx) > 8 && Math.abs(gesture.dx) > Math.abs(gesture.dy),
      onPanResponderMove: (_, gesture) => {
        const clamped = Math.max(-MAX_SWIPE, Math.min(MAX_SWIPE, gesture.dx));
        translateX.setValue(clamped);
      },
      onPanResponderRelease: (_, gesture) => {
        if (gesture.dx > SWIPE_THRESHOLD && onSwipeRight) {
          onSwipeRight();
        } else if (gesture.dx < -SWIPE_THRESHOLD && onSwipeLeft) {
          onSwipeLeft();
        }
        Animated.spring(translateX, {
          toValue: 0,
          useNativeDriver: USE_NATIVE_DRIVER,
          bounciness: 8,
        }).start();
      },
      onPanResponderTerminate: () => {
        Animated.spring(translateX, {
          toValue: 0,
          useNativeDriver: USE_NATIVE_DRIVER,
        }).start();
      },
    }),
  ).current;

  return { translateX, panHandlers: panResponder.panHandlers };
}

export function SwipeableRow({
  children,
  onSwipeRight,
  onSwipeLeft,
  rightLabel = 'Pin',
  leftLabel = 'Archive',
  rightIcon = 'pin-outline',
  leftIcon = 'archive-outline',
  style,
}: Props) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes, radii } = theme;
  const { translateX, panHandlers } = useSwipeHandlers(onSwipeRight, onSwipeLeft);
  const actionText = [theme.text.small, { fontFamily: theme.typography.sans }];

  return (
    <View style={[styles.wrap, { backgroundColor: colors.surface }, style]}>
      <View
        style={[styles.actions, { paddingHorizontal: spacing.md }]}
        pointerEvents="none"
        importantForAccessibility="no-hide-descendants"
        accessibilityElementsHidden>
        <View
          style={[
            styles.action,
            { gap: spacing.xs, padding: spacing.sm, borderRadius: radii.control, backgroundColor: colors.primary },
          ]}>
          <Ionicons name={rightIcon} size={sizes.icon - 2} color={colors.onPrimary} />
          <Text style={[actionText, { color: colors.onPrimary }]}>{rightLabel}</Text>
        </View>
        <View
          style={[
            styles.action,
            { gap: spacing.xs, padding: spacing.sm, borderRadius: radii.control, backgroundColor: colors.surfaceAlt },
          ]}>
          <Ionicons name={leftIcon} size={sizes.icon - 2} color={colors.text} />
          <Text style={[actionText, { color: colors.text }]}>{leftLabel}</Text>
        </View>
      </View>
      <Animated.View
        style={[
          styles.foreground,
          { backgroundColor: colors.surface, transform: [{ translateX }] },
        ]}
        {...panHandlers}>
        {children}
      </Animated.View>
    </View>
  );
}

/** The `t()` key for a swipe action's label. */
export function swipeLabelKeyFor(action: SwipeAction): StringKey {
  switch (action) {
    case 'pin':
      return 'chats.swipe.pin';
    case 'read':
      return 'chats.swipe.read';
    case 'archive':
      return 'chats.swipe.archive';
    case 'mute':
      return 'chats.swipe.mute';
    case 'delete':
    default:
      return 'chats.swipe.delete';
  }
}

export function swipeIconFor(action: SwipeAction): keyof typeof Ionicons.glyphMap {
  switch (action) {
    case 'pin':
      return 'pin-outline';
    case 'read':
      return 'mail-open-outline';
    case 'archive':
      return 'archive-outline';
    case 'mute':
      return 'volume-mute-outline';
    case 'delete':
      return 'trash-outline';
    default:
      return 'ellipsis-horizontal';
  }
}

const styles = StyleSheet.create({
  wrap: {
    overflow: 'hidden',
  },
  actions: {
    ...StyleSheet.absoluteFill,
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
  },
  foreground: {
    width: '100%',
  },
  action: {
    flexDirection: 'row',
    alignItems: 'center',
  },
});
