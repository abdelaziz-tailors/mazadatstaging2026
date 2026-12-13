<?php
namespace Tests\Feature;

use App\Models\NafathVerificationRequest as Verification;
use App\Services\NafathJwtVerifier;
use App\Services\NafathRegistration;
use Firebase\JWT\JWT;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use App\Services\NafathService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;

class NafathCallbackTest extends \Tests\TestCase
{
    protected ?array $continuation = null;

    private function setupNafath(): void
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

    private static $rsa;
    private array $jwk;

    protected function setUp(): void
    {
        $this->setupNafath();
        Cache::flush();
        config(['services.nafath.issuer'=>'test-elm', 'services.nafath.audience'=>'test-mazadat',
            'services.nafath.clock_skew_seconds'=>0]);
        if (! self::$rsa) {
            $options = ['private_key_bits'=>2048, 'private_key_type'=>OPENSSL_KEYTYPE_RSA];
            $opensslConfig = getenv('OPENSSL_CONF');
            if (! $opensslConfig || ! is_file($opensslConfig)) { $opensslConfig = 'C:/xampp/php/extras/ssl/openssl.cnf'; }
            if (is_file($opensslConfig)) { $options['config'] = $opensslConfig; }
            self::$rsa = openssl_pkey_new($options);
            if (! self::$rsa) { throw new \RuntimeException('RSA generation unavailable'); }
        }
        $key = openssl_pkey_get_details(self::$rsa);
        $this->jwk = ['kty'=>'RSA','use'=>'sig','kid'=>'test-key','alg'=>'RS256',
            'n'=>JWT::urlsafeB64Encode($key['rsa']['n']), 'e'=>JWT::urlsafeB64Encode($key['rsa']['e'])];
    }

    private function token(array $changes = [], array $remove = []): string
    {
        $claims = array_merge(['iss'=>'test-elm','aud'=>'test-mazadat','iat'=>time()-1,'nbf'=>time()-1,
            'exp'=>time()+120,'transId'=>'tx','status'=>'COMPLETED','nin'=>'1234567890'], $changes);
        foreach ($remove as $name) { unset($claims[$name]); }
        return JWT::encode($claims, self::$rsa, 'RS256', 'test-key');
    }

    private function start(): array
    {
        $this->provider([new Response(200, [], '{"transId":"tx","random":"42"}'),
            new Response(200, [], json_encode(['keys'=>[$this->jwk]]))]);
        return $this->initiate();
    }

    private function payload(string $token): array
    {
        return ['token'=>$token,'transId'=>'tx','requestId'=>Verification::firstOrFail()->request_id];
    }

    public function test_verified_callback_atomically_activates_only_owner_and_is_idempotent(): void
    {
        $attempt = $this->start();
        $sibling = app(\App\Services\PendingNafathRegistration::class)->create(['user_type'=>'seller','national_id'=>'1234567890']);
        $payload = $this->payload($this->token());
        $this->postJson('/api/nafath/callback', $payload)->assertOk();
        $this->postJson('/api/nafath/callback', $payload)->assertOk();
        $record = Verification::firstOrFail();
        $this->assertTrue((bool)$record->user->is_active);
        $this->assertTrue((bool)$record->user->is_verified);
        $this->assertFalse($record->user->nafath_registration_pending);
        $this->assertNotNull($record->consumed_at);
        $this->assertNull($record->active_identity_hash);
        $this->assertSame(hash('sha256',$payload['token']), $record->callback_digest);
        $this->assertFalse((bool)DB::table('users')->where('registration_reference',$sibling['registration_id'])->value('is_active'));
        $this->assertSame(['status'=>'COMPLETED','identity_verified'=>true], app(NafathRegistration::class)->status($attempt));
        $this->assertStringNotContainsString($payload['token'], $record->toJson());
    }

