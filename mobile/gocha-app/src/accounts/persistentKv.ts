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
 * Rules for the secure path:
 * - A storage problem may cost security for a while, never the session. A
 *   value is only removed from one place after it was read back from the other.
 * - "Could not read" is not "empty". Until the secure store has answered, the
 *   key is unread: nothing is written over it, and what the app does meanwhile
 *   (sign-ins and sign-outs) is merged with what the secure store turns out
 *   to hold.
 */

const LOAD_TIMEOUT_MS = 3000;
const SECURE_READ_TIMEOUT_MS = 1200;
/** Waits between secure read attempts at launch: at most about 4.6 s in all. */
const SECURE_READ_RETRY_DELAYS_MS = [300, 700];

/** The saved accounts, which include each account's device token. */
const ACCOUNTS_KEY = 'gocha.accounts.v1';
const SECURE_KEYS = new Set([ACCOUNTS_KEY]);
const SECURE_USERNAME = 'gocha';

function secureService(key: string): string {
  return `ai.gocha.kv.${key}`;
}

/** Plain copy written only when the secure store cannot take a write. */
function fallbackKey(key: string): string {
  return `${key}.fallback`;
}

/**
 * Secure values carry a sequence so that, when a plain fallback copy and a
 * secure copy both exist after a failure, the newer one is known.
 *
 * `u` marks a fallback written while the secure copy was unread. It was built
 * without knowing what the secure copy holds, so the two are merged rather
 * than one replacing the other. `t` lists the accounts signed out in that
 * state, which the merge must not bring back.
 */
type Envelope = { s: number; v: string; u?: boolean; t?: number[] };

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
      return {
        s: parsed.s,
        v: parsed.v,
        u: parsed.u === true,
        t: Array.isArray(parsed.t) ? parsed.t.filter((id) => typeof id === 'number') : [],
      };
    }
  } catch {
    // Not an envelope.
  }
  return null;
}

function parseAccountList(value: string | null): Array<{ userId: number }> {
  try {
    const parsed = JSON.parse(value || '[]');
    return Array.isArray(parsed) ? parsed : [];
  } catch {
    return [];
  }
}

function accountIds(value: string | null): number[] {
  return parseAccountList(value).map((entry) => entry.userId);
}

/**
 * Combines two saved-account lists that were written without knowledge of
 * each other: every account of either list is kept, except those signed out
 * meanwhile, and for an account in both the newer list's entry (and token)
 * wins.
 */
function mergeAccountLists(older: string, newer: string, signedOut: number[]): string {
  const newerList = parseAccountList(newer);
  const skip = new Set([...newerList.map((entry) => entry.userId), ...signedOut]);
  return JSON.stringify([
    ...newerList,
    ...parseAccountList(older).filter((entry) => !skip.has(entry.userId)),
  ]);
}

function mergeValues(key: string, older: string, newer: string, signedOut: number[] = []): string {
  return key === ACCOUNTS_KEY ? mergeAccountLists(older, newer, signedOut) : newer;
}

function withTimeout<T>(work: Promise<T>, ms: number): Promise<T> {
  let timer: ReturnType<typeof setTimeout> | undefined;
  const timeout = new Promise<never>((_resolve, reject) => {
    timer = setTimeout(() => reject(new Error('Storage did not answer in time.')), ms);
  });
  return Promise.race([work, timeout]).finally(() => clearTimeout(timer));
}

/** Resolves null when the key is absent; throws when the store cannot say. */
async function readSecure(key: string): Promise<Envelope | null> {
  const found = await withTimeout(
    Keychain.getGenericPassword({ service: secureService(key) }),
    SECURE_READ_TIMEOUT_MS,
  );
  return found ? parseEnvelope(found.password) : null;
}

/** Throws unless the value can be read back exactly as written. */
async function writeSecure(key: string, sequence: number, value: string): Promise<void> {
  const raw = JSON.stringify({ s: sequence, v: value });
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
  // Best effort: a leftover fallback is older than the secure copy and loses on load.
  await AsyncStorage.removeItem(key).catch(() => undefined);
  await AsyncStorage.removeItem(fallbackKey(key)).catch(() => undefined);
}

/** Secure keys whose secure copy has been read (or replaced) in this launch. */
const secureRead = new Set<string>();

/** What happened to a secure key while its secure copy was unread. */
type UnreadState = {
  /** Plain copies found at launch, for the case that nothing was written since. */
  fallback: Envelope | null;
  legacy: string | null;
  /** True once the app wrote the key (in this launch or, flagged, an earlier one). */
  dirty: boolean;
  /** The value the app last had, to see which accounts a write drops. */
  last: string | null;
  /** Accounts signed out while unread. */
  signedOut: Set<number>;
};

const unreadStates = new Map<string, UnreadState>();

function unreadState(key: string): UnreadState {
  let state = unreadStates.get(key);
  if (!state) {
    state = { fallback: null, legacy: null, dirty: false, last: null, signedOut: new Set() };
    unreadStates.set(key, state);
  }
  return state;
}

