import {
  isLiveState,
  stateRank,
  type CallEvent,
  type CallKind,
  type CallParticipant,
  type CallRecord,
  type CallServerState,
} from './types';

/**
 * The client's view of the one call this device is part of (1:1 or group).
 * A pure reducer, so the ordering rules below are tested without React or
 * a network (__tests__/callState.test.ts).
 *
 * Ordering rules (events can arrive late, twice or out of order, and polling
 * can race the socket):
 *  - A call never moves back: ringing < active < final (`stateRank`).
 *  - Once a call is over on this device its id is remembered, and nothing
 *    about it can start ringing or reopen the call screen again.
 *  - The media layer can finish connecting after the call ended; the reducer
 *    keeps the call ended and the engine hangs up the late room.
 *  - Group calls: someone else declining, missing or leaving never ends the
 *    call here; only a final server state, or this user leaving, does. A user
 *    who left may join again from the chat banner (`joinRequested`), even
 *    though the call id is in `finished`.
 */

/**
 * starting   POST start in flight, no call id yet
 * ringing    outgoing: the other side is being rung; incoming: ringing here
 * accepting  POST accept in flight
 * joined     answered: in the call (media may still be connecting)
 * ended      over; shown briefly, then cleared
 */
export type CallPhase = 'starting' | 'ringing' | 'accepting' | 'joined' | 'ended';

export type MediaStatus = 'idle' | 'connecting' | 'connected' | 'reconnecting';

/** Why the call screen closed, worded by the UI. */
export type CallOutcome =
  | 'ended'
  | 'declined'
  | 'noAnswer'
  | 'missed'
  | 'cancelled'
  | 'answeredElsewhere'
  | 'declinedElsewhere'
  | 'busy'
  | 'blocked'
  | 'unavailable'
  | 'failed'
  | 'updateRequired'
  /** The call is end-to-end encrypted and encryption did not work on this device. */
  | 'encryptionFailed'
  /** This user left a group call that goes on. */
  | 'left'
  /** A long outage took this device out of a group call that goes on (Join from the banner). */
  | 'disconnected'
  /** `CALL_GROUP_TOO_LARGE`: the group or the call is over the server's cap. */
  | 'tooLarge';

export type CallSession = {
  /** Local id of this session; timers check it so they never touch a newer call. */
  key: number;
  callId: number | null;
  conversationId: number;
  kind: CallKind;
  direction: 'outgoing' | 'incoming';
  phase: CallPhase;
  serverState: CallServerState | null;
  media: MediaStatus;
  /** When the call was answered (epoch ms), for the duration on screen. */
  answeredAtMs: number | null;
  outcome: CallOutcome | null;
  /** Chat name (the group name for a group call), or the other person's name. */
  peerName: string | null;
  isGroup: boolean;
  /** Joining a call that is already going on (chat banner), not answering a ring. */
  join: boolean;
  /** The server's participant list (names and states), from the latest call record. */
  participants: CallParticipant[];
  /** Whether the first room join of this call was encrypted; null until then. A later join must match. */
  e2ee: boolean | null;
};

/** Something to tell the user outside the call screen. */
export type CallNotice =
  | { kind: 'alreadyInCall'; callId: number | null; conversationId: number | null }
  | { kind: 'message'; outcome: CallOutcome }
  /** Microphone refused or failed: the call goes on muted. */
  | { kind: 'micUnavailable' };

export type CallControls = {
  muted: boolean;
  cameraOn: boolean;
  frontCamera: boolean;
  speakerOn: boolean;
};

export type CallQuality = 'good' | 'poor';

export type CallStoreState = {
  session: CallSession | null;
  /** Call ids that are over on this device (newest last, bounded). */
  finished: number[];
  notice: CallNotice | null;
  controls: CallControls;
  quality: CallQuality;
};

export type CallViewer = { userId: number; deviceId: string | null };

export type CallAction =
  | {
      type: 'startRequested';
      key: number;
      conversationId: number;
      kind: CallKind;
      peerName: string | null;
      isGroup?: boolean;
    }
  | { type: 'incoming'; key: number; event: CallEvent; peerName: string | null; isGroup?: boolean }
  | { type: 'incomingRecord'; key: number; call: CallRecord; peerName: string | null; isGroup?: boolean }
  /** Join a group call that is already going on (accept follows). */
  | { type: 'joinRequested'; key: number; call: CallRecord; peerName: string | null }
  | { type: 'snapshot'; call: CallRecord; viewer: CallViewer; nowMs: number }
  | { type: 'event'; event: CallEvent; viewer: CallViewer; nowMs: number }
  /** `409 CALL_IN_PROGRESS` on start: answer the call that is already there. */
  | { type: 'adoptExisting'; key: number; callId: number }
  | { type: 'acceptRequested' }
  | { type: 'acceptRejected' }
  | { type: 'media'; status: MediaStatus; nowMs?: number; e2ee?: boolean }
  | { type: 'end'; outcome: CallOutcome }
  | { type: 'clear'; key: number }
  | { type: 'notice'; notice: CallNotice | null }
  | { type: 'controls'; patch: Partial<CallControls> }
  | { type: 'quality'; quality: CallQuality }
  | { type: 'peerName'; key: number; peerName: string };

