/**
 * @format
 */

import { listingsForTab, pickListingsTab } from '../src/business/listingsTabs';

test('opens drafts when there are no live listings', () => {
  expect(pickListingsTab([{ status: 'draft' }, { status: 'rejected' }])).toBe('drafts');
});

test('opens live when an approved listing exists', () => {
  expect(pickListingsTab([{ status: 'draft' }, { status: 'approved' }])).toBe('live');
});

test('drafts tab hides live and pending rows', () => {
  const rows = listingsForTab(
    [{ status: 'draft' }, { status: 'approved' }, { status: 'pending_review' }],
    'drafts',
  );
  expect(rows.map((row) => row.status)).toEqual(['draft']);
});

test('a suspended listing stays under live so its open orders can be worked', () => {
  expect(pickListingsTab([{ status: 'draft' }, { status: 'suspended' }])).toBe('live');
  const rows = listingsForTab([{ status: 'suspended' }, { status: 'draft' }], 'live');
  expect(rows.map((row) => row.status)).toEqual(['suspended']);
  expect(listingsForTab([{ status: 'suspended' }], 'drafts')).toEqual([]);
});
