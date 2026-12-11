import { PermissionsAndroid, Platform, type Permission } from 'react-native';

import { createLiveKitMedia } from './livekitMedia';
import type { CallMedia } from './types';

/**
 * Native: the LiveKit React Native SDK is required the first time a call
 * starts or rings. `registerGlobals` (WebRTC, URL and stream polyfills) runs
 * then, once, so an app with calls switched off never changes its globals.
 * The native side is set up at launch: `LiveKitReactNative.setup` in
 * MainApplication.kt and `LivekitReactNative.setup()` in AppDelegate.swift.
 */
let loaded: Promise<CallMedia> | null = null;

async function androidPermissions(kind: 'audio' | 'video'): Promise<{ microphone: boolean; camera: boolean }> {
  const { PERMISSIONS, RESULTS } = PermissionsAndroid;
  const wanted: Permission[] = [PERMISSIONS.RECORD_AUDIO];
  if (kind === 'video') wanted.push(PERMISSIONS.CAMERA);
  // BLUETOOTH_CONNECT (Android 12+ headset routing) is not asked here: no prompt
  // for users without a headset. 1B-04 asks for it with the call audio routing.
  const result = await PermissionsAndroid.requestMultiple(wanted);
  return {
    microphone: result[PERMISSIONS.RECORD_AUDIO] === RESULTS.GRANTED,
    camera: kind === 'video' && result[PERMISSIONS.CAMERA] === RESULTS.GRANTED,
  };
}

export function loadCallMedia(): Promise<CallMedia> {
  if (!loaded) {
    loaded = (async () => {
      const rn = await import('@livekit/react-native');
      rn.registerGlobals();
      const lk = await import('livekit-client');
      const { AudioSession, AndroidAudioTypePresets } = rn;
      return createLiveKitMedia(lk, {
        supportsSpeaker: true,
        ensurePermissions: async (kind) =>
          Platform.OS === 'android'
            ? androidPermissions(kind)
            : // iOS asks the first time a track is created (Info.plist strings).
              { microphone: true, camera: kind === 'video' },
        async beforeConnect({ speaker }) {
          await AudioSession.configureAudio({
            android: {
              preferredOutputList: speaker
                ? ['bluetooth', 'headset', 'speaker', 'earpiece']
                : ['bluetooth', 'headset', 'earpiece', 'speaker'],
              audioTypeOptions: AndroidAudioTypePresets.communication,
            },
            ios: { defaultOutput: speaker ? 'speaker' : 'earpiece' },
          });
          await AudioSession.startAudioSession();
        },
        afterDisconnect: () => AudioSession.stopAudioSession(),
        async setSpeaker(on) {
          await AudioSession.selectAudioOutput(
            Platform.OS === 'ios' ? (on ? 'force_speaker' : 'default') : on ? 'speaker' : 'earpiece',
          );
        },
        // Shared-key encryption through the native frame cryptor (calls.md section 4).
        async createE2ee(e2ee) {
          const keyProvider = new rn.RNKeyProvider({});
          let disposed = false;
          return {
            encryption: { e2eeManager: new rn.RNE2EEManager(keyProvider, false) },
            // The base64 text itself is the shared key, as on web (PBKDF2 on both sides).
            setKey: async () => {
              await keyProvider.setSharedKey(e2ee.key, e2ee.keyIndex);
            },
            dispose() {
              if (disposed) return;
              disposed = true;
              try {
                keyProvider.dispose();
              } catch {
                // Already gone with the room.
              }
            },
          };
        },
        async switchCamera(track) {
          const media = track.mediaStreamTrack as unknown as { _switchCamera?: () => void };
          if (typeof media._switchCamera !== 'function') return false;
          media._switchCamera();
          return true;
        },
      });
    })().catch((error) => {
      loaded = null;
      throw error;
    });
  }
  return loaded;
}
