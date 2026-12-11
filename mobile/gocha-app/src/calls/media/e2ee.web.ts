import type * as LiveKit from 'livekit-client';
// Vite builds the worker as its own file; it is fetched when `new E2eeWorker()` runs.
import E2eeWorker from 'livekit-client/e2ee-worker?worker';

import type { CallE2ee } from '../types';
import type { E2eeSetup } from './livekitMedia';

/**
 * Web: shared-key end-to-end media encryption for one room
 * (docs/design/calls.md section 4). Imported only when an encrypted call
 * connects (`loadCallMedia.web.ts`), so this chunk and the worker (about
 * 100 KB) are never fetched for a plain call.
 *
 * Throws when the browser cannot encrypt (no encoded transform support); the
 * caller then leaves the call instead of joining in the clear.
 */
export function createWebE2ee(lk: typeof LiveKit, e2ee: CallE2ee, onFatal: () => void): E2eeSetup {
  if (!lk.isE2EESupported() || typeof Worker === 'undefined') {
    throw new Error('This browser cannot encrypt call media.');
  }
  const keyProvider = new lk.ExternalE2EEKeyProvider();
  // One worker per room: it holds that room's keys.
  const worker: Worker = new E2eeWorker();
  // The worker script did not load or crashed: nothing can be encrypted any more.
  worker.addEventListener('error', onFatal);
  let disposed = false;
  return {
    encryption: { keyProvider, worker },
    // The base64 text itself is the shared key (a string: PBKDF2, as the native SDKs do).
    setKey: () => keyProvider.setKey(e2ee.key),
    dispose() {
      if (disposed) return;
      disposed = true;
      worker.removeEventListener('error', onFatal);
      worker.terminate();
    },
  };
}
