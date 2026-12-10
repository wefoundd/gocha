/**
 * Token rotation against the real AccountsProvider / AuthProvider writers.
 *
 * Regression: refresh() captured the active token, awaited the linked-accounts
 * fetch, and then merged that (by now retired) token back over the rotated
 * one. Ten minutes later the API rejected it and the user was signed out.
 */

import React from 'react';
import ReactTestRenderer from 'react-test-renderer';

// Mounts the real providers; slow on a loaded CI machine.
jest.setTimeout(20000);

type Account = {
  userId: number;
  label: string;
  displayName: string;
  avatarUrl: string | null;
  deviceToken: string;
  primaryLoginChannel: string;
};

const keychain = require('react-native-keychain').__mock as {
  reset: () => void;
  valueFor: (key: string) => string | null;
};

const ACCOUNTS_KEY = 'gocha.accounts.v1';
const API = 'https://app.gocha.ai';

const ada: Account = {
  userId: 7,
  label: 'ada@example.com',
  displayName: 'Ada',
  avatarUrl: null,
  deviceToken: 'ada-old',
  primaryLoginChannel: 'email',
};
const bob: Account = { ...ada, userId: 9, label: 'bob@example.com', displayName: 'Bob', deviceToken: 'bob-token' };

const user = {
  id: 7,
  email: 'ada@example.com',
  phone: null,
  emailVerified: true,
  phoneVerified: false,
  primaryLoginChannel: 'email',
  displayName: 'Ada',
  username: null,
  chatDisplayName: 'Ada',
  status: null,
  bio: null,
  language: 'en',
  avatarUrl: null,
  discoverable: true,
  needsOnboarding: false,
  isAdmin: false,
  userVerificationStatus: 'none',
  effectiveVerificationStatus: 'none',
  profileMode: 'personal',
  businessChatName: null,
  businessChatWebsite: null,
  activeBusinessListingId: null,
  activeBusinessListing: null,
};

function respond(status: number, body: unknown, headers: Record<string, string> = {}) {
  return {
    ok: status >= 200 && status < 300,
    status,
    headers: { get: (name: string) => headers[name] ?? null },
    json: async () => body,
  };
}

function settle(ms = 0): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

function tokensOnDisk(): Record<number, string> {
  const raw = keychain.valueFor(ACCOUNTS_KEY);
  const accounts = raw ? (JSON.parse(raw) as Account[]) : [];
  return Object.fromEntries(accounts.map((account) => [account.userId, account.deviceToken]));
}

beforeEach(() => {
  keychain.reset();
});

