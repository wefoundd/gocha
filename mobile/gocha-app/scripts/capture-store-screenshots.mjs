#!/usr/bin/env node
/**
 * Capture the store screenshots from the local web build (same UI as native)
 * against a local API seeded with fictional demo data.
 *
 * 1. API (app_gocha/), with a throwaway sqlite .env and no real secrets:
 *      php artisan migrate:fresh --seed --seeder=StoreScreenshotSeeder
 *      php artisan serve --port=8000
 *    The seeder writes storage/app/store-demo/session.json (demo sign-in).
 * 2. App (mobile/gocha-app/):
 *      npm run build:web
 *      npm run capture:store-screenshots
 *
 * Env: GOCHA_API_URL (default http://127.0.0.1:8000), GOCHA_DEMO_SESSION
 * (path to session.json), GOCHA_PLAYWRIGHT (path to a playwright or
 * playwright-core package when it is not installed here), GOCHA_SHOTS_ONLY
 * and GOCHA_DEVICES_ONLY (comma lists of screen names / device ids, for a
 * quick re-shoot).
 *
 * Light mode, English. The web-only Calls placeholder tab is hidden so the tab
 * bar matches the native apps while calls are switched off.
 */
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { createServer, request as httpRequest } from 'node:http';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const distDir = path.join(root, 'web', 'dist');
const storeDir = path.join(root, 'store');
const apiUrl = new URL(process.env.GOCHA_API_URL || 'http://127.0.0.1:8000');
const sessionPath =
  process.env.GOCHA_DEMO_SESSION ||
  path.resolve(root, '..', '..', 'app_gocha', 'storage', 'app', 'store-demo', 'session.json');

/** Store sizes. The viewport times the scale gives the exact pixel size. */
export const DEVICES = [
  {
    id: 'google-play-phone',
    dir: 'google-play/screenshots/phone',
    size: '1080x1920',
    viewport: { width: 360, height: 640 },
    scale: 3,
  },
  {
    id: 'iphone-6.3',
    dir: 'apple-app-store/screenshots/iphone-6.3',
    size: '1206x2622',
    viewport: { width: 402, height: 874 },
    scale: 3,
  },
  {
    id: 'iphone-6.7',
    dir: 'apple-app-store/screenshots/iphone-6.7',
    size: '1290x2796',
    viewport: { width: 430, height: 932 },
    scale: 3,
  },
  {
    id: 'iphone-6.9',
    dir: 'apple-app-store/screenshots/iphone-6.9',
    size: '1320x2868',
    viewport: { width: 440, height: 956 },
    scale: 3,
  },
];

const tab = (name) => `[data-testid="tab-${name}"]`;

/** Each screen starts from a fresh load of the signed-in app. */
export const SCREENS = [
  {
    name: '01-chats',
    title: 'Chat list',
    async open(page) {
      await page.locator(tab('ChatsTab')).click();
      await page.getByText('Maple Street Neighbors').first().waitFor();
    },
  },
  {
    name: '02-group-posts',
    title: 'Group chat with giveaway, poll and ride cards',
    async open(page) {
      await page.getByText('Maple Street Neighbors').first().click();
      await page.getByText('Which day for the block party?').first().waitFor();
      await page.getByText("I'm in").first().waitFor();
      await page.waitForTimeout(800);
      // Show as many cards as fit, whole: from the poll on tall screens, from
      // the giveaway on short ones. Never a card cut at the top.
      for (const text of ['Which day for the block party?', 'Solid wood bookshelf']) {
        await alignCardTop(page, text);
        if (await isFullyVisible(page, "I'm in")) {
          break;
        }
      }
    },
  },
  {
    name: '03-catch-up',
    title: 'Catch Up',
    async open(page) {
      await page.locator(tab('CatchUpTab')).click();
      await page.getByText('Maple Street Neighbors').first().waitFor();
    },
  },
  {
    name: '04-discover',
    title: 'Discover, Around Me',
    async open(page) {
      await page.locator(tab('DiscoverTab')).click();
      await page.getByText('Brookside Running Club').first().waitFor();
    },
  },
  {
    name: '05-status',
    title: 'Status viewer',
    async open(page) {
      await page.getByLabel("View Lena Brooks's status").first().click();
      await page.getByText('Sunday pancakes are back').first().waitFor();
    },
  },
  {
    name: '06-profile-card',
    title: 'Profile card (shared link page)',
    path: (session) => `/c/${session.profileCardSlug}`,
    async open(page) {
      await page.getByText('Fernhill Studio').first().waitFor();
    },
  },
];

