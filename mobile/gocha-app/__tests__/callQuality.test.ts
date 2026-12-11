import {
  FALLBACK_REPEAT_WINDOW_MS,
  INITIAL_VIDEO_BACKOFF,
  MIN_PACKETS,
  VIDEO_BACK_AFTER_MS,
  VIDEO_BACK_MAX_MS,
  intervalLoss,
  linkPoor,
  nextStatsPoor,
  nextVideoBackoff,
  type VideoBackoff,
} from '../src/calls/media/qualityPolicy';

/**
 * The call quality decisions from the 1B-10 load test (docs/design/calls-load.md):
 * the group audio-only fallback must not flap on a lasting weak link, and
 * "Poor connection" must show at 5-15% audio loss.
 */

describe('audio-only fallback backoff', () => {
  const fallBack = (state: VideoBackoff, at: number) => nextVideoBackoff(state, 'audioOnly', at);
  const videoBack = (state: VideoBackoff, at: number) => nextVideoBackoff(state, 'videoBack', at);

  test('the first fallback waits 15 s', () => {
    expect(fallBack(INITIAL_VIDEO_BACKOFF, 8_000).waitMs).toBe(VIDEO_BACK_AFTER_MS);
  });

  test('falling back again soon after video returned doubles the wait, up to about 2 minutes', () => {
    let state = fallBack(INITIAL_VIDEO_BACKOFF, 0);
    const waits: number[] = [];
    let now = 0;
    for (let i = 0; i < 6; i += 1) {
      now += state.waitMs;
      state = videoBack(state, now);
      // The load test: audio-only again about 8 s after video came back.
      now += 8_000;
      state = fallBack(state, now);
      waits.push(state.waitMs);
    }
    expect(waits).toEqual([30_000, 60_000, 120_000, 120_000, 120_000, 120_000]);
    expect(Math.max(...waits)).toBe(VIDEO_BACK_MAX_MS);
  });

  test('video that stays on for the whole window resets the wait', () => {
    let state = fallBack(INITIAL_VIDEO_BACKOFF, 0);
    state = videoBack(state, 15_000);
    state = fallBack(state, 20_000);
    expect(state.waitMs).toBe(30_000);
    state = videoBack(state, 50_000);
    state = fallBack(state, 50_000 + FALLBACK_REPEAT_WINDOW_MS);
    expect(state.waitMs).toBe(VIDEO_BACK_AFTER_MS);
  });
});

describe('poor connection from audio loss', () => {
  test('loss in one interval, nothing from too little traffic or a reset counter', () => {
    expect(intervalLoss(undefined, { lost: 5, total: 100 })).toBeNull();
    expect(intervalLoss({ lost: 0, total: 0 }, { lost: 15, total: 100 })).toBeCloseTo(0.15);
    expect(intervalLoss({ lost: 0, total: 0 }, { lost: 0, total: MIN_PACKETS - 1 })).toBeNull();
    expect(intervalLoss({ lost: 10, total: 500 }, { lost: 0, total: 100 })).toBeNull();
  });

  test('5% and 15% loss read poor, a clean link does not', () => {
    expect(linkPoor({ sent: null, received: [{ loss: 0.05 }] })).toBe(true);
    expect(linkPoor({ sent: null, received: [{ loss: 0.15 }] })).toBe(true);
    expect(linkPoor({ sent: 0.12, received: [{ loss: 0 }] })).toBe(true);
    expect(linkPoor({ sent: 0, received: [{ loss: 0.01, jitter: 0.02 }] })).toBe(false);
    expect(linkPoor({ sent: null, received: [] })).toBe(false);
  });

  test('in a group one sender on a bad link is not this client\'s problem', () => {
    expect(linkPoor({ sent: 0, received: [{ loss: 0.2 }, { loss: 0 }, { loss: null }] })).toBe(false);
    expect(linkPoor({ sent: 0, received: [{ loss: 0.2 }, { loss: 0.06 }, { loss: null }] })).toBe(true);
    expect(linkPoor({ sent: 0, received: [{ loss: 0, jitter: 0.15 }, { loss: 0.01, jitter: 0.12 }] })).toBe(true);
  });

  test('shows at once and clears after two good intervals', () => {
    let state = { poor: false, good: 0 };
    state = nextStatsPoor(state, true);
    expect(state.poor).toBe(true);
    state = nextStatsPoor(state, false);
    expect(state.poor).toBe(true);
    state = nextStatsPoor(state, false);
    expect(state.poor).toBe(false);
  });
});
