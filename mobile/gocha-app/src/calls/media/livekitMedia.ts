import type * as LiveKit from 'livekit-client';

import {
  E2eeUnsupportedError,
  type CallMedia,
  type CallMediaSession,
  type CallVideoRef,
  type MediaConnectOptions,
  type MediaDisconnectReason,
  type RemoteMedia,
} from './types';
import type { CallE2ee, CallKind } from '../types';

/**
 * LiveKit room logic shared by web and native. It only takes the
 * `livekit-client` module as an argument (types are erased), so importing
 * this file loads nothing: `loadCallMedia` (.ts native, .web.ts web) imports
 * the SDK when the first call starts.
 */

type LiveKitModule = typeof LiveKit;

/** Group calls: how long a weak connection lasts before incoming video stops, and how long good before it returns. */
export const AUDIO_ONLY_AFTER_MS = 4_000;
export const VIDEO_BACK_AFTER_MS = 15_000;

export type PlatformHooks = {
  supportsSpeaker: boolean;
  ensurePermissions(kind: CallKind): Promise<{ microphone: boolean; camera: boolean }>;
  /** Native: configure and start the audio session. */
  beforeConnect(options: { kind: CallKind; speaker: boolean }): Promise<void>;
  afterDisconnect(): Promise<void>;
  setSpeaker(on: boolean): Promise<void>;
  /** Web: remote audio plays only through an attached element. */
  onRemoteAudio?(track: LiveKit.RemoteTrack, subscribed: boolean): void;
  /** Web: start audio playback (autoplay rules). */
  afterConnect?(room: LiveKit.Room): Promise<void>;
  /** Native fallback when `restartTrack({facingMode})` is not supported. */
  switchCamera?(track: LiveKit.LocalVideoTrack): Promise<boolean>;
};

/**
 * 1B-07 seam: where the per-call key from `join.e2ee` becomes room options
 * (`ExternalE2EEKeyProvider.setKey` on web, `RNKeyProvider.setSharedKey` on
 * native, see docs/design/calls.md section 4). Until then a call that asks for
 * encryption is refused rather than joined in the clear.
 */
function roomOptionsForE2ee(e2ee: CallE2ee | null): LiveKit.RoomOptions {
  if (e2ee) {
    throw new E2eeUnsupportedError();
  }
  return { adaptiveStream: true, dynacast: true };
}

function mapDisconnect(lk: LiveKitModule, reason: LiveKit.DisconnectReason | undefined): MediaDisconnectReason {
  switch (reason) {
    case lk.DisconnectReason.CLIENT_INITIATED:
      return 'client';
    case lk.DisconnectReason.DUPLICATE_IDENTITY:
      return 'duplicate';
    case lk.DisconnectReason.ROOM_DELETED:
    case lk.DisconnectReason.PARTICIPANT_REMOVED:
    case lk.DisconnectReason.ROOM_CLOSED:
      return 'closed';
    default:
      return 'lost';
  }
}

