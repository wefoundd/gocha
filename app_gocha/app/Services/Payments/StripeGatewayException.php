<?php

namespace App\Services\Payments;

use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * A Stripe call failed. Carries Stripe's error code and HTTP status only; the
 * message is that code, never Stripe's text (which can quote request values).
 */
class StripeGatewayException extends RuntimeException
{
    /** Ops alert code: Stripe refused OUR key or its permissions, not a business's account. */
    public const ALERT_PLATFORM_AUTH = 'STRIPE_PLATFORM_AUTH_FAILED';

    public function __construct(
        public readonly ?string $stripeCode,
        public readonly ?int $httpStatus = null,
        /** A network error, a rate limit or a 5xx: the same call may work later. */
        public readonly bool $retryable = false,
    ) {
        parent::__construct('stripe_error:'.($stripeCode ?? 'unknown').':'.($httpStatus ?? 0));
    }

    /**
     * Stripe says we no longer have access to this connected account: the
     * business removed Gocha (or the account is gone). Only `account_invalid`,
     * the code Stripe documents for a Stripe-Account header it will not accept
     * ("Application access may have been revoked").
     *
     * A 401, `platform_api_key_expired` or any other 403 is NOT this: those
     * are Gocha's own key or permissions (see platformAuthFailed) and must
     * never mark an account disconnected.
     */
    public function accessRevoked(): bool
    {
        return $this->stripeCode === 'account_invalid';
    }

    /**
     * Gocha's own secret key is wrong, expired, rolled or lacks a permission.
     * Nothing about the business; the same call works once ops fix the key.
     */
    public function platformAuthFailed(): bool
    {
        if ($this->accessRevoked()) {
            return false;
        }

        return $this->httpStatus === 401
            || $this->httpStatus === 403
            || in_array($this->stripeCode, ['platform_api_key_expired', 'api_key_expired', 'secret_key_required', 'not_configured'], true);
    }

    /** Log the ops alert for a key/permission failure (ids and codes only). */
    public function alertIfPlatformAuth(string $where, array $ids = []): void
    {
        if ($this->platformAuthFailed()) {
            Log::critical('gocha.payments.platform_auth_failed', [
                'alert' => self::ALERT_PLATFORM_AUTH,
                'where' => $where,
                'error' => $this->getMessage(),
                ...$ids,
            ]);
        }
    }

    public function notFound(): bool
    {
        return $this->httpStatus === 404 || $this->stripeCode === 'resource_missing';
    }
}
