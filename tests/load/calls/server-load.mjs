// 1B-10: API latency and database behaviour for call start / accept / leave under concurrent load.
//   node server-load.mjs --calls 50 --group 32 --glare 20
// Needs up.sh running (MariaDB in Docker, LiveKit for the real CreateRoom / DeleteRoom calls).
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

const HERE = path.dirname(new URL(import.meta.url).pathname);
const API = process.env.API_URL || 'http://127.0.0.1:18000';
const args = Object.fromEntries(
  process.argv.slice(2).reduce((acc, a, i, all) => (a.startsWith('--') ? [...acc, [a.slice(2), all[i + 1]]] : acc), []),
);
const CALLS = Number(args.calls || 50);
const GROUP = Number(args.group || 32);
const GLARE = Number(args.glare || 20);

async function req(user, method, url, body, device) {
  const t = performance.now();
  const res = await fetch(`${API}${url}`, {
    method,
    headers: {
      Authorization: `Bearer ${user.token}`, Accept: 'application/json', 'Content-Type': 'application/json',
      'X-Gocha-Device-Id': device || `load-device-${user.id}`,
    },
    body: body ? JSON.stringify(body) : undefined,
  });
  const json = await res.json().catch(() => ({}));
  return { status: res.status, ms: performance.now() - t, json };
}

const seed = (n, prefix) =>
  JSON.parse(execFileSync('php', [path.join(HERE, 'seed.php'), String(n), prefix], { encoding: 'utf8', maxBuffer: 1 << 24 }));

function stats(rs) {
  const ms = rs.map((r) => r.ms).sort((a, b) => a - b);
  const q = (p) => Math.round(ms[Math.min(ms.length - 1, Math.floor(p * ms.length))]);
  const codes = {};
  for (const r of rs) {
    const k = r.status >= 400 ? `${r.status} ${r.json.code ?? r.json.error?.code ?? ''}`.trim() : String(r.status);
    codes[k] = (codes[k] || 0) + 1;
  }
  return { n: rs.length, p50: q(0.5), p95: q(0.95), max: Math.round(ms[ms.length - 1]), codes };
}

function db(sql) {
  const secrets = Object.fromEntries(
    fs.readFileSync(path.join(process.env.LOAD_STATE_DIR || path.join(HERE, '.state'), 'secrets.env'), 'utf8')
      .trim().split('\n').map((l) => l.split('=')),
  );
  return execFileSync('docker', ['exec', 'gocha-load-mariadb', 'mariadb', '-uroot', `-p${secrets.DB_PASS}`, 'gocha_load', '-N', '-e', sql], {
    encoding: 'utf8',
  }).trim();
}

