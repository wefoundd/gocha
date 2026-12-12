<?php

namespace App\Services\Ai\Tools;

/**
 * A tool tried to change something while it ran: a database write, a queued
 * job, an email, a notification or an outside HTTP call. The attempt was
 * stopped before it happened.
 */
final class ToolSideEffectException extends ToolRejectedException
{
    public function __construct(string $kind)
    {
        parent::__construct(self::SIDE_EFFECT, '', $kind);
    }
}
