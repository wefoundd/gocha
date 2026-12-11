// 1B-10: print markdown tables from out/*.json (steady runs). Usage: node report.mjs [prefix]
import fs from 'node:fs';
import path from 'node:path';

const OUT = path.join(path.dirname(new URL(import.meta.url).pathname), 'out');
const prefix = process.argv[2] || '';
const r1 = (x, d = 0) => (x == null || Number.isNaN(x) ? '–' : Number(x).toFixed(d));
const pct = (x) => (x == null ? '–' : `${(x * 100).toFixed(1)}%`);
const med = (xs) => {
  const v = xs.filter((x) => x != null).sort((a, b) => a - b);
  return v.length ? v[Math.floor((v.length - 1) / 2)] : null;
};
const min = (xs) => (xs.filter((x) => x != null).length ? Math.min(...xs.filter((x) => x != null)) : null);
const max = (xs) => (xs.filter((x) => x != null).length ? Math.max(...xs.filter((x) => x != null)) : null);

const rows = fs
  .readdirSync(OUT)
  .filter((f) => f.endsWith('.json') && f.startsWith(prefix) && f !== 'server-load.json')
  .map((f) => JSON.parse(fs.readFileSync(path.join(OUT, f), 'utf8')))
  .filter((r) => r.participants);

console.log(
  '| run | n | busy before | host CPU | SFU CPU | connect med/max ms | first media med/max ms | videos in (min) | fps med/min | height med | video loss med | freeze s max | audio in (min) | audio loss med/max | conceal max | RTT med ms | send limit |',
);
console.log('|' + ' --- |'.repeat(17));
for (const r of rows) {
  const ps = r.participants.filter((p) => !p.error);
  const j = r.joins;
  console.log(
    `| ${r.tag} | ${r.n} | ${r1(r.busyBefore * 100)}% | ${r1(r.hostCpu * 100)}% | ${(r.sfu || '').split(' ')[0]} | ${r1(med(j.map((x) => x.connectMs)))}/${r1(max(j.map((x) => x.connectMs)))} | ${r1(med(j.map((x) => x.firstMediaMs)))}/${r1(max(j.map((x) => x.firstMediaMs)))} | ${min(ps.map((p) => p.videoIn))} | ${r1(med(ps.map((p) => p.fps)), 1)}/${r1(min(ps.map((p) => p.minFps)), 1)} | ${r1(med(ps.map((p) => p.height)))} | ${pct(med(ps.map((p) => p.videoLoss)))} | ${r1(max(ps.map((p) => p.freezeS)), 1)} | ${min(ps.map((p) => p.audioIn))} | ${pct(med(ps.map((p) => p.audioLoss)))}/${pct(max(ps.map((p) => p.audioLoss)))} | ${pct(max(ps.map((p) => p.concealment)))} | ${r1(med(ps.map((p) => p.rttMs)))} | ${[...new Set(ps.map((p) => p.sendLimit))].join(' ')} |`,
  );
}

// 1:1 runs: one row per side (participant 1 is the one on the bad link when --via one).
const pairs = rows.filter((r) => r.n === 2);
if (pairs.length) {
  console.log(
    '\n| run | side | connect ms | first media ms | fps in | height in | video loss in | freeze s | audio loss in | conceal | RTT ms | send limit | send height | poor shown |',
  );
  console.log('|' + ' --- |'.repeat(14));
  for (const r of pairs) {
    r.participants.forEach((p, i) => {
      const side = r.via === 'one' ? (i === 1 ? 'bad link' : 'good link') : `p${i}`;
      console.log(
        `| ${r.tag} | ${side} | ${r1(r.joins[i].connectMs)} | ${r1(r.joins[i].firstMediaMs)} | ${r1(p.fps, 1)} | ${r1(p.height)} | ${pct(p.videoLoss)} | ${r1(p.freezeS, 1)} | ${pct(p.audioLoss)} | ${pct(p.concealment)} | ${r1(p.rttMs)} | ${p.sendLimit} | ${p.sendHeight} | ${r.flags?.[i]?.poor ? 'yes' : 'no'} |`,
      );
    });
  }
}
