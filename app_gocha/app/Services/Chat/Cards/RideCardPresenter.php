<?php

namespace App\Services\Chat\Cards;

use App\Models\Message;
use App\Models\User;
use App\Support\MessageType;

/**
 * Community ride (2-06). Title "origin → destination"; date, time and who is
 * in are rows; seats left is the footnote. A member gets "I'm in" while seats
 * are left, a rider "Leave", the poster "Close ride". Full and closed rides
 * show a badge and offer no join.
 */
class RideCardPresenter implements CardPresenter
{
    /** Names shown in the riders row before "+N". */
    private const NAMES_SHOWN = 3;

    public function type(): string
    {
        return MessageType::RIDE;
    }

    public function present(Message $message, User $viewer, array $post): array
    {
        $ride = is_array($post['ride'] ?? null) ? $post['ride'] : [];
        $closed = (bool) ($ride['closed'] ?? false);
        $joined = (bool) ($ride['myJoined'] ?? false);
        $seats = max(1, (int) ($ride['seats'] ?? 1));
        $left = max(0, (int) ($ride['seatsLeft'] ?? 0));

        $rows = [];
        if (($ride['date'] ?? '') !== '') {
            $rows[] = Card::row('calendar', (string) $ride['date']);
        }
        if (($ride['time'] ?? '') !== '') {
            $rows[] = Card::row('time', (string) $ride['time']);
        }
        $names = [];
        foreach (is_array($ride['riders'] ?? null) ? $ride['riders'] : [] as $rider) {
            $names[] = (string) ($rider['name'] ?? 'Gocha user');
        }
        if ($names !== []) {
            $line = implode(', ', array_slice($names, 0, self::NAMES_SHOWN));
            $more = count($names) - self::NAMES_SHOWN;
            $rows[] = Card::row('people', $more > 0 ? $line.' +'.$more : $line);
        }

        $badge = null;
        if ($closed) {
            $badge = Card::badge('closed', 'card.status.closed', 'Closed');
        } elseif ($joined) {
            $badge = Card::badge('joined', 'card.status.youreIn', "You're in", 'success');
        } elseif ($left === 0) {
            $badge = Card::badge('full', 'card.status.full', 'Full', 'warning');
        }

        $secondary = null;
        if (! empty($ride['canLeave'])) {
            $secondary = Card::action('leave', 'card.action.leaveRide', 'Leave', 'secondary');
        } elseif (! empty($ride['canClose'])) {
            $secondary = Card::action('close', 'card.action.closeRide', 'Close ride', 'secondary');
        }

        $origin = (string) ($ride['origin'] ?? '');
        $destination = (string) ($ride['destination'] ?? '');
        $title = $origin !== '' && $destination !== '' ? $origin.' → '.$destination : (string) $message->body;

        return Card::make(MessageType::RIDE, $title, [
            'rows' => $rows,
            'primaryAction' => ! empty($ride['canJoin'])
                ? Card::action('join', 'card.action.joinRide', "I'm in")
                : null,
            'secondaryAction' => $secondary,
            'statusBadge' => $badge,
            'footnote' => $this->seatsLine($left, $seats),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function seatsLine(int $left, int $seats): array
    {
        $params = ['count' => $left, 'total' => $seats];
        if ($left === 0) {
            return Card::text('card.ride.noSeatsLeft', 'No seats left', $params);
        }
        if ($left === 1) {
            return Card::text('card.ride.oneSeatLeft', '1 of '.$seats.' seats left', $params);
        }

        return Card::text('card.ride.seatsLeft', $left.' of '.$seats.' seats left', $params);
    }
}
