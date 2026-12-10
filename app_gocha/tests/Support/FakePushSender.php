<?php

namespace Tests\Support;

use App\Services\Push\PushMessage;
use App\Services\Push\PushResult;
use App\Services\Push\PushSender;

/** Records every push instead of sending it. Tokens listed as dead are reported dead. */
class FakePushSender implements PushSender
{
    /** @var list<PushMessage> */
    public array $sent = [];

    /** @var list<string> */
    public array $deadTokens = [];

    public function sendMany(array $messages): array
    {
        $results = [];
        foreach ($messages as $key => $message) {
            $this->sent[] = $message;
            $results[$key] = in_array($message->token, $this->deadTokens, true)
                ? PushResult::deadToken('UNREGISTERED')
                : PushResult::sent();
        }

        return $results;
    }

    /** @return list<PushMessage> */
    public function sentTo(int $accountId): array
    {
        return array_values(array_filter($this->sent, fn (PushMessage $message) => $message->accountId === $accountId));
    }

    /** @return list<int> */
    public function accountIds(): array
    {
        $ids = array_values(array_unique(array_map(fn (PushMessage $message) => $message->accountId, $this->sent)));
        sort($ids);

        return $ids;
    }
}
