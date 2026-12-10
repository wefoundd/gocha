import { useCallback, useEffect, useRef, useState } from 'react';
import { Pressable, Text, View, StyleSheet } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';
import type * as NitroSoundModule from 'react-native-nitro-sound';

import { formatVoiceDuration } from '../../chat/attachments';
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
  const iconColor = outgoing ? theme.colors.primaryForeground : theme.colors.primary;
  const labelColor = outgoing ? theme.colors.primaryForeground : theme.colors.cardForeground;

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
      <View style={styles.row}>
        <Ionicons name="play" size={18} color={iconColor} />
        <Text style={{ color: labelColor, fontFamily: theme.typography.mono, fontSize: 13 }}>
          {formatVoiceDuration(durationSec)}
        </Text>
      </View>
    );
  }

  return (
    <View style={styles.wrap}>
      <View style={styles.row}>
        <Pressable
          onPress={togglePlay}
          hitSlop={8}
          style={styles.playButton}
          accessibilityRole="button"
          accessibilityLabel={playing ? 'Pause voice message' : 'Play voice message'}>
          <Ionicons name={playing ? 'pause' : 'play'} size={18} color={iconColor} />
        </Pressable>

        <View style={styles.waveform}>
          {[...Array(12)].map((_, index) => (
            <View
              key={index}
              style={{
                width: 3,
                height: 6 + (index % 4) * 4,
                backgroundColor: playing ? iconColor : `${iconColor}88`,
                borderRadius: 2,
              }}
            />
          ))}
        </View>

        <Text style={{ color: labelColor, fontFamily: theme.typography.mono, fontSize: 13, minWidth: 28 }}>
          {formatVoiceDuration(durationSec)}
        </Text>

        <Pressable
          onPress={cycleSpeed}
          hitSlop={6}
          style={styles.speedButton}
          accessibilityRole="button"
          accessibilityLabel={`Playback speed ${playbackRate}x`}>
          <Text
            style={{
              color: labelColor,
              fontFamily: theme.typography.mono,
              fontSize: 12,
              fontWeight: '600',
            }}>
            {playbackRate}x
          </Text>
        </Pressable>
      </View>
      {unplayable ? (
        <Text style={{ color: labelColor, fontFamily: theme.typography.sans, fontSize: 12, opacity: 0.85 }}>
          This recording can't be played on this device.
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
    gap: 8,
    minWidth: 200,
  },
  playButton: {
    alignItems: 'center',
    justifyContent: 'center',
    width: 28,
    height: 28,
  },
  waveform: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 2,
    flex: 1,
  },
  speedButton: {
    paddingHorizontal: 6,
    paddingVertical: 4,
    borderRadius: 8,
  },
});
