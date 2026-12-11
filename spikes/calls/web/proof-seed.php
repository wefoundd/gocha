<?php

// Helper of app-e2ee-proof.mjs. Local databases only: it refuses to run unless APP_ENV=local.
//
//   php proof-seed.php <path to app_gocha> seed    three users with device tokens, as JSON
//   php proof-seed.php <path to app_gocha> calls   every call row: state, e2ee flag, whether a key is stored

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$app = rtrim($argv[1] ?? '', '/');
$mode = $argv[2] ?? 'seed';

require $app.'/vendor/autoload.php';
$laravel = require $app.'/bootstrap/app.php';
$laravel->make(Kernel::class)->bootstrap();

if (! $laravel->environment('local')) {
    fwrite(STDERR, "Refusing to run outside APP_ENV=local.\n");
    exit(1);
}

if ($mode === 'calls') {
    $rows = DB::table('calls')->orderBy('id')->get(['id', 'state', 'end_reason', 'e2ee', 'e2ee_key'])
        ->map(fn ($row) => [
            'id' => (int) $row->id,
            'state' => $row->state,
            'endReason' => $row->end_reason,
            'e2ee' => (bool) $row->e2ee,
            'keyStored' => $row->e2ee_key !== null,
            // Proves the column is ciphertext, without printing it.
            'keyLooksEncrypted' => $row->e2ee_key !== null && str_starts_with((string) $row->e2ee_key, 'eyJpdiI6'),
        ]);
    echo json_encode($rows, JSON_PRETTY_PRINT), "\n";
    exit(0);
}

$run = Str::lower(Str::random(6));
$users = [];
foreach (['Alice', 'Bob', 'Carol'] as $name) {
    $user = User::factory()->create([
        'name' => $name.' Proof',
        'email' => Str::lower($name).'-'.$run.'@proof.invalid',
    ]);
    $users[] = [
        'id' => (int) $user->id,
        'name' => $name,
        'token' => $user->createToken('device:'.Str::uuid(), ['account:access'])->plainTextToken,
    ];
}
echo json_encode($users), "\n";
