<?php

namespace App\Http\Middleware;

use App\Services\Calls\CallService;
use App\Support\CorrelationId;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The calls kill switch (GOCHA_CALLS_ENABLED). While it is off every call
 * endpoint it guards answers 404 CALLS_DISABLED and no controller runs.
 * Leave and the provider webhook are not guarded (routes/api.php), so a call
 * that is live when calls are switched off can always end; the sweep closes
 * the rest.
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
