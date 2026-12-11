// 1B-01 spike: prints the claims of a join token and how the local dev server answers bad tokens.
import crypto from 'node:crypto';
import { AccessToken } from 'livekit-server-sdk';

const API_KEY = process.env.LIVEKIT_API_KEY || 'devkey'; // public LiveKit dev defaults
const API_SECRET = process.env.LIVEKIT_API_SECRET || 'secret';
const HTTP = (process.env.LIVEKIT_URL || 'ws://127.0.0.1:7880').replace(/^ws/, 'http');

async function mint({ ttl = '60s', room = 'conv-1-call-1', secret = API_SECRET, roomJoin = true } = {}) {
  const at = new AccessToken(API_KEY, secret, { identity: 'user-1', ttl });
  at.addGrant({ room, roomJoin });
  return at.toJwt();
}

async function check(label, token) {
  const res = await fetch(`${HTTP}/rtc/validate?access_token=${token}`);
  console.log(label.padEnd(14), res.status, (await res.text()).slice(0, 100));
}

const decode = (part) => JSON.parse(Buffer.from(part, 'base64url').toString());
const good = await mint();
console.log('header', decode(good.split('.')[0]));
console.log('claims', decode(good.split('.')[1]));

await check('valid', good);
// Hand-signed the way the PHP backend could do it without an SDK (HS256), with exp in the past.
function sign(expOffsetSeconds) {
  const now = Math.floor(Date.now() / 1000);
  const b64 = (o) => Buffer.from(JSON.stringify(o)).toString('base64url');
  const claims = { iss: API_KEY, sub: 'user-1', nbf: now - 600, exp: now + expOffsetSeconds, video: { room: 'conv-1-call-1', roomJoin: true } };
  const body = `${b64({ alg: 'HS256', typ: 'JWT' })}.${b64(claims)}`;
  return `${body}.${crypto.createHmac('sha256', API_SECRET).update(body).digest('base64url')}`;
}
await check('hand-signed', sign(60));
await check('expired 5s', sign(-5));
await check('expired 120s', sign(-120));
await check('wrong secret', await mint({ secret: 'not-the-secret' }));
await check('no roomJoin', await mint({ roomJoin: false }));
