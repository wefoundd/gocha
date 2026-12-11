<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Calls\CallMediaProvider;
use App\Services\Calls\CallService;
use App\Services\Calls\InvalidCallWebhook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/calls/webhook/{provider}: the call service tells us that someone
 * joined or left a room, or that a room closed. There is no user session;
 * the provider's signature over the raw body is the only credential.
 */
class CallWebhookController extends Controller
{
    public function handle(Request $request, string $provider, CallMediaProvider $media, CallService $calls): JsonResponse
    {
        // Only the configured provider has a webhook; any other name does not exist.
        if (! hash_equals($media->name(), strtolower($provider))) {
            abort(404);
        }

        try {
            $event = $media->parseWebhook($request->getContent(), $request->header('Authorization'));
        } catch (InvalidCallWebhook $e) {
            Log::warning('gocha.calls.webhook_rejected', [
                'provider' => $media->name(),
                'reason' => $e->getMessage(),
            ]);

            return response()->json([
                'code' => 'WEBHOOK_SIGNATURE_INVALID',
                'message' => 'The webhook signature is missing or wrong.',
            ], 401);
        }

        // The provider may deliver one event more than once: each id is handled once
        // a day. A repeated or late webhook changes nothing and is still acknowledged,
        // so the provider does not keep retrying it.
        $seenKey = $event->id !== null ? 'gocha:calls:webhook:'.$media->name().':'.hash('sha256', $event->id) : null;
        if ($seenKey !== null && Cache::has($seenKey)) {
            return response()->json(['ok' => true, 'changed' => false]);
        }

        $changed = $calls->handleWebhook($event);

        if ($seenKey !== null) {
            Cache::put($seenKey, true, now()->addDay());
        }

        return response()->json(['ok' => true, 'changed' => $changed]);
    }
}
