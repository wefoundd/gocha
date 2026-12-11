import type * as LiveKit from 'livekit-client';

import {
  E2eeSetupError,
  E2eeUnsupportedError,
  type CallMedia,
  type CallMediaSession,
  type CallVideoRef,
  type MediaConnectOptions,
  type MediaDisconnectReason,
  type RemoteMedia,
} from './types';
import { isUsableCallE2ee, type CallE2ee, type CallKind } from '../types';
import {
  AUDIO_ONLY_AFTER_MS,
  INITIAL_VIDEO_BACKOFF,
  STATS_INTERVAL_MS,
  intervalLoss,
  linkPoor,
  nextStatsPoor,
  nextVideoBackoff,
  type AudioCounters,
} from './qualityPolicy';

/**
 * LiveKit room logic shared by web and native. It only takes the
 * `livekit-client` module as an argument (types are erased), so importing
 * this file loads nothing: `loadCallMedia` (.ts native, .web.ts web) imports
 * the SDK when the first call starts.
 */

type LiveKitModule = typeof LiveKit;

export { AUDIO_ONLY_AFTER_MS, VIDEO_BACK_AFTER_MS } from './qualityPolicy';
/** How long encryption may take to report "on" after the room connected, before the call is left. */
export const E2EE_READY_TIMEOUT_MS = 5_000;
const E2EE_READY_POLL_MS = 50;

/** One call's encryption, made by the platform (`createE2ee`). Never shared between rooms. */
export type E2eeSetup = {
  /** `RoomOptions.encryption`: key provider + worker on web, the RN manager on native. */
  encryption: NonNullable<LiveKit.RoomOptions['encryption']>;
  /** Gives the shared key to the key provider. */
  setKey(): Promise<void>;
  /** Frees the key provider and the worker. Safe to call twice. */
  dispose(): void;
};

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
  /**
   * Shared-key end-to-end encryption for one room (docs/design/calls.md section 4):
   * `ExternalE2EEKeyProvider` + the e2ee worker on web, `RNKeyProvider` +
   * `RNE2EEManager` on native. Throws when this device cannot do it. `onFatal` is
   * called if it breaks later (the web worker failed).
   */
  createE2ee?(e2ee: CallE2ee, onFatal: () => void): Promise<E2eeSetup>;
};

/**
 * Where the per-call key from `join.e2ee` becomes room options. Fails closed:
 * a call that asks for encryption gets an encrypted room or an error, never a
 * plain room. No `e2ee`: a plain room (transport encryption only).
 */
