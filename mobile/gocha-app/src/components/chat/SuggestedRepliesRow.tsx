import { ScrollView, StyleSheet, View } from 'react-native';

import type { SuggestedReply } from '../../chat/suggestedReplies';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { Chip, IconButton } from '../ui';

type Props = {
  suggestions: SuggestedReply[];
  /** Tap: send it as it is, through the chat's normal send. */
  onSend: (text: string) => void;
  /** Touch and hold: put it in the composer to edit. */
  onEdit: (text: string) => void;
  /** The close button: hide the row for this question. */
  onDismiss: () => void;
};

/**
 * Suggested replies above the composer (4-07): up to three chips in one row
 * that scrolls sideways, and a close button. Nothing is rendered without
 * suggestions. Same on web and native.
 */
export function SuggestedRepliesRow({ suggestions, onSend, onEdit, onDismiss }: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const { colors, spacing } = theme;

  if (suggestions.length === 0) {
    return null;
  }

  return (
    <View
      accessibilityLabel={t('chat.suggested.label')}
      style={[styles.bar, { backgroundColor: colors.background, paddingStart: spacing.md }]}>
      <ScrollView
        horizontal
        keyboardShouldPersistTaps="handled"
        showsHorizontalScrollIndicator={false}
        style={styles.scroll}
        contentContainerStyle={[styles.row, { gap: spacing.sm, paddingVertical: spacing.sm }]}>
        {suggestions.map((suggestion) => (
          <Chip
            key={suggestion.id}
            label={suggestion.text}
            accessibilityHint={t('chat.suggested.hint')}
            // Screen readers offer "Edit" as an action, the same as touch and hold.
            longPressActionLabel={t('chat.suggested.edit')}
            onPress={() => onSend(suggestion.text)}
            onLongPress={() => onEdit(suggestion.text)}
          />
        ))}
      </ScrollView>
      <IconButton icon="close" variant="ghost" accessibilityLabel={t('chat.suggested.dismiss')} onPress={onDismiss} />
    </View>
  );
}

const styles = StyleSheet.create({
  bar: { flexDirection: 'row', alignItems: 'center', flexGrow: 0, flexShrink: 0 },
  scroll: { flex: 1 },
  row: { flexDirection: 'row', alignItems: 'center' },
});
