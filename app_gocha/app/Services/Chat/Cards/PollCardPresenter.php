<?php

namespace App\Services\Chat\Cards;

use App\Models\Message;
use App\Models\User;
use App\Support\MessageType;

/**
 * Poll. Options are `choices` (tap = `vote`), open until the poster closes
 * it. A closed poll keeps its results visible (not compact) with a Closed badge.
 */
class PollCardPresenter implements CardPresenter
{
    public function type(): string
    {
        return MessageType::POLL;
    }

    public function present(Message $message, User $viewer, array $post): array
    {
        $poll = is_array($post['poll'] ?? null) ? $post['poll'] : [];
        $closed = (bool) ($poll['closed'] ?? false);

        $choices = [];
        foreach ($poll['options'] ?? [] as $option) {
            if (! is_array($option)) {
                continue;
            }
            $choices[] = Card::choice(
                (string) ($option['id'] ?? ''),
                (string) ($option['text'] ?? ''),
                (int) ($option['count'] ?? 0),
                (bool) ($option['selected'] ?? false),
                ! $closed,
            );
        }

        $votes = (int) ($poll['totalVotes'] ?? 0);
        $anonymous = (bool) ($poll['anonymous'] ?? false);
        $key = ($votes === 1 ? 'card.poll.oneVote' : 'card.poll.votes').($anonymous ? 'Anonymous' : '');
        $label = ($votes === 1 ? '1 vote' : $votes.' votes').($anonymous ? ' · Anonymous' : '');
        $footnote = Card::text($key, $label, ['count' => $votes]);

        return Card::make(MessageType::POLL, (string) ($poll['question'] ?? $message->body), [
            'choices' => $choices,
            'choiceMode' => ($poll['kind'] ?? 'vote') === 'multi' ? 'multi' : 'single',
            'secondaryAction' => ! empty($poll['canClose'])
                ? Card::action('close', 'card.action.closePoll', 'Close poll', 'secondary')
                : null,
            'statusBadge' => $closed ? Card::badge('closed', 'card.status.closed', 'Closed') : null,
            'footnote' => $footnote,
        ]);
    }
}
