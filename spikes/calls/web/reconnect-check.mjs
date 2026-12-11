// 1B-01 spike: which webhooks does the server send when a participant reconnects,
// or when the same identity joins a second time? Needs the local server and a built bundle.
import { spawn } from 'node:child_process';
import http from 'node:http';
import { AccessToken, WebhookReceiver } from 'livekit-server-sdk';
import { chromium } from 'playwright';

const API_KEY = process.env.LIVEKIT_API_KEY || 'devkey'; // public dev defaults
const API_SECRET = process.env.LIVEKIT_API_SECRET || 'secret';
const URL_WS = process.env.LIVEKIT_URL || 'ws://127.0.0.1:7880';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const receiver = new WebhookReceiver(API_KEY, API_SECRET);

let events = [];
const started = Date.now();
const server = http.createServer((req, res) => {
  let body = '';
  req.on('data', (c) => (body += c));
  req.on('end', async () => {
    const ev = await receiver.receive(body, req.headers.authorization);
    if (!ev.event.startsWith('track_')) {
      events.push(
        `${((Date.now() - started) / 1000).toFixed(1)}s ${ev.event} ${ev.participant?.identity ?? ''} ${ev.participant?.sid ?? ''}`,
      );
    }
    res.end('ok');
  });
});

async function open(browser, room, identity) {
  const at = new AccessToken(API_KEY, API_SECRET, { identity, ttl: '10m' });
  at.addGrant({ room, roomJoin: true });
  const page = await (await browser.newContext()).newPage();
  await page.goto('http://localhost:5199/?' + new URLSearchParams({ url: URL_WS, token: await at.toJwt() }));
  for (let i = 0; i < 80 && !(await page.evaluate(() => window.__spike.connected)); i++) await sleep(250);
  return page;
}

async function step(label, fn, wait = 8000) {
  events = [];
  const note = await fn();
  await sleep(wait);
  console.log(`\n== ${label}${note ? ` (${note})` : ''}`);
  console.log(events.length ? events.join('\n') : '(no room or participant webhooks)');
}

server.listen(5198);
const preview = spawn('npx', ['vite', 'preview'], { stdio: 'ignore' });
for (let i = 0; i < 120; i++) {
    if (await fetch('http://localhost:5199/').then((r) => r.ok, () => false)) break;
    await sleep(500);
  }
const browser = await chromium.launch({
  args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream'],
});
try {
  const room = `spike-reconnect-${Date.now()}`;
  let a;
  await step('two users join', async () => {
    a = await open(browser, room, 'u:1');
    await open(browser, room, 'u:2');
  });
  for (const scenario of ['signal-reconnect', 'full-reconnect']) {
    await step(`u:1 simulateScenario('${scenario}')`, async () => {
      await a.evaluate((s) => window.__room.simulateScenario(s), scenario);
    }, 12000);
    console.log('u:1 state after:', await a.evaluate(() => window.__room.state));
  }
  await step('u:1 joins again from a second page (same identity)', async () => {
    await open(browser, room, 'u:1');
  });
  console.log('first u:1 page:', await a.evaluate(() => `${window.__room.state}, disconnect reason ${window.__spike.disconnected}`));
  await step('u:1 tab is killed without leaving', async () => {
    const b = await open(browser, room, 'u:3');
    await sleep(3000);
    events = [];
    await b.context().setOffline(true);
    await b.close({ runBeforeUnload: false });
    return 'u:3 used, network cut then page closed';
  }, 30000);
} finally {
  await browser.close();
  preview.kill();
  server.close();
}
