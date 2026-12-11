import { userChannelName, type RealtimeConfig } from './realtimeConfig';

/**
 * One socket for one signed-in account (docs/design/realtime.md, section 6).
 *
 * It subscribes to `private-user.{id}` only and reports two things: events,
 * and whether it is `live` (connected and subscribed). Everything else in the
 * app treats "not live" as "use polling".
 *
 * Session rule (.cursor/rules/auth-session-stability.mdc): nothing in here can
 * sign the user out. A refused connection or a 401/403/429 from channel auth
 * only means "not live"; it is retried with backoff and the session is left
 * alone. Only `/api/me` decides whether the session is still valid.
 */

export type RealtimeStatus = 'idle' | 'connecting' | 'live' | 'down';

export type ChannelAuth = { auth: string; channel_data?: string };
export type AuthorizeChannel = (socketId: string, channelName: string) => Promise<ChannelAuth>;

/** The part of a Pusher-protocol client this module uses (pusher-js fits it). */
export interface RealtimeChannel {
  bind(event: string, callback: (data: unknown) => void): unknown;
  bind_global(callback: (event: string, data: unknown) => void): unknown;
  unbind_all(): unknown;
}
export interface RealtimeClient {
  connection: {
    state: string;
    bind(event: string, callback: (data: any) => void): unknown;
  };
  subscribe(channelName: string): RealtimeChannel;
  unsubscribe(channelName: string): void;
  connect(): void;
  disconnect(): void;
}
export type CreateRealtimeClient = (
  config: RealtimeConfig,
  authorize: AuthorizeChannel,
) => RealtimeClient;

export const REALTIME_EVENTS = [
  'message.created',
  'message.updated',
  'message.deleted',
  'conversation.updated',
  'typing',
  'receipt',
] as const;
export type RealtimeEventName = (typeof REALTIME_EVENTS)[number];

/** Call signalling on the same channel (1B-02); handed to the call engine. */
export const CALL_EVENT_PREFIX = 'call.';

const BACKOFF_BASE_MS = 2_000;
const BACKOFF_MAX_MS = 60_000;
/** A connection that stays live this long counts as stable and resets the backoff. */
export const STABLE_AFTER_MS = 30_000;

/** Exponential backoff with jitter: half of the step is fixed, half is random. */
export function retryDelayMs(attempt: number, random: () => number = Math.random): number {
  const step = Math.min(BACKOFF_MAX_MS, BACKOFF_BASE_MS * 2 ** Math.min(attempt, 10));
  return Math.round(step / 2 + (step / 2) * random());
}

export type UserSocketOptions = {
  config: RealtimeConfig;
  userId: number;
  authorize: AuthorizeChannel;
  createClient: CreateRealtimeClient;
  onEvent: (event: RealtimeEventName, payload: unknown) => void;
  /** `call.*` events. Optional: without it they are ignored. */
  onCallEvent?: (event: string, payload: unknown) => void;
  onStatus: (status: RealtimeStatus) => void;
  random?: () => number;
};

export class UserSocket {
  private client: RealtimeClient | null = null;
  private channel: RealtimeChannel | null = null;
  private status: RealtimeStatus = 'idle';
  /** False while paused (app in the background) or stopped. */
  private wanted = false;
  private stopped = false;
  private connectAttempt = 0;
  private subscribeAttempt = 0;
  private connectTimer: ReturnType<typeof setTimeout> | null = null;
  private subscribeTimer: ReturnType<typeof setTimeout> | null = null;
  private stableTimer: ReturnType<typeof setTimeout> | null = null;
  /** True from `connected` until the connection is lost. */
  private connected = false;
  /** True once the current connection has been live for STABLE_AFTER_MS. */
  private stable = false;
  private readonly channelName: string;

  constructor(private readonly options: UserSocketOptions) {
    this.channelName = userChannelName(options.userId);
  }

  getStatus(): RealtimeStatus {
    return this.status;
  }

  start(): void {
    if (this.stopped || this.client) {
      return;
    }
    this.wanted = true;
    this.setStatus('connecting');
    try {
      const client = this.options.createClient(this.options.config, this.options.authorize);
      this.client = client;
      client.connection.bind('state_change', (change: { current?: string }) => {
        this.onConnectionState(String(change?.current ?? ''));
      });
      // Reported by the socket library; never fatal and never a session matter.
      client.connection.bind('error', () => undefined);
      this.subscribe();
    } catch {
      // No socket on this device (or a bad config): stay on polling.
      this.client = null;
      this.setStatus('down');
    }
  }

  /** App went to the background: close the socket and stop retrying. */
  pause(): void {
    if (this.stopped || !this.wanted) {
      return;
    }
    this.wanted = false;
    this.clearTimers();
    this.setStatus('idle');
    this.safely(() => this.client?.disconnect());
  }

  /** App is in front again, or the network came back: connect now. */
  resume(): void {
    if (this.stopped || !this.client) {
      return;
    }
    this.wanted = true;
    if (this.status === 'live') {
      return;
    }
    this.clearConnectTimer();
    this.connectAttempt = 0;
    const state = this.client.connection.state;
    if (state !== 'connected' && state !== 'connecting') {
      this.setStatus('connecting');
      this.safely(() => this.client?.connect());
    }
  }

