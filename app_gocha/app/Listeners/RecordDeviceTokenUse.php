<?php

namespace App\Listeners;

use App\Services\Auth\DeviceTokenService;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Runs on every request authenticated with a bearer token, so sliding expiry
 * and successor confirmation apply to all `auth:sanctum` routes alike.
 */
class RecordDeviceTokenUse
{
    public function __construct(private readonly DeviceTokenService $deviceTokens) {}

    public function handle(TokenAuthenticated $event): void
    {
        if ($event->token instanceof PersonalAccessToken) {
            $this->deviceTokens->recordUse($event->token);
        }
    }
}
