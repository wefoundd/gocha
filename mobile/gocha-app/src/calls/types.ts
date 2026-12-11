/**
 * Call wire types (docs/design/calls-backend.md, sections 5 and 6) and
 * defensive parsers. The server is the source of truth; anything that does
 * not parse is dropped rather than trusted.
 */

export type CallKind = 'audio' | 'video';

/** `ringing` and `active` are live; the other four are final. */
export type CallServerState = 'ringing' | 'active' | 'ended' | 'missed' | 'declined' | 'cancelled';

export type CallParticipantState =
  | 'invited'
  | 'ringing'
  | 'accepted'
  | 'declined'
  | 'missed'
  | 'left';

export type CallParticipant = {
  userId: number;
  name: string;
  state: CallParticipantState | string;
};

/** `GET /api/calls/{id}` and the `call` of every action response. */
export type CallRecord = {
  id: number;
  conversationId: number;
  kind: CallKind;
  state: CallServerState;
  endReason: string | null;
  initiatorUserId: number;
  isOutgoing: boolean;
  startedAt: string | null;
  answeredAt: string | null;
  endedAt: string | null;
  durationSec: number | null;
  myState: CallParticipantState | string | null;
  participants: CallParticipant[];
};

/**
 * End-to-end media key of one call (1B-07, calls-backend.md section 12): 32 random
 * bytes as base64 text, the same for everyone in the call. Null: the call is not
 * end-to-end encrypted. It lives in memory for the length of the call only: never
 * stored, logged or shown.
 */
export type CallE2ee = { key: string; keyIndex: number };

/** Sent on every call request: this build can join an encrypted call. */
export const CALL_E2EE_HEADER = 'X-Gocha-Call-E2EE';

/**
 * Whether this build can use the key as sent. The server sends base64 of 32 bytes
 * (44 characters) at index 0; anything else is a format this build does not know,
 * and the call is refused rather than joined in the clear.
 */
export function isUsableCallE2ee(e2ee: CallE2ee): boolean {
  return /^[A-Za-z0-9+/]{43}=$/.test(e2ee.key) && e2ee.keyIndex === 0;
}

/** What the media layer needs to enter the room. */
export type CallJoin = {
  url: string;
  token: string;
  room: string;
  e2ee: CallE2ee | null;
};

export const CALL_EVENTS = [
  'call.ringing',
  'call.accepted',
  'call.declined',
  'call.cancelled',
  'call.missed',
  'call.ended',
  'call.participant',
] as const;
export type CallEventName = (typeof CALL_EVENTS)[number];

export type CallEvent = {
  name: CallEventName;
  callId: number;
  conversationId: number;
  kind: CallKind | null;
  /** The call's state after the event (`callState` on `call.participant`). */
  state: CallServerState | null;
  endReason: string | null;
  initiatorUserId: number | null;
  byUserId: number | null;
  /** Only in the accepting user's own copy of `call.accepted`. */
  deviceId: string | null;
  durationSec: number | null;
};

const LIVE_STATES: readonly string[] = ['ringing', 'active'];
const ALL_STATES: readonly string[] = [...LIVE_STATES, 'ended', 'missed', 'declined', 'cancelled'];

export function isLiveState(state: CallServerState | null | undefined): boolean {
  return state != null && LIVE_STATES.includes(state);
}

/** 0 ringing, 1 active, 2 final. A call never moves to a lower rank. */
export function stateRank(state: CallServerState | null | undefined): number {
  if (state === 'ringing') return 0;
  if (state === 'active') return 1;
  return state == null ? -1 : 2;
}

function asInt(value: unknown): number | null {
  const number = typeof value === 'string' && value.trim() !== '' ? Number(value) : value;
  return typeof number === 'number' && Number.isInteger(number) && number > 0 ? number : null;
}

function asState(value: unknown): CallServerState | null {
  return typeof value === 'string' && ALL_STATES.includes(value) ? (value as CallServerState) : null;
}

function asKind(value: unknown): CallKind | null {
  return value === 'audio' || value === 'video' ? value : null;
}

