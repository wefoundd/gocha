<?php

namespace App\Services\Chat\Cards;

use App\Models\Message;
use App\Models\User;
use App\Services\Chat\GroupPostService;
use App\Support\MessageType;

/**
 * RSVP. When and where are rows; Going / Maybe / Can't go are single
 * `choices` (tap = `vote`; tapping the current answer clears it).
 */
class RsvpCardPresenter implements CardPresenter
{
    private const CHOICE_LABELS = [
        'going' => 'Going',
        'maybe' => 'Maybe',
        'cant' => "Can't go",
    ];

    public function type(): string
    {
        return MessageType::RSVP;
    }

    public function present(Message $message, User $viewer, array $post): array
    {
        $rsvp = is_array($post['rsvp'] ?? null) ? $post['rsvp'] : [];
        $closed = (bool) ($rsvp['closed'] ?? false);
        $counts = is_array($rsvp['counts'] ?? null) ? $rsvp['counts'] : [];
        $mine = $rsvp['myChoice'] ?? null;

        $choices = [];
        foreach (GroupPostService::RSVP_CHOICES as $choice) {
            $choices[] = Card::choice(
                $choice,
                self::CHOICE_LABELS[$choice] ?? $choice,
                (int) ($counts[$choice] ?? 0),
                $mine === $choice,
                ! $closed,
                'card.rsvp.'.$choice,
            );
        }

        $rows = [];
        if (($rsvp['when'] ?? '') !== '') {
            $rows[] = Card::row('time', (string) $rsvp['when']);
        }
        if (($rsvp['where'] ?? '') !== '') {
            $rows[] = Card::row('location', (string) $rsvp['where']);
        }

        return Card::make(MessageType::RSVP, (string) ($rsvp['title'] ?? $message->body), [
            'rows' => $rows,
            'choices' => $choices,
            'secondaryAction' => ! empty($rsvp['canClose'])
                ? Card::action('close', 'card.action.closeRsvp', 'Close RSVP', 'secondary')
                : null,
            'statusBadge' => $closed ? Card::badge('closed', 'card.status.closed', 'Closed') : null,
        ]);
    }
}
