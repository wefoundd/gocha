import { readCallError, type CallApi, type CallError } from './callApi';
import {
  callReducer,
  initialCallState,
  isSessionLive,
  outcomeForFinalState,
  type CallAction,
  type CallOutcome,
  type CallSession,
  type CallStoreState,
} from './callState';
import {
  E2eeSetupError,
  E2eeUnsupportedError,
  type CallMedia,
  type CallMediaSession,
  type CallVideoRef,
  type MediaEvent,
  type RemoteMedia,
} from './media/types';
import type { Ringer } from './ringer';
import {
  isLiveState,
  parseCallEvent,
  type CallEvent,
  type CallJoin,
  type CallKind,
  type CallRecord,
  type CallServerState,
} from './types';

/**
 * Drives one account's calls: the REST signalling (calls-backend.md), the
 * `call.*` socket events, polling while the socket is not live, the LiveKit
 * room and the in-app ring. React reads it through `CallProvider`.
 *
 * Session rule: nothing here signs anyone out. Every API failure becomes a
 * call outcome; a 401 on a call route ends the call screen and nothing else.
 */

export type CallEngineDeps = {
  api: CallApi;
  loadMedia: () => Promise<CallMedia>;
  userId: number;
  deviceId: () => string | null;
  ringer: Ringer;
  isSocketLive: () => boolean;
  /** Chat name for the conversation, when the chat list has it. */
  peerNameFor?: (conversationId: number) => string | null;
  /** Whether the conversation is a group, when the chat list knows it. */
  isGroupChat?: (conversationId: number) => boolean;
  now?: () => number;
  /** Whether the app starts in front (`AppState.currentState === 'active'`). Default true. */
  foreground?: boolean;
};

export type CallSnapshot = CallStoreState & {
  /** `calls.enabled` from /api/meta; false hides every call button. */
  enabled: boolean;
  video: { local: CallVideoRef | null; remote: CallVideoRef | null };
  /** Everyone else in the room (group layouts), loudest first. */
  remotes: RemoteMedia[];
  /** Group call on a weak connection: incoming video is paused. */
  audioOnly: boolean;
  /** The call is end-to-end encrypted and every track in it is encrypted right now. */
  encrypted: boolean;
  /** The live call in the open group chat, for its banner. */
  chatCall: ChatCallState | null;
  supportsSpeaker: boolean;
};

export type ChatCallState = { conversationId: number; call: CallRecord | null };

/** Session poll while the socket is not live, and the slow safety net while it is. */
export const POLL_RINGING_MS = 2_000;
export const POLL_LIVE_SOCKET_MS = 15_000;
/** Looking for an incoming call while there is no socket to announce one. */
export const POLL_INCOMING_MS = 5_000;
/** The open group chat's banner while there is no socket to announce a call there. */
export const POLL_CHAT_CALL_MS = 5_000;
/** Coalesces bursts of `call.*` events into one read. */
const REFRESH_DEBOUNCE_MS = 300;
/** How long the ended screen stays before it closes itself. */
export const ENDED_VISIBLE_MS = 1_800;
/** Token refresh attempts after the room was lost (the server grace is 15 s). */
const RECOVER_DELAYS_MS = [500, 2_000, 4_000];
/**
 * Local ring cap: the server ring timeout (45 s, calls-backend.md section 2) plus 10 s.
 * Past it a ring ends here even if the network is down and no event or poll arrives.
 */
export const RING_CAP_MS = 55_000;

export class CallEngine {
  private state: CallStoreState = initialCallState;
  private snapshot: CallSnapshot;
  private enabled = false;
  private video: CallSnapshot['video'] = { local: null, remote: null };
  private remotes: RemoteMedia[] = [];
  private audioOnly = false;
  private encrypted = false;
  private chatCall: ChatCallState | null = null;
  private chatTimer: ReturnType<typeof setTimeout> | null = null;
  private chatRequest = 0;
  private refreshTimer: ReturnType<typeof setTimeout> | null = null;
  private supportsSpeaker = false;
  private listeners = new Set<() => void>();
  private keySeq = 0;
  private media: CallMediaSession | null = null;
  private mediaKey: number | null = null;
  private permissions = { microphone: true, camera: true };
  private pollTimer: ReturnType<typeof setTimeout> | null = null;
  private clearTimer: ReturnType<typeof setTimeout> | null = null;
  private recoverTimer: ReturnType<typeof setTimeout> | null = null;
  private ringCapTimer: ReturnType<typeof setTimeout> | null = null;
  private ringCapKey: number | null = null;
  private foreground: boolean;
  private disposed = false;
  private readonly now: () => number;

