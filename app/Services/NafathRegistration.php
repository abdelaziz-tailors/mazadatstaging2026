<?php

namespace App\Services;

use App\Models\NafathVerificationRequest as Verification;
use App\Models\User\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class NafathRegistration
{
    private NafathService $provider;

    public function __construct(NafathService $provider) { $this->provider = $provider; }

    public function initiate(array $data, bool $legacy = false): array
    {
        $pending = app(PendingNafathRegistration::class);
        $pending->requireTransactionalTables(['users', 'nafath_verification_requests']);
        $expectedUserId = $legacy ? (string) $data['user_id'] : null;
        $pending->resolve($data, expectedUserId: $expectedUserId);
        // Fail closed until the actual contract has been reviewed by the operator.
        abort_unless(config('services.nafath.registration_enabled')
            && config('services.nafath.service') && config('services.nafath.national_id_pattern')
            && config('services.nafath.APP_ID')
            && config('services.nafath.APP_KEY') && config('services.nafath.transaction_seconds')
            && config('services.nafath.server_public_ip'), 503, 'Identity verification is unavailable.');
        $nationalId = trim($data['national_id']);
        $identityClaim = config('services.nafath.identity_claims.'.substr($nationalId, 0, 1));
        abort_unless(in_array($identityClaim, ['nin', 'iqamaNumber'], true), 422, 'Unsupported identity.');
        if (preg_match(config('services.nafath.national_id_pattern'), $nationalId) !== 1) {
            throw ValidationException::withMessages(['national_id' => 'Invalid identity.']);
        }
        $identityHash = hash_hmac('sha256', $nationalId, config('app.key'));
        $token = bin2hex(random_bytes(32));
        try {
            $record = DB::transaction(function () use ($pending, $data, $nationalId, $identityHash, $token, $identityClaim, $expectedUserId) {
                $user = $pending->resolve($data, true, $expectedUserId);
                if ($user->national_id !== null && $user->national_id !== '' && $user->national_id !== $nationalId) {
                    throw ValidationException::withMessages(['national_id' => 'Identity does not match registration.']);
                }
                Verification::where('active_identity_hash', $identityHash)->where('expires_at', '<=', now())
                    ->update(['active_identity_hash' => null, 'status' => 'EXPIRED']);
                abort_if(Verification::where('active_identity_hash', $identityHash)->exists()
                    || Verification::where('user_id', $user->id)->where('purpose', 'registration')
                        ->whereNotNull('active_identity_hash')->where('expires_at', '>', now())->exists(), 409, 'Identity verification cannot be started.');
                // The first accepted ID is immutable for this pending registration.
                $user->update(['national_id' => $nationalId]);
                return Verification::create([
                'request_id' => (string) Str::uuid(), 'purpose' => 'registration',
                'user_id' => $user->id,
                'account_type' => $user->user_type, 'identity_claim' => $identityClaim,
                'capability_hash' => hash('sha256', $token), 'active_identity_hash' => $identityHash,
                'encrypted_national_id' => $nationalId, 'status' => 'INITIATING',
                'expires_at' => now()->addSeconds(max(1, min(200, (int) config('services.nafath.transaction_seconds')))),
                ]);
            }, 3);
        } catch (QueryException $e) {
            // Unique active identity slot serializes simultaneous initiations.
            abort(409, 'Identity verification cannot be started.');
        }
        $result = $this->provider->sendMfaRequest($nationalId, config('services.nafath.service'), $data['locale'], $record->request_id);
        $body = $result['data'] ?? [];
        if (! ($result['success'] ?? false) || ! is_string($body['transId'] ?? null)
            || $body['transId'] === '' || strlen($body['transId']) > 255
            || ! is_string($body['random'] ?? null) || $body['random'] === '' || strlen($body['random']) > 255) {
            // An uncertain provider outcome retains the identity slot until local expiry.
            $record->update(['status' => 'FAILED']);
            abort(502, 'Identity verification could not be started.');
        }
        try {
            $record->update(['provider_trans_id' => $body['transId'], 'random' => $body['random'], 'status' => 'WAITING']);
        } catch (QueryException $e) {
            abort(502, 'Identity verification could not be started.');
        }
        $response = ['verification_id' => $record->request_id, 'verification_token' => $token,
            'status' => 'WAITING', 'random' => $record->random, 'expires_at' => $record->expires_at->toIso8601String()];
        if ($legacy) {
            $response['provider_trans_id'] = $record->provider_trans_id;
        }
        return $response;
    }

    public function status(array $data, bool $legacy = false): array
    {
        $record = Verification::where('purpose', 'registration')
            ->where($legacy ? 'provider_trans_id' : 'request_id', $legacy ? $data['transId'] : $data['verification_id'])
            ->first();
        abort_unless($record && $record->capability_hash
            && hash_equals($record->capability_hash, hash('sha256', $data['verification_token'])), 404, 'Verification not found.');
        if ($legacy) {
            abort_unless($record->provider_trans_id === $data['transId'] && $record->random === $data['random']
                && $record->encrypted_national_id === $data['nationalId'], 404, 'Verification not found.');
        }
        if ($record->status === 'COMPLETED' && $record->consumed_at && $record->callback_verified_at) {
            return ['status' => 'COMPLETED', 'identity_verified' => true];
        }
        abort_if($record->consumed_at !== null, 409, 'Verification is unavailable.');
        $user = $record->user;
        abort_unless($user && $user->nafath_registration_pending && ! $user->is_active && ! $user->is_verified,
            409, 'Verification is unavailable.');
        if (in_array($record->status, ['REJECTED', 'EXPIRED'], true)) { return $this->response($record); }
        if (! $record->expires_at || $record->expires_at->isPast()) {
            Verification::whereKey($record->id)->whereNull('consumed_at')
                ->whereIn('status', ['INITIATING', 'WAITING', 'INDETERMINATE', 'FAILED'])
                ->update(['status' => 'EXPIRED', 'active_identity_hash' => null]);
            return $this->response($record->fresh());
        }
        if ($record->status !== 'WAITING') { return $this->response($record); }
        // A conditional write reserves the polling slot across processes, without a network call under a row lock.
        $reserved = Verification::where('id', $record->id)->where('status', 'WAITING')
            ->where(function ($q) { $q->whereNull('last_polled_at')->orWhere('last_polled_at', '<=', now()->subSeconds(5)); })
            ->update(['last_polled_at' => now()]);
        abort_unless($reserved, 429, 'Please wait before polling again.');
        abort_unless(is_string($record->provider_trans_id) && $record->provider_trans_id !== ''
            && is_string($record->random) && $record->random !== ''
            && $record->encrypted_national_id !== null, 409, 'Verification is unavailable.');
        $result = $this->provider->getRequestStatus($record->encrypted_national_id, $record->provider_trans_id, $record->random);
        $status = $result['data']['status'] ?? null;
        abort_unless(($result['success'] ?? false) && in_array($status, ['WAITING', 'COMPLETED', 'REJECTED', 'EXPIRED'], true),
            502, 'Identity verification status is unavailable.');
        // Status-only COMPLETED is not authoritative identity evidence.
        $updates = ['provider_status' => $status, 'status' => $status === 'COMPLETED' ? 'INDETERMINATE' : $status];
        if ($status === 'COMPLETED') { $updates['completed_at'] = now(); }
        if (in_array($status, ['REJECTED', 'EXPIRED'], true)) { $updates['active_identity_hash'] = null; }
        if ($record->expires_at->isPast()) {
            $updates['status'] = 'EXPIRED';
            $updates['active_identity_hash'] = null;
        }
        Verification::where('id', $record->id)->where('status', 'WAITING')->update($updates);
        return $this->response($record->fresh());
    }

    private function response(Verification $record): array
    {
        return ['status' => $record->status, 'identity_verified' => $record->status === 'COMPLETED'
            && $record->consumed_at !== null && $record->callback_verified_at !== null];
    }

    public function requireIdentityEvidence(): void
    {
        // No code/configuration switch may turn status-only results into identity proof.
        abort(503, 'Registration requires confirmed identity verification, which is currently unavailable.');
    }
}
