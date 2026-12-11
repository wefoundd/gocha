<?php

namespace App\Policies;

use App\Models\Reservation;
use App\Models\User;

/**
 * The customer's side of a reservation (3-10): only the customer who asked
 * for it. The business side is BusinessListingPolicy::manageOrders.
 */
class ReservationPolicy
{
    public function view(User $user, Reservation $reservation): bool
    {
        return $this->isCustomer($user, $reservation);
    }

    public function cancel(User $user, Reservation $reservation): bool
    {
        return $this->isCustomer($user, $reservation);
    }

    private function isCustomer(User $user, Reservation $reservation): bool
    {
        return $reservation->customer_user_id !== null
            && (int) $reservation->customer_user_id === (int) $user->id;
    }
}
