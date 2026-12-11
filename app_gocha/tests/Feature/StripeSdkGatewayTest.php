<?php

namespace Tests\Feature;

use App\Services\Payments\StripeGatewayException;
use App\Services\Payments\StripeSdkGateway;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * The real Stripe gateway against a mocked HTTP client (3-14): what is sent
 * to Stripe for the calls that move money or create accounts. No network.
 * The account-creation shapes are from Stripe's docs and the SDK and still
 * have to be proven in Stripe test mode (design section 14).
 */
class StripeSdkGatewayTest extends TestCase
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, params: mixed}> */
    private array $sent = [];

    /** @var list<array{0: string, 1: int}> */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $test = $this;
        ApiRequestor::setHttpClient(new class($test) implements ClientInterface
        {
            public function __construct(private readonly StripeSdkGatewayTest $test) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                return $this->test->answer($method, $absUrl, $headers, $params);
            }
        });
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    /**
     * @return array{0: string, 1: int, 2: array<string, string>}
     */
    public function answer(string $method, string $url, array $headers, mixed $params): array
    {
        $named = [];
        foreach ($headers as $header) {
            [$name, $value] = array_map('trim', explode(':', $header, 2));
            $named[strtolower($name)] = $value;
        }
        $this->sent[] = ['method' => strtolower($method), 'url' => $url, 'headers' => $named, 'params' => is_string($params) ? json_decode($params, true) : $params];
        [$body, $code] = array_shift($this->answers) ?? ['{}', 200];

        return [$body, $code, []];
    }

    private function gateway(string $accountApi = 'v2', string $key = 'sk_test_gateway'): StripeSdkGateway
    {
        return new StripeSdkGateway($key, '2026-11-18.endive', $accountApi, 0);
    }

    public function test_a_payment_intent_is_a_direct_charge_on_the_connected_account_with_an_idempotency_key(): void
    {
        $this->answers[] = [json_encode([
            'id' => 'pi_1', 'object' => 'payment_intent', 'status' => 'requires_payment_method', 'amount' => 1250,
            'amount_received' => 0, 'currency' => 'usd', 'client_secret' => 'pi_1_secret_x', 'metadata' => ['order_id' => '7'],
            'created' => 1700000000, 'latest_charge' => null,
        ]), 200];

        $intent = $this->gateway()->createPaymentIntent('acct_shop', [
            'amount' => 1250, 'currency' => 'USD', 'application_fee_amount' => 13, 'metadata' => ['order_id' => '7'],
        ], 'gocha:order:7:pi');

        $request = $this->sent[0];
        $this->assertSame(['post', 'https://api.stripe.com/v1/payment_intents'], [$request['method'], $request['url']]);
        $this->assertSame('acct_shop', $request['headers']['stripe-account']);
        $this->assertSame('gocha:order:7:pi', $request['headers']['idempotency-key']);
        $this->assertSame('2026-11-18.endive', $request['headers']['stripe-version']);
        $this->assertSame('Bearer sk_test_gateway', $request['headers']['authorization']);
        $this->assertSame(
            ['amount' => 1250, 'currency' => 'usd', 'application_fee_amount' => 13, 'metadata' => ['order_id' => '7'], 'payment_method_types' => ['card']],
            $request['params'],
        );
        $this->assertSame(['pi_1', 'USD', 'pi_1_secret_x', null], [$intent['id'], $intent['currency'], $intent['client_secret'], $intent['charge']]);
    }

    public function test_a_refund_carries_the_account_the_key_and_the_fee_flag(): void
    {
        $this->answers[] = [json_encode([
            'id' => 're_1', 'object' => 'refund', 'status' => 'succeeded', 'amount' => 500, 'currency' => 'usd',
            'charge' => 'ch_1', 'payment_intent' => 'pi_1', 'metadata' => ['order_id' => '7'], 'created' => 1700000100,
            'balance_transaction' => [
                'id' => 'txn_1', 'object' => 'balance_transaction', 'type' => 'refund', 'amount' => -500, 'fee' => -5, 'net' => -495,
                'currency' => 'usd', 'created' => 1700000100, 'source' => 're_1',
                'fee_details' => [['type' => 'application_fee', 'amount' => -5, 'currency' => 'usd']],
            ],
        ]), 200];

        $refund = $this->gateway()->createRefund('acct_shop', [
            'payment_intent' => 'pi_1', 'amount' => 500, 'refund_application_fee' => true, 'metadata' => ['order_id' => '7'],
        ], 'gocha:order:7:refund:1');

        $request = $this->sent[0];
        $this->assertSame('https://api.stripe.com/v1/refunds', $request['url']);
        $this->assertSame(['acct_shop', 'gocha:order:7:refund:1'], [$request['headers']['stripe-account'], $request['headers']['idempotency-key']]);
        // The SDK form-encodes booleans as the strings Stripe expects.
        $this->assertSame(['pi_1', 500, 'true'], [$request['params']['payment_intent'], $request['params']['amount'], $request['params']['refund_application_fee']]);
        $this->assertSame(
            ['re_1', 'succeeded', 'pi_1', -500, -5, [['type' => 'application_fee', 'amount' => -5]]],
            [$refund['id'], $refund['status'], $refund['payment_intent'], $refund['balance_transaction']['amount'], $refund['balance_transaction']['fee'], $refund['balance_transaction']['fee_details']],
        );
    }

    public function test_the_fee_top_up_is_a_platform_call(): void
    {
        $this->answers[] = [json_encode(['id' => 'fr_1', 'object' => 'fee_refund', 'amount' => 13]), 200];

        $this->gateway()->refundApplicationFee('fee_1', 13, 'gocha:order:7:feerefund:13');

        $request = $this->sent[0];
        $this->assertSame('https://api.stripe.com/v1/application_fees/fee_1/refunds', $request['url']);
        $this->assertSame('gocha:order:7:feerefund:13', $request['headers']['idempotency-key']);
        $this->assertArrayNotHasKey('stripe-account', $request['headers'], 'Gocha refunds its own fee from its own account');
        $this->assertSame(['amount' => 13], $request['params']);
    }

    public function test_an_account_is_created_with_the_settled_properties_through_v2_or_the_v1_fallback(): void
    {
        $profile = ['country' => 'US', 'currency' => 'USD', 'email' => 'owner@example.com', 'name' => 'Pizza Place', 'url' => 'https://pizza.example', 'businessId' => 9];

        $this->answers[] = [json_encode(['id' => 'acct_v2', 'object' => 'v2.core.account']), 200];
        $this->assertSame('acct_v2', $this->gateway('v2')->createAccount($profile, 'gocha:acct:9'));
        $v2 = $this->sent[0];
        $this->assertSame('https://api.stripe.com/v2/core/accounts', $v2['url']);
        $this->assertSame('gocha:acct:9', $v2['headers']['idempotency-key']);
        $this->assertSame('full', $v2['params']['dashboard']);
        $this->assertSame(['fees_collector' => 'stripe', 'losses_collector' => 'stripe'], $v2['params']['defaults']['responsibilities']);
        $this->assertSame('usd', $v2['params']['defaults']['currency']);
        $this->assertSame('US', $v2['params']['identity']['country']);
        $this->assertTrue($v2['params']['configuration']['merchant']['capabilities']['card_payments']['requested']);

        $this->answers[] = [json_encode(['id' => 'acct_v1', 'object' => 'account']), 200];
        $this->assertSame('acct_v1', $this->gateway('v1')->createAccount($profile, 'gocha:acct:9'));
        $v1 = $this->sent[1];
        $this->assertSame('https://api.stripe.com/v1/accounts', $v1['url']);
        $this->assertSame('gocha:acct:9', $v1['headers']['idempotency-key']);
        $this->assertSame(
            ['fees' => ['payer' => 'account'], 'losses' => ['payments' => 'stripe'], 'stripe_dashboard' => ['type' => 'full'], 'requirement_collection' => 'stripe'],
            $v1['params']['controller'],
        );
        $this->assertArrayNotHasKey('type', $v1['params'], 'No legacy account type with controller properties');

        // The status read is v1 for both.
        $this->answers[] = [json_encode([
            'id' => 'acct_v2', 'object' => 'account', 'charges_enabled' => true, 'payouts_enabled' => false, 'details_submitted' => true,
            'country' => 'US', 'default_currency' => 'usd',
            'requirements' => ['currently_due' => ['external_account'], 'past_due' => [], 'pending_verification' => [], 'disabled_reason' => null, 'current_deadline' => 1700000000],
        ]), 200];
        $account = $this->gateway('v2')->retrieveAccount('acct_v2');
        $this->assertSame('https://api.stripe.com/v1/accounts/acct_v2', $this->sent[2]['url']);
        $this->assertSame([true, false, 'USD', ['external_account'], 1700000000], [
            $account['charges_enabled'], $account['payouts_enabled'], $account['default_currency'],
            $account['requirements']['currently_due'], $account['requirements']['current_deadline'],
        ]);
    }

    public function test_stripe_errors_leave_as_a_code_only_and_no_key_means_no_call(): void
    {
        $this->answers[] = [json_encode(['error' => [
            'type' => 'invalid_request_error', 'code' => 'charge_already_refunded',
            'message' => 'Charge ch_1 has already been refunded. Request had key sk_test_gateway.',
        ]]), 400];

        try {
            $this->gateway()->createRefund('acct_shop', ['payment_intent' => 'pi_1', 'amount' => 1, 'refund_application_fee' => false, 'metadata' => []], 'k');
            $this->fail('Expected a StripeGatewayException');
        } catch (StripeGatewayException $e) {
            $this->assertSame(['charge_already_refunded', 400, false], [$e->stripeCode, $e->httpStatus, $e->retryable]);
            // Stripe's own text can quote request values: it never becomes our message.
            $this->assertSame('stripe_error:charge_already_refunded:400', $e->getMessage());
        }

        $this->answers[] = [json_encode(['error' => ['type' => 'api_error', 'message' => 'boom']]), 503];
        try {
            $this->gateway()->retrieveAccount('acct_1');
            $this->fail('Expected a StripeGatewayException');
        } catch (StripeGatewayException $e) {
            $this->assertTrue($e->retryable);
        }

        // A server without a Stripe key boots, and a call fails before any request.
        $sent = count($this->sent);
        try {
            $this->gateway('v2', '')->retrieveAccount('acct_1');
            $this->fail('Expected a StripeGatewayException');
        } catch (StripeGatewayException $e) {
            $this->assertSame('not_configured', $e->stripeCode);
        }
        $this->assertCount($sent, $this->sent);
    }
}
