<?php

namespace App\Services\Push;

/**
 * One notification for one account on one device. Everything a sender needs;
 * how it becomes an FCM request is the sender's business.
 */
final class PushMessage
{
    /**
     * @param  string  $token  the device's push token
     * @param  string  $platform  ios, android or web
     * @param  int  $accountId  the account the push is for, so a tap opens the right one
     * @param  string  $title  already safe to show: generic when content is hidden
     * @param  bool  $contentHidden  true when title and body say nothing about the message
     * @param  bool  $silent  no sound
     * @param  int  $badge  unread messages across the accounts on this device
     * @param  string  $collapseKey  same key = newer push replaces the older one
     */
    public function __construct(
        public readonly string $token,
        public readonly string $platform,
        public readonly int $accountId,
        public readonly int $conversationId,
        public readonly int $messageId,
        public readonly ?int $sequence,
        public readonly string $title,
        public readonly string $body,
        public readonly bool $contentHidden,
        public readonly bool $silent,
        public readonly int $badge,
        public readonly string $collapseKey,
    ) {}

    /**
     * The data block the app reads on receive and on tap. Ids only, never text.
     *
     * @return array<string, string>
     */
    public function data(): array
    {
        return [
            'type' => 'message',
            'accountId' => (string) $this->accountId,
            'conversationId' => (string) $this->conversationId,
            'messageId' => (string) $this->messageId,
            'sequence' => (string) ($this->sequence ?? ''),
            'contentHidden' => $this->contentHidden ? '1' : '0',
            'badge' => (string) $this->badge,
        ];
    }
}
