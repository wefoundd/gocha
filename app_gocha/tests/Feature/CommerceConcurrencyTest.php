<?php

namespace Tests\Feature;

use App\Models\CommerceTransition;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Reservation;
use App\Models\User;
use App\Support\OrderStatus;
use App\Support\ReservationStatus;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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
 * The database is wiped (migrate:fresh). CI runs it on MariaDB.
 */
class CommerceConcurrencyTest extends TestCase
{
    use CommerceFixtures;

    private static bool $migrated = false;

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
        $env = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => config('database.default'),
            'DB_DATABASE' => DB::connection()->getDatabaseName(),
            'CACHE_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
        ];

        $processes = [];
        foreach ($jobs as $job) {
            $process = new Process(
                [PHP_BINARY, base_path('tests/Support/commerce_worker.php'), (string) $startAt, json_encode($job)],
                base_path(),
                $env,
            );
            $process->setTimeout(60);
            $process->start();
            $processes[] = $process;
        }

        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            $result = json_decode($process->getOutput(), true);
            $this->assertIsArray($result, 'Worker failed: '.$process->getOutput().$process->getErrorOutput());
            $results[] = $result;
        }

        // Nothing but a clean answer: no deadlock, no SQL error.
        foreach ($results as $result) {
            $this->assertNotSame('ERROR', $result['code'] ?? null, $result['error'] ?? '');
        }

        return $results;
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

    private function orderJob(User $customer, int $businessId, array $lines, ?string $key = null): array
    {
        return [
            'action' => 'order',
            'userId' => $customer->id,
            'businessId' => $businessId,
            'data' => [
                'idempotencyKey' => $key ?? 'key-'.$customer->id.'-'.bin2hex(random_bytes(6)),
                'fulfilment' => 'pickup',
                'lines' => $lines,
            ],
        ];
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
}
