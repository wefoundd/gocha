<?php

namespace App\Services\Chat\Cards;

use App\Models\Message;
use App\Models\User;
use App\Support\MessageType;

/**
 * Giveaway (`offer`). Available: the poster gets "Mark as taken", a member
 * "Claim". Taken: the compact TAKEN line, with "Release" for the poster and
 * "Unclaim" for the claimer.
 */
class OfferCardPresenter implements CardPresenter
{
    private const LOCATION_LABELS = [
        'pickup' => 'Pickup',
        'meetup' => 'Meetup',
        'ship' => 'Ship',
    ];

    public function type(): string
    {
        return MessageType::OFFER;
    }

    public function present(Message $message, User $viewer, array $post): array
    {
        $offer = is_array($post['offer'] ?? null) ? $post['offer'] : [];
        $isPoster = (int) $message->sender_user_id === (int) $viewer->id;
        $taken = ($offer['status'] ?? 'available') === 'taken';

        $kind = (string) ($offer['locationKind'] ?? 'pickup');
        if (! isset(self::LOCATION_LABELS[$kind])) {
            $kind = 'pickup';
        }

        $primary = null;
        $secondary = null;
        if ($isPoster) {
            if (! empty($offer['canMarkTaken'])) {
                $primary = Card::action('taken', 'card.action.markTaken', 'Mark as taken');
            }
            if (! empty($offer['canRelease'])) {
                $secondary = Card::action('release', 'card.action.release', 'Release', 'secondary');
            }
        } else {
            if (! empty($offer['canClaim'])) {
                $primary = Card::action('claim', 'card.action.claim', 'Claim');
            }
            if (! empty($offer['canUnclaim'])) {
                $secondary = Card::action('unclaim', 'card.action.unclaim', 'Unclaim', 'secondary');
            }
        }

        $footnote = null;
        if ($taken) {
            $claimedBy = is_string($offer['claimedByName'] ?? null) ? $offer['claimedByName'] : null;
            if (! empty($offer['myClaimed'])) {
                $footnote = Card::text('card.offer.youClaimed', 'You claimed this');
            } elseif ($claimedBy !== null && $claimedBy !== '') {
                $footnote = Card::text('card.offer.claimedBy', 'Claimed by '.$claimedBy, ['name' => $claimedBy]);
            }
        }

        return Card::make(MessageType::OFFER, (string) ($offer['title'] ?? $message->body), [
            'media' => Card::image(is_string($offer['imageUrl'] ?? null) ? $offer['imageUrl'] : null),
            'body' => (string) ($offer['description'] ?? ''),
            'rows' => [
                Card::row(
                    'location',
                    (string) ($offer['location'] ?? ''),
                    'card.offer.'.$kind,
                    self::LOCATION_LABELS[$kind],
                ),
            ],
            'primaryAction' => $primary,
            'secondaryAction' => $secondary,
            'statusBadge' => $taken ? Card::badge('taken', 'card.status.taken', 'Taken') : null,
            'footnote' => $footnote,
            'compact' => $taken,
        ]);
    }
}
