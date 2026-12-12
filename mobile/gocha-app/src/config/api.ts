/**
 * Planned production API host. Override with GOCHA_API_BASE_URL in native env when wired.
 */
export const API_BASE_URL =
  typeof window !== 'undefined' && window.location?.origin
    ? window.location.origin
    : 'https://app.gocha.ai';

export const API_PATHS = {
  health: '/api/health',
  version: '/api/version',
  meta: '/api/meta',
  csrfCookie: '/sanctum/csrf-cookie',
  otpRequest: '/api/auth/otp/request',
  otpVerify: '/api/auth/otp/verify',
  reviewLogin: '/api/auth/review/login',
  logout: '/api/auth/logout',
  clearSession: '/api/auth/clear-session',
  linkedAccounts: '/api/accounts/linked',
  linkAccount: '/api/accounts/link',
  unlinkAccount: '/api/accounts/unlink',
  authSwitch: '/api/auth/switch',
  deviceToken: '/api/auth/device-token',
  tokenRotate: '/api/auth/token/rotate',
  me: '/api/me',
  meSettings: '/api/me/settings',
  pushToken: '/api/me/push-token',
  accountDelete: '/api/account/delete',
  acceptTerms: '/api/profile/accept-terms',
  aiConsent: '/api/profile/ai-consent',
  aiConsentLater: '/api/profile/ai-consent/later',
  blocks: '/api/blocks',
  reports: '/api/reports',
  onboarding: '/api/profile/onboarding',
  profileUpdate: '/api/profile/update',
  contact: '/api/profile/contact',
  profileMode: '/api/profile/mode',
  avatar: '/api/profile/avatar',
  userSearch: '/api/users/search',
  globalSearch: '/api/search',
  findIt: '/api/ai/find',
  placesAutocomplete: '/api/places/autocomplete',
  placesDetails: '/api/places/details',
  businesses: '/api/businesses',
  businessesMine: '/api/businesses/mine',
  businessesImportGoogle: '/api/businesses/import-google',
  businessesIndustries: '/api/businesses/industries',
  /** The signed-in customer's own orders and reservations (3-10, 3-12). */
  myOrders: '/api/orders',
  myReservations: '/api/reservations',
  /** 3-14 start endpoint for the payment sheet (3-15). Never marks the order paid. */
  orderPayment: (orderId: number) => `/api/orders/${orderId}/payment`,
  /** The owner's Stripe account (3-14, owner only; 404 while payments are off). */
  businessPayments: (listingId: number) => `/api/businesses/mine/${listingId}/payments`,
  businessPaymentsAccount: (listingId: number) => `/api/businesses/mine/${listingId}/payments/account`,
  businessPaymentsOnboardingLink: (listingId: number) => `/api/businesses/mine/${listingId}/payments/onboarding-link`,
  businessPayouts: (listingId: number) => `/api/businesses/mine/${listingId}/payments/payouts`,
  verificationsMine: '/api/verifications/mine',
  verificationUser: '/api/verifications/user',
  verificationBusiness: (listingId: number) => `/api/verifications/business/${listingId}`,
  businessConversation: (listingId: number) => `/api/businesses/${listingId}/conversation`,
  businessChatSetting: (listingId: number) => `/api/businesses/mine/${listingId}/chat`,
  /** 4-10: the owner's switch for automated replies. */
  businessAssistantSetting: (listingId: number) => `/api/businesses/mine/${listingId}/assistant`,
  adminBusinessListings: '/api/admin/business-listings',
  adminVerifications: '/api/admin/verifications',
  groupsDiscover: '/api/groups/discover',
  groupsSearch: '/api/groups/search',
  groupsMine: '/api/groups/mine',
  groups: '/api/groups',
  profileUsername: '/api/profile/username',
  profileLanguage: '/api/profile/language',
  conversations: '/api/conversations',
  conversationTyping: (conversationId: number) =>
    `/api/conversations/${conversationId}/typing`,
  inboxUnread: '/api/inbox/unread',
  broadcastingAuth: '/api/broadcasting/auth',
  statuses: '/api/statuses',
  catchUp: '/api/catch-up',
  catchUpDismissals: '/api/catch-up/dismissals',
  gochaAiChat: '/api/gocha-ai/chat',
  profileCards: '/api/profile-cards',
  publicProfileCard: (slug: string) => `/api/c/${encodeURIComponent(slug)}`,
  userProfileCards: (userId: number) => `/api/users/${userId}/profile-cards`,
} as const;

export const LEGAL_URLS = {
  privacy: 'https://gocha.ai/privacy',
  terms: 'https://gocha.ai/terms',
  supportEmail: 'support@gocha.ai',
} as const;