async function prepareE2ee(
  e2ee: CallE2ee | null,
  hooks: PlatformHooks,
  onFatal: () => void,
): Promise<E2eeSetup | null> {
  if (!e2ee) {
    return null;
  }
  if (!isUsableCallE2ee(e2ee)) {
    throw new E2eeUnsupportedError();
  }
  if (!hooks.createE2ee) {
    throw new E2eeSetupError();
  }
  let setup: E2eeSetup | null = null;
  try {
    setup = await hooks.createE2ee(e2ee, onFatal);
    await setup.setKey();
    return setup;
  } catch {
    setup?.dispose();
    throw new E2eeSetupError();
  }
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
      const emit = options.onEvent;
      let closed = false;
      // Encryption: `e2ee` is null for a plain call. Once it broke, nothing brings it back.
      let e2eeBroken = false;
      /** `setE2EEEnabled(true)` returned: from here on every local track must be encrypted. */
      let e2eeArmed = false;
      /** The join is complete: a failure from here on leaves the room and tells the engine. */
      let e2eeReady = false;
      let e2eeActive: boolean | null = null;
      /** Frames the SDK could not encrypt or decrypt. Logged only (1, 2, 4, 8...), never shown. */
      let encryptionErrors = 0;
      let failE2ee = () => {
        e2eeBroken = true;
      };
      const e2ee = await prepareE2ee(options.e2ee, hooks, () => failE2ee());
      let room: LiveKit.Room;
      try {
        room = new lk.Room({
          adaptiveStream: true,
          dynacast: true,
          ...(e2ee ? { encryption: e2ee.encryption } : {}),
        });
      } catch (error) {
        if (!e2ee) throw error;
        e2ee.dispose();
        throw new E2eeSetupError();
      }
      const teardown = async () => {
        closed = true;
        stopTimers();
        room.removeAllListeners();
        await room.disconnect().catch(() => undefined);
        await hooks.afterDisconnect().catch(() => undefined);
        e2ee?.dispose();
      };
      failE2ee = () => {
        if (e2eeBroken) return;
        e2eeBroken = true;
        // During the join `connect` sees the flag and throws; afterwards the room is left here.
        if (e2eeReady && !closed) {
          void teardown();
          emit({ type: 'e2eeFailed' });
        }
      };
      /**
       * Encrypted calls: every local track must be encrypted, or the call is left.
       * "Encrypted" is shown only while every track of everyone else is encrypted too.
       */
      const checkEncryption = () => {
        // Not armed yet: nothing local is published, and room events of the others arrive early.
        if (!e2ee || !e2eeArmed || closed || e2eeBroken) return;
        const local = room.localParticipant;
        if (!local.isE2EEEnabled || [...local.trackPublications.values()].some((track) => !track.isEncrypted)) {
          failE2ee();
          return;
        }
        if (!e2eeReady) return;
        const active = [...room.remoteParticipants.values()].every((participant) =>
          [...participant.trackPublications.values()].every((track) => track.isEncrypted),
        );
        if (active !== e2eeActive) {
          e2eeActive = active;
          emit({ type: 'encryption', active });
        }
      };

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
        checkEncryption();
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
       * last step. Poor for AUDIO_ONLY_AFTER_MS turns it on; good for the backoff's wait
       * (15 s, doubling while it keeps falling back, see qualityPolicy) turns it off again.
       */
      let audioOnly = false;
      let videoBackoff = INITIAL_VIDEO_BACKOFF;
      let qualityTimer: ReturnType<typeof setTimeout> | null = null;
      let statsTimer: ReturnType<typeof setInterval> | null = null;
      const stopQualityTimer = () => {
        if (qualityTimer) clearTimeout(qualityTimer);
        qualityTimer = null;
      };
      /** Every timer of this room; the room is over. */
      const stopTimers = () => {
        stopQualityTimer();
        if (statsTimer) clearInterval(statsTimer);
        statsTimer = null;
      };
      const setRemoteVideo = (publication: LiveKit.RemoteTrackPublication) => {
        if (publication.kind === lk.Track.Kind.Video && publication.isDesired === audioOnly) {
          publication.setSubscribed(!audioOnly);
        }
      };
      const applyAudioOnly = (on: boolean) => {
        if (closed || audioOnly === on) return;
        audioOnly = on;
        videoBackoff = nextVideoBackoff(videoBackoff, on ? 'audioOnly' : 'videoBack', Date.now());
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
          poor ? AUDIO_ONLY_AFTER_MS : videoBackoff.waitMs,
        );
      };
      /*
       * "Poor connection" also from this client's own audio loss and jitter: LiveKit's
       * quality stays good at 5-15% loss while NACK repairs video (1B-10 finding 2). Read
       * from getStats every few seconds, the microphone and up to four remote audio
       * streams. Only the label uses it; the audio-only fallback stays on LiveKit's quality.
       */
      let statsPoor = { poor: false, good: 0 };
      let statsBusy = false;
      const lastCounters = new Map<string, AudioCounters>();
      const counted = (id: string, counters: AudioCounters | null) => {
        if (!counters) return null;
        const loss = intervalLoss(lastCounters.get(id), counters);
        lastCounters.set(id, counters);
        return loss;
      };
      const readAudioStats = async () => {
        if (closed || statsBusy) return;
        statsBusy = true;
        try {
          const mic = room.localParticipant.getTrackPublication(lk.Track.Source.Microphone)?.track as
            | LiveKit.LocalAudioTrack
            | undefined;
          const remotes: LiveKit.RemoteAudioTrack[] = [];
          for (const participant of room.remoteParticipants.values()) {
            const track = participant.getTrackPublication(lk.Track.Source.Microphone)?.track;
            if (track && remotes.length < 4) remotes.push(track as LiveKit.RemoteAudioTrack);
          }
          const [sent, received] = await Promise.all([
            mic ? mic.getSenderStats().catch(() => undefined) : Promise.resolve(undefined),
            Promise.all(remotes.map((track) => track.getReceiverStats().catch(() => undefined))),
          ]);
          if (closed) return;
          // Sent counts every packet; lost is the part of them the SFU reports missing.
          const sentLoss = counted(
            'mic',
            sent ? { lost: sent.packetsLost ?? 0, total: sent.packetsSent ?? 0 } : null,
          );
          const receivedLoss = received.map((stats, index) => ({
            loss: counted(
              remotes[index].sid ?? String(index),
              stats ? { lost: stats.packetsLost ?? 0, total: (stats.packetsReceived ?? 0) + (stats.packetsLost ?? 0) } : null,
            ),
            jitter: stats?.jitter,
          }));
          const next = nextStatsPoor(statsPoor, linkPoor({ sent: sentLoss, received: receivedLoss }));
          const changed = next.poor !== statsPoor.poor;
          statsPoor = next;
          if (changed) emitQuality();
        } catch {
          // Stats are a hint only; LiveKit's quality still drives the label.
        } finally {
          statsBusy = false;
        }
      };
      const emitQuality = () => {
        if (closed) return;
        const bad = [lk.ConnectionQuality.Poor, lk.ConnectionQuality.Lost];
        // Group: "Poor connection" is about this client only; anyone else's weak link is not news here.
        const participants: LiveKit.Participant[] = options.group
          ? [room.localParticipant]
          : [room.localParticipant, ...room.remoteParticipants.values()];
        emit({
          type: 'quality',
          poor: statsPoor.poor || participants.some((p) => bad.includes(p.connectionQuality)),
        });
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
          checkEncryption();
        })
        .on(lk.RoomEvent.TrackUnpublished, checkEncryption)
        .on(lk.RoomEvent.ParticipantEncryptionStatusChanged, checkEncryption)
        .on(lk.RoomEvent.EncryptionError, () => {
          encryptionErrors += 1;
          if (Number.isInteger(Math.log2(encryptionErrors))) {
            console.warn(`[calls] encryption errors in this room: ${encryptionErrors}`);
          }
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
          stopTimers();
          void hooks.afterDisconnect().catch(() => undefined);
          e2ee?.dispose();
          emit({ type: 'disconnected', reason: mapDisconnect(lk, reason) });
        });

      try {
        await hooks.beforeConnect({ kind: options.kind, speaker: options.speaker });
        await room.connect(options.url, options.token);
      } catch (error) {
        closed = true;
        stopTimers();
        await hooks.afterDisconnect().catch(() => undefined);
        e2ee?.dispose();
        throw error;
      }

      if (e2ee) {
        // Before anything is published. Encryption reports "on" by itself (the web worker
        // answers, the native manager emits); if it does not, the room is left.
        try {
          await room.setE2EEEnabled(true);
          e2eeArmed = true;
          const deadline = Date.now() + E2EE_READY_TIMEOUT_MS;
          while (!room.isE2EEEnabled && !e2eeBroken && !closed && Date.now() < deadline) {
            await new Promise((resolve) => setTimeout(resolve, E2EE_READY_POLL_MS));
          }
          if (!room.isE2EEEnabled || !room.localParticipant.isE2EEEnabled || e2eeBroken) {
            throw new E2eeSetupError();
          }
        } catch {
          const lost = closed;
          await teardown();
          // The room closed by itself meanwhile (the call ended): the usual recover path decides.
          throw lost ? new Error('disconnected while joining') : new E2eeSetupError();
        }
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
      if (e2ee) {
        checkEncryption();
        if (e2eeBroken) {
          // A local track was published without encryption: out, before anyone is told "connected".
          await teardown();
          throw new E2eeSetupError();
        }
        e2eeReady = true;
      }
      emitVideo();
      emitQuality();
      if (!closed) statsTimer = setInterval(() => void readAudioStats(), STATS_INTERVAL_MS);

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
          stopTimers();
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
          e2ee?.dispose();
        },
      };
    },
  };
}
