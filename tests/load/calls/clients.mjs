// 1B-10: N headless Chromium participants join one call through the real web build, under a
// chosen network condition, and report WebRTC getStats per participant.
//
//   node clients.mjs --n 2 --kind video --net loss5 --via cdp --measure 30 --tag 1to1-loss5
//   node clients.mjs --n 6 --kind video --scenario fallback      # weak-link audio-only fallback
//   node clients.mjs --n 2 --kind video --scenario reconnect     # short cut, then a long cut
//
// Needs up.sh running. Writes out/<tag>.json and prints a one-line summary.
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { chromium } from 'playwright';

const HERE = path.dirname(new URL(import.meta.url).pathname);
const WEB = process.env.WEB_URL || 'http://127.0.0.1:15173';
const args = Object.fromEntries(
  process.argv.slice(2).reduce((acc, a, i, all) => (a.startsWith('--') ? [...acc, [a.slice(2), all[i + 1]]] : acc), []),
);
const N = Number(args.n || 2);
const KIND = args.kind || 'video';
const NET = args.net || 'none';
// cdp: Chromium network emulation on every page, set before the call. netem: tc on the SFU's egress
// (all clients' downlink). one: tc on the last participant's flows only, both directions, mid-call.
const VIA = args.via || 'one';
const SCENARIO = args.scenario || 'steady';
const MEASURE_S = Number(args.measure || 30);
const SETTLE_S = Number(args.settle || 10);
const PER_BROWSER = Number(args['per-browser'] || 8);
const VIEWPORT = (args.viewport || '1280x720').split('x').map(Number);
const TAG = args.tag || `${SCENARIO}-${KIND}-n${N}-${NET}-${VIA}`;
const OUT = path.join(HERE, 'out');
fs.mkdirSync(OUT, { recursive: true });

// Network profiles. latency is one way added by CDP per direction it controls; see calls-load.md.
const PROFILES = {
  none: null,
  loss5: { packetLoss: 5 },
  loss15: { packetLoss: 15 },
  rtt300: { latency: 150 }, // CDP adds it to sends from this page; netem adds it on the SFU egress
  kbps500: { kbps: 500 },
  weak: { packetLoss: 20, latency: 200, kbps: 300 },
  cut: { offline: true, packetLoss: 100 },
};

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const now = () => Date.now();
const log = (...m) => console.error(`[${((now() - T0) / 1000).toFixed(1)}s]`, ...m);
const T0 = now();

async function api(token, method, url, body) {
  const res = await fetch(`${WEB}${url}`, {
    method,
    headers: { Authorization: `Bearer ${token}`, Accept: 'application/json', 'Content-Type': 'application/json' },
    body: body ? JSON.stringify(body) : undefined,
  });
  const json = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(`${method} ${url} ${res.status} ${JSON.stringify(json).slice(0, 200)}`);
  return json;
}

function seed(n, prefix) {
  const out = execFileSync('php', [path.join(HERE, 'seed.php'), String(n), prefix], { encoding: 'utf8' });
  return JSON.parse(out);
}