const FINISHED_LIMIT = 30;

export function initialControls(kind: CallKind = 'audio'): CallControls {
  return { muted: false, cameraOn: kind === 'video', frontCamera: true, speakerOn: kind === 'video' };
}

export const initialCallState: CallStoreState = {
  session: null,
  finished: [],
  notice: null,
  controls: initialControls(),
  quality: 'good',
};

/** The session is ringing, being answered or in the call. */
export function isSessionLive(session: CallSession | null): session is CallSession {
  return session !== null && session.phase !== 'ended';
}

function remember(finished: number[], callId: number | null): number[] {
  if (callId === null || finished.includes(callId)) {
    return finished;
  }
  const next = [...finished, callId];
  return next.length > FINISHED_LIMIT ? next.slice(next.length - FINISHED_LIMIT) : next;
}

function endSession(state: CallStoreState, outcome: CallOutcome, serverState?: CallServerState | null): CallStoreState {
  const session = state.session;
  if (!session || session.phase === 'ended') {
    return state;
  }
  return {
    ...state,
    session: {
      ...session,
      phase: 'ended',
      media: 'idle',
      outcome,
      serverState: serverState ?? session.serverState,
    },
    finished: remember(state.finished, session.callId),
    quality: 'good',
  };
}

/** What a final server state means to this side of the call. */
export function outcomeForFinalState(
  state: CallServerState,
  direction: 'outgoing' | 'incoming',
  endReason: string | null,
): CallOutcome {
  switch (state) {
    case 'declined':
      return direction === 'outgoing' ? 'declined' : 'ended';
    case 'missed':
      if (endReason === 'busy' && direction === 'outgoing') return 'busy';
      return direction === 'outgoing' ? 'noAnswer' : 'missed';
    case 'cancelled':
      if (endReason === 'blocked') return direction === 'outgoing' ? 'blocked' : 'ended';
      if (endReason === 'disabled') return 'unavailable';
      return direction === 'incoming' ? 'missed' : 'cancelled';
    default:
      return 'ended';
  }
}

function applySnapshot(state: CallStoreState, call: CallRecord, viewer: CallViewer, nowMs: number): CallStoreState {
  const session = state.session;
  if (!session || session.phase === 'ended') {
    return state;
  }
  // A start response adopts its call id.
  if (session.callId === null) {
    if (session.phase !== 'starting' || session.conversationId !== call.conversationId) {
      return state;
    }
  } else if (session.callId !== call.id) {
    return state;
  }
  if (stateRank(call.state) < stateRank(session.serverState)) {
    return state;
  }
  const others = call.participants.filter((row) => row.userId !== viewer.userId);
  let next: CallSession = {
    ...session,
    callId: call.id,
    kind: call.kind,
    serverState: call.state,
    participants: call.participants,
    // Only a group can have more than one other person in the call.
    isGroup: session.isGroup || others.length > 1,
  };
  const named = others[0]?.name;
  if (!next.peerName && !next.isGroup && named) {
    next = { ...next, peerName: named };
  }
  // Adopted into a voice call (CALL_IN_PROGRESS after a video tap, glare): the camera must
  // not start, since the voice screen has no self-view and no camera button.
  const controls =
    call.kind === 'audio' && state.controls.cameraOn && session.phase !== 'joined'
      ? { ...state.controls, cameraOn: false }
      : state.controls;
  const withSession = { ...state, session: next, controls };

  if (!isLiveState(call.state)) {
    return endSession(withSession, outcomeForFinalState(call.state, session.direction, call.endReason), call.state);
  }

  if (session.direction === 'incoming') {
    if (session.phase === 'ringing' && call.myState && call.myState !== 'ringing') {
      // Answered or declined on another device, or no longer rung (missed).
      const outcome =
        call.myState === 'accepted'
          ? 'answeredElsewhere'
          : call.myState === 'declined'
            ? 'declinedElsewhere'
            : 'missed';
      return endSession(withSession, outcome);
    }
    if (session.phase === 'accepting' && call.state === 'active' && call.myState === 'accepted') {
      // The accept response (or a poll that saw it): this device is in the call.
      return {
        ...withSession,
        session: { ...next, phase: 'joined', answeredAtMs: next.answeredAtMs ?? nowMs },
      };
    }
    return withSession;
  }

  // Outgoing.
  if (session.phase === 'starting') {
    next = { ...next, phase: call.state === 'active' ? 'joined' : 'ringing' };
  }
  if (call.state === 'active' && next.phase === 'ringing') {
    next = { ...next, phase: 'joined' };
  }
  if (call.state === 'active' && next.answeredAtMs === null) {
    next = { ...next, answeredAtMs: nowMs };
  }
  return { ...withSession, session: next };
}

