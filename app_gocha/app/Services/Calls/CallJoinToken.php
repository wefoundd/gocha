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
        public readonly ?string $e2eeKey = null,
    ) {}

    /** The same join with the call's media key (1B-07). Only CallService::joinToken adds it. */
    public function withE2eeKey(string $key): self
    {
        return new self(
            $this->provider,
            $this->url,
            $this->room,
            $this->identity,
            $this->token,
            $this->expiresAt,
            $this->canPublish,
            $key,
        );
    }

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
            // Null: the call is not end-to-end encrypted. Otherwise the shared media key.
            'e2ee' => $this->e2eeKey !== null ? ['key' => $this->e2eeKey, 'keyIndex' => 0] : null,
        ];
    }
}
