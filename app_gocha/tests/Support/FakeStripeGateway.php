<?php

namespace Tests\Support;

use App\Services\Payments\StripeGateway;
use App\Services\Payments\StripeGatewayException;

/**
 * Stripe, in memory, for the payment tests (3-14). It keeps accounts,
 * intents, charges, refunds, disputes, payouts, balance transactions and
 * application fees the way Stripe would, honours idempotency keys, and records
 * every call so a test can assert what was sent. No network.
 *
 * Methods without a StripeGateway signature are the test's hands: what the
 * customer, the business in its Stripe Dashboard, or Stripe itself would do.
 */
class FakeStripeGateway implements StripeGateway
{
    /** @var list<array{method: string, account: ?string, params: array<string, mixed>, key: ?string}> */
    public array $calls = [];

    /** @var array<string, array<string, mixed>> */
    public array $accounts = [];

    /** @var array<string, array<string, mixed>> */
    public array $intents = [];

    /** @var array<string, array<string, mixed>> */
    public array $charges = [];

    /** @var array<string, array<string, mixed>> */
    public array $refunds = [];

    /** @var array<string, array<string, mixed>> */
    public array $disputes = [];

    /** @var array<string, array<string, mixed>> */
    public array $payouts = [];

    /** @var array<string, array<string, mixed>> */
    public array $fees = [];

    /** @var array<string, array<string, mixed>> balance transactions by id, each with `account` */
    public array $transactions = [];

    /** @var list<array{fee: string, amount: int, key: string}> */
    public array $feeRefunds = [];

    /** The status Stripe gives the next refunds it creates. */
    public string $refundStatus = 'succeeded';

    /** @var array<string, list<StripeGatewayException>> */
    private array $failures = [];

    /** @var array<string, list<\Closure>> */
    private array $hooks = [];

    /** @var array<string, mixed> */
    private array $idempotent = [];

    private int $next = 0;

    private string $suffix;

    public function __construct()
    {
        // Unique across processes (the concurrency workers each have their own fake).
        $this->suffix = bin2hex(random_bytes(4));
    }

    // ---- The test's hands -------------------------------------------------

    /** The next call of `$method` fails with this. */
    public function failNext(string $method, StripeGatewayException $e): void
    {
        $this->failures[$method][] = $e;
    }

    /** Run `$hook` when `$method` is next called, before it answers (something else happens meanwhile). */
    public function beforeNext(string $method, \Closure $hook): void
    {
        $this->hooks[$method][] = $hook;
    }