function asString(value: unknown): string | null {
  return typeof value === 'string' && value !== '' ? value : null;
}

function asDuration(value: unknown): number | null {
  return typeof value === 'number' && Number.isFinite(value) && value >= 0 ? Math.round(value) : null;
}

export function parseCallRecord(raw: unknown): CallRecord | null {
  if (!raw || typeof raw !== 'object') {
    return null;
  }
  const value = raw as Record<string, unknown>;
  const id = asInt(value.id);
  const conversationId = asInt(value.conversationId);
  const state = asState(value.state);
  const initiatorUserId = asInt(value.initiatorUserId);
  if (id === null || conversationId === null || state === null || initiatorUserId === null) {
    return null;
  }
  const participants = Array.isArray(value.participants)
    ? value.participants
        .map((row) => {
          if (!row || typeof row !== 'object') return null;
          const entry = row as Record<string, unknown>;
          const userId = asInt(entry.userId);
          if (userId === null) return null;
          return {
            userId,
            name: asString(entry.name) ?? '',
            state: asString(entry.state) ?? 'invited',
          };
        })
        .filter((row): row is CallParticipant => row !== null)
    : [];
  return {
    id,
    conversationId,
    kind: asKind(value.kind) ?? 'audio',
    state,
    endReason: asString(value.endReason),
    initiatorUserId,
    isOutgoing: Boolean(value.isOutgoing),
    startedAt: asString(value.startedAt),
    answeredAt: asString(value.answeredAt),
    endedAt: asString(value.endedAt),
    durationSec: asDuration(value.durationSec),
    myState: asString(value.myState),
    participants,
  };
}

export function parseCallJoin(raw: unknown): CallJoin | null {
  if (!raw || typeof raw !== 'object') {
    return null;
  }
  const value = raw as Record<string, unknown>;
  const url = asString(value.url);
  const token = asString(value.token);
  const room = asString(value.room);
  if (!url || !token || !room) {
    // The `null` provider: signalling works but there is no media to join.
    return null;
  }
  // Fails closed: anything other than null/absent counts as "encryption asked for",
  // even when it does not parse, so the join is refused rather than made in the clear.
  let e2ee: CallE2ee | null = null;
  if (value.e2ee !== null && value.e2ee !== undefined) {
    const raw2 = typeof value.e2ee === 'object' ? (value.e2ee as Record<string, unknown>) : {};
    e2ee = {
      key: asString(raw2.key) ?? '',
      // Not a number: -1, which `isUsableCallE2ee` refuses.
      keyIndex: typeof raw2.keyIndex === 'number' ? raw2.keyIndex : -1,
    };
  }
  return { url, token, room, e2ee };
}

export function parseCallEvent(name: string, raw: unknown): CallEvent | null {
  if (!(CALL_EVENTS as readonly string[]).includes(name) || !raw || typeof raw !== 'object') {
    return null;
  }
  const value = raw as Record<string, unknown>;
  const callId = asInt(value.callId);
  const conversationId = asInt(value.conversationId);
  if (callId === null || conversationId === null) {
    return null;
  }
  return {
    name: name as CallEventName,
    callId,
    conversationId,
    kind: asKind(value.kind),
    state: asState(name === 'call.participant' ? value.callState : value.state),
    endReason: asString(value.endReason),
    initiatorUserId: asInt(value.initiatorUserId),
    byUserId: asInt(value.byUserId),
    deviceId: asString(value.deviceId),
    durationSec: asDuration(value.durationSec),
  };
}

/** `2:14`, or `1:02:03` past an hour. */
export function formatCallDuration(totalSeconds: number): string {
  const seconds = Math.max(0, Math.floor(totalSeconds));
  const hours = Math.floor(seconds / 3600);
  const minutes = Math.floor((seconds % 3600) / 60);
  const rest = String(seconds % 60).padStart(2, '0');
  return hours > 0 ? `${hours}:${String(minutes).padStart(2, '0')}:${rest}` : `${minutes}:${rest}`;
}
