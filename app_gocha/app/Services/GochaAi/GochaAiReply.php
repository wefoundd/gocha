<?php

namespace App\Services\GochaAi;

/**
 * One Gocha AI answer of a tool turn: the text; the messages it points to as
 * cards (4-08, FindItResults::card), each one a result the find_messages tool
 * returned and checked again when the answer was made; and the drafts of the
 * turn (4-09): an order in `draft` with its card, or a reservation proposal.
 */
final class GochaAiReply
{
    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $drafts
     */
    public function __construct(
        public readonly string $text,
        public readonly array $messages = [],
        public readonly array $drafts = [],
    ) {
    }
}
