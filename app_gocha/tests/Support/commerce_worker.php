<?php

/*
 * One concurrent client for CommerceConcurrencyTest. Runs as its own PHP
 * process with its own database connection, waits for the shared start time,
 * makes one CommerceService call and prints the outcome as JSON.
 *
 * Usage: php commerce_worker.php <start-at-unix-micro> <json job>
 */

use App\Exceptions\OrderException;
use App\Models\BusinessListing;
use App\Models\User;
use App\Services\Commerce\CommerceService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$startAt = (float) $argv[1];
$job = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);

$commerce = $app->make(CommerceService::class);
$user = isset($job['userId']) ? User::query()->findOrFail($job['userId']) : null;
$business = isset($job['businessId']) ? BusinessListing::query()->findOrFail($job['businessId']) : null;

// Everyone starts together.
$wait = $startAt - microtime(true);
if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

try {
    $result = match ($job['action']) {
        'order' => ['id' => $commerce->placeOrder($user, $business, $job['data'])[0]->id],
        'reservation' => ['id' => $commerce->requestReservation($user, $business, $job['data'])[0]->id],
        'expire' => ['expired' => $commerce->expireOrder($job['orderId'])],
        'pay' => ['status' => $commerce->markOrderPaid($job['orderId'], 'pi_'.$job['orderId'], $job['amount'], 'USD')->status],
    };
    echo json_encode(['ok' => true] + $result);
} catch (OrderException $e) {
    echo json_encode(['ok' => false, 'code' => $e->errorCode]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'code' => 'ERROR', 'error' => get_class($e).': '.$e->getMessage()]);
}
