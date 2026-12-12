import type { ReactNode } from 'react';
import {
  Modal,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { useGochaTheme } from '../../theme';
import { useKeyboardInset } from './useKeyboardInset';

export type SheetProps = {
  visible: boolean;
  /** Called by the close button, backdrop tap, Android back and web Escape. */
  onClose: () => void;
  /** Screen-reader label for the close button. Pass `t(...)`. */
  closeLabel: string;
  title?: string;
  /** Scrolls when taller than the sheet. */
  children: ReactNode;
  /** Side padding around the content. Set false when the content is `ListRow`s. */
  padded?: boolean;
  /** Pinned under the content, e.g. one or two full-width Buttons. */
  footer?: ReactNode;
  /**
   * iOS: fires after the sheet has fully closed. Use it (see
   * `useAfterModalDismiss`) before opening another modal or the share sheet.
   */
  onDismiss?: () => void;
  testID?: string;
};

/**
 * Modal bottom sheet for short tasks and choices. Full-width on phones,
 * capped and centred on wide web windows. No drag-to-dismiss.
 */
export function Sheet({
  visible,
  onClose,
  closeLabel,
  title,
  children,
  padded = true,
  footer,
  onDismiss,
  testID,
}: SheetProps) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes, radii } = theme;
  const insets = useSafeAreaInsets();
  // Inputs in the sheet stay above the keyboard on iOS and Android (edge-to-edge).
  const keyboardInset = useKeyboardInset();

  return (
    <Modal
      visible={visible}
      transparent
      animationType="fade"
      statusBarTranslucent
      onRequestClose={onClose}
      onDismiss={onDismiss}>
      <View style={[styles.fill, { paddingBottom: keyboardInset }]}>
        {/* The close button is the accessible way out; the backdrop is pointer-only. */}
        <Pressable
          accessible={false}
          focusable={false}
          importantForAccessibility="no"
          onPress={onClose}
          style={[StyleSheet.absoluteFill, { backgroundColor: colors.scrim }]}
        />
        <View
          accessibilityViewIsModal
          testID={testID}
          style={[
            styles.sheet,
            {
              backgroundColor: colors.card,
              borderTopLeftRadius: radii.sheet,
              borderTopRightRadius: radii.sheet,
              paddingBottom: keyboardInset > 0 ? spacing.lg : Math.max(insets.bottom, spacing.lg),
            },
          ]}>
          <View
            style={[
              styles.header,
              { minHeight: sizes.touch, paddingStart: spacing.lg, paddingEnd: spacing.xs },
            ]}>
            <Text
              accessibilityRole="header"
              numberOfLines={2}
              style={[
                theme.text.title,
                styles.title,
                { color: colors.cardForeground, fontFamily: theme.typography.sans },
              ]}>
              {title ?? ''}
            </Text>
            <Pressable
              accessibilityRole="button"
              accessibilityLabel={closeLabel}
              onPress={onClose}
              style={({ pressed }) => [
                styles.close,
                { width: sizes.touch, height: sizes.touch, opacity: pressed ? 0.6 : 1 },
              ]}>
              <Ionicons name="close" size={sizes.iconLg} color={colors.mutedForeground} />
            </Pressable>
          </View>
          <ScrollView
            keyboardShouldPersistTaps="handled"
            style={styles.body}
            contentContainerStyle={{
              paddingHorizontal: padded ? spacing.lg : 0,
              paddingBottom: spacing.sm,
            }}>
            {children}
          </ScrollView>
          {footer ? (
            <View
              style={{
                paddingHorizontal: spacing.lg,
                paddingTop: spacing.md,
                gap: spacing.sm,
              }}>
              {footer}
            </View>
          ) : null}
        </View>
      </View>
    </Modal>
  );
}

const styles = StyleSheet.create({
  fill: {
    flex: 1,
    justifyContent: 'flex-end',
  },
  sheet: {
    width: '100%',
    maxWidth: 520,
    maxHeight: '85%',
    alignSelf: 'center',
  },
  header: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  title: {
    flex: 1,
  },
  close: {
    alignItems: 'center',
    justifyContent: 'center',
  },
  body: {
    flexShrink: 1,
  },
});