// ---- page instrumentation (runs in every page before the app) ----
function initScript({ account }) {
  if (!localStorage.getItem('gocha.accounts.v1')) {
    localStorage.setItem(
      'gocha.accounts.v1',
      JSON.stringify([
        {
          userId: account.id,
          label: account.name,
          displayName: account.name,
          avatarUrl: null,
          deviceToken: account.token,
          primaryLoginChannel: 'email',
        },
      ]),
    );
    localStorage.setItem('gocha.accounts.active.v1', String(account.id));
  }
  // Keep every RTCPeerConnection the SDK makes, so getStats can be read from outside.
  const Native = window.RTCPeerConnection;
  window.__pcs = [];
  window.__pcEvents = [];
  window.RTCPeerConnection = function (...a) {
    const pc = new Native(...a);
    const id = window.__pcs.length;
    window.__pcs.push(pc);
    pc.addEventListener('connectionstatechange', () =>
      window.__pcEvents.push({ id, state: pc.connectionState, t: Date.now() }),
    );
    return pc;
  };
  window.RTCPeerConnection.prototype = Native.prototype;
  Object.setPrototypeOf(window.RTCPeerConnection, Native);

  window.__stats = async () => {
    const out = { t: Date.now(), inbound: [], outbound: [], pairs: [], remoteIn: [] };
    for (const [pcId, pc] of window.__pcs.entries()) {
      if (pc.connectionState === 'closed') continue;
      const report = await pc.getStats();
      const pairIds = new Set();
      report.forEach((s) => {
        if (s.type === 'transport' && s.selectedCandidatePairId) pairIds.add(s.selectedCandidatePairId);
      });
      report.forEach((s) => {
        if (s.type === 'inbound-rtp') {
          out.inbound.push({
            pc: pcId, id: s.id, kind: s.kind, ssrc: s.ssrc, packetsReceived: s.packetsReceived, packetsLost: s.packetsLost,
            jitter: s.jitter, framesDecoded: s.framesDecoded, frameWidth: s.frameWidth, frameHeight: s.frameHeight,
            freezeCount: s.freezeCount, totalFreezesDuration: s.totalFreezesDuration,
            concealedSamples: s.concealedSamples, totalSamplesReceived: s.totalSamplesReceived,
            bytesReceived: s.bytesReceived, nackCount: s.nackCount,
          });
        } else if (s.type === 'outbound-rtp') {
          out.outbound.push({
            pc: pcId, kind: s.kind, rid: s.rid, framesSent: s.framesSent, frameWidth: s.frameWidth, frameHeight: s.frameHeight,
            bytesSent: s.bytesSent, qualityLimitationReason: s.qualityLimitationReason, active: s.active,
          });
        } else if (s.type === 'remote-inbound-rtp') {
          out.remoteIn.push({ kind: s.kind, roundTripTime: s.roundTripTime, fractionLost: s.fractionLost });
        } else if (s.type === 'candidate-pair' && pairIds.has(s.id)) {
          const local = report.get(s.localCandidateId);
          out.pairs.push({
            pc: pcId, rtt: s.currentRoundTripTime, out: s.availableOutgoingBitrate,
            localPort: local?.port, protocol: local?.protocol,
          });
        }
      });
    }
    return out;
  };
}

// ---- network conditions ----
async function applyCdp(cdp, profile) {
  if (!profile) {
    await cdp.send('Network.emulateNetworkConditions', {
      offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1, packetLoss: 0,
      packetQueueLength: 0, packetReordering: false,
    });
    return;
  }
  const bps = profile.kbps ? (profile.kbps * 1000) / 8 : -1;
  await cdp.send('Network.emulateNetworkConditions', {
    offline: !!profile.offline,
    latency: profile.latency || 0,
    downloadThroughput: bps,
    uploadThroughput: bps,
    packetLoss: profile.packetLoss || 0,
    packetQueueLength: 0,
    packetReordering: false,
  });
}

function netem(profile) {
  // Shapes the SFU's egress (server -> every client) from a sidecar in LiveKit's network namespace.
  const sh = (cmd) => execFileSync('docker', ['exec', 'gocha-load-netem', 'sh', '-c', cmd], { encoding: 'utf8' });
  sh('tc qdisc del dev eth0 root 2>/dev/null; tc qdisc del dev eth0 ingress 2>/dev/null; ip link del ifb0 2>/dev/null; true');
  if (!profile) return;
  const parts = [];
  if (profile.latency) parts.push(`delay ${profile.latency * 2}ms`);
  if (profile.packetLoss) parts.push(`loss ${profile.packetLoss}%`);
  if (profile.kbps) parts.push(`rate ${profile.kbps}kbit`);
  sh(`tc qdisc add dev eth0 root netem ${parts.join(' ')} limit 1000`);
}

