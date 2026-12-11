// Serves the real web build and proxies /api, /sanctum and /broadcasting to the local API,
// so the app runs same-origin as on app.gocha.ai. Usage: node webserve.mjs <dist> <port> <apiPort>
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import zlib from 'node:zlib';

const [dist, port, apiPort] = process.argv.slice(2);
const types = {
  '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json',
  '.jpeg': 'image/jpeg', '.jpg': 'image/jpeg', '.png': 'image/png', '.svg': 'image/svg+xml',
  '.ttf': 'font/ttf', '.woff2': 'font/woff2', '.wasm': 'application/wasm',
};
const gz = new Map();
const agent = new http.Agent({ keepAlive: true, maxSockets: 64 });

http
  .createServer((req, res) => {
    if (/^\/(api|sanctum|broadcasting)\//.test(req.url)) {
      const upstream = http.request(
        { host: '127.0.0.1', port: apiPort, path: req.url, method: req.method, headers: req.headers, agent },
        (r) => {
          res.writeHead(r.statusCode, r.headers);
          r.pipe(res);
        },
      );
      upstream.on('error', () => {
        res.writeHead(502);
        res.end();
      });
      req.pipe(upstream);
      return;
    }
    const clean = decodeURIComponent(req.url.split('?')[0]);
    let file = path.join(dist, clean);
    if (!file.startsWith(dist) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) {
      file = path.join(dist, 'index.html'); // SPA fallback
    }
    const type = types[path.extname(file)] || 'application/octet-stream';
    // gzip text like production nginx, so a capped link loads the call SDK chunk at a real size.
    if (/text|json/.test(type) && /gzip/.test(req.headers['accept-encoding'] || '')) {
      if (!gz.has(file)) gz.set(file, zlib.gzipSync(fs.readFileSync(file)));
      res.writeHead(200, { 'content-type': type, 'content-encoding': 'gzip' });
      res.end(gz.get(file));
      return;
    }
    res.writeHead(200, { 'content-type': type });
    fs.createReadStream(file).pipe(res);
  })
  .listen(Number(port), '127.0.0.1');
