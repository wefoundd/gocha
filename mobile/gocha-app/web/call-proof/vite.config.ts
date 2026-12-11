import path from 'node:path';
import { mergeConfig } from 'vite';

import appConfig from '../../vite.config';

/**
 * Builds the call proof page (main.ts) with the app's own Vite config: the
 * same aliases, the same lazy chunks, the same worker handling. Never part of
 * `npm run build:web`. See spikes/calls/README.md, "App call proof".
 */
const here = __dirname;
const api = process.env.PROOF_API || 'http://127.0.0.1:8000';

export default mergeConfig(appConfig, {
  root: here,
  publicDir: false,
  build: {
    outDir: path.resolve(here, 'dist'),
    emptyOutDir: true,
    rollupOptions: { input: path.resolve(here, 'index.html') },
  },
  preview: {
    port: 4317,
    strictPort: true,
    proxy: { '/api': api, '/sanctum': api },
  },
});
