<?php

namespace App\Services\Payments;

/**
 * Every call Gocha makes to Stripe (3-14, design section 11.3). The real one
 * is StripeSdkGateway; tests bind a fake, so no test touches the network.
 *
 * Objects come back as plain arrays holding only the fields Gocha uses:
 *
 *  account:      id, charges_enabled, payouts_enabled, details_submitted, country, default_currency,
 *                requirements{currently_due[], past_due[], pending_verification[], disabled_reason, current_deadline}
 *  intent:       id, status, amount, amount_received, currency, client_secret, metadata{}, created,
 *                last_payment_error_code, charge (a charge, or null)
 *  charge:       id, amount, amount_refunded, currency, payment_intent, application_fee, metadata{},
 *                balance_transaction (a balance transaction, or null)
 *  refund:       id, status, amount, currency, charge, payment_intent, metadata{}, failure_reason, created,
 *                balance_transaction (or null)
 *  dispute:      id, status, amount, currency, charge, payment_intent, reason, evidence_due_by, created,
 *                balance_transactions[]
 *  payout:       id, status, amount, currency, arrival_date, failure_code, created
 *  balance txn:  id, type, amount, fee, net, currency, created, source (an id), fee_details[{type, amount}],
 *                source_metadata{}, source_payment_intent
 *  app fee:      id, amount, amount_refunded, currency, charge, account, created
 *
 * `$account` is the connected account id sent as the `Stripe-Account` header.
 * Failures are StripeGatewayException (code and HTTP status only).
 */
interface StripeGateway
{
    /**
     * @param  array{country: string, currency: string, email: ?string, name: string, url: ?string, businessId: int}  $profile
     */
    public function createAccount(array $profile, string $idempotencyKey): string;

    /**
     * @return array{url: string, expires_at: ?int}
     */
    public function createAccountLink(string $account, string $refreshUrl, string $returnUrl): array;

    /** @return array<string, mixed> */
    public function retrieveAccount(string $account): array;

    public function registerPaymentMethodDomain(string $account, string $domain): void;

    /**
     * @return array{available: list<array{amount: int, currency: string}>, pending: list<array{amount: int, currency: string}>}
     */
    public function retrieveBalance(string $account): array;

    /**
     * @param  array{amount: int, currency: string, application_fee_amount?: int, metadata: array<string, string>}  $params
     * @return array<string, mixed>
     */
    public function createPaymentIntent(string $account, array $params, string $idempotencyKey): array;

    /** With its charge and the charge's balance transaction. @return array<string, mixed> */
    public function retrievePaymentIntent(string $account, string $intentId): array;

    /** @return array<string, mixed> */
    public function cancelPaymentIntent(string $account, string $intentId): array;

    /**
     * @param  array{payment_intent: string, amount: int, refund_application_fee: bool, metadata: array<string, string>}  $params
     * @return array<string, mixed>
     */
    public function createRefund(string $account, array $params, string $idempotencyKey): array;

    /** @return array<string, mixed> */
    public function retrieveRefund(string $account, string $refundId): array;

    /** @return list<array<string, mixed>> */
    public function listRefunds(string $account, string $intentId): array;

    /** @return array<string, mixed> */
    public function retrieveCharge(string $account, string $chargeId): array;

    /** @return array<string, mixed> */
    public function retrieveDispute(string $account, string $disputeId): array;

    /** @return array<string, mixed> */
    public function retrievePayout(string $account, string $payoutId): array;

    /**
     * The account's balance transactions created in `[$from, $to)` (Unix seconds).
     *
     * @return iterable<array<string, mixed>>
     */
    public function listBalanceTransactions(string $account, int $from, int $to): iterable;

    /** On the platform. @return array<string, mixed> */
    public function retrieveApplicationFee(string $feeId): array;

    /**
     * Platform application fees created in `[$from, $to)`.
     *
     * @return iterable<array<string, mixed>>
     */
    public function listApplicationFees(int $from, int $to): iterable;

    /** Give part of Gocha's fee back to the business. @return array{id: string, amount: int} */
    public function refundApplicationFee(string $feeId, int $amount, string $idempotencyKey): array;
}