  constructor(private readonly deps: CallEngineDeps) {
    this.now = deps.now ?? Date.now;
    this.foreground = deps.foreground ?? true;
    this.snapshot = this.buildSnapshot();
  }

  // ---- store -------------------------------------------------------------

  getSnapshot = (): CallSnapshot => this.snapshot;

  subscribe = (listener: () => void): (() => void) => {
    this.listeners.add(listener);
    return () => this.listeners.delete(listener);
  };

  private buildSnapshot(): CallSnapshot {
    return {
      ...this.state,
      enabled: this.enabled,
      video: this.video,
      remotes: this.remotes,
      audioOnly: this.audioOnly,
      encrypted: this.encrypted,
      chatCall: this.chatCall,
      supportsSpeaker: this.supportsSpeaker,
    };
  }

  private notify(): void {
    this.snapshot = this.buildSnapshot();
    this.listeners.forEach((listener) => listener());
  }

  private dispatch(action: CallAction): void {
    if (this.disposed) return;
    const before = this.state;
    const after = callReducer(before, action);
    if (after === before) return;
    this.state = after;
    this.afterChange(before.session, after.session);
    this.notify();
  }

  private get viewer() {
    return { userId: this.deps.userId, deviceId: this.deps.deviceId() };
  }

  private current(key: number): CallSession | null {
    // A disposed engine has no current call: late connects and retries must stop.
    if (this.disposed) return null;
    const session = this.state.session;
    return session && session.key === key && session.phase !== 'ended' ? session : null;
  }

  private afterChange(before: CallSession | null, after: CallSession | null): void {
    const ringing = after?.direction === 'incoming' && after.phase === 'ringing';
    if (ringing) this.deps.ringer.start();
    else this.deps.ringer.stop();

    if (after?.phase === 'ended' && before?.phase !== 'ended') {
      this.dropMedia();
      this.clearRecover();
      const key = after.key;
      if (this.clearTimer) clearTimeout(this.clearTimer);
      this.clearTimer = setTimeout(() => {
        this.clearTimer = null;
        this.dispatch({ type: 'clear', key });
      }, ENDED_VISIBLE_MS);
    }
    if (before?.key !== after?.key || before?.callId !== after?.callId || before?.phase !== after?.phase) {
      this.schedulePoll();
      const conversationId = after?.conversationId ?? before?.conversationId;
      if (conversationId !== undefined && conversationId === this.chatCall?.conversationId) {
        this.refreshChatCall(REFRESH_DEBOUNCE_MS);
      }
    }
    this.updateRingCap(after);
  }

  /** Starts the local ring cap when a ring starts, stops it once answered or over. */
  private updateRingCap(session: CallSession | null): void {
    const ringing =
      session !== null &&
      (session.phase === 'ringing' || (session.phase === 'starting' && session.direction === 'outgoing'));
    if (!ringing) {
      this.clearRingCap();
      return;
    }
    if (this.ringCapKey === session.key) return;
    this.clearRingCap();
    const key = session.key;
    this.ringCapKey = key;
    this.ringCapTimer = setTimeout(() => {
      this.ringCapTimer = null;
      const current = this.current(key);
      if (!current || (current.phase !== 'ringing' && current.phase !== 'starting')) return;
      if (current.direction === 'incoming') {
        this.dispatch({ type: 'end', outcome: 'missed' });
      } else {
        void this.hangUp('noAnswer');
      }
    }, RING_CAP_MS);
  }

  private clearRingCap(): void {
    if (this.ringCapTimer) clearTimeout(this.ringCapTimer);
    this.ringCapTimer = null;
    this.ringCapKey = null;
  }

  // ---- inputs from the app ------------------------------------------------

  setEnabled(enabled: boolean): void {
    if (this.enabled === enabled) return;
    this.enabled = enabled;
    this.notify();
    this.schedulePoll();
    if (enabled) this.refreshChatCall(0);
    else this.scheduleChatPoll();
  }

  setForeground(foreground: boolean): void {
    this.foreground = foreground;
    if (foreground) this.pollNow();
    else this.schedulePoll();
    if (foreground) this.refreshChatCall(0);
    else this.scheduleChatPoll();
  }

  /** The socket went live or down. */
  socketChanged(): void {
    this.schedulePoll();
    // Catch up once on what the socket may have missed, then poll only while it is down.
    this.refreshChatCall(0);
  }

