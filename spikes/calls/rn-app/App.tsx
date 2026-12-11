// Throwaway 1B-01 spike screen for a fresh RN 0.87 app (see setup.sh). Not part of the shipped app.
// Joins the room in config.json with mic + camera, optionally with E2EE, and logs what it decodes.
import React, { useEffect, useState } from 'react';
import { Platform, ScrollView, Text, View } from 'react-native';
import { AudioSession, RNE2EEManager, RNKeyProvider, VideoTrack } from '@livekit/react-native';
import { Room, RoomEvent, Track, type RemoteTrack, type TrackPublication } from 'livekit-client';
import config from './config.json';

const log = (o: object) => console.log('SPIKE ' + JSON.stringify(o));

export default function App() {
  const [lines, setLines] = useState<string[]>([]);
  const [remoteVideo, setRemoteVideo] = useState<TrackPublication | null>(null);
  const [room, setRoom] = useState<Room | null>(null);

  useEffect(() => {
    const say = (o: object) => {
      log(o);
      setLines((l) => [...l.slice(-12), JSON.stringify(o)]);
    };
    const remoteTracks: RemoteTrack[] = [];
    let timer: ReturnType<typeof setInterval> | undefined;
    let r: Room | undefined;

    (async () => {
      let options = {};
      let keyProvider: RNKeyProvider | undefined;
      if (config.key) {
        keyProvider = new RNKeyProvider({});
        options = { encryption: { e2eeManager: new RNE2EEManager(keyProvider, false) } };
      }
      r = new Room(options);
      const joined = r;
      r.on(RoomEvent.TrackSubscribed, (track, pub) => {
        remoteTracks.push(track);
        if (track.kind === Track.Kind.Video) setRemoteVideo(pub);
        say({ subscribed: track.kind });
      });
      r.on(RoomEvent.EncryptionError, (e) => say({ encryptionError: String(e?.message ?? e) }));
      r.on(RoomEvent.ParticipantEncryptionStatusChanged, (enabled, p) =>
        say({ encryption: p?.identity, enabled }),
      );
      r.on(RoomEvent.Disconnected, (reason) => say({ disconnected: String(reason) }));

      await AudioSession.startAudioSession();
      if (keyProvider) {
        await keyProvider.setSharedKey(config.key);
        await r.setE2EEEnabled(true);
      }
      // config.url targets the Android emulator (10.0.2.2). The iOS simulator shares the host network.
      const url = Platform.OS === 'ios' ? config.url.replace('10.0.2.2', '127.0.0.1') : config.url;
      await r.connect(url, config.token);
      try {
        await r.localParticipant.enableCameraAndMicrophone();
      } catch (e: any) {
        // The iOS simulator has no camera: fall back to audio only.
        say({ cameraFailed: `${e?.name}: ${e?.message}` });
        await r.localParticipant.setMicrophoneEnabled(true);
      }
      setRoom(joined);
      say({ connected: true, e2ee: !!config.key, localEncrypted: r.localParticipant.isEncrypted });

      timer = setInterval(async () => {
        for (const t of remoteTracks) {
          const report = await t.getRTCStatsReport();
          report?.forEach((s: any) => {
            if (s.type === 'inbound-rtp') {
              say({
                kind: s.kind,
                bytesReceived: s.bytesReceived,
                framesDecoded: s.framesDecoded,
                totalAudioEnergy: s.totalAudioEnergy,
              });
            }
          });
        }
      }, 5000);
    })().catch((e) => say({ error: `${e?.name}: ${e?.message}` }));

    return () => {
      if (timer) clearInterval(timer);
      r?.disconnect();
      AudioSession.stopAudioSession();
    };
  }, []);

  const localVideo = room?.localParticipant.getTrackPublication(Track.Source.Camera);
  return (
    <View style={{ flex: 1, paddingTop: 40, backgroundColor: '#000' }}>
      <View style={{ flexDirection: 'row', height: 220 }}>
        {localVideo?.track ? (
          <VideoTrack
            style={{ flex: 1 }}
            trackRef={{ participant: room!.localParticipant, publication: localVideo, source: Track.Source.Camera }}
          />
        ) : null}
        {room && remoteVideo?.track ? (
          <VideoTrack
            style={{ flex: 1 }}
            trackRef={{
              participant: Array.from(room.remoteParticipants.values())[0],
              publication: remoteVideo,
              source: Track.Source.Camera,
            }}
          />
        ) : null}
      </View>
      <ScrollView>
        {lines.map((l, i) => (
          <Text key={i} style={{ color: '#0f0', fontSize: 11 }}>
            {l}
          </Text>
        ))}
      </ScrollView>
    </View>
  );
}
