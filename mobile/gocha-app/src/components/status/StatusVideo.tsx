import { createElement } from 'react';
import { Text, View, StyleSheet } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';

import { useGochaTheme } from '../../theme';

type Props = {
  uri: string;
  paused?: boolean;
  controls?: boolean;
  caption?: string | null;
  videoRef?: { current: HTMLVideoElement | null };
};

export function StatusVideo({ uri, paused = false, controls = false, caption, videoRef }: Props) {
  const { theme } = useGochaTheme();

  if (typeof document !== 'undefined') {
    return createElement('video', {
      ref: (node: HTMLVideoElement | null) => {
        if (videoRef) {
          videoRef.current = node;
        }
      },
      src: uri,
      autoPlay: !paused && !controls,
      controls,
      playsInline: true,
      style: { width: '100%', height: '100%', objectFit: 'contain' },
    });
  }

  return (
    <View style={[styles.fallback, { gap: theme.spacing.md }]}>
      <Ionicons name="videocam" size={theme.sizes.avatarMd} color={theme.colors.onMedia} />
      {caption ? (
        <Text
          style={[
            theme.text.body,
            styles.caption,
            { color: theme.colors.onMedia, fontFamily: theme.typography.sans },
          ]}>
          {caption}
        </Text>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  fallback: {
    alignItems: 'center',
  },
  caption: {
    textAlign: 'center',
  },
});