  handleSocketEvent(name: string, payload: unknown): void {
    const event = parseCallEvent(name, payload);
    if (!event || this.disposed) return;
    if (event.name === 'call.ringing' && event.initiatorUserId !== this.deps.userId) {
      if (!isSessionLive(this.state.session) && this.enabled) {
        void this.ringFromServer(event);
        return;
      }
    }
    this.dispatch({ type: 'event', event, viewer: this.viewer, nowMs: this.now() });
    const session = this.state.session;
    if (session?.isGroup && session.callId === event.callId && isSessionLive(session)) {
      // Events carry ids only: read the call again for names and states (participant list).
      this.refreshSession();
    }
    if (event.conversationId === this.chatCall?.conversationId) {
      this.refreshChatCall(REFRESH_DEBOUNCE_MS);
    }
  }

  dismissNotice(): void {
    this.dispatch({ type: 'notice', notice: null });
  }

  // ---- actions ------------------------------------------------------------

  async start(conversationId: number, kind: CallKind, peerName: string | null, isGroup = false): Promise<void> {
    if (!this.enabled || isSessionLive(this.state.session)) return;
    const key = ++this.keySeq;
    this.dispatch({ type: 'startRequested', key, conversationId, kind, peerName, isGroup });

    const media = await this.prepareMedia(kind);
    if (!this.current(key)) return;
    if (!media) {
      // The call SDK did not load (offline, or a broken bundle): do not ring anyone.
      this.endWith(key, 'failed');
      return;
    }

    let result;
    try {
      result = await this.deps.api.start(conversationId, kind);
    } catch (error) {
      await this.onStartError(key, readCallError(error));
      return;
    }
    if (!this.current(key)) {
      // Hung up while the request was out: undo it on the server.
      void this.deps.api.cancel(result.call.id).catch(() => this.deps.api.leave(result.call.id).catch(() => undefined));
      return;
    }
    this.dispatch({ type: 'snapshot', call: result.call, viewer: this.viewer, nowMs: this.now() });
    if (result.join && this.current(key)) {
      await this.connectMedia(key, result.join);
    }
  }

  async accept(): Promise<void> {
    const session = this.state.session;
    if (!session || session.direction !== 'incoming' || session.phase !== 'ringing' || session.callId === null) {
      return;
    }
    this.dispatch({ type: 'acceptRequested' });
    await this.acceptCall(session.key, session.callId, session.kind);
  }

  /** Join a group call that is already going on (the chat banner). */
  async join(call: CallRecord, peerName: string | null): Promise<void> {
    const session = this.state.session;
    if (isSessionLive(session)) {
      // In another call here: offer to leave it, as a start would.
      if (session.callId !== call.id) {
        this.dispatch({
          type: 'notice',
          notice: { kind: 'alreadyInCall', callId: session.callId, conversationId: session.conversationId },
        });
      }
      return;
    }
    if (!this.enabled || !isLiveState(call.state)) return;
    const key = ++this.keySeq;
    this.dispatch({ type: 'joinRequested', key, call, peerName });
    if (this.current(key)) await this.acceptCall(key, call.id, call.kind);
  }

  decline(): void {
    const session = this.state.session;
    if (!session || session.direction !== 'incoming' || session.phase !== 'ringing' || session.callId === null) {
      return;
    }
    const callId = session.callId;
    this.dispatch({ type: 'end', outcome: 'ended' });
    void this.deps.api.decline(callId).catch(() => undefined);
  }

  /** Cancel, decline or leave, whichever fits. Resolves when the server has answered. */
  async hangUp(outcome: CallOutcome = 'ended'): Promise<void> {
    const session = this.state.session;
    if (!isSessionLive(session)) return;
    if (session.direction === 'incoming' && session.phase === 'ringing') {
      this.decline();
      return;
    }
    const callId = session.callId;
    const ringingOut = session.direction === 'outgoing' && session.serverState !== 'active';
    // Leaving a group call ends it only for this user; the others carry on.
    const left = outcome === 'ended' && session.isGroup && !ringingOut;
    this.dispatch({ type: 'end', outcome: left ? 'left' : outcome });
    if (callId === null) {
      // `start` is still out; it cancels the call when it returns.
      return;
    }
    await this.endOnServer(callId, ringingOut);
  }

