<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Payments\StripeWebhookService;
use App\Support\StripeEventStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/webhooks/stripe/connect  (events on businesses' accounts)
 * POST /api/webhooks/stripe/platform (events on Gocha's own account)
 *
 * No session: Stripe's signature over the raw body is the only credential,
 * each endpoint with its own secret. Not behind the payments kill switch, so
 * money already in flight is still recorded and refunded.
 */
class StripeWebhookController extends Controller
{
    public function connect(Request $request, StripeWebhookService $webhooks): JsonResponse
    {
        return $this->answer($request, $webhooks, StripeEventStatus::SCOPE_CONNECT);
    }

    public function platform(Request $request, StripeWebhookService $webhooks): JsonResponse
    {
        return $this->answer($request, $webhooks, StripeEventStatus::SCOPE_PLATFORM);
    }

    private function answer(Request $request, StripeWebhookService $webhooks, string $scope): JsonResponse
    {
        [$status, $body] = $webhooks->receive($scope, $request->getContent(), $request->header('Stripe-Signature'));

        return response()->json($body, $status);
    }
}
