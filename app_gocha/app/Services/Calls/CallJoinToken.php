<?php

namespace App\Services\Calls;

use Illuminate\Support\Carbon;

/** What a client needs to connect to the media room of a call. */
final class CallJoinToken
{
    /**
     * @param  string|null  $url  where the client connects; null with the null provider
     * @param  string|null  $token  null with the null provider (signalling only, no media)
     */
    public function __construct(
        public readonly string $provider,
        public readonly ?string $url,
        public readonly string $room,
        public readonly string $identity,
        public readonly ?string $token,
        public readonly Carbon $expiresAt,
        public readonly bool $canPublish = true,
    ) {}

    /** @return array<string, mixed> */
    public function toPayload(): array
    {
        return [
            'provider' => $this->provider,
            'url' => $this->url,
            'room' => $this->room,
            'identity' => $this->identity,
            'token' => $this->token,
            'canPublish' => $this->canPublish,
            'expiresAt' => $this->expiresAt->toIso8601String(),
            // End-to-end media keys come with 1B-07.
            'e2ee' => null,
        ];
    }
}