  /** `ALREADY_IN_CALL`: hang up the call the server says this user is in. */
  async leaveOtherCall(callId: number): Promise<void> {
    this.dispatch({ type: 'notice', notice: null });
    if (this.state.session?.callId === callId) {
      await this.hangUp();
      return;
    }
    await this.deps.api.leave(callId).catch(() => undefined);
  }

  async toggleMute(): Promise<void> {
    const muted = !this.state.controls.muted;
    this.dispatch({ type: 'controls', patch: { muted } });
    if (this.media) {
      const enabled = await this.media.setMicrophoneEnabled(!muted);
      this.dispatch({ type: 'controls', patch: { muted: !enabled } });
    }
  }

  async toggleCamera(): Promise<void> {
    const cameraOn = !this.state.controls.cameraOn;
    this.dispatch({ type: 'controls', patch: { cameraOn } });
    if (this.media) {
      const on = await this.media.setCameraEnabled(cameraOn);
      this.dispatch({ type: 'controls', patch: { cameraOn: on } });
    }
  }

  async flipCamera(): Promise<void> {
    if (!this.media || !this.state.controls.cameraOn) return;
    const front = await this.media.flipCamera(!this.state.controls.frontCamera);
    this.dispatch({ type: 'controls', patch: { frontCamera: front } });
  }

  async toggleSpeaker(): Promise<void> {
    const speakerOn = !this.state.controls.speakerOn;
    this.dispatch({ type: 'controls', patch: { speakerOn } });
    await this.media?.setSpeaker(speakerOn).catch(() => undefined);
  }

  /** Sign-out or account switch: hang up while this account's token is still active. */
  async shutdown(): Promise<void> {
    await this.hangUp().catch(() => undefined);
    this.dropMedia();
  }

  /** The account is gone: stop everything locally (no requests). */
  dispose(): void {
    this.disposed = true;
    this.deps.ringer.stop();
    this.dropMedia();
    this.clearRecover();
    this.clearRingCap();
    if (this.pollTimer) clearTimeout(this.pollTimer);
    if (this.clearTimer) clearTimeout(this.clearTimer);
    if (this.chatTimer) clearTimeout(this.chatTimer);
    if (this.refreshTimer) clearTimeout(this.refreshTimer);
    this.pollTimer = null;
    this.clearTimer = null;
    this.chatTimer = null;
    this.refreshTimer = null;
    this.listeners.clear();
  }

  // ---- error codes --------------------------------------------------------

  private async onStartError(key: number, error: CallError | null): Promise<void> {
    switch (error?.code) {
      case 'CALL_IN_PROGRESS':
        // Both sides called at once, or a call is already ringing here: answer it.
        if (error.callId !== null) {
          this.dispatch({ type: 'adoptExisting', key, callId: error.callId });
          const session = this.current(key);
          if (session) await this.acceptCall(key, error.callId, session.kind);
          return;
        }
        this.endWith(key, 'failed');
        return;
      case 'ALREADY_IN_CALL':
        this.endWith(key, 'ended');
        this.dispatch({ type: 'clear', key });
        this.dispatch({
          type: 'notice',
          notice: { kind: 'alreadyInCall', callId: error.callId, conversationId: error.conversationId },
        });
        return;
      default:
        this.endWith(key, this.outcomeForError(error));
    }
  }

  private async onAcceptError(key: number, error: CallError | null): Promise<void> {
    if (!error) {
      // Network: let the user try again while it still rings.
      this.dispatch({ type: 'acceptRejected' });
      return;
    }
    if (error.code === 'ALREADY_IN_CALL') {
      this.endWith(key, 'ended');
      this.dispatch({ type: 'clear', key });
      this.dispatch({
        type: 'notice',
        notice: { kind: 'alreadyInCall', callId: error.callId, conversationId: error.conversationId },
      });
      return;
    }
    this.endWith(key, this.outcomeForError(error));
  }

  /** The outcome for a refused call request (calls-backend.md, section 5). */
  outcomeForError(error: CallError | null): CallOutcome {
    const session = this.state.session;
    switch (error?.code) {
      case 'CALL_ANSWERED_ELSEWHERE':
        return 'answeredElsewhere';
      case 'CALL_ENDED':
        return error.state && session
          ? outcomeForFinalState(error.state as CallServerState, session.direction, error.endReason)
          : 'ended';
      case 'CALL_NOT_RINGING':
      case 'CALL_ALREADY_ACCEPTED':
        return 'ended';
      case 'CALL_NOT_JOINED':
        // A fresh token after an outage, but the server already took us out of a group
        // call that goes on: the banner offers Join again.
        return session?.isGroup && error.state && isLiveState(error.state as CallServerState)
          ? 'disconnected'
          : 'failed';
      case 'USER_BLOCKED':
        return 'blocked';
      case 'CALL_GROUP_TOO_LARGE':
        return 'tooLarge';
      case 'CALLS_DISABLED':
        this.setEnabled(false);
        return 'unavailable';
      case 'CALL_UPDATE_REQUIRED':
        return 'updateRequired';
      case 'CALL_ENCRYPTION_UNAVAILABLE':
        return 'encryptionFailed';
      default:
        return 'failed';
    }
  }

