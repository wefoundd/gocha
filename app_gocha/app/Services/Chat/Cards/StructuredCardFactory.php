<?php

namespace App\Services\Chat\Cards;

use App\Models\Message;
use App\Models\User;

/**
 * Picks the presenter for a message type. A type without a presenter has no
 * card, and the payload carries no `card` key for it.
 */
class StructuredCardFactory
{
    /** @var array<string, CardPresenter> */
    private array $presenters = [];

    public function __construct(
        OfferCardPresenter $offer,
        PollCardPresenter $poll,
        RsvpCardPresenter $rsvp,
        RideCardPresenter $ride,
        OrderCardPresenter $order,
        ReservationCardPresenter $reservation,
    ) {
        foreach ([$offer, $poll, $rsvp, $ride, $order, $reservation] as $presenter) {
            $this->presenters[$presenter->type()] = $presenter;
        }
    }

    public function supports(string $type): bool
    {
        return isset($this->presenters[$type]);
    }

    /**
     * @param  array<string, mixed>  $post
     * @return array<string, mixed>|null
     */
    public function make(Message $message, User $viewer, array $post): ?array
    {
        $presenter = $this->presenters[(string) $message->type] ?? null;

        return $presenter?->present($message, $viewer, $post);
    }
}
