import Pusher from 'pusher-js';

import { pusherOptions } from './pusherOptions';
import type { CreateRealtimeClient } from './userSocket';

/** Web: the browser build of pusher-js. */
export const createPusherClient: CreateRealtimeClient = (config, authorize) =>
  new Pusher(config.key, pusherOptions(config, authorize));
