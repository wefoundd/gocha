<?php

namespace App\Console\Commands;

use App\Admin\AdminAudit;
use App\Admin\AdminPermission;
use App\Models\AdminAccount;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class AdminCreateCommand extends Command
{
    protected $signature = 'gocha:admin-create
                            {email : Email of an existing Gocha user}
                            {--role=admin : admin or support}';

    protected $description = 'Create a web admin sign-in (/admin) for an existing user, or reset its password and role. Asks for the password.';

    public function handle(AdminAudit $audit): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));
        $role = Str::lower(trim((string) $this->option('role')));

        if (! in_array($role, AdminPermission::ROLES, true)) {
            $this->error('Role must be one of: '.implode(', ', AdminPermission::ROLES).'. Nothing changed.');

            return self::FAILURE;
        }

        $user = $email === '' ? null : User::query()->where('email', $email)->first();
        if (! $user) {
            $this->error('No user found with email '.$email.'. Nothing changed.');
            $this->line('The person signs in to the Gocha app once first (or run gocha:provision-user).');

            return self::FAILURE;
        }

        $account = AdminAccount::query()->where('user_id', $user->id)->first();

        if ($account && ! $this->confirm('An admin sign-in exists for '.$email.' (role '.$account->role.'). Set a new password and role '.$role.'?')) {
            $this->info('Nothing changed.');

            return self::SUCCESS;
        }

        // Asked for, never an argument: arguments end up in shell history and process lists.
        $min = (int) config('admin.password.min_length', 12);
        $password = (string) $this->secret('Password (at least '.$min.' characters)');
        if (mb_strlen($password) < $min) {
            $this->error('The password needs at least '.$min.' characters. Nothing changed.');

            return self::FAILURE;
        }

        if (! hash_equals($password, (string) $this->secret('Password again'))) {
            $this->error('The two passwords are different. Nothing changed.');

            return self::FAILURE;
        }

        $before = $account ? ['role' => $account->role, 'disabled' => $account->disabled_at !== null] : null;

        $account ??= new AdminAccount(['user_id' => $user->id]);
        $created = ! $account->exists;

        $account->forceFill([
            'email' => $email,
            'role' => $role,
            'password' => $password,
            'password_changed_at' => now(),
            'failed_attempts' => 0,
            'locked_until' => null,
            'disabled_at' => null,
            // Signs out every session that used the old password or role.
            'auth_version' => ($account->auth_version ?? 0) + 1,
        ])->save();

        $audit->record(
            $created ? 'cli.admin_created' : 'cli.admin_updated',
            $account,
            $before,
            ['role' => $role, 'disabled' => false, 'os_user' => get_current_user()],
            actorLabel: 'artisan',
        );

        $this->info(($created ? 'Created' : 'Updated').' the '.$role.' sign-in for '.$email.' (admin account '.$account->id.').');
        $this->line($account->hasTwoFactor()
            ? 'Two-step sign-in stays as it was.'
            : 'At the first sign-in at /admin/login the person sets up an authenticator app.');
        if ($role === AdminPermission::ROLE_ADMIN && ! $user->is_admin) {
            $this->line('Note: the in-app admin review screen (/api/admin) is separate. Grant it with: php artisan gocha:admin '.$email);
        }

        return self::SUCCESS;
    }
}
