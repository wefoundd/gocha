import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';

import type { VoiceTranscript } from '../../chat/voiceTranscript';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';

type Props = {
  transcript?: VoiceTranscript;
  outgoing: boolean;
};

/**
 * Under a voice note (2-08): "Transcribing…" while the server works on it,
 * then a collapsed "Show transcript" that opens the text. A translated
 * transcript can switch to the original, like a translated text message.
 * Shared by native and web (the player has twins; this does not).
 */
export function VoiceTranscriptView({ transcript, outgoing }: Props) {
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const [open, setOpen] = useState(false);
  const [showOriginal, setShowOriginal] = useState(false);

  if (!transcript) {
    return null;
  }

  const muted = outgoing ? theme.colors.primaryForeground : theme.colors.mutedForeground;
  const body = outgoing ? theme.colors.primaryForeground : theme.colors.cardForeground;
  const small = { fontFamily: theme.typography.sans, fontSize: 12 };

  if (transcript.state === 'pending') {
    return (
      <Text accessibilityLiveRegion="polite" style={[small, styles.line, { color: muted, opacity: 0.8 }]}>
        {t('chat.transcribing')}
      </Text>
    );
  }

  return (
    <View style={styles.line}>
      <Pressable
        onPress={() => setOpen((value) => !value)}
        accessibilityRole="button"
        accessibilityState={{ expanded: open }}
        hitSlop={6}>
        <Text style={[small, { color: muted, textDecorationLine: 'underline' }]}>
          {open ? t('chat.hideTranscript') : t('chat.showTranscript')}
        </Text>
      </Pressable>
      {open ? (
        <>
          <Text selectable style={[styles.text, { color: body, fontFamily: theme.typography.sans }]}>
            {showOriginal ? transcript.originalText : transcript.text}
          </Text>
          {transcript.isTranslated ? (
            <Pressable onPress={() => setShowOriginal((value) => !value)} accessibilityRole="button" hitSlop={6}>
              <Text style={[small, { color: muted }]}>
                {showOriginal ? t('chat.showTranslation') : t('chat.showOriginal')}
              </Text>
            </Pressable>
          ) : null}
        </>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  line: {
    marginTop: 4,
    gap: 4,
    maxWidth: 240,
  },
  text: {
    fontSize: 14,
    lineHeight: 19,
  },
});
