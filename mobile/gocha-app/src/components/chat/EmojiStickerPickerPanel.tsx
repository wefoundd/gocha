import { useState } from 'react';
import { Pressable, ScrollView, Text, View, StyleSheet } from 'react-native';

import { useChat } from '../../chat/ChatContext';
import { STICKER_PACKS } from '../../chat/seedData';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { SegmentedControl } from '../ui/SegmentedControl';

type Tab = 'emoji' | 'stickers';

type Props = {
  onPickEmoji: (emoji: string) => void;
  onPickSticker: (stickerKey: string) => void;
};

export function EmojiStickerPickerPanel({ onPickEmoji, onPickSticker }: Props) {
  const { theme } = useGochaTheme();
  const { colors, spacing } = theme;
  const { t } = useLanguage();
  const { emojiGrid, stickerEmoji } = useChat();
  const [tab, setTab] = useState<Tab>('emoji');

  return (
    <View
      style={[
        styles.panel,
        {
          backgroundColor: colors.surface,
          borderTopColor: colors.border,
        },
      ]}>
      <View style={{ paddingHorizontal: spacing.md, paddingTop: spacing.sm, paddingBottom: spacing.sm }}>
        <SegmentedControl<Tab>
          accessibilityLabel={t('chat.emojiStickers')}
          value={tab}
          onChange={setTab}
          options={[
            { value: 'emoji', label: t('chat.emoji') },
            { value: 'stickers', label: t('chat.stickers') },
          ]}
        />
      </View>

      <ScrollView
        style={styles.scroll}
        contentContainerStyle={styles.scrollContent}
        showsVerticalScrollIndicator
        nestedScrollEnabled>
        {tab === 'emoji' ? (
          <View style={styles.grid}>
            {emojiGrid.map((emoji) => (
              <Pressable key={emoji} accessibilityRole="button" accessibilityLabel={emoji} onPress={() => onPickEmoji(emoji)} style={styles.emojiCell}>
                <Text style={{ fontSize: 26 }}>{emoji}</Text>
              </Pressable>
            ))}
          </View>
        ) : (
          STICKER_PACKS.map((pack) => (
            <View key={pack.id} style={styles.pack}>
              <Text
                style={[
                  theme.text.small,
                  { color: colors.textSecondary, fontFamily: theme.typography.sans, marginBottom: spacing.sm },
                ]}>
                {pack.name}
              </Text>
              <View style={styles.grid}>
                {pack.stickers.map((key) => (
                  <Pressable key={key} onPress={() => onPickSticker(key)} style={styles.stickerCell}>
                    <Text style={{ fontSize: 32 }}>{stickerEmoji[key] ?? '⭐'}</Text>
                  </Pressable>
                ))}
              </View>
            </View>
          ))
        )}
      </ScrollView>
    </View>
  );
}

const styles = StyleSheet.create({
  panel: {
    borderTopWidth: StyleSheet.hairlineWidth,
    height: 260,
  },
  scroll: {
    flex: 1,
  },
  scrollContent: {
    paddingHorizontal: 12,
    paddingBottom: 12,
  },
  grid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: 4,
  },
  emojiCell: {
    width: 44,
    height: 44,
    alignItems: 'center',
    justifyContent: 'center',
  },
  stickerCell: {
    width: 52,
    height: 52,
    alignItems: 'center',
    justifyContent: 'center',
  },
  pack: {
    marginBottom: 12,
  },
});
