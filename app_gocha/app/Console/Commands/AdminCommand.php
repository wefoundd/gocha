<?php

namespace App\Console\Commands;

use App\Admin\AdminAudit;
use App\Admin\AdminPermission;
use App\Models\AdminAccount;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class AdminCommand extends Command
{
    protected $signature = 'gocha:admin
                            {email : Email address of an existing user}
                            {--revoke : Remove admin access instead of granting it}';

    protected $description = 'Grant or revoke Gocha API admin access (users.is_admin) for an existing user. Revoking also turns off their web admin sign-in.';

    public function handle(AdminAudit $audit): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));
        $revoke = (bool) $this->option('revoke');

        $user = $email === '' ? null : User::query()->where('email', $email)->first();
        if (! $user) {
            $this->error('No user found with email '.$email.'. Nothing changed.');

            return self::FAILURE;
        }

        $label = $email.' (id '.$user->id.')';

        if ((bool) $user->is_admin === ! $revoke) {
            $this->info($revoke ? $label.' is not an admin. Nothing changed.' : $label.' is already an admin. Nothing changed.');

            return self::SUCCESS;
        }

        $user->forceFill(['is_admin' => ! $revoke])->save();

        $this->info($revoke ? 'Revoked admin from '.$label.'.' : 'Granted admin to '.$label.'.');

        // A revoked admin must not keep the web admin (docs/design/admin.md).
        // A support sign-in never depended on is_admin, so it is left alone.
        if ($revoke) {
            $account = AdminAccount::query()
                ->where('user_id', $user->id)
                ->where('role', AdminPermission::ROLE_ADMIN)
                ->whereNull('disabled_at')
                ->first();

            if ($account) {
                $account->forceFill(['disabled_at' => now(), 'auth_version' => $account->auth_version + 1])->save();
                $audit->record('cli.admin_disabled', $account, ['disabled' => false], [
                    'disabled' => true,
                    'reason' => 'gocha:admin --revoke',
                    'os_user' => get_current_user(),
                ], actorLabel: 'artisan');
                $this->info('Their web admin sign-in (/admin) was turned off too.');
            }
        }

        return self::SUCCESS;
    }
}
