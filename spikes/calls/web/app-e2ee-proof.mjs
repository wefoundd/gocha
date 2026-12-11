// 1B-07 proof driver: calls between headless Chromium pages that run the app's real call code
// (mobile/gocha-app/web/call-proof) against a local Laravel API and a local LiveKit server.
// Setup and the commands: ../README.md, "App call proof".
//
// Env:
//   PAGE         the built proof page, default http://127.0.0.1:4317/ (vite preview, proxies /api)
//   APP_GOCHA    path to app_gocha, default ../../../app_gocha
//   EXPECT_E2EE  1 (default): the API runs with GOCHA_CALLS_E2EE=true. 0: it runs with false.
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const here = path.dirname(fileURLToPath(import.meta.url));
const PAGE = process.env.PAGE || 'http://127.0.0.1:4317/';
const APP = path.resolve(process.env.APP_GOCHA || path.join(here, '../../../app_gocha'));
const E2EE = process.env.EXPECT_E2EE !== '0';
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

const php = (mode) => JSON.parse(execFileSync('php', [path.join(here, 'proof-seed.php'), APP, mode], { encoding: 'utf8' }));

async function api(user, method, uri, body, headers = {}) {
  const response = await fetch(new URL(uri, PAGE), {
    method,
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      Authorization: `Bearer ${user.token}`,
      ...headers,
    },
    body: body ? JSON.stringify(body) : undefined,
  });
  return { status: response.status, body: await response.json().catch(() => null) };
}

const results = [];
function check(name, ok, detail) {
  results.push({ name, ok });
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? `  ${JSON.stringify(detail)}` : ''}`);
}

async function open(browser, user, { wrongKey = false } = {}) {
  const context = await browser.newContext();
  const page = await context.newPage();
  page.on('pageerror', (error) => console.log(`[${user.name}] page error: ${error.message}`));
  if (process.env.DEBUG) page.on('console', (message) => console.log(`[${user.name}] ${message.text()}`));
  const query = new URLSearchParams({ token: user.token, user: String(user.id) });
  if (wrongKey) query.set('wrongKey', '1');
  await page.goto(`${PAGE}?${query}`);
  await page.waitForFunction(() => Boolean(window.proof));
  return {
    user,
    page,
    state: () => page.evaluate(() => window.proof.state()),
    stats: () => page.evaluate(() => window.proof.stats()),
    until: (phase, timeout = 30_000) =>
      page
        .waitForFunction((wanted) => window.proof.state().phase === wanted, phase, { timeout })
        .catch(async (error) => {
          console.log(`[${user.name}] never reached "${phase}":`, await page.evaluate(() => window.proof.state()));
          throw error;
        }),
    close: () => context.close(),
  };
}

async function report(peers) {
  const out = [];
  for (const peer of peers) {
    const [state, stats] = [await peer.state(), await peer.stats()];
    out.push({ who: peer.user.name, state, stats });
    console.log(
      `      ${peer.user.name}: phase=${state.phase} media=${state.media} encrypted=${state.encrypted} ` +
        `keyFromServer=${state.gotKeyFromServer} remotes=${state.remotes} | video decoded=${stats.videoFramesDecoded} ` +
        `(tracks ${stats.videoTracksDecoding}, packets ${stats.videoPacketsReceived}) sent=${stats.videoFramesSent} | ` +
        `audio packets=${stats.audioPacketsReceived} energy=${stats.audioEnergy.toFixed(4)} (tracks ${stats.audioTracksHeard})`,
    );
  }
  return out;
}

const workerLoaded = (state) => state.scripts.some((name) => name.includes('e2ee.worker'));
const e2eeChunkLoaded = (state) => state.scripts.some((name) => name.startsWith('e2ee.web'));

async function oneToOne(browser, [alice, bob], chatId) {
  console.log(`\n== 1:1 video call (${E2EE ? 'encrypted' : 'plain'}) ==`);
  const a = await open(browser, alice);
  const b = await open(browser, bob);
  const before = await a.state();
  check('no call code is fetched before a call (livekit, e2ee chunk, worker)', before.scripts.length <= 1, before.scripts);

  await a.page.evaluate((id) => window.proof.start(id, 'video'), chatId);
  await b.until('ringing');
  await b.page.evaluate(() => window.proof.accept());
  await Promise.all([a.until('joined'), b.until('joined')]);
  await sleep(6_000);
  const [ra, rb] = await report([a, b]);

  for (const side of [ra, rb]) {
    check(`${side.who} decodes the other's video`, side.stats.videoFramesDecoded > 30, side.stats.videoFramesDecoded);
    check(`${side.who} hears the other's audio`, side.stats.audioTracksHeard === 1, side.stats.audioEnergy);
    check(`${side.who}: key from the server ${E2EE ? 'yes' : 'no'}`, side.state.gotKeyFromServer === E2EE);
    check(`${side.who}: "Encrypted" ${E2EE ? 'shown' : 'not shown'}`, side.state.encrypted === E2EE);
    check(`${side.who}: e2ee chunk and worker ${E2EE ? 'fetched' : 'never fetched'}`,
      workerLoaded(side.state) === E2EE && e2eeChunkLoaded(side.state) === E2EE);
  }

  await a.page.evaluate(() => window.proof.hangUp());
  await b.until('ended');
  check('hanging up ends the call for the other side', true);
  await a.close();
  await b.close();
}