function applyEvent(state: CallStoreState, event: CallEvent, viewer: CallViewer, nowMs: number): CallStoreState {
  const session = state.session;
  if (!session || session.callId !== event.callId || session.phase === 'ended') {
    return state;
  }
  const rankBefore = stateRank(session.serverState);
  const forward = event.state !== null && stateRank(event.state) >= rankBefore;
  let next: CallSession = forward ? { ...session, serverState: event.state } : session;

  if (event.state !== null && !isLiveState(event.state) && forward) {
    return endSession(
      { ...state, session: next },
      outcomeForFinalState(event.state, session.direction, event.endReason),
      event.state,
    );
  }

  switch (event.name) {
    case 'call.accepted': {
      if (event.byUserId === viewer.userId) {
        // My own accept. From another device it means stop ringing here.
        const fromHere = event.deviceId !== null && event.deviceId === viewer.deviceId;
        if (!fromHere && session.direction === 'incoming' && session.phase === 'ringing') {
          return endSession({ ...state, session: next }, 'answeredElsewhere');
        }
        return { ...state, session: next };
      }
      if (session.direction === 'outgoing' && (next.phase === 'ringing' || next.phase === 'starting')) {
        next = { ...next, phase: 'joined' };
      }
      // Someone else answering a group call that still rings here does not start this user's clock.
      const ringingHere = session.direction === 'incoming' && session.phase === 'ringing';
      if (next.answeredAtMs === null && !ringingHere) {
        next = { ...next, answeredAtMs: nowMs };
      }
      return { ...state, session: next };
    }
    case 'call.declined':
      if (event.byUserId === viewer.userId && session.direction === 'incoming' && session.phase === 'ringing') {
        return endSession({ ...state, session: next }, 'declinedElsewhere');
      }
      return { ...state, session: next };
    case 'call.missed':
      // The call goes on (group) but this user is no longer rung.
      if (session.direction === 'incoming' && session.phase === 'ringing') {
        return endSession({ ...state, session: next }, 'missed');
      }
      return { ...state, session: next };
    default:
      return { ...state, session: next };
  }
}

function newSession(
  fields: Pick<CallSession, 'key' | 'callId' | 'conversationId' | 'kind' | 'direction' | 'phase' | 'serverState'> &
    Partial<Pick<CallSession, 'peerName' | 'isGroup' | 'join' | 'participants'>>,
): CallSession {
  return {
    media: 'idle',
    answeredAtMs: null,
    outcome: null,
    peerName: null,
    isGroup: false,
    join: false,
    participants: [],
    e2ee: null,
    ...fields,
  };
}

function newIncoming(
  state: CallStoreState,
  key: number,
  fields: { callId: number; conversationId: number; kind: CallKind; serverState: CallServerState },
  peerName: string | null,
  isGroup = false,
  participants: CallParticipant[] = [],
): CallStoreState {
  if (state.finished.includes(fields.callId)) {
    return state;
  }
  if (isSessionLive(state.session)) {
    // Already in or ringing for a call here. The same call twice is a no-op;
    // another one is not shown (the server records this user as busy).
    return state;
  }
  // A group call can already be active while this user is still rung (the record says so).
  if (fields.serverState !== 'ringing' && !(isGroup && fields.serverState === 'active')) {
    return state;
  }
  return {
    ...state,
    session: newSession({
      key,
      callId: fields.callId,
      conversationId: fields.conversationId,
      kind: fields.kind,
      direction: 'incoming',
      phase: 'ringing',
      serverState: fields.serverState,
      peerName,
      isGroup,
      participants,
    }),
    controls: initialControls(fields.kind),
    quality: 'good',
  };
}