/** Scrolls the message list so the card holding `text` (with its sender name) starts at the top. */
async function alignCardTop(page, text) {
  await page.getByText(text).first().evaluate((node) => {
    let scroller = node.parentElement;
    while (scroller && !(scroller.scrollHeight > scroller.clientHeight && /(auto|scroll)/.test(getComputedStyle(scroller).overflowY))) {
      scroller = scroller.parentElement;
    }
    if (!scroller) return;
    const delta = node.getBoundingClientRect().top - scroller.getBoundingClientRect().top;
    // Room for the sender name above the card and the card padding.
    scroller.scrollTop += delta - 64;
  });
  await page.waitForTimeout(300);
}

async function isFullyVisible(page, text) {
  const box = await page.getByText(text).first().boundingBox();
  const viewport = page.viewportSize();
  // The composer takes the last ~70 CSS px.
  return Boolean(box && viewport && box.y >= 0 && box.y + box.height <= viewport.height - 70);
}

const MIME = {
  '.html': 'text/html',
  '.js': 'text/javascript',
  '.mjs': 'text/javascript',
  '.css': 'text/css',
  '.json': 'application/json',
  '.svg': 'image/svg+xml',
  '.png': 'image/png',
  '.jpg': 'image/jpeg',
  '.jpeg': 'image/jpeg',
  '.webp': 'image/webp',
  '.ttf': 'font/ttf',
  '.woff': 'font/woff',
  '.woff2': 'font/woff2',
  '.ico': 'image/x-icon',
};

const PROXIED = ['/api/', '/sanctum/', '/storage/', '/broadcasting/'];

function proxy(req, res) {
  const upstream = httpRequest(
    {
      hostname: apiUrl.hostname,
      port: apiUrl.port || 80,
      path: req.url,
      method: req.method,
      headers: { ...req.headers, host: apiUrl.host },
    },
    (upstreamRes) => {
      res.writeHead(upstreamRes.statusCode ?? 502, upstreamRes.headers);
      upstreamRes.pipe(res);
    },
  );
  upstream.on('error', (error) => {
    res.writeHead(502);
    res.end(String(error));
  });
  req.pipe(upstream);
}

