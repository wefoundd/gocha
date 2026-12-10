import AsyncStorage from '@react-native-async-storage/async-storage';
import * as Keychain from 'react-native-keychain';

/**
 * Native disk storage behind memoryKv. Web uses localStorage instead
 * (persistentKv.web.ts), so this native module never enters the web bundle.
 *
 * Keys in SECURE_KEYS hold credentials and live in the Keychain (iOS) or a
 * Keystore-encrypted store (Android). Everything else stays in AsyncStorage.
 * See docs/design/auth-tokens.md section 6.
 *
 * The rule for the secure path: a storage problem may cost security for a
 * while, never the session. A value is only removed from one place after it
 * was read back from the other.
 */

const LOAD_TIMEOUT_MS = 3000;

/** The saved accounts, which include each account's device token. */
const SECURE_KEYS = new Set(['gocha.accounts.v1']);
const SECURE_USERNAME = 'gocha';

function secureService(key: string): string {
  return `ai.gocha.kv.${key}`;
}

/** Plain copy written only when the secure store refuses a write. */
function fallbackKey(key: string): string {
  return `${key}.fallback`;
}

/**
 * Secure values carry a sequence so that, when a plain fallback copy and a
 * secure copy both exist after a failure, the newer one is known.
 */
type Envelope = { s: number; v: string };

let lastSequence = 0;

function nextSequence(): number {
  lastSequence = Math.max(Date.now(), lastSequence + 1);
  return lastSequence;
}

function parseEnvelope(raw: string | null | undefined): Envelope | null {
  if (!raw) {
    return null;
  }
  try {
    const parsed = JSON.parse(raw) as Partial<Envelope> | null;
    if (parsed && typeof parsed.s === 'number' && typeof parsed.v === 'string') {
      lastSequence = Math.max(lastSequence, parsed.s);
      return { s: parsed.s, v: parsed.v };
    }
  } catch {
    // Not an envelope.
  }
  return null;
}

async function readSecure(key: string): Promise<Envelope | null> {
  const found = await Keychain.getGenericPassword({ service: secureService(key) });
  return found ? parseEnvelope(found.password) : null;
}

/** Throws unless the value can be read back exactly as written. */
async function writeSecure(key: string, envelope: Envelope): Promise<void> {
  const raw = JSON.stringify(envelope);
  const service = secureService(key);
  const result = await Keychain.setGenericPassword(SECURE_USERNAME, raw, {
    service,
    // Readable in the background after the first unlock; never leaves this device.
    accessible: Keychain.ACCESSIBLE.AFTER_FIRST_UNLOCK_THIS_DEVICE_ONLY,
    // Android: Keystore AES-GCM without a biometric prompt.
    storage: Keychain.STORAGE_TYPE.AES_GCM_NO_AUTH,
  });
  if (!result) {
    throw new Error('Secure storage rejected the write.');
  }
  const check = await Keychain.getGenericPassword({ service });
  if (!check || check.password !== raw) {
    throw new Error('Secure storage did not return the written value.');
  }
}

async function removePlainCopies(key: string): Promise<void> {
  // Best effort: a leftover plain copy is older than the secure one and loses on load.
  await AsyncStorage.removeItem(key).catch(() => undefined);
  await AsyncStorage.removeItem(fallbackKey(key)).catch(() => undefined);
}

/** Rejects only when the value reached neither the secure store nor the fallback. */
async function storeSecurely(key: string, value: string): Promise<void> {
  const envelope: Envelope = { s: nextSequence(), v: value };
  try {
    await writeSecure(key, envelope);
  } catch {
    await AsyncStorage.setItem(fallbackKey(key), JSON.stringify(envelope));
    return;
  }
  await removePlainCopies(key);
}

async function removeSecurely(key: string): Promise<void> {
  // Plain copies first: if the secure reset fails they must not resurrect the value.
  await removePlainCopies(key);
  try {
    if (await Keychain.resetGenericPassword({ service: secureService(key) })) {
      return;
    }
  } catch {
    // Fall through to overwriting.
  }
  // A signed-out session must not come back at the next launch.
  await writeSecure(key, { s: nextSequence(), v: '' }).catch(() => undefined);
}

// Android runs each AsyncStorage call on its own IO coroutine, so two quick
// writes to one key can land out of order. Queue them so disk matches memory.
let writes: Promise<void> = Promise.resolve();

function enqueue(write: () => Promise<void>): Promise<void> {
  const result = writes.then(write);
  writes = result.catch(() => undefined);
  return result;
}

/**
 * Picks the newest copy of a secure key and schedules whatever is needed to
 * leave it in the secure store only. This is also the one-time migration of
 * accounts saved by builds that kept them in AsyncStorage.
 */
async function loadSecureKey(
  key: string,
  plain: Record<string, string | null>,
): Promise<string | null> {
  const legacy = plain[key] ?? null;
  const fallback = parseEnvelope(plain[fallbackKey(key)]);
  let secure: Envelope | null = null;
  try {
    secure = await readSecure(key);
  } catch {
    // Unreadable secure storage: use a plain copy if there is one.
  }

  if (secure && (!fallback || secure.s >= fallback.s)) {
    if (legacy !== null || fallback) {
      enqueue(() => removePlainCopies(key)).catch(() => undefined);
    }
    return secure.v;
  }

  const value = fallback ? fallback.v : legacy;
  if (value === null) {
    return null;
  }
  // Runs before any later write to this key, so it cannot overwrite a newer value.
  enqueue(() => storeSecurely(key, value)).catch(() => undefined);
  return value;
}

async function loadAll(keys: string[]): Promise<Record<string, string | null>> {
  const secureKeys = keys.filter((key) => SECURE_KEYS.has(key));
  let plain: Record<string, string | null> = {};
  try {
    plain = await AsyncStorage.getMany([...keys, ...secureKeys.map(fallbackKey)]);
  } catch {
    // Secure keys can still be read below.
  }

  const result: Record<string, string | null> = {};
  for (const key of keys) {
    result[key] = SECURE_KEYS.has(key) ? await loadSecureKey(key, plain) : plain[key] ?? null;
  }
  return result;
}

/** Resolves with what is on disk, or nothing if storage does not answer in time. */
export async function loadPersistedKv(keys: string[]): Promise<Record<string, string | null>> {
  let timer: ReturnType<typeof setTimeout> | undefined;
  const timeout = new Promise<Record<string, string | null>>((resolve) => {
    timer = setTimeout(() => resolve({}), LOAD_TIMEOUT_MS);
  });
  try {
    return await Promise.race([loadAll(keys), timeout]);
  } finally {
    clearTimeout(timer);
  }
}

/**
 * Queues a write and reports its outcome. Token rotation waits for this
 * before it starts using a new token: a token that is used but not on disk
 * would sign the user out at the next launch.
 */
export function persistKvSetDurably(key: string, value: string): Promise<void> {
  return enqueue(() =>
    SECURE_KEYS.has(key) ? storeSecurely(key, value) : AsyncStorage.setItem(key, value),
  );
}

export function persistKvSet(key: string, value: string): void {
  persistKvSetDurably(key, value).catch(() => undefined);
}

export function persistKvRemove(key: string): void {
  enqueue(() =>
    SECURE_KEYS.has(key) ? removeSecurely(key) : AsyncStorage.removeItem(key),
  ).catch(() => undefined);
}
