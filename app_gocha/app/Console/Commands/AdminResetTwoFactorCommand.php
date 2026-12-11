<?php

namespace App\Console\Commands;

use App\Admin\AdminAudit;
use App\Models\AdminAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class AdminResetTwoFactorCommand extends Command
{
    protected $signature = 'gocha:admin-reset-2fa {email : Email of the admin sign-in}';

    protected $description = 'Remove a web admin\'s authenticator and recovery codes (lost phone). They set up a new one at the next sign-in.';

    public function handle(AdminAudit $audit): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));
        $account = $email === '' ? null : AdminAccount::query()->where('email', $email)->first();

        if (! $account) {
            $this->error('No admin sign-in found for '.$email.'. Nothing changed.');

            return self::FAILURE;
        }

        if (! $this->confirm('Remove the authenticator and recovery codes of '.$email.'? Confirm their identity first.')) {
            $this->info('Nothing changed.');

            return self::SUCCESS;
        }

        $before = ['two_factor' => $account->hasTwoFactor(), 'recovery_codes_left' => $account->recoveryCodesLeft()];

        $account->forceFill([
            'totp_secret' => null,
            'totp_confirmed_at' => null,
            'totp_last_step' => null,
            'recovery_codes' => null,
            'failed_attempts' => 0,
            'locked_until' => null,
            'auth_version' => $account->auth_version + 1,
        ])->save();

        $audit->record('cli.2fa_reset', $account, $before, [
            'two_factor' => false,
            'recovery_codes_left' => 0,
            'os_user' => get_current_user(),
        ], actorLabel: 'artisan');

        $this->info('Two-step sign-in was reset for '.$email.'. Their sessions are signed out.');
        $this->line('Until they sign in and set up a new authenticator, the password alone starts that setup: change it too if it may be known (gocha:admin-create '.$email.').');

        return self::SUCCESS;
    }
}
