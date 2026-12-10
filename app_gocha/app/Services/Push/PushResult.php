<?php

namespace App\Services\Push;

/** What happened to one PushMessage. */
final class PushResult
{
    public const SENT = 'sent';

    /** The token will never work again: delete it. */
    public const DEAD_TOKEN = 'dead_token';

    public const FAILED = 'failed';

    private function __construct(
        public readonly string $status,
        public readonly ?string $error = null,
    ) {}

    public static function sent(): self
    {
        return new self(self::SENT);
    }

    public static function deadToken(string $error): self
    {
        return new self(self::DEAD_TOKEN, $error);
    }

    public static function failed(string $error): self
    {
        return new self(self::FAILED, $error);
    }

    public function isDeadToken(): bool
    {
        return $this->status === self::DEAD_TOKEN;
    }
}
