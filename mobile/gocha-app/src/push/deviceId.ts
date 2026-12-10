import { hydrateMemoryKv, memoryKvGet, memoryKvSet } from '../accounts/memoryKv';

/**
 * One random id per install (docs/design/push.md, section 3). The server keys
 * push rows by (device id, account), and sign-out, clear-session and unlink
 * send it so this device's rows go away.
 *
 * Kept in AsyncStorage on native and localStorage on web, never the Keychain:
 * an uninstall or "clear app data" must give the next install a new id,
 * because the Keychain outlives an uninstall on iOS. Sign-out keeps it.
 */
const STORAGE_KEY = 'gocha.device.id.v1';

export const DEVICE_ID_HEADER = 'X-Gocha-Device-Id';

/** Same rule as the server (`PushTokenRegistry::DEVICE_ID_PATTERN`). */
const DEVICE_ID_PATTERN = /^[A-Za-z0-9._:-]{8,128}$/;

export function isValidDeviceId(value: unknown): value is string {
  return typeof value === 'string' && DEVICE_ID_PATTERN.test(value);
}

type RandomBytes = (length: number) => Uint8Array;

function defaultRandomBytes(length: number): Uint8Array {
  const bytes = new Uint8Array(length);
  const cryptoApi = (globalThis as { crypto?: { getRandomValues?: (array: Uint8Array) => Uint8Array } })
    .crypto;
  if (cryptoApi?.getRandomValues) {
    cryptoApi.getRandomValues(bytes);
    return bytes;
  }
  // React Native has no Web Crypto. The id is not a secret, only unique.
  for (let index = 0; index < length; index += 1) {
    bytes[index] = Math.floor(Math.random() * 256);
  }
  return bytes;
}

/** A random UUID (version 4 layout). */
export function createDeviceId(randomBytes: RandomBytes = defaultRandomBytes): string {
  const bytes = randomBytes(16);
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

/** Native: load the saved id from disk. Call before the first `getDeviceId`. */
export function hydrateDeviceId(): Promise<void> {
  return hydrateMemoryKv([STORAGE_KEY]);
}

/**
 * This install's id, created and saved on first use. Null only if something
 * unexpected throws: callers then just leave the id out.
 */
export function getDeviceId(): string | null {
  try {
    const stored = memoryKvGet(STORAGE_KEY);
    if (isValidDeviceId(stored)) {
      return stored;
    }
    const created = createDeviceId();
    memoryKvSet(STORAGE_KEY, created);
    return created;
  } catch {
    return null;
  }
}

/** `{ 'X-Gocha-Device-Id': id }`, or nothing. Never throws. */
export function deviceIdHeaders(): Record<string, string> {
  const deviceId = getDeviceId();
  return deviceId ? { [DEVICE_ID_HEADER]: deviceId } : {};
}
