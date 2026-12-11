// 1B-01 spike driver. Two headless browser pages join one LiveKit room with fake mic + camera.
// Needs the local dev server (see ../README.md) and a built bundle (`npm run prove` builds first).
// Env: LIVEKIT_URL (default ws://127.0.0.1:7880), BROWSERS (e.g. "chromium,firefox").
import { spawn } from 'node:child_process';
import http from 'node:http';
import { AccessToken, WebhookReceiver } from 'livekit-server-sdk';
import * as pw from 'playwright';

const LIVEKIT_URL = process.env.LIVEKIT_URL || 'ws://127.0.0.1:7880';
const API_KEY = process.env.LIVEKIT_API_KEY || 'devkey'; // public LiveKit dev defaults
const API_SECRET = process.env.LIVEKIT_API_SECRET || 'secret';
const PAGE = 'http://localhost:5199/';
const browsersWanted = (process.env.BROWSERS || 'chromium').split(',');

const launchOptions = {
  chromium: { args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream'] },
  firefox: {
    firefoxUserPrefs: {
      'media.navigator.streams.fake': true,
      'media.navigator.permission.disabled': true,
    },
  },
  webkit: {},
};

// Webhook receiver: records events and checks the signature the way the Laravel backend must.
const receiver = new WebhookReceiver(API_KEY, API_SECRET);
const webhookEvents = [];
const webhookServer = http.createServer((req, res) => {
  let body = '';
  req.on('data', (c) => (body += c));
  req.on('end', async () => {
    try {
      const ev = await receiver.receive(body, req.headers.authorization);
      webhookEvents.push({
        event: ev.event,
        room: ev.room?.name,
        identity: ev.participant?.identity,
        contentType: req.headers['content-type'],
      });
    } catch (e) {
      webhookEvents.push({ event: 'SIGNATURE_FAILED', error: String(e) });
    }
    res.end('ok');
  });
});

async function token(room, identity, ttl = '60s') {
  const at = new AccessToken(API_KEY, API_SECRET, { identity, ttl });
  at.addGrant({ room, roomJoin: true, canPublish: true, canSubscribe: true, canPublishData: true });
  return at.toJwt();
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function join(browser, room, identity, key) {
  const context = await browser.newContext();
  const page = await context.newPage();
  const q = new URLSearchParams({ url: LIVEKIT_URL, token: await token(room, identity) });
  if (key) q.set('key', key);
  await page.goto(PAGE + '?' + q);
  const deadline = Date.now() + 20000;
  for (;;) {
    const s = await page.evaluate(() => window.__spike);
    if (s?.connected) break;
    if (s?.error) throw new Error(`${identity} failed to join: ${s.error}`);
    if (Date.now() > deadline) throw new Error(`${identity} join timed out`);
    await sleep(250);
  }
  return page;
}

// Media a page decoded from the other participant, sampled after `ms`.
async function observe(page, ms = 7000) {
  await sleep(ms);
  const stats = await page.evaluate(() => window.__stats());
  const s = await page.evaluate(() => window.__spike);
  const video = stats.find((x) => x.kind === 'video') || {};
  const audio = stats.find((x) => x.kind === 'audio') || {};
  return {
    videoBytes: video.bytesReceived ?? 0,
    videoFramesDecoded: video.framesDecoded ?? 0,
    videoCodec: video.codec,
    audioBytes: audio.bytesReceived ?? 0,
    audioEnergy: Number((audio.totalAudioEnergy ?? 0).toFixed(4)),
    e2eeSupported: s.e2eeSupported,
    localEncrypted: s.localEncrypted,
    remoteEncrypted: s.participantEncryption,
    encryptionErrors: s.encryptionErrors.length,
    firstEncryptionError: s.encryptionErrors[0],
  };
}

async function scenario(name, a, b) {
  const room = `spike-${name}-${Date.now()}`;
  const result = { scenario: name };
  try {
    const pa = await join(a.browser, room, 'user-1', a.key);
    const pb = await join(b.browser, room, 'user-2', b.key);
    result[`${a.label} sees`] = await observe(pa);
    result[`${b.label} sees`] = await observe(pb, 0);
    await pa.context().close();
    await pb.context().close();
  } catch (e) {
    result.error = String(e.message ?? e);
  }
  console.log(JSON.stringify(result, null, 2));
  return result;
}

async function main() {
  webhookServer.listen(5198);
  const preview = spawn('npx', ['vite', 'preview'], { stdio: 'ignore' });
  for (let i = 0; i < 120; i++) {
    if (await fetch('http://localhost:5199/').then((r) => r.ok, () => false)) break;
    await sleep(500);
  }
  const browsers = {};
  try {
    for (const name of browsersWanted) {
      try {
        browsers[name] = await pw[name].launch({ headless: true, ...launchOptions[name] });
        console.log(`${name} ${browsers[name].version()}`);
      } catch (e) {
        console.log(`${name}: could not launch: ${String(e.message).split('\n')[0]}`);
      }
    }
    const c = browsers.chromium;
    const side = (browser, label, key) => ({ browser, label, key });

    await scenario('plain', side(c, 'A', null), side(c, 'B', null));
    await scenario('e2ee-same-key', side(c, 'A', 'key-one'), side(c, 'B', 'key-one'));
    await scenario('e2ee-wrong-key', side(c, 'A', 'key-one'), side(c, 'B', 'key-two'));
    await scenario('e2ee-vs-no-key', side(c, 'A', 'key-one'), side(c, 'B (no key)', null));

    for (const other of browsersWanted.filter((n) => n !== 'chromium' && browsers[n])) {
      const o = browsers[other];
      await scenario(`plain-chromium-${other}`, side(c, 'chromium', null), side(o, other, null));
      await scenario(`e2ee-chromium-${other}`, side(c, 'chromium', 'key-one'), side(o, other, 'key-one'));
      await scenario(`e2ee-${other}-${other}`, side(o, `${other} A`, 'key-one'), side(o, `${other} B`, 'key-one'));
    }

    await sleep(3000);
    const counts = {};
    for (const e of webhookEvents) counts[e.event] = (counts[e.event] || 0) + 1;
    console.log('webhooks received (signature verified):', counts);
    console.log('webhook content-type:', webhookEvents[0]?.contentType);
  } finally {
    for (const b of Object.values(browsers)) await b.close();
    preview.kill();
    webhookServer.close();
  }
}

main().catch((e) => {
  console.error(e);
  process.exit(1);
});