export function createLiveKitMedia(lk: LiveKitModule, hooks: PlatformHooks): CallMedia {
  return {
    supportsSpeaker: hooks.supportsSpeaker,
    ensurePermissions: (kind) => hooks.ensurePermissions(kind),
    async connect(options: MediaConnectOptions): Promise<CallMediaSession> {
      const room = new lk.Room(roomOptionsForE2ee(options.e2ee));
      let closed = false;
      const emit = options.onEvent;

      const cameraRef = (participant: LiveKit.Participant, local: boolean): CallVideoRef | null => {
        const publication = participant.getTrackPublication(lk.Track.Source.Camera);
        if (!publication?.track || publication.isMuted) {
          return null;
        }
        return {
          id: `${participant.identity}:${publication.trackSid}`,
          local,
          handle: { participant, publication, track: publication.track },
        };
      };
      const userIdOf = (identity: string): number | null => {
        const id = /^\d+$/.test(identity) ? Number(identity) : NaN;
        return Number.isSafeInteger(id) && id > 0 ? id : null;
      };
      const emitVideo = () => {
        if (closed) return;
        const remotes: RemoteMedia[] = [];
        let remote: CallVideoRef | null = null;
        for (const participant of room.remoteParticipants.values()) {
          const video = cameraRef(participant, false);
          remote ??= video;
          remotes.push({
            userId: userIdOf(participant.identity),
            micOn: participant.isMicrophoneEnabled,
            speaking: participant.isSpeaking,
            video,
          });
        }
        // Loudest first, so the audio layout and the first grid page show who is talking.
        const order = new Map(room.activeSpeakers.map((speaker, index) => [userIdOf(speaker.identity), index]));
        const rank = (entry: RemoteMedia) => order.get(entry.userId) ?? Number.MAX_SAFE_INTEGER;
        remotes.sort((a, b) => rank(a) - rank(b));
        emit({ type: 'video', local: cameraRef(room.localParticipant, true), remote, remotes });
      };

      /*
       * Group calls on a weak connection: stop receiving video (unsubscribe), keep audio.
       * LiveKit's adaptive stream and dynacast already lower and pause layers; this is the
       * last step. Poor for AUDIO_ONLY_AFTER_MS turns it on; good for VIDEO_BACK_AFTER_MS
       * turns it off again.
       */
      let audioOnly = false;
      let qualityTimer: ReturnType<typeof setTimeout> | null = null;
      const stopQualityTimer = () => {
        if (qualityTimer) clearTimeout(qualityTimer);
        qualityTimer = null;
      };
      const setRemoteVideo = (publication: LiveKit.RemoteTrackPublication) => {
        if (publication.kind === lk.Track.Kind.Video && publication.isDesired === audioOnly) {
          publication.setSubscribed(!audioOnly);
        }
      };
      const applyAudioOnly = (on: boolean) => {
        if (closed || audioOnly === on) return;
        audioOnly = on;
        room.remoteParticipants.forEach((participant) => participant.trackPublications.forEach(setRemoteVideo));
        emit({ type: 'audioOnly', on });
      };
      // Only this client's own quality decides; the timer restarts only when it flips.
      let pendingPoor: boolean | null = null;
      const localPoor = () =>
        [lk.ConnectionQuality.Poor, lk.ConnectionQuality.Lost].includes(room.localParticipant.connectionQuality);
      const watchLocalQuality = () => {
        if (!options.group || closed) return;
        const poor = localPoor();
        if (poor === audioOnly) {
          stopQualityTimer();
          pendingPoor = null;
          return;
        }
        if (qualityTimer && pendingPoor === poor) return;
        stopQualityTimer();
        pendingPoor = poor;
        qualityTimer = setTimeout(
          () => {
            qualityTimer = null;
            pendingPoor = null;
            applyAudioOnly(poor);
          },
          poor ? AUDIO_ONLY_AFTER_MS : VIDEO_BACK_AFTER_MS,
        );
      };
      const emitQuality = () => {
        if (closed) return;
        const bad = [lk.ConnectionQuality.Poor, lk.ConnectionQuality.Lost];
        // Group: "Poor connection" is about this client only; anyone else's weak link is not news here.
        const participants: LiveKit.Participant[] = options.group
          ? [room.localParticipant]
          : [room.localParticipant, ...room.remoteParticipants.values()];
        emit({ type: 'quality', poor: participants.some((p) => bad.includes(p.connectionQuality)) });
        watchLocalQuality();
      };

      room
        .on(lk.RoomEvent.TrackSubscribed, (track, publication) => {
          if (track.kind === lk.Track.Kind.Audio) hooks.onRemoteAudio?.(track, true);
          if (audioOnly) setRemoteVideo(publication);
          emitVideo();
        })
        .on(lk.RoomEvent.TrackPublished, (publication) => {
          if (audioOnly) setRemoteVideo(publication);
        })
        .on(lk.RoomEvent.ParticipantConnected, emitVideo)
        .on(lk.RoomEvent.ActiveSpeakersChanged, emitVideo)
        .on(lk.RoomEvent.TrackUnsubscribed, (track) => {
          if (track.kind === lk.Track.Kind.Audio) hooks.onRemoteAudio?.(track, false);
          emitVideo();
        })
        .on(lk.RoomEvent.TrackMuted, emitVideo)
        .on(lk.RoomEvent.TrackUnmuted, emitVideo)
        .on(lk.RoomEvent.LocalTrackPublished, emitVideo)
        .on(lk.RoomEvent.LocalTrackUnpublished, emitVideo)
        .on(lk.RoomEvent.ParticipantDisconnected, emitVideo)
        .on(lk.RoomEvent.ConnectionQualityChanged, emitQuality)
        .on(lk.RoomEvent.Reconnecting, () => !closed && emit({ type: 'reconnecting' }))
        .on(lk.RoomEvent.Reconnected, () => !closed && emit({ type: 'reconnected' }))
        .on(lk.RoomEvent.Disconnected, (reason) => {
          if (closed) return;
          closed = true;
          stopQualityTimer();
          void hooks.afterDisconnect().catch(() => undefined);
          emit({ type: 'disconnected', reason: mapDisconnect(lk, reason) });
        });

      await hooks.beforeConnect({ kind: options.kind, speaker: options.speaker });
      try {
        await room.connect(options.url, options.token);
      } catch (error) {
        closed = true;
        stopQualityTimer();
        await hooks.afterDisconnect().catch(() => undefined);
        throw error;
      }
      await hooks.afterConnect?.(room).catch(() => undefined);

      // A missing or refused device does not fail the call: the user still hears the other side.
      if (options.microphone) {
        await room.localParticipant
          .setMicrophoneEnabled(true)
          .catch(() => !closed && emit({ type: 'micFailed' }));
      }
      if (options.camera) {
        await room.localParticipant.setCameraEnabled(true).catch(() => undefined);
      }
      emitVideo();
      emitQuality();

      const localCamera = () =>
        room.localParticipant.getTrackPublication(lk.Track.Source.Camera)?.track as
          | LiveKit.LocalVideoTrack
          | undefined;

      return {
        async setMicrophoneEnabled(enabled) {
          try {
            await room.localParticipant.setMicrophoneEnabled(enabled);
            return enabled;
          } catch {
            return !enabled;
          }
        },
        async setCameraEnabled(enabled) {
          try {
            await room.localParticipant.setCameraEnabled(enabled);
            emitVideo();
            return enabled;
          } catch {
            return !enabled;
          }
        },
        async flipCamera(front) {
          const track = localCamera();
          if (!track) return !front;
          try {
            await track.restartTrack({ facingMode: front ? 'user' : 'environment' });
            emitVideo();
            return front;
          } catch {
            if (hooks.switchCamera && (await hooks.switchCamera(track).catch(() => false))) {
              return front;
            }
            return !front;
          }
        },
        setSpeaker: (on) => hooks.setSpeaker(on),
        async disconnect() {
          if (closed) {
            return;
          }
          closed = true;
          stopQualityTimer();
          room.removeAllListeners();
          room.remoteParticipants.forEach((participant) =>
            participant.trackPublications.forEach((publication) => {
              if (publication.track?.kind === lk.Track.Kind.Audio) {
                hooks.onRemoteAudio?.(publication.track as LiveKit.RemoteTrack, false);
              }
            }),
          );
          await room.disconnect().catch(() => undefined);
          await hooks.afterDisconnect().catch(() => undefined);
        },
      };
    },
  };
}
