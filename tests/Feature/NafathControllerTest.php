<?php
namespace Tests\Feature;

use App\Models\NafathVerificationRequest as Verification;
use App\Services\NafathRegistration;
use App\Services\NafathService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class NafathControllerTest extends TestCase
{
    protected ?array $continuation = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('Only isolated in-memory database permitted');
        }
        config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'services.nafath.SERVER_URL' => 'https://test.invalid', 'services.nafath.server_public_ip' => '203.0.113.1', 'services.nafath.transaction_seconds' => 200, 'services.nafath.registration_enabled' => true, 'services.nafath.service' => 'TEST_ONLY',
            'services.nafath.national_id_pattern' => '/^[0-9]{10}$/D',
            'services.nafath.APP_ID' => 'test-id', 'services.nafath.APP_KEY' => 'test-key',
            'services.nafath.credential_headers' => ['APP-ID','APP-KEY','app_id','app_key']]);
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->string('user_type')->default('buyer'); $t->string('national_id')->nullable(); $t->boolean('is_active')->default(true);
            $t->boolean('is_verified')->default(false); $t->timestamp('nafath_verified_at')->nullable();
            $t->string('otp')->nullable(); $t->timestamp('expire_at')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        require_once database_path('migrations/2026_11_25_000002_add_pending_nafath_registration_to_users.php');
        (new \AddPendingNafathRegistrationToUsers)->up();
        require_once database_path('migrations/2026_07_07_145054_create_nafath_verification_requests_table.php');
        require_once database_path('migrations/2026_11_25_000001_extend_nafath_registration_verifications.php');
        (new \CreateNafathVerificationRequestsTable)->up();
        (new \ExtendNafathRegistrationVerifications)->up();
        require_once database_path('migrations/2026_11_25_000003_add_nafath_callback_evidence.php');
        (new \AddNafathCallbackEvidence)->up();
    }

    protected function provider(array $responses, &$history = []): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));
        $this->app->instance(NafathService::class, new NafathService(new Client(['handler' => $stack])));
    }

    protected function initiate(): array
    {
        $this->continuation = $this->continuation ?? app(\App\Services\PendingNafathRegistration::class)->create([]);
        return app(NafathRegistration::class)->initiate($this->continuation + ['national_id' => '1234567890', 'locale' => 'ar']);
    }

    public function test_initiation_encrypts_identity_hashes_token_and_sends_contract_fields(): void
    {
        $this->provider([new Response(200, [], '{"transId":"provider-transaction","random":"42"}')], $history);
        $data = $this->initiate();
        $record = Verification::firstOrFail();
        $this->assertSame(1, DB::table('users')->count());
        $this->assertSame(DB::table('users')->value('id'), $record->user_id);
        $this->assertNull($record->national_id);
        $this->assertSame('1234567890', $record->encrypted_national_id);
        $this->assertNotSame('1234567890', $record->getRawOriginal('encrypted_national_id'));
        $this->assertSame(hash('sha256', $data['verification_token']), $record->capability_hash);
        $this->assertArrayNotHasKey('transId', $data);
        $this->assertSame('42', $data['random']);
        $request = $history[0]['request'];
        $this->assertSame('/api/v1/mfa/request', $request->getUri()->getPath());
        $this->assertStringContainsString($record->request_id, $request->getUri()->getQuery());
        foreach (['APP-ID','APP-KEY','X-Forwarded-For','Content-Type'] as $name) { $this->assertTrue($request->hasHeader($name)); }
        $this->assertSame(['nationalId' => '1234567890', 'service' => 'TEST_ONLY'], json_decode((string) $request->getBody(), true));
    }

    /** @dataProvider invalidInitiationResponses */
    public function test_invalid_provider_initiation_fails_safely($response): void
    {
        $this->provider([$response]);
        try { $this->initiate(); $this->fail('Expected failure'); }
        catch (HttpException $e) { $this->assertSame(502, $e->getStatusCode()); $this->assertStringNotContainsString('secret', $e->getMessage()); }
        $this->assertSame('FAILED', Verification::firstOrFail()->status);
    }
    public function invalidInitiationResponses(): array
    {
        return [[new Response(400, [], 'secret')], [new Response(200, [], 'invalid')],
            [new Response(200, [], '{"random":"42"}')], [new Response(200, [], '{"transId":"abc"}')],
            [new Response(200, [], '{"transId":"abc","random":{}}')],
            [new \GuzzleHttp\Exception\ConnectException('secret', new \GuzzleHttp\Psr7\Request('POST', 'https://test.invalid'))]];
    }

    /** @dataProvider statuses */
    public function test_status_uses_persisted_fields_and_never_asserts_identity($providerStatus, $localStatus): void
    {
        $this->provider([new Response(200, [], '{"transId":"tx","random":"42"}'),
            new Response(200, [], json_encode(['status' => $providerStatus]))], $history);
        $data = $this->initiate();
        $result = app(NafathRegistration::class)->status($data);
        $this->assertSame(['status' => $localStatus, 'identity_verified' => false], $result);
        $this->assertSame(['nationalId'=>'1234567890', 'transId'=>'tx', 'random'=>'42'], json_decode((string)$history[1]['request']->getBody(), true));
        if ($providerStatus !== 'WAITING') {
            $this->assertSame($result, app(NafathRegistration::class)->status($data));
            $this->assertCount(2, $history);
        }
    }
    public function statuses(): array { return [['WAITING','WAITING'],['COMPLETED','INDETERMINATE'],['REJECTED','REJECTED'],['EXPIRED','EXPIRED']]; }

    /** @dataProvider invalidStatusResponses */
    public function test_invalid_status_keeps_waiting($response): void
    {
        $this->provider([new Response(200, [], '{"transId":"tx","random":"42"}'), $response]);
        $data = $this->initiate();
        try { app(NafathRegistration::class)->status($data); $this->fail('Expected failure'); }
        catch (HttpException $e) { $this->assertSame(502, $e->getStatusCode()); }
        $this->assertSame('WAITING', Verification::first()->status);
    }
    public function invalidStatusResponses(): array
    {
        return [[new Response(200, [], '{"status":"UNKNOWN"}')], [new Response(200, [], 'bad json')],
            [new \GuzzleHttp\Exception\ConnectException('secret', new \GuzzleHttp\Psr7\Request('POST', 'https://test.invalid'))]];
    }

    public function test_duplicate_initiation_and_poll_throttling(): void
    {
        $this->provider([new Response(200, [], '{"transId":"tx","random":"42"}'), new Response(200, [], '{"status":"WAITING"}')], $history);
        $data = $this->initiate();
        try { $this->initiate(); $this->fail('Duplicate'); } catch (HttpException $e) { $this->assertSame(409, $e->getStatusCode()); }
        app(NafathRegistration::class)->status($data);
        try { app(NafathRegistration::class)->status($data); $this->fail('Too frequent'); } catch (HttpException $e) { $this->assertSame(429, $e->getStatusCode()); }
        $this->assertCount(2, $history);
    }

    public function test_expiration_during_provider_poll_releases_identity_reservation(): void
    {
        $this->provider([new Response(200, [], '{"transId":"tx","random":"42"}'),
            function () {
                \Illuminate\Support\Carbon::setTestNow(now()->addSeconds(201));
                return new Response(200, [], '{"status":"WAITING"}');
            }]);
        try {
            $data = $this->initiate();
            $this->assertSame('EXPIRED', app(NafathRegistration::class)->status($data)['status']);
            $this->assertNull(Verification::first()->active_identity_hash);
        } finally { \Illuminate\Support\Carbon::setTestNow(); }
    }

    public function test_expired_consumed_and_cross_registration_access(): void
    {
        $this->provider([new Response(200, [], '{"transId":"tx","random":"42"}')], $history);
        $data = $this->initiate();
        foreach (['verification_token' => str_repeat('0', 64), 'verification_id' => '00000000-0000-4000-8000-000000000000'] as $key => $value) {
            try { app(NafathRegistration::class)->status(array_merge($data, [$key=>$value])); $this->fail('Unauthorized'); }
            catch (HttpException $e) { $this->assertSame(404, $e->getStatusCode()); }
        }
        Verification::first()->update(['expires_at'=>now()->subSecond()]);
        $this->assertSame('EXPIRED', app(NafathRegistration::class)->status($data)['status']);
        Verification::first()->update(['consumed_at'=>now()]);
        try { app(NafathRegistration::class)->status($data); $this->fail('Consumed'); }
        catch (HttpException $e) { $this->assertSame(409, $e->getStatusCode()); }
        $this->assertCount(1, $history);
    }

    public function test_historical_sibling_identity_is_allowed_but_invalid_identity_and_missing_contract_fail(): void
    {
        DB::table('users')->insert(['national_id'=>'1234567890','user_type'=>'seller']);
        $this->provider([new Response(200, [], '{"transId":"tx","random":"42"}')]);
        $this->initiate();
        $this->assertSame(2, DB::table('users')->count());
        try { app(NafathRegistration::class)->initiate($this->continuation + ['national_id'=>'1bad', 'locale'=>'ar']); $this->fail('Invalid identity'); }
        catch (\Illuminate\Validation\ValidationException $e) { $this->assertArrayHasKey('national_id', $e->errors()); }
        config(['services.nafath.registration_enabled'=>false]);
        try { $this->initiate(); $this->fail('Unconfirmed contract'); } catch (HttpException $e) { $this->assertSame(503, $e->getStatusCode()); }
    }
    public function test_legacy_callback_and_user_injection_cannot_verify_users(): void
    {
        $this->postJson('/api/nafath/callback', ['status'=>'COMPLETED','token'=>'secret'])->assertStatus(422)->assertJsonMissing(['token'=>'secret']);
        $this->postJson('/api/v1/nafath/registration/initiate', ['national_id'=>'1234567890','locale'=>'ar','user_id'=>7])->assertStatus(422);
        $this->postJson('/api/nafath/request/status', ['nationalId'=>'1234567890','transId'=>'tx','random'=>'42'])->assertStatus(422);
        $this->assertSame(0, Verification::count());
    }

    public function test_registration_gate_never_accepts_status_only_evidence(): void
    {
        $this->expectException(HttpException::class);
        $this->expectExceptionCode(0);
        app(NafathRegistration::class)->requireIdentityEvidence();
    }

    public function test_public_initiation_and_status_do_not_leak_internal_fields(): void
    {
        $this->provider([new Response(200, [], '{"transId":"private-provider-id","random":"42"}'),
            new Response(200, [], '{"status":"COMPLETED"}')]);
        $continuation = app(\App\Services\PendingNafathRegistration::class)->create([]);
        $response = $this->postJson('/api/v1/nafath/registration/initiate', $continuation + ['national_id'=>'1234567890','locale'=>'ar'])->assertOk();
        $this->assertStringNotContainsString('private-provider-id', $response->getContent());
        $this->assertStringNotContainsString('1234567890', $response->getContent());
        $this->postJson('/api/v1/nafath/registration/status', $response->json('data'))->assertStatus(422); // random is not accepted on polling.
        $this->postJson('/api/v1/nafath/registration/status', [
            'verification_id'=>$response->json('data.verification_id'), 'verification_token'=>$response->json('data.verification_token'),
        ])->assertOk()->assertExactJson(['success'=>true,'data'=>['status'=>'INDETERMINATE','identity_verified'=>false]]);
    }

    public function test_route_throttle_limits_abuse(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/nafath/request')->assertStatus(422);
            $this->postJson('/api/v1/nafath/registration/status')->assertStatus(422);
        }
        $this->postJson('/api/nafath/request')->assertStatus(429);
    }

    private function legacyRegistration(array $attributes = []): array
    {
        return app(\App\Services\PendingNafathRegistration::class)->create($attributes, includeUserId: true);
    }

    private function legacyHeaders(array $registration): array
    {
        return ['X-Registration-Id' => $registration['registration_id'],
            'X-Registration-Token' => $registration['registration_token']];
    }

    private function legacyBody($userId): array
    {
        return ['nationalId' => '1234567890', 'service' => 'TEST_ONLY', 'user_id' => $userId];
    }

    public function test_legacy_initiation_returns_only_historical_fields_and_separate_capability(): void
    {
        $registration = $this->legacyRegistration();
        $this->provider([new Response(200, [], '{"transId":"tx","random":"0042","extra":"ignored"}')], $history);
        $body = $this->legacyBody((string) $registration['user_id']);
        $headers = $this->legacyHeaders($registration) + ['Accept-Language' => 'fr, en-US;q=0.8'];
        $response = $this->postJson('/api/nafath/request', $body, $headers)->assertOk();
        $record = Verification::firstOrFail();
        $response->assertExactJson(['request_id' => $record->request_id, 'transId' => 'tx', 'random' => '0042']);
        $capability = $response->headers->get('X-Nafath-Verification-Token');
        $this->assertIsString($capability);
        $this->assertSame(64, strlen($capability));
        $this->assertTrue(hash_equals($record->capability_hash, hash('sha256', $capability)));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($registration['user_id'], $record->user_id);
        $this->assertStringContainsString('local=en', $history[0]['request']->getUri()->getQuery());
        $this->assertSame('TEST_ONLY', json_decode((string) $history[0]['request']->getBody(), true)['service']);
        $this->postJson('/api/nafath/request', $body, $headers)->assertStatus(409);
        $sibling = $this->legacyRegistration(['user_type' => 'seller']);
        $this->postJson('/api/nafath/request', $this->legacyBody($sibling['user_id']), $this->legacyHeaders($sibling))
            ->assertStatus(409);
        $this->assertCount(1, $history);
    }

    public function test_legacy_initiation_rejects_invalid_ownership_identity_and_service_before_transport(): void
    {
        $registration = $this->legacyRegistration(['national_id' => '1234567890']);
        $other = $this->legacyRegistration();
        $body = $this->legacyBody($registration['user_id']);
        $headers = $this->legacyHeaders($registration);
        $this->provider([], $history);
        $this->postJson('/api/nafath/request', $body + ['registration_id' => $registration['registration_id'],
            'registration_token' => $registration['registration_token']])->assertStatus(422);
        foreach ([0, '01', ' 1', -1, true] as $invalidId) {
            $this->postJson('/api/nafath/request', $this->legacyBody($invalidId), $headers)->assertJsonValidationErrors('user_id');
        }
        $this->postJson('/api/nafath/request', $this->legacyBody($other['user_id']), $headers)->assertStatus(404);
        $this->postJson('/api/nafath/request', $body, ['X-Registration-Token' => str_repeat('0', 64)] + $headers)->assertStatus(404);
        $this->postJson('/api/nafath/request', $body, ['X-Registration-Id' => $other['registration_id']] + $headers)->assertStatus(404);
        $this->assertSame(0, Verification::count());
        $this->assertCount(0, $history);
    }

    public function test_legacy_initiation_keeps_expiry_and_disabled_feature_guards(): void
    {
        $registration = $this->legacyRegistration(['national_id' => '1234567890']);
        $headers = $this->legacyHeaders($registration);
        $body = $this->legacyBody($registration['user_id']);
        $this->provider([], $history);
        $this->postJson('/api/nafath/request', ['service' => 'UNAPPROVED'] + $body, $headers)->assertJsonValidationErrors('service');
        $this->postJson('/api/nafath/request', ['nationalId' => '2234567890'] + $body, $headers)->assertJsonValidationErrors('national_id');
        config(['services.nafath.registration_enabled' => false]);
        $this->postJson('/api/nafath/request', $body, $headers)->assertStatus(503);
        DB::table('users')->where('id', $registration['user_id'])->update(['registration_expires_at' => now()->subSecond()]);
        $this->postJson('/api/nafath/request', $body, $headers)->assertStatus(410);
        $this->assertCount(0, $history);
    }

    public function test_legacy_initiation_sanitizes_provider_failure_and_uses_application_locale(): void
    {
        config(['app.locale' => 'en']);
        $registration = $this->legacyRegistration();
        $this->provider([new Response(502, [], 'synthetic upstream diagnostic')], $history);
        $response = $this->postJson('/api/nafath/request', $this->legacyBody($registration['user_id']),
            $this->legacyHeaders($registration) + ['Accept-Language' => '']);
        $response->assertStatus(502)->assertHeaderMissing('X-Nafath-Verification-Token');
        $this->assertStringNotContainsString('synthetic upstream diagnostic', $response->getContent());
        $this->assertStringContainsString('local=en', $history[0]['request']->getUri()->getQuery());
        $this->assertSame('FAILED', Verification::firstOrFail()->status);
    }

    public function test_legacy_status_requires_exact_tuple_and_verification_capability(): void
    {
        $this->provider([new Response(200, [], '{"transId":"tx","random":"0042"}'),
            new Response(200, [], '{"transId":"sibling-tx","random":"0042"}'),
            new Response(200, [], '{"status":"WAITING","extra":"ignored"}')], $history);
        $attempt = $this->initiate();
        $sibling = $this->legacyRegistration(['user_type' => 'seller']);
        app(NafathRegistration::class)->initiate($sibling + ['national_id' => '2234567890', 'locale' => 'ar']);
        $headers = ['X-Nafath-Verification-Token' => $attempt['verification_token']];
        $body = ['nationalId' => '1234567890', 'transId' => 'tx', 'random' => '0042'];
        $path = '/api/nafath/request/status';
        $this->postJson($path, $body + ['verification_token' => $attempt['verification_token']])->assertStatus(422);
        $failure = $this->postJson($path, $body, ['X-Nafath-Verification-Token' => str_repeat('0', 64)])->assertStatus(404)->json();
        foreach (['nationalId' => '1234567890 ', 'transId' => 'TX', 'random' => '42'] as $field => $invalid) {
            $this->postJson($path, [$field => $invalid] + $body, $headers)->assertStatus(404)->assertExactJson($failure);
        }
        $this->postJson($path, ['transId' => 'sibling-tx', 'nationalId' => '2234567890'] + $body, $headers)
            ->assertStatus(404)->assertExactJson($failure);
        $this->postJson($path, $body, $headers)->assertOk()->assertExactJson(['status' => 'WAITING', 'identity_verified' => false]);
        $this->postJson($path, $body, $headers)->assertStatus(429);
        $this->assertCount(3, $history);
        $this->assertSame($body, json_decode((string) $history[2]['request']->getBody(), true));
    }

    /** @dataProvider statuses */
    public function test_legacy_status_preserves_terminal_status_and_maps_unconfirmed_completion($providerStatus, $localStatus): void
    {
        $this->provider([new Response(200, [], '{"transId":"tx","random":"42"}'),
            new Response(200, [], json_encode(['status' => $providerStatus]))]);
        $attempt = $this->initiate();
        $this->postJson('/api/nafath/request/status', ['nationalId' => '1234567890', 'transId' => 'tx', 'random' => '42'],
            ['X-Nafath-Verification-Token' => $attempt['verification_token']])->assertOk()
            ->assertExactJson(['status' => $localStatus === 'INDETERMINATE' ? 'WAITING' : $localStatus, 'identity_verified' => false]);
        $record = Verification::firstOrFail();
        $this->assertSame($localStatus, $record->status);
        $this->assertFalse((bool) $record->user->is_active);
    }

    public function test_legacy_unexpected_exception_does_not_log_or_render_sensitive_values(): void
    {
        config(['app.debug' => true]);
        $this->mock(NafathRegistration::class, function ($mock) {
            $mock->shouldReceive('status')->once()->andThrow(new \RuntimeException('Synthetic sensitive diagnostic'));
        });
        \Illuminate\Support\Facades\Log::shouldReceive('error')->once()->with('Nafath registration request failed.');
        $this->postJson('/api/nafath/request/status', ['nationalId' => '1234567890', 'transId' => 'tx', 'random' => '42'],
            ['X-Nafath-Verification-Token' => str_repeat('a', 64)])->assertStatus(500)
            ->assertExactJson(['message' => 'Registration or identity verification is unavailable.']);
    }

    public function test_legacy_diagnostics_exclude_requests_and_capability_headers(): void
    {
        $originalRequest = request();
        $request = \Illuminate\Http\Request::create('/api/nafath/request/status', 'POST');
        $this->app->instance('request', $request);
        $filters = \Laravel\Telescope\Telescope::$filterUsing;
        $headers = \Laravel\Telescope\Telescope::$hiddenRequestHeaders;
        $parameters = \Laravel\Telescope\Telescope::$hiddenRequestParameters;

        try {
            (new \App\Providers\TelescopeServiceProvider($this->app))->register();
            $filter = end(\Laravel\Telescope\Telescope::$filterUsing);
            foreach (['request', 'query', 'exception'] as $type) {
                $this->assertFalse($filter(\Laravel\Telescope\IncomingEntry::make([])->type($type)));
            }
            foreach (['x-registration-id', 'x-registration-token', 'x-nafath-verification-token'] as $header) {
                $this->assertContains($header, \Laravel\Telescope\Telescope::$hiddenRequestHeaders);
            }

            $debugbar = \Mockery::mock(\Barryvdh\Debugbar\LaravelDebugbar::class);
            $debugbar->shouldReceive('isEnabled')->once()->andReturn(true);
            $debugbar->shouldNotReceive('boot');
            $middleware = new \Barryvdh\Debugbar\Middleware\InjectDebugbar($this->app, $debugbar);
            $response = response()->json(['status' => 'WAITING']);
            $this->assertSame($response, $middleware->handle($request, fn () => $response));
        } finally {
            \Laravel\Telescope\Telescope::$filterUsing = $filters;
            \Laravel\Telescope\Telescope::$hiddenRequestHeaders = $headers;
            \Laravel\Telescope\Telescope::$hiddenRequestParameters = $parameters;
            $this->app->instance('request', $originalRequest);
        }
    }

    public function test_migration_preserves_legacy_rows_and_does_not_infer_transactions(): void
    {
        $legacy = Verification::create(['request_id'=>'legacy', 'national_id'=>'1234567890', 'status'=>'COMPLETED']);
        $this->assertNull($legacy->provider_trans_id);
        $this->assertNull($legacy->capability_hash);
        try {
            app(NafathRegistration::class)->status(['verification_id'=>'legacy','verification_token'=>str_repeat('a',64)]);
            $this->fail('Legacy records cannot authorize registration');
        } catch (HttpException $e) { $this->assertSame(404, $e->getStatusCode()); }
        $this->assertSame('COMPLETED', $legacy->fresh()->status);
    }


}
