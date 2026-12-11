<?php

namespace App\Support;

/** `order`: goods. `reservation`: the payment of a paid reservation, moved only through that reservation. */
final class OrderKind
{
    public const ORDER = 'order';
    public const RESERVATION = 'reservation';
}