  private endWith(key: number, outcome: CallOutcome): void {
    if (this.state.session?.key === key) {
      this.dispatch({ type: 'end', outcome });
    }
  }

  private async endOnServer(callId: number, ringingOut: boolean): Promise<void> {
    if (ringingOut) {
      try {
        await this.deps.api.cancel(callId);
        return;
      } catch (error) {
        // Answered in the meantime: leave instead.
        if (readCallError(error)?.code !== 'CALL_ALREADY_ACCEPTED') return;
      }
    }
    await this.deps.api.leave(callId).catch(() => undefined);
  }

  // ---- accept -------------------------------------------------------------

  private async acceptCall(key: number, callId: number, kind: CallKind): Promise<void> {
    const media = await this.prepareMedia(kind);
    if (!this.current(key)) return;
    if (!media) {
      this.dispatch({ type: 'acceptRejected' });
      return;
    }
    let result;
    try {
      result = await this.deps.api.accept(callId);
    } catch (error) {
      await this.onAcceptError(key, readCallError(error));
      return;
    }
    if (!this.current(key)) {
      // Ended here while the accept was out (e.g. sign-out): leave on the server.
      void this.deps.api.leave(callId).catch(() => undefined);
      return;
    }
    this.dispatch({ type: 'snapshot', call: result.call, viewer: this.viewer, nowMs: this.now() });
    if (result.join && this.current(key)) {
      await this.connectMedia(key, result.join);
    }
  }

  // ---- media --------------------------------------------------------------

  /** The microphone was refused or failed: show the call as muted and say why. */
  private micUnavailable(): void {
    this.dispatch({ type: 'controls', patch: { muted: true } });
    this.dispatch({ type: 'notice', notice: { kind: 'micUnavailable' } });
  }

  private warmMedia(): void {
    void this.deps.loadMedia().catch(() => undefined);
  }

  /** Loads the SDK and asks for permissions. Null when the SDK failed to load. */
  private async prepareMedia(kind: CallKind): Promise<CallMedia | null> {
    try {
      const media = await this.deps.loadMedia();
      this.supportsSpeaker = media.supportsSpeaker;
      this.permissions = await media.ensurePermissions(kind).catch(() => ({ microphone: true, camera: kind === 'video' }));
      if (!this.permissions.camera && this.state.controls.cameraOn) {
        this.dispatch({ type: 'controls', patch: { cameraOn: false } });
      }
      if (!this.permissions.microphone) {
        this.micUnavailable();
      }
      this.notify();
      return media;
    } catch {
      return null;
    }
  }

  private async connectMedia(key: number, join: CallJoin, attempt = 0): Promise<void> {
    const session = this.current(key);
    if (!session) return;
    // A call that was joined encrypted is never joined again in the clear (a rejoin or a new token).
    if (session.e2ee === true && !join.e2ee) {
      this.dropMedia();
      await this.hangUp('encryptionFailed');
      return;
    }
    this.dropMedia();
    this.dispatch({
      type: 'media',
      status: attempt === 0 ? 'connecting' : 'reconnecting',
      e2ee: join.e2ee !== null,
    });
    let connected: CallMediaSession;
    try {
      const media = await this.deps.loadMedia();
      const controls = this.state.controls;
      connected = await media.connect({
        url: join.url,
        token: join.token,
        kind: session.kind,
        e2ee: join.e2ee,
        microphone: this.permissions.microphone && !controls.muted,
        // Never a camera in a voice call (e.g. a video tap that was adopted into a voice call).
        camera: session.kind === 'video' && this.permissions.camera && controls.cameraOn,
        speaker: controls.speakerOn,
        group: session.isGroup,
        onEvent: (event) => this.onMediaEvent(key, event),
      });
    } catch (error) {
      // Never retried and never joined in the clear: leave the call and say why.
      if (error instanceof E2eeUnsupportedError || error instanceof E2eeSetupError) {
        if (this.current(key)) {
          await this.hangUp(error instanceof E2eeSetupError ? 'encryptionFailed' : 'updateRequired');
        }
        return;
      }
      this.recover(key, attempt);
      return;
    }
    if (!this.current(key)) {
      // The call ended while the room was connecting.
      void connected.disconnect();
      return;
    }
    this.media = connected;
    this.mediaKey = key;
    this.clearRecover();
    this.dispatch({ type: 'media', status: 'connected', nowMs: this.now() });
  }