    /**
     * @return list<array{method: string, account: ?string, params: array<string, mixed>, key: ?string}>
     */
    public function callsTo(string $method): array
    {
        return array_values(array_filter($this->calls, fn (array $call) => $call['method'] === $method));
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function setAccount(string $account, array $state): void
    {
        $this->accounts[$account] = array_replace_recursive($this->accounts[$account] ?? $this->blankAccount($account), $state);
    }

    /** The business finished Stripe's onboarding and may charge. */
    public function activate(string $account): void
    {
        $this->setAccount($account, [
            'charges_enabled' => true,
            'payouts_enabled' => true,
            'details_submitted' => true,
            'requirements' => ['disabled_reason' => null],
        ]);
        $this->accounts[$account]['requirements']['currently_due'] = [];
        $this->accounts[$account]['requirements']['past_due'] = [];
    }

    /** The customer paid: the intent succeeds, with its charge, fee and balance transaction. */
    public function succeed(string $intentId, ?int $amountReceived = null, int $stripeFee = 66): string
    {
        $intent = &$this->intents[$intentId];
        $amount = $amountReceived ?? $intent['amount'];
        $chargeId = $this->id('ch');
        $appFee = (int) ($intent['application_fee_amount'] ?? 0);

        $feeId = null;
        if ($appFee > 0) {
            $feeId = $this->id('fee');
            $this->fees[$feeId] = [
                'id' => $feeId, 'amount' => $appFee, 'amount_refunded' => 0, 'currency' => $intent['currency'],
                'charge' => $chargeId, 'account' => $intent['account'], 'created' => now()->getTimestamp(),
            ];
        }

        $bt = $this->transaction($intent['account'], 'charge', $amount, $stripeFee + $appFee, $chargeId, array_values(array_filter([
            ['type' => 'stripe_fee', 'amount' => $stripeFee],
            $appFee > 0 ? ['type' => 'application_fee', 'amount' => $appFee] : null,
        ])), $intent['currency'], $intent['metadata'], $intentId);

        $this->charges[$chargeId] = [
            'id' => $chargeId, 'account' => $intent['account'], 'amount' => $amount, 'amount_refunded' => 0,
            'currency' => $intent['currency'], 'payment_intent' => $intentId, 'application_fee' => $feeId,
            'metadata' => $intent['metadata'], 'balance_transaction' => $bt,
        ];
        $intent['status'] = 'succeeded';
        $intent['amount_received'] = $amount;
        $intent['charge_id'] = $chargeId;

        return $chargeId;
    }

    /** The business refunds in its Stripe Dashboard: no Gocha metadata, the fee is not returned. */
    public function dashboardRefund(string $intentId, int $amount, string $status = 'succeeded'): string
    {
        return $this->makeRefund($this->intents[$intentId]['account'], [
            'payment_intent' => $intentId, 'amount' => $amount, 'metadata' => [],
        ], $status)['id'];
    }

    public function setRefundStatus(string $refundId, string $status, ?string $failureReason = null): void
    {
        // A refund that fails gives its amount back to the charge.
        if (in_array($status, ['failed', 'canceled'], true) && ! in_array($this->refunds[$refundId]['status'], ['failed', 'canceled'], true)) {
            $this->charges[$this->refunds[$refundId]['charge']]['amount_refunded'] -= $this->refunds[$refundId]['amount'];
        }
        $this->refunds[$refundId]['status'] = $status;
        $this->refunds[$refundId]['failure_reason'] = $failureReason;
    }

    public function dispute(string $intentId, string $status = 'needs_response', ?int $amount = null): string
    {
        $intent = $this->intents[$intentId];
        $id = $this->id('dp');
        $amount ??= $intent['amount'];
        $this->disputes[$id] = [
            'id' => $id, 'account' => $intent['account'], 'status' => $status, 'amount' => $amount,
            'currency' => $intent['currency'], 'charge' => $intent['charge_id'], 'payment_intent' => $intentId,
            'reason' => 'fraudulent', 'evidence_due_by' => now()->addDays(7)->getTimestamp(),
            'created' => now()->getTimestamp(),
            'balance_transactions' => [
                $this->transaction($intent['account'], 'adjustment', -$amount, 1500, $id, [['type' => 'stripe_fee', 'amount' => 1500]], $intent['currency'], [], $intentId),
            ],
        ];

        return $id;
    }

    public function payout(string $account, int $amount, string $status = 'paid', ?string $failureCode = null): string
    {
        $id = $this->id('po');
        $this->payouts[$id] = [
            'id' => $id, 'account' => $account, 'status' => $status, 'amount' => $amount, 'currency' => 'USD',
            'arrival_date' => now()->addDay()->getTimestamp(), 'failure_code' => $failureCode, 'created' => now()->getTimestamp(),
        ];

        return $id;
    }

    // ---- StripeGateway ----------------------------------------------------

    public function createAccount(array $profile, string $idempotencyKey): string
    {
        return $this->once(__FUNCTION__, null, $profile, $idempotencyKey, function () use ($profile) {
            $id = $this->id('acct');
            $this->accounts[$id] = array_replace($this->blankAccount($id), [
                'country' => $profile['country'],
                'default_currency' => $profile['currency'],
            ]);

            return $id;
        });
    }

    public function createAccountLink(string $account, string $refreshUrl, string $returnUrl): array
    {
        $this->record(__FUNCTION__, $account, ['refresh_url' => $refreshUrl, 'return_url' => $returnUrl], null);

        return ['url' => 'https://connect.stripe.test/setup/'.$this->id('link'), 'expires_at' => now()->addMinutes(5)->getTimestamp()];
    }

    public function retrieveAccount(string $account): array
    {
        $this->record(__FUNCTION__, $account, [], null);

        return $this->accounts[$account] ?? throw new StripeGatewayException('account_invalid', 403);
    }

    public function registerPaymentMethodDomain(string $account, string $domain): void
    {
        $this->record(__FUNCTION__, $account, ['domain' => $domain], null);
    }

    public function retrieveBalance(string $account): array
    {
        $this->record(__FUNCTION__, $account, [], null);

        return ['available' => [['amount' => 1000, 'currency' => 'USD']], 'pending' => [['amount' => 250, 'currency' => 'USD']]];
    }

    public function createPaymentIntent(string $account, array $params, string $idempotencyKey): array
    {
        return $this->once(__FUNCTION__, $account, $params, $idempotencyKey, function () use ($account, $params) {
            if (! ($this->accounts[$account]['charges_enabled'] ?? false)) {
                throw new StripeGatewayException('account_invalid', 400);
            }
            $id = $this->id('pi');
            $this->intents[$id] = [
                'id' => $id, 'account' => $account, 'status' => 'requires_payment_method',
                'amount' => $params['amount'], 'amount_received' => 0, 'currency' => strtoupper($params['currency']),
                'client_secret' => $id.'_secret_'.bin2hex(random_bytes(6)),
                'application_fee_amount' => $params['application_fee_amount'] ?? null,
                'metadata' => $params['metadata'], 'created' => now()->getTimestamp(),
                'last_payment_error_code' => null, 'charge_id' => null,
            ];

            return $this->intent($id);
        });
    }

    public function retrievePaymentIntent(string $account, string $intentId): array
    {
        $this->record(__FUNCTION__, $account, ['id' => $intentId], null);
        $this->own($this->intents[$intentId] ?? null, $account);

        return $this->intent($intentId);
    }

    public function cancelPaymentIntent(string $account, string $intentId): array
    {
        $this->record(__FUNCTION__, $account, ['id' => $intentId], null);
        $this->own($this->intents[$intentId] ?? null, $account);
        if (in_array($this->intents[$intentId]['status'], ['succeeded', 'processing'], true)) {
            throw new StripeGatewayException('payment_intent_unexpected_state', 400);
        }
        $this->intents[$intentId]['status'] = 'canceled';

        return $this->intent($intentId);
    }

    public function createRefund(string $account, array $params, string $idempotencyKey): array
    {
        return $this->once(__FUNCTION__, $account, $params, $idempotencyKey, fn () => $this->makeRefund($account, $params, $this->refundStatus));
    }

    public function retrieveRefund(string $account, string $refundId): array
    {
        $this->record(__FUNCTION__, $account, ['id' => $refundId], null);
        $this->own($this->refunds[$refundId] ?? null, $account);

        return $this->refunds[$refundId];
    }

    public function listRefunds(string $account, string $intentId): array
    {
        $this->record(__FUNCTION__, $account, ['payment_intent' => $intentId], null);

        return array_values(array_filter(
            $this->refunds,
            fn (array $refund) => $refund['account'] === $account && $refund['payment_intent'] === $intentId,
        ));
    }

    public function retrieveCharge(string $account, string $chargeId): array
    {
        $this->record(__FUNCTION__, $account, ['id' => $chargeId], null);
        $this->own($this->charges[$chargeId] ?? null, $account);

        return $this->charges[$chargeId];
    }

    public function retrieveDispute(string $account, string $disputeId): array
    {
        $this->record(__FUNCTION__, $account, ['id' => $disputeId], null);
        $this->own($this->disputes[$disputeId] ?? null, $account);

        return $this->disputes[$disputeId];
    }

    public function retrievePayout(string $account, string $payoutId): array
    {
        $this->record(__FUNCTION__, $account, ['id' => $payoutId], null);
        $this->own($this->payouts[$payoutId] ?? null, $account);

        return $this->payouts[$payoutId];
    }

    public function listBalanceTransactions(string $account, int $from, int $to): iterable
    {
        $this->record(__FUNCTION__, $account, ['from' => $from, 'to' => $to], null);

        return array_values(array_filter(
            $this->transactions,
            fn (array $bt) => $bt['account'] === $account && $bt['created'] >= $from && $bt['created'] < $to,
        ));
    }

    public function retrieveApplicationFee(string $feeId): array
    {
        $this->record(__FUNCTION__, null, ['id' => $feeId], null);

        return $this->fees[$feeId] ?? throw new StripeGatewayException('resource_missing', 404);
    }

    public function listApplicationFees(int $from, int $to): iterable
    {
        $this->record(__FUNCTION__, null, ['from' => $from, 'to' => $to], null);

        return array_values(array_filter(
            $this->fees,
            fn (array $fee) => $fee['created'] >= $from && $fee['created'] < $to,
        ));
    }

    public function refundApplicationFee(string $feeId, int $amount, string $idempotencyKey): array
    {
        return $this->once(__FUNCTION__, null, ['fee' => $feeId, 'amount' => $amount], $idempotencyKey, function () use ($feeId, $amount, $idempotencyKey) {
            $fee = &$this->fees[$feeId];
            if ($amount > $fee['amount'] - $fee['amount_refunded']) {
                throw new StripeGatewayException('amount_too_large', 400);
            }
            $fee['amount_refunded'] += $amount;
            $this->feeRefunds[] = ['fee' => $feeId, 'amount' => $amount, 'key' => $idempotencyKey];

            return ['id' => $this->id('fr'), 'amount' => $amount];
        });
    }

    // ---- Inside -----------------------------------------------------------

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function makeRefund(string $account, array $params, string $status): array
    {
        $intent = $this->intents[$params['payment_intent']] ?? null;
        $this->own($intent, $account);
        if ($intent['status'] !== 'succeeded') {
            throw new StripeGatewayException('charge_not_found', 400);
        }

        $charge = &$this->charges[$intent['charge_id']];
        $amount = (int) $params['amount'];
        if ($amount > $charge['amount'] - $charge['amount_refunded']) {
            throw new StripeGatewayException('charge_already_refunded', 400);
        }
        $charge['amount_refunded'] += $amount;

        // What Stripe does with refund_application_fee: all of what is left
        // on a full refund, the proportional part on a partial one.
        $feeBack = 0;
        if (($params['refund_application_fee'] ?? false) && $charge['application_fee']) {
            $fee = &$this->fees[$charge['application_fee']];
            $feeBack = $charge['amount_refunded'] >= $charge['amount']
                ? $fee['amount'] - $fee['amount_refunded']
                : intdiv($fee['amount'] * $amount, $charge['amount']);
            $fee['amount_refunded'] += $feeBack;
        }

        $id = $this->id('re');
        $this->refunds[$id] = [
            'id' => $id, 'account' => $account, 'status' => $status, 'amount' => $amount,
            'currency' => $intent['currency'], 'charge' => $charge['id'], 'payment_intent' => $intent['id'],
            'metadata' => $params['metadata'] ?? [], 'failure_reason' => null, 'created' => now()->getTimestamp(),
            'balance_transaction' => $this->transaction(
                $account, 'refund', -$amount, -$feeBack, $id,
                $feeBack > 0 ? [['type' => 'application_fee', 'amount' => -$feeBack]] : [],
                $intent['currency'], [], $intent['id'],
            ),
        ];

        return $this->refunds[$id];
    }

    /**
     * @param  list<array{type: string, amount: int}>  $feeDetails
     * @param  array<string, string>  $metadata
     * @return array<string, mixed>
     */
    private function transaction(string $account, string $type, int $amount, int $fee, string $source, array $feeDetails, string $currency, array $metadata = [], ?string $intentId = null): array
    {
        $id = $this->id('txn');

        return $this->transactions[$id] = [
            'id' => $id, 'account' => $account, 'type' => $type, 'amount' => $amount, 'fee' => $fee,
            'net' => $amount - $fee, 'currency' => $currency, 'created' => now()->getTimestamp(),
            'source' => $source, 'fee_details' => $feeDetails,
            'source_metadata' => $metadata, 'source_payment_intent' => $intentId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function intent(string $id): array
    {
        $intent = $this->intents[$id];
        $intent['charge'] = $intent['charge_id'] ? $this->charges[$intent['charge_id']] : null;

        return $intent;
    }

    /**
     * @return array<string, mixed>
     */
    private function blankAccount(string $id): array
    {
        return [
            'id' => $id, 'charges_enabled' => false, 'payouts_enabled' => false, 'details_submitted' => false,
            'country' => 'US', 'default_currency' => 'USD',
            'requirements' => [
                'currently_due' => ['business_profile.url', 'external_account'], 'past_due' => [],
                'pending_verification' => [], 'disabled_reason' => 'requirements.past_due', 'current_deadline' => null,
            ],
        ];
    }

    /** Direct charges live on the business's account: another account cannot see them. */
    private function own(?array $object, string $account): void
    {
        if ($object === null || $object['account'] !== $account) {
            throw new StripeGatewayException('resource_missing', 404);
        }
    }

    /**
     * Stripe's idempotency: the same key returns the first answer, and the
     * same key with other parameters is an error.
     *
     * @param  array<string, mixed>  $params
     */
    private function once(string $method, ?string $account, array $params, string $key, \Closure $make): mixed
    {
        $this->record($method, $account, $params, $key);

        $slot = $method.'|'.$account.'|'.$key;
        if (isset($this->idempotent[$slot])) {
            if ($this->idempotent[$slot]['params'] !== $params) {
                throw new StripeGatewayException('idempotency_key_in_use', 400);
            }

            return $this->idempotent[$slot]['result'];
        }

        $result = $make();
        $this->idempotent[$slot] = ['params' => $params, 'result' => $result];

        return $result;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function record(string $method, ?string $account, array $params, ?string $key): void
    {
        $this->calls[] = ['method' => $method, 'account' => $account, 'params' => $params, 'key' => $key];

        if (! empty($this->hooks[$method]) && ($hook = array_shift($this->hooks[$method]))) {
            $hook();
        }

        if (! empty($this->failures[$method]) && ($e = array_shift($this->failures[$method]))) {
            throw $e;
        }
    }

    private function id(string $prefix): string
    {
        return $prefix.'_fake_'.(++$this->next).'_'.$this->suffix;
    }
}