// Shape only one client's flows at the SFU, matched by its UDP port: egress (SFU -> client) with a
// netem child of a prio qdisc, ingress (client -> SFU) through an ifb device. Works because the
// Docker VM keeps the browser's source port (checked by netemFlows below).
function netemTarget(ports, profile, blockTcp = false) {
  const sh = (cmd) => execFileSync('docker', ['exec', 'gocha-load-netem', 'sh', '-c', cmd], { encoding: 'utf8' });
  sh('tc qdisc del dev eth0 root 2>/dev/null; tc qdisc del dev eth0 ingress 2>/dev/null; ip link del ifb0 2>/dev/null; true');
  if (!profile) return;
  const parts = [];
  if (profile.latency) parts.push(`delay ${profile.latency}ms`);
  if (profile.packetLoss) parts.push(`loss ${profile.packetLoss}%`);
  if (profile.kbps) parts.push(`rate ${profile.kbps}kbit`);
  const em = `netem ${parts.join(' ')} limit 1000`;
  const cmds = [
    'ip link add ifb0 type ifb', 'ip link set ifb0 up',
    'tc qdisc add dev eth0 root handle 1: prio bands 3 priomap 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1 1',
    `tc qdisc add dev eth0 parent 1:1 handle 10: ${em}`,
    'tc qdisc add dev eth0 handle ffff: ingress',
    `tc qdisc add dev ifb0 root ${em}`,
  ];
  for (const port of ports) {
    cmds.push(`tc filter add dev eth0 parent 1: protocol ip u32 match ip dport ${port} 0xffff flowid 1:1`);
    cmds.push(
      `tc filter add dev eth0 parent ffff: protocol ip u32 match ip sport ${port} 0xffff action mirred egress redirect dev ifb0`,
    );
  }
  // ICE over TCP (port 17881) is a second path; a full cut blocks it for every page (they all use UDP).
  if (blockTcp) {
    cmds.push('tc filter add dev eth0 parent 1: protocol ip u32 match ip sport 17881 0xffff flowid 1:1');
    cmds.push(
      'tc filter add dev eth0 parent ffff: protocol ip u32 match ip dport 17881 0xffff action mirred egress redirect dev ifb0',
    );
  }
  sh(cmds.join(' && '));
}

function netemFlows() {
  try {
    const out = execFileSync(
      'docker',
      ['exec', 'gocha-load-netem', 'sh', '-c', 'timeout 2 tcpdump -ni eth0 -c 300 udp dst port 17882 2>/dev/null'],
      { encoding: 'utf8' },
    );
    return [...new Set(out.split('\n').map((l) => l.split(' ')[2]).filter(Boolean).map((a) => Number(a.split('.').pop())))];
  } catch {
    return [];
  }
}

const portsOf = (stats) => [...new Set((stats?.pairs ?? []).filter((p) => p.protocol === 'udp').map((p) => p.localPort))];

