<?php

namespace Tests\Feature;

use App\Jobs\Payments\RefundOrder;
use App\Models\CommerceTransition;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\AccountDeletionService;
use App\Support\OrderStatus;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PDOException;
use Tests\Support\CommerceFixtures;
use Tests\TestCase;

/**
 * The retry of the account deletion transaction (AccountDeletionService,
 * docs/design/orders.md section 5). Laravel retries only an outermost
 * transaction, so this needs a test that is not wrapped in one: SQLite in
 * memory, as phpunit.xml sets (RefreshDatabase migrates it afresh instead).
 */
class AccountDeletionRetryTest extends TestCase
{
    use CommerceFixtures;
    use RefreshDatabase;

    /**
     * An attempt that deadlocks after it asked for a refund leaves nothing
     * behind: the refund job is queued once, by the attempt that commits.
     */
    public function test_a_refund_queued_in_an_attempt_that_deadlocks_is_sent_once_after_the_retry(): void
    {
        if (DB::transactionLevel() > 0) {
            $this->markTestSkipped('Needs a test without a wrapping transaction (SQLite in memory): Laravel retries only an outermost one.');
        }
        Queue::fake();
        $owner = User::factory()->create();
        $shop = $this->listing($owner);
        $paid = Order::query()->create([
            'kind' => 'order',
            'business_listing_id' => $shop->id,
            'business_name' => $shop->name,
            'customer_user_id' => User::factory()->create()->id,
            'status' => OrderStatus::PAID,
            'fulfilment_type' => 'pickup',
            'currency' => 'USD',
            'total_minor' => 1250,
            'payment_intent_id' => 'pi_retry',
            'stripe_account_id' => 'acct_retry',
            'paid_at' => now(),
        ]);

        // The first attempt deadlocks at its last write, after settling the
        // order (and queueing the refund for after the commit).
        $attempts = 0;
        DB::listen(function (QueryExecuted $query) use (&$attempts) {
            if (! str_starts_with($query->sql, 'delete from "users"')) {
                return;
            }
            if (++$attempts === 1) {
                throw new QueryException($query->connectionName, $query->sql, $query->bindings, new PDOException(
                    'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction',
                ));
            }
        });

        app(AccountDeletionService::class)->delete($owner);

        $this->assertSame(2, $attempts);
        $this->assertNull(User::query()->find($owner->id));
        Queue::assertPushed(RefundOrder::class, 1);
        $paid->refresh();
        $this->assertSame([OrderStatus::CANCELLED, true], [$paid->status, $paid->needsRefund()]);
        $this->assertSame(1, CommerceTransition::query()->where('subject_type', CommerceTransition::ORDER)
            ->where('subject_id', $paid->id)->where('to_status', OrderStatus::CANCELLED)->count());
    }
}
