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
 *
 * A sign-in created on the Admins page (password_change_required) reaches only
 * its account page, the password change and sign-out until it has chosen its
 * own password: the admin who created it knows the first one.
 */
class EnsureAdminTwoFactor
{
    /** What a sign-in that must change its password can still reach. */
    public const PASSWORD_CHANGE_ROUTES = ['admin.account', 'admin.account.password', 'admin.logout'];

    public function __construct(private readonly AdminAuthService $auth) {}

    public function handle(Request $request, Closure $next): Response
    {
        $account = Auth::guard('admin')->user();

        if (! $account instanceof AdminAccount || ! $this->auth->twoFactorPassed($request->session(), $account)) {
            $this->auth->logout($request);

            return redirect()->route('admin.login')
                ->with('admin_notice', 'Sign in again to continue.');
        }

        if ($account->password_change_required && ! $request->routeIs(self::PASSWORD_CHANGE_ROUTES)) {
            return redirect()->route('admin.account')
                ->with('admin_notice', 'Choose your own password before you continue.');
        }

        return $next($request);
    }
}
