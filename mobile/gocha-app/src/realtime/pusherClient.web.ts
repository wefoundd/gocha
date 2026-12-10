import { pusherOptions } from './pusherOptions';
import type { CreateRealtimeClient } from './userSocket';

/**
 * Web: the browser build of pusher-js. Imported on first use, so it is a
 * separate chunk that a browser with realtime switched off never downloads.
 */
export async function loadPusherClient(): Promise<CreateRealtimeClient> {
  const loaded = await import('pusher-js');
  const Pusher = loaded.default;
  return (config, authorize) => new Pusher(config.key, pusherOptions(config, authorize));
}
