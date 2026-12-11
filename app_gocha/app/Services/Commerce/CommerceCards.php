<?php

namespace App\Services\Commerce;

use App\Models\BusinessListing;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Chat\ChatRealtime;
use App\Services\Push\MessagePushService;
use App\Support\CommerceText;
use App\Support\MessagePreview;
use App\Support\MessageType;
use App\Support\OrderActor;
use App\Support\OrderKind;
use App\Support\OrderStatus;
use Illuminate\Support\Facades\DB;

/**
 * The chat side of orders and reservations (3-11, docs/design/orders.md
 * section 10): the one card an order or reservation puts in its business
 * chat, and what happens to that card when the status moves.
 *
 * - post*Card writes the card once, after the create transaction committed,
 *   and links it on the row (`message_id`). A replayed create calls it again
 *   and gets the same card.
 * - moved() is called by CommerceService::moveOrder / moveReservation, the
 *   two places a status is written. It sends the new per-viewer card to the
 *   chat (`message.updated`, reason `order` / `reservation`) and queues a
 *   push to the other party. Both run after the transaction commits.
 *
 * The card itself is drawn per viewer by Order/ReservationCardPresenter from
 * the row; the message only holds the link and a plain text for old builds,
 * the chat list and the push of the new card.
 */
class CommerceCards
{
    public function __construct(
        private readonly ChatRealtime $realtime,
        private readonly MessagePushService $pushes,
    ) {}

    /**
     * Put the order's card in its business chat, once. Must not run inside a
     * transaction: it locks in the commerce lock order (chat, customer,
     * order), the chat exclusively because the message takes its sequence.
     */
    public function postOrderCard(Order $order): ?Message
    {
        if ($order->conversation_id === null || $order->kind !== OrderKind::ORDER || $order->customer_user_id === null) {
            return null;
        }
        if ($order->message_id !== null) {
            return Message::query()->find($order->message_id);
        }

        return DB::transaction(function () use ($order) {
            $conversation = $this->lockChat((int) $order->conversation_id, (int) $order->customer_user_id);
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->first();
            if (! $conversation || ! $locked) {
                return null;
            }
            if ($locked->message_id !== null) {
                return Message::query()->find($locked->message_id);
            }

            $locked->load('lines');
            $message = $this->write(
                $conversation,
                (int) $locked->customer_user_id,
                MessageType::ORDER,
                CommerceText::orderSummary($locked),
                ['commerce' => ['kind' => 'order', 'id' => (int) $locked->id]],
            );
            $locked->forceFill(['message_id' => $message->id])->save();

            return $message;
        });
    }

    /**
     * The same for a reservation. `$utcOffset` is the offset the customer
     * booked from ("+02:00"), kept on the card for its text.
     */
    public function postReservationCard(Reservation $reservation, ?string $utcOffset = null): ?Message
    {
        if ($reservation->conversation_id === null || $reservation->customer_user_id === null) {
            return null;
        }
        if ($reservation->message_id !== null) {
            return Message::query()->find($reservation->message_id);
        }

        return DB::transaction(function () use ($reservation, $utcOffset) {
            $conversation = $this->lockChat((int) $reservation->conversation_id, (int) $reservation->customer_user_id);
            $locked = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->first();
            if (! $conversation || ! $locked) {
                return null;
            }
            if ($locked->message_id !== null) {
                return Message::query()->find($locked->message_id);
            }

            $message = $this->write(
                $conversation,
                (int) $locked->customer_user_id,
                MessageType::RESERVATION,
                CommerceText::reservationWhen($locked->starts_at, $utcOffset),
                ['commerce' => ['kind' => 'reservation', 'id' => (int) $locked->id, 'utcOffset' => $utcOffset]],
            );
            $locked->forceFill(['message_id' => $message->id])->save();

            return $message;
        });
    }

    /**
     * An order moved (CommerceService::moveOrder, inside its transaction).
     * The payment order of a reservation updates the reservation's card.
     */
    public function orderMoved(Order $order, string $to, string $actor, ?User $user): void
    {
        if ($order->isReservationPayment()) {
            $reservation = Reservation::query()->where('order_id', $order->id)->first(['id', 'message_id', 'customer_user_id', 'business_listing_id']);
            if (! $reservation || $reservation->message_id === null) {
                return;
            }
            // The reservation's own move tells people what happened; only a
            // payment arriving is news on its own.
            $this->announce(
                (int) $reservation->message_id,
                'reservation',
                $to === OrderStatus::PAID ? $to : null,
                $actor,
                $user,
                $reservation->customer_user_id,
                $reservation->business_listing_id,
            );

            return;
        }

        if ($order->message_id === null) {
            return;
        }

        $this->announce(
            (int) $order->message_id,
            'order',
            $to,
            $actor,
            $user,
            $order->customer_user_id,
            $order->business_listing_id,
        );
    }