  private onMediaEvent(key: number, event: MediaEvent): void {
    if (event.type !== 'disconnected' && !this.current(key)) {
      return;
    }
    switch (event.type) {
      case 'reconnecting':
        this.dispatch({ type: 'media', status: 'reconnecting' });
        return;
      case 'reconnected':
        this.dispatch({ type: 'media', status: 'connected', nowMs: this.now() });
        return;
      case 'micFailed':
        this.micUnavailable();
        return;
      case 'quality':
        this.dispatch({ type: 'quality', quality: event.poor ? 'poor' : 'good' });
        return;
      case 'video': {
        if (!this.current(key)) return;
        // Speaking and mute changes arrive often: only a real change re-renders the call screen.
        const sameVideo =
          sameRef(this.video.local, event.local) && sameRef(this.video.remote, event.remote);
        const sameRoster = sameRemotes(this.remotes, event.remotes);
        if (sameVideo && sameRoster) return;
        if (!sameVideo) this.video = { local: event.local, remote: event.remote };
        if (!sameRoster) this.remotes = event.remotes;
        this.notify();
        return;
      }
      case 'audioOnly':
        if (this.current(key)) {
          this.audioOnly = event.on;
          this.notify();
        }
        return;
      case 'encryption':
        if (this.current(key) && this.encrypted !== event.active) {
          this.encrypted = event.active;
          this.notify();
        }
        return;
      case 'e2eeFailed':
        // The media layer already left the room. No recover: leave the call.
        if (this.mediaKey === key) this.dropMedia();
        void this.hangUp('encryptionFailed');
        return;
      case 'disconnected':
        if (this.mediaKey !== key) return;
        this.media = null;
        this.mediaKey = null;
        this.video = { local: null, remote: null };
        this.remotes = [];
        this.audioOnly = false;
        this.encrypted = false;
        if (!this.current(key)) return;
        if (event.reason === 'duplicate') {
          // The same account joined from another device; that device has the call now.
          this.dispatch({ type: 'end', outcome: 'answeredElsewhere' });
        } else if (event.reason === 'closed') {
          // The server closed the room because the call is over: ask it how (declined, missed...).
          void this.endFromServer(key);
        } else if (event.reason === 'lost') {
          this.recover(key, 0);
        }
        return;
    }
  }

  private async endFromServer(key: number): Promise<void> {
    const callId = this.current(key)?.callId ?? null;
    let stillLive = false;
    if (callId !== null) {
      const call = await this.deps.api.get(callId).catch(() => null);
      if (call) this.applyRecord(call);
      stillLive = call !== null && isLiveState(call.state);
    }
    // Still live on the server but our room is gone (removed): this device is out. A group
    // call goes on without us (a long outage), and the banner offers Join: not "Call ended".
    this.endWith(key, stillLive && this.current(key)?.isGroup ? 'disconnected' : 'ended');
  }

  /** The room was lost or could not connect: a fresh token, then join again. */
  private recover(key: number, attempt: number): void {
    if (this.disposed) return;
    const session = this.current(key);
    if (!session || session.callId === null) return;
    if (attempt >= RECOVER_DELAYS_MS.length) {
      void this.hangUp('failed');
      return;
    }
    this.dispatch({ type: 'media', status: 'reconnecting' });
    const callId = session.callId;
    this.clearRecover();
    this.recoverTimer = setTimeout(async () => {
      this.recoverTimer = null;
      if (this.disposed || !this.current(key)) return;
      let result;
      try {
        result = await this.deps.api.token(callId);
      } catch (error) {
        const known = readCallError(error);
        if (!known || known.status === 429 || known.status >= 500) {
          this.recover(key, attempt + 1);
          return;
        }
        this.endWith(key, this.outcomeForError(known));
        return;
      }
      if (!this.current(key)) return;
      this.dispatch({ type: 'snapshot', call: result.call, viewer: this.viewer, nowMs: this.now() });
      if (result.join) await this.connectMedia(key, result.join, attempt + 1);
    }, RECOVER_DELAYS_MS[attempt]);
  }

