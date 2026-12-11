<?php

namespace App\Http\Controllers\Admin;

use App\Admin\AdminAudit;
use App\Admin\AdminAuthService;
use App\Admin\Totp;
use App\Http\Controllers\Controller;
use App\Models\AdminAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The second sign-in step. Reached only with a fresh, accepted password
 * (AdminAuthService::pendingAccount). An account without an authenticator
 * must set one up here before it can open any page.
 */
class TwoFactorController extends Controller
{
    public function __construct(
        private readonly AdminAuthService $auth,
        private readonly AdminAudit $audit,
    ) {}

    public function show(Request $request): View|RedirectResponse
    {
        $account = $this->auth->pendingAccount($request);
        if (! $account) {
            return redirect()->route('admin.login');
        }

        if ($account->hasTwoFactor()) {
            return view('admin.auth.two-factor');
        }

        // Not confirmed yet: keep one secret until a code proves the app has it.
        if (empty($account->totp_secret)) {
            $account->forceFill(['totp_secret' => Totp::generateSecret(), 'totp_last_step' => null])->save();
        }

        $secret = (string) $account->totp_secret;

        return view('admin.auth.two-factor-setup', [
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'uri' => Totp::provisioningUri($secret, $account->email, (string) config('admin.two_factor.issuer', 'Gocha Admin')),
        ]);
    }

    /** First sign-in: confirm the authenticator, show the recovery codes once. */
    public function enrol(Request $request): View|RedirectResponse
    {
        $account = $this->auth->pendingAccount($request);
        if (! $account) {
            return redirect()->route('admin.login');
        }

        if ($account->hasTwoFactor() || empty($account->totp_secret)) {
            return redirect()->route('admin.two-factor');
        }

        $data = $request->validate(['code' => ['required', 'string', 'max:16']]);

        if (! $this->auth->verifyTotp($account, $data['code'])) {
            return $this->failed($request, $account, 'totp_setup');
        }

        $account->forceFill(['totp_confirmed_at' => now()])->save();
        $codes = $this->auth->generateRecoveryCodes($account);
        $this->audit->record('auth.2fa_enrolled', $account, null, ['recovery_codes' => count($codes)], $account);

        $this->auth->completeLogin($request, $account, 'totp_setup');

        // Rendered straight into this response: the plain codes are never stored.
        return view('admin.auth.recovery-codes', ['codes' => $codes, 'adminAccount' => $account]);
    }

    public function verify(Request $request): RedirectResponse
    {
        $account = $this->auth->pendingAccount($request);
        if (! $account) {
            return redirect()->route('admin.login');
        }

        if (! $account->hasTwoFactor()) {
            return redirect()->route('admin.two-factor');
        }

        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:16', 'required_without:recovery_code'],
            'recovery_code' => ['nullable', 'string', 'max:32', 'required_without:code'],
        ]);

        if (! empty($data['code'])) {
            if (! $this->auth->verifyTotp($account, $data['code'])) {
                return $this->failed($request, $account, 'totp');
            }

            $this->auth->completeLogin($request, $account, 'totp');
        } else {
            if (! $this->auth->useRecoveryCode($account, (string) $data['recovery_code'])) {
                return $this->failed($request, $account, 'recovery_code');
            }

            $this->audit->record('auth.recovery_code_used', $account, null, [
                'codes_left' => $account->recoveryCodesLeft(),
            ], $account);
            $this->auth->completeLogin($request, $account, 'recovery_code');
        }

        return redirect()->route('admin.dashboard');
    }

    private function failed(Request $request, AdminAccount $account, string $step): RedirectResponse
    {
        $this->auth->registerFailure($account, $step);

        if ($account->isLocked()) {
            $request->session()->invalidate();

            return redirect()->route('admin.login')->withErrors(['email' => LoginController::FAILED]);
        }

        return redirect()->route('admin.two-factor')->withErrors(['code' => 'That code did not work. Check the time on your phone and try the next code.']);
    }
}