/**
 * Notes, at the moment the app writes, what the write means while the secure
 * copy is unread: an account that disappears was signed out and must stay
 * out; one that (re)appears is signed in. Returns the sign-outs so far.
 */
function noteUnreadWrite(key: string, value: string): number[] {
  const state = unreadState(key);
  if (key === ACCOUNTS_KEY) {
    const now = new Set(accountIds(value));
    for (const id of accountIds(state.last)) {
      if (!now.has(id)) {
        state.signedOut.add(id);
      }
    }
    for (const id of now) {
      state.signedOut.delete(id);
    }
  }
  state.last = value;
  state.dirty = true;
  return [...state.signedOut];
}

/**
 * Called when an unread secure key was read after all. It receives a function
 * that turns the value the app holds right now into the value it should hold,
 * applies it, and returns the result (which is then written to disk).
 */
type RecoveryListener = (
  key: string,
  merge: (current: string | null) => string | null,
) => string | null;

let recoveryListener: RecoveryListener | null = null;

export function setPersistedKvRecoveryListener(listener: RecoveryListener | null): void {
  recoveryListener = listener;
}

/** True while a secure key's stored value is unknown (read failed or timed out). */
export function isPersistedKvUnread(key: string): boolean {
  return SECURE_KEYS.has(key) && !secureRead.has(key);
}

/** The secure store is known; rejects only if the value reached no storage at all. */
async function storeKnown(key: string, value: string): Promise<void> {
  const sequence = nextSequence();
  try {
    await writeSecure(key, sequence, value);
  } catch {
    await AsyncStorage.setItem(fallbackKey(key), JSON.stringify({ s: sequence, v: value }));
    return;
  }
  await removePlainCopies(key);
}

/**
 * What the app should use given every copy found, and whether that value
 * still has to be written to the secure store.
 *
 * `legacy` is the raw value older builds keep in AsyncStorage. Next to a
 * secure copy it means either an interrupted cleanup (same content) or that
 * an older build ran after this one and wrote a newer session; then both are
 * kept, with the older build's entries winning.
 */
function resolveCopies(
  key: string,
  secure: Envelope | null,
  fallback: Envelope | null,
  legacy: string | null,
): { value: string | null; store: boolean; cleanPlain: boolean } {
  let value: string | null = secure ? secure.v : null;
  let store = false;

  if (legacy !== null && legacy !== value) {
    value = value === null ? legacy : mergeValues(key, value, legacy);
    store = true;
  }
  if (fallback && (!secure || fallback.s > secure.s)) {
    value =
      value === null || !fallback.u ? fallback.v : mergeValues(key, value, fallback.v, fallback.t);
    store = true;
  }
  return { value, store, cleanPlain: !store && (legacy !== null || fallback !== null) };
}

/**
 * The secure copy of an unread key is now known. Works out what the app
 * should hold, from what it holds at this moment (not from a value captured
 * earlier: the app may have written since), and stores that.
 */
async function recover(key: string, secure: Envelope | null): Promise<void> {
  const state = unreadStates.get(key);
  unreadStates.delete(key);
  secureRead.add(key);

  const merge = (current: string | null): string | null => {
    if (state?.dirty) {
      return mergeValues(key, secure ? secure.v : '', current ?? '', [...state.signedOut]);
    }
    // Untouched since launch: the same choice a launch makes.
    return resolveCopies(key, secure, state?.fallback ?? null, state?.legacy ?? null).value;
  };
  const value = recoveryListener ? recoveryListener(key, merge) : merge(null);

  if (value === null) {
    await removePlainCopies(key);
  } else {
    await storeKnown(key, value);
  }
}

/** A write while the secure copy is unread must not destroy what it holds. */
async function storeUnread(key: string, value: string, signedOut: number[]): Promise<void> {
  let secure: Envelope | null;
  try {
    secure = await readSecure(key);
  } catch {
    const envelope: Envelope = { s: nextSequence(), v: value, u: true, t: signedOut };
    await AsyncStorage.setItem(fallbackKey(key), JSON.stringify(envelope));
    return;
  }
  await recover(key, secure);
}

async function removeKnown(key: string): Promise<void> {
  // Plain copies first: if the secure reset fails they must not resurrect the value.
  await removePlainCopies(key);
  try {
    if (await Keychain.resetGenericPassword({ service: secureService(key) })) {
      return;
    }
  } catch {
    // Fall through to overwriting.
  }
  // A signed-out session must not come back at the next launch. If the secure
  // store takes neither a reset nor an empty value, leave a newer empty copy
  // in plain storage: it wins at the next launch, which tries again.
  const sequence = nextSequence();
  try {
    await writeSecure(key, sequence, '');
  } catch {
    await AsyncStorage.setItem(fallbackKey(key), JSON.stringify({ s: sequence, v: '' })).catch(
      () => undefined,
    );
  }
}

