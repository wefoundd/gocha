import { View } from 'react-native';

import { isCallableChat, useCalls } from '../../calls/CallProvider';
import type { ChatRecord } from '../../chat/types';
import { useLanguage } from '../../i18n/LanguageContext';
import { IconButton } from '../ui';

/**
 * Voice and video call buttons for a 1:1 chat header. Nothing renders while
 * calls are switched off (`calls.enabled` in /api/meta), for groups, lists,
 * the assistant, or a blocked chat.
 */
export function ChatCallButtons({ chat }: { chat: ChatRecord }) {
  const calls = useCalls();
  const { t } = useLanguage();
  if (!calls.state.enabled || !isCallableChat(chat)) {
    return null;
  }
  const start = (kind: 'audio' | 'video') => calls.start(Number(chat.id), kind, chat.name);
  return (
    <View style={{ flexDirection: 'row' }}>
      <IconButton
        icon="videocam-outline"
        accessibilityLabel={t('calls.videoCall')}
        onPress={() => start('video')}
        testID="chat-video-call"
      />
      <IconButton
        icon="call-outline"
        accessibilityLabel={t('calls.voiceCall')}
        onPress={() => start('audio')}
        testID="chat-voice-call"
      />
    </View>
  );
}
