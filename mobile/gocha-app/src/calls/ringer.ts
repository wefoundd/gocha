import { Vibration } from 'react-native';

/**
 * In-app ring while the app is open (native). It vibrates in the system's
 * ring rhythm; there is no audio library for this. Ringing with the app
 * closed or locked is the OS call UI (CallKit / ConnectionService, 1B-03/04).
 */
export type Ringer = { start(): void; stop(): void };

const PATTERN = [0, 800, 1200];

export function createRinger(): Ringer {
  let ringing = false;
  return {
    start() {
      if (ringing) return;
      ringing = true;
      Vibration.vibrate(PATTERN, true);
    },
    stop() {
      if (!ringing) return;
      ringing = false;
      Vibration.cancel();
    },
  };
}
