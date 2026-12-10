<?php

namespace Tests\Feature;

use App\Models\DevicePushToken;
use App\Models\User;
use App\Services\Push\FcmCredentials;
use App\Services\Push\FcmPushSender;
use App\Services\Push\LogPushSender;
use App\Services\Push\NullPushSender;
use App\Services\Push\PushMessage;
use App\Services\Push\PushSender;
use App\Services\Push\PushSenderFactory;
use App\Services\Push\PushTokenRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The FCM HTTP v1 sender against a faked Google: access token, payload per
 * platform, dead-token pruning, and the rule that only production may use it.
 */
class FcmPushSenderTest extends TestCase
{
    use RefreshDatabase;

    private static ?string $privateKey = null;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'gocha.push.enabled' => true,
            'gocha.push.driver' => 'fcm',
            'gocha.push.collapse_seconds' => 0,
            'gocha.push.service_account_json' => base64_encode((string) json_encode($this->serviceAccount())),
            'gocha.firebase.project_id' => 'gocha-test',
            'app.url' => 'https://app.gocha.ai',
        ]);
    }

    public function test_it_sends_with_a_cached_service_account_token_and_shapes_each_platform(): void
    {
        $this->fakeGoogle();
        $sender = new FcmPushSender(app(FcmCredentials::class));

        $results = $sender->sendMany([
            $this->message('token-android-000001', 'android'),
            $this->message('token-ios-0000000001', 'ios', silent: true),
            $this->message('token-web-0000000001', 'web'),
        ]);
        $sender->sendMany([$this->message('token-android-000001', 'android')]);

        $this->assertSame(['sent', 'sent', 'sent'], array_map(fn ($result) => $result->status, $results));

        // One token request for both batches, signed with the service account.
        $tokenRequests = Http::recorded(fn (Request $request) => str_contains($request->url(), 'oauth2.googleapis.com'));
        $this->assertCount(1, $tokenRequests);
        $this->assertStringContainsString('grant_type=', $tokenRequests[0][0]->body());
        $this->assertStringContainsString('assertion=', $tokenRequests[0][0]->body());

        $sent = Http::recorded(fn (Request $request) => str_contains($request->url(), 'fcm.googleapis.com'))
            ->map(fn (array $pair) => $pair[0]);
        $this->assertCount(4, $sent);
        $byToken = [];
        foreach ($sent as $request) {
            $this->assertSame('https://fcm.googleapis.com/v1/projects/gocha-test/messages:send', $request->url());
            $this->assertSame('Bearer ya29.test-access-token', $request->header('Authorization')[0]);
            $byToken[$request['message']['token']] = $request['message'];
        }

        $android = $byToken['token-android-000001'];
        $this->assertSame(['title' => 'Alice', 'body' => 'Hello'], $android['notification']);
        $this->assertSame('7', $android['data']['accountId']);
        $this->assertSame('31', $android['data']['conversationId']);
        $this->assertSame('HIGH', $android['android']['priority']);
        $this->assertSame('a7c31', $android['android']['notification']['tag']);
        $this->assertSame('messages', $android['android']['notification']['channel_id']);
        $this->assertSame('default', $android['android']['notification']['sound']);
        $this->assertArrayNotHasKey('collapse_key', $android['android']);

        $ios = $byToken['token-ios-0000000001'];
        $this->assertSame('a7c31', $ios['apns']['headers']['apns-collapse-id']);
        $this->assertSame('a7c31', $ios['apns']['payload']['aps']['thread-id']);
        $this->assertSame(4, $ios['apns']['payload']['aps']['badge']);
        // Silent: no sound key at all.
        $this->assertArrayNotHasKey('sound', $ios['apns']['payload']['aps']);

        $web = $byToken['token-web-0000000001'];
        $this->assertSame('a7c31', $web['webpush']['notification']['tag']);
        $this->assertSame('https://app.gocha.ai/?account=7&conversation=31', $web['webpush']['fcm_options']['link']);
    }

    public function test_dead_tokens_are_pruned_from_fcm_errors_and_other_errors_keep_the_token(): void
    {
        $this->fakeGoogle([
            'token-unregistered-01' => [404, 'NOT_FOUND', 'UNREGISTERED', 'Requested entity was not found.', null],
            'token-invalid-000001' => [400, 'INVALID_ARGUMENT', 'INVALID_ARGUMENT', 'The registration token is not a valid FCM registration token', null],
            // A payload bug is also INVALID_ARGUMENT: it must not delete the token.
            'token-payload-bug-01' => [400, 'INVALID_ARGUMENT', 'INVALID_ARGUMENT', 'Invalid value at message.data', 'message.data[0].value'],
            'token-unavailable-01' => [503, 'UNAVAILABLE', 'UNAVAILABLE', 'The service is currently unavailable.', null],
            'token-mismatch-00001' => [403, 'PERMISSION_DENIED', 'SENDER_ID_MISMATCH', 'SenderId mismatch', null],
        ]);
        $this->app->instance(PushSender::class, new FcmPushSender(app(FcmCredentials::class)));

        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $bobWork = User::factory()->create();
        $registry = app(PushTokenRegistry::class);
        foreach (['token-unregistered-01', 'token-invalid-000001', 'token-payload-bug-01', 'token-unavailable-01', 'token-mismatch-00001', 'token-healthy-000001'] as $index => $token) {
            $registry->register($bob, "device-bob-0000{$index}", 'android', $token, null);
        }
        // The dead token is shared with another account on that device.
        $registry->register($bobWork, 'device-bob-00000', 'android', 'token-unregistered-01', null);

        $dmId = (int) $this->actingAs($alice)->postJson('/api/conversations', [
            'participantUserId' => $bob->id,
        ])->json('conversation.id');
        $this->actingAs($alice)->postJson("/api/conversations/{$dmId}/messages", ['text' => 'Hello'])->assertCreated();

        $this->assertSame(
            ['token-healthy-000001', 'token-mismatch-00001', 'token-payload-bug-01', 'token-unavailable-01'],
            DevicePushToken::query()->orderBy('token')->pluck('token')->all(),
        );
    }

    public function test_a_refused_access_token_fails_the_job_without_leaking_the_key(): void
    {
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_grant'], 400)]);
        $sender = new FcmPushSender(app(FcmCredentials::class));

        try {
            $sender->sendMany([$this->message('token-android-000001', 'android')]);
            $this->fail('Expected the send to fail.');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString('PRIVATE KEY', $e->getMessage());
        }

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'fcm.googleapis.com'));
    }

    public function test_only_production_on_the_production_host_gets_the_fcm_sender(): void
    {
        // testing, local, staging: never FCM, whatever the config says.
        $this->assertInstanceOf(NullPushSender::class, PushSenderFactory::make());
        $this->app['env'] = 'staging';
        $this->assertInstanceOf(NullPushSender::class, PushSenderFactory::make());

        $this->app['env'] = 'production';
        $this->assertInstanceOf(FcmPushSender::class, PushSenderFactory::make());

        // A staging server running a copy of the production .env.
        config(['app.url' => 'https://staging.gocha.ai']);
        $this->assertInstanceOf(NullPushSender::class, PushSenderFactory::make());
        config(['app.url' => 'https://app.gocha.ai']);

        config(['gocha.push.service_account_json' => null]);
        $this->app->forgetInstance(FcmCredentials::class);
        $this->assertInstanceOf(NullPushSender::class, PushSenderFactory::make());

        config(['gocha.push.driver' => 'log']);
        $this->assertInstanceOf(LogPushSender::class, PushSenderFactory::make());

        config(['gocha.push.enabled' => false, 'gocha.push.driver' => 'fcm']);
        $this->assertInstanceOf(NullPushSender::class, PushSenderFactory::make());

        $this->app['env'] = 'testing';
    }

    /**
     * @param  array<string, array{0: int, 1: string, 2: string, 3: string, 4: string|null}>  $errorsByToken
     */
    private function fakeGoogle(array $errorsByToken = []): void
    {
        Http::fake(function (Request $request) use ($errorsByToken) {
            if (str_contains($request->url(), 'oauth2.googleapis.com')) {
                return Http::response(['access_token' => 'ya29.test-access-token', 'expires_in' => 3599, 'token_type' => 'Bearer']);
            }

            $token = $request['message']['token'];
            if (! isset($errorsByToken[$token])) {
                return Http::response(['name' => 'projects/gocha-test/messages/1']);
            }

            [$status, $rpcStatus, $errorCode, $message, $field] = $errorsByToken[$token];
            $details = [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => $errorCode]];
            if ($field !== null) {
                $details[] = [
                    '@type' => 'type.googleapis.com/google.rpc.BadRequest',
                    'fieldViolations' => [['field' => $field, 'description' => $message]],
                ];
            }

            return Http::response(['error' => [
                'code' => $status, 'message' => $message, 'status' => $rpcStatus, 'details' => $details,
            ]], $status);
        });
    }

    private function message(string $token, string $platform, bool $silent = false): PushMessage
    {
        return new PushMessage(
            token: $token,
            platform: $platform,
            accountId: 7,
            conversationId: 31,
            messageId: 99,
            sequence: 12,
            title: 'Alice',
            body: 'Hello',
            contentHidden: false,
            silent: $silent,
            badge: 4,
            collapseKey: 'a7c31',
        );
    }

    /** @return array<string, string> */
    private function serviceAccount(): array
    {
        if (self::$privateKey === null) {
            // A throwaway key made for the run. The minimal config file makes this
            // work on machines whose PHP has no default openssl.cnf.
            $config = tempnam(sys_get_temp_dir(), 'gocha-openssl');
            file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n");
            $options = ['config' => $config, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
            openssl_pkey_export(openssl_pkey_new($options), $pem, null, $options);
            unlink($config);
            self::$privateKey = $pem;
        }

        return [
            'type' => 'service_account',
            'project_id' => 'gocha-test',
            'private_key_id' => 'test-key-id',
            'private_key' => self::$privateKey,
            'client_email' => 'push@gocha-test.iam.gserviceaccount.com',
            'client_id' => '1234567890',
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ];
    }
}
