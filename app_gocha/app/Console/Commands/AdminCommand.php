<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class AdminCommand extends Command
{
    protected $signature = 'gocha:admin
                            {email : Email address of an existing user}
                            {--revoke : Remove admin access instead of granting it}';

    protected $description = 'Grant or revoke Gocha admin access (users.is_admin) for an existing user.';

    public function handle(): int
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

        return self::SUCCESS;
    }
}