async function main() {
  const out = {};
  // 0. Baseline: one call at a time (start, accept, leave), to separate service time from queueing.
  const base = seed(2 * 10, 'base');
  const seq = { start: [], accept: [], leave: [], health: [] };
  for (let i = 0; i < 10; i++) {
    const [a, b] = [base[2 * i], base[2 * i + 1]];
    const c = await req(a, 'POST', '/api/conversations', { participantUserId: b.id });
    const s = await req(a, 'POST', `/api/conversations/${c.json.conversation.id}/calls`, { kind: 'video' });
    seq.start.push(s);
    seq.accept.push(await req(b, 'POST', `/api/calls/${s.json.call.id}/accept`));
    seq.leave.push(await req(a, 'POST', `/api/calls/${s.json.call.id}/leave`));
    seq.health.push(await req(a, 'GET', '/api/health'));
  }
  out.sequential = Object.fromEntries(Object.entries(seq).map(([k, v]) => [k, stats(v)]));
  // A. CALLS 1:1 calls start at the same moment, each in its own chat.
  const users = seed(CALLS * 2, 'srv');
  const pairs = [];
  for (let i = 0; i < CALLS; i++) pairs.push([users[2 * i], users[2 * i + 1]]);
  const convs = await Promise.all(
    pairs.map(([a, b]) => req(a, 'POST', '/api/conversations', { participantUserId: b.id })),
  );
  const starts = await Promise.all(
    pairs.map(([a], i) => req(a, 'POST', `/api/conversations/${convs[i].json.conversation.id}/calls`, { kind: 'video' })),
  );
  out.start = stats(starts);
  const callIds = starts.map((r) => r.json.call?.id);
  // B. Every callee accepts at once.
  const accepts = await Promise.all(pairs.map(([, b], i) => req(b, 'POST', `/api/calls/${callIds[i]}/accept`)));
  out.accept = stats(accepts);
  // C. Token refresh (reconnect path) for everyone at once.
  const tokens = await Promise.all(pairs.flatMap(([a, b], i) => [a, b].map((u) => req(u, 'POST', `/api/calls/${callIds[i]}/token`))));
  out.token = stats(tokens);
  // D. Both sides hang up at once: 2 x CALLS leaves racing on the same rows.
  const leaves = await Promise.all(pairs.flatMap(([a, b], i) => [a, b].map((u) => req(u, 'POST', `/api/calls/${callIds[i]}/leave`))));
  out.leave = stats(leaves);
  const ids = callIds.filter(Boolean).join(',');
  out.afterPairs = {
    ended: db(`select count(*) from calls where id in (${ids}) and state='ended'`),
    stillLive: db(`select count(*) from calls where id in (${ids}) and active_conversation_id is not null`),
    activeUsers: db(`select count(*) from call_participants where call_id in (${ids}) and active_user_id is not null`),
    callLogMessages: db(`select count(*) from messages where type='call' and conversation_id in (select conversation_id from calls where id in (${ids}))`),
  };

  // E. Glare: GLARE members of one group press call at the same moment. One call, the rest join it.
  const g = seed(GLARE, 'glare');
  const gc = await req(g[0], 'POST', '/api/conversations', { type: 'group', name: 'Glare', participantUserIds: g.slice(1).map((u) => u.id) });
  const glare = await Promise.all(g.map((u) => req(u, 'POST', `/api/conversations/${gc.json.conversation.id}/calls`, { kind: 'audio' })));
  out.glare = stats(glare);
  out.glare.distinctCallIds = new Set(glare.map((r) => r.json.call?.id ?? r.json.callId ?? r.json.error?.callId).filter(Boolean)).size;
  const gCall = glare.find((r) => r.status === 201)?.json.call?.id;
  if (gCall) await Promise.all(g.map((u) => req(u, 'POST', `/api/calls/${gCall}/leave`)));

  // F. A GROUP-person group call: one start, everyone else accepts at once (the cap check runs under the lock).
  const m = seed(GROUP, 'grp');
  const members = m;
  const conv = await req(members[0], 'POST', '/api/conversations', {
    type: 'group', name: 'Group load', participantUserIds: members.slice(1).map((u) => u.id),
  });
  const gs = await req(members[0], 'POST', `/api/conversations/${conv.json.conversation.id}/calls`, { kind: 'video' });
  out.groupStart = { status: gs.status, ms: Math.round(gs.ms), code: gs.json.code ?? gs.json.error?.code };
  const groupId = gs.json.call?.id;
  if (groupId) {
    const ga = await Promise.all(members.slice(1).map((u) => req(u, 'POST', `/api/calls/${groupId}/accept`)));
    out.groupAccept = stats(ga);
    out.groupAccepted = db(`select count(*) from call_participants where call_id=${groupId} and state='accepted'`);
    const gl = await Promise.all(m.map((u) => req(u, 'POST', `/api/calls/${groupId}/leave`)));
    out.groupLeave = stats(gl);
    out.groupFinal = db(`select state, end_reason from calls where id=${groupId}`);
  }
  out.deadlocksInLog = (() => {
    try {
      const log = fs.readFileSync(path.join(HERE, '../../../app_gocha/storage/logs/laravel.log'), 'utf8');
      return (log.match(/Deadlock|Lock wait timeout/g) || []).length;
    } catch {
      return 0;
    }
  })();
  fs.mkdirSync(path.join(HERE, 'out'), { recursive: true });
  fs.writeFileSync(path.join(HERE, 'out', 'server-load.json'), JSON.stringify(out, null, 1));
  console.log(JSON.stringify(out, null, 1));
}

main().catch((e) => {
  console.error(e);
  process.exit(1);
});
