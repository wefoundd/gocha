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
import { accountBoundRequest, createCallApi } from './callApi';
import { CallEngine, type CallSnapshot } from './callEngine';
import { isCallSocketLive, onCallEvent, onCallSocketLive, registerCallTeardown } from './callEvents';
import { initialCallState } from './callState';
import { loadCallMedia } from './media/loadCallMedia';
import { createRinger } from './ringer';
import type { CallKind } from './types';

/**
 * One `CallEngine` per signed-in account (docs/design/calls-backend.md,
 * client in PROJECT_KNOWLEDGE "Calls client"). Switching account or signing
 * out hangs up first (`endCallsBeforeSessionChange`), then this effect drops
 * the old engine.
 */

export type CallsApi = {
  state: CallSnapshot;
  start(conversationId: number, kind: CallKind, peerName: string | null): void;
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
  supportsSpeaker: false,
};

const noop = () => undefined;
const IDLE_API: CallsApi = {
  state: IDLE,
  start: noop,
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

const CallContext = createContext<CallEngine | null>(null);

export function CallProvider({ children }: { children: ReactNode }) {
  const { user } = useAuth();
  const { getChat } = useChat();
  const userId = user?.id ?? null;
  const getChatRef = useRef(getChat);
  getChatRef.current = getChat;

  const [engine, setEngine] = useState<CallEngine | null>(null);

  // Created inside the effect (not a memo) so a dev double-run never reuses a disposed engine.
  useEffect(() => {
    if (userId === null) return;
    const next = new CallEngine({
      // Bound to this account: after a switch, a late request is dropped, never sent as the next account.
      api: createCallApi(accountBoundRequest(userId, readActiveAccountId)),
      loadMedia: loadCallMedia,
      userId,
      deviceId: getDeviceId,
      ringer: createRinger(),
      isSocketLive: isCallSocketLive,
      peerNameFor: (conversationId) => getChatRef.current(String(conversationId))?.name ?? null,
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
    setEngine(next);
    return () => {
      active = false;
      offEvent();
      offLive();
      appState.remove();
      registerCallTeardown(null);
      next.dispose();
      setEngine((current) => (current === next ? null : current));
    };
  }, [userId]);

  return <CallContext.Provider value={engine}>{children}</CallContext.Provider>;
}

const subscribeNone = () => noop;
const getIdle = () => IDLE;

export function useCalls(): CallsApi {
  const engine = useContext(CallContext);
  const state = useSyncExternalStore(
    engine ? engine.subscribe : subscribeNone,
    engine ? engine.getSnapshot : getIdle,
    engine ? engine.getSnapshot : getIdle,
  );
  return useMemo(() => {
    if (!engine) return IDLE_API;
    return {
      state,
      start: (conversationId, kind, peerName) => void engine.start(conversationId, kind, peerName),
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
  }, [engine, state]);
}

/** A 1:1 chat that can be called: numeric server id, not a group, list or blocked chat. */
export function isCallableChat(chat: {
  id: string;
  isGroup?: boolean;
  isBroadcast?: boolean;
  blocked?: boolean;
  isOrderAssistant?: boolean;
  otherUserId?: number;
}): boolean {
  return (
    /^\d+$/.test(chat.id) &&
    !chat.isGroup &&
    !chat.isBroadcast &&
    !chat.blocked &&
    !chat.isOrderAssistant &&
    typeof chat.otherUserId === 'number'
  );
}
