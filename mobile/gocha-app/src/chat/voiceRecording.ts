import { Alert, Linking, PermissionsAndroid, Platform } from 'react-native';
import type * as NitroSoundModule from 'react-native-nitro-sound';
import type { AudioSet } from 'react-native-nitro-sound';

/** One recorder/player instance from react-native-nitro-sound. */
type Sound = ReturnType<typeof NitroSoundModule.createSound>;

export type RecordedVoice = {
  /** `file://` path to an AAC `.m4a`/`.mp4` file on native, a `blob:` URL on web. */
  uri: string;
  mimeType: string;
  durationSec: number;
};

export type VoiceRecordingControls = {
  pause: () => void;
  resume: () => void;
  isPaused: () => boolean;
  getElapsedSec: () => number;
  stop: () => Promise<RecordedVoice>;
  cancel: () => void;
};

/** Native records AAC in an MPEG-4 container, which iOS, Android and browsers all play. */
export const VOICE_RECORDING_SUPPORTED = true;

/** MIME type of every native recording (AAC in MPEG-4, i.e. `.m4a`). */
export const NATIVE_VOICE_MIME_TYPE = 'audio/mp4';

// Mono 44.1 kHz AAC at 64 kbps: clear speech at about 0.5 MB per minute.
function voiceAudioSet(sound: typeof NitroSoundModule): AudioSet {
  return {
    AVFormatIDKeyIOS: 'aac',
    AVNumberOfChannelsKeyIOS: 1,
    AVSampleRateKeyIOS: 44100,
    AudioSourceAndroid: sound.AudioSourceAndroidType.MIC,
    OutputFormatAndroid: sound.OutputFormatAndroidType.MPEG_4,
    AudioEncoderAndroid: sound.AudioEncoderAndroidType.AAC,
    AudioSamplingRate: 44100,
    AudioEncodingBitRate: 64000,
    AudioChannels: 1,
  };
}

// Loaded on first use so importing the flag (and jest) never touches the native module.
function nitroSound(): typeof NitroSoundModule {
  return require('react-native-nitro-sound');
}

function showMicrophoneOffAlert() {
  Alert.alert('Microphone access is off', 'Allow Gocha to use the microphone in Settings to record voice messages.', [
    { text: 'Not now', style: 'cancel' },
    { text: 'Open Settings', onPress: () => void Linking.openSettings() },
  ]);
}

async function ensureMicrophonePermission(): Promise<boolean> {
  if (Platform.OS !== 'android') {
    // iOS asks on the first recording (NSMicrophoneUsageDescription).
    return true;
  }
  const permission = PermissionsAndroid.PERMISSIONS.RECORD_AUDIO;
  if (await PermissionsAndroid.check(permission)) {
    return true;
  }
  const result = await PermissionsAndroid.request(permission);
  return result === PermissionsAndroid.RESULTS.GRANTED;
}

function disposeSound(sound: Sound) {
  try {
    sound.dispose();
  } catch {
    // Already released.
  }
}

/**
 * Starts a microphone recording. Rejects when the microphone is not allowed or
 * cannot start, so the recorder bar closes instead of faking a recording.
 */
export async function createVoiceRecording(): Promise<VoiceRecordingControls | null> {
  if (!(await ensureMicrophonePermission())) {
    showMicrophoneOffAlert();
    throw new Error('Microphone permission denied.');
  }

  const soundLib = nitroSound();
  const sound = soundLib.createSound();
  try {
    await sound.startRecorder(undefined, voiceAudioSet(soundLib), false);
  } catch (error) {
    disposeSound(sound);
    const message = error instanceof Error ? error.message : String(error);
    if (/permission/i.test(message)) {
      showMicrophoneOffAlert();
    } else {
      Alert.alert('Could not record', 'The microphone is not available right now. Please try again.');
    }
    throw error instanceof Error ? error : new Error(message);
  }

  let paused = false;
  let finished = false;
  const startMs = Date.now();
  let pausedTotalMs = 0;
  let pauseStartedMs: number | null = null;

  function elapsedMs(): number {
    const pauseExtra = pauseStartedMs ? Date.now() - pauseStartedMs : 0;
    return Math.max(0, Date.now() - startMs - pausedTotalMs - pauseExtra);
  }

  return {
    pause() {
      if (paused || finished) {
        return;
      }
      paused = true;
      pauseStartedMs = Date.now();
      sound.pauseRecorder().catch(() => undefined);
    },
    resume() {
      if (!paused || finished) {
        return;
      }
      if (pauseStartedMs) {
        pausedTotalMs += Date.now() - pauseStartedMs;
      }
      pauseStartedMs = null;
      paused = false;
      sound.resumeRecorder().catch(() => undefined);
    },
    isPaused: () => paused,
    getElapsedSec: () => Math.floor(elapsedMs() / 1000),
    async stop() {
      if (finished) {
        throw new Error('Recorder was not active.');
      }
      finished = true;
      const durationSec = Math.max(1, Math.round(elapsedMs() / 1000));
      try {
        const path = await sound.stopRecorder();
        if (!path || !/^(file:\/\/|\/)/.test(path)) {
          throw new Error('Voice recording failed.');
        }
        return {
          uri: path.startsWith('/') ? `file://${path}` : path,
          mimeType: NATIVE_VOICE_MIME_TYPE,
          durationSec,
        };
      } finally {
        disposeSound(sound);
      }
    },
    cancel() {
      if (finished) {
        return;
      }
      finished = true;
      sound
        .stopRecorder()
        .catch(() => undefined)
        .finally(() => disposeSound(sound));
    },
  };
}
