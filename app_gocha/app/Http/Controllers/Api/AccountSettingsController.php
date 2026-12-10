<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in user's privacy and notification settings (1A-11).
 *
 * Shape: {settings: {privacy: {readReceipts, discoverable}, notifications: {messages, previews, sound}}}.
 * PUT takes any part of it; settings left out keep their value. `discoverable`
 * is the same value POST /profile/update writes, so the two never disagree.
 */
class AccountSettingsController extends Controller
{
    /** Request key => users column. */
    private const PRIVACY_COLUMNS = [
        'readReceipts' => 'read_receipts_enabled',
        'discoverable' => 'discoverable',
    ];

    private const NOTIFICATION_COLUMNS = [
        'messages' => 'notify_messages',
        'previews' => 'notify_previews',
        'sound' => 'notify_sound',
    ];

    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'settings' => $request->user()->toSettingsPayload(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $privacyKeys = implode(',', array_keys(self::PRIVACY_COLUMNS));
        $notificationKeys = implode(',', array_keys(self::NOTIFICATION_COLUMNS));

        // An unknown key is refused rather than ignored, so a typo in a client
        // cannot look like a saved setting.
        $validated = $request->validate([
            'privacy' => ['required_without:notifications', 'array:'.$privacyKeys],
            'privacy.readReceipts' => ['sometimes', 'boolean'],
            'privacy.discoverable' => ['sometimes', 'boolean'],
            'notifications' => ['required_without:privacy', 'array:'.$notificationKeys],
            'notifications.messages' => ['sometimes', 'boolean'],
            'notifications.previews' => ['sometimes', 'boolean'],
            'notifications.sound' => ['sometimes', 'boolean'],
        ]);

        $fill = [];
        foreach (self::PRIVACY_COLUMNS as $key => $column) {
            if (array_key_exists($key, $validated['privacy'] ?? [])) {
                $fill[$column] = (bool) $validated['privacy'][$key];
            }
        }
        foreach (self::NOTIFICATION_COLUMNS as $key => $column) {
            if (array_key_exists($key, $validated['notifications'] ?? [])) {
                $fill[$column] = (bool) $validated['notifications'][$key];
            }
        }

        $user = $request->user();
        if ($fill !== []) {
            $user->forceFill($fill)->save();
        }

        return response()->json([
            'settings' => $user->fresh()->toSettingsPayload(),
        ]);
    }
}
