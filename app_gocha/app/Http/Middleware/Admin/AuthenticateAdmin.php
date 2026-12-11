<?php

namespace App\Http\Middleware\Admin;

use App\Admin\AdminAuthService;
use App\Models\AdminAccount;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires a signed-in, active admin account, and ends the session after the
 * idle or the absolute timeout. Non-admins and signed-out visitors are sent
 * to the sign-in page.
 */
class AuthenticateAdmin
{
    public function __construct(private readonly AdminAuthService $auth) {}

    public function handle(Request $request, Closure $next): Response
    {
        $account = Auth::guard('admin')->user();

        if (! $account instanceof AdminAccount) {
            return redirect()->route('admin.login');
        }

        if (! $account->isActive()) {
            return $this->end($request, 'This admin account is not active.');
        }

        $session = $request->session();
        $now = now()->getTimestamp();
        $idle = max(1, (int) config('admin.session.idle_minutes', 15)) * 60;
        $absolute = max(1, (int) config('admin.session.absolute_minutes', 480)) * 60;

        $lastSeen = (int) $session->get(AdminAuthService::LAST_SEEN, 0);
        $startedAt = (int) $session->get(AdminAuthService::STARTED_AT, 0);

        if ($now - $lastSeen > $idle || $now - $startedAt > $absolute) {
            return $this->end($request, 'You were signed out after a period without activity. Sign in again.');
        }

        $session->put(AdminAuthService::LAST_SEEN, $now);

        // $request->user() is the admin account on admin pages. The default
        // guard is left alone: the app's `web` guard must stay what it is.
        $request->setUserResolver(fn () => $account);
        View::share('adminAccount', $account);

        return $next($request);
    }

    private function end(Request $request, string $message): Response
    {
        $this->auth->logout($request);

        return redirect()->route('admin.login')->with('admin_notice', $message);
    }
}
