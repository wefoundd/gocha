<?php

namespace App\Services\Payments;

use Closure;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\IdempotencyException;
use Stripe\Exception\RateLimitException;
use Stripe\StripeClient;
use Stripe\StripeObject;

/**
 * The real StripeGateway, on stripe/stripe-php. Direct charges: everything
 * about a payment happens on the business's account, so those calls carry
 * `Stripe-Account`. Nothing here logs; errors leave as StripeGatewayException
 * with Stripe's code only.
 */
class StripeSdkGateway implements StripeGateway
{
    private ?StripeClient $stripe = null;

    private ?StripeAccountCreator $creator = null;

    /**
     * Nothing is built or checked here: a server without a Stripe key still
     * boots and runs its scheduled commands. The first call needs the key.
     */
    public function __construct(
        private readonly string $secretKey,
        private readonly string $apiVersion,
        private readonly string $accountApi,
        private readonly int $maxNetworkRetries = 2,
    ) {}

    private function client(): StripeClient
    {
        if ($this->secretKey === '') {
            throw new StripeGatewayException('not_configured');
        }

        return $this->stripe ??= new StripeClient([
            'api_key' => $this->secretKey,
            'stripe_version' => $this->apiVersion,
            'max_network_retries' => $this->maxNetworkRetries,
        ]);
    }

    private function accounts(): StripeAccountCreator
    {
        return $this->creator ??= new StripeAccountCreator($this->client(), $this->accountApi);
    }

    public function createAccount(array $profile, string $idempotencyKey): string
    {
        return $this->call(fn () => $this->accounts()->create($profile, $idempotencyKey));
    }

    public function createAccountLink(string $account, string $refreshUrl, string $returnUrl): array
    {
        return $this->call(fn () => $this->accounts()->link($account, $refreshUrl, $returnUrl));
    }

    public function retrieveAccount(string $account): array
    {
        $a = $this->call(fn () => $this->arr($this->client()->accounts->retrieve($account)));
        $requirements = (array) ($a['requirements'] ?? []);

        return [
            'id' => (string) $a['id'],
            'charges_enabled' => (bool) ($a['charges_enabled'] ?? false),
            'payouts_enabled' => (bool) ($a['payouts_enabled'] ?? false),
            'details_submitted' => (bool) ($a['details_submitted'] ?? false),
            'country' => isset($a['country']) ? strtoupper((string) $a['country']) : null,
            'default_currency' => isset($a['default_currency']) ? strtoupper((string) $a['default_currency']) : null,
            'requirements' => [
                'currently_due' => array_values((array) ($requirements['currently_due'] ?? [])),
                'past_due' => array_values((array) ($requirements['past_due'] ?? [])),
                'pending_verification' => array_values((array) ($requirements['pending_verification'] ?? [])),
                'disabled_reason' => $requirements['disabled_reason'] ?? null,
                'current_deadline' => $requirements['current_deadline'] ?? null,
            ],
        ];
    }

    public function registerPaymentMethodDomain(string $account, string $domain): void
    {
        $this->call(fn () => $this->client()->paymentMethodDomains->create(
            ['domain_name' => $domain],
            ['stripe_account' => $account],
        ));
    }

    public function retrieveBalance(string $account): array
    {
        $b = $this->call(fn () => $this->arr($this->client()->balance->retrieve([], ['stripe_account' => $account])));
        $rows = fn (string $key) => array_values(array_map(
            fn (array $row) => ['amount' => (int) $row['amount'], 'currency' => strtoupper((string) $row['currency'])],
            (array) ($b[$key] ?? []),
        ));

        return ['available' => $rows('available'), 'pending' => $rows('pending')];
    }

    public function createPaymentIntent(string $account, array $params, string $idempotencyKey): array
    {
        return $this->call(fn () => $this->intent($this->arr($this->client()->paymentIntents->create(
            [
                ...$params,
                'currency' => strtolower($params['currency']),
                // Cards only at launch (design 2.1); Apple Pay and Google Pay are cards.
                'payment_method_types' => ['card'],
            ],
            ['stripe_account' => $account, 'idempotency_key' => $idempotencyKey],
        ))));
    }

    public function retrievePaymentIntent(string $account, string $intentId): array
    {
        return $this->call(fn () => $this->intent($this->arr($this->client()->paymentIntents->retrieve(
            $intentId,
            ['expand' => ['latest_charge.balance_transaction']],
            ['stripe_account' => $account],
        ))));
    }

    public function cancelPaymentIntent(string $account, string $intentId): array
    {
        return $this->call(fn () => $this->intent($this->arr($this->client()->paymentIntents->cancel(
            $intentId,
            [],
            ['stripe_account' => $account],
        ))));
    }

