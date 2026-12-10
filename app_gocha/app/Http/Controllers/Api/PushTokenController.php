<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DevicePushToken;
use App\Services\Push\PushTokenRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The signed-in account's push token on the calling device
 * (docs/design/push.md, section 3).
 */
class PushTokenController extends Controller
{
    public function __construct(private readonly PushTokenRegistry $tokens) {}

    /** PUT /api/me/push-token: register, or refresh the token and last-seen time. */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'deviceId' => ['required', 'string', 'regex:'.PushTokenRegistry::DEVICE_ID_PATTERN],
            'platform' => ['required', 'string', Rule::in(DevicePushToken::platforms())],
            'token' => ['required', 'string', 'min:16', 'max:4096'],
            'appVersion' => ['sometimes', 'nullable', 'string', 'max:32'],
        ]);

        $row = $this->tokens->register(
            $request->user(),
            $validated['deviceId'],
            $validated['platform'],
            $validated['token'],
            $validated['appVersion'] ?? null,
            $this->tokens->accessTokenIdFrom($request),
        );

        return response()->json([
            'pushToken' => [
                'deviceId' => $row->device_id,
                'platform' => $row->platform,
                'appVersion' => $row->app_version,
                'lastSeenAt' => $row->last_seen_at?->toIso8601String(),
            ],
            // False while the server-side kill switch is off: registered, but nothing is sent yet.
            'pushEnabled' => (bool) config('gocha.push.enabled'),
        ]);
    }

    /** DELETE /api/me/push-token: this account stops receiving pushes on this device. */
    public function destroy(Request $request): JsonResponse
    {
        $request->validate([
            'deviceId' => ['sometimes', 'string', 'regex:'.PushTokenRegistry::DEVICE_ID_PATTERN],
        ]);

        $deviceId = $this->tokens->deviceIdFrom($request);
        if ($deviceId === null) {
            return response()->json([
                'code' => 'DEVICE_ID_REQUIRED',
                'message' => 'A device id is required.',
            ], 422);
        }

        $this->tokens->forget((int) $request->user()->id, $deviceId);

        return response()->json(['ok' => true]);
    }
}
