<?php

namespace App\Support;

/** PLAN Q12: a reservation is a free request, or paid in full through a linked order. */
final class ReservationPaymentMode
{
    public const NONE = 'none';
    public const FULL = 'full';
}
