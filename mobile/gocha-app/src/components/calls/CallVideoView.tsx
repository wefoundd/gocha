import type { StyleProp, ViewStyle } from 'react-native';
import { View } from 'react-native';

import type { CallVideoRef } from '../../calls/media/types';

type Props = { video: CallVideoRef; mirror?: boolean; style?: StyleProp<ViewStyle> };

type Handle = { participant: unknown; publication: unknown };

/**
 * Native video for a call (`VideoTrack` from the LiveKit SDK). The SDK is
 * required here, at render time, so the app does not load it until a call
 * has video. Twin: CallVideoView.web.tsx.
 */
export function CallVideoView({ video, mirror, style }: Props) {
  const { VideoTrack } = require('@livekit/react-native') as typeof import('@livekit/react-native');
  const { Track } = require('livekit-client') as typeof import('livekit-client');
  const handle = video.handle as Handle;
  return (
    <View style={style}>
      <VideoTrack
        style={{ flex: 1 }}
        objectFit="cover"
        mirror={mirror}
        zOrder={video.local ? 1 : 0}
        trackRef={
          {
            participant: handle.participant,
            publication: handle.publication,
            source: Track.Source.Camera,
          } as never
        }
      />
    </View>
  );
}
