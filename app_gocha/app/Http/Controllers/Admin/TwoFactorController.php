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

        // Not confirmed yet: a new key for this pending session, kept in the
        // session only. The account gets it when a code from it is confirmed.
        $secret = (string) $this->auth->enrolmentSecret($request, $account);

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

        $secret = $account->hasTwoFactor() ? null : $this->auth->enrolmentSecret($request, $account, create: false);
        if ($secret === null) {
            return redirect()->route('admin.two-factor');
        }

        $data = $request->validate(['code' => ['required', 'string', 'max:16']]);

        $result = $this->auth->attempt(
            $account,
            'totp_setup',
            fn (AdminAccount $row) => $this->auth->confirmEnrolment($row, $secret, $data['code']),
        );
        if ($result !== AdminAuthService::OK) {
            return $this->failed($request, $result);
        }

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
            $result = $this->auth->attempt($account, 'totp', fn (AdminAccount $row) => $this->auth->verifyTotp($row, $data['code']));
            if ($result !== AdminAuthService::OK) {
                return $this->failed($request, $result);
            }

            $this->auth->completeLogin($request, $account, 'totp');
        } else {
            $code = (string) $data['recovery_code'];
            $result = $this->auth->attempt($account, 'recovery_code', fn (AdminAccount $row) => $this->auth->useRecoveryCode($row, $code));
            if ($result !== AdminAuthService::OK) {
                return $this->failed($request, $result);
            }

            $this->audit->record('auth.recovery_code_used', $account, null, [
                'codes_left' => $account->recoveryCodesLeft(),
            ], $account);
            $this->auth->completeLogin($request, $account, 'recovery_code');
        }

        return redirect()->route('admin.dashboard');
    }

    /** After AdminAuthService::attempt() counted the failure (or refused a locked account). */
    private function failed(Request $request, string $result): RedirectResponse
    {
        if ($result === AdminAuthService::LOCKED) {
            $request->session()->invalidate();

            return redirect()->route('admin.login')->withErrors(['email' => LoginController::FAILED]);
        }

        return redirect()->route('admin.two-factor')->withErrors(['code' => 'That code did not work. Check the time on your phone and try the next code.']);
    }
}
