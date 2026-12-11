<?php

namespace App\Http\Controllers\Admin;

use App\Admin\AdminAudit;
use App\Admin\AdminAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

/** The signed-in admin's own password and recovery codes. */
class AccountController extends AdminController
{
    public const SIGNED_OUT = 'You were signed out after too many wrong entries. Sign in again.';

    public function __construct(
        private readonly AdminAuthService $auth,
        private readonly AdminAudit $audit,
    ) {}

    public function show(Request $request): View
    {
        return view('admin.account', ['account' => $this->admin($request)]);
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $account = $this->admin($request);
        $min = (int) config('admin.password.min_length', 12);

        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:1024'],
            'password' => ['required', 'string', 'min:'.$min, 'max:1024', 'confirmed', 'different:current_password'],
        ]);

        if (! Hash::check($data['current_password'], (string) $account->password)) {
            if ($this->auth->registerReauthFailure($request, $account, 'account.password_change_refused', 'wrong_current_password')) {
                return $this->signedOut();
            }

            return redirect()->route('admin.account')->withErrors(['current_password' => 'The current password is not right.']);
        }
        $this->auth->clearReauthFailures($request);

        $account->forceFill([
            'password' => $data['password'],
            'password_changed_at' => now(),
            // A sign-in made on the Admins page is free to use once its own password is set.
            'password_change_required' => false,
        ])->save();

        // Every other session of this account ends; this one continues.
        $this->auth->bumpAuthVersion($account);
        $mark = (array) $request->session()->get(AdminAuthService::TWO_FACTOR, []);
        $request->session()->put(AdminAuthService::TWO_FACTOR, ['av' => $account->auth_version] + $mark);

        $this->audit->record('account.password_changed', $account, null, ['other_sessions_ended' => true]);

        return redirect()->route('admin.account')->with('admin_notice', 'Password changed. Other sessions were signed out.');
    }

    public function regenerateRecoveryCodes(Request $request): View|RedirectResponse
    {
        $account = $this->admin($request);

        $data = $request->validate(['code' => ['required', 'string', 'max:16']]);

        if (! $this->auth->verifyTotp($account, $data['code'])) {
            if ($this->auth->registerReauthFailure($request, $account, 'account.recovery_codes_refused', 'wrong_code')) {
                return $this->signedOut();
            }

            return redirect()->route('admin.account')->withErrors(['code' => 'That code did not work. Wait for the next code and try again.']);
        }
        $this->auth->clearReauthFailures($request);

        $before = $account->recoveryCodesLeft();
        $codes = $this->auth->generateRecoveryCodes($account);

        $this->audit->record('account.recovery_codes_regenerated', $account, ['codes_left' => $before], ['codes_left' => count($codes)]);

        return view('admin.auth.recovery-codes', ['codes' => $codes]);
    }

    /** Too many wrong entries in this session: it was signed out (AdminAuthService::registerReauthFailure). */
    private function signedOut(): RedirectResponse
    {
        return redirect()->route('admin.login')->withErrors(['email' => self::SIGNED_OUT]);
    }
}