async function startServer() {
  const server = createServer(async (req, res) => {
    const url = new URL(req.url ?? '/', 'http://localhost');
    if (PROXIED.some((prefix) => url.pathname.startsWith(prefix))) {
      proxy(req, res);
      return;
    }
    const filePath = path.join(distDir, url.pathname === '/' ? 'index.html' : url.pathname);
    if (!filePath.startsWith(distDir)) {
      res.writeHead(403);
      res.end('Forbidden');
      return;
    }
    try {
      const body = await readFile(filePath);
      res.writeHead(200, { 'Content-Type': MIME[path.extname(filePath)] ?? 'application/octet-stream' });
      res.end(body);
    } catch {
      res.writeHead(200, { 'Content-Type': 'text/html' });
      res.end(await readFile(path.join(distDir, 'index.html')));
    }
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  return { server, baseUrl: `http://127.0.0.1:${server.address().port}` };
}

async function loadPlaywright() {
  const candidates = [];
  if (process.env.GOCHA_PLAYWRIGHT) {
    const dir = path.resolve(process.env.GOCHA_PLAYWRIGHT);
    candidates.push(pathToFileURL(path.join(dir, 'index.mjs')).href, pathToFileURL(path.join(dir, 'index.js')).href);
  }
  candidates.push('playwright', 'playwright-core');
  for (const candidate of candidates) {
    try {
      const mod = await import(candidate);
      return mod.chromium ? mod : mod.default;
    } catch {
      // try the next one
    }
  }
  console.error('Playwright not found. Install it, or set GOCHA_PLAYWRIGHT to a playwright(-core) package folder.');
  process.exit(1);
}

/** Play feature graphic, 1024x500: brand blue, logo, name and subtitle. */
async function renderFeatureGraphic(browser) {
  const logo = (await readFile(path.join(root, 'assets', 'branding', 'Logo.jpeg'))).toString('base64');
  const subtitle = (
    await readFile(path.join(storeDir, 'apple-app-store', 'metadata', 'en-US', 'subtitle.txt'), 'utf8')
  ).trim();
  const page = await browser.newPage({ viewport: { width: 1024, height: 500 }, deviceScaleFactor: 1 });
  await page.setContent(`<!DOCTYPE html><html><body style="margin:0">
    <div style="width:1024px;height:500px;box-sizing:border-box;padding:0 96px;display:flex;align-items:center;gap:64px;
      background:#1B00D8;font-family:-apple-system,'SF Pro Display','Helvetica Neue',Arial,sans-serif;">
      <img src="data:image/jpeg;base64,${logo}" style="width:240px;height:240px;border-radius:54px;
        box-shadow:0 18px 48px rgba(0,0,0,.28)"/>
      <div>
        <div style="color:#fff;font-size:112px;font-weight:700;letter-spacing:-2px;line-height:1">Gocha</div>
        <div style="color:#DCD8FF;font-size:34px;font-weight:500;margin-top:20px;white-space:nowrap">${subtitle}</div>
      </div>
    </div></body></html>`);
  await page.screenshot({ path: path.join(storeDir, 'google-play', 'graphics', 'feature-graphic.png') });
  await page.close();
  console.log('google-play feature-graphic 1024x500');
}

async function main() {
  const session = JSON.parse(await readFile(sessionPath, 'utf8'));
  const { account, deviceToken } = session;
  const storedAccounts = JSON.stringify([
    {
      userId: account.id,
      label: account.label,
      displayName: account.displayName,
      avatarUrl: account.avatarUrl,
      deviceToken,
      primaryLoginChannel: account.primaryLoginChannel,
    },
  ]);

  const only = (process.env.GOCHA_SHOTS_ONLY || '').split(',').filter(Boolean);
  const screens = only.length ? SCREENS.filter((s) => only.includes(s.name)) : SCREENS;
  const onlyDevices = (process.env.GOCHA_DEVICES_ONLY || '').split(',').filter(Boolean);
  const devices = onlyDevices.length ? DEVICES.filter((d) => onlyDevices.includes(d.id)) : DEVICES;

  const playwright = await loadPlaywright();
  const { server, baseUrl } = await startServer();
  const browser = await playwright.chromium.launch();

  try {
    if ((!only.length && !onlyDevices.length) || only.includes('feature-graphic')) {
      await renderFeatureGraphic(browser);
    }
    for (const device of devices) {
      const outDir = path.join(storeDir, device.dir);
      await mkdir(outDir, { recursive: true });
      const context = await browser.newContext({
        viewport: device.viewport,
        deviceScaleFactor: device.scale,
        colorScheme: 'light',
        locale: 'en-US',
        timezoneId: 'UTC',
        isMobile: true,
        hasTouch: true,
      });
      await context.addInitScript(
        ({ accounts, activeId }) => {
          localStorage.setItem('gocha.accounts.v1', accounts);
          localStorage.setItem('gocha.accounts.active.v1', String(activeId));
          localStorage.setItem('gocha.theme.mode.v1', 'light');
        },
        { accounts: storedAccounts, activeId: account.id },
      );
      await context.addInitScript(() => {
        const style = document.createElement('style');
        // Calls are off: native shows no Calls tab, so neither do the shots.
        style.textContent = '[data-testid="tab-CallsTab"]{display:none !important}';
        document.addEventListener('DOMContentLoaded', () => document.head.appendChild(style));
      });

      const shoot = async (screen) => {
        const page = await context.newPage();
        try {
          await page.clock.setFixedTime(new Date(session.now));
          // Looking must not change the data: no read receipts, no status views.
          await page.route(/\/api\/(conversations\/\d+\/read|statuses\/\d+\/view)$/, (route) =>
            route.fulfill({ status: 200, contentType: 'application/json', body: '{"ok":true}' }),
          );
          await page.goto(`${baseUrl}${screen.path ? screen.path(session) : '/'}`, {
            waitUntil: 'networkidle',
            timeout: 60000,
          });
          if (!screen.path) {
            await page.locator(tab('ChatsTab')).waitFor({ timeout: 30000 });
          }
          await screen.open(page);
          await page.waitForLoadState('networkidle');
          await page.waitForTimeout(1200);
          const file = path.join(outDir, `${screen.name}.png`);
          await page.screenshot({ path: file, fullPage: false });
          console.log(`${device.id} ${device.size} ${screen.name}`);
        } finally {
          await page.close();
        }
      };

      for (const screen of screens) {
        // The local API allows 60 requests a minute per user; a fresh app load
        // makes several. On a failure wait for the window to reset and retry.
        for (let attempt = 1; ; attempt++) {
          try {
            await shoot(screen);
            break;
          } catch (error) {
            if (attempt >= 3) throw error;
            console.log(`${device.id} ${screen.name}: retry ${attempt} (${String(error.message).split('\n')[0]})`);
            await new Promise((resolve) => setTimeout(resolve, 65000));
          }
        }
      }
      await context.close();
    }
  } finally {
    await browser.close();
    server.close();
  }

  if (only.length || onlyDevices.length) {
    return; // A partial re-shoot keeps the manifest of the last full run.
  }
  await writeFile(
    path.join(storeDir, 'screenshots-manifest.json'),
    `${JSON.stringify(
      {
        capturedAt: new Date().toISOString(),
        source: 'Local web build + local API seeded by StoreScreenshotSeeder (fictional demo data), light mode, en-US',
        devices: DEVICES.map(({ id, dir, size }) => ({ id, dir: `store/${dir}`, size })),
        screens: SCREENS.map(({ name, title }) => ({ name, title })),
      },
      null,
      2,
    )}\n`,
  );
}

main().catch((error) => {
  console.error(error);
  process.exit(1);
});