// ---- stats summary ----
function summarise(a, b) {
  const dt = (b.t - a.t) / 1000;
  const byId = new Map(a.inbound.map((s) => [s.id, s]));
  const video = [];
  const audio = [];
  for (const s of b.inbound) {
    const p = byId.get(s.id);
    if (!p) continue;
    const recv = (s.packetsReceived ?? 0) - (p.packetsReceived ?? 0);
    const lost = Math.max(0, (s.packetsLost ?? 0) - (p.packetsLost ?? 0));
    const base = { loss: recv + lost > 0 ? lost / (recv + lost) : null, jitterMs: (s.jitter ?? 0) * 1000, recv };
    if (s.kind === 'video') {
      const fps = ((s.framesDecoded ?? 0) - (p.framesDecoded ?? 0)) / dt;
      video.push({
        ...base, fps, h: s.frameHeight ?? 0, w: s.frameWidth ?? 0,
        freezeS: (s.totalFreezesDuration ?? 0) - (p.totalFreezesDuration ?? 0),
        kbps: (((s.bytesReceived ?? 0) - (p.bytesReceived ?? 0)) * 8) / dt / 1000,
      });
    } else {
      const samples = (s.totalSamplesReceived ?? 0) - (p.totalSamplesReceived ?? 0);
      const conc = (s.concealedSamples ?? 0) - (p.concealedSamples ?? 0);
      audio.push({ ...base, concealment: samples > 0 ? conc / samples : null, flowing: samples > 0 });
    }
  }
  const liveVideo = video.filter((v) => v.recv > 0);
  const rtts = b.pairs.map((p) => p.rtt).filter((x) => typeof x === 'number');
  const sent = b.outbound.filter((o) => o.kind === 'video' && o.active !== false);
  const mean = (xs) => (xs.length ? xs.reduce((s, x) => s + x, 0) / xs.length : null);
  return {
    videoIn: liveVideo.length,
    fps: mean(liveVideo.map((v) => v.fps)),
    minFps: liveVideo.length ? Math.min(...liveVideo.map((v) => v.fps)) : null,
    height: mean(liveVideo.map((v) => v.h)),
    videoLoss: mean(liveVideo.map((v) => v.loss).filter((x) => x !== null)),
    videoJitterMs: mean(liveVideo.map((v) => v.jitterMs)),
    freezeS: liveVideo.reduce((s, v) => s + v.freezeS, 0),
    videoKbps: liveVideo.reduce((s, v) => s + v.kbps, 0),
    audioIn: audio.filter((x) => x.flowing).length,
    audioLoss: mean(audio.map((x) => x.loss).filter((x) => x !== null)),
    concealment: mean(audio.map((x) => x.concealment).filter((x) => x !== null)),
    audioJitterMs: mean(audio.map((x) => x.jitterMs)),
    rttMs: rtts.length ? Math.max(...rtts) * 1000 : null,
    sendLimit: [...new Set(sent.map((o) => o.qualityLimitationReason).filter(Boolean))].join(','),
    sendHeight: sent.length ? Math.max(...sent.map((o) => o.frameHeight ?? 0)) : 0,
  };
}

function cpuSnapshot() {
  return os.cpus().reduce(
    (acc, c) => {
      const t = c.times;
      acc.idle += t.idle;
      acc.total += t.user + t.nice + t.sys + t.idle + t.irq;
      return acc;
    },
    { idle: 0, total: 0 },
  );
}
const cpuBusy = (a, b) => 1 - (b.idle - a.idle) / (b.total - a.total);

function sfuStats() {
  try {
    return execFileSync('docker', ['stats', '--no-stream', '--format', '{{.CPUPerc}} {{.MemUsage}}', 'gocha-load-livekit'], {
      encoding: 'utf8',
    }).trim();
  } catch {
    return '';
  }
}