  /** Account switched or signed out: close for good. */
  stop(): void {
    if (this.stopped) {
      return;
    }
    this.stopped = true;
    this.wanted = false;
    this.clearTimers();
    this.safely(() => this.channel?.unbind_all());
    this.safely(() => this.client?.unsubscribe(this.channelName));
    this.safely(() => this.client?.disconnect());
    this.channel = null;
    this.setStatus('idle');
  }

  private subscribe(): void {
    const client = this.client;
    if (!client || this.stopped) {
      return;
    }
    this.safely(() => this.channel?.unbind_all());
    const channel = client.subscribe(this.channelName);
    this.channel = channel;
    channel.bind('pusher:subscription_succeeded', () => {
      if (this.channel !== channel || this.stopped) {
        return;
      }
      if (client.connection.state === 'connected') {
        this.startStableTimer();
        // Report every (re)subscription, even from `live`: each one is a new
        // connection and needs a catch-up.
        this.status = 'live';
        this.options.onStatus('live');
      }
    });
    channel.bind('pusher:subscription_error', () => {
      if (this.channel !== channel || this.stopped) {
        return;
      }
      // Channel auth failed (401, 403, 429, network). Not live; try again later.
        this.setStatus('down');
      this.scheduleResubscribe();
    });
    channel.bind_global((event, payload) => {
      if (this.channel !== channel || this.stopped) {
        return;
      }
      if ((REALTIME_EVENTS as readonly string[]).includes(event)) {
        this.options.onEvent(event as RealtimeEventName, payload);
      } else if (event.startsWith(CALL_EVENT_PREFIX)) {
        this.options.onCallEvent?.(event, payload);
      }
    });
  }

  private scheduleResubscribe(): void {
    if (!this.wanted || this.subscribeTimer) {
      return;
    }
    const delay = retryDelayMs(this.subscribeAttempt++, this.options.random);
    this.subscribeTimer = setTimeout(() => {
      this.subscribeTimer = null;
      if (!this.wanted || !this.client) {
        return;
      }
      this.safely(() => this.client?.unsubscribe(this.channelName));
      this.safely(() => this.subscribe());
    }, delay);
  }

  private onConnectionState(state: string): void {
    if (this.stopped) {
      return;
    }
    if (state === 'connected') {
      this.connected = true;
      this.stable = false;
      // Live once the channel subscription is confirmed on this connection.
      if (this.status !== 'live') {
        this.setStatus('connecting');
      }
      return;
    }

    // The connection was lost. One that had not yet proved stable keeps the
    // backoff it had, so a server that accepts and then drops is retried ever
    // more slowly instead of every second or two.
    const droppedEarly = this.connected && !this.stable;
    this.connected = false;
    this.stable = false;
    this.clearStableTimer();

    if (!this.wanted) {
      return;
    }
    if (droppedEarly) {
      this.setStatus('down');
      this.scheduleReconnect();
      return;
    }
    if (state === 'connecting' || state === 'initialized') {
      // The library's own quick retries after a drop.
      this.setStatus('connecting');
      return;
    }
    // unavailable, failed or disconnected: take over with a growing, jittered delay.
    this.setStatus('down');
    this.scheduleReconnect();
  }

  private scheduleReconnect(): void {
    if (this.connectTimer) {
      return;
    }
    const delay = retryDelayMs(this.connectAttempt++, this.options.random);
    this.connectTimer = setTimeout(() => {
      this.connectTimer = null;
      if (!this.wanted || !this.client) {
        return;
      }
      this.setStatus('connecting');
      this.safely(() => this.client?.connect());
    }, delay);
    // Stop the library's own fast retries; the timer above decides when to try again.
    this.safely(() => this.client?.disconnect());
  }

  private setStatus(status: RealtimeStatus): void {
    if (this.status === status) {
      return;
    }
    this.status = status;
    this.options.onStatus(status);
  }

  private startStableTimer(): void {
    this.clearStableTimer();
    this.stableTimer = setTimeout(() => {
      this.stableTimer = null;
      if (this.status === 'live') {
        this.stable = true;
        this.connectAttempt = 0;
        this.subscribeAttempt = 0;
      }
    }, STABLE_AFTER_MS);
  }

  private clearStableTimer(): void {
    if (this.stableTimer) {
      clearTimeout(this.stableTimer);
      this.stableTimer = null;
    }
  }

  private clearConnectTimer(): void {
    if (this.connectTimer) {
      clearTimeout(this.connectTimer);
      this.connectTimer = null;
    }
  }

  private clearTimers(): void {
    this.clearConnectTimer();
    this.clearStableTimer();
    if (this.subscribeTimer) {
      clearTimeout(this.subscribeTimer);
      this.subscribeTimer = null;
    }
  }

  private safely(action: () => void): void {
    try {
      action();
    } catch {
      // A socket library error must never escape into the app.
    }
  }
}
