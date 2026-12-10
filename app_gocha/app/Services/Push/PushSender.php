<?php

namespace App\Services\Push;

/**
 * Delivers push notifications. Implementations: FcmPushSender (production),
 * LogPushSender and NullPushSender (local, staging, tests). Chosen by
 * PushSenderFactory.
 */
interface PushSender
{
    /**
     * Send every message and report on each, in the same order and with the
     * same keys. A problem with one token is a result, not an exception; an
     * exception means nothing could be sent (for example no access token) and
     * the job may retry.
     *
     * @param  array<int, PushMessage>  $messages
     * @return array<int, PushResult>
     */
    public function sendMany(array $messages): array;
}
