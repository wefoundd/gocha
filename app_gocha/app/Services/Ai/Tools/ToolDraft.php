<?php

namespace App\Services\Ai\Tools;

use InvalidArgumentException;

/**
 * What a draft tool returns: a proposal, not an action. Nothing was created,
 * reserved, sent or charged. The app shows it, and only the person's tap,
 * through the normal signed-in API route of that action, makes it real. That
 * route checks everything again (prices, stock, permissions) as if the draft
 * came from the person typing it.
 */
final class ToolDraft
{
    public const ORDER = 'order';

    public const RESERVATION = 'reservation';

    public const KINDS = [self::ORDER, self::RESERVATION];

    /**
     * @param  array<string, mixed>  $payload  what the app needs to show the draft and to send it to the normal route
     */
    public function __construct(public readonly string $kind, public readonly array $payload)
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('Unknown draft kind.');
        }
    }

    /**
     * @return array{type: string, kind: string, status: string, requiresConfirmation: true, payload: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'type' => 'draft',
            'kind' => $this->kind,
            'status' => 'draft',
            'requiresConfirmation' => true,
            'payload' => $this->payload,
        ];
    }
}