    /** A reservation moved (CommerceService::moveReservation, inside its transaction). */
    public function reservationMoved(Reservation $reservation, string $to, string $actor, ?User $user): void
    {
        if ($reservation->message_id === null) {
            return;
        }

        $this->announce(
            (int) $reservation->message_id,
            'reservation',
            $to,
            $actor,
            $user,
            $reservation->customer_user_id,
            $reservation->business_listing_id,
        );
    }

    /**
     * Who hears about a move by $actor: a customer's move tells the owner, an
     * owner's move tells the customer. A system move (expiry, payment,
     * deletion, nobody answered) tells the customer, and the owner too when
     * money arrived.
     *
     * @return list<int>
     */
    public static function recipients(string $actor, ?string $to, ?int $customerId, ?int $ownerId): array
    {
        $ids = match ($actor) {
            OrderActor::CUSTOMER => [$ownerId],
            OrderActor::BUSINESS => [$customerId],
            default => $to === OrderStatus::PAID ? [$customerId, $ownerId] : [$customerId],
        };

        return array_values(array_unique(array_filter($ids, fn (?int $id) => $id !== null && $id > 0)));
    }

    /**
     * @param  'order'|'reservation'  $kind
     * @param  string|null  $to  the new status to push about; null = card update only
     */
    private function announce(
        int $messageId,
        string $kind,
        ?string $to,
        string $actor,
        ?User $user,
        mixed $customerId,
        mixed $businessId,
    ): void {
        $message = Message::query()->find($messageId);
        if (! $message || $message->deleted_at !== null) {
            return;
        }

        // Every member gets the card again, built for them (after commit).
        $this->realtime->messageUpdated($message, $kind);

        if ($to === null) {
            return;
        }

        $ownerId = $businessId !== null
            ? BusinessListing::query()->whereKey($businessId)->value('owner_user_id')
            : null;
        $recipients = self::recipients(
            $actor,
            $to,
            $customerId !== null ? (int) $customerId : null,
            $ownerId !== null ? (int) $ownerId : null,
        );
        if ($recipients === []) {
            return;
        }

        $this->pushes->commerceUpdated(
            $messageId,
            $recipients,
            $user?->id !== null ? (int) $user->id : null,
            CommerceText::statusLine($kind, $to),
        );
    }

    /**
     * Steps 0 and 1 of the commerce lock order: the chat (exclusive: the card
     * takes the next message sequence, as any send does) and the customer.
     */
    private function lockChat(int $conversationId, int $customerId): ?Conversation
    {
        $conversation = Conversation::query()->whereKey($conversationId)->lockForUpdate()->first();
        if (! $conversation) {
            return null;
        }
        if (! User::query()->whereKey($customerId)->lockForUpdate()->first(['id'])) {
            return null;
        }

        return $conversation;
    }

    /**
     * Write the card message as the customer, with the same bookkeeping as a
     * text send: last message, unread for the other side (not when blocked),
     * read for the customer. Realtime and push for the new message follow
     * from Message::created (ChatRealtime).
     *
     * @param  array<string, mixed>  $metadata
     */
    private function write(Conversation $conversation, int $customerId, string $type, string $body, array $metadata): Message
    {
        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'sender_user_id' => $customerId,
            'type' => $type,
            'body' => $body,
            'metadata' => $metadata,
        ]);

        $conversation->forceFill([
            'last_message_body' => MessagePreview::for($message),
            'last_message_at' => $message->created_at,
            'last_message_sender_user_id' => $customerId,
        ])->save();

        ConversationParticipant::query()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', '!=', $customerId)
            ->whereNotIn('user_id', UserBlock::hiddenUserIdsFor($customerId))
            ->increment('unread_count');

        ConversationParticipant::query()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $customerId)
            ->update(['last_read_at' => $message->created_at, 'unread_count' => 0]);

        return $message;
    }
}
