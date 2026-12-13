<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuctionRecording extends Model
{
    public static function allowsNewSessions(): bool
    {
        $driver = config('recording.driver');

        return config('recording.enabled') && !config('recording.drain_only')
            && ($driver === 'mock' || ($driver === 'agora' && config('recording.live_enabled')));
    }

    protected $guarded = ['id'];
    protected $hidden = ['resource_id', 'sid', 'channel', 'uid', 'prefix', 'last_error', 'playback_manifest'];
    protected $casts = [
        'acquired_at' => 'datetime', 'completed_at' => 'datetime',
        'expires_at' => 'datetime', 'retry_at' => 'datetime', 'deletion_retry_at' => 'datetime',
        'deletion_failures' => 'integer',
        'playback_manifest' => 'array',
    ];

    public function auction()
    {
        return $this->belongsTo(LiveVideo::class, 'live_video_id');
    }

    public function replayAvailable(): bool
    {
        return $this->status === 'ready' && $this->expires_at && $this->expires_at->isFuture();
    }
}
