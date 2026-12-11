<?php

namespace App\Support;

/** Who makes a transition (3-10). `system` is the payment webhook or the expiry job, never a client call. */
final class OrderActor
{
    public const CUSTOMER = 'customer';
    public const BUSINESS = 'business';
    public const SYSTEM = 'system';
}
