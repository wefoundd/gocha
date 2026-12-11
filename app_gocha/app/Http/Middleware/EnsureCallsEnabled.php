<?php

namespace App\Http\Middleware;

use App\Services\Calls\CallService;
use App\Support\CorrelationId;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The calls kill switch (GOCHA_CALLS_ENABLED). While it is off every call
 * endpoint, the provider webhook included, answers 404 CALLS_DISABLED and
 * no controller runs.
 */
class EnsureCallsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! CallService::enabled()) {
            return response()->json([
                'code' => 'CALLS_DISABLED',
                'message' => 'Calls are not available.',
                'correlationId' => CorrelationId::current(),
                'retryable' => false,
                'timestamp' => now()->toIso8601String(),
            ], 404);
        }

        return $next($request);
    }
}
