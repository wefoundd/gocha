/**
 * AI business setup API (3-06): the website read (3-04), menu uploads and the
 * AI draft (3-05) and the one approve call. Owner routes under
 * /businesses/mine/{id}; docs/design/business-extraction.md section 7 and 8.
 * Every value in a draft came from an AI reading someone's website or files:
 * show it as plain text only.
 */
import { apiRequest, apiUpload, type OwnerBusinessListing } from '../api/client';
import { API_PATHS } from '../config/api';
import type { OwnerCatalogItem } from './catalogApi';

export type Weekday = 'mon' | 'tue' | 'wed' | 'thu' | 'fri' | 'sat' | 'sun';
export const WEEKDAYS: readonly Weekday[] = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

export type OpeningHour = { day: Weekday; opens: string; closes: string };

export type DraftSource = 'website' | 'upload' | 'owner';
export type DraftValueStatus = 'ai_draft' | 'applied';

/** One profile value of a draft; null when the AI found nothing usable. */
export type DraftField<T> = { value: T; status: DraftValueStatus; source: DraftSource; edited?: boolean } | null;

export type DraftOptionValue = {
  name: string;
  /** Null: a surcharge the AI saw but could not keep (another currency). The owner types it. */
  priceDeltaMinor: number | null;
};

export type DraftOptionGroup = {
  name: string;
  required: boolean;
  selection: 'single' | 'multi';
  values: DraftOptionValue[];
};

export type DraftItem = {
  key: string;
  status: DraftValueStatus;
  source: DraftSource;
  type: 'product' | 'service';
  name: string;
  description: string | null;
  priceMinor: number | null;
  /** The currency the price and surcharges were read in; null when none was. */
  currency: string | null;
  durationMinutes: number | null;
  options: DraftOptionGroup[];
  catalogItemId: number | null;
  edited?: boolean;
};

export type BusinessDraftResult = {
  version: number;
  profile: {
    category: DraftField<string>;
    description: DraftField<string>;
    phone: DraftField<string>;
    email: DraftField<string>;
    address: DraftField<string>;
    openingHours: DraftField<OpeningHour[]>;
  };
  currency: DraftField<string>;
  items: DraftItem[];
  /** How many values the server's checks threw away. */
  dropped: number;
};

export type RunStatus = 'queued' | 'running' | 'done' | 'failed';

export type BusinessDraftRun = {
  id: number;
  businessId: number;
  status: RunStatus;
  reason: string | null;
  sources: { websiteReadId: number | null; uploadIds: number[] };
  createdAt: string | null;
  startedAt: string | null;
  finishedAt: string | null;
  appliedAt: string | null;
  /** Only when `done`. */
  draft?: BusinessDraftResult | null;
};

export type WebsiteRead = {
  id: number;
  businessId: number;
  status: RunStatus;
  reason: string | null;
  url: string;
  finalUrl: string | null;
  pagesFetched: number | null;
  finishedAt: string | null;
};

export type DraftUpload = {
  id: number;
  kind: 'pdf' | 'image';
  mime: string;
  bytes: number;
  pages: number;
  createdAt?: string | null;
};

/** What the approve call sends (BusinessDraftApplier::apply). */
export type ApplyPayload = {
  fields: string[];
  items: string[];
  edits: { fields: Record<string, unknown>; items: Record<string, Record<string, unknown>> };
  googlePlaceId?: string;
};

export type ApplyResult = {
  businessDraft: BusinessDraftRun;
  listing: OwnerBusinessListing;
  items: OwnerCatalogItem[];
};

const base = (listingId: number) => `${API_PATHS.businessesMine}/${listingId}`;

export async function startWebsiteRead(listingId: number, url: string): Promise<WebsiteRead | null> {
  const body = await apiRequest<{ websiteRead: WebsiteRead | null }>(`${base(listingId)}/website-read`, {
    method: 'POST',
    body: JSON.stringify({ url }),
  });
  return body.websiteRead;
}

export async function fetchWebsiteRead(listingId: number, readId: number): Promise<WebsiteRead> {
  const body = await apiRequest<{ websiteRead: WebsiteRead }>(`${base(listingId)}/website-read/${readId}`);
  return body.websiteRead;
}

export async function fetchLatestWebsiteRead(listingId: number): Promise<WebsiteRead | null> {
  const body = await apiRequest<{ websiteRead: WebsiteRead | null }>(`${base(listingId)}/website-read`);
  return body.websiteRead;
}

export async function fetchDraftUploads(listingId: number): Promise<DraftUpload[]> {
  const body = await apiRequest<{ uploads: DraftUpload[] }>(`${base(listingId)}/ai-draft/uploads`);
  return body.uploads;
}

export async function uploadDraftFile(
  listingId: number,
  file: Blob,
  filename: string,
  onProgress?: (fraction: number) => void,
): Promise<DraftUpload> {
  const form = new FormData();
  form.append('file', file, filename);
  const body = await apiUpload<{ upload: DraftUpload }>(`${base(listingId)}/ai-draft/uploads`, form, onProgress);
  return body.upload;
}

export async function deleteDraftUpload(listingId: number, uploadId: number): Promise<void> {
  await apiRequest(`${base(listingId)}/ai-draft/uploads/${uploadId}`, { method: 'DELETE' });
}

/** 202 queued, or 200 with the run already in progress (may be null under contention). */
export async function startBusinessDraft(
  listingId: number,
  input: { website: boolean; uploadIds: number[] },
): Promise<BusinessDraftRun | null> {
  const body = await apiRequest<{ businessDraft: BusinessDraftRun | null }>(`${base(listingId)}/ai-draft`, {
    method: 'POST',
    body: JSON.stringify(input),
  });
  return body.businessDraft;
}

export async function fetchLatestBusinessDraft(listingId: number): Promise<BusinessDraftRun | null> {
  const body = await apiRequest<{ businessDraft: BusinessDraftRun | null }>(`${base(listingId)}/ai-draft`);
  return body.businessDraft;
}

export async function fetchBusinessDraft(listingId: number, draftId: number): Promise<BusinessDraftRun> {
  const body = await apiRequest<{ businessDraft: BusinessDraftRun }>(`${base(listingId)}/ai-draft/${draftId}`);
  return body.businessDraft;
}

/** One-shot: on success the server deletes the draft; a second call answers 404. */
export async function applyBusinessDraft(
  listingId: number,
  draftId: number,
  payload: ApplyPayload,
): Promise<ApplyResult> {
  return apiRequest<ApplyResult>(`${base(listingId)}/ai-draft/${draftId}/apply`, {
    method: 'POST',
    body: JSON.stringify(payload),
  });
}
