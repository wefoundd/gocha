<?php

namespace App\Http\Controllers\Admin;

use App\Admin\AdminAudit;
use App\Admin\AdminAuthService;
use App\Http\Controllers\Controller;
use App\Models\AdminAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class LoginController extends Controller
{
    /** One message for every failure: wrong email, wrong password, disabled, locked. */
    public const FAILED = 'Those details did not work, or the account is locked for a few minutes.';

    public function __construct(
        private readonly AdminAuthService $auth,
        private readonly AdminAudit $audit,
    ) {}

    public function show(): View
    {
        return view('admin.auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:1024'],
        ]);

        $account = $this->auth->checkPassword($data['email'], $data['password']);

        if (! $account) {
            return redirect()->route('admin.login')->withErrors(['email' => self::FAILED])->onlyInput('email');
        }

        // Not signed in yet: nothing but the 2FA pages accept this state.
        $this->auth->beginPending($request, $account);

        return redirect()->route('admin.two-factor');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $account = Auth::guard('admin')->user();

        if ($account instanceof AdminAccount) {
            $this->audit->record('auth.logout', $account, null, null, $account);
        }

        $this->auth->logout($request);

        return redirect()->route('admin.login')->with('admin_notice', 'You are signed out.');
    }
}
