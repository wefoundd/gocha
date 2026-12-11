/**
 * Business photos API (3-07, docs/design/business-photos.md). Owner routes
 * under /businesses/mine/{id}/photos; the public gallery comes with
 * GET /businesses/{slug} as `listing.photos`.
 */
import { ApiError, apiRequest } from '../api/client';
import { API_PATHS } from '../config/api';
import type { StringKey } from '../i18n/strings';

export type PublicBusinessPhoto = {
  id: number;
  url: string | null;
  width: number | null;
  height: number | null;
  isCover: boolean;
};

export type BusinessPhotoStatus = 'pending' | 'importing' | 'ready' | 'failed';

export type OwnerBusinessPhoto = PublicBusinessPhoto & {
  status: BusinessPhotoStatus;
  /** A short code when `failed` (address_blocked, not_image, image_too_large...). */
  reason: string | null;
  source: 'upload' | 'website';
  /** The website image it came from. Third-party text: show it as plain text only. */
  sourceUrl: string | null;
  sortOrder: number;
  rightsConfirmedAt: string | null;
};

export type BusinessPhotoGallery = {
  businessId: number;
  photos: OwnerBusinessPhoto[];
  coverPhotoUrl: string | null;
  limits: { maxPhotos: number; maxUploadBytes: number; minEdge: number };
};

export type WebsiteImageCandidate = {
  url: string;
  alt: string | null;
  source: string | null;
  sameSite: boolean;
  /** False for Google-hosted images (`blockedReason: 'google_hosted'`) and URLs the server cannot fetch. */
  allowed: boolean;
  blockedReason: string | null;
  /** Already in the gallery (or on its way). */
  imported: boolean;
};

export type WebsiteReadSummary = {
  id: number;
  status: 'queued' | 'running' | 'done' | 'failed';
  reason: string | null;
  url: string;
  finishedAt: string | null;
};

export type WebsiteImageCandidates = {
  websiteRead: WebsiteReadSummary | null;
  candidates: WebsiteImageCandidate[];
  /** False while the website reader is switched off on the server. */
  importAvailable: boolean;
};

const ownerBase = (listingId: number) => `${API_PATHS.businessesMine}/${listingId}/photos`;

export async function fetchBusinessPhotos(listingId: number): Promise<BusinessPhotoGallery> {
  return apiRequest<BusinessPhotoGallery>(ownerBase(listingId));
}

/** `rightsConfirmed` must be true: the server refuses the upload otherwise. */
export async function uploadBusinessPhoto(
  listingId: number,
  file: Blob,
  filename: string,
  rightsConfirmed: boolean,
): Promise<BusinessPhotoGallery> {
  const form = new FormData();
  form.append('photo', file, filename);
  form.append('rightsConfirmed', rightsConfirmed ? '1' : '0');
  return apiRequest<BusinessPhotoGallery>(ownerBase(listingId), { method: 'POST', body: form });
}

export async function fetchWebsiteImageCandidates(listingId: number): Promise<WebsiteImageCandidates> {
  return apiRequest<WebsiteImageCandidates>(`${ownerBase(listingId)}/website-candidates`);
}

/** Queues the download of the picked website images (202); the rows arrive as `pending`. */
export async function importWebsitePhotos(
  listingId: number,
  urls: string[],
  rightsConfirmed: boolean,
): Promise<BusinessPhotoGallery> {
  return apiRequest<BusinessPhotoGallery>(`${ownerBase(listingId)}/import`, {
    method: 'POST',
    body: JSON.stringify({ urls, rightsConfirmed }),
  });
}

/** `ids` must list every ready photo exactly once. */
export async function reorderBusinessPhotos(listingId: number, ids: number[]): Promise<BusinessPhotoGallery> {
  return apiRequest<BusinessPhotoGallery>(`${ownerBase(listingId)}/reorder`, {
    method: 'POST',
    body: JSON.stringify({ ids }),
  });
}

export async function setBusinessCoverPhoto(listingId: number, photoId: number): Promise<BusinessPhotoGallery> {
  return apiRequest<BusinessPhotoGallery>(`${ownerBase(listingId)}/${photoId}/cover`, { method: 'POST' });
}

export async function deleteBusinessPhoto(listingId: number, photoId: number): Promise<BusinessPhotoGallery> {
  return apiRequest<BusinessPhotoGallery>(`${ownerBase(listingId)}/${photoId}`, { method: 'DELETE' });
}

/** Starts a read of the listing's own website (3-04 endpoint) so its images can be offered. */
export async function startWebsiteRead(listingId: number): Promise<void> {
  await apiRequest(`${API_PATHS.businessesMine}/${listingId}/website-read`, {
    method: 'POST',
    body: JSON.stringify({}),
  });
}

/** Photos still holding a place while they download. */
export function isImporting(photo: OwnerBusinessPhoto): boolean {
  return photo.status === 'pending' || photo.status === 'importing';
}

/** Places left in the gallery (pending imports count). */
export function remainingSlots(gallery: BusinessPhotoGallery | null): number {
  if (!gallery) return 0;
  const used = gallery.photos.filter((photo) => photo.status !== 'failed').length;
  return Math.max(0, gallery.limits.maxPhotos - used);
}

/** What a failed import says, by the server's reason code. */
export function photoReasonKey(reason: string | null): StringKey {
  switch (reason) {
    case 'google_hosted':
      return 'photos.reason.google';
    case 'not_image':
    case 'unsupported_image':
      return 'photos.reason.notImage';
    case 'image_too_large':
      return 'photos.reason.tooLarge';
    case 'image_too_small':
      return 'photos.reason.tooSmall';
    case 'address_blocked':
    case 'host_not_allowed':
    case 'port_not_allowed':
    case 'scheme_not_allowed':
    case 'invalid_url':
    case 'bad_redirect':
    case 'too_many_redirects':
      return 'photos.reason.blocked';
    default:
      return 'photos.reason.failed';
  }
}

/** What a refused photo action says, by the server's error code. */
export function photoErrorKey(error: unknown): StringKey {
  const code = error instanceof ApiError ? error.body.code : undefined;
  switch (code) {
    case 'RIGHTS_STATEMENT_REQUIRED':
      return 'photos.error.rights';
    case 'GOOGLE_PHOTO_NOT_ALLOWED':
      return 'photos.error.google';
    case 'PHOTO_LIMIT_REACHED':
      return 'photos.error.limit';
    case 'UNSUPPORTED_IMAGE':
      return 'photos.reason.notImage';
    case 'IMAGE_TOO_LARGE':
      return 'photos.reason.tooLarge';
    case 'IMAGE_TOO_SMALL':
      return 'photos.reason.tooSmall';
    case 'VALIDATION_ERROR':
      return 'photos.error.fileTooBig';
    case 'RATE_LIMITED':
      return 'photos.error.rateLimited';
    case 'UNAVAILABLE':
      return 'photos.website.unavailable';
    case 'NO_WEBSITE_IMAGES':
    case 'NOT_A_WEBSITE_IMAGE':
      return 'photos.error.reload';
    default:
      return 'photos.error.generic';
  }
}

/** Selection toggle for the website picker, never past the free places. */
export function toggleCandidate(selected: string[], url: string, remaining: number): string[] {
  if (selected.includes(url)) {
    return selected.filter((entry) => entry !== url);
  }
  if (selected.length >= remaining) {
    return selected;
  }
  return [...selected, url];
}
