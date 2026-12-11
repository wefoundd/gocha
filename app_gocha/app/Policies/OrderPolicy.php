<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;

/**
 * The customer's side of an order (3-10): only the customer who placed it.
 * The business side is BusinessListingPolicy::manageOrders. A refusal renders
 * as 403 FORBIDDEN.
 */
class OrderPolicy
{
    public function view(User $user, Order $order): bool
    {
        return $this->isCustomer($user, $order);
    }

    public function submit(User $user, Order $order): bool
    {
        return $this->isCustomer($user, $order);
    }

    public function cancel(User $user, Order $order): bool
    {
        return $this->isCustomer($user, $order);
    }

    /** Start the payment of the order (3-14). */
    public function pay(User $user, Order $order): bool
    {
        return $this->isCustomer($user, $order);
    }

    private function isCustomer(User $user, Order $order): bool
    {
        return $order->customer_user_id !== null && (int) $order->customer_user_id === (int) $user->id;
    }
}
