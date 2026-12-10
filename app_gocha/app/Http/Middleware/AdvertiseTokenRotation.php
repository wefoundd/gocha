<?php

namespace App\Http\Middleware;

use App\Services\Auth\DeviceTokenService;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells rotation-capable clients when the device token they just used is due
 * for rotation. A hint only: it changes nothing, and clients that do not send
 * the capability header (shipped builds, web) never see it.
 */
class AdvertiseTokenRotation
{
    public function __construct(private readonly DeviceTokenService $deviceTokens) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $this->deviceTokens->clientRotates($request)) {
            return $response;
        }

        $user = $request->user();
        $accessToken = $user && method_exists($user, 'currentAccessToken')
            ? $user->currentAccessToken()
            : null;

        if ($accessToken instanceof PersonalAccessToken && $this->deviceTokens->needsRotation($accessToken)) {
            $response->headers->set(DeviceTokenService::ROTATE_HINT_HEADER, 'due');
        }

        return $response;
    }
}
