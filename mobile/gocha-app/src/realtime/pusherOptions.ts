import type { Options } from 'pusher-js';

import type { RealtimeConfig } from './realtimeConfig';
import type { AuthorizeChannel } from './userSocket';

/** pusher-js options for a self-hosted Reverb server. */
export function pusherOptions(config: RealtimeConfig, authorize: AuthorizeChannel): Options {
  return {
    // Required by pusher-js; unused because the host is given.
    cluster: 'gocha',
    wsHost: config.host,
    wsPort: config.port,
    wssPort: config.port,
    wsPath: config.path,
    forceTLS: config.scheme === 'https',
    // Websocket only: no HTTP fallbacks, which Reverb does not serve.
    enabledTransports: ['ws', 'wss'],
    enableStats: false,
    // How long the library retries by itself before UserSocket takes over.
    unavailableTimeout: 5_000,
    channelAuthorization: {
      customHandler: (params, callback) => {
        authorize(params.socketId, params.channelName).then(
          (data) => callback(null, data),
          (error: unknown) =>
            callback(error instanceof Error ? error : new Error('Channel auth failed.'), null),
        );
      },
    },
  };
}
