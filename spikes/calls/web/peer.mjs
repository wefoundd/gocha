// 1B-01 spike: the web side of a web <-> Android call.
// Mints a token for the Android app (written to stdout as config.json content with --config),
// or joins the room from headless Chromium and prints what it decodes from the other side.
// Usage: node peer.mjs config <room> [key]   |   node peer.mjs join <room> [key] [seconds]
import { spawn } from 'node:child_process';
import { AccessToken } from 'livekit-server-sdk';
import { chromium } from 'playwright';

const [mode, room, key = '', seconds = '60'] = process.argv.slice(2);
const API_KEY = process.env.LIVEKIT_API_KEY || 'devkey'; // public LiveKit dev defaults
const API_SECRET = process.env.LIVEKIT_API_SECRET || 'secret';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function token(identity) {
  const at = new AccessToken(API_KEY, API_SECRET, { identity, ttl: '2h' });
  at.addGrant({ room, roomJoin: true, canPublish: true, canSubscribe: true });
  return at.toJwt();
}

if (mode === 'config') {
  // 10.0.2.2 is the host as seen from the Android emulator.
  console.log(JSON.stringify({ url: 'ws://10.0.2.2:7880', token: await token('rn-user'), key }));
} else {
  const preview = spawn('npx', ['vite', 'preview'], { stdio: 'ignore' });
  for (let i = 0; i < 120; i++) {
    if (await fetch('http://localhost:5199/').then((r) => r.ok, () => false)) break;
    await sleep(500);
  }
  const browser = await chromium.launch({
    args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream'],
  });
  try {
    const page = await browser.newPage();
    const q = new URLSearchParams({ url: 'ws://127.0.0.1:7880', token: await token('web-user') });
    if (key) q.set('key', key);
    await page.goto('http://localhost:5199/?' + q);
    for (let t = 0; t < Number(seconds); t += 5) {
      await sleep(5000);
      const s = await page.evaluate(() => window.__spike);
      const stats = s.connected ? await page.evaluate(() => window.__stats()) : [];
      console.log(
        JSON.stringify({
          t,
          connected: s.connected,
          error: s.error,
          remoteEncrypted: s.participantEncryption,
          encryptionErrors: s.encryptionErrors.length,
          stats,
        }),
      );
    }
  } finally {
    await browser.close();
    preview.kill();
  }
}
