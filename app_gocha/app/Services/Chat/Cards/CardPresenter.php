<?php

namespace App\Services\Chat\Cards;

use App\Models\Message;
use App\Models\User;

/**
 * Builds the structured card of one message type for one viewer. One small
 * class per type; register it in StructuredCardFactory.
 */
interface CardPresenter
{
    /** The message type this presenter draws. */
    public function type(): string;

    /**
     * @param  array<string, mixed>  $post  the viewer-resolved `post` payload of the
     *                                      message (GroupPostService::payload), [] if the
     *                                      type has none. Read viewer rules from it so the
     *                                      card and the old fields can never disagree.
     * @return array<string, mixed> built with Card::make()
     */
    public function present(Message $message, User $viewer, array $post): array;
}
