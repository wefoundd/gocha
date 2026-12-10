/**
 * In-memory stand-in for the Keychain / Keystore native module under jest.
 * State lives on global so it survives jest.isolateModules, the way a
 * real keychain survives an app restart.
 */
const state = (global.__gochaKeychainMock = global.__gochaKeychainMock || {
  store: new Map(),
  failWrites: false,
  failReads: false,
  hangReads: false,
  readDelayMs: 0,
  writes: 0,
});

module.exports = {
  ACCESSIBLE: {
    AFTER_FIRST_UNLOCK_THIS_DEVICE_ONLY: 'AccessibleAfterFirstUnlockThisDeviceOnly',
  },
  STORAGE_TYPE: {
    AES_GCM_NO_AUTH: 'KeystoreAESGCM_NoAuth',
  },
  setGenericPassword: async (username, password, options = {}) => {
    if (state.failWrites) {
      throw new Error('keychain write failed');
    }
    state.writes += 1;
    state.store.set(options.service, { username, password });
    return { service: options.service, storage: 'mock' };
  },
  getGenericPassword: async (options = {}) => {
    if (state.hangReads) {
      return new Promise(() => undefined);
    }
    if (state.readDelayMs > 0) {
      await new Promise((resolve) => setTimeout(resolve, state.readDelayMs));
    }
    if (state.failReads) {
      throw new Error('keychain read failed');
    }
    const entry = state.store.get(options.service);
    return entry ? { ...entry, service: options.service, storage: 'mock' } : false;
  },
  resetGenericPassword: async (options = {}) => {
    if (state.failWrites) {
      throw new Error('keychain reset failed');
    }
    state.store.delete(options.service);
    return true;
  },
  __mock: {
    state,
    reset: () => {
      state.store.clear();
      state.failWrites = false;
      state.failReads = false;
      state.hangReads = false;
      state.readDelayMs = 0;
      state.writes = 0;
    },
    /** The plain value stored for a memoryKv key, without its envelope. */
    valueFor: (key) => {
      const entry = state.store.get(`ai.gocha.kv.${key}`);
      return entry ? JSON.parse(entry.password).v : null;
    },
  },
};
