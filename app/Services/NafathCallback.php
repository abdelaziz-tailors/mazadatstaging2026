<?php

namespace App\Services;

use App\Models\NafathVerificationRequest as Verification;
use App\Models\User\User;
use Illuminate\Support\Facades\DB;

class NafathCallback
{
    public function accept(array $data): void
    {
        app(PendingNafathRegistration::class)->requireTransactionalTables(['users', 'nafath_verification_requests']);
        $claims = app(NafathJwtVerifier::class)->verify($data['token']);
        $digest = hash('sha256', $data['token']);
        // Synchronous bounded processing: acknowledge only after durable commit, no lossy queue handoff.
        DB::transaction(function () use ($data, $claims, $digest) {
            $record = Verification::where('request_id', $data['requestId'])->lockForUpdate()->first();
            abort_unless($record && $record->purpose === 'registration'
                && $record->provider_trans_id === $data['transId']
                && $record->provider_trans_id === $claims['transId'], 422, 'Invalid identity evidence.');
            if ($record->callback_digest === $digest && $record->callback_verified_at) { return; }
            abort_unless(in_array($record->status, ['WAITING', 'INDETERMINATE'], true)
                && ! $record->consumed_at && $record->expires_at && $record->expires_at->isFuture(),
                409, 'Verification is unavailable.');
            $user = User::whereKey($record->user_id)->lockForUpdate()->first();
            abort_unless($user && $user->nafath_registration_pending && ! $user->is_active && ! $user->is_verified
                && ! $user->nafath_verified_at && $record->account_type === $user->user_type,
                409, 'Verification is unavailable.');
            $updates = ['status' => $claims['status'], 'provider_status' => $claims['status'],
                'callback_digest' => $digest, 'callback_verified_at' => now(), 'active_identity_hash' => null];
            if ($claims['status'] === 'COMPLETED') {
                $identity = $record->encrypted_national_id;
                $claim = $record->identity_claim;
                abort_unless(in_array($claim, ['nin', 'iqamaNumber'], true) && is_string($identity)
                    && is_string($claims[$claim] ?? null) && hash_equals($identity, $claims[$claim])
                    && hash_equals($identity, (string) $user->national_id), 422, 'Invalid identity evidence.');
                $user->update(['is_active' => true, 'is_verified' => true, 'nafath_verified_at' => now(),
                    'nafath_registration_pending' => false, 'registration_capability_hash' => null]);
                $updates += ['completed_at' => now(), 'consumed_at' => now()];
            }
            $record->update($updates);
        }, 3);
    }
}