// Android runs each AsyncStorage call on its own IO coroutine, so two quick
// writes to one key can land out of order. Queue them so disk matches memory.
let writes: Promise<void> = Promise.resolve();

function enqueue<T>(work: () => Promise<T>): Promise<T> {
  const result = writes.then(work);
  writes = result.then(
    () => undefined,
    () => undefined,
  );
  return result;
}

function wait(ms: number): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

async function readSecureWithRetries(key: string): Promise<Envelope | null> {
  for (let attempt = 0; ; attempt += 1) {
    try {
      return await readSecure(key);
    } catch (error) {
      if (attempt >= SECURE_READ_RETRY_DELAYS_MS.length) {
        throw error;
      }
      await wait(SECURE_READ_RETRY_DELAYS_MS[attempt]);
    }
  }
}

/**
 * Loads a secure key. This is also the one-time migration of accounts saved
 * by builds that kept them in AsyncStorage. If the secure store cannot be
 * read even after retries the key stays unread (see isPersistedKvUnread) and
 * a plain copy, if any, is used for now.
 */
async function loadSecureKey(
  key: string,
  plain: Record<string, string | null>,
): Promise<string | null> {
  const legacy = plain[key] ?? null;
  const fallback = parseEnvelope(plain[fallbackKey(key)]);
  let secure: Envelope | null;
  try {
    secure = await readSecureWithRetries(key);
  } catch {
    const value = fallback ? fallback.v : legacy;
    if (!secureRead.has(key) && !unreadStates.has(key)) {
      const blind = fallback?.u === true;
      unreadStates.set(key, {
        fallback,
        legacy,
        dirty: blind,
        last: value,
        signedOut: new Set(blind ? fallback?.t : []),
      });
    }
    return value;
  }
  secureRead.add(key);

  const resolved = resolveCopies(key, secure, fallback, legacy);
  const value = resolved.value;
  if (resolved.store && value !== null) {
    // Queued before any later write to this key, so it cannot overwrite a newer value.
    enqueue(() => storeKnown(key, value)).catch(() => undefined);
  } else if (resolved.cleanPlain) {
    enqueue(() => removePlainCopies(key)).catch(() => undefined);
  }
  return value;
}

async function readPlain(keys: string[]): Promise<Record<string, string | null>> {
  try {
    return await withTimeout(AsyncStorage.getMany(keys), LOAD_TIMEOUT_MS);
  } catch {
    // Behaves like an empty AsyncStorage; secure keys are still read below.
    return {};
  }
}

/** Resolves with what is on disk. Keys that could not be read come back as null. */
export async function loadPersistedKv(keys: string[]): Promise<Record<string, string | null>> {
  const secureKeys = keys.filter((key) => SECURE_KEYS.has(key));
  const plain = await readPlain([...keys, ...secureKeys.map(fallbackKey)]);

  const result: Record<string, string | null> = {};
  for (const key of keys) {
    result[key] = SECURE_KEYS.has(key) ? await loadSecureKey(key, plain) : plain[key] ?? null;
  }
  return result;
}

/**
 * Tries again to read a secure key that was unread. Resolves true once the
 * key is read; the recovery listener has then been given the merge to apply.
 */
export function retryPersistedKvRead(key: string): Promise<boolean> {
  if (!isPersistedKvUnread(key)) {
    return Promise.resolve(true);
  }
  return enqueue(async () => {
    if (secureRead.has(key)) {
      return true;
    }
    let secure: Envelope | null;
    try {
      secure = await readSecure(key);
    } catch {
      return false;
    }
    await recover(key, secure);
    return true;
  });
}

/**
 * Queues a write and reports its outcome. Token rotation waits for this
 * before it starts using a new token: a token that is used but not on disk
 * would sign the user out at the next launch.
 */
export function persistKvSetDurably(key: string, value: string): Promise<void> {
  if (!SECURE_KEYS.has(key)) {
    return enqueue(() => AsyncStorage.setItem(key, value));
  }
  // Noted now, in call order; whether the key is still unread is decided
  // when the write runs.
  const signedOut = secureRead.has(key) ? [] : noteUnreadWrite(key, value);
  return enqueue(() =>
    secureRead.has(key) ? storeKnown(key, value) : storeUnread(key, value, signedOut),
  );
}

export function persistKvSet(key: string, value: string): void {
  persistKvSetDurably(key, value).catch(() => undefined);
}

export function persistKvRemove(key: string): void {
  if (!SECURE_KEYS.has(key)) {
    enqueue(() => AsyncStorage.removeItem(key)).catch(() => undefined);
    return;
  }
  // Unread: the secure copy may hold accounts this launch never showed, so it
  // is not reset. The accounts the app did hold are remembered as signed out.
  const signedOut = secureRead.has(key) ? [] : noteUnreadWrite(key, '');
  enqueue(async () => {
    if (secureRead.has(key)) {
      await removeKnown(key);
      return;
    }
    await AsyncStorage.removeItem(key).catch(() => undefined);
    await storeUnread(key, '', signedOut);
  }).catch(() => undefined);
}
