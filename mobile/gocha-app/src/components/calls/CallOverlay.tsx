import { useEffect, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { useCalls } from '../../calls/CallProvider';
import type { CallOutcome, CallSession } from '../../calls/callState';
import { formatCallDuration } from '../../calls/types';
import { useChat } from '../../chat/ChatContext';
import { useAuth } from '../../context/AuthContext';
import type { StringKey } from '../../i18n/strings';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';
import { Avatar } from '../app/Avatar';
import { Button, IconButton, Sheet } from '../ui';
import { CallVideoView } from './CallVideoView';
import { CallParticipantsSheet, GroupCallStage } from './GroupCallStage';

const OUTCOME_TEXT: Record<CallOutcome, StringKey> = {
  ended: 'calls.outcomeEnded',
  declined: 'calls.outcomeDeclined',
  noAnswer: 'calls.outcomeNoAnswer',
  missed: 'calls.outcomeMissed',
  cancelled: 'calls.outcomeCancelled',
  answeredElsewhere: 'calls.outcomeAnsweredElsewhere',
  declinedElsewhere: 'calls.outcomeEnded',
  busy: 'calls.outcomeBusy',
  blocked: 'calls.outcomeBlocked',
  unavailable: 'calls.outcomeUnavailable',
  failed: 'calls.outcomeFailed',
  updateRequired: 'calls.outcomeUpdateRequired',
  encryptionFailed: 'calls.outcomeEncryptionFailed',
  left: 'calls.outcomeLeft',
  disconnected: 'calls.outcomeDisconnected',
  tooLarge: 'calls.outcomeTooLarge',
};

function useCallClock(session: CallSession | null): number | null {
  const [now, setNow] = useState(() => Date.now());
  const running = session?.phase === 'joined' && session.answeredAtMs !== null;
  useEffect(() => {
    if (!running) return;
    setNow(Date.now());
    const timer = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(timer);
  }, [running]);
  if (!running || session?.answeredAtMs == null) return null;
  return Math.max(0, Math.floor((now - session.answeredAtMs) / 1000));
}

/**
 * The call screens, drawn above the whole app while a call is on:
 * incoming (accept / decline), outgoing ("Calling…", cancel), in the call
 * (video, controls, duration, poor-connection hint) and a short "ended" state.
 * Group calls (1B-06) show the group name, an active-speaker view (voice) or
 * a paged grid (video), and a participant list.
 */
export function CallOverlay() {
  const calls = useCalls();
  const { theme } = useGochaTheme();
  const { t } = useLanguage();
  const insets = useSafeAreaInsets();
  const { getChat } = useChat();
  const { user } = useAuth();
  const { session, controls, quality, video, notice, supportsSpeaker, remotes, audioOnly, encrypted } = calls.state;
  const seconds = useCallClock(session);
  const [peopleOpen, setPeopleOpen] = useState(false);
  const sessionKey = session?.key;
  useEffect(() => setPeopleOpen(false), [sessionKey]);

  const noticeSheet =
    notice?.kind === 'alreadyInCall' ? (
      <Sheet
        visible
        onClose={calls.dismissNotice}
        closeLabel={t('calls.close')}
        title={t('calls.alreadyInCallTitle')}
        footer={
          <View style={{ gap: theme.spacing.sm }}>
            {notice.callId !== null ? (
              <Button
                label={t('calls.leaveOtherCall')}
                variant="destructive"
                fullWidth
                onPress={() => notice.callId !== null && calls.leaveOtherCall(notice.callId)}
              />
            ) : null}
            <Button label={t('calls.close')} variant="secondary" fullWidth onPress={calls.dismissNotice} />
          </View>
        }>
        <Text style={[theme.text.body, { color: theme.colors.mutedForeground, fontFamily: theme.typography.sans }]}>
          {t('calls.alreadyInCallBody')}
        </Text>
      </Sheet>
    ) : null;

  if (!session) {
    return noticeSheet;
  }

  const chat = getChat(String(session.conversationId));
  const name = chat?.name || session.peerName || t('calls.unknownPeer');
  const isVideo = session.kind === 'video';
  const isGroup = session.isGroup;
  // A join from the group banner never rang: it shows the in-call controls while it connects.
  const incomingRinging =
    session.direction === 'incoming' && !session.join && (session.phase === 'ringing' || session.phase === 'accepting');
  const outgoingRinging = session.direction === 'outgoing' && (session.phase === 'starting' || session.phase === 'ringing');
  const inCall = session.phase === 'joined';
  const ended = session.phase === 'ended';

  let status: string;
  if (ended) {
    status = t(OUTCOME_TEXT[session.outcome ?? 'ended']);
  } else if (incomingRinging) {
    status = isGroup
      ? t(isVideo ? 'calls.incomingGroupVideo' : 'calls.incomingGroupVoice')
      : t(isVideo ? 'calls.incomingVideo' : 'calls.incomingVoice');
  } else if (outgoingRinging) {
    status = t('calls.calling');
  } else if (session.media === 'reconnecting') {
    status = t('calls.reconnecting');
  } else if (session.media !== 'connected' && seconds === null) {
    status = t('calls.connecting');
  } else {
    status = seconds !== null ? formatCallDuration(seconds) : t('calls.connecting');
  }

  // A group call draws every video in its own stage.
  const groupStage = isGroup && !ended && (inCall || (session.join && session.phase === 'accepting'));
  const remote = !ended && !isGroup ? video.remote : null;
  const local = !ended && !isGroup && controls.cameraOn ? video.local : null;
  const onVideo = Boolean(remote);
  const textColor = onVideo ? theme.colors.primaryForeground : theme.colors.cardForeground;
  const subColor = onVideo ? theme.colors.primaryForeground : theme.colors.mutedForeground;

  return (
    <View
      style={[StyleSheet.absoluteFill, styles.root, { backgroundColor: theme.colors.background }]}
      accessibilityViewIsModal>
      {remote ? <CallVideoView video={remote} style={StyleSheet.absoluteFill} /> : null}
      {onVideo ? <View style={[StyleSheet.absoluteFill, { backgroundColor: theme.colors.scrim, opacity: 0.25 }]} /> : null}

      <View
        style={[
          styles.header,
          { paddingTop: insets.top + theme.spacing.xl, paddingHorizontal: theme.spacing.lg, gap: theme.spacing.sm },
        ]}>
        {!onVideo && !groupStage ? (
          <Avatar label={chat?.avatarLabel ?? name.slice(0, 1).toUpperCase()} color={chat?.avatarColor} size={88} />
        ) : null}
        <Text
          numberOfLines={1}
          accessibilityRole="header"
          style={[theme.text.title, { color: textColor, fontFamily: theme.typography.sans }]}>
          {name}
        </Text>
        <Text
          accessibilityLiveRegion="polite"
          style={[theme.text.label, { color: subColor, fontFamily: theme.typography.sans, fontWeight: '400' }]}>
          {status}
        </Text>
        {/* Only while every track in the room is end-to-end encrypted. The word says no more
            than that: the server holds the call's key (docs/design/calls.md section 4). */}
        {inCall && encrypted ? (
          <View style={[styles.encrypted, { gap: theme.spacing.xs }]} accessible accessibilityLabel={t('calls.encrypted')}>
            <Ionicons name="lock-closed" size={12} color={subColor} />
            <Text style={[theme.text.caption, { color: subColor, fontFamily: theme.typography.sans }]}>
              {t('calls.encrypted')}
            </Text>
          </View>
        ) : null}
        {!ended && notice?.kind === 'micUnavailable' ? (
          <View
            style={[
              styles.pill,
              {
                backgroundColor: theme.colors.card,
                borderRadius: theme.radii.pill,
                paddingHorizontal: theme.spacing.md,
                paddingVertical: theme.spacing.xs,
              },
            ]}>
            <Text style={[theme.text.caption, { color: theme.colors.cardForeground, fontFamily: theme.typography.sans }]}>
              {t('calls.micUnavailable')}
            </Text>
          </View>
        ) : null}
        {inCall && isGroup && isVideo && audioOnly ? (
          <View
            style={[
              styles.pill,
              {
                backgroundColor: theme.colors.card,
                borderRadius: theme.radii.pill,
                paddingHorizontal: theme.spacing.md,
                paddingVertical: theme.spacing.xs,
              },
            ]}>
            <Text style={[theme.text.caption, { color: theme.colors.cardForeground, fontFamily: theme.typography.sans }]}>
              {t('calls.audioOnly')}
            </Text>
          </View>
        ) : inCall && quality === 'poor' ? (
          <View
            style={[
              styles.pill,
              {
                backgroundColor: theme.colors.card,
                borderRadius: theme.radii.pill,
                paddingHorizontal: theme.spacing.md,
                paddingVertical: theme.spacing.xs,
              },
            ]}>
            <Text style={[theme.text.caption, { color: theme.colors.cardForeground, fontFamily: theme.typography.sans }]}>
              {t('calls.poorConnection')}
            </Text>
          </View>
        ) : null}
      </View>

      {groupStage ? (
        <View style={{ flex: 1, marginBottom: insets.bottom + theme.spacing.xl + 96 }}>
          <GroupCallStage
            isVideo={isVideo}
            remotes={remotes}
            participants={session.participants}
            localVideo={controls.cameraOn ? video.local : null}
            mirror={controls.frontCamera}
            muted={controls.muted}
            audioOnly={audioOnly}
          />
        </View>
      ) : null}

      {local ? (
        <CallVideoView
          video={local}
          mirror={controls.frontCamera}
          style={[
            styles.selfView,
            {
              top: insets.top + theme.spacing.lg,
              end: theme.spacing.lg,
              borderRadius: theme.radii.card,
              borderColor: theme.colors.border,
            },
          ]}
        />
      ) : null}

      <View
        style={[
          styles.controls,
          {
            paddingBottom: insets.bottom + theme.spacing.xl,
            paddingHorizontal: theme.spacing.lg,
            gap: theme.spacing.xl,
          },
        ]}>
        {incomingRinging ? (
          <>
            <IconButton
              size="large"
              icon="close"
              variant="destructive"
              accessibilityLabel={t(session.phase === 'accepting' ? 'calls.hangUp' : 'calls.decline')}
              caption={t(session.phase === 'accepting' ? 'calls.hangUp' : 'calls.decline')}
              // While the accept is out this hangs up (leave), so the user is never stuck.
              onPress={session.phase === 'accepting' ? calls.hangUp : calls.decline}
              testID="call-decline"
            />
            <IconButton
              size="large"
              icon={isVideo ? 'videocam' : 'call'}
              variant="primary"
              accessibilityLabel={t('calls.accept')}
              caption={t('calls.accept')}
              onPress={calls.accept}
              disabled={session.phase === 'accepting'}
              testID="call-accept"
            />
          </>
        ) : ended ? null : (
          <>
            <IconButton
              size="large"
              icon={controls.muted ? 'mic-off' : 'mic'}
              variant={controls.muted ? 'selected' : 'secondary'}
              accessibilityLabel={t(controls.muted ? 'calls.unmute' : 'calls.mute')}
              onPress={calls.toggleMute}
              testID="call-mute"
            />
            {isVideo ? (
              <IconButton
                size="large"
                icon={controls.cameraOn ? 'videocam' : 'videocam-off'}
                variant={controls.cameraOn ? 'secondary' : 'selected'}
                accessibilityLabel={t(controls.cameraOn ? 'calls.cameraOff' : 'calls.cameraOn')}
                onPress={calls.toggleCamera}
                testID="call-camera"
              />
            ) : null}
            {isVideo && controls.cameraOn && inCall ? (
              <IconButton
                size="large"
                icon="camera-reverse-outline"
                variant="secondary"
                accessibilityLabel={t('calls.flipCamera')}
                onPress={calls.flipCamera}
                testID="call-flip"
              />
            ) : null}
            {isGroup ? (
              <IconButton
                size="large"
                icon="people"
                variant="secondary"
                accessibilityLabel={t('calls.participants')}
                onPress={() => setPeopleOpen(true)}
                testID="call-participants"
              />
            ) : null}
            {supportsSpeaker ? (
              <IconButton
                size="large"
                icon={controls.speakerOn ? 'volume-high' : 'volume-medium-outline'}
                variant={controls.speakerOn ? 'selected' : 'secondary'}
                accessibilityLabel={t('calls.speaker')}
                onPress={calls.toggleSpeaker}
                testID="call-speaker"
              />
            ) : null}
            <IconButton
              size="large"
              icon="call"
              variant="destructive"
              accessibilityLabel={t(outgoingRinging ? 'calls.cancel' : 'calls.hangUp')}
              onPress={calls.hangUp}
              testID="call-hangup"
              style={styles.hangUp}
            />
          </>
        )}
      </View>
      {isGroup && !ended ? (
        <CallParticipantsSheet
          visible={peopleOpen}
          onClose={() => setPeopleOpen(false)}
          viewerId={user?.id ?? null}
          participants={session.participants}
          remotes={remotes}
          muted={controls.muted}
        />
      ) : null}
      {noticeSheet}
    </View>
  );
}

const styles = StyleSheet.create({
  root: { zIndex: 1000, elevation: 1000 },
  header: { alignItems: 'center' },
  pill: {},
  encrypted: { flexDirection: 'row', alignItems: 'center' },
  selfView: {
    position: 'absolute',
    width: 96,
    height: 128,
    overflow: 'hidden',
    borderWidth: StyleSheet.hairlineWidth,
  },
  controls: {
    position: 'absolute',
    start: 0,
    end: 0,
    bottom: 0,
    flexDirection: 'row',
    justifyContent: 'center',
    alignItems: 'flex-start',
    flexWrap: 'wrap',
  },
  hangUp: { transform: [{ rotate: '135deg' }] },
});
