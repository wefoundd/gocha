<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Auth\DeviceTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class AuthTokenController extends Controller
{
    public function __construct(private readonly DeviceTokenService $deviceTokens) {}

    /**
     * Silent rotation (docs/design/auth-tokens.md). Returns a successor for
     * the bearer token when one is due. The presented token keeps working
     * until the successor is first used, so a client that never receives
     * this response loses nothing.
     */
    public function rotate(Request $request): JsonResponse
    {
        $user = $request->user();
        $current = $user?->currentAccessToken();

        if (
            ! $this->deviceTokens->clientRotates($request)
            || ! $current instanceof PersonalAccessToken
        ) {
            return response()->json(['rotated' => false]);
        }

        $successor = $this->deviceTokens->rotate($current);
        if (! $successor) {
            return response()->json(['rotated' => false]);
        }

        return response()->json([
            'rotated' => true,
            'deviceToken' => $successor->plainTextToken,
            'userId' => $user->id,
            'expiresAt' => $successor->accessToken->expires_at?->toIso8601String(),
        ]);
    }
}
