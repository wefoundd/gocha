import { I18nManager, Platform } from 'react-native';
import type Ionicons from '@expo/vector-icons/Ionicons';

import { useLanguage } from '../../i18n/LanguageContext';

export type IconName = keyof typeof Ionicons.glyphMap;

/**
 * Layout direction for mirroring directional icons (back arrow, chevron).
 * Flex rows mirror on their own; only glyphs need this. Web follows the
 * document `dir` set by the language provider, native follows I18nManager.
 */
export function useIsRtl(): boolean {
  const { rtl } = useLanguage();
  return Platform.OS === 'web' ? rtl : I18nManager.isRTL;
}
