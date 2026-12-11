import type { VerificationSubmissionRecord } from '../api/client';

export type VerificationStatusView = 'none' | 'pending' | 'verified' | 'rejected';

export type VerificationView = {
  status: VerificationStatusView;
  /** Mirrors the server (3-03): a new document only when none waits and the listing is not verified. */
  canUpload: boolean;
  latest: VerificationSubmissionRecord | null;
  rejectionReason: string | null;
};

/** Largest accepted document, same as the API (`max:10240` KB). */
export const VERIFICATION_MAX_BYTES = 10 * 1024 * 1024;

const ACCEPTED_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif', 'application/pdf'];

/** A first check before uploading; the server reads the file's content and decides. */
export function isAcceptedVerificationFile(mimeType: string, fileName: string, size?: number): boolean {
  if (typeof size === 'number' && size > VERIFICATION_MAX_BYTES) {
    return false;
  }
  const type = mimeType.toLowerCase().split(';')[0].trim();
  if (ACCEPTED_TYPES.includes(type)) {
    return true;
  }
  // Some pickers report no type; fall back to the name.
  return /\.(jpe?g|png|webp|heic|heif|pdf)$/i.test(fileName);
}

/**
 * The state of one listing's verification, from the listing's own
 * `verificationStatus` and the owner's submissions (`GET /verifications/mine`).
 */
export function verificationViewFor(
  listing: { id: number; verificationStatus: string },
  submissions: VerificationSubmissionRecord[],
): VerificationView {
  const mine = submissions
    .filter((item) => item.type === 'business_listing' && item.businessListingId === listing.id)
    .sort((a, b) => b.id - a.id);
  const latest = mine[0] ?? null;
  const hasPending = mine.some((item) => item.status === 'pending');

  let status: VerificationStatusView = 'none';
  if (listing.verificationStatus === 'verified' || latest?.status === 'verified') {
    status = 'verified';
  } else if (hasPending) {
    status = 'pending';
  } else if (latest?.status === 'rejected' || listing.verificationStatus === 'rejected') {
    status = 'rejected';
  }

  return {
    status,
    canUpload: status === 'none' || status === 'rejected',
    latest,
    rejectionReason: status === 'rejected' ? latest?.rejectionReason ?? null : null,
  };
}
