<?php

namespace App\Services\Chat\Cards;

use App\Models\Order;
use App\Models\Reservation;
use App\Models\User;

/**
 * Which side of an order or reservation card (3-11) the viewer is on. Only
 * the customer and the business's owner get buttons; anyone else who can see
 * the chat (nobody today: business chats have two members) reads it only.
 */
final class CommerceCardRole
{
    public const CUSTOMER = 'customer';

    public const OWNER = 'owner';

    public static function forOrder(Order $order, User $viewer): ?string
    {
        return self::resolve($order->customer_user_id, $order->business?->owner_user_id, $viewer);
    }

    public static function forReservation(Reservation $reservation, User $viewer): ?string
    {
        return self::resolve($reservation->customer_user_id, $reservation->business?->owner_user_id, $viewer);
    }

    private static function resolve(mixed $customerId, mixed $ownerId, User $viewer): ?string
    {
        if ($customerId !== null && (int) $customerId === (int) $viewer->id) {
            return self::CUSTOMER;
        }
        if ($ownerId !== null && (int) $ownerId === (int) $viewer->id) {
            return self::OWNER;
        }

        return null;
    }
}
