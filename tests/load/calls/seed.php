<?php

// 1B-10: create load-test users with device tokens in the LOCAL database named by app_gocha/.env.
// Usage: php seed.php <count> <prefix>   -> JSON [{id, name, token}] on stdout.
// Refuses to run unless APP_ENV is local and the database is the load test's own.

use App\Models\User;
use Illuminate\Support\Str;

$root = dirname(__DIR__, 3).'/app_gocha';
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (config('app.env') !== 'local' || config('database.connections.mysql.database') !== 'gocha_load') {
    fwrite(STDERR, "refusing: not the local load-test database\n");
    exit(1);
}

$count = max(1, (int) ($argv[1] ?? 2));
$prefix = preg_replace('/[^a-z0-9]/', '', strtolower($argv[2] ?? 'load')) ?: 'load';
$out = [];
for ($i = 1; $i <= $count; $i++) {
    $user = User::query()->forceCreate([
        'name' => ucfirst($prefix).' '.$i,
        'username' => $prefix.'_'.$i.'_'.Str::lower(Str::random(4)),
        'email' => $prefix.'.'.$i.'.'.Str::lower(Str::random(6)).'@load.test',
        'password' => Str::random(32),
        'primary_login_channel' => 'email',
        'language' => 'en',
        'email_verified_at' => now(),
        'onboarding_completed_at' => now(),
        'terms_accepted_at' => now(),
        'ai_features_enabled' => false,
        'ai_consent_decided_at' => now(),
        'discoverable' => false,
    ]);
    $token = $user->createToken('device:'.Str::uuid(), ['account:access'])->plainTextToken;
    $out[] = ['id' => $user->id, 'name' => $user->name, 'token' => $token];
}
echo json_encode($out);
