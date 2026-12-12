<?php

namespace App\Services\GochaAi;

/**
 * One Gocha AI answer on the "Find it" path (4-08): the text, and the
 * messages it points to as cards (FindItResults::card), each one a result
 * the find_messages tool returned and checked again when the answer was made.
 */
final class GochaAiReply
{
    /**
     * @param  list<array<string, mixed>>  $messages
     */
    public function __construct(
        public readonly string $text,
        public readonly array $messages = [],
    ) {
    }
}
