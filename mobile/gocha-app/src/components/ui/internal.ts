import { createContext, useContext } from 'react';
import { I18nManager, Platform } from 'react-native';
import type Ionicons from '@expo/vector-icons/Ionicons';

import { useLanguage } from '../../i18n/LanguageContext';

export type IconName = keyof typeof Ionicons.glyphMap;

/**
 * Forces the glyph direction for a subtree. Only the component gallery uses
 * it, together with `style={{ direction: 'rtl' }}` on the same subtree, to
 * preview RTL without switching the app language.
 */
export const UiDirectionContext = createContext<'ltr' | 'rtl' | null>(null);

/**
 * Layout direction for mirroring directional icons (back arrow, chevron).
 * Flex rows mirror on their own; only glyphs need this. Web follows the
 * document `dir` set by the language provider, native follows I18nManager.
 */
export function useIsRtl(): boolean {
  const { rtl } = useLanguage();
  const forced = useContext(UiDirectionContext);
  if (forced !== null) {
    return forced === 'rtl';
  }
  return Platform.OS === 'web' ? rtl : I18nManager.isRTL;
}
