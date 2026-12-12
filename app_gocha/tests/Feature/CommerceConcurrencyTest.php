<?php

namespace Tests\Feature;

use App\Models\BusinessListing;
use App\Models\CatalogItem;
use App\Models\CommerceTransition;
use App\Models\Message;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\PaymentLedgerEntry;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Auth\AccountDeletionService;
use App\Services\Business\BusinessChatService;
use App\Services\Commerce\CommerceService;
use App\Support\CommerceReason;
use App\Support\OrderStatus;
use App\Support\ReservationStatus;
use Closure;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\CommerceFixtures;
use Tests\TestCase;

/**
 * Orders and reservations under real concurrency (3-10): several PHP
 * processes, each with its own connection, hit CommerceService at the same
 * moment. This is what proves the row locks; SQLite has no row locks, so the
 * tests are skipped there (OrderTest covers the same rules one request at a
 * time).
 *
 * Run: DB_CONNECTION=mysql DB_DATABASE=<empty test db> php artisan test --filter=CommerceConcurrencyTest
 * The database is wiped (migrate:fresh). CI runs it on MariaDB. The workers
 * read the config files, not this process's config() overrides: the caps are
 * the defaults (5 open unpaid orders, 5 pending reservations).
 *
 * The workers commit real rows, so after this class the next RefreshDatabase
 * test migrates afresh (see tearDownAfterClass): run together with other
 * tests on MySQL, those rows would otherwise leak into them.
 *
 * Every test also checks that InnoDB detected no deadlock while it ran
 * (assertPostConditions): account deletion retries a deadlock, so the
 * workers' answers alone would not show one. The counter is server-wide, so
 * run this class serially (never with --parallel) on a database server
 * nothing else uses at the time, as CI does. It is MariaDB's
 * `Innodb_deadlocks` status, or on MySQL the `lock_deadlocks` metric of
 * information_schema.INNODB_METRICS (enabled here if it is off). Where
 * neither can be read, a test that passed is marked incomplete instead.
 */
class CommerceConcurrencyTest extends TestCase
{
    use CommerceFixtures;

    private static bool $migrated = false;

    /** InnoDB's deadlock count when the test started; null where it cannot be read. */
    private ?int $deadlocksAtStart = null;

