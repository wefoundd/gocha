import { useEffect } from 'react';
import { Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { isCallableGroup, useCallActions, useCallState } from '../../calls/CallProvider';
import { isSessionLive } from '../../calls/callState';
import type { ChatRecord } from '../../chat/types';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { Button } from '../ui';

/**
 * "Call in progress · Join" under a group chat's header (1B-06). The engine
 * reads `GET /conversations/{id}/calls/active` while this chat is open and
 * follows `call.*` events; it polls only while calls are on and the socket is
 * down. Hidden while calls are off, with no live call, or when this device is
 * already in that call.
 */
export function GroupCallBanner({ chat }: { chat: ChatRecord }) {
  const calls = useCallActions();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const group = isCallableGroup(chat);
  const conversationId = Number(chat.id);
  const enabled = useCallState((state) => state.enabled);
  const chatCall = useCallState((state) => state.chatCall);
  const liveCallId = useCallState((state) => (isSessionLive(state.session) ? state.session.callId : null));
  const { watchChat } = calls;

  useEffect(() => {
    if (!enabled || !group) return;
    return watchChat(conversationId);
  }, [enabled, group, conversationId, watchChat]);

  const call = chatCall?.conversationId === conversationId ? chatCall.call : null;
  if (!enabled || !group || !call || liveCallId === call.id) {
    return null;
  }
  const inCall = call.participants.filter((row) => row.state === 'accepted').length;

  return (
    <View
      style={{
        flexDirection: 'row',
        alignItems: 'center',
        gap: theme.spacing.md,
        paddingHorizontal: theme.spacing.lg,
        paddingVertical: theme.spacing.sm,
        backgroundColor: theme.colors.muted,
        borderBottomColor: theme.colors.border,
        borderBottomWidth: 1,
      }}
      accessibilityLiveRegion="polite">
      <Ionicons name={call.kind === 'video' ? 'videocam' : 'call'} size={theme.sizes.icon} color={theme.colors.primaryText} />
      <View style={{ flex: 1 }}>
        <Text style={[theme.text.label, { color: theme.colors.cardForeground, fontFamily: theme.typography.sans }]}>
          {t('calls.groupCallInProgress')}
        </Text>
        {inCall > 0 ? (
          <Text style={[theme.text.caption, { color: theme.colors.mutedForeground, fontFamily: theme.typography.sans }]}>
            {t('calls.inCallCount').replace('{count}', String(inCall))}
          </Text>
        ) : null}
      </View>
      <Button
        label={t('calls.join')}
        size="small"
        onPress={() => calls.join(call, chat.name)}
        testID="group-call-join"
      />
    </View>
  );
}