  private clearRecover(): void {
    if (this.recoverTimer) clearTimeout(this.recoverTimer);
    this.recoverTimer = null;
  }

  private dropMedia(): void {
    const media = this.media;
    this.media = null;
    this.mediaKey = null;
    if (this.video.local || this.video.remote) {
      this.video = { local: null, remote: null };
    }
    this.remotes = [];
    this.audioOnly = false;
    this.encrypted = false;
    if (media) void media.disconnect().catch(() => undefined);
  }

  // ---- polling ------------------------------------------------------------

  private schedulePoll(): void {
    if (this.pollTimer) clearTimeout(this.pollTimer);
    this.pollTimer = null;
    if (this.disposed) return;
    const delay = this.pollDelay();
    if (delay === null) return;
    this.pollTimer = setTimeout(() => {
      this.pollTimer = null;
      void this.poll().finally(() => {
        if (!this.pollTimer) this.schedulePoll();
      });
    }, delay);
  }

  private pollNow(): void {
    if (this.pollDelay() === null) return;
    if (this.pollTimer) clearTimeout(this.pollTimer);
    this.pollTimer = null;
    void this.poll().finally(() => {
      if (!this.pollTimer) this.schedulePoll();
    });
  }

  /** Null: nothing to poll. */
  private pollDelay(): number | null {
    const session = this.state.session;
    const live = this.deps.isSocketLive();
    if (isSessionLive(session)) {
      if (session.callId === null) return null;
      return live ? POLL_LIVE_SOCKET_MS : POLL_RINGING_MS;
    }
    // No socket to announce a ring: look for one while the app is in front.
    if (this.enabled && !live && this.foreground && !session) return POLL_INCOMING_MS;
    return null;
  }

  private async poll(): Promise<void> {
    const session = this.state.session;
    try {
      if (isSessionLive(session) && session.callId !== null) {
        const call = await this.deps.api.get(session.callId);
        if (call) this.applyRecord(call);
        return;
      }
      if (!session && this.enabled) {
        const [newest] = await this.deps.api.recent(1);
        if (newest && !isSessionLive(this.state.session)) {
          const key = ++this.keySeq;
          this.dispatch({
            type: 'incomingRecord',
            key,
            call: newest,
            peerName: this.deps.peerNameFor?.(newest.conversationId) ?? this.peerFromRecord(newest),
            isGroup: this.deps.isGroupChat?.(newest.conversationId),
          });
          if (this.current(key)) this.warmMedia();
        }
      }
    } catch (error) {
      const known = readCallError(error);
      if (known?.code === 'CALLS_DISABLED') {
        this.setEnabled(false);
        if (isSessionLive(this.state.session)) this.dispatch({ type: 'end', outcome: 'unavailable' });
      } else if (known && (known.status === 403 || known.status === 404) && isSessionLive(this.state.session)) {
        // No longer a member of the chat, or the call is gone.
        this.dispatch({ type: 'end', outcome: 'ended' });
      }
      // Anything else (network, 429, 5xx, 401): try again on the next tick.
    }
  }

  private applyRecord(call: CallRecord): void {
    this.dispatch({ type: 'snapshot', call, viewer: this.viewer, nowMs: this.now() });
  }

  private peerFromRecord(call: CallRecord): string | null {
    return call.participants.find((row) => row.userId !== this.deps.userId)?.name || null;
  }

  /**
   * A `call.ringing` event only rings after `GET /calls/{id}` says the call still
   * rings for this user, so a late or replayed event for a dead call stays silent.
   * If the read fails for a network reason the event alone is trusted (the ring
   * cap and the next poll still end it); a 403/404 means no ring.
   */
  private async ringFromServer(event: CallEvent): Promise<void> {
    let call: CallRecord | null = null;
    try {
      call = await this.deps.api.get(event.callId);
    } catch (error) {
      if (readCallError(error) !== null || this.disposed) return;
    }
    if (this.disposed || isSessionLive(this.state.session) || !this.enabled) return;
    const key = ++this.keySeq;
    const knownName = this.deps.peerNameFor?.(event.conversationId) ?? null;
    const isGroup = this.deps.isGroupChat?.(event.conversationId);
    if (call) {
      this.dispatch({ type: 'incomingRecord', key, call, peerName: knownName ?? this.peerFromRecord(call), isGroup });
    } else {
      this.dispatch({ type: 'incoming', key, event, peerName: knownName, isGroup });
    }
    if (this.current(key)) this.warmMedia();
  }

