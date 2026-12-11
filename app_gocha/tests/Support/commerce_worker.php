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
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\AccountDeletionService;
use App\Services\Commerce\CommerceService;
use App\Services\Payments\RefundService;
use App\Services\Payments\StripeGateway;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Stripe never answers from the network here (3-14): every refund this
// worker asks for "succeeds" at once, so only our own locks stand between
// two workers and refunding more than was paid.
$app->instance(StripeGateway::class, new class extends Tests\Support\FakeStripeGateway
{
    public function createRefund(string $account, array $params, string $idempotencyKey): array
    {
        return [
            'id' => 're_worker_'.bin2hex(random_bytes(8)), 'status' => 'succeeded', 'amount' => $params['amount'],
            'currency' => 'USD', 'charge' => null, 'payment_intent' => $params['payment_intent'],
            'metadata' => $params['metadata'], 'failure_reason' => null, 'created' => time(), 'balance_transaction' => null,
        ];
    }
});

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
        'cancel' => ['status' => $commerce->cancelOrderAsCustomer(Order::query()->findOrFail($job['orderId']), $user)->status],
        'business-move' => ['status' => $commerce->transitionOrderAsBusiness(Order::query()->findOrFail($job['orderId']), $user, $job['to'])->status],
        'message' => ['id' => Message::query()->create([
            'conversation_id' => $job['conversationId'],
            'sender_user_id' => $user->id,
            'type' => 'text',
            'body' => 'Is it ready?',
        ])->id],
        'refund' => ['amount' => $app->make(RefundService::class)
            ->refundByBusiness(Order::query()->findOrFail($job['orderId']), $user, $job['amount'] ?? null, null)->amount_minor],
        'refund-job' => (function () use ($app, $job) {
            $app->make(RefundService::class)->refundRequested($job['orderId']);

            return ['ran' => true];
        })(),
        'delete-account' => (function () use ($app, $user) {
            $app->make(AccountDeletionService::class)->delete($user);

            return ['deleted' => true];
        })(),
    };
    echo json_encode(['ok' => true] + $result);
} catch (OrderException $e) {
    echo json_encode(['ok' => false, 'code' => $e->errorCode]);
} catch (Illuminate\Database\QueryException $e) {
    // A message sent by a user deleted a moment earlier: the reference fails
    // (the app cannot get here, the user's tokens are gone). A deadlock (1213)
    // or anything else is still an error.
    $code = ($e->errorInfo[1] ?? null) === 1452 ? 'USER_GONE' : 'ERROR';
    echo json_encode(['ok' => false, 'code' => $code, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'code' => 'ERROR', 'error' => get_class($e).': '.$e->getMessage()]);
}
