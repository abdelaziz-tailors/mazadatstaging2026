<?php
namespace Tests\Feature;

use App\Models\User\User;
use App\Models\UserOtp;
use App\Models\NafathVerificationRequest;
use App\Services\NafathService;
use App\Services\PendingNafathRegistration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Hash;
use Laravel\Passport\PersonalAccessTokenFactory;
use Laravel\Passport\PersonalAccessTokenResult;
use Laravel\Passport\Token;
use Tests\TestCase;

class PendingNafathRegistrationTest extends TestCase
{
    protected array $registrationChallengeIds = [];
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'services.otp.qa_phones' => [], 'app.dashboard_locale' => 'en', 'cache.default' => 'array',
            'logging.default' => 'null']);
        // Intercept every destination; tests exercising the adapter install their own complete fake.
        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory());
        \Illuminate\Support\Facades\Http::fake(function () {
            throw new \RuntimeException('Unexpected HTTP request in isolated registration tests');
        });
        DB::purge('sqlite');
        $this->withoutMiddleware('APISettings');
        app('laravellocalization')->setSupportedLocales(['en' => ['name' => 'English', 'native' => 'English']]);
        app()->setLocale('en');
        foreach (['users', 'user_otps', 'admins'] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name) {
                $table->id();
                foreach (['name', 'user_name', 'email', 'phone', 'national_id', 'user_type', 'password',
                    'commercial_register', 'otp', 'password_otp', 'type', 'city_id', 'admin_id', 'user_id'] as $field) {
                    if ($field === 'user_type') { $table->string($field)->default('buyer'); }
                    else { $table->string($field)->nullable(); }
                }
                $table->string('image')->default('');
                $table->string('remember_token')->nullable();
                $table->date('birth_date')->nullable();
                $table->string('registration_phone_key')->virtualAs(\App\Helpers\MobileNumber::sqlKey('phone', 'sqlite'));
                $table->unique($name === 'user_otps' ? ['registration_phone_key', 'type'] : ['registration_phone_key'], $name.'_registration_phone_unique');
                if ($name !== 'user_otps') {
                    $table->string('registration_email_key')->virtualAs("CASE WHEN deleted_at IS NULL THEN NULLIF(LOWER(TRIM(email)), '') ELSE NULL END");
                    $table->unique('registration_email_key', $name.'_registration_email_unique');
                }
                $table->boolean('is_verified')->default(false);
                $table->boolean('is_active')->default(true);
                $table->timestamp('expire_at')->nullable();
                $table->softDeletes();
                $table->timestamps();
                if ($name === 'user_otps') { $table->unique(['phone', 'type']); }
            });
        }
        (require database_path('migrations/2026_11_24_000001_scope_account_phone_uniqueness_by_type.php'))->up();
        (require database_path('migrations/2026_11_24_000002_add_registration_challenge_hash_to_user_otps.php'))->up();
        (require database_path('migrations/2026_11_24_000003_add_shared_registration_credentials.php'))->up();
        require_once database_path('migrations/2026_11_25_000002_add_pending_nafath_registration_to_users.php');
        (new \AddPendingNafathRegistrationToUsers)->up();
        // Eloquent caches fillable schema columns per model across application instances.
        // This suite uses a fuller in-memory user schema than the transport tests.
        $columns = new \ReflectionProperty(User::class, 'guardableColumns');
        $columns->setAccessible(true);
        $columns->setValue(null, []);
        Schema::table('users', function (Blueprint $t) { $t->timestamp('nafath_verified_at')->nullable(); $t->string('google_id')->nullable()->unique(); });
        require_once database_path('migrations/2026_07_07_145054_create_nafath_verification_requests_table.php');
        require_once database_path('migrations/2026_11_25_000001_extend_nafath_registration_verifications.php');
        (new \CreateNafathVerificationRequestsTable)->up();
        (new \ExtendNafathRegistrationVerifications)->up();
        require_once database_path('migrations/2026_11_25_000003_add_nafath_callback_evidence.php');
        (new \AddNafathCallbackEvidence)->up();
        // Existing test response hook remains harmless for the retired OTP flow.
        app('events')->listen(\Illuminate\Foundation\Http\Events\RequestHandled::class, function ($event) {
            if ($event->request->is('api/user/register')) {
                $data = json_decode($event->response->getContent(), true);
                if (isset($data['data']['challenge_id'])) {
                    $this->registrationChallengeIds[$event->request->input('user_type') ?: 'buyer'] = $data['data']['challenge_id'];
                }
            }
        });
        Schema::create('cities', function (Blueprint $table) { $table->id(); });
        DB::table('cities')->insert(['id' => 1]);
        require_once database_path('migrations/New folder/2022_10_16_092804_create_permission_tables.php');
        (new \CreatePermissionTables())->up();
        $this->mock(PersonalAccessTokenFactory::class, function ($mock) {
            $mock->shouldReceive('make')->andReturn(new PersonalAccessTokenResult('test-token', new Token()));
        });
        $this->mock(\App\Services\SmsService::class, function ($mock) {
            $mock->shouldNotReceive('sendRegistrationOtp');
        });
    }

    private function payload(array $extra = []): array
    {
        return $extra + ['name'=>'Test User', 'user_name'=>'pending_user', 'phone'=>'0512345678',
            'password'=>'secret123', 'password_confirmation'=>'secret123'];
    }

    public function test_registration_creates_pending_user_without_otp_notification_session_or_passport(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $this->mock(\App\Services\OtpService::class, function ($m) {
            $m->shouldNotReceive('registrationChallenge'); $m->shouldNotReceive('generate'); $m->shouldNotReceive('challenge');
        });
        $this->mock(PersonalAccessTokenFactory::class, fn ($m) => $m->shouldNotReceive('make'));
        $response = $this->postJson('/api/user/register', $this->payload(['city'=>1]))->assertOk()
            ->assertJsonPath('data.next_step', 'nafath')->assertJsonPath('data.status', 'PENDING_NAFATH');
        $user = User::firstOrFail();
        $response->assertJsonPath('data.user_id', $user->getKey());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($user->getKey(), app(PendingNafathRegistration::class)->resolve($response->json('data'))->getKey());
        $this->assertFalse((bool)$user->is_active);
        $this->assertFalse((bool)$user->is_verified);
        $this->assertTrue($user->nafath_registration_pending);
        $this->assertNull($user->nafath_verified_at);
        $this->assertNull($user->otp);
        $this->assertTrue(Hash::check('secret123', $user->password));
        $this->assertSame('buyer', $user->user_type);
        $this->assertEquals(1, $user->city_id);
        $this->assertSame(0, UserOtp::count());
        $this->assertSame(hash('sha256', $response->json('data.registration_token')), $user->registration_capability_hash);
        $this->assertStringNotContainsString($user->registration_capability_hash, $response->getContent());
        $this->assertArrayNotHasKey('token', $response->json('data'));
        $this->assertGuest();
        \Illuminate\Support\Facades\Notification::assertNothingSent();
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_existing_registration_validation_and_duplicate_protection_remain(): void
    {
        $this->postJson('/api/user/register', $this->payload(['password_confirmation'=>'wrong']))->assertStatus(422);
        $this->assertSame(0, User::count());
        $this->postJson('/api/user/register', $this->payload())->assertOk();
        $this->postJson('/api/user/register', $this->payload())->assertStatus(422);
        $this->assertSame(1, User::count());
    }

    public function test_sibling_registration_keeps_shared_credentials_and_scopes_login_and_continuation(): void
    {
        $payload = $this->payload(['national_id' => '1234567890']);
        $buyerId = $this->postJson('/api/user/register', $payload)->assertOk()->json('data.user_id');
        $buyer = User::findOrFail($buyerId);
        $buyer->update(['is_active' => true, 'is_verified' => true, 'nafath_verified_at' => now(),
            'nafath_registration_pending' => false, 'registration_capability_hash' => null]);
        $seller = ['user_type' => 'seller', 'user_name' => 'sibling_seller'] + $payload;
        $this->postJson('/api/user/register', $seller)->assertStatus(422)->assertJsonValidationErrors('national_id');

        unset($seller['national_id']);
        $continuation = $this->postJson('/api/user/register', $seller)->assertOk()->json('data');
        $pending = app(PendingNafathRegistration::class)->resolve($continuation);
        $this->assertNotSame($buyer->id, $pending->id);
        $this->assertSame($continuation['user_id'], $pending->id);
        $this->assertSame($buyer->credential_group_id, $pending->credential_group_id);
        $this->assertSame($buyer->password, $pending->password);
        $this->assertFalse((bool) $pending->is_active);
        $this->postJson('/api/user/login', ['phone' => $payload['phone'], 'password' => $payload['password'], 'user_type' => 'seller'])
            ->assertJsonPath('success', false);
        $this->postJson('/api/user/login', ['phone' => $payload['phone'], 'password' => $payload['password'], 'user_type' => 'buyer'])
            ->assertJsonPath('success', true)->assertJsonPath('data.token', 'test-token');
    }

    public function test_pending_user_cannot_login_receive_tokens_or_use_old_registration_otp(): void
    {
        $this->postJson('/api/user/register', $this->payload())->assertOk();
        $user = User::firstOrFail();
        $this->mock(PersonalAccessTokenFactory::class, fn ($m) => $m->shouldNotReceive('make'));
        $this->postJson('/api/user/login', ['phone'=>'0512345678','password'=>'secret123','user_type'=>'buyer'])->assertJsonPath('success',false);
        $this->assertGuest();
        $this->postJson('/api/user/verify-account', ['phone'=>'0512345678','otp'=>'1111'])->assertStatus(410);
        $user->update(['otp'=>'1111', 'expire_at'=>now()->addMinutes(10)]);
        $legacyRequest = new \App\Http\Requests\api\User\Auth\SendPhoneOtpRequest;
        $legacyRequest->merge(['phone'=>'0512345678','otp'=>'1111']);
        $response = (new \App\Http\Controllers\api\User\Auth\SendOtpController)->approvedMobile($legacyRequest);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertFalse((bool)$user->fresh()->is_verified);
        $this->assertFalse($user->validateForPassportPasswordGrant('secret123'));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $user->createToken('MyApp');
    }

    public function test_existing_password_and_social_users_still_receive_passport_tokens(): void
    {
        $existing = User::create(['name'=>'Existing', 'phone'=>'+966512345678','user_name'=>'existing', 'password'=>bcrypt('secret123'),
            'user_type'=>'buyer','is_verified'=>true,'is_active'=>true,'email'=>'existing@example.com','google_id'=>'existing-google']);
        $this->assertTrue($existing->validateForPassportPasswordGrant('secret123'));
        $this->assertFalse($existing->validateForPassportPasswordGrant('wrong'));
        $this->postJson('/api/user/login', ['phone'=>'0512345678','password'=>'secret123','user_type'=>'buyer'])
            ->assertJsonPath('success',true)->assertJsonPath('data.token','test-token');
        $this->postJson('/api/user/social-login', ['name'=>'Existing','email'=>'existing@example.com','google_id'=>'existing-google'])
            ->assertJsonPath('success',true)->assertJsonPath('data.token','test-token');
    }

    /** @dataProvider socialEndpoints */
    public function test_new_social_accounts_are_pending_and_cannot_get_tokens($endpoint): void
    {
        $this->mock(PersonalAccessTokenFactory::class, fn ($m) => $m->shouldNotReceive('make'));
        $data = ['name'=>'Social User','email'=>'social@example.com','google_id'=>'new-google'];
        $this->postJson($endpoint, $data)->assertOk()->assertJsonPath('data.next_step','nafath');
        $this->assertTrue(User::firstOrFail()->nafath_registration_pending);
        $this->assertFalse((bool)User::first()->is_active);
        $this->postJson($endpoint, $data)->assertStatus(403);
        $this->assertSame(1, User::count());
        $this->assertSame(0, UserOtp::count());
    }
    public function socialEndpoints(): array { return [['/api/user/social-login'],['/api/user/social-register']]; }

    public function test_continuation_binds_provider_attempt_to_exact_user_and_completed_does_not_activate(): void
    {
        config(['services.nafath.server_public_ip'=>'203.0.113.1','services.nafath.transaction_seconds'=>200,'services.nafath.registration_enabled'=>true,'services.nafath.service'=>'TEST_ONLY',
            'services.nafath.national_id_pattern'=>'/^[0-9]{10}$/D','services.nafath.credential_headers'=>['APP-ID'],
            'services.nafath.APP_ID'=>'test','services.nafath.APP_KEY'=>'test']);
        $continuation = $this->postJson('/api/user/register', $this->payload())->assertOk()->json('data');
        unset($continuation['user_id']); // Send only the continuation fields accepted by the versioned endpoint.
        $owner = User::firstOrFail();
        $other = app(PendingNafathRegistration::class)->create(['user_name'=>'other']);
        $this->mock(NafathService::class, function ($m) {
            $m->shouldReceive('sendMfaRequest')->once()->with('1234567890','TEST_ONLY','ar',\Mockery::type('string'))
                ->andReturn(['success'=>true,'data'=>['transId'=>'private-tx','random'=>'42']]);
            $m->shouldReceive('getRequestStatus')->once()->with('1234567890','private-tx','42')->andReturn(['success'=>true,'data'=>['status'=>'COMPLETED']]);
        });
        $this->postJson('/api/v1/nafath/registration/initiate', array_merge($continuation,
            ['registration_token'=>$other['registration_token'],'national_id'=>'1234567890','locale'=>'ar']))->assertStatus(404);
        $this->postJson('/api/v1/nafath/registration/initiate', $continuation + ['national_id'=>'1234567890','locale'=>'ar','user_id'=>$owner->id])->assertStatus(422);
        $attempt = $this->postJson('/api/v1/nafath/registration/initiate', $continuation + ['national_id'=>'1234567890','locale'=>'ar'])->assertOk()->json('data');
        $this->assertSame($owner->id, NafathVerificationRequest::firstOrFail()->user_id);
        $this->assertSame(2, User::count());
        $this->postJson('/api/v1/nafath/registration/status', ['verification_id'=>$attempt['verification_id'],'verification_token'=>$attempt['verification_token']])
            ->assertOk()->assertJsonPath('data.status','INDETERMINATE')->assertJsonPath('data.identity_verified',false);
        $this->assertFalse((bool)$owner->fresh()->is_active);
        $this->assertNull($owner->fresh()->nafath_verified_at);
    }

    public function test_expired_continuation_and_changed_national_id_are_rejected(): void
    {
        $continuation = $this->postJson('/api/user/register', $this->payload(['national_id'=>'1234567890']))->assertOk()->json('data');
        unset($continuation['user_id']);
        config(['services.nafath.server_public_ip'=>'203.0.113.1','services.nafath.transaction_seconds'=>200,'services.nafath.registration_enabled'=>true,'services.nafath.service'=>'TEST_ONLY',
            'services.nafath.national_id_pattern'=>'/^[0-9]{10}$/D','services.nafath.credential_headers'=>['APP-ID'],
            'services.nafath.APP_ID'=>'test','services.nafath.APP_KEY'=>'test']);
        $this->postJson('/api/v1/nafath/registration/initiate', $continuation + ['national_id'=>'2234567890','locale'=>'ar'])->assertStatus(422);
        User::first()->update(['registration_expires_at'=>now()->subSecond()]);
        $this->postJson('/api/v1/nafath/registration/initiate', $continuation + ['national_id'=>'1234567890','locale'=>'ar'])->assertStatus(410);
        $this->assertSame(0, NafathVerificationRequest::count());
    }

    public function test_pending_identity_flag_blocks_password_reset_even_with_a_legacy_otp(): void
    {
        $this->postJson('/api/user/register', $this->payload())->assertOk();
        $user = User::firstOrFail();
        $before = $user->password;
        $user->update(['is_verified'=>true, 'password_otp'=>'1111', 'expire_at'=>now()->addMinutes(10)]);
        $this->mock(PersonalAccessTokenFactory::class, fn ($m) => $m->shouldNotReceive('make'));
        $this->postJson('/api/user/reset-password', ['phone'=>'0512345678','otp'=>'1111',
            'password'=>'changed123','password_confirmation'=>'changed123','user_type'=>'buyer'])->assertJsonPath('success',false);
        $this->assertSame($before, $user->fresh()->password);
        $this->assertTrue($user->fresh()->nafath_registration_pending);
    }

    public function test_user_creation_failure_rolls_back_registration_and_shared_credentials(): void
    {
        User::creating(function () { throw new \RuntimeException('Simulated registration failure'); });
        $this->withoutExceptionHandling();
        try {
            $this->postJson('/api/user/register', $this->payload());
            $this->fail('Expected creation failure');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated registration failure', $exception->getMessage());
        } finally {
            User::flushEventListeners();
        }
        $this->assertSame(0, User::count());
        $this->assertSame(0, DB::table('credential_groups')->count());
        $this->assertSame(0, UserOtp::count());
    }

    public function test_passport_password_grant_repository_rejects_pending_accounts(): void
    {
        $this->postJson('/api/user/register', $this->payload(['email'=>'pending@example.com']))->assertOk();
        $repository = new \Laravel\Passport\Bridge\UserRepository(app('hash'));
        $client = new \Laravel\Passport\Bridge\Client('test', 'test', 'https://test.invalid', false, 'users');
        $this->assertNull($repository->getUserEntityByUserCredentials('pending@example.com', 'secret123', 'password', $client));
        $existing = User::create(['user_name'=>'existing','email'=>'existing@example.com','phone'=>'+966599999999',
            'password'=>bcrypt('secret123'),'is_active'=>true,'is_verified'=>true]);
        $entity = $repository->getUserEntityByUserCredentials('existing@example.com', 'secret123', 'password', $client);
        $this->assertNotNull($entity);
        $this->assertEquals($existing->id, $entity->getIdentifier());
    }
}

