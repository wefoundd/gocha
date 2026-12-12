import type { StructuredCardData } from '../components/ui/structuredCardModel';

export type MessageStatus = 'sent' | 'delivered' | 'read';

export type MessageType =
  | 'text'
  | 'image'
  | 'video'
  | 'voice'
  | 'sticker'
  | 'emoji'
  | 'file'
  | 'offer'
  | 'poll'
  | 'rsvp'
  /** A community ride (2-06). Drawn only from `card`; no old `post` drawing. */
  | 'ride'
  /** A call-log entry the server writes when a call is over (1B-02). */
  | 'call'
  /** Order and reservation cards in business chats (3-11). Drawn only from `card`. */
  | 'order'
  | 'reservation';

export type CallLogInfo = {
  id: number | null;
  kind: 'audio' | 'video';
  /** Final call state: ended, missed, declined or cancelled. */
  state: string;
  endReason: string | null;
  durationSec: number | null;
  initiatorUserId: number;
};

export type OfferPost = {
  title: string;
  description: string;
  location: string;
  locationKind: string;
  imageUrl: string | null;
  status: 'available' | 'taken' | string;
  quantity: number;
  claimedCount: number;
  claimedByUserId?: number | null;
  claimedByName?: string | null;
  myClaimed: boolean;
  canClaim: boolean;
  canMarkTaken: boolean;
  canRelease: boolean;
  canUnclaim: boolean;
};

export type PollOption = {
  id: string;
  text: string;
  count: number;
  selected: boolean;
  voters: { userId: number; name: string }[];
};

export type PollPost = {
  kind: 'vote' | 'multi' | string;
  question: string;
  anonymous: boolean;
  closed: boolean;
  options: PollOption[];
  totalVotes: number;
  myChoices: string[];
  canClose: boolean;
};

export type RsvpPost = {
  title: string;
  when: string;
  where: string;
  closed: boolean;
  counts: { going: number; maybe: number; cant: number };
  voters: Record<string, { userId: number; name: string }[]>;
  myChoice: string | null;
  canClose: boolean;
};

/** `post.ride` (2-06), resolved for this viewer. The card is drawn from `card`. */
export type RidePost = {
  origin: string;
  destination: string;
  /** `YYYY-MM-DD`. */
  date: string;
  /** `HH:mm`. */
  time: string;
  seats: number;
  seatsTaken: number;
  seatsLeft: number;
  full: boolean;
  closed: boolean;
  riders: { userId: number; name: string }[];
  myJoined: boolean;
  canJoin: boolean;
  canLeave: boolean;
  canClose: boolean;
};

export type MessagePost = {
  offer?: OfferPost;
  poll?: PollPost;
  rsvp?: RsvpPost;
  ride?: RidePost;
};

export type ChatMessage = {
  /** The server's id, or a client id (pending-...) until the server has answered. */
  id: string;
  /** The server's position in the conversation; absent on device-only messages. */
  sequence?: number;
  type: MessageType;
  text?: string;
  originalText?: string;
  isTranslated?: boolean;
  sourceLanguage?: string;
  stickerKey?: string;
  fileName?: string;
  mediaUrl?: string;
  mimeType?: string;
  /** Size in bytes of a voice note or file. */
  fileSize?: number;
  durationSec?: number;
  /** Voice notes only (2-08): absent when there is nothing to show. */
  transcript?: import('./voiceTranscript').VoiceTranscript;
  /** Gocha AI answers only (4-08 Find it): messages of the user's chats the answer points to. */
  foundMessages?: import('../api/client').FoundMessage[];
  /** Gocha AI answers only (4-09 AI ordering): drafts the person reviews; nothing is sent until they tap. */
  aiDrafts?: import('./aiOrdering').AiDraft[];
  /**
   * Only on a message this device is still uploading (or failed to). Absent on
   * everything that came from the server.
   */
  sendState?: 'sending' | 'failed';
  /** Upload progress from 0 to 1 while `sendState` is `sending`. */
  uploadProgress?: number;
  /** Why the send failed, in words for the sender. */
  sendError?: string;
  /** False when sending again cannot work (too large, wrong type, blocked). */
  canRetry?: boolean;
  sentAt: string;
  sentAtMs?: number;
  expiresAtMs?: number;
  isOutgoing: boolean;
  status?: MessageStatus;
  replyToId?: string;
  starred?: boolean;
  selfDestructSec?: number;
  senderName?: string;
  senderUserId?: number;
  senderAvatarLabel?: string;
  post?: MessagePost;
  /** The structured card (2-02), resolved by the server for this viewer. */
  card?: StructuredCardData;
  call?: CallLogInfo;
};

export type MuteDuration = '1h' | '8h' | '1w' | 'forever';

export type SwipeAction = 'pin' | 'read' | 'archive' | 'mute' | 'delete';

export type ConversationMember = {
  id: number;
  displayName: string;
  username?: string | null;
};

/** A user's own per-chat flags. The server owns them (1A-09). */
export type ChatFlags = {
  muted: boolean;
  /** Epoch ms when a timed mute ends; null = until turned off. */
  muteUntil: number | null;
  hidden: boolean;
  locked: boolean;
};

export type ChatRecord = {
  id: string;
  name: string;
  avatarLabel: string;
  avatarColor: string;
  preview: string;
  dateLabel: string;
  lastActivityAt: number;
  unreadCount: number;
  pinned: boolean;
  archived: boolean;
  muted: boolean;
  muteUntil?: number | null;
  blocked: boolean;
  locked: boolean;
  hidden: boolean;
  favorite: boolean;
  markedUnread: boolean;
  isGroup: boolean;
  groupCount?: number;
  isBusiness: boolean;
  isBroadcast?: boolean;
  createdByUserId?: number;
  members?: ConversationMember[];
  isGochaAi?: boolean;
  /** Business conversations (3-02): 'customer' when the viewer messaged a business, 'owner' in the business inbox. */
  businessRole?: 'customer' | 'owner';
  business?: ChatBusiness;
  isSecret: boolean;
  listIds: string[];
  labelIds: string[];
  /** undefined = inherit account default; null = off; number = custom seconds */
  disappearingOverride?: number | null;
  otherUserId?: number;
  hasStatus?: boolean;
  statusUnseen?: boolean;
  /** 4-07: the server says the user has an open question here (suggested replies may be asked for). */
  suggestedReplies?: boolean;
};

export type ChatBusiness = {
  id: number | null;
  slug: string | null;
  name: string;
  logoPhotoUrl: string | null;
  acceptingMessages: boolean;
};

export type ChatList = {
  id: string;
  name: string;
  chatIds: string[];
  muted: boolean;
};

export type ChatLabel = {
  id: string;
  name: string;
  color: string;
};

export type ChatFilterId =
  | 'all'
  | 'unread'
  | 'groups'
  | 'favorites'
  | 'customers'
  | 'archived'
  | 'hidden';

export type ChatPreferences = {
  labelsEnabled: boolean;
  listsEnabled: boolean;
  swipeRight: SwipeAction;
  swipeLeft: SwipeAction;
  hiddenChatsPin: string | null;
  chatLockPin: string | null;
  showArchived: boolean;
  /** null = off; number = default timer for new chats */
  defaultDisappearingTimerSec: number | null;
};

export type ComposerMode = 'text' | 'voice' | 'sticker' | 'emoji';

export type StickerPack = {
  id: string;
  name: string;
  stickers: string[];
};
