import { useCallback, useEffect, useRef, useState } from 'react';
import { Pressable, Text, View, StyleSheet } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';
import type * as NitroSoundModule from 'react-native-nitro-sound';

import { formatVoiceDuration } from '../../chat/attachments';
import { useLanguage } from '../../i18n/LanguageContext';
import { useGochaTheme } from '../../theme';

/** One recorder/player instance from react-native-nitro-sound. */
type Sound = ReturnType<typeof NitroSoundModule.createSound>;

const PLAYBACK_SPEEDS = [1, 1.25, 1.5, 2] as const;

type Props = {
  mediaUrl?: string;
  durationSec?: number;
  outgoing: boolean;
  /** Playback failed to load the recording (its signed link may have expired). */
  onLoadError?: (mediaUrl: string) => void;
};

/**
 * One native player is shared by every voice bubble, so starting a voice note
 * stops the one that was playing. Each bubble registers a callback to hear
 * that it lost the player.
 */
type PlayerOwner = {
  onStopped: () => void;
};

let sharedPlayer: Sound | null = null;
let currentOwner: PlayerOwner | null = null;

function player(): Sound {
  if (!sharedPlayer) {
    // Loaded on first play so rendering a chat (and jest) never touches the native module.
    const soundLib: typeof NitroSoundModule = require('react-native-nitro-sound');
    sharedPlayer = soundLib.createSound();
  }
  return sharedPlayer;
}

function releaseOwner(owner: PlayerOwner) {
  if (currentOwner !== owner) {
    return;
  }
  currentOwner = null;
  const sound = sharedPlayer;
  if (sound) {
    sound.removePlaybackEndListener();
    sound.stopPlayer().catch(() => undefined);
  }
}

