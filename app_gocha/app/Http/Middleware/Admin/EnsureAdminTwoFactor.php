<?php

namespace App\Http\Middleware\Admin;

use App\Admin\AdminAuthService;
use App\Models\AdminAccount;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * No admin page without a finished 2FA: this session must carry the 2FA mark
 * for this account and its current credentials (auth_version), and the
 * account must have a confirmed authenticator. Otherwise the session ends.
 */
class EnsureAdminTwoFactor
{
    public function __construct(private readonly AdminAuthService $auth) {}

    public function handle(Request $request, Closure $next): Response
    {
        $account = Auth::guard('admin')->user();

        if (! $account instanceof AdminAccount || ! $this->auth->twoFactorPassed($request->session(), $account)) {
            $this->auth->logout($request);

            return redirect()->route('admin.login')
                ->with('admin_notice', 'Sign in again to continue.');
        }

        return $next($request);
    }
}
