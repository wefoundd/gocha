import { createLiveKitMedia } from './livekitMedia';
import type { CallMedia } from './types';

/**
 * Web: `livekit-client` is a separate chunk (about 165 KB gzip), fetched the
 * first time a call starts or rings, never on app load.
 */
let loaded: Promise<CallMedia> | null = null;

export function loadCallMedia(): Promise<CallMedia> {
  if (!loaded) {
    loaded = import('livekit-client')
      .then((lk) =>
        createLiveKitMedia(lk, {
          supportsSpeaker: false,
          // The browser asks when the track is created.
          ensurePermissions: async (kind) => ({ microphone: true, camera: kind === 'video' }),
          beforeConnect: async () => undefined,
          afterDisconnect: async () => undefined,
          setSpeaker: async () => undefined,
          onRemoteAudio(track, subscribed) {
            if (typeof document === 'undefined') return;
            if (subscribed) {
              const element = track.attach();
              element.style.display = 'none';
              document.body.appendChild(element);
            } else {
              track.detach().forEach((element) => element.remove());
            }
          },
          afterConnect: (room) => room.startAudio(),
        }),
      )
      .catch((error) => {
        loaded = null;
        throw error;
      });
  }
  return loaded;
}