    public function createRefund(string $account, array $params, string $idempotencyKey): array
    {
        return $this->call(fn () => $this->refund($this->arr($this->client()->refunds->create(
            [...$params, 'expand' => ['balance_transaction']],
            ['stripe_account' => $account, 'idempotency_key' => $idempotencyKey],
        ))));
    }

    public function retrieveRefund(string $account, string $refundId): array
    {
        return $this->call(fn () => $this->refund($this->arr($this->client()->refunds->retrieve(
            $refundId,
            ['expand' => ['balance_transaction']],
            ['stripe_account' => $account],
        ))));
    }

    public function listRefunds(string $account, string $intentId): array
    {
        return $this->call(function () use ($account, $intentId) {
            $refunds = [];
            $page = $this->client()->refunds->all(
                ['payment_intent' => $intentId, 'limit' => 100, 'expand' => ['data.balance_transaction']],
                ['stripe_account' => $account],
            );
            foreach ($page->autoPagingIterator() as $refund) {
                $refunds[] = $this->refund($this->arr($refund));
            }

            return $refunds;
        });
    }

    public function retrieveCharge(string $account, string $chargeId): array
    {
        return $this->call(fn () => $this->charge($this->arr($this->client()->charges->retrieve(
            $chargeId,
            ['expand' => ['balance_transaction']],
            ['stripe_account' => $account],
        ))));
    }

    public function retrieveDispute(string $account, string $disputeId): array
    {
        $d = $this->call(fn () => $this->arr($this->client()->disputes->retrieve($disputeId, [], ['stripe_account' => $account])));

        return [
            'id' => (string) $d['id'],
            'status' => (string) ($d['status'] ?? ''),
            'amount' => (int) ($d['amount'] ?? 0),
            'currency' => strtoupper((string) ($d['currency'] ?? '')),
            'charge' => $this->id($d['charge'] ?? null),
            'payment_intent' => $this->id($d['payment_intent'] ?? null),
            'reason' => $d['reason'] ?? null,
            'evidence_due_by' => $d['evidence_details']['due_by'] ?? null,
            'created' => (int) ($d['created'] ?? 0),
            'balance_transactions' => array_values(array_map(
                fn (array $row) => $this->balanceTransaction($row),
                array_filter((array) ($d['balance_transactions'] ?? []), 'is_array'),
            )),
        ];
    }

    public function retrievePayout(string $account, string $payoutId): array
    {
        $p = $this->call(fn () => $this->arr($this->client()->payouts->retrieve($payoutId, [], ['stripe_account' => $account])));

        return [
            'id' => (string) $p['id'],
            'status' => (string) ($p['status'] ?? ''),
            'amount' => (int) ($p['amount'] ?? 0),
            'currency' => strtoupper((string) ($p['currency'] ?? '')),
            'arrival_date' => $p['arrival_date'] ?? null,
            'failure_code' => $p['failure_code'] ?? null,
            'created' => (int) ($p['created'] ?? 0),
        ];
    }

    public function listBalanceTransactions(string $account, int $from, int $to): iterable
    {
        return $this->call(function () use ($account, $from, $to) {
            $rows = [];
            $page = $this->client()->balanceTransactions->all(
                ['created' => ['gte' => $from, 'lt' => $to], 'limit' => 100, 'expand' => ['data.source']],
                ['stripe_account' => $account],
            );
            foreach ($page->autoPagingIterator() as $row) {
                $rows[] = $this->balanceTransaction($this->arr($row));
            }

            return $rows;
        });
    }

    public function retrieveApplicationFee(string $feeId): array
    {
        return $this->call(fn () => $this->applicationFee($this->arr($this->client()->applicationFees->retrieve($feeId))));
    }

    public function listApplicationFees(int $from, int $to): iterable
    {
        return $this->call(function () use ($from, $to) {
            $rows = [];
            $page = $this->client()->applicationFees->all(['created' => ['gte' => $from, 'lt' => $to], 'limit' => 100]);
            foreach ($page->autoPagingIterator() as $row) {
                $rows[] = $this->applicationFee($this->arr($row));
            }

            return $rows;
        });
    }

    public function refundApplicationFee(string $feeId, int $amount, string $idempotencyKey): array
    {
        $refund = $this->call(fn () => $this->arr($this->client()->applicationFees->createRefund(
            $feeId,
            ['amount' => $amount],
            ['idempotency_key' => $idempotencyKey],
        )));

        return ['id' => (string) $refund['id'], 'amount' => (int) ($refund['amount'] ?? $amount)];
    }