    public function test_legacy_client_polls_pending_until_signed_callback_and_can_read_completion_repeatedly(): void
    {
        $owner = app(\App\Services\PendingNafathRegistration::class)->create([], includeUserId: true);
        $sibling = app(\App\Services\PendingNafathRegistration::class)->create(['user_type' => 'seller'], includeUserId: true);
        $this->provider([new Response(200, [], '{"transId":"tx","random":"0042"}'),
            new Response(200, [], '{"status":"COMPLETED"}'),
            new Response(200, [], json_encode(['keys' => [$this->jwk]]))], $history);
        $initiationHeaders = ['X-Registration-Id' => $owner['registration_id'], 'X-Registration-Token' => $owner['registration_token']];
        $initiationBody = ['nationalId' => '1234567890', 'service' => 'TEST_ONLY', 'user_id' => $owner['user_id']];
        $attempt = $this->postJson('/api/nafath/request', $initiationBody, $initiationHeaders)->assertOk();
        $body = ['nationalId' => '1234567890', 'transId' => 'tx', 'random' => '0042'];
        $headers = ['X-Nafath-Verification-Token' => $attempt->headers->get('X-Nafath-Verification-Token')];
        $this->postJson('/api/nafath/request/status', $body, $headers)->assertOk()
            ->assertExactJson(['status' => 'WAITING', 'identity_verified' => false]);
        $this->assertFalse((bool) Verification::firstOrFail()->user->is_active);

        $callback = $this->payload($this->token());
        $this->postJson('/api/nafath/callback', $callback)->assertOk();
        $this->postJson('/api/nafath/callback', $callback)->assertOk();
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/nafath/request/status', $body, $headers)->assertOk()
                ->assertExactJson(['status' => 'COMPLETED', 'identity_verified' => true]);
        }
        $this->postJson('/api/nafath/request', $initiationBody, $initiationHeaders)->assertStatus(404);
        $this->assertTrue((bool) DB::table('users')->where('id', $owner['user_id'])->value('is_active'));
        $this->assertFalse((bool) DB::table('users')->where('id', $sibling['user_id'])->value('is_active'));
        $this->assertCount(3, $history);
    }

    /** @dataProvider invalidClaims */
    public function test_invalid_signed_evidence_never_activates(array $changes, array $remove = []): void
    {
        $this->start();
        $this->postJson('/api/nafath/callback', $this->payload($this->token($changes,$remove)))->assertStatus(422);
        $this->assertFalse((bool)Verification::first()->user->is_active);
        $this->assertNull(Verification::first()->callback_digest);
    }

    public function invalidClaims(): array
    {
        return [[['iss'=>'wrong']], [['aud'=>'wrong']], [['exp'=>1]], [['nbf'=>PHP_INT_MAX]],
            [['iat'=>PHP_INT_MAX]], [['iat'=>'123']], [['transId'=>'other']], [['status'=>'WAITING']],
            [['nin'=>'1234567891']], [[],['nin']], [[],['exp']], [[],['nbf']], [[],['iat']]];
    }

    public function test_outer_substitution_and_account_type_change_are_rejected(): void
    {
        $this->start(); $payload=$this->payload($this->token());
        $this->postJson('/api/nafath/callback', array_merge($payload,['transId'=>'other']))->assertStatus(422);
        $this->postJson('/api/nafath/callback', array_merge($payload,['requestId'=>(string)\Illuminate\Support\Str::uuid()]))->assertStatus(422);
        Verification::first()->user->update(['user_type'=>'seller']);
        $this->postJson('/api/nafath/callback',$payload)->assertStatus(409);
        $this->assertNull(Verification::first()->consumed_at);
    }

    public function test_terminal_rejected_callback_releases_slot_and_cannot_regress(): void
    {
        $this->start();
        $this->postJson('/api/nafath/callback',$this->payload($this->token(['status'=>'REJECTED'])))->assertOk();
        $this->assertNull(Verification::first()->active_identity_hash);
        $this->postJson('/api/nafath/callback',$this->payload($this->token()))->assertStatus(409);
        $this->assertFalse((bool)Verification::first()->user->is_active);
    }

    public function test_signed_expiration_releases_reservation_without_activating_account(): void
    {
        $attempt = $this->start();
        $this->postJson('/api/nafath/callback', $this->payload($this->token(['status' => 'EXPIRED'])))
            ->assertOk()
            ->assertExactJson(['success' => true]);

        $this->postJson('/api/v1/nafath/registration/status', [
            'verification_id' => $attempt['verification_id'],
            'verification_token' => $attempt['verification_token'],
        ])->assertOk()->assertExactJson([
            'success' => true,
            'data' => ['status' => 'EXPIRED', 'identity_verified' => false],
        ]);

        $record = Verification::firstOrFail();
        $this->assertNull($record->active_identity_hash);
        $this->assertNull($record->consumed_at);
        $this->assertNotNull($record->callback_verified_at);
        $this->assertTrue($record->user->nafath_registration_pending);
        $this->assertFalse((bool) $record->user->is_active);
    }

    public function test_callback_schema_rejects_invalid_fields_before_fetching_keys(): void
    {
        $this->provider([], $history);

        $this->postJson('/api/nafath/callback', [
            'token' => ['unexpected' => 'array'],
            'transId' => str_repeat('x', 256),
            'requestId' => 'not-a-uuid',
        ])->assertStatus(422)->assertJsonValidationErrors(['token', 'transId', 'requestId']);

        $this->assertSame([], $history);
        $this->assertSame(0, Verification::count());
    }

    public function test_expired_local_transaction_cannot_activate(): void
    {
        $this->start(); Verification::first()->update(['expires_at'=>now()->subSecond()]);
        $this->postJson('/api/nafath/callback',$this->payload($this->token()))->assertStatus(409);
        $this->assertFalse((bool)Verification::first()->user->is_active);
    }

    public function test_algorithm_confusion_and_invalid_signature_are_rejected(): void
    {
        $this->start();
        $bad = JWT::encode(['status'=>'COMPLETED'], 'secret', 'HS256','test-key');
        $this->postJson('/api/nafath/callback',$this->payload($bad))->assertStatus(422);
        $token=$this->token(); $parts=explode('.',$token); $parts[2]=JWT::urlsafeB64Encode(str_repeat('a',256));
        $this->postJson('/api/nafath/callback',$this->payload(implode('.',$parts)))->assertStatus(422);
        $this->assertFalse((bool)Verification::first()->user->is_active);
    }

    public function test_unknown_kid_refreshes_trusted_keys_once_and_supports_rotation(): void
    {
        $old=$this->jwk; $old['kid']='old';
        $this->provider([new Response(200,[],json_encode(['keys'=>[$old]])),
            new Response(200,[],json_encode(['keys'=>[$this->jwk]]))],$history);
        $this->assertSame('COMPLETED',app(NafathJwtVerifier::class)->verify($this->token())['status']);
        $this->assertCount(2,$history);
        $this->assertSame('GET',$history[0]['request']->getMethod());
        $this->assertSame('/api/v1/mfa/jwk',$history[0]['request']->getUri()->getPath());
        app(NafathJwtVerifier::class)->verify($this->token());
        $this->assertCount(2,$history);
    }

    public function test_iqama_uses_exact_claim_and_preserves_identity_string(): void
    {
        $attempt=$this->start();
        $record=Verification::first();
        $record->user->update(['national_id'=>'2234567890']);
        $record->update(['encrypted_national_id'=>'2234567890','identity_claim'=>'iqamaNumber']);
        $this->postJson('/api/nafath/callback',$this->payload($this->token(['iqamaNumber'=>'2234567890'],['nin'])))->assertOk();
        $this->assertSame(['status'=>'COMPLETED','identity_verified'=>true],app(NafathRegistration::class)->status($attempt));
    }

    public function test_unknown_key_after_refresh_is_rejected_without_activation(): void
    {
        $other=$this->jwk; $other['kid']='other';
        $this->provider([new Response(200,[],json_encode(['keys'=>[$other]])),new Response(200,[],json_encode(['keys'=>[$other]]))],$history);
        try { app(NafathJwtVerifier::class)->verify($this->token()); $this->fail('Unknown key accepted'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(422,$e->getStatusCode()); }
        $this->assertCount(2,$history);
    }

    public function test_key_provider_timeout_is_sanitized(): void
    {
        $this->provider([new \GuzzleHttp\Exception\ConnectException('secret',new \GuzzleHttp\Psr7\Request('GET','https://test.invalid'))]);
        try { app(NafathJwtVerifier::class)->verify($this->token()); $this->fail('Timeout accepted'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(503,$e->getStatusCode()); $this->assertStringNotContainsString('secret',$e->getMessage());
        }
    }
    public function test_activation_exception_rolls_back_callback_and_allows_provider_retry(): void
    {
        $this->start(); $payload=$this->payload($this->token());
        \App\Models\User\User::updating(function ($user) {
            if ($user->isDirty('is_active')) { throw new \RuntimeException('simulated activation failure'); }
        });
        $this->withoutExceptionHandling();
        try { $this->postJson('/api/nafath/callback',$payload); $this->fail('Expected activation failure'); }
        catch (\RuntimeException $e) { $this->assertSame('simulated activation failure',$e->getMessage()); }
        finally { \App\Models\User\User::flushEventListeners(); }
        $record=Verification::first();
        $this->assertSame('WAITING',$record->status);
        $this->assertNull($record->callback_digest);
        $this->assertNull($record->consumed_at);
        $this->assertFalse((bool)$record->user->is_active);
        $this->postJson('/api/nafath/callback',$payload)->assertOk();
        $this->assertTrue((bool)$record->user->fresh()->is_active);
    }
    public function test_replay_with_new_token_cannot_consume_completed_transaction_twice(): void
    {
        $this->start();
        $this->postJson('/api/nafath/callback',$this->payload($this->token()))->assertOk();
        $digest=Verification::first()->callback_digest;
        $this->postJson('/api/nafath/callback',$this->payload($this->token(['exp'=>time()+180])))->assertStatus(409);
        $this->assertSame($digest,Verification::first()->callback_digest);
    }

    public function test_iqama_mismatch_is_rejected(): void
    {
        $this->start(); $record=Verification::first();
        $record->user->update(['national_id'=>'2234567890']);
        $record->update(['encrypted_national_id'=>'2234567890','identity_claim'=>'iqamaNumber']);
        $this->postJson('/api/nafath/callback',$this->payload($this->token(['iqamaNumber'=>'2234567891'],['nin'])))->assertStatus(422);
        $this->assertFalse((bool)$record->user->fresh()->is_active);
    }

    public function test_active_identity_reservation_blocks_sibling_account_until_terminal_callback(): void
    {
        $this->start();
        $sibling=app(\App\Services\PendingNafathRegistration::class)->create(['user_type'=>'seller']);
        try {
            app(NafathRegistration::class)->initiate($sibling+['national_id'=>'1234567890','locale'=>'ar']);
            $this->fail('Concurrent identity transaction accepted');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(409,$e->getStatusCode()); }
        $this->postJson('/api/nafath/callback',$this->payload($this->token(['status'=>'REJECTED'])))->assertOk();
        $this->provider([new Response(200,[], '{"transId":"sibling-tx","random":"41"}')]);
        $result=app(NafathRegistration::class)->initiate($sibling+['national_id'=>'1234567890','locale'=>'ar']);
        $this->assertSame('WAITING',$result['status']);
        $this->assertSame(2,Verification::count());
    }
    /** @dataProvider invalidKeys */
    public function test_invalid_jwk_fails_closed($body): void
    {
        $this->provider([new Response(200,[],$body)]);
        try { app(NafathJwtVerifier::class)->verify($this->token()); $this->fail('Invalid keys accepted'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(503,$e->getStatusCode()); }
    }
    public function invalidKeys(): array
    {
        return [['invalid'],['{}'],['{"keys":[]}'],['{"keys":[{"kty":"RSA","kid":"test-key","use":"sig","alg":"RS256","n":"!","e":"AQAB"}]}']];
    }
}
