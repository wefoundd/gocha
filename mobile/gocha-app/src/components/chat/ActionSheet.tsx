import { Modal, Pressable, View, Text, StyleSheet, ScrollView } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { useAfterModalDismiss } from '../app/useAfterModalDismiss';

import { useGochaTheme } from '../../theme';

export type ActionSheetItem = {
  id: string;
  label: string;
  /** Optional leading Ionicon name (outline). */
  icon?: string;
  destructive?: boolean;
  onPress: () => void;
};

type Props = {
  visible: boolean;
  title?: string;
  items: ActionSheetItem[];
  onClose: () => void;
};

/** A short list of actions in a bottom sheet (long-press menus, pickers). */
export function ActionSheet({ visible, title, items, onClose }: Props) {
  const { runAfterDismiss, onDismiss } = useAfterModalDismiss();
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes, radii } = theme;
  const insets = useSafeAreaInsets();
  const font = { fontFamily: theme.typography.sans };

  return (
    <Modal
      visible={visible}
      transparent
      animationType="fade"
      onRequestClose={onClose}
      onDismiss={onDismiss}>
      <Pressable
        style={[
          styles.backdrop,
          { backgroundColor: colors.scrim, padding: spacing.sm, paddingBottom: Math.max(insets.bottom, spacing.sm) },
        ]}
        onPress={onClose}>
        <View
          accessibilityViewIsModal
          style={[
            styles.sheet,
            {
              backgroundColor: colors.surface,
              borderRadius: radii.sheet,
              paddingVertical: spacing.xs,
              ...theme.elevation.high,
            },
          ]}>
          {title ? (
            <Text
              accessibilityRole="header"
              numberOfLines={2}
              style={[
                theme.text.caption,
                font,
                {
                  color: colors.textSecondary,
                  textAlign: 'center',
                  paddingHorizontal: spacing.lg,
                  paddingVertical: spacing.sm,
                  borderBottomColor: colors.border,
                  borderBottomWidth: StyleSheet.hairlineWidth,
                },
              ]}>
              {title}
            </Text>
          ) : null}
          <ScrollView bounces={false}>
            {items.map((item) => {
              const color = item.destructive ? colors.dangerText : colors.text;
              return (
                <Pressable
                  key={item.id}
                  accessibilityRole="button"
                  onPress={() => {
                    onClose();
                    runAfterDismiss(item.onPress);
                  }}
                  style={({ pressed }) => [
                    styles.row,
                    {
                      minHeight: sizes.touch + spacing.xs,
                      gap: spacing.md,
                      paddingHorizontal: spacing.lg,
                      backgroundColor: pressed ? colors.surfaceAlt : 'transparent',
                    },
                  ]}>
                  {item.icon ? (
                    <Ionicons
                      name={item.icon as keyof typeof Ionicons.glyphMap}
                      size={sizes.icon}
                      color={item.destructive ? colors.dangerText : colors.textSecondary}
                    />
                  ) : null}
                  <Text style={[theme.text.body, font, { color }]}>{item.label}</Text>
                </Pressable>
              );
            })}
          </ScrollView>
        </View>
      </Pressable>
    </Modal>
  );
}

const styles = StyleSheet.create({
  backdrop: {
    flex: 1,
    justifyContent: 'flex-end',
  },
  sheet: {
    width: '100%',
    maxWidth: 520,
    alignSelf: 'center',
    maxHeight: '70%',
    overflow: 'hidden',
  },
  row: {
    flexDirection: 'row',
    alignItems: 'center',
  },
});
