/**
 * Where the realtime socket is (Laravel Reverb, Pusher protocol).
 *
 * The app does not carry these values: the server publishes them in
 * `GET /api/meta` under `realtime` once its socket server is running
 * (docs/design/realtime.md). Until then the field is null, realtime is off and
 * the app polls exactly as before. The key is a public identifier, not a secret.
 */
export type RealtimeConfig = {
  key: string;
  host: string;
  port: number;
  scheme: 'http' | 'https';
  /** Path prefix in front of `/app/{key}`: `/ws` in production, empty locally. */
  path: string;
};

/** Null when realtime is not configured, or the value is not usable. */
export function parseRealtimeConfig(raw: unknown): RealtimeConfig | null {
  if (!raw || typeof raw !== 'object') {
    return null;
  }
  const value = raw as Record<string, unknown>;
  const key = typeof value.key === 'string' ? value.key.trim() : '';
  const host = typeof value.host === 'string' ? value.host.trim() : '';
  if (!key || !host) {
    return null;
  }
  const scheme = value.scheme === 'http' ? 'http' : 'https';
  const port = Number(value.port);
  const path = typeof value.path === 'string' ? value.path.trim().replace(/\/+$/, '') : '';
  return {
    key,
    host,
    port: Number.isInteger(port) && port > 0 ? port : scheme === 'https' ? 443 : 80,
    scheme,
    path: path && !path.startsWith('/') ? `/${path}` : path,
  };
}

/** The one channel an account may subscribe to. */
export function userChannelName(userId: number): string {
  return `private-user.${userId}`;
}
