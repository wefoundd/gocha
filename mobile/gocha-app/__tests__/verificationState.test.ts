import type { VerificationSubmissionRecord } from '../src/api/client';
import {
  VERIFICATION_MAX_BYTES,
  isAcceptedVerificationFile,
  verificationViewFor,
} from '../src/business/verificationState';

function submission(id: number, status: string, extra: Partial<VerificationSubmissionRecord> = {}): VerificationSubmissionRecord {
  return {
    id,
    type: 'business_listing',
    status,
    businessListingId: 7,
    documentUrl: null,
    reviewedAt: null,
    rejectionReason: null,
    createdAt: null,
    ...extra,
  };
}

describe('verificationViewFor (3-03, mirrors the server upload rule)', () => {
  const listing = { id: 7, verificationStatus: 'none' };

  it('allows the first upload', () => {
    expect(verificationViewFor(listing, [])).toMatchObject({ status: 'none', canUpload: true, latest: null });
  });

  it('blocks a second upload while one waits for review', () => {
    expect(verificationViewFor(listing, [submission(1, 'pending')])).toMatchObject({ status: 'pending', canUpload: false });
  });

  it('allows a re-upload after a rejection and shows the newest reason', () => {
    const view = verificationViewFor(listing, [
      submission(1, 'rejected', { rejectionReason: 'Old' }),
      submission(2, 'rejected', { rejectionReason: 'Blurry' }),
    ]);
    expect(view).toMatchObject({ status: 'rejected', canUpload: true, rejectionReason: 'Blurry' });
  });

  it('a new upload after a rejection is pending again', () => {
    const view = verificationViewFor(listing, [submission(1, 'rejected'), submission(2, 'pending')]);
    expect(view).toMatchObject({ status: 'pending', canUpload: false });
  });

  it('never allows an upload once verified', () => {
    expect(verificationViewFor({ id: 7, verificationStatus: 'verified' }, [])).toMatchObject({
      status: 'verified',
      canUpload: false,
    });
    expect(verificationViewFor(listing, [submission(1, 'verified')]).canUpload).toBe(false);
  });

  it('ignores other listings and identity documents', () => {
    const view = verificationViewFor(listing, [
      submission(1, 'pending', { businessListingId: 8 }),
      submission(2, 'pending', { type: 'user_identity', businessListingId: null }),
    ]);
    expect(view).toMatchObject({ status: 'none', canUpload: true });
  });
});

describe('isAcceptedVerificationFile', () => {
  it('takes photos and PDFs up to 10 MB', () => {
    expect(isAcceptedVerificationFile('application/pdf', 'a.pdf', 1000)).toBe(true);
    expect(isAcceptedVerificationFile('image/jpeg', 'a.jpg')).toBe(true);
    expect(isAcceptedVerificationFile('', 'scan.HEIC')).toBe(true);
    expect(isAcceptedVerificationFile('application/pdf', 'a.pdf', VERIFICATION_MAX_BYTES + 1)).toBe(false);
    expect(isAcceptedVerificationFile('image/svg+xml', 'a.svg')).toBe(false);
    expect(isAcceptedVerificationFile('application/msword', 'a.doc')).toBe(false);
  });
});