export function callReducer(state: CallStoreState, action: CallAction): CallStoreState {
  switch (action.type) {
    case 'startRequested':
      if (isSessionLive(state.session)) {
        return state;
      }
      return {
        ...state,
        notice: null,
        session: newSession({
          key: action.key,
          callId: null,
          conversationId: action.conversationId,
          kind: action.kind,
          direction: 'outgoing',
          phase: 'starting',
          serverState: null,
          peerName: action.peerName,
          isGroup: action.isGroup ?? false,
        }),
        controls: initialControls(action.kind),
        quality: 'good',
      };
    case 'joinRequested': {
      const { call } = action;
      if (isSessionLive(state.session) || !isLiveState(call.state)) {
        return state;
      }
      return {
        ...state,
        notice: null,
        session: newSession({
          key: action.key,
          callId: call.id,
          conversationId: call.conversationId,
          kind: call.kind,
          direction: 'incoming',
          phase: 'accepting',
          serverState: call.state,
          peerName: action.peerName,
          isGroup: true,
          join: true,
          participants: call.participants,
        }),
        controls: initialControls(call.kind),
        quality: 'good',
      };
    }
    case 'incoming': {
      const { event } = action;
      if (event.name !== 'call.ringing' || event.initiatorUserId === null || event.state === null) {
        return state;
      }
      return newIncoming(
        state,
        action.key,
        {
          callId: event.callId,
          conversationId: event.conversationId,
          kind: event.kind ?? 'audio',
          serverState: event.state,
        },
        action.peerName,
        action.isGroup,
      );
    }
    case 'incomingRecord': {
      const { call } = action;
      if (call.isOutgoing || call.myState !== 'ringing') {
        return state;
      }
      return newIncoming(
        state,
        action.key,
        { callId: call.id, conversationId: call.conversationId, kind: call.kind, serverState: call.state },
        action.peerName,
        // The list holds this user too: more than two people means a group.
        Boolean(action.isGroup) || call.participants.length > 2,
        call.participants,
      );
    }
    case 'snapshot':
      return applySnapshot(state, action.call, action.viewer, action.nowMs);
    case 'event':
      return applyEvent(state, action.event, action.viewer, action.nowMs);
    case 'adoptExisting': {
      const session = state.session;
      if (!session || session.key !== action.key || session.phase !== 'starting') {
        return state;
      }
      // A group call this user left goes on and may be joined again.
      if (state.finished.includes(action.callId) && !session.isGroup) {
        return endSession(state, 'ended');
      }
      return {
        ...state,
        session: {
          ...session,
          callId: action.callId,
          direction: 'incoming',
          phase: 'accepting',
          join: session.isGroup,
        },
      };
    }
    case 'acceptRequested': {
      const session = state.session;
      if (!session || session.direction !== 'incoming' || session.phase !== 'ringing') {
        return state;
      }
      return { ...state, session: { ...session, phase: 'accepting' } };
    }
    case 'acceptRejected': {
      // A retryable failure (network): ring again so the user can try once more.
      const session = state.session;
      if (!session || session.phase !== 'accepting') {
        return state;
      }
      // A join from the banner never rang: it simply fails, and the banner offers it again.
      if (session.join) {
        return endSession(state, 'failed');
      }
      return { ...state, session: { ...session, phase: 'ringing' } };
    }
    case 'media': {
      const session = state.session;
      if (!session || session.phase === 'ended') {
        // Connected after the call ended: stays ended (the engine drops the room).
        return state;
      }
      let next: CallSession = { ...session, media: action.status, e2ee: session.e2ee ?? action.e2ee ?? null };
      if (action.status === 'connected' && session.phase === 'accepting') {
        next = { ...next, phase: 'joined', serverState: 'active' };
      }
      if (next.phase === 'joined' && next.answeredAtMs === null && action.status === 'connected') {
        next = { ...next, answeredAtMs: action.nowMs ?? null };
      }
      return { ...state, session: next };
    }
    case 'end':
      return endSession(state, action.outcome);
    case 'clear':
      if (!state.session || state.session.key !== action.key || state.session.phase !== 'ended') {
        return state;
      }
      return {
        ...state,
        session: null,
        quality: 'good',
        notice: state.notice?.kind === 'micUnavailable' ? null : state.notice,
      };
    case 'notice':
      return { ...state, notice: action.notice };
    case 'controls':
      return { ...state, controls: { ...state.controls, ...action.patch } };
    case 'quality':
      return state.quality === action.quality ? state : { ...state, quality: action.quality };
    case 'peerName':
      if (!state.session || state.session.key !== action.key || state.session.peerName) {
        return state;
      }
      return { ...state, session: { ...state.session, peerName: action.peerName } };
    default:
      return state;
  }
}
