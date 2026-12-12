<?php

/*
 * One concurrent client for SuggestedRepliesConcurrencyTest. Runs as its own
 * PHP process with its own database connection, makes one call and prints the
 * outcome as JSON. A deadlock or any other error is reported as ERROR.
 *
 * Usage: php suggested_replies_worker.php <json job>
 */

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Chat\MessageDeletionService;
use App\Services\SuggestedReplies\SuggestedReplyService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$job = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);

try {
    $result = match ($job['action']) {
        // The store step of a suggestion (the model has answered): called directly, so a
        // deadlock is not hidden by the soft empty answer around it.
        'store' => (function () use ($app, $job) {
            $store = new ReflectionMethod(SuggestedReplyService::class, 'store');
            $row = $store->invoke(
                $app->make(SuggestedReplyService::class),
                (int) $job['readerId'],
                (int) $job['conversationId'],
                (int) $job['questionId'],
                'en',
                ['people' => $job['people'], 'hash' => str_repeat('a', 64)],
                ['Yes, I can.'],
            );

            return ['stored' => $row !== null];
        })(),
        'delete-for-everyone' => (function () use ($app, $job) {
            $conversation = Conversation::query()->findOrFail($job['conversationId']);
            $app->make(MessageDeletionService::class)->delete(
                $conversation,
                Message::query()->findOrFail($job['messageId']),
                User::query()->findOrFail($job['userId']),
                'everyone',
            );

            return ['deleted' => true];
        })(),
    };
    echo json_encode(['ok' => true] + $result);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'code' => 'ERROR', 'error' => get_class($e).': '.$e->getMessage()]);
}
