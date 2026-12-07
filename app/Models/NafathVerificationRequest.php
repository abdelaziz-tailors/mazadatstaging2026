<?php

namespace App\Models;

use App\Models\User\User;
use Illuminate\Database\Eloquent\Model;

class NafathVerificationRequest extends Model
{
    protected $hidden = ['national_id', 'encrypted_national_id', 'capability_hash', 'active_identity_hash', 'provider_trans_id', 'random'];

    protected $casts = ['encrypted_national_id' => 'encrypted', 'expires_at' => 'datetime',
        'last_polled_at' => 'datetime', 'completed_at' => 'datetime', 'consumed_at' => 'datetime',
        'callback_verified_at' => 'datetime'];

    protected $guarded = ['id'];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
