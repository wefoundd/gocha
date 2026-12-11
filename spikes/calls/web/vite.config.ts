import { defineConfig } from 'vite';

// Same Vite major as mobile/gocha-app (^5.4.11). No aliases needed: livekit-client is a plain web package.
export default defineConfig({
  server: { port: 5199, strictPort: true },
  preview: { port: 5199, strictPort: true },
});
