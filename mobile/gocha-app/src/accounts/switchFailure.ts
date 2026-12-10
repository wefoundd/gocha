import { ApiError } from '../api/client';

/**
 * After a failed `/auth/switch`: is the saved account dropped from this
 * device? Only for a refusal of its token (401, 403, 422), and never when the
 * caller asked to keep it (a switch a chat link started: the link is not
 * proof that the account is gone).
 */
export function forgetsAccountAfterFailedSwitch(
  error: unknown,
  options?: { keepOnFailure?: boolean },
): boolean {
  if (options?.keepOnFailure) {
    return false;
  }
  return error instanceof ApiError && [401, 403, 422].includes(error.status);
}
