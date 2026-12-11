import { createPortal } from 'react-dom';
import styled from 'styled-components';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useGochaTheme } from '../../theme';
import { useIsRtl } from '../ui/internal';
import type { DropdownMenuItem } from './DropdownMenu';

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
  // Raw CSS does not mirror like React Native's left/right, so flip the side in RTL.
  const isRtl = useIsRtl();
  const side: 'left' | 'right' = isRtl ? (anchor === 'right' ? 'left' : 'right') : anchor;

  if (!visible || typeof document === 'undefined') {
    return null;
  }

  return createPortal(
    <>
      <Backdrop
        aria-hidden
        onClick={onClose}
        style={{ backgroundColor: theme.overlayMenu.backdropColor }}
      />
      <MenuPanel
        $anchor={side}
        $menuTop={menuTop}
        $maxHeight={theme.overlayMenu.panelMaxHeight}
        $minWidth={theme.overlayMenu.panelMinWidth}
        $zIndex={theme.overlayMenu.zIndex}
        role="menu"
        style={{
          ['--gocha-menu-hover' as string]: theme.colors.surfaceAlt,
          backgroundColor: theme.colors.surface,
          borderColor: theme.colors.border,
          boxShadow: theme.elevation.high.boxShadow,
        }}>
        {items.map((item) => (
          <MenuButton
            key={item.id}
            type="button"
            role="menuitem"
            onClick={() => {
              onClose();
              item.onPress();
            }}>
            {item.icon ? (
              <Ionicons
                name={item.icon as keyof typeof Ionicons.glyphMap}
                size={18}
                color={item.destructive ? theme.colors.dangerText : theme.colors.textSecondary}
              />
            ) : null}
            <span
              style={{
                color: item.destructive ? theme.colors.dangerText : theme.colors.text,
                fontFamily: theme.typography.sans,
                fontSize: theme.text.body.fontSize,
              }}>
              {item.label}
            </span>
          </MenuButton>
        ))}
      </MenuPanel>
    </>,
    document.body,
  );
}

const Backdrop = styled.div`
  inset: 0;
  position: fixed;
  z-index: 999;
`;

const MenuPanel = styled.div<{
  $anchor: 'left' | 'right';
  $menuTop: number;
  $minWidth: number;
  $maxHeight: number;
  $zIndex: number;
}>`
  border: 1px solid;
  padding: 4px 0;
  border-radius: 14px;
  max-height: ${(p) => p.$maxHeight}px;
  min-width: ${(p) => p.$minWidth}px;
  overflow-y: auto;
  position: fixed;
  top: ${(p) => p.$menuTop}px;
  z-index: ${(p) => p.$zIndex};
  ${(p) => (p.$anchor === 'right' ? 'right: 16px;' : 'left: 16px;')}
`;

const MenuButton = styled.button`
  align-items: center;
  background: transparent;
  border: none;
  cursor: pointer;
  display: flex;
  gap: 12px;
  padding: 10px 16px;
  width: 100%;

  min-height: 44px;
  text-align: start;

  &:hover,
  &:focus-visible {
    background: var(--gocha-menu-hover);
    outline: none;
  }
`;

export type { DropdownMenuItem };
