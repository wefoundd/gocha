<?php

namespace App\Services\Push;

use App\Models\DevicePushToken;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Firebase Cloud Messaging, HTTP v1. One request per token (v1 has no
 * multi-token send), run concurrently in small pools. Android, iOS (APNs
 * through FCM) and web push all go through the same endpoint; only the
 * platform block of the payload differs (docs/design/push.md).
 */
class FcmPushSender implements PushSender
{
    public const ANDROID_CHANNEL = 'messages';

    public const ANDROID_SILENT_CHANNEL = 'messages_silent';

    public function __construct(private readonly FcmCredentials $credentials) {}

    public function sendMany(array $messages): array
    {
        if ($messages === []) {
            return [];
        }

        $accessToken = $this->credentials->accessToken();
        $url = 'https://fcm.googleapis.com/v1/projects/'.$this->credentials->projectId().'/messages:send';
        $results = [];

        foreach (array_chunk($messages, max(1, (int) config('gocha.push.concurrency', 25)), true) as $chunk) {
            $responses = Http::pool(function (Pool $pool) use ($chunk, $accessToken, $url) {
                foreach ($chunk as $key => $message) {
                    $pool->as((string) $key)
                        ->withToken($accessToken)
                        ->connectTimeout((int) config('gocha.push.connect_timeout', 5))
                        ->timeout((int) config('gocha.push.timeout', 10))
                        ->post($url, ['message' => $this->payload($message)]);
                }
            });

            foreach ($chunk as $key => $message) {
                $response = $responses[(string) $key] ?? null;
                $results[$key] = $response instanceof Response
                    ? $this->resultFor($response, $message)
                    : PushResult::failed('CONNECTION');
            }
        }

        return $results;
    }

    /**
     * The FCM v1 message. Every platform gets a notification message plus the
     * id-only data block: the system shows it even when the app is not running,
     * and the tap hands the data to the app.
     *
     * @return array<string, mixed>
     */
    public function payload(PushMessage $message): array
    {
        $payload = [
            'token' => $message->token,
            'notification' => ['title' => $message->title, 'body' => $message->body],
            'data' => $message->data(),
        ];

        if ($message->platform === DevicePushToken::PLATFORM_ANDROID) {
            // No collapse_key: FCM keeps only four collapse keys per offline device and
            // would drop other chats. The tag replaces the shown notification instead.
            $notification = [
                'tag' => $message->collapseKey,
                'channel_id' => $message->silent ? self::ANDROID_SILENT_CHANNEL : self::ANDROID_CHANNEL,
                'notification_count' => $message->badge,
            ];
            if (! $message->silent) {
                $notification['sound'] = 'default';
            }
            $payload['android'] = ['priority' => 'HIGH', 'notification' => $notification];
        } elseif ($message->platform === DevicePushToken::PLATFORM_IOS) {
            $aps = [
                'badge' => $message->badge,
                'thread-id' => $message->collapseKey,
                'mutable-content' => 1,
            ];
            if (! $message->silent) {
                $aps['sound'] = 'default';
            }
            $payload['apns'] = [
                'headers' => [
                    'apns-push-type' => 'alert',
                    'apns-priority' => '10',
                    'apns-collapse-id' => $message->collapseKey,
                ],
                'payload' => ['aps' => $aps],
            ];
        } else {
            $payload['webpush'] = [
                'headers' => ['Urgency' => 'high', 'Topic' => $message->collapseKey],
                'notification' => [
                    'tag' => $message->collapseKey,
                    'renotify' => ! $message->silent,
                    'silent' => $message->silent,
                ],
                'fcm_options' => [
                    'link' => rtrim((string) config('app.url'), '/')
                        .'/?account='.$message->accountId.'&conversation='.$message->conversationId,
                ],
            ];
        }

        return $payload;
    }

    private function resultFor(Response $response, PushMessage $message): PushResult
    {
        if ($response->successful()) {
            return PushResult::sent();
        }

        $error = $response->json('error');
        $error = is_array($error) ? $error : [];
        $details = is_array($error['details'] ?? null) ? $error['details'] : [];
        $code = (string) ($error['status'] ?? 'HTTP_'.$response->status());
        foreach ($details as $detail) {
            if (is_array($detail) && is_string($detail['errorCode'] ?? null)) {
                $code = $detail['errorCode'];
            }
        }

        if ($code === 'UNREGISTERED' || ($code === 'INVALID_ARGUMENT' && $this->blamesToken($error, $details))) {
            return PushResult::deadToken($code);
        }

        if ($response->status() === 401) {
            $this->credentials->forgetAccessToken();
        }

        // Codes only: an FCM error can echo parts of the request.
        Log::warning('gocha.push.fcm_failed', [
            'status' => $response->status(),
            'code' => $code,
            'platform' => $message->platform,
            'account_id' => $message->accountId,
        ]);

        return PushResult::failed($code);
    }

    /**
     * INVALID_ARGUMENT is also what FCM answers to a malformed payload. Only a
     * complaint about the token itself may delete it; otherwise one payload bug
     * would wipe every token.
     *
     * @param  array<string, mixed>  $error
     * @param  array<int, mixed>  $details
     */
    private function blamesToken(array $error, array $details): bool
    {
        $fields = [];
        foreach ($details as $detail) {
            foreach ((array) (is_array($detail) ? ($detail['fieldViolations'] ?? []) : []) as $violation) {
                $fields[] = is_array($violation) ? (string) ($violation['field'] ?? '') : '';
            }
        }
        if ($fields !== []) {
            return array_values(array_unique($fields)) === ['message.token'];
        }

        return str_contains(strtolower((string) ($error['message'] ?? '')), 'registration token');
    }
}
