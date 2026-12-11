import { Modal, Pressable, ScrollView, Text, View, StyleSheet } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useGochaTheme } from '../../theme';
import { useAfterModalDismiss } from './useAfterModalDismiss';

export type DropdownMenuItem = {
  id: string;
  label: string;
  icon?: string;
  destructive?: boolean;
  onPress: () => void;
};

type Props = {
  visible: boolean;
  anchor?: 'right' | 'left';
  menuTop?: number;
  items: DropdownMenuItem[];
  onClose: () => void;
};

export function DropdownMenu({
  visible,
  anchor = 'right',
  menuTop = 72,
  items,
  onClose,
}: Props) {
  const { theme } = useGochaTheme();
  const { runAfterDismiss, onDismiss } = useAfterModalDismiss();

  // Stays mounted while hidden so iOS can report onDismiss after closing.
  return (
    <Modal
      transparent
      animationType="fade"
      visible={visible}
      onRequestClose={onClose}
      onDismiss={onDismiss}>
      <View style={styles.overlay}>
        <Pressable
          style={[styles.backdrop, { backgroundColor: theme.overlayMenu.backdropColor }]}
          onPress={onClose}
          accessibilityLabel="Close menu"
        />
        <View
          style={[
            styles.menu,
            anchor === 'right' ? styles.menuRight : styles.menuLeft,
            {
              top: menuTop,
              minWidth: theme.overlayMenu.panelMinWidth,
              maxHeight: theme.overlayMenu.panelMaxHeight,
              backgroundColor: theme.colors.surface,
              borderColor: theme.colors.border,
              borderRadius: theme.radii.card,
              ...theme.elevation.high,
              zIndex: theme.overlayMenu.zIndex,
            },
          ]}>
          <ScrollView bounces={false} keyboardShouldPersistTaps="handled">
            {items.map((item) => (
              <Pressable
                key={item.id}
                onPress={() => {
                  onClose();
                  runAfterDismiss(item.onPress);
                }}
                accessibilityRole="menuitem"
                style={({ pressed }) => [
                  styles.row,
                  {
                    minHeight: theme.sizes.touch,
                    gap: theme.spacing.md,
                    paddingHorizontal: theme.spacing.lg,
                    backgroundColor: pressed ? theme.colors.surfaceAlt : 'transparent',
                  },
                ]}>
                {item.icon ? (
                  <Ionicons
                    name={item.icon as keyof typeof Ionicons.glyphMap}
                    size={theme.sizes.icon}
                    color={item.destructive ? theme.colors.dangerText : theme.colors.textSecondary}
                  />
                ) : null}
                <Text
                  style={[
                    theme.text.body,
                    {
                      color: item.destructive ? theme.colors.dangerText : theme.colors.text,
                      fontFamily: theme.typography.sans,
                    },
                  ]}>
                  {item.label}
                </Text>
              </Pressable>
            ))}
          </ScrollView>
        </View>
      </View>
    </Modal>
  );
}

const styles = StyleSheet.create({
  overlay: {
    flex: 1,
  },
  backdrop: {
    ...StyleSheet.absoluteFill,
  },
  menu: {
    position: 'absolute',
    borderWidth: StyleSheet.hairlineWidth,
    overflow: 'hidden',
    paddingVertical: 4,
  },
  menuRight: { right: 16 },
  menuLeft: { left: 16 },
  row: {
    flexDirection: 'row',
    alignItems: 'center',
  },
});
