<?php

namespace App\Http\Middleware\Admin;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * First middleware of every /admin request: the off switch, and the response
 * headers (no caching, no framing, no scripts, styles only with this
 * request's nonce).
 */
class AdminBoundary
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('admin.enabled', true), 404);

        $nonce = Str::random(32);
        View::share('adminCspNonce', $nonce);
        // Set again by AuthenticateAdmin once somebody is signed in.
        View::share('adminAccount', null);

        $response = $next($request);

        $response->headers->set('Content-Security-Policy', implode('; ', [
            "default-src 'none'",
            "style-src 'nonce-{$nonce}'",
            "img-src 'self' data:",
            "form-action 'self'",
            "base-uri 'none'",
            "frame-ancestors 'none'",
        ]));
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // Same-origin only: back() can return to the form, nothing leaves the site.
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
