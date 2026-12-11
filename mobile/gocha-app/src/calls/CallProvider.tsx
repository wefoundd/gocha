import {
  createContext,
  useContext,
  useEffect,
  useMemo,
  useRef,
  useState,
  useSyncExternalStore,
  type ReactNode,
} from 'react';
import { AppState } from 'react-native';

import { readActiveAccountId } from '../accounts/accountStore';
import { fetchAppMeta } from '../api/client';
import { useChat } from '../chat/ChatContext';
import { useAuth } from '../context/AuthContext';
import { getDeviceId } from '../push/deviceId';
import { accountBoundRequest, createCallApi, type CallApi, type CallHistoryPage } from './callApi';
import { CallEngine, type CallSnapshot } from './callEngine';
import { isCallSocketLive, onCallEvent, onCallSocketLive, registerCallTeardown } from './callEvents';
import { initialCallState } from './callState';
import { loadCallMedia } from './media/loadCallMedia';
import { createRinger } from './ringer';
import type { CallKind, CallRecord } from './types';

/**
 * One `CallEngine` per signed-in account (docs/design/calls-backend.md,
 * client in PROJECT_KNOWLEDGE "Calls client"). Switching account or signing
 * out hangs up first (`endCallsBeforeSessionChange`), then this effect drops
 * the old engine.
 */

export type CallsApi = {
  state: CallSnapshot;
  start(conversationId: number, kind: CallKind, peerName: string | null, isGroup?: boolean): void;
  /** Join a group call that is already going on. */
  join(call: CallRecord, peerName: string | null): void;
  /** Show the open group chat's live call (banner); returns the stop function. Stable per account. */
  watchChat(conversationId: number): () => void;
  /** One page of call history (the Calls tab). */
  history(cursor: string | null): Promise<CallHistoryPage>;
  accept(): void;
  decline(): void;
  hangUp(): void;
  leaveOtherCall(callId: number): void;
  dismissNotice(): void;
  toggleMute(): void;
  toggleCamera(): void;
  flipCamera(): void;
  toggleSpeaker(): void;
};

const IDLE: CallSnapshot = {
  ...initialCallState,
  enabled: false,
  video: { local: null, remote: null },
  remotes: [],
  audioOnly: false,
  encrypted: false,
  chatCall: null,
  supportsSpeaker: false,
};

const noop = () => undefined;
const IDLE_API: CallsApi = {
  state: IDLE,
  start: noop,
  join: noop,
  watchChat: () => noop,
  history: async () => ({ calls: [], nextCursor: null }),
  accept: noop,
  decline: noop,
  hangUp: noop,
  leaveOtherCall: noop,
  dismissNotice: noop,
  toggleMute: noop,
  toggleCamera: noop,
  flipCamera: noop,
  toggleSpeaker: noop,
};

type CallContextValue = { engine: CallEngine; api: CallApi };

const CallContext = createContext<CallContextValue | null>(null);

export function CallProvider({ children }: { children: ReactNode }) {
  const { user } = useAuth();
  const { getChat } = useChat();
  const userId = user?.id ?? null;
  const getChatRef = useRef(getChat);
  getChatRef.current = getChat;

  const [value, setValue] = useState<CallContextValue | null>(null);

  // Created inside the effect (not a memo) so a dev double-run never reuses a disposed engine.
  useEffect(() => {
    if (userId === null) return;
    // Bound to this account: after a switch, a late request is dropped, never sent as the next account.
    const api = createCallApi(accountBoundRequest(userId, readActiveAccountId));
    const next = new CallEngine({
      api,
      loadMedia: loadCallMedia,
      userId,
      deviceId: getDeviceId,
      ringer: createRinger(),
      isSocketLive: isCallSocketLive,
      peerNameFor: (conversationId) => getChatRef.current(String(conversationId))?.name ?? null,
      isGroupChat: (conversationId) => Boolean(getChatRef.current(String(conversationId))?.isGroup),
      foreground: AppState.currentState === 'active',
    });
    let active = true;
    fetchAppMeta()
      .then((meta) => {
        if (active) next.setEnabled(meta.calls?.enabled === true);
      })
      .catch(() => undefined);
    const offEvent = onCallEvent((name, payload) => next.handleSocketEvent(name, payload));
    const offLive = onCallSocketLive(() => next.socketChanged());
    const appState = AppState.addEventListener('change', (state) => next.setForeground(state === 'active'));
    registerCallTeardown(() => next.shutdown());
    setValue({ engine: next, api });
    return () => {
      active = false;
      offEvent();
      offLive();
      appState.remove();
      registerCallTeardown(null);
      next.dispose();
      setValue((current) => (current?.engine === next ? null : current));
    };
  }, [userId]);

  return <CallContext.Provider value={value}>{children}</CallContext.Provider>;
}

