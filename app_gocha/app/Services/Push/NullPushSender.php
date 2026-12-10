<?php

namespace App\Services\Push;

/** Sends nothing. The default everywhere except production. */
class NullPushSender implements PushSender
{
    public function sendMany(array $messages): array
    {
        return array_map(fn () => PushResult::sent(), $messages);
    }
}