// ---- participants ----
async function main() {
  // The machine may be shared: note how busy it was before this run started.
  const cpuBefore = cpuSnapshot();
  await sleep(3000);
  const busyBefore = cpuBusy(cpuBefore, cpuSnapshot());
  const users = seed(N, `p${N}${KIND[0]}`);
  const [caller, ...others] = users;
  let conversationId;
  if (N === 2) {
    conversationId = (await api(caller.token, 'POST', '/api/conversations', { participantUserId: others[0].id })).conversation.id;
  } else {
    conversationId = (
      await api(caller.token, 'POST', '/api/conversations', {
        type: 'group', name: `Load ${N}`, participantUserIds: others.map((u) => u.id),
      })
    ).conversation.id;
  }
  log(`seeded ${N} users, conversation ${conversationId}`);

  const browsers = [];
  const parts = [];
  for (let i = 0; i < users.length; i++) {
    if (i % PER_BROWSER === 0) {
      browsers.push(
        await chromium.launch({
          args: [
            '--use-fake-device-for-media-stream',
            '--use-fake-ui-for-media-stream',
            '--autoplay-policy=no-user-gesture-required',
            // One host candidate per page, so shaping by port cannot be dodged by ICE switching to
            // another local interface (seen in the LiveKit log as "ice reconnected or switched pair").
            '--force-webrtc-ip-handling-policy=default_public_interface_only',
          ],
        }),
      );
    }
    const browser = browsers[browsers.length - 1];
    const context = await browser.newContext({
      viewport: { width: VIEWPORT[0], height: VIEWPORT[1] },
      permissions: ['camera', 'microphone'],
    });
    await context.addInitScript(initScript, { account: users[i] });
    const page = await context.newPage();
    const cdp = await context.newCDPSession(page);
    await cdp.send('Network.enable');
    const p = { i, user: users[i], page, cdp, tokenRequests: [], errors: [], blackhole: false };
    if (SCENARIO === 'reconnect') {
      // CDP offline does not touch an open WebSocket, so the LiveKit signal connection goes through
      // this relay: during a cut it drops every message and leaves new connections unanswered.
      await page.routeWebSocket(/:17880\//, (ws) => {
        if (p.blackhole) return;
        const server = ws.connectToServer();
        p.wsOpened = (p.wsOpened || 0) + 1;
        ws.onMessage((m) => (p.blackhole ? (p.wsDropped = (p.wsDropped || 0) + 1) : server.send(m)));
        server.onMessage((m) => (p.blackhole ? (p.wsDropped = (p.wsDropped || 0) + 1) : ws.send(m)));
      });
    }
    page.on('request', (r) => {
      if (/\/api\/calls\/\d+\/token$/.test(r.url())) p.tokenRequests.push(now());
    });
    page.on('pageerror', (e) => p.errors.push(String(e).slice(0, 200)));
    parts.push(p);
  }
  await Promise.all(
    parts.map((p) => p.page.goto(`${WEB}/?account=${p.user.id}&conversation=${conversationId}`, { waitUntil: 'load' })),
  );
  log('pages loaded');

  const profile = PROFILES[NET];
  if (NET !== 'none' && VIA === 'netem' && SCENARIO === 'steady') netem(profile);
  if (NET !== 'none' && VIA === 'cdp' && SCENARIO === 'steady') await Promise.all(parts.map((p) => applyCdp(p.cdp, profile)));
  if (NET !== 'none') log(`applied ${NET} via ${VIA}`);

  // Caller starts from the chat header, like a user.
  const btn = KIND === 'video' ? 'chat-video-call' : 'chat-voice-call';
  await parts[0].page.locator(`[data-testid="${btn}"]`).first().click({ timeout: 30_000 });
  parts[0].clicked = now();
  log('call started');

  // Everyone else answers the ring (found by polling, no Reverb here) or joins from the banner.
  await Promise.all(
    parts.slice(1).map(async (p, k) => {
      await sleep(k * 250);
      const deadline = now() + 90_000;
      while (now() < deadline) {
        for (const id of ['call-accept', 'group-call-join']) {
          const el = p.page.locator(`[data-testid="${id}"]`).first();
          if (await el.isVisible().catch(() => false)) {
            await el.click({ timeout: 5000 }).catch(() => undefined);
            p.clicked = now();
            p.via = id;
            return;
          }
        }
        await sleep(300);
      }
      p.errors.push('never saw a ring or a join button');
    }),
  );
  log('all answered');

  // Time to connect (first peer connection connected) and to the first remote frame / audio sample.
  await Promise.all(
    parts.map(async (p) => {
      const deadline = now() + 60_000;
      while (now() < deadline && (p.firstMedia == null || p.connected == null)) {
        const ev = await p.page.evaluate(() => window.__pcEvents).catch(() => []);
        const c = ev.find((e) => e.state === 'connected');
        if (c && p.connected == null) p.connected = c.t;
        const s = await p.page.evaluate(() => window.__stats()).catch(() => null);
        if (s && p.firstMedia == null) {
          const got = s.inbound.some((x) =>
            KIND === 'video' ? x.kind === 'video' && x.framesDecoded > 0 : x.kind === 'audio' && x.totalSamplesReceived > 0,
          );
          if (got) p.firstMedia = now();
        }
        await sleep(200);
      }
    }),
  );

  // The caller waits for an answer: its times count from the first answer, not from its own tap.
  // Connect time still counts from its own tap (it joins the room while it rings).
  const firstAnswer = Math.min(...parts.slice(1).map((p) => p.clicked ?? Infinity));
  parts[0].mediaFrom = Number.isFinite(firstAnswer) ? firstAnswer : parts[0].clicked;

  const result = {
    tag: TAG, busyBefore, n: N, kind: KIND, net: NET, via: VIA, scenario: SCENARIO, viewport: VIEWPORT.join('x'),
    joins: parts.map((p) => ({
      user: p.i, via: p.via ?? 'caller',
      connectMs: p.connected && p.clicked ? p.connected - p.clicked : null,
      firstMediaMs: p.firstMedia && p.clicked ? p.firstMedia - (p.mediaFrom ?? p.clicked) : null,
    })),
  };

  const statsAll = () => Promise.all(parts.map((p) => p.page.evaluate(() => window.__stats()).catch(() => null)));
  const overlay = () =>
    Promise.all(
      parts.map((p) =>
        p.page
          .evaluate(() => ({
            audioOnly: document.body.innerText.includes('Video paused: weak connection'),
            poor: document.body.innerText.includes('Poor connection'),
            reconnecting: document.body.innerText.includes('Reconnecting'),
          }))
          .catch(() => ({})),
      ),
    );

  if (SCENARIO === 'steady') {
    if (VIA === 'one' && profile) {
      // One participant (the last) on a bad network, both directions, shaped at the SFU by its port.
      const s = await parts[N - 1].page.evaluate(() => window.__stats()).catch(() => null);
      result.targetPorts = portsOf(s);
      netemTarget(result.targetPorts, profile);
      log(`applied ${NET} to participant ${N - 1} ports ${result.targetPorts}`);
    }
    await sleep(SETTLE_S * 1000);
    const c0 = cpuSnapshot();
    const a = await statsAll();
    await sleep(MEASURE_S * 1000);
    const b = await statsAll();
    const c1 = cpuSnapshot();
    result.hostCpu = cpuBusy(c0, c1);
    result.sfu = sfuStats();
    result.flags = await overlay();
    result.participants = parts.map((p, k) => (a[k] && b[k] ? summarise(a[k], b[k]) : { error: 'no stats' }));
  } else if (SCENARIO === 'fallback') {
    // One participant gets a weak link; the app should stop its incoming video and bring it back.
    const weak = parts[N - 1];
    await sleep(SETTLE_S * 1000);
    const timeline = [];
    const sample = async (phase) => {
      const s = await weak.page.evaluate(() => window.__stats()).catch(() => null);
      const f = await weak.page
        .evaluate(() => ({
          audioOnly: document.body.innerText.includes('Video paused: weak connection'),
          poor: document.body.innerText.includes('Poor connection'),
        }))
        .catch(() => ({}));
      timeline.push({ t: now(), phase, ...f, stats: s });
    };
    await sample('before');
    const weakPorts = portsOf(timeline[0].stats);
    result.weakPorts = weakPorts;
    result.sfuSeesPorts = VIA === 'cdp' ? null : netemFlows();
    if (VIA !== 'cdp') netemTarget(weakPorts, PROFILES[args.weak || 'weak']);
    else await applyCdp(weak.cdp, PROFILES[args.weak || 'weak']);
    const tWeak = now();
    for (let k = 0; k < 20; k++) {
      await sleep(2000);
      await sample('weak');
    }
    if (VIA !== 'cdp') netemTarget([], null);
    else await applyCdp(weak.cdp, null);
    const tGood = now();
    for (let k = 0; k < 25; k++) {
      await sleep(2000);
      await sample('good');
    }
    const fps = (x, y) => (x && y ? summarise(x, y) : null);
    const pairs = timeline.slice(1).map((s, k) => ({
      atS: (s.t - tWeak) / 1000, phase: s.phase, audioOnly: s.audioOnly, poor: s.poor, ...pick(fps(timeline[k].stats, s.stats)),
    }));
    result.fallback = {
      weakProfile: args.weak || 'weak',
      audioOnlyAtS: firstAt(timeline, (s) => s.phase === 'weak' && s.audioOnly, tWeak),
      poorAtS: firstAt(timeline, (s) => s.phase === 'weak' && s.poor, tWeak),
      videoBackAtS: firstAt(timeline, (s) => s.phase === 'good' && !s.audioOnly, tGood),
      timeline: pairs,
    };
    result.othersFlags = await overlay();
  } else if (SCENARIO === 'reconnect') {
    // A short cut (signal and media resume) and a long one (the room is lost; the app asks for a new token).
    const victim = parts[N - 1];
    const cuts = [];
    for (const seconds of (args.cuts || '5,40').split(',').map(Number)) {
      await sleep(SETTLE_S * 1000);
      const before = victim.tokenRequests.length;
      // Media: 100% loss on this page's UDP flows at the SFU. Signal and API: CDP offline.
      const ports = portsOf(await victim.page.evaluate(() => window.__stats()).catch(() => null));
      netemTarget(ports, { packetLoss: 100 }, true);
      victim.blackhole = true;
      await applyCdp(victim.cdp, PROFILES.cut);
      const tCut = now();
      let sawReconnecting = false;
      const outcomes = new Set();
      const OUTCOME = /Call ended|You left the call|Call couldn't connect|Missed call|Call cancelled/;
      const watch = async () => {
        for (const [who, p] of [['victim', victim], ['peer', parts[0]]]) {
          const text = await p.page.evaluate(() => document.body.innerText).catch(() => '');
          if (who === 'victim' && text.includes('Reconnecting')) sawReconnecting = true;
          const m = text.match(OUTCOME);
          if (m) outcomes.add(`${who}: ${m[0]}`);
        }
      };
      const midCut = [];
      while (now() - tCut < seconds * 1000) {
        await watch();
        const st = await victim.page.evaluate(() => window.__stats()).catch(() => null);
        midCut.push({
          s: Math.round((now() - tCut) / 1000),
          frames: st ? st.inbound.reduce((n, x) => n + (x.framesDecoded ?? 0), 0) : null,
          pairs: st ? st.pairs.map((x) => x.protocol).join(',') : null,
        });
        await sleep(500);
      }
      netemTarget([], null);
      victim.blackhole = false;
      await applyCdp(victim.cdp, null);
      const tBack = now();
      // Media is back when this page and its peer both decode new frames / samples again.
      let backAt = null;
      let prevV = null;
      let prevP = null;
      while (now() - tBack < 60_000 && backAt == null) {
        await watch();
        const v = await victim.page.evaluate(() => window.__stats()).catch(() => null);
        const peer = await parts[0].page.evaluate(() => window.__stats()).catch(() => null);
        const count = (s) =>
          s ? s.inbound.reduce((n, x) => n + (KIND === 'video' ? x.framesDecoded ?? 0 : x.totalSamplesReceived ?? 0), 0) : 0;
        if (prevV !== null && count(v) > prevV && count(peer) > prevP) backAt = now();
        prevV = count(v);
        prevP = count(peer);
        await sleep(500);
      }
      const inCall = await victim.page.locator('[data-testid="call-hangup"]').first().isVisible().catch(() => false);
      cuts.push({
        cutS: seconds, sawReconnecting, mediaBackAfterRestoreS: backAt ? (backAt - tBack) / 1000 : null,
        wsOpened: victim.wsOpened, wsDropped: victim.wsDropped,
        framesDuringCut: midCut.length ? [midCut[0], midCut[midCut.length - 1]] : null,
        tokenRequests: victim.tokenRequests.length - before, outcomes: [...outcomes], victimStillInCall: inCall,
      });
      log(`cut ${seconds}s`, JSON.stringify(cuts[cuts.length - 1]));
    }
    result.reconnect = cuts;
    try {
      const call = await api(caller.token, 'GET', `/api/conversations/${conversationId}/calls/active`);
      result.serverCall = call.call ? { state: call.call.state, participants: call.call.participants.map((x) => x.state) } : null;
    } catch (e) {
      result.serverCall = String(e);
    }
  }

  result.errors = parts.flatMap((p) => p.errors.map((e) => `p${p.i}: ${e}`)).slice(0, 20);
  if (VIA === 'netem' || VIA === 'one' || SCENARIO !== 'steady') netemTarget([], null);
  // Hang up like users, then close.
  await Promise.all(parts.map((p) => p.page.locator('[data-testid="call-hangup"]').first().click({ timeout: 3000 }).catch(() => undefined)));
  await sleep(1000);
  await Promise.all(browsers.map((b) => b.close()));

  fs.writeFileSync(path.join(OUT, `${TAG}.json`), JSON.stringify(result, null, 1));
  printSummary(result);
}