  // ---- group calls: the session's participant list and the chat banner ---

  /** Reads the current call again (debounced): names and states for the participant list. */
  private refreshSession(): void {
    if (this.refreshTimer || this.disposed) return;
    this.refreshTimer = setTimeout(() => {
      this.refreshTimer = null;
      const callId = this.state.session?.callId;
      if (!isSessionLive(this.state.session) || callId == null) return;
      void this.deps.api
        .get(callId)
        .then((call) => {
          if (call) this.applyRecord(call);
        })
        .catch(() => undefined);
    }, REFRESH_DEBOUNCE_MS);
  }

  /**
   * The open group chat shows "Call in progress · Join". Read once when it opens,
   * on `call.*` events for it, and every POLL_CHAT_CALL_MS only while calls are on,
   * the socket is down and the app is in front. Returns the stop function.
   * An arrow property, so React effects can depend on it (stable per engine).
   */
  watchChat = (conversationId: number): (() => void) => {
    if (this.disposed) return () => undefined;
    this.chatCall = { conversationId, call: null };
    this.chatRequest += 1;
    this.notify();
    this.refreshChatCall(0);
    return () => {
      if (this.chatCall?.conversationId !== conversationId) return;
      this.chatCall = null;
      this.chatRequest += 1;
      if (this.chatTimer) clearTimeout(this.chatTimer);
      this.chatTimer = null;
      this.notify();
    };
  };

  /** This device is in (or ringing for) a call in the watched chat: the session already says it all. */
  private inWatchedChat(): boolean {
    const session = this.state.session;
    return isSessionLive(session) && session.conversationId === this.chatCall?.conversationId;
  }

  private refreshChatCall(delayMs: number): void {
    if (this.chatTimer) clearTimeout(this.chatTimer);
    this.chatTimer = null;
    // Read again once the session ends (afterChange calls this then).
    if (this.disposed || !this.chatCall || !this.enabled || this.inWatchedChat()) return;
    this.chatTimer = setTimeout(() => {
      this.chatTimer = null;
      void this.readChatCall();
    }, delayMs);
  }

  private scheduleChatPoll(): void {
    if (this.chatTimer) clearTimeout(this.chatTimer);
    this.chatTimer = null;
    if (this.disposed || !this.chatCall || !this.enabled || this.deps.isSocketLive() || !this.foreground) return;
    if (this.inWatchedChat()) return;
    this.chatTimer = setTimeout(() => {
      this.chatTimer = null;
      void this.readChatCall();
    }, POLL_CHAT_CALL_MS);
  }

  private async readChatCall(): Promise<void> {
    const watched = this.chatCall;
    if (!watched || !this.enabled || this.disposed) return;
    const request = ++this.chatRequest;
    let call: CallRecord | null | undefined;
    try {
      call = await this.deps.api.active(watched.conversationId);
    } catch (error) {
      const known = readCallError(error);
      if (known?.code === 'CALLS_DISABLED') this.setEnabled(false);
      // No longer a member (403) or the chat is gone (404): no banner.
      else if (known?.status === 403 || known?.status === 404) call = null;
    }
    // Dropped: the chat closed, another one opened, or a newer read started.
    if (this.disposed || request !== this.chatRequest || this.chatCall?.conversationId !== watched.conversationId) {
      return;
    }
    if (call !== undefined) {
      const live = call !== null && isLiveState(call.state) ? call : null;
      this.chatCall = { conversationId: watched.conversationId, call: live };
      this.notify();
    }
    this.scheduleChatPoll();
  }
}

function sameRef(a: CallVideoRef | null, b: CallVideoRef | null): boolean {
  // The handle object is rebuilt on every event; the track inside it is what a view attaches.
  const track = (ref: CallVideoRef) => (ref.handle as { track?: unknown } | null)?.track;
  return a === b || (a !== null && b !== null && a.id === b.id && track(a) === track(b));
}

function sameRemotes(a: RemoteMedia[], b: RemoteMedia[]): boolean {
  return (
    a.length === b.length &&
    a.every((row, i) => {
      const other = b[i];
      return (
        row.userId === other.userId &&
        row.micOn === other.micOn &&
        row.speaking === other.speaking &&
        sameRef(row.video, other.video)
      );
    })
  );
}
