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
use App\Models\CatalogItem;
use App\Models\Message;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Auth\AccountDeletionService;
use App\Services\Business\CatalogService;
use App\Services\Commerce\CommerceService;
use App\Services\Payments\LedgerService;
use App\Services\Payments\RefundService;
use App\Services\Payments\StripeGateway;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Stripe never answers from the network here (3-14): every refund this
// worker asks for "succeeds" at once, so only our own locks stand between
// two workers and refunding more than was paid.
//
// The fake's own state (Gocha's application fee) lives in two scratch tables,
// read and written on a connection of its own. Stripe is outside our
// database: what it answers never depends on our transaction. On the main
// connection, a read made inside the order lock's transaction would come from
// that transaction's REPEATABLE READ snapshot, which `lockOrder` opens with an
// unlocked read BEFORE waiting for the lock, so it would miss a fee refund
// another worker made while this one waited. Real Stripe cannot answer stale
// like that; the fake must not either.
config(['database.connections.fake_stripe' => config('database.connections.'.config('database.default'))]);

$app->instance(StripeGateway::class, new class extends Tests\Support\FakeStripeGateway
{
    public function createRefund(string $account, array $params, string $idempotencyKey): array
    {
        // Stripe's idempotency across processes: the same key is the same refund.
        return [
            'id' => 're_worker_'.substr(hash('sha256', $account.'|'.$idempotencyKey), 0, 16), 'status' => 'succeeded', 'amount' => $params['amount'],
            'currency' => 'USD', 'charge' => null, 'payment_intent' => $params['payment_intent'],
            'metadata' => $params['metadata'], 'failure_reason' => null, 'created' => time(), 'balance_transaction' => null,
        ];
    }

    // Gocha's application fee, shared by every worker through two scratch
    // tables the fee test creates (Stripe's state is one, the workers many).
    public function retrieveApplicationFee(string $feeId): array
    {
        if (! Schema::connection('fake_stripe')->hasTable('fake_stripe_fees')) {
            return parent::retrieveApplicationFee($feeId);
        }
        $fee = DB::connection('fake_stripe')->table('fake_stripe_fees')->where('id', $feeId)->first();
        // Hold the answer a moment: without the order lock around the true-up,
        // two workers would both read before either refunds.
        usleep(300_000);

        return [
            'id' => $fee->id, 'amount' => (int) $fee->amount, 'amount_refunded' => (int) $fee->amount_refunded,
            'currency' => 'USD', 'charge' => null, 'account' => 'acct_conc', 'created' => time(),
        ];
    }

    public function refundApplicationFee(string $feeId, int $amount, string $idempotencyKey): array
    {
        $stripe = DB::connection('fake_stripe');
        if (! Schema::connection('fake_stripe')->hasTable('fake_stripe_fees')) {
            return parent::refundApplicationFee($feeId, $amount, $idempotencyKey);
        }
        // Stripe's idempotency: the same key is the same fee refund.
        if ($done = $stripe->table('fake_stripe_fee_refunds')->where('idempotency_key', $idempotencyKey)->first()) {
            return ['id' => 'fr_'.$done->id, 'amount' => (int) $done->amount];
        }
        $moved = $stripe->table('fake_stripe_fees')->where('id', $feeId)
            ->whereRaw('amount_refunded + ? <= amount', [$amount])
            ->increment('amount_refunded', $amount);
        if ($moved !== 1) {
            throw new App\Services\Payments\StripeGatewayException('amount_too_large', 400);
        }
        $id = $stripe->table('fake_stripe_fee_refunds')->insertGetId(['fee_id' => $feeId, 'amount' => $amount, 'idempotency_key' => $idempotencyKey]);

        return ['id' => 'fr_'.$id, 'amount' => $amount];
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
        // 4-09: the customer places a draft, naming their business chat for its card.
        'submit' => ['status' => $commerce->submitOrder(Order::query()->findOrFail($job['orderId']), $user, $job['conversationId'] ?? null)->status],
        'cancel' => ['status' => $commerce->cancelOrderAsCustomer(Order::query()->findOrFail($job['orderId']), $user)->status],
        'cancel-reservation' => ['status' => $commerce->cancelReservationAsCustomer(Reservation::query()->findOrFail($job['reservationId']), $user)->status],
        // The owner deleting one catalog item (CatalogController::destroy).
        'delete-item' => (function () use ($app, $job) {
            $app->make(CatalogService::class)->delete(CatalogItem::query()->findOrFail($job['itemId']));

            return ['deleted' => true];
        })(),
        // A ledger row for a balance transaction Stripe reported (PaidStep, refunds, disputes).
        'ledger' => ['created' => $app->make(LedgerService::class)
            ->record($job['bt'], $job['account'], Order::query()->findOrFail($job['orderId']))['created']],
        'business-move' => ['status' => $commerce->transitionOrderAsBusiness(Order::query()->findOrFail($job['orderId']), $user, $job['to'])->status],
        'message' => ['id' => Message::query()->create([
            'conversation_id' => $job['conversationId'],
            'sender_user_id' => $user->id,
            'type' => 'text',
            'body' => 'Is it ready?',
        ])->id],
        'refund' => ['amount' => $app->make(RefundService::class)
            ->refundByBusiness(Order::query()->findOrFail($job['orderId']), $user, $job['amount'] ?? null, null)->amount_minor],
        'sync-refund' => (function () use ($app, $job) {
            // What a refund webhook does: store the refund Stripe returned, then settle.
            $refunds = $app->make(RefundService::class);
            $refunds->syncFromStripe(Order::query()->findOrFail($job['orderId']), $job['refund']);

            return ['status' => $refunds->settle($job['orderId'])->status];
        })(),
        // A second refund event for refunds already stored: only the settle step.
        'settle' => ['status' => $app->make(RefundService::class)->settle($job['orderId'])->status],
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
