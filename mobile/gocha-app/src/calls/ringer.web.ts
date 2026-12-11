/**
 * In-app ring while the tab is open (web): a soft two-tone ring made with Web
 * Audio, so no sound file ships. A browser that has not seen a tap on the page
 * yet may keep it silent (autoplay rules); the incoming screen still shows.
 */
export type Ringer = { start(): void; stop(): void };

type AudioContextLike = {
  currentTime: number;
  destination: unknown;
  state: string;
  resume(): Promise<void>;
  close(): Promise<void>;
  createOscillator(): {
    frequency: { value: number };
    connect(node: unknown): void;
    start(at: number): void;
    stop(at: number): void;
  };
  createGain(): {
    gain: { value: number; setValueAtTime(v: number, t: number): void; linearRampToValueAtTime(v: number, t: number): void };
    connect(node: unknown): void;
  };
};

const RING_EVERY_MS = 3000;

export function createRinger(): Ringer {
  let context: AudioContextLike | null = null;
  let timer: ReturnType<typeof setInterval> | null = null;

  const ringOnce = () => {
    const ctx = context;
    if (!ctx) return;
    void ctx.resume().catch(() => undefined);
    const gain = ctx.createGain();
    gain.connect(ctx.destination);
    const t = ctx.currentTime;
    gain.gain.setValueAtTime(0, t);
    // Two short bursts, like a phone ring.
    [0, 0.5].forEach((offset) => {
      gain.gain.linearRampToValueAtTime(0.12, t + offset + 0.02);
      gain.gain.linearRampToValueAtTime(0.12, t + offset + 0.35);
      gain.gain.linearRampToValueAtTime(0, t + offset + 0.4);
    });
    [440, 480].forEach((frequency) => {
      const osc = ctx.createOscillator();
      osc.frequency.value = frequency;
      osc.connect(gain);
      osc.start(t);
      osc.stop(t + 0.95);
    });
  };

  return {
    start() {
      if (timer) return;
      const Ctor =
        typeof window !== 'undefined'
          ? ((window as unknown as { AudioContext?: new () => AudioContextLike }).AudioContext ??
            (window as unknown as { webkitAudioContext?: new () => AudioContextLike }).webkitAudioContext)
          : undefined;
      if (!Ctor) return;
      try {
        context = new Ctor();
      } catch {
        context = null;
        return;
      }
      ringOnce();
      timer = setInterval(ringOnce, RING_EVERY_MS);
    },
    stop() {
      if (timer) clearInterval(timer);
      timer = null;
      const ctx = context;
      context = null;
      void ctx?.close().catch(() => undefined);
    },
  };
}
