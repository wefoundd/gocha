<?php

namespace App\Support;

/** `stripe_events.status` (3-14, design section 3.4). */
final class StripeEventStatus
{
    public const RECEIVED = 'received';
    public const PROCESSING = 'processing';
    public const PROCESSED = 'processed';
    public const IGNORED = 'ignored';
    public const FAILED = 'failed';

    public const SCOPE_CONNECT = 'connect';
    public const SCOPE_PLATFORM = 'platform';
}
