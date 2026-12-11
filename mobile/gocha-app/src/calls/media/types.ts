import type { CallE2ee, CallKind } from '../types';

/**
 * The call engine talks to the media layer only through these types, so it
 * runs in tests without WebRTC and the LiveKit packages load only when a call
 * starts (`loadCallMedia`).
 */

/** Opaque handle for `CallVideoView`; only the platform's media code reads it. */
export type CallVideoRef = {
  id: string;
  local: boolean;
  /** Platform objects (LiveKit track, participant, publication). */
  handle: unknown;
};

export type MediaDisconnectReason =
  /** We hung up. */
  | 'client'
  /** Another connection with this identity joined (the user's other device). */
  | 'duplicate'
  /** The server closed the room (the call ended) or removed us. */
  | 'closed'
  /** Network or server trouble: may come back with a new token. */
  | 'lost';

/** One other person in the room, as the media layer sees them. */
export type RemoteMedia = {
  /** The user id from the LiveKit identity (the server uses the user id), or null. */
  userId: number | null;
  micOn: boolean;
  speaking: boolean;
  video: CallVideoRef | null;
};

export type MediaEvent =
  | { type: 'reconnecting' }
  | { type: 'reconnected' }
  | { type: 'disconnected'; reason: MediaDisconnectReason }
  | { type: 'quality'; poor: boolean }
  /** The microphone could not be turned on (refused or missing). */
  | { type: 'micFailed' }
  | { type: 'video'; local: CallVideoRef | null; remote: CallVideoRef | null }
  /** Everyone else in the room, loudest speaker first; sent with every `video` event. */
  | { type: 'roster'; remotes: RemoteMedia[] }
  /** Group calls: incoming video was paused (true) or resumed for a weak connection. */
  | { type: 'audioOnly'; on: boolean };

export type MediaConnectOptions = {
  url: string;
  token: string;
  kind: CallKind;
  /** End-to-end media key (1B-07). Null today. */
  e2ee: CallE2ee | null;
  microphone: boolean;
  camera: boolean;
  speaker: boolean;
  /** Group call: weak connections fall back to audio only. */
  group?: boolean;
  onEvent: (event: MediaEvent) => void;
};

export interface CallMediaSession {
  setMicrophoneEnabled(enabled: boolean): Promise<boolean>;
  setCameraEnabled(enabled: boolean): Promise<boolean>;
  /** Returns true when the front camera is now in use. */
  flipCamera(front: boolean): Promise<boolean>;
  setSpeaker(on: boolean): Promise<void>;
  disconnect(): Promise<void>;
}

export interface CallMedia {
  connect(options: MediaConnectOptions): Promise<CallMediaSession>;
  /** Native ringing etc. may need the platform; web returns `true`. */
  ensurePermissions(kind: CallKind): Promise<{ microphone: boolean; camera: boolean }>;
  /** Speaker switching is a phone feature; browsers route audio themselves. */
  readonly supportsSpeaker: boolean;
}

/** Thrown when the server asks for end-to-end media encryption this build cannot do. */
export class E2eeUnsupportedError extends Error {
  constructor() {
    super('E2EE_UNSUPPORTED');
  }
}
