import { useEffect, useRef, useState } from 'react';
import { Pressable, Text, View, StyleSheet, Platform } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { createVoiceRecording, type RecordedVoice } from '../../chat/voiceRecording';
import { formatVoiceDuration } from '../../chat/attachments';
import { useLanguage } from '../../i18n/LanguageContext';
import { useIsRtl } from '../ui/internal';
import { useGochaTheme } from '../../theme';

type Props = {
  onComplete: (voice: RecordedVoice) => void;
  onCancel: () => void;
};

type TimerFallback = {
  pause: () => void;
  resume: () => void;
  isPaused: () => boolean;
  getElapsedSec: () => number;
  stop: () => RecordedVoice;
  cancel: () => void;
};

function createTimerFallback(): TimerFallback {
  let paused = false;
  let startMs = Date.now();
  let pausedTotalMs = 0;
  let pauseStartedMs: number | null = null;

  function elapsedMs() {
    const pauseExtra = pauseStartedMs ? Date.now() - pauseStartedMs : 0;
    return Math.max(0, Date.now() - startMs - pausedTotalMs - pauseExtra);
  }

  return {
    pause() {
      if (paused) return;
      paused = true;
      pauseStartedMs = Date.now();
    },
    resume() {
      if (!paused) return;
      if (pauseStartedMs) {
        pausedTotalMs += Date.now() - pauseStartedMs;
      }
      pauseStartedMs = null;
      paused = false;
    },
    isPaused: () => paused,
    getElapsedSec: () => Math.floor(elapsedMs() / 1000),
    stop() {
      return {
        uri: '',
        mimeType: 'audio/webm',
        durationSec: Math.max(1, Math.round(elapsedMs() / 1000)),
      };
    },
    cancel() {},
  };
}

type RecordingSession = Awaited<ReturnType<typeof createVoiceRecording>> | TimerFallback;

export function VoiceRecorderBar({ onComplete, onCancel }: Props) {
  const { theme } = useGochaTheme();
  const { colors, spacing, sizes } = theme;
  const { t } = useLanguage();
  const rtl = useIsRtl();
  const insets = useSafeAreaInsets();
  const controlsRef = useRef<RecordingSession | null>(null);
  const [seconds, setSeconds] = useState(0);
  const [paused, setPaused] = useState(false);
  const [ready, setReady] = useState(false);
  const [sending, setSending] = useState(false);
  // The parent passes a new onCancel on every render; reading it through a ref
  // keeps a re-render from cancelling and restarting the recording.
  const onCancelRef = useRef(onCancel);
  onCancelRef.current = onCancel;

  useEffect(() => {
    let active = true;
    let timer: ReturnType<typeof setInterval> | null = null;

    createVoiceRecording()
      .then((controls) => {
        if (!active) {
          controls?.cancel();
          return;
        }
        if (!controls && Platform.OS === 'web') {
          onCancelRef.current();
          return;
        }
        controlsRef.current = controls ?? createTimerFallback();
        setReady(true);
        timer = setInterval(() => {
          const session = controlsRef.current;
          if (!session) return;
          setSeconds(session.getElapsedSec());
          setPaused(session.isPaused());
        }, 200);
      })
      .catch(() => {
        if (active) {
          onCancelRef.current();
        }
      });

    return () => {
      active = false;
      if (timer) clearInterval(timer);
      controlsRef.current?.cancel();
      controlsRef.current = null;
    };
  }, []);

  function togglePause() {
    const session = controlsRef.current;
    if (!session) return;
    if (session.isPaused()) {
      session.resume();
      setPaused(false);
      return;
    }
    session.pause();
    setPaused(true);
  }

  async function sendRecording() {
    const session = controlsRef.current;
    if (!session || sending) return;
    setSending(true);
    try {
      const voice = await Promise.resolve(session.stop());
      if (!voice.uri && Platform.OS === 'web') {
        onCancel();
        return;
      }
      controlsRef.current = null;
      onComplete(voice);
    } catch {
      onCancel();
    } finally {
      setSending(false);
    }
  }

  function cancelRecording() {
    controlsRef.current?.cancel();
    controlsRef.current = null;
    onCancel();
  }

  const canSend = ready && !sending && seconds >= 1;

  return (
    <View
      style={[
        styles.bar,
        {
          gap: spacing.sm,
          paddingHorizontal: spacing.sm,
          paddingTop: spacing.sm,
          paddingBottom: Math.max(insets.bottom, spacing.sm),
          minHeight: sizes.touch + spacing.lg,
          backgroundColor: colors.surface,
          borderTopColor: colors.border,
        },
      ]}>
      <Pressable
        onPress={cancelRecording}
        hitSlop={spacing.xs}
        disabled={sending}
        accessibilityRole="button"
        accessibilityLabel={t('chat.voice.discard')}
        style={[styles.control, { width: sizes.touch, height: sizes.touch }]}>
        <Ionicons name="trash-outline" size={sizes.iconLg} color={colors.dangerText} />
      </Pressable>

      <View style={[styles.center, { gap: spacing.sm }]} accessibilityLiveRegion="polite">
        <View
          style={[
            styles.recDot,
            { backgroundColor: paused ? colors.textSecondary : colors.dangerText },
          ]}
        />
        <Text style={[theme.text.body, { color: colors.text, fontFamily: theme.typography.sans }]}>
          {formatVoiceDuration(seconds)}
        </Text>
        <Text style={[theme.text.caption, { color: colors.textSecondary, fontFamily: theme.typography.sans }]}>
          {paused ? t('chat.voice.paused') : t('chat.voice.recording')}
        </Text>
      </View>

      <Pressable
        onPress={togglePause}
        hitSlop={spacing.xs}
        disabled={!ready || sending}
        accessibilityRole="button"
        accessibilityLabel={paused ? t('chat.voice.resume') : t('chat.voice.pauseRecording')}
        style={[styles.control, { width: sizes.touch, height: sizes.touch }]}>
        <Ionicons name={paused ? 'mic-outline' : 'pause'} size={sizes.iconLg} color={colors.primaryText} />
      </Pressable>

      <Pressable
        onPress={sendRecording}
        hitSlop={spacing.xs}
        disabled={!canSend}
        accessibilityRole="button"
        accessibilityLabel={t('chat.voice.send')}
        accessibilityState={{ disabled: !canSend }}
        style={[styles.control, { width: sizes.touch, height: sizes.touch }]}>
        <View
          style={[
            styles.control,
            {
              width: sizes.controlSm,
              height: sizes.controlSm,
              borderRadius: sizes.controlSm / 2,
              backgroundColor: colors.primary,
              opacity: canSend ? 1 : 0.4,
            },
          ]}>
          <Ionicons
            name="send"
            size={sizes.icon - 2}
            color={colors.onPrimary}
            style={rtl ? { transform: [{ scaleX: -1 }] } : null}
          />
        </View>
      </Pressable>
    </View>
  );
}

const styles = StyleSheet.create({
  bar: {
    flexDirection: 'row',
    alignItems: 'center',
    borderTopWidth: StyleSheet.hairlineWidth,
  },
  control: {
    alignItems: 'center',
    justifyContent: 'center',
  },
  center: {
    flex: 1,
    flexDirection: 'row',
    alignItems: 'center',
  },
  recDot: {
    width: 10,
    height: 10,
    borderRadius: 5,
  },
});
