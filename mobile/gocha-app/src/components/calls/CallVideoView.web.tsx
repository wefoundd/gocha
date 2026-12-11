import { useEffect, useRef } from 'react';
import type { StyleProp, ViewStyle } from 'react-native';
import { View } from 'react-native';

import type { CallVideoRef } from '../../calls/media/types';

type Props = { video: CallVideoRef; mirror?: boolean; style?: StyleProp<ViewStyle> };

type AttachableTrack = {
  attach(element: HTMLMediaElement): HTMLMediaElement;
  detach(element: HTMLMediaElement): HTMLMediaElement;
};

/** Web video for a call: the LiveKit track attached to a `<video>`. Twin: CallVideoView.tsx. */
export function CallVideoView({ video, mirror, style }: Props) {
  const ref = useRef<HTMLVideoElement | null>(null);
  const track = (video.handle as { track: AttachableTrack }).track;

  useEffect(() => {
    const element = ref.current;
    if (!element) return;
    track.attach(element);
    return () => {
      track.detach(element);
    };
  }, [track]);

  return (
    <View style={style}>
      <video
        ref={ref}
        autoPlay
        playsInline
        muted
        style={{
          width: '100%',
          height: '100%',
          objectFit: 'cover',
          transform: mirror ? 'scaleX(-1)' : undefined,
        }}
      />
    </View>
  );
}
