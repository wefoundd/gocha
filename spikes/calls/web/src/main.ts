// Throwaway 1B-01 spike page. Joins a LiveKit room with mic + camera, optionally with E2EE.
// URL params: url (ws://...), token, key (shared E2EE key; omit for no E2EE).
import {
  ExternalE2EEKeyProvider,
  Room,
  RoomEvent,
  isE2EESupported,
  type RemoteTrack,
} from 'livekit-client';

const params = new URLSearchParams(location.search);
const state: any = {
  e2eeSupported: isE2EESupported(),
  connected: false,
  error: null,
  encryptionErrors: [] as string[],
  participantEncryption: {} as Record<string, boolean>,
  localEncrypted: null,
  data: [] as string[],
};
(window as any).__spike = state;

const remoteTracks: RemoteTrack[] = [];

async function main() {
  const key = params.get('key');
  let options = {};
  let keyProvider: ExternalE2EEKeyProvider | undefined;
  if (key) {
    keyProvider = new ExternalE2EEKeyProvider();
    const worker = new Worker(new URL('livekit-client/e2ee-worker', import.meta.url), { type: 'module' });
    options = { encryption: { keyProvider, worker } };
  }
  const room = new Room(options);
  (window as any).__room = room;

  room.on(RoomEvent.TrackSubscribed, (track) => {
    remoteTracks.push(track);
    document.getElementById('videos')!.appendChild(track.attach());
  });
  room.on(RoomEvent.EncryptionError, (e) => state.encryptionErrors.push(String(e?.message ?? e)));
  room.on(RoomEvent.ParticipantEncryptionStatusChanged, (enabled, p) => {
    if (p) state.participantEncryption[p.identity] = enabled;
  });
  room.on(RoomEvent.DataReceived, (payload) => state.data.push(new TextDecoder().decode(payload)));
  room.on(RoomEvent.Disconnected, (reason) => (state.disconnected = String(reason)));

  if (keyProvider && key) {
    await keyProvider.setKey(key);
    await room.setE2EEEnabled(true);
  }
  await room.connect(params.get('url')!, params.get('token')!);
  await room.localParticipant.enableCameraAndMicrophone();
  state.localEncrypted = room.localParticipant.isEncrypted;
  state.connected = true;
}

// Polled by the driver: decoded media per remote track.
(window as any).__stats = async () => {
  const out: any[] = [];
  for (const t of remoteTracks) {
    const report = await t.getRTCStatsReport();
    report?.forEach((s: any) => {
      if (s.type === 'inbound-rtp') {
        out.push({
          kind: s.kind,
          bytesReceived: s.bytesReceived,
          framesDecoded: s.framesDecoded,
          totalAudioEnergy: s.totalAudioEnergy,
          codec: (report.get(s.codecId) as any)?.mimeType,
        });
      }
    });
  }
  return out;
};

main().catch((e) => {
  state.error = `${e?.name}: ${e?.message}`;
});
