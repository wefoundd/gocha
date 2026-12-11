<?php

namespace App\Http\Controllers\Admin;

use App\Admin\AdminAccountManager;
use App\Admin\AdminAudit;
use App\Admin\AdminAuthService;
use App\Admin\AdminPermission;
use App\Models\AdminAccount;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Web admin sign-ins (3-17, admin): the web side of gocha:admin-create,
 * gocha:admin-disable and gocha:admin-reset-2fa, through the same
 * AdminAccountManager. Every action is audited (`admins.*`).
 *
 * An admin cannot disable or reset their own sign-in here (no locking
 * yourself out by mistake); the commands still can. Create makes a new
 * sign-in only: a new password or role for an existing one stays with
 * gocha:admin-create.
 *
 * Create and reset-2fa ask for the acting admin's own password again (step-up,
 * the account page's re-check rules: throttled by `admin-reauth`, the session
 * is signed out after admin.reauth.max_failures wrong entries). A sign-in made
 * here must change its password at its first sign-in.
 */
class AdminAccountController extends AdminController
{
    public const SIGNED_OUT = AccountController::SIGNED_OUT;

    public function __construct(
        private readonly AdminAccountManager $manager,
        private readonly AdminAudit $audit,
        private readonly AdminAuthService $auth,
    ) {}

    public function index(Request $request): View
    {
        $rows = AdminAccount::query()
            ->orderBy('disabled_at')
            ->orderBy('email')
            ->simplePaginate(50, ['id', 'user_id', 'email', 'role', 'totp_confirmed_at', 'locked_until', 'last_login_at', 'disabled_at', 'created_at']);

        return view('admin.admins.index', [
            'rows' => $rows,
            'me' => $this->admin($request),
            'roles' => AdminPermission::ROLES,
            'minPassword' => (int) config('admin.password.min_length', 12),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $min = (int) config('admin.password.min_length', 12);
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'role' => ['required', 'string', Rule::in(AdminPermission::ROLES)],
            'password' => ['required', 'string', 'min:'.$min, 'max:1024', 'confirmed'],
            'current_password' => ['required', 'string', 'max:1024'],
        ]);

        if ($refused = $this->refuseWithoutReauth($request, $data['current_password'], 'admins.create_refused')) {
            return $refused;
        }

        $email = Str::lower(trim($data['email']));

        $user = User::query()->where('email', $email)->first();
        if (! $user) {
            throw ValidationException::withMessages(['email' => 'No Gocha user has this email. The person signs in to the app once first.']);
        }

        $account = DB::transaction(function () use ($user, $email, $data) {
            // On the locked row: a user disabled meanwhile gets no admin sign-in.
            if (User::query()->whereKey($user->id)->lockForUpdate()->value('disabled_at') !== null) {
                throw ValidationException::withMessages(['email' => 'This Gocha user is disabled. Enable them on the Users page first.']);
            }

            if (AdminAccount::query()->where('user_id', $user->id)->orWhere('email', $email)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['email' => 'This person already has an admin sign-in. Use the actions in the list, or gocha:admin-create to set a new password or role.']);
            }

            ['account' => $account] = $this->manager->save($user, $email, $data['role'], $data['password']);
            // The creator knows this password: the person replaces it at their first sign-in.
            $account->forceFill(['password_change_required' => true])->save();
            $this->audit->record('admins.created', $account, null, ['email' => $email, 'role' => $data['role'], 'user_id' => $user->id, 'must_change_at_first_sign_in' => true]);

            return $account;
        });

        return redirect()->route('admin.admins')->with('admin_notice', 'Admin sign-in created for '.$account->email.' ('.$account->role.'). They set up an authenticator and choose a new password at the first sign-in. Give them this password in person or by a separate channel.');
    }

    public function disable(Request $request, AdminAccount $adminAccount): RedirectResponse
    {
        return $this->toggle($request, $adminAccount, true);
    }

    public function enable(Request $request, AdminAccount $adminAccount): RedirectResponse
    {
        return $this->toggle($request, $adminAccount, false);
    }

    public function resetTwoFactor(Request $request, AdminAccount $adminAccount): RedirectResponse
    {
        $this->refuseSelf($request, $adminAccount);

        $data = $request->validate(['current_password' => ['required', 'string', 'max:1024']]);
        if ($refused = $this->refuseWithoutReauth($request, $data['current_password'], 'admins.2fa_reset_refused')) {
            return $refused;
        }

        DB::transaction(function () use ($adminAccount) {
            $before = $this->manager->resetTwoFactor($adminAccount);
            $this->audit->record('admins.2fa_reset', $adminAccount, $before, ['two_factor' => false, 'recovery_codes_left' => 0]);
        });

        return redirect()->route('admin.admins')->with('admin_notice', 'Two-step sign-in reset for '.$adminAccount->email.'. Their sessions ended; the password alone now starts a new setup, so change it too if it may be known.');
    }

    private function toggle(Request $request, AdminAccount $adminAccount, bool $disable): RedirectResponse
    {
        $this->refuseSelf($request, $adminAccount);

        // A disabled Gocha user's sign-in would stay inactive (AdminAccount::isActive): enable the user first.
        if (! $disable && $adminAccount->user?->isDisabled()) {
            throw ValidationException::withMessages(['admin' => 'This person\'s Gocha user is disabled. Enable the user on the Users page first.']);
        }

        $changed = DB::transaction(function () use ($adminAccount, $disable) {
            $changed = $this->manager->setDisabled($adminAccount, $disable);
            $this->audit->record($disable ? 'admins.disabled' : 'admins.enabled', $adminAccount, ['disabled' => $changed ? ! $disable : $disable], [
                'disabled' => $disable,
                'changed' => $changed,
            ]);

            return $changed;
        });

        $state = $disable ? 'off' : 'on';

        return redirect()->route('admin.admins')->with('admin_notice', $changed
            ? 'The admin sign-in for '.$adminAccount->email.' is now '.$state.'.'.($disable ? ' Their sessions ended.' : '')
            : $adminAccount->email.' was already '.$state.'. Nothing changed.');
    }

    /**
     * Step-up: the acting admin's own password again. Null when it is right;
     * otherwise the answer to send (an error, or the sign-in page once the
     * session was signed out for too many wrong entries).
     */
    private function refuseWithoutReauth(Request $request, string $currentPassword, string $refusedAction): ?RedirectResponse
    {
        $me = $this->admin($request);

        if (Hash::check($currentPassword, (string) $me->password)) {
            $this->auth->clearReauthFailures($request);

            return null;
        }

        if ($this->auth->registerReauthFailure($request, $me, $refusedAction, 'wrong_current_password')) {
            return redirect()->route('admin.login')->withErrors(['email' => self::SIGNED_OUT]);
        }

        return redirect()->route('admin.admins')->withErrors(['current_password' => 'Your password is not right.'])->withInput($request->except(['password', 'password_confirmation', 'current_password']));
    }

    private function refuseSelf(Request $request, AdminAccount $target): void
    {
        if ((int) $target->id === (int) $this->admin($request)->id) {
            throw ValidationException::withMessages(['admin' => 'You cannot change your own sign-in here. Use your account page, or the artisan commands.']);
        }
    }
}
