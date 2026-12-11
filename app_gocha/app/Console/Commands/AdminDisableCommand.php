<?php

namespace App\Console\Commands;

use App\Admin\AdminAudit;
use App\Models\AdminAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class AdminDisableCommand extends Command
{
    protected $signature = 'gocha:admin-disable
                            {email : Email of the admin sign-in}
                            {--enable : Turn the sign-in back on}';

    protected $description = 'Turn a web admin sign-in (/admin) off, or back on. Turning it off signs the person out at once.';

    public function handle(AdminAudit $audit): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));
        $enable = (bool) $this->option('enable');
        $account = $email === '' ? null : AdminAccount::query()->where('email', $email)->first();

        if (! $account) {
            $this->error('No admin sign-in found for '.$email.'. Nothing changed.');

            return self::FAILURE;
        }

        if (($account->disabled_at === null) === $enable) {
            $this->info($email.' is already '.($enable ? 'on' : 'off').'. Nothing changed.');

            return self::SUCCESS;
        }

        $account->forceFill([
            'disabled_at' => $enable ? null : now(),
            'auth_version' => $account->auth_version + 1,
        ])->save();

        $audit->record($enable ? 'cli.admin_enabled' : 'cli.admin_disabled', $account, ['disabled' => $enable], [
            'disabled' => ! $enable,
            'os_user' => get_current_user(),
        ], actorLabel: 'artisan');

        $this->info('The admin sign-in for '.$email.' is now '.($enable ? 'on' : 'off').'.');

        return self::SUCCESS;
    }
}
