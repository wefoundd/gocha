<?php

namespace App\Http\Controllers\Admin;

use App\Admin\AdminAccountManager;
use App\Admin\AdminAudit;
use App\Admin\AdminPermission;
use App\Models\AdminAccount;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
 */
class AdminAccountController extends AdminController
{
    public function __construct(
        private readonly AdminAccountManager $manager,
        private readonly AdminAudit $audit,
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
        ]);
        $email = Str::lower(trim($data['email']));

        $user = User::query()->where('email', $email)->first();
        if (! $user) {
            throw ValidationException::withMessages(['email' => 'No Gocha user has this email. The person signs in to the app once first.']);
        }

        $account = DB::transaction(function () use ($user, $email, $data) {
            if (AdminAccount::query()->where('user_id', $user->id)->orWhere('email', $email)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['email' => 'This person already has an admin sign-in. Use the actions in the list, or gocha:admin-create to set a new password or role.']);
            }

            ['account' => $account] = $this->manager->save($user, $email, $data['role'], $data['password']);
            $this->audit->record('admins.created', $account, null, ['email' => $email, 'role' => $data['role'], 'user_id' => $user->id]);

            return $account;
        });

        return redirect()->route('admin.admins')->with('admin_notice', 'Admin sign-in created for '.$account->email.' ('.$account->role.'). They set up an authenticator at the first sign-in. Give them the password in person or by a separate channel.');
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

        DB::transaction(function () use ($adminAccount) {
            $before = $this->manager->resetTwoFactor($adminAccount);
            $this->audit->record('admins.2fa_reset', $adminAccount, $before, ['two_factor' => false, 'recovery_codes_left' => 0]);
        });

        return redirect()->route('admin.admins')->with('admin_notice', 'Two-step sign-in reset for '.$adminAccount->email.'. Their sessions ended; the password alone now starts a new setup, so change it too if it may be known.');
    }

    private function toggle(Request $request, AdminAccount $adminAccount, bool $disable): RedirectResponse
    {
        $this->refuseSelf($request, $adminAccount);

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

    private function refuseSelf(Request $request, AdminAccount $target): void
    {
        if ((int) $target->id === (int) $this->admin($request)->id) {
            throw ValidationException::withMessages(['admin' => 'You cannot change your own sign-in here. Use your account page, or the artisan commands.']);
        }
    }
}
