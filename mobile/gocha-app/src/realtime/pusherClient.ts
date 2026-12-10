import { pusherOptions } from './pusherOptions';
import type { CreateRealtimeClient } from './userSocket';

/**
 * iOS and Android: the pusher-js build without DOM or native-module needs.
 *
 * pusher-js's own "react-native" build requires the native module
 * `@react-native-community/netinfo`, which it only uses to pause its retry
 * loop while offline. `UserSocket` runs the retries itself, so the plain build
 * (published as `pusher-js/worker`: global `WebSocket`, no DOM) is enough and
 * adds nothing to the native projects.
 *
 * Loaded on first use, so an app with realtime switched off never runs it.
 * React Native's WebSocket sends an `Origin` header derived from the socket
 * URL (`https://<host>`), which is what Reverb's allowed-origins check needs.
 */
export const createPusherClient: CreateRealtimeClient = (config, authorize) => {
  // eslint-disable-next-line @typescript-eslint/no-require-imports
  const loaded = require('pusher-js/worker');
  const Pusher: typeof import('pusher-js').default = loaded.default ?? loaded;
  return new Pusher(config.key, pusherOptions(config, authorize));
};
