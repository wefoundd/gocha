import { useEffect, useRef, useState } from 'react';
import { Pressable, Text, View, StyleSheet } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { formatVoiceDuration } from '../../chat/attachments';
import { useGochaTheme } from '../../theme';

const PLAYBACK_SPEEDS = [1, 1.25, 1.5, 2] as const;

type Props = {
  mediaUrl?: string;
  durationSec?: number;
  outgoing: boolean;
  /** Playback failed to load the recording (its signed link may have expired). */
  onLoadError?: (mediaUrl: string) => void;
};

export function VoiceMessagePlayer({ mediaUrl, durationSec = 0, outgoing, onLoadError }: Props) {
  const { theme } = useGochaTheme();
  const audioRef = useRef<HTMLAudioElement | null>(null);
  const [playing, setPlaying] = useState(false);
  // Set when playback fails, e.g. a browser WebM recording on an iPhone.
  const [unplayable, setUnplayable] = useState(false);
  // A fresh link (after a refetch) gets a fresh try.
  useEffect(() => {
    setUnplayable(false);
  }, [mediaUrl]);
  const [speedIndex, setSpeedIndex] = useState(0);
  const playbackRate = PLAYBACK_SPEEDS[speedIndex];
  const iconColor = outgoing ? theme.colors.primaryForeground : theme.colors.primary;
  const labelColor = outgoing ? theme.colors.primaryForeground : theme.colors.cardForeground;

  useEffect(() => {
    const audio = audioRef.current;
    if (!audio) return;
    audio.playbackRate = playbackRate;
  }, [playbackRate]);

  useEffect(() => {
    const audio = audioRef.current;
    return () => {
      audio?.pause();
    };
  }, []);

  function togglePlay() {
    const audio = audioRef.current;
    if (!audio || !mediaUrl) return;
    if (playing) {
      audio.pause();
      return;
    }
    audio.play().catch(() => undefined);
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
        <Pressable onPress={togglePlay} hitSlop={8} style={styles.playButton}>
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

        <Pressable onPress={cycleSpeed} hitSlop={6} style={styles.speedButton}>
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

        <audio
          ref={audioRef}
          src={mediaUrl}
          preload="metadata"
          onPlay={() => setPlaying(true)}
          onPause={() => setPlaying(false)}
          onEnded={() => setPlaying(false)}
          onError={() => {
            setPlaying(false);
            setUnplayable(true);
            if (mediaUrl) {
              onLoadError?.(mediaUrl);
            }
          }}
          style={{ display: 'none' }}
        />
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
