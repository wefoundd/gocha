<?php

/*
 * One concurrent sign-in attempt for AdminLockoutConcurrencyTest. Runs as its
 * own PHP process with its own database connection, waits for the shared
 * start time, makes one password check and prints the outcome as JSON.
 *
 * Usage: php admin_lockout_worker.php <start-at-unix-micro> <email> <password>
 */

use App\Admin\AdminAuthService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $startAt, $email, $password] = $argv;
$auth = $app->make(AdminAuthService::class);

$wait = (float) $startAt - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    echo json_encode(['ok' => $auth->checkPassword($email, $password) !== null]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e::class.': '.$e->getMessage()]);
}