    /** @var list<array<string, mixed>> the workers' answers last collected, for the deadlock message */
    private array $lastResults = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Needs MySQL or MariaDB: SQLite has no row locks.');
        }

        if (! self::$migrated) {
            Artisan::call('migrate:fresh');
            self::$migrated = true;
        }

        config(['orders.max_open_unpaid_per_customer' => 1000]);

        $this->deadlocksAtStart = $this->deadlocks();
    }

    /**
     * After every test that passed so far: InnoDB detected no deadlock while
     * it ran. Deadlocks are counted server-wide (see the class comment).
     */
    protected function assertPostConditions(): void
    {
        parent::assertPostConditions();

        if ($this->deadlocksAtStart === null) {
            $this->markTestIncomplete(
                'Passed, but deadlocks were not checked: this server has neither the Innodb_deadlocks status '
                .'(MariaDB) nor a readable lock_deadlocks metric in information_schema.INNODB_METRICS.',
            );
        }

        $this->assertSame(
            $this->deadlocksAtStart,
            $this->deadlocks(),
            'InnoDB detected a deadlock during this test (a retried account deletion hides it from the answers): '
            .json_encode($this->lastResults),
        );
    }

    public static function tearDownAfterClass(): void
    {
        // The workers' rows are committed, outside any RefreshDatabase
        // transaction. Make the next RefreshDatabase test in this process run
        // migrate:fresh, as if it were the first, instead of seeing them.
        if (self::$migrated) {
            RefreshDatabaseState::$migrated = false;
            self::$migrated = false;
        }

        parent::tearDownAfterClass();
    }

    /**
     * Run the jobs at the same moment, one process each.
     *
     * @param  list<array<string, mixed>>  $jobs
     * @return list<array<string, mixed>>
     */
    private function together(array $jobs): array
    {
        $startAt = microtime(true) + 1.5;
        $processes = array_map(fn (array $job) => $this->startWorker($job, $startAt), $jobs);

        return $this->results($processes);
    }

    /**
     * One worker process, started now; it makes its call at `$startAt`
     * (at once if that has passed).
     *
     * @param  array<string, mixed>  $job
     */
    private function startWorker(array $job, float $startAt = 0.0): Process
    {
        $process = new Process(
            [PHP_BINARY, base_path('tests/Support/commerce_worker.php'), (string) $startAt, json_encode($job)],
            base_path(),
            [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => config('database.default'),
                'DB_DATABASE' => DB::connection()->getDatabaseName(),
                'CACHE_DRIVER' => 'array',
                'QUEUE_CONNECTION' => 'sync',
                // 3-14: the workers bind a fake Stripe; this only says "configured".
                'STRIPE_SECRET_KEY' => 'sk_test_worker',
            ],
        );
        $process->setTimeout(60);
        $process->start();

        return $process;
    }

    /**
     * Wait for the workers and fail on anything but a clean answer: no
     * deadlock, no SQL error.
     *
     * @param  list<Process>  $processes
     * @return list<array<string, mixed>>
     */
    private function results(array $processes): array
    {
        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            $result = json_decode($process->getOutput(), true);
            $this->assertIsArray($result, 'Worker failed: '.$process->getOutput().$process->getErrorOutput());
            $results[] = $result;
        }

        $this->lastResults = $results;

        foreach ($results as $result) {
            $this->assertNotSame('ERROR', $result['code'] ?? null, $result['error'] ?? '');
        }

        return $results;
    }

    /**
     * Block until `$count` transactions are waiting for a row lock.
     *
     * Poll slowly: InnoDB refreshes `innodb_trx` only when nobody read it for
     * 0.1 s, so a faster loop keeps reading the same stale copy.
     */
    private function waitForLockWaits(int $count): void
    {
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            usleep(250_000);
            $waiting = (int) DB::selectOne(
                "select count(*) as n from information_schema.innodb_trx where trx_state = 'LOCK WAIT'",
            )->n;
            if ($waiting >= $count) {
                return;
            }
        }

        $this->fail('Expected '.$count.' transactions waiting for a lock: '.json_encode(DB::select('show full processlist')));
    }

    /**
     * @param  list<array<string, mixed>>  $results
     */
    private function tally(array $results, ?string $code): int
    {
        return count(array_filter(
            $results,
            fn (array $result) => $code === null ? $result['ok'] : ($result['code'] ?? null) === $code,
        ));
    }

    private function orderJob(User $customer, int $businessId, array $lines, ?string $key = null, ?int $conversationId = null): array
    {
        return [
            'action' => 'order',
            'userId' => $customer->id,
            'businessId' => $businessId,
            'data' => [
                'idempotencyKey' => $key ?? 'key-'.$customer->id.'-'.bin2hex(random_bytes(6)),
                'fulfilment' => 'pickup',
                'lines' => $lines,
                'conversationId' => $conversationId,
            ],
        ];
    }

    /** An order placed in this process, before the workers start. */
    private function placed(User $customer, BusinessListing $shop, array $lines, ?int $conversationId = null, ?string $key = null): Order
    {
        return app(CommerceService::class)->placeOrder($customer, $shop, [
            'idempotencyKey' => $key ?? 'setup-'.bin2hex(random_bytes(8)),
            'fulfilment' => 'pickup',
            'lines' => $lines,
            'conversationId' => $conversationId,
        ])[0];
    }

    public function test_twelve_buyers_cannot_take_more_than_the_five_in_stock(): void
    {
        $shop = $this->listing(User::factory()->create());
        $pizza = $this->product($shop, ['stock' => 5]);

        $jobs = [];
        for ($i = 0; $i < 12; $i++) {
            $jobs[] = $this->orderJob(User::factory()->create(), $shop->id, [['itemId' => $pizza->id, 'quantity' => 1]]);
        }
        $results = $this->together($jobs);

        $this->assertSame(5, $this->tally($results, null));
        $this->assertSame(7, $this->tally($results, 'OUT_OF_STOCK'));
        $this->assertSame(0, $this->stock($pizza));
        $this->assertSame(5, (int) OrderLine::query()->where('catalog_item_id', $pizza->id)->sum('quantity'));
    }

    public function test_carts_that_share_items_in_opposite_order_do_not_deadlock_or_oversell(): void
    {
        $shop = $this->listing(User::factory()->create());
        $pizza = $this->product($shop, ['stock' => 6]);
        $cola = $this->product($shop, ['name' => 'Cola', 'stock' => 6]);

        $jobs = [];
        for ($i = 0; $i < 10; $i++) {
            $lines = [['itemId' => $pizza->id, 'quantity' => 1], ['itemId' => $cola->id, 'quantity' => 1]];
            $jobs[] = $this->orderJob(User::factory()->create(), $shop->id, $i % 2 ? $lines : array_reverse($lines));
        }
        $results = $this->together($jobs);

        $this->assertSame(6, $this->tally($results, null));
        $this->assertSame(4, $this->tally($results, 'OUT_OF_STOCK'));
        $this->assertSame(0, $this->stock($pizza));
        $this->assertSame(0, $this->stock($cola));
    }

    public function test_one_idempotency_key_sent_six_times_at_once_makes_one_order(): void
    {
        $shop = $this->listing(User::factory()->create());
        $pizza = $this->product($shop, ['stock' => 10]);
        $customer = User::factory()->create();

        $job = $this->orderJob($customer, $shop->id, [['itemId' => $pizza->id, 'quantity' => 2]], 'same-key-0001');
        $results = $this->together(array_fill(0, 6, $job));

        $this->assertSame(6, $this->tally($results, null));
        $this->assertCount(1, array_unique(array_column($results, 'id')));
        $this->assertSame(1, Order::query()->where('customer_user_id', $customer->id)->count());
        $this->assertSame(8, $this->stock($pizza));
    }

    public function test_eight_customers_cannot_book_the_same_slot_twice(): void
    {
        config(['orders.reservations.capacity_per_service' => 1]);
        $salon = $this->listing(User::factory()->create());
        $haircut = $this->service($salon);
        $startsAt = now()->addDays(2)->setTime(10, 0);

        $jobs = [];
        for ($i = 0; $i < 8; $i++) {
            $jobs[] = [
                'action' => 'reservation',
                'userId' => User::factory()->create()->id,
                'businessId' => $salon->id,
                'data' => [
                    'idempotencyKey' => 'booking-'.$i.'-'.bin2hex(random_bytes(6)),
                    'itemId' => $haircut->id,
                    // Overlapping, not identical, start times.
                    'startsAt' => $startsAt->copy()->addMinutes($i * 5)->toIso8601String(),
                ],
            ];
        }
        $results = $this->together($jobs);

        $this->assertSame(1, $this->tally($results, null));
        $this->assertSame(7, $this->tally($results, 'SLOT_FULL'));
        $this->assertSame(1, Reservation::query()
            ->where('catalog_item_id', $haircut->id)
            ->whereIn('status', ReservationStatus::holdingSlot())
            ->count());
    }

    public function test_expiry_racing_itself_and_a_payment_releases_stock_once(): void
    {
        $shop = $this->listing(User::factory()->create());
        $pizza = $this->product($shop, ['stock' => 5]);
        $customer = User::factory()->create();

        $orderId = $this->together([
            $this->orderJob($customer, $shop->id, [['itemId' => $pizza->id, 'quantity' => 3]]),
        ])[0]['id'];
        $this->assertSame(2, $this->stock($pizza));
        Order::query()->whereKey($orderId)->update(['expires_at' => now()->subMinute()]);

        $expire = ['action' => 'expire', 'orderId' => $orderId];
        $pay = ['action' => 'pay', 'orderId' => $orderId, 'amount' => 3750];
        $results = $this->together([$expire, $expire, $pay, $expire, $expire]);

        $order = Order::query()->findOrFail($orderId);
        $expired = count(array_filter($results, fn (array $result) => ($result['expired'] ?? false) === true));

        if ($order->status === OrderStatus::PAID) {
            // The payment got the lock first: nothing expired, the stock stays taken.
            $this->assertSame(0, $expired);
            $this->assertSame(2, $this->stock($pizza));
        } else {
            // An expiry got it first: exactly one, the stock is back once, and the late payment is owed back.
            $this->assertSame(OrderStatus::EXPIRED, $order->status);
            $this->assertSame(1, $expired);
            $this->assertSame(5, $this->stock($pizza));
            $this->assertTrue($order->needsRefund());
        }
        $this->assertSame(1, CommerceTransition::query()
            ->where('subject_type', CommerceTransition::ORDER)
            ->where('subject_id', $orderId)
            ->whereColumn('from_status', '!=', 'to_status')
            ->whereNotNull('from_status')
            ->count());
    }

    public function test_one_customer_sending_eight_orders_at_once_stays_under_the_open_order_cap(): void
    {
        $shop = $this->listing(User::factory()->create());
        $pizza = $this->product($shop, ['stock' => 100]);
        $customer = User::factory()->create();
        // The workers use the config file's cap of 5 (see the class comment).

        $jobs = [];
        for ($i = 0; $i < 8; $i++) {
            $jobs[] = $this->orderJob($customer, $shop->id, [['itemId' => $pizza->id, 'quantity' => 1]]);
        }
        $results = $this->together($jobs);

        $this->assertSame(5, $this->tally($results, null));
        $this->assertSame(3, $this->tally($results, 'TOO_MANY_OPEN_ORDERS'));
        $this->assertSame(5, Order::query()->where('customer_user_id', $customer->id)->count());
        $this->assertSame(95, $this->stock($pizza));
    }

    public function test_one_customer_sending_eight_reservations_at_once_stays_under_the_pending_cap(): void
    {
        $salon = $this->listing(User::factory()->create());
        $customer = User::factory()->create();
        $start = now()->addDays(3)->setTime(8, 0);

        $jobs = [];
        for ($i = 0; $i < 8; $i++) {
            // Eight services, so the slots do not decide it: only the cap does.
            $service = $this->service($salon, ['name' => 'Service '.$i]);
            $jobs[] = [
                'action' => 'reservation',
                'userId' => $customer->id,
                'businessId' => $salon->id,
                'data' => [
                    'idempotencyKey' => 'cap-'.$i.'-'.bin2hex(random_bytes(6)),
                    'itemId' => $service->id,
                    'startsAt' => $start->toIso8601String(),
                ],
            ];
        }
        $results = $this->together($jobs);

        $this->assertSame(5, $this->tally($results, null));
        $this->assertSame(3, $this->tally($results, 'TOO_MANY_OPEN_RESERVATIONS'));
        $this->assertSame(5, Reservation::query()->where('customer_user_id', $customer->id)->count());
    }

    public function test_cancels_new_orders_and_chat_messages_of_one_customer_do_not_deadlock(): void
    {
        $owner = User::factory()->create();
        $shop = $this->listing($owner);
        $pizza = $this->product($shop, ['stock' => 20]);
        $cola = $this->product($shop, ['name' => 'Cola', 'stock' => 20]);
        $customer = User::factory()->create();
        $chat = app(BusinessChatService::class)->start($customer, $shop)['conversation'];
        $both = [['itemId' => $pizza->id, 'quantity' => 1], ['itemId' => $cola->id, 'quantity' => 1]];

        $first = $this->placed($customer, $shop, $both, $chat->id);
        $second = $this->placed($customer, $shop, array_reverse($both), $chat->id);
        $paid = $this->placed($customer, $shop, $both, $chat->id);
        app(CommerceService::class)->markOrderPaid($paid->id, 'pi_'.$paid->id, 2500, 'USD');
        $this->assertSame(17, $this->stock($pizza));

        $results = $this->together([
            ['action' => 'cancel', 'userId' => $customer->id, 'orderId' => $first->id],
            $this->orderJob($customer, $shop->id, $both, conversationId: $chat->id),
            ['action' => 'message', 'userId' => $customer->id, 'conversationId' => $chat->id],
            ['action' => 'cancel', 'userId' => $customer->id, 'orderId' => $second->id],
            $this->orderJob($customer, $shop->id, array_reverse($both), conversationId: $chat->id),
            ['action' => 'message', 'userId' => $customer->id, 'conversationId' => $chat->id],
            ['action' => 'business-move', 'userId' => $owner->id, 'orderId' => $paid->id, 'to' => OrderStatus::RECEIVED],
            $this->orderJob($customer, $shop->id, $both, conversationId: $chat->id),
        ]);

        // together() already failed on any deadlock or SQL error.
        $this->assertSame(8, $this->tally($results, null));
        $open = Order::query()->where('customer_user_id', $customer->id)->where('status', '!=', OrderStatus::CANCELLED)->count();
        $this->assertSame(4, $open);
        $this->assertSame(16, $this->stock($pizza));
        $this->assertSame(16, $this->stock($cola));
    }

    /** A draft as Gocha AI chat leaves it (4-09): no chat, so no card yet. */
    private function draft(User $customer, BusinessListing $shop, array $lines): Order
    {
        return app(CommerceService::class)->placeOrder($customer, $shop, [
            'idempotencyKey' => 'ai:'.bin2hex(random_bytes(8)),
            'fulfilment' => 'pickup',
            'draft' => true,
            'lines' => $lines,
        ])[0];
    }

    public function test_drafts_placed_into_the_business_chat_while_messages_orders_and_cancels_arrive_do_not_deadlock(): void
    {
        $owner = User::factory()->create();
        $shop = $this->listing($owner);
        $pizza = $this->product($shop, ['stock' => 20]);
        $cola = $this->product($shop, ['name' => 'Cola', 'stock' => 20]);
        $customer = User::factory()->create();
        $chat = app(BusinessChatService::class)->start($customer, $shop)['conversation'];
        $both = [['itemId' => $pizza->id, 'quantity' => 1], ['itemId' => $cola->id, 'quantity' => 1]];

        $first = $this->draft($customer, $shop, $both);
        $second = $this->draft($customer, $shop, array_reverse($both));
        $third = $this->draft($customer, $shop, $both);
        $submit = fn (Order $order) => ['action' => 'submit', 'userId' => $customer->id, 'orderId' => $order->id, 'conversationId' => $chat->id];

        $results = $this->together([
            $submit($first),
            ['action' => 'message', 'userId' => $customer->id, 'conversationId' => $chat->id],
            $submit($second),
            $this->orderJob($customer, $shop->id, $both, conversationId: $chat->id),
            // The same draft placed twice at once (a double tap): one wins.
            $submit($first),
            ['action' => 'cancel', 'userId' => $customer->id, 'orderId' => $third->id],
            ['action' => 'message', 'userId' => $owner->id, 'conversationId' => $chat->id],
            $submit($second),
        ]);

        // together() already failed on any deadlock or SQL error.
        $this->assertSame(6, $this->tally($results, null));
        $this->assertSame(2, $this->tally($results, 'ALREADY_IN_STATUS'));
        foreach ([$first, $second] as $order) {
            $order->refresh();
            $this->assertSame(OrderStatus::AWAITING_PAYMENT, $order->status);
            $this->assertSame($chat->id, (int) $order->conversation_id);
            // Exactly one card each, however many times it was placed.
            $this->assertNotNull($order->message_id);
            $this->assertSame(1, Message::query()->where('conversation_id', $chat->id)->where('type', 'order')
                ->where('metadata->commerce->id', $order->id)->count());
        }
        $this->assertSame(OrderStatus::CANCELLED, $third->refresh()->status);
        $this->assertSame(3, Message::query()->where('conversation_id', $chat->id)->where('type', 'order')->count());
        $this->assertSame(17, $this->stock($pizza));
    }

    public function test_a_draft_being_placed_into_its_chat_while_the_owner_deletes_their_account_does_not_deadlock(): void
    {
        $owner = User::factory()->create();
        $shop = $this->listing($owner);
        $pizza = $this->product($shop, ['stock' => 10]);
        $customer = User::factory()->create();
        $chat = app(BusinessChatService::class)->start($customer, $shop)['conversation'];
        $draft = $this->draft($customer, $shop, [['itemId' => $pizza->id, 'quantity' => 1]]);

        // The submit holds the chat (shared), the customer and the business (shared) and
        // waits for its order; the deletion then waits for the chat. Neither may hold
        // what the other needs next.
        [$submit, $delete] = $this->forced(
            fn () => DB::table('orders')->where('id', $draft->id)->lockForUpdate()->first(),
            [
                ['action' => 'submit', 'userId' => $customer->id, 'orderId' => $draft->id, 'conversationId' => $chat->id],
                ['action' => 'delete-account', 'userId' => $owner->id],
            ],
        );

        // The submit committed first; its answer is read after the commit, so it may
        // already show the deletion's cancel.
        $this->assertTrue($submit['ok'], json_encode($submit));
        $this->assertContains($submit['status'], [OrderStatus::AWAITING_PAYMENT, OrderStatus::CANCELLED]);
        $this->assertSame(
            [OrderStatus::AWAITING_PAYMENT, OrderStatus::CANCELLED],
            CommerceTransition::query()->where('subject_type', CommerceTransition::ORDER)->where('subject_id', $draft->id)
                ->whereNotNull('from_status')->orderBy('id')->pluck('to_status')->all(),
        );
        $this->assertTrue($delete['ok'], json_encode($delete));
        $this->assertNull(BusinessListing::query()->find($shop->id));
        // The deletion found the placed order open and cancelled it; its stock came back once.
        $this->assertSame(OrderStatus::CANCELLED, $draft->refresh()->status);
        $this->assertStockReleasedOnce([$draft->id]);
    }

    public function test_a_message_send_holding_the_chat_while_a_draft_is_placed_into_it_does_not_deadlock(): void
    {
        $owner = User::factory()->create();
        $shop = $this->listing($owner);
        $pizza = $this->product($shop, ['stock' => 10]);
        $customer = User::factory()->create();
        $chat = app(BusinessChatService::class)->start($customer, $shop)['conversation'];
        $draft = $this->draft($customer, $shop, [['itemId' => $pizza->id, 'quantity' => 1]]);

        // A send locks the chat, then (its insert) the sender's row. The submit must wait at
        // the chat holding nothing, and a cancel of the same draft queues behind it.
        [$submit, $cancel] = $this->forced(
            fn () => DB::table('conversations')->where('id', $chat->id)->lockForUpdate()->first(),
            [
                ['action' => 'submit', 'userId' => $customer->id, 'orderId' => $draft->id, 'conversationId' => $chat->id],
                ['action' => 'message', 'userId' => $customer->id, 'conversationId' => $chat->id],
            ],
        );

        $this->assertSame(['ok' => true, 'status' => OrderStatus::AWAITING_PAYMENT], $submit);
        $this->assertTrue($cancel['ok'], json_encode($cancel));
        $this->assertSame(1, Message::query()->where('conversation_id', $chat->id)->where('type', 'order')->count());
    }

    public function test_an_owner_deleting_their_account_while_orders_arrive_leaves_nothing_open(): void
    {
        $owner = User::factory()->create();
        $shop = $this->listing($owner);
        $pizza = $this->product($shop, ['stock' => 50]);
        $line = [['itemId' => $pizza->id, 'quantity' => 1]];

        $earlier = User::factory()->create();
        $paid = $this->placed($earlier, $shop, $line);
        app(CommerceService::class)->markOrderPaid($paid->id, 'pi_'.$paid->id, 1250, 'USD');
        $unpaid = $this->placed($earlier, $shop, $line);

        $jobs = [['action' => 'delete-account', 'userId' => $owner->id]];
        for ($i = 0; $i < 6; $i++) {
            $customer = User::factory()->create();
            $chat = app(BusinessChatService::class)->start($customer, $shop)['conversation'];
            $jobs[] = $this->orderJob($customer, $shop->id, $line, conversationId: $chat->id);
            if ($i % 2 === 0) {
                $jobs[] = ['action' => 'message', 'userId' => $customer->id, 'conversationId' => $chat->id];
            }
        }
        $jobs[] = ['action' => 'cancel', 'userId' => $earlier->id, 'orderId' => $unpaid->id];
        $results = $this->together($jobs);

        $this->assertTrue($results[0]['ok'], json_encode($results[0]));
        $this->assertNull(BusinessListing::query()->find($shop->id));
        // An order either got in before the deletion (and was cancelled by it) or was refused.
        foreach ($results as $result) {
            $this->assertTrue($result['ok'] || in_array($result['code'], ['BUSINESS_UNAVAILABLE', 'INVALID_CONVERSATION', 'ITEM_UNAVAILABLE', 'INVALID_TRANSITION', 'ALREADY_IN_STATUS', 'FORBIDDEN'], true), json_encode($result));
        }
        $this->assertSame(0, Order::query()->whereNull('business_listing_id')->whereIn('status', OrderStatus::open())->count());
        $paid->refresh();
        $this->assertSame([OrderStatus::CANCELLED, true], [$paid->status, $paid->needsRefund()]);
        $this->assertSame(CommerceReason::BUSINESS_DELETED, CommerceTransition::query()
            ->where('subject_type', CommerceTransition::ORDER)->where('subject_id', $paid->id)->orderByDesc('id')->value('reason'));
    }

    /**
     * The interleaving behind the CI deadlock of PR #118, forced: a move of
     * an existing order holds its order row when the owner starts deleting
     * their account. Changing an order's status rewrites its
     * (business_listing_id, status) index entry, the index of the business
     * foreign key, so InnoDB takes a shared lock on the business row in the
     * middle of that UPDATE. Taken there, after the order lock, it ran
     * against the deletion (business exclusive, then every order of it).
     *
     * This test holds the catalog item, which the move locks right after the
     * order (stock goes back), until the deletion is waiting too, then lets
     * both go. Both must finish: no deadlock, nothing lost.
     *
     * @param  array<string, mixed>  $job
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} the move's and the deletion's results
     */
    private function moveHeldWhileOwnerDeletes(User $owner, int $pizzaId, array $job): array
    {
        return $this->forced(
            fn () => DB::table('catalog_items')->where('id', $pizzaId)->lockForUpdate()->first(),
            [$job, ['action' => 'delete-account', 'userId' => $owner->id]],
        );
    }

    /**
     * Force an interleaving: run `$hold` (locking reads) in a transaction of
     * this process, start the workers one by one, each only once the ones
     * before it wait for a lock, then let go. Every worker must finish
     * (results), and InnoDB must not have detected a deadlock in the
     * meantime, which every test of this class checks (assertPostConditions).
     *
     * @param  list<array<string, mixed>>  $jobs
     * @return list<array<string, mixed>> the workers' results, in order
     */
    private function forced(Closure $hold, array $jobs): array
    {
        $processes = [];
        DB::beginTransaction();
        try {
            $hold();
            foreach ($jobs as $i => $job) {
                $processes[] = $this->startWorker($job);
                $this->waitForLockWaits($i + 1);
            }
        } finally {
            DB::commit();
        }

        return $this->results($processes);
    }

    /**
     * Deadlocks InnoDB has detected: MariaDB's `Innodb_deadlocks` status
     * (since the server started), or on MySQL, which has no such status, the
     * `lock_deadlocks` metric (since it was enabled; switched on here if it
     * is off). Null where neither can be read.
     */
    private function deadlocks(): ?int
    {
        $row = DB::selectOne("show global status like 'Innodb_deadlocks'");
        if ($row) {
            return (int) $row->Value;
        }

        $metric = fn () => DB::selectOne(
            "select `count` as n, `status` as s from information_schema.INNODB_METRICS where `name` = 'lock_deadlocks'",
        );
        try {
            $found = $metric();
            if ($found && $found->s !== 'enabled') {
                DB::statement("set global innodb_monitor_enable = 'lock_deadlocks'");
                $found = $metric();
            }

            return $found && $found->s === 'enabled' ? (int) $found->n : null;
        } catch (QueryException) {
            // No such table, or no privilege to enable the metric.
            return null;
        }
    }

    public function test_a_customer_cancel_holding_its_order_while_the_owner_deletes_their_account_does_not_deadlock(): void
    {
        $owner = User::factory()->create();
        $shop = $this->listing($owner);
        $pizza = $this->product($shop, ['stock' => 10]);
        $line = [['itemId' => $pizza->id, 'quantity' => 1]];
        $customer = User::factory()->create();
        $unpaid = $this->placed($customer, $shop, $line);
        $paid = $this->placed(User::factory()->create(), $shop, $line);
        app(CommerceService::class)->markOrderPaid($paid->id, 'pi_'.$paid->id, 1250, 'USD');

        [$cancel, $delete] = $this->moveHeldWhileOwnerDeletes($owner, $pizza->id, [
            'action' => 'cancel', 'userId' => $customer->id, 'orderId' => $unpaid->id,
        ]);

        // The cancel got its order first and finished; the deletion then found it closed.
        $this->assertSame(['ok' => true, 'status' => OrderStatus::CANCELLED], $cancel);
        $this->assertTrue($delete['ok'], json_encode($delete));
        $this->assertNull(BusinessListing::query()->find($shop->id));
        $this->assertSame(CommerceReason::CUSTOMER_CANCELLED, CommerceTransition::query()
            ->where('subject_type', CommerceTransition::ORDER)->where('subject_id', $unpaid->id)->orderByDesc('id')->value('reason'));
        $paid->refresh();
        $this->assertSame([OrderStatus::CANCELLED, true], [$paid->status, $paid->needsRefund()]);
        // The catalog went with the business; each order gave its stock back, and moved once.
        $this->assertStockReleasedOnce([$unpaid->id, $paid->id]);
    }

    public function test_the_expiry_job_holding_an_order_while_the_owner_deletes_their_account_does_not_deadlock(): void
    {
        $owner = User::factory()->create();
        $shop = $this->listing($owner);
        $pizza = $this->product($shop, ['stock' => 10]);
        $line = [['itemId' => $pizza->id, 'quantity' => 1]];
        $due = $this->placed(User::factory()->create(), $shop, $line);
        Order::query()->whereKey($due->id)->update(['expires_at' => now()->subMinute()]);
        $paid = $this->placed(User::factory()->create(), $shop, $line);
        app(CommerceService::class)->markOrderPaid($paid->id, 'pi_'.$paid->id, 1250, 'USD');

        [$expire, $delete] = $this->moveHeldWhileOwnerDeletes($owner, $pizza->id, [
            'action' => 'expire', 'orderId' => $due->id,
        ]);

        $this->assertSame(['ok' => true, 'expired' => true], $expire);
        $this->assertTrue($delete['ok'], json_encode($delete));
        $this->assertSame(OrderStatus::EXPIRED, $due->refresh()->status);
        $paid->refresh();
        $this->assertSame([OrderStatus::CANCELLED, true], [$paid->status, $paid->needsRefund()]);
        $this->assertStockReleasedOnce([$due->id, $paid->id]);
    }

    /**
     * A customer deleting their account settles their orders at several
     * businesses, while the owner of one of them deletes theirs. The customer
     * locks every business they buy from, shared, before any of their orders
     * (settleAccountDeletion). Without that, the customer held order 1 at shop
     * A and waited for order 2; the owner held shop A exclusively and waited
     * for order 1; and cancelling order 1 then wanted shop A (lockBusinessOf).
     *
     * The keys fix the order of the customer's scan, which follows the
     * (customer_user_id, idempotency_key) index: order 1 first, then order 2,
     * held here until the owner is waiting too.
     */
    public function test_a_customer_deleting_their_account_while_an_owner_they_buy_from_deletes_theirs_does_not_deadlock(): void
    {
        $ownerA = User::factory()->create();
        $shopA = $this->listing($ownerA);
        $pizza = $this->product($shopA, ['stock' => 10]);
        $shopB = $this->listing(User::factory()->create());
        $bread = $this->product($shopB, ['stock' => 10]);
        $customer = User::factory()->create();
        $first = $this->placed($customer, $shopA, [['itemId' => $pizza->id, 'quantity' => 1]], key: 'aaaa-'.bin2hex(random_bytes(6)));
        $second = $this->placed($customer, $shopB, [['itemId' => $bread->id, 'quantity' => 1]], key: 'zzzz-'.bin2hex(random_bytes(6)));

        [$customerDeletion, $ownerDeletion] = $this->forced(
            fn () => Order::query()->whereKey($second->id)->lockForUpdate()->first(),
            [
                ['action' => 'delete-account', 'userId' => $customer->id],
                ['action' => 'delete-account', 'userId' => $ownerA->id],
            ],
        );

        $this->assertTrue($customerDeletion['ok'], json_encode($customerDeletion));
        $this->assertTrue($ownerDeletion['ok'], json_encode($ownerDeletion));
        $this->assertNull(User::query()->find($customer->id));
        $this->assertNull(BusinessListing::query()->find($shopA->id));
        // The customer got both orders first and cancelled them; the owner found order 1 closed.
        foreach ([$first, $second] as $order) {
            $this->assertSame(OrderStatus::CANCELLED, $order->refresh()->status);
            $this->assertSame(CommerceReason::CUSTOMER_DELETED, CommerceTransition::query()
                ->where('subject_type', CommerceTransition::ORDER)->where('subject_id', $order->id)->orderByDesc('id')->value('reason'));
        }
        $this->assertStockReleasedOnce([$first->id, $second->id]);
        $this->assertSame(10, $this->stock($bread));
    }

    /**
     * The reservation form of the PR #118 deadlock: a customer cancel holding
     * its reservation when the owner starts deleting their account. The
     * cancel's UPDATE of `status` rewrites the (catalog_item_id, status,
     * starts_at) entry, the catalog item foreign key's index, so it waits for
     * the service's catalog row, held here; the (business_listing_id, status)
     * entry comes next and takes the business row. lockReservation takes the
     * business, shared, first, so the deletion waits for the cancel.
     */
    public function test_a_reservation_cancel_holding_its_reservation_while_the_owner_deletes_their_account_does_not_deadlock(): void
    {
        $owner = User::factory()->create();
        $salon = $this->listing($owner);
        $haircut = $this->service($salon);
        $customer = User::factory()->create();
        $booking = app(CommerceService::class)->requestReservation($customer, $salon, [
            'idempotencyKey' => 'booking-'.bin2hex(random_bytes(6)),
            'itemId' => $haircut->id,
            'startsAt' => now()->addDays(2)->setTime(10, 0)->toIso8601String(),
        ])[0];
        $other = app(CommerceService::class)->requestReservation(User::factory()->create(), $salon, [
            'idempotencyKey' => 'booking-'.bin2hex(random_bytes(6)),
            'itemId' => $haircut->id,
            'startsAt' => now()->addDays(3)->setTime(10, 0)->toIso8601String(),
        ])[0];

        [$cancel, $delete] = $this->forced(
            fn () => DB::table('catalog_items')->where('id', $haircut->id)->lockForUpdate()->first(),
            [
                ['action' => 'cancel-reservation', 'userId' => $customer->id, 'reservationId' => $booking->id],
                ['action' => 'delete-account', 'userId' => $owner->id],
            ],
        );

        $this->assertSame(['ok' => true, 'status' => ReservationStatus::CANCELLED], $cancel);
        $this->assertTrue($delete['ok'], json_encode($delete));
        $this->assertNull(BusinessListing::query()->find($salon->id));
        $this->assertSame(CommerceReason::CUSTOMER_CANCELLED, CommerceTransition::query()
            ->where('subject_type', CommerceTransition::RESERVATION)->where('subject_id', $booking->id)->orderByDesc('id')->value('reason'));
        // The other booking was still open: the deletion cancelled it, once.
        $this->assertSame(ReservationStatus::CANCELLED, $other->refresh()->status);
        $this->assertSame(CommerceReason::BUSINESS_DELETED, CommerceTransition::query()
            ->where('subject_type', CommerceTransition::RESERVATION)->where('subject_id', $other->id)->orderByDesc('id')->value('reason'));
        foreach ([$booking->id, $other->id] as $id) {
            $this->assertSame(1, CommerceTransition::query()->where('subject_type', CommerceTransition::RESERVATION)
                ->where('subject_id', $id)->where('to_status', ReservationStatus::CANCELLED)->count());
        }
    }

    /**
     * The owner deletes a catalog item while deleting their account. The soft
     * delete rewrites the item's (business_listing_id, deleted_at, sort_order)
     * entry, the business foreign key's index: a shared lock on the business,
     * after the item. The account deletion holds the business, then locks the
     * item to give an order's stock back. CatalogService::delete locks the
     * business first, like every catalog write.
     *
     * The item is held here, so the item delete is the first in line for it
     * and the account deletion queues behind.
     */
    public function test_an_owner_deleting_an_item_while_deleting_their_account_does_not_deadlock(): void
    {
        $owner = User::factory()->create();
        $shop = $this->listing($owner);
        $pizza = $this->product($shop, ['stock' => 10]);
        $open = $this->placed(User::factory()->create(), $shop, [['itemId' => $pizza->id, 'quantity' => 2]]);

        [$itemDelete, $accountDelete] = $this->forced(
            fn () => DB::table('catalog_items')->where('id', $pizza->id)->lockForUpdate()->first(),
            [
                ['action' => 'delete-item', 'itemId' => $pizza->id],
                ['action' => 'delete-account', 'userId' => $owner->id],
            ],
        );

        $this->assertTrue($itemDelete['ok'], json_encode($itemDelete));
        $this->assertTrue($accountDelete['ok'], json_encode($accountDelete));
        $this->assertNull(BusinessListing::query()->find($shop->id));
        $this->assertNull(CatalogItem::withTrashed()->find($pizza->id));
        $this->assertSame(OrderStatus::CANCELLED, $open->refresh()->status);
        $this->assertStockReleasedOnce([$open->id]);
    }

    /**
     * Two accounts deleted at once, each the owner of a business the other
     * buys from: A owns shop 1 and has an order at shop 2, C owns shop 2 and
     * has an order at shop 1. Each locked its own business exclusively, then
     * the other's shared: a cycle. Both businesses are held here, so both
     * deletions are let go at the same moment. settleAccountDeletion now
     * locks every business it involves in one pass, in ascending id.
     */
    public function test_two_owners_deleting_their_accounts_while_buying_from_each_other_do_not_deadlock(): void
    {
        $a = User::factory()->create();
        $c = User::factory()->create();
        $shop1 = $this->listing($a);
        $shop2 = $this->listing($c);
        $pizza = $this->product($shop1, ['stock' => 10]);
        $bread = $this->product($shop2, ['stock' => 10]);
        $aBuys = $this->placed($a, $shop2, [['itemId' => $bread->id, 'quantity' => 1]]);
        $cBuys = $this->placed($c, $shop1, [['itemId' => $pizza->id, 'quantity' => 1]]);
        app(CommerceService::class)->markOrderPaid($cBuys->id, 'pi_'.$cBuys->id, 1250, 'USD');

        [$deleteA, $deleteC] = $this->forced(
            fn () => DB::table('business_listings')->whereIn('id', [$shop1->id, $shop2->id])->orderBy('id')->lockForUpdate()->get(),
            [
                ['action' => 'delete-account', 'userId' => $a->id],
                ['action' => 'delete-account', 'userId' => $c->id],
            ],
        );

        $this->assertTrue($deleteA['ok'], json_encode($deleteA));
        $this->assertTrue($deleteC['ok'], json_encode($deleteC));
        $this->assertSame(0, BusinessListing::query()->whereIn('id', [$shop1->id, $shop2->id])->count());
        // A's unpaid order went with whichever deletion came first; C's paid one was refunded by A's.
        $this->assertSame(OrderStatus::CANCELLED, $aBuys->refresh()->status);
        $cBuys->refresh();
        $this->assertSame([OrderStatus::CANCELLED, true], [$cBuys->status, $cBuys->needsRefund()]);
        $this->assertStockReleasedOnce([$aBuys->id, $cBuys->id]);
    }

    /**
     * A ledger row written after the payment committed (PaidStep and the
     * refund and dispute handlers write it outside any transaction) while the
     * owner deletes their account, both ways round. The row references the
     * order and the business, so its INSERT takes a shared lock on each.
     *
     * Ledger first (the order held here, so the insert queues for it before
     * the deletion does): no deadlock. LedgerService takes the business
     * first, as the INSERT itself does on this schema (the business foreign
     * key's index comes first), and both before the order, as section 5 of
     * the lock order says; a deletion holds the business and then the order.
     *
     * Deletion first (the business held here): the payment's order still
     * named the business when the ledger write began. Copied from that stale
     * order, the business id failed its foreign key once the deletion
     * committed (1452), and the event waited for Stripe's redelivery or the
     * replay. The link is now read under the business lock: NULL, as the
     * deletion left it.
     */
    public function test_a_ledger_row_written_while_the_owner_deletes_their_account_does_not_deadlock_or_fail(): void
    {
        foreach (['ledger first', 'deletion first'] as $case) {
            $owner = User::factory()->create();
            $shop = $this->listing($owner);
            $pizza = $this->product($shop, ['stock' => 10]);
            $paid = $this->placed(User::factory()->create(), $shop, [['itemId' => $pizza->id, 'quantity' => 1]]);
            app(CommerceService::class)->markOrderPaid($paid->id, 'pi_'.$paid->id, 1250, 'USD');
            $bt = [
                'id' => 'txn_'.bin2hex(random_bytes(6)), 'type' => 'charge', 'amount' => 1250, 'net' => 1180, 'fee' => 70,
                'fee_details' => [['type' => 'stripe_fee', 'amount' => 70]], 'currency' => 'usd', 'source' => 'ch_x', 'created' => time(),
            ];
            $write = ['action' => 'ledger', 'orderId' => $paid->id, 'bt' => $bt, 'account' => 'acct_conc'];
            $delete = ['action' => 'delete-account', 'userId' => $owner->id];

            if ($case === 'ledger first') {
                [$ledger, $deleted] = $this->forced(
                    fn () => Order::query()->whereKey($paid->id)->lockForUpdate()->first(),
                    [$write, $delete],
                );
            } else {
                [$deleted, $ledger] = $this->forced(
                    fn () => DB::table('business_listings')->where('id', $shop->id)->lockForUpdate()->first(),
                    [$delete, $write],
                );
            }

            $this->assertSame(['ok' => true, 'created' => true], $ledger, $case);
            $this->assertTrue($deleted['ok'], $case.': '.json_encode($deleted));
            $this->assertNull(BusinessListing::query()->find($shop->id), $case);
            // Ledger first: written with the business, cleared by the deletion. Deletion first: written without it.
            $entry = PaymentLedgerEntry::query()->where('stripe_balance_transaction_id', $bt['id'])->firstOrFail();
            $this->assertSame([(int) $paid->id, null, 1250], [(int) $entry->order_id, $entry->business_listing_id, (int) $entry->gross_minor], $case);
            $paid->refresh();
            $this->assertSame([OrderStatus::CANCELLED, true], [$paid->status, $paid->needsRefund()], $case);
        }
    }

    /**
     * A customer deleting their account gives back the stock of two unpaid
     * orders at a shop they do not own, while another customer places a
     * first order there with both items. The deletion holds that business
     * shared, so the new order does not queue behind it. Two cycles, both
     * leaving the new order (one attempt) as the likely victim, a 500:
     *
     * - Items. Order 1 (the lower id, settled first) has the higher item,
     *   order 2 the lower one; the new order locks the lower item, then the
     *   higher. Settled order by order, the deletion held the higher item
     *   and waited for the lower one, held by the new order, which waited
     *   for the higher. settleDeletion now locks every item it needs in one
     *   ascending pass before cancelling anything.
     * - The customer index. The deletion found its customer's orders with a
     *   locking scan of (customer_user_id, idempotency_key), which also
     *   locked the gap after them. The buyer, the next user, has no order
     *   yet, so its first one falls in that gap: its INSERT waited for the
     *   deletion, which waited for the item the buyer held. The customer's
     *   own rows are now locked by primary key.
     *
     * The lower item is held here: the new order queues for it first, then
     * the deletion (which, before the fix, already held the higher item).
     */
    public function test_a_customer_deleting_their_account_while_another_customer_orders_the_same_items_does_not_deadlock(): void
    {
        $shop = $this->listing(User::factory()->create());
        $low = $this->product($shop, ['name' => 'Bread', 'stock' => 10]);
        $high = $this->product($shop, ['name' => 'Pizza', 'stock' => 10]);
        $this->assertLessThan($high->id, $low->id);
        $leaving = User::factory()->create();
        $buyer = User::factory()->create();
        $first = $this->placed($leaving, $shop, [['itemId' => $high->id, 'quantity' => 1]]);
        $second = $this->placed($leaving, $shop, [['itemId' => $low->id, 'quantity' => 1]]);

        [$order, $delete] = $this->forced(
            fn () => DB::table('catalog_items')->where('id', $low->id)->lockForUpdate()->first(),
            [
                $this->orderJob($buyer, $shop->id, [['itemId' => $low->id, 'quantity' => 1], ['itemId' => $high->id, 'quantity' => 1]]),
                ['action' => 'delete-account', 'userId' => $leaving->id],
            ],
        );

        $this->assertTrue($order['ok'], json_encode($order));
        $this->assertTrue($delete['ok'], json_encode($delete));
        $this->assertNull(User::query()->find($leaving->id));
        foreach ([$first, $second] as $cancelled) {
            $this->assertSame(OrderStatus::CANCELLED, $cancelled->refresh()->status);
        }
        $this->assertStockReleasedOnce([$first->id, $second->id]);
        // The leaver's units are back; the buyer's order took one of each.
        $this->assertSame([9, 9], [$this->stock($low), $this->stock($high)]);
    }

    /**
     * @param  list<int>  $orderIds
     */
    private function assertStockReleasedOnce(array $orderIds): void
    {
        foreach ($orderIds as $id) {
            $this->assertNotNull(Order::query()->findOrFail($id)->stock_released_at, 'order '.$id);
            $this->assertSame(1, CommerceTransition::query()->where('subject_type', CommerceTransition::ORDER)->where('subject_id', $id)
                ->whereIn('to_status', [OrderStatus::CANCELLED, OrderStatus::EXPIRED])->count(), 'order '.$id);
        }
    }

    public function test_a_customer_deleting_their_account_while_ordering_leaves_nothing_unpaid(): void
    {
        $shop = $this->listing(User::factory()->create());
        $pizza = $this->product($shop, ['stock' => 50]);
        $line = [['itemId' => $pizza->id, 'quantity' => 1]];
        $customer = User::factory()->create();
        $chat = app(BusinessChatService::class)->start($customer, $shop)['conversation'];
        $existing = $this->placed($customer, $shop, $line, $chat->id);

        $results = $this->together([
            $this->orderJob($customer, $shop->id, $line, conversationId: $chat->id),
            ['action' => 'message', 'userId' => $customer->id, 'conversationId' => $chat->id],
            ['action' => 'delete-account', 'userId' => $customer->id],
            $this->orderJob($customer, $shop->id, $line),
            ['action' => 'cancel', 'userId' => $customer->id, 'orderId' => $existing->id],
            $this->orderJob($customer, $shop->id, $line, conversationId: $chat->id),
        ]);

        $this->assertTrue($results[2]['ok'], json_encode($results[2]));
        $this->assertNull(User::query()->find($customer->id));
        $this->assertSame(0, Order::query()->whereNull('customer_user_id')->whereIn('status', OrderStatus::unpaid())->count());
        // Every unit taken by an order that is now cancelled is back.
        $this->assertSame(50, $this->stock($pizza));
    }

    /**
     * Account deletion caps each lock wait at 10 s (3 attempts stay under
     * nginx's 60 s), then puts this connection's own value back, also when
     * the deletion fails.
     */
    public function test_account_deletion_shortens_lock_waits_and_restores_the_setting(): void
    {
        $timeout = fn () => (int) DB::selectOne('select @@session.innodb_lock_wait_timeout as s')->s;
        $during = [];
        $failNext = false;
        DB::listen(function ($query) use (&$during, &$failNext, $timeout) {
            if (str_starts_with($query->sql, 'delete from `users`')) {
                $during[] = $timeout();
                if ($failNext) {
                    throw new RuntimeException('deletion failed');
                }
            }
        });
        DB::statement('set session innodb_lock_wait_timeout = 37');

        $kept = User::factory()->create();
        $failNext = true;
        try {
            app(AccountDeletionService::class)->delete($kept);
            $this->fail('The deletion did not fail.');
        } catch (RuntimeException $e) {
            $this->assertSame('deletion failed', $e->getMessage());
        }
        $this->assertSame(37, $timeout());
        $this->assertNotNull(User::query()->find($kept->id));

        $failNext = false;
        app(AccountDeletionService::class)->delete($kept);
        $this->assertSame(37, $timeout());
        $this->assertNull(User::query()->find($kept->id));
        $this->assertSame([10, 10], $during);

        DB::statement('set session innodb_lock_wait_timeout = default');
    }

    public function test_idempotency_keys_differing_only_in_case_are_distinct(): void
    {
        $shop = $this->listing(User::factory()->create());
        $pizza = $this->product($shop);
        $haircut = $this->service($shop);
        $customer = User::factory()->create();
        $commerce = app(CommerceService::class);
        $order = fn (string $key, int $quantity) => $commerce->placeOrder($customer, $shop, [
            'idempotencyKey' => $key, 'fulfilment' => 'pickup', 'lines' => [['itemId' => $pizza->id, 'quantity' => $quantity]],
        ]);

        [$upper, $created] = $order('Case-Key-0001', 1);
        $this->assertTrue($created);
        [$lower, $created] = $order('case-key-0001', 2);
        $this->assertTrue($created);
        $this->assertNotSame($upper->id, $lower->id);
        $this->assertSame($upper->id, $order('Case-Key-0001', 1)[0]->id);

        $booking = fn (string $key, string $time) => $commerce->requestReservation($customer, $shop, [
            'idempotencyKey' => $key, 'itemId' => $haircut->id, 'startsAt' => now()->addDays(4)->setTimeFromTimeString($time),
        ]);
        $this->assertNotSame($booking('Booking-Key-01', '10:00')[0]->id, $booking('booking-key-01', '12:00')[0]->id);

        $collation = DB::selectOne(
            "select collation_name as c from information_schema.columns where table_schema = database() and table_name = 'orders' and column_name = 'idempotency_key'",
        );
        $this->assertSame('ascii_bin', $collation->c);
    }

    // ---- Refunds (3-14, docs/design/payments-stripe.md section 4) --------

    /** A card-paid order put straight into a status, as the payment webhook would have left it. */
    private function cardPaid(BusinessListing $shop, User $customer, string $status, bool $refundRequested = false): Order
    {
        return Order::query()->create([
            'kind' => 'order',
            'business_listing_id' => $shop->id,
            'business_name' => $shop->name,
            'customer_user_id' => $customer->id,
            'status' => $status,
            'fulfilment_type' => 'pickup',
            'currency' => 'USD',
            'total_minor' => 1250,
            'payment_intent_id' => 'pi_conc_'.bin2hex(random_bytes(6)),
            'stripe_account_id' => 'acct_conc',
            'paid_at' => now(),
            'cancelled_at' => $status === OrderStatus::CANCELLED ? now() : null,
            'refund_requested_at' => $refundRequested ? now() : null,
        ]);
    }

    public function test_six_partial_refunds_at_once_cannot_exceed_the_payment(): void
    {
        $owner = User::factory()->create();
        $shop = $this->listing($owner);
        $order = $this->cardPaid($shop, User::factory()->create(), OrderStatus::PAID);

        // 12.50 paid; six refunds of 5.00 arrive together. At most two fit. A
        // tap that arrives while an identical refund is still on its way to
        // Stripe is that refund again (same row, same key), not a new one.
        $results = $this->together(array_fill(0, 6, [
            'action' => 'refund', 'userId' => $owner->id, 'orderId' => $order->id, 'amount' => 500,
        ]));

        $this->assertSame(6, $this->tally($results, null) + $this->tally($results, 'REFUND_EXCEEDS_PAYMENT'));

        $rows = \App\Models\OrderRefund::query()->where('order_id', $order->id)->orderBy('seq')->get();
        $this->assertContains($rows->count(), [1, 2]);
        $this->assertSame(range(1, $rows->count()), $rows->pluck('seq')->all());
        $this->assertSame(500 * $rows->count(), (int) $rows->sum('amount_minor'));
        $this->assertSame($rows->count(), $rows->pluck('stripe_refund_id')->filter()->unique()->count());
        // Partly refunded: the order carries on.
        $this->assertSame(OrderStatus::PAID, $order->fresh()->status);
    }

    public function test_the_refund_job_and_the_owner_refunding_in_full_at_once_refund_once(): void
    {
        $owner = User::factory()->create();
        $shop = $this->listing($owner);
        $order = $this->cardPaid($shop, User::factory()->create(), OrderStatus::CANCELLED, refundRequested: true);

        // The queued job, its retry and the sweep, while the owner taps "refund" four times.
        $jobs = [];
        for ($i = 0; $i < 4; $i++) {
            $jobs[] = ['action' => 'refund-job', 'orderId' => $order->id];
            $jobs[] = ['action' => 'refund', 'userId' => $owner->id, 'orderId' => $order->id];
        }
        $results = $this->together($jobs);

        // Every worker got a clean answer; whoever lost was told nothing is left.
        $this->assertSame(8, $this->tally($results, null) + $this->tally($results, 'REFUND_EXCEEDS_PAYMENT'));

        $rows = \App\Models\OrderRefund::query()->where('order_id', $order->id)->get();
        $this->assertCount(1, $rows, 'One refund row, so one Stripe refund');
        $this->assertSame([1, 1250, 'succeeded'], [$rows[0]->seq, $rows[0]->amount_minor, $rows[0]->status]);
        $this->assertSame(OrderStatus::REFUNDED, $order->fresh()->status);
        $this->assertSame(1, CommerceTransition::query()
            ->where('subject_type', 'order')->where('subject_id', $order->id)
            ->where('to_status', OrderStatus::REFUNDED)->count());
    }

    public function test_two_dashboard_partial_refunds_settling_at_once_return_the_right_total_fee(): void
    {
        $this->withFakeStripeFee(function (Order $order, \Closure $refund) {
            // The business refunds 12.50 in two halves in its Stripe Dashboard;
            // both refund webhooks settle at the same moment. Neither returned
            // Gocha's fee, so the true-up must return all 0.13, once.
            $this->together([
                ['action' => 'sync-refund', 'orderId' => $order->id, 'refund' => $refund('re_dash_a')],
                ['action' => 'sync-refund', 'orderId' => $order->id, 'refund' => $refund('re_dash_b')],
            ]);

            $this->assertFeeReturnedOnce($order);
        });
    }

    public function test_two_settles_of_the_same_dashboard_refunds_at_once_return_the_fee_once(): void
    {
        $this->withFakeStripeFee(function (Order $order, \Closure $refund) {
            // Both halves are already stored (charge.refunded and
            // refund.updated for the same refunds, say), and two settle steps
            // run at once. Both see the full refund; the second takes the
            // order lock while the first is returning the fee, and must read
            // what the first returned: nothing more is sent, nothing refused.
            $refunds = app(\App\Services\Payments\RefundService::class);
            $refunds->syncFromStripe($order, $refund('re_dash_c'));
            $refunds->syncFromStripe($order, $refund('re_dash_d'));

            $this->together([
                ['action' => 'settle', 'orderId' => $order->id],
                ['action' => 'settle', 'orderId' => $order->id],
            ]);

            $this->assertFeeReturnedOnce($order);
            $this->assertSame(1, DB::table('fake_stripe_fee_refunds')->where('fee_id', $order->application_fee_id)->count());
        });
    }

    /**
     * A card-paid order of 12.50 whose 0.13 fee is refundable, and Gocha's
     * application fee at the fake Stripe the workers share (two scratch
     * tables). The callback gets the order and a maker of succeeded
     * dashboard refunds of 6.25.
     *
     * @param  \Closure(Order, \Closure(string): array<string, mixed>): void  $test
     */
    private function withFakeStripeFee(\Closure $test): void
    {
        Schema::create('fake_stripe_fees', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->integer('amount');
            $table->integer('amount_refunded');
        });
        Schema::create('fake_stripe_fee_refunds', function (Blueprint $table) {
            $table->id();
            $table->string('fee_id');
            $table->integer('amount');
            $table->string('idempotency_key')->unique();
        });

        try {
            $owner = User::factory()->create();
            $shop = $this->listing($owner);
            $order = $this->cardPaid($shop, User::factory()->create(), OrderStatus::PAID);
            $order->forceFill(['fee_bps' => 100, 'fee_minor' => 13, 'fee_refundable' => true, 'application_fee_id' => 'fee_conc'])->save();
            DB::table('fake_stripe_fees')->insert(['id' => 'fee_conc', 'amount' => 13, 'amount_refunded' => 0]);

            $test($order, fn (string $id) => [
                'id' => $id, 'status' => 'succeeded', 'amount' => 625, 'currency' => 'usd',
                'payment_intent' => $order->payment_intent_id, 'charge' => null, 'metadata' => [],
                'failure_reason' => null, 'created' => time(), 'balance_transaction' => null,
            ]);
        } finally {
            Schema::dropIfExists('fake_stripe_fee_refunds');
            Schema::dropIfExists('fake_stripe_fees');
        }
    }

    /** All 0.13 back at Stripe, in fee refunds that add up to it, none refused, the order refunded. */
    private function assertFeeReturnedOnce(Order $order): void
    {
        $this->assertSame(13, (int) DB::table('fake_stripe_fees')->where('id', 'fee_conc')->value('amount_refunded'));
        $this->assertSame(13, (int) DB::table('fake_stripe_fee_refunds')->where('fee_id', 'fee_conc')->sum('amount'));
        $this->assertSame(0, \App\Models\PaymentReconciliationIssue::query()
            ->where('type', 'fee_true_up_refused')->where('order_id', $order->id)->count());
        $this->assertSame(OrderStatus::REFUNDED, $order->fresh()->status);
    }
}