function pick(s) {
  if (!s) return {};
  return { videoIn: s.videoIn, fps: round(s.fps), loss: round(s.videoLoss, 3), rttMs: round(s.rttMs) };
}
function firstAt(timeline, pred, t0) {
  const hit = timeline.find(pred);
  return hit ? (hit.t - t0) / 1000 : null;
}
function round(x, d = 1) {
  return x == null ? null : Number(x.toFixed(d));
}
function median(xs) {
  const v = xs.filter((x) => x != null).sort((a, b) => a - b);
  return v.length ? v[Math.floor((v.length - 1) / 2)] : null;
}

function printSummary(r) {
  const j = r.joins;
  const line = {
    tag: r.tag,
    busyBefore: round(r.busyBefore * 100),
    connectMsMed: median(j.map((x) => x.connectMs)),
    connectMsMax: Math.max(...j.map((x) => x.connectMs ?? Infinity)),
    firstMediaMsMed: median(j.map((x) => x.firstMediaMs)),
    firstMediaMsMax: Math.max(...j.map((x) => x.firstMediaMs ?? Infinity)),
  };
  if (r.participants) {
    const ps = r.participants.filter((p) => !p.error);
    Object.assign(line, {
      hostCpu: round(r.hostCpu * 100),
      sfu: r.sfu,
      videoInMin: Math.min(...ps.map((p) => p.videoIn)),
      fpsMed: round(median(ps.map((p) => p.fps))),
      fpsMin: round(Math.min(...ps.map((p) => p.minFps ?? 0))),
      heightMed: round(median(ps.map((p) => p.height))),
      videoLossMed: round(median(ps.map((p) => p.videoLoss)), 3),
      freezeSMax: round(Math.max(...ps.map((p) => p.freezeS))),
      audioInMin: Math.min(...ps.map((p) => p.audioIn)),
      audioLossMed: round(median(ps.map((p) => p.audioLoss)), 3),
      concealMed: round(median(ps.map((p) => p.concealment)), 3),
      concealMax: round(Math.max(...ps.map((p) => p.concealment ?? 0)), 3),
      jitterMsMed: round(median(ps.map((p) => p.audioJitterMs))),
      rttMsMed: round(median(ps.map((p) => p.rttMs))),
      sendLimit: [...new Set(ps.map((p) => p.sendLimit))].join('|'),
      sendHeightMed: median(ps.map((p) => p.sendHeight)),
      audioOnlyFlags: r.flags.filter((f) => f.audioOnly).length,
      poorFlags: r.flags.filter((f) => f.poor).length,
    });
  }
  if (r.fallback) Object.assign(line, { fallback: { ...r.fallback, timeline: undefined }, weakPorts: r.weakPorts, sfuSeesPorts: r.sfuSeesPorts });
  if (r.reconnect) Object.assign(line, { reconnect: r.reconnect, serverCall: r.serverCall });
  line.errors = r.errors.length;
  console.log(JSON.stringify(line));
}

main().catch((e) => {
  console.error(e);
  process.exit(1);
});
