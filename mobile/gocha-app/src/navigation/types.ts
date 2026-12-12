import type { NavigatorScreenParams } from '@react-navigation/native';

import type { ProfileCardType, PublicBusinessListing } from '../api/client';

export type AppStackParamList = {
  Main: NavigatorScreenParams<RootTabParamList> | undefined;
  PublicProfileCard: { slug: string };
  StatusViewer: { userId: number; startItemId?: number; userIds?: number[] };
  StatusComposer: { type?: 'text' | 'media'; itemId?: number; afterSave?: 'viewer' | 'back' } | undefined;
};

export type RootTabParamList = {
  ChatsTab: NavigatorScreenParams<ChatsStackParamList> | undefined;
  CatchUpTab: undefined;
  DiscoverTab: NavigatorScreenParams<DiscoverStackParamList> | undefined;
  CallsTab: undefined;
  SettingsTab: NavigatorScreenParams<SettingsStackParamList> | undefined;
};

export type ChatsStackParamList = {
  ChatsList: undefined;
  /**
   * `messageId` (4-05): open the chat at that message and mark it for a moment
   * (Catch Up "needs attention" / "follow up"). `jumpAt` makes a second tap on
   * the same item jump again. `jumpSource` (4-08): `findIt` when a Find it
   * result asked for the jump (only the marked message's spoken label differs).
   */
  ChatDetail: { chatId: string; messageId?: string; jumpAt?: number; jumpSource?: 'findIt' };
  ChatInfo: { chatId: string };
  ProfileCardDetail: { cardId: number };
  ChatLock: { chatId: string };
  CreateGroup: undefined;
  GroupSettings: { groupId: number };
  NewBroadcast: undefined;
  BlockedChats: undefined;
  ChatListsSettings: undefined;
  ChatLabelsSettings: undefined;
  HiddenChats: undefined;
};

export type DiscoverStackParamList = {
  DiscoverHub: undefined;
  /** `listing` is the row from the directory, shown while the page refreshes it. */
  BusinessDetail: { slug: string; listing?: PublicBusinessListing };
  /** `aiApplied`: just saved from an AI draft (3-06); the form says so. */
  BusinessListingForm: { listingId?: number; aiApplied?: boolean } | undefined;
  /** "Set up with AI" for an owner's listing (3-06). */
  BusinessAiSetup: { listingId: number };
};

export type SettingsStackParamList = {
  SettingsHome: undefined;
  ProfileSettings: undefined;
  Accounts: undefined;
  ProfileMode: undefined;
  SubmitBusiness: undefined;
  MyBusinessListings: { tab?: 'live' | 'drafts' | 'pending' } | undefined;
  BusinessListingForm: { listingId?: number; aiApplied?: boolean } | undefined;
  /** "Set up with AI" for an owner's listing (3-06). */
  BusinessAiSetup: { listingId: number };
  BusinessVerification: { listingId: number };
  /** Owner's catalog editor (3-09). */
  BusinessCatalog: { listingId: number };
  /** Owner's photo manager (3-07). */
  BusinessPhotos: { listingId: number };
  /** Owner's orders and reservations (3-12). */
  BusinessOrders: { listingId: number; tab?: 'orders' | 'reservations' };
  /** Owner's Stripe account and payouts (3-15); `returned` = back from Stripe onboarding on web. */
  BusinessPayments: { listingId: number; returned?: 'return' | 'retry' };
  /** The signed-in customer's own orders and reservations (3-12). */
  OrderHistory: undefined;
  /** One order or reservation; `listingId` = the owner's view of that business. */
  OrderDetail: { kind: 'order' | 'reservation'; id: number; listingId?: number };
  AdminReview: undefined;
  UsernameSettings: undefined;
  LanguageSettings: undefined;
  BlockedChats: undefined;
  ChatListsSettings: undefined;
  ChatLabelsSettings: undefined;
  HiddenChats: undefined;
  ProfileCards: undefined;
  AddProfileCard: undefined;
  EditProfileCard: { cardId?: number; type?: ProfileCardType } | undefined;
  ProfileCardRequests: undefined;
  StatusSettings: undefined;
  DisappearingMessagesSettings: undefined;
  /** Dev builds only (`__DEV__`): design-system gallery. */
  ComponentGallery: undefined;
};
