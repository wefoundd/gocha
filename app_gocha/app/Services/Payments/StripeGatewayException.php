<?php

namespace App\Services\Payments;

use RuntimeException;

/**
 * A Stripe call failed. Carries Stripe's error code and HTTP status only; the
 * message is that code, never Stripe's text (which can quote request values).
 */
class StripeGatewayException extends RuntimeException
{
    public function __construct(
        public readonly ?string $stripeCode,
        public readonly ?int $httpStatus = null,
        /** A network error, a rate limit or a 5xx: the same call may work later. */
        public readonly bool $retryable = false,
    ) {
        parent::__construct('stripe_error:'.($stripeCode ?? 'unknown').':'.($httpStatus ?? 0));
    }

    /** Stripe says we no longer have access to this account (it disconnected Gocha). */
    public function accessRevoked(): bool
    {
        return in_array($this->stripeCode, ['account_invalid', 'platform_api_key_expired'], true)
            || $this->httpStatus === 403
            || $this->httpStatus === 401;
    }

    public function notFound(): bool
    {
        return $this->httpStatus === 404 || $this->stripeCode === 'resource_missing';
    }
}