async function group(browser, users, chatId) {
  console.log(`\n== 3-person group video call (${E2EE ? 'encrypted' : 'plain'}) ==`);
  const peers = [];
  for (const user of users) peers.push(await open(browser, user));
  const [a, b, c] = peers;

  await a.page.evaluate((id) => window.proof.start(id, 'video', true), chatId);
  await b.until('ringing');
  await b.page.evaluate(() => window.proof.accept());
  await Promise.all([a.until('joined'), b.until('joined')]);
  // Carol answers a call that two people are already in.
  await c.until('ringing');
  await c.page.evaluate(() => window.proof.accept());
  await c.until('joined');
  await sleep(8_000);
  const all = await report(peers);

  for (const side of all) {
    check(`${side.who} decodes two videos`, side.stats.videoTracksDecoding === 2, side.stats);
    check(`${side.who} hears two audio tracks`, side.stats.audioTracksHeard === 2, side.stats.audioEnergy);
    check(`${side.who}: "Encrypted" ${E2EE ? 'shown' : 'not shown'}`, side.state.encrypted === E2EE);
  }
  for (const peer of peers) {
    await peer.page.evaluate(() => window.proof.hangUp());
    await sleep(500);
  }
  for (const peer of peers) await peer.close();
}

async function wrongKey(browser, [alice, bob], chatId) {
  console.log('\n== 1:1 video call, Bob holds a wrong key ==');
  const a = await open(browser, alice);
  const b = await open(browser, bob, { wrongKey: true });

  await a.page.evaluate((id) => window.proof.start(id, 'video'), chatId);
  await b.until('ringing');
  await b.page.evaluate(() => window.proof.accept());
  await Promise.all([a.until('joined'), b.until('joined')]);
  await sleep(6_000);
  const [ra, rb] = await report([a, b]);

  for (const side of [ra, rb]) {
    check(`${side.who} receives video packets`, side.stats.videoPacketsReceived > 30, side.stats.videoPacketsReceived);
    check(`${side.who} decodes no video frame`, side.stats.videoFramesDecoded === 0, side.stats.videoFramesDecoded);
    check(`${side.who} hears nothing`, side.stats.audioTracksHeard === 0, side.stats.audioEnergy);
  }
  await a.page.evaluate(() => window.proof.hangUp());
  await b.until('ended');
  await a.close();
  await b.close();
}

async function serverRules([alice, bob], chatId) {
  console.log('\n== Server rules ==');
  const capable = { 'X-Gocha-Call-E2EE': '1', 'X-Gocha-Device-Id': 'proof-curl-a' };

  const old = await api(alice, 'POST', `/api/conversations/${chatId}/calls`, { kind: 'audio' }, { 'X-Gocha-Device-Id': 'proof-curl-a' });
  check('start without the capability header: 426 CALL_UPDATE_REQUIRED, no join',
    old.status === 426 && old.body?.code === 'CALL_UPDATE_REQUIRED' && !old.body?.join, { status: old.status, code: old.body?.code });

  const start = await api(alice, 'POST', `/api/conversations/${chatId}/calls`, { kind: 'audio' }, capable);
  const key = start.body?.join?.e2ee?.key ?? '';
  const callId = start.body?.call?.id;
  check('start with the header: 201 and a 32-byte key in join.e2ee',
    start.status === 201 && Buffer.from(key, 'base64').length === 32 && start.body.join.e2ee.keyIndex === 0, { status: start.status });

  const oldAccept = await api(bob, 'POST', `/api/calls/${callId}/accept`, null, { 'X-Gocha-Device-Id': 'proof-curl-b' });
  check('accept without the header: 426, no join', oldAccept.status === 426 && !oldAccept.body?.join, { status: oldAccept.status });

  for (const uri of [`/api/calls/${callId}`, '/api/calls', `/api/conversations/${chatId}/calls/active`]) {
    const read = await api(bob, 'GET', uri, null, capable);
    const text = JSON.stringify(read.body);
    check(`GET ${uri.replace(String(callId), '{id}').replace(String(chatId), '{chat}')}: no key, no e2ee field`,
      read.status === 200 && !text.includes(key) && !text.includes('e2ee'));
  }

  const stored = php('calls').find((row) => row.id === callId);
  check('while the call is live the key is stored, encrypted', stored?.keyStored === true && stored.keyLooksEncrypted === true, stored);

  await api(alice, 'POST', `/api/calls/${callId}/cancel`, null, capable);
  const after = php('calls').find((row) => row.id === callId);
  check('after the call ends the key is gone', after?.state === 'cancelled' && after.keyStored === false, after);
  const late = await api(alice, 'POST', `/api/calls/${callId}/token`, null, capable);
  check('a late token request gets no join', late.status === 409 && !late.body?.join, { status: late.status, code: late.body?.code });
}

const users = php('seed');
const [alice, bob, carol] = users;
const direct = await api(alice, 'POST', '/api/conversations', { participantUserId: bob.id });
const groupChat = await api(alice, 'POST', '/api/conversations', {
  type: 'group',
  name: 'Proof group',
  participantUserIds: [bob.id, carol.id],
});
const directId = direct.body?.conversation?.id;
const groupId = groupChat.body?.conversation?.id;
if (!directId || !groupId) {
  console.error('Could not create the chats', direct.status, groupChat.status);
  process.exit(2);
}

const browser = await chromium.launch({
  args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream'],
});
try {
  await oneToOne(browser, [alice, bob], directId);
  await group(browser, users, groupId);
  if (E2EE) {
    await wrongKey(browser, [alice, bob], directId);
    await serverRules([alice, bob], directId);
  }
} finally {
  await browser.close();
}

const leftover = php('calls').filter((row) => row.keyStored && !['ringing', 'active'].includes(row.state));
check('no finished call still has a key in the database', leftover.length === 0, leftover);

const failed = results.filter((result) => !result.ok);
console.log(`\n${results.length - failed.length} of ${results.length} checks passed (${E2EE ? 'E2EE on' : 'E2EE off'}).`);
process.exit(failed.length === 0 ? 0 : 1);
