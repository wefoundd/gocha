<?php

namespace App\Exceptions;

/**
 * A payment action that was refused (3-14). An OrderException, so the Handler
 * renders it the same way: `{code, message, ...extra}` with the given status.
 * `extra` holds ids and codes only.
 */
class PaymentException extends OrderException
{
    public static function unavailable(string $message = 'This business cannot take payments right now.'): self
    {
        return new self('PAYMENTS_UNAVAILABLE', $message, 409);
    }

    public static function provider(): self
    {
        return new self('PAYMENT_PROVIDER_ERROR', 'The payment service did not answer. Please try again.', 502);
    }
}