const subscribeNone = () => noop;
const getIdle = () => IDLE;

export type CallActions = Omit<CallsApi, 'state'>;
const IDLE_ACTIONS: CallActions = IDLE_API;

/** The call actions only; stable per account, so using them never re-renders on call updates. */
export function useCallActions(): CallActions {
  const context = useContext(CallContext);
  return useMemo(() => {
    const engine = context?.engine;
    if (!context || !engine) return IDLE_ACTIONS;
    return {
      start: (conversationId, kind, peerName, isGroup) => void engine.start(conversationId, kind, peerName, isGroup),
      join: (call, peerName) => void engine.join(call, peerName),
      watchChat: engine.watchChat,
      history: (cursor) => context.api.history(cursor),
      accept: () => void engine.accept(),
      decline: () => engine.decline(),
      hangUp: () => void engine.hangUp(),
      leaveOtherCall: (callId) => void engine.leaveOtherCall(callId),
      dismissNotice: () => engine.dismissNotice(),
      toggleMute: () => void engine.toggleMute(),
      toggleCamera: () => void engine.toggleCamera(),
      flipCamera: () => void engine.flipCamera(),
      toggleSpeaker: () => void engine.toggleSpeaker(),
    };
  }, [context]);
}

/**
 * One value from the call state. Re-renders only when that value changes, so pick a
 * primitive or a reference the engine keeps (e.g. `chatCall`), never a new object.
 */
export function useCallState<T>(select: (state: CallSnapshot) => T): T {
  const engine = useContext(CallContext)?.engine ?? null;
  const read = () => select(engine ? engine.getSnapshot() : IDLE);
  return useSyncExternalStore(engine ? engine.subscribe : subscribeNone, read, read);
}

/** `calls.enabled` only, so a navigator does not re-render on every call update. */
export function useCallsEnabled(): boolean {
  return useCallState(selectEnabled);
}
const selectEnabled = (state: CallSnapshot) => state.enabled;

/** Everything, re-rendering on every call update: for the call screen itself. */
export function useCalls(): CallsApi {
  const engine = useContext(CallContext)?.engine ?? null;
  const state = useSyncExternalStore(
    engine ? engine.subscribe : subscribeNone,
    engine ? engine.getSnapshot : getIdle,
    engine ? engine.getSnapshot : getIdle,
  );
  const actions = useCallActions();
  return useMemo(() => (engine ? { ...actions, state } : IDLE_API), [engine, state, actions]);
}

type CallableChat = {
  id: string;
  isGroup?: boolean;
  isBroadcast?: boolean;
  blocked?: boolean;
  isOrderAssistant?: boolean;
  otherUserId?: number;
};

/** A 1:1 chat that can be called: numeric server id, not a group, list or blocked chat. */
export function isCallableChat(chat: CallableChat): boolean {
  return (
    /^\d+$/.test(chat.id) &&
    !chat.isGroup &&
    !chat.isBroadcast &&
    !chat.blocked &&
    !chat.isOrderAssistant &&
    typeof chat.otherUserId === 'number'
  );
}

/** A group chat that can be called (1B-06): numeric server id, a group, not a broadcast list. */
export function isCallableGroup(chat: CallableChat): boolean {
  return /^\d+$/.test(chat.id) && Boolean(chat.isGroup) && !chat.isBroadcast && !chat.isOrderAssistant;
}
