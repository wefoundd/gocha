<?php

namespace App\Services\CatchUp\Attention;

/**
 * What the validator knows about the messages of one brief's prompt when
 * 4-06 detection is on: who wrote each (the reader or someone else), on which
 * day, and whether its sender allows the `attention` feature. Facts from our
 * own rows, never from the model.
 */
final class AttentionContext
{
    /**
     * @param  array<int, array{viewer: bool, day: string, allowed: bool}>  $messages  by message id; `day` is Y-m-d (UTC)
     */
    public function __construct(public readonly array $messages)
    {
    }
}