    // ---- Shapes -----------------------------------------------------------

    /**
     * @param  array<string, mixed>  $i
     * @return array<string, mixed>
     */
    private function intent(array $i): array
    {
        $charge = $i['latest_charge'] ?? null;

        return [
            'id' => (string) $i['id'],
            'status' => (string) ($i['status'] ?? ''),
            'amount' => (int) ($i['amount'] ?? 0),
            'amount_received' => (int) ($i['amount_received'] ?? 0),
            'currency' => strtoupper((string) ($i['currency'] ?? '')),
            'client_secret' => $i['client_secret'] ?? null,
            'metadata' => (array) ($i['metadata'] ?? []),
            'created' => (int) ($i['created'] ?? 0),
            'last_payment_error_code' => $i['last_payment_error']['decline_code'] ?? $i['last_payment_error']['code'] ?? null,
            'charge' => is_array($charge) ? $this->charge($charge) : null,
            'charge_id' => $this->id($charge),
        ];
    }

    /**
     * @param  array<string, mixed>  $c
     * @return array<string, mixed>
     */
    private function charge(array $c): array
    {
        $bt = $c['balance_transaction'] ?? null;

        return [
            'id' => (string) $c['id'],
            'amount' => (int) ($c['amount'] ?? 0),
            'amount_refunded' => (int) ($c['amount_refunded'] ?? 0),
            'currency' => strtoupper((string) ($c['currency'] ?? '')),
            'payment_intent' => $this->id($c['payment_intent'] ?? null),
            'application_fee' => $this->id($c['application_fee'] ?? null),
            'metadata' => (array) ($c['metadata'] ?? []),
            'balance_transaction' => is_array($bt) ? $this->balanceTransaction($bt) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private function refund(array $r): array
    {
        $bt = $r['balance_transaction'] ?? null;

        return [
            'id' => (string) $r['id'],
            'status' => (string) ($r['status'] ?? ''),
            'amount' => (int) ($r['amount'] ?? 0),
            'currency' => strtoupper((string) ($r['currency'] ?? '')),
            'charge' => $this->id($r['charge'] ?? null),
            'payment_intent' => $this->id($r['payment_intent'] ?? null),
            'metadata' => (array) ($r['metadata'] ?? []),
            'failure_reason' => $r['failure_reason'] ?? null,
            'created' => (int) ($r['created'] ?? 0),
            'balance_transaction' => is_array($bt) ? $this->balanceTransaction($bt) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    private function balanceTransaction(array $b): array
    {
        $source = $b['source'] ?? null;

        return [
            'id' => (string) $b['id'],
            'type' => (string) ($b['type'] ?? ''),
            'amount' => (int) ($b['amount'] ?? 0),
            'fee' => (int) ($b['fee'] ?? 0),
            'net' => (int) ($b['net'] ?? 0),
            'currency' => strtoupper((string) ($b['currency'] ?? '')),
            'created' => (int) ($b['created'] ?? 0),
            'source' => $this->id($source),
            'fee_details' => array_values(array_map(
                fn (array $fee) => ['type' => (string) ($fee['type'] ?? ''), 'amount' => (int) ($fee['amount'] ?? 0)],
                array_filter((array) ($b['fee_details'] ?? []), 'is_array'),
            )),
            'source_metadata' => is_array($source) ? (array) ($source['metadata'] ?? []) : [],
            'source_payment_intent' => is_array($source) ? $this->id($source['payment_intent'] ?? null) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    private function applicationFee(array $f): array
    {
        return [
            'id' => (string) $f['id'],
            'amount' => (int) ($f['amount'] ?? 0),
            'amount_refunded' => (int) ($f['amount_refunded'] ?? 0),
            'currency' => strtoupper((string) ($f['currency'] ?? '')),
            'charge' => $this->id($f['charge'] ?? null),
            'account' => $this->id($f['account'] ?? null),
            'created' => (int) ($f['created'] ?? 0),
        ];
    }

    /** An id, whether Stripe sent the id or the expanded object. */
    private function id(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value['id'] ?? null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function arr(StripeObject $object): array
    {
        return $object->toArray();
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     */
    private function call(Closure $call): mixed
    {
        try {
            return $call();
        } catch (ApiErrorException $e) {
            $status = $e->getHttpStatus();

            throw new StripeGatewayException(
                $e->getStripeCode() ?: ($e->getError()?->type ?: null),
                $status,
                $e instanceof ApiConnectionException
                    || $e instanceof RateLimitException
                    || $e instanceof IdempotencyException
                    || ($status !== null && $status >= 500),
            );
        }
    }
}
