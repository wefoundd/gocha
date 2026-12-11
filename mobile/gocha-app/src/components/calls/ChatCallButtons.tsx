import { View } from 'react-native';

import { isCallableChat, isCallableGroup, useCalls } from '../../calls/CallProvider';
import type { ChatRecord } from '../../chat/types';
import { useLanguage } from '../../i18n/LanguageContext';
import { IconButton } from '../ui';

/**
 * Voice and video call buttons for a 1:1 or group chat header. Nothing renders
 * while calls are switched off (`calls.enabled` in /api/meta), for lists, the
 * assistant, or a blocked chat. In a group with a call going on, starting one
 * joins it (the server answers `CALL_IN_PROGRESS`).
 */
export function ChatCallButtons({ chat }: { chat: ChatRecord }) {
  const calls = useCalls();
  const { t } = useLanguage();
  const group = isCallableGroup(chat);
  if (!calls.state.enabled || !(group || isCallableChat(chat))) {
    return null;
  }
  const start = (kind: 'audio' | 'video') => calls.start(Number(chat.id), kind, chat.name, group);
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