test('a linked-accounts fetch that resolves after a rotation keeps the successor token', async () => {
  const client = require('../src/api/client') as typeof import('../src/api/client');
  const store = require('../src/accounts/accountStore') as typeof import('../src/accounts/accountStore');
  const { AccountsProvider, useAccounts } = require('../src/context/AccountsContext');
  const { AuthProvider } = require('../src/context/AuthContext');

  await store.hydrateStoredAccounts();
  store.writeStoredAccounts([ada, bob]);
  store.writeActiveAccountId(ada.userId);
  await settle();

  let answerLinked: ((value: unknown) => void) | null = null;
  (globalThis as { fetch: unknown }).fetch = jest.fn(async (url: string) => {
    if (url === `${API}/api/me`) {
      // The API says the token that made this request is due for rotation.
      return respond(200, { user }, { 'X-Gocha-Token-Rotate': 'due' });
    }
    if (url === `${API}/api/auth/token/rotate`) {
      return respond(200, { rotated: true, deviceToken: 'ada-new', userId: 7 });
    }
    if (url === `${API}/api/accounts/linked`) {
      return new Promise((resolve) => (answerLinked = resolve));
    }
    return respond(200, {});
  });

  let latestAccounts: Account[] = [];
  function Probe() {
    latestAccounts = useAccounts().accounts;
    return null;
  }

  /** Lets effects, requests and storage writes run until the condition holds. */
  async function waitFor(condition: () => boolean): Promise<void> {
    for (let i = 0; i < 200 && !condition(); i += 1) {
      await ReactTestRenderer.act(async () => {
        await settle(5);
      });
    }
    expect(condition()).toBe(true);
  }

  let renderer: ReactTestRenderer.ReactTestRenderer | undefined;
  await ReactTestRenderer.act(async () => {
    renderer = ReactTestRenderer.create(
      <AccountsProvider>
        <AuthProvider>
          <Probe />
        </AuthProvider>
      </AccountsProvider>,
    );
  });

  // refresh() is now waiting for the linked accounts, holding the old token...
  await waitFor(() => answerLinked !== null);
  // ...and meanwhile the rotation finishes and the successor is in use.
  await waitFor(() => client.getActiveDeviceToken() === 'ada-new');

  await ReactTestRenderer.act(async () => {
    answerLinked?.(
      respond(200, {
        accounts: [
          { id: 9, label: bob.label, displayName: 'Bob', avatarUrl: null, primaryLoginChannel: 'email' },
        ],
      }),
    );
    await settle(20);
  });

  const inMemory = Object.fromEntries(
    store.readStoredAccounts().map((account) => [account.userId, account.deviceToken]),
  );
  expect(inMemory).toEqual({ 7: 'ada-new', 9: 'bob-token' });
  expect(tokensOnDisk()).toEqual({ 7: 'ada-new', 9: 'bob-token' });
  expect(client.getActiveDeviceToken()).toBe('ada-new');
  expect(
    Object.fromEntries(latestAccounts.map((account) => [account.userId, account.deviceToken])),
  ).toEqual({ 7: 'ada-new', 9: 'bob-token' });

  await ReactTestRenderer.act(async () => {
    renderer?.unmount();
  });
});

test('a second tap while a switch is running does not send a second switch request', async () => {
  const client = require('../src/api/client') as typeof import('../src/api/client');
  const store = require('../src/accounts/accountStore') as typeof import('../src/accounts/accountStore');
  const { AccountsProvider, useAccounts } = require('../src/context/AccountsContext');

  await store.hydrateStoredAccounts();
  store.writeStoredAccounts([ada, bob]);
  store.writeActiveAccountId(ada.userId);
  await settle();

  // Every /auth/switch call issues a token; only the last one stays stored.
  let switchCalls = 0;
  let answerSwitch: ((value: unknown) => void) | null = null;
  (globalThis as { fetch: unknown }).fetch = jest.fn(async (url: string) => {
    if (url === `${API}/api/auth/switch`) {
      switchCalls += 1;
      return new Promise((resolve) => (answerSwitch = resolve));
    }
    return respond(200, {});
  });

  let switchAccount: (userId: number) => Promise<boolean> = async () => false;
  function Probe() {
    switchAccount = useAccounts().switchAccount;
    return null;
  }

  let renderer: ReactTestRenderer.ReactTestRenderer | undefined;
  await ReactTestRenderer.act(async () => {
    renderer = ReactTestRenderer.create(
      <AccountsProvider>
        <Probe />
      </AccountsProvider>,
    );
  });

  const first = switchAccount(bob.userId);
  const second = switchAccount(bob.userId);
  const other = switchAccount(ada.userId);
  for (let i = 0; i < 50 && answerSwitch === null; i += 1) {
    await ReactTestRenderer.act(async () => {
      await settle(5);
    });
  }
  expect(switchCalls).toBe(1);
  await expect(other).resolves.toBe(false);

  await ReactTestRenderer.act(async () => {
    answerSwitch?.(respond(200, { user: { ...user, id: 9 }, deviceToken: 'bob-new', account: {} }));
    await settle(20);
  });

  await expect(first).resolves.toBe(true);
  await expect(second).resolves.toBe(true);
  expect(switchCalls).toBe(1);
  expect(client.getActiveDeviceToken()).toBe('bob-new');
  expect(tokensOnDisk()).toEqual({ 7: 'ada-old', 9: 'bob-new' });

  // The guard is released: a later switch goes out again.
  void switchAccount(ada.userId);
  await ReactTestRenderer.act(async () => {
    await settle(20);
  });
  expect(switchCalls).toBe(2);

  await ReactTestRenderer.act(async () => {
    renderer?.unmount();
  });
});
