/**
 * Call proof page (1B-07). Not shipped and not part of `npm run build:web`.
 *
 * It runs the app's real call code (CallEngine, callApi, loadCallMedia, the
 * LiveKit room logic and the e2ee worker) without the screens, so a headless
 * browser can drive a call and read what the WebRTC stack decoded.
 * Driver: spikes/calls/web/app-e2ee-proof.mjs.
 *
 * URL: ?token=<device token>&user=<user id>[&wrongKey=1]
 * `wrongKey=1` swaps the key the server sent for another random one, to show
 * that a client with the wrong key decodes nothing.
 */
import { setActiveDeviceToken } from '../../src/api/client';
import { createCallApi, type CallActionResult, type CallApi } from '../../src/calls/callApi';
import { CallEngine } from '../../src/calls/callEngine';
import { loadCallMedia } from '../../src/calls/media/loadCallMedia';
import type { CallKind } from '../../src/calls/types';

const params = new URLSearchParams(window.location.search);
const userId = Number(params.get('user'));
const wrongKey = params.get('wrongKey') === '1';

// Every peer connection the SDK opens, so the page can read its stats.
const connections: RTCPeerConnection[] = [];
const NativePeerConnection = window.RTCPeerConnection;
window.RTCPeerConnection = class extends NativePeerConnection {
  constructor(config?: RTCConfiguration) {
    super(config);
    connections.push(this);
  }
};

function randomKey(): string {
  const bytes = crypto.getRandomValues(new Uint8Array(32));
  return btoa(String.fromCharCode(...bytes));
}

function withWrongKey(result: CallActionResult): CallActionResult {
  return result.join?.e2ee ? { ...result, join: { ...result.join, e2ee: { ...result.join.e2ee, key: randomKey() } } } : result;
}

setActiveDeviceToken(params.get('token'));
const realApi = createCallApi();
const sawKey = { value: false };
const note = (result: CallActionResult): CallActionResult => {
  sawKey.value = sawKey.value || Boolean(result.join?.e2ee);
  return wrongKey ? withWrongKey(result) : result;
};
const api: CallApi = {
  ...realApi,
  start: async (conversationId, kind) => note(await realApi.start(conversationId, kind)),
  accept: async (callId) => note(await realApi.accept(callId)),
  token: async (callId) => note(await realApi.token(callId)),
};

const engine = new CallEngine({
  api,
  loadMedia: loadCallMedia,
  userId,
  deviceId: () => `proof-device-${userId}`,
  ringer: { start: () => undefined, stop: () => undefined },
  // No socket here: the engine polls for incoming rings, as the app does without Reverb.
  isSocketLive: () => false,
});
engine.setEnabled(true);

type Totals = {
  videoFramesDecoded: number;
  videoPacketsReceived: number;
  videoTracksDecoding: number;
  audioPacketsReceived: number;
  audioEnergy: number;
  audioTracksHeard: number;
  videoFramesSent: number;
};

async function stats(): Promise<Totals> {
  const totals: Totals = {
    videoFramesDecoded: 0,
    videoPacketsReceived: 0,
    videoTracksDecoding: 0,
    audioPacketsReceived: 0,
    audioEnergy: 0,
    audioTracksHeard: 0,
    videoFramesSent: 0,
  };
  for (const connection of connections) {
    if (connection.connectionState === 'closed') continue;
    const report = await connection.getStats();
    report.forEach((entry) => {
      if (entry.type === 'inbound-rtp' && entry.kind === 'video') {
        totals.videoFramesDecoded += entry.framesDecoded ?? 0;
        totals.videoPacketsReceived += entry.packetsReceived ?? 0;
        if ((entry.framesDecoded ?? 0) > 0) totals.videoTracksDecoding += 1;
      }
      if (entry.type === 'inbound-rtp' && entry.kind === 'audio') {
        totals.audioPacketsReceived += entry.packetsReceived ?? 0;
        totals.audioEnergy += entry.totalAudioEnergy ?? 0;
        if ((entry.totalAudioEnergy ?? 0) > 0.0001) totals.audioTracksHeard += 1;
      }
      if (entry.type === 'outbound-rtp' && entry.kind === 'video') {
        totals.videoFramesSent += entry.framesEncoded ?? 0;
      }
    });
  }
  return totals;
}

function state() {
  const snapshot = engine.getSnapshot();
  return {
    phase: snapshot.session?.phase ?? null,
    callId: snapshot.session?.callId ?? null,
    media: snapshot.session?.media ?? null,
    outcome: snapshot.session?.outcome ?? null,
    encrypted: snapshot.encrypted,
    remotes: snapshot.remotes.length,
    gotKeyFromServer: sawKey.value,
    // Which lazy files this page fetched (the e2ee chunk and worker only for an encrypted call).
    scripts: performance
      .getEntriesByType('resource')
      .map((entry) => entry.name.split('/').pop() ?? '')
      .filter((name) => name.endsWith('.js')),
  };
}

const proof = {
  state,
  stats,
  start: (conversationId: number, kind: CallKind, group = false) => engine.start(conversationId, kind, 'proof', group),
  accept: () => engine.accept(),
  hangUp: () => engine.hangUp(),
};

declare global {
  interface Window {
    proof: typeof proof;
  }
}
window.proof = proof;

engine.subscribe(() => {
  const out = document.getElementById('out');
  if (out) out.textContent = JSON.stringify(state(), null, 2);
});
