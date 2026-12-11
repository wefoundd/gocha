export type ListingsTabId = 'live' | 'drafts' | 'pending';

/**
 * A listing Gocha suspended (3-17) stays under Live: it is hidden from
 * customers, but the owner still works its open orders and bookings from it.
 */
const LIVE_STATUSES = ['approved', 'suspended'];

export function pickListingsTab(listings: Array<{ status: string }>): ListingsTabId {
  if (listings.some((item) => LIVE_STATUSES.includes(item.status))) {
    return 'live';
  }
  if (listings.some((item) => item.status === 'pending_review')) {
    return 'pending';
  }
  return 'drafts';
}

export function listingsForTab<T extends { status: string }>(listings: T[], tab: ListingsTabId): T[] {
  switch (tab) {
    case 'live':
      return listings.filter((item) => LIVE_STATUSES.includes(item.status));
    case 'pending':
      return listings.filter((item) => item.status === 'pending_review');
    case 'drafts':
      return listings.filter((item) => ['draft', 'unpublished', 'rejected'].includes(item.status));
    default:
      return listings;
  }
}
