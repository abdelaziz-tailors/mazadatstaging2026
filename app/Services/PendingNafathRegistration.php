<?php

namespace App\Services;

use App\Models\User\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PendingNafathRegistration
{
    /** Refuse partial registration writes on nontransactional storage. No conversions. */
    public function requireTransactionalTables(array $tables): void
    {
        if (DB::getDriverName() === 'sqlite' && app()->environment('testing')
            && DB::connection()->getDatabaseName() === ':memory:') { return; }
        abort_unless(DB::getDriverName() === 'mysql', 503, 'Registration is unavailable.');
        $engines = DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->whereIn('TABLE_NAME', $tables)->pluck('ENGINE', 'TABLE_NAME');
        foreach ($tables as $table) {
            abort_unless(strtolower($engines[$table] ?? '') === 'innodb', 503, 'Registration is unavailable.');
        }
    }

    /** Caller supplies existing validated fields only; never caller-selected pending state or ownership. */
    public function create(array $attributes, bool $includeUserId = false): array
    {
        $this->requireTransactionalTables(['users']);
        return DB::transaction(function () use ($attributes, $includeUserId) {
            $token = bin2hex(random_bytes(32));
            $user = User::create(array_merge($attributes, [
                'is_active' => false, 'is_verified' => false, 'nafath_verified_at' => null,
                'nafath_registration_pending' => true, 'otp' => null, 'expire_at' => null,
                'registration_reference' => (string) Str::uuid(),
                'registration_capability_hash' => hash('sha256', $token),
                'registration_expires_at' => now()->addMinutes(30),
            ]));
            $response = ['registration_id' => $user->registration_reference, 'registration_token' => $token,
                'status' => 'PENDING_NAFATH', 'next_step' => 'nafath',
                'expires_at' => $user->registration_expires_at->toIso8601String()];
            return $includeUserId ? ['user_id' => $user->getKey()] + $response : $response;
        });
    }

    public function resolve(array $data, bool $lock = false, ?string $expectedUserId = null): User
    {
        $query = User::where('registration_reference', $data['registration_id']);
        $user = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($user && $user->nafath_registration_pending && ! $user->is_active && ! $user->is_verified
            && $user->registration_capability_hash
            && hash_equals($user->registration_capability_hash, hash('sha256', $data['registration_token']))
            && ($expectedUserId === null || (string) $user->getKey() === $expectedUserId),
            404, 'Registration not found.');
        abort_unless($user->registration_expires_at && $user->registration_expires_at->isFuture(),
            410, 'Registration continuation has expired.');
        return $user;
    }
}
