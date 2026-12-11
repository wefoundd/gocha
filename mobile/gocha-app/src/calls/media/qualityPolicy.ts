/**
 * Pure decisions behind the call quality signals (no LiveKit import, so tests
 * and the lazy SDK load stay cheap). Used by `livekitMedia.ts`.
 */

// ---- group audio-only fallback: when video may come back -----------------

/** Group calls: how long a weak connection lasts before incoming video stops. */
export const AUDIO_ONLY_AFTER_MS = 4_000;
/** The first "good" wait before video comes back. */
export const VIDEO_BACK_AFTER_MS = 15_000;
/** The wait never grows past this. */
export const VIDEO_BACK_MAX_MS = 120_000;
/**
 * A fallback this soon after video came back means the link is still weak (with video
 * off the local quality reads good, 1B-10 finding 1): the next wait doubles. Video that
 * stays on this long resets it.
 */
export const FALLBACK_REPEAT_WINDOW_MS = 180_000;

export type VideoBackoff = {
  /** How long the connection must read good before video comes back. */
  waitMs: number;
  /** When video last came back after a fallback; null before the first. */
  videoBackAt: number | null;
};

export const INITIAL_VIDEO_BACKOFF: VideoBackoff = { waitMs: VIDEO_BACK_AFTER_MS, videoBackAt: null };

/**
 * The next backoff after the fallback turned on (`audioOnly`) or off (`videoBack`) at `now`.
 * 15 s, then 30 s, 60 s, 120 s while it keeps falling back within the window; 15 s again
 * after video stayed on for the whole window.
 */
export function nextVideoBackoff(state: VideoBackoff, change: 'audioOnly' | 'videoBack', now: number): VideoBackoff {
  if (change === 'videoBack') {
    return { ...state, videoBackAt: now };
  }
  const repeat = state.videoBackAt !== null && now - state.videoBackAt < FALLBACK_REPEAT_WINDOW_MS;
  return {
    ...state,
    waitMs: repeat ? Math.min(state.waitMs * 2, VIDEO_BACK_MAX_MS) : VIDEO_BACK_AFTER_MS,
  };
}

// ---- "Poor connection" from this client's own audio packet loss -----------

/** How often the audio stats are read. */
export const STATS_INTERVAL_MS = 4_000;
/** Audio loss at or above this in one interval reads poor (Opus starts to sound broken). */
export const POOR_LOSS = 0.04;
/** Jitter (seconds) at or above this reads poor. */
export const POOR_JITTER_S = 0.1;
/** Fewer packets than this in an interval say nothing (muted, silent, just joined). */
export const MIN_PACKETS = 40;

/** Cumulative counters of one audio stream, as `getStats` gives them. */
export type AudioCounters = { lost: number; total: number; jitter?: number };

/** Loss in one interval, or null when the interval says nothing. */
export function intervalLoss(previous: AudioCounters | undefined, current: AudioCounters): number | null {
  if (!previous) return null;
  const lost = current.lost - previous.lost;
  const total = current.total - previous.total;
  // Counters reset (a new stream) or too little traffic.
  if (lost < 0 || total < MIN_PACKETS || lost > total) return null;
  return lost / total;
}

export type AudioInterval = {
  /** What the SFU reports lost of this client's microphone stream in the interval. */
  sent: number | null;
  /** Each remote audio stream as received here: loss in the interval, jitter in seconds. */
  received: { loss: number | null; jitter?: number }[];
};

/**
 * Whether this client's own link is poor in one interval. Sending loss is ours. For
 * receiving, a group can have one sender on a bad link, which is not ours: only streams
 * that carried audio count, and all of them must be poor (one stream in a 1:1 call).
 */
export function linkPoor({ sent, received }: AudioInterval): boolean {
  if (sent !== null && sent >= POOR_LOSS) return true;
  const flowing = received.filter(
    (stream): stream is { loss: number; jitter?: number } => stream.loss !== null,
  );
  return (
    flowing.length > 0 &&
    flowing.every((stream) => stream.loss >= POOR_LOSS || (stream.jitter ?? 0) >= POOR_JITTER_S)
  );
}

/** Poor shows from the first poor interval and clears after two good ones in a row. */
export function nextStatsPoor(state: { poor: boolean; good: number }, intervalPoor: boolean) {
  if (intervalPoor) return { poor: true, good: 0 };
  const good = state.good + 1;
  return { poor: state.poor && good < 2, good };
}
