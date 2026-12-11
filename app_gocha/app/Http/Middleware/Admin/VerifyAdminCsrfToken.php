<?php

namespace App\Http\Middleware\Admin;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;

/**
 * CSRF for /admin: every changing request needs the token from the admin
 * session, sent as the `_token` field (or the X-CSRF-TOKEN header).
 */
class VerifyAdminCsrfToken extends VerifyCsrfToken
{
    /** No exceptions under /admin. */
    protected $except = [];

    /**
     * No XSRF-TOKEN cookie: the app's web session owns that cookie name on
     * this host, and overwriting it would sign the app's user out.
     */
    protected $addHttpCookie = false;

    /** Enforced in tests too, so the tests prove it. */
    protected function runningUnitTests()
    {
        return false;
    }

    /** The cookie-derived X-XSRF-TOKEN header is not accepted here. */
    protected function getTokenFromRequest($request)
    {
        $token = $request->input('_token') ?: $request->header('X-CSRF-TOKEN');

        return is_string($token) ? $token : null;
    }
}