export function VoiceMessagePlayer({ mediaUrl, durationSec = 0, outgoing, onLoadError }: Props) {
  const { theme } = useGochaTheme();
  const [playing, setPlaying] = useState(false);
  // Set when playback fails, e.g. a browser WebM recording on an iPhone.
  const [unplayable, setUnplayable] = useState(false);
  // A fresh link (after a refetch) gets a fresh try.
  useEffect(() => {
    setUnplayable(false);
  }, [mediaUrl]);
  const [speedIndex, setSpeedIndex] = useState(0);
  const playbackRate = PLAYBACK_SPEEDS[speedIndex];
  const pausedRef = useRef(false);
  const ownerRef = useRef<PlayerOwner | null>(null);
  const { t } = useLanguage();
  const { colors, spacing, sizes } = theme;
  // Outgoing bubbles are the brand fill: a white button with a brand icon.
  // Incoming bubbles are the surface: a brand button with a white icon.
  const buttonFill = outgoing ? colors.onPrimary : colors.primary;
  const buttonIcon = outgoing ? colors.primary : colors.onPrimary;
  const barColor = outgoing ? colors.onPrimary : colors.primaryText;
  const labelColor = outgoing ? colors.onPrimary : colors.textSecondary;
  const buttonSize = sizes.controlSm;
  const playButtonStyle = [
    styles.playButton,
    { width: buttonSize, height: buttonSize, borderRadius: buttonSize / 2, backgroundColor: buttonFill },
  ];
  const timeStyle = [theme.text.small, { color: labelColor, fontFamily: theme.typography.sans, fontWeight: '400' as const, minWidth: 32 }];

  if (!ownerRef.current) {
    ownerRef.current = {
      onStopped: () => {
        pausedRef.current = false;
        setPlaying(false);
      },
    };
  }

  const isOwner = useCallback(() => currentOwner !== null && currentOwner === ownerRef.current, []);

  useEffect(() => {
    if (isOwner()) {
      player().setPlaybackSpeed(playbackRate).catch(() => undefined);
    }
  }, [isOwner, playbackRate]);

  // Stop the audio when the bubble unmounts or its URL changes (upload finished).
  useEffect(() => {
    const owner = ownerRef.current;
    return () => {
      if (owner && currentOwner === owner) {
        releaseOwner(owner);
        owner.onStopped();
      }
    };
  }, [mediaUrl]);

  async function startFromBeginning(url: string) {
    const owner = ownerRef.current!;
    const previous = currentOwner;
    if (previous && previous !== owner) {
      previous.onStopped();
    }
    currentOwner = owner;
    pausedRef.current = false;
    setUnplayable(false);
    setPlaying(true);

    const sound = player();
    sound.removePlaybackEndListener();
    sound.addPlaybackEndListener(() => {
      if (currentOwner === owner) {
        currentOwner = null;
        owner.onStopped();
      }
    });

    try {
      await sound.startPlayer(url);
      if (currentOwner === owner && playbackRate !== 1) {
        await sound.setPlaybackSpeed(playbackRate);
      }
    } catch {
      // Superseded by another bubble, or the file could not be played.
      if (currentOwner === owner) {
        currentOwner = null;
        owner.onStopped();
        setUnplayable(true);
        onLoadError?.(url);
      }
    }
  }

  function togglePlay() {
    if (!mediaUrl) return;
    const sound = player();

    if (playing) {
      pausedRef.current = true;
      setPlaying(false);
      sound.pausePlayer().catch(() => undefined);
      return;
    }

    if (isOwner() && pausedRef.current) {
      pausedRef.current = false;
      setPlaying(true);
      sound.resumePlayer().catch(() => {
        void startFromBeginning(mediaUrl);
      });
      return;
    }

    void startFromBeginning(mediaUrl);
  }

  function cycleSpeed() {
    setSpeedIndex((value) => (value + 1) % PLAYBACK_SPEEDS.length);
  }

  if (!mediaUrl) {
    return (
      <View style={[styles.row, { gap: spacing.sm }]}>
        <View style={[playButtonStyle, { opacity: 0.6 }]}>
          <Ionicons name="play" size={sizes.icon - 2} color={buttonIcon} />
        </View>
        <Text style={timeStyle}>{formatVoiceDuration(durationSec)}</Text>
      </View>
    );
  }

  return (
    <View style={styles.wrap}>
      <View style={[styles.row, { gap: spacing.sm }]}>
        <Pressable
          onPress={togglePlay}
          hitSlop={spacing.xs}
          style={playButtonStyle}
          accessibilityRole="button"
          accessibilityLabel={playing ? t('chat.voice.pause') : t('chat.voice.play')}>
          <Ionicons name={playing ? 'pause' : 'play'} size={sizes.icon - 2} color={buttonIcon} />
        </Pressable>

        <View style={styles.waveform}>
          {[...Array(12)].map((_, index) => (
            <View
              key={index}
              style={{
                width: 3,
                height: 6 + (index % 4) * 4,
                backgroundColor: barColor,
                opacity: playing ? 1 : 0.55,
                borderRadius: 2,
              }}
            />
          ))}
        </View>

        <Text style={timeStyle}>{formatVoiceDuration(durationSec)}</Text>

        <Pressable
          onPress={cycleSpeed}
          hitSlop={spacing.sm}
          style={[styles.speedButton, { paddingHorizontal: spacing.sm, paddingVertical: spacing.xs / 2, borderRadius: theme.radii.pill, borderColor: labelColor }]}
          accessibilityRole="button"
          accessibilityLabel={t('chat.voice.speed').replace('{speed}', String(playbackRate))}>
          <Text style={[theme.text.small, { color: labelColor, fontFamily: theme.typography.sans }]}>
            {playbackRate}×
          </Text>
        </Pressable>
      </View>
      {unplayable ? (
        <Text style={[theme.text.caption, { color: labelColor, fontFamily: theme.typography.sans }]}>
          {t('chat.voice.unplayable')}
        </Text>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  wrap: {
    gap: 4,
  },
  row: {
    flexDirection: 'row',
    alignItems: 'center',
    minWidth: 220,
  },
  playButton: {
    alignItems: 'center',
    justifyContent: 'center',
  },
  waveform: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 2,
    flex: 1,
  },
  speedButton: {
    borderWidth: StyleSheet.hairlineWidth,
  },
});
